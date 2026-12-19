<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Webhook;

use OCA\LibreFinance\Domain\Banking\ChargeService;
use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Re-reads the open charges of one connection from the bank after a webhook hint,
 * through the core charge service (same gates as its scheduled job). Settling a
 * paid invoice is the core's job; nothing from the notification body is used.
 * A no-op with a core that has no charge capability.
 */
final class ChargeRefresher {
    public function __construct(private LoggerInterface $logger) {
    }

    public function refresh(int $spaceId, int $connectionId): string {
        if (!class_exists(ChargeService::class)) {
            return 'unsupported';
        }
        try {
            $result = Server::get(ChargeService::class)->refreshConnection($spaceId, $connectionId);
        } catch (\Throwable $e) {
            // Acknowledged anyway: the scheduled charge job reads the same charges again.
            $code = $e instanceof \DomainException && preg_match('/\A[a-z][a-z0-9_]{1,80}\z/D', $e->getMessage()) === 1
                ? $e->getMessage() : 'charge_refresh_failed';
            $this->logger->warning('Sicoob charge refresh failed', ['app' => Application::APP_ID,
                'connection' => $connectionId, 'code' => $code]);
            return 'deferred';
        }
        $this->logger->info('Sicoob charge refresh', ['app' => Application::APP_ID, 'connection' => $connectionId,
            'checked' => $result['checked'] ?? 0, 'paid' => $result['paid'] ?? 0, 'settled' => $result['settled'] ?? 0]);
        return 'refreshed';
    }
}
