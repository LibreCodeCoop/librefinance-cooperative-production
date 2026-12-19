<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

use DomainException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;

/**
 * Turns a member's production base into the withdrawal statement.
 *
 * For a natural person (CPF) the configured policy reserves the annual rest
 * fund (FRRA = base / divisor) and an allowance (auxílio = base x percent),
 * the gross is the remainder, INSS and IRPF are withheld on the taxable gross
 * and the allowance is paid back in the net. A legal entity (CNPJ) receives the
 * whole base as gross with no payroll withholding. Every amount is rounded to
 * cents before it composes another one, exactly like the legacy `Values`.
 */
final class MemberSettlement {
	public function __construct(private PayrollTaxes $taxes = new ImpostosPayrollTaxes()) {
	}

	public function settle(SettlementInput $input, SettlementPolicy $policy = new SettlementPolicy()): SettlementResult {
		if ($input->baseCents < 0) {
			throw new DomainException('Base de produção negativa para o cooperado.');
		}
		if ($input->dependents < 0) {
			throw new DomainException('Quantidade de dependentes inválida.');
		}
		$natural = $input->isNaturalPerson();
		$base = Decimal::fromCents($input->baseCents);
		$frra = 0;
		$allowance = 0;
		if ($natural) {
			$frra = $input->lockedFrraCents ?? Decimal::cents(Decimal::div($base, (string)$policy->frraDivisor));
			$allowance = Decimal::cents(Decimal::div(Decimal::mul($base, $policy->allowancePercent), '100'));
			$gross = $input->baseCents - $allowance - $frra;
		} else {
			$gross = $input->baseCents;
		}
		$taxableGross = $gross + $input->annualFrraPaymentCents;
		$inss = 0;
		$irpfBase = 0;
		$irpf = 0;
		$taxYear = $input->taxYear ?? $input->workYear;
		$taxMonth = $input->taxMonth ?? $input->workMonth;
		if ($natural) {
			['inssCents' => $inss, 'irpfBaseCents' => $irpfBase, 'irpfCents' => $irpf]
				= $this->taxes->withhold($taxableGross, $input->dependents, $taxYear, $taxMonth);
		}
		$advances = array_sum($input->advancesCents);
		$net = $gross - $input->liquidDiscountCents - $advances;
		if ($natural) {
			$net = $net - $inss - $irpf + $allowance;
		}
		$net = $net + $input->annualFrraPaymentCents - $input->capitalDeductionCents;

		return new SettlementResult(
			baseCents: $input->baseCents,
			frraCents: $frra,
			allowanceCents: $allowance,
			grossCents: $gross,
			taxableGrossCents: $taxableGross,
			inssCents: $inss,
			irpfBaseCents: $irpfBase,
			irpfCents: $irpf,
			liquidDiscountCents: $input->liquidDiscountCents,
			advancesCents: $advances,
			annualFrraPaymentCents: $input->annualFrraPaymentCents,
			capitalDeductionCents: $input->capitalDeductionCents,
			netCents: $net,
			taxYear: $taxYear,
			taxMonth: $taxMonth,
			naturalPerson: $natural,
		);
	}
}
