<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Provenance: wiring adapted from LibreCodeCoop/banking-connectors, revision
 * c124079e3280f21afe2320b0e09765030a350bb6,
 * Connectors/Sicoob/SicoobConnector.php (AGPL-3.0-or-later).
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Provider;

use Closure;
use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;

/**
 * Read-only reader bound to one authorized context. Built only by a scheduled
 * worker; fails closed when credentials, scope or the mTLS pair are not valid.
 */
final class SicoobOAuthStatementReader implements SicoobStatementReader {
    private function __construct(
        private readonly BankConnectionContext $context,
        private readonly SicoobHttpClient $client,
        private readonly int $validTo,
        private readonly ?Closure $clock,
    ) {
    }

    /**
     * @param array<string,string>|null $environment Defaults to the process environment.
     * @param ?Closure $exchange Test seam; omitted in production.
     */
    public static function forContext(
        BankConnectionContext $context,
        string $accountNumber,
        ?array $environment = null,
        ?Closure $exchange = null,
        ?Closure $clock = null,
    ): self {
        $now = $clock !== null ? (int)$clock() : null;
        $verified = (new SicoobCredentialResolver())->verify($context, $accountNumber, $environment, $now);
        return new self($context, new SicoobHttpClient($verified['config'], $exchange, $clock), $verified['valid_to'], $clock);
    }

    public function boundContext(): BankConnectionContext {
        return $this->context;
    }

    public function read(int $year, int $month, int $startDay, int $endDay): array {
        $now = $this->clock !== null ? (int)($this->clock)() : time();
        if ($now >= $this->validTo) {
            throw new DomainException('bank_mtls_certificate_expired');
        }
        return $this->client->statement($year, $month, $startDay, $endDay);
    }
}
