<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;
use InvalidArgumentException;

/**
 * Exact decimal helpers for the production kernel.
 *
 * Every intermediate value is a decimal string handled by BCMath. Payable
 * amounts leave the kernel only as integer cents, rounded once with ties away
 * from zero, the same rule as the legacy producao-cooperativista ETL.
 */
final class Decimal {
	/** Scale of every intermediate operation. */
	public const SCALE = 20;

	/**
	 * Normalize a monetary or weight value to a plain decimal string.
	 *
	 * Floats are accepted only at the boundary with legacy data and are
	 * converted with the shortest decimal that round-trips to the same float,
	 * so 8856.55 stays 8856.55 instead of exposing binary noise.
	 */
	public static function of(float|int|string $value): string {
		if (is_float($value)) {
			$value = self::fromFloat($value);
		}
		$value = trim((string)$value);
		if (!preg_match('/^[+-]?[0-9]+(?:\.[0-9]+)?$/D', $value)) {
			throw new InvalidArgumentException('Valor decimal inválido.');
		}
		return $value;
	}

	/**
	 * Canonical text of a non-negative decimal: no leading zeros (except a
	 * lone "0" integer part), no trailing fractional zeros, no trailing dot.
	 * "007.50" → "7.5", "1." → "1", "0.000" → "0". Null when the text is not
	 * an unsigned decimal with at least one integer digit.
	 */
	public static function canonical(string $value): ?string {
		if (!preg_match('/^([0-9]+)(?:\.([0-9]*))?$/D', $value, $parts)) {
			return null;
		}
		$integer = ltrim($parts[1], '0');
		$fraction = rtrim($parts[2] ?? '', '0');
		return ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);
	}

	private static function fromFloat(float $value): string {
		if (!is_finite($value)) {
			throw new InvalidArgumentException('Valor monetário não finito.');
		}
		$text = sprintf('%.17H', $value);
		for ($precision = 1; $precision <= 17; $precision++) {
			$candidate = sprintf('%.' . $precision . 'H', $value);
			if ((float)$candidate === $value) {
				$text = $candidate;
				break;
			}
		}
		if (stripos($text, 'E') !== false) {
			[$mantissa, $exponent] = explode('E', strtoupper($text));
			$text = bcmul($mantissa, bcpow('10', $exponent, 400), 400);
		}
		if (str_contains($text, '.')) {
			$text = rtrim(rtrim($text, '0'), '.');
		}
		return $text === '-0' ? '0' : $text;
	}

	public static function add(string ...$values): string {
		$total = '0';
		foreach ($values as $value) {
			$total = bcadd($total, $value, self::SCALE);
		}
		return $total;
	}

	public static function sub(string $left, string $right): string {
		return bcsub($left, $right, self::SCALE);
	}

	public static function mul(string $left, string $right): string {
		return bcmul($left, $right, self::SCALE);
	}

	public static function div(string $left, string $right): string {
		if (self::cmp($right, '0') === 0) {
			throw new DomainException('Divisão por zero no cálculo da produção.');
		}
		return bcdiv($left, $right, self::SCALE);
	}

	public static function cmp(string $left, string $right): int {
		return bccomp($left, $right, self::SCALE);
	}

	public static function isNegative(string $value): bool {
		return self::cmp($value, '0') < 0;
	}

	public static function isPositive(string $value): bool {
		return self::cmp($value, '0') > 0;
	}

	public static function max(string $left, string $right): string {
		return self::cmp($left, $right) >= 0 ? $left : $right;
	}

	public static function min(string $left, string $right): string {
		return self::cmp($left, $right) <= 0 ? $left : $right;
	}

	/** Round a decimal amount to integer cents, ties away from zero. */
	public static function cents(float|int|string $amount): int {
		return self::roundToUnits(self::of($amount), 2);
	}

	/** Decimal string of an integer amount of cents. */
	public static function fromCents(int $cents): string {
		return bcdiv((string)$cents, '100', 2);
	}

	/** Round to an integer number of 10^-places units, ties away from zero. */
	public static function roundToUnits(string $value, int $places): int {
		$value = self::of($value);
		$negative = str_starts_with($value, '-');
		$absolute = ltrim($value, '+-');
		[$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
		$digits = str_pad(substr($fraction, 0, $places), $places, '0');
		$units = bcadd(bcmul($whole, bcpow('10', (string)$places, 0), 0), $digits === '' ? '0' : $digits, 0);
		if (isset($fraction[$places]) && $fraction[$places] >= '5') {
			$units = bcadd($units, '1', 0);
		}
		if ($negative && bccomp($units, '0', 0) > 0) {
			$units = '-' . $units;
		}
		if (bccomp($units, (string)PHP_INT_MAX, 0) > 0 || bccomp($units, (string)PHP_INT_MIN, 0) < 0) {
			throw new DomainException('Valor financeiro excede a capacidade de centavos.');
		}
		return (int)$units;
	}

	/** Brazilian display format used in error messages (1.234,56). */
	public static function brl(string $value): string {
		$cents = self::cents($value);
		return number_format($cents / 100, 2, ',', '.');
	}
}
