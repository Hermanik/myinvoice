import { api } from './client'

export type FlatTaxBand = 'none' | 'band1' | 'band2' | 'band3'

export interface TaxProfile {
  activity_rate: number
  use_actual_expenses: boolean
  actual_expenses: number
  flat_tax_band: FlatTaxBand
  is_secondary: boolean
  spouse_credit: boolean
  children_count: number
  /** Months at whose start the taxpayer was a student (§ 35bc ZDP, from 2027). */
  student_months: number
  /** Preschool placement expenses per dependent child, in the order of `children_count` (§ 35bd ZDP, from 2027). */
  childcare_expenses: number[]
  /** First tax period with a recorded sale (§ 35be ZDP, from 2027). */
  sales_records_first_year: boolean
  mortgage_interest: number
  pension_contrib: number
  life_insurance: number
  donations: number
  saved?: boolean
}

/**
 * Monthly flat tax advance (paušální daň) valid from `from` until the next segment. The rate may
 * change mid-year (2026: band 1 9 984 → 9 162 CZK from 1. 7.), the annual amount
 * in `pausal_annual` is derived from this schedule (backend `PausalSchedule`).
 */
export interface PausalSegment {
  from: string
  band1: number
  band2: number
  band3: number
}

/** Annual constants (shape of TaxConstants::forYear from the backend). Loosely typed — the engine reads them dynamically. */
export interface TaxConstantsData {
  year: number
  pausal_monthly: PausalSegment[]
  /** Derived (sum of the year's 12 monthly advances) — read-only, not stored. */
  pausal_annual: Record<string, number>
  band_ceilings: Record<string, Record<string, number>>
  credit_taxpayer: number
  credit_spouse: number
  child_credits: number[]
  /** Credits of Act 180/2026 Sb., 0 before 2027: student per year, preschool cap per child, sales records. */
  credit_student: number
  childcare_cap: number
  credit_sales_records: number
  tax_rate_low: number
  tax_rate_high: number
  tax_high_threshold: number
  social_rate: number
  health_rate: number
  social_assessment_pct: number
  health_assessment_pct: number
  social_min_base_main: number
  social_min_base_secondary: number
  /** Decisive amount (profit) for mandatory pension insurance participation in secondary SVČ */
  social_secondary_participation_threshold: number
  health_min_base: number
  expense_caps: Record<string, number>
  mortgage_cap: number
  pension_cap: number
  vat_limit_low: number
  vat_limit_high: number
  /** VAT — applies to all payers (not only OSVČ) */
  vat_rate_standard: number
  vat_rate_reduced: number
  kh_item_threshold: number
}

/** Probable net income for the last calendar month (estimate, see TaxOptimizer::estimateMonthly). */
export interface LastMonthEstimate {
  ym: string
  revenue: number
  expenses: number
  profit: number
  income_tax: number
  social: number
  health: number
  net_income: number
}

export interface TaxAnalysis {
  year: number
  mode: 'retrospective' | 'forecast'
  profile: TaxProfile
  is_vat_payer: boolean
  supplier_band: FlatTaxBand
  constants: TaxConstantsData
  available_years: number[]
  income?: number
  ytd_income?: number
  months_elapsed?: number
  /** YoY: income + constants of the previous year (only in the retrospective, if there was income last year). */
  prev?: { year: number; income: number; constants: TaxConstantsData } | null
  last_month: LastMonthEstimate
}

export const taxApi = {
  analysis: (year: number) =>
    api.get<TaxAnalysis>('/tax/analysis', { params: { year } }).then(r => r.data),
  saveProfile: (payload: Partial<TaxProfile> & { year: number }) =>
    api.put<{ profile: TaxProfile }>('/tax/profile', payload).then(r => r.data.profile),
}
