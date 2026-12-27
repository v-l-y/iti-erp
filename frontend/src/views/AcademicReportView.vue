<script setup>
import { formatIst } from '../lib/datetime'
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { can, session } from '../lib/session'
import { codeLabel, sessionLabel, statusSeverity } from '../lib/labels'
import SectionTabs from '../components/SectionTabs.vue'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('batches')

const tabs = [
  { id: 'batches', label: 'Batches' },
  { id: 'course-years', label: 'Course Years' },
  { id: 'enrollments', label: 'Enrollments' },
  { id: 'exams', label: 'Exam Results' },
  { id: 'certificates', label: 'Certificates' },
  { id: 'itsu', label: 'ITSU Utilization' },
  { id: 'portal', label: 'SIDH Portal' },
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
// The open tab is kept in the URL so refresh, Back and shared links return to the same view.
const tabFromRoute = () => tabs.some(tab => tab.id === String(route.query.tab)) ? String(route.query.tab) : 'batches'
activeTab.value = tabFromRoute()
watch(() => route.query.tab, () => { activeTab.value = tabFromRoute() })
function pickTab(tab) {
  activeTab.value = tab
  router.replace({ query: { ...route.query, tab } })
}
// A report section the caller may not read is not offered: use the first tab it can see instead.
watch([availableTabs, data], ([list]) => {
  if (!data.value || !list.length) return
  const requested = tabFromRoute()
  const target = list.some(tab => tab.id === requested) ? requested : (list.some(tab => tab.id === activeTab.value) ? activeTab.value : list[0].id)
  if (target !== activeTab.value) activeTab.value = target
  if (String(route.query.tab || 'batches') !== target) router.replace({ query: { ...route.query, tab: target } })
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
const issuable = row => row.certificate?.certificates_pending > 0 && can('certificate.issue')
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
  { key: 'SENT_BACK', label: 'Sent Back', css: 'border-top-3 border-orange-700' },
  { key: 'DET_UPLOADED', label: 'DET Uploaded', css: 'border-top-3 border-cyan-700' },
  { key: 'SIDH_VERIFIED', label: 'SIDH Verified', css: 'border-top-3 border-green-700' },
])
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Academic Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Batch-wise enrollment, course year progress, exam results, certificates &amp; ITSU utilization</p>
      </div>
      <Tag v-if="previewMode" value="Blueprint preview" severity="warn" />
    </div>

    <LoadingState v-if="loading" />
    <LoadError v-else-if="error" :message="error" @retry="loadReport" />

    <div v-else-if="data" class="flex flex-column gap-4">
      <SectionTabs :model-value="activeTab" :tabs="availableTabs" label="Academic report sections" @update:model-value="pickTab" />

      <!-- Batches Overview Tab -->
      <Card v-if="activeTab === 'batches'">
        <template #title><h2 class="m-0 text-xl font-medium">Batch Summary</h2></template>
        <template #content>
          <DataTable :value="enrichedBatches" sort-field="training_start_date" :sort-order="-1">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" />
            <Column field="session_year" header="Session" :sortable="true" />
            <Column field="training_pattern" header="Pattern" :sortable="true" />
            <Column field="status" header="Batch Status" :sortable="true" />
            <Column v-if="hasAdmissions" field="approved_admissions" header="Approved" :sortable="true" />
            <Column v-if="hasAdmissions" field="pending_admissions" header="Pending" :sortable="true" />
            <Column v-if="hasAdmissions" field="with_prn" header="With PRN" :sortable="true" />
            <Column v-if="hasAdmissions" field="occupied_seats" header="Seats Occupied" :sortable="true" />
            <Column field="seat_capacity" header="Capacity" :sortable="true" />
            <Column field="training_start_date" header="Training Start" :sortable="true" />
            <Column field="training_period_end_date" header="Training End" :sortable="true" />
            <Column v-if="(hasAdmissions && can('admission.view')) || (hasExams && can('examination.view'))" header="Actions">
              <template #body="{ data: row }">
                <div class="flex gap-2">
                  <Button v-if="hasAdmissions && can('admission.view')" label="Admissions" icon="pi pi-external-link" icon-pos="right" size="small" variant="outlined" title="Opens in a new tab" :aria-label="`Admissions for ${row.batch_code} (opens in new tab)`" @click="go('/admissions', row.id, { tab: 'application' })" />
                  <Button v-if="hasExams && can('examination.view')" label="Exams" icon="pi pi-external-link" icon-pos="right" size="small" variant="outlined" title="Opens in a new tab" :aria-label="`Exams for ${row.batch_code} (opens in new tab)`" @click="go('/examinations', row.id, { tab: 'attempts' })" />
                </div>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Course Year Progress Tab -->
      <Card v-if="activeTab === 'course-years'">
        <template #title><h2 class="m-0 text-xl font-medium">Course Year Progress</h2></template>
        <template #content>
          <DataTable :value="enrichedBatches" row-group-mode="subheader" group-rows-by="trade_name">
            <template #groupheader="{ data: row }">
              <div class="flex flex-column gap-1">
                <strong>{{ row.trade_name }} ({{ row.dgt_trade_code }})</strong>
                <span class="text-color-secondary text-sm">{{ row.shift_name }} · Unit {{ row.unit_number }} · {{ codeLabel(row.training_pattern) }}</span>
              </div>
            </template>
            <Column field="batch_code" header="Batch" />
            <Column field="course_year" header="Year" style="width: 200px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <Tag v-for="cy in row.course_years" :key="cy.course_year" class="mr-1 mb-1" :value="`Year ${cy.course_year}: ${codeLabel(cy.planning_status)}`" :severity="statusSeverity(cy.planning_status)" />
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="training_start_date" header="Training Start" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <span v-for="cy in row.course_years" :key="cy.course_year" class="block">{{ formatIst(cy.training_start_date) || '—' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="expected_end_date" header="Training End" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <span v-for="cy in row.course_years" :key="cy.course_year" class="block">{{ formatIst(cy.expected_end_date) || '—' }}</span>
                </span>
                <span v-else>—</span>
              </template>
            </Column>
            <Column field="planning_status" header="Planning Status" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.course_years?.length">
                  <Tag v-for="cy in row.course_years" :key="cy.course_year" class="block mb-1" :value="codeLabel(cy.planning_status)" :severity="statusSeverity(cy.planning_status)" />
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
          </DataTable>
        </template>
      </Card>

      <!-- Enrollment Progress Tab -->
      <Card v-if="activeTab === 'enrollments'">
        <template #title><h2 class="m-0 text-xl font-medium">Enrollment Progress by Batch</h2></template>
        <template #content>
          <DataTable :value="enrichedBatches">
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
                <span :class="row.enrollment.total > 0 && row.enrollment.completed / row.enrollment.total === 1 ? 'text-green-700 font-semibold' : 'text-orange-700'">
                  {{ formatPercent(row.enrollment.completed, row.enrollment.total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Exam Results Tab -->
      <Card v-if="activeTab === 'exams'">
        <template #title><h2 class="m-0 text-xl font-medium">Exam Results Summary</h2></template>
        <template #content>
          <DataTable :value="enrichedBatches" row-group-mode="subheader" group-rows-by="trade_name">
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
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-green-700 font-semibold">{{ er.passed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="failed" header="Failed" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-red-700">{{ er.failed }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="absent" header="Absent" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-orange-700">{{ er.absent }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column field="pending" header="Pending" style="width: 100px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block text-blue-700">{{ er.pending }}</span>
                </span>
                <span v-else>0</span>
              </template>
            </Column>
            <Column header="Pass Rate" style="width: 140px">
              <template #body="{ data: row }">
                <span v-if="row.exam_results?.length">
                  <span v-for="er in row.exam_results" :key="er.course_year" class="block">
                    <span :class="er.total_attempts > 0 && er.passed / er.total_attempts === 1 ? 'text-green-700 font-semibold' : 'text-orange-700'">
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
        <template #title><h2 class="m-0 text-xl font-medium">Certificate Eligibility &amp; Status</h2></template>
        <template #content>
          <DataTable :value="enrichedBatches">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="certificate.total_enrollments" header="Total Enrolled" :sortable="true" style="width: 130px">
              <template #body="{ data: row }">{{ row.certificate?.total_enrollments ?? 0 }}</template>
            </Column>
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
                <span :class="(row.certificate?.total_enrollments || 0) > 0 && (row.certificate?.certificates_issued || 0) / (row.certificate?.total_enrollments || 1) === 1 ? 'text-green-700 font-semibold' : 'text-orange-700'">
                  {{ formatPercent(row.certificate?.certificates_issued || 0, row.certificate?.total_enrollments || 0) }}%
                </span>
              </template>
            </Column>
            <Column v-if="enrichedBatches.some(issuable)" header="Actions">
              <template #body="{ data: row }">
                <Button v-if="issuable(row)" label="Issue Certificates" icon="pi pi-external-link" icon-pos="right" size="small" variant="outlined" title="Opens in a new tab" :aria-label="`Issue Certificates for ${row.batch_code} (opens in new tab)`" @click="go('/examinations', row.id, { tab: 'certificates' })" />
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- ITSU Utilization Tab -->
      <Card v-if="activeTab === 'itsu'">
        <template #title><h2 class="m-0 text-xl font-medium">ITSU Utilization &amp; Capacity</h2></template>
        <template #content>
          <DataTable :value="itsuUtilization" sort-field="utilizationPct" :sort-order="-1">
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="dgt_trade_code" header="DGT Code" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="is_dst_affiliated" header="Dual Mode" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.is_dst_affiliated ? 'Yes' : 'No'" :severity="row.is_dst_affiliated ? 'success' : 'secondary'" /></template>
            </Column>
            <Column field="status" header="ITSU Status" :sortable="true" style="width: 120px" />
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
                <ProgressBar :value="Number(row.utilizationPct)" :show-value="false" :aria-label="`${row.trade_name} utilization: ${row.utilizationPct}%`" :style="{ height: '0.5rem' }" />
                <span class="text-xs font-semibold">{{ row.utilizationPct }}%</span>
              </template>
            </Column>
            <Column field="affiliation_status" header="Affiliation" :sortable="true" style="width: 130px" />
            <Column field="affiliation_order_number" header="Order Number" :sortable="true" />
          </DataTable>
        </template>
      </Card>

      <!-- Portal Status Tab -->
      <Card v-if="activeTab === 'portal'">
        <template #title><h2 class="m-0 text-xl font-medium">SIDH Portal Status by Batch</h2></template>
        <template #content>
          <DataTable :value="data.portal_status || []">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 180px" />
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
