<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceSicoob\Tests\Unit\Provider;

use InvalidArgumentException;
use OCA\LibreFinanceSicoob\Provider\SicoobStatementMapper;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return array<string,array{0:mixed,1:?string}> */
    public static function complements(): array {
        return [
            'transfer sent' => ['FAV.: MARIA SYNTHETIC', 'MARIA SYNTHETIC'],
            'transfer sent by Pix' => ['FAV.: MARIA SYNTHETIC|@Transferência Pix|@Payer Coop|@11.222.333 0001-44|@', 'MARIA SYNTHETIC'],
            'transfer received' => ['REM.: JOSÉ SYNTHETIC|@Transferência Pix|@José Synthetic|@***.111.222-**|@Invoice 1', 'JOSÉ SYNTHETIC'],
            'Pix sent' => ['Pix enviado|@Maria Synthetic|@***.111.222-**|@', 'Maria Synthetic'],
            'Pix received' => ['Recebimento Pix|@Synthetic Company|@11.222.333 0001-44|@', 'Synthetic Company'],
            'TED' => ['SYNTHETIC PAYMENTS|@11.222.333 0001-44|@CODIGO TED: T1|@abc-1', 'SYNTHETIC PAYMENTS'],
            'Pix without a name' => ['Pagamento Pix|@***.111.222-**|@', null],
            'favored party left blank' => ['FAV.:|@Transferência Pix|@Payer Coop|@11.222.333 0001-44|@', null],
            'company named after Pix' => ['Pix enviado|@LOJA PIX|@11.222.333 0001-44|@', 'LOJA PIX'],
            'no name' => ['Some text', null],
            'absent' => [null, null],
            'not text' => [['x'], null],
        ];
    }

    #[DataProvider('complements')]
    public function testCounterpartyComesFromTheComplementaryText(mixed $text, ?string $expected): void {
        $r = (new SicoobStatementMapper())->map(['resultado' => ['transacoes' => [
            $this->row(['descInfComplementar' => $text])]]]);
        $this->assertSame([], $r['rejected']);
        $this->assertSame('Synthetic', $r['entries'][0]->description);
        $this->assertSame($expected, $r['entries'][0]->counterparty);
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
