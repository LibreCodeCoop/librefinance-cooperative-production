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
use OCA\LibreFinanceCooperativeProduction\Domain\Publication\PublicationSettings;
use OCA\LibreFinanceCooperativeProduction\Service\SettingsService;
use OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Production\InputClassifierTest as C;
use OCP\AppFramework\Utility\ITimeFactory;

/** Category roles never overlap; publication settings (synthetic category tree and contacts). */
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

	public function testMemberDeductionRolesAreStoredAndMayNotOverlap(): void {
		$settings = new ModuleSettings(productionCategoryIds: [C::INCOME_ROOT]);
		try {
			$this->service()->save(self::SPACE, $settings, 'synthetic-manager',
				new CategoryRoles(internalExpenseCategoryIds: [C::INTERNAL], memberAdvanceCategoryIds: [C::INTERNAL]));
			self::fail('expected overlapping_category_roles');
		} catch (DomainException $e) {
			self::assertSame('overlapping_category_roles', $e->getMessage());
		}
		foreach (['invalid_liquid_discount_categories' => fn () => new CategoryRoles(liquidDiscountCategoryIds: [0]),
			'invalid_member_advance_categories' => fn () => new CategoryRoles(memberAdvanceCategoryIds: [C::COSTS, C::COSTS])]
			as $code => $make) {
			try {
				$make();
				self::fail('expected ' . $code);
			} catch (DomainException $e) {
				self::assertSame($code, $e->getMessage());
			}
		}
		$saved = $this->service()->save(self::SPACE, $settings, 'synthetic-manager', new CategoryRoles(
			internalExpenseCategoryIds: [C::INTERNAL], liquidDiscountCategoryIds: [C::UNCLASSIFIED_EXPENSE],
			memberAdvanceCategoryIds: [C::COSTS]));
		self::assertSame([[C::UNCLASSIFIED_EXPENSE], [C::COSTS]], [$saved['liquidDiscountCategoryIds'],
			$saved['memberAdvanceCategoryIds']]);
		$roles = $this->service()->roles(self::SPACE);
		self::assertSame([C::COSTS], $roles->memberAdvanceCategoryIds);
		self::assertSame($roles->toArray(), $roles->hashArray());
		// Without them, the roles hash as before 0.8.0.
		self::assertSame(['customerCostCategoryIds', 'internalExpenseCategoryIds', 'surplusCategoryIds', 'capitalCategoryIds'],
			array_keys((new CategoryRoles())->hashArray()));
	}

	public function testRolesNeedTheCoreReadApiOnlyWhenTwoRolesAreGiven(): void {
		$finance = $this->createMock(FinanceApi::class);
		$finance->expects(self::never())->method('categoryTree');
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$service = new SettingsService($this->db(), $finance, $time, false);
		try {
			$service->save(self::SPACE, new ModuleSettings(productionCategoryIds: [C::INCOME_ROOT]), 'synthetic-manager',
				new CategoryRoles(capitalCategoryIds: [C::CAPITAL]));
			self::fail('expected core_read_api_unavailable');
		} catch (DomainException $e) {
			self::assertSame('core_read_api_unavailable', $e->getMessage());
		}
		self::assertArrayNotHasKey('lfcp_settings', $this->tables);
		// A single role needs no tree read and is saved.
		$saved = $service->save(self::SPACE, new ModuleSettings(productionCategoryIds: [C::INCOME_ROOT]), 'synthetic-manager');
		self::assertSame([C::INCOME_ROOT], $saved['productionCategoryIds']);
	}

	public function testPublicationSettingsAreStoredWithTheProductionSettings(): void {
		$finance = $this->createMock(FinanceApi::class);
		$checked = [];
		$finance->method('requireActiveContact')->willReturnCallback(static function (int $space, string $module, int $id,
			?string $kind) use (&$checked): void {
			$checked[] = ['contact', $id, $kind];
		});
		$finance->method('requireDocumentCategory')->willReturnCallback(static function (int $space, string $module, int $id,
			string $kind, bool $historical = false) use (&$checked): void {
			if ($id === 99) {
				throw new DomainException('category_not_leaf');
			}
			$checked[] = ['category', $id, $kind, $historical];
		});
		$time = $this->createStub(ITimeFactory::class);
		$time->method('getTime')->willReturn(1775000000);
		$service = new SettingsService($this->db(), $finance, $time);
		$publication = new PublicationSettings(900, 901, 11, 33, 38, 4, 11, 'br', 'pdc_', 'frra_', 'inss_', 'irrf_');
		self::assertFalse($service->getPublication(self::SPACE)['configured']);
		try {
			$service->savePublication(self::SPACE, $publication, 'synthetic-manager');
			self::fail('expected settings_not_configured');
		} catch (DomainException $e) {
			self::assertSame('settings_not_configured', $e->getMessage());
		}
		$service->save(self::SPACE, new ModuleSettings(), 'synthetic-manager');
		$saved = $service->savePublication(self::SPACE, $publication, 'synthetic-manager');
		self::assertSame(['configured' => true] + $publication->toArray() + ['updatedBy' => 'synthetic-manager',
			'updatedAt' => 1775000000], $saved);
		self::assertSame([['contact', 900, 'bill'], ['contact', 901, 'bill'], ['category', 11, 'bill', false],
			['category', 33, 'bill', false], ['category', 38, 'bill', false]], array_slice($checked, -5));
		self::assertEquals($publication, $service->publication(self::SPACE));
		// Saving the production settings again keeps the publication settings.
		$service->save(self::SPACE, new ModuleSettings(hoursPerDay: 6), 'synthetic-manager');
		self::assertSame('PDC_', $service->getPublication(self::SPACE)['productionPrefix']);
		try {
			$service->savePublication(self::SPACE, new PublicationSettings(taxCategoryId: 99), 'x');
			self::fail('expected category_not_leaf');
		} catch (DomainException $e) {
			self::assertSame('category_not_leaf', $e->getMessage());
		}
		self::assertSame(11, $service->publication(self::SPACE)->frraPaymentMonth);
	}

	public function testProductionModelIsStoredAndOlderRowsKeepTheRevenueModel(): void {
		$saved = $this->service()->save(self::SPACE, new ModuleSettings(productionModel: ModuleSettings::VALUED_ENTRIES),
			'synthetic-manager');
		self::assertSame('valued_entries', $saved['productionModel']);
		self::assertSame('valued_entries', $this->tables['lfcp_settings'][0]['production_model']);
		self::assertTrue($this->service()->settings(self::SPACE)->valuedEntries());
		// A row saved before 0.7.0 has no model column value: the revenue distribution.
		$this->tables['lfcp_settings'][0]['production_model'] = null;
		self::assertSame('revenue_distribution', $this->service()->get(self::SPACE)['productionModel']);
		unset($this->tables['lfcp_settings'][0]['production_model']);
		self::assertFalse($this->service()->settings(self::SPACE)->valuedEntries());
	}
}
