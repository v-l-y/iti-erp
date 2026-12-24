<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { smsTo, whatsappTo } from '../lib/feeReminder'
import { sessionLabel } from '../lib/labels'
import { can, session } from '../lib/session'
import ConfirmSend from '../components/ConfirmSend.vue'
import MessageHistory from '../components/MessageHistory.vue'
import { fillBlanks, firstValues, textParts } from '../lib/smsTypes'

// Sends a saved SMS type from the college's account, to one trainee or to one session and trade. Any other text can
// only go to one trainee, from the staff member's own phone: a college SMS must be approved on DLT.
const OWN = 'own'
const path = suffix => `/api/institutes/${session.activeInstitute.id}/sms-types${suffix}`
const types = ref([])
const ready = ref(false)
const rows = ref([])
const loading = ref(true)
const error = ref('')
const sent = ref('')
const sending = ref(null) // 'bulk', or the enrollment being messaged
const typeId = ref(OWN)
const values = ref([])
const own = ref('')
const sessionId = ref(null)
const tradeId = ref(null)
const confirming = ref(false)
const ask = ref({}) // the send waiting for a yes
const menu = ref(null)
const menuItems = ref([])

const options = computed(() => [...types.value.map(type => ({ value: type.id, label: type.title })), { value: OWN, label: 'My own message (from my phone)' }])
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
const bulkHint = computed(() => {
  if (!type.value) return 'Your own message goes to one trainee at a time. Bulk needs a saved SMS type, approved on DLT.'
  if (!can('messages.bulk')) return 'You can send to one trainee. The Principal gives the permission for bulk.'
  if (!ready.value) return 'Bulk SMS is off: the college SMS account is not set up. The Principal adds it on the Message settings page, under SMS settings.'
  if (!filled.value) return 'Fill in the blanks of the message.'
  return sessionId.value && tradeId.value ? '' : 'Choose session and trade for bulk.'
})

watch(type, chosen => { values.value = chosen ? firstValues(chosen.message) : [] })
watch([typeId, values, sessionId, tradeId], () => { sent.value = '' }, { deep: true })

function openMenu(event, row) {
  menuItems.value = [
    ...(type.value && ready.value ? [{ label: 'From the college', items: [{ label: 'College SMS', icon: 'pi pi-send', command: () => askOne(row) }] }] : []),
    { label: 'From your own app', items: [
      { label: 'My WhatsApp', icon: 'pi pi-whatsapp', url: whatsappTo(row.mobile_number, text(row.full_name)), target: '_blank' },
      { label: 'My phone SMS (on a phone)', icon: 'pi pi-comment', url: smsTo(row.mobile_number, text(row.full_name)) },
    ] },
  ]
  menu.value.toggle(event)
}
const cost = 'Each SMS is charged to the college account.'
function askOne(row) {
  ask.value = { enrollmentId: row.enrollment_id, title: `Send SMS to ${row.full_name}?`, text: `It goes from the college SMS account to ${row.mobile_number}. ${cost}`, example: text(row.full_name), sendLabel: 'Send SMS' }
  confirming.value = true
}
function askBulk() {
  const label = (options, id) => options.find(item => item.value === id)?.label
  const total = shown.value.length
  // A name typed by hand would go to everybody, so say which it is.
  const names = values.value.some(value => value.trim() === '{name}') ? 'Each trainee gets their own name in it.' : 'Everyone gets exactly the same text.'
  ask.value = {
    enrollmentId: null, title: `Send SMS to ${total} trainee${total === 1 ? '' : 's'}?`,
    text: `Session ${label(sessions.value, sessionId.value)}, ${label(trades.value, tradeId.value)}. ${names} ${cost}`,
    example: text(shown.value[0].full_name), sendLabel: `Send ${total} SMS`,
  }
  confirming.value = true
}

onMounted(async () => {
  try {
    const [saved, trainees] = await Promise.all([apiGet(path('')), apiGet(path('/trainees'))])
    types.value = saved.data
    ready.value = saved.ready
    rows.value = trainees.data
    if (types.value.length) typeId.value = types.value[0].id
  } catch (cause) {
    error.value = cause.message
  } finally {
    loading.value = false
  }
})

async function send(enrollmentId = null) {
  sending.value = enrollmentId ?? 'bulk'
  error.value = ''
  sent.value = ''
  try {
    const target = enrollmentId === null ? { academic_session_id: sessionId.value, cts_trade_id: tradeId.value } : { enrollment_id: enrollmentId }
    const { queued, repeated } = await apiMutate(path('/send'), { type_id: type.value.id, sms_values: values.value.map(value => value.trim()), ...target })
    sent.value = `${queued} SMS waiting to be sent. Message history shows when each one is sent or has failed.${repeated ? ` ${repeated} left out: the same SMS already went to that number today.` : ''}`
  } catch (cause) {
    error.value = cause.message
  } finally {
    sending.value = null
  }
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-wrap align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Send SMS</h1>
        <p class="mt-1 mb-0 text-color-secondary">Notices, invitations and other messages to current trainees. Fee reminders are under Fees → Fee reminder.</p>
      </div>
      <MessageHistory kind="SMS" />
    </div>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
    <Message v-if="sent" severity="success" :closable="false" role="status">{{ sent }}</Message>
    <Card>
      <template #content>
        <div class="flex flex-column gap-3">
          <div class="flex flex-column gap-1">
            <label for="sms-type">SMS type</label>
            <Select v-model="typeId" input-id="sms-type" :options="options" option-label="label" option-value="value" :disabled="loading || sending !== null" class="w-full md:w-20rem" />
            <small v-if="!loading && !types.length" class="text-color-secondary">No SMS type is saved yet. {{ can('users.manage') ? 'Add' : 'The Principal adds' }} notices and invitations on the Message settings page, under SMS settings.</small>
          </div>
          <div v-if="!type" class="flex flex-column gap-1">
            <label for="sms-own">Message</label>
            <Textarea id="sms-own" v-model="own" rows="3" maxlength="1000" auto-resize fluid />
            <small class="text-color-secondary">{name} becomes the trainee's name.</small>
          </div>
          <div v-else class="flex flex-column gap-1">
            <div class="font-medium">Message</div>
            <div class="flex flex-wrap align-items-center gap-2">
              <template v-for="(part, index) in parts" :key="index">
                <span v-if="part.trim()" style="white-space: pre-line">{{ part.trim() }}</span>
                <template v-if="index < values.length">
                  <Button v-if="values[index] === '{name}'" label="Trainee's name" icon="pi pi-times" icon-pos="right" size="small" severity="info" outlined :aria-label="`Blank ${index + 1} is the trainee's name; press to write something else`" :disabled="sending !== null" @click="values[index] = ''" />
                  <span v-else class="flex gap-1">
                    <InputText v-model="values[index]" maxlength="30" placeholder="Write here" :aria-label="`Blank ${index + 1}, after: ${part.trim()}`" :disabled="sending !== null" class="w-14rem" />
                    <Button label="Use name" size="small" severity="secondary" text :aria-label="`Put the trainee's name in blank ${index + 1}`" :disabled="sending !== null" @click="values[index] = '{name}'" />
                  </span>
                </template>
              </template>
            </div>
            <small v-if="values.length" class="text-color-secondary">Fill in the empty boxes, up to 30 characters each. The rest is approved text and cannot be changed.</small>
          </div>
          <div v-if="type || own.trim()">
            <div class="text-color-secondary text-sm mb-1">Example</div>
            <div class="surface-100 border-round p-2" style="white-space: pre-line">{{ text('Ravi Kumar') }}</div>
          </div>
          <div class="flex flex-wrap gap-3 align-items-end">
            <div class="flex flex-column gap-1">
              <label for="sms-session">Session</label>
              <Select v-model="sessionId" input-id="sms-session" :options="sessions" option-label="label" option-value="value" placeholder="Choose session" show-clear :disabled="sending !== null" class="w-14rem" />
            </div>
            <div class="flex flex-column gap-1">
              <label for="sms-trade">Trade</label>
              <Select v-model="tradeId" input-id="sms-trade" :options="trades" option-label="label" option-value="value" placeholder="Choose trade" show-clear :disabled="sending !== null" class="w-14rem" />
            </div>
            <Button :label="bulkHint || !shown.length ? 'Bulk SMS' : `Bulk SMS (${shown.length})`" icon="pi pi-send" :loading="sending === 'bulk'" :disabled="loading || sending !== null || Boolean(bulkHint) || !shown.length" @click="askBulk" />
          </div>
          <small v-if="!loading && bulkHint" class="text-color-secondary">{{ bulkHint }}</small>
        </div>
      </template>
    </Card>
    <Card>
      <template #content>
        <DataTable :value="shown" :loading="loading" data-key="enrollment_id" size="small" scrollable paginator :rows="25" :always-show-paginator="false">
          <template #empty>{{ loading ? 'Loading…' : 'No current trainee here.' }}</template>
          <Column header="Trainee"><template #body="{ data }"><div>{{ data.full_name }}</div><small class="text-color-secondary">{{ data.application_number }}</small></template></Column>
          <Column header="Batch"><template #body="{ data }"><div>{{ data.batch_code }}</div><small class="text-color-secondary">{{ data.trade_name }}</small></template></Column>
          <Column header="Mobile" field="mobile_number" />
          <Column header="Send to one">
            <template #body="{ data }">
              <Button v-if="filled" label="Send" icon="pi pi-send" size="small" severity="secondary" outlined aria-haspopup="true" :aria-label="`Send to ${data.full_name}`" :loading="sending === data.enrollment_id" :disabled="sending !== null" @click="openMenu($event, data)" />
              <small v-else class="text-color-secondary">{{ type ? 'Fill in the blanks first' : 'Write the message first' }}</small>
            </template>
          </Column>
        </DataTable>
        <p class="mb-0 text-color-secondary text-sm">A message sent from your own app is not recorded in the ERP, so another person may send it again.</p>
      </template>
    </Card>
    <Menu ref="menu" :model="menuItems" popup />
    <ConfirmSend v-model:visible="confirming" :title="ask.title" :text="ask.text" :example="ask.example" :send-label="ask.sendLabel" @confirm="send(ask.enrollmentId)" />
  </div>
</template>
