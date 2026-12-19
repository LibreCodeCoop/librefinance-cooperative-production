<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\PublicAPI;

use OCP\EventDispatcher\Event;

/**
 * Dispatched by the module at most once per request, the first time it
 * needs a production model, an hours source or the settings screens. Apps
 * listen to it (IRegistrationContext::registerEventListener) and register
 * their providers. The first registration of an id wins; later ones of the
 * same id are ignored.
 */
final class RegisterProductionProvidersEvent extends Event {
	/** @var array<string, ProductionModel> */
	private array $models = [];
	/** @var array<string, WorkHoursSource> */
	private array $hoursSources = [];
	/** @var array<string, SettingsContribution> */
	private array $settings = [];

	public function registerModel(ProductionModel $model): void {
		$this->models[$model->id()] ??= $model;
	}

	public function registerHoursSource(WorkHoursSource $source): void {
		$this->hoursSources[$source->id()] ??= $source;
	}

	public function registerSettings(SettingsContribution $contribution): void {
		$this->settings[$contribution->key()] ??= $contribution;
	}

	/** @return array<string, ProductionModel> */
	public function models(): array {
		return $this->models;
	}

	/** @return array<string, WorkHoursSource> */
	public function hoursSources(): array {
		return $this->hoursSources;
	}

	/** @return array<string, SettingsContribution> */
	public function settingsContributions(): array {
		return $this->settings;
	}
}
