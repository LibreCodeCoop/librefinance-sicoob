<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use DomainException;
use OCA\LibreFinance\Domain\Banking\Providers\BankConnectionContext;
use OCA\LibreFinanceSicoob\Provider\SicoobCredentialResolver;
use OCA\LibreFinanceSicoob\Provider\SicoobOAuthStatementReader;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SicoobCredentialResolverTest extends TestCase {
    protected function setUp(): void {
        if (!class_exists(BankConnectionContext::class)) {
            $this->markTestSkipped('Pinned LibreFinance core classes are not loaded.');
        }
    }

    private function ctx(): BankConnectionContext {
        return new BankConnectionContext(1, 7, 'sicoob', 'BRL', 'sicoob/space-1/account-7');
    }

    private function env(string $root): array {
        return [
            'LIBREFINANCE_SICOOB_SECRETS_DIR' => $root,
            'LIBREFINANCE_SICOOB_AUTH_URL' => 'https://auth.sicoob.com.br/token',
            'LIBREFINANCE_SICOOB_API_URL' => 'https://api.sicoob.com.br/conta-corrente/v4',
        ];
    }

    public function testAbsentConfigurationFailsClosed(): void {
        $this->expectExceptionObject(new DomainException('bank_credentials_not_configured'));
        (new SicoobCredentialResolver())->verify($this->ctx(), '12345', []);
    }

    public function testUntrustedEndpointFailsClosed(): void {
        $env = $this->env('/nonexistent-root');
        $env['LIBREFINANCE_SICOOB_API_URL'] = 'https://evil.example/v4';
        $this->expectExceptionObject(new DomainException('bank_credentials_not_configured'));
        (new SicoobCredentialResolver())->verify($this->ctx(), '12345', $env);
    }

    public function testMissingSecretMountFailsClosedWithoutNetwork(): void {
        $this->expectExceptionObject(new RuntimeException('bank_secret_mount_unavailable'));
        SicoobOAuthStatementReader::forContext($this->ctx(), '12345', $this->env('/nonexistent-root'));
    }
}
