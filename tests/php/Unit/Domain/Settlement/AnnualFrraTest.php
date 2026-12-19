<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Settlement;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\AnnualFrra;
use PHPUnit\Framework\TestCase;

/** Which worked month settles the FRRA year (legacy Dates::isAnnualFrraSettlement, getAnnualFrraDueAtForWork). */
final class AnnualFrraTest extends TestCase {
	public function testTheSettlementMonthFollowsTheScheduledPayment(): void {
		// Legacy AnnualFrraSettlementTest::testClosingMonthIsDeterminedByScheduledProductionNotWallClock.
		self::assertTrue(AnnualFrra::isSettlement('2026-10', 12));
		self::assertFalse(AnnualFrra::isSettlement('2026-11', 12));
		self::assertFalse(AnnualFrra::isSettlement('2026-09', 12));
		self::assertSame('2027-10', AnnualFrra::settlementOf('2026-11', 12));
		self::assertSame('2026-10', AnnualFrra::settlementOf('2026-09', 12));
		self::assertSame('2027-10', AnnualFrra::settlementOf('2026-10', 12));
		// Another FRRA month: paid in June, settled by the April work; a January FRRA crosses the year.
		self::assertTrue(AnnualFrra::isSettlement('2026-04', 6));
		self::assertTrue(AnnualFrra::isSettlement('2026-11', 1));
		self::assertSame('2026-11', AnnualFrra::settlementOf('2026-01', 1));
	}

	public function testTheWindowIsTheElevenWorkedMonthsBefore(): void {
		self::assertSame(['2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06',
			'2026-07', '2026-08', '2026-09'], AnnualFrra::window('2026-10'));
	}

	public function testTheReleaseIsTaxedInThePaymentMonth(): void {
		self::assertSame([2026, 12], AnnualFrra::taxPeriod('2026-10'));
		self::assertSame([2027, 1], AnnualFrra::taxPeriod('2026-11'));
	}

	public function testAnInvalidMonthHasNoSettlement(): void {
		$this->expectException(DomainException::class);
		AnnualFrra::settlementOf('2026-10', 13);
	}
}
