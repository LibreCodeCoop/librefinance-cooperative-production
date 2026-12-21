<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\SetupCheck;

use OCA\LibreFinanceCooperativeProduction\Service\Production\Model\ValuedEntriesModel;
use OCA\LibreFinanceCooperativeProduction\Service\Production\ProductionEntryService;
use OCA\LibreFinanceCooperativeProduction\SetupCheck\ProductionModelsSetupCheck;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\DatabaseTestCase;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production\ProviderRegistryTest;
use OCA\LibreFinanceCoopLibreCode\Tests\Fixtures\LibreCodeRevenueModel;
use OCP\SetupCheck\SetupResult;

final class ProductionModelsSetupCheckTest extends DatabaseTestCase {
	private function check(bool $withLibreCode): SetupResult {
		$valued = new ValuedEntriesModel((new \ReflectionClass(ProductionEntryService::class))->newInstanceWithoutConstructor());
		require_once dirname(__DIR__, 2) . '/Fixtures/LibreCodeRevenueModel.php';
		$models = $withLibreCode ? [new LibreCodeRevenueModel(), $valued] : [$valued];
		return (new ProductionModelsSetupCheck($this->db(), ProviderRegistryTest::registry(...$models)))->run();
	}

	public function testWarnsOfConfiguredModelsNoAppProvides(): void {
		// A workspace saved before the model column (null) counts as revenue_distribution.
		$this->tables['lfcp_settings'] = [['space_id' => 1, 'production_model' => 'revenue_distribution'],
			['space_id' => 2, 'production_model' => null], ['space_id' => 3, 'production_model' => 'valued_entries']];
		$result = $this->check(false);
		self::assertSame(SetupResult::WARNING, $result->getSeverity());
		self::assertStringContainsString('revenue_distribution (2 workspaces)', (string)$result->getDescription());
		self::assertStringNotContainsString('valued_entries', (string)$result->getDescription());
		self::assertSame(SetupResult::SUCCESS, $this->check(true)->getSeverity());
	}

	public function testNoWorkspaceIsASuccess(): void {
		self::assertSame(SetupResult::SUCCESS, $this->check(false)->getSeverity());
	}
}
