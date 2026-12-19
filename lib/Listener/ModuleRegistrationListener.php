<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use OCA\LibreFinance\PublicAPI\ModuleDescriptor;
use OCA\LibreFinance\PublicAPI\RegisterModulesEvent;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/** @template-implements IEventListener<RegisterModulesEvent> */
final class ModuleRegistrationListener implements IEventListener {
	public function handle(Event $event): void {
		if ($event instanceof RegisterModulesEvent) {
			$event->register(new ModuleDescriptor(
				Application::APP_ID,
				'Produção cooperativista',
				'Apuração mensal da produção, memória de cálculo e retiradas dos cooperados',
				Application::APP_ID . '.page.index',
				// Members' terms and the production memory reveal each
				// member's pay: the core gate denies viewers, auditors and
				// operators on every route of the module.
				'manager',
			));
		}
	}
}
