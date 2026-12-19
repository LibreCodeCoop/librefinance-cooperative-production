<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * The module's own production models. The revenue distribution model is
 * still built into the module (InputAssembler) and is not registered here.
 *
 * @template-implements IEventListener<RegisterProductionProvidersEvent>
 */
final class ProductionProvidersListener implements IEventListener {
	public function __construct(
		private ValuedEntriesModel $valued,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof RegisterProductionProvidersEvent) {
			$event->registerModel($this->valued);
		}
	}
}
