<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Configuration;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementPolicy;

/**
 * Per-workspace settings of the cooperative production. The defaults are the
 * LibreCode policy of the legacy ETL (see docs/CALCULATION.md).
 */
final readonly class ModuleSettings {
	public const MAX_IDS = 50;

	/**
	 * @param list<int> $internalContactIds LibreFinance contacts that are the cooperative itself
	 * @param list<int> $productionCategoryIds LibreFinance categories of the production
	 * @param ?int $paymentDay Day of month of the member payment, 1..31, or null when not set
	 * @throws DomainException with a stable error code
	 */
	public function __construct(
		public string $referencePercent = '25',
		public string $capMultiplier = '2',
		public int $hoursPerDay = 8,
		public int $frraDivisor = 12,
		public string $allowancePercent = '20',
		public array $internalContactIds = [],
		public array $productionCategoryIds = [],
		public ?int $paymentDay = null,
	) {
		self::decimal($referencePercent, '100', 'invalid_reference_percent');
		self::decimal($capMultiplier, '100', 'invalid_cap_multiplier');
		if (bccomp($capMultiplier, '1', 6) < 0) {
			throw new DomainException('invalid_cap_multiplier');
		}
		if ($hoursPerDay < 1 || $hoursPerDay > 24) {
			throw new DomainException('invalid_hours_per_day');
		}
		if ($frraDivisor < 1 || $frraDivisor > 120) {
			throw new DomainException('invalid_frra_divisor');
		}
		self::decimal($allowancePercent, '100', 'invalid_allowance_percent');
		self::ids($internalContactIds, 'invalid_internal_contacts');
		self::ids($productionCategoryIds, 'invalid_production_categories');
		if ($paymentDay !== null && ($paymentDay < 1 || $paymentDay > 31)) {
			throw new DomainException('invalid_payment_day');
		}
	}

	/** Withdrawal policy of the settlement kernel for these settings. */
	public function settlementPolicy(): SettlementPolicy {
		return new SettlementPolicy($this->frraDivisor, $this->allowancePercent);
	}

	/**
	 * @return array{referencePercent: string, capMultiplier: string, hoursPerDay: int, frraDivisor: int,
	 *     allowancePercent: string, internalContactIds: list<int>, productionCategoryIds: list<int>, paymentDay: ?int}
	 */
	public function toArray(): array {
		return [
			'referencePercent' => $this->referencePercent,
			'capMultiplier' => $this->capMultiplier,
			'hoursPerDay' => $this->hoursPerDay,
			'frraDivisor' => $this->frraDivisor,
			'allowancePercent' => $this->allowancePercent,
			'internalContactIds' => $this->internalContactIds,
			'productionCategoryIds' => $this->productionCategoryIds,
			'paymentDay' => $this->paymentDay,
		];
	}

	/** Non-negative decimal string, at most 6 fraction digits, not above $max. */
	private static function decimal(string $value, string $max, string $error): void {
		if (!preg_match('/^[0-9]{1,6}(\.[0-9]{1,6})?$/D', $value) || bccomp($value, $max, 6) > 0) {
			throw new DomainException($error);
		}
	}

	/** @param array<mixed> $ids */
	private static function ids(array $ids, string $error): void {
		if (!array_is_list($ids) || count($ids) > self::MAX_IDS || count(array_unique($ids)) !== count($ids)) {
			throw new DomainException($error);
		}
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1) {
				throw new DomainException($error);
			}
		}
	}
}
