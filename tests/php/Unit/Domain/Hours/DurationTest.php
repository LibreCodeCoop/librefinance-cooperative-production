<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Hours\Duration;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DurationTest extends TestCase {
	#[TestWith(['1', 1])]
	#[TestWith([' 3600 ', 3600])]
	#[TestWith(['2678400', 2678400])]
	public function testSeconds(string $value, int $expected): void {
		self::assertSame($expected, Duration::seconds($value));
	}

	#[TestWith(['0'])]
	#[TestWith(['-5'])]
	#[TestWith(['1.5'])]
	#[TestWith(['1e3'])]
	#[TestWith([''])]
	#[TestWith(['2678401'])]
	public function testInvalidSeconds(string $value): void {
		$this->expectExceptionObject(new DomainException('invalid_seconds'));
		Duration::seconds($value);
	}

	#[TestWith(['0:01', 60])]
	#[TestWith(['1:30', 5400])]
	#[TestWith(['08:00', 28800])]
	#[TestWith(['160:15:30', 576930])]
	#[TestWith(['744:00', 2678400])]
	public function testClock(string $value, int $expected): void {
		self::assertSame($expected, Duration::clock($value));
	}

	#[TestWith(['0:00'])]
	#[TestWith(['1:60'])]
	#[TestWith(['1:5'])]
	#[TestWith(['1:30:60'])]
	#[TestWith(['1h30'])]
	#[TestWith(['1.5'])]
	#[TestWith(['-1:00'])]
	#[TestWith(['744:00:01'])]
	#[TestWith(['1000:00'])]
	public function testInvalidClock(string $value): void {
		$this->expectExceptionObject(new DomainException('invalid_duration'));
		Duration::clock($value);
	}
}
