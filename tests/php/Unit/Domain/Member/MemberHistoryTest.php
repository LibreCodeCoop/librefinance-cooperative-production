<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Member;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\Competence;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\MemberHistory;
use OCA\LibreFinanceCooperativeProduction\Domain\Member\MemberTerms;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MemberHistoryTest extends TestCase {
	/** @return list<array{effectiveFrom: string, weight: string}> */
	private static function history(): array {
		// Stored order is irrelevant to the lookup.
		return [
			['effectiveFrom' => '2026-06', 'weight' => '1.5'],
			['effectiveFrom' => '2026-01', 'weight' => '1'],
			['effectiveFrom' => '2026-11', 'weight' => '2'],
		];
	}

	#[TestWith(['2025-12', null])]
	#[TestWith(['2026-01', '1'])]
	#[TestWith(['2026-05', '1'])]
	#[TestWith(['2026-06', '1.5'])]
	#[TestWith(['2026-10', '1.5'])]
	#[TestWith(['2026-11', '2'])]
	#[TestWith(['2030-01', '2'])]
	public function testValidVersionForCompetence(string $competence, ?string $weight): void {
		self::assertSame($weight, MemberHistory::validFor(self::history(), $competence)['weight'] ?? null);
	}

	public function testEmptyHistoryHasNoVersion(): void {
		self::assertNull(MemberHistory::validFor([], '2026-01'));
	}

	public function testAppendOnlyAfterLatest(): void {
		MemberHistory::requireAppendable(['2026-01', '2026-06'], '2026-07');
		MemberHistory::requireAppendable([], '2020-01');
		foreach (['2026-06', '2026-03', '2025-12'] as $earlier) {
			try {
				MemberHistory::requireAppendable(['2026-01', '2026-06'], $earlier);
				self::fail('Accepted ' . $earlier);
			} catch (DomainException $e) {
				self::assertSame('version_not_after_latest', $e->getMessage());
			}
		}
	}

	#[TestWith(['2026-1'])]
	#[TestWith(['2026-13'])]
	#[TestWith(['2026-00'])]
	#[TestWith(['26-01'])]
	#[TestWith(['2026-01-01'])]
	#[TestWith(['1899-12'])]
	public function testInvalidCompetence(string $value): void {
		$this->expectExceptionMessage('invalid_competence');
		Competence::parse($value);
	}

	public function testMembershipPeriod(): void {
		$terms = new MemberTerms('2026-03', 1, '1', 160, '2026-02', '2026-08', 0);
		self::assertFalse($terms->isActiveIn('2026-01'));
		self::assertTrue($terms->isActiveIn('2026-02'));
		self::assertTrue($terms->isActiveIn('2026-08'));
		self::assertFalse($terms->isActiveIn('2026-09'));
		self::assertTrue(MemberHistory::covers('2026-02', null, '2099-12'));
	}

	public function testCompetenceOfAnInstant(): void {
		self::assertSame('2026-12', Competence::of(new DateTimeImmutable('2026-12-31 23:59:59', new DateTimeZone('UTC'))));
		self::assertSame('2027-01', Competence::of(new DateTimeImmutable('2027-01-01 00:00:00', new DateTimeZone('UTC'))));
		// The instant's own time zone decides the month.
		self::assertSame('2026-12', Competence::of(
			(new DateTimeImmutable('2027-01-01 01:00:00', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Sao_Paulo'))));
	}

	public function testFirstVersionMustApplyFromActiveFrom(): void {
		(new MemberTerms('2026-03', 0, '1', 0, '2026-03', null, 0))->requireFirstVersion();
		(new MemberTerms('2026-01', 0, '1', 0, '2026-03', null, 0))->requireFirstVersion();
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('invalid_effective_from');
		(new MemberTerms('2026-04', 0, '1', 0, '2026-03', null, 0))->requireFirstVersion();
	}

	#[TestWith(['1', '1'])]
	#[TestWith(['01.50', '1.5'])]
	#[TestWith(['1.000000', '1'])]
	#[TestWith(['2.', '2'])]
	#[TestWith(['0.250', '0.25'])]
	#[TestWith(['000123.000100', '123.0001'])]
	public function testWeightIsCanonical(string $input, string $stored): void {
		self::assertSame($stored, (new MemberTerms('2026-01', 0, $input, 0, '2026-01', null, 0))->weight);
	}

	public function testValidTermsAreNormalised(): void {
		$terms = new MemberTerms('2026-01', 2, ' 1.25 ', 0, '2026-01', null, 15000);
		self::assertSame('1.25', $terms->weight);
		self::assertNull($terms->activeThrough);
		self::assertSame(15000, $terms->capitalDeductionMinor);
	}

	/** @return iterable<string, array{0: list<mixed>, 1: string}> */
	public static function invalidTerms(): iterable {
		$ok = ['2026-01', 0, '1', 160, '2026-01', null, 0];
		yield 'effective' => [array_replace($ok, [0 => '2026-13']), 'invalid_competence'];
		yield 'dependents negative' => [array_replace($ok, [1 => -1]), 'invalid_dependents'];
		yield 'dependents too many' => [array_replace($ok, [1 => 100]), 'invalid_dependents'];
		yield 'weight zero' => [array_replace($ok, [2 => '0']), 'invalid_weight'];
		yield 'weight negative' => [array_replace($ok, [2 => '-1']), 'invalid_weight'];
		yield 'weight comma' => [array_replace($ok, [2 => '1,5']), 'invalid_weight'];
		yield 'weight exponent' => [array_replace($ok, [2 => '1e2']), 'invalid_weight'];
		yield 'weight precision' => [array_replace($ok, [2 => '1.1234567']), 'invalid_weight'];
		yield 'weight zero canonical' => [array_replace($ok, [2 => '000.000']), 'invalid_weight'];
		yield 'weight only dot' => [array_replace($ok, [2 => '.5']), 'invalid_weight'];
		yield 'weight too large' => [array_replace($ok, [2 => '1234567']), 'invalid_weight'];
		yield 'hours negative' => [array_replace($ok, [3 => -1]), 'invalid_contracted_hours'];
		yield 'hours too many' => [array_replace($ok, [3 => 745]), 'invalid_contracted_hours'];
		yield 'active from' => [array_replace($ok, [4 => '2026']), 'invalid_competence'];
		yield 'through before from' => [array_replace($ok, [5 => '2025-12']), 'invalid_active_period'];
		yield 'capital negative' => [array_replace($ok, [6 => -1]), 'invalid_capital_deduction'];
	}

	/** @param list<mixed> $args */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidTerms')]
	public function testInvalidTerms(array $args, string $error): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage($error);
		new MemberTerms(...$args);
	}
}
