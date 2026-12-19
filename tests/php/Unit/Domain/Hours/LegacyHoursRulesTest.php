<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\KimaiTimesheetMapper;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\LegacyHoursRules;
use PHPUnit\Framework\TestCase;

/**
 * Pins the legacy ETL rules (producao-cooperativista,
 * src/Service/ProducaoCooperativista.php unless another file is named) with
 * synthetic Kimai timesheets. Hours in seconds.
 */
final class LegacyHoursRulesTest extends TestCase {
	private const H = 3600;
	private const INTERNAL = [90 => true, 91 => true];

	/** @return array<string, mixed> */
	private static function project(int $budget, ?string $start = null, ?string $end = null, ?string $budgetType = null): array {
		return ['timeBudget' => $budget, 'start' => $start, 'end' => $end, 'budgetType' => $budgetType];
	}

	/**
	 * @param list<array<string, mixed>> $sheets
	 * @return list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int, kimaiCustomerId: int, userId: int, userAlias: string}>
	 */
	private static function entries(array $sheets, array $aliases = []): array {
		foreach ($sheets as &$sheet) {
			$sheet['user']['alias'] = $aliases[$sheet['user']['id']] ?? $sheet['user']['alias'];
		}
		unset($sheet);
		// Kimai customers 1000/1001 → external contact 50, 1002 → 51; 2000/2001 → internal contacts 90/91.
		return KimaiTimesheetMapper::map($sheets, '2026-03', 'id',
			['10' => 1, '11' => 2, '12' => 3],
			['1000' => 50, '1001' => 50, '1002' => 51, '2000' => 90, '2001' => 91])['entries'];
	}

	/**
	 * Lines 321-341 (`projetosAtivosNoMes`: start null or ≤ month end, end
	 * null or ≥ month start, time_budget > 0) joined by the external hours
	 * query at lines 384-387; internal hours (lines 232-279) join every
	 * project of the internal customers.
	 */
	public function testExternalHoursCountOnlyOnBudgetedActiveProjects(): void {
		$entries = self::entries([
			KimaiTimesheetMapperTest::sheet(1, 10, 100, 1000, 2 * self::H), // budgeted, active
			KimaiTimesheetMapperTest::sheet(2, 10, 101, 1000, 3 * self::H), // no budget
			KimaiTimesheetMapperTest::sheet(3, 11, 102, 1000, 1 * self::H), // budgeted, ended in February
			KimaiTimesheetMapperTest::sheet(4, 11, 103, 1002, 1 * self::H), // budgeted, starts in April
			KimaiTimesheetMapperTest::sheet(5, 12, 200, 2000, 4 * self::H), // internal, no budget: counts
			KimaiTimesheetMapperTest::sheet(6, 12, 104, 1002, 1 * self::H), // budgeted, open-ended
		]);
		$projects = [
			100 => self::project(10 * self::H, '2026-01-01', '2026-03-01'),
			101 => self::project(0),
			102 => self::project(10 * self::H, null, '2026-02-28'),
			103 => self::project(10 * self::H, '2026-04-01'),
			104 => self::project(10 * self::H, '2026-03-31'),
		];
		$result = LegacyHoursRules::countable($entries, self::INTERNAL, $projects, '2026-03');
		self::assertSame([1, 5, 6], array_column($result['entries'], 'row'));
		self::assertSame(3, $result['dropped']);
	}

	public function testExternalEntryWithoutProjectDetailIsAnError(): void {
		$this->expectException(DomainException::class);
		LegacyHoursRules::countable(self::entries([KimaiTimesheetMapperTest::sheet(1, 10, 100, 1000, 60)]),
			self::INTERNAL, [], '2026-03');
	}

	/** Lines 326-338 compare dates; Projects.php:105-113 parses start/end as 'Y-m-d'. */
	public function testActivityInMonth(): void {
		self::assertTrue(LegacyHoursRules::isActiveInMonth(self::project(1), '2026-02'));
		self::assertTrue(LegacyHoursRules::isActiveInMonth(self::project(1, '2026-02-28', '2026-02-01'), '2026-02'));
		self::assertTrue(LegacyHoursRules::isActiveInMonth(self::project(1, '2026-02-28T10:00:00-0300'), '2026-02'));
		self::assertFalse(LegacyHoursRules::isActiveInMonth(self::project(1, '2026-03-01'), '2026-02'));
		self::assertFalse(LegacyHoursRules::isActiveInMonth(self::project(1, null, '2026-01-31'), '2026-02'));
		$this->expectException(DomainException::class);
		LegacyHoursRules::isActiveInMonth(self::project(1, 'soon'), '2026-02');
	}

	/** CASE at lines 350-355: worked above both budgets, else the larger budget. */
	public function testProjectContractIsTheGreatestOfWorkedAndBudgets(): void {
		self::assertSame(12 * self::H, LegacyHoursRules::projectContract(12 * self::H, 10 * self::H, 5 * self::H));
		self::assertSame(10 * self::H, LegacyHoursRules::projectContract(8 * self::H, 10 * self::H, 5 * self::H));
		self::assertSame(20 * self::H, LegacyHoursRules::projectContract(8 * self::H, 10 * self::H, 20 * self::H));
		self::assertSame(10 * self::H, LegacyHoursRules::projectContract(10 * self::H, 10 * self::H, 0));
		self::assertSame(20 * self::H, LegacyHoursRules::projectContract(20 * self::H, 10 * self::H, 20 * self::H));
	}

	/**
	 * Rows ordered by c.id, u.alias (lines 402-403), each carrying its
	 * project's contract (lines 343-367, 384-387); the planner keeps the
	 * first row's contract per customer
	 * (akaunting-module/Domain/Calculation/ProductionDistributionPlanner.php:77).
	 * Not max(customer budget, Σ project budgets).
	 */
	public function testCustomerContractIsTheFirstLegacyRowsProjectContract(): void {
		// User 11 "ana" sorts before user 10 "Bruna" (case-insensitive collation).
		$entries = self::entries([
			KimaiTimesheetMapperTest::sheet(1, 10, 104, 1000, 7 * self::H),
			KimaiTimesheetMapperTest::sheet(2, 11, 100, 1000, 9 * self::H),
			KimaiTimesheetMapperTest::sheet(3, 10, 100, 1000, 3 * self::H),
			KimaiTimesheetMapperTest::sheet(4, 12, 105, 1002, 1 * self::H),
			KimaiTimesheetMapperTest::sheet(5, 12, 200, 2000, 4 * self::H),
		], [10 => 'Bruna', 11 => 'ana']);
		$contracts = LegacyHoursRules::contracts($entries, self::INTERNAL,
			[100 => 10 * self::H, 104 => 20 * self::H, 105 => 2 * self::H], [1000 => 5 * self::H, 1002 => 6 * self::H]);
		// Contact 50: project 100 (ana's) worked 12h by everyone > 10h budget > 5h customer budget.
		// Contact 51: project 105 worked 1h, budget 2h < customer budget 6h. Internal: none.
		self::assertSame([50 => 12 * self::H, 51 => 6 * self::H], $contracts);
	}

	/** *_general_ci compares uppercase weights: "_" (0x5F) sorts after letters, so "aab" < "a_b". */
	public function testAliasOrderFollowsUppercaseCollationWeights(): void {
		$entries = self::entries([
			KimaiTimesheetMapperTest::sheet(1, 10, 100, 1000, 1 * self::H),
			KimaiTimesheetMapperTest::sheet(2, 11, 104, 1000, 1 * self::H),
		], [10 => 'a_b', 11 => 'aab']);
		$contracts = LegacyHoursRules::contracts($entries, self::INTERNAL,
			[100 => 3 * self::H, 104 => 7 * self::H], [1000 => 0]);
		self::assertSame([50 => 7 * self::H], $contracts);
	}

	public function testFirstUserWithSeveralProjectsAndSeveralKimaiCustomers(): void {
		$entries = self::entries([
			KimaiTimesheetMapperTest::sheet(1, 10, 107, 1001, 1 * self::H),
			KimaiTimesheetMapperTest::sheet(2, 11, 106, 1000, 1 * self::H),
			KimaiTimesheetMapperTest::sheet(3, 11, 101, 1000, 1 * self::H),
		], [10 => 'Aaron', 11 => 'Zoe']);
		// Contact 50 comes from Kimai customers 1000 and 1001: c.id 1000 first, then Zoe's lowest project 101.
		$contracts = LegacyHoursRules::contracts($entries, self::INTERNAL,
			[101 => 3 * self::H, 106 => 8 * self::H, 107 => 9 * self::H], [1000 => 0, 1001 => 0]);
		self::assertSame([50 => 3 * self::H], $contracts);
	}

	/** Kimai budgetType is never read (src/Service/Kimai/Source/Projects.php:66-69, Customers.php:69-72). */
	public function testBudgetTypeIsIgnored(): void {
		$entries = self::entries([KimaiTimesheetMapperTest::sheet(1, 10, 100, 1000, self::H)]);
		foreach ([null, 'month'] as $type) {
			$project = self::project(5 * self::H, budgetType: $type);
			self::assertCount(1, LegacyHoursRules::countable($entries, [], [100 => $project], '2026-03')['entries']);
			self::assertSame([50 => 5 * self::H], LegacyHoursRules::contracts($entries, [],
				[100 => LegacyHoursRules::budget($project['timeBudget'])], [1000 => 0]));
		}
		self::assertSame(0, LegacyHoursRules::budget(-5));
		self::assertSame(0, LegacyHoursRules::budget('3600'));
	}

	/**
	 * Internal total subquery (lines 242-250): the internal work is one contract equal to its
	 * total, counted once (as when it sits under one customer reference), split per contact.
	 */
	public function testInternalContractsAddUpToTheInternalTotalOnce(): void {
		$contracts = LegacyHoursRules::internalContracts([50 => 9 * self::H, 90 => 3 * self::H, 91 => 1 * self::H], self::INTERNAL);
		self::assertSame([90 => 3 * self::H, 91 => 1 * self::H], $contracts);
		self::assertSame(4 * self::H, array_sum($contracts));
		self::assertSame([], LegacyHoursRules::internalContracts([50 => self::H], self::INTERNAL));
		self::assertSame([90 => self::H], LegacyHoursRules::internalContracts([90 => self::H, 91 => 0], self::INTERNAL));
	}
}
