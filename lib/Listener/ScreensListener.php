<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Listener;

use OCA\LibreFinance\PublicAPI\LoadModuleScreensEvent;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Application;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/**
 * Adds the script and the style of this app's screens to the LibreFinance
 * page (core docs/MODULE_SCREENS.md). A core without the event never
 * dispatches it.
 *
 * @template-implements IEventListener<Event>
 */
final class ScreensListener implements IEventListener {
	/** js/ and css/ file name written by the build (vite.config.js, package.json). */
	public const SCRIPT = 'librefinance_coop_production-screens';

	public function handle(Event $event): void {
		if (!$event instanceof LoadModuleScreensEvent) {
			return;
		}
		$event->addScript(Application::APP_ID, self::SCRIPT);
		Util::addStyle(Application::APP_ID, self::SCRIPT);
	}
}
