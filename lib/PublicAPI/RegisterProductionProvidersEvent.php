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
 * same id are ignored. A model id the module gives an owner (an app's PHP
 * namespace) is accepted only from a class of that namespace: the module's
 * own revenue_distribution model is replaced only by the LibreCode app's.
 */
final class RegisterProductionProvidersEvent extends Event {
	/** @var array<string, ProductionModel> */
	private array $models = [];
	/** @var array<string, WorkHoursSource> */
	private array $hoursSources = [];
	/** @var array<string, SettingsContribution> */
	private array $settings = [];

	/**
	 * @param array<string, list<string>> $modelOwners model id → the only classes
	 *     that may register it: a class name, or a namespace prefix ending in a
	 *     backslash (anonymous classes never match)
	 */
	public function __construct(
		private array $modelOwners = [],
	) {
	}

	public function registerModel(ProductionModel $model): void {
		$owners = $this->modelOwners[$model->id()] ?? null;
		if ($owners !== null && !self::ownedBy($model, $owners)) {
			return;
		}
		$this->models[$model->id()] ??= $model;
	}

	/** @param list<string> $owners */
	private static function ownedBy(ProductionModel $model, array $owners): bool {
		if ((new \ReflectionClass($model))->isAnonymous()) {
			return false;
		}
		foreach ($owners as $owner) {
			if (str_ends_with($owner, '\\') ? str_starts_with($model::class, $owner) : $model::class === $owner) {
				return true;
			}
		}
		return false;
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
