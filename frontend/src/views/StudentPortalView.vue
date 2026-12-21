<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { formatIst, rupee } from '../lib/datetime'
import { codeLabel, sessionLabel } from '../lib/labels'
import { session } from '../lib/session'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')

const loading = ref(true)
const error = ref('')
const profile = ref(null)
const tabErrors = ref({})
const admission = ref(null)
const feeAccounts = ref([])
const examResults = ref([])
const certificates = ref([])
const paymentHistory = ref([])
const tabIds = ['dashboard', 'admission', 'fees', 'exams', 'certificates', 'payments']
// Each tab needs its own student permission; a missing grant is hidden rather than requested and refused.
const readerPermissions = {
  admission: 'student.admission.view',
  fees: 'student.fee_account.view',
  exams: 'student.exam_results.view',
  certificates: 'student.certificate.view',
  payments: 'student.payment_history.view',
}
const canRead = name => Boolean(readerPermissions[name]) && session.permissions.includes(readerPermissions[name])
const allowedTabIds = computed(() => tabIds.filter(id => id === 'dashboard' ? session.permissions.includes('student.profile.view') : canRead(id)))
const tabFromRoute = () => {
  const requested = String(route.query.tab)
  if (allowedTabIds.value.includes(requested)) return requested
  return allowedTabIds.value[0] || 'dashboard'
}
const activeTab = ref(tabFromRoute())

// Each portal tab reads one of the trainee's own records; the server resolves the trainee from the session.
const readers = {
  admission: async () => (await apiGet('/api/student/admission')).data,
  fees: async () => (await apiGet('/api/student/fee-account')).data || [],
  exams: async () => (await apiGet('/api/student/exam-results')).data || [],
  certificates: async () => (await apiGet('/api/student/certificates')).data || [],
  payments: async () => (await apiGet('/api/student/payment-history')).data || [],
}
const setters = {
  admission: value => { admission.value = value },
  fees: value => { feeAccounts.value = value },
  exams: value => { examResults.value = value },
  certificates: value => { certificates.value = value },
  payments: value => { paymentHistory.value = value },
}
let profileVersion = 0
let tabRequestVersion = 0
// The backend returns one row per enrollment, including enrollments that have no fee account yet.
const feeAccountRows = computed(() => feeAccounts.value.filter(account => account.fee_account_id !== null && account.fee_account_id !== undefined))
const feeAccountsWithoutRecords = computed(() => feeAccounts.value.filter(account => account.fee_account_id === null || account.fee_account_id === undefined))
const feeTotal = computed(() => {
  if (!feeAccountRows.value.length) return null
  return feeAccountRows.value.reduce((sum, account) => sum + Number(account.balance || 0), 0)
})
const dashboardErrors = computed(() => Object.entries(tabErrors.value)
  .filter(([name]) => readers[name] && canRead(name))
  .map(([tab, message]) => ({ tab, message })))

async function loadProfile() {
  const version = ++profileVersion
  error.value = ''
  try {
    const res = await apiGet('/api/student/profile')
    if (version !== profileVersion) return false
    profile.value = res.data
    return true
  } catch (e) {
    if (version !== profileVersion) return false
    profile.value = null
    error.value = e.message || 'Failed to load profile'
    return false
  }
}

async function loadTabData(tab) {
  if (!profile.value?.id) {
    loading.value = false
    return
  }
  // The dashboard summarises the permitted tabs only. Load each section separately so one refusal or
  // server error leaves the others usable. A response from a previous tab switch is ignored.
  const version = ++tabRequestVersion
  const wanted = tab === 'dashboard'
    ? Object.keys(readers).filter(canRead)
    : [tab].filter(name => readers[name] && canRead(name))
  loading.value = true
  try {
    await Promise.all(wanted.map(async name => {
      try {
        const data = await readers[name]()
        if (version !== tabRequestVersion) return
        setters[name](data)
        delete tabErrors.value[name]
      } catch (e) {
        if (version !== tabRequestVersion) return
        tabErrors.value[name] = e.message || 'Failed to load this section.'
      }
    }))
  } finally {
    if (version === tabRequestVersion) loading.value = false
  }
}

async function loadDashboard() {
  loading.value = true
  error.value = ''
  const profileLoaded = await loadProfile()
  if (!profileLoaded) {
    loading.value = false
    return
  }
  tabErrors.value = {}
  await loadTabData(activeTab.value)
}

function retryCurrent() {
  if (!profile.value) return loadDashboard()
  return loadTabData(activeTab.value)
}

onMounted(() => loadDashboard())

const allTabs = [
  { id: 'dashboard', label: 'Dashboard', icon: 'pi pi-home' },
  { id: 'admission', label: 'Admission', icon: 'pi pi-id-card' },
  { id: 'fees', label: 'Fee Account', icon: 'pi pi-wallet' },
  { id: 'exams', label: 'Exam Results', icon: 'pi pi-graduation-cap' },
  { id: 'certificates', label: 'Certificates', icon: 'pi pi-verified' },
  { id: 'payments', label: 'Payment History', icon: 'pi pi-history' },
]
const tabs = computed(() => allTabs.filter(tab => allowedTabIds.value.includes(tab.id)))

function pickTab(tab) {
  if (tab !== activeTab.value) router.replace({ query: { ...route.query, tab: tab === 'dashboard' ? undefined : tab } })
}
// The side menu and the in-page tabs both change the URL; the page follows it.
watch(() => route.query.tab, () => {
  const tab = tabFromRoute()
  if (tab === activeTab.value) return
  activeTab.value = tab
  loadTabData(tab)
})

const formatDate = (date) => date ? formatIst(date).split(' ')[0] : '—'

// A refunded allocation makes that part of the charge payable again; the backend exposes refunded_amount per charge.
const chargeRemaining = row => Number(row.amount) - Number(row.paid) - Number(row.waived) + Number(row.adjusted) + Number(row.refunded_amount || 0)

const getStatusColor = (status) => {
  const colors = {
    APPROVED: 'success', PROVISIONAL: 'warn', PENDING: 'info', CORRECTION_REQUIRED: 'warn',
    REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary',
    ACTIVE: 'success', COMPLETED: 'success', WITHDRAWN: 'warn', CANCELLED: 'danger',
    OPEN: 'success', CLOSED: 'secondary', PENDING_STRUCTURE: 'warn',
    PASS: 'success', FAIL: 'danger', ABSENT: 'warn', ISSUED: 'success', NOT_ISSUED: 'warn',
    DET_UPLOADED: 'info', SIDH_VERIFIED: 'success', SENT_BACK: 'warn', NOT_TRACKED: 'secondary',
  }
  return colors[status] || 'secondary'
}
</script>

<template>
  <div class="flex flex-column gap-4">
    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height: 300px;">
      <i class="pi pi-spin pi-spinner" style="font-size: 2rem;" aria-label="Loading"></i>
    </div>

    <Message v-else-if="error" severity="error" class="error-notice" :closable="false" role="alert">
      <span class="flex align-items-center gap-2">
        <i class="pi pi-exclamation-triangle" aria-hidden="true"></i>
        <span class="flex-1">{{ error }}</span>
        <Button label="Retry" size="small" variant="outlined" @click="retryCurrent" />
      </span>
    </Message>

    <template v-else-if="profile">
      <Card>
        <template #content>
          <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-3">
            <div class="flex align-items-center gap-3">
              <Avatar :label="(profile.full_name || 'S').charAt(0).toUpperCase()" shape="circle" size="xlarge" />
              <div>
                <h2 class="m-0 text-xl font-bold">{{ profile.full_name }}</h2>
                <p class="mt-1 mb-0 text-color-secondary text-sm">{{ profile.institute_name }} ({{ profile.mis_code }})</p>
              </div>
            </div>
            <div class="flex align-items-center flex-wrap gap-2">
              <Tag :value="codeLabel(profile.enrollment_status || 'No active enrollment')" :severity="getStatusColor(profile.enrollment_status)" />
              <span v-if="profile.batch_code" class="text-color-secondary text-sm">Batch: {{ profile.batch_code }}</span>
              <span v-if="profile.trade_name" class="text-color-secondary text-sm">{{ profile.trade_name }}</span>
            </div>
          </div>
        </template>
      </Card>

      <Tabs :value="activeTab" scrollable>
        <TabList>
          <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id" @click="pickTab(tab.id)">
            <i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}
          </Tab>
        </TabList>
      </Tabs>

      <Message v-if="activeTab !== 'dashboard' && tabErrors[activeTab]" severity="error" class="error-notice" :closable="false" role="alert">
        <span class="flex align-items-center gap-2">
          <i class="pi pi-exclamation-triangle" aria-hidden="true"></i>
          <span class="flex-1">{{ tabErrors[activeTab] }}</span>
          <Button label="Retry" size="small" variant="outlined" @click="retryCurrent" />
        </span>
      </Message>

      <!-- Dashboard Tab -->
      <div v-if="activeTab === 'dashboard'" class="flex flex-column gap-4">
        <Message v-if="dashboardErrors.length" severity="warn" class="error-notice" :closable="false" role="alert">
          <div class="flex flex-column gap-2">
            <span v-for="item in dashboardErrors" :key="item.tab">{{ item.message }}</span>
            <Button label="Retry" size="small" variant="outlined" class="align-self-start" @click="loadTabData('dashboard')" />
          </div>
        </Message>
        <div class="grid">
          <div v-if="canRead('admission')" class="col-12 lg:col-6 xl:col-3">
            <Card class="h-full">
              <template #content>
                <div class="flex align-items-center gap-3">
                  <i class="pi pi-id-card text-3xl text-primary" aria-hidden="true"></i>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-color-secondary text-sm">Admission Status</span>
                    <Tag :value="codeLabel(admission?.admission_status || 'Not found')" :severity="getStatusColor(admission?.admission_status)" />
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div v-if="canRead('fees')" class="col-12 lg:col-6 xl:col-3">
            <Card class="h-full">
              <template #content>
                <div class="flex align-items-center gap-3">
                  <i class="pi pi-wallet text-3xl text-primary" aria-hidden="true"></i>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-color-secondary text-sm">Fee Balance</span>
                      <span v-if="feeTotal !== null" class="text-xl font-bold" :class="feeTotal > 0 ? 'text-red-500' : feeTotal < 0 ? 'text-green-500' : ''">
                        {{ feeTotal < 0 ? `Credit ${rupee(Math.abs(feeTotal))}` : rupee(feeTotal) }}
                      </span>
                      <span v-else class="text-sm text-color-secondary">No fee account created yet</span>
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div v-if="canRead('exams')" class="col-12 lg:col-6 xl:col-3">
            <Card class="h-full">
              <template #content>
                <div class="flex align-items-center gap-3">
                  <i class="pi pi-graduation-cap text-3xl text-primary" aria-hidden="true"></i>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-color-secondary text-sm">Exam Results</span>
                    <span class="text-xl font-bold">{{ examResults.length }}</span>
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div v-if="canRead('certificates')" class="col-12 lg:col-6 xl:col-3">
            <Card class="h-full">
              <template #content>
                <div class="flex align-items-center gap-3">
                  <i class="pi pi-verified text-3xl text-primary" aria-hidden="true"></i>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-color-secondary text-sm">Certificates</span>
                    <span class="text-xl font-bold">{{ certificates.length }}</span>
                  </div>
                </div>
              </template>
            </Card>
          </div>
        </div>

        <Card v-if="canRead('payments')">
          <template #title>Recent Activity</template>
          <template #content>
            <div v-if="paymentHistory.length" class="flex flex-column gap-2">
              <div v-for="p in paymentHistory.slice(0, 5)" :key="p.id" class="flex align-items-center gap-3 p-3 surface-50 border-round">
                <span class="flex align-items-center justify-content-center border-circle bg-primary text-primary-contrast" style="width: 2.5rem; height: 2.5rem;">
                  <i class="pi pi-money-bill" aria-hidden="true"></i>
                </span>
                <div class="flex flex-column">
                  <span class="font-medium">Payment {{ p.payment_number }} <Tag v-if="p.status !== 'POSTED'" :value="codeLabel(p.status)" :severity="getStatusColor(p.status)" /></span>
                  <span class="text-color-secondary text-sm">{{ rupee(p.amount) }} · {{ codeLabel(p.payment_method) }} · {{ formatDate(p.payment_date) }}</span>
                </div>
              </div>
            </div>
            <div v-else class="text-center text-color-secondary py-3">No recent payments</div>
          </template>
        </Card>
      </div>

      <!-- Admission Tab -->
      <Card v-if="activeTab === 'admission' && !tabErrors.admission">
        <template #title>Admission</template>
        <template #content>
          <div v-if="admission" class="grid">
            <div v-for="item in [
              ['Application Number', admission.application_number || '—'],
              ['Security Registration Number', admission.state_registration_number || 'Not issued'],
              ['PRN', admission.prn || 'Not issued'],
              ['Admission Date', formatDate(admission.admitted_on)],
              ['Batch', admission.batch_code],
              ['Trade', admission.trade_name],
              ['Course Duration', `${admission.duration_months} months`],
              ['Session', `${sessionLabel(admission.session_year)} (${admission.session_code})`],
              ['Aadhaar', admission.uid_masked],
            ]" :key="item[0]" class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
              <span class="text-color-secondary text-xs font-semibold uppercase">{{ item[0] }}</span>
              <span class="font-medium">{{ item[1] }}</span>
            </div>
            <div class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
              <span class="text-color-secondary text-xs font-semibold uppercase">Admission Status</span>
              <Tag class="align-self-start mt-1" :value="admission.admission_status" :severity="getStatusColor(admission.admission_status)" />
            </div>
            <div class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
              <span class="text-color-secondary text-xs font-semibold uppercase">Portal Status</span>
              <Tag class="align-self-start mt-1" :value="admission.portal_status" :severity="getStatusColor(admission.portal_status)" />
            </div>
          </div>
          <div v-else class="text-center text-color-secondary py-4">No admission data found</div>
        </template>
      </Card>

      <!-- Fees Tab -->
      <div v-if="activeTab === 'fees' && !tabErrors.fees" class="flex flex-column gap-3">
        <template v-if="feeAccountRows.length">
          <Card v-for="account in feeAccountRows" :key="account.fee_account_id">
            <template #title>
              <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
                <div class="flex align-items-center gap-2">
                  <span>Fee Account #{{ account.fee_account_id }}</span>
                  <Tag :value="codeLabel(account.account_status)" :severity="getStatusColor(account.account_status)" />
                </div>
                <span :class="Number(account.balance) > 0 ? 'text-red-500' : 'text-green-500'">
                  {{ Number(account.balance) === 0 ? 'Settled' : `${Number(account.balance) > 0 ? 'Outstanding' : 'Credit'}: ${rupee(Math.abs(Number(account.balance)))}` }}
                </span>
              </div>
            </template>
            <template #content>
              <DataTable v-if="account.charges?.length" :value="account.charges" responsive-layout="scroll" size="small">
                <Column field="head_name" header="Fee Head" />
                <Column header="Charged"><template #body="{ data }">{{ rupee(data.amount) }}</template></Column>
                <Column header="Paid"><template #body="{ data }">{{ rupee(data.paid) }}</template></Column>
                <Column header="Waived"><template #body="{ data }">{{ rupee(data.waived) }}</template></Column>
                <Column header="Adjusted"><template #body="{ data }">{{ rupee(data.adjusted) }}</template></Column>
                <Column header="Outstanding">
                  <template #body="{ data }">
                    <span :class="chargeRemaining(data) > 0 ? 'text-red-500 font-semibold' : ''">
                      {{ rupee(chargeRemaining(data)) }}
                    </span>
                  </template>
                </Column>
              </DataTable>
              <div v-if="account.next_due_date" class="mt-3 pt-3 border-top-1 surface-border text-color-secondary flex align-items-center gap-2">
                <i class="pi pi-calendar" aria-hidden="true"></i> Next Due: {{ formatDate(account.next_due_date) }}
              </div>
            </template>
          </Card>
        </template>
        <Card v-if="feeAccountsWithoutRecords.length">
          <template #content>
            <div class="text-center text-color-secondary py-4">
              No fee account created yet for {{ feeAccountsWithoutRecords.length }} enrollment{{ feeAccountsWithoutRecords.length === 1 ? '' : 's' }}.
            </div>
          </template>
        </Card>
        <Card v-if="!feeAccounts.length"><template #content><div class="text-center text-color-secondary py-4">No fee accounts found</div></template></Card>
      </div>

      <!-- Exams Tab -->
      <div v-if="activeTab === 'exams' && !tabErrors.exams" class="flex flex-column gap-3">
        <template v-if="examResults.length">
          <Card v-for="attempt in examResults" :key="attempt.id">
            <template #title>
              <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
                <div>
                  <div>{{ attempt.batch_code }} - {{ attempt.trade_name }}</div>
                  <div class="text-color-secondary text-sm font-normal">Year {{ attempt.course_year }} · Attempt {{ attempt.attempt_number }} ({{ attempt.attempt_type }})</div>
                </div>
                <Tag :value="codeLabel(attempt.result_status)" :severity="getStatusColor(attempt.result_status)" />
              </div>
            </template>
            <template #content>
              <div class="grid mb-3">
                <div class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Exam Date</span><span>{{ formatDate(attempt.exam_date) }}</span>
                </div>
                <div class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Result Declared</span><span>{{ formatDate(attempt.result_declared_on) }}</span>
                </div>
                <div v-if="attempt.attendance_percentage" class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Attendance</span><span>{{ attempt.attendance_percentage }}%</span>
                </div>
                <div v-if="attempt.attendance_relaxation_reason" class="col-12 md:col-6 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Relaxation Reason</span><span>{{ attempt.attendance_relaxation_reason }}</span>
                </div>
              </div>
              <div v-if="attempt.subjects?.length">
                <h5 class="mt-0 mb-2 text-sm font-semibold">Subject Results</h5>
                <DataTable :value="attempt.subjects" responsive-layout="scroll" size="small">
                  <Column field="subject_name" header="Subject" />
                  <Column field="maximum_marks" header="Max Marks" />
                  <Column field="marks_obtained" header="Obtained" />
                  <Column header="Status"><template #body="{ data }"><Tag :value="codeLabel(data.result_status)" :severity="getStatusColor(data.result_status)" /></template></Column>
                </DataTable>
              </div>
            </template>
          </Card>
        </template>
        <Card v-else><template #content><div class="text-center text-color-secondary py-4">No exam results found</div></template></Card>
      </div>

      <!-- Certificates Tab -->
      <div v-if="activeTab === 'certificates' && !tabErrors.certificates" class="flex flex-column gap-3">
        <template v-if="certificates.length">
          <Card v-for="cert in certificates" :key="cert.id">
            <template #title>
              <div class="flex align-items-center justify-content-between gap-2">
                <span>{{ cert.trade_name }} - {{ cert.batch_code }}</span>
                <Tag :value="codeLabel(cert.issue_status)" :severity="getStatusColor(cert.issue_status)" />
              </div>
            </template>
            <template #content>
              <div class="grid">
                <div class="col-12 md:col-4 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Certificate Number</span><strong>{{ cert.certificate_number || 'Not issued' }}</strong>
                </div>
                <div class="col-12 md:col-4 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Issue Date</span><span>{{ formatDate(cert.issued_on) }}</span>
                </div>
                <div class="col-12 md:col-4 flex flex-column p-3 surface-50 border-round">
                  <span class="text-color-secondary text-xs font-semibold">Draft Number</span><span>{{ cert.draft_certificate_number || '—' }}</span>
                </div>
              </div>
            </template>
          </Card>
        </template>
        <Card v-else><template #content><div class="text-center text-color-secondary py-4">No certificates found</div></template></Card>
      </div>

      <!-- Payments Tab -->
      <Card v-if="activeTab === 'payments' && !tabErrors.payments">
        <template #title>Payment History</template>
        <template #content>
          <DataTable v-if="paymentHistory.length" :value="paymentHistory" responsive-layout="scroll">
            <Column field="receipt_number" header="Receipt" />
            <Column field="receipt_book_number" header="Receipt book no." />
            <Column field="payment_number" header="Payment #" />
            <Column header="Amount"><template #body="{ data }">{{ rupee(data.amount) }}</template></Column>
            <Column field="payment_method" header="Method"><template #body="{ data }">{{ codeLabel(data.payment_method) }}</template></Column>
            <Column header="Date"><template #body="{ data }">{{ formatDate(data.payment_date) }}</template></Column>
            <Column header="Status"><template #body="{ data }"><Tag :value="codeLabel(data.status)" :severity="getStatusColor(data.status)" /></template></Column>
          </DataTable>
          <div v-else class="text-center text-color-secondary py-4">No payment history found</div>
        </template>
      </Card>
    </template>
  </div>
</template>
