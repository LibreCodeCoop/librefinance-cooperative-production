<?php
/**
 * SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\LibreFinanceCooperativeProduction\Domain\Production;

/**
 * Formula of each indicator of the calculation memory, as documented in
 * docs/CALCULATION.md. The keys are stable; the expressions name other
 * indicators or the input lines (kinds of lfcp_run_lines).
 */
final class Formulas {
	public const KERNEL_VERSION = 'lfcp-kernel-1';
	/** Kernel of the runs of the valued production entries model (no distribution). */
	public const VALUED_KERNEL_VERSION = 'lfcp-valued-1';
	/** Prefix of the per-source total indicators of a valued run ('valued_source_total:<source>'). */
	public const VALUED_SOURCE_PREFIX = 'valued_source_total:';
	public const VALUED_SOURCE_FORMULA = 'sum(lines[valued_entry of the source].amount)';
	/** Indicators of a valued run (with distributed_total and capital_total of INDICATORS). */
	public const VALUED_INDICATORS = [
		'valued_production_total' => 'sum(lines[valued_entry].amount)',
		'valued_entry_count' => 'count(lines[valued_entry])',
		'valued_member_count' => 'count(distinct lines[valued_entry].member)',
		'worked_seconds' => 'sum(lines[work_info].seconds), information only',
	];
	/** Member formulas of a valued run: MEMBER with the production of the valued entries. */
	public const VALUED_MEMBER_PRODUCTION = 'sum(lines[valued_entry of the member].amount)';

	public const INDICATORS = [
		'total_receipts' => 'sum(lines[receipt,general_income].amount)',
		'total_fixed_receipts' => 'sum(lines[receipt with fixedDiscountPercent].amount)',
		'total_variable_receipts' => 'total_receipts - total_fixed_receipts',
		'total_fixed_discount' => 'sum(fixed receipt.amount * fixedDiscountPercent / 100)',
		'fixed_customers_surplus' => 'sum(fixed discount - (gross - taxTotal - amount))',
		'customer_costs' => 'sum(lines[customer_cost].amount)',
		'variable_base_after_costs' => 'total_variable_receipts - customer_costs',
		'internal_expenses' => 'sum(lines[internal_expense].amount)',
		'minimum_fee' => 'internal_expenses',
		'maximum_fee' => 'cap_multiplier * internal_expenses',
		'safety_value' => 'variable_base_after_costs * reference_percent / 100',
		'administrative_fee' => 'max(minimum_fee, min(safety_value, maximum_fee))',
		'production_base' => 'sum(receipt base); base = (amount - allocated cost) * (1 - discount / 100)',
		'reserve' => 'administrative_fee - internal_expenses',
		'month_surplus' => 'total_receipts - customer_costs - internal_expenses - total_fixed_discount - production_base - reserve + fixed_customers_surplus',
		'surplus_invoices' => 'sum(lines[surplus].amount)',
		'underwork_retained' => 'variable pool * (1 - worked / contracted) when worked < contracted',
		'distributed_total' => 'sum(members.base)',
		'capital_total' => 'sum(members.capital)',
		'liquid_discount_total' => 'sum(members.liquid_discount)',
		'advances_total' => 'sum(members.advances)',
		'frra_release_total' => 'sum(members.annual_frra), FRRA settlement month only',
	];

	public const VALUES = [
		'reference_percent' => 'settings.referencePercent',
		'effective_percent' => 'administrative_fee * 100 / variable_base_after_costs (0 when internal_expenses = 0)',
		'worked_seconds' => 'sum(work.seconds)',
		'member_count' => 'count(distinct work.member)',
		'business_days' => 'business days of the worked month (Mon-Fri except national holidays)',
		'possible_hours' => 'member_count * hours_per_day * business_days',
		'imported_production' => 'sum(members.production) as imported',
		'imported_discounts' => 'sum(members.discounts) as imported',
		'imported_net' => 'sum(members.net) as imported',
		'imported_transfer' => 'sum(members.transfer) as imported',
		'imported_shifts' => 'sum(members.shifts) as imported',
	];

	public const MEMBER = [
		'production' => 'distribution of the receipt bases by weighted seconds + surplus share',
		'frra' => 'production / frra_divisor (natural person)',
		'allowance' => 'production * allowance_percent / 100 (natural person)',
		'gross' => 'production - allowance - frra (natural person), production (legal entity)',
		'annual_frra' => 'FRRA settlement month, natural person: sum(lines[frra_release of the member].amount) + frra',
		'taxable' => 'gross + annual_frra',
		'inss' => 'INSS table of the tax year on taxable (librecodecoop/impostos); tax year = worked month, or payment month (worked + 2) in the FRRA settlement month',
		'irpf' => 'IRPF table of the tax year and month on taxable - INSS - dependents (librecodecoop/impostos)',
		'liquid_discount' => 'sum(lines[liquid_discount of the member].amount)',
		'advances' => 'sum(lines[member_advance of the member].amount)',
		'other_discounts' => 'liquid_discount + advances + capital deduction of the member terms',
		'capital' => 'part of the discounts retained as capital (cota parte): capital deduction of the member terms, or the imported capital',
		'net' => 'gross + annual_frra - INSS - IRPF + allowance - other_discounts',
		'discounts' => 'production + annual_frra - net',
		'transfer' => 'net',
	];
}
