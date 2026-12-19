<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use OCA\LibreFinanceSicoob\Provider\ScopedSicoobCredentials;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Synthetic files in a temporary directory; no real credentials. */
final class ScopedSicoobCredentialsTest extends TestCase {
    private string $root;
    private string $dir;

    protected function setUp(): void {
        $this->root = sys_get_temp_dir() . '/lfs-cred-' . bin2hex(random_bytes(6));
        $this->dir = $this->root . '/sicoob/space-1/account-7';
        mkdir($this->dir, 0700, true);
        foreach (['client-id' => 'synthetic-client', 'account-number' => '12345', 'client.pem' => 'x', 'client-key.pem' => 'x',
            'client-key-password' => 'x'] as $name => $content) {
            file_put_contents($this->dir . '/' . $name, $content);
            chmod($this->dir . '/' . $name, 0600);
        }
    }

    protected function tearDown(): void {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        foreach ([$this->dir, dirname($this->dir), dirname($this->dir, 2), $this->root] as $d) {
            @rmdir($d);
        }
    }

    private function resolve(): array {
        return (new ScopedSicoobCredentials($this->root, 'https://auth.sicoob.com.br/token', 'https://api.sicoob.com.br/conta-corrente/v4'))
            ->resolve(1, 7, 'sicoob/space-1/account-7');
    }

    public function testPaymentOriginIsOptional(): void {
        $this->assertArrayNotHasKey('PAYMENT_ORIGIN_FILE', $this->resolve());
        file_put_contents($this->dir . '/payment-origin.json', '{}');
        chmod($this->dir . '/payment-origin.json', 0600);
        $this->assertSame($this->dir . '/payment-origin.json', $this->resolve()['PAYMENT_ORIGIN_FILE']);
    }

    public function testUnsafePaymentOriginFailsClosed(): void {
        file_put_contents($this->dir . '/payment-origin.json', '{}');
        chmod($this->dir . '/payment-origin.json', 0644);
        $this->expectExceptionObject(new RuntimeException('bank_secret_permissions_unsafe'));
        $this->resolve();
    }

    public function testLinkedPaymentOriginFailsClosed(): void {
        file_put_contents($this->root . '/elsewhere.json', '{}');
        symlink($this->root . '/elsewhere.json', $this->dir . '/payment-origin.json');
        try {
            $this->resolve();
            $this->fail('accepted a symlink');
        } catch (RuntimeException $e) {
            $this->assertSame('bank_secret_file_invalid', $e->getMessage());
        } finally {
            unlink($this->root . '/elsewhere.json');
        }
    }
}
