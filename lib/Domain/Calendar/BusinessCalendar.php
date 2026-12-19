<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calendar;

use DateTimeImmutable;

/**
 * Business days of the legacy (Dates with cmixin/business-day and its
 * `br-national` holiday list, version 1.21.0): Monday to Friday, except the
 * Brazilian national holidays that list holds. Computed here, without any
 * network or PHP calendar extension.
 *
 * The list, as the legacy reads it: New Year (01-01), Tiradentes (04-21),
 * Good Friday (Easter - 2 days), Easter Sunday, Labour Day (05-01),
 * Independence (09-07), Nossa Senhora Aparecida (10-12), All Souls (11-02),
 * Republic (11-15) and Christmas (12-25). The list's other entries (Mother's
 * and Father's Day, the election Sundays) and Easter always fall on a
 * Sunday, never a business day. Carnival and Corpus Christi are optional
 * points (pontos facultativos), not in the list; Black Consciousness Day
 * (11-20, national since Lei 14.759/2023) is not in the legacy's list either,
 * so it stays a business day here, like in the legacy.
 */
final class BusinessCalendar {
	/** Fixed national holidays (month-day → name). */
	public const FIXED = ['01-01' => 'new-year', '04-21' => 'tiradentes', '05-01' => 'labour-day',
		'09-07' => 'independence', '10-12' => 'aparecida', '11-02' => 'all-souls', '11-15' => 'republic',
		'12-25' => 'christmas'];

	/** @var array<int, array<string, string>> holidays per year, Y-m-d → name */
	private static array $cache = [];

	/**
	 * The national holidays of a year that can fall on a weekday, Y-m-d → name, in date order.
	 *
	 * @return array<string, string>
	 */
	public static function holidays(int $year): array {
		if (isset(self::$cache[$year])) {
			return self::$cache[$year];
		}
		$out = [];
		foreach (self::FIXED as $day => $name) {
			$out[sprintf('%04d-%s', $year, $day)] = $name;
		}
		$out[self::easter($year)->modify('-2 days')->format('Y-m-d')] = 'good-friday';
		ksort($out);
		if (count(self::$cache) > 200) {
			self::$cache = [];
		}
		return self::$cache[$year] = $out;
	}

	/** Easter Sunday of a Gregorian year (anonymous Gregorian algorithm, Meeus/Jones/Butcher). */
	public static function easter(int $year): DateTimeImmutable {
		$a = $year % 19;
		$b = intdiv($year, 100);
		$c = $year % 100;
		$d = intdiv($b, 4);
		$e = $b % 4;
		$f = intdiv($b + 8, 25);
		$g = intdiv($b - $f + 1, 3);
		$h = (19 * $a + $b - $d - $g + 15) % 30;
		$i = intdiv($c, 4);
		$k = $c % 4;
		$l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
		$m = intdiv($a + 11 * $h + 22 * $l, 451);
		$month = intdiv($h + $l - 7 * $m + 114, 31);
		$day = ($h + $l - 7 * $m + 114) % 31 + 1;
		return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
	}

	public static function isHoliday(DateTimeImmutable $day): bool {
		return isset(self::holidays((int)$day->format('Y'))[$day->format('Y-m-d')]);
	}

	public static function isBusinessDay(DateTimeImmutable $day): bool {
		return (int)$day->format('N') <= 5 && !self::isHoliday($day);
	}

	/** Carbon addBusinessDays (cmixin/business-day): step forward one business day at a time. */
	public static function addBusinessDays(DateTimeImmutable $day, int $days): DateTimeImmutable {
		for ($i = 0; $i < $days; $i++) {
			do {
				$day = $day->modify('+1 day');
			} while (!self::isBusinessDay($day));
		}
		return $day;
	}

	/** Business days of a month YYYY-MM (legacy Carbon::getMonthBusinessDays). */
	public static function businessDaysInMonth(string $competence): int {
		$day = new DateTimeImmutable($competence . '-01');
		$days = (int)$day->format('t');
		$count = 0;
		for ($i = 0; $i < $days; $i++) {
			if (self::isBusinessDay($day->modify('+' . $i . ' days'))) {
				$count++;
			}
		}
		return $count;
	}
}
