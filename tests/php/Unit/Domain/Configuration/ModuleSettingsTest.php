<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Configuration;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Configuration\ModuleSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModuleSettingsTest extends TestCase {
	public function testDefaultsAreTheLegacyPolicy(): void {
		$settings = new ModuleSettings();
		self::assertSame([
			'referencePercent' => '25',
			'capMultiplier' => '2',
			'hoursPerDay' => 8,
			'frraDivisor' => 12,
			'allowancePercent' => '20',
			'internalContactIds' => [],
			'productionCategoryIds' => [],
			'paymentDay' => null,
			'productionModel' => 'revenue_distribution',
		], $settings->toArray());
		self::assertFalse($settings->valuedEntries());
		$policy = $settings->settlementPolicy();
		self::assertSame(12, $policy->frraDivisor);
		self::assertSame('20', $policy->allowancePercent);
	}

	public function testAcceptsBoundaries(): void {
		$settings = new ModuleSettings('100', '1', 24, 1, '0', [3, 1], [7], 31);
		self::assertSame([3, 1], $settings->internalContactIds);
		self::assertSame(31, $settings->paymentDay);
		new ModuleSettings('0', '2.5', 1, 120, '100', [], [], 1);
	}

	public function testValuedEntriesModel(): void {
		$settings = new ModuleSettings(productionModel: ModuleSettings::VALUED_ENTRIES);
		self::assertTrue($settings->valuedEntries());
		self::assertSame('valued_entries', $settings->toArray()['productionModel']);
	}

	public function testDecimalsAreCanonical(): void {
		$settings = new ModuleSettings('025.50', '2.000', 8, 12, '20.', [], [], null);
		self::assertSame('25.5', $settings->referencePercent);
		self::assertSame('2', $settings->capMultiplier);
		self::assertSame('20', $settings->allowancePercent);
		self::assertSame('0', (new ModuleSettings('0.000'))->referencePercent);
		self::assertSame('100', (new ModuleSettings('100.000000'))->referencePercent);
		self::assertSame('20', $settings->settlementPolicy()->allowancePercent);
	}

	/** @return iterable<string, array{0: array<int, mixed>, 1: string}> */
	public static function invalid(): iterable {
		yield 'percent above 100' => [[0 => '100.01'], 'invalid_reference_percent'];
		yield 'percent negative' => [[0 => '-1'], 'invalid_reference_percent'];
		yield 'percent comma' => [[0 => '25,5'], 'invalid_reference_percent'];
		yield 'percent only dot' => [[0 => '.5'], 'invalid_reference_percent'];
		yield 'percent empty' => [[0 => ''], 'invalid_reference_percent'];
		yield 'percent precision' => [[0 => '1.1234567'], 'invalid_reference_percent'];
		yield 'multiplier below 1' => [[1 => '0.5'], 'invalid_cap_multiplier'];
		yield 'multiplier canonical below 1' => [[1 => '00.9900'], 'invalid_cap_multiplier'];
		yield 'hours zero' => [[2 => 0], 'invalid_hours_per_day'];
		yield 'hours 25' => [[2 => 25], 'invalid_hours_per_day'];
		yield 'frra zero' => [[3 => 0], 'invalid_frra_divisor'];
		yield 'allowance above 100' => [[4 => '101'], 'invalid_allowance_percent'];
		yield 'contact zero' => [[5 => [0]], 'invalid_internal_contacts'];
		yield 'contact string' => [[5 => ['4']], 'invalid_internal_contacts'];
		yield 'contact duplicate' => [[5 => [4, 4]], 'invalid_internal_contacts'];
		yield 'contacts not a list' => [[5 => ['a' => 4]], 'invalid_internal_contacts'];
		yield 'too many categories' => [[6 => range(1, 51)], 'invalid_production_categories'];
		yield 'payment day zero' => [[7 => 0], 'invalid_payment_day'];
		yield 'payment day 32' => [[7 => 32], 'invalid_payment_day'];
		yield 'unknown production model' => [[8 => 'hours'], 'invalid_production_model'];
		yield 'empty production model' => [[8 => ''], 'invalid_production_model'];
	}

	/** @param array<int, mixed> $override */
	#[DataProvider('invalid')]
	public function testRejectsInvalid(array $override, string $error): void {
		$args = array_replace(['25', '2', 8, 12, '20', [], [], null, 'revenue_distribution'], $override);
		$this->expectException(DomainException::class);
		$this->expectExceptionMessage($error);
		new ModuleSettings(...$args);
	}
}
