<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

/**
 * Extra settings screens an app adds to the module (shown as tabs of the
 * module's pages). Registered on RegisterProductionProvidersEvent.
 */
interface SettingsContribution {
	/** Stable key, 1..32 characters [a-z0-9_]. */
	public function key(): string;

	/**
	 * The screens active in the workspace.
	 *
	 * @return list<string>
	 */
	public function capabilities(int $spaceId): array;
}
