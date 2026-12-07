<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst } from '../lib/datetime'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('audit-logs')
const filters = ref({ event_code: '', outcome: '', actor_id: '', target_id: '', date_from: '', date_to: '' })
const pagination = ref({ page: 1, limit: 100, total: 0 })

async function loadReport() {
  if (!session.activeInstitute?.id) return
  try {
    loading.value = true
    error.value = ''
    const params = new URLSearchParams()
    Object.entries(filters.value).forEach(([k, v]) => { if (v) params.set(k, v) })
    params.set('limit', String(pagination.value.limit))
    params.set('offset', String((pagination.value.page - 1) * pagination.value.limit))
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/audit-report?${params.toString()}`)
    data.value = res
    pagination.value.total = res.pagination?.total || 0
  } catch (e) {
    error.value = e.message || 'Failed to load audit report'
  } finally {
    loading.value = false
  }
}

async function loadSummary() {
  if (!session.activeInstitute?.id) return
  try {
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/audit-report`)
    if (!data.value) data.value = {}
    data.value.principal_actions = res.principal_actions
    data.value.permission_changes = res.permission_changes
    data.value.exam_corrections = res.exam_corrections
    data.value.certificate_issues = res.certificate_issues
    data.value.fee_sensitive_ops = res.fee_sensitive_ops
    data.value.login_history = res.login_history
    data.value.event_summary = res.event_summary
  } catch (e) {
    console.error('Failed to load audit summary:', e)
  }
}

onMounted(() => {
  loadReport()
  loadSummary()
})

watch(() => filters.value, () => {
  pagination.value.page = 1
  loadReport()
}, { deep: true })

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const getOutcomeColor = (outcome) => {
  const colors = { SUCCESS: 'success', DENIED: 'danger', FAILURE: 'warn' }
  return colors[outcome] || 'secondary'
}

const eventCodeLabels = {
  'LOGIN': 'User Login', 'LOGOUT': 'User Logout', 'INVITATION_ACTIVATED': 'Invitation Activated',
  'INVITATION_CREATED': 'Invitation Created', 'PRINCIPAL_INVITATION_CREATED': 'Principal Invitation Created',
  'PRINCIPAL_ASSIGNED': 'Principal Assigned', 'PRINCIPAL_REPLACED': 'Principal Replaced',
  'ADMINISTRATOR_CREATED': 'Administrator Created', 'MEMBERSHIP_REVOKED': 'Membership Revoked',
  'MEMBERSHIP_PERMISSIONS_UPDATED': 'Permissions Updated',
  'FIRST_INSTITUTE_CREATED': 'First Institute Created', 'INSTITUTE_UPDATED': 'Institute Updated',
  'TRADE_UNIT_CREATED': 'Trade Unit Created', 'ITSU_CREATED': 'ITSU Created',
  'TRADE_UNIT_AFFILIATION_AFFILIATED': 'Affiliation Confirmed',
  'TRADE_UNIT_AFFILIATION_SUSPENDED': 'Affiliation Suspended',
  'TRADE_UNIT_AFFILIATION_DEAFFILIATED': 'Affiliation Removed',
  'BATCH_CREATED': 'Batch Created', 'BATCH_STATUS_ACTIVE': 'Batch Activated',
  'BATCH_STATUS_COMPLETED': 'Batch Completed', 'BATCH_STATUS_CANCELLED': 'Batch Cancelled',
  'ADMISSION_CREATED': 'Admission Created', 'ADMISSION_APPROVED': 'Admission Approved',
  'ADMISSION_REJECTED': 'Admission Rejected', 'ADMISSION_WITHDRAWN': 'Admission Withdrawn',
  'ADMISSION_CANCELLED': 'Admission Cancelled', 'ADMISSION_CORRECTION_REQUIRED': 'Correction Required',
  'ADMISSION_PORTAL_SENT_BACK': 'Portal Sent Back', 'ADMISSION_PORTAL_MIGRATED': 'Portal Migrated',
  'ADMISSION_PORTAL_SIDH_VERIFIED': 'Portal SIDH Verified',
  'ENROLLMENT_COMPLETED': 'Enrollment Completed', 'ENROLLMENT_WITHDRAWN': 'Enrollment Withdrawn',
  'ENROLLMENT_CANCELLED': 'Enrollment Cancelled',
  'EXAM_ATTEMPT_RECORDED': 'Exam Recorded', 'EXAM_RESULT_CORRECTED': 'Exam Corrected',
  'CERTIFICATE_DRAFT_SAVED': 'Certificate Draft', 'CERTIFICATE_ISSUED': 'Certificate Issued',
  'FEE_ACCOUNT_OPENED': 'Fee Account Opened', 'FEE_ACCOUNT_RECOVERY_OPENED': 'Fee Account Recovery',
  'FEE_ACCOUNT_CLOSED': 'Fee Account Closed', 'FEE_ACCOUNT_REOPENED': 'Fee Account Reopened',
  'FEE_STRUCTURE_ACTIVATED': 'Fee Structure Activated', 'FEE_HEAD_CREATED': 'Fee Head Created',
  'FEE_PAYMENT_POSTED': 'Payment Posted', 'FEE_WAIVER_APPROVED': 'Waiver Approved',
  'FEE_REFUND_APPROVED': 'Refund Approved', 'FEE_REFUND_PAID': 'Refund Paid',
  'FEE_REVERSAL_APPROVED': 'Reversal Approved', 'FEE_REVERSAL_EXECUTED': 'Reversal Executed',
  'FEE_ADJUSTMENT_APPROVED': 'Adjustment Approved', 'DUE_DATE_CHANGED': 'Due Date Changed',
  'CASH_DRAWER_OPENED': 'Cash Drawer Opened', 'CASH_DRAWER_CLOSED': 'Cash Drawer Closed',
  'CASH_DRAWER_ADJUSTED': 'Cash Drawer Adjusted',
  'TEMPORARY_PASSWORD_CHANGED': 'Temp Password Changed', 'PASSWORD_RESET': 'Password Reset',
  'PASSWORD_RESET_ISSUED': 'Password Reset Issued',
}

function applyFilters() {
  pagination.value.page = 1
  loadReport()
}

function clearFilters() {
  filters.value = { event_code: '', outcome: '', actor_id: '', target_id: '', date_from: '', date_to: '' }
  pagination.value.page = 1
  loadReport()
}

function goToPage(page) {
  pagination.value.page = page
  loadReport()
}
</script>

<template>
  <div class="module-page audit-report-page">
    <div class="page-heading">
      <div>
        <h1>Audit & Compliance Report</h1>
        <p class="page-subtitle">Principal actions, permission changes, exam corrections, certificates, fee operations & login history</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height:200px;">
      <i class="pi pi-spin pi-spinner" style="font-size:2rem;"></i>
    </div>

    <div v-else-if="error" class="notice error-notice" role="alert">
      <i class="pi pi-exclamation-triangle"></i> {{ error }}
      <button class="p-button p-button-sm p-button-outlined ml-2" @click="loadReport">Retry</button>
    </div>

    <div v-else-if="data" class="audit-report">
      <!-- Tab Navigation -->
      <div class="report-tabs">
        <button v-for="tab in tabs" :key="tab.id"
          :class="['tab-btn', { active: activeTab === tab.id }]"
          @click="activeTab = tab.id">
          <i :class="tab.icon"></i> {{ tab.label }}
        </button>
      </div>

      <!-- Audit Logs Tab -->
      <div v-if="activeTab === 'audit-logs'" class="tab-content">
        <section class="report-section">
          <h2>Audit Log</h2>
          <div class="filters-bar">
            <div class="filters-row">
              <div class="filter-field">
                <label>Event Code</label>
                <select v-model="filters.event_code" class="p-inputtext" @change="applyFilters">
                  <option value="">All Events</option>
                  <option v-for="(label, code) in eventCodeLabels" :key="code" :value="code">{{ label }} ({{ code }})</option>
                </select>
              </div>
              <div class="filter-field">
                <label>Outcome</label>
                <select v-model="filters.outcome" class="p-inputtext" @change="applyFilters">
                  <option value="">All</option>
                  <option value="SUCCESS">Success</option>
                  <option value="DENIED">Denied</option>
                  <option value="FAILURE">Failure</option>
                </select>
              </div>
              <div class="filter-field">
                <label>Actor ID</label>
                <input v-model="filters.actor_id" type="number" class="p-inputtext" placeholder="User ID" @change="applyFilters" />
              </div>
              <div class="filter-field">
                <label>Target ID</label>
                <input v-model="filters.target_id" type="number" class="p-inputtext" placeholder="Target User ID" @change="applyFilters" />
              </div>
              <div class="filter-field">
                <label>Date From</label>
                <input v-model="filters.date_from" type="date" class="p-inputtext" @change="applyFilters" />
              </div>
              <div class="filter-field">
                <label>Date To</label>
                <input v-model="filters.date_to" type="date" class="p-inputtext" @change="applyFilters" />
              </div>
              <div class="filter-field actions">
                <button class="p-button p-button-outlined" @click="clearFilters"><i class="pi pi-filter-slash"></i> Clear</button>
              </div>
            </div>
          </div>

          <DataTable :value="data.audit_logs" responsive-layout="scroll" class="erp-table" :loading="loading" :paginator="true" :rows="pagination.limit" :totalRecords="pagination.total" :rowsPerPageOptions="[50, 100, 200]" @page="goToPage($event.page + 1)">
            <Column field="id" header="ID" :sortable="true" style="width: 80px" />
            <Column field="event_code" header="Event" :sortable="true" style="width: 280px">
              <template #body="{ data }"><span class="event-code">{{ eventCodeLabels[data.event_code] || data.event_code }}</span></template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="actor_username" header="Actor" :sortable="true" style="width: 180px" />
            <Column field="target_username" header="Target" :sortable="true" style="width: 180px" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
            <Column field="ip_address" header="IP" style="width: 140px" />
          </DataTable>
        </section>
      </div>

      <!-- Principal Actions Tab -->
      <div v-if="activeTab === 'principal'" class="tab-content">
        <section class="report-section">
          <h2>Principal Actions Summary</h2>
          <DataTable :value="data.principal_actions" responsive-layout="scroll" class="erp-table" sort-field="count" :sort-order="-1">
            <Column field="event_code" header="Action" :sortable="true" style="width: 350px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>
        </section>
      </div>

      <!-- Permission Changes Tab -->
      <div v-if="activeTab === 'permissions'" class="tab-content">
        <section class="report-section">
          <h2>Permission Changes (Last 100)</h2>
          <DataTable :value="data.permission_changes" responsive-layout="scroll" class="erp-table" sort-field="occurred_at" :sort-order="-1">
            <Column field="event_code" header="Action" :sortable="true" style="width: 300px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="actor_username" header="Actor" :sortable="true" />
            <Column field="target_username" header="Target User" :sortable="true" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Exam Corrections Tab -->
      <div v-if="activeTab === 'exam-corrections'" class="tab-content">
        <section class="report-section">
          <h2>Exam Result Corrections (Last 100)</h2>
          <DataTable :value="data.exam_corrections" responsive-layout="scroll" class="erp-table" sort-field="corrected_at" :sort-order="-1">
            <Column field="trainee_name" header="Trainee" :sortable="true" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="course_year" header="Year" :sortable="true" style="width: 80px" />
            <Column field="attempt_number" header="Attempt" :sortable="true" style="width: 100px" />
            <Column field="attempt_type" header="Type" :sortable="true" style="width: 120px" />
            <Column field="corrected_by" header="Corrected By" :sortable="true" />
            <Column field="corrected_at" header="Corrected At" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.corrected_at) }}</template>
            </Column>
            <Column field="reason" header="Reason" :sortable="true" style="width: 300px" />
          </DataTable>
        </section>
      </div>

      <!-- Certificate Issues Tab -->
      <div v-if="activeTab === 'certificates'" class="tab-content">
        <section class="report-section">
          <h2>Certificates Issued (Last 100)</h2>
          <DataTable :value="data.certificate_issues" responsive-layout="scroll" class="erp-table" sort-field="issued_on" :sort-order="-1">
            <Column field="certificate_number" header="NTC Number" :sortable="true" style="width: 200px" />
            <Column field="trainee_name" header="Trainee" :sortable="true" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="issued_by" header="Issued By" :sortable="true" />
            <Column field="issued_on" header="Issue Date" :sortable="true" style="width: 140px" />
          </DataTable>
        </section>
      </div>

      <!-- Fee Sensitive Ops Tab -->
      <div v-if="activeTab === 'fee-ops'" class="tab-content">
        <section class="report-section">
          <h2>Fee Sensitive Operations (Last 100)</h2>
          <DataTable :value="data.fee_sensitive_ops" responsive-layout="scroll" class="erp-table" sort-field="occurred_at" :sort-order="-1">
            <Column field="event_code" header="Operation" :sortable="true" style="width: 350px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="actor_username" header="Actor" :sortable="true" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Login History Tab -->
      <div v-if="activeTab === 'login-history'" class="tab-content">
        <section class="report-section">
          <h2>Login History (Last 100)</h2>
          <DataTable :value="data.login_history" responsive-layout="scroll" class="erp-table" sort-field="attempted_at" :sort-order="-1">
            <Column field="username" header="User" :sortable="true" />
            <Column field="email" header="Email" :sortable="true" style="width: 250px" />
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 150px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="attempted_at" header="Attempted At" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.attempted_at) }}</template>
            </Column>
            <Column field="ip_address" header="IP" style="width: 140px" />
            <Column field="user_agent_summary" header="User Agent" style="width: 300px" />
          </DataTable>
        </section>
      </div>

      <!-- Event Summary Tab -->
      <div v-if="activeTab === 'event-summary'" class="tab-content">
        <section class="report-section">
          <h2>Event Code Summary (All Time)</h2>
          <DataTable :value="data.event_summary" responsive-layout="scroll" class="erp-table" sort-field="count" :sort-order="-1">
            <Column field="event_code" header="Event" :sortable="true" style="width: 400px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)"></Tag></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>
        </section>
      </div>
    </div>
  </div>
</template>

<script>
const tabs = [
  { id: 'audit-logs', label: 'Audit Logs', icon: 'pi pi-list' },
  { id: 'principal', label: 'Principal Actions', icon: 'pi pi-user' },
  { id: 'permissions', label: 'Permission Changes', icon: 'pi pi-shield' },
  { id: 'exam-corrections', label: 'Exam Corrections', icon: 'pi pi-pencil' },
  { id: 'certificates', label: 'Certificates Issued', icon: 'pi pi-verified' },
  { id: 'fee-ops', label: 'Fee Sensitive Ops', icon: 'pi pi-money-bill' },
  { id: 'login-history', label: 'Login History', icon: 'pi pi-sign-in' },
  { id: 'event-summary', label: 'Event Summary', icon: 'pi pi-chart-bar' },
]

export default {
  data() { return { tabs } },
  methods: {
    getOutcomeColor(outcome) {
      const colors = { SUCCESS: 'success', DENIED: 'danger', FAILURE: 'warn' }
      return colors[outcome] || 'secondary'
    },
    formatNumber(n) { return Number(n ?? 0).toLocaleString() },
  },
}
</script>

<style scoped>
.audit-report-page .report-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.audit-report-page .tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.audit-report-page .tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.audit-report-page .tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.audit-report-page .tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.audit-report-page .report-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.audit-report-page .report-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }

/* Filters Bar */
.filters-bar { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; margin-bottom: 1.5rem; }
.filters-row { display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
.filter-field { display: flex; flex-direction: column; gap: 0.375rem; min-width: 140px; flex: 1; }
.filter-field label { font-size: 0.75rem; font-weight: 600; color: var(--text-color-secondary); text-transform: uppercase; letter-spacing: 0.5px; }
.filter-field .p-inputtext { padding: 0.5rem 0.75rem; }
.filter-field.actions { flex: 0 0 auto; }

/* Event Code Label */
.event-code { font-family: monospace; font-size: 0.8125rem; color: var(--text-color-secondary); }

/* Responsive */
@media (max-width: 768px) {
  .audit-report-page .report-tabs { justify-content: center; }
  .audit-report-page .filters-row { flex-direction: column; align-items: stretch; }
  .audit-report-page .filter-field { min-width: 100%; }
}
</style>