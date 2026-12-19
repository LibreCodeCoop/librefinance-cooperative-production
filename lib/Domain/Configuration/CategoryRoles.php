<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Configuration;

use DomainException;

/**
 * LibreFinance categories that classify the realized money of a revenue month
 * besides the production (customer income) categories of ModuleSettings.
 * Each id is the root of a subtree: the category and its descendants carry
 * the role, as the legacy `getChildrensCategories` of the AKAUNTING_PARENT_*
 * roots (see docs/CALCULATION.md, "Inputs from LibreFinance").
 */
final readonly class CategoryRoles {
	/**
	 * @param list<int> $customerCostCategoryIds expense roots of the costs billed to a customer (dispêndios do cliente)
	 * @param list<int> $internalExpenseCategoryIds expense roots of the cooperative's own expenses (dispêndios internos, D)
	 * @param list<int> $surplusCategoryIds income roots of the invoices that distribute surplus (distribuição de sobras)
	 * @param list<int> $capitalCategoryIds income roots of capital contributions (capital social), never distributed
	 * @param list<int> $liquidDiscountCategoryIds expense roots of the bills deducted from their member's net (desconto líquido)
	 * @param list<int> $memberAdvanceCategoryIds expense roots of the advances paid to members (adiantamento), deducted from the net
	 * @throws DomainException with a stable error code
	 */
	public function __construct(
		public array $customerCostCategoryIds = [],
		public array $internalExpenseCategoryIds = [],
		public array $surplusCategoryIds = [],
		public array $capitalCategoryIds = [],
		public array $liquidDiscountCategoryIds = [],
		public array $memberAdvanceCategoryIds = [],
	) {
		self::ids($customerCostCategoryIds, 'invalid_customer_cost_categories');
		self::ids($internalExpenseCategoryIds, 'invalid_internal_expense_categories');
		self::ids($surplusCategoryIds, 'invalid_surplus_categories');
		self::ids($capitalCategoryIds, 'invalid_capital_categories');
		self::ids($liquidDiscountCategoryIds, 'invalid_liquid_discount_categories');
		self::ids($memberAdvanceCategoryIds, 'invalid_member_advance_categories');
	}

	/** @return array{customerCostCategoryIds: list<int>, internalExpenseCategoryIds: list<int>, surplusCategoryIds: list<int>, capitalCategoryIds: list<int>, liquidDiscountCategoryIds: list<int>, memberAdvanceCategoryIds: list<int>} */
	public function toArray(): array {
		return [
			'customerCostCategoryIds' => $this->customerCostCategoryIds,
			'internalExpenseCategoryIds' => $this->internalExpenseCategoryIds,
			'surplusCategoryIds' => $this->surplusCategoryIds,
			'capitalCategoryIds' => $this->capitalCategoryIds,
			'liquidDiscountCategoryIds' => $this->liquidDiscountCategoryIds,
			'memberAdvanceCategoryIds' => $this->memberAdvanceCategoryIds,
		];
	}

	/**
	 * The roles as part of a run's input hash: the member deduction roles
	 * (0.8.0) only when configured, so runs of workspaces without them keep
	 * their earlier hash.
	 *
	 * @return array<string, list<int>>
	 */
	public function hashArray(): array {
		return array_filter($this->toArray(), static fn (array $ids, string $role): bool => $ids !== []
			|| !in_array($role, ['liquidDiscountCategoryIds', 'memberAdvanceCategoryIds'], true), ARRAY_FILTER_USE_BOTH);
	}

	/** Expected LibreFinance category kind of each role. @return array<string, 'income'|'expense'> */
	public static function kinds(): array {
		return [
			'customerCostCategoryIds' => 'expense',
			'internalExpenseCategoryIds' => 'expense',
			'surplusCategoryIds' => 'income',
			'capitalCategoryIds' => 'income',
			'liquidDiscountCategoryIds' => 'expense',
			'memberAdvanceCategoryIds' => 'expense',
		];
	}

	/** @param array<mixed> $ids */
	private static function ids(array $ids, string $error): void {
		if (!array_is_list($ids) || count($ids) > ModuleSettings::MAX_IDS || count(array_unique($ids)) !== count($ids)) {
			throw new DomainException($error);
		}
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1) {
				throw new DomainException($error);
			}
		}
	}
}
