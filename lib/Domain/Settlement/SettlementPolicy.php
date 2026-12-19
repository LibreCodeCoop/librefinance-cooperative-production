<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Settlement;

use InvalidArgumentException;
use OCA\LibreFinanceCooperativeProduction\Domain\Calculation\Decimal;

/**
 * Withdrawal policy approved by the cooperative. The defaults are the
 * LibreCode policy carried over unchanged from the legacy ETL: FRRA = 1/12
 * of the base and an allowance of 20% of the base.
 */
final readonly class SettlementPolicy {
	public function __construct(
		public int $frraDivisor = 12,
		public string $allowancePercent = '20',
	) {
		if ($frraDivisor < 1) {
			throw new InvalidArgumentException('Divisor do FRRA inválido.');
		}
		$percent = Decimal::of($allowancePercent);
		if (Decimal::isNegative($percent) || Decimal::cmp($percent, '100') > 0) {
			throw new InvalidArgumentException('Percentual de auxílio inválido.');
		}
	}
}
