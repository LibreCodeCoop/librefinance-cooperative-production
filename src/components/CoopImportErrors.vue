<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->
<script setup>
// Row errors of a refused import (invalid_import): nothing was imported.
import { t } from '@nextcloud/l10n'
defineProps({ errors: { type: Array, default: () => [] } })
</script>
<template>
  <div v-if="errors.length" class="lf-table-scroll" data-testid="coop-import-errors">
    <table class="lf-data-table">
      <thead><tr><th>{{ t('librefinance_coop_production', 'Row') }}</th><th>{{ t('librefinance_coop_production', 'Column') }}</th>
        <th>{{ t('librefinance_coop_production', 'Error') }}</th><th>{{ t('librefinance_coop_production', 'Reference') }}</th></tr></thead>
      <tbody><tr v-for="(e, i) in errors" :key="i">
        <td>{{ e.row }}</td><td>{{ e.column || '—' }}</td><td class="lf-code">{{ e.code }}</td><td>{{ e.reference || '—' }}</td>
      </tr></tbody>
    </table>
  </div>
</template>
