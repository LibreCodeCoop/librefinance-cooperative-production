<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

use Impostos\Service\INSS;
use Impostos\Service\IRPF;
use OCA\LibreFinanceCooperativeProduction\AppInfo\Dependencies;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;

/**
 * Official INSS and IRPF tables from librecodecoop/impostos, the library and
 * versioned tables the legacy ETL uses. The library works with floats, so each
 * result is rounded to cents at once, in the same order as the legacy `Values`.
 * One IRPF instance computes the base and the tax, since the deduction it
 * chooses for the base also applies to the tax.
 */
final class ImpostosPayrollTaxes implements PayrollTaxes {
	public function withhold(int $taxableGrossCents, int $dependents, int $year, int $month): array {
		Dependencies::require();
		$taxable = $taxableGrossCents / 100;
		$inss = Decimal::cents((new INSS($year))->calcula($taxable));
		$irpf = new IRPF($year, $month);
		$base = Decimal::cents($irpf->calculaBase($taxable, $inss / 100, $dependents));
		$tax = Decimal::cents($irpf->calcula($base / 100, $dependents));
		return ['inssCents' => $inss, 'irpfBaseCents' => $base, 'irpfCents' => $tax];
	}
}
