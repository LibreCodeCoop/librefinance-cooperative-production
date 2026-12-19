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
 * Like the legacy ETL, running entries (no end) are not imported. A
 * timesheet belongs to the competence of its begin, whole, even when it ends
 * after the month: this deviates from the legacy, whose queries require
 * `t.end <= last day` and so drop such an entry from both months (see
 * docs/CALCULATION.md, "Deviations from the legacy"). Every unlinked Kimai
 * user and unmapped Kimai customer is reported once; any error rejects the
 * competence. Which entries count and the contracts follow
 * {@see LegacyHoursRules}.
 */
final class KimaiTimesheetMapper {
	public const USER_FIELDS = ['id', 'username', 'accountNumber'];

	/**
	 * @param list<array<string, mixed>> $timesheets
	 * @param 'id'|'username'|'accountNumber' $userField Kimai user attribute stored in the member link
	 * @param array<string, int> $members link value (the user field) → member ID
	 * @param array<string, int> $customers Kimai customer ID → LibreFinance contact ID
	 * @return array{entries: list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int,
	 *     kimaiCustomerId: int, userId: int, userAlias: string}>, skipped: int}
	 *     userAlias: the Kimai user alias (the legacy orders hours rows by it), '' when absent
	 * @throws ImportErrors
	 */
	public static function map(array $timesheets, string $competence, string $userField,
		array $members, array $customers): array {
		$entries = [];
		$errors = [];
		$reported = [];
		$skipped = 0;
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
			$alias = is_array($user) && is_string($user['alias'] ?? null) ? $user['alias'] : '';
			$entries[] = ['row' => $id, 'memberId' => $memberId, 'contactId' => $contactId, 'seconds' => $duration,
				'projectId' => $projectId, 'kimaiCustomerId' => $customerId, 'userId' => $userId, 'userAlias' => $alias];
		}
		ImportErrors::throwIfAny($errors);
		return ['entries' => $entries, 'skipped' => $skipped];
	}
}
