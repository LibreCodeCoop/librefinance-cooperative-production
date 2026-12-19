<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

use DomainException;

/**
 * Worked durations as integer seconds. A single entry is at most a month
 * (31 days × 24 h), which also bounds the sum per member and customer.
 */
final class Duration {
	public const MAX_SECONDS = 31 * 24 * 3600;

	/** Positive whole seconds, digits only. @throws DomainException invalid_seconds */
	public static function seconds(string $value): int {
		$value = trim($value);
		if (!preg_match('/^[0-9]{1,8}$/D', $value) || (int)$value <= 0 || (int)$value > self::MAX_SECONDS) {
			throw new DomainException('invalid_seconds');
		}
		return (int)$value;
	}

	/**
	 * Hours and minutes `h:mm` or `h:mm:ss` (hours without limit of digits up
	 * to the bound, minutes and seconds 00..59). @throws DomainException invalid_duration
	 */
	public static function clock(string $value): int {
		$value = trim($value);
		if (!preg_match('/^([0-9]{1,3}):([0-5][0-9])(?::([0-5][0-9]))?$/D', $value, $m)) {
			throw new DomainException('invalid_duration');
		}
		$seconds = (int)$m[1] * 3600 + (int)$m[2] * 60 + (int)($m[3] ?? 0);
		if ($seconds <= 0 || $seconds > self::MAX_SECONDS) {
			throw new DomainException('invalid_duration');
		}
		return $seconds;
	}
}
