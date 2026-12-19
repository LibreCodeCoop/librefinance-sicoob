<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Webhook;

use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Webhook\PixWebhookTokens;
use PHPUnit\Framework\TestCase;

final class PixWebhookTokensTest extends TestCase {
    private const A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const B = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB';

    public function testIssuedTokenResolvesToItsConnectionOnly(): void {
        $entries = PixWebhookTokens::withToken([], 1, 20, self::A);
        $entries = PixWebhookTokens::withToken($entries, 2, 7, self::B);
        $this->assertSame(['space' => 1, 'connection' => 20], PixWebhookTokens::find($entries, self::A));
        $this->assertSame(['space' => 2, 'connection' => 7], PixWebhookTokens::find($entries, self::B));
        $this->assertNull(PixWebhookTokens::find($entries, str_repeat('c', 48)));
    }

    public function testOnlyTheHashIsStored(): void {
        $json = json_encode(PixWebhookTokens::withToken([], 1, 20, self::A));
        $this->assertStringNotContainsString(self::A, (string)$json);
        $this->assertStringContainsString(hash('sha256', self::A), (string)$json);
    }

    public function testIssuingAgainRotatesTheToken(): void {
        $entries = PixWebhookTokens::withToken([], 1, 20, self::A);
        $entries = PixWebhookTokens::withToken($entries, 1, 20, self::B);
        $this->assertCount(1, $entries);
        $this->assertNull(PixWebhookTokens::find($entries, self::A));
        $this->assertSame(['space' => 1, 'connection' => 20], PixWebhookTokens::find($entries, self::B));
    }

    public function testRevokeRemovesOnlyThatConnection(): void {
        $entries = PixWebhookTokens::withToken(PixWebhookTokens::withToken([], 1, 20, self::A), 2, 7, self::B);
        $entries = PixWebhookTokens::without($entries, 1, 20);
        $this->assertNull(PixWebhookTokens::find($entries, self::A));
        $this->assertNotNull(PixWebhookTokens::find($entries, self::B));
    }

    /** @return list<array{0:string}> */
    public static function malformedTokens(): array {
        return [[''], [substr(self::A, 1)], [self::A . 'a'], [str_repeat('a', 47) . '-'], [str_repeat('a', 47) . "\n"]];
    }

    /** @dataProvider malformedTokens */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedTokens')]
    public function testMalformedTokensNeverResolve(string $token): void {
        $entries = PixWebhookTokens::withToken([], 1, 20, self::A);
        $this->assertNull(PixWebhookTokens::find($entries, $token));
    }

    public function testMalformedTokensAndIdsAreNotIssued(): void {
        $this->expectException(InvalidArgumentException::class);
        PixWebhookTokens::withToken([], 0, 20, self::A);
    }

    public function testDecodeDropsAnythingUnexpected(): void {
        $good = ['hash' => hash('sha256', self::A), 'space' => 1, 'connection' => 20];
        $json = json_encode([$good, ['hash' => 'x', 'space' => 1, 'connection' => 2], ['space' => '1'], 'junk']);
        $this->assertSame([$good], PixWebhookTokens::decode((string)$json));
        $this->assertSame([], PixWebhookTokens::decode('not json'));
    }
}
