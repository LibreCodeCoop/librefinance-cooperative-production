<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;

/**
 * Cent-exact apportionment by the largest remainder method.
 *
 * The sum of the parts always equals the rounded total. Exact remainder ties
 * go to the lexically smallest identifier, so database row order never
 * decides who receives a cent.
 */
final class CentAllocator {
	/**
	 * @param array<int|string, float|int|string> $weights nonnegative weights
	 * @return array<int|string, int> cents per identifier, in the input order
	 */
	public function allocate(float|int|string $amount, array $weights): array {
		return $this->allocateCents(Decimal::cents($amount), $weights);
	}

	/**
	 * @param array<int|string, float|int|string> $weights nonnegative weights
	 * @return array<int|string, int>
	 */
	public function allocateCents(int $cents, array $weights): array {
		if ($cents < 0) {
			throw new DomainException('A distribuição exige um valor não negativo.');
		}
		$normalized = [];
		$sum = '0';
		foreach ($weights as $identifier => $weight) {
			$decimal = Decimal::of($weight);
			if (Decimal::isNegative($decimal)) {
				throw new DomainException('O peso da distribuição não pode ser negativo.');
			}
			$normalized[$identifier] = $decimal;
			$sum = Decimal::add($sum, $decimal);
		}
		if ($cents > 0 && !Decimal::isPositive($sum)) {
			throw new DomainException('Distribuição sem pesos positivos.');
		}
		$base = [];
		$remainders = [];
		$assigned = 0;
		foreach ($normalized as $identifier => $weight) {
			$portion = $cents > 0 && Decimal::isPositive($weight)
				? Decimal::div(Decimal::mul((string)$cents, $weight), $sum)
				: '0';
			$floor = (int)bcdiv($portion, '1', 0);
			$assigned += $floor;
			$base[$identifier] = $floor;
			$remainders[$identifier] = Decimal::sub($portion, (string)$floor);
		}
		uksort($remainders, static function (int|string $a, int|string $b) use ($remainders): int {
			$cmp = Decimal::cmp($remainders[$a], $remainders[$b]);
			return $cmp === 0 ? strcmp((string)$a, (string)$b) : -$cmp;
		});
		$remaining = $cents - $assigned;
		foreach (array_keys($remainders) as $identifier) {
			if ($remaining === 0) {
				break;
			}
			$base[$identifier]++;
			$remaining--;
		}
		if ($remaining !== 0) {
			throw new DomainException('Inconsistência no fechamento dos centavos do rateio.');
		}
		return $base;
	}
}
