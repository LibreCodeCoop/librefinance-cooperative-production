<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Listener;

use OCA\LibreFinanceCooperativeProduction\Listener\ScreensListener;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;

/**
 * The script the listener adds is the one the build writes and the package
 * ships; other events are ignored. Adding it on the real LibreFinance event
 * is covered by the integration suite, against the core.
 */
final class ScreensListenerTest extends TestCase {
	public function testTheScriptIsTheBuiltBundleOfThisApp(): void {
		self::assertSame('librefinance_coop_production-screens', ScreensListener::SCRIPT);
		$root = dirname(__DIR__, 4);
		$vite = (string)file_get_contents($root . '/vite.config.js');
		$package = json_decode((string)file_get_contents($root . '/package.json'), true, 16, JSON_THROW_ON_ERROR);
		$makefile = (string)file_get_contents($root . '/Makefile');
		self::assertStringContainsString("fileName: () => '" . ScreensListener::SCRIPT . ".js'", $vite);
		self::assertStringContainsString('css/' . ScreensListener::SCRIPT . '.css', $package['scripts']['build']);
		self::assertMatchesRegularExpression('/^app_name\s*:?=\s*librefinance_coop_production$/m', $makefile);
		self::assertStringContainsString('test -f js/$(app_name)-screens.js', $makefile);
		self::assertStringContainsString('test -f css/$(app_name)-screens.css', $makefile);
	}

	public function testOtherEventsAreIgnored(): void {
		(new ScreensListener())->handle(new Event());
		$this->addToAssertionCount(1);
	}
}
