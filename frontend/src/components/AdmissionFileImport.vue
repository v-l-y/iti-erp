<script setup>
// New or old admissions from one Excel file, on the same screen: template with trade and batch filled in, check, then
// the whole file is saved. New ones become pending applications; old ones are approved as Provisional or SIDH Verified.
import { computed, ref } from 'vue'
import { apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { admissionBlockReason, vacantSeats } from '../lib/seats'
import { formatIst } from '../lib/datetime'
import { OLD_ADMISSION_COLUMNS, admissionTemplate, readAdmissionFile, tradeText } from '../lib/admissionFile'
import { newAdmissionColumns, submitRow } from '../lib/newAdmissionFile'

const props = defineProps({
  kind: { type: String, required: true }, // new or old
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

const isNew = computed(() => props.kind === 'new')
const withOptional = ref(false) // the columns that the admission form does not require
const optionalCount = newAdmissionColumns(true).length - newAdmissionColumns(false).length
const columns = computed(() => isNew.value ? newAdmissionColumns(withOptional.value) : OLD_ADMISSION_COLUMNS)
// A new admission has too many columns for one table; these are enough to recognise the trainee.
const shownColumns = computed(() => isNew.value
  ? columns.value.filter(column => ['full_name', 'father_guardian_name', 'date_of_birth', 'mobile_number', 'session_code', 'admitted_on'].includes(column.key))
  : columns.value.filter(column => !['trade', 'unit', 'shift'].includes(column.key))) // shown together, in one column
const allowed = computed(() => isNew.value || props.disabled || can('admission.review'))
const tradeOf = code => {
  const batch = props.batches.find(item => item.batch_code.toUpperCase() === String(code || '').toUpperCase())
  return batch ? tradeText(batch) : code || '—'
}
const day = value => formatIst(String(value || '').replace(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/, (_, d, m, y) => `${y}-${m.padStart(2, '0')}-${d.padStart(2, '0')}`)) || '—'

// Each row first passes the admission form's own checks; the server then checks the rows that the form would send.
async function checkNew(items) {
  const rows = items.map(item => ({ ...item, ...submitRow(item, props.batches) }))
  applications.value = rows.flatMap(row => row.application || [])
  if (JSON.stringify(applications.value).length > 1000000) throw new Error('The file holds too much for one upload. Put half of the trainees in a second file.')
  const answers = applications.value.length ? (await send('check', { items: applications.value })).data.rows : []
  for (const { row, error } of answers) rows.find(item => item.row === row).error = error
  const codes = [...new Set(rows.map(row => row.batch_code))]
  return { rows, batches: codes.map(code => {
    const batch = props.batches.find(item => item.batch_code === code)
    return { batch_code: batch?.batch_code || '—', free_seats: batch ? vacantSeats(batch) : 0, good: rows.filter(row => row.batch_code === code && !row.error).length, error: batch ? null : 'No such batch' }
  }) }
}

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
    const seats = chosenRows.value.flatMap(batch => Array(batch.free_seats).fill(batch))
    const link = document.createElement('a')
    link.href = URL.createObjectURL(await admissionTemplate(columns.value, seats, isNew.value ? 'New admissions' : 'Old admissions'))
    link.download = `${props.kind}-admissions.xlsx`
    link.click()
    setTimeout(() => URL.revokeObjectURL(link.href), 1000)
  } catch (cause) {
    error.value = cause.message || 'The template could not be made.'
  }
}

const applications = ref([]) // new admissions as the admission form would send them
const send = (action, data) => apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/${isNew.value ? 'admissions' : 'old-admissions'}/${action}`, data, { timeoutMs: 180000 })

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
    const items = await readAdmissionFile(file.value, isNew.value ? newAdmissionColumns(true) : columns.value, props.batches)
    if (items.length > MAX_ROWS) throw new Error(`The file has ${items.length} trainees; one file holds up to ${MAX_ROWS}.`)
    if (isNew.value) result.value = await checkNew(items)
    else {
      const checked = (await send('check', { items })).data
      result.value = { ...checked, rows: checked.rows.map((row, index) => ({ ...items[index], ...row })) }
    }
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
    const saved = await send('import', isNew.value ? { items: applications.value } : { keep_as: keepAs, items: good.value })
    // Saved from here on: clear the file so it cannot be sent twice.
    result.value = null
    applications.value = []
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
        <template #title><h2 class="m-0 text-xl font-medium">1. Download the Excel Template</h2></template>
        <template #content>
          <p class="mt-0 text-color-secondary">Tick the batches. The template has one row for each free seat, with trade, unit, shift and session code filled in. One file can hold all batches. Write each trainee's own admission date in the file.</p>
          <details class="mb-3">
            <summary class="cursor-pointer font-semibold">Columns and how to fill them ({{ columns.length }})</summary>
            <p v-if="isNew" class="text-color-secondary text-sm">These are the fields of the admission form, and they are required in the same cases. A second qualification is added later through Edit.</p>
            <DataTable :value="columns" data-key="key" scroll-height="320px" :paginator="false" class="mt-2">
              <Column field="header" header="Column" />
              <Column header="Required"><template #body="{ data }">{{ data.required ? 'Yes' : 'As needed' }}</template></Column>
              <Column header="Write It As"><template #body="{ data }">{{ data.format ? data.format.charAt(0).toUpperCase() + data.format.slice(1) : '—' }}</template></Column>
              <Column field="note" header="What to Enter" />
            </DataTable>
          </details>
          <LoadError v-if="loadError" class="mb-3" :message="loadError" @retry="emit('reload')" />
          <DataTable v-else :value="batchRows" :loading="!ready && !disabled" data-key="id">
            <template #empty>{{ hiddenCount ? 'No batch has open admission and a free seat.' : 'No active batch yet. Create it on the Batch page.' }}</template>
            <Column header="Use" style="width: 70px">
              <template #body="{ data }"><Checkbox v-model="chosen" :value="data.id" :aria-label="`Use ${tradeText(data)}, ${data.batch_code}`" /></template>
            </Column>
            <Column field="batch_code" header="Batch" />
            <Column header="Trade"><template #body="{ data }">{{ tradeText(data) }}</template></Column>
            <Column header="Seats Filled"><template #body="{ data }">{{ data.occupied_seats }}/{{ data.seat_capacity }}</template></Column>
          </DataTable>
          <small v-if="ready && hiddenCount" class="block mt-2 text-color-secondary">{{ hiddenCount }} batch(es) not shown: admission is closed or all seats are filled.</small>
          <div v-if="isNew" class="flex align-items-center gap-2 mt-3">
            <Checkbox v-model="withOptional" binary input-id="optional-columns" />
            <label for="optional-columns">Also add the {{ optionalCount }} optional columns of the admission form (email, address, Aadhaar and others)</label>
          </div>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button label="Download template" icon="pi pi-download" severity="secondary" :disabled="Boolean(templateBlocked)" @click="download" />
            <small class="text-color-secondary">{{ templateBlocked || `${seatCount} rows, one for each free seat` }}</small>
          </div>
        </template>
      </Card>

      <Card>
        <template #title><h2 class="m-0 text-xl font-medium">2. Fill and Upload It</h2></template>
        <template #content>
          <ul class="mt-0 pl-3 text-color-secondary line-height-3">
            <li v-if="isNew">Columns marked * are required; Excel shows a blank one in red. The others are needed in the same cases as in the admission form, for example marks when Result Type is Marks.</li>
            <li v-else>Every column is required. A row with a blank cell is stopped; Excel shows that cell in red.</li>
            <li>{{ isNew ? 'Names are' : 'Names, PRN and SRN are' }} in capital letters and email in small letters, as the headings say. Text typed in another letter case is corrected when it is saved.</li>
            <li>Rows you leave blank are ignored. Nothing is saved until you have seen the check below.</li>
          </ul>
          <label for="old-admission-file" class="block mb-2">Filled Excel file (.xlsx) <span class="text-red-700">*</span></label>
          <input id="old-admission-file" ref="fileInput" type="file" accept=".xlsx" :disabled="disabled || checking || saving" @change="choose" />
          <small v-if="fileName" class="block mt-2 text-color-secondary">Uploaded: {{ fileName }}</small>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button label="Upload" icon="pi pi-upload" :loading="checking" :disabled="disabled || saving" @click="upload" />
            <small class="text-color-secondary">The file is only checked now. You save it in the next step.</small>
          </div>
        </template>
      </Card>

      <Card v-if="result">
        <template #title><h2 class="m-0 text-xl font-medium">3. Check and Save</h2></template>
        <template #content>
          <div class="flex flex-wrap gap-2 mb-3">
            <Tag severity="success" :value="`${good.length} correct`" />
            <Tag v-if="stopped.length" severity="danger" :value="`${stopped.length} stopped`" />
          </div>
          <DataTable :value="result.batches" class="mb-3">
            <Column field="batch_code" header="Batch" />
            <Column header="Trade"><template #body="{ data }">{{ tradeOf(data.batch_code) }}</template></Column>
            <Column header="Correct Rows"><template #body="{ data }">{{ data.good }} of {{ data.free_seats }} free seats</template></Column>
            <Column header="Fees">
              <template #body="{ data }">
                <span v-if="data.error" class="text-red-700">{{ data.error }}</span>
                <span v-else-if="isNew">After the Principal approves</span>
                <span v-else-if="!data.good">—</span>
                <span v-else-if="data.without_fee_structure">No fee structure for this trade and session ({{ data.without_fee_structure }} trainee(s)). They are saved; open their fee accounts after adding it in Fees.</span>
                <span v-else>Fee accounts open on saving</span>
              </template>
            </Column>
          </DataTable>
          <DataTable :value="shownRows" data-key="row">
            <Column field="row" header="Excel Row" style="width: 100px" />
            <Column header="Result" style="min-width: 220px">
              <template #body="{ data }"><span v-if="data.error" class="text-red-700">{{ data.error }}</span><Tag v-else severity="success" value="OK" /></template>
            </Column>
            <Column header="Trade" style="min-width: 200px"><template #body="{ data }">{{ tradeOf(data.batch_code) }}</template></Column>
            <Column v-for="column in shownColumns" :key="column.key" :field="column.key" :header="column.header">
              <template v-if="column.format === 'DD/MM/YYYY'" #body="{ data }">{{ day(data[column.key]) }}</template>
              <template v-else #body="{ data }">{{ (column.format === 'CAPITAL LETTERS' ? data[column.key]?.toUpperCase() : data[column.key]) || '—' }}</template>
            </Column>
          </DataTable>
          <div class="flex flex-wrap align-items-center gap-3 mt-3">
            <Button :label="`Save ${good.length} trainee(s)`" icon="pi pi-check" :disabled="disabled || !good.length || Boolean(stopped.length)" @click="asking = true" />
            <small class="text-color-secondary">{{ stopped.length ? 'Nothing is saved until every row is correct. Correct the stopped rows and upload the file again.' : 'All trainees are saved together: if there is any error, none is saved. ' + (isNew ? 'The Principal approves them later.' : 'You choose Provisional or SIDH Verified next.') }}</small>
          </div>
        </template>
      </Card>

      <Dialog v-if="isNew" v-model:visible="asking" header="Save These Applications?" size="small" :closable="!saving">
        <p class="my-0">All {{ good.length }} trainee(s) are saved together as pending applications. The Principal approves each one under Admission.</p>
        <template #footer>
          <Button label="Back" severity="secondary" :disabled="saving" @click="asking = false" />
          <Button label="Save applications" icon="pi pi-check" :loading="saving" :disabled="disabled" @click="save()" />
        </template>
      </Dialog>
      <Dialog v-else v-model:visible="asking" header="How Should These Trainees Be Kept?" :closable="!saving">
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
