<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { can, session } from '../lib/session'
import { sessionLabel } from '../lib/labels'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('batches')

const tabs = [
  { id: 'batches', label: 'Batches', icon: 'pi pi-calendar' },
  { id: 'course-years', label: 'Course Years', icon: 'pi pi-book' },
  { id: 'enrollments', label: 'Enrollments', icon: 'pi pi-users' },
  { id: 'exams', label: 'Exam Results', icon: 'pi pi-graduation-cap' },
  { id: 'certificates', label: 'Certificates', icon: 'pi pi-verified' },
  { id: 'itsu', label: 'ITSU Utilization', icon: 'pi pi-sitemap' },
  { id: 'portal', label: 'SIDH Portal', icon: 'pi pi-send' },
]
// The server omits domain sections the caller cannot read (they arrive as null), so hide their tabs too.
const hasAdmissions = computed(() => data.value?.enrollment_progress != null || data.value?.itsu_utilization != null || data.value?.portal_status != null)
const hasExams = computed(() => data.value?.exam_results != null)
const hasCertificates = computed(() => data.value?.certificate_eligibility != null)
const availableTabs = computed(() => tabs.filter(tab => {
  if (tab.id === 'enrollments') return hasAdmissions.value
  if (tab.id === 'exams') return hasExams.value
  if (tab.id === 'certificates') return hasCertificates.value
  if (tab.id === 'itsu') return data.value?.itsu_utilization != null
  if (tab.id === 'portal') return data.value?.portal_status != null
  return true
}))
watch(availableTabs, list => {
  if (list.length && !list.some(tab => tab.id === activeTab.value)) activeTab.value = list[0].id
})

async function loadReport() {
  if (!session.activeInstitute?.id) {
    loading.value = false
    return
  }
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

const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'
const getStatusColor = (status) => {
  const colors = { PROVISIONAL: 'warn', ACTIVE: 'success', PLANNED: 'info', COMPLETED: 'success', CANCELLED: 'danger', PENDING: 'warn', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', DET_UPLOADED: 'info', SIDH_VERIFIED: 'success', NOT_TRACKED: 'secondary', SENT_BACK: 'warn' }
  return colors[status] || 'secondary'
}
const planningSeverity = status => ['CONFIRMED', 'COMPLETED'].includes(status) ? 'success' : 'info'
function go(path, batchId, extraQuery = {}) {
  const target = router.resolve({ path: prefix.value + path, query: { ...extraQuery, batch_id: batchId } }).href
  window.open(target, '_blank', 'noopener,noreferrer')
}

const enrichedBatches = computed(() => {
  if (!data.value?.batches) return []
  const batches = data.value.batches
  const courseYears = data.value.course_years || []
  const examResults = data.value.exam_results || []
  // These API collections are lists of rows carrying batch_id; index them by batch for the per-batch lookup.
  const certData = Object.fromEntries((data.value.certificate_eligibility || []).map(row => [row.batch_id, row]))
  const portalData = data.value.portal_status || []
  const enrollmentData = Object.fromEntries((data.value.enrollment_progress || []).map(row => [row.batch_id, row]))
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
        provisional: batchEnroll.provisional_enrollments || 0,
        active: batchEnroll.active_enrollments || 0,
        completed: batchEnroll.completed_enrollments || 0,
        withdrawn: batchEnroll.withdrawn_enrollments || 0,
        cancelled: batchEnroll.cancelled_enrollments || 0,
      },
    }
  })
})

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

const portalStats = computed(() => [
  { key: 'NOT_TRACKED', label: 'Not Tracked', css: 'border-top-3 border-gray-400' },
  { key: 'SENT_BACK', label: 'Sent Back', css: 'border-top-3 border-orange-500' },
  { key: 'DET_UPLOADED', label: 'DET Uploaded', css: 'border-top-3 border-cyan-500' },
  { key: 'SIDH_VERIFIED', label: 'SIDH Verified', css: 'border-top-3 border-green-500' },
])
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Academic Progress Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Batch-wise enrollment, course year progress, exam results, certificates &amp; ITSU utilization</p>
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
          <Tab v-for="tab in availableTabs" :key="tab.id" :value="tab.id">
            <i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}
          </Tab>
        </TabList>
      </Tabs>

      <!-- Batches Overview Tab -->
      <Card v-if="activeTab === 'batches'">
        <template #title>Batch Summary</template>
        <template #content>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" sort-field="training_start_date" :sort-order="-1">
            <Column field="batch_code" header="Batch Code" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" />
            <Column field="session_code" header="Session" :sortable="true" />
            <Column field="training_pattern" header="Pattern" :sortable="true" />
            <Column field="status" header="Batch Status" :sortable="true">
              <template #body="{ data: row }"><Tag :value="row.status" :severity="getStatusColor(row.status)" /></template>
            </Column>
            <Column v-if="hasAdmissions" field="approved_admissions" header="Approved" :sortable="true" />
            <Column v-if="hasAdmissions" field="pending_admissions" header="Pending" :sortable="true" />
            <Column v-if="hasAdmissions" field="with_prn" header="With PRN" :sortable="true" />
            <Column v-if="hasAdmissions" field="occupied_seats" header="Seats Occupied" :sortable="true" />
            <Column field="seat_capacity" header="Capacity" :sortable="true" />
            <Column field="training_start_date" header="Training Start" :sortable="true" />
            <Column field="training_period_end_date" header="Training End" :sortable="true" />
            <Column header="Actions" style="width: 200px">
              <template #body="{ data: row }">
                <div class="flex flex-wrap gap-2">
                  <Button v-if="hasAdmissions && can('admission.view')" label="Admissions" size="small" variant="outlined" @click="go('/admissions', row.id, { tab: 'application' })" />
                  <Button v-if="hasExams && can('examination.view')" label="Exams" size="small" variant="outlined" @click="go('/examinations', row.id, { tab: 'attempts' })" />
                </div>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Course Year Progress Tab -->
      <Card v-if="activeTab === 'course-years'">
        <template #title>Course Year Progress</template>
        <template #content>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" row-group-mode="subheader" group-rows-by="trade_name">
            <template #groupheader="{ data: row }">
              <div class="flex flex-column gap-1">
                <strong>{{ row.trade_name }} ({{ row.dgt_trade_code }})</strong>
                <span class="text-color-secondary text-sm">{{ row.shift_name }} · Unit {{ row.unit_number }} · {{ row.training_pattern }}</span>
              </div>
            </template>
            <Column field="batch_code" header="Batch" />
            <Column field="course_year" header="Year" style="width: 200px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <Tag v-for="cy in row.course_years" :key="cy.course_year" class="mr-1 mb-1" :value="`Year ${cy.course_year}: ${cy.planning_status}`" :severity="planningSeverity(cy.planning_status)" />
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="training_start_date" header="Training Start" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <span v-for="cy in row.course_years" :key="cy.course_year" class="block">{{ cy.training_start_date || 'Not set' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="expected_end_date" header="Training End" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <span v-for="cy in row.course_years" :key="cy.course_year" class="block">{{ cy.expected_end_date || 'Not set' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="planning_status" header="Planning Status" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <Tag v-for="cy in row.course_years" :key="cy.course_year" class="block mb-1" :value="cy.planning_status" :severity="planningSeverity(cy.planning_status)" />
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column header="Linked Calendar" style="width: 180px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <span v-for="cy in row.course_years" :key="cy.course_year" class="block text-sm">
                    {{ cy.training_session_year ? sessionLabel(cy.training_session_year) : '—' }} / {{ cy.training_session_code || '—' }}
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <template #empty>No batches found</template>
          </DataTable>
        </template>
      </Card>

      <!-- Enrollment Progress Tab -->
      <Card v-if="activeTab === 'enrollments'">
        <template #title>Enrollment Progress by Batch</template>
        <template #content>
          <DataTable :value="enrichedBatches" responsive-layout="scroll">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="enrollment.total" header="Total Enrolled" :sortable="true" style="width: 120px" />
            <Column field="enrollment.active" header="Active" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.enrollment.active" severity="success" /></template>
            </Column>
            <Column field="enrollment.provisional" header="Provisional" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.enrollment.provisional" severity="warn" /></template>
            </Column>
            <Column field="enrollment.completed" header="Completed" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.enrollment.completed" severity="success" /></template>
            </Column>
            <Column field="enrollment.withdrawn" header="Withdrawn" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.enrollment.withdrawn" severity="warn" /></template>
            </Column>
            <Column field="enrollment.cancelled" header="Cancelled" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.enrollment.cancelled" severity="danger" /></template>
            </Column>
            <Column v-if="hasAdmissions" field="approved_admissions" header="Approved Admissions" :sortable="true" />
            <Column v-if="hasAdmissions" field="with_prn" header="With PRN" :sortable="true" />
            <Column header="Completion Rate" style="width: 140px">
              <template #body="{ data: row }">
                <span :class="row.enrollment.total > 0 && row.enrollment.completed / row.enrollment.total === 1 ? 'text-green-500 font-semibold' : 'text-orange-500'">
                  {{ formatPercent(row.enrollment.completed, row.enrollment.total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Exam Results Tab -->
      <Card v-if="activeTab === 'exams'">
        <template #title>Exam Results Summary</template>
        <template #content>
          <DataTable :value="enrichedBatches" responsive-layout="scroll" row-group-mode="subheader" group-rows-by="trade_name">
            <template #groupheader="{ data: row }">
              <div class="flex flex-column gap-1">
                <strong>{{ row.trade_name }} ({{ row.dgt_trade_code }})</strong>
                <span class="text-color-secondary text-sm">{{ row.shift_name }} · Unit {{ row.unit_number }}</span>
              </div>
            </template>
            <Column field="batch_code" header="Batch" />
            <Column field="course_year" header="Year" style="width: 80px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block">Year {{ er.course_year }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="total_attempts" header="Attempts" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block">{{ er.total_attempts }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="passed" header="Passed" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-green-500 font-semibold">{{ er.passed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="failed" header="Failed" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-red-500">{{ er.failed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="absent" header="Absent" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-orange-500">{{ er.absent }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="pending" header="Pending" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-blue-500">{{ er.pending }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column header="Pass Rate" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block">
                    <span :class="er.total_attempts > 0 && er.passed / er.total_attempts === 1 ? 'text-green-500 font-semibold' : 'text-orange-500'">
                      {{ formatPercent(er.passed, er.total_attempts) }}%
                    </span>
                  </span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Certificates Tab -->
      <Card v-if="activeTab === 'certificates'">
        <template #title>Certificate Eligibility &amp; Status</template>
        <template #content>
          <DataTable :value="enrichedBatches" responsive-layout="scroll">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="certificate.total_enrollments" header="Total Enrolled" :sortable="true" style="width: 130px" />
            <Column field="certificate.completed_enrollments" header="Completed" :sortable="true" style="width: 130px">
              <template #body="{ data: row }"><Tag :value="row.certificate?.completed_enrollments ?? 0" severity="success" /></template>
            </Column>
            <Column field="certificate.certificates_issued" header="Issued" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.certificate?.certificates_issued ?? 0" severity="success" /></template>
            </Column>
            <Column field="certificate.certificates_pending" header="Pending Issue" :sortable="true" style="width: 140px">
              <template #body="{ data: row }"><Tag :value="row.certificate?.certificates_pending ?? 0" severity="warn" /></template>
            </Column>
            <Column field="certificate.certificates_not_created" header="Not Created" :sortable="true" style="width: 140px">
              <template #body="{ data: row }"><Tag :value="row.certificate?.certificates_not_created ?? 0" severity="info" /></template>
            </Column>
            <Column header="Issue Rate" style="width: 140px">
              <template #body="{ data: row }">
                <span :class="(row.certificate?.total_enrollments || 0) > 0 && (row.certificate?.certificates_issued || 0) / (row.certificate?.total_enrollments || 1) === 1 ? 'text-green-500 font-semibold' : 'text-orange-500'">
                  {{ formatPercent(row.certificate?.certificates_issued || 0, row.certificate?.total_enrollments || 0) }}%
                </span>
              </template>
            </Column>
            <Column header="Actions" style="width: 170px">
              <template #body="{ data: row }">
                <Button v-if="row.certificate && row.certificate.certificates_pending > 0 && can('certificate.issue')" label="Issue Certificates" size="small" variant="outlined" @click="go('/examinations', row.id, { tab: 'certificates' })" />
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- ITSU Utilization Tab -->
      <Card v-if="activeTab === 'itsu'">
        <template #title>ITSU Utilization &amp; Capacity</template>
        <template #content>
          <DataTable :value="itsuUtilization" responsive-layout="scroll" sort-field="utilizationPct" :sort-order="-1">
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="dgt_trade_code" header="DGT Code" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="is_dst_affiliated" header="Dual Mode" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.is_dst_affiliated ? 'Yes' : 'No'" :severity="row.is_dst_affiliated ? 'success' : 'secondary'" /></template>
            </Column>
            <Column field="status" header="ITSU Status" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.status" :severity="getStatusColor(row.status)" /></template>
            </Column>
            <Column field="capacity" header="Capacity/Unit" :sortable="true" style="width: 130px" />
            <Column field="activeBatches" header="Active Batches" :sortable="true" style="width: 130px">
              <template #body="{ data: row }"><Tag :value="row.activeBatches" severity="success" /></template>
            </Column>
            <Column field="plannedBatches" header="Planned Batches" :sortable="true" style="width: 140px">
              <template #body="{ data: row }"><Tag :value="row.plannedBatches" severity="info" /></template>
            </Column>
            <Column field="admissions" header="Total Admissions" :sortable="true" style="width: 150px" />
            <Column header="Utilization" style="width: 160px">
              <template #body="{ data: row }">
                <ProgressBar :value="Number(row.utilizationPct)" :show-value="false" :style="{ height: '0.5rem' }" />
                <span class="text-xs font-semibold">{{ row.utilizationPct }}%</span>
              </template>
            </Column>
            <Column field="affiliation_status" header="Affiliation" :sortable="true" style="width: 130px">
              <template #body="{ data: row }"><Tag :value="row.affiliation_status" :severity="row.affiliation_status === 'AFFILIATED' ? 'success' : 'warn'" /></template>
            </Column>
            <Column field="affiliation_order_number" header="Order Number" :sortable="true" />
          </DataTable>
        </template>
      </Card>

      <!-- Portal Status Tab -->
      <Card v-if="activeTab === 'portal'">
        <template #title>SIDH Portal Status by Batch</template>
        <template #content>
          <DataTable :value="data.portal_status || []" responsive-layout="scroll">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 180px">
              <template #body="{ data: row }"><Tag :value="row.portal_status" :severity="getStatusColor(row.portal_status)" /></template>
            </Column>
            <Column field="count" header="Count" :sortable="true" style="width: 100px" />
          </DataTable>

          <div v-if="enrichedBatches.length" class="grid mt-3">
            <div v-for="batch in enrichedBatches" :key="batch.id" class="col-12 xl:col-6">
              <div class="surface-50 border-round p-3">
                <h3 class="mt-0 mb-3 text-base font-bold">{{ batch.batch_code }} — {{ batch.trade_name }} ({{ batch.shift_name }})</h3>
                <div class="flex flex-wrap gap-2">
                  <div v-for="stat in portalStats" :key="stat.key" class="flex flex-column align-items-center p-3 surface-card border-round" :class="stat.css" style="min-width: 6rem;">
                    <span class="text-color-secondary text-xs">{{ stat.label }}</span>
                    <span class="text-xl font-bold">{{ batch.portal_status.find(p => p.portal_status === stat.key)?.count || 0 }}</span>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </template>
      </Card>
    </div>

    <Message v-else severity="info" :closable="false">Select an institute to view the academic progress report.</Message>
  </div>
</template>
