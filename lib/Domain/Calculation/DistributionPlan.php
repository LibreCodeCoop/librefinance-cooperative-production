<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

/**
 * Read-only result of a distribution: amounts to credit, not write commands.
 */
final readonly class DistributionPlan {
	/**
	 * @param array<string, int> $amountsCents cents credited per member
	 * @param array<string, string> $variableWeights weighted seconds used for surplus
	 */
	public function __construct(
		public array $amountsCents,
		public array $variableWeights,
		public int $fixedEligibleCents,
		public int $variableEligibleCents,
		public int $variableAllocatedCents,
		public int $underworkRetainedCents,
	) {
	}
}
