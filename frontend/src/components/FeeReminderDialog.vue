<script setup>
import { computed, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { formatIst, rupee } from '../lib/datetime'
import { session } from '../lib/session'

// Lists everyone who owes fees and says who gets the reminder now; nothing is sent until Send is pressed.
const visible = defineModel('visible', { type: Boolean, default: false })
const rows = ref([])
const emailReady = ref(true)
const loading = ref(false)
const sending = ref(false)
const error = ref('')
const sent = ref(null)
const path = suffix => `/api/institutes/${session.activeInstitute.id}/fee-reminders${suffix}`
const ready = computed(() => rows.value.filter(row => row.state === 'READY').length)

function status(row) {
  if (row.state === 'DUE_LATER') return `No reminder: due date agreed at last payment is ${row.agreed_due_date}`
  if (row.state === 'NO_EMAIL') return 'No email on record: please call'
  if (row.state === 'SENT_TODAY') return `Reminder already sent today, ${formatIst(row.last_reminder_at)}`
  return 'Will get the reminder'
}
const severity = row => ({ READY: 'success', NO_EMAIL: 'warn' })[row.state] || 'secondary'

async function load() {
  loading.value = true
  error.value = ''
  rows.value = []
  try {
    const result = await apiGet(path(''))
    rows.value = result.data
    emailReady.value = result.email_ready
  } catch (cause) {
    error.value = cause.message
  } finally {
    loading.value = false
  }
}

async function send() {
  sending.value = true
  error.value = ''
  try {
    sent.value = (await apiMutate(path('/send'), {})).queued
    await load()
  } catch (cause) {
    error.value = cause.message
  } finally {
    sending.value = false
  }
}

watch(visible, open => {
  if (!open) return
  sent.value = null
  load()
}, { immediate: true })
</script>

<template>
  <Dialog v-model:visible="visible" modal header="Fee reminder" :closable="!sending" :style="{ width: 'min(1000px, 95vw)' }">
    <p class="mt-0">An email goes to every trainee who owes fees, except where the due date agreed at the last payment has not arrived yet.</p>
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
    <Message v-if="!emailReady" severity="warn" :closable="false">Email sending is not set up on this server, so no reminder can be sent.</Message>
    <Message v-if="sent !== null" class="mb-2" severity="success" :closable="false">{{ sent }} reminder{{ sent === 1 ? '' : 's' }} queued. The emails go out in the next few minutes.</Message>
    <DataTable :value="rows" :loading="loading" data-key="id" size="small" scrollable scroll-height="50vh">
      <template #empty>{{ loading ? 'Loading…' : error ? 'The list could not be loaded.' : 'No trainee owes fees.' }}</template>
      <Column header="Trainee">
        <template #body="{ data }"><div>{{ data.full_name }}</div><small class="text-color-secondary">{{ data.batch_code }}</small></template>
      </Column>
      <Column header="Reminder"><template #body="{ data }"><Tag :value="status(data)" :severity="severity(data)" /></template></Column>
      <Column header="Contact">
        <template #body="{ data }"><div>{{ data.email || '—' }}</div><small class="text-color-secondary">{{ data.mobile_number }}</small></template>
      </Column>
      <Column header="Fee due"><template #body="{ data }">{{ rupee(data.balance) }}</template></Column>
      <Column header="Due date"><template #body="{ data }">{{ data.next_due_date || 'Not set' }}</template></Column>
      <Column header="Last payment"><template #body="{ data }">{{ data.last_payment_on || 'None' }}</template></Column>
    </DataTable>
    <template #footer>
      <Button label="Close" severity="secondary" outlined :disabled="sending" @click="visible = false" />
      <Button :label="`Send ${ready} reminder${ready === 1 ? '' : 's'}`" icon="pi pi-envelope" :loading="sending" :disabled="loading || !emailReady || ready === 0" @click="send" />
    </template>
  </Dialog>
</template>
