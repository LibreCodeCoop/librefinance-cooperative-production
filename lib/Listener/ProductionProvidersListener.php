<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Hours\CsvHoursSource;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * The module's own providers: the valued entries production model and the
 * csv hours source (uploaded file). Other models (revenue_distribution of
 * the LibreCode app) and sources (kimai of the Kimai connector app) come
 * from their apps.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProductionProvidersListener implements IEventListener {
	public function __construct(
		private ValuedEntriesModel $valued,
		private CsvHoursSource $csv,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerModel($this->valued);
			$event->registerHoursSource($this->csv);
		}
	}
}
