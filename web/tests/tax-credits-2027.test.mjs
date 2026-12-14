import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import ts from 'typescript'

const root = new URL('../src/', import.meta.url)
const read = (path) => readFile(new URL(path, root), 'utf8')

const engineSource = await read('composables/useTaxEngine.ts')
const { outputText } = ts.transpileModule(engineSource, { compilerOptions: { module: ts.ModuleKind.ESNext } })
const { regular } = await import(`data:text/javascript;base64,${Buffer.from(outputText).toString('base64')}`)

// The 2027 constants the engine reads (TaxConstants::forYear(2027) on the backend).
const c2027 = {
  expense_caps: { 30: 600000, 40: 800000, 60: 1200000, 80: 1600000 },
  mortgage_cap: 150000, pension_cap: 48000,
  tax_rate_low: 0.15, tax_rate_high: 0.23, tax_high_threshold: 1859868,
  credit_taxpayer: 30840, credit_spouse: 24840, child_credits: [15204, 22320, 27840],
  credit_student: 4020, childcare_cap: 24900, credit_sales_records: 5000,
  social_rate: 0.292, health_rate: 0.135, social_assessment_pct: 0.55, health_assessment_pct: 0.5,
  social_min_base_main: 216996, social_min_base_secondary: 68196, health_min_base: 309978,
}
const profile = (over = {}) => ({
  activity_rate: 60, use_actual_expenses: false, actual_expenses: 0, flat_tax_band: 'none',
  is_secondary: false, spouse_credit: false, children_count: 0, student_months: 0,
  childcare_expenses: [], sales_records_first_year: false,
  mortgage_interest: 0, pension_contrib: 0, life_insurance: 0, donations: 0, is_vat_payer: false,
  ...over,
})

test('the engine applies the 2027 credits like the backend (TaxOptimizerTest::testCredits2027)', () => {
  const r = regular(profile({
    children_count: 2, student_months: 3, childcare_expenses: [3600, 30000], sales_records_first_year: true,
  }), 1_200_000, c2027)

  assert.deepEqual(r.credits, { taxpayer: 30840, spouse: 0, student: 1005, childcare: 28500, salesRecords: 5000 })
  assert.equal(r.tax, 72000)
  assert.equal(r.creditsTotal, 65345)
  assert.equal(r.creditsUsed, 65345)
  assert.equal(r.kids, 37524)
  assert.equal(Math.round(r.incomeTax), -30869)
})

test('the new credits stop at zero tax, only dependent children count, and a year without them gives nothing', () => {
  const r = regular(profile({ children_count: 1, childcare_expenses: [24900, 20000] }), 300_000, c2027)
  assert.equal(r.credits.childcare, 24900)
  assert.equal(r.creditsUsed, 18000)
  assert.equal(Math.round(r.incomeTax), -15204)

  const sales = regular(profile({ sales_records_first_year: true }), 550_000, c2027)
  assert.equal(sales.credits.salesRecords, 2160)

  const c2026 = { ...c2027, credit_student: 0, childcare_cap: 0, credit_sales_records: 0 }
  const old = regular(profile({ children_count: 1, student_months: 12, childcare_expenses: [10000], sales_records_first_year: true }), 1_200_000, c2026)
  assert.deepEqual([old.credits.student, old.credits.childcare, old.credits.salesRecords], [0, 0, 0])
})

test('the optimizer asks for the 2027 credits and lists every credit with its paragraph', async () => {
  const page = await read('pages/tax/TaxOptimizer.vue')
  for (const id of ['tax-student-months', 'tax-childcare', 'tax-sales-records', 'tax-credits']) {
    assert.match(page, new RegExp(`data-testid="${id}"`), id)
  }
  assert.match(page, /v-if="constants\?\.credit_student"/, 'the student input only in a year with the credit')
  assert.match(page, /v-if="constants\?\.childcare_cap"/)
  assert.match(page, /v-if="constants\?\.credit_sales_records"/)
  assert.match(page, /creditRows\(cmp\.regular\)/, 'the closed-year breakdown lists the credits')
  assert.match(page, /creditRows\(forecastRegular\)/, 'the forecast lists the credits')

  const paragraphs = {
    credit_taxpayer: '§ 35ba', credit_spouse: '§ 35bb', credit_student: '§ 35bc',
    credit_childcare: '§ 35bd', credit_sales_records: '§ 35be', credit_children: '§ 35c',
  }
  for (const lang of ['cs', 'en']) {
    const tax = JSON.parse(await read(`i18n/${lang}.json`)).tax
    for (const [key, ref] of Object.entries(paragraphs)) {
      assert.ok(tax[key]?.includes(ref), `${lang}: tax.${key} cites ${ref}`)
    }
    for (const key of ['credits_title', 'credits_total', 'credits_projection', 'credits_no_projection', 'credits_hint',
      'student_months', 'childcare', 'childcare_child', 'childcare_hint', 'sales_records', 'bd_tax_gross']) {
      assert.ok(tax[key], `${lang}: tax.${key}`)
    }
  }
})

test('the profile API type and the constants editor carry the new fields', async () => {
  const api = await read('api/tax.ts')
  for (const field of ['student_months: number', 'childcare_expenses: number[]', 'sales_records_first_year: boolean',
    'credit_student: number', 'childcare_cap: number', 'credit_sales_records: number']) {
    assert.ok(api.includes(field), field)
  }
  const codebooks = await read('pages/admin/Codebooks.vue')
  assert.match(codebooks, /\['credit_student', 'childcare_cap', 'credit_sales_records'\] as const/)
})
