<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { mailTo, smsTo, whatsappTo } from '../lib/feeReminder'
import { sessionLabel } from '../lib/labels'
import { can, session } from '../lib/session'
import ConfirmSend from './ConfirmSend.vue'
import { fillBlanks, firstValues, textParts } from '../lib/messageTypes'

// Sends a notice, invitation or other message from the college's accounts, to one trainee or to one session and trade.
// The staff member's own text can go from the college only by email: SMS and WhatsApp must be approved beforehand.
const OWN = 'own'
const path = suffix => `/api/institutes/${session.activeInstitute.id}/message-types${suffix}`
const types = ref([])
const channels = ref({}) // which college accounts are set up
const ways = [
  { channel: 'EMAIL', label: 'Email', icon: 'pi pi-envelope' },
  { channel: 'WHATSAPP', label: 'WhatsApp', icon: 'pi pi-whatsapp', approval: 'whatsapp_template' },
  { channel: 'SMS', label: 'SMS', icon: 'pi pi-comment', approval: 'sms_template_id' },
]
const rows = ref([])
const loading = ref(true)
const loadError = ref('')
const error = ref('')
const sent = ref('')
const result = ref(null) // holds the answer to a send, above the list
const sending = ref(null) // a bulk channel, or the enrollment being messaged
const typeId = ref(OWN)
const values = ref([])
const own = ref('')
const subject = ref('')
const sessionId = ref(null)
const tradeId = ref(null)
const confirming = ref(false)
const ask = ref({}) // the send waiting for a yes
const menu = ref(null)
const menuItems = ref([])
const menuOpen = ref(false)
// The same Esc that hid the menu must not close the page's dialog underneath it.
const menuHidden = () => setTimeout(() => { menuOpen.value = false })

const options = computed(() => [...types.value.map(type => ({ value: type.id, label: type.title })), { value: OWN, label: 'Write my own message' }])
const parts = computed(() => type.value ? textParts(type.value.message) : [])
const type = computed(() => types.value.find(item => item.id === typeId.value) || null)
const choices = (id, label) => [...new Map(rows.value.map(row => [row[id], { value: row[id], label: String(row[label]) }])).values()]
  .sort((a, b) => a.label.localeCompare(b.label))
const sessions = computed(() => choices('academic_session_id', 'session_year').map(item => ({ ...item, label: sessionLabel(item.label) })))
const trades = computed(() => choices('cts_trade_id', 'trade_name'))
const shown = computed(() => rows.value.filter(row => (!sessionId.value || row.academic_session_id === sessionId.value) && (!tradeId.value || row.cts_trade_id === tradeId.value)))
const filled = computed(() => type.value ? values.value.every(value => value.trim()) : Boolean(own.value.trim()))
const text = name => type.value
  ? fillBlanks(type.value.message, values.value.map(value => value.trim() === '{name}' ? name : value.trim()))
  : own.value.trim().replaceAll('{name}', name)
const title = computed(() => type.value ? type.value.title : subject.value.trim())
/** Why the college cannot send this message by `way`, or ''. */
function blocked(way) {
  if (!way.approval && !type.value && own.value.trim() && !subject.value.trim()) return 'write the subject.'
  if (way.approval && !type.value) return `your own text can go by the college ${way.label} only after approval. Choose a saved message, or send it to one trainee from your own app.`
  if (way.approval && !type.value[way.approval]) return `this message has no ${way.label} approval yet. The Principal adds it in Settings.`
  if (!channels.value[way.channel]) return `the college ${way.label} is not set up. The Principal adds it in Settings.`
  if (way.channel === 'SMS' && values.value.some(value => value.trim().length > 30 || value.includes('|'))) return 'each box can have at most 30 characters, without “|”.'
  if (way.channel === 'WHATSAPP' && text('').length > 850) return 'the message is longer than 850 characters.'
  return ''
}
const off = computed(() => ways.map(way => ({ ...way, reason: blocked(way) })).filter(way => way.reason))
const receivers = way => way.channel === 'EMAIL' ? shown.value.filter(row => row.email) : shown.value
const bulkHint = computed(() => {
  if (!can('messages.bulk')) return 'You can send to one trainee. The Principal gives the permission for bulk.'
  if (!filled.value) return type.value ? 'Fill in the blanks of the message.' : 'Write the message.'
  return sessionId.value && tradeId.value ? '' : 'Choose session and trade for bulk.'
})
const withoutEmail = computed(() => shown.value.filter(row => !row.email).length)

watch(type, chosen => { values.value = chosen ? firstValues(chosen.message) : [] })
watch([typeId, values, own, subject, sessionId, tradeId], () => { sent.value = '' }, { deep: true })

function openMenu(event, row) {
  const college = ways.filter(way => !blocked(way) && (way.channel !== 'EMAIL' || row.email))
  const message = text(row.full_name)
  menuItems.value = [
    ...(college.length ? [{ label: 'From the college', items: college.map(way => ({ label: `College ${way.label}`, icon: way.icon, command: () => askOne(way, row) })) }] : []),
    { label: 'From your own app', items: [
      ...(row.email ? [{ label: 'My email app', icon: 'pi pi-envelope', url: mailTo(row.email, [session.activeInstitute.official_name, title.value].filter(Boolean).join(': '), message), target: '_blank' }] : []),
      { label: 'My WhatsApp', icon: 'pi pi-whatsapp', url: whatsappTo(row.mobile_number, message), target: '_blank' },
      { label: 'My phone SMS (on a phone)', icon: 'pi pi-comment', url: smsTo(row.mobile_number, message) },
    ] },
  ]
  menuOpen.value = true
  menu.value.toggle(event)
}
const cost = way => way.channel === 'EMAIL' ? '' : ` Each ${way.label} message is charged to the college account.`
function askOne(way, row) {
  ask.value = {
    channel: way.channel, enrollmentId: row.enrollment_id, title: `Send ${way.label} to ${row.full_name}?`,
    text: `It goes from the college ${way.label} to ${way.channel === 'EMAIL' ? row.email : row.mobile_number}.${cost(way)}`, example: text(row.full_name), sendLabel: `Send ${way.label}`,
  }
  confirming.value = true
}
function askBulk(way) {
  const label = (options, id) => options.find(item => item.value === id)?.label
  const to = receivers(way)
  // A name typed by hand would go to everybody, so say which it is.
  const named = type.value ? values.value.some(value => value.trim() === '{name}') : own.value.includes('{name}')
  const left = shown.value.length - to.length
  ask.value = {
    channel: way.channel, enrollmentId: null, title: `Send ${way.label} to ${to.length} trainee${to.length === 1 ? '' : 's'}?`,
    text: `Session ${label(sessions.value, sessionId.value)}, ${label(trades.value, tradeId.value)}. ${named ? 'Each trainee gets their own name in it.' : 'Everyone gets exactly the same text.'}${left ? ` ${left} without an email will not get it.` : ''}${cost(way)}`,
    example: text(to[0].full_name), sendLabel: `Send ${to.length} ${way.label}`,
  }
  confirming.value = true
}

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    const [saved, trainees] = await Promise.all([apiGet(path('')), apiGet(path('/trainees'))])
    types.value = saved.data
    channels.value = saved.channels
    rows.value = trainees.data
    if (types.value.length) typeId.value = types.value[0].id
  } catch (cause) {
    loadError.value = cause.message
  } finally {
    loading.value = false
  }
}
onMounted(load)

async function send({ channel, enrollmentId }) {
  sending.value = enrollmentId ?? channel
  error.value = ''
  sent.value = ''
  try {
    const target = enrollmentId === null ? { academic_session_id: sessionId.value, cts_trade_id: tradeId.value } : { enrollment_id: enrollmentId }
    const message = type.value ? { type_id: type.value.id, blanks: values.value.map(value => value.trim()) } : { subject: subject.value.trim(), message: own.value.trim() }
    const answer = await apiMutate(path('/send'), { channel, ...message, ...target })
    const label = ways.find(way => way.channel === channel).label
    sent.value = [
      answer.queued ? `${answer.queued} ${label} waiting to be sent. The History tab shows when each one is sent or has failed.` : 'No new message was sent.',
      ...(answer.repeated ? [`${answer.repeated} left out: the same message already went to that ${channel === 'EMAIL' ? 'email' : 'number'} today.`] : []),
      ...(answer.without_email ? [`${answer.without_email} left out: no email.`] : []),
    ].join(' ')
  } catch (cause) {
    error.value = cause.message
  } finally {
    sending.value = null
    // The row pressed may be far below the answer.
    await nextTick()
    result.value?.scrollIntoView({ block: 'center' })
  }
}
</script>

<template>
  <LoadingState v-if="loading" />
  <LoadError v-else-if="loadError" :message="loadError" @retry="load" />
  <div v-else class="flex flex-column gap-3">
    <div v-if="error || sent" ref="result">
      <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      <Message v-if="sent" severity="success" :closable="false" role="status">{{ sent }}</Message>
    </div>
    <Card>
      <template #content>
        <div class="flex flex-column gap-3">
          <div class="flex flex-column gap-1">
            <label for="message-type">What to send</label>
            <Select v-model="typeId" input-id="message-type" :options="options" option-label="label" option-value="value" :disabled="sending !== null" class="w-full md:w-20rem" />
            <small v-if="!types.length" class="text-color-secondary">No message is saved yet. {{ can('users.manage') ? 'Add' : 'The Principal adds' }} notices and invitations in Settings, under Message types.</small>
          </div>
          <template v-if="!type">
            <div class="flex flex-column gap-1">
              <label for="message-subject">Subject (used by email)</label>
              <InputText id="message-subject" v-model="subject" maxlength="100" placeholder="For example: Notice" :disabled="sending !== null" fluid />
            </div>
            <div class="flex flex-column gap-1">
              <label for="message-own">Your message</label>
              <Textarea id="message-own" v-model="own" rows="4" maxlength="3000" auto-resize :disabled="sending !== null" fluid />
              <small class="text-color-secondary">{name} becomes the trainee's name.</small>
            </div>
          </template>
          <div v-else class="flex flex-column gap-1">
            <div class="font-medium">Message</div>
            <div class="flex flex-wrap align-items-center gap-2">
              <template v-for="(part, index) in parts" :key="index">
                <span v-if="part.trim()" style="white-space: pre-line">{{ part.trim() }}</span>
                <template v-if="index < values.length">
                  <Button v-if="values[index] === '{name}'" label="Trainee's name" icon="pi pi-times" icon-pos="right" size="small" severity="info" outlined :aria-label="`Blank ${index + 1} is the trainee's name; press to write something else`" :disabled="sending !== null" @click="values[index] = ''" />
                  <span v-else class="flex gap-1">
                    <InputText v-model="values[index]" maxlength="500" placeholder="Write here" :aria-label="`Blank ${index + 1}, after: ${part.trim()}`" :disabled="sending !== null" class="w-14rem" />
                    <Button label="Use name" size="small" severity="secondary" text :aria-label="`Put the trainee's name in blank ${index + 1}`" :disabled="sending !== null" @click="values[index] = '{name}'" />
                  </span>
                </template>
              </template>
            </div>
            <small v-if="values.length" class="text-color-secondary">Fill in the empty boxes. For SMS, each box can have at most 30 characters.</small>
          </div>
          <div v-if="type || own.trim()">
            <div class="text-color-secondary text-sm mb-1">Example</div>
            <div class="surface-100 border-round p-2" style="white-space: pre-line">{{ text('Ravi Kumar') }}</div>
          </div>
          <div class="flex flex-wrap gap-3 align-items-end">
            <div class="flex flex-column gap-1">
              <label for="message-session">Session</label>
              <Select v-model="sessionId" input-id="message-session" :options="sessions" option-label="label" option-value="value" placeholder="Choose session" show-clear :disabled="sending !== null || !rows.length" class="w-14rem" />
            </div>
            <div class="flex flex-column gap-1">
              <label for="message-trade">Trade</label>
              <Select v-model="tradeId" input-id="message-trade" :options="trades" option-label="label" option-value="value" placeholder="Choose trade" show-clear :disabled="sending !== null || !rows.length" class="w-14rem" />
            </div>
            <Button v-for="way in ways" :key="way.channel" :label="bulkHint || blocked(way) || !receivers(way).length ? `Bulk ${way.label}` : `Bulk ${way.label} (${receivers(way).length})`" :icon="way.icon" :loading="sending === way.channel" :disabled="sending !== null || Boolean(bulkHint || blocked(way)) || !receivers(way).length" @click="askBulk(way)" />
          </div>
          <div class="flex flex-column gap-1 text-sm text-color-secondary">
            <div v-if="bulkHint">{{ bulkHint }}</div>
            <div v-else-if="withoutEmail">{{ withoutEmail }} of these trainees {{ withoutEmail === 1 ? 'has' : 'have' }} no email.</div>
            <div v-for="way in off" :key="way.channel"><span class="font-medium">{{ way.label }} is off:</span> {{ way.reason }}</div>
          </div>
        </div>
      </template>
    </Card>
    <Card>
      <template #content>
        <DataTable :value="shown" data-key="enrollment_id">
          <template #empty>{{ rows.length ? 'No current trainee of this session and trade.' : 'No current trainee yet.' }}</template>
          <Column header="Trainee"><template #body="{ data }"><div>{{ data.full_name }}</div><small class="text-color-secondary">{{ data.application_number }}</small></template></Column>
          <Column header="Send to one">
            <template #body="{ data }">
              <Button v-if="filled" label="Send" icon="pi pi-send" size="small" severity="secondary" aria-haspopup="true" aria-controls="send-message-menu" :aria-expanded="menuOpen ? 'true' : 'false'" :aria-label="`Send to ${data.full_name}`" :loading="sending === data.enrollment_id" :disabled="sending !== null" @click="openMenu($event, data)" />
              <small v-else class="text-color-secondary">{{ type ? 'Fill in the blanks first' : 'Write the message first' }}</small>
            </template>
          </Column>
          <Column header="Batch"><template #body="{ data }"><div>{{ data.batch_code }}</div><small class="text-color-secondary">{{ data.trade_name }}</small></template></Column>
          <Column header="Contact"><template #body="{ data }"><div>{{ data.mobile_number }}</div><small class="text-color-secondary">{{ data.email || 'No email' }}</small></template></Column>
        </DataTable>
        <p class="mb-0 text-color-secondary text-sm">A message sent from your own app is not recorded in the ERP, so another person may send it again.</p>
      </template>
    </Card>
    <Menu id="send-message-menu" ref="menu" :model="menuItems" popup @show="menuOpen = true" @hide="menuHidden" />
    <ConfirmSend v-model:visible="confirming" :title="ask.title" :text="ask.text" :example="ask.example" :send-label="ask.sendLabel" @confirm="send(ask)" />
  </div>
</template>
