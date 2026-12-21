<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use Closure;
use DomainException;

/**
 * A cooperative's rules for the entries of a time tracker: which entries
 * count and the contracted hours derived from the tracker's budgets. An app
 * registers one on {@see RegisterProductionProvidersEvent}
 * (registerTimeTrackerPolicy); {@see TimeTrackerRules} applies it to the
 * entries a connector read. Without one, every entry counts and no contract
 * is derived.
 */
interface TimeTrackerPolicy {
	/** Stable id of the policy, such as 'librecode'. */
	public function id(): string;

	/**
	 * @param list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int, customerId: int,
	 *     userId: int, userAlias: string}> $entries the competence's entries, mapped
	 * @param Closure(int): array<string, mixed> $project tracker project ID → its detail (timeBudget seconds,
	 *     start and end dates)
	 * @param Closure(int): array<string, mixed> $customer tracker customer ID → its detail (timeBudget seconds)
	 * @param array<int, true> $internal the workspace's internal contact IDs (module settings)
	 * @return array{entries: list<array{row: int, memberId: int, contactId: int, seconds: int, projectId: int,
	 *     customerId: int, userId: int, userAlias: string}>, dropped: int, contracts: ?array<int, int>}
	 *     entries: those that count, in the order given; dropped: how many did not; contracts: contact
	 *     ID → contracted seconds (> 0), null without $contracted
	 * @throws DomainException kimai_invalid_response when a detail is malformed
	 */
	public function apply(int $spaceId, string $competence, array $entries, Closure $project, Closure $customer,
		bool $contracted, array $internal): array;
}
