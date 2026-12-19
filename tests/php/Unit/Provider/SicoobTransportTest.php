<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Provider\SicoobTransport;
use PHPUnit\Framework\TestCase;

final class SicoobTransportTest extends TestCase {
    public function testUnsetProxyMeansDirect(): void {
        $this->assertNull(SicoobTransport::proxyFrom(null));
        $this->assertNull(SicoobTransport::proxyFrom(''));
        $this->assertNull(SicoobTransport::proxyFrom('  '));
    }

    public function testPlainHttpProxyIsNormalized(): void {
        $this->assertSame('http://proxy.example.org:31280', SicoobTransport::proxyFrom('http://proxy.example.org:31280'));
        $this->assertSame('http://192.0.2.10:3128', SicoobTransport::proxyFrom(' http://192.0.2.10:3128/ '));
    }

    /** @return list<array{0:string}> */
    public static function invalidProxies(): array {
        return [['https://proxy.example.org:443'], ['socks5://proxy.example.org:1080'], ['http://proxy.example.org'],
            ['http://user:secret@proxy.example.org:3128'], ['http://proxy.example.org:3128/path'],
            ['http://proxy.example.org:3128?x=1'], ['proxy.example.org:3128'], ['http://pro_xy:3128']];
    }

    /** @dataProvider invalidProxies */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidProxies')]
    public function testAnythingElseFailsClosed(string $value): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bank_proxy_invalid');
        SicoobTransport::proxyFrom($value);
    }
}
