<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiPost } from '../lib/api'
import { session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'
import { field, text, select } from '../lib/fields'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const activeTab = ref('import')
const loading = ref(false)
const error = ref('')
const success = ref('')
const operations = ref([])
const selectedOperation = ref(null)
const operationItems = ref([])
const itemsLoading = ref(false)
const itemsError = ''

// Import Admissions
const importForm = ref({
  csv_content: '',
  batch_id: '',
  skip_header: true
})
const importBatchOptions = ref([])
const importLoading = ref(false)
const importResult = ref(null)

// Batch Payments
const paymentForm = ref({
  payments: []
})
const paymentLoading = ref(false)

// Waiver/Refund Batch
const waiverRefundForm = ref({
  type: 'waiver',
  requests: []
})
const waiverRefundLoading = ref(false)

// Operation History
const historyLoading = ref(false)
const historyError = ''
const historyFilters = ref({ type: '', status: '' })

async function loadOperations() {
  if (!session.activeInstitute?.id) return
  try {
    historyLoading.value = true
    historyError.value = ''
    const params = new URLSearchParams()
    if (historyFilters.value.type) params.set('type', historyFilters.value.type)
    if (historyFilters.value.status) params.set('status', historyFilters.value.status)
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/bulk/operations?${params.toString()}`)
    operations.value = res.data || []
  } catch (e) {
    historyError.value = e.message || 'Failed to load operations'
  } finally {
    historyLoading.value = false
  }
}

async function loadImportBatches() {
  if (!session.activeInstitute?.id) return
  try {
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/batches`)
    importBatchOptions.value = (res.data || []).filter(b => b.status === 'ACTIVE')
  } catch (e) {
    console.error('Failed to load batches:', e)
  }
}

async function loadOperationItems(operationId) {
  try {
    itemsLoading.value = true
    itemsError.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operationId}/items`)
    operationItems.value = res.data || []
    selectedOperation.value = operations.value.find(o => o.id === operationId) || null
  } catch (e) {
    itemsError.value = e.message || 'Failed to load operation items'
  } finally {
    itemsLoading.value = false
  }
}

async function submitImport() {
  if (!importForm.value.csv_content.trim()) {
    error.value = 'CSV content is required'
    return
  }
  if (!importForm.value.batch_id) {
    error.value = 'Batch is required'
    return
  }
  
  try {
    importLoading.value = true
    error.value = ''
    success.value = ''
    const res = await apiPost(`/api/institutes/${session.activeInstitute.id}/bulk/admissions/import`, {
      csv_content: importForm.value.csv_content,
      batch_id: Number(importForm.value.batch_id),
      skip_header: importForm.value.skip_header
    })
    importResult.value = res
    success.value = `Import started: ${res.total_records} records queued (Operation ID: ${res.id})`
    importForm.value = { csv_content: '', batch_id: '', skip_header: true }
    await loadOperations()
  } catch (e) {
    error.value = e.message || 'Import failed'
  } finally {
    importLoading.value = false
  }
}

async function processOperation(operationId) {
  try {
    loading.value = true
    error.value = ''
    success.value = ''
    await apiPost(`/api/institutes/${session.activeInstitute.id}/bulk/admissions/${operationId}/process`, {})
    success.value = 'Operation processed successfully'
    await loadOperations()
    if (selectedOperation.value?.id === operationId) {
      await loadOperationItems(operationId)
    }
  } catch (e) {
    error.value = e.message || 'Processing failed'
  } finally {
    loading.value = false
  }
}

async function submitBatchPayments() {
  if (!paymentForm.value.payments.length) {
    error.value = 'At least one payment is required'
    return
  }
  try {
    paymentLoading.value = true
    error.value = ''
    success.value = ''
    const res = await apiPost(`/api/institutes/${session.activeInstitute.id}/bulk/payments`, {
      payments: paymentForm.value.payments
    })
    success.value = `Batch payment queued: ${res.total_records} payments (Operation ID: ${res.id})`
    paymentForm.value.payments = []
    await loadOperations()
  } catch (e) {
    error.value = e.message || 'Batch payment failed'
  } finally {
    paymentLoading.value = false
  }
}

async function submitWaiverRefund() {
  if (!waiverRefundForm.value.requests.length) {
    error.value = 'At least one request is required'
    return
  }
  try {
    waiverRefundLoading.value = true
    error.value = ''
    success.value = ''
    const res = await apiPost(`/api/institutes/${session.activeInstitute.id}/bulk/waiver-refund`, {
      type: waiverRefundForm.value.type,
      requests: waiverRefundForm.value.requests
    })
    success.value = `Batch ${waiverRefundForm.value.type} queued: ${res.total_records} requests (Operation ID: ${res.id})`
    waiverRefundForm.value.requests = []
    await loadOperations()
  } catch (e) {
    error.value = e.message || 'Batch request failed'
  } finally {
    waiverRefundLoading.value = false
  }
}

function addPaymentRow() {
  paymentForm.value.payments.push({
    student_fee_account_id: '',
    idempotency_key: '',
    receipt_number: '',
    amount: '',
    payment_method: 'CASH',
    reference_number: '',
    next_due_date: '',
    due_reason: '',
    allocations: [{ charge_id: '', amount: '' }]
  })
}

function removePaymentRow(index) {
  paymentForm.value.payments.splice(index, 1)
}

function addWaiverRefundRow() {
  waiverRefundForm.value.requests.push({
    fee_account_id: '',
    amount: '',
    reason: '',
    ...(waiverRefundForm.value.type === 'refund' ? { refund_method: 'CASH', reference_number: '' } : {})
  })
}

function removeWaiverRefundRow(index) {
  waiverRefundForm.value.requests.splice(index, 1)
}

onMounted(() => {
  loadOperations()
  loadImportBatches()
})

const tabs = [
  { id: 'import', label: 'Import Admissions', icon: 'pi pi-upload' },
  { id: 'payments', label: 'Batch Payments', icon: 'pi pi-money-bill' },
  { id: 'waivers', label: 'Batch Waivers', icon: 'pi pi-file-edit' },
  { id: 'refunds', label: 'Batch Refunds', icon: 'pi pi-undo' },
  { id: 'history', label: 'Operation History', icon: 'pi pi-history' }
]
</script>

<template>
  <div class="module-page bulk-operations-page">
    <div class="page-heading">
      <div>
        <h1>Bulk Operations</h1>
        <p class="page-subtitle">Import admissions, post batch payments, and create bulk waiver/refund requests</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <div v-if="success" class="notice success-notice" role="status">{{ success }}</div>
    <div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>

    <div class="report-tabs">
      <button v-for="tab in tabs" :key="tab.id"
        :class="['tab-btn', { active: activeTab === tab.id }]"
        @click="activeTab = tab.id">
        <i :class="tab.icon"></i> {{ tab.label }}
      </button>
    </div>

    <!-- Import Admissions Tab -->
    <div v-if="activeTab === 'import'" class="tab-content">
      <section class="report-section">
        <h2>Import Admissions from CSV</h2>
        <p class="text-muted mb-3">Upload a CSV file with admission data. Required columns: full_name, mobile_number, gender, date_of_birth, father_guardian_name, mother_name, email, category, highest_qualification, has_disability, economically_weaker_section, state_reservation_category, bihar_domicile, admitted_on, trainee_type</p>
        
        <div class="card">
          <div class="p-3">
            <div class="field mb-3">
              <label>Batch <span class="text-red-500">*</span></label>
              <select v-model="importForm.batch_id" class="p-inputtext p-component" required>
                <option value="">Select an active batch</option>
                <option v-for="b in importBatchOptions" :key="b.id" :value="b.id">
                  {{ b.batch_code }} - {{ b.trade_name }} - Unit {{ b.unit_number }} - {{ b.shift_name }}
                </option>
              </select>
            </div>
            
            <div class="field mb-3">
              <label>CSV Content <span class="text-red-500">*</span></label>
              <textarea v-model="importForm.csv_content" class="p-inputtext p-component" rows="10" style="font-family: monospace; width: 100%;" placeholder="full_name,mobile_number,gender,date_of_birth,father_guardian_name,mother_name,email,category,highest_qualification,has_disability,economically_weaker_section,state_reservation_category,bihar_domicile,admitted_on,trainee_type
John Doe,9876543210,MALE,2005-01-01,Mr. Doe,Mrs. Doe,john@email.com,GENERAL,10TH,No,No,UR,Yes,2026-08-20,TRAINEE"></textarea>
              <small class="text-muted">Paste CSV content here. First row will be treated as header if "Skip header row" is checked.</small>
            </div>
            
            <div class="field mb-3">
              <label class="p-checkbox">
                <input type="checkbox" v-model="importForm.skip_header" />
                <span>Skip header row (first row contains column names)</span>
              </label>
            </div>
            
            <button class="p-button p-button-primary" @click="submitImport" :disabled="importLoading">
              <span v-if="importLoading"><i class="pi pi-spin pi-spinner"></i> Importing...</span>
              <span v-else><i class="pi pi-upload"></i> Import Admissions</span>
            </button>
          </div>
        </div>
        
        <div v-if="importResult" class="mt-3 p-3 bg-green-50 border border-green-200 rounded">
          <strong>Import Started</strong>
          <p>Operation ID: {{ importResult.id }}</p>
          <p>Total Records: {{ importResult.total_records }}</p>
          <p>Status: {{ importResult.status }}</p>
          <button class="p-button p-button-sm p-button-outlined mt-2" @click="loadOperationItems(importResult.id)">View Operation</button>
        </div>
      </section>
    </div>

    <!-- Batch Payments Tab -->
    <div v-if="activeTab === 'payments'" class="tab-content">
      <section class="report-section">
        <h2>Batch Payment Posting</h2>
        <p class="text-muted mb-3">Post multiple payments at once. Each payment will be processed individually.</p>
        
        <div class="card">
          <div class="p-3">
            <div v-for="(payment, index) in paymentForm.payments" :key="index" class="card mb-3 p-3">
              <div class="flex justify-content-between mb-2">
                <h4>Payment #{{ index + 1 }}</h4>
                <button class="p-button p-button-sm p-button-danger p-button-text" @click="removePaymentRow(index)" v-if="paymentForm.payments.length > 1">
                  <i class="pi pi-trash"></i> Remove
                </button>
              </div>
              <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="field">
                  <label>Account ID *</label>
                  <input v-model="payment.student_fee_account_id" type="number" class="p-inputtext" placeholder="Account ID" required />
                </div>
                <div class="field">
                  <label>Receipt Number *</label>
                  <input v-model="payment.receipt_number" class="p-inputtext" placeholder="RCPT-001" required />
                </div>
                <div class="field">
                  <label>Amount *</label>
                  <input v-model="payment.amount" type="number" step="0.01" class="p-inputtext" placeholder="1000.00" required />
                </div>
                <div class="field">
                  <label>Payment Method *</label>
                  <select v-model="payment.payment_method" class="p-inputtext" required>
                    <option value="CASH">CASH</option>
                    <option value="UPI">UPI</option>
                    <option value="BANK_TRANSFER">BANK_TRANSFER</option>
                    <option value="CARD">CARD</option>
                    <option value="CHEQUE">CHEQUE</option>
                    <option value="OTHER">OTHER</option>
                  </select>
                </div>
                <div class="field">
                  <label>Idempotency Key *</label>
                  <input v-model="payment.idempotency_key" class="p-inputtext" placeholder="Unique key for retry safety" required />
                </div>
                <div class="field">
                  <label>Reference Number</label>
                  <input v-model="payment.reference_number" class="p-inputtext" placeholder="Transaction ref" />
                </div>
                <div class="field">
                  <label>Next Due Date</label>
                  <input v-model="payment.next_due_date" type="date" class="p-inputtext" />
                </div>
                <div class="field">
                  <label>Due Reason</label>
                  <input v-model="payment.due_reason" class="p-inputtext" placeholder="Reason for due date" />
                </div>
              </div>
              <div class="field mt-2">
                <label>Allocations (charge_id, amount)</label>
                <div class="grid grid-cols-2 gap-2">
                  <input v-model="payment.allocations[0].charge_id" type="number" class="p-inputtext" placeholder="Charge ID" />
                  <input v-model="payment.allocations[0].amount" type="number" step="0.01" class="p-inputtext" placeholder="Amount" />
                </div>
              </div>
            </div>
            
            <button class="p-button p-button-secondary mb-3" @click="addPaymentRow"><i class="pi pi-plus"></i> Add Payment</button>
            <button class="p-button p-button-primary" @click="submitBatchPayments" :disabled="paymentLoading">
              <span v-if="paymentLoading"><i class="pi pi-spin pi-spinner"></i> Posting...</span>
              <span v-else><i class="pi pi-money-bill"></i> Post Batch Payments</span>
            </button>
          </div>
        </div>
      </section>
    </div>

    <!-- Batch Waivers Tab -->
    <div v-if="activeTab === 'waivers'" class="tab-content">
      <section class="report-section">
        <h2>Batch Waiver Requests</h2>
        <div class="card">
          <div class="p-3">
            <div v-for="(request, index) in waiverRefundForm.requests" :key="index" class="card mb-3 p-3">
              <div class="flex justify-content-between mb-2">
                <h4>Waiver #{{ index + 1 }}</h4>
                <button class="p-button p-button-sm p-button-danger p-button-text" @click="removeWaiverRefundRow(index)" v-if="waiverRefundForm.requests.length > 1">
                  <i class="pi pi-trash"></i> Remove
                </button>
              </div>
              <div class="grid grid-cols-2 md:grid-cols-3 gap-3">
                <div class="field">
                  <label>Fee Account ID *</label>
                  <input v-model="request.fee_account_id" type="number" class="p-inputtext" placeholder="Account ID" required />
                </div>
                <div class="field">
                  <label>Amount *</label>
                  <input v-model="request.amount" type="number" step="0.01" class="p-inputtext" placeholder="1000.00" required />
                </div>
                <div class="field">
                  <label>Reason *</label>
                  <input v-model="request.reason" class="p-inputtext" placeholder="Reason for waiver" required />
                </div>
              </div>
            </div>
            <button class="p-button p-button-secondary mb-3" @click="addWaiverRefundRow"><i class="pi pi-plus"></i> Add Waiver</button>
            <button class="p-button p-button-primary" @click="submitWaiverRefund" :disabled="waiverRefundLoading">
              <span v-if="waiverRefundLoading"><i class="pi pi-spin pi-spinner"></i> Submitting...</span>
              <span v-else><i class="pi pi-file-edit"></i> Submit Batch Waivers</span>
            </button>
          </div>
        </div>
      </section>
    </div>

    <!-- Batch Refunds Tab -->
    <div v-if="activeTab === 'refunds'" class="tab-content">
      <section class="report-section">
        <h2>Batch Refund Requests</h2>
        <div class="card">
          <div class="p-3">
            <div v-for="(request, index) in waiverRefundForm.requests" :key="index" class="card mb-3 p-3">
              <div class="flex justify-content-between mb-2">
                <h4>Refund #{{ index + 1 }}</h4>
                <button class="p-button p-button-sm p-button-danger p-button-text" @click="removeWaiverRefundRow(index)" v-if="waiverRefundForm.requests.length > 1">
                  <i class="pi pi-trash"></i> Remove
                </button>
              </div>
              <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
                <div class="field">
                  <label>Fee Account ID *</label>
                  <input v-model="request.fee_account_id" type="number" class="p-inputtext" placeholder="Account ID" required />
                </div>
                <div class="field">
                  <label>Amount *</label>
                  <input v-model="request.amount" type="number" step="0.01" class="p-inputtext" placeholder="1000.00" required />
                </div>
                <div class="field">
                  <label>Refund Method *</label>
                  <select v-model="request.refund_method" class="p-inputtext" required>
                    <option value="CASH">CASH</option>
                    <option value="UPI">UPI</option>
                    <option value="BANK_TRANSFER">BANK_TRANSFER</option>
                    <option value="OTHER">OTHER</option>
                  </select>
                </div>
                <div class="field">
                  <label>Reference Number</label>
                  <input v-model="request.reference_number" class="p-inputtext" placeholder="Ref reference" />
                </div>
                <div class="field" style="grid-column: span 2;">
                  <label>Reason *</label>
                  <input v-model="request.reason" class="p-inputtext" placeholder="Reason for refund" required />
                </div>
              </div>
            </div>
            <button class="p-button p-button-secondary mb-3" @click="addWaiverRefundRow"><i class="pi pi-plus"></i> Add Refund</button>
            <button class="p-button p-button-primary" @click="submitWaiverRefund" :disabled="waiverRefundLoading">
              <span v-if="waiverRefundLoading"><i class="pi pi-spin pi-spinner"></i> Submitting...</span>
              <span v-else><i class="pi pi-undo"></i> Submit Batch Refunds</span>
            </button>
          </div>
        </div>
      </section>
    </div>

    <!-- Operation History Tab -->
    <div v-if="activeTab === 'history'" class="tab-content">
      <section class="report-section">
        <h2>Bulk Operation History</h2>
        <div class="filters-bar mb-3">
          <div class="filters-row">
            <div class="filter-field">
              <label>Type</label>
              <select v-model="historyFilters.type" class="p-inputtext" @change="loadOperations">
                <option value="">All Types</option>
                <option value="ADMISSION_IMPORT">Admission Import</option>
                <option value="PAYMENT_POSTING">Payment Posting</option>
                <option value="WAIVER_REQUEST">Waiver Request</option>
                <option value="REFUND_REQUEST">Refund Request</option>
              </select>
            </div>
            <div class="filter-field">
              <label>Status</label>
              <select v-model="historyFilters.status" class="p-inputtext" @change="loadOperations">
                <option value="">All Statuses</option>
                <option value="PENDING">Pending</option>
                <option value="PROCESSING">Processing</option>
                <option value="COMPLETED">Completed</option>
                <option value="PARTIAL">Partial</option>
                <option value="FAILED">Failed</option>
              </select>
            </div>
            <div class="filter-field actions">
              <button class="p-button p-button-outlined" @click="loadOperations"><i class="pi pi-refresh"></i> Refresh</button>
            </div>
          </div>
        </div>

        <div v-if="historyLoading" class="flex justify-content-center py-4">
          <i class="pi pi-spin pi-spinner" style="font-size: 2rem;"></i>
        </div>

        <div v-else-if="historyError" class="notice error-notice">{{ historyError }}</div>

        <div v-else class="overflow-auto">
          <DataTable :value="operations" responsive-layout="scroll" class="erp-table" sort-field="created_at" :sort-order="-1">
            <Column field="id" header="ID" :sortable="true" style="width: 80px" />
            <Column field="operation_type" header="Type" :sortable="true" style="width: 180px" />
            <Column field="status" header="Status" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="data.status" :severity="getStatusSeverity(data.status)"></Tag></template>
            </Column>
            <Column field="total_records" header="Total Records" :sortable="true" style="width: 130px" />
            <Column field="processed_records" header="Processed" :sortable="true" style="width: 100px" />
            <Column field="successful_records" header="Successful" :sortable="true" style="width: 100px">
              <template #body="{ data }"><span class="text-green-600 font-semibold">{{ data.successful_records }}</span></template>
            </Column>
            <Column field="failed_records" header="Failed" :sortable="true" style="width: 100px">
              <template #body="{ data }"><span class="text-red-600 font-semibold">{{ data.failed_records }}</span></template>
            </Column>
            <Column field="created_at" header="Created" :sortable="true" style="width: 180px">
              <template #body="{ data }">{{ formatIst(data.created_at) }}</template>
            </Column>
            <Column field="started_at" header="Started" :sortable="true" style="width: 180px">
              <template #body="{ data }">{{ data.started_at ? formatIst(data.started_at) : '—' }}</template>
            </Column>
            <Column field="completed_at" header="Completed" :sortable="true" style="width: 180px">
              <template #body="{ data }">{{ data.completed_at ? formatIst(data.completed_at) : '—' }}</template>
            </Column>
            <Column header="Actions" style="width: 150px">
              <template #body="{ data }">
                <button class="p-button p-button-sm p-button-outlined" @click="loadOperationItems(data.id)" v-if="['COMPLETED','PARTIAL','FAILED'].includes(data.status)">
                  <i class="pi pi-eye"></i> View Items
                </button>
                <button class="p-button p-button-sm p-button-primary" @click="processOperation(data.id)" v-if="data.status === 'PENDING' && data.operation_type === 'ADMISSION_IMPORT'">
                  <i class="pi pi-play"></i> Process
                </button>
              </template>
            </Column>
          </DataTable>
        </div>

        <div v-if="selectedOperation" class="mt-4">
          <h3>Operation Items (Operation #{{ selectedOperation.id }} - {{ selectedOperation.operation_type }})</h3>
          <div v-if="itemsLoading" class="flex justify-content-center py-4">
            <i class="pi pi-spin pi-spinner" style="font-size: 2rem;"></i>
          </div>
          <div v-else-if="itemsError" class="notice error-notice">{{ itemsError }}</div>
          <div v-else class="overflow-auto">
            <DataTable :value="operationItems" responsive-layout="scroll" class="erp-table">
              <Column field="row_number" header="Row" :sortable="true" style="width: 80px" />
              <Column field="status" header="Status" :sortable="true" style="width: 130px">
                <template #body="{ data }"><Tag :value="data.status" :severity="getItemStatusSeverity(data.status)"></Tag></template>
              </Column>
              <Column field="input_data" header="Input Data" style="width: 400px">
                <template #body="{ data }"><pre style="max-height: 200px; overflow: auto; font-size: 0.75rem;">{{ JSON.stringify(data.input_data, null, 2) }}</pre></template>
              </Column>
              <Column field="error_message" header="Error" style="width: 300px">
                <template #body="{ data }"><span v-if="data.error_message" class="text-red-600">{{ data.error_message }}</span></template>
              </Column>
              <Column field="created_record_id" header="Created ID" :sortable="true" style="width: 100px" />
              <Column field="created_record_type" header="Type" :sortable="true" style="width: 100px" />
              <Column field="processed_at" header="Processed At" :sortable="true" style="width: 180px">
                <template #body="{ data }">{{ data.processed_at ? formatIst(data.processed_at) : '—' }}</template>
              </Column>
            </DataTable>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<script>
export default {
  methods: {
    getStatusSeverity(status) {
      const colors = { PENDING: 'info', PROCESSING: 'warn', COMPLETED: 'success', PARTIAL: 'warn', FAILED: 'danger' }
      return colors[status] || 'secondary'
    },
    getItemStatusSeverity(status) {
      const colors = { PENDING: 'info', PROCESSING: 'warn', SUCCESS: 'success', FAILED: 'danger', SKIPPED: 'secondary' }
      return colors[status] || 'secondary'
    }
  }
}
</script>

<style scoped>
.bulk-operations-page .report-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.bulk-operations-page .tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.bulk-operations-page .tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.bulk-operations-page .tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.bulk-operations-page .tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.bulk-operations-page .report-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; margin-bottom: 1.5rem; box-shadow: var(--shadow-1); }
.bulk-operations-page .report-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }
.bulk-operations-page .report-section h3 { margin: 1.5rem 0 1rem; font-size: 1.1rem; color: var(--text-color); }

.bulk-operations-page .filters-bar { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; margin-bottom: 1.5rem; }
.bulk-operations-page .filters-row { display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
.bulk-operations-page .filter-field { display: flex; flex-direction: column; gap: 0.375rem; min-width: 140px; flex: 1; }
.bulk-operations-page .filter-field label { font-size: 0.75rem; font-weight: 600; color: var(--text-color-secondary); text-transform: uppercase; letter-spacing: 0.5px; }
.bulk-operations-page .filter-field .p-inputtext { padding: 0.5rem 0.75rem; }
.bulk-operations-page .filter-field.actions { flex: 0 0 auto; }

/* Responsive */
@media (max-width: 768px) {
  .bulk-operations-page .report-tabs { justify-content: center; }
  .bulk-operations-page .filters-row { flex-direction: column; align-items: stretch; }
  .bulk-operations-page .filter-field { min-width: 100%; }
}
</style>