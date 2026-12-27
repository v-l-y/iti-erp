<script setup>
import { onMounted, ref, computed, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { can, session } from '../lib/session'
import { rupee, wholeRupees } from '../lib/datetime'
import { printFeeReport } from '../lib/feeReportPrint'
import SectionTabs from '../components/SectionTabs.vue'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const printError = ref('')
const data = ref(null)
const loadedAt = ref('')
const activeTab = ref('overview')

async function loadReport() {
  if (!session.activeInstitute?.id) {
    loading.value = false
    return
  }
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-report`)
    data.value = res
    loadedAt.value = new Date().toISOString().slice(0, 19)
  } catch (e) {
    error.value = e.message || 'Failed to load fee report'
  } finally {
    loading.value = false
  }
}

onMounted(() => loadReport())

// Prints every tab of the report as loaded on the screen.
function printReport() {
  printError.value = ''
  if (!printFeeReport(data.value, session.activeInstitute, session.user?.username, loadedAt.value)) printError.value = 'Allow pop-ups for this site to print the report.'
}

const hasAging = computed(() => Object.values(data.value?.aging || {}).some(count => Number(count) > 0))

const formatNumber = (n) => Number(n ?? 0).toLocaleString('en-IN')
const manageWord = computed(() => can('fees.manage') ? 'Manage' : 'View')
const go = path => router.push(prefix.value + path)

// Tab configs
const tabs = [
  { id: 'overview', label: 'Overview' },
  { id: 'monthly', label: 'Monthly Trends' },
  { id: 'batch', label: 'By Batch/Trade' },
  { id: 'aging', label: 'By Due Date' },
  { id: 'heads', label: 'Fee Heads' },
  { id: 'workflows', label: 'Workflows' },
  { id: 'drawers', label: 'Cash Drawers' },
]
// The open tab is kept in the URL so refresh, Back and shared links return to the same view.
const tabFromRoute = () => tabs.some(tab => tab.id === String(route.query.tab)) ? String(route.query.tab) : 'overview'
activeTab.value = tabFromRoute()
watch(() => route.query.tab, () => { activeTab.value = tabFromRoute() })
function pickTab(tab) {
  activeTab.value = tab
  router.replace({ query: { ...route.query, tab } })
}

const metrics = computed(() => data.value ? [
  { label: 'Total Fee Accounts', value: formatNumber(data.value.overall?.total_accounts), icon: 'pi pi-wallet', color: 'var(--p-primary-color)' },
  { label: 'Open Accounts', value: formatNumber(data.value.overall?.open_accounts), icon: 'pi pi-lock-open', color: 'var(--p-green-700)' },
  { label: 'Closed Accounts', value: formatNumber(data.value.overall?.closed_accounts), icon: 'pi pi-lock', color: 'var(--p-surface-600)' },
  { label: 'Trainees Without Fee Account', value: formatNumber(data.value.overall?.pending_structure), icon: 'pi pi-clock', color: 'var(--p-orange-700)' },
  { label: 'Total Outstanding', value: wholeRupees(data.value.overall?.total_outstanding), icon: 'pi pi-money-bill', color: 'var(--p-red-700)' },
  { label: 'Fee Due Now', value: wholeRupees(Number(data.value.overall?.total_outstanding || 0) - Number(data.value.overall?.later_year_fee || 0)), icon: 'pi pi-calendar', color: 'var(--p-red-700)' },
  { label: 'Later Course Year, Not Due Yet', value: wholeRupees(data.value.overall?.later_year_fee), icon: 'pi pi-clock', color: 'var(--p-surface-600)' },
  { label: 'Credit Owed to Trainees', value: wholeRupees(data.value.overall?.total_credit), icon: 'pi pi-arrow-down', color: 'var(--p-green-700)' },
] : [])
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Fee Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Institute-wide fee summary, trends and due dates</p>
      </div>
      <div class="flex align-items-center gap-2">
        <Button v-if="data && !previewMode" label="Print report" icon="pi pi-print" :disabled="loading" @click="printReport" />
        <Tag v-if="previewMode" value="Blueprint preview" severity="warn" />
      </div>
    </div>

    <Message v-if="printError" severity="error" class="error-notice" :closable="true" role="alert" @close="printError = ''">{{ printError }}</Message>

    <LoadingState v-if="loading" />
    <LoadError v-else-if="error" :message="error" @retry="loadReport" />

    <div v-else-if="data" class="flex flex-column gap-4">
      <SectionTabs :model-value="activeTab" :tabs="tabs" label="Fee report sections" @update:model-value="pickTab" />

      <!-- Overview Tab -->
      <div v-if="activeTab === 'overview'" class="flex flex-column gap-4">
        <Card>
          <template #title><h2 class="m-0 text-xl font-medium">Overall Summary</h2></template>
          <template #content>
            <div class="grid">
              <div v-for="metric in metrics" :key="metric.label" class="col-12 lg:col-6 xl:col-3">
                <div class="flex align-items-center gap-3 h-full p-3 surface-50 border-round">
                  <span class="flex align-items-center justify-content-center border-circle text-white flex-shrink-0" :style="{ width: '3rem', height: '3rem', background: metric.color }">
                    <i :class="metric.icon" class="text-xl" aria-hidden="true"></i>
                  </span>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-xl font-bold white-space-nowrap">{{ metric.value }}</span>
                    <span class="text-color-secondary text-sm">{{ metric.label }}</span>
                  </div>
                </div>
              </div>
            </div>
          </template>
        </Card>

        <div class="grid">
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">Waivers</h2></template>
              <template #content>
                <div class="grid">
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Total</span><span class="text-xl font-bold">{{ formatNumber(data.waivers?.total) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Pending</span><span class="text-xl font-bold">{{ formatNumber(data.waivers?.pending) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Approved</span><span class="text-xl font-bold">{{ formatNumber(data.waivers?.approved) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Rejected</span><span class="text-xl font-bold">{{ formatNumber(data.waivers?.rejected) }}</span></div>
                  <div class="col-12 flex flex-column"><span class="text-color-secondary text-sm">Approved Amount</span><span class="text-xl font-bold">{{ rupee(data.waivers?.approved_amount) }}</span></div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">Refunds</h2></template>
              <template #content>
                <div class="grid">
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Total</span><span class="text-xl font-bold">{{ formatNumber(data.refunds?.total) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Pending</span><span class="text-xl font-bold">{{ formatNumber(data.refunds?.pending) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Approved</span><span class="text-xl font-bold">{{ formatNumber(data.refunds?.approved) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Paid</span><span class="text-xl font-bold">{{ formatNumber(data.refunds?.paid) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Rejected</span><span class="text-xl font-bold">{{ formatNumber(data.refunds?.rejected) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Paid Amount</span><span class="text-xl font-bold">{{ rupee(data.refunds?.paid_amount) }}</span></div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">Reversals</h2></template>
              <template #content>
                <div class="grid">
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Total</span><span class="text-xl font-bold">{{ formatNumber(data.reversals?.total) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Pending</span><span class="text-xl font-bold">{{ formatNumber(data.reversals?.pending) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Approved</span><span class="text-xl font-bold">{{ formatNumber(data.reversals?.approved) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Executed</span><span class="text-xl font-bold">{{ formatNumber(data.reversals?.executed) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Rejected</span><span class="text-xl font-bold">{{ formatNumber(data.reversals?.rejected) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Reversed Amount</span><span class="text-xl font-bold">{{ rupee(data.reversals?.reversed_amount) }}</span></div>
                </div>
              </template>
            </Card>
          </div>
          <div class="col-12 lg:col-6">
            <Card class="h-full">
              <template #title><h2 class="m-0 text-xl font-medium">Cash Drawers</h2></template>
              <template #content>
                <div class="grid">
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Open</span><span class="text-xl font-bold">{{ formatNumber(data.cash_drawers?.open_drawers) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Closed</span><span class="text-xl font-bold">{{ formatNumber(data.cash_drawers?.closed_drawers) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Opening Total (open drawers)</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_opening) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Expected Closing (closed drawers)</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_expected_closing) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Counted Closing (closed drawers)</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_actual_closing) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Difference</span><span class="text-xl font-bold" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'text-green-700' : 'text-red-700'">{{ rupee(data.cash_drawers?.total_difference) }}</span></div>
                </div>
              </template>
            </Card>
          </div>
        </div>

        <Card>
          <template #title><h2 class="m-0 text-xl font-medium">Latest Receipts</h2></template>
          <template #content>
            <DataTable :value="data.recent_receipts || []">
              <Column field="receipt_number" header="Receipt Number" />
              <Column field="receipt_book_number" header="Receipt Book" />
              <Column field="status" header="Status" />
              <Column field="full_name" header="Trainee" />
              <Column header="Amount"><template #body="{ data }">{{ rupee(data.received_amount) }}</template></Column>
              <Column field="payment_method" header="Method" />
              <Column field="issued_at" header="Issued" />
              <template #empty>No receipts yet</template>
            </DataTable>
          </template>
        </Card>
      </div>

      <!-- Monthly Trends Tab -->
      <Card v-if="activeTab === 'monthly'">
        <template #title><h2 class="m-0 text-xl font-medium">Monthly Collections (Last 12 Months)</h2></template>
        <template #content>
          <DataTable :value="data.monthly_collections">
            <Column field="month" header="Month" :sortable="true" />
            <Column field="payment_count" header="Payments" :sortable="true">
              <template #body="{ data }">{{ formatNumber(data.payment_count) }}</template>
            </Column>
            <Column field="collected_amount" header="Collected" :sortable="true">
              <template #body="{ data }">{{ rupee(data.collected_amount) }}</template>
            </Column>
            <Column field="cash_amount" header="Cash" :sortable="true">
              <template #body="{ data }">{{ rupee(data.cash_amount) }}</template>
            </Column>
            <Column field="upi_amount" header="UPI" :sortable="true">
              <template #body="{ data }">{{ rupee(data.upi_amount) }}</template>
            </Column>
            <Column field="bank_amount" header="Bank Transfer" :sortable="true">
              <template #body="{ data }">{{ rupee(data.bank_amount) }}</template>
            </Column>
            <Column field="card_amount" header="Card" :sortable="true">
              <template #body="{ data }">{{ rupee(data.card_amount) }}</template>
            </Column>
            <Column field="cheque_amount" header="Cheque" :sortable="true">
              <template #body="{ data }">{{ rupee(data.cheque_amount) }}</template>
            </Column>
            <Column field="other_amount" header="Other" :sortable="true">
              <template #body="{ data }">{{ rupee(data.other_amount) }}</template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- By Batch/Trade Tab -->
      <Card v-if="activeTab === 'batch'">
        <template #title><h2 class="m-0 text-xl font-medium">Outstanding by Batch / Trade</h2></template>
        <template #content>
          <DataTable :value="data.by_batch" sort-field="outstanding" :sort-order="-1">
            <Column field="trade_name" header="Trade" :sortable="true">
              <template #body="{ data }">{{ data.trade_name }} ({{ data.dgt_trade_code }})</template>
            </Column>
            <Column field="shift_name" header="Shift" :sortable="true" />
            <Column field="unit_number" header="Unit" :sortable="true" />
            <Column field="batch_code" header="Batch" :sortable="true" />
            <Column field="accounts" header="Accounts" :sortable="true">
              <template #body="{ data }">{{ formatNumber(data.accounts) }}</template>
            </Column>
            <Column field="open_accounts" header="Open" :sortable="true">
              <template #body="{ data }">{{ formatNumber(data.open_accounts) }}</template>
            </Column>
            <Column field="outstanding" header="Outstanding" :sortable="true">
              <template #body="{ data }">
                <span :class="Number(data.outstanding) > 0 ? 'text-red-700 font-semibold' : ''">{{ rupee(data.outstanding) }}</span>
              </template>
            </Column>
            <Column header="Due Now">
              <template #body="{ data }">{{ rupee(data.outstanding - data.later_year_fee) }}</template>
            </Column>
            <Column field="credit_balance" header="Credit Owed" :sortable="true">
              <template #body="{ data }">{{ rupee(data.credit_balance) }}</template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Aging Analysis Tab -->
      <Card v-if="activeTab === 'aging'">
        <template #title><h2 class="m-0 text-xl font-medium">Open Accounts by Due Date</h2></template>
        <template #content>
          <div class="grid">
            <div v-if="Number(data.aging?.no_due_date) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-red-700">
                <i class="pi pi-exclamation-triangle text-3xl text-red-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.no_due_date) }}</span><span class="text-color-secondary text-sm">No Due Date Set</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.overdue) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-red-700">
                <i class="pi pi-calendar-times text-3xl text-red-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.overdue) }}</span><span class="text-color-secondary text-sm">Overdue</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_today) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-orange-700">
                <i class="pi pi-calendar text-3xl text-orange-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_today) }}</span><span class="text-color-secondary text-sm">Due Today</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_this_week) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-orange-700">
                <i class="pi pi-calendar text-3xl text-orange-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_this_week) }}</span><span class="text-color-secondary text-sm">Due in the Next 7 Days</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_this_month) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-cyan-700">
                <i class="pi pi-calendar-plus text-3xl text-cyan-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_this_month) }}</span><span class="text-color-secondary text-sm">Due in 8 to 30 Days</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_later) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-green-700">
                <i class="pi pi-check-circle text-3xl text-green-700" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_later) }}</span><span class="text-color-secondary text-sm">Due Later</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.later_year_only) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 surface-border">
                <i class="pi pi-clock text-3xl text-color-secondary" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.later_year_only) }}</span><span class="text-color-secondary text-sm">Owes Only a Later Course Year</span></div>
              </div>
            </div>
          </div>
          <div v-if="!hasAging" class="py-4 text-center text-color-secondary">No open fee account owes fees.</div>
          <p class="mt-3 mb-0 p-3 surface-100 border-round text-color-secondary text-sm">
            <i class="pi pi-info-circle mr-2" aria-hidden="true"></i> Counts open fee accounts that still owe fees, by their next due date.
          </p>
        </template>
      </Card>

      <!-- Fee Heads Tab -->
      <Card v-if="activeTab === 'heads'">
        <template #title><h2 class="m-0 text-xl font-medium">Fee Head Breakdown</h2></template>
        <template #content>
          <DataTable :value="data.fee_heads" sort-field="charged_total" :sort-order="-1">
            <Column field="head_code" header="Code" :sortable="true" />
            <Column field="head_name" header="Fee Head" :sortable="true" />
            <Column field="charge_count" header="Charges" :sortable="true">
              <template #body="{ data }">{{ formatNumber(data.charge_count) }}</template>
            </Column>
            <Column field="charged_total" header="Charged" :sortable="true">
              <template #body="{ data }">{{ rupee(data.charged_total) }}</template>
            </Column>
            <Column field="paid_total" header="Paid" :sortable="true">
              <template #body="{ data }">{{ rupee(data.paid_total) }}</template>
            </Column>
            <Column field="waived_total" header="Waived" :sortable="true">
              <template #body="{ data }">{{ rupee(data.waived_total) }}</template>
            </Column>
            <Column field="adjusted_total" header="Adjusted" :sortable="true">
              <template #body="{ data }">{{ rupee(data.adjusted_total) }}</template>
            </Column>
            <Column field="outstanding_total" header="Outstanding" :sortable="true">
              <template #body="{ data }">
                <span :class="Number(data.outstanding_total) > 0 ? 'text-red-700 font-semibold' : ''">{{ rupee(data.outstanding_total) }}</span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Workflows Tab -->
      <div v-if="activeTab === 'workflows'" class="grid">
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Waivers</h2></template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.waivers?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-700"><span>Pending Review</span><strong>{{ formatNumber(data.waivers?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-700"><span>Approved</span><strong>{{ formatNumber(data.waivers?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-700"><span>Rejected</span><strong>{{ formatNumber(data.waivers?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Approved Amount</span><strong>{{ rupee(data.waivers?.approved_amount) }}</strong></div>
              </div>
              <Button :label="`${manageWord} waivers`" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=waivers')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Refunds</h2></template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.refunds?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-700"><span>Pending Review</span><strong>{{ formatNumber(data.refunds?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-cyan-700"><span>Approved</span><strong>{{ formatNumber(data.refunds?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-700"><span>Paid</span><strong>{{ formatNumber(data.refunds?.paid) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-700"><span>Rejected</span><strong>{{ formatNumber(data.refunds?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Paid Amount</span><strong>{{ rupee(data.refunds?.paid_amount) }}</strong></div>
              </div>
              <Button :label="`${manageWord} refunds`" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=refunds')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Reversals</h2></template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.reversals?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-700"><span>Pending Review</span><strong>{{ formatNumber(data.reversals?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-cyan-700"><span>Approved</span><strong>{{ formatNumber(data.reversals?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-700"><span>Executed</span><strong>{{ formatNumber(data.reversals?.executed) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-700"><span>Rejected</span><strong>{{ formatNumber(data.reversals?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Reversed Amount</span><strong>{{ rupee(data.reversals?.reversed_amount) }}</strong></div>
              </div>
              <Button :label="`${manageWord} reversals`" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=reversals')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title><h2 class="m-0 text-xl font-medium">Adjustments</h2></template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.adjustments?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-700"><span>Pending Review</span><strong>{{ formatNumber(data.adjustments?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-700"><span>Approved</span><strong>{{ formatNumber(data.adjustments?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-700"><span>Rejected</span><strong>{{ formatNumber(data.adjustments?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Net Change in Charges</span><strong>{{ rupee(data.adjustments?.net_amount) }}</strong></div>
              </div>
              <Button :label="`${manageWord} adjustments`" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=adjustments')" />
            </template>
          </Card>
        </div>
      </div>

      <!-- Cash Drawers Tab -->
      <Card v-if="activeTab === 'drawers'">
        <template #title><h2 class="m-0 text-xl font-medium">Cash Drawer Summary</h2></template>
        <template #content>
          <div class="grid">
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-orange-700 text-center">
                <div class="text-2xl font-bold">{{ formatNumber(data.cash_drawers?.open_drawers) }}</div>
                <div class="text-color-secondary text-sm">Open Drawers</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ formatNumber(data.cash_drawers?.closed_drawers) }}</div>
                <div class="text-color-secondary text-sm">Closed Drawers</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_opening) }}</div>
                <div class="text-color-secondary text-sm">Opening Total (open drawers)</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_expected_closing) }}</div>
                <div class="text-color-secondary text-sm">Expected Closing (closed drawers)</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_actual_closing) }}</div>
                <div class="text-color-secondary text-sm">Counted Closing (closed drawers)</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 text-center" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'border-green-700' : 'border-red-700'">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_difference) }}</div>
                <div class="text-color-secondary text-sm">Difference</div>
              </div>
            </div>
          </div>
          <Button label="View drawer sessions" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=cash')" />
        </template>
      </Card>
    </div>

    <Message v-else severity="info" :closable="false">Select an institute to view the fee collection report.</Message>
  </div>
</template>
