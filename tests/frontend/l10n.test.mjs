// SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
import test from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'

const root = new URL('../../', import.meta.url)
const read = path => readFileSync(new URL(path, root), 'utf8')
const sources = dir => readdirSync(new URL(dir, root), { withFileTypes: true }).flatMap(entry => entry.isDirectory()
  ? sources(dir + entry.name + '/')
  : /\.(js|vue)$/.test(entry.name) ? [dir + entry.name] : [])

test('browser and PHP catalogs match and every screen string is translated', () => {
  const catalog = JSON.parse(read('l10n/pt_BR.json'))
  let registered
  runInNewContext(read('l10n/pt_BR.js'), {
    OC: { L10N: { register: (app, translations, pluralForm) => {
      assert.equal(app, 'librefinance_coop_production')
      registered = JSON.parse(JSON.stringify({ translations, pluralForm }))
    } } },
  }, { timeout: 1000 })
  assert.deepEqual(registered, catalog)
  let count = 0
  for (const path of sources('src/')) {
    const text = read(path)
    assert.ok(!/\b[tn]\('librefinance',/.test(text), 'core translation domain in ' + path)
    for (const [, key] of text.matchAll(/\b[tn]\((?:'librefinance_coop_production'|COOP_PRODUCTION_APP), '([^']+)'(?=[,)])/g)) {
      count++
      assert.ok(catalog.translations[key], 'Missing Portuguese translation: ' + key)
    }
  }
  assert.ok(count > 100)
})
