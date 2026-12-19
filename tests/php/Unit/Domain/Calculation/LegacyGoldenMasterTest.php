<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Calculation;

use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\AdministrativeRate;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CentAllocator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CustomerCostAllocator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\DistributionPlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The 21 synthetic golden cases of the legacy producao-cooperativista ETL
 * (tests/fixtures/calculation-v1.json, copied unchanged). Every expected cent
 * and every error must match; expected values are never rewritten here.
 */
final class LegacyGoldenMasterTest extends TestCase {
	private const FIXTURE = __DIR__ . '/../../../../fixtures/calculation-v1.json';

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function cases(): iterable {
		$manifest = json_decode((string)file_get_contents(self::FIXTURE), true, 512, JSON_THROW_ON_ERROR);
		self::assertSame(1, $manifest['schema_version']);
		foreach ($manifest['cases'] as $case) {
			yield $case['id'] => [$case];
		}
	}

	public function testFixtureStillHasTheLegacyCaseCount(): void {
		self::assertCount(21, iterator_to_array(self::cases()));
	}

	/** @param array<string, mixed> $case */
	#[DataProvider('cases')]
	public function testMatchesLegacyGoldenCase(array $case): void {
		if (isset($case['error'])) {
			$this->expectException($case['error']['class']);
			$this->expectExceptionMessage($case['error']['contains']);
			self::evaluate($case);
			return;
		}
		self::assertSame(self::canonical($case['expected']), self::canonical(self::evaluate($case)));
	}

	public function testDistributionIgnoresInputOrder(): void {
		foreach (self::cases() as [$case]) {
			if ($case['kind'] !== 'distribution' || isset($case['error'])) {
				continue;
			}
			$reversed = $case;
			$reversed['input']['incomes'] = array_reverse($case['input']['incomes']);
			$reversed['input']['work'] = array_reverse($case['input']['work']);
			self::assertSame(self::canonical(self::evaluate($case)), self::canonical(self::evaluate($reversed)), $case['id']);
		}
	}

	/**
	 * @param array<string, mixed> $case
	 * @return array<string, mixed>
	 */
	private static function evaluate(array $case): array {
		$input = $case['input'];
		return match ($case['kind']) {
			'distribution' => self::distribution($input),
			'admin-rate' => self::administrativeRate($input),
			'customer-cost' => ['amounts_cents' => (new CustomerCostAllocator())->allocate(self::receipts($input['invoices']), $input['costs'])],
			'unmatched-costs' => ['amounts_cents' => (new CustomerCostAllocator())->unmatchedCosts(self::receipts($input['invoices']), $input['costs'])],
			'round-cents' => ['cents' => Decimal::cents($input['amount'])],
			'allocate-cents' => ['amounts_cents' => (new CentAllocator())->allocate($input['amount'], $input['weights'])],
			default => throw new \LogicException('Unsupported case kind ' . $case['kind']),
		};
	}

	/**
	 * Legacy row keys to the module's kernel keys.
	 *
	 * @param array<string, mixed> $input
	 * @return array<string, mixed>
	 */
	private static function distribution(array $input): array {
		$incomes = array_map(static fn (array $row): array => [
			'customer' => $row['customer_reference'] ?? '',
			'base' => $row['base_producao'] ?? null,
			'fixedDiscount' => $row['percentual_desconto_fixo'] ?? false,
			'general' => $row['general_income'] ?? false,
		], $input['incomes']);
		$work = array_map(static fn (array $row): array => [
			'customer' => $row['customer_reference'] ?? '',
			'member' => $row['tax_number'] ?? '',
			'seconds' => $row['trabalhado'] ?? 0,
			'weight' => $row['peso'] ?? 1,
			'contractedSeconds' => $row['total_cliente'] ?? 0,
		], $input['work']);
		$plan = (new DistributionPlanner())->plan($incomes, $work);
		return [
			'amounts_cents' => $plan->amountsCents,
			'fixed_eligible_cents' => $plan->fixedEligibleCents,
			'variable_eligible_cents' => $plan->variableEligibleCents,
			'variable_allocated_cents' => $plan->variableAllocatedCents,
		];
	}

	/**
	 * @param array<string, mixed> $input
	 * @return array<string, int>
	 */
	private static function administrativeRate(array $input): array {
		$result = (new AdministrativeRate())->evaluate($input['eligible_base'], $input['expenses'], $input['reference_percent']);
		return [
			'minimum_cents' => $result['minimumCents'],
			'maximum_cents' => $result['maximumCents'],
			'safety_cents' => $result['safetyCents'],
			'rate_cents' => $result['rateCents'],
			'effective_percent_basis_points' => Decimal::cents($result['effectivePercent']),
		];
	}

	/**
	 * @param array<int|string, array<string, mixed>> $invoices
	 * @return array<int|string, array<string, mixed>>
	 */
	private static function receipts(array $invoices): array {
		return array_map(static fn (array $row): array => [
			'customer' => $row['customer_reference'] ?? '',
			'amount' => $row['amount'] ?? 0,
		], $invoices);
	}

	/**
	 * @param array<mixed> $value
	 * @return array<mixed>
	 */
	private static function canonical(array $value): array {
		foreach ($value as &$item) {
			if (is_array($item)) {
				$item = self::canonical($item);
			}
		}
		unset($item);
		if (!array_is_list($value)) {
			ksort($value, SORT_STRING);
		}
		return $value;
	}
}
