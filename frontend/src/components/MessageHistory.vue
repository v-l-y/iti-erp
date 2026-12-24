<script setup>
import { computed, onMounted, ref } from 'vue'
import DateField from './DateField.vue'
import { apiGet } from '../lib/api'
import { formatIst } from '../lib/datetime'
import { can, session } from '../lib/session'

// Every message the ERP sent: waiting, sent or failed, with the reason. `group` keeps it to one type.
const props = defineProps({ group: { type: String, default: null } })
const groups = [
  { value: 'REMINDER', label: 'Fee reminder', permission: 'fees.manage' },
  { value: 'CUSTOM', label: 'Notice or other message', permission: 'admission.manage' },
  { value: 'ACCOUNT', label: 'Account email', permission: 'users.manage' },
].filter(item => can(item.permission))
const names = {
  FEE_REMINDER: 'Fee reminder', FEE_REMINDER_SMS: 'Fee reminder', FEE_REMINDER_WHATSAPP: 'Fee reminder',
  PASSWORD_RESET: 'Password reset', STUDENT_ACTIVATION: 'Student activation',
  PRINCIPAL_INVITATION: 'Principal invitation', ADMINISTRATOR_ACCOUNT: 'New Administrator account',
}
const states = {
  PENDING: ['Waiting', 'info'], SENDING: ['Sending now', 'info'], SENT: ['Sent', 'success'],
  UNCLEAR: ['Not sure', 'warn'], FAILED: ['Failed', 'danger'], CANCELLED: ['Not sent', 'secondary'],
}
const ways = ['Email', 'SMS', 'WhatsApp']
const wayOf = kind => kind.endsWith('_SMS') ? 'SMS' : kind.endsWith('_WHATSAPP') ? 'WhatsApp' : 'Email'
const istDate = daysAgo => new Date(Date.now() - daysAgo * 86400000).toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' })
const statuses = Object.entries(states).map(([value, [label]]) => ({ value, label }))

const rows = ref([])
const more = ref(false)
const loading = ref(false)
const error = ref('')
const type = ref(props.group)
const way = ref(null)
const status = ref(null)
const search = ref('')
const from = ref(istDate(30))
const to = ref(istDate(0))
const shown = computed(() => {
  const text = search.value.trim().toLowerCase()
  return rows.value.filter(row => (!status.value || row.status === status.value)
    && (!way.value || wayOf(row.kind) === way.value)
    && (!text || `${row.recipient_name || ''} ${row.recipient || ''}`.toLowerCase().includes(text)))
})
const stopped = ref(false) // the sending program

let latest = 0
async function load() {
  const request = ++latest
  loading.value = true
  error.value = ''
  try {
    const query = new URLSearchParams({ date_from: from.value || '2000-01-01', date_to: to.value || istDate(0) })
    if (type.value) query.set('group', type.value)
    const answer = await apiGet(`/api/institutes/${session.activeInstitute.id}/message-history?${query}`)
    if (request !== latest) return
    rows.value = answer.data
    more.value = answer.more
    stopped.value = answer.stopped
  } catch (cause) {
    if (request !== latest) return
    rows.value = []
    more.value = false
    stopped.value = false
    error.value = cause.message
  } finally {
    if (request === latest) loading.value = false
  }
}
onMounted(load)
</script>

<template>
  <div>
    <Message v-if="error" class="mb-2" severity="error" :closable="false">{{ error }}</Message>
    <Message v-if="stopped" class="mb-2" severity="warn" :closable="false">Some messages have waited for more than 10 minutes. The sending program on the server may have stopped: tell whoever looks after the server.</Message>
    <Message v-if="more" class="mb-2" severity="info" :closable="false">Only the newest 1,000 messages are shown. Choose fewer days or one type to see the others.</Message>
    <div class="flex flex-wrap align-items-end gap-2 mb-3">
      <div class="flex flex-column gap-1">
        <label for="history-from">From</label>
        <DateField v-model="from" input-id="history-from" class="w-11rem" @update:model-value="load" />
      </div>
      <div class="flex flex-column gap-1">
        <label for="history-to">To</label>
        <DateField v-model="to" input-id="history-to" class="w-11rem" @update:model-value="load" />
      </div>
      <div v-if="!group && groups.length > 1" class="flex flex-column gap-1">
        <label for="history-type">Type</label>
        <Select v-model="type" input-id="history-type" :options="groups" option-label="label" option-value="value" placeholder="All" show-clear class="w-14rem" @change="load" />
      </div>
      <div class="flex flex-column gap-1">
        <label for="history-way">Sent through</label>
        <Select v-model="way" input-id="history-way" :options="ways" placeholder="All" show-clear class="w-10rem" />
      </div>
      <div class="flex flex-column gap-1">
        <label for="history-status">Status</label>
        <Select v-model="status" input-id="history-status" :options="statuses" option-label="label" option-value="value" placeholder="All" show-clear class="w-10rem" />
      </div>
      <div class="flex flex-column gap-1">
        <label for="history-search">Name, email or mobile</label>
        <InputText id="history-search" v-model="search" class="w-14rem" />
      </div>
      <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :loading="loading" @click="load" />
    </div>
    <DataTable :value="shown" :loading="loading" data-key="id">
      <template #empty>{{ loading ? 'Loading…' : error ? 'The history could not be loaded.' : from && to && from > to ? 'The From date is after the To date.' : 'No message found.' }}</template>
      <Column header="To"><template #body="{ data }"><div>{{ data.recipient_name || '—' }}</div><small class="text-color-secondary">{{ data.recipient }}</small></template></Column>
      <Column header="Status">
        <template #body="{ data }">
          <Tag :value="states[data.status][0]" :severity="states[data.status][1]" />
          <small v-if="data.status === 'UNCLEAR'" class="block mt-1">It may have arrived. Ask the trainee before sending again.</small>
          <small v-if="data.last_error && data.status !== 'SENT'" class="block mt-1 text-color-secondary">{{ data.last_error }}</small>
        </template>
      </Column>
      <Column header="Message" style="min-width: 14rem"><template #body="{ data }"><div>{{ names[data.kind] || data.message_title }}</div><small v-if="data.message_text" class="text-color-secondary" style="white-space: pre-line">{{ data.message_text }}</small></template></Column>
      <Column header="Sent through"><template #body="{ data }">{{ wayOf(data.kind) }}</template></Column>
      <Column header="Time"><template #body="{ data }"><span class="white-space-nowrap">{{ formatIst(data.sent_at || data.created_at) }}</span></template></Column>
      <Column header="Sent by"><template #body="{ data }">{{ data.sent_by || '—' }}</template></Column>
    </DataTable>
    <p class="mb-0 text-color-secondary text-sm">“Sent” means the mail, SMS or WhatsApp service accepted it. Test messages, and messages sent from your own phone or app, are not listed.</p>
  </div>
</template>
