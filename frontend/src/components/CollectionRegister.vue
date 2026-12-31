<script setup>
// Money received and paid back between two dates, for the day's cash check, the bank statement and the audit.
import { computed, onMounted, ref } from 'vue'
import DateField from './DateField.vue'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { codeLabel } from '../lib/labels'
import { downloadCsv } from '../lib/csv'
import { formatIst, isoDate, rupee } from '../lib/datetime'
import { ENTRY_TYPES, printCollectionRegister } from '../lib/feeReportPrint'

const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())
const from = ref(today)
const to = ref(today)
const data = ref(null)
const loading = ref(false)
const error = ref('')
const [year, month] = today.split('-').map(Number)
const periods = [
  { label: 'Today', from: today, to: today },
  { label: 'This month', from: `${today.slice(0, 7)}-01`, to: today },
  { label: 'Last month', from: isoDate(new Date(year, month - 2, 1)), to: isoDate(new Date(year, month - 1, 0)) },
  { label: 'This financial year', from: `${month > 3 ? year : year - 1}-04-01`, to: today },
]
const totals = computed(() => data.value ? [['Received', data.value.totals.received], ['Reversed', data.value.totals.reversed], ['Refunded', data.value.totals.refunded], ['Net', data.value.totals.net]] : [])
const signed = row => row.entry_type === 'PAYMENT' ? row.amount : `-${row.amount}`

let version = 0
async function load() {
  if (!session.activeInstitute?.id) return
  const current = ++version
  loading.value = true
  error.value = ''
  data.value = null
  try {
    const result = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-collections?date_from=${from.value}&date_to=${to.value}`)
    if (current === version) data.value = result
  } catch (cause) {
    if (current === version) error.value = cause.message
  } finally {
    if (current === version) loading.value = false
  }
}
function show(period) {
  from.value = period.from
  to.value = period.to
  load()
}
onMounted(load)

function print() {
  if (!printCollectionRegister(data.value, session.activeInstitute, session.user?.username)) error.value = 'Allow pop-ups for this site to print the register.'
}
function excel() {
  const d = data.value
  downloadCsv(`fee-collection-${d.date_from}-to-${d.date_to}.csv`, [
    ['Date', 'Type', 'Number', 'Receipt book no. / receipt', 'Trainee', 'Application number', 'Batch', 'Fee', 'Method', 'Reference', 'Amount', 'Recorded by'],
    ...d.entries.map(row => [formatIst(row.entry_at).slice(0, 10), ENTRY_TYPES[row.entry_type], row.entry_number, row.receipt_book_number, row.full_name, row.application_number, row.batch_code,
      row.heads, codeLabel(row.method), row.reference_number, signed(row), row.recorded_by]),
    [], ...totals.value.map(([label, amount]) => [label, '', '', '', '', '', '', '', '', '', amount]),
  ])
}
</script>

<template>
  <Card>
    <template #title>Collection Register</template>
    <template #content>
      <div class="flex flex-wrap align-items-end gap-3 mb-3">
        <div class="flex flex-column gap-2"><label for="register-from">From</label><DateField v-model="from" input-id="register-from" /></div>
        <div class="flex flex-column gap-2"><label for="register-to">To</label><DateField v-model="to" input-id="register-to" /></div>
        <Button label="Show" icon="pi pi-search" :loading="loading" :disabled="!from || !to" @click="load" />
        <Button v-for="period in periods" :key="period.label" :label="period.label" severity="secondary" text @click="show(period)" />
      </div>
      <Message v-if="error" severity="error" class="error-notice mb-3" :closable="false" role="alert">{{ error }}</Message>
      <LoadingState v-if="loading" />
      <template v-else-if="data">
        <div class="flex flex-wrap align-items-center gap-4 mb-3 p-3 surface-50 border-round">
          <div v-for="[label, amount] in totals" :key="label" class="flex flex-column"><span class="text-color-secondary text-sm">{{ label }}</span><span class="text-xl font-bold">{{ rupee(amount) }}</span></div>
          <div class="flex flex-wrap gap-2 md:ml-auto">
            <Button label="Print" icon="pi pi-print" severity="secondary" @click="print" />
            <Button label="Download for Excel" icon="pi pi-download" severity="secondary" @click="excel" />
          </div>
        </div>
        <p v-if="data.closed_to" class="mt-0 text-sm text-color-secondary">Fee months up to {{ formatIst(data.closed_to) }} are closed.</p>
        <DataTable :value="data.entries" class="mb-4">
          <Column header="Date"><template #body="{ data: row }">{{ formatIst(row.entry_at).slice(0, 10) }}</template></Column>
          <Column header="Entry"><template #body="{ data: row }">{{ ENTRY_TYPES[row.entry_type] }}<div class="text-color-secondary text-sm">{{ row.entry_number }}</div></template></Column>
          <Column header="Trainee"><template #body="{ data: row }">{{ row.full_name }}<div class="text-color-secondary text-sm">{{ row.application_number }}</div></template></Column>
          <Column header="Fee"><template #body="{ data: row }">{{ row.heads || '—' }}</template></Column>
          <Column header="Method"><template #body="{ data: row }">{{ codeLabel(row.method) }}<div class="text-color-secondary text-sm">{{ row.reference_number }}</div></template></Column>
          <Column header="Amount"><template #body="{ data: row }"><span class="white-space-nowrap" :class="row.entry_type === 'PAYMENT' ? '' : 'text-red-700'">{{ rupee(signed(row)) }}</span></template></Column>
          <Column field="recorded_by" header="Recorded by" />
          <template #empty>No money was received or paid back in this period.</template>
        </DataTable>
        <div v-if="data.entries.length" class="grid">
          <div class="col-12 xl:col-7">
            <h3 class="mt-0">By payment method</h3>
            <DataTable :value="data.methods" :paginator="false">
              <Column header="Method"><template #body="{ data: row }">{{ codeLabel(row.method) }}</template></Column>
              <Column header="Received"><template #body="{ data: row }">{{ rupee(row.received) }}</template></Column>
              <Column header="Reversed"><template #body="{ data: row }">{{ rupee(row.reversed) }}</template></Column>
              <Column header="Refunded"><template #body="{ data: row }">{{ rupee(row.refunded) }}</template></Column>
              <Column header="Net"><template #body="{ data: row }">{{ rupee(row.net) }}</template></Column>
            </DataTable>
          </div>
          <div class="col-12 xl:col-5">
            <h3 class="mt-0">Received by fee head</h3>
            <DataTable :value="data.heads" :paginator="false">
              <Column field="head_name" header="Fee head" />
              <Column header="Received"><template #body="{ data: row }">{{ rupee(row.received) }}</template></Column>
            </DataTable>
          </div>
        </div>
      </template>
    </template>
  </Card>
</template>
