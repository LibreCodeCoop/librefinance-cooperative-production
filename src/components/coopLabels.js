// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Display labels of the cooperative production module's stable codes. Unknown
// codes are shown as the code itself (they come from a closed server vocabulary).

import { t } from '@nextcloud/l10n'

const statuses = {
  calculated: () => t('librefinance_coop_production', 'Calculated'),
  blocked: () => t('librefinance_coop_production', 'Blocked'),
  approved: () => t('librefinance_coop_production', 'Approved'),
  superseded: () => t('librefinance_coop_production', 'Superseded'),
  pending: () => t('librefinance_coop_production', 'Pending'),
  published: () => t('librefinance_coop_production', 'Published'),
  voided: () => t('librefinance_coop_production', 'Voided'),
}
const indicators = {
  total_receipts: () => t('librefinance_coop_production', 'Total receipts (T)'),
  total_fixed_receipts: () => t('librefinance_coop_production', 'Receipts with fixed discount (F)'),
  total_variable_receipts: () => t('librefinance_coop_production', 'Variable receipts (M)'),
  total_fixed_discount: () => t('librefinance_coop_production', 'Total fixed discount'),
  fixed_customers_surplus: () => t('librefinance_coop_production', 'Surplus of fixed-discount customers'),
  customer_costs: () => t('librefinance_coop_production', 'Customer costs (C)'),
  variable_base_after_costs: () => t('librefinance_coop_production', 'Variable base after costs (A)'),
  internal_expenses: () => t('librefinance_coop_production', 'Internal expenses (D)'),
  minimum_fee: () => t('librefinance_coop_production', 'Minimum fee'),
  maximum_fee: () => t('librefinance_coop_production', 'Maximum fee'),
  safety_value: () => t('librefinance_coop_production', 'Safety value'),
  administrative_fee: () => t('librefinance_coop_production', 'Administrative fee'),
  production_base: () => t('librefinance_coop_production', 'Production base'),
  reserve: () => t('librefinance_coop_production', 'Management reserve'),
  month_surplus: () => t('librefinance_coop_production', 'Month surplus'),
  surplus_invoices: () => t('librefinance_coop_production', 'Surplus invoices'),
  underwork_retained: () => t('librefinance_coop_production', 'Retained by underwork'),
  distributed_total: () => t('librefinance_coop_production', 'Distributed total'),
  capital_total: () => t('librefinance_coop_production', 'Capital total'),
  reference_percent: () => t('librefinance_coop_production', 'Reference percent'),
  effective_percent: () => t('librefinance_coop_production', 'Effective percent'),
  worked_seconds: () => t('librefinance_coop_production', 'Worked hours'),
  member_count: () => t('librefinance_coop_production', 'Members with hours'),
  business_days: () => t('librefinance_coop_production', 'Business days'),
  possible_hours: () => t('librefinance_coop_production', 'Possible hours'),
  imported_production: () => t('librefinance_coop_production', 'Imported production'),
  imported_discounts: () => t('librefinance_coop_production', 'Imported discounts'),
  imported_net: () => t('librefinance_coop_production', 'Imported net'),
  imported_transfer: () => t('librefinance_coop_production', 'Imported transfer'),
  imported_shifts: () => t('librefinance_coop_production', 'Imported shifts'),
}
const lineKinds = {
  receipt: () => t('librefinance_coop_production', 'Customer receipts'),
  general_income: () => t('librefinance_coop_production', 'General income'),
  customer_cost: () => t('librefinance_coop_production', 'Customer costs'),
  internal_expense: () => t('librefinance_coop_production', 'Internal expenses'),
  surplus: () => t('librefinance_coop_production', 'Surplus invoices'),
  work: () => t('librefinance_coop_production', 'Worked hours'),
  excluded: () => t('librefinance_coop_production', 'Excluded entries'),
  work_excluded: () => t('librefinance_coop_production', 'Hours not counted'),
}
const reasons = {
  no_countable_income: () => t('librefinance_coop_production', 'customer without receipt in the revenue month'),
  unpaid: () => t('librefinance_coop_production', 'unpaid'),
  draft: () => t('librefinance_coop_production', 'draft'),
  cancelled: () => t('librefinance_coop_production', 'cancelled'),
  ignore: () => t('librefinance_coop_production', 'ignored by override'),
  ignored: () => t('librefinance_coop_production', 'ignored by override'),
  capital: () => t('librefinance_coop_production', 'capital'),
  archived: () => t('librefinance_coop_production', 'archived'),
  reversed: () => t('librefinance_coop_production', 'reversed'),
  refund: () => t('librefinance_coop_production', 'refund'),
  income_outflow: () => t('librefinance_coop_production', 'outflow on an income category'),
  not_classified: () => t('librefinance_coop_production', 'category without a production role'),
  uncategorized: () => t('librefinance_coop_production', 'without category'),
  surplus_by_document: () => t('librefinance_coop_production', 'surplus counted by its document'),
  already_appropriated: () => t('librefinance_coop_production', 'already distributed in another competence'),
}
export const memberFields = () => ({
  productionCents: t('librefinance_coop_production', 'Production'),
  surplusCents: t('librefinance_coop_production', 'Surplus share'),
  frraCents: t('librefinance_coop_production', 'FRRA'),
  allowanceCents: t('librefinance_coop_production', 'Allowance'),
  grossCents: t('librefinance_coop_production', 'Gross'),
  annualFrraCents: t('librefinance_coop_production', 'Annual FRRA'),
  taxableCents: t('librefinance_coop_production', 'Taxable gross'),
  inssCents: t('librefinance_coop_production', 'INSS'),
  irpfBaseCents: t('librefinance_coop_production', 'IRPF base'),
  irpfCents: t('librefinance_coop_production', 'IRPF'),
  liquidDiscountCents: t('librefinance_coop_production', 'Liquid discount'),
  advancesCents: t('librefinance_coop_production', 'Advances'),
  otherDiscountsCents: t('librefinance_coop_production', 'Other discounts'),
  capitalCents: t('librefinance_coop_production', 'Capital (quota)'),
  discountsCents: t('librefinance_coop_production', 'Discounts'),
  netCents: t('librefinance_coop_production', 'Net'),
  transferCents: t('librefinance_coop_production', 'Transfer'),
})
// Formula keys of the member statement (memberFormulas) by statement field.
export const memberFormulaKeys = {
  productionCents: 'production', frraCents: 'frra', allowanceCents: 'allowance', grossCents: 'gross',
  annualFrraCents: 'annual_frra', taxableCents: 'taxable', liquidDiscountCents: 'liquid_discount', advancesCents: 'advances',
  inssCents: 'inss', irpfCents: 'irpf', otherDiscountsCents: 'other_discounts', capitalCents: 'capital',
  netCents: 'net', discountsCents: 'discounts', transferCents: 'transfer',
}
const pick = (map, code) => (Object.hasOwn(map, code) ? map[code]() : String(code ?? ''))
export const statusLabel = code => pick(statuses, code)
export const indicatorLabel = code => pick(indicators, code)
export const lineKindLabel = code => pick(lineKinds, code)
export const reasonLabel = code => pick(reasons, code)
export function statusClass(code) {
  if (['approved', 'published'].includes(code)) return 'lf-state lf-state-good'
  if (['blocked', 'voided'].includes(code)) return 'lf-state lf-state-warning'
  return 'lf-state'
}

/** Indicator value by unit: exact cents as money, seconds as h:mm. */
export function indicatorValue(indicator, money, formatSeconds) {
  const value = String(indicator?.value ?? '')
  if (indicator?.unit === 'cents' && /^-?[0-9]+$/.test(value)) return money(Number(value))
  if (indicator?.unit === 'seconds' && /^-?[0-9]+$/.test(value)) return formatSeconds(Number(value))
  if (indicator?.unit === 'percent') return value + ' %'
  return value
}
