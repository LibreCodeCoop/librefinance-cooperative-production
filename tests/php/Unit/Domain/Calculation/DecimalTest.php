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

	public function testBrazilianDisplay(): void {
		self::assertSame('1.234,57', Decimal::brl('1234.565'));
	}
}
