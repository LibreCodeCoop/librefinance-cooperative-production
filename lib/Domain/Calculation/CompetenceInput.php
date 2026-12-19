<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use InvalidArgumentException;

/**
 * Classified inputs of one competence. Amounts are decimal strings in the
 * workspace currency; the source adapter is responsible for eligibility
 * (paid receipts, financial competence, ignored entries, capital social).
 */
final readonly class CompetenceInput {
	/**
	 * @param string $competence revenue competence, YYYY-MM
	 * @param list<array{key: string, customer?: string, amount: string|int|float, gross?: string|int|float,
	 *     fixedDiscountPercent?: string|int|float|null, general?: bool, taxTotal?: string|int|float}> $receipts
	 * @param array<string, string|int|float> $customerCosts cost pool per customer reference
	 * @param list<array{customer: string, member: string, seconds: int|string, weight?: int|string|float, contractedSeconds?: int|string}> $work
	 * @param list<string> $internalMembers members with hours on internal customers (surplus recipients)
	 */
	public function __construct(
		public string $competence,
		public array $receipts,
		public array $customerCosts,
		public string|int|float $internalExpenses,
		public array $work,
		public array $internalMembers = [],
		public string|int|float $surplusDistributed = '0',
		public int|string $referencePercent = 25,
		public int|string $capMultiplier = 2,
		public int $businessDays = 0,
		public int $hoursPerDay = 8,
	) {
		if (!preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D', $competence)) {
			throw new InvalidArgumentException('Competência inválida; use AAAA-MM.');
		}
	}
}
