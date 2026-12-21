<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Service\Production;

use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\TimeTrackerPolicy;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\WorkHoursSource;
use OCP\EventDispatcher\IEventDispatcher;

/**
 * The production models, hours sources and settings screens registered by
 * the apps. RegisterProductionProvidersEvent is dispatched once, on first
 * use (the container shares this service within a request). A model
 * written for another ProductionModel::CONTRACT_VERSION is not offered: a
 * workspace using it blocks its runs (production_model_unavailable) instead
 * of calculating with a contract it does not know. The module's own
 * providers (valued_entries, the csv source) are registered before the
 * event, so they keep their ids. revenue_distribution is provided only by
 * the LibreCode app: without it, a workspace using that model blocks its
 * runs; another app cannot take the id. The kimai hours source comes from
 * the Kimai connector app.
 */
final class ProviderRegistry {
	private const SOURCE_ID = '/^[a-z0-9_]{1,8}$/';
	/** Namespace of the LibreCode app, the only owner of revenue_distribution. */
	public const LIBRECODE_NAMESPACE = 'OCA\\LibreFinanceCoopLibreCode\\';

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

	/**
	 * The ids of the models offered (registered for this contract version), sorted.
	 *
	 * @return list<string>
	 */
	public function modelIds(): array {
		$ids = array_keys(array_filter($this->event()->models(),
			static fn (ProductionModel $model): bool => $model->contractVersion() === ProductionModel::CONTRACT_VERSION));
		sort($ids, SORT_STRING);
		return array_map('strval', $ids);
	}

	/** An hours source, if one is registered under this id. */
	public function hoursSource(string $id): ?WorkHoursSource {
		return $this->hoursSources()[$id] ?? null;
	}

	/**
	 * The hours sources whose id can be stored with the hours (1..8
	 * characters [a-z0-9_]); others are not offered.
	 *
	 * @return array<string, WorkHoursSource>
	 */
	public function hoursSources(): array {
		return array_filter($this->event()->hoursSources(),
			static fn (WorkHoursSource $source, string $id): bool => preg_match(self::SOURCE_ID, $id) === 1,
			ARRAY_FILTER_USE_BOTH);
	}

	/** @return array<string, SettingsContribution> */
	public function settingsContributions(): array {
		return $this->event()->settingsContributions();
	}

	/** The time tracker rules an app registered, if any ({@see TimeTrackerPolicy}). */
	public function timeTrackerPolicy(): ?TimeTrackerPolicy {
		return $this->event()->timeTrackerPolicy();
	}

	private function event(): RegisterProductionProvidersEvent {
		if ($this->event === null) {
			$this->event = new RegisterProductionProvidersEvent([
				ModuleSettings::REVENUE_DISTRIBUTION => [self::LIBRECODE_NAMESPACE],
			]);
			$this->own?->handle($this->event);
			$this->dispatcher->dispatchTyped($this->event);
		}
		return $this->event;
	}
}
