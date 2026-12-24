<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { smsTo, whatsappTo } from '../lib/feeReminder'
import { sessionLabel } from '../lib/labels'
import { can, session } from '../lib/session'
import { blankCount, fillBlanks } from '../lib/smsTypes'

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

const options = computed(() => [...types.value.map(type => ({ value: type.id, label: type.title })), { value: OWN, label: 'Write my own message' }])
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
  if (!ready.value) return 'Bulk SMS is off: the college SMS account is not set up.'
  if (!filled.value) return 'Fill in the blanks of the message.'
  return sessionId.value && tradeId.value ? '' : 'Choose session and trade for bulk.'
})

watch(type, chosen => { values.value = Array(chosen ? blankCount(chosen.message) : 0).fill('') })
watch([typeId, values, sessionId, tradeId], () => { sent.value = '' }, { deep: true })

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
    sent.value = `${queued} SMS queued. They go out in the next few minutes.${repeated ? ` ${repeated} left out: the same SMS already went to that number today.` : ''}`
  } catch (cause) {
    error.value = cause.message
  } finally {
    sending.value = null
  }
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div>
      <h1 class="m-0 text-3xl font-bold">Send SMS</h1>
      <p class="mt-1 mb-0 text-color-secondary">Notices, invitations and other messages to current trainees. Fee reminders are under Fees → Fee reminder.</p>
    </div>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
    <Message v-if="sent" severity="success" :closable="false" role="status">{{ sent }}</Message>
    <Card>
      <template #content>
        <div class="flex flex-column gap-3">
          <div class="flex flex-column gap-1">
            <label for="sms-type">SMS type</label>
            <Select v-model="typeId" input-id="sms-type" :options="options" option-label="label" option-value="value" :disabled="loading || sending !== null" class="w-full md:w-20rem" />
            <small v-if="!loading && !types.length" class="text-color-secondary">No SMS type is saved yet. {{ can('users.manage') ? 'Add' : 'The Principal adds' }} notices and invitations on the Institute page, under SMS settings.</small>
          </div>
          <div v-if="!type" class="flex flex-column gap-1">
            <label for="sms-own">Message</label>
            <Textarea id="sms-own" v-model="own" rows="3" maxlength="1000" auto-resize fluid />
            <small class="text-color-secondary">{name} becomes the trainee's name.</small>
          </div>
          <div v-else-if="values.length" class="grid">
            <div v-for="(value, index) in values" :key="index" class="col-12 md:col-6 flex flex-column gap-1">
              <label :for="`sms-blank-${index}`">Blank {{ index + 1 }}</label>
              <div class="flex gap-2">
                <InputText :id="`sms-blank-${index}`" v-model="values[index]" maxlength="30" :disabled="sending !== null" fluid />
                <Button label="Name" size="small" severity="secondary" outlined :aria-label="`Use the trainee's name in blank ${index + 1}`" :disabled="sending !== null" @click="values[index] = '{name}'" />
              </div>
            </div>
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
            <Button :label="bulkHint || !shown.length ? 'Bulk SMS' : `Bulk SMS ${shown.length}`" icon="pi pi-send" :loading="sending === 'bulk'" :disabled="loading || sending !== null || Boolean(bulkHint) || !shown.length" @click="send()" />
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
              <div v-if="filled" class="flex gap-1">
                <Button v-if="type && ready" icon="pi pi-send" size="small" severity="secondary" outlined :aria-label="`College SMS to ${data.full_name}`" title="SMS from the college account" :loading="sending === data.enrollment_id" :disabled="sending !== null" @click="send(data.enrollment_id)" />
                <Button as="a" :href="smsTo(data.mobile_number, text(data.full_name))" icon="pi pi-comment" size="small" severity="secondary" outlined :aria-label="`SMS ${data.full_name}`" title="SMS (from your phone)" />
                <Button as="a" :href="whatsappTo(data.mobile_number, text(data.full_name))" target="_blank" rel="noopener noreferrer" icon="pi pi-whatsapp" size="small" severity="secondary" outlined :aria-label="`WhatsApp ${data.full_name}`" title="WhatsApp (from your phone)" />
              </div>
              <small v-else class="text-color-secondary">{{ type ? 'Fill in the blanks first' : 'Write the message first' }}</small>
            </template>
          </Column>
        </DataTable>
      </template>
    </Card>
  </div>
</template>
