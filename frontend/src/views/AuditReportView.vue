<script setup>
import { onMounted, ref, computed } from 'vue'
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
const tableFirst = computed(() => (pagination.value.page - 1) * pagination.value.limit)
let requestVersion = 0

const allTabs = [
  { id: 'audit-logs', label: 'Audit Logs', icon: 'pi pi-list' },
  { id: 'principal', label: 'Principal Actions', icon: 'pi pi-user' },
  { id: 'permissions', label: 'Permission Changes', icon: 'pi pi-shield' },
  { id: 'exam-corrections', label: 'Exam Corrections', icon: 'pi pi-pencil' },
  { id: 'certificates', label: 'Certificates Issued', icon: 'pi pi-verified' },
  { id: 'fee-ops', label: 'Fee Sensitive Ops', icon: 'pi pi-money-bill' },
  { id: 'login-history', label: 'Login History', icon: 'pi pi-sign-in' },
  { id: 'event-summary', label: 'Event Summary', icon: 'pi pi-chart-bar' },
]
const tabs = computed(() => allTabs.filter(tab => {
  if (!data.value) return true
  if (tab.id === 'exam-corrections') return data.value.exam_corrections !== null
  if (tab.id === 'certificates') return data.value.certificate_issues !== null
  if (tab.id === 'fee-ops') return data.value.fee_sensitive_ops !== null
  return true
}))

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
  'ADMISSION_RESUBMITTED': 'Admission Resubmitted', 'ADMISSION_UPDATED_AFTER_APPROVAL': 'Admission Updated After Approval',
  'ADMISSION_PORTAL_SENT_BACK': 'Portal Sent Back', 'ADMISSION_PORTAL_DET_UPLOADED': 'Portal DET Uploaded (SRN)',
  'ADMISSION_PORTAL_MIGRATED': 'Portal Migrated (legacy)',
  'ADMISSION_PORTAL_SIDH_VERIFIED': 'Portal SIDH Verified',
  'SEAT_RELEASED': 'Seat Freed (admissions open)', 'SEAT_KEPT_OCCUPIED': 'Seat Kept Occupied (admissions closed)',
  'ENROLLMENT_COMPLETED': 'Enrollment Completed', 'ENROLLMENT_WITHDRAWN': 'Enrollment Withdrawn',
  'ENROLLMENT_CANCELLED': 'Enrollment Cancelled',
  'EXAM_ATTEMPT_RECORDED': 'Exam Recorded', 'EXAM_RESULT_CORRECTED': 'Exam Corrected',
  'ENROLLMENT_REOPENED_AFTER_RESULT_CORRECTION': 'Enrollment Reopened After Result Correction',
  'STUDENT_CREATED': 'Trainee Record Created', 'STUDENT_PROFILE_VIEW': 'Student Viewed Profile', 'STUDENT_ADMISSION_VIEW': 'Student Viewed Admission',
  'ADMISSION_EMAIL_RECORDED': 'Trainee Email Recorded', 'INSTITUTE_ACCESS': 'Institute Access', 'STEP_UP': 'Password Confirmation',
  'LOGIN_FAILURE_THRESHOLD': 'Too Many Failed Logins', 'BULK_ADMISSION_IMPORT_STARTED': 'Admission Import Started',
  'BULK_PAYMENT_POSTING_STARTED': 'Batch Payments Started', 'BULK_WAIVER_REQUEST_STARTED': 'Batch Waivers Started', 'BULK_REFUND_REQUEST_STARTED': 'Batch Refunds Started', 'BULK_OPERATION_PROCESSED': 'Bulk Operation Processed', 'BULK_OPERATION_CANCELLED': 'Bulk Operation Cancelled',
  'CERTIFICATE_AUTHORITY_CREATED': 'Certificate Authority Added', 'CERTIFICATE_AUTHORITY_UPDATED': 'Certificate Authority Updated', 'CERTIFICATE_AUTHORITY_DELETED': 'Certificate Authority Deleted',
  'FEE_ACCOUNT_PENDING_STRUCTURE': 'Fee Account Waiting for Structure', 'FEE_STRUCTURE_EXPIRED': 'Fee Structure Expired',
  'STUDENT_EXAM_RESULTS_VIEW': 'Student Viewed Exam Results', 'STUDENT_CERTIFICATE_VIEW': 'Student Viewed Certificate',
  'CERTIFICATE_DRAFT_SAVED': 'Certificate Draft', 'CERTIFICATE_ISSUED': 'Certificate Issued',
  'CERTIFICATE_CORRECTED': 'Certificate Corrected', 'STUDENT_ACTIVATION_RESENT': 'Student Activation Link Sent Again',
  'FEE_ACCOUNT_OPENED': 'Fee Account Opened', 'FEE_ACCOUNT_RECOVERY_OPENED': 'Fee Account Recovery',
  'FEE_ACCOUNT_CLOSED': 'Fee Account Closed', 'FEE_ACCOUNT_REOPENED': 'Fee Account Reopened',
  'FEE_STRUCTURE_ACTIVATED': 'Fee Structure Activated', 'FEE_STRUCTURE_UPDATED': 'Fee Structure Draft Updated', 'FEE_STRUCTURE_DELETED': 'Fee Structure Draft Deleted', 'FEE_STRUCTURE_WITHDRAWN': 'Fee Structure Activation Withdrawn', 'FEE_HEAD_CREATED': 'Fee Head Created', 'FEE_HEAD_UPDATED': 'Fee Head Updated',
  'FEE_PAYMENT_POSTED': 'Payment Posted', 'FEE_WAIVER_APPROVED': 'Waiver Approved',
  'FEE_REFUND_APPROVED': 'Refund Approved', 'FEE_REFUND_PAID': 'Refund Paid',
  'FEE_REVERSAL_APPROVED': 'Reversal Approved', 'FEE_REVERSAL_EXECUTED': 'Reversal Executed',
  'FEE_ADJUSTMENT_APPROVED': 'Adjustment Approved', 'DUE_DATE_CHANGED': 'Due Date Changed', 'FEE_REMINDERS_QUEUED': 'Fee Reminders Sent', 'INSTITUTE_MAILBOX_SAVED': 'College Email Saved', 'MESSAGE_SENDER_SAVED': 'College SMS or WhatsApp Saved', 'REMINDER_MESSAGE_SAVED': 'Reminder Message Changed', 'MESSAGE_TYPE_SAVED': 'Message Type Saved', 'MESSAGE_TYPE_DELETED': 'Message Type Deleted', 'MESSAGES_QUEUED': 'Messages Sent',
  'CASH_DRAWER_OPENED': 'Cash Drawer Opened', 'CASH_DRAWER_CLOSED': 'Cash Drawer Closed',
  'CASH_DRAWER_ADJUSTED': 'Cash Drawer Adjusted',
  'STUDENT_FEE_ACCOUNT_VIEW': 'Student Viewed Fee Account', 'STUDENT_PAYMENT_HISTORY_VIEW': 'Student Viewed Payment History',
  'FEE_WAIVER_REJECTED': 'Waiver Rejected', 'FEE_ADJUSTMENT_REJECTED': 'Adjustment Rejected',
  'FEE_REFUND_REJECTED': 'Refund Rejected', 'FEE_REFUND_CANCELLED': 'Refund Cancelled',
  'FEE_REVERSAL_REJECTED': 'Reversal Rejected', 'FEE_REVERSAL_CANCELLED': 'Reversal Cancelled',
  'AADHAAR_VIEWED': 'Full Aadhaar Viewed', 'BANK_ACCOUNT_VIEWED': 'Full Bank Account Viewed',
  'TEMPORARY_PASSWORD_CHANGED': 'Temp Password Changed', 'PASSWORD_RESET': 'Password Reset',
  'PASSWORD_RESET_ISSUED': 'Password Reset Issued',
}

const eventOptions = Object.entries(eventCodeLabels).map(([value, label]) => ({ value, label: `${label} (${value})` }))
const outcomeOptions = [
  { value: 'SUCCESS', label: 'Success' },
  { value: 'DENIED', label: 'Denied' },
  { value: 'FAILURE', label: 'Failure' },
]

async function loadReport() {
  if (!session.activeInstitute?.id) {
    loading.value = false
    return
  }
  const version = ++requestVersion
  try {
    loading.value = true
    error.value = ''
    const params = new URLSearchParams()
    Object.entries(filters.value).forEach(([k, v]) => { if (v) params.set(k, v) })
    params.set('limit', String(pagination.value.limit))
    params.set('offset', String((pagination.value.page - 1) * pagination.value.limit))
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/audit-report?${params.toString()}`)
    if (version !== requestVersion) return
    data.value = res
    pagination.value.total = res.pagination?.total || 0
  } catch (e) {
    if (version !== requestVersion) return
    error.value = e.message || 'Failed to load audit report'
  } finally {
    if (version === requestVersion) loading.value = false
  }
}

onMounted(() => {
  loadReport()
})

const getOutcomeColor = (outcome) => {
  const colors = { SUCCESS: 'success', DENIED: 'danger', FAILURE: 'warn' }
  return colors[outcome] || 'secondary'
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

function goToPage(event) {
  const limit = Number(event.rows) > 0 ? Number(event.rows) : pagination.value.limit
  const first = Number(event.first) > 0 ? Number(event.first) : 0
  pagination.value.limit = limit
  pagination.value.page = Math.floor(first / limit) + 1
  loadReport()
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Audit &amp; Compliance Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Principal actions, permission changes, exam corrections, certificates, fee operations &amp; login history</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height: 200px;">
      <i class="pi pi-spin pi-spinner" style="font-size: 2rem;" aria-label="Loading report"></i>
    </div>

    <Message v-else-if="error" severity="error" class="error-notice" :closable="false" role="alert">
      <span class="flex align-items-center gap-2">
        <i class="pi pi-exclamation-triangle" aria-hidden="true"></i>
        <span class="flex-1">{{ error }}</span>
        <Button label="Retry" size="small" variant="outlined" @click="loadReport" />
      </span>
    </Message>

    <div v-else-if="data" class="flex flex-column gap-4">
      <Tabs v-model:value="activeTab">
        <TabList>
          <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id">
            <i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}
          </Tab>
        </TabList>
      </Tabs>

      <!-- Audit Logs Tab -->
      <Card v-if="activeTab === 'audit-logs'">
        <template #title>Audit Log</template>
        <template #content>
          <div class="grid mb-3">
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label id="audit-event-code-label">Event Code</label>
              <Select aria-labelledby="audit-event-code-label" v-model="filters.event_code" :options="eventOptions" option-label="label" option-value="value" placeholder="All Events" show-clear filter fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label id="audit-outcome-label">Outcome</label>
              <Select aria-labelledby="audit-outcome-label" v-model="filters.outcome" :options="outcomeOptions" option-label="label" option-value="value" placeholder="All" show-clear fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label for="audit-actor-id">Actor ID</label>
              <InputText id="audit-actor-id" v-model="filters.actor_id" type="number" placeholder="User ID" @change="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label for="audit-target-id">Target ID</label>
              <InputText id="audit-target-id" v-model="filters.target_id" type="number" placeholder="Target User ID" @change="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label for="audit-date-from">Date From</label>
              <InputText id="audit-date-from" v-model="filters.date_from" type="date" @change="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label for="audit-date-to">Date To</label>
              <InputText id="audit-date-to" v-model="filters.date_to" type="date" @change="applyFilters" />
            </div>
            <div class="col-12 flex">
              <Button label="Clear" icon="pi pi-filter-slash" variant="outlined" @click="clearFilters" />
            </div>
          </div>

          <DataTable :value="data.audit_logs" responsive-layout="scroll" :loading="loading" :lazy="true" :first="tableFirst" :paginator="true" :rows="pagination.limit" :total-records="pagination.total" :rows-per-page-options="[50, 100, 200]" @page="goToPage">
            <Column field="event_code" header="Event" :sortable="true" style="width: 280px">
              <template #body="{ data }"><span class="font-mono text-sm text-color-secondary">{{ eventCodeLabels[data.event_code] || data.event_code }}</span></template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="actor_username" header="Actor" :sortable="true" style="width: 180px" />
            <Column field="target_username" header="Target" :sortable="true" style="width: 180px" />
            <Column field="record_label" header="Record" style="width: 240px" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
            <Column field="ip_address" header="IP" style="width: 140px" />
          </DataTable>
        </template>
      </Card>

      <!-- Principal Actions Tab -->
      <Card v-if="activeTab === 'principal'">
        <template #title>Principal Actions Summary</template>
        <template #content>
          <DataTable :value="data.principal_actions" responsive-layout="scroll" sort-field="count" :sort-order="-1">
            <Column field="event_code" header="Action" :sortable="true" style="width: 350px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>
        </template>
      </Card>

      <!-- Permission Changes Tab -->
      <Card v-if="activeTab === 'permissions'">
        <template #title>Permission Changes (Last 100)</template>
        <template #content>
          <DataTable :value="data.permission_changes" responsive-layout="scroll" sort-field="occurred_at" :sort-order="-1">
            <Column field="event_code" header="Action" :sortable="true" style="width: 300px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="actor_username" header="Actor" :sortable="true" />
            <Column field="target_username" header="Target User" :sortable="true" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Exam Corrections Tab -->
      <Card v-if="activeTab === 'exam-corrections' && data.exam_corrections">
        <template #title>Exam Result Corrections (Last 100)</template>
        <template #content>
          <DataTable :value="data.exam_corrections" responsive-layout="scroll" sort-field="corrected_at" :sort-order="-1">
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
        </template>
      </Card>

      <!-- Certificate Issues Tab -->
      <Card v-if="activeTab === 'certificates' && data.certificate_issues">
        <template #title>Certificates Issued (Last 100)</template>
        <template #content>
          <DataTable :value="data.certificate_issues" responsive-layout="scroll" sort-field="issued_on" :sort-order="-1">
            <Column field="certificate_number" header="NTC Number" :sortable="true" style="width: 200px" />
            <Column field="trainee_name" header="Trainee" :sortable="true" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="issued_by" header="Issued By" :sortable="true" />
            <Column field="issued_on" header="Issue Date" :sortable="true" style="width: 140px" />
          </DataTable>
        </template>
      </Card>

      <!-- Fee Sensitive Ops Tab -->
      <Card v-if="activeTab === 'fee-ops' && data.fee_sensitive_ops">
        <template #title>Fee Sensitive Operations (Last 100)</template>
        <template #content>
          <DataTable :value="data.fee_sensitive_ops" responsive-layout="scroll" sort-field="occurred_at" :sort-order="-1">
            <Column field="event_code" header="Operation" :sortable="true" style="width: 350px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="record_label" header="Record" :sortable="true" />
            <Column field="actor_username" header="Actor" :sortable="true" />
            <Column field="occurred_at" header="Timestamp" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.occurred_at) }}</template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Login History Tab -->
      <Card v-if="activeTab === 'login-history'">
        <template #title>Login History (Last 100)</template>
        <template #content>
          <DataTable :value="data.login_history" responsive-layout="scroll" sort-field="attempted_at" :sort-order="-1">
            <Column field="username" header="User" :sortable="true" />
            <Column field="email" header="Email" :sortable="true" style="width: 250px" />
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 150px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="attempted_at" header="Attempted At" :sortable="true" style="width: 200px">
              <template #body="{ data }">{{ formatIst(data.attempted_at) }}</template>
            </Column>
            <Column field="ip_address" header="IP" style="width: 140px" />
            <Column field="user_agent_summary" header="User Agent" style="width: 300px" />
          </DataTable>
        </template>
      </Card>

      <!-- Event Summary Tab -->
      <Card v-if="activeTab === 'event-summary'">
        <template #title>Event Code Summary (All Time)</template>
        <template #content>
          <DataTable :value="data.event_summary" responsive-layout="scroll" sort-field="count" :sort-order="-1">
            <Column field="event_code" header="Event" :sortable="true" style="width: 400px">
              <template #body="{ data }">{{ eventCodeLabels[data.event_code] || data.event_code }}</template>
            </Column>
            <Column field="outcome" header="Outcome" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.outcome" :severity="getOutcomeColor(data.outcome)" /></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>
        </template>
      </Card>
    </div>

    <Message v-else severity="info" :closable="false">Select an institute to view the audit and compliance report.</Message>
  </div>
</template>
