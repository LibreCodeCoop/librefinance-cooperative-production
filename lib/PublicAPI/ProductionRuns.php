<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Service\Production\RunRepository;
use Throwable;

/**
 * What a production model's app may know of the module's runs to keep its
 * own inputs consistent with them: the workspace lock that calculations,
 * approvals and input changes take, the entries approved runs read and the
 * revenue months they close, and the receipt cents already distributed.
 * Read-only apart from the lock. Callers pass the module gate
 * (ProductionGate) first.
 */
final class ProductionRuns {
	public function __construct(
		private RunRepository $runs,
	) {
	}

	/**
	 * Lock the workspace (RunRepository::SPACE_LOCK) for the rest of the
	 * current transaction of the shared database connection, as the module
	 * does before calculating or approving.
	 *
	 * @throws DomainException concurrent_change
	 */
	public function lockWorkspace(int $spaceId): void {
		$this->runs->lock($spaceId, RunRepository::SPACE_LOCK);
	}

	/** A database error of a concurrent writer becomes concurrent_change; anything else is returned unchanged. */
	public static function concurrent(Throwable $e): Throwable {
		return RunRepository::concurrent($e);
	}

	/** Whether a line of an approved run read the core entry ('document' id or 'event' key). */
	public function inApprovedRun(int $spaceId, string $entityKind, string $entityKey): bool {
		return $this->runs->inApprovedRun($spaceId, $entityKind, $entityKey);
	}

	/**
	 * The revenue months (YYYY-MM) of the approved runs, sorted.
	 *
	 * @return list<string>
	 */
	public function approvedRevenueMonths(int $spaceId): array {
		$months = [];
		foreach ($this->runs->runs($spaceId, null, RunRepository::APPROVED) as $run) {
			$months[(string)$run['revenue_competence']] = true;
		}
		$months = array_map('strval', array_keys($months));
		sort($months, SORT_STRING);
		return $months;
	}

	/**
	 * Cents of each receipt identity already distributed by approved runs of
	 * other worked competences.
	 *
	 * @return array<string, int>
	 */
	public function appropriated(int $spaceId, string $exceptCompetence): array {
		return $this->runs->appropriated($spaceId, $exceptCompetence);
	}
}
