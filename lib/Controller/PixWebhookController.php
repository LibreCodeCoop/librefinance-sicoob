<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Controller;

use OCA\LibreFinance\Domain\Banking\BankConnectionService;
use OCA\LibreFinance\Domain\Banking\BankSynchronizationService;
use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCA\LibreFinanceSicoob\Webhook\ChargeRefresher;
use OCA\LibreFinanceSicoob\Webhook\PixWebhookTokens;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Sicoob Pix webhook. A notification is only a hint: it makes LibreFinance
 * re-read the connection's recent statement days through the regular
 * read-only sync (same gates, lease and deduplication as the scheduled job).
 * Sicoob only notifies Pix that pay a charge (txid), so the hint also re-reads
 * the connection's open charges, which settles a paid invoice right away.
 * The body is never parsed or stored, so a forged call can at most cause one
 * extra, rate-limited statement and charge read.
 */
final class PixWebhookController extends Controller {
    /** Hints for the same connection closer than this are acknowledged without a new read. */
    public const DEBOUNCE_SECONDS = 15;

    public function __construct(IRequest $request,
        private PixWebhookTokens $tokens,
        private BankConnectionService $connections,
        private BankSynchronizationService $sync,
        private IAppConfig $config,
        private ITimeFactory $time,
        private LoggerInterface $logger,
        private ChargeRefresher $charges) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_sicoob_pix_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/pix/{token}')]
    public function receive(string $token): JSONResponse {
        $target = $this->tokens->resolve($token);
        if ($target === null) {
            $response = new JSONResponse([], Http::STATUS_NOT_FOUND);
            $response->throttle();
            return $response;
        }
        return new JSONResponse(['status' => $this->hint($target['space'], $target['connection'])]);
    }

    /** Sicoob appends "/pix" to the registered webhook URL. */
    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_sicoob_pix_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/pix/{token}/pix')]
    public function receivePix(string $token): JSONResponse {
        return $this->receive($token);
    }

    private function hint(int $spaceId, int $connectionId): string {
        $key = 'pix_hint_' . $connectionId;
        $now = $this->time->getTime();
        if ($now - $this->config->getValueInt(Application::APP_ID, $key, 0, lazy: true) < self::DEBOUNCE_SECONDS) {
            return 'debounced';
        }
        $this->config->setValueInt(Application::APP_ID, $key, $now, lazy: true);
        $this->charges->refresh($spaceId, $connectionId);
        if (!$this->connections->isAutoSyncEnabled($spaceId, $connectionId)) {
            return 'ignored';
        }
        try {
            $this->connections->requireScheduledExecutionContext($spaceId, $connectionId);
            $result = $this->sync->refreshRecent($spaceId, $connectionId);
        } catch (\Throwable $e) {
            // Acknowledged anyway: the scheduled sync reads the same days again.
            $code = $e instanceof \DomainException && preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'sync_failed';
            $this->logger->warning('Sicoob Pix webhook refresh failed', ['app' => Application::APP_ID,
                'connection' => $connectionId, 'code' => $code]);
            return 'deferred';
        }
        $this->logger->info('Sicoob Pix webhook refresh', ['app' => Application::APP_ID,
            'connection' => $connectionId, 'status' => $result['status'], 'created' => $result['created']]);
        return 'refreshed';
    }
}
