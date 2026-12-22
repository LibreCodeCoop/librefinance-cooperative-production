<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Contact name preceded by its image.
import { computed, inject } from 'vue'
import ContactAvatar from '../shared/ContactAvatar.vue'

const props = defineProps({
  id: { type: Number, default: null },
  // Name the caller already has; without it, the contact's current name is shown.
  name: { type: String, default: '' },
})
const { contactName } = inject('lfCoop')
const { contacts } = inject('lfWorkspace')
const label = computed(() => props.name || contactName(props.id))
const contact = computed(() => contacts.value.find(c => Number(c.id) === props.id) ?? { name: label.value })
</script>
<template>
  <span class="lf-coop-contact"><ContactAvatar v-if="id" :contact="contact" /><span>{{ label }}</span></span>
</template>
<style scoped>
.lf-coop-contact { display: inline-flex; align-items: center; gap: 6px; }
</style>
