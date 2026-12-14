import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'

const root = new URL('../src/', import.meta.url)
const read = (path) => readFile(new URL(path, root), 'utf8')
const readJson = (path) => read(path).then(JSON.parse)

test('the settings page shows the "how much to set aside" section', async () => {
  const settings = await read('pages/admin/Settings.vue')

  assert.match(settings, /import EnvelopeNoticeSettings from '@\/components\/settings\/EnvelopeNoticeSettings\.vue'/)
  assert.match(settings, /<EnvelopeNoticeSettings \/>/)
})

test('the API module calls the envelope notice endpoints', async () => {
  const api = await read('api/envelopeNotice.ts')

  assert.match(api, /get<EnvelopeNoticeState>\('\/settings\/envelope-notice'\)/)
  assert.match(api, /put<EnvelopeNoticeState>\('\/settings\/envelope-notice', body\)/)
  assert.match(api, /post<\{ to: string; subject: string \}>\('\/settings\/envelope-notice\/test'\)/)
})

test('the section edits the switch, recipient, both rates and the threshold, and sends a test', async () => {
  const section = await read('components/settings/EnvelopeNoticeSettings.vue')

  for (const id of ['enabled', 'recipient', 'rate-low', 'rate-high', 'threshold', 'save', 'test', 'error']) {
    assert.match(section, new RegExp(`data-testid="envelope-notice-${id}"`), id)
  }
  assert.match(section, /id="envelope-notice"/, 'the e-mail links to the section by its anchor')
  assert.match(section, /tax_rate_low: Number\(rateLow\.value\)/)
  assert.match(section, /income_threshold: Number\(threshold\.value\)/)
})

test('both languages have the same envelope notice texts', async () => {
  const cs = (await readJson('i18n/cs.json')).settings.envelope_notice
  const en = (await readJson('i18n/en.json')).settings.envelope_notice

  assert.deepEqual(Object.keys(cs).sort(), Object.keys(en).sort())
  const section = await read('components/settings/EnvelopeNoticeSettings.vue')
  for (const key of section.matchAll(/t\('settings\.envelope_notice\.(\w+)'/g)) {
    assert.ok(cs[key[1]], `missing cs text ${key[1]}`)
  }
  assert.match(cs.test_sent, /\{to\}/)
})
