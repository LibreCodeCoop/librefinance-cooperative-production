<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Calendar;

use DateTimeImmutable;
use OCA\LibreFinanceCooperativeProduction\Domain\Calendar\BusinessCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The legacy `br-national` business days (cmixin/business-day 1.21.0). */
final class BusinessCalendarTest extends TestCase {
	/** @return array<string, array{int, string}> */
	public static function easters(): array {
		return [
			'2000' => [2000, '2000-04-23'], '2019' => [2019, '2019-04-21'], '2024' => [2024, '2024-03-31'],
			'2025' => [2025, '2025-04-20'], '2026' => [2026, '2026-04-05'], '2027' => [2027, '2027-03-28'],
			'2028' => [2028, '2028-04-16'], '2038' => [2038, '2038-04-25'],
		];
	}

	#[DataProvider('easters')]
	public function testEaster(int $year, string $expected): void {
		self::assertSame($expected, BusinessCalendar::easter($year)->format('Y-m-d'));
	}

	public function testTheHolidaysOfAYear(): void {
		self::assertSame([
			'2026-01-01' => 'new-year', '2026-04-03' => 'good-friday', '2026-04-21' => 'tiradentes',
			'2026-05-01' => 'labour-day', '2026-09-07' => 'independence', '2026-10-12' => 'aparecida',
			'2026-11-02' => 'all-souls', '2026-11-15' => 'republic', '2026-12-25' => 'christmas',
		], BusinessCalendar::holidays(2026));
		self::assertArrayHasKey('2025-04-18', BusinessCalendar::holidays(2025));
		self::assertArrayHasKey('2027-03-26', BusinessCalendar::holidays(2027));
	}

	public function testOnlyTheLegacyListIsSkipped(): void {
		// Carnival, Corpus Christi and Black Consciousness Day are not in the legacy list.
		foreach (['2026-02-16', '2026-02-17', '2026-06-04', '2025-11-20', '2026-11-20'] as $day) {
			self::assertTrue(BusinessCalendar::isBusinessDay(new DateTimeImmutable($day)), $day);
		}
		foreach (['2026-04-03', '2026-09-07', '2027-11-02', '2026-01-01', '2026-12-25'] as $day) {
			self::assertFalse(BusinessCalendar::isBusinessDay(new DateTimeImmutable($day)), $day);
		}
		self::assertFalse(BusinessCalendar::isBusinessDay(new DateTimeImmutable('2026-08-01')), 'Saturday');
		self::assertFalse(BusinessCalendar::isBusinessDay(new DateTimeImmutable('2026-08-02')), 'Sunday');
	}

	/** @return array<string, array{string, int, string}> */
	public static function additions(): array {
		return [
			'independence in the way' => ['2026-09-01', 5, '2026-09-09'],
			'no holiday' => ['2026-10-01', 5, '2026-10-08'],
			'all souls on monday' => ['2026-11-01', 5, '2026-11-09'],
			'good friday' => ['2026-04-01', 5, '2026-04-09'],
			'december' => ['2025-12-01', 5, '2025-12-08'],
			'starting on a holiday' => ['2027-01-01', 5, '2027-01-08'],
			'christmas and new year' => ['2026-12-24', 2, '2026-12-29'],
			'zero days' => ['2026-09-07', 0, '2026-09-07'],
			'tiradentes and labour day' => ['2027-04-20', 9, '2027-05-04'],
		];
	}

	#[DataProvider('additions')]
	public function testAddBusinessDays(string $from, int $days, string $expected): void {
		self::assertSame($expected, BusinessCalendar::addBusinessDays(new DateTimeImmutable($from), $days)->format('Y-m-d'));
	}

	/** @return array<string, array{string, int}> */
	public static function months(): array {
		return [
			'2026-04' => ['2026-04', 20], '2026-08' => ['2026-08', 21], '2026-09' => ['2026-09', 21],
			'2026-12' => ['2026-12', 22], '2027-11' => ['2027-11', 20], '2028-02' => ['2028-02', 21],
		];
	}

	#[DataProvider('months')]
	public function testBusinessDaysInMonth(string $month, int $expected): void {
		self::assertSame($expected, BusinessCalendar::businessDaysInMonth($month));
	}
}
