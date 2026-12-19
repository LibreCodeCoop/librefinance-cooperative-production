<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

/**
 * A member's withdrawal statement, every amount in integer cents.
 */
final readonly class SettlementResult {
	public function __construct(
		public int $baseCents,
		public int $frraCents,
		public int $allowanceCents,
		public int $grossCents,
		public int $taxableGrossCents,
		public int $inssCents,
		public int $irpfBaseCents,
		public int $irpfCents,
		public int $liquidDiscountCents,
		public int $advancesCents,
		public int $annualFrraPaymentCents,
		public int $capitalDeductionCents,
		public int $netCents,
		public int $taxYear,
		public int $taxMonth,
		public bool $naturalPerson,
	) {
	}

	/** @return array<string, int|bool> */
	public function toArray(): array {
		return get_object_vars($this);
	}
}
