<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('batches')

async function loadReport() {
  if (!session.activeInstitute?.id) return
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/academic-report`)
    data.value = res
  } catch (e) {
    error.value = e.message || 'Failed to load academic report'
  } finally {
    loading.value = false
  }
}

onMounted(() => loadReport())

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'
const getStatusColor = (status) => {
  const colors = { ACTIVE: 'success', PLANNED: 'info', COMPLETED: 'success', CANCELLED: 'danger', PENDING: 'warn', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', MIGRATED: 'info', SIDH_VERIFIED: 'success', NOT_TRACKED: 'secondary', SENT_BACK: 'warn' }
  return colors[status] || 'secondary'
}

// Merge related data for each batch
const enrichedBatches = computed(() => {
  if (!data.value?.batches) return []
  const batches = data.value.batches
  const courseYears = data.value.course_years || []
  const examResults = data.value.exam_results || []
  const certData = data.value.certificate_eligibility || {}
  const portalData = data.value.portal_status || []
  const enrollmentData = data.value.enrollment_progress || {}

  return batches.map(batch => {
    const batchCy = courseYears.filter(cy => cy.batch_id === batch.id)
    const batchExams = examResults.filter(er => er.batch_id === batch.id)
    const batchCert = certData[batch.id] || {}
    const batchPortal = portalData.filter(p => p.batch_code === batch.batch_code)
    const batchEnroll = enrollmentData[batch.id] || {}

    return {
      ...batch,
      course_years: batchCy,
      exam_results: batchExams,
      certificate: batchCert,
      portal_status: batchPortal,
      enrollment: {
        total: batchEnroll.total_enrollments || 0,
        active: batchEnroll.active_enrollments || 0,
        completed: batchEnroll.completed_enrollments || 0,
        withdrawn: batchEnroll.withdrawn_enrollments || 0,
        cancelled: batchEnroll.cancelled_enrollments || 0,
      }
    }
  })
})

// ITSU Utilization with capacity calculation
const itsuUtilization = computed(() => {
  if (!data.value?.itsu_utilization) return []
  return data.value.itsu_utilization.map(itsu => {
    const capacity = Number(itsu.unit_strength ?? 0)
    const admissions = Number(itsu.total_admissions ?? 0)
    const utilizationPct = capacity > 0 ? ((admissions / capacity) * 100).toFixed(1) : '0.0'
    return {
      ...itsu,
      capacity,
      admissions,
      utilizationPct,
      activeBatches: Number(itsu.active_batches ?? 0),
      plannedBatches: Number(itsu.planned_batches ?? 0),
    }
  })
})
</script>

<template>
  <div class="module-page academic-report-page">
    <div class="page-heading">
      <div>
        <h1>Academic Progress Report</h1>
        <p class="page-subtitle">Batch-wise enrollment, course year progress, exam results, certificates & ITSU utilization</p>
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

    <div v-else-if="data" class="academic-report">
      <!-- Tab Navigation -->
      <div class="report-tabs">
        <button v-for="tab in tabs" :key="tab.id"
          :class="['tab-btn', { active: activeTab === tab.id }]"
          @click="activeTab = tab.id">
          <i :class="tab.icon"></i> {{ tab.label }}
        </button>
      </div>

      <!-- Batches Overview Tab -->
      <div v-if="activeTab === 'batches'" class="tab-content">
        <section class="report-section">
          <h2>Batch Summary</h2>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" class="erp-table" sort-field="training_start_date" :sort-order="-1">
            <Column field="batch_code" header="Batch Code" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" />
            <Column field="session_code" header="Session" :sortable="true" />
            <Column field="training_pattern" header="Pattern" :sortable="true">
              <template #body="{ data }">{{ data.training_pattern }}</template>
            </Column>
            <Column field="status" header="Batch Status" :sortable="true">
              <template #body="{ data }"><Tag :value="data.status" :severity="getStatusColor(data.status)"></Tag></template>
            </Column>
            <Column field="approved_admissions" header="Approved" :sortable="true" />
            <Column field="pending_admissions" header="Pending" :sortable="true" />
            <Column field="with_prn" header="With PRN" :sortable="true" />
            <Column field="seat_capacity" header="Capacity" :sortable="true" />
            <Column field="training_start_date" header="Training Start" :sortable="true" />
            <Column field="training_period_end_date" header="Training End" :sortable="true" />
            <Column header="Actions" style="width: 120px">
              <template #body="{ data }">
                <RouterLink :to="prefix + '/admissions?tab=application'" :query="{ batch_id: data.id }" class="p-button p-button-sm p-button-outlined mr-1" target="_blank">Admissions</RouterLink>
                <RouterLink :to="prefix + '/examinations?tab=attempts'" :query="{ batch_id: data.id }" class="p-button p-button-sm p-button-outlined" target="_blank">Exams</RouterLink>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Course Year Progress Tab -->
      <div v-if="activeTab === 'course-years'" class="tab-content">
        <section class="report-section">
          <h2>Course Year Progress</h2>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" class="erp-table" row-group-mode="subheader" group-rows-by="trade_name">
            <template #groupheader="{ data }">
              <div class="flex flex-column gap-1">
                <strong>{{ data.trade_name }} ({{ data.dgt_trade_code }})</strong>
                <span>{{ data.shift_name }} · Unit {{ data.unit_number }} · {{ data.training_pattern }}</span>
              </div>
            </template>
            <Column field="batch_code" header="Batch" />
            <Column field="course_year" header="Year" style="width: 80px">
              <template #body="{ data }">
                <span v-if="data.course_years?.length">
                  <span v-for="cy in data.course_years" :key="cy.course_year" class="year-badge" :class="cy.planning_status.toLowerCase()">
                    Year {{ cy.course_year }}: {{ cy.planning_status }}
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="training_start_date" header="Training Start" style="width: 140px">
              <template #body="{ data }">
                <span v-if="data.course_years?.length">
                  <span v-for="cy in data.course_years" :key="cy.course_year" style="display:block;">{{ cy.training_start_date || 'Not set' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="expected_end_date" header="Training End" style="width: 140px">
              <template #body="{ data }">
                <span v-if="data.course_years?.length">
                  <span v-for="cy in data.course_years" :key="cy.course_year" style="display:block;">{{ cy.expected_end_date || 'Not set' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="planning_status" header="Planning Status" style="width: 140px">
              <template #body="{ data }">
                <span v-if="data.course_years?.length">
                  <span v-for="cy in data.course_years" :key="cy.course_year" style="display:block;">
                    <Tag :value="cy.planning_status" :severity="cy.planning_status === 'CONFIRMED' ? 'success' : cy.planning_status === 'COMPLETED' ? 'success' : 'info'"></Tag>
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column header="Linked Calendar" style="width: 180px">
              <template #body="{ data }">
                <span v-if="data.course_years?.length">
                  <span v-for="cy in data.course_years" :key="cy.course_year" style="display:block; font-size:0.8125rem;">
                    {{ cy.training_session_year || '—' }} / {{ cy.training_session_code || '—' }}
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <template #empty>No batches found</template>
          </DataTable>
        </section>
      </div>

      <!-- Enrollment Progress Tab -->
      <div v-if="activeTab === 'enrollments'" class="tab-content">
        <section class="report-section">
          <h2>Enrollment Progress by Batch</h2>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" class="erp-table">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="enrollment.total" header="Total Enrolled" :sortable="true" style="width: 120px" />
            <Column field="enrollment.active" header="Active" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.enrollment.active" severity="success"></Tag></template>
            </Column>
            <Column field="enrollment.completed" header="Completed" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.enrollment.completed" severity="success"></Tag></template>
            </Column>
            <Column field="enrollment.withdrawn" header="Withdrawn" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.enrollment.withdrawn" severity="warn"></Tag></template>
            </Column>
            <Column field="enrollment.cancelled" header="Cancelled" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.enrollment.cancelled" severity="danger"></Tag></template>
            </Column>
            <Column field="approved_admissions" header="Approved Admissions" :sortable="true" />
            <Column field="with_prn" header="With PRN" :sortable="true" />
            <Column header="Completion Rate" style="width: 140px">
              <template #body="{ data }">
                const total = data.enrollment.total || 0
                const completed = data.enrollment.completed || 0
                <span :class="total > 0 && completed / total === 1 ? 'text-green-600 font-semibold' : 'text-orange-600'">
                  {{ formatPercent(completed, total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Exam Results Tab -->
      <div v-if="activeTab === 'exams'" class="tab-content">
        <section class="report-section">
          <h2>Exam Results Summary</h2>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" class="erp-table" row-group-mode="subheader" group-rows-by="trade_name">
            <template #groupheader="{ data }">
              <div class="flex flex-column gap-1">
                <strong>{{ data.trade_name }} ({{ data.dgt_trade_code }})</strong>
                <span>{{ data.shift_name }} · Unit {{ data.unit_number }}</span>
              </div>
            </template>
            <Column field="batch_code" header="Batch" />
            <Column field="course_year" header="Year" style="width: 80px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;">Year {{ er.course_year }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="total_attempts" header="Attempts" style="width: 100px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;">{{ er.total_attempts }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="passed" header="Passed" style="width: 100px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;" class="text-green-600 font-semibold">{{ er.passed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="failed" header="Failed" style="width: 100px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;" class="text-red-600">{{ er.failed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="absent" header="Absent" style="width: 100px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;" class="text-orange-600">{{ er.absent }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="pending" header="Pending" style="width: 100px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;" class="text-blue-600">{{ er.pending }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column header="Pass Rate" style="width: 140px">
              <template #body="{ data }">
                <span v-if="data.exam_results?.length">
                  <span v-for="er in data.exam_results" :key="er.course_year" style="display:block;">
                    <span :class="er.total_attempts > 0 && er.passed / er.total_attempts === 1 ? 'text-green-600 font-semibold' : 'text-orange-600'">
                      {{ formatPercent(er.passed, er.total_attempts) }}%
                    </span>
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Certificates Tab -->
      <div v-if="activeTab === 'certificates'" class="tab-content">
        <section class="report-section">
          <h2>Certificate Eligibility & Status</h2>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" class="erp-table">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="certificate.total_enrollments" header="Total Enrolled" :sortable="true" style="width: 130px" />
            <Column field="certificate.completed_enrollments" header="Completed" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="data.certificate?.completed_enrollments ?? 0" severity="success"></Tag></template>
            </Column>
            <Column field="certificate.certificates_issued" header="Issued" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.certificate?.certificates_issued ?? 0" severity="success"></Tag></template>
            </Column>
            <Column field="certificate.certificates_pending" header="Pending Issue" :sortable="true" style="width: 140px">
              <template #body="{ data }"><Tag :value="data.certificate?.certificates_pending ?? 0" severity="warn"></Tag></template>
            </Column>
            <Column field="certificate.certificates_not_created" header="Not Created" :sortable="true" style="width: 140px">
              <template #body="{ data }"><Tag :value="data.certificate?.certificates_not_created ?? 0" severity="info"></Tag></template>
            </Column>
            <Column header="Issue Rate" style="width: 140px">
              <template #body="{ data }">
                const total = data.certificate?.total_enrollments || 0
                const issued = data.certificate?.certificates_issued || 0
                <span :class="total > 0 && issued / total === 1 ? 'text-green-600 font-semibold' : 'text-orange-600'">
                  {{ formatPercent(issued, total) }}%
                </span>
              </template>
            </Column>
            <Column header="Actions" style="width: 150px">
              <template #body="{ data }">
                <RouterLink v-if="data.certificate && data.certificate.certificates_pending > 0"
                  :to="prefix + '/examinations?tab=certificates'" class="p-button p-button-sm p-button-outlined" target="_blank">
                  Issue Certificates
                </RouterLink>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- ITSU Utilization Tab -->
      <div v-if="activeTab === 'itsu'" class="tab-content">
        <section class="report-section">
          <h2>ITSU Utilization & Capacity</h2>
          <DataTable :value="itsuUtilization" responsive-layout="scroll" class="erp-table" sort-field="utilizationPct" :sort-order="-1">
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="dgt_trade_code" header="DGT Code" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="is_dst_affiliated" header="Dual Mode" :sortable="true" style="width: 100px">
              <template #body="{ data }"><Tag :value="data.is_dst_affiliated ? 'Yes' : 'No'" :severity="data.is_dst_affiliated ? 'success' : 'secondary'"></Tag></template>
            </Column>
            <Column field="status" header="ITSU Status" :sortable="true" style="width: 120px">
              <template #body="{ data }"><Tag :value="data.status" :severity="getStatusColor(data.status)"></Tag></template>
            </Column>
            <Column field="capacity" header="Capacity/Unit" :sortable="true" style="width: 130px" />
            <Column field="activeBatches" header="Active Batches" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="data.activeBatches" severity="success"></Tag></template>
            </Column>
            <Column field="plannedBatches" header="Planned Batches" :sortable="true" style="width: 140px">
              <template #body="{ data }"><Tag :value="data.plannedBatches" severity="info"></Tag></template>
            </Column>
            <Column field="admissions" header="Total Admissions" :sortable="true" style="width: 150px" />
            <Column header="Utilization" style="width: 140px">
              <template #body="{ data }">
                <div class="utilization-bar">
                  <div class="utilization-fill" :style="{ width: data.utilizationPct + '%' }"
                    :class="data.utilizationPct >= 100 ? 'full' : data.utilizationPct >= 80 ? 'high' : ''"></div>
                </div>
                <span class="utilization-text">{{ data.utilizationPct }}%</span>
              </template>
            </Column>
            <Column field="affiliation_status" header="Affiliation" :sortable="true" style="width: 130px">
              <template #body="{ data }"><Tag :value="data.affiliation_status" :severity="data.affiliation_status === 'AFFILIATED' ? 'success' : 'warn'"></Tag></template>
            </Column>
            <Column field="affiliation_order_number" header="Order Number" :sortable="true" />
          </DataTable>
        </section>
      </div>

      <!-- Portal Status Tab -->
      <div v-if="activeTab === 'portal'" class="tab-content">
        <section class="report-section">
          <h2>SIDH Portal Status by Batch</h2>
          <DataTable :value="data.portal_status" responsive-layout="scroll" class="erp-table">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 180px">
              <template #body="{ data }"><Tag :value="data.portal_status" :severity="getStatusColor(data.portal_status)"></Tag></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>

          <!-- Summary Cards -->
          <div class="portal-summary" v-if="enrichedBatches.length">
            <div v-for="batch in enrichedBatches" :key="batch.id" class="portal-batch-card">
              <h3>{{ batch.batch_code }} — {{ batch.trade_name }} ({{ batch.shift_name }})</h3>
              <div class="portal-stats">
                <div class="portal-stat not-tracked"><span class="stat-label">Not Tracked</span><span class="stat-value">{{ batch.portal_status.find(p => p.portal_status === 'NOT_TRACKED')?.count || 0 }}</span></div>
                <div class="portal-stat sent-back"><span class="stat-label">Sent Back</span><span class="stat-value">{{ batch.portal_status.find(p => p.portal_status === 'SENT_BACK')?.count || 0 }}</span></div>
                <div class="portal-stat migrated"><span class="stat-label">Migrated</span><span class="stat-value">{{ batch.portal_status.find(p => p.portal_status === 'MIGRATED')?.count || 0 }}</span></div>
                <div class="portal-stat verified"><span class="stat-label">SIDH Verified</span><span class="stat-value">{{ batch.portal_status.find(p => p.portal_status === 'SIDH_VERIFIED')?.count || 0 }}</span></div>
              </div>
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>

<script>
const tabs = [
  { id: 'batches', label: 'Batches', icon: 'pi pi-calendar' },
  { id: 'course-years', label: 'Course Years', icon: 'pi pi-book' },
  { id: 'enrollments', label: 'Enrollments', icon: 'pi pi-users' },
  { id: 'exams', label: 'Exam Results', icon: 'pi pi-graduation-cap' },
  { id: 'certificates', label: 'Certificates', icon: 'pi pi-verified' },
  { id: 'itsu', label: 'ITSU Utilization', icon: 'pi pi-sitemap' },
  { id: 'portal', label: 'SIDH Portal', icon: 'pi pi-send' },
]

export default {
  data() {
    return { tabs }
  },
  methods: {
    getStatusColor(status) {
      const colors = { ACTIVE: 'success', PLANNED: 'info', COMPLETED: 'success', CANCELLED: 'danger', PENDING: 'warn', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', MIGRATED: 'info', SIDH_VERIFIED: 'success', NOT_TRACKED: 'secondary', SENT_BACK: 'warn' }
      return colors[status] || 'secondary'
    },
    formatPercent(num, den) { return den > 0 ? ((num / den) * 100).toFixed(1) : '0.0' },
  },
}
</script>

<style scoped>
.academic-report-page .report-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.academic-report-page .tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.academic-report-page .tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.academic-report-page .tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.academic-report-page .tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.academic-report-page .report-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; box-shadow: var(--shadow-1); }
.academic-report-page .report-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }

/* Year Badges */
.year-badge { display: inline-block; padding: 0.25rem 0.5rem; border-radius: 4px; font-size: 0.75rem; font-weight: 600; margin-right: 0.5rem; margin-bottom: 0.25rem; }
.year-badge.planned { background: var(--blue-100); color: var(--blue-700); }
.year-badge.confirmed { background: var(--green-100); color: var(--green-700); }
.year-badge.completed { background: var(--green-100); color: var(--green-700); }

/* Utilization Bar */
.utilization-bar { height: 8px; background: var(--surface-200); border-radius: 4px; overflow: hidden; margin-bottom: 0.25rem; }
.utilization-fill { height: 100%; background: var(--green-500); border-radius: 4px; transition: width 0.3s ease; }
.utilization-fill.high { background: var(--orange-500); }
.utilization-fill.full { background: var(--red-500); }
.utilization-text { font-size: 0.75rem; font-weight: 600; color: var(--text-color); }

/* Portal Summary */
.portal-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 1rem; margin-top: 1.5rem; }
.portal-batch-card { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; border: 1px solid var(--surface-200); }
.portal-batch-card h3 { margin: 0 0 0.75rem; font-size: 1rem; color: var(--text-color); }
.portal-stats { display: flex; gap: 1rem; flex-wrap: wrap; }
.portal-stat { display: flex; flex-direction: column; align-items: center; padding: 0.75rem 1rem; background: var(--surface-100); border-radius: var(--border-radius); min-width: 80px; }
.portal-stat.not-tracked { border-top: 3px solid var(--surface-400); }
.portal-stat.sent-back { border-top: 3px solid var(--orange-500); }
.portal-stat.migrated { border-top: 3px solid var(--cyan-500); }
.portal-stat.verified { border-top: 3px solid var(--green-500); }
.portal-stat .stat-label { font-size: 0.75rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.portal-stat .stat-value { font-size: 1.25rem; font-weight: 700; color: var(--text-color); }

/* Responsive */
@media (max-width: 768px) {
  .academic-report-page .report-tabs { justify-content: center; }
  .academic-report-page .portal-stats { justify-content: center; }
}
</style>