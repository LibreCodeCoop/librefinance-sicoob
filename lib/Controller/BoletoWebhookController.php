<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Controller;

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

/**
 * Sicoob boleto payment webhook (Cobrança Bancária v3, movement 7). A
 * notification is only a hint: it makes LibreFinance re-read the connection's
 * open charges from the bank. The body is never parsed or stored, so a forged
 * call can at most cause one extra, rate-limited read.
 */
final class BoletoWebhookController extends Controller {
    public const DEBOUNCE_SECONDS = 15;

    public function __construct(IRequest $request,
        private PixWebhookTokens $tokens,
        private ChargeRefresher $charges,
        private IAppConfig $config,
        private ITimeFactory $time) {
        parent::__construct(Application::APP_ID, $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'librefinance_sicoob_boleto_webhook')]
    #[AnonRateLimit(limit: 60, period: 60)]
    #[FrontpageRoute(verb: 'POST', url: '/webhook/boleto/{token}')]
    public function receive(string $token): JSONResponse {
        $target = $this->tokens->forBoleto()->resolve($token);
        if ($target === null) {
            $response = new JSONResponse([], Http::STATUS_NOT_FOUND);
            $response->throttle();
            return $response;
        }
        $key = 'boleto_hint_' . $target['connection'];
        $now = $this->time->getTime();
        if ($now - $this->config->getValueInt(Application::APP_ID, $key, 0, lazy: true) < self::DEBOUNCE_SECONDS) {
            return new JSONResponse(['status' => 'debounced']);
        }
        $this->config->setValueInt(Application::APP_ID, $key, $now, lazy: true);
        return new JSONResponse(['status' => $this->charges->refresh($target['space'], $target['connection'])]);
    }
}
