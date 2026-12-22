<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import ContactAvatar from './ContactAvatar.vue'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  // [{ value, label, contact? }]: a contact shows its image and details.
  options: { type: Array, default: () => [] },
  label: { type: String, required: true },
  id: { type: String, required: true },
  disabled: { type: Boolean, default: false },
  placeholder: { type: String, default: undefined },
})
const emit = defineEmits(['update:modelValue'])
const selected = computed(() => props.options.find(option =>
  String(option.value) === String(props.modelValue)) ?? null)
const withContacts = computed(() => props.options.some(option => option.contact))
const contactDetail = contact => [contact?.email, contact?.tax_id].filter(Boolean).join(' · ')
function choose(item) {
  emit('update:modelValue', item ? item.value : '')
}
</script>
<template>
  <div class="lf-field">
    <label class="lf-field-label" :for="id">{{ label }}</label>
    <NcSelect :input-id="id" :model-value="selected" :options="options"
      label="label" :searchable="options.length > 6"
      :clearable="false" :disabled="disabled" :placeholder="placeholder ?? t('librefinance_coop_production', 'Select…')"
      :aria-label="label"
      @update:model-value="choose">
      <template v-if="withContacts" #option="option">
        <span class="lf-select-contact"><ContactAvatar v-if="option.contact" :contact="option.contact" :size="28" />
          <span>{{ option.label }}<small v-if="contactDetail(option.contact)">{{ contactDetail(option.contact) }}</small></span></span>
      </template>
      <template v-if="withContacts" #selected-option="option">
        <span class="lf-select-contact"><ContactAvatar v-if="option.contact" :contact="option.contact" :size="20" /><span>{{ option.label }}</span></span>
      </template>
    </NcSelect>
  </div>
</template>
<style>
.lf-select-contact { display: flex; align-items: center; gap: 8px; min-width: 0; max-width: 100%; }
.lf-select-contact > span:last-child { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.lf-select-contact small { display: block; color: var(--color-text-maxcontrast); }
</style>
