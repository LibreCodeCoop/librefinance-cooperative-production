// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

/**
 * Neutralize spreadsheet formula injection in a free-text field: a value that a
 * spreadsheet could evaluate (leading = + - @ tab or carriage return, also after
 * whitespace) is prefixed with an apostrophe. Numeric columns never pass through here.
 */
export function neutralizeCsvText(value) {
  const text = value === null || value === undefined ? '' : String(value)
  return /^\s*[=+\-@\t\r]/.test(text) ? "'" + text : text
}
