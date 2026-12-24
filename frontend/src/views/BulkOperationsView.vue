<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session, can } from '../lib/session'
import { codeLabel } from '../lib/labels'
import { formatIst, rupee } from '../lib/datetime'
import BulkFeeRows from '../components/BulkFeeRows.vue'
import OldAdmissionImport from '../components/OldAdmissionImport.vue'
import { admissionBlockReason } from '../lib/seats'
import SectionTabs from '../components/SectionTabs.vue'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const activeTab = ref('')
const loading = ref(false)
const error = ref('')
const success = ref('')
const operations = ref([])
const selectedOperation = ref(null)
const operationItems = ref([])
const itemsLoading = ref(false)
const itemsError = ref('')

// Import Admissions
const importKind = ref('new')
const importKinds = [
  { id: 'new', label: 'New Admissions (CSV)' },
  { id: 'old', label: 'Old Admissions (Excel)' },
]
const importForm = ref({ csv_content: '', batch_id: '' })
const importColumns = ref([])
const importFileName = ref('')
const importBatchOptions = ref([])
// As in Old Admissions: only batches that can take a trainee now.
const openBatches = computed(() => importBatchOptions.value.filter(batch => !admissionBlockReason(batch)))
const hiddenBatches = computed(() => importBatchOptions.value.length - openBatches.value.length)
const importLoading = ref(false)
const importResult = ref(null)
const importReady = ref(false)
const importLoadError = ref('')

// Operation History
const historyLoading = ref(false)
const historyError = ref('')
const historyFilters = ref({ type: '', status: '' })

const tabs = [
  { id: 'import', label: 'Import Admissions', permission: 'admission.manage' },
  { id: 'payments', label: 'Batch Payments', permission: 'fees.manage' },
  { id: 'waivers', label: 'Batch Waivers', permission: 'fees.manage' },
  { id: 'refunds', label: 'Batch Refunds', permission: 'fees.manage' },
  { id: 'history', label: 'Operation History', permission: ['admission.view', 'fees.view'] },
]
const canAny = permission => Array.isArray(permission) ? permission.some(can) : can(permission)
// Each tab and row action follows the same permission as its API endpoint.
const visibleTabs = computed(() => tabs.filter(tab => previewMode.value || canAny(tab.permission)))
const canReadOperation = operation => can(operation.operation_type === 'ADMISSION_IMPORT' ? 'admission.view' : 'fees.view')
const canManageOperation = operation => can(operation.operation_type === 'ADMISSION_IMPORT' ? 'admission.manage' : 'fees.manage')
watch(visibleTabs, list => {
  if (!list.some(tab => tab.id === activeTab.value)) activeTab.value = list[0]?.id || ''
}, { immediate: true })
function showHistory() {
  if (visibleTabs.value.some(tab => tab.id === 'history')) activeTab.value = 'history'
}

const historyTypeOptions = [
  { value: 'ADMISSION_IMPORT', label: 'Admission Import' },
  { value: 'PAYMENT_POSTING', label: 'Payment Posting' },
  { value: 'WAIVER_REQUEST', label: 'Waiver Request' },
  { value: 'REFUND_REQUEST', label: 'Refund Request' },
]
const historyStatusOptions = ['PENDING', 'PROCESSING', 'COMPLETED', 'PARTIAL', 'FAILED', 'CANCELLED'].map(value => ({ value, label: codeLabel(value) }))


let operationsVersion = 0
async function loadOperations() {
  if (!session.activeInstitute?.id) return
  const version = ++operationsVersion
  try {
    historyLoading.value = true
    historyError.value = ''
    const params = new URLSearchParams()
    if (historyFilters.value.type) params.set('type', historyFilters.value.type)
    if (historyFilters.value.status) params.set('status', historyFilters.value.status)
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/bulk/operations?${params.toString()}`)
    if (version !== operationsVersion) return
    operations.value = res.data || []
  } catch (e) {
    if (version !== operationsVersion) return
    historyError.value = e.message || 'Failed to load operations'
  } finally {
    if (version === operationsVersion) historyLoading.value = false
  }
}

// The server owns the column list, so the screen and the template always match what the import accepts.
async function loadImport() {
  if (!session.activeInstitute?.id) return
  importReady.value = false
  importLoadError.value = ''
  try {
    const base = `/api/institutes/${session.activeInstitute.id}`
    const [batches, columns] = await Promise.all([apiGet(`${base}/batches`), apiGet(`${base}/bulk/admissions/columns`)])
    importBatchOptions.value = (batches.data || []).filter(b => b.status === 'ACTIVE')
    importColumns.value = columns.data || []
    importReady.value = true
  } catch (e) {
    importLoadError.value = e.message || 'The batches could not be loaded'
  }
}

function downloadTemplate() {
  // The byte order mark makes Excel read and save the file as UTF-8.
  const blob = new Blob(['\ufeff' + importColumns.value.map(column => column.name).join(',') + '\r\n'], { type: 'text/csv;charset=utf-8' })
  const link = document.createElement('a')
  link.href = URL.createObjectURL(blob)
  link.download = 'admission-import-template.csv'
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 1000)
}

async function readImportFile(event) {
  const file = event.target.files?.[0]
  if (!file) return
  importForm.value.csv_content = await file.text()
  importFileName.value = file.name
  event.target.value = ''
}

async function processImport() {
  if (previewMode.value) return
  const id = importResult.value.id
  if (!await processOperation(id)) return
  importResult.value = null
  // Show the processed operation in the unfiltered History list, as processQueued() does.
  historyFilters.value = { type: '', status: '' }
  showHistory()
  if (canAny(['admission.view', 'fees.view'])) await loadOperations()
  if (canReadOperation({ operation_type: 'ADMISSION_IMPORT' })) await loadOperationItems(id)
}

async function loadOperationItems(operationId) {
  try {
    itemsLoading.value = true
    itemsError.value = ''
    selectedOperation.value = operations.value.find(o => o.id === operationId) || null
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operationId}/items`)
    operationItems.value = res.data || []
  } catch (e) {
    itemsError.value = e.message || 'Failed to load operation items'
  } finally {
    itemsLoading.value = false
  }
}

async function submitImport() {
  if (previewMode.value) return
  if (!importForm.value.csv_content.trim()) {
    error.value = 'Choose the CSV file or paste its text.'
    return
  }
  if (!importForm.value.batch_id) {
    error.value = 'Choose the batch.'
    return
  }
  try {
    importLoading.value = true
    error.value = ''
    success.value = ''
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/admissions/import`, {
      csv_content: importForm.value.csv_content,
      batch_id: Number(importForm.value.batch_id),
    })
    importResult.value = res
    success.value = `File accepted: ${res.total_records} trainee(s) read. Press "Save applications" to check and save them.`
    importForm.value = { csv_content: '', batch_id: '' }
    importFileName.value = ''
    if (canAny(['admission.view', 'fees.view'])) await loadOperations()
  } catch (e) {
    error.value = e.message || 'Import failed'
  } finally {
    importLoading.value = false
  }
}

async function processOperation(operationId) {
  if (previewMode.value) return false
  try {
    loading.value = true
    error.value = ''
    success.value = ''
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operationId}/process`, {}, { timeoutMs: 180000 })
    if (res.status === 'FAILED') {
      error.value = `Processing failed for all ${res.failed} row(s). Open the operation to see row errors.`
    } else if (res.failed > 0) {
      success.value = `Processing finished: ${res.successful} succeeded, ${res.failed} failed.`
    } else {
      success.value = `Operation processed successfully (${res.successful} row(s)).`
    }
    if (canAny(['admission.view', 'fees.view'])) await loadOperations()
    if (selectedOperation.value?.id === operationId && canReadOperation(selectedOperation.value)) await loadOperationItems(operationId)
    return res.status !== 'FAILED'
  } catch (e) {
    error.value = e.message || 'Processing failed'
    return false
  } finally {
    loading.value = false
  }
}

// Rows already queued are processed at once, and the result of each row is shown.
async function processQueued(operationId) {
  await processOperation(operationId)
  await showInHistory(operationId)
}

// An old admission file is saved in one step, so only its result is shown.
async function showSavedFile(operationId, count) {
  error.value = ''
  success.value = `All ${count} trainee(s) of the file are saved.`
  await showInHistory(operationId)
}

async function showInHistory(operationId) {
  historyFilters.value = { type: '', status: '' }
  showHistory()
  if (canAny(['admission.view', 'fees.view'])) await loadOperations()
  const operation = operations.value.find(item => item.id === operationId)
  if (operation && canReadOperation(operation)) await loadOperationItems(operationId)
}

async function cancelOperation(operation) {
  if (previewMode.value || !window.confirm(`Cancel ${codeLabel(operation.operation_type)} created ${formatIst(operation.created_at)}? None of its ${operation.total_records} row(s) will be processed.`)) return
  try {
    loading.value = true
    error.value = ''
    success.value = ''
    await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operation.id}/cancel`, {})
    success.value = `${codeLabel(operation.operation_type)} created ${formatIst(operation.created_at)} cancelled. Nothing was posted.`
  } catch (e) {
    error.value = e.message || 'Could not cancel the operation'
  } finally {
    loading.value = false
  }
  if (canAny(['admission.view', 'fees.view'])) await loadOperations()
  if (selectedOperation.value?.id === operation.id && canReadOperation(selectedOperation.value)) await loadOperationItems(operation.id)
}

const RECORD_NUMBERS = ['receipt_number', 'waiver_number', 'refund_number', 'application_number']
const recordNumber = row => RECORD_NUMBERS.map(key => row.result_data?.[key]).find(Boolean) || '—'

onMounted(() => {
  if (canAny(['admission.view', 'fees.view'])) loadOperations()
  if (can('admission.manage')) {
    loadImport()
  }
})
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Bulk Operations</h1>
        <p class="mt-1 mb-0 text-color-secondary">Import admissions, post batch payments, and create bulk waiver/refund requests</p>
      </div>
      <Tag v-if="previewMode" value="Blueprint preview" severity="warn" />
    </div>

    <Message v-if="success" severity="success" :closable="false" role="status">{{ success }}</Message>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>

    <SectionTabs v-model="activeTab" :tabs="visibleTabs" />

    <!-- Import Admissions Tab -->
    <div v-if="activeTab === 'import'" class="flex flex-column gap-3">
      <SectionTabs v-model="importKind" :tabs="importKinds" label="Admissions to import" />
      <OldAdmissionImport v-if="importKind === 'old'" :batches="importBatchOptions" :ready="importReady" :load-error="importLoadError" :disabled="previewMode" :saved="showSavedFile" @reload="loadImport" />
      <Card v-if="importKind === 'new'">
        <template #title>Import Admissions from CSV</template>
        <template #content>
          <p class="mt-0 text-color-secondary">Download the template, fill one trainee per row and upload it. Every row is checked by the same rules as the admission form. Correct rows are saved as pending applications; a row with a mistake is not saved and its reason is shown. Correct those rows and upload only them again.</p>
          <div class="flex flex-wrap gap-2 mb-3">
            <Button label="Download template" icon="pi pi-download" severity="secondary" :disabled="!importColumns.length" @click="downloadTemplate" />
          </div>
          <LoadError v-if="importLoadError" class="mb-3" :message="importLoadError" @retry="loadImport" />
          <details v-if="importReady" class="mb-3">
            <summary class="cursor-pointer font-semibold">Columns and how to fill them ({{ importColumns.length }})</summary>
            <p class="text-color-secondary text-sm">Correspondence address is saved as the permanent address. Bank details, APAAR ID and more qualifications are added later through Edit.</p>
            <DataTable :value="importColumns" scroll-height="320px" :paginator="false">
              <Column field="name" header="Column" />
              <Column field="required" header="Required"><template #body="{ data }">{{ data.required ? 'Yes' : 'As needed' }}</template></Column>
              <Column field="note" header="What to enter" />
            </DataTable>
          </details>
          <div class="flex flex-column gap-3">
            <div class="flex flex-column gap-2">
              <label id="import-batch-label">Batch <span class="text-red-500">*</span></label>
              <Select v-model="importForm.batch_id" aria-labelledby="import-batch-label" :options="openBatches" option-label="batch_code" option-value="id" :placeholder="importReady || importLoadError ? 'Select a batch with open admission' : 'Loading…'" :empty-message="importReady ? (hiddenBatches ? 'No batch has open admission and a free seat.' : 'No active batch yet. Create it on the Batch page.') : importLoadError ? 'The batches could not be loaded.' : 'Loading…'" filter fluid>
                <template #option="{ option }">{{ option.batch_code }} - {{ option.trade_name }} - Unit {{ option.unit_number }} - {{ option.shift_name }} · seats filled {{ option.occupied_seats }}/{{ option.seat_capacity }}</template>
                <template #value="{ value, placeholder }">
                  <span v-if="value">{{ importBatchOptions.find(b => b.id === value)?.batch_code || value }}</span>
                  <span v-else class="text-color-secondary">{{ placeholder }}</span>
                </template>
              </Select>
              <small v-if="importReady && hiddenBatches" class="text-color-secondary">{{ hiddenBatches }} batch(es) not shown: admission is closed or all seats are filled.</small>
            </div>
            <div class="flex flex-column gap-2">
              <label for="import-file">CSV file <span class="text-red-500">*</span></label>
              <input id="import-file" type="file" accept=".csv,text/csv" @change="readImportFile" />
              <small class="text-color-secondary">{{ importFileName ? `Selected: ${importFileName}` : 'In Excel, save as "CSV UTF-8". Format the mobile and Aadhaar columns as Text first.' }}</small>
            </div>
            <div class="flex flex-column gap-2">
              <label for="import-text">Or paste the CSV, with the column names in the first row</label>
              <Textarea id="import-text" v-model="importForm.csv_content" rows="6" class="font-mono" />
            </div>
            <div>
              <Button label="Upload" icon="pi pi-upload" :loading="importLoading" :disabled="previewMode" @click="submitImport" />
            </div>
          </div>
        </template>
      </Card>

      <Card v-if="importKind === 'new' && importResult">
        <template #content>
          <strong>{{ importResult.total_records }} trainee(s) ready to be checked and saved</strong>
          <div class="mt-3">
            <Button label="Save applications" icon="pi pi-check" :loading="loading" :disabled="previewMode" @click="processImport" />
          </div>
        </template>
      </Card>
    </div>

    <!-- One entry list per tab, so a refund is never sent as a waiver. -->
    <BulkFeeRows v-if="activeTab === 'payments'" key="payment" kind="payment" :disabled="previewMode" :process="processQueued" />
    <BulkFeeRows v-if="activeTab === 'waivers'" key="waiver" kind="waiver" :disabled="previewMode" :process="processQueued" />
    <BulkFeeRows v-if="activeTab === 'refunds'" key="refund" kind="refund" :disabled="previewMode" :process="processQueued" />

    <!-- Operation History Tab -->
    <Card v-if="activeTab === 'history'">
      <template #title>Bulk Operation History</template>
      <template #content>
        <div class="grid mb-3">
          <div class="col-12 md:col-6 xl:col-4 flex flex-column gap-2">
            <label>Type</label>
            <Select v-model="historyFilters.type" :options="historyTypeOptions" option-label="label" option-value="value" placeholder="All Types" show-clear fluid @update:model-value="loadOperations" />
          </div>
          <div class="col-12 md:col-6 xl:col-4 flex flex-column gap-2">
            <label>Status</label>
            <Select v-model="historyFilters.status" :options="historyStatusOptions" option-label="label" option-value="value" placeholder="All Statuses" show-clear fluid @update:model-value="loadOperations" />
          </div>
          <div class="col-12 xl:col-4 flex align-items-end">
            <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="historyLoading" @click="loadOperations" />
          </div>
        </div>

        <LoadError v-if="historyError" :message="historyError" @retry="loadOperations" />
        <DataTable v-else :value="operations" :loading="historyLoading" sort-field="created_at" :sort-order="-1">
          <template #empty>{{ historyFilters.type || historyFilters.status ? 'No operation matches the filters.' : 'No bulk operation yet' }}</template>
          <Column field="operation_type" header="Type" :sortable="true" style="width: 180px" />
          <Column field="status" header="Status" :sortable="true" style="width: 130px" />
          <Column field="total_records" header="Total Records" :sortable="true" style="width: 130px" />
          <Column field="processed_records" header="Processed" :sortable="true" style="width: 100px" />
          <Column field="successful_records" header="Successful" :sortable="true" style="width: 100px">
            <template #body="{ data }"><span class="text-green-500 font-semibold">{{ data.successful_records }}</span></template>
          </Column>
          <Column field="failed_records" header="Failed" :sortable="true" style="width: 100px">
            <template #body="{ data }"><span class="text-red-500 font-semibold">{{ data.failed_records }}</span></template>
          </Column>
          <Column field="created_at" header="Created" :sortable="true" style="width: 180px" />
          <Column field="started_at" header="Started" :sortable="true" style="width: 180px" />
          <Column field="completed_at" header="Completed" :sortable="true" style="width: 180px" />
          <Column header="Actions">
            <template #body="{ data }">
              <div class="flex gap-2">
                <Button v-if="canReadOperation(data)" label="View Items" icon="pi pi-eye" size="small" variant="outlined" @click="loadOperationItems(data.id)" />
                <Button v-if="data.status === 'PENDING' && canManageOperation(data)" label="Process" icon="pi pi-play" size="small" :loading="loading" :disabled="previewMode" @click="processOperation(data.id)" />
                <Button v-if="data.status === 'PENDING' && canManageOperation(data)" label="Cancel" icon="pi pi-times" size="small" severity="danger" variant="outlined" :disabled="previewMode || loading" @click="cancelOperation(data)" />
              </div>
            </template>
          </Column>
        </DataTable>

        <div v-if="selectedOperation" class="mt-4 flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">Rows of {{ codeLabel(selectedOperation.operation_type) }} created {{ formatIst(selectedOperation.created_at) }}</h3>
          <LoadingState v-if="itemsLoading" />
          <LoadError v-else-if="itemsError" :message="itemsError" @retry="loadOperationItems(selectedOperation.id)" />
          <DataTable v-else :value="operationItems">
            <Column field="row_number" header="Row" :sortable="true" style="width: 80px" />
            <Column field="status" header="Status" :sortable="true" style="width: 130px" />
            <Column header="Trainee">
              <template #body="{ data }">{{ data.full_name || data.input_data?.full_name || 'Not found' }}<div class="text-color-secondary text-sm">{{ data.application_number || data.input_data?.mobile_number }}</div></template>
            </Column>
            <Column v-if="selectedOperation.operation_type !== 'ADMISSION_IMPORT'" header="Amount">
              <template #body="{ data }">{{ rupee(data.input_data?.amount) }}</template>
            </Column>
            <Column :header="{ PAYMENT_POSTING: 'Receipt number', WAIVER_REQUEST: 'Waiver number', REFUND_REQUEST: 'Refund number' }[selectedOperation.operation_type] || 'Application number'">
              <template #body="{ data }">{{ recordNumber(data) }}</template>
            </Column>
            <Column field="error_message" header="Error" style="width: 300px">
              <template #body="{ data }"><span v-if="data.error_message" class="text-red-500">{{ data.error_message }}</span></template>
            </Column>
            <Column field="processed_at" header="Processed At" :sortable="true" style="width: 180px" />
          </DataTable>
        </div>
      </template>
    </Card>
  </div>
</template>
