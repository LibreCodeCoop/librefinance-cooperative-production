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
 * Administrative fee of a competence: max(D, min(A x P / 100, 2D)).
 *
 * D = internal expenses (floor), A = variable base after customer costs,
 * P = configured reference percent. P is a safety reference, not a ceiling:
 * covering internal expenses takes precedence, so the effective percent may
 * exceed P. The multiplier is a cooperative policy parameter.
 */
final class AdministrativeRate {
	/**
	 * @return array{minimumCents: int, maximumCents: int, safetyCents: int, rateCents: int, effectivePercent: string}
	 */
	public function evaluate(float|int|string $eligibleBase, float|int|string $expenses, int|string $referencePercent, int|string $capMultiplier = 2): array {
		$base = Decimal::of($eligibleBase);
		$minimum = Decimal::of($expenses);
		$percent = Decimal::of($referencePercent);
		$multiplier = Decimal::of($capMultiplier);
		if (Decimal::isNegative($minimum) || Decimal::isNegative($percent) || Decimal::cmp($percent, '100') > 0
			|| Decimal::cmp($multiplier, '1') < 0) {
			throw new InvalidArgumentException('Parâmetros inválidos na taxa administrativa.');
		}
		if (Decimal::isPositive($minimum) && !Decimal::isPositive($base)) {
			throw new DomainException('Base móvel insuficiente para cobrir dispêndios internos.');
		}
		$maximum = Decimal::mul($minimum, $multiplier);
		$safety = Decimal::div(Decimal::mul($base, $percent), '100');
		$selected = Decimal::cmp($minimum, $safety) >= 0
			? $minimum
			: (Decimal::cmp($maximum, $safety) >= 0 ? $safety : $maximum);
		$rateCents = Decimal::cents($selected);
		return [
			'minimumCents' => Decimal::cents($minimum),
			'maximumCents' => Decimal::cents($maximum),
			'safetyCents' => Decimal::cents($safety),
			'rateCents' => $rateCents,
			'effectivePercent' => Decimal::isPositive($base)
				? Decimal::div(Decimal::mul(Decimal::fromCents($rateCents), '100'), $base)
				: '0',
		];
	}
}
