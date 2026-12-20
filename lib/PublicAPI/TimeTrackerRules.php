<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use Closure;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\LegacyHoursRules;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * The workspace's rules for the entries of a time tracker (an hours source
 * whose entries belong to projects of customers with time budgets): which
 * entries count and the contracted hours derived from the budgets. A
 * connector maps its entries to members and LibreFinance contacts and
 * passes them here, so the rules stay the same whichever app reads the
 * tracker.
 *
 * Today the rules are those of the legacy LibreCode system
 * ({@see LegacyHoursRules}): entries of the workspace's internal contacts
 * always count; entries of other contacts count only on projects with a time
 * budget that are active in the month; with $contracted, each external
 * contact is contracted the greatest of the month's worked time on its first
 * project, that project's budget and its customer's budget.
 */
final class TimeTrackerRules {
	public function __construct(
		private SettingsService $settings,
	) {
	}

	/**
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int, customerId: int,
	 *     userId: int, userAlias: string}> $entries the competence's entries, mapped (customerId: the
	 *     tracker's customer of the project; userAlias: the tracker's user alias, '' when absent)
	 * @param Closure(int): array<string, mixed> $project tracker project ID → its detail (timeBudget seconds,
	 *     start and end dates); called once per project of a non-internal contact
	 * @param Closure(int): array<string, mixed> $customer tracker customer ID → its detail (timeBudget
	 *     seconds); called once per customer of a non-internal contact, only with $contracted
	 * @return array{entries: list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int,
	 *     customerId: int, userId: int, userAlias: string}>, dropped: int, contracts: ?array<int, int>}
	 *     entries: those that count; dropped: how many did not; contracts: contact ID → contracted
	 *     seconds (> 0), null without $contracted
	 * @throws DomainException kimai_invalid_response when a detail is malformed
	 */
	public function apply(int $spaceId, string $competence, array $entries, Closure $project, Closure $customer,
		bool $contracted): array {
		$internal = array_fill_keys($this->settings->settings($spaceId)->internalContactIds, true);
		$rows = array_map(static fn (array $e): array => $e + ['kimaiCustomerId' => $e['customerId']], $entries);
		$projects = [];
		foreach ($rows as $e) {
			if (!isset($internal[$e['contactId']]) && !isset($projects[$e['projectId']])) {
				$projects[$e['projectId']] = $project($e['projectId']);
			}
		}
		$countable = LegacyHoursRules::countable($rows, $internal, $projects, $competence);
		$contracts = null;
		if ($contracted) {
			$projectBudgets = array_map(static fn (array $p): int => LegacyHoursRules::budget($p['timeBudget'] ?? null), $projects);
			$customerBudgets = [];
			foreach ($countable['entries'] as $e) {
				if (!isset($internal[$e['contactId']]) && !isset($customerBudgets[$e['kimaiCustomerId']])) {
					$customerBudgets[$e['kimaiCustomerId']] = LegacyHoursRules::budget(
						$customer($e['kimaiCustomerId'])['timeBudget'] ?? null);
				}
			}
			$contracts = array_filter(LegacyHoursRules::contracts($countable['entries'], $internal, $projectBudgets,
				$customerBudgets), static fn (int $seconds): bool => $seconds > 0);
		}
		$kept = array_map(static function (array $e): array {
			unset($e['kimaiCustomerId']);
			return $e;
		}, $countable['entries']);
		return ['entries' => $kept, 'dropped' => $countable['dropped'], 'contracts' => $contracts];
	}
}
