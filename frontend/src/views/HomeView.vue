<script setup>
import { onMounted, onUnmounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { can, session } from '../lib/session'
import { rupee, wholeRupees } from '../lib/datetime'
import SectionTabs from '../components/SectionTabs.vue'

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
const pendingColor = count => Number(count) > 0 ? 'warn' : 'secondary'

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

onMounted(() => {
  loadDashboard()
})

// Watch for institute changes
const unwatch = watch(() => session.activeInstitute?.id, () => {
  loadDashboard()
})

// Cleanup
onUnmounted(() => unwatch())

// Accessible 700/600-level badge backgrounds matching card semantic colors (white icons on color).
const BADGE_COLORS = {
  primary: 'var(--p-primary-color)',
  success: 'var(--p-green-700)',
  warn: 'var(--p-orange-700)',
  danger: 'var(--p-red-700)',
  info: 'var(--p-blue-700)',
  secondary: 'var(--p-surface-600)',
}
const badgeBackground = color => BADGE_COLORS[color] || BADGE_COLORS.primary

// Logical KPI groups so the dashboard scans cleanly instead of one flat grid.
const metricGroups = computed(() => {
  if (!data.value) return []
  const d = data.value
  const trainees = []
  if (d.students) {
    trainees.push({ label: 'Total Trainees', value: formatNumber(d.students.total_students), icon: 'pi pi-id-card', color: 'primary', link: '/admissions?tab=enrollment' })
  }
  if (d.enrollments) {
    trainees.push({ label: 'Provisional Admissions', value: formatNumber(d.enrollments.provisional_enrollments), icon: 'pi pi-hourglass', color: 'warn', link: '/admissions?tab=enrollment' })
    trainees.push({ label: 'Active Enrollments', value: formatNumber(d.enrollments.active_enrollments), icon: 'pi pi-users', color: 'primary', link: '/admissions?tab=enrollment' })
  }
  if (d.batches) {
    const capacity = Number(d.batches.total_capacity ?? 0)
    const seatsFree = Math.max(capacity - Number(d.batches.total_occupied_seats ?? 0), 0)
    trainees.push({ label: 'Available Seats', value: formatNumber(seatsFree) + ' / ' + formatNumber(capacity), icon: 'pi pi-th-large', color: 'info', link: '/batches?tab=batches' })
    trainees.push({ label: 'Active Batches', value: formatNumber(d.batches.active_batches), icon: 'pi pi-calendar', color: 'info', link: '/batches?tab=batches' })
  }

  const fees = []
  if (d.fees) {
    fees.push({ label: 'Open Fee Accounts', value: formatNumber(d.fees.open_accounts), icon: 'pi pi-wallet', color: 'success', link: '/fees?tab=accounts' })
    fees.push({ label: 'Collected (30d)', value: wholeRupees(d.fees.collected_amount), icon: 'pi pi-chart-line', color: 'success', link: '/fees?tab=accounts' })
    fees.push({ label: 'Fee Due Now', value: wholeRupees(Number(d.fees.total_outstanding || 0) - Number(d.fees.later_year_fee || 0)), icon: 'pi pi-money-bill', color: 'danger', link: '/fees?tab=accounts' })
  }
  if (d.cash_drawers) {
    fees.push({ label: 'Open Cash Drawers', value: formatNumber(d.cash_drawers.open_drawers), icon: 'pi pi-box', color: 'secondary', link: '/fees?tab=cash' })
  }

  const exams = []
  if (d.exams) {
    exams.push({ label: 'Exam Pass Rate', value: formatPercent(d.exams.passed_attempts, d.exams.total_attempts) + '%', icon: 'pi pi-percentage', color: 'info', link: '/examinations?tab=attempts' })
  }
  if (d.certificates) {
    exams.push({ label: 'Certificates Issued', value: formatNumber(d.certificates.issued_certificates), icon: 'pi pi-verified', color: 'success', link: '/examinations?tab=certificates' })
  }

  const pending = []
  if (d.admissions) {
    pending.push({ label: 'Pending Admissions', value: formatNumber(d.admissions.pending_admissions), icon: 'pi pi-user-plus', color: pendingColor(d.admissions.pending_admissions), link: '/admissions?tab=application' })
  }
  if (d.exams) {
    pending.push({ label: 'Pending Exam Results', value: formatNumber(d.exams.pending_attempts), icon: 'pi pi-graduation-cap', color: pendingColor(d.exams.pending_attempts), link: '/examinations?tab=attempts' })
  }
  if (d.pending_workflows) {
    pending.push({ label: 'Pending Waivers', value: formatNumber(d.pending_workflows.waivers), icon: 'pi pi-file-edit', color: pendingColor(d.pending_workflows.waivers), link: '/fees?tab=waivers' })
    pending.push({ label: 'Pending Refunds', value: formatNumber(d.pending_workflows.refunds), icon: 'pi pi-undo', color: pendingColor(d.pending_workflows.refunds), link: '/fees?tab=refunds' })
    pending.push({ label: 'Pending Reversals', value: formatNumber(d.pending_workflows.reversals), icon: 'pi pi-replay', color: pendingColor(d.pending_workflows.reversals), link: '/fees?tab=reversals' })
    pending.push({ label: 'Pending Adjustments', value: formatNumber(d.pending_workflows.adjustments), icon: 'pi pi-sliders-h', color: pendingColor(d.pending_workflows.adjustments), link: '/fees?tab=adjustments' })
    pending.push({ label: 'Pending Extra Charges', value: formatNumber(d.pending_workflows.extra_charges), icon: 'pi pi-plus-circle', color: pendingColor(d.pending_workflows.extra_charges), link: '/fees?tab=extraCharges' })
  }

  return [
    { id: 'trainees', title: 'Trainees & Capacity', cards: trainees },
    { id: 'fees', title: 'Fees & Cash', cards: fees },
    { id: 'exams', title: 'Exams & Certificates', cards: exams },
    { id: 'pending', title: 'Pending Actions', cards: pending },
  ].filter(group => group.cards.length)
})

const activityTabs = computed(() => {
  if (!data.value) return []
  return [
    data.value.admissions && { id: 'admissions', label: 'Recent Admissions' },
    data.value.fees && { id: 'payments', label: 'Recent Payments' },
    data.value.exams && { id: 'exam_results', label: 'Recent Exam Results' },
  ].filter(Boolean)
})

// Admission funnel
const admissionFunnel = computed(() => {
  if (!data.value?.admissions) return []
  const a = data.value.admissions
  const total = a.total_admissions || 1
  return [
    { label: 'Total Applications', value: a.total_admissions, pct: a.total_admissions ? 100 : '0.0' },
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
  const a = data.value.admissions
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
      <section v-for="group in metricGroups" :key="group.id" class="flex flex-column gap-2" :aria-labelledby="`home-group-${group.id}`">
        <h2 :id="`home-group-${group.id}`" class="m-0 text-sm font-semibold text-color-secondary uppercase">{{ group.title }}</h2>
        <div class="grid">
          <div v-for="card in group.cards" :key="card.label" class="col-12 sm:col-6 xl:col-3">
            <RouterLink :to="prefix + card.link" class="block no-underline h-full text-color" :aria-label="`${card.label}: ${card.value} — view details`">
              <Card class="h-full hover:surface-100">
                <template #content>
                  <div class="flex align-items-center gap-3">
                    <span class="flex align-items-center justify-content-center border-circle text-white flex-shrink-0" :style="{ width: '2.5rem', height: '2.5rem', background: badgeBackground(card.color) }">
                      <i :class="card.icon" class="text-lg" aria-hidden="true"></i>
                    </span>
                    <div class="flex flex-column min-w-0 flex-1">
                      <span class="text-xl font-bold line-height-2" style="overflow-wrap: anywhere;">{{ card.value }}</span>
                      <span class="text-color-secondary text-sm flex align-items-center justify-content-between gap-1">
                        <span>{{ card.label }}</span>
                        <i class="pi pi-arrow-right text-xs flex-shrink-0" aria-hidden="true"></i>
                      </span>
                    </div>
                  </div>
                </template>
              </Card>
            </RouterLink>
          </div>
        </div>
      </section>

      <Card v-if="data.admissions">
        <template #title><h2 class="m-0 text-xl font-medium">Admission Pipeline</h2></template>
        <template #content>
          <div class="flex flex-column gap-3">
            <div v-for="step in admissionFunnel" :key="step.label">
              <div class="flex justify-content-between text-sm mb-1">
                <span>{{ step.label }}</span>
                <span class="text-color-secondary">{{ step.value }} ({{ step.pct }}%)</span>
              </div>
              <ProgressBar :value="Number(step.pct)" :show-value="false" :aria-label="`${step.label}: ${step.value} applications (${step.pct}%)`" style="height: 0.5rem;" />
            </div>
            <Button label="View all admissions" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/admissions?tab=application')" />
          </div>
        </template>
      </Card>

      <div v-if="data.admissions || data.fees" class="grid">
        <div v-if="data.admissions" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">SIDH Portal Status</h2></template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div v-for="s in portalStatus" :key="s.label" class="flex align-items-center justify-content-between gap-2">
                  <Tag :value="s.label" :severity="s.color" />
                  <strong>{{ s.value }}</strong>
                </div>
                <Button :label="can('admission.portal') ? 'Manage portal status' : 'View portal status'" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/admissions?tab=portal')" />
              </div>
            </template>
          </Card>
        </div>

        <div v-if="data.fees" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Fee Collection (30 days)</h2></template>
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
              <Button label="View fee accounts" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/fees?tab=accounts')" />
            </template>
          </Card>
        </div>
      </div>

      <div v-if="data.exams || data.certificates" class="grid">
        <div v-if="data.exams" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Exam Results</h2></template>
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
                  <span>Pass Rate: {{ data.exams.total_attempts > 0 ? ((data.exams.passed_attempts / data.exams.total_attempts) * 100).toFixed(1) : 0 }}%</span>
                </div>
              </div>
              <Button label="View exam records" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/examinations?tab=attempts')" />
            </template>
          </Card>
        </div>

        <div v-if="data.certificates" class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Certificates</h2></template>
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
              <Button label="View certificates" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/examinations?tab=certificates')" />
            </template>
          </Card>
        </div>
      </div>

      <Card v-if="data.admissions || data.fees || data.exams">
        <template #title><h2 class="m-0 text-xl font-medium">Recent Activity</h2></template>
        <template #content>
          <SectionTabs v-model="activeTab" :tabs="activityTabs" label="Recent activity" />
          <div class="pt-3">
            <DataTable v-if="data.admissions && activeTab === 'admissions'" :value="data.recent_activity?.admissions || []">
              <Column header="Application">
                <template #body="{ data: row }">{{ row.application_number || '#' + row.id }}</template>
              </Column>
              <Column field="full_name" header="Trainee" />
              <Column field="batch_code" header="Batch" />
              <Column field="admission_status" header="Status" />
              <Column field="portal_status" header="Portal" />
              <Column field="created_at" header="Date" />
              <template #empty>No recent admissions</template>
            </DataTable>
            <DataTable v-if="data.fees && activeTab === 'payments'" :value="data.recent_activity?.payments || []">
              <Column field="payment_number" header="Payment Number" />
              <Column field="full_name" header="Trainee" />
              <Column header="Amount">
                <template #body="{ data: row }">{{ rupee(row.amount) }}</template>
              </Column>
              <Column field="payment_method" header="Method" />
              <Column field="payment_date" header="Date" />
              <template #empty>No recent payments</template>
            </DataTable>
            <DataTable v-if="data.exams && activeTab === 'exam_results'" :value="data.recent_activity?.exam_results || []">
              <Column field="full_name" header="Trainee" />
              <Column field="batch_code" header="Batch" />
              <Column header="Year">
                <template #body="{ data: row }">Year {{ row.course_year }}</template>
              </Column>
              <Column field="result_status" header="Result" />
              <Column field="result_declared_on" header="Declared" />
              <template #empty>No recent exam results</template>
            </DataTable>
          </div>
        </template>
      </Card>
    </div>

    <Message v-else-if="!previewMode" severity="info" :closable="false" class="mt-4">
      <span><i class="pi pi-info-circle mr-2" aria-hidden="true"></i>{{ session.institutes.length || session.firstSetupAvailable ? 'Select an institute to see its dashboard.' : 'Your login has no active access to an institute. Ask the Principal to give you access.' }}</span>
    </Message>

    <Message v-if="previewMode" severity="info" :closable="false" class="mt-4">
      <span><i class="pi pi-info-circle mr-2" aria-hidden="true"></i>Preview screens use local drafts only. Sign in to work with saved records.</span>
    </Message>
  </div>
</template>
