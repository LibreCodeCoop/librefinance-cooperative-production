<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Cooperative members (legacy member configuration): terms valid in the
// competence, their append-only history and the link to the Kimai user.
import { computed, inject, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import LfSelect from '../shared/LfSelect.vue'
import { COOP_KIMAI_APP, coopProductionError, isCompetence } from '../api.js'
import { formatMinorUnits, parseMinorUnits } from '../shared/money.js'

const props = defineProps({ competence: { type: String, default: '' } })
const { api, routing, contactName, money } = inject('lfCoop')
const w = inject('lfWorkspace')
const members = ref([])
const links = ref({})
const busy = ref(false)
const error = ref('')
const success = ref('')
const selected = ref(null)
const kimaiUser = ref('')
const account = ref('')
const dialog = ref(null) // 'member' | 'version'
const form = ref({})
let generation = 0
const contactOptions = computed(() => w.contacts.value.map(c => ({ value: Number(c.id), label: c.name })))
// The Kimai user links belong to the Kimai connector app.
const kimaiLinks = computed(() => routing.value.kimaiLinks === COOP_KIMAI_APP)

function emptyTerms() {
  return { effectiveFrom: props.competence, weight: '1', contractedHours: '160', activeFrom: props.competence,
    activeThrough: '', dependents: '0', capital: '0' }
}
// keepError: a refresh after a refused change keeps its explanation.
async function load(keepError = false) {
  const token = ++generation
  busy.value = true
  if (!keepError) error.value = ''
  try {
    const [list, kimai] = await Promise.all([api.members(props.competence || null), api.kimaiLinks()])
    if (token !== generation) return
    members.value = list.members
    links.value = Object.fromEntries(kimai.links.map(l => [l.memberId, l.kimaiUser]))
  } catch (cause) {
    if (token === generation) error.value = coopProductionError(cause)
  } finally {
    if (token === generation) busy.value = false
  }
}
async function open(memberId) {
  error.value = ''
  try {
    selected.value = await api.member(memberId)
    kimaiUser.value = links.value[memberId] || ''
    account.value = selected.value.member.userId || ''
  } catch (cause) {
    error.value = coopProductionError(cause)
  }
}
async function act(work, message) {
  if (busy.value) return false
  busy.value = true
  error.value = ''
  success.value = ''
  try {
    await work()
    success.value = message
    return true
  } catch (cause) {
    error.value = coopProductionError(cause)
    return false
  } finally {
    busy.value = false
    await load(true)
  }
}
function terms() {
  const f = form.value
  for (const month of [f.effectiveFrom, f.activeFrom]) {
    if (!isCompetence(month)) throw new Error(t('librefinance_coop_production', 'The competence must be a month in the form YYYY-MM.'))
  }
  if (f.activeThrough && !isCompetence(f.activeThrough)) throw new Error(t('librefinance_coop_production', 'The competence must be a month in the form YYYY-MM.'))
  return {
    effectiveFrom: f.effectiveFrom, weight: String(f.weight).trim().replace(',', '.'),
    contractedHours: Number(f.contractedHours), activeFrom: f.activeFrom,
    activeThrough: f.activeThrough || null, dependents: Number(f.dependents),
    capitalDeductionMinor: parseMinorUnits(f.capital),
  }
}
function newMember() {
  form.value = { contactId: '', taxId: '', userId: '', ...emptyTerms() }
  dialog.value = 'member'
}
function newVersion() {
  const latest = selected.value.versions.at(-1)
  form.value = { ...emptyTerms(), weight: latest?.weight ?? '1', contractedHours: String(latest?.contractedHours ?? 160),
    activeFrom: latest?.activeFrom ?? props.competence, activeThrough: latest?.activeThrough ?? '',
    dependents: String(latest?.dependents ?? 0), capital: formatMinorUnits(latest?.capitalDeductionMinor ?? 0) }
  dialog.value = 'version'
}
async function save() {
  let body
  try {
    body = terms()
  } catch (cause) {
    error.value = cause.message
    return
  }
  const memberId = selected.value?.member.id
  const ok = dialog.value === 'member'
    ? await act(() => api.createMember({ ...body, contactId: Number(form.value.contactId), taxId: form.value.taxId.trim(),
      userId: form.value.userId.trim() || null }),
      t('librefinance_coop_production', 'Member registered.'))
    : await act(() => api.addMemberVersion(memberId, body), t('librefinance_coop_production', 'New terms recorded.'))
  if (ok) {
    dialog.value = null
    if (memberId) await open(memberId)
  }
}
async function saveKimai() {
  const memberId = selected.value.member.id
  if (await act(() => api.linkKimai(memberId, kimaiUser.value.trim()), t('librefinance_coop_production', 'Kimai link saved.'))) await open(memberId)
}
async function saveAccount() {
  const memberId = selected.value.member.id
  if (await act(() => api.linkMemberUser(memberId, account.value.trim()), t('librefinance_coop_production', 'Nextcloud account saved.'))) await open(memberId)
}
watch(() => props.competence, () => { selected.value = null; load() }, { immediate: true })
onBeforeUnmount(() => { ++generation })
</script>
<template>
  <div data-testid="coop-members">
    <NcNoteCard v-if="error" type="error" role="alert">{{ error }}</NcNoteCard>
    <NcNoteCard v-if="success" type="success" role="status">{{ success }}</NcNoteCard>
    <section v-if="selected" class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ contactName(selected.member.contactId) }} <span class="lf-code lf-muted">{{ selected.member.taxId }}</span></h2>
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="selected = null">{{ t('librefinance_coop_production', 'Back to members') }}</NcButton>
          <NcButton variant="primary" @click="newVersion">{{ t('librefinance_coop_production', 'New terms') }}</NcButton>
        </div>
      </div>
      <h3>{{ t('librefinance_coop_production', 'Terms history') }}</h3>
      <div class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance_coop_production', 'Effective from') }}</th><th>{{ t('librefinance_coop_production', 'Weight') }}</th>
          <th>{{ t('librefinance_coop_production', 'Contracted hours') }}</th><th>{{ t('librefinance_coop_production', 'Dependents') }}</th>
          <th>{{ t('librefinance_coop_production', 'Active period') }}</th><th class="lf-numeric">{{ t('librefinance_coop_production', 'Capital deduction') }}</th>
          <th>{{ t('librefinance_coop_production', 'Recorded by') }}</th></tr></thead>
        <tbody><tr v-for="v in selected.versions" :key="v.id">
          <td>{{ v.effectiveFrom }}</td><td>{{ v.weight }}</td><td>{{ v.contractedHours }}</td><td>{{ v.dependents }}</td>
          <td>{{ v.activeFrom }} – {{ v.activeThrough || '…' }}</td>
          <td class="lf-numeric">{{ money(v.capitalDeductionMinor) }}</td><td>{{ v.createdBy }}</td>
        </tr></tbody>
      </table></div>
      <h3>{{ t('librefinance_coop_production', 'Nextcloud account') }}</h3>
      <p class="lf-muted">{{ t('librefinance_coop_production', 'Optional. Links the member to their Nextcloud account; it does not change any calculation.') }}</p>
      <form class="lf-form-grid" @submit.prevent="saveAccount">
        <NcTextField v-model="account" :label="t('librefinance_coop_production', 'Nextcloud account (empty removes the link)')" maxlength="64" />
        <div class="lf-form-actions"><NcButton type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save Nextcloud account') }}</NcButton></div>
      </form>
      <h3 v-if="kimaiLinks">{{ t('librefinance_coop_production', 'Kimai user') }}</h3>
      <form v-if="kimaiLinks" class="lf-form-grid" @submit.prevent="saveKimai">
        <NcTextField v-model="kimaiUser" :label="t('librefinance_coop_production', 'Kimai user (empty removes the link)')" maxlength="190" />
        <div class="lf-form-actions"><NcButton type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save Kimai link') }}</NcButton></div>
      </form>
    </section>
    <section v-else class="lf-surface">
      <div class="lf-section-heading">
        <h2>{{ t('librefinance_coop_production', 'Cooperative members') }}</h2>
        <NcButton variant="primary" @click="newMember">{{ t('librefinance_coop_production', 'Register member') }}</NcButton>
      </div>
      <p class="lf-muted">{{ t('librefinance_coop_production', 'Terms valid in the selected worked month.') }}</p>
      <div v-if="members.length" class="lf-table-scroll"><table class="lf-data-table">
        <thead><tr><th>{{ t('librefinance_coop_production', 'Cooperative member') }}</th><th>{{ t('librefinance_coop_production', 'CPF/CNPJ') }}</th>
          <th>{{ t('librefinance_coop_production', 'Weight') }}</th><th>{{ t('librefinance_coop_production', 'Contracted hours') }}</th>
          <th>{{ t('librefinance_coop_production', 'Dependents') }}</th><th class="lf-numeric">{{ t('librefinance_coop_production', 'Capital deduction') }}</th>
          <th>{{ t('librefinance_coop_production', 'Nextcloud account') }}</th>
          <th>{{ t('librefinance_coop_production', 'Kimai user') }}</th><th>{{ t('librefinance_coop_production', 'Status') }}</th><th /></tr></thead>
        <tbody><tr v-for="e in members" :key="e.member.id">
          <td><strong>{{ contactName(e.member.contactId) }}</strong></td>
          <td class="lf-code">{{ e.member.taxId }}</td>
          <td>{{ e.version?.weight ?? '—' }}</td><td>{{ e.version?.contractedHours ?? '—' }}</td>
          <td>{{ e.version?.dependents ?? '—' }}</td>
          <td class="lf-numeric">{{ e.version ? money(e.version.capitalDeductionMinor) : '—' }}</td>
          <td>{{ e.member.userId || '—' }}</td>
          <td>{{ links[e.member.id] || '—' }}</td>
          <td><span :class="e.active ? 'lf-state lf-state-good' : 'lf-state'">{{ e.active ? t('librefinance_coop_production', 'Active') : t('librefinance_coop_production', 'Inactive') }}</span></td>
          <td><NcButton variant="tertiary" @click="open(e.member.id)">{{ t('librefinance_coop_production', 'Details') }}</NcButton></td>
        </tr></tbody>
      </table></div>
      <NcEmptyContent v-else-if="!busy" :name="t('librefinance_coop_production', 'No members')"
        :description="t('librefinance_coop_production', 'Register the members linked to their LibreFinance contacts.')" />
    </section>
    <NcDialog v-if="dialog" :open="true" size="normal" content-classes="lf-finance-dialog-content"
      :name="dialog === 'member' ? t('librefinance_coop_production', 'Register member') : t('librefinance_coop_production', 'New terms')"
      @update:open="$event || (dialog = null)">
      <form class="lf-dialog-form" @submit.prevent="save">
        <template v-if="dialog === 'member'">
          <LfSelect id="lf-coop-member-contact" v-model="form.contactId" :options="contactOptions" :label="t('librefinance_coop_production', 'Contact')" />
          <NcTextField v-model="form.taxId" :label="t('librefinance_coop_production', 'CPF/CNPJ')" required maxlength="20" />
          <NcTextField v-model="form.userId" :label="t('librefinance_coop_production', 'Nextcloud account (optional)')" maxlength="64" />
        </template>
        <NcTextField v-model="form.effectiveFrom" :label="t('librefinance_coop_production', 'Effective from (YYYY-MM)')" required maxlength="7" />
        <NcTextField v-model="form.weight" :label="t('librefinance_coop_production', 'Weight')" inputmode="decimal" required />
        <NcTextField v-model="form.contractedHours" :label="t('librefinance_coop_production', 'Contracted hours per month')" inputmode="numeric" required />
        <NcTextField v-model="form.dependents" :label="t('librefinance_coop_production', 'Dependents')" inputmode="numeric" required />
        <NcTextField v-model="form.activeFrom" :label="t('librefinance_coop_production', 'Active from (YYYY-MM)')" required maxlength="7" />
        <NcTextField v-model="form.activeThrough" :label="t('librefinance_coop_production', 'Active through (YYYY-MM, optional)')" maxlength="7" />
        <NcTextField v-model="form.capital" :label="t('librefinance_coop_production', 'Monthly capital deduction')" inputmode="decimal" />
        <div class="lf-form-actions">
          <NcButton variant="tertiary" @click="dialog = null">{{ t('librefinance_coop_production', 'Cancel') }}</NcButton>
          <NcButton variant="primary" type="submit" :disabled="busy">{{ t('librefinance_coop_production', 'Save') }}</NcButton>
        </div>
      </form>
    </NcDialog>
  </div>
</template>
