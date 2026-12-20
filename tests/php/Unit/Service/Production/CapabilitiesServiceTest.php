<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service\Production;

use OCA\LibreFinanceCooperativeProduction\PublicAPI\ProductionModel;
use OCA\LibreFinanceCooperativeProduction\PublicAPI\SettingsContribution;
use OCA\LibreFinanceCooperativeProduction\Service\Production\CapabilitiesService;
use PHPUnit\Framework\TestCase;

final class CapabilitiesServiceTest extends TestCase {
	/** @param list<mixed> $screens */
	private static function settings(string $key, array $screens): SettingsContribution {
		return new class($key, $screens) implements SettingsContribution {
			/** @param list<mixed> $screens */
			public function __construct(private string $key, private array $screens) {
			}

			public function key(): string {
				return $this->key;
			}

			public function capabilities(int $spaceId): array {
				return $spaceId === 7 ? $this->screens : [];
			}
		};
	}

	public function testListsOfferedModelsSourcesAndScreensSortedAndValid(): void {
		$registry = ProviderRegistryTest::withProviders(
			[ProviderRegistryTest::model('valued_entries'), ProviderRegistryTest::model('a_model'),
				ProviderRegistryTest::model('future_model', ProductionModel::CONTRACT_VERSION + 1)],
			[ProviderRegistryTest::source('kimai'), ProviderRegistryTest::source('csv'), ProviderRegistryTest::source('too_long_9')],
			[self::settings('synthetic_coop', ['sectors', 'overrides', 'sectors', 'Bad Screen', 3]),
				self::settings('Bad-Key', ['x']), self::settings('kimai', [])]);
		self::assertSame([
			'models' => ['a_model', 'valued_entries'],
			'hoursSources' => ['csv', 'kimai'],
			'settings' => [['key' => 'kimai', 'capabilities' => []],
				['key' => 'synthetic_coop', 'capabilities' => ['overrides', 'sectors']]],
		], (new CapabilitiesService($registry))->of(7));
		self::assertSame([['key' => 'kimai', 'capabilities' => []], ['key' => 'synthetic_coop', 'capabilities' => []]],
			(new CapabilitiesService($registry))->of(8)['settings']);
	}
}
