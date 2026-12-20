<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * The production models, hours sources and settings screens registered by
 * the apps. RegisterProductionProvidersEvent is dispatched once, on first
 * use (the container shares this service within a request). A model
 * written for another ProductionModel::CONTRACT_VERSION is not offered: a
 * workspace using it blocks its runs (production_model_unavailable) instead
 * of calculating with a contract it does not know.
 */
final class ProviderRegistry {
	private ?RegisterProductionProvidersEvent $event = null;

	/**
	 * @param ?ProductionProvidersListener $own The module's own providers, registered before the
	 *     event is dispatched so another app's provider of the same id never replaces them
	 */
	public function __construct(
		private IEventDispatcher $dispatcher,
		private ?ProductionProvidersListener $own = null,
	) {
	}

	public function model(string $id): ?ProductionModel {
		$model = $this->event()->models()[$id] ?? null;
		return $model !== null && $model->contractVersion() === ProductionModel::CONTRACT_VERSION ? $model : null;
	}

	/** @return array<string, WorkHoursSource> */
	public function hoursSources(): array {
		return $this->event()->hoursSources();
	}

	/** @return array<string, SettingsContribution> */
	public function settingsContributions(): array {
		return $this->event()->settingsContributions();
	}

	private function event(): RegisterProductionProvidersEvent {
		if ($this->event === null) {
			$this->event = new RegisterProductionProvidersEvent();
			$this->own?->handle($this->event);
			$this->dispatcher->dispatchTyped($this->event);
		}
		return $this->event;
	}
}
