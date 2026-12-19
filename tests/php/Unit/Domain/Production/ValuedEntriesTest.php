<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ImportErrors;
use OCA\LibreFinanceCooperativeProduction\Domain\Production\ValuedEntries;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Validation of posted valued production entries (synthetic keys and amounts). */
final class ValuedEntriesTest extends TestCase {
	/** @return array<string, mixed> */
	public static function entry(array $override = []): array {
		return array_replace(['externalKey' => 'shift-0001', 'memberId' => 1, 'contactId' => 40,
			'contractRef' => 'contract A', 'units' => '12.000', 'unitsKind' => 'hours', 'amountCents' => 36000,
			'evidenceRef' => 'schedule:2026-03:0001'], $override);
	}

	public function testNormalizesValidEntries(): void {
		$parsed = ValuedEntries::parse('source-app', [self::entry(),
			['externalKey' => 'shift-0002', 'memberId' => 2, 'contactId' => 41, 'units' => '1', 'unitsKind' => 'shifts',
				'amountCents' => 0]]);
		self::assertSame('source-app', $parsed['source']);
		self::assertSame(['externalKey' => 'shift-0001', 'memberId' => 1, 'contactId' => 40, 'contractRef' => 'contract A',
			'units' => '12', 'unitsKind' => 'hours', 'amountCents' => 36000, 'evidenceRef' => 'schedule:2026-03:0001'],
			$parsed['entries'][0]);
		self::assertNull($parsed['entries'][1]['contractRef']);
		self::assertNull($parsed['entries'][1]['evidenceRef']);
		self::assertSame(0, $parsed['entries'][1]['amountCents']);
	}

	/** @return iterable<string, array{0: mixed, 1: mixed, 2: string}> */
	public static function invalidRequests(): iterable {
		yield 'source uppercase' => ['Source', [self::entry()], 'invalid_source'];
		yield 'source empty' => ['', [self::entry()], 'invalid_source'];
		yield 'source too long' => [str_repeat('a', 33), [self::entry()], 'invalid_source'];
		yield 'source not a string' => [7, [self::entry()], 'invalid_source'];
		yield 'no entries' => ['app', [], 'entries_required'];
		yield 'entries not a list' => ['app', ['a' => self::entry()], 'entries_required'];
		yield 'too many entries' => ['app', array_fill(0, ValuedEntries::MAX_ENTRIES + 1, []), 'too_many_entries'];
	}

	#[DataProvider('invalidRequests')]
	public function testRefusesInvalidRequests(mixed $source, mixed $entries, string $code): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage($code);
		ValuedEntries::parse($source, $entries);
	}

	public function testRefusesOversizedPayload(): void {
		$big = array_fill(0, 2000, self::entry(['evidenceRef' => str_repeat('x', 120), 'contractRef' => str_repeat('y', 80)]));
		foreach ($big as $i => $e) {
			$big[$i]['externalKey'] = str_repeat('k', 120) . sprintf('%08d', $i);
		}
		$big = array_merge($big, $big, $big, $big, $big, $big, $big, $big, $big, $big);
		$this->expectExceptionMessage('payload_too_large');
		ValuedEntries::parse('app', array_slice(array_merge($big, $big), 0, ValuedEntries::MAX_ENTRIES));
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: string, 2: string}> */
	public static function invalidEntries(): iterable {
		yield 'key with space' => [['externalKey' => 'a b'], 'externalKey', 'invalid_external_key'];
		yield 'key too long' => [['externalKey' => str_repeat('k', 129)], 'externalKey', 'invalid_external_key'];
		yield 'key missing' => [['externalKey' => null], 'externalKey', 'invalid_external_key'];
		yield 'member zero' => [['memberId' => 0], 'memberId', 'invalid_member_id'];
		yield 'member string' => [['memberId' => '1'], 'memberId', 'invalid_member_id'];
		yield 'contact negative' => [['contactId' => -4], 'contactId', 'invalid_contact_id'];
		yield 'contract too long' => [['contractRef' => str_repeat('c', 81)], 'contractRef', 'invalid_contract_ref'];
		yield 'contract empty' => [['contractRef' => ''], 'contractRef', 'invalid_contract_ref'];
		yield 'contract control char' => [['contractRef' => "a\nb"], 'contractRef', 'invalid_contract_ref'];
		yield 'evidence too long' => [['evidenceRef' => str_repeat('e', 121)], 'evidenceRef', 'invalid_evidence_ref'];
		yield 'units number' => [['units' => 12], 'units', 'invalid_units'];
		yield 'units negative' => [['units' => '-1'], 'units', 'invalid_units'];
		yield 'units comma' => [['units' => '1,5'], 'units', 'invalid_units'];
		yield 'units precision' => [['units' => '1.1234567'], 'units', 'invalid_units'];
		yield 'units kind' => [['unitsKind' => 'days'], 'unitsKind', 'invalid_units_kind'];
		yield 'amount negative' => [['amountCents' => -1], 'amountCents', 'invalid_amount'];
		yield 'amount float' => [['amountCents' => 10.5], 'amountCents', 'invalid_amount'];
		yield 'amount string' => [['amountCents' => '100'], 'amountCents', 'invalid_amount'];
		yield 'amount too large' => [['amountCents' => ValuedEntries::MAX_AMOUNT_CENTS + 1], 'amountCents', 'invalid_amount'];
		yield 'unknown field' => [['amount' => 1], 'amount', 'unknown_field'];
	}

	/** @param array<string, mixed> $override */
	#[DataProvider('invalidEntries')]
	public function testRefusesTheWholeBatchOnAnInvalidEntry(array $override, string $column, string $code): void {
		try {
			ValuedEntries::parse('app', [self::entry(['externalKey' => 'ok-1']), self::entry($override)]);
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame('invalid_import', $e->getMessage());
			self::assertSame([['row' => 2, 'column' => $column, 'code' => $code]], $e->errors);
		}
	}

	public function testDuplicateKeysAndNonObjects(): void {
		try {
			ValuedEntries::parse('app', [self::entry(), 'x', self::entry()]);
			self::fail('expected invalid_import');
		} catch (ImportErrors $e) {
			self::assertSame([['row' => 2, 'column' => null, 'code' => 'invalid_entry'],
				['row' => 3, 'column' => 'externalKey', 'code' => 'duplicate_external_key', 'reference' => '1']], $e->errors);
		}
	}

	public function testContentIgnoresTheKey(): void {
		$a = ValuedEntries::parse('app', [self::entry()])['entries'][0];
		$b = ValuedEntries::parse('app', [self::entry(['externalKey' => 'other', 'units' => '12.0'])])['entries'][0];
		self::assertSame(ValuedEntries::content($a), ValuedEntries::content($b));
		$c = ValuedEntries::parse('app', [self::entry(['amountCents' => 36001])])['entries'][0];
		self::assertNotSame(ValuedEntries::content($a), ValuedEntries::content($c));
	}
}
