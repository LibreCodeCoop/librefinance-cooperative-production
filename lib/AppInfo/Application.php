<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\AppInfo;

use OCA\LibreFinance\PublicAPI\RegisterModulesEvent;
use OCA\LibreFinanceCooperativeProduction\Listener\ModuleRegistrationListener;
use OCA\LibreFinanceCooperativeProduction\Listener\ProductionProvidersListener;
use OCA\LibreFinanceCooperativeProduction\Listener\ContactsMergedListener;
use OCA\LibreFinanceCooperativeProduction\Listener\ScreensListener;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\RegisterProductionProvidersEvent;
use OCA\LibreFinanceCooperativeProduction\SetupCheck\DependenciesSetupCheck;
use OCA\LibreFinanceCooperativeProduction\SetupCheck\ProductionModelsSetupCheck;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'librefinance_coop_production';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// Release packages ship vendor/ (composer install --no-dev). Without it the app still loads:
		// the setup check reports the missing packages and the features that need them answer
		// module_dependencies_missing (Dependencies) instead of a fatal class-not-found.
		$vendor = __DIR__ . '/../../vendor/autoload.php';
		if (is_file($vendor)) {
			require_once $vendor;
		}
		$context->registerSetupCheck(DependenciesSetupCheck::class);
		$context->registerSetupCheck(ProductionModelsSetupCheck::class);
		$context->registerEventListener(RegisterModulesEvent::class, ModuleRegistrationListener::class);
		$context->registerEventListener(RegisterProductionProvidersEvent::class, ProductionProvidersListener::class);
		// The screens of this app on the LibreFinance page (a core without the event never dispatches it).
		$context->registerEventListener('OCA\\LibreFinance\\PublicAPI\\LoadModuleScreensEvent', ScreensListener::class);
		// Records of contacts that LibreFinance merges follow the kept contact (a core without the event never dispatches it).
		$context->registerEventListener('OCA\\LibreFinance\\PublicAPI\\ContactsMergedEvent', ContactsMergedListener::class);
	}

	public function boot(IBootContext $context): void {
	}
}
