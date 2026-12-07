<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'

const router = useRouter()
const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const profile = ref(null)
const activeTab = ref('dashboard')
const admission = ref(null)
const feeAccounts = ref([])
const examResults = ref([])
const certificates = ref([])
const paymentHistory = ref([])

async function loadProfile() {
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet('/api/student/profile')
    profile.value = res.data
  } catch (e) {
    error.value = e.message || 'Failed to load profile'
  } finally {
    loading.value = false
  }
}

async function loadTabData(tab) {
  if (!profile.value?.student_id) return
  try {
    loading.value = true
    error.value = ''
    
    if (tab === 'admission') {
      const res = await apiGet('/api/student/admission')
      admission.value = res.data
    } else if (tab === 'fees') {
      const res = await apiGet('/api/student/fee-account')
      feeAccounts.value = res.data
    } else if (tab === 'exams') {
      const res = await apiGet('/api/student/exam-results')
      examResults.value = res.data
    } else if (tab === 'certificates') {
      const res = await apiGet('/api/student/certificates')
      certificates.value = res.data
    } else if (tab === 'payments') {
      const res = await apiGet('/api/student/payment-history')
      paymentHistory.value = res.data
    }
  } catch (e) {
    error.value = e.message || `Failed to load ${tab} data`
  } finally {
    loading.value = false
  }
}

async function loadDashboard() {
  await loadProfile()
  if (profile.value) {
    await loadTabData('admission')
  }
}

onMounted(() => {
  loadDashboard()
})

const tabs = [
  { id: 'dashboard', label: 'Dashboard', icon: 'pi pi-home' },
  { id: 'admission', label: 'Admission', icon: 'pi pi-id-card' },
  { id: 'fees', label: 'Fee Account', icon: 'pi pi-wallet' },
  { id: 'exams', label: 'Exam Results', icon: 'pi pi-graduation-cap' },
  { id: 'certificates', label: 'Certificates', icon: 'pi pi-verified' },
  { id: 'payments', label: 'Payment History', icon: 'pi pi-history' },
]

const formatDate = (date) => date ? formatIst(date).split(' ')[0] : '—'

const getStatusColor = (status) => {
  const colors = { 
    APPROVED: 'success', PENDING: 'info', CORRECTION_REQUIRED: 'warn', 
    REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary',
    ACTIVE: 'success', COMPLETED: 'success', WITHDRAWN: 'warn', CANCELLED: 'danger',
    OPEN: 'success', CLOSED: 'secondary', PENDING_STRUCTURE: 'warn',
    PASS: 'success', FAIL: 'danger', ABSENT: 'warn', ISSUED: 'success', NOT_ISSUED: 'warn'
  }
  return colors[status] || 'secondary'
}

function navigateToApp(path) {
  router.push(`${prefix.value}${path}`)
}
</script>

<template>
  <div class="student-portal">
    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height: 300px;">
      <i class="pi pi-spin pi-spinner" style="font-size: 2rem;"></i>
    </div>

    <div v-else-if="error" class="notice error-notice" role="alert">
      <i class="pi pi-exclamation-triangle"></i> {{ error }}
      <button class="p-button p-button-sm p-button-outlined ml-2" @click="loadDashboard">Retry</button>
    </div>

    <div v-else-if="profile" class="student-portal-content">
      <!-- Header -->
      <div class="student-header">
        <div class="student-info">
          <div class="student-avatar">{{ (profile.full_name || 'S').charAt(0).toUpperCase() }}</div>
          <div>
            <h2>{{ profile.full_name }}</h2>
            <p class="text-muted">{{ profile.institute_name }} ({{ profile.mis_code }})</p>
          </div>
        </div>
        <div class="student-meta">
          <Tag :value="profile.enrollment_status || 'No active enrollment'" :severity="getStatusColor(profile.enrollment_status)" />
          <span v-if="profile.batch_code" class="ml-2">Batch: {{ profile.batch_code }}</span>
          <span v-if="profile.trade_name" class="ml-2">{{ profile.trade_name }}</span>
        </div>
      </div>

      <!-- Tab Navigation -->
      <div class="student-tabs">
        <button v-for="tab in tabs" :key="tab.id"
          :class="['tab-btn', { active: activeTab === tab.id }]"
          @click="activeTab = tab.id; loadTabData(tab.id)">
          <i :class="tab.icon"></i> {{ tab.label }}
        </button>
      </div>

      <!-- Dashboard Tab -->
      <div v-if="activeTab === 'dashboard'" class="tab-content">
        <div class="dashboard-grid">
          <div class="metric-card">
            <div class="metric-icon"><i class="pi pi-id-card"></i></div>
            <div class="metric-content">
              <div class="metric-label">Admission Status</div>
              <div class="metric-value"><Tag :value="admission?.admission_status || 'Not found'" :severity="getStatusColor(admission?.admission_status)" /></div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon"><i class="pi pi-wallet"></i></div>
            <div class="metric-content">
              <div class="metric-label">Fee Balance</div>
              <div class="metric-value">{{ feeAccounts.length ? rupee(feeAccounts[0]?.balance || 0) : '—' }}</div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon"><i class="pi pi-graduation-cap"></i></div>
            <div class="metric-content">
              <div class="metric-label">Exam Results</div>
              <div class="metric-value">{{ examResults.length }}</div>
            </div>
          </div>
          <div class="metric-card">
            <div class="metric-icon"><i class="pi pi-verified"></i></div>
            <div class="metric-content">
              <div class="metric-label">Certificates</div>
              <div class="metric-value">{{ certificates.length }}</div>
            </div>
          </div>
        </div>

        <div class="dashboard-section">
          <h3>Recent Activity</h3>
          <div v-if="paymentHistory.length" class="activity-list">
            <div v-for="p in paymentHistory.slice(0, 5)" :key="p.id" class="activity-item">
              <div class="activity-icon"><i class="pi pi-money-bill"></i></div>
              <div class="activity-content">
                <div class="activity-title">Payment {{ p.payment_number }}</div>
                <div class="activity-meta">{{ rupee(p.amount) }} · {{ p.payment_method }} · {{ formatDate(p.payment_date) }}</div>
              </div>
            </div>
          </div>
          <div v-else class="text-center text-muted py-3">No recent payments</div>
        </div>
      </div>

      <!-- Admission Tab -->
      <div v-if="activeTab === 'admission'" class="tab-content">
        <div v-if="admission" class="admission-detail">
          <div class="detail-grid">
            <div class="detail-item"><label>Application Number</label><strong>{{ admission.application_number || '—' }}</strong></div>
            <div class="detail-item"><label>Admission Status</label><Tag :value="admission.admission_status" :severity="getStatusColor(admission.admission_status)" /></div>
            <div class="detail-item"><label>Portal Status</label><Tag :value="admission.portal_status" :severity="getStatusColor(admission.portal_status)" /></div>
            <div class="detail-item"><label>PRN</label><strong>{{ admission.prn || 'Not issued' }}</strong></div>
            <div class="detail-item"><label>SRN</label><strong>{{ admission.state_registration_number || 'Not issued' }}</strong></div>
            <div class="detail-item"><label>Admission Date</label><strong>{{ formatDate(admission.admitted_on) }}</strong></div>
            <div class="detail-item"><label>Batch</label><strong>{{ admission.batch_code }}</strong></div>
            <div class="detail-item"><label>Trade</label><strong>{{ admission.trade_name }}</strong></div>
            <div class="detail-item"><label>Course Duration</label><strong>{{ admission.duration_months }} months</strong></div>
            <div class="detail-item"><label>Session</label><strong>{{ admission.session_year }} ({{ admission.session_code }})</strong></div>
            <div class="detail-item"><label>Aadhaar</label><strong>{{ admission.uid_masked }}</strong></div>
          </div>
        </div>
        <div v-else class="text-center text-muted py-4">No admission data found</div>
      </div>

      <!-- Fees Tab -->
      <div v-if="activeTab === 'fees'" class="tab-content">
        <div v-if="feeAccounts.length" class="fee-accounts">
          <div v-for="account in feeAccounts" :key="account.fee_account_id" class="account-card">
            <div class="account-header">
              <div>
                <h4>Fee Account #{{ account.fee_account_id }}</h4>
                <Tag :value="account.account_status" :severity="getStatusColor(account.account_status)" class="ml-2" />
              </div>
              <div class="account-balance" :class="{ 'negative': Number(account.balance) > 0 }">
                {{ Number(account.balance) > 0 ? 'Outstanding' : 'Credit' }}: {{ rupee(account.balance) }}
              </div>
            </div>
            <div v-if="account.charges?.length" class="charges-table">
              <table class="erp-table-sm">
                <thead><tr><th>Fee Head</th><th>Charged</th><th>Paid</th><th>Waived</th><th>Adjusted</th><th>Outstanding</th></tr></thead>
                <tbody>
                  <tr v-for="charge in account.charges" :key="charge.id">
                    <td>{{ charge.head_name }}</td>
                    <td>{{ rupee(charge.amount) }}</td>
                    <td>{{ rupee(charge.paid) }}</td>
                    <td>{{ rupee(charge.waived) }}</td>
                    <td>{{ rupee(charge.adjusted) }}</td>
                    <td :class="{ 'text-red-600': Number(charge.amount) - Number(charge.paid) - Number(charge.waived) + Number(charge.adjusted) > 0 }">
                      {{ rupee(Number(charge.amount) - Number(charge.paid) - Number(charge.waived) + Number(charge.adjusted)) }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-if="account.next_due_date" class="due-date">
              <i class="pi pi-calendar"></i> Next Due: {{ formatDate(account.next_due_date) }}
            </div>
          </div>
        </div>
        <div v-else class="text-center text-muted py-4">No fee accounts found</div>
      </div>

      <!-- Exams Tab -->
      <div v-if="activeTab === 'exams'" class="tab-content">
        <div v-if="examResults.length" class="exam-results">
          <div v-for="attempt in examResults" :key="attempt.id" class="exam-attempt-card">
            <div class="attempt-header">
              <div>
                <h4>{{ attempt.batch_code }} - {{ attempt.trade_name }}</h4>
                <span class="text-muted">Year {{ attempt.course_year }} · Attempt {{ attempt.attempt_number }} ({{ attempt.attempt_type }})</span>
              </div>
              <Tag :value="attempt.result_status" :severity="getStatusColor(attempt.result_status)" />
            </div>
            <div class="attempt-details">
              <div class="detail-row"><label>Exam Date</label><span>{{ formatDate(attempt.exam_date) }}</span></div>
              <div class="detail-row"><label>Result Declared</label><span>{{ formatDate(attempt.result_declared_on) }}</span></div>
              <div class="detail-row" v-if="attempt.attendance_percentage"><label>Attendance</label><span>{{ attempt.attendance_percentage }}%</span></div>
              <div class="detail-row" v-if="attempt.attendance_relaxation_reason"><label>Relaxation Reason</label><span>{{ attempt.attendance_relaxation_reason }}</span></div>
            </div>
            <div v-if="attempt.subjects?.length" class="subject-results">
              <h5>Subject Results</h5>
              <table class="erp-table-sm">
                <thead><tr><th>Subject</th><th>Max Marks</th><th>Obtained</th><th>Status</th></tr></thead>
                <tbody>
                  <tr v-for="sub in attempt.subjects" :key="sub.subject_name">
                    <td>{{ sub.subject_name }}</td>
                    <td>{{ sub.maximum_marks }}</td>
                    <td>{{ sub.marks_obtained }}</td>
                    <td><Tag :value="sub.result_status" :severity="getStatusColor(sub.result_status)" /></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
        <div v-else class="text-center text-muted py-4">No exam results found</div>
      </div>

      <!-- Certificates Tab -->
      <div v-if="activeTab === 'certificates'" class="tab-content">
        <div v-if="certificates.length" class="certificates-list">
          <div v-for="cert in certificates" :key="cert.id" class="certificate-card">
            <div class="cert-header">
              <h4>{{ cert.trade_name }} - {{ cert.batch_code }}</h4>
              <Tag :value="cert.issue_status" :severity="getStatusColor(cert.issue_status)" />
            </div>
            <div class="cert-details">
              <div class="detail-row"><label>Certificate Number</label><strong>{{ cert.certificate_number || 'Not issued' }}</strong></div>
              <div class="detail-row"><label>Issue Date</label><span>{{ formatDate(cert.issued_on) }}</span></div>
              <div class="detail-row"><label>Draft Number</label><span>{{ cert.draft_certificate_number || '—' }}</span></div>
            </div>
          </div>
        </div>
        <div v-else class="text-center text-muted py-4">No certificates found</div>
      </div>

      <!-- Payments Tab -->
      <div v-if="activeTab === 'payments'" class="tab-content">
        <div v-if="paymentHistory.length" class="payments-table">
          <table class="erp-table">
            <thead><tr><th>Receipt</th><th>Payment #</th><th>Amount</th><th>Method</th><th>Date</th><th>Status</th></tr></thead>
            <tbody>
              <tr v-for="p in paymentHistory" :key="p.id">
                <td>{{ p.receipt_number }}</td>
                <td>{{ p.payment_number }}</td>
                <td>{{ rupee(p.amount) }}</td>
                <td>{{ p.payment_method }}</td>
                <td>{{ formatDate(p.payment_date) }}</td>
                <td><Tag :value="p.status" :severity="getStatusColor(p.status)" /></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-else class="text-center text-muted py-4">No payment history found</div>
      </div>
    </div>
  </div>
</template>

<script>
const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

export default {
  methods: {
    getStatusColor(status) {
      const colors = { 
        APPROVED: 'success', PENDING: 'info', CORRECTION_REQUIRED: 'warn', 
        REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary',
        ACTIVE: 'success', COMPLETED: 'success', WITHDRAWN: 'warn', CANCELLED: 'danger',
        OPEN: 'success', CLOSED: 'secondary', PENDING_STRUCTURE: 'warn',
        PASS: 'success', FAIL: 'danger', ABSENT: 'warn', ISSUED: 'success', NOT_ISSUED: 'warn'
      }
      return colors[status] || 'secondary'
    },
    formatDate(date) { return date ? formatIst(date).split(' ')[0] : '—' },
    rupee(cents) { return `Rs. ${(Number(cents || 0) / 100).toFixed(2)}` }
  }
}
</script>

<style scoped>
.student-portal { padding: 1rem; }
.student-header { display: flex; justify-content: space-between; align-items: center; padding: 1.5rem; background: var(--surface-card); border-radius: var(--border-radius); margin-bottom: 1.5rem; box-shadow: var(--shadow-1); }
.student-info { display: flex; align-items: center; gap: 1rem; }
.student-avatar { width: 60px; height: 60px; border-radius: 50%; background: var(--primary-color); color: white; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; font-weight: 600; }
.student-info h2 { margin: 0; font-size: 1.25rem; }
.student-info p { margin: 0.25rem 0 0; font-size: 0.875rem; }
.student-meta { display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap; }
.student-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

/* Dashboard */
.dashboard-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 1.5rem; }
.metric-card { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.25rem; box-shadow: var(--shadow-1); display: flex; align-items: center; gap: 1rem; }
.metric-icon { width: 48px; height: 48px; border-radius: 50%; background: var(--primary-color); color: white; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; }
.metric-label { font-size: 0.875rem; color: var(--text-color-secondary); }
.metric-value { font-size: 1.5rem; font-weight: 600; }
.dashboard-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.dashboard-section h3 { margin: 0 0 1rem; }
.activity-list { display: flex; flex-direction: column; gap: 0.75rem; }
.activity-item { display: flex; gap: 1rem; padding: 1rem; background: var(--surface-card); border-radius: var(--border-radius); }
.activity-icon { width: 40px; height: 40px; border-radius: 50%; background: var(--primary-100); color: var(--primary-color); display: flex; align-items: center; justify-content: center; }
.activity-title { font-weight: 500; }
.activity-meta { font-size: 0.8125rem; color: var(--text-color-secondary); }

/* Admission Detail */
.admission-detail { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 1rem; }
.detail-item { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; }
.detail-item label { display: block; font-size: 0.75rem; font-weight: 600; color: var(--text-color-secondary); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.25rem; }
.detail-item strong { font-size: 1rem; color: var(--text-color); }

/* Fee Accounts */
.fee-accounts { display: flex; flex-direction: column; gap: 1.5rem; }
.account-card { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.account-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--surface-200); }
.account-header h4 { margin: 0; }
.account-balance { font-size: 1.25rem; font-weight: 600; color: var(--text-color); }
.account-balance.negative { color: var(--red-500); }
.charges-table { overflow-x: auto; }
.erp-table-sm { width: 100%; border-collapse: collapse; font-size: 0.8125rem; }
.erp-table-sm th, .erp-table-sm td { padding: 0.5rem 0.75rem; text-align: left; border-bottom: 1px solid var(--surface-200); }
.erp-table-sm th { font-weight: 600; color: var(--text-color-secondary); }
.due-date { margin-top: 1rem; padding-top: 1rem; border-top: 1px solid var(--surface-200); color: var(--text-color-secondary); display: flex; align-items: center; gap: 0.5rem; }

/* Exam Results */
.exam-results { display: flex; flex-direction: column; gap: 1rem; }
.exam-attempt-card { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.attempt-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 1rem; }
.attempt-header h4 { margin: 0; font-size: 1rem; }
.attempt-header span { font-size: 0.8125rem; color: var(--text-color-secondary); }
.attempt-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; margin-bottom: 1rem; }
.detail-row { background: var(--surface-card); border-radius: var(--border-radius); padding: 0.75rem; }
.detail-row label { display: block; font-size: 0.75rem; font-weight: 600; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.subject-results h5 { margin: 0 0 0.75rem; font-size: 0.875rem; }
.erp-table-sm { width: 100%; border-collapse: collapse; font-size: 0.8125rem; }

/* Certificates */
.certificates-list { display: flex; flex-direction: column; gap: 1rem; }
.certificate-card { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.cert-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1rem; }
.cert-header h4 { margin: 0; }
.cert-details { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; }

/* Payments */
.payments-table { overflow-x: auto; }
.erp-table { width: 100%; border-collapse: collapse; }
.erp-table th, .erp-table td { padding: 0.75rem 1rem; text-align: left; border-bottom: 1px solid var(--surface-200); }
.erp-table th { font-weight: 600; color: var(--text-color-secondary); }

/* Responsive */
@media (max-width: 768px) {
  .student-header { flex-direction: column; gap: 1rem; align-items: flex-start; }
  .student-tabs { justify-content: center; }
  .detail-grid, .cert-details, .attempt-details { grid-template-columns: 1fr; }
  .dashboard-grid { grid-template-columns: 1fr; }
}
</style>