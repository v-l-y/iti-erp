<script setup>
import { onMounted, onUnmounted, ref, computed, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet } from '../lib/api'
import { session, can } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)

const formatNumber = (n) => n?.toLocaleString?.() ?? '0'
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'

async function loadDashboard() {
  if (!session.activeInstitute?.id) return
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/dashboard`)
    data.value = res
  } catch (e) {
    error.value = e.message || 'Failed to load dashboard'
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  loadDashboard()
})

// Watch for institute changes
const unwatch = watch(() => session.activeInstitute?.id, () => {
  loadDashboard()
})

// Cleanup
onUnmounted(() => unwatch())

// Metric cards configuration
const metricCards = computed(() => {
  if (!data.value) return []
  const d = data.value
  return [
    { label: 'Active Enrollments', value: formatNumber(d.enrollments?.active_enrollments), icon: 'pi pi-users', color: 'primary', link: '/app/admissions?tab=enrollment' },
    { label: 'Pending Admissions', value: formatNumber(d.admissions?.pending_admissions), icon: 'pi pi-user-plus', color: 'warn', link: '/app/admissions?tab=application' },
    { label: 'Active Batches', value: formatNumber(d.batches?.active_batches), icon: 'pi pi-calendar', color: 'info', link: '/app/batches?tab=batches' },
    { label: 'Open Fee Accounts', value: formatNumber(d.fees?.open_accounts), icon: 'pi pi-wallet', color: 'success', link: '/app/fees?tab=accounts' },
    { label: 'Total Outstanding', value: rupee(d.fees?.total_outstanding ?? 0), icon: 'pi pi-money-bill', color: 'danger', link: '/app/fees?tab=accounts' },
    { label: 'Collected (30d)', value: rupee(d.fees?.collected_amount ?? 0), icon: 'pi pi-chart-line', color: 'primary', link: '/app/fees?tab=accounts' },
    { label: 'Exam Pass Rate', value: formatPercent(d.exams?.passed_attempts, d.exams?.total_attempts) + '%', icon: 'pi pi-graduation-cap', color: 'info', link: '/app/examinations?tab=attempts' },
    { label: 'Certificates Issued', value: formatNumber(d.certificates?.issued_certificates), icon: 'pi pi-verified', color: 'success', link: '/app/examinations?tab=certificates' },
    { label: 'Pending Waivers', value: formatNumber(d.pending_workflows?.waivers), icon: 'pi pi-file-edit', color: 'warn', link: '/app/fees?tab=waivers' },
    { label: 'Pending Refunds', value: formatNumber(d.pending_workflows?.refunds), icon: 'pi pi-undo', color: 'warn', link: '/app/fees?tab=refunds' },
    { label: 'Open Cash Drawers', value: formatNumber(d.cash_drawers?.open_drawers), icon: 'pi pi-box', color: 'secondary', link: '/app/fees?tab=cash' },
  ]
})

// Admission funnel
const admissionFunnel = computed(() => {
  if (!data.value?.admissions) return []
  const a = data.value.admissions
  const total = a.total_admissions || 1
  return [
    { label: 'Total Applications', value: a.total_admissions, pct: 100 },
    { label: 'Pending Review', value: a.pending_admissions, pct: (a.pending_admissions / total * 100).toFixed(1) },
    { label: 'Correction Required', value: a.correction_admissions, pct: (a.correction_admissions / total * 100).toFixed(1) },
    { label: 'Approved', value: a.approved_admissions, pct: (a.approved_admissions / total * 100).toFixed(1) },
    { label: 'Rejected', value: a.rejected_admissions, pct: (a.rejected_admissions / total * 100).toFixed(1) },
    { label: 'With PRN', value: a.with_prn, pct: (a.with_prn / total * 100).toFixed(1) },
  ]
})

// Portal status breakdown
const portalStatus = computed(() => {
  if (!data.value?.admissions) return []
  const a = data.value.admissions
  return [
    { label: 'Not Tracked', value: a.portal_not_tracked, color: 'secondary' },
    { label: 'Sent Back', value: a.portal_sent_back, color: 'warn' },
    { label: 'Migrated', value: a.portal_migrated, color: 'info' },
    { label: 'SIDH Verified', value: a.portal_verified, color: 'success' },
  ]
})

// Exam results by year
const examByYear = computed(() => {
  if (!data.value?.exams) return []
  const e = data.value.exams
  return [
    { label: 'Year 1', total: e.year1_attempts, pass: 0, fail: 0 }, // Would need separate query for breakdown
    { label: 'Year 2', total: e.year2_attempts, pass: 0, fail: 0 },
  ]
})
</script>

<template>
  <div class="module-page dashboard-page">
    <div class="page-heading">
      <div>
        <h1>Dashboard</h1>
        <p class="page-subtitle">Institute overview — key metrics at a glance</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <section v-if="!previewMode && session.firstSetupAvailable && !session.institutes.length" class="notice success-notice" role="status">
      <strong>Set up your institute.</strong> Your account is authorised to create its first institute; enter its official details to start.
      <RouterLink :to="prefix + '/institute'" class="p-button p-button-sm ml-2">Start institute setup</RouterLink>
    </section>

    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height:200px;">
      <i class="pi pi-spin pi-spinner" style="font-size:2rem;"></i>
    </div>

    <div v-else-if="error" class="notice error-notice" role="alert">
      <i class="pi pi-exclamation-triangle"></i> {{ error }}
      <button class="p-button p-button-sm p-button-outlined ml-2" @click="loadDashboard">Retry</button>
    </div>

    <div v-else-if="data" class="dashboard-grid">
      <!-- Metric Cards -->
      <section class="dashboard-section">
        <div class="metrics-grid">
          <article v-for="card in metricCards" :key="card.label" class="metric-card" :class="'metric-' + card.color">
            <div class="metric-icon"><i :class="card.icon"></i></div>
            <div class="metric-content">
              <div class="metric-value">{{ card.value }}</div>
              <div class="metric-label">{{ card.label }}</div>
            </div>
            <RouterLink v-if="card.link" :to="prefix + card.link" class="metric-link" aria-label="View details">
              <i class="pi pi-arrow-right"></i>
            </RouterLink>
          </article>
        </div>
      </section>

      <!-- Admission Funnel -->
      <section class="dashboard-section">
        <h2>Admission Pipeline</h2>
        <div class="funnel-container">
          <div class="funnel-steps">
            <div v-for="step in admissionFunnel" :key="step.label" class="funnel-step">
              <div class="funnel-bar-wrapper">
                <div class="funnel-bar" :style="{ width: step.pct + '%' }"></div>
              </div>
              <div class="funnel-info">
                <span class="funnel-label">{{ step.label }}</span>
                <span class="funnel-value">{{ step.value }} ({{ step.pct }}%)</span>
              </div>
            </div>
          </div>
          <RouterLink :to="prefix + '/admissions?tab=application'" class="funnel-link">View all admissions →</RouterLink>
        </div>
      </section>

      <!-- Portal Status + Quick Stats -->
      <section class="dashboard-section two-col">
        <div class="chart-card">
          <h3>SIDH Portal Status</h3>
          <div class="portal-status-list">
            <div v-for="s in portalStatus" :key="s.label" class="portal-item">
              <span class="portal-dot" :style="{ background: 'var(--' + s.color + '-500)' }"></span>
              <span class="portal-label">{{ s.label }}</span>
              <span class="portal-count">{{ s.value }}</span>
            </div>
          </div>
          <RouterLink :to="prefix + '/admissions?tab=portal'" class="card-footer">Manage portal status →</RouterLink>
        </div>

        <div class="chart-card">
          <h3>Fee Collection (30 days)</h3>
          <div class="fee-stats">
            <div class="fee-stat">
              <span class="fee-label">Payments</span>
              <span class="fee-value">{{ data.fees?.payment_count ?? 0 }}</span>
            </div>
            <div class="fee-stat">
              <span class="fee-label">Collected</span>
              <span class="fee-value">{{ rupee(data.fees?.collected_amount ?? 0) }}</span>
            </div>
            <div class="fee-stat">
              <span class="fee-label">Outstanding</span>
              <span class="fee-value">{{ rupee(data.fees?.total_outstanding ?? 0) }}</span>
            </div>
            <div class="fee-stat">
              <span class="fee-label">Credit Balance</span>
              <span class="fee-value">{{ rupee(data.fees?.total_credit_balance ?? 0) }}</span>
            </div>
          </div>
          <RouterLink :to="prefix + '/fees?tab=accounts'" class="card-footer">View fee accounts →</RouterLink>
        </div>
      </section>

      <!-- Exam & Certificate Summary -->
      <section class="dashboard-section two-col">
        <div class="chart-card">
          <h3>Exam Results</h3>
          <div class="exam-summary" v-if="data.exams">
            <div class="exam-stat pass">
              <span class="exam-label">Passed</span>
              <span class="exam-value">{{ data.exams.passed_attempts ?? 0 }}</span>
            </div>
            <div class="exam-stat fail">
              <span class="exam-label">Failed</span>
              <span class="exam-value">{{ data.exams.failed_attempts ?? 0 }}</span>
            </div>
            <div class="exam-stat absent">
              <span class="exam-label">Absent</span>
              <span class="exam-value">{{ data.exams.absent_attempts ?? 0 }}</span>
            </div>
            <div class="exam-stat pending">
              <span class="exam-label">Pending</span>
              <span class="exam-value">{{ data.exams.pending_attempts ?? 0 }}</span>
            </div>
            <div class="exam-total">
              <span>Total Attempts: {{ data.exams.total_attempts ?? 0 }}</span>
              <span>Pass Rate: {{ data.exams.total_attempts > 0 ? ((data.exams.passed_attempts / data.exams.total_attempts) * 100).toFixed(1) : 0 }}%</span>
            </div>
          </div>
          <RouterLink :to="prefix + '/examinations?tab=attempts'" class="card-footer">View exam records →</RouterLink>
        </div>

        <div class="chart-card">
          <h3>Certificates</h3>
          <div class="cert-summary" v-if="data.certificates">
            <div class="cert-stat issued">
              <span class="cert-label">Issued</span>
              <span class="cert-value">{{ data.certificates.issued_certificates ?? 0 }}</span>
            </div>
            <div class="cert-stat pending">
              <span class="cert-label">Pending Issue</span>
              <span class="cert-value">{{ data.certificates.pending_certificates ?? 0 }}</span>
            </div>
            <div class="cert-stat total">
              <span class="cert-label">Total</span>
              <span class="cert-value">{{ data.certificates.total_certificates ?? 0 }}</span>
            </div>
          </div>
          <RouterLink :to="prefix + '/examinations?tab=certificates'" class="card-footer">View certificates →</RouterLink>
        </div>
      </section>

      <!-- Recent Activity -->
      <section class="dashboard-section">
        <div class="activity-tabs">
          <div class="tab-headers">
            <button v-for="tab in ['admissions', 'payments', 'exam_results']" :key="tab"
              :class="['tab-btn', { active: activeTab === tab }]"
              @click="activeTab = tab">
              {{ tab === 'admissions' ? 'Recent Admissions' : tab === 'payments' ? 'Recent Payments' : 'Recent Exam Results' }}
            </button>
          </div>
          <div class="tab-panels">
            <div v-if="activeTab === 'admissions'" class="tab-panel">
              <table class="activity-table">
                <thead><tr><th>Application</th><th>Trainee</th><th>Batch</th><th>Status</th><th>Portal</th><th>Date</th></tr></thead>
                <tbody>
                  <tr v-for="a in data.recent_activity?.admissions" :key="a.id">
                    <td>{{ a.application_number || '#' + a.id }}</td>
                    <td>{{ a.full_name }}</td>
                    <td>{{ a.batch_code }}</td>
                    <td><Tag :value="a.admission_status" :severity="getStatusSeverity(a.admission_status)"></Tag></td>
                    <td><Tag :value="a.portal_status" :severity="getPortalSeverity(a.portal_status)"></Tag></td>
                    <td>{{ formatIst(a.created_at) }}</td>
                  </tr>
                  <tr v-if="!data.recent_activity?.admissions?.length"><td colspan="6" class="text-center">No recent admissions</td></tr>
                </tbody>
              </table>
            </div>
            <div v-if="activeTab === 'payments'" class="tab-panel">
              <table class="activity-table">
                <thead><tr><th>Receipt</th><th>Trainee</th><th>Amount</th><th>Method</th><th>Date</th></tr></thead>
                <tbody>
                  <tr v-for="p in data.recent_activity?.payments" :key="p.id">
                    <td>{{ p.payment_number }}</td>
                    <td>{{ p.full_name }}</td>
                    <td>{{ rupee(p.amount) }}</td>
                    <td>{{ p.payment_method }}</td>
                    <td>{{ formatIst(p.payment_date) }}</td>
                  </tr>
                  <tr v-if="!data.recent_activity?.payments?.length"><td colspan="5" class="text-center">No recent payments</td></tr>
                </tbody>
              </table>
            </div>
            <div v-if="activeTab === 'exam_results'" class="tab-panel">
              <table class="activity-table">
                <thead><tr><th>Trainee</th><th>Batch</th><th>Year</th><th>Result</th><th>Declared</th></tr></thead>
                <tbody>
                  <tr v-for="e in data.recent_activity?.exam_results" :key="e.id">
                    <td>{{ e.full_name }}</td>
                    <td>{{ e.batch_code }}</td>
                    <td>Year {{ e.course_year }}</td>
                    <td><Tag :value="e.result_status" :severity="getResultSeverity(e.result_status)"></Tag></td>
                    <td>{{ formatIst(e.result_declared_on) }}</td>
                  </tr>
                  <tr v-if="!data.recent_activity?.exam_results?.length"><td colspan="5" class="text-center">No recent exam results</td></tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </section>
    </div>

    <p v-if="previewMode" class="overview-footnote"><i class="pi pi-info-circle"></i> Preview screens use local drafts only. Sign in to work with saved records.</p>
  </div>
</template>

<script>
export default {
  data() {
    return {
      activeTab: 'admissions',
    }
  },
  methods: {
    getStatusSeverity(status) {
      const map = { APPROVED: 'success', PENDING: 'info', CORRECTION_REQUIRED: 'warn', REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary' }
      return map[status] || 'secondary'
    },
    getPortalSeverity(status) {
      const map = { SIDH_VERIFIED: 'success', MIGRATED: 'info', SENT_BACK: 'warn', NOT_TRACKED: 'secondary' }
      return map[status] || 'secondary'
    },
    getResultSeverity(status) {
      const map = { PASS: 'success', FAIL: 'danger', ABSENT: 'warn', PENDING: 'info' }
      return map[status] || 'secondary'
    },
  },
}
</script>

<style scoped>
.dashboard-page .dashboard-grid { display: flex; flex-direction: column; gap: 1.5rem; }
.dashboard-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.dashboard-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }
.dashboard-section.two-col { display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 1.5rem; }

/* Metrics Grid */
.metrics-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem; }
.metric-card { display: flex; align-items: center; gap: 1rem; padding: 1.25rem; background: var(--surface-card); border-radius: var(--border-radius); border-left: 4px solid; transition: transform 0.2s, box-shadow 0.2s; }
.metric-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-2); }
.metric-primary { border-color: var(--primary-color); }
.metric-success { border-color: var(--green-500); }
.metric-info { border-color: var(--cyan-500); }
.metric-warn { border-color: var(--orange-500); }
.metric-danger { border-color: var(--red-500); }
.metric-secondary { border-color: var(--surface-400); }
.metric-icon { width: 48px; height: 48px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; color: #fff; background: var(--primary-color); }
.metric-success .metric-icon { background: var(--green-500); }
.metric-info .metric-icon { background: var(--cyan-500); }
.metric-warn .metric-icon { background: var(--orange-500); }
.metric-danger .metric-icon { background: var(--red-500); }
.metric-secondary .metric-icon { background: var(--surface-400); }
.metric-value { font-size: 1.75rem; font-weight: 700; line-height: 1.2; color: var(--text-color); }
.metric-label { font-size: 0.875rem; color: var(--text-color-secondary); margin-top: 0.25rem; }
.metric-link { margin-left: auto; color: var(--text-color-secondary); opacity: 0.7; transition: opacity 0.2s; }
.metric-link:hover { opacity: 1; }

/* Admission Funnel */
.funnel-container { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; }
.funnel-steps { display: flex; flex-direction: column; gap: 0.75rem; }
.funnel-step { display: flex; align-items: center; gap: 1rem; }
.funnel-bar-wrapper { flex: 1; height: 8px; background: var(--surface-200); border-radius: 4px; overflow: hidden; }
.funnel-bar { height: 100%; background: var(--primary-color); border-radius: 4px; transition: width 0.5s ease; }
.funnel-info { display: flex; flex-direction: column; min-width: 180px; }
.funnel-label { font-size: 0.875rem; font-weight: 500; color: var(--text-color); }
.funnel-value { font-size: 0.875rem; color: var(--text-color-secondary); }
.funnel-link { display: inline-block; margin-top: 1rem; font-size: 0.875rem; color: var(--primary-color); }

/* Portal Status */
.portal-status-list { display: flex; flex-direction: column; gap: 0.75rem; }
.portal-item { display: flex; align-items: center; gap: 0.75rem; }
.portal-dot { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
.portal-label { flex: 1; font-size: 0.9375rem; color: var(--text-color); }
.portal-count { font-size: 1rem; font-weight: 600; color: var(--text-color); }

/* Fee Stats */
.fee-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; }
.fee-stat { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; }
.fee-label { display: block; font-size: 0.8125rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.fee-value { font-size: 1.25rem; font-weight: 600; color: var(--text-color); }

/* Exam Summary */
.exam-summary { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.75rem; margin-bottom: 1rem; }
.exam-stat { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; text-align: center; }
.exam-stat.pass { border-top: 3px solid var(--green-500); }
.exam-stat.fail { border-top: 3px solid var(--red-500); }
.exam-stat.absent { border-top: 3px solid var(--orange-500); }
.exam-stat.pending { border-top: 3px solid var(--primary-color); }
.exam-label { display: block; font-size: 0.8125rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.exam-value { font-size: 1.5rem; font-weight: 700; color: var(--text-color); }
.exam-total { display: flex; justify-content: space-between; font-size: 0.875rem; color: var(--text-color-secondary); padding-top: 0.5rem; border-top: 1px solid var(--surface-200); }

/* Cert Summary */
.cert-summary { display: grid; grid-template-columns: repeat(3, 1fr); gap: 0.75rem; margin-bottom: 1rem; }
.cert-stat { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; text-align: center; }
.cert-stat.issued { border-top: 3px solid var(--green-500); }
.cert-stat.pending { border-top: 3px solid var(--orange-500); }
.cert-stat.total { border-top: 3px solid var(--primary-color); }
.cert-label { display: block; font-size: 0.8125rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.cert-value { font-size: 1.5rem; font-weight: 700; color: var(--text-color); }

/* Card Footer */
.card-footer { display: inline-block; margin-top: 1rem; font-size: 0.875rem; color: var(--primary-color); }

/* Activity Tabs */
.activity-tabs { background: var(--surface-card); border-radius: var(--border-radius); overflow: hidden; }
.tab-headers { display: flex; background: var(--surface-100); border-bottom: 1px solid var(--surface-200); }
.tab-btn { flex: 1; padding: 0.875rem 1rem; border: none; background: transparent; font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.tab-btn:hover { color: var(--text-color); background: var(--surface-ground); }
.tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-ground); }
.tab-panels { padding: 1rem; }
.tab-panel { display: none; }
.tab-panel:first-child { display: block; }
.activity-table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
.activity-table th { text-align: left; padding: 0.75rem 1rem; font-weight: 600; color: var(--text-color-secondary); border-bottom: 1px solid var(--surface-200); }
.activity-table td { padding: 0.75rem 1rem; border-bottom: 1px solid var(--surface-100); color: var(--text-color); }
.activity-table tr:last-child td { border-bottom: none; }
.activity-table .text-center { text-align: center; color: var(--text-color-secondary); }

/* Responsive */
@media (max-width: 768px) {
  .dashboard-section.two-col { grid-template-columns: 1fr; }
  .metrics-grid { grid-template-columns: repeat(2, 1fr); }
  .fee-stats { grid-template-columns: 1fr; }
  .exam-summary { grid-template-columns: 1fr; }
  .cert-summary { grid-template-columns: 1fr; }
  .funnel-info { min-width: 140px; }
}
</style>