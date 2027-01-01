<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { can, session } from '../lib/session'
import { formatIst, rupee, wholeRupees } from '../lib/datetime'
import { sessionLabel } from '../lib/labels'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('admissions')

const formatNumber = (n) => n?.toLocaleString?.() ?? '0'
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'

// SQL gives null, not 0, for the counts of an empty register.
const counts = row => Object.fromEntries(Object.entries(row).map(([key, value]) => [key, Number(value ?? 0)]))
// Results still pending are neither passed nor failed yet.
const passRate = exams => { const e = counts(exams); return formatPercent(e.passed_attempts, e.total_attempts - e.pending_attempts) }

async function loadDashboard() {
  if (!session.activeInstitute?.id) {
    loading.value = false
    return
  }
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/dashboard`)
    data.value = res
    const availableTabs = [
      res.admissions ? 'admissions' : null,
      res.fees ? 'payments' : null,
      res.exams ? 'exam_results' : null,
    ].filter(Boolean)
    if (!availableTabs.includes(activeTab.value)) activeTab.value = availableTabs[0] || 'admissions'
  } catch (e) {
    error.value = e.message || 'Failed to load dashboard'
  } finally {
    loading.value = false
  }
}

// The page is drawn anew for each institute (AppShell).
onMounted(loadDashboard)

// Metric cards configuration
const metricCards = computed(() => {
  if (!data.value) return []
  const d = data.value
  const cards = []
  if (d.students) {
    cards.push({ label: 'Total Trainees', value: formatNumber(d.students.total_students), icon: 'pi pi-id-card', color: 'primary', link: '/admissions?tab=enrollment' })
  }
  if (d.enrollments) {
    cards.push({ label: 'Provisional Admissions', value: formatNumber(d.enrollments.provisional_enrollments), icon: 'pi pi-hourglass', color: 'warn', link: '/admissions?tab=enrollment' })
    cards.push({ label: 'Active Enrollments', value: formatNumber(d.enrollments.active_enrollments), icon: 'pi pi-users', color: 'primary', link: '/admissions?tab=enrollment' })
  }
  if (d.batches) {
    const capacity = Number(d.batches.total_capacity ?? 0)
    const seatsFree = Math.max(capacity - Number(d.batches.total_occupied_seats ?? 0), 0)
    cards.push({ label: 'Available Seats', value: formatNumber(seatsFree) + ' / ' + formatNumber(capacity), icon: 'pi pi-th-large', color: 'info', link: '/batches?tab=batches' })
    cards.push({ label: 'Active Batches', value: formatNumber(d.batches.active_batches), icon: 'pi pi-calendar', color: 'info', link: '/batches?tab=batches' })
  }
  if (d.admissions) {
    cards.push({ label: 'Pending Admissions', value: formatNumber(d.admissions.pending_admissions), icon: 'pi pi-user-plus', color: 'warn', link: '/admissions?tab=application' })
  }
  if (d.exams) {
    cards.push({ label: 'Pending Exam Results', value: formatNumber(d.exams.pending_attempts), icon: 'pi pi-graduation-cap', color: 'warn', link: '/examinations?tab=attempts' })
  }
  if (d.fees) {
    cards.push({ label: 'Open Fee Accounts', value: formatNumber(d.fees.open_accounts), icon: 'pi pi-wallet', color: 'success', link: '/fees?tab=accounts' })
    cards.push({ label: 'Collected (30d)', value: wholeRupees(d.fees.collected_amount), icon: 'pi pi-chart-line', color: 'success', link: '/fees?tab=accounts' })
    cards.push({ label: 'Fee Outstanding', value: wholeRupees(d.fees.total_outstanding), icon: 'pi pi-money-bill', color: 'danger', link: '/fees?tab=accounts' })
  }
  if (d.exams) {
    cards.push({ label: 'Exam Pass Rate', value: passRate(d.exams) + '%', icon: 'pi pi-percentage', color: 'info', link: '/examinations?tab=attempts' })
  }
  if (d.certificates) {
    cards.push({ label: 'Certificates Issued', value: formatNumber(d.certificates.issued_certificates), icon: 'pi pi-verified', color: 'success', link: '/examinations?tab=certificates' })
  }
  if (d.pending_workflows) {
    cards.push({ label: 'Pending Waivers', value: formatNumber(d.pending_workflows.waivers), icon: 'pi pi-file-edit', color: 'warn', link: '/fees?tab=waivers' })
    cards.push({ label: 'Pending Refunds', value: formatNumber(d.pending_workflows.refunds), icon: 'pi pi-undo', color: 'warn', link: '/fees?tab=refunds' })
    cards.push({ label: 'Pending Reversals', value: formatNumber(d.pending_workflows.reversals), icon: 'pi pi-replay', color: 'warn', link: '/fees?tab=reversals' })
    cards.push({ label: 'Pending Adjustments', value: formatNumber(d.pending_workflows.adjustments), icon: 'pi pi-sliders-h', color: 'warn', link: '/fees?tab=adjustments' })
  }
  if (d.cash_drawers) {
    cards.push({ label: 'Open Cash Drawers', value: formatNumber(d.cash_drawers.open_drawers), icon: 'pi pi-box', color: 'secondary', link: '/fees?tab=cash' })
  }
  return cards
})

// Admission funnel
const admissionFunnel = computed(() => {
  if (!data.value?.admissions) return []
  const a = counts(data.value.admissions)
  const total = a.total_admissions || 1
  return [
    { label: 'Total Applications', value: a.total_admissions, pct: a.total_admissions ? '100.0' : '0.0' },
    { label: 'Pending Review', value: a.pending_admissions, pct: (a.pending_admissions / total * 100).toFixed(1) },
    { label: 'Correction Required', value: a.correction_admissions, pct: (a.correction_admissions / total * 100).toFixed(1) },
    { label: 'Institute Approved', value: a.approved_admissions, pct: (a.approved_admissions / total * 100).toFixed(1) },
    { label: 'Rejected', value: a.rejected_admissions, pct: (a.rejected_admissions / total * 100).toFixed(1) },
    { label: 'With PRN', value: a.with_prn, pct: (a.with_prn / total * 100).toFixed(1) },
  ]
})

// Portal status breakdown
const portalStatus = computed(() => {
  if (!data.value?.admissions) return []
  const a = counts(data.value.admissions)
  return [
    { label: 'Not Tracked', value: a.portal_not_tracked, color: 'secondary' },
    { label: 'Sent Back', value: a.portal_sent_back, color: 'warn' },
    { label: 'DET Uploaded', value: a.portal_det_uploaded, color: 'info' },
    { label: 'SIDH Verified', value: a.portal_verified, color: 'success' },
  ]
})

function go(path) {
  router.push(prefix.value + path)
}
</script>

<template>
  <div>
    <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2 mb-4">
      <div>
        <h1 class="m-0 text-3xl font-bold">Overview</h1>
        <p class="mt-1 mb-0 text-color-secondary">Institute overview — key metrics at a glance</p>
      </div>
      <Tag v-if="previewMode" value="Blueprint preview" severity="warn" />
    </div>

    <Message v-if="!previewMode && session.firstSetupAvailable && !session.institutes.length" severity="success" :closable="false" class="mb-4">
      <span class="flex flex-column md:flex-row md:align-items-center gap-2">
        <span><strong>Set up your institute.</strong> Your account is authorised to create its first institute; enter its official details to start.</span>
        <Button label="Start institute setup" size="small" class="flex-shrink-0" @click="go('/institute')" />
      </span>
    </Message>

    <Message v-if="route.query.denied" class="mb-4" severity="warn" :closable="false" role="status">You do not have permission for that page. Ask the Principal if you need it.</Message>

    <LoadingState v-if="loading" />
    <LoadError v-else-if="error" :message="error" @retry="loadDashboard" />

    <div v-else-if="data" class="flex flex-column gap-4">
      <Message
        v-for="warning in data.sidh_verification_warnings || []"
        :key="warning.academic_session_id"
        :severity="warning.overdue ? 'error' : 'warn'"
        :closable="false"
        role="alert"
        class="mb-0"
      >
        <span>
          <strong>{{ warning.overdue ? 'SIDH verification deadline passed' : 'SIDH verification due' }} (Academic session {{ sessionLabel(warning.session_year) }}):</strong>
          {{ warning.pending_trainees }} approved trainee(s) are not SIDH verified. Deadline:
          {{ formatIst(warning.verification_end_date) }}<template v-if="!warning.overdue"> ({{ warning.days_remaining }} day(s) left)</template>.
          DGT order dated 16.12.2026 says a trainee not verified by the deadline is deactivated from SIDH; check the portal and record only the actual PRN.
        </span>
      </Message>
      <div class="grid">
        <div v-for="card in metricCards" :key="card.label" class="col-12 md:col-6 xl:col-3">
          <Card class="h-full">
            <template #content>
              <div class="flex align-items-start gap-2">
                <span class="flex align-items-center justify-content-center border-circle bg-primary text-primary-contrast flex-shrink-0" style="width: 2.5rem; height: 2.5rem;">
                  <i :class="card.icon" class="text-lg" aria-hidden="true"></i>
                </span>
                <div class="flex flex-column min-w-0 flex-1">
                  <span class="text-xl font-bold white-space-nowrap">{{ card.value }}</span>
                  <span class="text-color-secondary text-sm">{{ card.label }}</span>
                </div>
                <Button class="ml-auto" icon="pi pi-arrow-right" text rounded :aria-label="`${card.label}: view details`" @click="go(card.link)" />
              </div>
            </template>
          </Card>
        </div>
      </div>

      <Card v-if="data.admissions">
        <template #title>Admission Pipeline</template>
        <template #content>
          <div class="flex flex-column gap-3">
            <div v-for="step in admissionFunnel" :key="step.label">
              <div class="flex justify-content-between text-sm mb-1">
                <span>{{ step.label }}</span>
                <span class="text-color-secondary">{{ step.value }} ({{ step.pct }}%)</span>
              </div>
              <ProgressBar :value="Number(step.pct)" :show-value="false" style="height: 0.5rem;" />
            </div>
            <Button label="View all admissions" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start px-0 py-1" @click="go('/admissions?tab=application')" />
          </div>
        </template>
      </Card>

      <div v-if="data.admissions || data.fees" class="grid">
        <div v-if="data.admissions" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>SIDH Portal Status</template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div v-for="s in portalStatus" :key="s.label" class="flex align-items-center justify-content-between gap-2">
                  <Tag :value="s.label" :severity="s.color" />
                  <strong>{{ s.value }}</strong>
                </div>
                <Button :label="can('admission.portal') ? 'Manage portal status' : 'View portal status'" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start px-0 py-1" @click="go('/admissions?tab=portal')" />
              </div>
            </template>
          </Card>
        </div>

        <div v-if="data.fees" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Fee Collection (30 days)</template>
            <template #content>
              <div class="grid">
                <div class="col-6 flex flex-column">
                  <span class="text-color-secondary text-sm">Payments</span>
                  <span class="text-xl font-bold">{{ data.fees?.payment_count ?? 0 }}</span>
                </div>
                <div class="col-6 flex flex-column">
                  <span class="text-color-secondary text-sm">Collected</span>
                  <span class="text-xl font-bold">{{ rupee(data.fees?.collected_amount ?? 0) }}</span>
                </div>
                <div class="col-6 flex flex-column">
                  <span class="text-color-secondary text-sm">Outstanding, all course years</span>
                  <span class="text-xl font-bold">{{ rupee(data.fees?.total_outstanding ?? 0) }}</span>
                </div>
                <div class="col-6 flex flex-column">
                  <span class="text-color-secondary text-sm">Credit Balance</span>
                  <span class="text-xl font-bold">{{ rupee(data.fees?.total_credit_balance ?? 0) }}</span>
                </div>
              </div>
              <Button label="View fee accounts" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start px-0 py-1" @click="go('/fees?tab=accounts')" />
            </template>
          </Card>
        </div>
      </div>

      <div v-if="data.exams || data.certificates" class="grid">
        <div v-if="data.exams" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Exam Results</template>
            <template #content>
              <div v-if="data.exams" class="flex flex-column gap-3">
                <div class="flex flex-wrap gap-2">
                  <Tag :value="`Passed ${data.exams.passed_attempts ?? 0}`" severity="success" />
                  <Tag :value="`Failed ${data.exams.failed_attempts ?? 0}`" severity="danger" />
                  <Tag :value="`Absent ${data.exams.absent_attempts ?? 0}`" severity="warn" />
                  <Tag :value="`Pending ${data.exams.pending_attempts ?? 0}`" severity="info" />
                </div>
                <div class="flex flex-wrap justify-content-between gap-2 text-sm text-color-secondary">
                  <span>Total Attempts: {{ data.exams.total_attempts ?? 0 }}</span>
                  <span>Pass Rate: {{ passRate(data.exams) }}% of declared results</span>
                </div>
              </div>
              <Button label="View exam records" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start px-0 py-1" @click="go('/examinations?tab=attempts')" />
            </template>
          </Card>
        </div>

        <div v-if="data.certificates" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Certificates</template>
            <template #content>
              <div v-if="data.certificates" class="grid">
                <div class="col-4 flex flex-column">
                  <span class="text-color-secondary text-sm">Issued</span>
                  <span class="text-xl font-bold">{{ data.certificates.issued_certificates ?? 0 }}</span>
                </div>
                <div class="col-4 flex flex-column">
                  <span class="text-color-secondary text-sm">Pending Issue</span>
                  <span class="text-xl font-bold">{{ data.certificates.pending_certificates ?? 0 }}</span>
                </div>
                <div class="col-4 flex flex-column">
                  <span class="text-color-secondary text-sm">Total</span>
                  <span class="text-xl font-bold">{{ data.certificates.total_certificates ?? 0 }}</span>
                </div>
              </div>
              <Button label="View certificates" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start px-0 py-1" @click="go('/examinations?tab=certificates')" />
            </template>
          </Card>
        </div>
      </div>

      <Card v-if="data.admissions || data.fees || data.exams">
        <template #title>Recent Activity</template>
        <template #content>
          <Tabs v-model:value="activeTab">
            <TabList>
              <Tab v-if="data.admissions" value="admissions">Recent Admissions</Tab>
              <Tab v-if="data.fees" value="payments">Recent Payments</Tab>
              <Tab v-if="data.exams" value="exam_results">Recent Exam Results</Tab>
            </TabList>
            <TabPanels>
              <TabPanel v-if="data.admissions" value="admissions">
                <DataTable :value="data.recent_activity?.admissions || []">
                  <Column header="Application">
                    <template #body="{ data: row }">{{ row.application_number || '—' }}</template>
                  </Column>
                  <Column field="full_name" header="Trainee" />
                  <Column field="batch_code" header="Batch" />
                  <Column field="admission_status" header="Status" />
                  <Column field="portal_status" header="Portal" />
                  <Column field="created_at" header="Date" />
                  <template #empty>No recent admissions</template>
                </DataTable>
              </TabPanel>
              <TabPanel v-if="data.fees" value="payments">
                <DataTable :value="data.recent_activity?.payments || []">
                  <Column field="payment_number" header="Payment Number" />
                  <Column field="full_name" header="Trainee" />
                  <Column header="Amount">
                    <template #body="{ data: row }">{{ rupee(row.amount) }}</template>
                  </Column>
                  <Column field="payment_method" header="Method" />
                  <Column field="payment_date" header="Date" />
                  <template #empty>No recent payments</template>
                </DataTable>
              </TabPanel>
              <TabPanel v-if="data.exams" value="exam_results">
                <DataTable :value="data.recent_activity?.exam_results || []">
                  <Column field="full_name" header="Trainee" />
                  <Column field="batch_code" header="Batch" />
                  <Column header="Year">
                    <template #body="{ data: row }">Year {{ row.course_year }}</template>
                  </Column>
                  <Column field="result_status" header="Result" />
                  <Column field="result_declared_on" header="Declared" />
                  <template #empty>No recent exam results</template>
                </DataTable>
              </TabPanel>
            </TabPanels>
          </Tabs>
        </template>
      </Card>
    </div>

    <Message v-else-if="!previewMode && !session.firstSetupAvailable" severity="info" :closable="false" class="mt-4">
      <span><i class="pi pi-info-circle mr-2" aria-hidden="true"></i>{{ session.institutes.length ? 'Select an institute to see its dashboard.' : 'Your login has no active access to an institute. Ask the Principal to give you access.' }}</span>
    </Message>

    <Message v-if="previewMode" severity="info" :closable="false" class="mt-4">
      <span><i class="pi pi-info-circle mr-2" aria-hidden="true"></i>Preview screens use local drafts only. Sign in to work with saved records.</span>
    </Message>
  </div>
</template>
