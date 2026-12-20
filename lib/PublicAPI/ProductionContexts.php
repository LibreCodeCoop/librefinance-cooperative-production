<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Service\HoursService;
use OCA\LibreFinanceCooperativeProduction\Service\MemberService;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;

/**
 * The ProductionContext of a workspace outside a run, for the screens of a
 * model's app (its own inputs, such as overrides, are checked against the
 * core with the module's id): the same context the module gives the model
 * when it calculates. Callers pass the module gate (ProductionGate) first.
 */
final class ProductionContexts {
	public function __construct(
		private FinanceApi $finance,
		private SettingsService $settings,
		private MemberService $members,
		private HoursService $hours,
	) {
	}

	public function of(int $spaceId): ProductionContext {
		return new ProductionContext($spaceId, $this->finance, $this->settings, $this->members, $this->hours);
	}
}
