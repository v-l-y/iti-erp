<script setup>
import { computed, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { can } from '../lib/session'
import { admissionBlockReason, vacantSeats } from '../lib/seats'
import { sessionLabel } from '../lib/labels'

const props = defineProps({ records: { type: Array, default: () => [] }, loading: Boolean })
const router = useRouter()
const intake = ref(null)
const trade = ref(null)
const first = ref(0)
const search = ref('')
const intakes = computed(() => [...new Map(props.records.map(row => [Number(row.academic_intake_id), {
  value: Number(row.academic_intake_id), label: `${sessionLabel(row.dgt_session)} · ${row.training_pattern_label}`,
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
  <div class="flex flex-column gap-3">
    <div class="grid">
      <div class="col-12 md:col-4 flex flex-column gap-2">
        <span class="text-sm font-medium">Academic Intake</span>
        <Select aria-label="Academic Intake" input-id="seat-intake" v-model="intake" :options="intakes" option-label="label" option-value="value" placeholder="Choose intake" fluid />
      </div>
      <div class="col-12 md:col-4 flex flex-column gap-2">
        <span class="text-sm font-medium">Trade</span>
        <Select aria-label="Trade" input-id="seat-trade" v-model="trade" :options="trades" option-label="label" option-value="value" placeholder="All trades" show-clear fluid />
      </div>
      <div class="col-12 md:col-4 flex flex-column gap-2">
        <label for="seat-search">Search seat availability</label>
        <InputText id="seat-search" v-model="search" type="search" placeholder="Search batch, trade, unit or shift" fluid />
      </div>
    </div>
    <div class="grid" aria-label="Seat totals" aria-live="polite">
      <div v-for="(value, key) in totals" :key="key" class="col-6 lg:col-3">
        <Card class="h-full">
          <template #content>
            <div class="flex flex-column min-w-0">
              <span class="text-color-secondary text-sm">{{ { capacity: 'Batch capacity', filled: 'Approved admissions (seats used)', vacant: 'Vacant seats', pending: 'Pending applications' }[key] }}</span>
              <strong class="text-2xl">{{ value }}</strong>
            </div>
          </template>
        </Card>
      </div>
    </div>
    <Message severity="info" :closable="false">
      Capacity comes from CTS unit strength for the affiliated Trade Unit and active ITSU. Vacancies in closed or inactive batches are shown for reference; pending applications do not reserve seats. A seat stays used by its approved admission even after the trainee withdraws, so seats used can be more than the current trainees. Totals reflect the selected filters and search.
    </Message>
    <DataTable :value="rows" :loading="loading" v-model:first="first" :paginator="rows.length > 25" :rows="25" responsive-layout="scroll">
      <Column field="trade_name" header="Trade" />
      <Column field="unit_number" header="Unit" />
      <Column field="shift_name" header="Shift" />
      <Column field="batch_code" header="Batch" />
      <Column field="seat_capacity" header="Capacity" />
      <Column field="approved_admissions" header="Approved admissions" />
      <Column header="Vacant"><template #body="{ data }">{{ vacantSeats(data) }}</template></Column>
      <Column field="pending_applications" header="Pending" />
      <Column header="Admission">
        <template #body="{ data }">
          <Button v-if="admissionBlockReason(data) === 'Admission closed' && can('admission.manage')" label="Admission closed" icon="pi pi-lock" size="small" severity="secondary" disabled :title="`Admissions closed on ${data.admission_end_date}`" />
          <Tag v-else-if="admissionBlockReason(data)" :value="admissionBlockReason(data)" severity="secondary" />
          <Button v-else-if="can('admission.manage')" label="New Admission" icon="pi pi-plus" size="small" @click="newAdmission(data)" />
          <Tag v-else value="Available" severity="success" />
        </template>
      </Column>
      <template #empty>{{ search.trim() ? 'No matching batches. Clear or change your search.' : 'No batches for this intake and trade. Create a batch from an approved ITSU first.' }}</template>
    </DataTable>
    <span class="text-color-secondary text-sm" aria-live="polite">{{ rows.length }} matching batches</span>
  </div>
</template>
