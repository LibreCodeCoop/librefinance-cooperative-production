<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Calculation;

use InvalidArgumentException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\CentAllocator;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DecimalTest extends TestCase {
	#[TestWith(['0.005', 1])]
	#[TestWith(['0.0049999', 0])]
	#[TestWith(['-0.005', -1])]
	#[TestWith(['1234567.895', 123456790])]
	#[TestWith(['10', 1000])]
	#[TestWith([0.1 + 0.2, 30])]
	public function testCentsRoundHalfAwayFromZero(string|float $value, int $cents): void {
		self::assertSame($cents, Decimal::cents($value));
	}

	#[TestWith(['1e3'])]
	#[TestWith(['1,50'])]
	#[TestWith([''])]
	public function testRejectsNonDecimalInput(string $value): void {
		$this->expectException(InvalidArgumentException::class);
		Decimal::of($value);
	}

	public function testAllocationAlwaysClosesTheTotal(): void {
		mt_srand(42);
		$allocator = new CentAllocator();
		for ($i = 0; $i < 200; $i++) {
			$weights = [];
			for ($m = mt_rand(1, 12); $m > 0; $m--) {
				$weights['m' . $m] = (string)mt_rand(0, 900000);
			}
			$weights['anchor'] = '1';
			$cents = mt_rand(0, 10000000);
			self::assertSame($cents, array_sum($allocator->allocateCents($cents, $weights)));
		}
	}

	#[TestWith(['0', '0'])]
	#[TestWith(['000', '0'])]
	#[TestWith(['0.0', '0'])]
	#[TestWith(['0.', '0'])]
	#[TestWith(['007', '7'])]
	#[TestWith(['10', '10'])]
	#[TestWith(['100.00', '100'])]
	#[TestWith(['0.50', '0.5'])]
	#[TestWith(['01.050', '1.05'])]
	#[TestWith(['25.', '25'])]
	public function testCanonicalDecimal(string $value, string $canonical): void {
		self::assertSame($canonical, Decimal::canonical($value));
	}

	#[TestWith([''])]
	#[TestWith(['.5'])]
	#[TestWith(['-1'])]
	#[TestWith(['+1'])]
	#[TestWith(['1.2.3'])]
	#[TestWith(['1,5'])]
	#[TestWith([' 1'])]
	#[TestWith(['1e3'])]
	public function testCanonicalRejectsNonDecimal(string $value): void {
		self::assertNull(Decimal::canonical($value));
	}

	public function testBrazilianDisplay(): void {
		self::assertSame('1.234,57', Decimal::brl('1234.565'));
	}

	public function testFloatsUseTheShortestRoundTripDecimal(): void {
		self::assertSame('8856.55', Decimal::of(8856.55));
		self::assertSame(1000001, Decimal::cents(10000.005));
		self::assertSame('0.00005', Decimal::of(5e-5));
		self::assertSame('0', Decimal::of(-0.0));
		self::assertSame('12', Decimal::of(12.0));
	}

	public function testFloatConversionIgnoresTheNumericLocale(): void {
		$previous = setlocale(LC_NUMERIC, '0');
		if (setlocale(LC_NUMERIC, 'pt_BR.UTF-8', 'pt_BR.utf8', 'de_DE.UTF-8', 'de_DE.utf8') === false) {
			self::markTestSkipped('No comma-decimal locale installed.');
		}
		try {
			self::assertSame('8856.55', Decimal::of(8856.55));
		} finally {
			setlocale(LC_NUMERIC, $previous);
		}
	}
}
