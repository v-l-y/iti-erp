<script setup>
import { computed, ref, watch } from 'vue'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'

// NCVT MIS layout: "Dynamic Seat Matrix Details" (ITSUs open for this intake) and "Affiliated ITSU Details" (all).
const props = defineProps({ records: { type: Array, default: () => [] }, loading: Boolean })
const intake = ref(null)
const rows = ref([])
const busy = ref(false)
const error = ref('')
const intakes = computed(() => props.records.map(row => ({
  value: Number(row.id), label: `${row.dgt_session} · ${row.training_pattern_label}`, status: row.status, session: Number(row.dgt_session),
})))
watch(intakes, options => {
  if (options.some(option => option.value === intake.value)) return
  // Default: the latest session that has an active intake, else the latest listed.
  intake.value = (options.find(option => option.status === 'ACTIVE') || options[0])?.value ?? null
}, { immediate: true })
async function load(id) {
  rows.value = []
  error.value = ''
  const institute = session.activeInstitute?.id
  if (!id || !institute) return
  busy.value = true
  try {
    const data = await apiGet(`/api/institutes/${institute}/batches/seat-matrix?academic_intake_id=${id}`)
    if (intake.value === id) rows.value = data.data || []
  } catch (failure) {
    if (intake.value === id) error.value = failure.message || 'Seat matrix could not be loaded.'
  } finally {
    if (intake.value === id) busy.value = false
  }
}
// Reload on intake change and on the screen's Refresh (which reloads the intake list).
watch([intake, () => props.records], () => load(intake.value), { immediate: true })
const available = computed(() => rows.value.filter(row => row.availability_status === 'Available'))
const totalSeats = computed(() => available.value.reduce((sum, row) => sum + row.seats, 0))
</script>

<template>
  <div class="p-3 flex flex-column gap-3">
    <div class="flex flex-column gap-2" style="max-width: 360px"><label id="matrix-intake-label" for="matrix-intake">Academic Intake</label><Select input-id="matrix-intake" aria-labelledby="matrix-intake-label" v-model="intake" :options="intakes" option-label="label" option-value="value" placeholder="Choose intake" :loading="loading" /></div>
    <p v-if="error" role="alert" class="m-0 p-3 border-round surface-100 text-red-700">{{ error }}</p>
    <p class="m-0">Laid out like the NCVT MIS seat matrix. An ITSU is <strong>Consumed</strong> when a batch of an earlier intake still trains on it at this intake's training start (for example a 2-year batch in its second year); otherwise it is <strong>Available</strong>. Only affiliated, active units whose trade duration and shift suit the intake are listed. Instructor names are kept in the ITSU register.</p>
    <h3 class="m-0">Dynamic Seat Matrix Details</h3>
    <DataTable :value="available" :loading="busy" responsive-layout="scroll" class="erp-table" aria-label="Dynamic Seat Matrix Details">
      <Column field="trade_name" header="Trade" /><Column field="shift" header="Shift" /><Column field="unit" header="Unit" />
      <Column field="duration" header="Trade Duration" />
      <Column header="Instructor Name"><template #body="{ data }">{{ data.instructor_name || 'Not recorded' }}</template></Column>
      <Column field="seats" header="Total Seats" />
      <template #empty>No ITSU is available for this intake.</template>
    </DataTable>
    <span aria-live="polite">{{ available.length }} available ITSU · {{ totalSeats }} seats</span>
    <h3 class="m-0">Affiliated ITSU Details</h3>
    <DataTable :value="rows" :loading="busy" responsive-layout="scroll" class="erp-table" aria-label="Affiliated ITSU Details">
      <Column header="Trade Code"><template #body="{ data }">{{ data.trade_code || '—' }}</template></Column>
      <Column field="trade_name" header="Trade Name" /><Column field="duration" header="Duration" />
      <Column field="shift" header="Shift" /><Column field="unit" header="Unit" /><Column field="seats" header="Seats Count" />
      <Column field="seats_filled_previous" header="Seats filled (Previous Session)" />
      <Column field="seats_filled_current" header="Seats filled (Current Session)" />
      <Column header="Vacant Seats"><template #body="{ data }">{{ data.vacant_seats ?? 'N/A' }}</template></Column>
      <Column field="dst_status" header="DST Status" />
      <Column header="Availability Status"><template #body="{ data }"><Tag :value="data.availability_status" :severity="data.availability_status === 'Available' ? 'success' : 'secondary'" :title="data.occupying_batch_code ? `Batch ${data.occupying_batch_code}` : undefined" /></template></Column>
      <template #empty>No affiliated ITSU suits this intake. Register ITSUs for affiliated trade units first.</template>
    </DataTable>
  </div>
</template>
