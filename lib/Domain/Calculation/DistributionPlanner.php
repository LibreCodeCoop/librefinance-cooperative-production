<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;

/**
 * Distributes the production base of a competence among members.
 *
 * Inputs are already classified and competence specific: each income row is
 * a customer receipt (fixed or variable administrative discount) or general
 * income without a customer. Work rows carry the member, customer, worked
 * seconds, member weight and the contracted seconds of the customer.
 *
 * Rules kept from the legacy ETL:
 * - a fixed-discount receipt is split only among the members who worked for
 *   that customer, row by row;
 * - variable receipts are pooled; when the variable customers were worked
 *   less than contracted, only worked/contracted of the pool is distributed;
 * - general income is split by the weighted work of every member;
 * - the same customer cannot mix fixed and variable receipts.
 */
final class DistributionPlanner {
	public function __construct(private WeightedAllocator $allocator = new WeightedAllocator()) {
	}

	/**
	 * @param iterable<array{customer?: mixed, base?: mixed, fixedDiscount?: mixed, general?: mixed}> $incomes
	 * @param list<array{customer?: mixed, member?: mixed, seconds?: mixed, weight?: mixed, contractedSeconds?: mixed}> $work
	 */
	public function plan(iterable $incomes, array $work): DistributionPlan {
		$fixedCustomers = [];
		$variableCustomers = [];
		$fixed = [];
		$fixedAmount = '0';
		$variableAmount = '0';
		$generalAmount = '0';
		foreach ($incomes as $income) {
			$customer = (string)($income['customer'] ?? '');
			$value = $income['base'] ?? null;
			$general = ($income['general'] ?? false) === true;
			$isFixed = ($income['fixedDiscount'] ?? false) === true;
			if (($customer === '' && !$general)
				|| ($general && $isFixed)
				|| !WeightedAllocator::isDecimal($value)
				|| Decimal::isNegative(Decimal::of($value))) {
				throw new DomainException('Receita elegível com cliente ausente ou valor inválido. Confira a apuração da competência.');
			}
			$value = Decimal::of($value);
			if ($general) {
				$generalAmount = Decimal::add($generalAmount, $value);
				continue;
			}
			if ($isFixed) {
				$fixedCustomers[$customer] = true;
				$fixed[] = ['customer' => $customer, 'base' => $value];
				$fixedAmount = Decimal::add($fixedAmount, $value);
			} else {
				$variableCustomers[$customer] = true;
				$variableAmount = Decimal::add($variableAmount, $value);
			}
		}
		if (array_intersect_key($fixedCustomers, $variableCustomers) !== []) {
			throw new DomainException(
				'O mesmo cliente possui entradas com percentuais administrativos fixos e móveis. Confira a classificação antes de distribuir.'
			);
		}

		$byCustomer = [];
		$variableRows = [];
		$contracted = [];
		$worked = [];
		foreach ($work as $row) {
			$customer = (string)($row['customer'] ?? '');
			$byCustomer[$customer][] = $row;
			if (!isset($fixedCustomers[$customer])) {
				$variableRows[] = $row;
				$seconds = WeightedAllocator::isDecimal($row['seconds'] ?? 0) ? Decimal::of($row['seconds'] ?? 0) : '0';
				$contracted[$customer] ??= WeightedAllocator::isDecimal($row['contractedSeconds'] ?? 0)
					? Decimal::of($row['contractedSeconds'] ?? 0) : '0';
				$worked[$customer] = Decimal::add($worked[$customer] ?? '0', $seconds);
			}
		}

		$amounts = [];
		foreach ($fixed as $row) {
			$context = sprintf('Cliente %s (desconto fixo)', $row['customer']);
			$weights = $this->allocator->weightsFromRows($byCustomer[$row['customer']] ?? [], $context);
			foreach ($this->allocator->allocate($row['base'], $weights, $context) as $member => $cents) {
				$amounts[$member] = ($amounts[$member] ?? 0) + $cents;
			}
		}

		$variableWeights = $this->allocator->weightsFromRows($variableRows, 'Produção cooperativista');
		$contractedSeconds = Decimal::add(...array_values($contracted));
		$workedSeconds = Decimal::add(...array_values($worked));
		$toDistribute = $variableAmount;
		if (Decimal::isPositive($contractedSeconds) && Decimal::cmp($workedSeconds, $contractedSeconds) < 0) {
			$toDistribute = Decimal::div(Decimal::mul($variableAmount, $workedSeconds), $contractedSeconds);
		}
		foreach ($this->allocator->allocate($toDistribute, $variableWeights, 'Produção cooperativista') as $member => $cents) {
			$amounts[$member] = ($amounts[$member] ?? 0) + $cents;
		}

		if (Decimal::isPositive($generalAmount)) {
			// Every member's weighted work participates, also on fixed-discount
			// contracts; general income does not inherit a customer budget cap.
			$generalWeights = $this->allocator->weightsFromRows($work, 'Receita geral');
			foreach ($this->allocator->allocate($generalAmount, $generalWeights, 'Receita geral') as $member => $cents) {
				$amounts[$member] = ($amounts[$member] ?? 0) + $cents;
			}
			// The same hours, not additional ones: surplus reuses these weights.
			$variableWeights = $generalWeights;
		}

		return new DistributionPlan(
			$amounts,
			$variableWeights,
			Decimal::cents($fixedAmount),
			Decimal::cents(Decimal::add($variableAmount, $generalAmount)),
			Decimal::cents(Decimal::add($toDistribute, $generalAmount)),
			Decimal::cents(Decimal::sub($variableAmount, $toDistribute)),
		);
	}
}
