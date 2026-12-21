<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\SetupCheck;

use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProviderRegistry;
use OCP\IDBConnection;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Administration overview / occ setupchecks: every production model a
 * workspace is configured with is provided by an installed app (the
 * revenue_distribution model by the LibreCode app). Without it, that
 * workspace's runs block with production_model_unavailable.
 */
final class ProductionModelsSetupCheck implements ISetupCheck {
	public function __construct(
		private IDBConnection $db,
		private ProviderRegistry $providers,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return 'LibreFinance Cooperative Production models';
	}

	public function run(): SetupResult {
		$offered = array_fill_keys($this->providers->modelIds(), true);
		$missing = [];
		foreach ($this->configured() as $model => $spaces) {
			if (!isset($offered[$model])) {
				$missing[] = $model . ' (' . $spaces . ' ' . ($spaces === 1 ? 'workspace' : 'workspaces') . ')';
			}
		}
		return $missing === []
			? SetupResult::success('Every configured production model is installed.')
			: SetupResult::warning('Production models configured but not installed: ' . implode(', ', $missing)
				. '. Their runs are blocked until the app that provides them is installed and enabled'
				. ' (revenue_distribution: librefinance_coop_librecode).');
	}

	/** @return array<string, int> model id → workspaces configured with it, sorted by id */
	private function configured(): array {
		$q = $this->db->getQueryBuilder();
		$q->select('production_model')->from('lfcp_settings');
		$out = [];
		foreach ($q->executeQuery()->fetchAllAssociative() as $row) {
			$model = ($row['production_model'] ?? null) === null || $row['production_model'] === ''
				? ModuleSettings::REVENUE_DISTRIBUTION : (string)$row['production_model'];
			$out[$model] = ($out[$model] ?? 0) + 1;
		}
		ksort($out, SORT_STRING);
		return $out;
	}
}
