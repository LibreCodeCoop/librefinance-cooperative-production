<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;

/**
 * Splits each customer's cost pool across that customer's receipts in
 * proportion to their amounts. A cost never moves to another customer.
 */
final class CustomerCostAllocator {
	public function __construct(private CentAllocator $cents = new CentAllocator()) {
	}

	/**
	 * Customers with costs but no positive receipt in the competence. They are
	 * reported for reconciliation and never reallocated silently.
	 *
	 * @param iterable<array{customer?: mixed, amount?: mixed}> $receipts
	 * @param array<string, float|int|string> $costs
	 * @return array<string, int> cents per customer
	 */
	public function unmatchedCosts(iterable $receipts, array $costs): array {
		$withRevenue = [];
		foreach ($receipts as $receipt) {
			if (Decimal::isPositive(Decimal::of($receipt['amount'] ?? 0))) {
				$withRevenue[(string)($receipt['customer'] ?? '')] = true;
			}
		}
		$result = [];
		foreach (array_diff_key($costs, $withRevenue) as $customer => $cost) {
			$result[(string)$customer] = Decimal::cents($cost);
		}
		return $result;
	}

	/**
	 * @param array<int|string, array{customer?: mixed, amount?: mixed}> $receipts keyed by source key
	 * @param array<string, float|int|string> $costs cost pool per customer
	 * @return array<int|string, int> cost cents assigned to each receipt key
	 */
	public function allocate(array $receipts, array $costs): array {
		$grouped = [];
		foreach ($receipts as $key => $row) {
			$amount = $row['amount'] ?? 0;
			if (!WeightedAllocator::isDecimal($amount) || Decimal::isNegative(Decimal::of($amount))) {
				throw new DomainException('Fatura de cliente com valor inválido. Revise a movimentação importada.');
			}
			$grouped[(string)($row['customer'] ?? '')][$key] = Decimal::of($amount);
		}
		$allocated = [];
		foreach ($grouped as $customer => $amounts) {
			$total = Decimal::add(...array_values($amounts));
			$costValue = $costs[$customer] ?? 0;
			if (!WeightedAllocator::isDecimal($costValue) || Decimal::isNegative(Decimal::of($costValue))) {
				throw new DomainException('Dispêndios de cliente com valor inválido. Confira custos da competência.');
			}
			$cost = Decimal::of($costValue);
			if (Decimal::cents($cost) > Decimal::cents($total)) {
				throw new DomainException(sprintf(
					'Custos do cliente %s (R$ %s) excedem receitas elegíveis (R$ %s). Revise custos, documentos e competência.',
					$customer !== '' ? $customer : '(não identificado)',
					Decimal::brl($cost),
					Decimal::brl($total),
				));
			}
			foreach ($this->cents->allocate($cost, $amounts) as $key => $share) {
				$allocated[$key] = $share;
			}
		}
		return $allocated;
	}
}
