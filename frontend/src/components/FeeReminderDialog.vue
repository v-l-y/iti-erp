<script setup>
import { computed, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { rupee } from '../lib/datetime'
import { session } from '../lib/session'
import { sessionLabel } from '../lib/labels'
import { mailLink, smsLink, whatsappLink } from '../lib/feeReminder'

// Lists everyone who owes fees and says who gets the reminder now; nothing is sent until Send is pressed.
const visible = defineModel('visible', { type: Boolean, default: false })
const rows = ref([])
const message = ref('') // the college's wording for the buttons of one trainee
const channels = ref({}) // which bulk ways the college has set up
const bulkWays = [
  { channel: 'EMAIL', label: 'Email', icon: 'pi pi-envelope' },
  { channel: 'SMS', label: 'SMS', icon: 'pi pi-comment' },
  { channel: 'WHATSAPP', label: 'WhatsApp', icon: 'pi pi-whatsapp' },
]
const loading = ref(false)
const sending = ref(null) // a bulk channel, or the fee account id being emailed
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
// A bulk reminder always goes to one session and one trade, never to everyone at once.
const chosen = computed(() => Boolean(sessionId.value && tradeId.value))
const count = channel => shown.value.filter(row => row.states[channel] === 'READY').length
const missing = computed(() => bulkWays.filter(way => !channels.value[way.channel]).map(way => way.label))

function status(row) {
  if (row.states.EMAIL === 'DUE_LATER') return `No reminder: due date agreed at last payment is ${row.agreed_due_date}`
  const sentToday = bulkWays.filter(way => row.states[way.channel] === 'SENT_TODAY').map(way => way.label)
  if (sentToday.length) return `Sent today: ${sentToday.join(', ')}`
  return row.states.EMAIL === 'NO_EMAIL' ? 'Gets SMS and WhatsApp only: no email on record' : 'Will get the reminder'
}
function severity(row) {
  if (Object.values(row.states).some(state => state === 'DUE_LATER' || state === 'SENT_TODAY')) return 'secondary'
  return row.states.EMAIL === 'NO_EMAIL' ? 'warn' : 'success'
}

async function load() {
  loading.value = true
  error.value = ''
  rows.value = []
  try {
    const result = await apiGet(path(''))
    rows.value = result.data
    channels.value = result.channels
    message.value = result.message
  } catch (cause) {
    error.value = cause.message
  } finally {
    loading.value = false
  }
}

async function send(channel, accountId = null) {
  sending.value = accountId ?? channel
  error.value = ''
  sent.value = null
  try {
    const target = accountId === null ? { academic_session_id: sessionId.value, cts_trade_id: tradeId.value } : { account_id: accountId }
    const { queued } = await apiMutate(path('/send'), { channel, ...target })
    sent.value = `${queued} ${bulkWays.find(way => way.channel === channel).label} reminder${queued === 1 ? '' : 's'} queued. They go out in the next few minutes.`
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
    <p class="mt-0">Choose a session and a trade, then send to everyone in them who owes fees, except where the due date agreed at the last payment has not arrived yet. To remind one trainee, use the buttons in their row: the message opens ready in your own app, and you press send there.</p>
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
    <Message v-if="!loading && !error && missing.length" class="mb-2" severity="warn" :closable="false">Bulk {{ missing.join(', ') }} {{ missing.length === 1 ? 'is' : 'are' }} off: not set up yet. The Principal adds {{ missing.length === 1 ? 'it' : 'them' }} on the Institute page, under Fee reminder settings.</Message>
    <Message v-if="sent !== null" class="mb-2" severity="success" :closable="false">{{ sent }}</Message>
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
          <div v-if="data.states.EMAIL !== 'DUE_LATER'" class="flex gap-1">
            <Button v-if="channels.EMAIL && data.states.EMAIL === 'READY'" icon="pi pi-envelope" size="small" severity="secondary" outlined :aria-label="`Email ${data.full_name}`" title="Email from the college address" :loading="sending === data.id" :disabled="sending !== null" @click="send('EMAIL', data.id)" />
            <Button v-else-if="!channels.EMAIL && data.email" as="a" :href="mailLink(data, message, session.activeInstitute.official_name)" target="_blank" rel="noopener noreferrer" icon="pi pi-envelope" size="small" severity="secondary" outlined :aria-label="`Email ${data.full_name}`" title="Email (opens your email app)" />
            <Button as="a" :href="whatsappLink(data, message, session.activeInstitute.official_name)" target="_blank" rel="noopener noreferrer" icon="pi pi-whatsapp" size="small" severity="secondary" outlined :aria-label="`WhatsApp ${data.full_name}`" title="WhatsApp" />
            <Button as="a" :href="smsLink(data, message, session.activeInstitute.official_name)" icon="pi pi-comment" size="small" severity="secondary" outlined :aria-label="`SMS ${data.full_name}`" title="SMS (from a phone)" />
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
      <div class="flex flex-wrap justify-content-end gap-2 w-full">
        <span v-if="!chosen" class="text-color-secondary mr-auto align-self-center">Choose session and trade for bulk.</span>
        <Button label="Close" severity="secondary" outlined :disabled="sending !== null" @click="visible = false" />
        <Button v-for="way in bulkWays" :key="way.channel" :label="chosen && channels[way.channel] ? `${way.label} ${count(way.channel)}` : way.label" :aria-label="`Bulk ${way.label}`" :icon="way.icon" :loading="sending === way.channel" :disabled="sending !== null || loading || !chosen || !channels[way.channel] || count(way.channel) === 0" @click="send(way.channel)" />
      </div>
    </template>
  </Dialog>
</template>
