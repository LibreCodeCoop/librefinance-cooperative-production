<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Configuration;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementPolicy;

/**
 * Per-workspace settings of the cooperative production. The defaults are the
 * LibreCode policy of the legacy ETL (see docs/CALCULATION.md).
 */
final readonly class ModuleSettings {
	public const MAX_IDS = 50;
	/** Production of the month = next month's receipts distributed by worked hours (the LibreCode model). */
	public const REVENUE_DISTRIBUTION = 'revenue_distribution';
	/** Production of the month = valued production entries posted by a source app (see docs/PRODUCTION-ENTRIES.md). */
	public const VALUED_ENTRIES = 'valued_entries';
	public const PRODUCTION_MODELS = [self::REVENUE_DISTRIBUTION, self::VALUED_ENTRIES];

	/** Canonical decimal strings (see Decimal::canonical()). */
	public string $referencePercent;
	public string $capMultiplier;
	public string $allowancePercent;

	/**
	 * @param list<int> $internalContactIds LibreFinance contacts that are the cooperative itself
	 * @param list<int> $productionCategoryIds LibreFinance categories of the production
	 * @param ?int $paymentDay Day of month of the member payment, 1..31, or null when not set
	 * @param string $productionModel How the members' production is obtained (PRODUCTION_MODELS)
	 * @throws DomainException with a stable error code
	 */
	public function __construct(
		string $referencePercent = '25',
		string $capMultiplier = '2',
		public int $hoursPerDay = 8,
		public int $frraDivisor = 12,
		string $allowancePercent = '20',
		public array $internalContactIds = [],
		public array $productionCategoryIds = [],
		public ?int $paymentDay = null,
		public string $productionModel = self::REVENUE_DISTRIBUTION,
	) {
		$this->referencePercent = self::decimal($referencePercent, '100', 'invalid_reference_percent');
		$this->capMultiplier = self::decimal($capMultiplier, '100', 'invalid_cap_multiplier');
		if (bccomp($this->capMultiplier, '1', 6) < 0) {
			throw new DomainException('invalid_cap_multiplier');
		}
		if ($hoursPerDay < 1 || $hoursPerDay > 24) {
			throw new DomainException('invalid_hours_per_day');
		}
		if ($frraDivisor < 1 || $frraDivisor > 120) {
			throw new DomainException('invalid_frra_divisor');
		}
		$this->allowancePercent = self::decimal($allowancePercent, '100', 'invalid_allowance_percent');
		self::ids($internalContactIds, 'invalid_internal_contacts');
		self::ids($productionCategoryIds, 'invalid_production_categories');
		if ($paymentDay !== null && ($paymentDay < 1 || $paymentDay > 31)) {
			throw new DomainException('invalid_payment_day');
		}
		if (!in_array($productionModel, self::PRODUCTION_MODELS, true)) {
			throw new DomainException('invalid_production_model');
		}
	}

	public function valuedEntries(): bool {
		return $this->productionModel === self::VALUED_ENTRIES;
	}

	/** Withdrawal policy of the settlement kernel for these settings. */
	public function settlementPolicy(): SettlementPolicy {
		return new SettlementPolicy($this->frraDivisor, $this->allowancePercent);
	}

	/**
	 * @return array{referencePercent: string, capMultiplier: string, hoursPerDay: int, frraDivisor: int,
	 *     allowancePercent: string, internalContactIds: list<int>, productionCategoryIds: list<int>, paymentDay: ?int,
	 *     productionModel: string}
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
			'productionModel' => $this->productionModel,
		];
	}

	/** Canonical non-negative decimal string, at most 6 fraction digits, not above $max. */
	private static function decimal(string $value, string $max, string $error): string {
		$value = Decimal::canonical($value);
		if ($value === null || !preg_match('/^[0-9]{1,6}(\.[0-9]{1,6})?$/D', $value) || bccomp($value, $max, 6) > 0) {
			throw new DomainException($error);
		}
		return $value;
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
