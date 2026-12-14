<script setup lang="ts">
/**
 * "Kolik odložit z platby": after every recorded incoming payment the recipient gets an e-mail with the part that goes
 * to the VAT envelope (the VAT of the document) and to the tax envelope (a share of the base without VAT, a higher one
 * once the income of the year passes the threshold). Settings of the current supplier, admin only.
 */
import { onMounted, ref } from 'vue'
import { scrollToHashSection } from '@/composables/useHashScroll'
import { useI18n } from 'vue-i18n'
import { envelopeNoticeApi, type EnvelopeNoticeState } from '@/api/envelopeNotice'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'

const { t } = useI18n()
const toast = useToast()

const available = ref(false)
const enabled = ref(false)
const recipient = ref('')
const rateLow = ref('15')
const rateHigh = ref('38')
const threshold = ref('2000000')
const loading = ref(true)
const saving = ref(false)
const testing = ref(false)
const error = ref('')

function apply(state: EnvelopeNoticeState) {
  available.value = state.available
  enabled.value = state.enabled
  recipient.value = state.recipient
  rateLow.value = String(state.tax_rate_low)
  rateHigh.value = String(state.tax_rate_high)
  threshold.value = String(state.income_threshold)
}

onMounted(async () => {
  try {
    apply(await envelopeNoticeApi.get())
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    loading.value = false
  }
  // Arriving via the e-mail's link /admin/settings#envelope-notice.
  await scrollToHashSection('envelope-notice')
})

async function save() {
  saving.value = true
  error.value = ''
  try {
    apply(await envelopeNoticeApi.save({
      enabled: enabled.value,
      recipient: recipient.value.trim(),
      tax_rate_low: Number(rateLow.value),
      tax_rate_high: Number(rateHigh.value),
      income_threshold: Number(threshold.value),
    }))
    toast.success(t('settings.envelope_notice.saved'))
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    saving.value = false
  }
}

async function sendTest() {
  testing.value = true
  error.value = ''
  try {
    const res = await envelopeNoticeApi.test()
    toast.success(t('settings.envelope_notice.test_sent', { to: res.to }))
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    testing.value = false
  }
}
</script>

<template>
  <section id="envelope-notice" class="bg-surface border border-neutral-200 rounded-lg p-5 shadow-sm scroll-mt-4" data-testid="envelope-notice-settings">
    <h2 class="text-sm font-semibold uppercase tracking-wide text-neutral-500">{{ t('settings.envelope_notice.title') }}</h2>
    <p class="text-xs text-neutral-500 mt-1">{{ t('settings.envelope_notice.hint') }}</p>

    <p v-if="loading" class="mt-4 text-sm text-neutral-400">{{ t('common.loading') }}</p>
    <form v-else class="mt-4 space-y-4" @submit.prevent="save">
      <label class="flex items-center gap-2 text-sm cursor-pointer select-none">
        <input v-model="enabled" type="checkbox" class="rounded border-neutral-300 text-primary-600" data-testid="envelope-notice-enabled" />
        <span class="font-medium">{{ t('settings.envelope_notice.enabled') }}</span>
      </label>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div class="sm:col-span-2">
          <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('settings.envelope_notice.recipient') }}</label>
          <input v-model="recipient" type="email" maxlength="190" class="w-full h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-testid="envelope-notice-recipient" />
          <p class="text-xs text-neutral-500 mt-1">{{ t('settings.envelope_notice.recipient_hint') }}</p>
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('settings.envelope_notice.rate_low') }}</label>
          <input v-model="rateLow" type="number" min="0" max="100" step="0.1" class="w-28 h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-testid="envelope-notice-rate-low" />
        </div>
        <div>
          <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('settings.envelope_notice.rate_high') }}</label>
          <input v-model="rateHigh" type="number" min="0" max="100" step="0.1" class="w-28 h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-testid="envelope-notice-rate-high" />
        </div>
        <div class="sm:col-span-2">
          <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('settings.envelope_notice.threshold') }}</label>
          <input v-model="threshold" type="number" min="0" step="1000" class="w-40 h-10 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-testid="envelope-notice-threshold" />
          <p class="text-xs text-neutral-500 mt-1">{{ t('settings.envelope_notice.rates_hint') }}</p>
        </div>
      </div>

      <p v-if="error" class="text-sm text-danger-500" data-testid="envelope-notice-error">{{ error }}</p>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :disabled="testing || !available || recipient.trim() === ''" class="cursor-pointer px-4 h-10 rounded-md border border-neutral-300 text-sm hover:bg-neutral-50 disabled:opacity-50" data-testid="envelope-notice-test" @click="sendTest">
          {{ t('settings.envelope_notice.test') }}
        </button>
        <button type="submit" :disabled="saving || !available" class="cursor-pointer px-4 h-10 bg-primary-600 hover:bg-primary-700 text-white text-sm font-medium rounded-md disabled:opacity-50" data-testid="envelope-notice-save">
          {{ t('settings.envelope_notice.save') }}
        </button>
      </div>
    </form>
  </section>
</template>
