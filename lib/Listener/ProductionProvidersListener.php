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
 * The kimai source is a fallback ({@see self::registerFallbacks()}): the
 * Kimai connector app registers its own source under that id and replaces
 * it.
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
			$event->registerModel($this->revenue);
			$event->registerModel($this->valued);
			$event->registerHoursSource($this->csv);
		}
	}

	/** After the other apps registered theirs: the module's kimai source, unless a connector registered one. */
	public function registerFallbacks(RegisterProductionProvidersEvent $event): void {
		$event->registerHoursSource($this->kimai);
	}
}
