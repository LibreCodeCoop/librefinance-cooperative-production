<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Hours;

use OCA\LibreFinanceCooperativeProduction\Domain\Hours\ContractedHours;
use PHPUnit\Framework\TestCase;

final class ContractedHoursTest extends TestCase {
	/** @return array<string, mixed> */
	private static function row(int $contactId, string $source, int $seconds): array {
		return ['space_id' => '1', 'competence' => '2026-03', 'contact_id' => (string)$contactId, 'source' => $source,
			'seconds' => (string)$seconds];
	}

	public function testManualShadowsKimaiInAnyRowOrder(): void {
		$expected = [
			50 => ['seconds' => 7200, 'source' => 'manual'],
			51 => ['seconds' => 3600, 'source' => 'kimai'],
			52 => ['seconds' => 1800, 'source' => 'manual'],
		];
		$rows = [self::row(51, 'kimai', 3600), self::row(50, 'kimai', 90000), self::row(50, 'manual', 7200),
			self::row(52, 'manual', 1800)];
		self::assertSame($expected, ContractedHours::effective($rows));
		self::assertSame($expected, ContractedHours::effective(array_reverse($rows)));
	}

	public function testAnotherSourceRanksAfterManualThenByLowestIdInAnyRowOrder(): void {
		$rows = [self::row(50, 'zsynth', 600), self::row(50, 'kimai', 3600), self::row(51, 'zsynth', 900),
			self::row(52, 'zsynth', 300), self::row(52, 'manual', 1200)];
		$expected = [50 => ['seconds' => 3600, 'source' => 'kimai'], 51 => ['seconds' => 900, 'source' => 'zsynth'],
			52 => ['seconds' => 1200, 'source' => 'manual']];
		self::assertSame($expected, ContractedHours::effective($rows));
		self::assertSame($expected, ContractedHours::effective(array_reverse($rows)));
	}

	public function testClearingTheManualContractBringsTheKimaiOneBack(): void {
		$kimai = [self::row(50, 'kimai', 90000)];
		self::assertSame([50 => ['seconds' => 7200, 'source' => 'manual']],
			ContractedHours::effective([...$kimai, self::row(50, 'manual', 7200)]));
		self::assertSame([50 => ['seconds' => 90000, 'source' => 'kimai']], ContractedHours::effective($kimai));
		self::assertSame([], ContractedHours::effective([]));
	}

	public function testKernelFallsBackToTheInternalHoursOnlyWithoutStoredContract(): void {
		$internal = [90 => true, 91 => true];
		$worked = [50 => 3600, 90 => 7200, 91 => 1800, 60 => 600];
		$effective = ContractedHours::effective([self::row(50, 'kimai', 36000), self::row(91, 'manual', 5000)]);
		// 90: no stored contract → its own hours; 91 keeps its manual contract;
		// 60: external without contract → none (the kernel uses 0).
		self::assertSame([50 => 36000, 91 => 5000, 90 => 7200], ContractedHours::forKernel($effective, $worked, $internal));
		// Together the internal contacts are contracted the internal total (9000) once, not once each.
		self::assertSame([90 => 7200, 91 => 1800], ContractedHours::forKernel([], $worked, $internal));
		self::assertSame([50 => 36000], ContractedHours::forKernel(
			ContractedHours::effective([self::row(50, 'kimai', 36000)]), [50 => 3600], $internal));
	}
}
