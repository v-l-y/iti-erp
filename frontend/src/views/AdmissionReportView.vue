<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import DateField from '../components/DateField.vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { sessionLabel } from '../lib/labels'
import SectionTabs from '../components/SectionTabs.vue'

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
  { id: 'funnel', label: 'Overall Funnel' },
  { id: 'batch', label: 'By Batch' },
  { id: 'monthly', label: 'Monthly Trends' },
  { id: 'list', label: 'Applications' },
  { id: 'demographics', label: 'Demographics' },
]
// The open tab is kept in the URL so refresh, Back and shared links return to the same view.
const tabFromRoute = () => tabs.some(tab => tab.id === String(route.query.tab)) ? String(route.query.tab) : 'funnel'
activeTab.value = tabFromRoute()
watch(() => route.query.tab, () => { activeTab.value = tabFromRoute() })
function pickTab(tab) {
  activeTab.value = tab
  router.replace({ query: { ...route.query, tab } })
}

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

const funnelStages = computed(() => {
  if (!data.value?.funnel) return []
  const f = data.value.funnel
  const total = f.total_applications || 1
  return [
    { label: 'Total Applications', key: 'total_applications', value: f.total_applications, pct: f.total_applications ? 100 : '0.0' },
    { label: 'Pending Review', key: 'pending', value: f.pending, pct: (f.pending / total * 100).toFixed(1) },
    { label: 'Correction Required', key: 'correction_required', value: f.correction_required, pct: (f.correction_required / total * 100).toFixed(1) },
    { label: 'Institute Approved', key: 'approved', value: f.approved, pct: (f.approved / total * 100).toFixed(1) },
    { label: 'Provisional Enrollment', key: 'provisional', value: f.provisional, pct: (f.provisional / total * 100).toFixed(1) },
    { label: 'Confirmed Enrollment (Active or Completed)', key: 'enrolled', value: f.enrolled, pct: (f.enrolled / total * 100).toFixed(1) },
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
    { label: 'Approval Rate', value: formatPercent(f.approved, f.total_applications), tone: 'text-green-700' },
    { label: 'Provisional Rate', value: formatPercent(f.provisional, f.approved), tone: 'text-orange-700' },
    { label: 'Confirmed Rate', value: formatPercent(f.enrolled, f.approved), tone: 'text-primary' },
    { label: 'Fee Account Rate', value: formatPercent(f.fee_account_opened, f.approved), tone: 'text-cyan-700' },
    { label: 'SIDH Verification Rate', value: formatPercent(f.portal_verified, f.approved), tone: 'text-green-700' },
    { label: 'Rejection Rate', value: formatPercent(f.rejected, f.total_applications), tone: 'text-red-700' },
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
        <h1 class="m-0 text-3xl font-bold">Admission Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Funnel analysis: applications → institute approval → provisional enrollment → DET uploaded (SRN) → SIDH verified (PRN) → confirmed enrollment</p>
      </div>
      <Tag v-if="previewMode" value="Blueprint preview" severity="warn" />
    </div>

    <LoadingState v-if="loading && !data" />
    <LoadError v-else-if="error" :message="error" @retry="loadReport" />

    <div v-else-if="data" class="flex flex-column gap-4">
      <SectionTabs :model-value="activeTab" :tabs="tabs" label="Admission report sections" @update:model-value="pickTab" />

      <!-- Overall Funnel Tab -->
      <div v-if="activeTab === 'funnel'" class="flex flex-column gap-4">
        <Card>
          <template #title><h2 class="m-0 text-xl font-medium">Overall Admission Funnel</h2></template>
          <template #content>
            <div class="flex flex-column gap-3" style="max-width: 640px;">
              <div v-for="stage in funnelStages" :key="stage.key">
                <div class="flex justify-content-between text-sm mb-1">
                  <span>{{ stage.label }}</span>
                  <span class="text-color-secondary">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
                </div>
                <ProgressBar :value="Number(stage.pct)" :show-value="false" :aria-label="`${stage.label}: ${formatNumber(stage.value)} applications (${stage.pct}%)`" :style="{ height: '0.5rem' }" />
              </div>
            </div>
          </template>
        </Card>

        <div class="grid">
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">SIDH Portal Status Funnel</h2></template>
              <template #content>
                <div class="flex flex-column gap-3">
                  <div v-for="stage in portalStages" :key="stage.key">
                    <div class="flex justify-content-between text-sm mb-1">
                      <span>{{ stage.label }}</span>
                      <span class="text-color-secondary">{{ formatNumber(stage.value) }} ({{ stage.pct }}%)</span>
                    </div>
                    <ProgressBar :value="Number(stage.pct)" :show-value="false" :aria-label="`${stage.label}: ${formatNumber(stage.value)} applications (${stage.pct}%)`" :style="{ height: '0.5rem' }" />
                  </div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">Key Conversion Rates</h2></template>
              <template #content>
                <div class="grid">
                  <div v-for="(rate, index) in conversionRates" :key="rate.label" :class="['flex flex-column p-3 surface-50 border-round', index === conversionRates.length - 1 && conversionRates.length % 2 ? 'col-12' : 'col-6']">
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
        <template #title><h2 class="m-0 text-xl font-medium">Batch-wise Funnel Analysis</h2></template>
        <template #content>
          <DataTable :value="batchFunnel" sort-field="approved" :sort-order="-1">
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" style="width: 80px" />
            <Column field="session_year" header="Session" :sortable="true" style="width: 110px"><template #body="{ data }">{{ sessionLabel(data.session_year) }}</template></Column>
            <Column field="training_pattern" header="Pattern" :sortable="true" />
            <Column field="batch_status" header="Batch Status" :sortable="true" style="width: 130px" />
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
              <template #body="{ data: row }"><span :class="row.approved_pct >= 80 ? 'text-green-700 font-semibold' : 'text-orange-700'">{{ row.approved_pct }}%</span></template>
            </Column>
            <Column field="provisional" header="Provisional" :sortable="true" style="width: 110px">
              <template #body="{ data: row }"><Tag :value="row.provisional" severity="warn" /></template>
            </Column>
            <Column field="enrolled" header="Confirmed" :sortable="true" style="width: 140px">
              <template #body="{ data: row }"><Tag :value="row.enrolled" severity="success" /></template>
            </Column>
            <Column header="Enrollment %" style="width: 130px">
              <template #body="{ data: row }"><span :class="row.enrolled_pct >= 90 ? 'text-green-700 font-semibold' : 'text-orange-700'">{{ row.enrolled_pct }}%</span></template>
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
                <span :class="row.capacity_pct >= 100 ? 'text-red-700 font-semibold' : row.capacity_pct >= 80 ? 'text-orange-700' : 'text-green-700'">{{ row.capacity_pct }}%</span>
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
        <template #title><h2 class="m-0 text-xl font-medium">Monthly Application Trends (Last 12 Months)</h2></template>
        <template #content>
          <DataTable :value="data.monthly" sort-field="month" :sort-order="-1">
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
                <span :class="row.total > 0 && row.approved / row.total >= 0.8 ? 'text-green-700 font-semibold' : 'text-orange-700'">
                  {{ formatPercent(row.approved, row.total) }}%
                </span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Applications List Tab -->
      <Card v-if="activeTab === 'list'">
        <template #title><h2 class="m-0 text-xl font-medium">Applications</h2></template>
        <template #content>
          <div class="grid mb-3">
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label id="admission-filter-batch-label">Batch</label>
              <Select aria-labelledby="admission-filter-batch-label" v-model="filters.batch_id" :options="data.by_batch || []" option-label="batch_code" option-value="batch_id" placeholder="All Batches" show-clear filter fluid @update:model-value="applyFilters">
                <template #option="{ option }">{{ option.batch_code }} — {{ option.trade_name }}</template>
              </Select>
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label id="admission-filter-status-label">Admission Status</label>
              <Select aria-labelledby="admission-filter-status-label" v-model="filters.status" :options="statusOptions" option-label="label" option-value="value" placeholder="All" show-clear fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label id="admission-filter-portal-label">Portal Status</label>
              <Select aria-labelledby="admission-filter-portal-label" v-model="filters.portal_status" :options="portalOptions" option-label="label" option-value="value" placeholder="All" show-clear fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Date From</label>
              <DateField v-model="filters.date_from" aria-label="Date From" fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Date To</label>
              <DateField v-model="filters.date_to" aria-label="Date To" fluid @update:model-value="applyFilters" />
            </div>
            <div class="col-12 md:col-6 xl:col-2 flex flex-column gap-2">
              <label>Search</label>
              <InputText v-model="filters.q" type="text" placeholder="App #, Name, Mobile, SRN" @keyup.enter="applyFilters" />
            </div>
            <div class="col-12 flex">
              <Button label="Clear" icon="pi pi-filter-slash" severity="secondary" @click="clearFilters" />
            </div>
          </div>

          <DataTable :value="data.applications" :loading="loading" :lazy="true" :first="tableFirst" :paginator="true" :rows="pagination.limit" :total-records="pagination.total" :rows-per-page-options="[25, 50, 100]" :sort-field="sorting.field || null" :sort-order="sorting.order" @sort="sortApplications" @page="goToPage">
            <Column field="application_number" header="App Number" :sortable="true" style="width: 160px" />
            <Column field="full_name" header="Trainee" :sortable="true" />
            <Column field="mobile_number" header="Mobile" :sortable="true" style="width: 130px" />
            <Column field="email" header="Email" :sortable="true" style="width: 200px" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="trade_name" header="Trade" :sortable="true" />
            <Column field="admission_status" header="Admission Status" :sortable="true" style="width: 180px" />
            <Column field="portal_status" header="Portal Status" :sortable="true" style="width: 160px" />
            <Column field="prn" header="PRN" :sortable="true" style="width: 160px" />
            <Column field="state_registration_number" header="SRN" :sortable="true" style="width: 160px" />
            <Column field="enrollment_status" header="Enrollment" style="width: 130px" />
            <Column field="fee_account_status" header="Fee Account" style="width: 130px" />
            <Column field="admitted_on" header="Admitted" :sortable="true" style="width: 130px" />
            <Column field="created_at" header="Applied" :sortable="true" style="width: 160px" />
            <Column header="Actions" style="width: 120px">
              <template #body="{ data: row }">
                <Button label="View" icon="pi pi-external-link" icon-pos="right" size="small" severity="secondary" title="Opens in a new tab" :aria-label="`View application ${row.application_number || row.full_name} (opens in new tab)`" @click="openApplication(row.id)" />
              </template>
            </Column>
            <template #empty>{{ Object.values(filters).some(Boolean) ? 'No applications match the filters.' : 'No applications yet' }}</template>
          </DataTable>
        </template>
      </Card>

      <!-- Demographics Tab -->
      <div v-if="activeTab === 'demographics'" class="grid">
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Category Breakdown</h2></template>
            <template #content>
              <DataTable :value="data.category_breakdown" sort-field="count" :sort-order="-1">
                <Column field="category" header="SIDH Category" :sortable="true"><template #body="{ data: row }">{{ row.category || 'Not recorded' }}</template></Column>
                <Column field="state_reservation_category" header="Bihar Category" :sortable="true"><template #body="{ data: row }">{{ row.state_reservation_category || '—' }}</template></Column>
                <Column field="has_disability" header="PwD" :sortable="true" style="width: 100px">
                  <template #body="{ data: row }"><span v-if="row.has_disability === null">—</span><Tag v-else :value="row.has_disability ? 'Yes' : 'No'" :severity="row.has_disability ? 'warn' : 'secondary'" /></template>
                </Column>
                <Column field="count" header="Count" :sortable="true" />
              </DataTable>
            </template>
          </Card>
        </div>
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Gender Distribution</h2></template>
            <template #content>
              <DataTable :value="data.gender_breakdown" sort-field="count" :sort-order="-1">
                <Column field="gender" header="Gender" :sortable="true"><template #body="{ data: row }">{{ row.gender || 'Not recorded' }}</template></Column>
                <Column field="count" header="Count" :sortable="true" />
              </DataTable>
            </template>
          </Card>
        </div>
        <div class="col-12 xl:col-4">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Age Distribution (at Admission)</h2></template>
            <template #content>
              <DataTable :value="data.age_distribution">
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
