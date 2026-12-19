<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

use DomainException;

/**
 * Which worked hours count and how much is contracted, as the legacy ETL
 * (producao-cooperativista, src/Service/ProducaoCooperativista.php) reads its
 * Kimai mirror. No I/O. Line references are to that file unless noted.
 *
 * - External customers count only the hours of projects that have a time
 *   budget (> 0) and are active in the month (start/end overlap it)
 *   (`projetosAtivosNoMes`, lines 321-341, joined by the hours query at
 *   lines 384-387). Internal customers count every project (lines 232-279).
 * - The contract of a project is the greatest of the month's worked time on
 *   it (every user), its budget and its customer's budget (CASE at lines
 *   350-355). Each hours row carries the contract of its project; the
 *   distribution planner takes, per customer, the contract of the customer's
 *   first row (akaunting-module/Domain/Calculation/ProductionDistributionPlanner.php:77),
 *   rows being ordered by Kimai customer ID, then user alias (lines 402-403).
 * - The internal customers together are contracted the month's total on all
 *   internal customers, once (subquery at lines 242-250, used at line 264;
 *   see {@see self::internalContracts}).
 * - Kimai's budgetType (monthly or total budget) is never read: timeBudget is
 *   taken as the month's budget (src/Service/Kimai/Source/Projects.php:66-69,
 *   Customers.php:69-72).
 */
final class LegacyHoursRules {
	/**
	 * Legacy activity filter (lines 326-338): start null or ≤ last day of the
	 * month, end null or ≥ first day. Kimai serializes project start/end as
	 * dates (the legacy parses them with 'Y-m-d', Projects.php:105-113); a
	 * time part is ignored.
	 *
	 * @param array<string, mixed> $project Kimai project detail
	 */
	public static function isActiveInMonth(array $project, string $competence): bool {
		$first = $competence . '-01';
		$last = date('Y-m-t', (int)strtotime($first . 'T12:00:00Z'));
		$start = self::date($project['start'] ?? null);
		$end = self::date($project['end'] ?? null);
		return ($start === null || $start <= $last) && ($end === null || $end >= $first);
	}

	/** Kimai time budget in seconds; anything but a positive integer is no budget. */
	public static function budget(mixed $value): int {
		return is_int($value) && $value > 0 ? $value : 0;
	}

	/**
	 * Keep the entries that the legacy counts: every entry of an internal
	 * contact; of external contacts, only entries on projects with a budget
	 * that are active in the month.
	 *
	 * @template T of array{contactId: int, projectId: int}
	 * @param list<T> $entries
	 * @param array<int, true> $internal internal contact IDs
	 * @param array<int, array<string, mixed>> $projects Kimai project ID → project detail, for every external entry
	 * @return array{entries: list<T>, dropped: int}
	 */
	public static function countable(array $entries, array $internal, array $projects, string $competence): array {
		$kept = [];
		$dropped = 0;
		foreach ($entries as $e) {
			if (!isset($internal[$e['contactId']])) {
				$project = $projects[$e['projectId']] ?? null;
				if ($project === null) {
					throw new DomainException('kimai_invalid_response');
				}
				if (self::budget($project['timeBudget'] ?? null) === 0 || !self::isActiveInMonth($project, $competence)) {
					$dropped++;
					continue;
				}
			}
			$kept[] = $e;
		}
		return ['entries' => $kept, 'dropped' => $dropped];
	}

	/**
	 * Contracted seconds per external contact, from the countable entries.
	 * A contact mapped from several Kimai customers takes the lowest Kimai
	 * customer ID (legacy rows ordered by c.id, keyed by customer reference).
	 * Within that customer, the first row is the user with the smallest alias
	 * (case-insensitive; ties by user ID). The MariaDB *_general_ci collation
	 * of the legacy compares uppercase weights, so it is approximated with
	 * mb_strtoupper and byte order: equal for ASCII aliases (including
	 * "_" and other symbols between "Z" and "a"), but accented aliases may
	 * sort differently (the
	 * collation also folds accents; see docs/CALCULATION.md). When that
	 * user worked projects of different contracts the legacy order is
	 * undefined (rows grouped by contract, not ordered by it); the lowest
	 * project ID is taken.
	 *
	 * @param list<array{contactId: int, projectId: int, kimaiCustomerId: int, userId: int, userAlias: string, seconds: int}> $entries
	 * @param array<int, true> $internal internal contact IDs (no contract derived)
	 * @param array<int, int> $projectBudgets Kimai project ID → time budget seconds
	 * @param array<int, int> $customerBudgets Kimai customer ID → time budget seconds
	 * @return array<int, int> contact ID → contracted seconds
	 */
	public static function contracts(array $entries, array $internal, array $projectBudgets, array $customerBudgets): array {
		$workedByProject = [];
		$first = [];
		foreach ($entries as $e) {
			if (isset($internal[$e['contactId']])) {
				continue;
			}
			$workedByProject[$e['projectId']] = ($workedByProject[$e['projectId']] ?? 0) + $e['seconds'];
			$key = [$e['kimaiCustomerId'], mb_strtoupper($e['userAlias']), $e['userId'], $e['projectId']];
			if (!isset($first[$e['contactId']]) || self::before($key, $first[$e['contactId']])) {
				$first[$e['contactId']] = $key;
			}
		}
		$contracts = [];
		foreach ($first as $contactId => [$customerId, , , $projectId]) {
			$contracts[$contactId] = self::projectContract($workedByProject[$projectId],
				$projectBudgets[$projectId] ?? 0, $customerBudgets[$customerId] ?? 0);
		}
		ksort($contracts);
		return $contracts;
	}

	/**
	 * Legacy CASE (lines 350-355): worked if above both budgets, else the
	 * project budget if above the customer's, else the customer budget —
	 * that is, the greatest of the three.
	 */
	public static function projectContract(int $worked, int $projectBudget, int $customerBudget): int {
		if ($worked > $projectBudget && $worked > $customerBudget) {
			return $worked;
		}
		return $projectBudget > $customerBudget ? $projectBudget : $customerBudget;
	}

	/**
	 * Contract of every internal contact that has hours: its own worked
	 * seconds, so the internal customers together are contracted exactly the
	 * competence's internal total, once.
	 *
	 * The legacy computes one contract for the whole internal work: the
	 * month's total on all internal customers (subquery at lines 242-250).
	 * Its rows carry that total (line 264) and the planner keys contracts by
	 * customer reference (Kimai vat_id), so the total is counted once when
	 * the internal work sits under a single reference, and once per distinct
	 * reference otherwise. The legacy statements show the first case (no
	 * production withheld on internal work); the second is a keying accident
	 * of the SQL, not a rule: with several internal customers it would
	 * withhold most of the variable pool as underwork although nobody worked
	 * less than contracted. Internal work therefore never lowers the
	 * worked ÷ contracted ratio.
	 *
	 * @param array<int, int> $secondsByContact contact ID → worked seconds of the competence
	 * @param array<int, true> $internal internal contact IDs
	 * @return array<int, int> internal contact ID → contracted seconds
	 */
	public static function internalContracts(array $secondsByContact, array $internal): array {
		return array_filter(array_intersect_key($secondsByContact, $internal), static fn (int $s): bool => $s > 0);
	}

	/**
	 * @param array{0: int, 1: string, 2: int, 3: int} $a
	 * @param array{0: int, 1: string, 2: int, 3: int} $b
	 */
	private static function before(array $a, array $b): bool {
		return ($a[0] <=> $b[0] ?: strcmp($a[1], $b[1]) <=> 0 ?: $a[2] <=> $b[2] ?: $a[3] <=> $b[3]) < 0;
	}

	private static function date(mixed $value): ?string {
		if ($value === null || $value === '') {
			return null;
		}
		if (!is_string($value) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}/', $value)) {
			throw new DomainException('kimai_invalid_response');
		}
		return substr($value, 0, 10);
	}
}
