<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

/**
 * Stable reason codes for the refusals of the calculation kernel, whose
 * exceptions carry explanatory sentences (kept as the reason's message).
 */
final class KernelFailure {
	private const CODES = [
		'Sem movimentações financeiras elegíveis' => 'no_eligible_receipts',
		'Base administrativa indisponível' => 'administrative_base_unavailable',
		'Base móvel insuficiente' => 'administrative_base_unavailable',
		'Capital elegível insuficiente' => 'fee_above_base',
		'Custos do cliente' => 'customer_costs_above_receipts',
		'Produção negativa' => 'negative_production',
		'O mesmo cliente possui entradas com percentuais' => 'mixed_discount_customer',
		'Movimentação repetida' => 'duplicate_receipt',
		'Receita elegível com cliente ausente' => 'invalid_receipt',
		'não há horas ponderadas' => 'no_weighted_hours',
		'Base de produção negativa' => 'negative_member_base',
	];

	public static function code(string $message): string {
		foreach (self::CODES as $needle => $code) {
			if (str_contains($message, $needle)) {
				return $code;
			}
		}
		return 'calculation_refused';
	}
}
