<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Provider\SicoobStatementMapper;
use PHPUnit\Framework\TestCase;

final class SicoobStatementMapperTest extends TestCase {
    protected function setUp(): void {
        if (!class_exists(\OCA\LibreFinance\Domain\Banking\Providers\BankStatementEntry::class)) {
            $this->markTestSkipped('Pinned LibreFinance core classes are not loaded.');
        }
    }

    private function row(array $o = []): array {
        return $o + ['transactionId' => 'x1', 'data' => '2026-02-28', 'tipo' => 'D',
            'valor' => '1.000,01', 'descricao' => 'Synthetic'];
    }

    public function testMapsDirectionAndExactMinorUnits(): void {
        $r = (new SicoobStatementMapper())->map(['resultado' => ['transacoes' => [
            $this->row(), $this->row(['transactionId' => 'x2', 'tipo' => 'C', 'valor' => '0,10'])]]]);
        $this->assertSame([], $r['rejected']);
        $this->assertSame(-100001, $r['entries'][0]->amountMinor);
        $this->assertSame(10, $r['entries'][1]->amountMinor);
        $this->assertSame('2026-02-28', $r['entries'][0]->date);
    }

    public function testMalformedAndDuplicateRowsAreRejected(): void {
        $r = (new SicoobStatementMapper())->map(['resultado' => ['transacoes' => [
            $this->row(), $this->row(), $this->row(['transactionId' => 'x3', 'valor' => '1.5']),
            $this->row(['transactionId' => 'x4', 'data' => '2026-02-30'])]]]);
        $this->assertCount(1, $r['entries']);
        $this->assertSame(['duplicate_bank_id_in_response', 'invalid_amount', 'invalid_date'],
            array_column($r['rejected'], 'reason'));
    }

    public function testNulByteInDateIsRejectedNotThrown(): void {
        $r = (new SicoobStatementMapper())->map(['resultado' => ['transacoes' => [
            $this->row(['data' => "2026-02-28\0"]), $this->row(['transactionId' => 'x2'])]]]);
        $this->assertCount(1, $r['entries']);
        $this->assertSame([['index' => 0, 'reason' => 'invalid_date']], $r['rejected']);
    }

    public function testMissingListThrows(): void {
        $this->expectException(InvalidArgumentException::class);
        (new SicoobStatementMapper())->map(['resultado' => []]);
    }
}
