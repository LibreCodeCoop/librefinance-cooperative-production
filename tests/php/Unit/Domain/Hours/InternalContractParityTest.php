<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\DistributionPlanner;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ContractedHours;
use PHPUnit\Framework\TestCase;

/**
 * Hours → distribution, end to end on synthetic data, against the legacy
 * planner (producao-cooperativista, ProductionDistributionPlanner::plan):
 * contracts keyed by customer reference, first row's total_cliente each;
 * the variable pool scaled by Σworked ÷ Σcontracted when below one.
 *
 * Synthetic month: external customer "ext" contracted 100 h and worked 60 h
 * (member a 30 h, member b 30 h); internal work 40 h on two internal
 * contacts (a 20 h on 90, c 20 h on 91). Variable pool 1400.00, weights 1.
 */
final class InternalContractParityTest extends TestCase {
	private const H = 3600;
	private const POOL_CENTS = 140000;

	/** @return list<array{customer: string, member: string, seconds: int, weight: int, contractedSeconds: int}> */
	private static function moduleWork(): array {
		$worked = [50 => 60 * self::H, 90 => 20 * self::H, 91 => 20 * self::H];
		$contracts = ContractedHours::forKernel(ContractedHours::effective([
			['contact_id' => '50', 'source' => ContractedHours::KIMAI, 'seconds' => (string)(100 * self::H)],
		]), $worked, [90 => true, 91 => true]);
		$row = static fn (int $contact, string $member, int $hours): array => ['customer' => (string)$contact,
			'member' => $member, 'seconds' => $hours * self::H, 'weight' => 1, 'contractedSeconds' => $contracts[$contact] ?? 0];
		return [$row(50, 'a', 30), $row(50, 'b', 30), $row(90, 'a', 20), $row(91, 'c', 20)];
	}

	/**
	 * The legacy rule itself: rows carry total_cliente; the first row of each
	 * customer reference gives its contract.
	 *
	 * @param list<array{ref: string, member: string, hours: int, total: int}> $rows
	 * @return array{0: int, 1: array<string, int>} distributed cents, weighted hours per member
	 */
	private static function legacy(array $rows): array {
		$contracted = [];
		$worked = 0;
		$weights = [];
		foreach ($rows as $r) {
			$contracted[$r['ref']] ??= $r['total'];
			$worked += $r['hours'];
			$weights[$r['member']] = ($weights[$r['member']] ?? 0) + $r['hours'];
		}
		$total = array_sum($contracted);
		$cents = $worked < $total ? intdiv(self::POOL_CENTS * $worked, $total) : self::POOL_CENTS;
		return [$cents, $weights];
	}

	public function testInternalWorkIsContractedOnceAsInTheLegacyStatements(): void {
		// Internal work under one customer reference (the legacy statements): total_cliente = 40 h once.
		[$legacyCents, $weights] = self::legacy([
			['ref' => 'ext', 'member' => 'a', 'hours' => 30, 'total' => 100],
			['ref' => 'ext', 'member' => 'b', 'hours' => 30, 'total' => 100],
			['ref' => 'int', 'member' => 'a', 'hours' => 20, 'total' => 40],
			['ref' => 'int', 'member' => 'c', 'hours' => 20, 'total' => 40],
		]);
		self::assertSame(100000, $legacyCents); // 1400.00 × 100 h ÷ 140 h

		$plan = (new DistributionPlanner())->plan([['customer' => '50', 'base' => '1400.00']], self::moduleWork());
		self::assertSame($legacyCents, $plan->variableAllocatedCents);
		self::assertSame(self::POOL_CENTS - $legacyCents, $plan->underworkRetainedCents);
		// Shares by weighted hours, as the legacy: a 50 h, b 30 h, c 20 h of 100 h.
		self::assertSame(['a' => 50, 'b' => 30, 'c' => 20], $weights);
		self::assertSame(['a' => 50000, 'b' => 30000, 'c' => 20000], $plan->amountsCents);
	}

	public function testSeveralInternalContactsDoNotMultiplyTheInternalContract(): void {
		// The legacy SQL keyed by two distinct internal references would count the 40 h twice
		// (contracted 180 h) and withhold 622.22 although nobody worked less than contracted.
		[$keyedTwice] = self::legacy([
			['ref' => 'ext', 'member' => 'a', 'hours' => 30, 'total' => 100],
			['ref' => 'ext', 'member' => 'b', 'hours' => 30, 'total' => 100],
			['ref' => 'int-1', 'member' => 'a', 'hours' => 20, 'total' => 40],
			['ref' => 'int-2', 'member' => 'c', 'hours' => 20, 'total' => 40],
		]);
		self::assertSame(77777, $keyedTwice);
		$plan = (new DistributionPlanner())->plan([['customer' => '50', 'base' => '1400.00']], self::moduleWork());
		self::assertSame(100000, $plan->variableAllocatedCents);
		self::assertSame(40000, $plan->underworkRetainedCents);
	}

	public function testOnlyInternalWorkRetainsNothing(): void {
		$work = array_values(array_filter(self::moduleWork(), static fn (array $r): bool => $r['customer'] !== '50'));
		$plan = (new DistributionPlanner())->plan([['customer' => '50', 'base' => '1400.00']], $work);
		self::assertSame(0, $plan->underworkRetainedCents);
		self::assertSame(['a' => 70000, 'c' => 70000], $plan->amountsCents);
	}
}
