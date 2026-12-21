// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Registers the cooperative production screen in the LibreFinance shell (core
// docs/MODULE_SCREENS.md). The shell lists it only where the module is enabled
// for the workspace and the user manages it; the PHP API stays authoritative.

import { createApp } from 'vue'
import { t } from '@nextcloud/l10n'
import CoopProductionView from './CoopProductionView.vue'
import { COOP_PRODUCTION_APP, SCREEN_APPS } from './api.js'

const screens = [{
  // Same id as the entry core kept for this module: the screen takes its place.
  id: 'cooperativeProduction',
  module: COOP_PRODUCTION_APP,
  label: t(COOP_PRODUCTION_APP, 'Cooperative production'),
  group: 'top',
  icon: 'production',
  managerOnly: true,
  keywords: t(COOP_PRODUCTION_APP, 'cooperative production members hours withdrawals closing calculation memory'),
  // Connector apps whose routes the screen calls (Kimai, LibreCode production rules).
  apps: [...SCREEN_APPS],
  mount(element, context) {
    const app = createApp(CoopProductionView, { context })
    app.mount(element)
    return () => app.unmount()
  },
}]

window.OCA = window.OCA || {}
window.OCA.LibreFinance = window.OCA.LibreFinance || {}
;(window.OCA.LibreFinance.moduleScreens ??= []).push(...screens)
