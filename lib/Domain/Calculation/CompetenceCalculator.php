<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Calculation;

use DomainException;

/**
 * Pure calculation of one competence: from classified receipts, costs,
 * internal expenses and worked hours to each member's production base and the
 * full calculation memory (indicators, formulas and per-receipt bases).
 *
 * Same rules as the legacy Movimentacao + ProducaoCooperativista services:
 *   T  = eligible receipts (customers and general income)
 *   F  = receipts with a fixed discount, M = T - F
 *   C  = customer costs, A = M - C
 *   D  = internal expenses; fee = max(D, min(A x P/100, multiplier x D))
 *   receipt base = (amount - cost allocated to it) x (1 - discount/100), where
 *     discount is the fixed percent or the effective administrative percent
 *   reserve = fee - D
 *   month surplus = T - C - D - fixed discounts - bases - reserve + fixed surplus
 * The month surplus plus surplus invoices of the month is split among the
 * members who worked for internal customers, by their final weight.
 */
final class CompetenceCalculator {
	public function __construct(
		private AdministrativeRate $rate = new AdministrativeRate(),
		private CustomerCostAllocator $costs = new CustomerCostAllocator(),
		private DistributionPlanner $planner = new DistributionPlanner(),
		private WeightedAllocator $allocator = new WeightedAllocator(),
	) {
	}

	public function calculate(CompetenceInput $input): CompetenceResult {
		$receipts = [];
		foreach ($input->receipts as $row) {
			$key = (string)($row['key'] ?? '');
			if ($key === '' || isset($receipts[$key])) {
				throw new DomainException(sprintf('Movimentação repetida ou sem identificação na competência %s: %s.', $input->competence, $key));
			}
			$fixed = isset($row['fixedDiscountPercent']) && $row['fixedDiscountPercent'] !== null
				&& Decimal::isPositive(Decimal::of($row['fixedDiscountPercent']));
			$receipts[$key] = [
				'key' => $key,
				'customer' => (string)($row['customer'] ?? ''),
				'amount' => Decimal::of($row['amount'] ?? 0),
				'gross' => Decimal::of($row['gross'] ?? ($row['amount'] ?? 0)),
				'fixed' => $fixed,
				'fixedPercent' => $fixed ? Decimal::of($row['fixedDiscountPercent']) : '0',
				'general' => ($row['general'] ?? false) === true,
				'taxTotal' => Decimal::of($row['taxTotal'] ?? 0),
			];
		}
		if ($receipts === []) {
			throw new DomainException(sprintf(
				'Sem movimentações financeiras elegíveis na competência %s. Confira faturas pagas, importação, transações vinculadas e categorias.',
				$input->competence,
			));
		}

		$total = '0';
		$fixedTotal = '0';
		$fixedDiscount = '0';
		$fixedSurplus = '0';
		$variableTotal = '0';
		foreach ($receipts as $row) {
			$total = Decimal::add($total, $row['amount']);
			if ($row['fixed']) {
				$fixedTotal = Decimal::add($fixedTotal, $row['amount']);
				$discount = Decimal::div(Decimal::mul($row['amount'], $row['fixedPercent']), '100');
				$fixedDiscount = Decimal::add($fixedDiscount, $discount);
				// Taxes not withheld by the customer are still owed by the cooperative.
				$taxToPay = Decimal::sub(Decimal::sub($row['gross'], $row['taxTotal']), $row['amount']);
				$fixedSurplus = Decimal::add($fixedSurplus, Decimal::sub($discount, $taxToPay));
			} else {
				$variableTotal = Decimal::add($variableTotal, $row['amount']);
			}
		}

		$costPool = [];
		foreach ($input->customerCosts as $customer => $amount) {
			$costPool[(string)$customer] = Decimal::of($amount);
		}
		$customerCosts = Decimal::add(...array_values($costPool));
		$adminBase = Decimal::sub($variableTotal, $customerCosts);
		$expenses = Decimal::of($input->internalExpenses);

		$customerRows = array_filter($receipts, static fn (array $row): bool => !$row['general']);
		if (Decimal::isPositive($expenses) && !Decimal::isPositive($adminBase)) {
			$unmatched = $this->costs->unmatchedCosts($customerRows, $costPool);
			throw new DomainException(sprintf(
				'Base administrativa indisponível na competência %s: receitas móveis elegíveis R$ %s, '
				. 'custos por cliente R$ %s, base após custos R$ %s e dispêndios internos R$ %s. '
				. 'Há %d %s com custos sem receita elegível, somando R$ %s. '
				. 'Confira recebimentos, despesas, categorias e competência; não redistribua custos sem aprovação.',
				$input->competence,
				Decimal::brl($variableTotal),
				Decimal::brl($customerCosts),
				Decimal::brl($adminBase),
				Decimal::brl($expenses),
				count($unmatched),
				count($unmatched) === 1 ? 'cliente' : 'clientes',
				Decimal::brl(Decimal::fromCents(array_sum($unmatched))),
			));
		}
		$fee = $this->rate->evaluate($adminBase, $expenses, $input->referencePercent, $input->capMultiplier);
		$effectivePercent = Decimal::isPositive($expenses) ? $fee['effectivePercent'] : '0';
		if (Decimal::cmp($effectivePercent, '100.000001') > 0
			|| (Decimal::isPositive($expenses) && Decimal::cmp(Decimal::fromCents($fee['rateCents']), $adminBase) > 0)) {
			throw new DomainException(sprintf(
				'Capital elegível insuficiente na competência %s: a base administrativa após custos por cliente é R$ %s, '
				. 'mas os dispêndios internos somam R$ %s. A taxa necessária seria %s%%, acima de 100%%. '
				. 'Confira recebimentos, despesas, custos por cliente e categorias; não altere a taxa sem aprovação da política econômica.',
				$input->competence,
				Decimal::brl($adminBase),
				Decimal::brl($expenses),
				Decimal::brl($effectivePercent),
			));
		}

		$allocatedCosts = $this->costs->allocate($customerRows, $costPool);
		// Variable bases keep the exact ratio (A - fee) / A in a single division
		// instead of reusing the truncated effective percent, so half-cent ties
		// in the totals round away from zero as the money policy requires.
		$variableFactor = Decimal::isPositive($expenses)
			? [Decimal::sub($adminBase, Decimal::fromCents($fee['rateCents'])), $adminBase]
			: null;
		$bases = [];
		$fixedBaseTotal = '0';
		$variableNetTotal = '0';
		foreach ($receipts as $key => $row) {
			$cost = Decimal::fromCents($allocatedCosts[$key] ?? 0);
			$net = Decimal::sub($row['amount'], $cost);
			$percent = $row['fixed'] ? $row['fixedPercent'] : $effectivePercent;
			if ($row['fixed']) {
				$base = Decimal::sub($net, Decimal::div(Decimal::mul($net, $percent), '100'));
				$fixedBaseTotal = Decimal::add($fixedBaseTotal, $base);
			} else {
				$base = $variableFactor === null
					? $net
					: Decimal::div(Decimal::mul($net, $variableFactor[0]), $variableFactor[1]);
				$variableNetTotal = Decimal::add($variableNetTotal, $net);
			}
			if (Decimal::cmp($base, '-0.000001') < 0) {
				throw new DomainException(sprintf(
					'Produção negativa no lançamento %s da competência %s: receita R$ %s, custo alocado R$ %s, '
					. 'desconto de %s%% e base calculada R$ %s. Confira o documento, os custos do cliente e as condições aprovadas.',
					$key,
					$input->competence,
					Decimal::brl($row['amount']),
					Decimal::brl($cost),
					Decimal::brl($percent),
					Decimal::brl($base),
				));
			}
			$bases[$key] = [
				'key' => $key,
				'customer' => $row['customer'],
				'general' => $row['general'],
				'fixed' => $row['fixed'],
				'amountCents' => Decimal::cents($row['amount']),
				'allocatedCostCents' => $allocatedCosts[$key] ?? 0,
				'discountPercent' => $percent,
				'base' => $base,
				'baseCents' => Decimal::cents($base),
				'net' => $net,
			];
		}
		$baseTotal = Decimal::add(
			$fixedBaseTotal,
			$variableFactor === null
				? $variableNetTotal
				: Decimal::div(Decimal::mul($variableNetTotal, $variableFactor[0]), $variableFactor[1]),
		);

		// Variable and general rows go to the planner as nets, and the planner
		// applies (A - fee) / A once per pool, so pool totals stay exact.
		$plan = $this->planner->plan(
			array_map(static function (array $row) use ($variableFactor): array {
				$value = $row['fixed'] || $variableFactor === null ? $row['base'] : $row['net'];
				return [
					'customer' => $row['customer'],
					'base' => Decimal::isNegative($value) ? '0' : $value,
					'fixedDiscount' => $row['fixed'],
					'general' => $row['general'],
				];
			}, $bases),
			$input->work,
			$variableFactor,
		);

		$reserve = Decimal::sub(Decimal::fromCents($fee['rateCents']), Decimal::fromCents($fee['minimumCents']));
		$monthSurplus = Decimal::add(
			Decimal::sub(
				Decimal::sub(Decimal::sub(Decimal::sub(Decimal::sub($total, $customerCosts), $expenses), $fixedDiscount), $baseTotal),
				$reserve,
			),
			$fixedSurplus,
		);
		$surplusInvoices = Decimal::of($input->surplusDistributed);
		$surplusPool = Decimal::add($monthSurplus, $surplusInvoices);

		$memberBases = $plan->amountsCents;
		$surplusShares = [];
		if (Decimal::cents($surplusPool) !== 0) {
			$weights = [];
			foreach ($input->internalMembers as $member) {
				$weights[(string)$member] = $plan->variableWeights[(string)$member] ?? '0';
			}
			$surplusShares = $this->allocator->allocate($surplusPool, $weights, 'Distribuição de sobras');
			foreach ($surplusShares as $member => $cents) {
				$memberBases[$member] = ($memberBases[$member] ?? 0) + $cents;
			}
		}

		$members = [];
		$seconds = '0';
		foreach ($input->work as $row) {
			$members[(string)($row['member'] ?? '')] = true;
			$seconds = Decimal::add($seconds, Decimal::of($row['seconds'] ?? 0));
		}
		$memberCount = count(array_filter(array_keys($members), static fn (string $m): bool => $m !== ''));

		return new CompetenceResult(
			competence: $input->competence,
			indicators: [
				'total_receipts' => Decimal::cents($total),
				'total_fixed_receipts' => Decimal::cents($fixedTotal),
				'total_variable_receipts' => Decimal::cents(Decimal::sub($total, $fixedTotal)),
				'total_fixed_discount' => Decimal::cents($fixedDiscount),
				'fixed_customers_surplus' => Decimal::cents($fixedSurplus),
				'customer_costs' => Decimal::cents($customerCosts),
				'variable_base_after_costs' => Decimal::cents($adminBase),
				'internal_expenses' => Decimal::cents($expenses),
				'minimum_fee' => $fee['minimumCents'],
				'maximum_fee' => $fee['maximumCents'],
				'safety_value' => $fee['safetyCents'],
				'administrative_fee' => $fee['rateCents'],
				'production_base' => Decimal::cents($baseTotal),
				'reserve' => Decimal::cents($reserve),
				'month_surplus' => Decimal::cents($monthSurplus),
				'surplus_invoices' => Decimal::cents($surplusInvoices),
				'underwork_retained' => $plan->underworkRetainedCents,
			],
			referencePercent: (string)$input->referencePercent,
			effectivePercent: $effectivePercent,
			workedSeconds: $seconds,
			memberCount: $memberCount,
			businessDays: $input->businessDays,
			possibleHours: $memberCount * $input->hoursPerDay * $input->businessDays,
			receiptBases: $bases,
			plan: $plan,
			surplusSharesCents: $surplusShares,
			memberBasesCents: $memberBases,
		);
	}
}
