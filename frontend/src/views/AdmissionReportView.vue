<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst } from '../lib/datetime'
import { sessionLabel } from '../lib/labels'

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
const sorting = ref({ field: '', order: null })
const tableFirst = computed(() => (pagination.value.page - 1) * pagination.value.limit)
let requestVersion = 0

const tabs = [
  { id: 'funnel', label: 'Overall Funnel', icon: 'pi pi-filter-slash' },
  { id: 'batch', label: 'By Batch', icon: 'pi pi-sitemap' },
  { id: 'monthly', label: 'Monthly Trends', icon: 'pi pi-chart-line' },
  { id: 'list', label: 'Applications', icon: 'pi pi-list' },
  { id: 'demographics', label: 'Demographics', icon: 'pi pi-chart-pie' },
]

const statusOptions = ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'CANCELLED'].map(value => ({ value, label: value.replaceAll('_', ' ') }))
const portalOptions = ['NOT_TRACKED', 'SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED'].map(value => ({ value, label: value.replaceAll('_', ' ') }))

async function loadReport() {
  if (!session.activeInstitute?.id) {
    loading.value = false
    return
  }
  const version = ++requestVersion
  try {
    loading.value = true
    error.value = ''
    const params = new URLSearchParams()
    Object.entries(filters.value).forEach(([k, v]) => { if (v) params.set(k, v) })
    if (sorting.value.field && sorting.value.order) {
      params.set('sort_field', sorting.value.field)
      params.set('sort_order', sorting.value.order === 1 ? 'asc' : 'desc')
    }
    params.set('limit', String(pagination.value.limit))
    params.set('offset', String((pagination.value.page - 1) * pagination.value.limit))
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/admission-report?${params.toString()}`)
    if (version !== requestVersion) return
    data.value = res
    pagination.value.total = res.pagination?.total || 0
  } catch (e) {
    if (version !== requestVersion) return
    error.value = e.message || 'Failed to load admission report'
  } finally {
    if (version === requestVersion) loading.value = false
  }
}

onMounted(() => {
  loadReport()
})

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'
const getStatusColor = (status) => {
  const colors = { PENDING: 'info', CORRECTION_REQUIRED: 'warn', APPROVED: 'success', REJECTED: 'danger', WITHDRAWN: 'secondary', CANCELLED: 'secondary', NOT_TRACKED: 'secondary', SENT_BACK: 'warn', DET_UPLOADED: 'info', SIDH_VERIFIED: 'success', PROVISIONAL: 'warn', ACTIVE: 'success', COMPLETED: 'success' }
  return colors[status] || 'secondary'
}

const funnelStages = computed(() => {
  if (!data.value?.funnel) return []
  const f = data.value.funnel
  const total = f.total_applications || 1
  return [
    { label: 'Total Applications', key: 'total_applications', value: f.total_applications, pct: 100 },
    { label: 'Pending Review', key: 'pending', value: f.pending, pct: (f.pending / total * 100).toFixed(1) },
    { label: 'Correction Required', key: 'correction_required', value: f.correction_required, pct: (f.correction_required / total * 100).toFixed(1) },
    { label: 'Institute Approved', key: 'approved', value: f.approved, pct: (f.approved / total * 100).toFixed(1) },
    { label: 'Provisional Enrollment', key: 'provisional', value: f.provisional, pct: (f.provisional / total * 100).toFixed(1) },
    { label: 'Confirmed Active Enrollment', key: 'enrolled', value: f.enrolled, pct: (f.enrolled / total * 100).toFixed(1) },
    { label: 'Fee Account Opened', key: 'fee_account_opened', value: f.fee_account_opened, pct: (f.fee_account_opened / total * 100).toFixed(1) },
    { label: 'Rejected', key: 'rejected', value: f.rejected, pct: (f.rejected / total * 100).toFixed(1) },
    { label: 'Withdrawn', key: 'withdrawn', value: f.withdrawn, pct: (f.withdrawn / total * 100).toFixed(1) },
    { label: 'Cancelled', key: 'cancelled', value: f.cancelled, pct: (f.cancelled / total * 100).toFixed(1) },
    { label: 'SIDH Verified (PRN)', key: 'portal_verified', value: f.portal_verified, pct: (f.portal_verified / total * 100).toFixed(1) },
  ]
})

const portalStages = computed(() => {
  if (!data.value?.funnel) return []
  const f = data.value.funnel
  const total = f.total_applications || 1
  return [
    { label: 'Not Tracked', key: 'portal_not_tracked', value: f.portal_not_tracked, pct: (f.portal_not_tracked / total * 100).toFixed(1) },
    { label: 'Sent Back', key: 'portal_sent_back', value: f.portal_sent_back, pct: (f.portal_sent_back / total * 100).toFixed(1) },
    { label: 'DET Uploaded (SRN)', key: 'portal_det_uploaded', value: f.portal_det_uploaded, pct: (f.portal_det_uploaded / total * 100).toFixed(1) },
    { label: 'SIDH Verified', key: 'portal_verified', value: f.portal_verified, pct: (f.portal_verified / total * 100).toFixed(1) },
  ]
})

const conversionRates = computed(() => {
  const f = data.value?.funnel
  if (!f) return []
  return [
    { label: 'Approval Rate', value: formatPercent(f.approved, f.total_applications), tone: 'text-green-500' },
    { label: 'Provisional Rate', value: formatPercent(f.provisional, f.approved), tone: 'text-orange-500' },
    { label: 'Confirmed Active Rate', value: formatPercent(f.enrolled, f.approved), tone: 'text-primary' },
    { label: 'Fee Account Rate', value: formatPercent(f.fee_account_opened, f.approved), tone: 'text-cyan-500' },
    { label: 'SIDH Verification Rate', value: formatPercent(f.portal_verified, f.approved), tone: 'text-green-500' },
    { label: 'Rejection Rate', value: formatPercent(f.rejected, f.total_applications), tone: 'text-red-500' },
    { label: 'Withdrawal Rate', value: formatPercent(Number(f.withdrawn) + Number(f.cancelled), f.total_applications), tone: 'text-color-secondary' },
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
      capacity_pct: b.seat_capacity > 0 ? ((b.occupied_seats / b.seat_capacity) * 100).toFixed(1) : '0.0',
    }
  })
})

function goToPage(event) {
  const limit = Number(event.rows) > 0 ? Number(event.rows) : pagination.value.limit
  const first = Number(event.first) > 0 ? Number(event.first) : 0
  pagination.value.limit = limit
  pagination.value.page = Math.floor(first / limit) + 1
  loadReport()
}
function applyFilters() {
  pagination.value.page = 1
  loadReport()
}
function sortApplications(event) {
  sorting.value = { field: event.sortField || '', order: event.sortOrder || null }
  pagination.value.page = 1
  loadReport()
}
function clearFilters() {
  filters.value = { batch_id: '', status: '', portal_status: '', date_from: '', date_to: '', q: '' }
  pagination.value.page = 1
  loadReport()
}
function openApplication(id) {
  const target = router.resolve({ path: prefix.value + '/admissions', query: { tab: 'application', admission_id: id } }).href
  window.open(target, '_blank', 'noopener,noreferrer')
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Admission Pipeline Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Funnel analysis: applications → institute approval → provisional enrollment → DET uploaded (SRN) → SIDH verified (PRN) → confirmed active enrollment</p>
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
          <Tab v-for="tab in tabs" :key="tab.id" :value="tab.id">
            <i :class="tab.icon" class="mr-2" aria-hidden="true"></i>{{ tab.label }}
          </Tab>
        </TabList>
      </Tabs>

      <!-- Overall Funnel Tab -->
      <div v-if="activeTab === 'funnel'" class="flex flex-column gap-4">
        <Card>
          <template #title>Overall Admission Funnel</template>
          <template #content>
            <div class="flex flex-column gap-3" style="max-width: 640px;">
              <div v-for="stage in funnelStages" :key="stage.key">
                <div class="flex justify-content-between text-sm mb-1">
                  <span>{{ stage.label }}</span>
                  <span class="text-color-secondary">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
                </div>
                <ProgressBar :value="Number(stage.pct)" :show-value="false" :style="{ height: '0.5rem' }" />
              </div>
            </div>
          </template>
        </Card>

        <div class="grid">
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title>SIDH Portal Status Funnel</template>
              <template #content>
                <div class="flex flex-column gap-3">
                  <div v-for="stage in portalStages" :key="stage.key">
                    <div class="flex justify-content-between text-sm mb-1">
                      <span>{{ stage.label }}</span>
                      <span class="text-color-secondary">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
                    </div>
                    <ProgressBar :value="Number(stage.pct)" :show-value="false" :style="{ height: '0.5rem' }" />
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title>Key Conversion Rates</template>
              <template #content>
                <div class="grid">
                  <div v-for="rate in conversionRates" :key="rate.label" class="col-6 flex flex-column p-3 surface-50 border-round">
                    <span class="text-color-secondary text-sm">{{ rate.label }}</span>
                    <span class="text-2xl font-bold" :class="rate.tone">{{ rate.value }}%</span>
                  </div>
                </div>
              </template>
            </Card>
          </div>
        </div>
      </div>

      <!-- By Batch Tab -->
      <Card v-if="activeTab === 'batch'">
        <template #title>Batch-wise Funnel Analysis</template>
        <template #content>
          <DataTable :value="batchFunnel" responsive-layout="scroll" sort-field="approved" :sort-order="-1">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="session_year" header="Session" :sortable="true" style="width: 110px"><template #body="{ data }">{{ sessionLabel(data.session_year) }}</template></Column>
            <Column field="training_pattern" header="Pattern" :sortable="true" style="width: 140px" />
            <Column field="batch_status" header="Batch Status" :sortable="true" style="width: 130px">
              <template #body="{ data: row }"><Tag :value="row.batch_status" :severity="getStatusColor(row.batch_status)" /></template>
            </Column>
            <Column field="total_applications" header="Applications" :sortable="true" style="width: 120px" />
            <Column field="pending" header="Pending" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.pending" severity="info" /></template>
            </Column>
            <Column field="correction_required" header="Correction" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.correction_required" severity="warn" /></template>
            </Column>
            <Column field="approved" header="Institute Approved" :sortable="true" style="width: 130px">
              <template #body="{ data: row }"><Tag :value="row.approved" severity="success" /></template>
            </Column>
            <Column header="Approval %" style="width: 120px">
              <template #body="{ data: row }"><span :class="row.approved_pct >= 80 ? 'text-green-500 font-semibold' : 'text-orange-500'">{{ row.approved_pct }}%</span></template>
            </Column>
            <Column field="provisional" header="Provisional" :sortable="true" style="width: 110px">
              <template #body="{ data: row }"><Tag :value="row.provisional" severity="warn" /></template>
            </Column>
            <Column field="enrolled" header="Confirmed Active" :sortable="true" style="width: 140px">
              <template #body="{ data: row }"><Tag :value="row.enrolled" severity="success" /></template>
            </Column>
            <Column header="Enrollment %" style="width: 130px">
              <template #body="{ data: row }"><span :class="row.enrolled_pct >= 90 ? 'text-green-500 font-semibold' : 'text-orange-500'">{{ row.enrolled_pct }}%</span></template>
            </Column>
            <Column field="fee_account_opened" header="Fee Accounts" :sortable="true" style="width: 120px">
              <template #body="{ data: row }"><Tag :value="row.fee_account_opened" severity="info" /></template>
            </Column>
            <Column field="with_prn" header="With PRN" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.with_prn" severity="success" /></template>
            </Column>
            <Column header="PRN %" style="width: 100px">
              <template #body="{ data: row }"><span>{{ row.prn_pct }}%</span></template>
            </Column>
            <Column field="seat_capacity" header="Capacity" :sortable="true" style="width: 100px" />
            <Column header="Capacity Used" style="width: 130px">
              <template #body="{ data: row }">
                <span :class="row.capacity_pct >= 100 ? 'text-red-500 font-semibold' : row.capacity_pct >= 80 ? 'text-orange-500' : 'text-green-500'">{{ row.capacity_pct }}%</span>
              </template>
            </Column>
            <Column field="rejected" header="Rejected" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.rejected" severity="danger" /></template>
            </Column>
            <Column field="withdrawn" header="Withdrawn" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.withdrawn" severity="secondary" /></template>
            </Column>
            <Column field="cancelled" header="Cancelled" :sortable="true" style="width: 100px">
              <template #body="{ data: row }"><Tag :value="row.cancelled" severity="secondary" /></template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Monthly Trends Tab -->
      <Card v-if="activeTab === 'monthly'">
        <template #title>Monthly Application Trends (Last 12 Months)</template>
        <template #content>
          <DataTable :value="data.monthly" responsive-layout="scroll" sort-field="month" :sort-order="-1">
            <Column field="month" header="Month" :sortable="true" />
            <Column field="total" header="Total Apps" :sortable="true" />
            <Column field="pending" header="Pending" :sortable="true">
              <template #body="{ data: row }"><Tag :value="row.pending" severity="info" /></template>
            </Column>
            <Column field="approved" header="Approved" :sortable="true">
              <template #body="{ data: row }"><Tag :value="row.approved" severity="success" /></template>
            </Column>
            <Column field="rejected" header="Rejected" :sortable="true">
              <template #body="{ data: row }"><Tag :value="row.rejected" severity="danger" /></template>
            </Column>
            <Column header="Approval Rate" style="width: 140px">
              <template #body="{ data: row }">
                <span :class="row.total > 0 && row.approved / row.total >= 0.8 ? 'text-green-500 font-semibold' : 'text-orange-500'">
                  {{ formatPercent(row.approved, row.total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Applications List Tab -->
      <Card v-if="activeTab === 'list'">
        <template #title>Applications</template>
        <template #content>
          <div class="grid mb-3">
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Batch</label>
              <Select v-model="filters.batch_id" :options="data.by_batch || []" option-label="batch_code" option-value="batch_id" placeholder="All Batches" show-clear filter fluid @update:model-value="applyFilters">
                <template #option="{ option }">{{ option.batch_code }} — {{ option.trade_name }}</template>
              </Select>
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Admission Status</label>
              <Select v-model="filters.status" :options="statusOptions" option-label="label" option-value="value" placeholder="All" show-clear fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Portal Status</label>
              <Select v-model="filters.portal_status" :options="portalOptions" option-label="label" option-value="value" placeholder="All" show-clear fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Date From</label>
              <InputText v-model="filters.date_from" type="date" @change="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Date To</label>
              <InputText v-model="filters.date_to" type="date" @change="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Search</label>
              <InputText v-model="filters.q" type="text" placeholder="App #, Name, Mobile, SRN" @keyup.enter="applyFilters" />
            </div>
            <div class="col-12 flex">
              <Button label="Clear" icon="pi pi-filter-slash" variant="outlined" @click="clearFilters" />
            </div>
          </div>

          <DataTable :value="data.applications" responsive-layout="scroll" :loading="loading" :lazy="true" :first="tableFirst" :paginator="true" :rows="pagination.limit" :total-records="pagination.total" :rows-per-page-options="[25, 50, 100]" :sort-field="sorting.field || null" :sort-order="sorting.order" @sort="sortApplications" @page="goToPage">
            <Column field="application_number" header="App Number" :sortable="true" style="width: 160px" />
            <Column field="full_name" header="Trainee" :sortable="true" />
            <Column field="mobile_number" header="Mobile" :sortable="true" style="width: 130px" />
            <Column field="email" header="Email" :sortable="true" style="width: 200px" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="admission_status" header="Admission Status" :sortable="true" style="width: 180px">
              <template #body="{ data: row }"><Tag :value="row.admission_status" :severity="getStatusColor(row.admission_status)" /></template>
            </Column>
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 160px">
              <template #body="{ data: row }"><Tag :value="row.portal_status" :severity="getStatusColor(row.portal_status)" /></template>
            </Column>
            <Column field="prn" header="PRN" :sortable="true" style="width: 160px" />
            <Column field="state_registration_number" header="SRN" :sortable="true" style="width: 160px" />
            <Column field="enrollment_status" header="Enrollment" style="width: 130px">
              <template #body="{ data: row }">
                <Tag v-if="row.enrollment_status" :value="row.enrollment_status" :severity="['ACTIVE', 'COMPLETED'].includes(row.enrollment_status) ? 'success' : 'warn'" />
                <span v-else class="text-color-secondary">—</span>
              </template>
            </Column>
            <Column field="fee_account_status" header="Fee Account" style="width: 130px">
              <template #body="{ data: row }">
                <Tag v-if="row.fee_account_status" :value="row.fee_account_status" :severity="row.fee_account_status === 'OPEN' ? 'success' : 'warn'" />
                <span v-else class="text-color-secondary">—</span>
              </template>
            </Column>
            <Column field="admitted_on" header="Admitted" :sortable="true" style="width: 130px" />
            <Column field="created_at" header="Applied" :sortable="true" style="width: 160px">
              <template #body="{ data: row }">{{ formatIst(row.created_at) }}</template>
            </Column>
            <Column header="Actions" style="width: 120px">
              <template #body="{ data: row }">
                <Button label="View" size="small" variant="outlined" @click="openApplication(row.id)" />
              </template>
            </Column>
          </DataTable>

          <div v-if="!data.applications?.length" class="text-center mt-3 text-color-secondary">No applications match the filters.</div>
        </template>
      </Card>

      <!-- Demographics Tab -->
      <div v-if="activeTab === 'demographics'" class="grid">
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title>Category Breakdown</template>
            <template #content>
              <DataTable :value="data.category_breakdown" responsive-layout="scroll" sort-field="count" :sort-order="-1" size="small">
                <Column field="category" header="SIDH Category" :sortable="true" />
                <Column field="state_reservation_category" header="Bihar Category" :sortable="true" />
                <Column field="has_disability" header="PwD" :sortable="true" style="width: 100px">
                  <template #body="{ data: row }"><Tag :value="row.has_disability ? 'Yes' : 'No'" :severity="row.has_disability ? 'warn' : 'secondary'" /></template>
                </Column>
                <Column field="count" header="Count" :sortable="true" />
              </DataTable>
            </template>
          </Card>
        </div>
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title>Gender Distribution</template>
            <template #content>
              <DataTable :value="data.gender_breakdown" responsive-layout="scroll" sort-field="count" :sort-order="-1" size="small">
                <Column field="gender" header="Gender" :sortable="true" />
                <Column field="count" header="Count" :sortable="true" />
              </DataTable>
            </template>
          </Card>
        </div>
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title>Age Distribution (at Admission)</template>
            <template #content>
              <DataTable :value="data.age_distribution" responsive-layout="scroll" size="small">
                <Column field="age_group" header="Age Group" :sortable="true" />
                <Column field="count" header="Count" :sortable="true" />
              </DataTable>
            </template>
          </Card>
        </div>
      </div>
    </div>

    <Message v-else severity="info" :closable="false">Select an institute to view the admission pipeline report.</Message>
  </div>
</template>
