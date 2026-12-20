<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\KimaiHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\RevenueDistributionModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * The module's own providers: the production models revenue distribution
 * and valued entries, and the hours sources csv (uploaded file) and kimai.
 * The revenue distribution model and the kimai source are fallbacks
 * ({@see self::registerFallbacks()}): the LibreCode app and the Kimai
 * connector app register their own under those ids and replace them.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProductionProvidersListener implements IEventListener {
	public function __construct(
		private RevenueDistributionModel $revenue,
		private ValuedEntriesModel $valued,
		private CsvHoursSource $csv,
		private KimaiHoursSource $kimai,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerModel($this->valued);
			$event->registerHoursSource($this->csv);
		}
	}

	/**
	 * After the other apps registered theirs: the module's revenue
	 * distribution model, unless the LibreCode app registered one, and its
	 * kimai source, unless a connector registered one.
	 */
	public function registerFallbacks(RegisterProductionProvidersEvent $event): void {
		$event->registerModel($this->revenue);
		$event->registerHoursSource($this->kimai);
	}
}
