<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { formatIst, rupee } from '../lib/datetime'
import { codeLabel, sessionLabel } from '../lib/labels'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')

const loading = ref(true)
const error = ref('')
const profile = ref(null)
const tabIds = ['dashboard', 'admission', 'fees', 'exams', 'certificates', 'payments']
const tabFromRoute = () => tabIds.includes(String(route.query.tab)) ? String(route.query.tab) : 'dashboard'
const activeTab = ref(tabFromRoute())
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

// Each portal tab reads one of the trainee's own records; the server resolves the trainee from the session.
const readers = {
  admission: async () => { admission.value = (await apiGet('/api/student/admission')).data },
  fees: async () => { feeAccounts.value = (await apiGet('/api/student/fee-account')).data || [] },
  exams: async () => { examResults.value = (await apiGet('/api/student/exam-results')).data || [] },
  certificates: async () => { certificates.value = (await apiGet('/api/student/certificates')).data || [] },
  payments: async () => { paymentHistory.value = (await apiGet('/api/student/payment-history')).data || [] },
}

async function loadTabData(tab) {
  if (!profile.value?.id) return
  // The dashboard summarises every tab, so it reads them all.
  const wanted = tab === 'dashboard' ? Object.keys(readers) : [tab].filter(name => readers[name])
  try {
    loading.value = true
    error.value = ''
    await Promise.all(wanted.map(name => readers[name]()))
  } catch (e) {
    error.value = e.message || `Failed to load ${tab} data`
  } finally {
    loading.value = false
  }
}

async function loadDashboard() {
  await loadProfile()
  if (profile.value) await loadTabData(activeTab.value)
}

onMounted(() => loadDashboard())

const tabs = [
  { id: 'dashboard', label: 'Dashboard', icon: 'pi pi-home' },
  { id: 'admission', label: 'Admission', icon: 'pi pi-id-card' },
  { id: 'fees', label: 'Fee Account', icon: 'pi pi-wallet' },
  { id: 'exams', label: 'Exam Results', icon: 'pi pi-graduation-cap' },
  { id: 'certificates', label: 'Certificates', icon: 'pi pi-verified' },
  { id: 'payments', label: 'Payment History', icon: 'pi pi-history' },
]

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

const getStatusColor = (status) => {
  const colors = {
    APPROVED: 'success', PENDING: 'info', CORRECTION_REQUIRED: 'warn',
    REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary',
    ACTIVE: 'success', COMPLETED: 'success', WITHDRAWN: 'warn', CANCELLED: 'danger',
    OPEN: 'success', CLOSED: 'secondary', PENDING_STRUCTURE: 'warn',
    PASS: 'success', FAIL: 'danger', ABSENT: 'warn', ISSUED: 'success', NOT_ISSUED: 'warn',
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
        <Button label="Retry" size="small" variant="outlined" @click="loadDashboard" />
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

      <!-- Dashboard Tab -->
      <div v-if="activeTab === 'dashboard'" class="flex flex-column gap-4">
        <div class="grid">
          <div class="col-12 lg:col-6 xl:col-3">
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
          <div class="col-12 lg:col-6 xl:col-3">
            <Card class="h-full">
              <template #content>
                <div class="flex align-items-center gap-3">
                  <i class="pi pi-wallet text-3xl text-primary" aria-hidden="true"></i>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-color-secondary text-sm">Fee Balance</span>
                    <span class="text-xl font-bold">{{ feeAccounts.length ? rupee(feeAccounts[0]?.balance || 0) : '—' }}</span>
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6 xl:col-3">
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
          <div class="col-12 lg:col-6 xl:col-3">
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

        <Card>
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
      <Card v-if="activeTab === 'admission'">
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
      <div v-if="activeTab === 'fees'" class="flex flex-column gap-3">
        <template v-if="feeAccounts.length">
          <Card v-for="account in feeAccounts" :key="account.fee_account_id">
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
                    <span :class="Number(data.amount) - Number(data.paid) - Number(data.waived) + Number(data.adjusted) > 0 ? 'text-red-500 font-semibold' : ''">
                      {{ rupee(Number(data.amount) - Number(data.paid) - Number(data.waived) + Number(data.adjusted)) }}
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
        <Card v-else><template #content><div class="text-center text-color-secondary py-4">No fee accounts found</div></template></Card>
      </div>

      <!-- Exams Tab -->
      <div v-if="activeTab === 'exams'" class="flex flex-column gap-3">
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
      <div v-if="activeTab === 'certificates'" class="flex flex-column gap-3">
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
      <Card v-if="activeTab === 'payments'">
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
