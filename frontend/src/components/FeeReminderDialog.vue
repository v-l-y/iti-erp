<script setup>
import { computed, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { formatIst, rupee } from '../lib/datetime'
import { session } from '../lib/session'
import { sessionLabel } from '../lib/labels'
import { smsLink, whatsappLink } from '../lib/feeReminder'

// Lists everyone who owes fees and says who gets the reminder now; nothing is sent until Send is pressed.
const visible = defineModel('visible', { type: Boolean, default: false })
const rows = ref([])
const emailReady = ref(true)
const loading = ref(false)
const sending = ref(null) // 'group', or the fee account id being emailed
const error = ref('')
const sent = ref(null)
const path = suffix => `/api/institutes/${session.activeInstitute.id}/fee-reminders${suffix}`
const sessionId = ref(null)
const tradeId = ref(null)
const choices = (id, label) => [...new Map(rows.value.map(row => [row[id], { value: row[id], label: String(row[label]) }])).values()]
  .sort((a, b) => a.label.localeCompare(b.label))
const sessions = computed(() => choices('academic_session_id', 'session_year').map(item => ({ ...item, label: sessionLabel(item.label) })))
const trades = computed(() => choices('cts_trade_id', 'trade_name'))
const shown = computed(() => rows.value.filter(row => (!sessionId.value || row.academic_session_id === sessionId.value) && (!tradeId.value || row.cts_trade_id === tradeId.value)))
// A group email always goes to one session and one trade, never to everyone at once.
const chosen = computed(() => Boolean(sessionId.value && tradeId.value))
const ready = computed(() => shown.value.filter(row => row.state === 'READY').length)

function status(row) {
  if (row.state === 'DUE_LATER') return `No reminder: due date agreed at last payment is ${row.agreed_due_date}`
  if (row.state === 'NO_EMAIL') return 'No email on record: use WhatsApp, SMS or call'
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

async function send(accountId = null) {
  sending.value = accountId ?? 'group'
  error.value = ''
  try {
    sent.value = (await apiMutate(path('/send'), accountId === null ? { academic_session_id: sessionId.value, cts_trade_id: tradeId.value } : { account_id: accountId })).queued
    await load()
  } catch (cause) {
    error.value = cause.message
  } finally {
    sending.value = null
  }
}

watch(visible, open => {
  if (!open) return
  sent.value = null
  sessionId.value = null
  tradeId.value = null
  load()
}, { immediate: true })
</script>

<template>
  <Dialog v-model:visible="visible" modal header="Fee reminder" :closable="sending === null" :style="{ width: 'min(1000px, 95vw)' }">
    <p class="mt-0">Choose a session and a trade to email everyone in them who owes fees, except where the due date agreed at the last payment has not arrived yet. To remind one trainee, use the buttons in their row: WhatsApp and SMS open with the message ready, and you press send there.</p>
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
    <Message v-if="!emailReady" severity="warn" :closable="false">The college email is not set up, so no email reminder can be sent. The Principal adds it on the Institute profile page.</Message>
    <Message v-if="sent !== null" class="mb-2" severity="success" :closable="false">{{ sent }} reminder{{ sent === 1 ? '' : 's' }} queued. The emails go out in the next few minutes.</Message>
    <div class="flex flex-wrap gap-3 mb-3">
      <div class="flex flex-column gap-1">
        <label for="reminder-session">Session</label>
        <Select v-model="sessionId" input-id="reminder-session" :options="sessions" option-label="label" option-value="value" placeholder="Choose session" show-clear :disabled="sending !== null" class="w-14rem" @change="sent = null" />
      </div>
      <div class="flex flex-column gap-1">
        <label for="reminder-trade">Trade</label>
        <Select v-model="tradeId" input-id="reminder-trade" :options="trades" option-label="label" option-value="value" placeholder="Choose trade" show-clear :disabled="sending !== null" class="w-14rem" @change="sent = null" />
      </div>
    </div>
    <DataTable :value="shown" :loading="loading" data-key="id" size="small" scrollable scroll-height="50vh">
      <template #empty>{{ loading ? 'Loading…' : error ? 'The list could not be loaded.' : rows.length ? 'No trainee of this session and trade owes fees.' : 'No trainee owes fees.' }}</template>
      <Column header="Trainee">
        <template #body="{ data }"><div>{{ data.full_name }}</div><small class="text-color-secondary">{{ data.batch_code }}</small></template>
      </Column>
      <Column header="Reminder"><template #body="{ data }"><Tag :value="status(data)" :severity="severity(data)" /></template></Column>
      <Column header="Send to one">
        <template #body="{ data }">
          <div v-if="data.state !== 'DUE_LATER'" class="flex gap-1">
            <Button v-if="data.state === 'READY'" icon="pi pi-envelope" size="small" severity="secondary" outlined :aria-label="`Email ${data.full_name}`" title="Email" :loading="sending === data.id" :disabled="!emailReady || sending !== null" @click="send(data.id)" />
            <Button as="a" :href="whatsappLink(data, session.activeInstitute.official_name)" target="_blank" rel="noopener noreferrer" icon="pi pi-whatsapp" size="small" severity="secondary" outlined :aria-label="`WhatsApp ${data.full_name}`" title="WhatsApp" />
            <Button as="a" :href="smsLink(data, session.activeInstitute.official_name)" icon="pi pi-comment" size="small" severity="secondary" outlined :aria-label="`SMS ${data.full_name}`" title="SMS (from a phone)" />
          </div>
        </template>
      </Column>
      <Column header="Contact">
        <template #body="{ data }"><div>{{ data.email || '—' }}</div><small class="text-color-secondary">{{ data.mobile_number }}</small></template>
      </Column>
      <Column header="Fee due"><template #body="{ data }">{{ rupee(data.balance) }}</template></Column>
      <Column header="Due date"><template #body="{ data }">{{ data.next_due_date || 'Not set' }}</template></Column>
      <Column header="Last payment"><template #body="{ data }">{{ data.last_payment_on || 'None' }}</template></Column>
    </DataTable>
    <template #footer>
      <Button label="Close" severity="secondary" outlined :disabled="sending !== null" @click="visible = false" />
      <Button :label="chosen ? `Email ${ready} trainee${ready === 1 ? '' : 's'}` : 'Choose session and trade to email'" icon="pi pi-envelope" :loading="sending === 'group'" :disabled="sending !== null || loading || !emailReady || !chosen || ready === 0" @click="send()" />
    </template>
  </Dialog>
</template>
