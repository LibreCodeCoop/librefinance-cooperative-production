<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\SetupCheck;

use OCA\LibreFinanceCooperativeProduction\AppInfo\Dependencies;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/** Administration overview / occ setupchecks: the app's PHP dependencies are installed. */
final class DependenciesSetupCheck implements ISetupCheck {
	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return 'LibreFinance Cooperative Production dependencies';
	}

	public function run(): SetupResult {
		$missing = Dependencies::missing();
		return $missing === []
			? SetupResult::success('librecodecoop/impostos is installed.')
			: SetupResult::error(Dependencies::MESSAGE . ' Missing: ' . implode(', ', $missing) . '.');
	}
}
