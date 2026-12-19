<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

/**
 * Brazilian payroll withholding on a member's taxable gross (INSS and IRPF).
 */
interface PayrollTaxes {
	/**
	 * Each value is rounded to cents before it is used by the next one
	 * (INSS, then the IRPF base, then the IRPF).
	 *
	 * @return array{inssCents: int, irpfBaseCents: int, irpfCents: int}
	 */
	public function withhold(int $taxableGrossCents, int $dependents, int $year, int $month): array;
}
