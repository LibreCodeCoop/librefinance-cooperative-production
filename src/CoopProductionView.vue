<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// The cooperative production screen, mounted by the LibreFinance shell
// (core docs/MODULE_SCREENS.md) with its frozen `context`. Every call goes
// through the context to this app's API, its connector apps and core; the PHP
// gates stay authoritative.
import { computed, onBeforeUnmount, provide, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import LfPageHeader from './shared/LfPageHeader.vue'
import CoopRuns from './components/CoopRuns.vue'
import CoopHours from './components/CoopHours.vue'
import CoopMembers from './components/CoopMembers.vue'
import CoopOverrides from './components/CoopOverrides.vue'
import CoopSectorContacts from './components/CoopSectorContacts.vue'
import CoopClosingsImport from './components/CoopClosingsImport.vue'
import CoopSettings from './components/CoopSettings.vue'
import { allPages, coopProductionApi, coopRouting, isCompetence, previousCompetence, setFallbackError } from './api.js'
import { setBusinessTimeZone } from './shared/date.js'

const props = defineProps({ context: { type: Object, required: true } })
const context = props.context
setFallbackError(context.errorMessage)
// Business dates follow the workspace calendar when the shell gives its zone,
// otherwise Brasília's (the payment time is entered in Brasília time).
setBusinessTimeZone(context.space?.timezone || 'America/Sao_Paulo')
const spaceId = Number(context.spaceId)
// The module's capabilities say which optional app serves which screen. A
// module without them (or a failed read) keeps its own routes and every tab.
const routing = ref(coopRouting(null))
const ready = ref(false)
const api = coopProductionApi(context, () => routing.value)
// Core records the screens show by name: contacts, categories and accounts.
const contacts = ref([])
const categoryRecords = ref([])
const accounts = ref([])
const navigate = (id, params) => context.navigate(id, params)
provide('lfNavigate', navigate)
provide('lfWorkspace', {
  activeId: ref(spaceId), contacts, categoryRecords, accounts,
  accountNameById: id => accounts.value.find(a => Number(a.id) === Number(id))?.name || ('#' + id),
  money: (minor, record) => context.formatMoney(minor, record?.currency || 'BRL'),
})
let alive = true
api.capabilities()
  .then(capabilities => { if (alive) routing.value = coopRouting(capabilities) })
  .catch(() => {})
  .finally(() => { if (alive) ready.value = true })
// Contacts, categories and accounts name records and fill the form choices: a
// failed read is shown, with a retry, instead of leaving the choices silently empty.
const lookupFailed = ref(false)
function loadLookups() {
  lookupFailed.value = false
  const failed = () => { if (alive) lookupFailed.value = true }
  allPages(after => api.contacts(after), 'contacts').then(rows => { if (alive) contacts.value = rows }).catch(failed)
  allPages(after => api.categories(after), 'categories').then(rows => { if (alive) categoryRecords.value = rows }).catch(failed)
  api.accounts().then(data => { if (alive) accounts.value = Array.isArray(data?.accounts) ? data.accounts : [] }).catch(failed)
}
loadLookups()
onBeforeUnmount(() => { alive = false })
const w = { contacts, categoryRecords, money: (minor, record) => context.formatMoney(minor, record?.currency || 'BRL') }
const tabs = computed(() => [
  { id: 'runs', label: t('librefinance_coop_production', 'Closings') },
  { id: 'hours', label: t('librefinance_coop_production', 'Hours') },
  { id: 'members', label: t('librefinance_coop_production', 'Cooperative members') },
  ...routing.value.revenueModel ? [
    { id: 'overrides', label: t('librefinance_coop_production', 'Overrides') },
    { id: 'sectors', label: t('librefinance_coop_production', 'Sector contacts') },
  ] : [],
  { id: 'closings', label: t('librefinance_coop_production', 'Historical closings') },
  { id: 'settings', label: t('librefinance_coop_production', 'Settings') },
])
const tab = ref('runs')
const competence = ref(previousCompetence())
const validCompetence = computed(() => isCompetence(competence.value) ? competence.value : '')

function contactName(id) {
  if (id === null || id === undefined) return '—'
  return w.contacts.value.find(c => Number(c.id) === Number(id))?.name || '#' + id
}
function categoryName(id) {
  if (id === null || id === undefined) return '—'
  const category = w.categoryRecords.value.find(c => Number(c.id) === Number(id))
  return category ? [category.code, category.name].filter(Boolean).join(' · ') : '#' + id
}
// Core documents open in the shell's documents screen, never by a URL.
function openDocument(document) {
  if (!document) return
  navigate('documents', { document: { id: Number(document.id), kind: document.kind } })
}
provide('lfCoop', { api, spaceId, routing, contactName, categoryName, money: w.money, openDocument })
</script>
<template>
  <div class="lf-view lf-coop">
    <LfPageHeader :title="t('librefinance_coop_production', 'Cooperative production')"
      :eyebrow="t('librefinance_coop_production', 'COOPERATIVE EXTENSION')"
      :description="t('librefinance_coop_production', 'Monthly production of the members: worked hours, calculation memory, approval and publication of the withdrawals.')" />
    <div class="lf-coop-toolbar">
      <nav class="lf-coop-tabs" :aria-label="t('librefinance_coop_production', 'Cooperative production sections')">
        <NcButton v-for="item in tabs" :key="item.id"
          :variant="tab === item.id ? 'primary' : 'tertiary'"
          :aria-current="tab === item.id ? 'page' : undefined"
          :data-testid="'coop-tab-' + item.id" @click="tab = item.id">
          {{ item.label }}
        </NcButton>
      </nav>
      <label v-if="['runs', 'hours', 'members'].includes(tab)" class="lf-coop-competence">
        <span>{{ t('librefinance_coop_production', 'Worked month') }}</span>
        <input v-model="competence" type="month" required data-testid="coop-competence">
      </label>
    </div>
    <NcNoteCard v-if="lookupFailed" type="warning">
      {{ t('librefinance_coop_production', 'Contacts, categories or accounts could not be read: names and choices may be missing.') }}
      <NcButton variant="tertiary" @click="loadLookups">{{ t('librefinance_coop_production', 'Try again') }}</NcButton>
    </NcNoteCard>
    <p v-if="!ready" class="lf-muted" role="status">{{ t('librefinance_coop_production', 'Loading…') }}</p>
    <CoopRuns v-else-if="tab === 'runs'" :competence="validCompetence" />
    <CoopHours v-else-if="tab === 'hours'" :competence="validCompetence" />
    <CoopMembers v-else-if="tab === 'members'" :competence="validCompetence" />
    <CoopOverrides v-else-if="tab === 'overrides'" />
    <CoopSectorContacts v-else-if="tab === 'sectors'" />
    <CoopClosingsImport v-else-if="tab === 'closings'" />
    <CoopSettings v-else />
  </div>
</template>
<style scoped>
.lf-coop-toolbar { display: flex; flex-wrap: wrap; gap: 12px; align-items: end; justify-content: space-between; margin-bottom: 12px; }
.lf-coop-tabs { display: flex; flex-wrap: wrap; gap: 4px; }
.lf-coop-competence { display: flex; flex-direction: column; gap: 4px; font-weight: 600; }
@media print {
  .lf-coop-toolbar, .lf-coop :deep(.lf-page-header) { display: none; }
}
</style>
