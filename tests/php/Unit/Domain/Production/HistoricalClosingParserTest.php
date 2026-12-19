<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\HistoricalClosingParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Historical closings format (docs/HISTORICAL-CLOSINGS.md), synthetic values only. */
final class HistoricalClosingParserTest extends TestCase {
	private const CPF = '12345678909';

	/** @return iterable<string, array{0: string, 1: ?int}> */
	public static function money(): iterable {
		yield 'integer' => ['1234', 123400];
		yield 'dot decimal' => ['1234.5', 123450];
		yield 'comma decimal' => ['1234,56', 123456];
		yield 'brazilian thousands' => ['1.234,56', 123456];
		yield 'english thousands' => ['1,234.56', 123456];
		yield 'millions' => ['1.234.567,89', 123456789];
		yield 'negative' => ['-10,00', -1000];
		yield 'ambiguous thousands' => ['1.234', null];
		yield 'three decimals' => ['1,234', null];
		yield 'bad grouping' => ['12.34,56', null];
		yield 'currency sign' => ['R$ 10', null];
		yield 'empty decimals' => ['10.', null];
		yield 'two decimal marks' => ['1.2.3', null];
	}

	#[DataProvider('money')]
	public function testMoney(string $value, ?int $cents): void {
		self::assertSame($cents, HistoricalClosingParser::money($value));
	}

	public function testHours(): void {
		self::assertSame(576000, HistoricalClosingParser::seconds('160'));
		self::assertSame(577800, HistoricalClosingParser::seconds('160,5'));
		self::assertSame(577800, HistoricalClosingParser::seconds('160:30'));
		self::assertSame(577815, HistoricalClosingParser::seconds('160:30:15'));
		self::assertSame(1200, HistoricalClosingParser::seconds('0.333334'));
		self::assertNull(HistoricalClosingParser::seconds('1:60'));
		self::assertNull(HistoricalClosingParser::seconds('-1'));
	}

	public function testCoopNaMaoCsv(): void {
		$csv = "\xEF\xBB\xBFCompetência;Cooperado;Plantões;Horas;Produção;Descontos;Líquido;Repasse\n"
			. "2025-03;123.456.789-09;4;48;1.200,00;200,00;1.000,00;950,00\n"
			. "2025-03;7;;12,5;300,00;0,00;300,00;300,00\n"
			. "\n"
			. "2025-02;" . self::CPF . ";2;24;600;100;500;\n";
		$closings = HistoricalClosingParser::fromCsv($csv, null, null);
		self::assertSame(['2025-02', '2025-03'], array_column($closings, 'competence'));
		self::assertSame(['2025-02', '2025-03'], array_column($closings, 'externalKey'));
		self::assertSame(['row' => 2, 'memberId' => null, 'taxId' => self::CPF, 'seconds' => 48 * 3600, 'shifts' => 4,
			'production' => 120000, 'discounts' => 20000, 'net' => 100000, 'transfer' => 95000, 'inss' => null, 'irpf' => null,
			'capital' => null, 'frra' => null], $closings[1]['members'][0]);
		self::assertSame(7, $closings[1]['members'][1]['memberId']);
		self::assertNull($closings[1]['members'][1]['shifts']);
		self::assertNull($closings[0]['members'][0]['transfer']);
	}

	public function testCapitalIsThePartOfTheDiscountsRetainedAsCotaParte(): void {
		foreach (['Cota parte', 'COTA-PARTE', 'Capital', ' capital '] as $header) {
			$closings = HistoricalClosingParser::fromCsv("Cooperado;Horas;Produção;Descontos;Líquido;$header\n"
				. "7;10;1.200,00;200,00;1.000,00;50,00\n7;10;300;0;300;\n", '2025-03', null);
			self::assertSame([5000, null], array_column($closings[0]['members'], 'capital'), $header);
			// Production, discounts and net are unchanged.
			self::assertSame([120000, 20000, 100000], [$closings[0]['members'][0]['production'],
				$closings[0]['members'][0]['discounts'], $closings[0]['members'][0]['net']]);
		}
		$json = HistoricalClosingParser::fromJson([['competence' => '2025-03', 'totals' => ['capital' => '50'],
			'members' => [['memberId' => 7, 'hours' => '1', 'production' => '1200', 'net' => '1000', 'capital' => '50.00'],
				['memberId' => 8, 'hours' => '1', 'production' => '10', 'net' => '10', 'capital' => 0]]]]);
		self::assertSame([5000, 0], array_column($json[0]['members'], 'capital'));
		// Equal to the discounts is accepted; above them or negative is refused.
		self::assertSame(20000, HistoricalClosingParser::fromJson([['competence' => '2025-03', 'members' => [
			['memberId' => 7, 'hours' => '1', 'production' => '1200', 'net' => '1000', 'capital' => '200']]]])[0]['members'][0]['capital']);
		try {
			HistoricalClosingParser::fromCsv("Cooperado;Horas;Produção;Descontos;Líquido;Cota parte\n"
				. "7;1;100;10;90;10,01\n8;1;100;10;90;-1\n9;1;100;;100;1\n10;1;100;10;90;x\n", '2025-03', null);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame(['2:capital:capital_above_discounts', '3:capital:negative_capital',
				'4:capital:capital_above_discounts', '5:capital:invalid_amount'],
				array_map(static fn (array $x): string => $x['row'] . ':' . $x['column'] . ':' . $x['code'], $e->errors));
		}
		try {
			HistoricalClosingParser::fromCsv("Cooperado;Horas;Produção;Líquido;Capital;Cota parte\n", '2025-03', null);
			self::fail('expected duplicate_column');
		} catch (ImportErrors $e) {
			self::assertSame('duplicate_column', $e->errors[0]['code']);
		}
	}

	public function testFrraIsTheReserveTheClosingRetained(): void {
		$closings = HistoricalClosingParser::fromCsv("Cooperado;Horas;Produção;Descontos;Líquido;FRRA\n"
			. "7;10;1.200,00;300,00;900,00;100,00\n8;10;300;0;300;\n", '2025-03', null);
		self::assertSame([10000, null], array_column($closings[0]['members'], 'frra'));
		self::assertSame([120000, 30000, 90000], [$closings[0]['members'][0]['production'],
			$closings[0]['members'][0]['discounts'], $closings[0]['members'][0]['net']]);
		$json = HistoricalClosingParser::fromJson([['competence' => '2025-03', 'totals' => ['frra' => '100'],
			'members' => [['memberId' => 7, 'hours' => '1', 'production' => '1200', 'net' => '900', 'frra' => '100.00'],
				['memberId' => 8, 'hours' => '1', 'production' => '10', 'net' => '10', 'frra' => 0]]]]);
		self::assertSame([10000, 0], array_column($json[0]['members'], 'frra'));
		try {
			HistoricalClosingParser::fromCsv("Cooperado;Horas;Produção;Descontos;Líquido;FRRA\n"
				. "7;1;100;10;90;10,01\n8;1;100;10;90;-1\n9;1;100;10;90;x\n", '2025-03', null);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame(['2:frra:frra_above_discounts', '3:frra:negative_frra', '4:frra:invalid_amount'],
				array_map(static fn (array $x): string => $x['row'] . ':' . $x['column'] . ':' . $x['code'], $e->errors));
		}
	}

	public function testCsvWithoutCompetenceColumnUsesTheParameter(): void {
		$closings = HistoricalClosingParser::fromCsv("cooperado,horas,producao,liquido\n7,10,100.00,90.00\n", '2025-01', 'batch-1');
		self::assertSame('2025-01', $closings[0]['competence']);
		self::assertSame('batch-1', $closings[0]['externalKey']);
		self::assertSame(1000, $closings[0]['members'][0]['discounts']);
	}

	public function testCsvErrorsRefuseTheWholeFile(): void {
		try {
			HistoricalClosingParser::fromCsv("Competência;Cooperado;Horas;Produção;Descontos;Líquido\n"
				. "2025-03;12345678900;1;10;1;9\n2025-13;7;1;10;1;9\n2025-03;7;x;10;2;9\n", null, null);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			$codes = array_map(static fn (array $x): string => $x['row'] . ':' . $x['code'], $e->errors);
			self::assertSame(['2:invalid_tax_id', '3:invalid_competence', '4:invalid_hours', '4:inconsistent_net'], $codes);
		}
	}

	public function testMissingColumnAndUnknownColumn(): void {
		foreach (["Cooperado;Horas;Produção\n7;1;1\n" => 'missing_column', "Cooperado;Horas;Produção;Líquido;Nome\n" => 'unknown_column'] as $csv => $code) {
			try {
				HistoricalClosingParser::fromCsv($csv, '2025-01', null);
				self::fail('expected ' . $code);
			} catch (ImportErrors $e) {
				self::assertSame($code, $e->errors[0]['code']);
			}
		}
	}

	public function testJsonClosingsWithTotals(): void {
		$closings = HistoricalClosingParser::fromJson([[
			'competence' => '2025-03', 'externalKey' => 'cnm:2025-03',
			'totals' => ['production' => '1500.00', 'net' => '1300.00'],
			'members' => [
				['taxId' => self::CPF, 'hours' => '48', 'shifts' => 4, 'production' => '1200.00', 'discounts' => '200.00',
					'net' => '1000.00', 'transfer' => '950.00', 'inss' => '132.00', 'irpf' => '0'],
				['memberId' => 7, 'hours' => 12.5, 'production' => 300, 'net' => '300'],
			],
		]]);
		self::assertSame('cnm:2025-03', $closings[0]['externalKey']);
		self::assertSame(13200, $closings[0]['members'][0]['inss']);
		self::assertSame(45000, $closings[0]['members'][1]['seconds']);
		self::assertSame(0, $closings[0]['members'][1]['discounts']);
	}

	public function testJsonTotalsMustMatch(): void {
		$this->expectException(ImportErrors::class);
		HistoricalClosingParser::fromJson([['competence' => '2025-03', 'totals' => ['net' => '1.00'],
			'members' => [['memberId' => 7, 'hours' => '1', 'production' => '2', 'net' => '2']]]]);
	}

	public function testJsonDuplicateCompetence(): void {
		$closing = ['competence' => '2025-03', 'members' => [['memberId' => 7, 'hours' => '1', 'production' => '2', 'net' => '2']]];
		try {
			HistoricalClosingParser::fromJson([$closing, $closing]);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame('duplicate_competence', $e->errors[0]['code']);
		}
	}

	public function testJsonBooleansAreNeverMoneyNorHours(): void {
		try {
			HistoricalClosingParser::fromJson([['competence' => '2025-03', 'totals' => ['net' => true],
				'members' => [['memberId' => 1, 'hours' => true, 'production' => true, 'net' => false]]]]);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame(['1:hours:invalid_hours', '1:production:invalid_amount', '1:net:invalid_amount',
				'0:totals.net:invalid_total'], array_map(static fn (array $x): string => $x['row'] . ':' . $x['column'] . ':'
					. $x['code'], $e->errors));
		}
		$ok = HistoricalClosingParser::fromJson([['competence' => '2025-03',
			'members' => [['memberId' => 1, 'hours' => 10.5, 'production' => 100, 'net' => '90,50']]]]);
		self::assertSame([37800, 10000, 9050, 950], [$ok[0]['members'][0]['seconds'], $ok[0]['members'][0]['production'],
			$ok[0]['members'][0]['net'], $ok[0]['members'][0]['discounts']]);
		self::assertSame([], $ok[0]['appropriations']);
	}

	public function testJsonAppropriations(): void {
		$member = ['memberId' => 1, 'hours' => '1', 'production' => '10', 'net' => '10'];
		$closings = HistoricalClosingParser::fromJson([['competence' => '2025-03', 'members' => [$member],
			'appropriations' => [['eventKey' => 'journal:9', 'cents' => 500], ['documentId' => 4, 'cents' => 12000]]]]);
		self::assertSame([['identity' => 'document:4', 'documentId' => 4, 'cents' => 12000],
			['identity' => 'event:journal:9', 'documentId' => null, 'cents' => 500]], $closings[0]['appropriations']);
		try {
			HistoricalClosingParser::fromJson([['competence' => '2025-03', 'members' => [$member], 'appropriations' => [
				['documentId' => 4, 'cents' => 1], ['documentId' => 4, 'cents' => 2], ['documentId' => 5, 'cents' => '3'],
				['documentId' => 5, 'cents' => true], ['eventKey' => 'bank:1', 'cents' => 1],
				['documentId' => 6, 'eventKey' => 'journal:1', 'cents' => 1], ['documentId' => 7, 'cents' => 0],
				// Only standalone journals have an event identity: payments are appropriated by their document.
				['eventKey' => 'alloc:1', 'cents' => 1], ['eventKey' => 'hist:1', 'cents' => 1],
			]]]);
			self::fail('expected errors');
		} catch (ImportErrors $e) {
			self::assertSame(['2:duplicate_appropriation', '3:invalid_amount', '4:invalid_amount', '5:invalid_appropriation',
				'6:invalid_appropriation', '7:invalid_amount', '8:invalid_appropriation', '9:invalid_appropriation'],
				array_map(static fn (array $x): string => $x['row'] . ':' . $x['code'], $e->errors));
		}
		$this->expectException(ImportErrors::class);
		HistoricalClosingParser::fromJson([['competence' => '2025-03', 'members' => [$member], 'appropriations' => 'all']]);
	}
}
