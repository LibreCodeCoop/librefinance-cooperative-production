<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\CategoryRoles;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * What a ProductionModel may read of one workspace. Built by the module
 * after its gate (the caller is a manager of the workspace and the module
 * is enabled). The LibreFinance core is read with the module's id
 * (appId()): a model never reads the core with another id and never writes.
 */
final class ProductionContext {
	public function __construct(
		public readonly int $spaceId,
		private FinanceApi $finance,
		private SettingsService $settings,
		private MemberService $members,
		private HoursService $hours,
	) {
	}

	/** The id to pass to every FinanceApi read. */
	public function appId(): string {
		return Application::APP_ID;
	}

	/** Read-only LibreFinance core readers (pass appId() as the module). */
	public function finance(): FinanceApi {
		return $this->finance;
	}

	public function settings(): ModuleSettings {
		return $this->settings->settings($this->spaceId);
	}

	/** The category roles of the workspace (customer costs, internal expenses, surplus, capital, deductions). */
	public function roles(): CategoryRoles {
		return $this->settings->roles($this->spaceId);
	}

	/**
	 * Every member of the workspace with the terms valid in the competence
	 * (MemberService::list()).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function members(string $competence): array {
		return $this->members->list($this->spaceId, $competence)['members'];
	}

	/**
	 * The competence's imported hours per client contact and member of the
	 * active members (HoursService::kernelWork(): contact and member ids as
	 * strings, the member's weight and the client's contracted seconds).
	 *
	 * @return list<array{customer: string, member: string, seconds: int, weight: string, contractedSeconds: int}>
	 */
	public function workedHours(string $competence): array {
		return $this->hours->kernelWork($this->spaceId, $competence);
	}
}
