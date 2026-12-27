<script setup>
import { computed, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { formatIst, rupee } from '../lib/datetime'
import { can, session } from '../lib/session'
import { codeLabel, sessionLabel } from '../lib/labels'
import { fillMessage, mailLink, smsLink, whatsappLink } from '../lib/feeReminder'
import ConfirmSend from './ConfirmSend.vue'
import MessageHistory from './MessageHistory.vue'
import { vReveal } from '../lib/reveal'

// Lists everyone who owes fees and what was sent to them today; nothing leaves the college account without a confirmation.
const visible = defineModel('visible', { type: Boolean, default: false })
const rows = ref([])
const historyOpen = ref(false)
const message = ref('') // the college's wording for the buttons of one trainee
const channels = ref({}) // which bulk ways the college has set up
const bulkWays = [
  { channel: 'EMAIL', label: 'Email', icon: 'pi pi-envelope' },
  { channel: 'WHATSAPP', label: 'WhatsApp', icon: 'pi pi-whatsapp' },
  { channel: 'SMS', label: 'SMS', icon: 'pi pi-comment' },
]
const loading = ref(false)
const sending = ref(null) // a bulk channel, or the fee account id being emailed
const loadError = ref('')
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
// A reminder refused today can be sent again; one that is waiting, sent or unclear cannot.
const canSend = (row, channel) => ['READY', 'FAILED'].includes(row.states[channel])
const receivers = channel => shown.value.filter(row => canSend(row, channel))
const missing = computed(() => bulkWays.filter(way => !channels.value[way.channel]))
const mayBulk = computed(() => can('messages.bulk'))
const bulkHint = computed(() => {
  if (!mayBulk.value) return 'You can send to one trainee. The Principal gives the permission for bulk.'
  if (missing.value.length === bulkWays.length) return 'Bulk is not set up yet.'
  return chosen.value ? '' : 'Choose session and trade for bulk.'
})
const why = { SENT_TODAY: 'already sent today', WAITING: 'waiting to be sent', UNCLEAR: 'not sure if it arrived', NO_EMAIL: 'without an email', DUE_LATER: 'with a later due date' }
/** Why a bulk way has nobody left, such as "SMS: 3 already sent today". */
const nobody = computed(() => bulkHint.value || !shown.value.length ? [] : bulkWays
  .filter(way => channels.value[way.channel] && !receivers(way.channel).length)
  .map(way => `${way.label}: ${Object.entries(why).map(([state, text]) => [shown.value.filter(row => row.states[way.channel] === state).length, text])
    .filter(([count]) => count).map(([count, text]) => `${count} ${text}`).join(', ')}.`))
const confirming = ref(false)
const ask = ref({}) // the send waiting for a yes
const menu = ref(null)
const menuOpen = ref(false)
// Later than the key press that hid the menu: the same Esc must not close this window too.
const menuHidden = () => setTimeout(() => { menuOpen.value = false })
const menuItems = ref([])

const today = {
  WAITING: ['Waiting to be sent', 'info'],
  SENT_TODAY: ['Sent today', 'success'],
  UNCLEAR: ['Not sure if it arrived', 'warn'],
  FAILED: ['Failed today', 'danger'],
}
/** What happened to this trainee's reminder today, one tag for each state. */
function tags(row) {
  if (row.states.EMAIL === 'DUE_LATER') return [{ value: `No reminder until the agreed due date, ${formatIst(row.agreed_due_date)}`, severity: 'secondary' }]
  const found = Object.entries(today).flatMap(([state, [label, severity]]) => {
    const ways = bulkWays.filter(way => row.states[way.channel] === state).map(way => way.label)
    return ways.length ? [{ value: `${label}: ${ways.join(', ')}`, severity }] : []
  })
  return found.length ? found : [{ value: 'Not sent today', severity: 'secondary' }]
}

function openMenu(event, row) {
  const name = session.activeInstitute.official_name
  const college = bulkWays.filter(way => channels.value[way.channel] && canSend(row, way.channel))
  menuItems.value = [
    ...(college.length ? [{ label: 'From the college', items: college.map(way => ({ label: `College ${way.label}`, icon: way.icon, command: () => askOne(way, row) })) }] : []),
    { label: 'From your own app', items: [
      ...(row.email ? [{ label: 'My email app', icon: 'pi pi-envelope', url: mailLink(row, message.value, name), target: '_blank' }] : []),
      { label: 'My WhatsApp', icon: 'pi pi-whatsapp', url: whatsappLink(row, message.value, name), target: '_blank' },
      { label: 'My phone SMS (on a phone)', icon: 'pi pi-comment', url: smsLink(row, message.value, name) },
    ] },
  ]
  menuOpen.value = true
  menu.value.toggle(event)
}
const cost = channel => channel === 'EMAIL' ? '' : ' Each message is charged to the college account.'
function askOne(way, row) {
  ask.value = {
    channel: way.channel, accountId: row.id, title: `Send ${way.label} to ${row.full_name}?`,
    text: `It goes from the college ${way.label} to ${way.channel === 'EMAIL' ? row.email : row.mobile_number}.${cost(way.channel)}`,
    example: way.channel === 'EMAIL' ? fillMessage(message.value, row, session.activeInstitute.official_name) : '', sendLabel: `Send ${way.label}`,
  }
  confirming.value = true
}
function askBulk(way) {
  const list = receivers(way.channel)
  const label = (options, id) => options.find(item => item.value === id)?.label
  ask.value = {
    channel: way.channel, accountId: null, title: `Send ${way.label} to ${list.length} trainee${list.length === 1 ? '' : 's'}?`,
    text: `Session ${label(sessions.value, sessionId.value)}, ${label(trades.value, tradeId.value)}. It goes from the college ${way.label} to everyone in the list who can get it today.${cost(way.channel)}`,
    example: way.channel === 'EMAIL' ? fillMessage(message.value, list[0], session.activeInstitute.official_name) : '', sendLabel: `Send ${list.length} ${way.label}`,
  }
  confirming.value = true
}

async function load() {
  loading.value = true
  loadError.value = ''
  rows.value = []
  try {
    const result = await apiGet(path(''))
    rows.value = result.data
    channels.value = result.channels
    message.value = result.message
  } catch (cause) {
    loadError.value = cause.message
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
    sent.value = `${queued} ${bulkWays.find(way => way.channel === channel).label} reminder${queued === 1 ? '' : 's'} waiting to be sent. Reminder history shows when each one is sent or has failed.`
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
  <Dialog v-model:visible="visible" header="Fee reminder" :closable="sending === null" :close-on-escape="!historyOpen && !confirming && !menuOpen" size="large">
    <p class="mt-0 hidden md:block">Everyone who owes fees is listed. The fee of the next course year is asked for once that year starts. Use Send in a row for one trainee, or choose a session and a trade for bulk. Nothing is sent by itself. A message from your own app is not recorded here.</p>
    <div v-if="error" v-reveal><Message severity="error" :closable="false">{{ error }}</Message></div>
    <Message v-if="!loading && !loadError && missing.length" class="mb-2" severity="warn" :closable="false">Not set up yet: {{ missing.map(way => `College ${way.label}`).join(', ') }}. The Principal adds {{ missing.length === 1 ? 'it' : 'them' }} in Send message → Settings.</Message>
    <div v-if="sent !== null" v-reveal><Message class="mb-2" severity="success" :closable="false">{{ sent }}</Message></div>
    <div class="flex flex-wrap align-items-end gap-2 md:gap-3 mb-3">
      <div class="flex flex-column gap-1 flex-1 md:flex-none" style="min-width: 8rem">
        <label for="reminder-session">Session</label>
        <Select v-model="sessionId" input-id="reminder-session" :options="sessions" option-label="label" option-value="value" placeholder="Choose session" show-clear :disabled="sending !== null || !rows.length" class="w-full md:w-14rem" @change="sent = null" />
      </div>
      <div class="flex flex-column gap-1 flex-1 md:flex-none" style="min-width: 8rem">
        <label for="reminder-trade">Trade</label>
        <Select v-model="tradeId" input-id="reminder-trade" :options="trades" option-label="label" option-value="value" placeholder="Choose trade" show-clear :disabled="sending !== null || !rows.length" class="w-full md:w-14rem" @change="sent = null" />
      </div>
      <Button label="Reminder history" icon="pi pi-history" severity="secondary" @click="historyOpen = true" />
      <Dialog v-model:visible="historyOpen" header="Reminder history" size="large"><MessageHistory group="REMINDER" /></Dialog>
    </div>
    <LoadError v-if="loadError" :message="loadError" @retry="load" />
    <DataTable v-else :value="shown" :loading="loading" data-key="id" scroll-height="50vh" :paginator="false">
      <template #empty>{{ rows.length ? 'No trainee of this session and trade owes fees.' : 'No trainee owes fees now.' }}</template>
      <Column header="Trainee" style="min-width: 10rem">
        <template #body="{ data }"><div>{{ data.full_name }}</div><small class="text-color-secondary">{{ data.batch_code }}</small><small v-if="!['ACTIVE', 'PROVISIONAL'].includes(data.enrollment_status)" class="block text-color-secondary">Enrollment: {{ codeLabel(data.enrollment_status) }}</small></template>
      </Column>
      <Column header="Send to one">
        <template #body="{ data }">
          <Button v-if="data.states.EMAIL !== 'DUE_LATER'" label="Send" icon="pi pi-send" size="small" severity="secondary" aria-haspopup="true" aria-controls="fee-reminder-menu" :aria-expanded="menuOpen ? 'true' : 'false'" :aria-label="`Send to ${data.full_name}`" :loading="sending === data.id" :disabled="sending !== null" @click="openMenu($event, data)" />
        </template>
      </Column>
      <Column header="College reminder" style="min-width: 10rem"><template #body="{ data }"><div class="flex flex-column align-items-start gap-1"><Tag v-for="tag in tags(data)" :key="tag.value" :value="tag.value" :severity="tag.severity" /></div></template></Column>
      <Column header="Contact">
        <template #body="{ data }"><div>{{ data.email || 'No email on record' }}</div><small class="text-color-secondary">{{ data.mobile_number }}</small></template>
      </Column>
      <Column header="Fee due now"><template #body="{ data }"><div>{{ rupee(data.balance) }}</div><small v-if="data.total_balance !== data.balance" class="text-color-secondary">Whole course balance: {{ rupee(data.total_balance) }}</small></template></Column>
      <Column header="Due date"><template #body="{ data }"><span class="white-space-nowrap">{{ formatIst(data.next_due_date) || '—' }}</span></template></Column>
      <Column header="Last payment"><template #body="{ data }"><span class="white-space-nowrap">{{ formatIst(data.last_payment_on) || '—' }}</span></template></Column>
    </DataTable>
    <template #footer>
      <div class="flex flex-wrap justify-content-end gap-2 w-full">
        <span v-if="!loading && !loadError && bulkHint" class="text-color-secondary mr-auto align-self-center">{{ bulkHint }}</span>
        <div v-if="!loading && nobody.length" class="text-color-secondary text-sm mr-auto align-self-center"><div v-for="line in nobody" :key="line">{{ line }}</div></div>
        <Button label="Close" severity="secondary" class="hidden md:inline-flex" :disabled="sending !== null" @click="visible = false" />
        <Button v-for="way in bulkWays" :key="way.channel" :label="chosen && channels[way.channel] ? `Bulk ${way.label} (${receivers(way.channel).length})` : `Bulk ${way.label}`" :icon="way.icon" class="flex-auto md:flex-none" :loading="sending === way.channel" :disabled="sending !== null || loading || !mayBulk || !chosen || !channels[way.channel] || !receivers(way.channel).length" @click="askBulk(way)" />
      </div>
    </template>
    <Menu id="fee-reminder-menu" ref="menu" :model="menuItems" popup @show="menuOpen = true" @hide="menuHidden" />
    <ConfirmSend v-model:visible="confirming" :title="ask.title" :text="ask.text" :example="ask.example" :send-label="ask.sendLabel" @confirm="send(ask.channel, ask.accountId)" />
  </Dialog>
</template>
