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

/** Synthetic secret files in a temporary directory: no real credentials. */
final class ScopedSicoobCredentialsTest extends TestCase {
    private string $root;

    protected function setUp(): void {
        $this->root = sys_get_temp_dir() . '/lfsicoob-' . bin2hex(random_bytes(6));
        $dir = $this->root . '/sicoob/space-1/account-7';
        mkdir($dir, 0700, true);
        foreach (['client-id' => 'synthetic-client', 'account-number' => '12345', 'client.pem' => 'x', 'client-key.pem' => 'x',
            'client-key-password' => 'x'] as $name => $value) {
            file_put_contents("$dir/$name", $value . "\n");
            chmod("$dir/$name", 0600);
        }
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function resolve(): array {
        return (new ScopedSicoobCredentials($this->root, 'https://auth.sicoob.com.br/token', 'https://api.sicoob.com.br/conta-corrente/v4'))
            ->resolve(1, 7, 'sicoob/space-1/account-7');
    }

    private function put(string $name, string $value, int $mode = 0600): void {
        $path = $this->root . '/sicoob/space-1/account-7/' . $name;
        file_put_contents($path, $value . "\n");
        chmod($path, $mode);
    }

    public function testChargeSettingsAreOptional(): void {
        $config = $this->resolve();
        $this->assertArrayNotHasKey('PIX_KEY', $config);
        $this->assertArrayNotHasKey('BOLETO_CLIENT_NUMBER', $config);
        $this->put('pix-key', '00000000-0000-4000-8000-000000000001');
        $this->put('boleto-client-number', '123456');
        $config = $this->resolve();
        $this->assertSame('00000000-0000-4000-8000-000000000001', $config['PIX_KEY']);
        $this->assertSame('123456', $config['BOLETO_CLIENT_NUMBER']);
    }

    public function testChargeSettingsFailClosed(): void {
        foreach ([['pix-key', 'not a key', 0600, 'bank_charge_setting_invalid'],
            ['boleto-client-number', '12-34', 0600, 'bank_charge_setting_invalid'],
            ['pix-key', 'key@example.test', 0644, 'bank_secret_permissions_unsafe']] as [$name, $value, $mode, $code]) {
            $this->setUp();
            $this->put($name, $value, $mode);
            try {
                $this->resolve();
                $this->fail('accepted ' . $name);
            } catch (RuntimeException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    public function testPixKeyFormats(): void {
        foreach (['00000000-0000-4000-8000-000000000001', 'ops@example.test', '+5521999999999', '11144477735', '11222333000181'] as $ok) {
            $this->assertTrue(ScopedSicoobCredentials::isPixKey($ok), $ok);
        }
        foreach (['', 'C32B9CC0-0000-4000-8000-000000000001', '21999999999x', '+55', 'a b@example.test'] as $bad) {
            $this->assertFalse(ScopedSicoobCredentials::isPixKey($bad), $bad);
        }
    }

    public function testPaymentOriginIsOptional(): void {
        $this->assertArrayNotHasKey('PAYMENT_ORIGIN_FILE', $this->resolve());
        $this->put('payment-origin.json', '{}');
        $this->assertSame($this->root . '/sicoob/space-1/account-7/payment-origin.json', $this->resolve()['PAYMENT_ORIGIN_FILE']);
    }

    public function testUnsafePaymentOriginFailsClosed(): void {
        $this->put('payment-origin.json', '{}', 0644);
        $this->expectExceptionObject(new RuntimeException('bank_secret_permissions_unsafe'));
        $this->resolve();
    }

    public function testLinkedPaymentOriginFailsClosed(): void {
        file_put_contents($this->root . '/elsewhere.json', '{}');
        chmod($this->root . '/elsewhere.json', 0600);
        symlink($this->root . '/elsewhere.json', $this->root . '/sicoob/space-1/account-7/payment-origin.json');
        try {
            $this->resolve();
            $this->fail('accepted a symlink');
        } catch (RuntimeException $e) {
            $this->assertSame('bank_secret_file_invalid', $e->getMessage());
        }
    }
}
