<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'
import { codeLabel } from '../lib/labels'
import { formatIst } from '../lib/datetime'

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
const itemsError = ref('')

// Import Admissions
const importForm = ref({ csv_content: '', batch_id: '', skip_header: true })
const importBatchOptions = ref([])
const importLoading = ref(false)
const importResult = ref(null)

// Batch Payments
const paymentForm = ref({ payments: [] })
const paymentLoading = ref(false)

// Waiver/Refund Batch
const waiverRefundForm = ref({ type: 'waiver', requests: [] })
const waiverRefundLoading = ref(false)
// The waiver and refund tabs share one form: each tab starts its own list, so a refund is never sent as a waiver.
watch(activeTab, tab => {
  if (tab === 'waivers' || tab === 'refunds') waiverRefundForm.value = { type: tab === 'refunds' ? 'refund' : 'waiver', requests: [] }
})

// Operation History
const historyLoading = ref(false)
const historyError = ref('')
const historyFilters = ref({ type: '', status: '' })

const tabs = [
  { id: 'import', label: 'Import Admissions', icon: 'pi pi-upload' },
  { id: 'payments', label: 'Batch Payments', icon: 'pi pi-money-bill' },
  { id: 'waivers', label: 'Batch Waivers', icon: 'pi pi-file-edit' },
  { id: 'refunds', label: 'Batch Refunds', icon: 'pi pi-undo' },
  { id: 'history', label: 'Operation History', icon: 'pi pi-history' },
]

const paymentMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER'].map(value => ({ value, label: codeLabel(value) }))
const refundMethods = ['CASH', 'UPI', 'BANK_TRANSFER', 'OTHER'].map(value => ({ value, label: codeLabel(value) }))
const historyTypeOptions = [
  { value: 'ADMISSION_IMPORT', label: 'Admission Import' },
  { value: 'PAYMENT_POSTING', label: 'Payment Posting' },
  { value: 'WAIVER_REQUEST', label: 'Waiver Request' },
  { value: 'REFUND_REQUEST', label: 'Refund Request' },
]
const historyStatusOptions = ['PENDING', 'PROCESSING', 'COMPLETED', 'PARTIAL', 'FAILED'].map(value => ({ value, label: codeLabel(value) }))

function getStatusSeverity(status) {
  const colors = { PENDING: 'info', PROCESSING: 'warn', COMPLETED: 'success', PARTIAL: 'warn', FAILED: 'danger' }
  return colors[status] || 'secondary'
}
function getItemStatusSeverity(status) {
  const colors = { PENDING: 'info', PROCESSING: 'warn', SUCCESS: 'success', FAILED: 'danger', SKIPPED: 'secondary' }
  return colors[status] || 'secondary'
}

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
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/admissions/import`, {
      csv_content: importForm.value.csv_content,
      batch_id: Number(importForm.value.batch_id),
      skip_header: importForm.value.skip_header,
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
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/operations/${operationId}/process`, {})
    if (res.status === 'FAILED') {
      error.value = `Processing failed for all ${res.failed} row(s). Open the operation to see row errors.`
    } else if (res.failed > 0) {
      success.value = `Processing finished: ${res.successful} succeeded, ${res.failed} failed.`
    } else {
      success.value = `Operation processed successfully (${res.successful} row(s)).`
    }
    await loadOperations()
    if (selectedOperation.value?.id === operationId) await loadOperationItems(operationId)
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
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/payments`, {
      // Rupee inputs hold numbers; the server takes exact two-decimal text.
      payments: paymentForm.value.payments.map(payment => ({
        ...payment,
        amount: moneyText(payment.amount),
        allocations: payment.allocations.map(part => ({ charge_id: part.charge_id ?? '', amount: moneyText(part.amount) })),
      })),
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
    const res = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/waiver-refund`, {
      type: waiverRefundForm.value.type,
      requests: waiverRefundForm.value.requests.map(request => ({ ...request, amount: moneyText(request.amount) })),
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

const moneyText = value => value === '' || value === null || value === undefined ? '' : Number(value).toFixed(2)

function addPaymentRow() {
  paymentForm.value.payments.push({
    student_fee_account_id: '', receipt_book_number: '', amount: '', payment_method: 'CASH',
    reference_number: '', next_due_date: '', due_reason: '', allocations: [{ charge_id: '', amount: '' }],
  })
}
function removePaymentRow(index) {
  paymentForm.value.payments.splice(index, 1)
}
function addWaiverRefundRow() {
  waiverRefundForm.value.requests.push({
    student_fee_account_id: '', amount: '', reason: '',
    ...(waiverRefundForm.value.type === 'refund' ? { refund_method: 'CASH', reference_number: '' } : {}),
  })
}
function removeWaiverRefundRow(index) {
  waiverRefundForm.value.requests.splice(index, 1)
}

onMounted(() => {
  loadOperations()
  loadImportBatches()
})
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Bulk Operations</h1>
        <p class="mt-1 mb-0 text-color-secondary">Import admissions, post batch payments, and create bulk waiver/refund requests</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <Message v-if="success" severity="success" :closable="false" role="status">{{ success }}</Message>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>

    <Tabs v-model:value="activeTab">
      <TabList>
        <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id">
          <i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}
        </Tab>
      </TabList>
    </Tabs>

    <!-- Import Admissions Tab -->
    <div v-if="activeTab === 'import'" class="flex flex-column gap-3">
      <Card>
        <template #title>Import Admissions from CSV</template>
        <template #content>
          <p class="mt-0 text-color-secondary">Upload a CSV file with admission data. Required columns: full_name, mobile_number, gender, date_of_birth, father_guardian_name, mother_name, email, category, highest_qualification, has_disability, economically_weaker_section, state_reservation_category, bihar_domicile, admitted_on, trainee_type</p>
          <div class="flex flex-column gap-3">
            <div class="flex flex-column gap-2">
              <label>Batch <span class="text-red-500">*</span></label>
              <Select v-model="importForm.batch_id" :options="importBatchOptions" option-label="batch_code" option-value="id" placeholder="Select an active batch" filter fluid>
                <template #option="{ option }">{{ option.batch_code }} - {{ option.trade_name }} - Unit {{ option.unit_number }} - {{ option.shift_name }}</template>
                <template #value="{ value, placeholder }">
                  <span v-if="value">{{ importBatchOptions.find(b => b.id === value)?.batch_code || value }}</span>
                  <span v-else class="text-color-secondary">{{ placeholder }}</span>
                </template>
              </Select>
            </div>
            <div class="flex flex-column gap-2">
              <label>CSV Content <span class="text-red-500">*</span></label>
              <Textarea v-model="importForm.csv_content" rows="10" class="font-mono" placeholder="full_name,mobile_number,gender,date_of_birth,father_guardian_name,mother_name,email,category,highest_qualification,has_disability,economically_weaker_section,state_reservation_category,bihar_domicile,admitted_on,trainee_type&#10;John Doe,9876543210,MALE,2005-01-01,Mr. Doe,Mrs. Doe,john@email.com,GENERAL,10TH,No,No,UR,Yes,2026-08-20,TRAINEE" />
              <small class="text-color-secondary">Paste CSV content here. First row will be treated as header if "Skip header row" is checked.</small>
            </div>
            <div class="flex align-items-center gap-2">
              <Checkbox v-model="importForm.skip_header" input-id="skip-header" binary />
              <label for="skip-header">Skip header row (first row contains column names)</label>
            </div>
            <div>
              <Button label="Import Admissions" icon="pi pi-upload" :loading="importLoading" @click="submitImport" />
            </div>
          </div>
        </template>
      </Card>

      <Card v-if="importResult">
        <template #content>
          <strong>Import Started</strong>
          <div class="mt-2">Operation ID: {{ importResult.id }}</div>
          <div>Total Records: {{ importResult.total_records }}</div>
          <div>Status: {{ importResult.status }}</div>
          <Button label="View Operation" icon="pi pi-eye" size="small" variant="outlined" class="mt-3" @click="loadOperationItems(importResult.id)" />
        </template>
      </Card>
    </div>

    <!-- Batch Payments Tab -->
    <Card v-if="activeTab === 'payments'">
      <template #title>Batch Payment Posting</template>
      <template #content>
        <p class="mt-0 text-color-secondary">Post multiple payments at once. Each payment will be processed individually.</p>
        <div v-for="(payment, index) in paymentForm.payments" :key="index" class="border-1 surface-border border-round p-3 mb-3 flex flex-column gap-3">
          <div class="flex justify-content-between align-items-center">
            <h4 class="m-0">Payment #{{ index + 1 }}</h4>
            <Button v-if="paymentForm.payments.length > 1" label="Remove" icon="pi pi-trash" size="small" severity="danger" text @click="removePaymentRow(index)" />
          </div>
          <div class="grid">
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Account ID *</label><InputNumber v-model="payment.student_fee_account_id" :min="0" placeholder="Account ID" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Receipt book no.</label><InputText v-model="payment.receipt_book_number" placeholder="Optional, from the printed book" /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Amount *</label><InputNumber v-model="payment.amount" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" placeholder="1000.00" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Payment Method *</label><Select v-model="payment.payment_method" :options="paymentMethods" option-label="label" option-value="value" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Reference Number</label><InputText v-model="payment.reference_number" placeholder="Transaction ref" /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Next Due Date</label><InputText v-model="payment.next_due_date" type="date" /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Due Reason</label><InputText v-model="payment.due_reason" placeholder="Reason for due date" /></div>
            <div class="col-12 md:col-6 flex flex-column gap-2"><label>Allocation Charge ID</label><InputNumber v-model="payment.allocations[0].charge_id" :min="0" placeholder="Charge ID" fluid /></div>
            <div class="col-12 md:col-6 flex flex-column gap-2"><label>Allocation Amount</label><InputNumber v-model="payment.allocations[0].amount" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" placeholder="Amount" fluid /></div>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button label="Add Payment" icon="pi pi-plus" severity="secondary" @click="addPaymentRow" />
          <Button label="Post Batch Payments" icon="pi pi-money-bill" :loading="paymentLoading" @click="submitBatchPayments" />
        </div>
      </template>
    </Card>

    <!-- Batch Waivers Tab -->
    <Card v-if="activeTab === 'waivers'">
      <template #title>Batch Waiver Requests</template>
      <template #content>
        <div v-for="(request, index) in waiverRefundForm.requests" :key="index" class="border-1 surface-border border-round p-3 mb-3 flex flex-column gap-3">
          <div class="flex justify-content-between align-items-center">
            <h4 class="m-0">Waiver #{{ index + 1 }}</h4>
            <Button v-if="waiverRefundForm.requests.length > 1" label="Remove" icon="pi pi-trash" size="small" severity="danger" text @click="removeWaiverRefundRow(index)" />
          </div>
          <div class="grid">
            <div class="col-12 md:col-4 flex flex-column gap-2"><label>Fee Account ID *</label><InputNumber v-model="request.student_fee_account_id" :min="0" placeholder="Account ID" fluid /></div>
            <div class="col-12 md:col-4 flex flex-column gap-2"><label>Amount *</label><InputNumber v-model="request.amount" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" placeholder="1000.00" fluid /></div>
            <div class="col-12 md:col-4 flex flex-column gap-2"><label>Reason *</label><InputText v-model="request.reason" placeholder="Reason for waiver" /></div>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button label="Add Waiver" icon="pi pi-plus" severity="secondary" @click="addWaiverRefundRow" />
          <Button label="Submit Batch Waivers" icon="pi pi-file-edit" :loading="waiverRefundLoading" @click="submitWaiverRefund" />
        </div>
      </template>
    </Card>

    <!-- Batch Refunds Tab -->
    <Card v-if="activeTab === 'refunds'">
      <template #title>Batch Refund Requests</template>
      <template #content>
        <div v-for="(request, index) in waiverRefundForm.requests" :key="index" class="border-1 surface-border border-round p-3 mb-3 flex flex-column gap-3">
          <div class="flex justify-content-between align-items-center">
            <h4 class="m-0">Refund #{{ index + 1 }}</h4>
            <Button v-if="waiverRefundForm.requests.length > 1" label="Remove" icon="pi pi-trash" size="small" severity="danger" text @click="removeWaiverRefundRow(index)" />
          </div>
          <div class="grid">
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Fee Account ID *</label><InputNumber v-model="request.student_fee_account_id" :min="0" placeholder="Account ID" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Amount *</label><InputNumber v-model="request.amount" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" placeholder="1000.00" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Refund Method *</label><Select v-model="request.refund_method" :options="refundMethods" option-label="label" option-value="value" fluid /></div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2"><label>Reference Number</label><InputText v-model="request.reference_number" placeholder="Ref reference" /></div>
            <div class="col-12 md:col-6 flex flex-column gap-2"><label>Reason *</label><InputText v-model="request.reason" placeholder="Reason for refund" /></div>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <Button label="Add Refund" icon="pi pi-plus" severity="secondary" @click="addWaiverRefundRow" />
          <Button label="Submit Batch Refunds" icon="pi pi-undo" :loading="waiverRefundLoading" @click="submitWaiverRefund" />
        </div>
      </template>
    </Card>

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
            <Button label="Refresh" icon="pi pi-refresh" variant="outlined" @click="loadOperations" />
          </div>
        </div>

        <div v-if="historyLoading" class="flex justify-content-center py-4">
          <i class="pi pi-spin pi-spinner" style="font-size: 2rem;" aria-label="Loading operations"></i>
        </div>
        <Message v-else-if="historyError" severity="error" class="error-notice" :closable="false">{{ historyError }}</Message>
        <DataTable v-else :value="operations" responsive-layout="scroll" sort-field="created_at" :sort-order="-1">
          <Column field="id" header="ID" :sortable="true" style="width: 80px" />
          <Column field="operation_type" header="Type" :sortable="true" style="width: 180px">
            <template #body="{ data }">{{ codeLabel(data.operation_type) }}</template>
          </Column>
          <Column field="status" header="Status" :sortable="true" style="width: 130px">
            <template #body="{ data }"><Tag :value="codeLabel(data.status)" :severity="getStatusSeverity(data.status)" /></template>
          </Column>
          <Column field="total_records" header="Total Records" :sortable="true" style="width: 130px" />
          <Column field="processed_records" header="Processed" :sortable="true" style="width: 100px" />
          <Column field="successful_records" header="Successful" :sortable="true" style="width: 100px">
            <template #body="{ data }"><span class="text-green-500 font-semibold">{{ data.successful_records }}</span></template>
          </Column>
          <Column field="failed_records" header="Failed" :sortable="true" style="width: 100px">
            <template #body="{ data }"><span class="text-red-500 font-semibold">{{ data.failed_records }}</span></template>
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
              <div class="flex flex-wrap gap-2">
                <Button v-if="['COMPLETED','PARTIAL','FAILED'].includes(data.status)" label="View Items" icon="pi pi-eye" size="small" variant="outlined" @click="loadOperationItems(data.id)" />
                <Button v-if="data.status === 'PENDING'" label="Process" icon="pi pi-play" size="small" @click="processOperation(data.id)" />
              </div>
            </template>
          </Column>
        </DataTable>

        <div v-if="selectedOperation" class="mt-4 flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">Operation Items (Operation #{{ selectedOperation.id }} - {{ codeLabel(selectedOperation.operation_type) }})</h3>
          <div v-if="itemsLoading" class="flex justify-content-center py-4">
            <i class="pi pi-spin pi-spinner" style="font-size: 2rem;" aria-label="Loading items"></i>
          </div>
          <Message v-else-if="itemsError" severity="error" class="error-notice" :closable="false">{{ itemsError }}</Message>
          <DataTable v-else :value="operationItems" responsive-layout="scroll">
            <Column field="row_number" header="Row" :sortable="true" style="width: 80px" />
            <Column field="status" header="Status" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="codeLabel(data.status)" :severity="getItemStatusSeverity(data.status)" /></template>
            </Column>
            <Column field="input_data" header="Input Data" style="width: 400px">
              <template #body="{ data }"><pre class="surface-100 border-round p-2 m-0" style="max-height: 200px; overflow: auto; font-size: 0.75rem;">{{ JSON.stringify(data.input_data, null, 2) }}</pre></template>
            </Column>
            <Column field="error_message" header="Error" style="width: 300px">
              <template #body="{ data }"><span v-if="data.error_message" class="text-red-500">{{ data.error_message }}</span></template>
            </Column>
            <Column field="created_record_id" header="Created ID" :sortable="true" style="width: 100px" />
            <Column field="created_record_type" header="Type" :sortable="true" style="width: 100px" />
            <Column field="processed_at" header="Processed At" :sortable="true" style="width: 180px">
              <template #body="{ data }">{{ data.processed_at ? formatIst(data.processed_at) : '—' }}</template>
            </Column>
          </DataTable>
        </div>
      </template>
    </Card>
  </div>
</template>
