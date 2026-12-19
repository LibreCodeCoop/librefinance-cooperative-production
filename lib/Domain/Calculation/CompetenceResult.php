<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

/**
 * Calculation memory of a competence. Monetary indicators are integer cents;
 * percentages and seconds are exact decimal strings.
 */
final readonly class CompetenceResult {
	/**
	 * @param array<string, int> $indicators cents per indicator key
	 * @param array<string, array<string, mixed>> $receiptBases production base per receipt
	 * @param array<string, int> $surplusSharesCents
	 * @param array<string, int> $memberBasesCents production + surplus per member
	 */
	public function __construct(
		public string $competence,
		public array $indicators,
		public string $referencePercent,
		public string $effectivePercent,
		public string $workedSeconds,
		public int $memberCount,
		public int $businessDays,
		public int $possibleHours,
		public array $receiptBases,
		public DistributionPlan $plan,
		public array $surplusSharesCents,
		public array $memberBasesCents,
	) {
	}
}
