<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Calculation;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceCalculator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CompetenceInput;
use PHPUnit\Framework\TestCase;

/**
 * Hand-computed synthetic competence (values worked out in the comments).
 */
final class CompetenceCalculatorTest extends TestCase {
	private static function input(array $overrides = []): CompetenceInput {
		$args = array_replace([
			'competence' => '2026-10',
			'receipts' => [
				['key' => 'invoice:1', 'customer' => 'client-a', 'amount' => '10000.00'],
				['key' => 'invoice:2', 'customer' => 'client-b', 'amount' => '5000.00', 'gross' => '5000.00', 'fixedDiscountPercent' => '10'],
				['key' => 'transaction:9', 'general' => true, 'amount' => '1000.00'],
			],
			'customerCosts' => ['client-a' => '2000.00'],
			'internalExpenses' => '1500.00',
			'work' => [
				['customer' => 'client-a', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 7200],
				['customer' => 'client-a', 'member' => 'm2', 'seconds' => 3600, 'weight' => 2, 'contractedSeconds' => 7200],
				['customer' => 'client-b', 'member' => 'm1', 'seconds' => 1800, 'weight' => 1, 'contractedSeconds' => 1800],
				['customer' => 'coop', 'member' => 'm1', 'seconds' => 1800, 'weight' => 1, 'contractedSeconds' => 3600],
				['customer' => 'coop', 'member' => 'm2', 'seconds' => 1800, 'weight' => 1, 'contractedSeconds' => 3600],
			],
			'internalMembers' => ['m1', 'm2'],
			'referencePercent' => 25,
			'businessDays' => 21,
		], $overrides);
		return new CompetenceInput(...$args);
	}

	public function testIndicatorsBasesAndMemberTotals(): void {
		$result = (new CompetenceCalculator())->calculate(self::input());

		// T=16000 F=5000 M=11000 C=2000 A=9000 D=1500; safety 2250 between 1500 and 3000.
		self::assertSame([
			'total_receipts' => 1600000,
			'total_fixed_receipts' => 500000,
			'total_variable_receipts' => 1100000,
			'total_fixed_discount' => 50000,
			'fixed_customers_surplus' => 50000,
			'customer_costs' => 200000,
			'variable_base_after_costs' => 900000,
			'internal_expenses' => 150000,
			'minimum_fee' => 150000,
			'maximum_fee' => 300000,
			'safety_value' => 225000,
			'administrative_fee' => 225000,
			// 8000 x 0.75 + 5000 x 0.9 + 1000 x 0.75
			'production_base' => 1125000,
			'reserve' => 75000,
			// 16000 - 2000 - 1500 - 500 - 11250 - 750 + 500
			'month_surplus' => 50000,
			'surplus_invoices' => 0,
			'underwork_retained' => 0,
		], $result->indicators);
		self::assertSame(0, bccomp('25', $result->effectivePercent, 10));
		self::assertSame(200000, $result->receiptBases['invoice:1']['allocatedCostCents']);
		self::assertSame(600000, $result->receiptBases['invoice:1']['baseCents']);
		self::assertSame(450000, $result->receiptBases['invoice:2']['baseCents']);
		self::assertSame(75000, $result->receiptBases['transaction:9']['baseCents']);

		// m1: fixed 4500 + variable 2250 + general 333.33 + surplus 222.22
		// m2: variable 3750 + general 416.67 + surplus 277.78
		self::assertSame(['m1' => 730555, 'm2' => 444445], self::sorted($result->memberBasesCents));
		self::assertSame(['m1' => 22222, 'm2' => 27778], self::sorted($result->surplusSharesCents));
		self::assertSame(
			$result->indicators['production_base'] + $result->indicators['month_surplus'],
			array_sum($result->memberBasesCents),
		);
		self::assertSame(2, $result->memberCount);
		self::assertSame(2 * 8 * 21, $result->possibleHours);
		self::assertSame(0, bccomp('12600', $result->workedSeconds, 0));
	}

	public function testFloorWinsWhenExpensesExceedTheReference(): void {
		$result = (new CompetenceCalculator())->calculate(self::input(['internalExpenses' => '3000.00']));
		// safety 2250 < D 3000: the fee is D and the effective percent is 33.33% > 25%.
		self::assertSame(300000, $result->indicators['administrative_fee']);
		self::assertSame(0, $result->indicators['reserve']);
		self::assertSame(1, bccomp($result->effectivePercent, '33.333', 20));
		self::assertSame(-1, bccomp($result->effectivePercent, '33.334', 20));
	}

	public function testNoInternalExpensesMeansNoAdministrativeDiscount(): void {
		$result = (new CompetenceCalculator())->calculate(self::input(['internalExpenses' => '0']));
		self::assertSame(0, $result->indicators['administrative_fee']);
		self::assertSame('0', $result->effectivePercent);
		self::assertSame(800000, $result->receiptBases['invoice:1']['baseCents']);
	}

	public function testExpensesWithoutVariableBaseBlock(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('Base administrativa indisponível na competência 2026-10');
		(new CompetenceCalculator())->calculate(self::input([
			'receipts' => [['key' => 'invoice:1', 'customer' => 'client-a', 'amount' => '1000.00']],
			'customerCosts' => ['client-a' => '1000.00'],
		]));
	}

	public function testEmptyCompetenceBlocks(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('Sem movimentações financeiras elegíveis');
		(new CompetenceCalculator())->calculate(self::input(['receipts' => []]));
	}

	public function testDuplicateReceiptBlocks(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('Movimentação repetida');
		(new CompetenceCalculator())->calculate(self::input(['receipts' => [
			['key' => 'invoice:1', 'customer' => 'client-a', 'amount' => '10.00'],
			['key' => 'invoice:1', 'customer' => 'client-a', 'amount' => '10.00'],
		]]));
	}

	public function testSurplusInvoicesAreSplitAmongInternalMembers(): void {
		$result = (new CompetenceCalculator())->calculate(self::input(['surplusDistributed' => '162.00']));
		// pool 500 + 162 = 662 split 7200:9000 -> 294.22 and 367.78
		self::assertSame(['m1' => 29422, 'm2' => 36778], self::sorted($result->surplusSharesCents));
	}

	public function testHalfCentTiesInTotalsRoundAwayFromZero(): void {
		// A=3000 D=1000: the floor wins, variable base is exactly 2000.
		// Fixed discount 100.05 x 10% = 10.005, which is also the surplus.
		$result = (new CompetenceCalculator())->calculate(self::input([
			'receipts' => [
				['key' => 'f', 'customer' => 'cf', 'amount' => '100.05', 'fixedDiscountPercent' => '10'],
				['key' => 'v', 'customer' => 'cv', 'amount' => '3000.00'],
			],
			'customerCosts' => [],
			'internalExpenses' => '1000.00',
			'work' => [
				['customer' => 'cf', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
				['customer' => 'cv', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
				['customer' => 'coop', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
			],
			'internalMembers' => ['m1'],
		]));

		self::assertSame(100000, $result->indicators['administrative_fee']);
		self::assertSame(200000, $result->receiptBases['v']['baseCents']);
		self::assertSame(0, bccomp('2000', $result->receiptBases['v']['base'], 20));
		self::assertSame(1001, $result->indicators['month_surplus']);
	}

	public function testPoolTiesStayExactWhenRowBasesDoNotTerminate(): void {
		// A=600 D=500: factor 1/6. Variable pool 300.03/6 = 50.005 -> 50.01,
		// although each row (16.668333..., 33.336666...) does not terminate.
		$result = (new CompetenceCalculator())->calculate(self::input([
			'receipts' => [
				['key' => 'a', 'customer' => 'c1', 'amount' => '100.01'],
				['key' => 'b', 'customer' => 'c2', 'amount' => '200.02'],
				['key' => 'g', 'general' => true, 'amount' => '299.97'],
			],
			'customerCosts' => [],
			'internalExpenses' => '500.00',
			'work' => [
				['customer' => 'c1', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
				['customer' => 'c2', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
			],
			'internalMembers' => [],
		]));

		self::assertSame(50000, $result->indicators['administrative_fee']);
		self::assertSame(10000, $result->indicators['production_base']);
		// 50.005 -> 5001 and general 299.97/6 = 49.995 -> 5000
		self::assertSame(['m1' => 10001], $result->plan->amountsCents);
	}

	public function testUnderworkProrationKeepsPoolTiesExact(): void {
		// A=300 D=200 -> factor 1/3; variable net 20.02 x 1/3 x 3/4 = 5.005 -> 5.01.
		$result = (new CompetenceCalculator())->calculate(self::input([
			'receipts' => [
				['key' => 'a', 'customer' => 'c1', 'amount' => '20.02'],
				['key' => 'g', 'general' => true, 'amount' => '279.98'],
				['key' => 'f', 'customer' => 'cf', 'amount' => '100.05', 'fixedDiscountPercent' => '10'],
			],
			'customerCosts' => [],
			'internalExpenses' => '200.00',
			'work' => [
				['customer' => 'c1', 'member' => 'm1', 'seconds' => 3, 'weight' => 1, 'contractedSeconds' => 4],
				['customer' => 'c1', 'member' => 'm2', 'seconds' => 0, 'weight' => 1, 'contractedSeconds' => 4],
				['customer' => 'cf', 'member' => 'm2', 'seconds' => 10, 'weight' => 1, 'contractedSeconds' => 10],
				['customer' => 'int', 'member' => 'm1', 'seconds' => 5, 'weight' => 1, 'contractedSeconds' => 5],
			],
			'internalMembers' => ['m1'],
		]));

		self::assertSame(1001, $result->indicators['month_surplus']);
		self::assertSame(5742, $result->memberBasesCents['m1']);
	}

	public function testFeeAboveTheAdministrativeBaseBlocks(): void {
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage('Capital elegível insuficiente');
		(new CompetenceCalculator())->calculate(self::input([
			'receipts' => [['key' => 'a', 'customer' => 'c1', 'amount' => '1000000.00']],
			'customerCosts' => [],
			'internalExpenses' => '1000000.01',
			'work' => [['customer' => 'c1', 'member' => 'm1', 'seconds' => 1, 'weight' => 1, 'contractedSeconds' => 1]],
			'internalMembers' => ['m1'],
		]));
	}

	public function testFloatInputsDoNotLeakBinaryNoise(): void {
		// Legacy rows arrive as floats; 21986.5 x 25% = 5496.625 must round to 5496.63.
		$result = (new CompetenceCalculator())->calculate(self::input([
			'receipts' => [
				['key' => 'r1', 'customer' => 'c1', 'amount' => 4798.94],
				['key' => 'r2', 'customer' => 'c1', 'amount' => 5929.13],
				['key' => 'r3', 'customer' => 'c1', 'amount' => 8856.55],
				['key' => 'r4', 'customer' => 'c2', 'amount' => 2519.81],
			],
			'customerCosts' => ['c2' => 117.93],
			'internalExpenses' => 2771.76,
			'work' => [
				['customer' => 'c1', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
				['customer' => 'c2', 'member' => 'm1', 'seconds' => 3600, 'weight' => 1, 'contractedSeconds' => 3600],
			],
			'internalMembers' => ['m1'],
		]));

		self::assertSame(2198650, $result->indicators['variable_base_after_costs']);
		self::assertSame(549663, $result->indicators['administrative_fee']);
	}

	public function testResultIsIndependentOfInputOrder(): void {
		$base = self::input();
		$reversed = self::input([
			'receipts' => array_reverse($base->receipts),
			'work' => array_reverse($base->work),
			'internalMembers' => array_reverse($base->internalMembers),
		]);
		$calculator = new CompetenceCalculator();
		self::assertSame(
			self::sorted($calculator->calculate($base)->memberBasesCents),
			self::sorted($calculator->calculate($reversed)->memberBasesCents),
		);
	}

	/**
	 * @param array<string, int> $values
	 * @return array<string, int>
	 */
	private static function sorted(array $values): array {
		ksort($values);
		return $values;
	}
}
