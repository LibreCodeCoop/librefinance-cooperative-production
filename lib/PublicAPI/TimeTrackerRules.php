<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use Closure;
use DomainException;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * The workspace's rules for the entries of a time tracker (an hours source
 * whose entries belong to projects of customers with time budgets): which
 * entries count and the contracted hours derived from the budgets. A
 * connector maps its entries to members and LibreFinance contacts and
 * passes them here, so the rules stay the same whichever app reads the
 * tracker.
 *
 * The rules are those of the {@see TimeTrackerPolicy} an app registered
 * (the LibreCode app registers the rules of the legacy LibreCode system),
 * given the workspace's internal contacts. Without a policy every entry
 * counts and no contract is derived (contracts null: the stored ones stay).
 */
final class TimeTrackerRules {
	public function __construct(
		private SettingsService $settings,
		private ?ProviderRegistry $providers = null,
	) {
	}

	/**
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int, customerId: int,
	 *     userId: int, userAlias: string}> $entries the competence's entries, mapped (customerId: the
	 *     tracker's customer of the project; userAlias: the tracker's user alias, '' when absent)
	 * @param Closure(int): array<string, mixed> $project tracker project ID → its detail (timeBudget seconds,
	 *     start and end dates)
	 * @param Closure(int): array<string, mixed> $customer tracker customer ID → its detail (timeBudget
	 *     seconds), only with $contracted
	 * @return array{entries: list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int,
	 *     customerId: int, userId: int, userAlias: string}>, dropped: int, contracts: ?array<int, int>}
	 *     entries: those that count; dropped: how many did not; contracts: contact ID → contracted
	 *     seconds (> 0), null without $contracted or without a policy
	 * @throws DomainException kimai_invalid_response when a detail is malformed
	 */
	public function apply(int $spaceId, string $competence, array $entries, Closure $project, Closure $customer,
		bool $contracted): array {
		$policy = $this->providers?->timeTrackerPolicy();
		if ($policy === null) {
			return ['entries' => array_values($entries), 'dropped' => 0, 'contracts' => null];
		}
		$internal = array_fill_keys($this->settings->settings($spaceId)->internalContactIds, true);
		return $policy->apply($spaceId, $competence, $entries, $project, $customer, $contracted, $internal);
	}
}
