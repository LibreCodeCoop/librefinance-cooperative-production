<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

/**
 * Everything a member settlement needs, in integer cents.
 */
final readonly class SettlementInput {
	/**
	 * @param string $taxId CPF (11 digits, natural person) or CNPJ (14 digits)
	 * @param list<int> $advancesCents advances already paid, deducted from the net
	 * @param ?int $lockedFrraCents FRRA already recorded for this competence (not recalculated)
	 * @param ?int $taxYear year of the tax tables when it differs from the work year (annual settlement)
	 */
	public function __construct(
		public string $taxId,
		public int $baseCents,
		public int $workYear,
		public int $workMonth,
		public int $dependents = 0,
		public int $liquidDiscountCents = 0,
		public array $advancesCents = [],
		public int $annualFrraPaymentCents = 0,
		public int $capitalDeductionCents = 0,
		public ?int $lockedFrraCents = null,
		public ?int $taxYear = null,
		public ?int $taxMonth = null,
	) {
	}

	public function isNaturalPerson(): bool {
		return strlen(preg_replace('/\D/', '', $this->taxId) ?? '') === 11;
	}
}
