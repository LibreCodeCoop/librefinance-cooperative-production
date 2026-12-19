<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Tests\Unit\Domain\Settlement;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\MemberSettlement;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\PayrollTaxes;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementInput;
use OCA\LibreFinanceCooperativeProduction\Domain\Settlement\SettlementPolicy;
use PHPUnit\Framework\TestCase;

final class MemberSettlementTest extends TestCase {
	private static function flatTaxes(): PayrollTaxes {
		// 10% INSS and 5% IRPF on (gross - INSS): easy to check by hand.
		return new class implements PayrollTaxes {
			public array $calls = [];

			public function withhold(int $taxableGrossCents, int $dependents, int $year, int $month): array {
				$this->calls[] = [$taxableGrossCents, $dependents, $year, $month];
				$inss = intdiv($taxableGrossCents, 10);
				$base = $taxableGrossCents - $inss;
				return ['inssCents' => $inss, 'irpfBaseCents' => $base, 'irpfCents' => intdiv($base, 20)];
			}
		};
	}

	public function testNaturalPersonStatement(): void {
		$taxes = self::flatTaxes();
		$result = (new MemberSettlement($taxes))->settle(new SettlementInput(
			taxId: '000.000.001-91', baseCents: 1200000, workYear: 2026, workMonth: 9,
			dependents: 2, liquidDiscountCents: 10000, advancesCents: [5000, 2500],
		));
		// base 12000: FRRA 1000, allowance 2400, gross 8600, INSS 860, IRPF 387
		self::assertSame(100000, $result->frraCents);
		self::assertSame(240000, $result->allowanceCents);
		self::assertSame(860000, $result->grossCents);
		self::assertSame(86000, $result->inssCents);
		self::assertSame(38700, $result->irpfCents);
		// 8600 - 100 - 75 - 860 - 387 + 2400
		self::assertSame(957800, $result->netCents);
		self::assertSame([[860000, 2, 2026, 9]], $taxes->calls);
		self::assertTrue($result->naturalPerson);
	}

	public function testLegalEntityHasNoReserveAllowanceOrWithholding(): void {
		$taxes = self::flatTaxes();
		$result = (new MemberSettlement($taxes))->settle(new SettlementInput(
			taxId: '11.222.333/0001-81', baseCents: 1200000, workYear: 2026, workMonth: 9, liquidDiscountCents: 10000,
		));
		self::assertSame([0, 0, 1200000, 0, 0, 1190000], [
			$result->frraCents, $result->allowanceCents, $result->grossCents,
			$result->inssCents, $result->irpfCents, $result->netCents,
		]);
		self::assertSame([], $taxes->calls);
	}

	public function testAnnualFrraIsTaxedInThePaymentYear(): void {
		$taxes = self::flatTaxes();
		$result = (new MemberSettlement($taxes))->settle(new SettlementInput(
			taxId: '00000000191', baseCents: 120000, workYear: 2025, workMonth: 11,
			annualFrraPaymentCents: 300000, capitalDeductionCents: 5000, taxYear: 2026, taxMonth: 1,
		));
		// gross 860 + annual 3000 = taxable 3860
		self::assertSame(386000, $result->taxableGrossCents);
		self::assertSame([[386000, 0, 2026, 1]], $taxes->calls);
		// 860 - 386 - 173.70 + 240 + 3000 - 50
		self::assertSame(349030, $result->netCents);
	}

	/**
	 * Legacy AnnualFrraSettlementTest::testExistingTaxEngineUsesAnnualRemunerationWithoutChangingRateio
	 * (Values::applyAnnualFrra): base 12000.00 worked in October 2026, liquid discount 250.00, advance
	 * 1000.00, 4000.00 released, 62.50 capital, paid on 2026-12-10, real INSS/IRPF tables.
	 */
	public function testLegacyAnnualFrraVector(): void {
		$result = (new MemberSettlement())->settle(new SettlementInput(
			taxId: '00000000191', baseCents: 1200000, workYear: 2026, workMonth: 10, liquidDiscountCents: 25000,
			advancesCents: [100000], annualFrraPaymentCents: 400000, capitalDeductionCents: 6250,
			taxYear: 2026, taxMonth: 12,
		));
		self::assertSame([240000, 100000, 860000, 1260000, 169511, 209011, 990228], [
			$result->allowanceCents, $result->frraCents, $result->grossCents, $result->taxableGrossCents,
			$result->inssCents, $result->irpfCents, $result->netCents,
		]);
		self::assertSame([2026, 12], [$result->taxYear, $result->taxMonth]);
	}

	public function testLockedFrraIsNotRecalculated(): void {
		$result = (new MemberSettlement(self::flatTaxes()))->settle(new SettlementInput(
			taxId: '00000000191', baseCents: 1200000, workYear: 2026, workMonth: 9, lockedFrraCents: 99999,
		));
		self::assertSame(99999, $result->frraCents);
		self::assertSame(1200000 - 240000 - 99999, $result->grossCents);
	}

	public function testPolicyIsConfigurable(): void {
		$result = (new MemberSettlement(self::flatTaxes()))->settle(
			new SettlementInput(taxId: '00000000191', baseCents: 1000000, workYear: 2026, workMonth: 9),
			new SettlementPolicy(frraDivisor: 10, allowancePercent: '0'),
		);
		self::assertSame([100000, 0, 900000], [$result->frraCents, $result->allowanceCents, $result->grossCents]);
	}

	public function testNegativeBaseBlocks(): void {
		$this->expectException(DomainException::class);
		(new MemberSettlement(self::flatTaxes()))->settle(new SettlementInput(taxId: '00000000191', baseCents: -1, workYear: 2026, workMonth: 9));
	}
}
