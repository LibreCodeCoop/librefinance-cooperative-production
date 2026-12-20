<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use OCA\LibreFinanceCooperativeProduction\ResponseDefinitions;

/**
 * What the module and the apps extending it offer in a workspace: the
 * production models, the hours sources and the extra settings screens.
 * Callers pass the module gate first.
 *
 * @psalm-import-type LibreFinanceCooperativeProductionCapabilities from ResponseDefinitions
 */
final class CapabilitiesService {
	private const KEY = '/^[a-z0-9_]{1,32}$/';

	public function __construct(
		private ProviderRegistry $providers,
	) {
	}

	/** @return LibreFinanceCooperativeProductionCapabilities */
	public function of(int $spaceId): array {
		$sources = array_map('strval', array_keys($this->providers->hoursSources()));
		sort($sources, SORT_STRING);
		$settings = [];
		foreach ($this->providers->settingsContributions() as $key => $contribution) {
			$key = (string)$key;
			if (preg_match(self::KEY, $key) !== 1) {
				continue;
			}
			$screens = array_values(array_unique(array_filter($contribution->capabilities($spaceId),
				static fn (mixed $screen): bool => is_string($screen) && preg_match(self::KEY, $screen) === 1)));
			sort($screens, SORT_STRING);
			$settings[$key] = ['key' => $key, 'capabilities' => $screens];
		}
		ksort($settings, SORT_STRING);
		return ['models' => $this->providers->modelIds(), 'hoursSources' => $sources, 'settings' => array_values($settings)];
	}
}
