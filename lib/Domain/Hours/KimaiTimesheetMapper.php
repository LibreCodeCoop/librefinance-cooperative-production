<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Hours;

/**
 * Maps Kimai timesheets (fetched with `full=true`, so user and project with
 * its customer are expanded objects) to member × LibreFinance customer
 * entries. No I/O: members and customers come as lookup tables.
 *
 * Like the legacy ETL, running entries (no end) are not imported, and a
 * timesheet belongs to the competence of its begin. Every unlinked Kimai
 * user and unmapped Kimai customer is reported once; any error rejects the
 * competence.
 */
final class KimaiTimesheetMapper {
	public const USER_FIELDS = ['id', 'username', 'accountNumber'];

	/**
	 * @param list<array<string, mixed>> $timesheets
	 * @param 'id'|'username'|'accountNumber' $userField Kimai user attribute stored in the member link
	 * @param array<string, int> $members link value (the user field) → member ID
	 * @param array<string, int> $customers Kimai customer ID → LibreFinance contact ID
	 * @return array{entries: list<array{row: int, memberId: int, contactId: int, seconds: int}>, skipped: int,
	 *     projects: array<int, int>, kimaiCustomers: array<int, int>}
	 *     projects: Kimai project ID → Kimai customer ID; kimaiCustomers: Kimai customer ID → contact ID, both of imported entries
	 * @throws ImportErrors
	 */
	public static function map(array $timesheets, string $competence, string $userField,
		array $members, array $customers): array {
		$entries = [];
		$errors = [];
		$reported = [];
		$skipped = 0;
		$projects = [];
		$kimaiCustomers = [];
		$fail = static function (int $row, string $column, string $code, string $reference)
			use (&$errors, &$reported): void {
			$key = $column . "\0" . $code . "\0" . $reference;
			if (!isset($reported[$key])) {
				$reported[$key] = true;
				$errors[] = ['row' => $row, 'column' => $column, 'code' => $code, 'reference' => $reference];
			}
		};
		foreach ($timesheets as $sheet) {
			$id = is_int($sheet['id'] ?? null) ? $sheet['id'] : 0;
			$begin = $sheet['begin'] ?? null;
			if (!is_string($begin) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T/', $begin)) {
				$fail($id, 'begin', 'invalid_timesheet', (string)$id);
				continue;
			}
			if (($sheet['end'] ?? null) === null) {
				$skipped++;
				continue;
			}
			if (substr($begin, 0, 7) !== $competence) {
				$fail($id, 'begin', 'outside_competence', (string)$id);
				continue;
			}
			$duration = $sheet['duration'] ?? null;
			if (!is_int($duration) || $duration < 0 || $duration > Duration::MAX_SECONDS) {
				$fail($id, 'duration', 'invalid_duration', (string)$id);
				continue;
			}
			if ($duration === 0) {
				$skipped++;
				continue;
			}
			$user = $sheet['user'] ?? null;
			$userId = is_array($user) ? ($user['id'] ?? null) : $user;
			$userKey = is_array($user) ? ($user[$userField] ?? null) : ($userField === 'id' ? $user : null);
			if (is_int($userKey)) {
				$userKey = (string)$userKey;
			}
			$project = $sheet['project'] ?? null;
			$customer = is_array($project) ? ($project['customer'] ?? null) : null;
			$customerId = is_array($customer) ? ($customer['id'] ?? null) : $customer;
			$projectId = is_array($project) ? ($project['id'] ?? null) : null;
			if (!is_int($userId) || !is_int($customerId) || !is_int($projectId)) {
				$fail($id, 'project', 'timesheet_not_expanded', (string)$id);
				continue;
			}
			$memberId = is_string($userKey) && $userKey !== '' ? ($members[$userKey] ?? null) : null;
			$contactId = $customers[(string)$customerId] ?? null;
			if ($memberId === null) {
				$fail($id, 'user', 'kimai_user_not_linked', (string)$userId);
			}
			if ($contactId === null) {
				$fail($id, 'customer', 'customer_not_mapped', (string)$customerId);
			}
			if ($memberId === null || $contactId === null) {
				continue;
			}
			$projects[$projectId] = $customerId;
			$kimaiCustomers[$customerId] = $contactId;
			$entries[] = ['row' => $id, 'memberId' => $memberId, 'contactId' => $contactId, 'seconds' => $duration];
		}
		ImportErrors::throwIfAny($errors);
		return ['entries' => $entries, 'skipped' => $skipped, 'projects' => $projects, 'kimaiCustomers' => $kimaiCustomers];
	}

	/**
	 * Contracted seconds of one customer in the month, from Kimai time budgets
	 * (seconds): the legacy ETL took, per customer, the greater of the
	 * customer's budget and the budget of the budgeted projects worked in the
	 * month (and the worked time, which the kernel already caps: contracted
	 * below worked distributes everything). Here the budgets of the projects
	 * worked in the month are summed, so one customer has one contract.
	 *
	 * @param list<int> $projectBudgets time budgets of the customer's projects worked in the month
	 */
	public static function contractedSeconds(int $customerBudget, array $projectBudgets): int {
		$projects = array_sum(array_filter($projectBudgets, static fn (int $b): bool => $b > 0));
		return max(0, $customerBudget, $projects);
	}
}
