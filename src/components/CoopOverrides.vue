<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Production overrides of core cash events and documents (the legacy
// Akaunting custom fields): competence, fixed discount, treatment and the
// contract customer.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import CoopContact from './CoopContact.vue'
import LfSelect from '../shared/LfSelect.vue'
import { coopProductionError, isCompetence } from '../api.js'

const { api } = inject('lfCoop')
const w = inject('lfWorkspace')
const overrides = ref([])
const busy = ref(false)
const error = ref('')
const success = ref('')
const editing = ref(null)
const removing = ref(null)
let alive = true
const treatments = computed(() => [
  { value: '', label: t('librefinance_coop_production', 'Default') },
  { value: 'include_pending', label: t('librefinance_coop_production', 'Include even if unpaid') },
  { value: 'ignore', label: t('librefinance_coop_production', 'Ignore') },
  { value: 'distinct', label: t('librefinance_coop_production', 'Distinct money (not a duplicate)') },
])
const kinds = [
  { value: 'event', label: t('librefinance_coop_production', 'Cash event') },
  { value: 'document', label: t('librefinance_coop_production', 'Document') },
]
const contactOptions = computed(() => [{ value: '', label: '—' },
  ...w.contacts.value.map(c => ({ value: Number(c.id), label: c.name, contact: c }))])
const treatmentLabel = value => treatments.value.find(o => o.value === (value ?? ''))?.label ?? value

async function load() {
  busy.value = true
  try {
    const result = await api.overrides()
    if (alive) overrides.value = result.overrides
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
function edit(row = null) {
  editing.value = {
    entityKind: row?.entityKind ?? 'event', entityKey: row?.entityKey ?? '', competence: row?.competence ?? '',
    discountPercent: row?.discountPercent ?? '', treatment: row?.treatment ?? '',
    customerContactId: row?.customerContactId ?? '', existing: row !== null,
  }
}
async function act(work, message) {
  if (busy.value) return false
  busy.value = true
  error.value = ''
  success.value = ''
  let ok = false
  try {
    await work()
    success.value = message
    ok = true
  } catch (cause) {
    error.value = coopProductionError(cause)
  } finally {
    busy.value = false
  }
  await load()
  return ok
}
async function save() {
  const f = editing.value
  if (f.competence && !isCompetence(f.competence)) {
    error.value = t('librefinance_coop_production', 'The competence must be a month in the form YYYY-MM.')
    return
  }
  const body = {
    entityKind: f.entityKind, entityKey: String(f.entityKey).trim(), competence: f.competence || null,
    discountPercent: String(f.discountPercent).trim().replace(',', '.') || null, treatment: f.treatment || null,
    customerContactId: f.customerContactId === '' ? null : Number(f.customerContactId),
  }
  // Close only the editor this save came from: another one may be open by now.
  if (await act(() => api.saveOverride(body), t('librefinance_coop_production', 'Override saved.')) && editing.value === f) editing.value = null
}
async function remove() {
  const row = removing.value
  removing.value = null
  await act(() => api.deleteOverride(row.id), t('librefinance_coop_production', 'Override removed.'))
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-overrides">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance_coop_production', 'Production overrides') }}</h2>
        <NcButton variant="primary" @click="edit()">{{ t('librefinance_coop_production', 'New override') }}</NcButton>
      </div>
      <p class="lf-muted">{{ t('librefinance_coop_production', 'Overrides change how an entry counts in the production. Entries read by an approved run cannot change, except to mark distinct money.') }}</p>
      <div v-if="overrides.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance_coop_production', 'Entry') }}</th><th>{{ t('librefinance_coop_production', 'Competence') }}</th>
          <th>{{ t('librefinance_coop_production', 'Fixed discount') }}</th><th>{{ t('librefinance_coop_production', 'Treatment') }}</th>
          <th>{{ t('librefinance_coop_production', 'Contract customer') }}</th><th>{{ t('librefinance_coop_production', 'Changed by') }}</th><th /></tr></thead>
        <tbody><tr v-for="o in overrides" :key="o.id">
          <td>
            <span v-if="o.entityKind === 'document'">{{ t('librefinance_coop_production', 'Document #{id}', { id: o.entityKey }) }}</span>
            <span v-else class="lf-code">{{ o.entityKey }}</span>
          </td>
          <td>{{ o.competence || '—' }}</td>
          <td>{{ o.discountPercent ? o.discountPercent + ' %' : '—' }}</td>
          <td>{{ o.treatment ? treatmentLabel(o.treatment) : '—' }}</td>
          <td><CoopContact :id="o.customerContactId" /></td>
          <td>{{ o.updatedBy }}</td>
          <td>
            <NcButton variant="tertiary" @click="edit(o)">{{ t('librefinance_coop_production', 'Edit') }}</NcButton>
            <NcButton variant="tertiary" @click="removing = o">{{ t('librefinance_coop_production', 'Remove') }}</NcButton>
          </td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance_coop_production', 'No overrides')" />
    </section>
    <NcDialog v-if="editing" :open="true" size="normal" content-classes="lf-finance-dialog-content"
      :name="t('librefinance_coop_production', 'Production override')" @update:open="$event || (editing = null)">
      <form class="lf-dialog-form" @submit.prevent="save">
        <LfSelect id="lf-coop-override-kind" v-model="editing.entityKind" :options="kinds"
          :disabled="editing.existing" :label="t('librefinance_coop_production', 'Entry type')" />
        <NcTextField v-model="editing.entityKey" :disabled="editing.existing" required maxlength="64"
          :label="editing.entityKind === 'document' ? t('librefinance_coop_production', 'Document ID') : t('librefinance_coop_production', 'Cash event key (alloc:, hist: or journal:)')" />
        <NcTextField v-model="editing.competence" :label="t('librefinance_coop_production', 'Financial competence (YYYY-MM, optional)')" maxlength="7" />
        <NcTextField v-model="editing.discountPercent" :label="t('librefinance_coop_production', 'Fixed discount percent (optional)')" inputmode="decimal" />
        <LfSelect id="lf-coop-override-treatment" v-model="editing.treatment" :options="treatments" :label="t('librefinance_coop_production', 'Treatment')" />
        <LfSelect id="lf-coop-override-customer" v-model="editing.customerContactId" :options="contactOptions" :label="t('librefinance_coop_production', 'Contract customer')" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="editing = null">{{ t('librefinance_coop_production', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy || !String(editing.entityKey).trim()">{{ t('librefinance_coop_production', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
    <NcDialog v-if="removing" :open="true" size="small" :name="t('librefinance_coop_production', 'Remove override')"
      @update:open="$event || (removing = null)">
      <p>{{ t('librefinance_coop_production', 'The entry will count again by its default rules.') }}</p>
      <div class="lf-form-actions">
        <NcButton variant="tertiary" @click="removing = null">{{ t('librefinance_coop_production', 'Cancel') }}</NcButton>
        <NcButton variant="error" @click="remove">{{ t('librefinance_coop_production', 'Remove') }}</NcButton>
      </div>
    </NcDialog>
  </div>
</template>
