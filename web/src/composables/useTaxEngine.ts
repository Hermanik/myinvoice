/**
 * TS port of the calculation core (mirror of api/src/Service/Tax/TaxOptimizer.php).
 * Used for instant recalculation when the profile changes on the page — the year constants
 * (`c`) come from the backend (TaxConstants), so there is a single source of numbers.
 * The authoritative calculation stays on the backend (PHP), this is for a responsive UI.
 */
import type { PausalSegment, TaxConstantsData, TaxProfile } from '@/api/tax'

export interface EngineProfile extends TaxProfile {
  is_vat_payer: boolean
}

const ORDER = ['band1', 'band2', 'band3'] as const

export interface BandResult {
  ok: boolean
  reason?: string
  declared?: string
  eff?: string
  ceiling?: number
  surcharge?: number
}

function effBand(declared: string, rate: number, income: number, c: TaxConstantsData): BandResult {
  if (declared === 'none' || !(declared in c.pausal_annual)) return { ok: false, reason: 'not_in_pausal' }
  if (income > c.vat_limit_low) return { ok: false, reason: 'over_2m' }
  const cl = c.band_ceilings[rate] || c.band_ceilings[40]
  let i = ORDER.indexOf(declared as typeof ORDER[number])
  while (i < 2 && income > cl[ORDER[i]]) i++
  const eff = ORDER[i]
  if (income > cl[eff]) return { ok: false, reason: 'over_2m' }
  return {
    ok: true, declared, eff, ceiling: cl[eff],
    surcharge: eff !== declared ? c.pausal_annual[eff] - c.pausal_annual[declared] : 0,
  }
}

export interface PausalResult {
  ok: boolean
  reason?: string
  total: number | null
  eff?: string
  declared?: string
  surcharge?: number
  note?: boolean
}

export function pausal(p: EngineProfile, income: number, c: TaxConstantsData): PausalResult {
  if (p.is_vat_payer) return { ok: false, reason: 'vat_payer', total: null }
  const b = effBand(p.flat_tax_band, p.activity_rate, income, c)
  if (!b.ok) return { ok: false, reason: b.reason, total: null }
  return { ok: true, eff: b.eff, declared: b.declared, surcharge: b.surcharge, total: c.pausal_annual[b.eff!], note: b.eff !== b.declared }
}

export interface PausalPeriod { from: string; to: string; months: number; amount: number }

/**
 * Breakdown of the year into periods with the same monthly advance (mirror of PausalSchedule::breakdown).
 * Segments from the backend are anchored to the displayed year and start on 1 January.
 */
export function pausalPeriods(c: TaxConstantsData, band: string): PausalPeriod[] {
  const segs: PausalSegment[] = (c.pausal_monthly || []).filter(s => s && typeof s.from === 'string')
  if (!segs.length || !(band in (segs[0] as any))) return []
  const year = Number(segs[0].from.slice(0, 4))
  return segs.map((s, i) => {
    const startMonth = Number(s.from.slice(5, 7))
    const endMonth = i + 1 < segs.length ? Number(segs[i + 1].from.slice(5, 7)) - 1 : 12
    return {
      from: s.from,
      to: `${year}-${String(endMonth).padStart(2, '0')}-${new Date(year, endMonth, 0).getDate()}`,
      months: endMonth - startMonth + 1,
      amount: (s as any)[band] as number,
    }
  })
}

export interface PausalRateChange {
  from: string
  previousMonthly: number
  monthly: number
  monthsAtPrevious: number
  /** Overpayment for months paid at the higher advance (only when the rate is lowered). */
  overpaid: number
  /** Nearest advance reduced by the overpayment (§ 38lk ZDP). */
  reducedAdvance: number
}

/** Last change of the monthly advance in the year — basis for the UI notice. */
export function pausalRateChange(c: TaxConstantsData, band: string): PausalRateChange | null {
  const p = pausalPeriods(c, band)
  if (p.length < 2) return null
  const last = p[p.length - 1]
  const prev = p[p.length - 2]
  const diff = prev.amount - last.amount
  if (diff <= 0) return null // a rate increase creates no overpayment
  const monthsAtPrevious = p.slice(0, -1).reduce((s, x) => s + x.months, 0)
  const overpaid = Math.round(diff * monthsAtPrevious)
  return {
    from: last.from,
    previousMonthly: prev.amount,
    monthly: last.amount,
    monthsAtPrevious,
    overpaid,
    reducedAdvance: Math.max(0, Math.round(last.amount - overpaid)),
  }
}

function kidSum(n: number, arr: number[]): number {
  let s = 0
  for (let i = 1; i <= n; i++) s += arr[Math.min(i, arr.length) - 1]
  return s
}

/** Credits that reduce the tax only down to zero, in the order of § 35ba–35be ZDP (mirror of nonRefundableCredits). */
export interface Credits {
  taxpayer: number; spouse: number; student: number; childcare: number; salesRecords: number
}

export function nonRefundableCredits(p: EngineProfile, profit: number, c: TaxConstantsData): Credits {
  const months = Math.max(0, Math.min(12, Math.trunc(p.student_months || 0)))
  const cap = c.childcare_cap || 0
  const childcare = (p.childcare_expenses || [])
    .slice(0, Math.max(0, p.children_count))
    .reduce((s, v) => s + Math.min(Math.max(0, Number(v) || 0), cap), 0)
  // § 35be(1): 5 000 CZK, or less when 15 % of the § 7 base exceeds the basic credit by less, else nothing.
  const salesRecords = p.sales_records_first_year
    ? Math.min(c.credit_sales_records || 0, Math.max(0, 0.15 * profit - c.credit_taxpayer))
    : 0
  return {
    taxpayer: c.credit_taxpayer,
    spouse: p.spouse_credit ? c.credit_spouse : 0,
    student: Math.round((c.credit_student || 0) * months / 12),
    childcare: Math.round(childcare),
    salesRecords: Math.round(salesRecords),
  }
}

export interface RegularResult {
  exp: number; ded: number; base: number; tax: number; kids: number
  /** Nominal credits, their sum and how much of it the tax used up (they never go below zero). */
  credits: Credits; creditsTotal: number; creditsUsed: number
  incomeTax: number; isBonus: boolean; soc: number; hea: number; total: number
  net: number; eff: number; useActual: boolean
}

export function regular(p: EngineProfile, income: number, c: TaxConstantsData): RegularResult {
  // Actual expenses (tax records) OR the expense flat rate (výdajový paušál) % with a cap.
  const exp = p.use_actual_expenses
    ? Math.max(0, p.actual_expenses || 0)
    : Math.min(income * p.activity_rate / 100, c.expense_caps[p.activity_rate])
  const ded = Math.min(p.mortgage_interest, c.mortgage_cap) + Math.min(p.pension_contrib, c.pension_cap)
    + (p.life_insurance || 0) + (p.donations || 0)
  const base = Math.max(0, income - exp - ded)
  const tax = base <= c.tax_high_threshold
    ? base * c.tax_rate_low
    : c.tax_high_threshold * c.tax_rate_low + (base - c.tax_high_threshold) * c.tax_rate_high
  const profit = income - exp
  const credits = nonRefundableCredits(p, profit, c)
  const creditsTotal = Object.values(credits).reduce((s, v) => s + v, 0)
  const creditsUsed = Math.min(tax, creditsTotal)
  const kids = kidSum(p.children_count, c.child_credits)
  const incomeTax = tax - creditsUsed - kids
  // Social 55 % of profit, health 50 % of profit (differs since 2024), with annual minimums.
  const soc = Math.max(profit * c.social_assessment_pct, p.is_secondary ? c.social_min_base_secondary : c.social_min_base_main) * c.social_rate
  const hea = Math.max(profit * c.health_assessment_pct, c.health_min_base) * c.health_rate
  const total = incomeTax + soc + hea
  // Net income = what is actually left (flat-rate expenses are not a real expense); eff = levies/income.
  return { exp, ded, base, tax, kids, credits, creditsTotal, creditsUsed, incomeTax, isBonus: incomeTax < 0, soc, hea, total, net: income - total, eff: income > 0 ? total / income : 0, useActual: !!p.use_actual_expenses }
}

export interface CompareResult {
  pausal: PausalResult
  regular: RegularResult
  winner: 'pausal' | 'regular'
  delta: number | null
}

export function compare(p: EngineProfile, income: number, c: TaxConstantsData): CompareResult {
  const pa = pausal(p, income, c)
  const rg = regular(p, income, c)
  const winner: 'pausal' | 'regular' = !pa.ok ? 'regular' : (pa.total! <= rg.total ? 'pausal' : 'regular')
  const delta = pa.ok ? Math.round(rg.total - pa.total!) : null
  return { pausal: pa, regular: rg, winner, delta }
}

export interface Crossing { key: string; val: number; will: boolean; month: number | null }
export interface SecondarySocial { threshold: number; profit: number; will: boolean; month: number | null }
export interface PredictResult {
  run: number; proj: number; profit: number; cross: Crossing[]
  secondary: SecondarySocial | null; deferMonth: number | null; ytd: number; months: number
}

export function predict(p: EngineProfile, ytd: number, months: number, c: TaxConstantsData): PredictResult {
  const run = months > 0 ? ytd / months : 0
  const proj = run * 12
  const T: { key: string; val: number }[] = []
  const cl = c.band_ceilings[p.activity_rate]
  if (p.flat_tax_band !== 'none' && cl && cl[p.flat_tax_band] != null) {
    T.push({ key: 'band', val: cl[p.flat_tax_band] })
  }
  T.push({ key: 'vatLow', val: c.vat_limit_low })
  T.push({ key: 'vatHigh', val: c.vat_limit_high })

  const cross: Crossing[] = T.map(t => {
    const m = run > 0 ? (t.val - ytd) / run + months : 99
    const will = proj >= t.val
    return { key: t.key, val: t.val, will, month: will ? Math.ceil(m) : null }
  })

  const v = cross.find(x => x.key === 'vatLow')
  const deferMonth = v && v.will && v.month! >= 11 && v.month! <= 12 ? v.month : null

  // Projection of PROFIT (income − expenses) for the secondary activity limit — expenses per profile,
  // same as regular(). The decisive amount is measured against profit, not income.
  const projExpenses = p.use_actual_expenses
    ? Math.max(0, p.actual_expenses || 0)
    : Math.min(proj * p.activity_rate / 100, c.expense_caps[p.activity_rate])
  const profit = Math.max(0, proj - projExpenses)

  // Secondary SVČ: decisive amount for mandatory pension insurance participation.
  let secondary: SecondarySocial | null = null
  const threshold = c.social_secondary_participation_threshold
  if (p.is_secondary && threshold) {
    const will = profit >= threshold
    const profitRun = profit / 12
    secondary = { threshold, profit, will, month: will && profitRun > 0 ? Math.ceil(threshold / profitRun) : null }
  }

  return { run, proj, profit, cross, secondary, deferMonth, ytd, months }
}
