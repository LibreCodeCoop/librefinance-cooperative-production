<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\HoursCsvParser;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Member\TaxIdTest;
use PHPUnit\Framework\TestCase;

/** Synthetic members and customers only. */
final class HoursCsvParserTest extends TestCase {
	/** @return list<array{row: int, column: ?string, code: string}> */
	private static function errors(string $csv, string $competence = '2026-03'): array {
		try {
			HoursCsvParser::parse($csv, $competence);
		} catch (ImportErrors $e) {
			return array_map(static fn (array $x): array => [$x['row'], $x['column'], $x['code']], $e->errors);
		}
		self::fail('expected ImportErrors');
	}

	public function testMemberIdContactIdDateSeconds(): void {
		$rows = HoursCsvParser::parse("member_id,customer_contact_id,date,seconds\n7,12,2026-03-02,3600\n\n8,12,2026-03-31,60\n", '2026-03');
		self::assertSame([
			['row' => 2, 'memberId' => 7, 'memberTaxId' => null, 'contactId' => 12, 'customerRef' => null, 'seconds' => 3600],
			['row' => 4, 'memberId' => 8, 'memberTaxId' => null, 'contactId' => 12, 'customerRef' => null, 'seconds' => 60],
		], $rows);
	}

	public function testSemicolonBomTaxIdRefCompetenceDuration(): void {
		$cpf = TaxIdTest::syntheticCpf(3);
		$formatted = substr($cpf, 0, 3) . '.' . substr($cpf, 3, 3) . '.' . substr($cpf, 6, 3) . '-' . substr($cpf, 9);
		$csv = "\xEF\xBB\xBFMember_Tax_Id;Customer_Ref;Competence;Duration\r\n"
			. "$formatted;\"ACME; Synthetic\";2026-03;7:30\r\n";
		self::assertSame([
			['row' => 2, 'memberId' => null, 'memberTaxId' => $cpf, 'contactId' => null,
				'customerRef' => 'ACME; Synthetic', 'seconds' => 27000],
		], HoursCsvParser::parse($csv, '2026-03'));
	}

	public function testTabDelimiter(): void {
		$rows = HoursCsvParser::parse("member_id\tcustomer_ref\tdate\tduration\n1\tX\t2026-03-10\t0:45:30\n", '2026-03');
		self::assertSame(2730, $rows[0]['seconds']);
	}

	public function testHeaderErrors(): void {
		self::assertSame([
			[1, 'hours', 'unknown_column'],
			[1, 'customer_contact_id', 'missing_column'],
			[1, 'competence', 'ambiguous_column'],
			[1, 'seconds', 'missing_column'],
		], self::errors("member_id,hours,date,competence\n1,2,2026-03-01,2026-03\n"));
		self::assertSame([[1, 'member_id', 'duplicate_column']],
			self::errors("member_id,member_id,customer_ref,date,seconds\n"));
		self::assertSame([[1, null, 'missing_header']], self::errors(''));
		self::assertSame([[1, null, 'missing_header']], self::errors("\n\n"));
	}

	public function testRowErrorsAreNumberedAndAllReported(): void {
		$csv = "member_tax_id,customer_contact_id,date,seconds\n"
			. TaxIdTest::syntheticCpf(1) . ",5,2026-03-01,60\n"   // 2 ok
			. "12345678900,0,2026-02-28,-1\n"                    // 3 four errors
			. "1,2,3\n"                                          // 4 column count
			. TaxIdTest::syntheticCnpj(2) . ",5,2026-03-32,1.5\n"; // 5
		self::assertSame([
			[3, 'member_tax_id', 'invalid_tax_id'],
			[3, 'customer_contact_id', 'invalid_contact_id'],
			[3, 'date', 'outside_competence'],
			[3, 'seconds', 'invalid_seconds'],
			[4, null, 'column_count'],
			[5, 'date', 'invalid_date'],
			[5, 'seconds', 'invalid_seconds'],
		], self::errors($csv));
	}

	public function testCompetenceColumnMustMatch(): void {
		self::assertSame([[2, 'competence', 'outside_competence'], [3, 'competence', 'invalid_competence'],
			[4, 'duration', 'invalid_duration'], [5, 'customer_ref', 'invalid_customer_ref']],
			self::errors("member_id,customer_ref,competence,duration\n1,A,2026-04,1:00\n1,A,2026-3,1:00\n1,A,2026-03,1:75\n1,,2026-03,1:00\n"));
	}

	public function testInvalidEncodingAndSize(): void {
		self::assertSame([[0, null, 'invalid_encoding']], self::errors("member_id,customer_ref,date,seconds\n1,\xC3\x28,2026-03-01,1\n"));
		self::assertSame([[0, null, 'file_too_large']], self::errors(str_repeat('a', HoursCsvParser::MAX_BYTES + 1)));
	}

	public function testErrorsAreCapped(): void {
		$csv = "member_id,customer_ref,date,seconds\n" . str_repeat("x,A,2026-03-01,1\n", 300);
		self::assertCount(ImportErrors::MAX, self::errors($csv));
	}
}
