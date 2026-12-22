<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Image of a LibreFinance contact: its own logo or photo, the photo of its Nextcloud account,
// or its initials. Decorative: the name is always shown beside it.
import { computed, inject, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import NcAvatar from '@nextcloud/vue/components/NcAvatar'

const props = defineProps({
  // Contact as core lists it: { id, name, logo_version?, user_id? }
  contact: { type: Object, required: true },
  size: { type: Number, default: 24 },
})
const { activeId } = inject('lfWorkspace')
const image = computed(() => props.contact.logo_version
  ? generateUrl('/apps/librefinance/api/spaces/' + Number(activeId.value) + '/contacts/' + Number(props.contact.id)
    + '/logo?v=' + Number(props.contact.logo_version)) : '')
const failed = ref(false)
watch(image, () => { failed.value = false })
</script>
<template>
  <span class="lf-contact-avatar" aria-hidden="true">
    <img v-if="image && !failed" :src="image" alt="" :width="size" :height="size" loading="lazy" @error="failed = true">
    <NcAvatar v-else :key="contact.user_id || ''" :user="contact.user_id || undefined" :is-no-user="!contact.user_id"
      :display-name="contact.name" :size="size" disable-menu disable-tooltip hide-status />
  </span>
</template>
<style scoped>
.lf-contact-avatar { display: inline-flex; flex: 0 0 auto; }
.lf-contact-avatar img { object-fit: contain; border-radius: var(--border-radius-small, 4px); }
</style>
