<script setup>
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { can } from '../lib/session'
import { admissionBlockReason, vacantSeats } from '../lib/seats'

const props = defineProps({ records: { type: Array, default: () => [] }, loading: Boolean })
const router = useRouter()
const intake = ref(null)
const trade = ref(null)
const first = ref(0)
const search = ref('')
const intakes = computed(() => [...new Map(props.records.map(row => [Number(row.academic_intake_id), {
  value: Number(row.academic_intake_id), label: `${row.dgt_session} · ${row.training_pattern_label}`,
}])).values()].sort((a, b) => b.label.localeCompare(a.label)))
const trades = computed(() => [...new Map(props.records.filter(row => !intake.value || Number(row.academic_intake_id) === intake.value).map(row => [Number(row.cts_trade_id), {
  value: Number(row.cts_trade_id), label: row.trade_name,
}])).values()])
watch(intake, () => { trade.value = null })
watch([intake, trade, search], () => { first.value = 0 })
watch(intakes, options => {
  if (!options.some(option => option.value === intake.value)) intake.value = options[0]?.value ?? null
}, { immediate: true })
const rows = computed(() => props.records.filter(row => Number(row.academic_intake_id) === intake.value
  && (!trade.value || Number(row.cts_trade_id) === trade.value)
  && (!search.value.trim() || Object.values(row).some(value => value !== null && value !== undefined
    && String(value).toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase())))))
const totals = computed(() => rows.value.reduce((sum, row) => ({
  capacity: sum.capacity + Number(row.seat_capacity || 0),
  filled: sum.filled + Number(row.approved_admissions || 0),
  vacant: sum.vacant + vacantSeats(row), pending: sum.pending + Number(row.pending_applications || 0),
}), { capacity: 0, filled: 0, vacant: 0, pending: 0 }))
function newAdmission(row) {
  if (!can('admission.manage') || admissionBlockReason(row)) return
  router.push({ path: '/app/admissions', query: { tab: 'application', batch_id: row.id } })
}
</script>

<template>
  <div class="p-3 flex flex-column gap-3">
    <div class="flex flex-wrap gap-3">
      <div class="flex flex-column gap-2"><label id="seat-intake-label" for="seat-intake">Academic Intake</label><Select input-id="seat-intake" aria-labelledby="seat-intake-label" v-model="intake" :options="intakes" option-label="label" option-value="value" placeholder="Choose intake" /></div>
      <div class="flex flex-column gap-2"><label id="seat-trade-label" for="seat-trade">Trade</label><Select input-id="seat-trade" aria-labelledby="seat-trade-label" v-model="trade" :options="trades" option-label="label" option-value="value" placeholder="All trades" show-clear /></div>
      <div class="flex flex-column gap-2"><label for="seat-search">Search seat availability</label><InputText id="seat-search" v-model="search" type="search" placeholder="Search batch, trade, unit or shift" /></div>
    </div>
    <div class="grid" aria-label="Seat totals" aria-live="polite">
      <div v-for="(value, key) in totals" :key="key" class="col-6 md:col-3"><div class="surface-100 border-round p-3"><div>{{ { capacity: 'Batch capacity', filled: 'Approved admissions (seats used)', vacant: 'Vacant seats', pending: 'Pending applications' }[key] }}</div><strong class="text-2xl">{{ value }}</strong></div></div>
    </div>
    <p class="m-0">Capacity comes from CTS unit strength for the affiliated Trade Unit and active ITSU. Vacancies in closed or inactive batches are shown for reference; pending applications do not reserve seats. A seat stays used by its approved admission even after the trainee withdraws, so seats used can be more than the current trainees. Totals reflect the selected filters and search.</p>
    <DataTable :value="rows" :loading="loading" v-model:first="first" :paginator="rows.length > 25" :rows="25" responsive-layout="scroll" class="erp-table">
      <Column field="trade_name" header="Trade" /><Column field="unit_number" header="Unit" /><Column field="shift_name" header="Shift" />
      <Column field="batch_code" header="Batch" /><Column field="seat_capacity" header="Capacity" /><Column field="approved_admissions" header="Approved admissions" />
      <Column header="Vacant"><template #body="{ data }">{{ vacantSeats(data) }}</template></Column>
      <Column field="pending_applications" header="Pending" />
      <Column header="Admission"><template #body="{ data }">
        <Tag v-if="admissionBlockReason(data)" :value="admissionBlockReason(data)" severity="secondary" />
        <Tag v-if="!admissionBlockReason(data) && data.admission_status === 'Closed'" value="Admissions closed: record only admissions dated on or before the closing date" severity="warn" class="mr-2" />
        <Button v-if="!admissionBlockReason(data) && can('admission.manage')" :label="data.admission_status === 'Closed' ? 'Record past admission' : 'New Admission'" :title="data.admission_status === 'Closed' ? 'Late entry of an admission dated on or before the closing date' : undefined" icon="pi pi-plus" size="small" @click="newAdmission(data)" />
        <Tag v-else-if="!admissionBlockReason(data) && data.admission_status !== 'Closed'" value="Available" severity="success" />
      </template></Column>
      <template #empty>{{ search.trim() ? 'No matching batches. Clear or change your search.' : 'No batches for this intake and trade. Create a batch from an approved ITSU first.' }}</template>
    </DataTable>
    <span aria-live="polite">{{ rows.length }} matching batches</span>
  </div>
</template>
