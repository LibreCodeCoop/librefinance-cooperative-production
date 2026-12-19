<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

/**
 * The annual FRRA settlement of the legacy (Dates::isAnnualFrraSettlement,
 * getAnnualFrraDueAtForWork; ProducaoCooperativista::applyAnnualFrra;
 * AnnualFrraSettlement::prepare; Values::applyAnnualFrra).
 *
 * The payment month of a worked month is the worked month + 2. The worked
 * month whose payment month is the FRRA payment month settles the year:
 * the reserve of the eleven worked months before it (whose FRRA is due on
 * that FRRA date) plus its own monthly reserve is released to each natural
 * person inside the month's production, taxed with the production by the
 * INSS and IRPF tables of the payment month (year and month of the
 * scheduled payment), never changing the distribution, the allowance or the
 * month's own reserve.
 */
final class AnnualFrra {
	/** Months of an FRRA year before the settlement month. */
	public const PRIOR_MONTHS = 11;

	/** Whether the worked competence (YYYY-MM) is the annual settlement for the FRRA payment month (1..12). */
	public static function isSettlement(string $worked, int $frraPaymentMonth): bool {
		return (int)substr(self::shift($worked, 2), 5, 2) === $frraPaymentMonth;
	}

	/**
	 * The worked competences whose reserve the settlement releases, oldest
	 * first (the settlement month itself excluded).
	 *
	 * @return list<string>
	 */
	public static function window(string $worked): array {
		$out = [];
		for ($i = self::PRIOR_MONTHS; $i >= 1; $i--) {
			$out[] = self::shift($worked, -$i);
		}
		return $out;
	}

	/**
	 * The settlement competence whose year holds a worked competence: the
	 * first settlement month after it (within the next twelve months).
	 */
	public static function settlementOf(string $worked, int $frraPaymentMonth): string {
		for ($i = 1; $i <= 12; $i++) {
			$candidate = self::shift($worked, $i);
			if (self::isSettlement($candidate, $frraPaymentMonth)) {
				return $candidate;
			}
		}
		throw new \DomainException('invalid_frra_payment_month');
	}

	/**
	 * Tax period of the release (legacy settlementTaxYear/Month: the payment date).
	 *
	 * @return array{0: int, 1: int} year, month
	 */
	public static function taxPeriod(string $worked): array {
		[$year, $month] = array_map('intval', explode('-', self::shift($worked, 2)));
		return [$year, $month];
	}

	/** YYYY-MM shifted by a number of months. */
	public static function shift(string $competence, int $months): string {
		[$year, $month] = array_map('intval', explode('-', $competence));
		$index = $year * 12 + ($month - 1) + $months;
		return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
	}
}
