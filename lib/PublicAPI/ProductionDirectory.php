<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\ActiveMembers;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;

/**
 * What a connector app (an hours source with its own settings screens) may
 * check about a workspace: its members and its LibreFinance contacts. The
 * connector calls ProductionGate::require() first; this service reads the
 * LibreFinance core with the module's id, so a connector never needs its
 * own LibreFinance module.
 */
final class ProductionDirectory {
	public function __construct(
		private MemberService $members,
		private ActiveMembers $active,
		private FinanceApi $finance,
	) {
	}

	/** @throws DomainException member_not_found */
	public function requireMember(int $spaceId, int $memberId): void {
		$this->members->get($spaceId, $memberId);
	}

	/** @throws DomainException contact_not_found */
	public function requireActiveContact(int $spaceId, int $contactId): void {
		$this->finance->requireActiveContact($spaceId, Application::APP_ID, $contactId);
	}

	/**
	 * Every member of the workspace and whether its terms are active in the
	 * competence (YYYY-MM).
	 *
	 * @return array<int, bool> member ID → active
	 */
	public function members(int $spaceId, string $competence): array {
		return array_map(static fn (array $m): bool => $m['active'], $this->active->of($spaceId, $competence));
	}
}
