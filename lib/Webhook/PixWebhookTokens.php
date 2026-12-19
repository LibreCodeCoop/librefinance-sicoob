<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Webhook;

use OCA\LibreFinanceSicoob\AppInfo\Application;
use OCP\IAppConfig;
use OCP\Security\ISecureRandom;

/**
 * Secret URL tokens of the Pix webhook, one per bank connection. Only the
 * SHA-256 of a token is stored; the token itself is shown once, when issued.
 * A token identifies the connection whose recent statement days are re-read:
 * the notification body is never trusted.
 */
final class PixWebhookTokens {
    public const KEY = 'pix_webhooks';
    /** Separate store for the boleto payment webhook, so each URL is issued and revoked on its own. */
    public const BOLETO_KEY = 'boleto_webhooks';
    public const LENGTH = 48;

    public function __construct(private IAppConfig $config, private ISecureRandom $random, private string $key = self::KEY) {
    }

    /** Tokens of the boleto payment webhook (same rules, own store). */
    public function forBoleto(): self {
        return new self($this->config, $this->random, self::BOLETO_KEY);
    }

    /** @return array{space:int,connection:int}|null */
    public function resolve(string $token): ?array {
        return self::find($this->entries(), $token);
    }

    public function issue(int $spaceId, int $connectionId): string {
        $token = $this->random->generate(self::LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);
        $this->save(self::withToken($this->entries(), $spaceId, $connectionId, $token));
        return $token;
    }

    public function revoke(int $spaceId, int $connectionId): bool {
        $entries = $this->entries();
        $kept = self::without($entries, $spaceId, $connectionId);
        $this->save($kept);
        return count($kept) !== count($entries);
    }

    /** @return list<array{hash:string,space:int,connection:int}> */
    private function entries(): array {
        return self::decode($this->config->getValueString(Application::APP_ID, $this->key, '[]', lazy: true));
    }

    /** @param list<array{hash:string,space:int,connection:int}> $entries */
    private function save(array $entries): void {
        $this->config->setValueString(Application::APP_ID, $this->key, json_encode($entries, JSON_THROW_ON_ERROR), lazy: true);
    }

    public static function wellFormed(string $token): bool {
        return preg_match('/\A[A-Za-z0-9]{' . self::LENGTH . '}\z/D', $token) === 1;
    }

    /**
     * @param list<array{hash:string,space:int,connection:int}> $entries
     * @return array{space:int,connection:int}|null
     */
    public static function find(array $entries, string $token): ?array {
        if (!self::wellFormed($token)) {
            return null;
        }
        $hash = hash('sha256', $token);
        $found = null;
        foreach ($entries as $entry) {
            // Compare every entry in constant time; no early exit on a match.
            if (hash_equals($entry['hash'], $hash)) {
                $found = ['space' => $entry['space'], 'connection' => $entry['connection']];
            }
        }
        return $found;
    }

    /**
     * One token per connection: issuing again replaces (rotates) the old one.
     * @param list<array{hash:string,space:int,connection:int}> $entries
     * @return list<array{hash:string,space:int,connection:int}>
     */
    public static function withToken(array $entries, int $spaceId, int $connectionId, string $token): array {
        if ($spaceId < 1 || $connectionId < 1 || !self::wellFormed($token)) {
            throw new \InvalidArgumentException('pix_webhook_token_invalid');
        }
        $entries = self::without($entries, $spaceId, $connectionId);
        $entries[] = ['hash' => hash('sha256', $token), 'space' => $spaceId, 'connection' => $connectionId];
        return $entries;
    }

    /**
     * @param list<array{hash:string,space:int,connection:int}> $entries
     * @return list<array{hash:string,space:int,connection:int}>
     */
    public static function without(array $entries, int $spaceId, int $connectionId): array {
        return array_values(array_filter($entries,
            static fn (array $e): bool => !($e['space'] === $spaceId && $e['connection'] === $connectionId)));
    }

    /** @return list<array{hash:string,space:int,connection:int}> */
    public static function decode(string $json): array {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [];
        }
        $out = [];
        foreach ($data as $e) {
            if (is_array($e) && is_string($e['hash'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/D', $e['hash']) === 1
                && is_int($e['space'] ?? null) && is_int($e['connection'] ?? null)) {
                $out[] = ['hash' => $e['hash'], 'space' => $e['space'], 'connection' => $e['connection']];
            }
        }
        return $out;
    }
}
