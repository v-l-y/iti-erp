<script setup>
import { computed, ref } from 'vue'
import { apiGet } from '../lib/api'
import { formatIst } from '../lib/datetime'
import { session } from '../lib/session'

// What became of the messages of the last 30 days: waiting, sent or failed, with the reason.
const props = defineProps({
  kind: { type: String, required: true, validator: value => ['REMINDER', 'CUSTOM', 'ACCOUNT'].includes(value) },
  label: { type: String, default: 'Message history' },
})
const groups = {
  REMINDER: kind => kind.startsWith('FEE_REMINDER'),
  CUSTOM: kind => kind.startsWith('CUSTOM_'),
  ACCOUNT: kind => !kind.startsWith('FEE_REMINDER') && !kind.startsWith('CUSTOM_'),
}
const names = {
  FEE_REMINDER: 'Email', FEE_REMINDER_SMS: 'SMS', FEE_REMINDER_WHATSAPP: 'WhatsApp',
  CUSTOM_EMAIL: 'Email', CUSTOM_SMS: 'SMS', CUSTOM_WHATSAPP: 'WhatsApp',
  PASSWORD_RESET: 'Password reset', STUDENT_ACTIVATION: 'Student activation', PRINCIPAL_INVITATION: 'Principal invitation',
}
const states = {
  PENDING: ['Waiting', 'info'], SENDING: ['Sending now', 'info'], SENT: ['Sent', 'success'],
  UNCLEAR: ['Not sure', 'warn'], FAILED: ['Failed', 'danger'], CANCELLED: ['Not sent', 'secondary'],
}
const visible = ref(false)
const rows = ref([])
const loading = ref(false)
const error = ref('')
const status = ref(null)
const statuses = Object.entries(states).map(([value, [label]]) => ({ value, label }))
const shown = computed(() => rows.value.filter(row => !status.value || row.status === status.value))
const stuck = computed(() => rows.value.some(row => row.stuck))

async function open() {
  visible.value = true
  loading.value = true
  error.value = ''
  try {
    rows.value = (await apiGet(`/api/institutes/${session.activeInstitute.id}/message-history`)).data.filter(row => groups[props.kind](row.kind))
  } catch (cause) {
    error.value = cause.message
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <Button :label="label" icon="pi pi-history" severity="secondary" outlined @click="open" />
  <Dialog v-model:visible="visible" modal :header="label" :style="{ width: 'min(1000px, 95vw)' }">
    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
    <Message v-if="stuck" class="mb-2" severity="warn" :closable="false">Some messages have waited for more than 10 minutes. The sending program on the server may have stopped: tell whoever looks after the server.</Message>
    <div class="flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
      <div class="flex flex-column gap-1">
        <label :for="`history-status-${kind}`">Status</label>
        <Select v-model="status" :input-id="`history-status-${kind}`" :options="statuses" option-label="label" option-value="value" placeholder="All" show-clear class="w-14rem" />
      </div>
      <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :loading="loading" @click="open" />
    </div>
    <DataTable :value="shown" :loading="loading" data-key="id" size="small" scrollable paginator :rows="25" :always-show-paginator="false">
      <template #empty>{{ loading ? 'Loading…' : error ? 'The history could not be loaded.' : 'No message in the last 30 days.' }}</template>
      <Column header="To"><template #body="{ data }"><div>{{ data.recipient_name || '—' }}</div><small class="text-color-secondary">{{ data.recipient }}</small></template></Column>
      <Column header="Message" style="min-width: 14rem"><template #body="{ data }"><div>{{ data.message_title ? `${names[data.kind]}: ${data.message_title}` : names[data.kind] }}</div><small v-if="data.message_text" class="text-color-secondary" style="white-space: pre-line">{{ data.message_text }}</small></template></Column>
      <Column header="Status">
        <template #body="{ data }">
          <Tag :value="states[data.status][0]" :severity="states[data.status][1]" />
          <small v-if="data.status === 'UNCLEAR'" class="block mt-1">It may have arrived. Ask the trainee before sending again.</small>
          <small v-if="data.last_error && data.status !== 'SENT'" class="block mt-1 text-color-secondary">{{ data.last_error }}</small>
        </template>
      </Column>
      <Column header="Time"><template #body="{ data }">{{ formatIst(data.sent_at || data.created_at) }}</template></Column>
      <Column v-if="kind !== 'ACCOUNT'" header="Sent by"><template #body="{ data }">{{ data.sent_by || '—' }}</template></Column>
    </DataTable>
    <p class="mb-0 text-color-secondary text-sm">The newest messages of the last 30 days. “Sent” means the mail, SMS or WhatsApp service accepted it.<template v-if="kind !== 'ACCOUNT'"> Messages sent from your own phone or app are not listed.</template></p>
  </Dialog>
</template>
