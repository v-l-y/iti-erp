<script setup>
import { onMounted, ref, computed, watch, nextTick } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session, can } from '../lib/session'
import { codeLabel, statusSeverity } from '../lib/labels'
import { formatIst, rupee } from '../lib/datetime'
import BulkFeeRows from '../components/BulkFeeRows.vue'
import AdmissionFileImport from '../components/AdmissionFileImport.vue'
import SectionTabs from '../components/SectionTabs.vue'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const activeTab = ref('')
const processingId = ref(null)
const itemsPanel = ref(null)
const error = ref('')
const success = ref('')
const operations = ref([])
const selectedOperation = ref(null)
const operationItems = ref([])
const itemsLoading = ref(false)
const itemsError = ref('')
// The operation whose cancellation is waiting for a yes in the branded dialog.
const cancelTarget = ref(null)
const cancelling = ref(false)
const cancelError = ref('')

// Import Admissions
const importKind = ref('new')
const importKinds = [
  { id: 'new', label: 'New Admissions (Excel)' },
  { id: 'old', label: 'Old Admissions (Excel)' },
]
const importBatchOptions = ref([])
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
function selectTab(tab) {
  activeTab.value = tab
  if (String(route.query.tab || '') !== tab) router.replace({ query: { ...route.query, tab } })
}
// The open tab lives in the URL, like Examination and the student portal, so refresh/deep links keep it.
function syncTabFromRoute() {
  const list = visibleTabs.value
  const requested = String(route.query.tab || '')
  if (list.some(tab => tab.id === requested)) { activeTab.value = requested; return }
  const fallback = list.some(tab => tab.id === activeTab.value) ? activeTab.value : (list[0]?.id || '')
  activeTab.value = fallback
  if (fallback && requested !== fallback) router.replace({ query: { ...route.query, tab: fallback } })
}
// Use the tab ids, not the computed array: a session refresh makes a new array with the same tabs,
// which would replace the URL again and again while the router guard waits for that refresh.
watch([() => visibleTabs.value.map(tab => tab.id).join(','), () => route.query.tab], syncTabFromRoute, { immediate: true })
function showHistory() {
  if (visibleTabs.value.some(tab => tab.id === 'history')) selectTab('history')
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

async function loadImport() {
  if (!session.activeInstitute?.id) return
  importReady.value = false
  importLoadError.value = ''
  try {
    const batches = await apiGet(`/api/institutes/${session.activeInstitute.id}/batches`)
    importBatchOptions.value = (batches.data || []).filter(b => b.status === 'ACTIVE')
    importReady.value = true
  } catch (e) {
    importLoadError.value = e.message || 'The batches could not be loaded'
  }
}

async function loadOperationItems(operationId) {
  try {
    itemsLoading.value = true
    itemsError.value = ''
    selectedOperation.value = operations.value.find(o => o.id === operationId) || null
    await nextTick()
    itemsPanel.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
    itemsPanel.value?.focus({ preventScroll: true })
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operationId}/items`)
    operationItems.value = res.data || []
  } catch (e) {
    itemsError.value = e.message || 'Failed to load operation items'
  } finally {
    itemsLoading.value = false
  }
}

async function processOperation(operationId) {
  if (previewMode.value || processingId.value !== null) return false
  try {
    processingId.value = operationId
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
    processingId.value = null
  }
}

// Rows already queued are processed at once, and the result of each row is shown.
async function processQueued(operationId) {
  await processOperation(operationId)
  await showInHistory(operationId)
}

// An admission file is saved in one step, so only its result is shown.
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

function askCancel(operation) {
  if (previewMode.value || cancelling.value) return
  cancelError.value = ''
  cancelTarget.value = operation
}
const cancelText = computed(() => cancelTarget.value
  ? `Cancel ${codeLabel(cancelTarget.value.operation_type)} created ${formatIst(cancelTarget.value.created_at)}? None of its ${cancelTarget.value.total_records} row(s) will be processed.`
  : '')
function closeCancel() {
  if (cancelling.value) return
  cancelTarget.value = null
  cancelError.value = ''
}
async function confirmCancelOperation() {
  const operation = cancelTarget.value
  if (!operation || cancelling.value) return
  let cancelled = false
  try {
    cancelling.value = true
    error.value = ''
    success.value = ''
    await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operation.id}/cancel`, {})
    success.value = `${codeLabel(operation.operation_type)} created ${formatIst(operation.created_at)} cancelled. Nothing was posted.`
    cancelTarget.value = null
    cancelled = true
  } catch (e) {
    cancelError.value = e.message || 'Could not cancel the operation'
  } finally {
    cancelling.value = false
  }
  if (!cancelled) return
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

    <SectionTabs :model-value="activeTab" :tabs="visibleTabs" label="Bulk operations sections" @update:model-value="selectTab" />

    <!-- Import Admissions Tab -->
    <div v-if="activeTab === 'import'" class="flex flex-column gap-3">
      <SectionTabs v-model="importKind" :tabs="importKinds" label="Admissions to import" />
      <AdmissionFileImport :key="importKind" :kind="importKind" :batches="importBatchOptions" :ready="importReady" :load-error="importLoadError" :disabled="previewMode" :saved="showSavedFile" @reload="loadImport" />
    </div>

    <!-- One entry list per tab, so a refund is never sent as a waiver. -->
    <BulkFeeRows v-if="activeTab === 'payments'" key="payment" kind="payment" :disabled="previewMode" :process="processQueued" />
    <BulkFeeRows v-if="activeTab === 'waivers'" key="waiver" kind="waiver" :disabled="previewMode" :process="processQueued" />
    <BulkFeeRows v-if="activeTab === 'refunds'" key="refund" kind="refund" :disabled="previewMode" :process="processQueued" />

    <!-- Operation History Tab -->
    <Card v-if="activeTab === 'history'">
      <template #title><h2 class="m-0 text-xl font-medium">Bulk Operation History</h2></template>
      <template #content>
        <div class="grid mb-3">
          <div class="col-12 md:col-6 xl:col-4 flex flex-column gap-2">
            <label id="bulk-history-type-label">Type</label>
            <Select aria-labelledby="bulk-history-type-label" v-model="historyFilters.type" :options="historyTypeOptions" option-label="label" option-value="value" placeholder="All Types" show-clear fluid @update:model-value="loadOperations" />
          </div>
          <div class="col-12 md:col-6 xl:col-4 flex flex-column gap-2">
            <label id="bulk-history-status-label">Status</label>
            <Select aria-labelledby="bulk-history-status-label" v-model="historyFilters.status" :options="historyStatusOptions" option-label="label" option-value="value" placeholder="All Statuses" show-clear fluid @update:model-value="loadOperations" />
          </div>
          <div class="col-12 xl:col-4 flex align-items-end">
            <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="historyLoading" @click="loadOperations" />
          </div>
        </div>

        <LoadError v-if="historyError" :message="historyError" @retry="loadOperations" />
        <DataTable v-else :value="operations" :loading="historyLoading" sort-field="created_at" :sort-order="-1" :row-class="data => selectedOperation?.id === data.id ? 'surface-100 font-semibold' : undefined">
          <template #empty>{{ historyFilters.type || historyFilters.status ? 'No operation matches the filters.' : 'No bulk operation yet' }}</template>
          <Column field="operation_type" header="Type" :sortable="true">
            <template #body="{ data }"><Tag :value="codeLabel(data.operation_type)" severity="secondary" /></template>
          </Column>
          <Column field="status" header="Status" :sortable="true">
            <template #body="{ data }"><Tag :value="codeLabel(data.status)" :severity="statusSeverity(data.status)" /></template>
          </Column>
          <Column field="total_records" header="Total Records" :sortable="true" />
          <Column field="processed_records" header="Processed" :sortable="true" />
          <Column field="successful_records" header="Successful" :sortable="true">
            <template #body="{ data }"><span class="text-green-700 font-semibold">{{ data.successful_records }}</span></template>
          </Column>
          <Column field="failed_records" header="Failed" :sortable="true">
            <template #body="{ data }"><span class="text-red-700 font-semibold">{{ data.failed_records }}</span></template>
          </Column>
          <Column field="created_at" header="Created" :sortable="true" />
          <Column field="started_at" header="Started" :sortable="true" />
          <Column field="completed_at" header="Completed" :sortable="true" />
          <Column header="Actions">
            <template #body="{ data }">
              <div class="flex gap-2">
                <Button v-if="canReadOperation(data)" label="View Items" icon="pi pi-eye" size="small" :severity="selectedOperation?.id === data.id ? 'primary' : undefined" :variant="selectedOperation?.id === data.id ? undefined : 'outlined'" :aria-pressed="selectedOperation?.id === data.id ? 'true' : 'false'" @click="loadOperationItems(data.id)" />
                <Button v-if="data.status === 'PENDING' && canManageOperation(data)" label="Process" icon="pi pi-play" size="small" :loading="processingId === data.id" :disabled="previewMode || (processingId !== null && processingId !== data.id) || cancelling" @click="processOperation(data.id)" />
                <Button v-if="data.status === 'PENDING' && canManageOperation(data)" label="Cancel" icon="pi pi-times" size="small" severity="danger" variant="outlined" :disabled="previewMode || processingId !== null || cancelling" @click="askCancel(data)" />
              </div>
            </template>
          </Column>
        </DataTable>

        <div v-if="selectedOperation" ref="itemsPanel" tabindex="-1" class="mt-4 flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">Rows of {{ codeLabel(selectedOperation.operation_type) }} created {{ formatIst(selectedOperation.created_at) }}</h3>
          <LoadingState v-if="itemsLoading" />
          <LoadError v-else-if="itemsError" :message="itemsError" @retry="loadOperationItems(selectedOperation.id)" />
          <DataTable v-else :value="operationItems">
            <Column field="row_number" header="Row" :sortable="true" />
            <Column field="status" header="Status" :sortable="true">
              <template #body="{ data }"><Tag :value="codeLabel(data.status)" :severity="statusSeverity(data.status)" /></template>
            </Column>
            <Column header="Trainee">
              <template #body="{ data }">{{ data.full_name || data.input_data?.full_name || 'Not found' }}<div class="text-color-secondary text-sm">{{ data.application_number || data.input_data?.mobile_number }}</div></template>
            </Column>
            <Column v-if="selectedOperation.operation_type !== 'ADMISSION_IMPORT'" header="Amount">
              <template #body="{ data }">{{ rupee(data.input_data?.amount) }}</template>
            </Column>
            <Column :header="{ PAYMENT_POSTING: 'Receipt number', WAIVER_REQUEST: 'Waiver number', REFUND_REQUEST: 'Refund number' }[selectedOperation.operation_type] || 'Application number'">
              <template #body="{ data }">{{ recordNumber(data) }}</template>
            </Column>
            <Column field="error_message" header="Error">
              <template #body="{ data }"><span v-if="data.error_message" class="text-red-700">{{ data.error_message }}</span></template>
            </Column>
            <Column field="processed_at" header="Processed At" :sortable="true" />
          </DataTable>
        </div>
      </template>
    </Card>

    <Dialog :visible="Boolean(cancelTarget)" :header="cancelTarget ? `Cancel ${codeLabel(cancelTarget.operation_type)}?` : 'Cancel operation'" :closable="!cancelling" :close-on-escape="!cancelling" @update:visible="visible => { if (!visible) closeCancel() }">
      <p class="mt-0">{{ cancelText }}</p>
      <Message v-if="cancelError" severity="error" class="error-notice" :closable="false" role="alert">{{ cancelError }}</Message>
      <template #footer>
        <Button label="Go back" severity="secondary" type="button" :disabled="cancelling" @click="closeCancel" />
        <Button label="Cancel operation" icon="pi pi-times" severity="danger" type="button" :loading="cancelling" :disabled="cancelling" @click="confirmCancelOperation" />
      </template>
    </Dialog>
  </div>
</template>
