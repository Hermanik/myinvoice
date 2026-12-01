<script setup lang="ts">
/**
 * "Upozornění e-mailem": the signed-in user's own reminder settings of the timeline — on / off, how many days ahead,
 * the Monday overview — and a test e-mail of today's digest. Nobody can change another user's settings.
 */
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { timelineApi, type TimelineReminders } from '@/api/timeline'
import { apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import { useToast } from '@/composables/useToast'

const emit = defineEmits<{ (e: 'close'): void }>()

const { t } = useI18n()
const toast = useToast()

const email = ref('')
const available = ref(false)
const enabled = ref(false)
const leadDays = ref('7')
const weekly = ref(true)
const loading = ref(true)
const saving = ref(false)
const testing = ref(false)
const error = ref('')

function apply(state: TimelineReminders) {
  email.value = state.email
  available.value = state.available
  enabled.value = state.enabled
  leadDays.value = String(state.lead_days)
  weekly.value = state.weekly_overview
}

onMounted(async () => {
  try {
    apply(await timelineApi.getReminders())
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    loading.value = false
  }
})

async function save() {
  const days = Number(leadDays.value)
  if (!Number.isInteger(days) || days < 1 || days > 30) {
    error.value = t('timeline.reminders_invalid')
    return
  }
  saving.value = true
  error.value = ''
  try {
    apply(await timelineApi.saveReminders({ enabled: enabled.value, lead_days: days, weekly_overview: weekly.value }))
    toast.success(t('timeline.reminders_saved'))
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
    const res = await timelineApi.testReminders()
    toast.success(t('timeline.reminders_test_sent', { to: res.to }))
  } catch (e) {
    error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    testing.value = false
  }
}
</script>

<template>
  <Modal :title="t('timeline.reminders')" width-class="max-w-lg" @close="emit('close')">
    <p v-if="loading" class="text-sm text-neutral-400">{{ t('timeline.loading') }}</p>
    <div v-else class="space-y-6" data-testid="timeline-reminders-modal">
      <form class="space-y-3" @submit.prevent="save">
        <p class="text-sm text-neutral-600">{{ t('timeline.reminders_intro', { email }) }}</p>
        <label class="flex items-center gap-2 text-sm cursor-pointer select-none">
          <input v-model="enabled" type="checkbox" class="w-4 h-4 accent-primary-600" data-testid="timeline-reminders-enabled" />
          {{ t('timeline.reminders_enabled') }}
        </label>
        <div>
          <label class="block text-xs font-medium text-neutral-700 mb-1">{{ t('timeline.reminders_lead') }}</label>
          <input v-model="leadDays" type="number" min="1" max="30" class="w-24 h-9 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-testid="timeline-reminders-lead" />
          <p class="text-xs text-neutral-500 mt-1">{{ t('timeline.reminders_lead_hint') }}</p>
        </div>
        <label class="flex items-center gap-2 text-sm cursor-pointer select-none">
          <input v-model="weekly" type="checkbox" class="w-4 h-4 accent-primary-600" data-testid="timeline-reminders-weekly" />
          {{ t('timeline.reminders_weekly') }}
        </label>
        <p v-if="error" class="text-sm text-danger-500" data-testid="timeline-reminders-error">{{ error }}</p>
        <button type="submit" :disabled="saving || !available" class="cursor-pointer h-9 px-4 rounded-md bg-primary-600 text-white text-sm hover:bg-primary-700 disabled:opacity-50" data-testid="timeline-reminders-save">{{ t('common.save') }}</button>
      </form>

      <section class="space-y-2 border-t border-neutral-200 pt-4">
        <p class="text-xs text-neutral-500">{{ t('timeline.reminders_test_hint', { email }) }}</p>
        <button type="button" :disabled="testing || !available" class="cursor-pointer h-9 px-3 rounded-md border border-neutral-300 text-sm hover:bg-neutral-50 disabled:opacity-50" data-testid="timeline-reminders-test" @click="sendTest">
          {{ t('timeline.reminders_test') }}
        </button>
      </section>
    </div>
    <template #footer>
      <button type="button" class="cursor-pointer h-9 px-3 rounded-md border border-neutral-300 text-sm hover:bg-neutral-50" @click="emit('close')">{{ t('common.close') }}</button>
    </template>
  </Modal>
</template>
