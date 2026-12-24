<script setup>
// Old admissions from one Excel file: template with the batch filled in, check, then Provisional or SIDH Verified.
import { computed, ref } from 'vue'
import DateField from './DateField.vue'
import { apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { admissionBlockReason, todayInIndia, vacantSeats } from '../lib/seats'
import { pickerDate } from '../lib/datetime'
import { OLD_ADMISSION_COLUMNS, oldAdmissionTemplate, readOldAdmissions } from '../lib/oldAdmissionFile'

const props = defineProps({
  batches: { type: Array, required: true },
  ready: Boolean,
  loadError: { type: String, default: '' },
  disabled: Boolean,
  process: { type: Function, required: true }, // (operationId) => saves the queued rows and shows the result
})
const emit = defineEmits(['reload'])

const MAX_ROWS = 500
const chosen = ref({}) // batch id => admission date to fill in, '' to leave it to the file
const error = ref('')
const fileName = ref('')
const checking = ref(false)
const saving = ref(false)
const result = ref(null)
const asking = ref(false)

const allowed = computed(() => props.disabled || can('admission.review'))
const batchRows = computed(() => props.batches.map(batch => ({ ...batch, free_seats: vacantSeats(batch), blocked: admissionBlockReason(batch) })))
const chosenRows = computed(() => batchRows.value.filter(batch => batch.id in chosen.value))
const seatCount = computed(() => chosenRows.value.reduce((sum, batch) => sum + batch.free_seats, 0))
const templateBlocked = computed(() => {
  if (!chosenRows.value.length) return 'Tick at least one batch.'
  return seatCount.value > MAX_ROWS ? `One file holds up to ${MAX_ROWS} trainees; these batches have ${seatCount.value} free seats. Tick fewer batches.` : ''
})
const lastDate = batch => pickerDate([todayInIndia(), String(batch.admission_end_date || '9999-12-31').slice(0, 10)].sort()[0])

function toggle(batch, on) {
  const next = { ...chosen.value }
  if (on) next[batch.id] = ''
  else delete next[batch.id]
  chosen.value = next
}

async function download() {
  error.value = ''
  try {
    const seats = chosenRows.value.flatMap(batch => Array.from({ length: batch.free_seats }, () => ({
      batch_code: batch.batch_code,
      admitted_on: chosen.value[batch.id].split('-').reverse().join('/'),
    })))
    const link = document.createElement('a')
    link.href = URL.createObjectURL(await oldAdmissionTemplate(seats))
    link.download = 'old-admissions.xlsx'
    link.click()
    setTimeout(() => URL.revokeObjectURL(link.href), 1000)
  } catch (cause) {
    error.value = cause.message || 'The template could not be made.'
  }
}

const send = (action, body) => apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/old-admissions/${action}`, body, { timeoutMs: 60000 })

async function upload(event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  if (!file || props.disabled) return
  error.value = ''
  result.value = null
  fileName.value = file.name
  checking.value = true
  try {
    const items = await readOldAdmissions(file)
    if (items.length > MAX_ROWS) throw new Error(`The file has ${items.length} trainees; one file holds up to ${MAX_ROWS}.`)
    result.value = (await send('check', { items })).data
  } catch (cause) {
    error.value = cause.message || 'The file could not be read.'
  } finally {
    checking.value = false
  }
}

const good = computed(() => (result.value?.rows || []).filter(row => !row.error))
const stopped = computed(() => (result.value?.rows || []).filter(row => row.error))
const withNumbers = computed(() => good.value.filter(row => row.prn && row.state_registration_number).length)
// Stopped rows first: they are the ones that need work.
const shownRows = computed(() => [...stopped.value, ...good.value])

async function save(keepAs) {
  if (props.disabled || saving.value) return
  saving.value = true
  error.value = ''
  try {
    const queued = await send('import', { keep_as: keepAs, items: good.value })
    // Queued on the server from here on: clear the file so it cannot be sent twice.
    result.value = null
    fileName.value = ''
    asking.value = false
    await props.process(queued.id)
    emit('reload')
  } catch (cause) {
    asking.value = false
    error.value = cause.message || 'The trainees could not be saved.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <Message v-if="!allowed" severity="info" :closable="false">Only the Principal can enter old admissions, because the whole file is approved at once.</Message>
    <template v-else>
      <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      <Card>
        <template #title>1. Download the Excel Template</template>
        <template #content>
          <p class="mt-0 text-color-secondary">Tick the batches. The template has one row for each free seat, with the batch filled in. One file can hold all batches. Write each trainee's own admission date in the file. If most of a batch joined on one day, give that date here and it is filled in; you can still change it for any trainee.</p>
          <LoadError v-if="loadError" class="mb-3" :message="loadError" @retry="emit('reload')" />
          <DataTable v-else :value="batchRows" :loading="!ready && !disabled" data-key="id">
            <template #empty>No active batch yet. Create it on the Batch page.</template>
            <Column header="Use" style="width: 70px">
              <template #body="{ data }"><Checkbox binary :model-value="data.id in chosen" :disabled="Boolean(data.blocked)" :aria-label="`Use ${data.batch_code}`" @update:model-value="toggle(data, $event)" /></template>
            </Column>
            <Column field="batch_code" header="Batch" />
            <Column header="Trade"><template #body="{ data }">{{ data.trade_name }} · Unit {{ data.unit_number }} · {{ data.shift_name }}</template></Column>
            <Column header="Free Seats"><template #body="{ data }">{{ data.free_seats }}</template></Column>
            <Column header="Admission Date (Optional)" style="width: 220px">
              <template #body="{ data }">
                <span v-if="data.blocked" class="text-color-secondary">{{ data.blocked }}</span>
                <DateField v-else-if="data.id in chosen" v-model="chosen[data.id]" :max-date="lastDate(data)" :aria-label="`Admission date of ${data.batch_code}`" fluid />
                <span v-else class="text-color-secondary">Tick the batch first</span>
              </template>
            </Column>
          </DataTable>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button label="Download template" icon="pi pi-download" severity="secondary" :disabled="Boolean(templateBlocked)" @click="download" />
            <small class="text-color-secondary">{{ templateBlocked || `${seatCount} rows, one for each free seat` }}</small>
          </div>
        </template>
      </Card>

      <Card>
        <template #title>2. Fill and Upload It</template>
        <template #content>
          <ul class="mt-0 pl-3 text-color-secondary line-height-3">
            <li>Student Name, Father Name, Mobile 1 and Admission Date (DD/MM/YYYY) are required. Mobile 2, Email, PRN and SRN may stay blank and be added later.</li>
            <li>Type in any letter case. Names, PRN and SRN are saved in capital letters and email in small letters.</li>
            <li>Rows you leave blank are ignored. Nothing is saved until you have seen the check below.</li>
          </ul>
          <label for="old-admission-file" class="block mb-2">Filled Excel file (.xlsx)</label>
          <input id="old-admission-file" type="file" accept=".xlsx" :disabled="disabled || checking || saving" @change="upload" />
          <small v-if="fileName" class="block mt-2 text-color-secondary">Selected: {{ fileName }}</small>
          <LoadingState v-if="checking" />
        </template>
      </Card>

      <Card v-if="result">
        <template #title>3. Check and Save</template>
        <template #content>
          <div class="flex flex-wrap gap-2 mb-3">
            <Tag severity="success" :value="`${good.length} can be saved`" />
            <Tag v-if="stopped.length" severity="danger" :value="`${stopped.length} stopped`" />
            <Tag severity="info" :value="`${withNumbers} with both PRN and SRN`" />
          </div>
          <DataTable :value="result.batches" class="mb-3">
            <Column field="batch_code" header="Batch" />
            <Column header="Can Be Saved"><template #body="{ data }">{{ data.good }} of {{ data.free_seats }} free seats</template></Column>
            <Column header="Fees">
              <template #body="{ data }">
                <span v-if="data.error" class="text-red-500">{{ data.error }}</span>
                <span v-else-if="!data.good">—</span>
                <span v-else-if="data.without_fee_structure">No fee structure for the admission date of {{ data.without_fee_structure }} trainee(s). They are saved; open their fee accounts after adding it in Fees.</span>
                <span v-else>Fee accounts open on saving</span>
              </template>
            </Column>
          </DataTable>
          <DataTable :value="shownRows" data-key="row">
            <Column field="row" header="Excel Row" style="width: 100px" />
            <Column header="Result" style="min-width: 220px">
              <template #body="{ data }"><span v-if="data.error" class="text-red-500">{{ data.error }}</span><Tag v-else severity="success" value="OK" /></template>
            </Column>
            <Column v-for="column in OLD_ADMISSION_COLUMNS" :key="column.key" :field="column.key" :header="column.header">
              <template v-if="column.key === 'admitted_on'" #body="{ data }">{{ (data.admitted_on || '—').split('-').reverse().join('/') }}</template>
              <template v-else #body="{ data }">{{ data[column.key] || '—' }}</template>
            </Column>
          </DataTable>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button :label="`Save ${good.length} trainee(s)`" icon="pi pi-check" :disabled="disabled || !good.length" @click="asking = true" />
            <small class="text-color-secondary">{{ !good.length ? 'No row can be saved. Correct the file and upload it again.' : stopped.length ? 'Stopped rows are not saved. Correct them and upload the file again; trainees already saved are not entered twice.' : 'You choose Provisional or SIDH Verified next.' }}</small>
          </div>
        </template>
      </Card>

      <Dialog v-model:visible="asking" header="How Should These Trainees Be Kept?" :closable="!saving">
        <p class="mt-0">The answer applies to all {{ good.length }} trainee(s). They are approved in your name and their seats are filled.</p>
        <div class="flex flex-column gap-3">
          <div class="surface-border border-1 border-round p-3">
            <strong>Enrolled (Provisional)</strong>
            <p class="mt-1 mb-3 text-color-secondary">Fees can start now. Exam and certificate open after SIDH verification is recorded.</p>
            <Button label="Keep as Enrolled (Provisional)" severity="secondary" :loading="saving" :disabled="disabled" @click="save('PROVISIONAL')" />
          </div>
          <div class="surface-border border-1 border-round p-3">
            <strong>SIDH Verified</strong>
            <p class="mt-1 mb-3 text-color-secondary">
              {{ withNumbers ? `${withNumbers} trainee(s) with both PRN and SRN become SIDH Verified and active. This cannot be undone.` : 'No row has both PRN and SRN, so none can be SIDH Verified yet.' }}
              <template v-if="withNumbers && withNumbers < good.length"> The other {{ good.length - withNumbers }} trainee(s) stay Provisional until the numbers are recorded.</template>
            </p>
            <Button label="Keep as SIDH Verified" :loading="saving" :disabled="disabled || !withNumbers" @click="save('SIDH_VERIFIED')" />
          </div>
        </div>
      </Dialog>
    </template>
  </div>
</template>
