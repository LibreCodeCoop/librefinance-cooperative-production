<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Service;

use DomainException;
use OCA\LibreFinance\PublicAPI\FinanceApi;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\CategoryRoles;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\InputClassifierTest as C;
use OCP\AppFramework\Utility\ITimeFactory;

/** Category roles never overlap (synthetic category tree). */
final class SettingsServiceTest extends DatabaseTestCase {
	private const SPACE = 7;
	/** Income category under the production root. */
	private const NESTED = 15;

	private function service(): SettingsService {
		$finance = $this->createStub(FinanceApi::class);
		$finance->method('categoryTree')->willReturnCallback(static function (): array {
			$categories = [['id' => self::NESTED, 'kind' => 'income', 'parentId' => C::SERVICES]];
			foreach (C::categories() as $id => $c) {
				$categories[] = ['id' => $id, 'kind' => $c['kind'], 'parentId' => $c['parentId']];
			}
			return ['categories' => $categories, 'nextAfterId' => null];
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		return new SettingsService($this->db(), $finance, $time);
	}

	public function testRolesMayNotOverlap(): void {
		$settings = new ModuleSettings(productionCategoryIds: [C::INCOME_ROOT, C::SERVICES]);
		foreach ([
			'same id twice' => new CategoryRoles(surplusCategoryIds: [C::SURPLUS], capitalCategoryIds: [C::SURPLUS]),
			'production root reused' => new CategoryRoles(capitalCategoryIds: [C::INCOME_ROOT]),
			'inside the production subtree' => new CategoryRoles(surplusCategoryIds: [self::NESTED]),
		] as $case => $roles) {
			try {
				$this->service()->save(self::SPACE, $settings, 'synthetic-manager', $roles);
				self::fail('expected overlapping_category_roles: ' . $case);
			} catch (DomainException $e) {
				self::assertSame('overlapping_category_roles', $e->getMessage(), $case);
			}
		}
		self::assertArrayNotHasKey('lfcp_settings', $this->tables);
		// Nested roots of the same role and disjoint roles are fine.
		$saved = $this->service()->save(self::SPACE, $settings, 'synthetic-manager',
			new CategoryRoles([C::COSTS], [C::INTERNAL], [C::SURPLUS], [C::CAPITAL]));
		self::assertSame([C::INCOME_ROOT, C::SERVICES], $saved['productionCategoryIds']);
		self::assertSame([C::CAPITAL], $saved['capitalCategoryIds']);
	}
}
