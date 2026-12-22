<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Module settings (legacy "Configuração" and "Categorias"): calculation
// parameters and category roles, publication of the bills and Kimai.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import LfSelect from '../shared/LfSelect.vue'
import CoopMultiSelect from './CoopMultiSelect.vue'
import { coopProductionError } from '../api.js'

const { api } = inject('lfCoop')
const w = inject('lfWorkspace')
const settings = ref(null)
const publication = ref(null)
const kimai = ref(null)
const kimaiToken = ref('')
const removeToken = ref(false)
const busy = ref(false)
const error = ref('')
const success = ref('')
let alive = true

const contactOptions = computed(() => w.contacts.value.map(c => ({ value: Number(c.id), label: c.name, contact: c })))
const categoryOptions = kind => w.categoryRecords.value
  .filter(c => !kind || c.kind === kind)
  .map(c => ({ value: Number(c.id), label: [c.code, c.name].filter(Boolean).join(' · ') }))
const optional = options => [{ value: '', label: '—' }, ...options]
const userFields = [
  { value: 'id', label: t('librefinance_coop_production', 'Kimai user ID') },
  { value: 'username', label: t('librefinance_coop_production', 'Username') },
  { value: 'accountNumber', label: t('librefinance_coop_production', 'Account number') },
]
const roles = computed(() => [
  { key: 'productionCategoryIds', label: t('librefinance_coop_production', 'Customer income (production) categories'), kind: 'income' },
  { key: 'customerCostCategoryIds', label: t('librefinance_coop_production', 'Customer cost categories'), kind: 'expense' },
  { key: 'internalExpenseCategoryIds', label: t('librefinance_coop_production', 'Internal expense categories'), kind: 'expense' },
  { key: 'surplusCategoryIds', label: t('librefinance_coop_production', 'Surplus distribution categories'), kind: 'income' },
  { key: 'capitalCategoryIds', label: t('librefinance_coop_production', 'Capital categories'), kind: 'income' },
  { key: 'liquidDiscountCategoryIds', label: t('librefinance_coop_production', 'Liquid discount categories'), kind: 'expense' },
  { key: 'memberAdvanceCategoryIds', label: t('librefinance_coop_production', 'Member advance categories'), kind: 'expense' },
])

// keepError: a refresh after a refused save keeps its explanation.
async function load(keepError = false) {
  busy.value = true
  if (!keepError) error.value = ''
  try {
    const [s, p, k] = await Promise.all([api.settings(), api.publicationSettings(), api.kimai()])
    if (!alive) return
    settings.value = { ...s, paymentDay: s.paymentDay ?? '', hoursPerDay: String(s.hoursPerDay), frraDivisor: String(s.frraDivisor) }
    // Text fields and selects edit strings; empty means none.
    publication.value = Object.fromEntries(Object.entries(p).map(([key, value]) =>
      [key, typeof value === 'number' ? String(value) : value ?? '']))
    // Without the Kimai connector app there is no Kimai connection to edit.
    kimai.value = k ? { ...k, baseUrl: k.baseUrl ?? '' } : null
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function act(work, message) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  success.value = ''
  let ok = false
  try {
    await work()
    if (alive) success.value = message
    ok = true
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
  // A refused save keeps the typed values and the reason; a saved one shows what was stored.
  if (alive && ok) await load(true)
}
const decimal = value => String(value).trim().replace(',', '.')
const idOrNull = value => value === '' || value === null ? null : Number(value)
function saveSettings() {
  const s = settings.value
  act(() => api.saveSettings({
    referencePercent: decimal(s.referencePercent), capMultiplier: decimal(s.capMultiplier),
    hoursPerDay: Number(s.hoursPerDay), frraDivisor: Number(s.frraDivisor), allowancePercent: decimal(s.allowancePercent),
    internalContactIds: s.internalContactIds, productionCategoryIds: s.productionCategoryIds,
    paymentDay: s.paymentDay === '' ? null : Number(s.paymentDay),
    customerCostCategoryIds: s.customerCostCategoryIds, internalExpenseCategoryIds: s.internalExpenseCategoryIds,
    surplusCategoryIds: s.surplusCategoryIds, capitalCategoryIds: s.capitalCategoryIds,
    // The endpoint replaces the settings: values without a field here are sent back unchanged.
    productionModel: s.productionModel,
    liquidDiscountCategoryIds: s.liquidDiscountCategoryIds ?? [], memberAdvanceCategoryIds: s.memberAdvanceCategoryIds ?? [],
  }), t('librefinance_coop_production', 'Production settings saved.'))
}
function savePublication() {
  const p = publication.value
  act(() => api.savePublicationSettings({
    inssContactId: idOrNull(p.inssContactId), irpfContactId: idOrNull(p.irpfContactId),
    productionCategoryId: idOrNull(p.productionCategoryId), frraCategoryId: idOrNull(p.frraCategoryId),
    taxCategoryId: idOrNull(p.taxCategoryId), paymentBusinessDays: Number(p.paymentBusinessDays),
    frraPaymentMonth: Number(p.frraPaymentMonth), country: String(p.country).trim().toUpperCase(),
    productionPrefix: p.productionPrefix, frraPrefix: p.frraPrefix, inssPrefix: p.inssPrefix, irpfPrefix: p.irpfPrefix,
  }), t('librefinance_coop_production', 'Publication settings saved.'))
}
function saveKimai() {
  const token = removeToken.value ? '' : (kimaiToken.value === '' ? null : kimaiToken.value)
  act(async () => {
    await api.saveKimai({ baseUrl: kimai.value.baseUrl.trim(), userField: kimai.value.userField, token })
    kimaiToken.value = ''
    removeToken.value = false
  }, t('librefinance_coop_production', 'Kimai connection saved.'))
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-settings">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section v-if="settings" class="lf-surface">
      <h2>{{ t('librefinance_coop_production', 'Calculation') }}</h2>
      <NcNoteCard v-if="!settings.configured" type="info">{{ t('librefinance_coop_production', 'Defaults are shown. Save the settings before calculating.') }}</NcNoteCard>
      <form class="lf-form-grid" @submit.prevent="saveSettings">
        <NcTextField v-model="settings.referencePercent" :label="t('librefinance_coop_production', 'Reference percent of the administrative fee')" inputmode="decimal" required />
        <NcTextField v-model="settings.capMultiplier" :label="t('librefinance_coop_production', 'Fee cap multiplier')" inputmode="decimal" required />
        <NcTextField v-model="settings.hoursPerDay" :label="t('librefinance_coop_production', 'Hours per business day')" inputmode="numeric" required />
        <NcTextField v-model="settings.frraDivisor" :label="t('librefinance_coop_production', 'FRRA divisor')" inputmode="numeric" required />
        <NcTextField v-model="settings.allowancePercent" :label="t('librefinance_coop_production', 'Allowance percent')" inputmode="decimal" required />
        <NcTextField v-model="settings.paymentDay" :label="t('librefinance_coop_production', 'Payment day of the month (optional)')" inputmode="numeric" />
        <CoopMultiSelect id="lf-coop-internal" v-model="settings.internalContactIds" :options="contactOptions"
          :label="t('librefinance_coop_production', 'Internal customers (the cooperative itself)')" />
        <CoopMultiSelect v-for="role in roles" :id="'lf-coop-' + role.key" :key="role.key" v-model="settings[role.key]"
          :options="categoryOptions(role.kind)" :label="role.label" />
        <p class="lf-muted">{{ t('librefinance_coop_production', 'Each category is the root of a subtree: its descendants take the same role. A category may have only one role.') }}</p>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save calculation settings') }}</NcButton></div>
      </form>
    </section>
    <section v-if="publication" class="lf-surface">
      <h2>{{ t('librefinance_coop_production', 'Publication as bills') }}</h2>
      <form class="lf-form-grid" @submit.prevent="savePublication">
        <LfSelect id="lf-coop-pub-production" v-model="publication.productionCategoryId" :options="optional(categoryOptions('expense'))" :label="t('librefinance_coop_production', 'Production bill category')" />
        <LfSelect id="lf-coop-pub-frra" v-model="publication.frraCategoryId" :options="optional(categoryOptions('expense'))" :label="t('librefinance_coop_production', 'FRRA bill category')" />
        <LfSelect id="lf-coop-pub-tax" v-model="publication.taxCategoryId" :options="optional(categoryOptions('expense'))" :label="t('librefinance_coop_production', 'Withheld tax bill category')" />
        <LfSelect id="lf-coop-pub-inss" v-model="publication.inssContactId" :options="optional(contactOptions)" :label="t('librefinance_coop_production', 'INSS contact')" />
        <LfSelect id="lf-coop-pub-irpf" v-model="publication.irpfContactId" :options="optional(contactOptions)" :label="t('librefinance_coop_production', 'IRPF contact')" />
        <NcTextField v-model="publication.paymentBusinessDays" :label="t('librefinance_coop_production', 'Payment business day')" inputmode="numeric" required />
        <NcTextField v-model="publication.frraPaymentMonth" :label="t('librefinance_coop_production', 'FRRA payment month')" inputmode="numeric" required />
        <NcTextField v-model="publication.country" :label="t('librefinance_coop_production', 'Country')" maxlength="2" required />
        <NcTextField v-model="publication.productionPrefix" :label="t('librefinance_coop_production', 'Production bill prefix')" required />
        <NcTextField v-model="publication.frraPrefix" :label="t('librefinance_coop_production', 'FRRA bill prefix')" required />
        <NcTextField v-model="publication.inssPrefix" :label="t('librefinance_coop_production', 'INSS bill prefix')" required />
        <NcTextField v-model="publication.irpfPrefix" :label="t('librefinance_coop_production', 'IRPF bill prefix')" required />
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save publication settings') }}</NcButton></div>
      </form>
    </section>
    <section v-if="kimai" class="lf-surface">
      <h2>Kimai</h2>
      <form class="lf-form-grid" @submit.prevent="saveKimai">
        <NcTextField v-model="kimai.baseUrl" :label="t('librefinance_coop_production', 'Kimai address (HTTPS, without /api)')" type="url" required />
        <LfSelect id="lf-coop-kimai-field" v-model="kimai.userField" :options="userFields" :label="t('librefinance_coop_production', 'Member link field')" />
        <NcTextField v-model="kimaiToken" type="password" autocomplete="off" :disabled="removeToken"
          :label="kimai.tokenSet ? t('librefinance_coop_production', 'New API token (empty keeps the stored token)') : t('librefinance_coop_production', 'API token')" />
        <NcCheckboxRadioSwitch v-if="kimai.tokenSet" v-model="removeToken" type="checkbox">{{ t('librefinance_coop_production', 'Remove the stored token') }}</NcCheckboxRadioSwitch>
        <div class="lf-form-actions"><NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save Kimai connection') }}</NcButton></div>
      </form>
    </section>
  </div>
</template>
