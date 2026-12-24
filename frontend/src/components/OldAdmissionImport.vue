<script setup>
// Old admissions from one Excel file: template with the batch filled in, check, then Provisional or SIDH Verified.
import { computed, ref } from 'vue'
import { apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { admissionBlockReason, vacantSeats } from '../lib/seats'
import { OLD_ADMISSION_COLUMNS, oldAdmissionTemplate, readOldAdmissions } from '../lib/oldAdmissionFile'

const props = defineProps({
  batches: { type: Array, required: true },
  ready: Boolean,
  loadError: { type: String, default: '' },
  disabled: Boolean,
  saved: { type: Function, required: true }, // (operationId, count) => shows the saved file in the history
})
const emit = defineEmits(['reload'])

const MAX_ROWS = 500
const chosen = ref([]) // ids of the ticked batches
const error = ref('')
const fileInput = ref(null)
const file = ref(null) // chosen, not uploaded yet
const fileName = ref('')
const checking = ref(false)
const saving = ref(false)
const result = ref(null)
const asking = ref(false)

const allowed = computed(() => props.disabled || can('admission.review'))
// Only batches that can take a trainee now: admission open and a seat free.
const batchRows = computed(() => props.batches.filter(batch => !admissionBlockReason(batch)).map(batch => ({ ...batch, free_seats: vacantSeats(batch) })))
const hiddenCount = computed(() => props.batches.length - batchRows.value.length)
const chosenRows = computed(() => batchRows.value.filter(batch => chosen.value.includes(batch.id)))
const seatCount = computed(() => chosenRows.value.reduce((sum, batch) => sum + batch.free_seats, 0))
const templateBlocked = computed(() => {
  if (!chosenRows.value.length) return 'Tick at least one batch.'
  return seatCount.value > MAX_ROWS ? `One file holds up to ${MAX_ROWS} trainees; these batches have ${seatCount.value} free seats. Tick fewer batches.` : ''
})

async function download() {
  error.value = ''
  try {
    const batchCodes = chosenRows.value.flatMap(batch => Array(batch.free_seats).fill(batch.batch_code))
    const link = document.createElement('a')
    link.href = URL.createObjectURL(await oldAdmissionTemplate(batchCodes))
    link.download = 'old-admissions.xlsx'
    link.click()
    setTimeout(() => URL.revokeObjectURL(link.href), 1000)
  } catch (cause) {
    error.value = cause.message || 'The template could not be made.'
  }
}

const send = (action, body) => apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/old-admissions/${action}`, body, { timeoutMs: 180000 })

function choose(event) {
  file.value = event.target.files?.[0] || null
  error.value = ''
  result.value = null
  fileName.value = ''
}

async function upload() {
  if (props.disabled || checking.value) return
  if (!file.value) {
    error.value = 'Choose the filled Excel file.'
    return
  }
  error.value = ''
  result.value = null
  checking.value = true
  try {
    const items = await readOldAdmissions(file.value)
    if (items.length > MAX_ROWS) throw new Error(`The file has ${items.length} trainees; one file holds up to ${MAX_ROWS}.`)
    result.value = (await send('check', { items })).data
    fileName.value = file.value.name
  } catch (cause) {
    // The browser refuses a chosen file that was saved again in Excel since.
    error.value = cause.name === 'NotReadableError' ? 'The file was changed after you chose it. Choose it again and upload.' : cause.message || 'The file could not be read.'
  } finally {
    // A corrected file is chosen again, also when its name is the same.
    file.value = null
    if (fileInput.value) fileInput.value.value = ''
    checking.value = false
  }
}

const good = computed(() => (result.value?.rows || []).filter(row => !row.error))
const stopped = computed(() => (result.value?.rows || []).filter(row => row.error))
// Stopped rows first: they are the ones that need work.
const shownRows = computed(() => [...stopped.value, ...good.value])

async function save(keepAs) {
  if (props.disabled || saving.value || stopped.value.length) return
  saving.value = true
  error.value = ''
  try {
    const saved = await send('import', { keep_as: keepAs, items: good.value })
    // Saved from here on: clear the file so it cannot be sent twice.
    result.value = null
    fileName.value = ''
    asking.value = false
    await props.saved(saved.id, saved.successful)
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
          <p class="mt-0 text-color-secondary">Tick the batches. The template has one row for each free seat, with the batch filled in. One file can hold all batches. Write each trainee's own admission date in the file.</p>
          <details class="mb-3">
            <summary class="cursor-pointer font-semibold">Columns and how to fill them ({{ OLD_ADMISSION_COLUMNS.length }})</summary>
            <DataTable :value="OLD_ADMISSION_COLUMNS" data-key="key" :paginator="false" class="mt-2">
              <Column field="header" header="Column" />
              <Column header="Required"><template #body>Yes</template></Column>
              <Column header="Write It As"><template #body="{ data }">{{ data.format.charAt(0).toUpperCase() + data.format.slice(1) }}</template></Column>
              <Column field="note" header="What to Enter" />
            </DataTable>
          </details>
          <LoadError v-if="loadError" class="mb-3" :message="loadError" @retry="emit('reload')" />
          <DataTable v-else :value="batchRows" :loading="!ready && !disabled" data-key="id">
            <template #empty>{{ hiddenCount ? 'No batch has open admission and a free seat.' : 'No active batch yet. Create it on the Batch page.' }}</template>
            <Column header="Use" style="width: 70px">
              <template #body="{ data }"><Checkbox v-model="chosen" :value="data.id" :aria-label="`Use ${data.batch_code}`" /></template>
            </Column>
            <Column field="batch_code" header="Batch" />
            <Column header="Trade"><template #body="{ data }">{{ data.trade_name }} · Unit {{ data.unit_number }} · {{ data.shift_name }}</template></Column>
            <Column header="Seats Filled"><template #body="{ data }">{{ data.occupied_seats }}/{{ data.seat_capacity }}</template></Column>
          </DataTable>
          <small v-if="ready && hiddenCount" class="block mt-2 text-color-secondary">{{ hiddenCount }} batch(es) not shown: admission is closed or all seats are filled.</small>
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
            <li>Every column is required. A row with a blank cell is stopped; Excel shows that cell in red.</li>
            <li>Names, PRN and SRN are in capital letters and email in small letters, as the headings say. Text typed in another letter case is corrected when it is saved.</li>
            <li>Rows you leave blank are ignored. Nothing is saved until you have seen the check below.</li>
          </ul>
          <label for="old-admission-file" class="block mb-2">Filled Excel file (.xlsx) <span class="text-red-500">*</span></label>
          <input id="old-admission-file" ref="fileInput" type="file" accept=".xlsx" :disabled="disabled || checking || saving" @change="choose" />
          <small v-if="fileName" class="block mt-2 text-color-secondary">Uploaded: {{ fileName }}</small>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button label="Upload" icon="pi pi-upload" :loading="checking" :disabled="disabled || saving" @click="upload" />
            <small class="text-color-secondary">The file is only checked now. You save it in the next step.</small>
          </div>
        </template>
      </Card>

      <Card v-if="result">
        <template #title>3. Check and Save</template>
        <template #content>
          <div class="flex flex-wrap gap-2 mb-3">
            <Tag severity="success" :value="`${good.length} correct`" />
            <Tag v-if="stopped.length" severity="danger" :value="`${stopped.length} stopped`" />
          </div>
          <DataTable :value="result.batches" class="mb-3">
            <Column field="batch_code" header="Batch" />
            <Column header="Correct Rows"><template #body="{ data }">{{ data.good }} of {{ data.free_seats }} free seats</template></Column>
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
            <Button :label="`Save ${good.length} trainee(s)`" icon="pi pi-check" :disabled="disabled || !good.length || Boolean(stopped.length)" @click="asking = true" />
            <small class="text-color-secondary">{{ stopped.length ? 'Nothing is saved until every row is correct. Correct the stopped rows and upload the file again.' : 'All trainees are saved together: if there is any error, none is saved. You choose Provisional or SIDH Verified next.' }}</small>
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
            <p class="mt-1 mb-3 text-color-secondary">The trainees become SIDH Verified and active. This cannot be undone.</p>
            <Button label="Keep as SIDH Verified" :loading="saving" :disabled="disabled" @click="save('SIDH_VERIFIED')" />
          </div>
        </div>
      </Dialog>
    </template>
  </div>
</template>
