<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Sector contacts: one customer tax ID split into sectors (time tracker
// customers "tax id|sector"), each sector its own LibreFinance contact.
// Saving sends the whole list; a row left out is removed.
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import CoopContact from './CoopContact.vue'
import LfSelect from '../shared/LfSelect.vue'
import { coopProductionError } from '../api.js'

const { api } = inject('lfCoop')
const w = inject('lfWorkspace')
const rows = ref([])
const draft = ref({ taxId: '', sector: '', contactId: '' })
const busy = ref(false)
const error = ref('')
const success = ref('')
// The list replaces every row on save: it is saved only after it was read.
const loaded = ref(false)
let alive = true
const contactOptions = computed(() => w.contacts.value.map(c => ({ value: Number(c.id), label: c.name, contact: c })))

async function load() {
  busy.value = true
  try {
    const result = await api.sectorContacts()
    if (alive) {
      rows.value = result.sectorContacts
      loaded.value = true
    }
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
}
async function save(next, message) {
  if (busy.value || !loaded.value) return
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await api.saveSectorContacts(next)
    if (alive) success.value = message
  } catch (cause) {
    if (alive) error.value = coopProductionError(cause)
  } finally {
    if (alive) busy.value = false
  }
  await load()
}
async function add() {
  const row = { taxId: draft.value.taxId.trim(), sector: draft.value.sector.trim(), contactId: Number(draft.value.contactId) }
  await save([...rows.value, row], t('librefinance_coop_production', 'Sector contact saved.'))
  if (!error.value) draft.value = { taxId: '', sector: '', contactId: '' }
}
function remove(row) {
  save(rows.value.filter(item => item !== row), t('librefinance_coop_production', 'Sector contact removed.'))
}
onMounted(load)
onBeforeUnmount(() => { alive = false })
</script>
<template>
  <div data-testid="coop-sector-contacts">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section class="lf-surface">
      <h2>{{ t('librefinance_coop_production', 'Sector contacts') }}</h2>
      <p class="lf-muted">{{ t('librefinance_coop_production', 'A customer tax ID with sectors in the time tracker (tax ID|sector) counts each sector as its own contact.') }}</p>
      <div v-if="rows.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance_coop_production', 'Tax ID') }}</th><th>{{ t('librefinance_coop_production', 'Sector') }}</th>
          <th>{{ t('librefinance_coop_production', 'Contact') }}</th><th>{{ t('librefinance_coop_production', 'Changed by') }}</th><th /></tr></thead>
        <tbody><tr v-for="row in rows" :key="row.taxId + '|' + row.sector">
          <td class="lf-code">{{ row.taxId }}</td><td>{{ row.sector }}</td><td><CoopContact :id="row.contactId" /></td>
          <td>{{ row.updatedBy }}</td>
          <td><NcButton variant="tertiary" :disabled="busy" @click="remove(row)">{{ t('librefinance_coop_production', 'Remove') }}</NcButton></td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance_coop_production', 'No sector contacts')" />
      <form class="lf-form-grid" @submit.prevent="add">
        <NcTextField v-model="draft.taxId" :label="t('librefinance_coop_production', 'Tax ID')" required maxlength="40" />
        <NcTextField v-model="draft.sector" :label="t('librefinance_coop_production', 'Sector')" required maxlength="120" />
        <LfSelect id="lf-coop-sector-contact" v-model="draft.contactId" :options="contactOptions" :label="t('librefinance_coop_production', 'Contact')" />
        <div class="lf-form-actions">
          <NcButton type="submit" :disabled="busy || !loaded || !draft.taxId.trim() || !draft.sector.trim() || !draft.contactId">
            {{ t('librefinance_coop_production', 'Save sector contact') }}
          </NcButton>
        </div>
      </form>
    </section>
  </div>
</template>
