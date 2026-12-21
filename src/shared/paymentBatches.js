// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
// Helpers of the payment batch dialog, kept as in the LibreFinance payments
// screen: the schedule in the workspace calendar and the method labels.

import { zonedDateTimeParts, zonedDateTimeToSeconds } from './date.js'
import { t } from '@nextcloud/l10n'

/** Unix seconds of a local date and time typed in the workspace calendar. */
export function scheduleSeconds(date, time, zone) {
  return zonedDateTimeToSeconds(date, time, zone)
}
/** Date (YYYY-MM-DD) and time (HH:MM) of Unix seconds in the workspace calendar. */
export function scheduleParts(seconds, zone) {
  return zonedDateTimeParts(seconds, zone)
}

export function methodLabel(method) {
  switch (method) {
  case 'pix_key': return t('librefinance_coop_production', 'Pix key')
  case 'pix_account': return t('librefinance_coop_production', 'Pix to bank account')
  case 'ted': return t('librefinance_coop_production', 'Bank transfer (TED)')
  case 'internal': return t('librefinance_coop_production', 'Transfer within the same bank')
  default: return method
  }
}
