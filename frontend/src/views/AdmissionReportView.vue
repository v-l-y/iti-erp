<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('funnel')
const filters = ref({ batch_id: '', status: '', portal_status: '', date_from: '', date_to: '', q: '' })
const pagination = ref({ page: 1, limit: 50, total: 0 })

async function loadReport() {
  if (!session.activeInstitute?.id) return
  try {
    loading.value = true
    error.value = ''
    const params = new URLSearchParams()
    Object.entries(filters.value).forEach(([k, v]) => { if (v) params.set(k, v) })
    params.set('limit', String(pagination.value.limit))
    params.set('offset', String((pagination.value.page - 1) * pagination.value.limit))
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/admission-report?${params.toString()}`)
    data.value = res
    pagination.value.total = res.pagination?.total || 0
  } catch (e) {
    error.value = e.message || 'Failed to load admission report'
  } finally {
    loading.value = false
  }
}

async function loadBatchSummary() {
  if (!session.activeInstitute?.id) return
  try {
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/admission-report`)
    if (!data.value) data.value = {}
    data.value.by_batch = res.by_batch
    data.value.funnel = res.funnel
    data.value.monthly = res.monthly
    data.value.category_breakdown = res.category_breakdown
    data.value.gender_breakdown = res.gender_breakdown
    data.value.age_distribution = res.age_distribution
  } catch (e) {
    console.error('Failed to load batch summary:', e)
  }
}

onMounted(() => {
  loadReport()
  loadBatchSummary()
})

watch(() => filters.value, () => {
  pagination.value.page = 1
  loadReport()
}, { deep: true })

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'
const getStatusColor = (status) => {
  const colors = { PENDING: 'info', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary', NOT_TRACKED: 'secondary', SENT_BACK: 'warn', MIGRATED: 'info', SIDH_VERIFIED: 'success' }
  return colors[status] || 'secondary'
}

const funnelStages = computed(() => {
  if (!data.value?.funnel) return []
  const f = data.value.funnel
  const total = f.total_applications || 1
  return [
    { label: 'Total Applications', key: 'total_applications', value: f.total_applications, pct: 100, color: 'primary' },
    { label: 'Pending Review', key: 'pending', value: f.pending, pct: (f.pending / total * 100).toFixed(1), color: 'info' },
    { label: 'Correction Required', key: 'correction_required', value: f.correction_required, pct: (f.correction_required / total * 100).toFixed(1), color: 'warn' },
    { label: 'Approved', key: 'approved', value: f.approved, pct: (f.approved / total * 100).toFixed(1), color: 'success' },
    { label: 'Enrolled', key: 'enrolled', value: f.enrolled, pct: (f.enrolled / total * 100).toFixed(1), color: 'success' },
    { label: 'Fee Account Opened', key: 'fee_account_opened', value: f.fee_account_opened, pct: (f.fee_account_opened / total * 100).toFixed(1), color: 'primary' },
    { label: 'Rejected', key: 'rejected', value: f.rejected, pct: (f.rejected / total * 100).toFixed(1), color: 'danger' },
    { label: 'Withdrawn', key: 'withdrawn', value: f.withdrawn, pct: (f.withdrawn / total * 100).toFixed(1), color: 'secondary' },
    { label: 'Cancelled', key: 'cancelled', value: f.cancelled, pct: (f.cancelled / total * 100).toFixed(1), color: 'secondary' },
    { label: 'SIDH Verified (PRN)', key: 'portal_verified', value: f.portal_verified, pct: (f.portal_verified / total * 100).toFixed(1), color: 'success' },
  ]
})

const portalStages = computed(() => {
  if (!data.value?.funnel) return []
  const f = data.value.funnel
  const total = f.total_applications || 1
  return [
    { label: 'Not Tracked', key: 'portal_not_tracked', value: f.portal_not_tracked, pct: (f.portal_not_tracked / total * 100).toFixed(1), color: 'secondary' },
    { label: 'Sent Back', key: 'portal_sent_back', value: f.portal_sent_back, pct: (f.portal_sent_back / total * 100).toFixed(1), color: 'warn' },
    { label: 'Migrated (DET)', key: 'portal_migrated', value: f.portal_migrated, pct: (f.portal_migrated / total * 100).toFixed(1), color: 'info' },
    { label: 'SIDH Verified', key: 'portal_verified', value: f.portal_verified, pct: (f.portal_verified / total * 100).toFixed(1), color: 'success' },
  ]
})

const batchFunnel = computed(() => {
  if (!data.value?.by_batch) return []
  return data.value.by_batch.map(b => {
    const total = b.total_applications || 1
    return {
      ...b,
      seat_capacity: b.seat_capacity || 0,
      approved_pct: ((b.approved || 0) / total * 100).toFixed(1),
      enrolled_pct: ((b.enrolled || 0) / total * 100).toFixed(1),
      fee_pct: ((b.fee_account_opened || 0) / total * 100).toFixed(1),
      prn_pct: ((b.with_prn || 0) / total * 100).toFixed(1),
      capacity_pct: b.seat_capacity > 0 ? ((b.approved / b.seat_capacity) * 100).toFixed(1) : '0.0',
    }
  })
})

function goToPage(page) {
  pagination.value.page = page
  loadReport()
}

function applyFilters() {
  pagination.value.page = 1
  loadReport()
}

function clearFilters() {
  filters.value = { batch_id: '', status: '', portal_status: '', date_from: '', date_to: '', q: '' }
  pagination.value.page = 1
  loadReport()
}
</script>

<template>
  <div class="module-page admission-report-page">
    <div class="page-heading">
      <div>
        <h1>Admission Pipeline Report</h1>
        <p class="page-subtitle">Funnel analysis: applications → review → approval → enrollment → fee account → SIDH verification</p>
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

    <div v-else-if="data" class="admission-report">
      <!-- Tab Navigation -->
      <div class="report-tabs">
        <button v-for="tab in tabs" :key="tab.id"
          :class="['tab-btn', { active: activeTab === tab.id }]"
          @click="activeTab = tab.id">
          <i :class="tab.icon"></i> {{ tab.label }}
        </button>
      </div>

      <!-- Overall Funnel Tab -->
      <div v-if="activeTab === 'funnel'" class="tab-content">
        <section class="report-section">
          <h2>Overall Admission Funnel</h2>
          <div class="funnel-visual">
            <div v-for="stage in funnelStages" :key="stage.key" class="funnel-stage" :class="stage.color">
              <div class="funnel-bar-wrapper">
                <div class="funnel-bar" :style="{ width: stage.pct + '%' }" :class="stage.color"></div>
              </div>
              <div class="funnel-info">
                <span class="funnel-label">{{ stage.label }}</span>
                <span class="funnel-value">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
              </div>
            </div>
          </div>
          <div class="funnel-legend">
            <span class="legend-item"><i class="pi pi-circle-fill" style="color:var(--primary-color)"></i> Application Flow</span>
            <span class="legend-item"><i class="pi pi-circle-fill" style="color:var(--green-500)"></i> Success Path</span>
            <span class="legend-item"><i class="pi pi-circle-fill" style="color:var(--red-500)"></i> Rejection</span>
            <span class="legend-item"><i class="pi pi-circle-fill" style="color:var(--surface-400)"></i> Withdrawn/Cancelled</span>
          </div>
        </section>

        <section class="report-section two-col">
          <div class="chart-card">
            <h3>SIDH Portal Status Funnel</h3>
            <div class="funnel-mini">
              <div v-for="stage in portalStages" :key="stage.key" class="funnel-mini-row">
                <div class="funnel-mini-bar">
                  <div class="funnel-mini-fill" :style="{ width: stage.pct + '%' }" :class="stage.color"></div>
                </div>
                <span class="funnel-mini-label">{{ stage.label }}</span>
                <span class="funnel-mini-value">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
              </div>
            </div>
          </div>

          <div class="chart-card">
            <h3>Key Conversion Rates</h3>
            <div class="conversion-rates" v-if="data.funnel">
              <div class="rate-item">
                <span class="rate-label">Approval Rate</span>
                <span class="rate-value success">{{ formatPercent(data.funnel.approved, data.funnel.total_applications) }}%</span>
              </div>
              <div class="rate-item">
                <span class="rate-label">Enrollment Rate</span>
                <span class="rate-value primary">{{ formatPercent(data.funnel.enrolled, data.funnel.approved) }}%</span>
              </div>
              <div class="rate-item">
                <span class="rate-label">Fee Account Rate</span>
                <span class="rate-value info">{{ formatPercent(data.funnel.fee_account_opened, data.funnel.approved) }}%</span>
              </div>
              <div class="rate-item">
                <span class="rate-label">SIDH Verification Rate</span>
                <span class="rate-value success">{{ formatPercent(data.funnel.portal_verified, data.funnel.approved) }}%</span>
              </div>
              <div class="rate-item">
                <span class="rate-label">Rejection Rate</span>
                <span class="rate-value danger">{{ formatPercent(data.funnel.rejected, data.funnel.total_applications) }}%</span>
              </div>
              <div class="rate-item">
                <span class="rate-label">Withdrawal Rate</span>
                <span class="rate-value secondary">{{ formatPercent(data.funnel.withdrawn + data.funnel.cancelled, data.funnel.total_applications) }}%</span>
              </div>
            </div>
          </div>
        </section>
      </div>

      <!-- By Batch Tab -->
      <div v-if="activeTab === 'batch'" class="tab-content">
        <section class="report-section">
          <h2>Batch-wise Funnel Analysis</h2>
          <DataTable :value="batchFunnel" responsive-layout="scroll" class="erp-table" sort-field="approved" :sort-order="-1">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="session_year" header="Session" :sortable="true" style="width: 100px" />
            <Column field="training_pattern" header="Pattern" :sortable="true" style="width: 140px" />
            <Column field="batch_status" header="Batch Status" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="data.batch_status" :severity="getStatusColor(data.batch_status)"></Tag></template>
            </Column>
            <Column field="total_applications" header="Applications" :sortable="true" style="width: 120px" />
            <Column field="pending" header="Pending" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.pending" severity="info"></Tag></template>
            </Column>
            <Column field="correction_required" header="Correction" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.correction_required" severity="warn"></Tag></template>
            </Column>
            <Column field="approved" header="Approved" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.approved" severity="success"></Tag></template>
            </Column>
            <Column header="Approval %" style="width: 120px">
              <template #body="{ data }"><span :class="data.approved_pct >= 80 ? 'text-green-600 font-semibold' : 'text-orange-600'">{{ data.approved_pct }}%</span></template>
            </Column>
            <Column field="enrolled" header="Enrolled" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.enrolled" severity="success"></Tag></template>
            </Column>
            <Column header="Enrollment %" style="width: 130px">
              <template #body="{ data }"><span :class="data.enrolled_pct >= 90 ? 'text-green-600 font-semibold' : 'text-orange-600'">{{ data.enrolled_pct }}%</span></template>
            </Column>
            <Column field="fee_account_opened" header="Fee Accounts" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.fee_account_opened" severity="primary"></Tag></template>
            </Column>
            <Column field="with_prn" header="With PRN" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.with_prn" severity="success"></Tag></template>
            </Column>
            <Column header="PRN %" style="width: 100px">
              <template #body="{ data }"><span>{{ data.prn_pct }}%</span></template>
            </Column>
            <Column field="seat_capacity" header="Capacity" :sortable="true" style="width: 100px" />
            <Column header="Capacity Used" style="width: 130px">
              <template #body="{ data }"><span :class="data.capacity_pct >= 100 ? 'text-red-600 font-semibold' : data.capacity_pct >= 80 ? 'text-orange-600' : 'text-green-600'">{{ data.capacity_pct }}%</span></template>
            </Column>
            <Column field="rejected" header="Rejected" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.rejected" severity="danger"></Tag></template>
            </Column>
            <Column field="withdrawn" header="Withdrawn" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.withdrawn" severity="secondary"></Tag></template>
            </Column>
            <Column field="cancelled" header="Cancelled" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.cancelled" severity="secondary"></Tag></template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Monthly Trends Tab -->
      <div v-if="activeTab === 'monthly'" class="tab-content">
        <section class="report-section">
          <h2>Monthly Application Trends (Last 12 Months)</h2>
          <DataTable :value="data.monthly" responsive-layout="scroll" class="erp-table" sort-field="month" :sort-order="-1">
            <Column field="month" header="Month" :sortable="true" />
            <Column field="total" header="Total Apps" :sortable="true" />
            <Column field="pending" header="Pending" :sortable="true">
              <template #body="{ data }"><Tag :value="data.pending" severity="info"></Tag></template>
            </Column>
            <Column field="approved" header="Approved" :sortable="true">
              <template #body="{ data }"><Tag :value="data.approved" severity="success"></Tag></template>
            </Column>
            <Column field="rejected" header="Rejected" :sortable="true">
              <template #body="{ data }"><Tag :value="data.rejected" severity="danger"></Tag></template>
            </Column>
            <Column header="Approval Rate" style="width: 140px">
              <template #body="{ data }">
                <span :class="data.total > 0 && data.approved / data.total >= 0.8 ? 'text-green-600 font-semibold' : 'text-orange-600'">
                  {{ formatPercent(data.approved, data.total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Applications List Tab -->
      <div v-if="activeTab === 'list'" class="tab-content">
        <section class="report-section">
          <div class="filters-bar">
            <div class="filters-row">
              <div class="filter-field">
                <label>Batch</label>
                <select v-model="filters.batch_id" class="p-inputtext" @change="applyFilters">
                  <option value="">All Batches</option>
                  <option v-for="b in data.by_batch" :key="b.batch_id" :value="b.batch_id">{{ b.batch_code }} — {{ b.trade_name }}</option>
                </select>
              </div>
              <div class="filter-field">
                <label>Admission Status</label>
                <select v-model="filters.status" class="p-inputtext" @change="applyFilters">
                  <option value="">All</option>
                  <option value="PENDING">Pending</option>
                  <option value="CORRECTION_REQUIRED">Correction Required</option>
                  <option value="APPROVED">Approved</option>
                  <option value="REJECTED">Rejected</option>
                  <option value="WITHDRAWN">Withdrawn</option>
                  <option value="CANCELLED">Cancelled</option>
                </select>
              </div>
              <div class="filter-field">
                <label>Portal Status</label>
                <select v-model="filters.portal_status" class="p-inputtext" @change="applyFilters">
                  <option value="">All</option>
                  <option value="NOT_TRACKED">Not Tracked</option>
                  <option value="SENT_BACK">Sent Back</option>
                  <option value="MIGRATED">Migrated</option>
                  <option value="SIDH_VERIFIED">SIDH Verified</option>
                </select>
              </div>
              <div class="filter-field">
                <label>Date From</label>
                <input v-model="filters.date_from" type="date" class="p-inputtext" @change="applyFilters" />
              </div>
              <div class="filter-field">
                <label>Date To</label>
                <input v-model="filters.date_to" type="date" class="p-inputtext" @change="applyFilters" />
              </div>
              <div class="filter-field">
                <label>Search</label>
                <input v-model="filters.q" type="text" class="p-inputtext" placeholder="App #, Name, Mobile, SRN" @keyup.enter="applyFilters" />
              </div>
              <div class="filter-field actions">
                <button class="p-button p-button-outlined" @click="clearFilters"><i class="pi pi-filter-slash"></i> Clear</button>
              </div>
            </div>
          </div>

          <DataTable :value="data.applications" responsive-layout="scroll" class="erp-table" :loading="loading" :paginator="true" :rows="pagination.limit" :totalRecords="pagination.total" :rowsPerPageOptions="[25, 50, 100]" @page="goToPage($event.page + 1)">
            <Column field="application_number" header="App Number" :sortable="true" style="width: 160px" />
            <Column field="full_name" header="Trainee" :sortable="true" />
            <Column field="mobile_number" header="Mobile" :sortable="true" style="width: 130px" />
            <Column field="email" header="Email" :sortable="true" style="width: 200px" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="admission_status" header="Admission Status" :sortable="true" style="width: 180px">
              <template #body="{ data }"><Tag :value="data.admission_status" :severity="getStatusColor(data.admission_status)"></Tag></template>
            </Column>
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 160px">
              <template #body="{ data }"><Tag :value="data.portal_status" :severity="getStatusColor(data.portal_status)"></Tag></template>
            </Column>
            <Column field="prn" header="PRN" :sortable="true" style="width: 160px" />
            <Column field="state_registration_number" header="SRN" :sortable="true" style="width: 160px" />
            <Column field="enrollment_status" header="Enrollment" style="width: 130px">
              <template #body="{ data }">
                <Tag v-if="data.enrollment_status" :value="data.enrollment_status" :severity="data.enrollment_status === 'ACTIVE' ? 'success' : data.enrollment_status === 'COMPLETED' ? 'success' : 'warn'"></Tag>
                <span v-else class="text-muted">—</span>
              </template>
            </Column>
            <Column field="fee_account_status" header="Fee Account" style="width: 130px">
              <template #body="{ data }">
                <Tag v-if="data.fee_account_status" :value="data.fee_account_status" :severity="data.fee_account_status === 'OPEN' ? 'success' : 'warn'"></Tag>
                <span v-else class="text-muted">—</span>
              </template>
            </Column>
            <Column field="admitted_on" header="Admitted" :sortable="true" style="width: 130px" />
            <Column field="created_at" header="Applied" :sortable="true" style="width: 160px">
              <template #body="{ data }">{{ formatIst(data.created_at) }}</template>
            </Column>
            <Column header="Actions" style="width: 120px">
              <template #body="{ data }">
                <RouterLink :to="prefix + '/admissions?tab=application'" :query="{ admission_id: data.id }" class="p-button p-button-sm p-button-outlined" target="_blank">View</RouterLink>
              </template>
            </Column>
          </DataTable>

          <div v-if="!data.applications?.length" class="text-center mt-3 text-muted">No applications match the filters.</div>
        </section>
      </div>

      <!-- Demographics Tab -->
      <div v-if="activeTab === 'demographics'" class="tab-content">
        <section class="report-section two-col">
          <div class="chart-card">
            <h3>Category Breakdown</h3>
            <DataTable :value="data.category_breakdown" responsive-layout="scroll" class="erp-table" sort-field="count" :sort-order="-1">
              <Column field="category" header="SIDH Category" :sortable="true" />
              <Column field="state_reservation_category" header="Bihar Category" :sortable="true" />
              <Column field="has_disability" header="PwD" :sortable="true" style="width: 100px">
                <template #body="{ data }"><Tag :value="data.has_disability ? 'Yes' : 'No'" :severity="data.has_disability ? 'warn' : 'secondary'"></Tag></template>
              </Column>
              <Column field="count" header="Count" :sortable="true" />
            </DataTable>
          </div>

          <div class="chart-card">
            <h3>Gender Distribution</h3>
            <DataTable :value="data.gender_breakdown" responsive-layout="scroll" class="erp-table" sort-field="count" :sort-order="-1">
              <Column field="gender" header="Gender" :sortable="true" />
              <Column field="count" header="Count" :sortable="true" />
            </DataTable>
          </div>

          <div class="chart-card">
            <h3>Age Distribution (at Admission)</h3>
            <DataTable :value="data.age_distribution" responsive-layout="scroll" class="erp-table">
              <Column field="age_group" header="Age Group" :sortable="true" />
              <Column field="count" header="Count" :sortable="true" />
            </DataTable>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script>
const tabs = [
  { id: 'funnel', label: 'Overall Funnel', icon: 'pi pi-filter-slash' },
  { id: 'batch', label: 'By Batch', icon: 'pi pi-sitemap' },
  { id: 'monthly', label: 'Monthly Trends', icon: 'pi pi-chart-line' },
  { id: 'list', label: 'Applications', icon: 'pi pi-list' },
  { id: 'demographics', label: 'Demographics', icon: 'pi pi-chart-pie' },
]

export default {
  data() { return { tabs } },
  methods: {
    getStatusColor(status) {
      const colors = { PENDING: 'info', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary', NOT_TRACKED: 'secondary', SENT_BACK: 'warn', MIGRATED: 'info', SIDH_VERIFIED: 'success' }
      return colors[status] || 'secondary'
    },
    formatPercent(num, den) { return den > 0 ? ((num / den) * 100).toFixed(1) : '0.0' },
    formatNumber(n) { return Number(n ?? 0).toLocaleString() },
  },
}
</script>

<style scoped>
.admission-report-page .report-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.admission-report-page .tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.admission-report-page .tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.admission-report-page .tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.admission-report-page .tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.admission-report-page .report-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; margin-bottom: 1.5rem; box-shadow: var(--shadow-1); }
.admission-report-page .report-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }
.admission-report-page .report-section.two-col { display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 1.5rem; }

/* Funnel Visual */
.funnel-visual { display: flex; flex-direction: column; gap: 0.5rem; max-width: 600px; }
.funnel-stage { display: flex; align-items: center; gap: 1rem; }
.funnel-bar-wrapper { flex: 1; height: 36px; background: var(--surface-200); border-radius: 6px; overflow: hidden; position: relative; }
.funnel-bar { height: 100%; border-radius: 6px; transition: width 0.5s ease; display: flex; align-items: center; justify-content: flex-end; padding-right: 1rem; font-weight: 600; color: white; font-size: 0.875rem; }
.funnel-bar.primary { background: linear-gradient(90deg, var(--primary-color), var(--primary-600)); }
.funnel-bar.info { background: linear-gradient(90deg, var(--cyan-500), var(--cyan-600)); }
.funnel-bar.success { background: linear-gradient(90deg, var(--green-500), var(--green-600)); }
.funnel-bar.danger { background: linear-gradient(90deg, var(--red-500), var(--red-600)); }
.funnel-bar.secondary { background: linear-gradient(90deg, var(--surface-400), var(--surface-500)); }
.funnel-bar.warn { background: linear-gradient(90deg, var(--orange-500), var(--orange-600)); }
.funnel-info { display: flex; flex-direction: column; min-width: 220px; }
.funnel-label { font-size: 0.875rem; font-weight: 500; color: var(--text-color); }
.funnel-value { font-size: 1rem; font-weight: 600; color: var(--text-color); }
.funnel-legend { display: flex; gap: 1.5rem; margin-top: 1rem; flex-wrap: wrap; font-size: 0.8125rem; color: var(--text-color-secondary); }
.funnel-legend .legend-item { display: flex; align-items: center; gap: 0.375rem; }

/* Funnel Mini */
.funnel-mini { display: flex; flex-direction: column; gap: 0.5rem; }
.funnel-mini-row { display: flex; align-items: center; gap: 0.75rem; }
.funnel-mini-bar { flex: 1; height: 20px; background: var(--surface-200); border-radius: 4px; overflow: hidden; max-width: 200px; }
.funnel-mini-fill { height: 100%; border-radius: 4px; transition: width 0.3s ease; }
.funnel-mini-fill.primary { background: var(--primary-color); }
.funnel-mini-fill.info { background: var(--cyan-500); }
.funnel-mini-fill.success { background: var(--green-500); }
.funnel-mini-fill.danger { background: var(--red-500); }
.funnel-mini-fill.secondary { background: var(--surface-400); }
.funnel-mini-fill.warn { background: var(--orange-500); }
.funnel-mini-label { min-width: 140px; font-size: 0.875rem; color: var(--text-color); }
.funnel-mini-value { min-width: 80px; text-align: right; font-size: 0.875rem; font-weight: 600; color: var(--text-color); }

/* Conversion Rates */
.conversion-rates { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.75rem; }
.rate-item { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; text-align: center; }
.rate-label { display: block; font-size: 0.8125rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.rate-value { font-size: 1.5rem; font-weight: 700; }
.rate-value.success { color: var(--green-500); }
.rate-value.primary { color: var(--primary-color); }
.rate-value.info { color: var(--cyan-500); }
.rate-value.danger { color: var(--red-500); }
.rate-value.secondary { color: var(--text-color-secondary); }

/* Chart Card */
.chart-card { background: var(--surface-card); border-radius: var(--border-radius); padding: 1.5rem; }
.chart-card h3 { margin: 0 0 1rem; font-size: 1rem; color: var(--text-color); }

/* Filters Bar */
.filters-bar { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; margin-bottom: 1.5rem; }
.filters-row { display: flex; gap: 1rem; flex-wrap: wrap; align-items: flex-end; }
.filter-field { display: flex; flex-direction: column; gap: 0.375rem; min-width: 140px; flex: 1; }
.filter-field label { font-size: 0.75rem; font-weight: 600; color: var(--text-color-secondary); text-transform: uppercase; letter-spacing: 0.5px; }
.filter-field .p-inputtext { padding: 0.5rem 0.75rem; }
.filter-field.actions { flex: 0 0 auto; }

/* Responsive */
@media (max-width: 768px) {
  .admission-report-page .report-tabs { justify-content: center; }
  .admission-report-page .filters-row { flex-direction: column; align-items: stretch; }
  .admission-report-page .filter-field { min-width: 100%; }
  .conversion-rates { grid-template-columns: 1fr; }
}
</style>