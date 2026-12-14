import { api } from './client'

/** "How much to set aside" e-mail after an incoming payment — settings of the current supplier. */
export interface EnvelopeNoticeSettings {
  enabled: boolean
  recipient: string
  /** % of the payment base (without VAT) while the income of the year stays at or below `income_threshold`. */
  tax_rate_low: number
  /** % of the payment base above `income_threshold`. */
  tax_rate_high: number
  income_threshold: number
}

export interface EnvelopeNoticeState extends EnvelopeNoticeSettings {
  /** False before the database migration ran. */
  available: boolean
}

export const envelopeNoticeApi = {
  get: () =>
    api.get<EnvelopeNoticeState>('/settings/envelope-notice').then(r => r.data),

  save: (body: EnvelopeNoticeSettings) =>
    api.put<EnvelopeNoticeState>('/settings/envelope-notice', body).then(r => r.data),

  test: () =>
    api.post<{ to: string; subject: string }>('/settings/envelope-notice/test').then(r => r.data),
}
