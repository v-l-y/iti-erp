<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { codeLabel } from '../lib/labels'
import { rupee, formatIst } from '../lib/datetime'
import { printFeeReport } from '../lib/feeReportPrint'

const route = useRoute()
const router = useRouter()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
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
  if (!printFeeReport(data.value, session.activeInstitute, session.user?.username, loadedAt.value)) error.value = 'Allow pop-ups for this site to print the report.'
}

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'
const go = path => router.push(prefix.value + path)

// Tab configs
const tabs = [
  { id: 'overview', label: 'Overview', icon: 'pi pi-chart-bar' },
  { id: 'monthly', label: 'Monthly Trends', icon: 'pi pi-chart-line' },
  { id: 'batch', label: 'By Batch/Trade', icon: 'pi pi-sitemap' },
  { id: 'aging', label: 'Aging Analysis', icon: 'pi pi-calendar-clock' },
  { id: 'heads', label: 'Fee Heads', icon: 'pi pi-list' },
  { id: 'workflows', label: 'Workflows', icon: 'pi pi-file-edit' },
  { id: 'drawers', label: 'Cash Drawers', icon: 'pi pi-box' },
]

const metrics = computed(() => data.value ? [
  { label: 'Total Fee Accounts', value: formatNumber(data.value.overall?.total_accounts), icon: 'pi pi-wallet', color: 'var(--p-primary-color)' },
  { label: 'Open Accounts', value: formatNumber(data.value.overall?.open_accounts), icon: 'pi pi-lock-open', color: 'var(--p-green-500)' },
  { label: 'Closed Accounts', value: formatNumber(data.value.overall?.closed_accounts), icon: 'pi pi-lock', color: 'var(--p-surface-400)' },
  { label: 'Pending Structure', value: formatNumber(data.value.overall?.pending_structure), icon: 'pi pi-clock', color: 'var(--p-orange-500)' },
  { label: 'Total Outstanding', value: rupee(data.value.overall?.total_outstanding), icon: 'pi pi-money-bill', color: 'var(--p-red-500)' },
  { label: 'Total Debit Balance', value: rupee(data.value.overall?.total_debit), icon: 'pi pi-arrow-up', color: 'var(--p-cyan-500)' },
  { label: 'Total Credit Balance', value: rupee(data.value.overall?.total_credit), icon: 'pi pi-arrow-down', color: 'var(--p-green-500)' },
] : [])
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">Fee Collection Report</h1>
        <p class="mt-1 mb-0 text-color-secondary">Institute-wide fee summary, trends and aging analysis</p>
      </div>
      <div class="flex align-items-center gap-2">
        <Button v-if="data && !previewMode" label="Print report" icon="pi pi-print" :disabled="loading" @click="printReport" />
        <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
      </div>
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

      <!-- Overview Tab -->
      <div v-if="activeTab === 'overview'" class="flex flex-column gap-4">
        <Card>
          <template #title>Overall Summary</template>
          <template #content>
            <div class="grid">
              <div v-for="metric in metrics" :key="metric.label" class="col-12 lg:col-6 xl:col-3">
                <div class="flex align-items-center gap-3 h-full p-3 surface-50 border-round">
                  <span class="flex align-items-center justify-content-center border-circle text-white flex-shrink-0" :style="{ width: '3rem', height: '3rem', background: metric.color }">
                    <i :class="metric.icon" class="text-xl" aria-hidden="true"></i>
                  </span>
                  <div class="flex flex-column min-w-0 flex-1">
                    <span class="text-2xl font-bold">{{ metric.value }}</span>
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
              <template #title>Waivers</template>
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
              <template #title>Refunds</template>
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
              <template #title>Reversals</template>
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
              <template #title>Cash Drawers</template>
              <template #content>
                <div class="grid">
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Open</span><span class="text-xl font-bold">{{ formatNumber(data.cash_drawers?.open_drawers) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Closed</span><span class="text-xl font-bold">{{ formatNumber(data.cash_drawers?.closed_drawers) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Opening Total</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_opening) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Expected Closing</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_expected_closing) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Actual Closing</span><span class="text-xl font-bold">{{ rupee(data.cash_drawers?.total_actual_closing) }}</span></div>
                  <div class="col-6 flex flex-column"><span class="text-color-secondary text-sm">Difference</span><span class="text-xl font-bold" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'text-green-500' : 'text-red-500'">{{ rupee(data.cash_drawers?.total_difference) }}</span></div>
                </div>
              </template>
            </Card>
          </div>
        </div>

        <Card>
          <template #title>Recent receipts</template>
          <template #content>
            <DataTable v-if="data.recent_receipts?.length" :value="data.recent_receipts" responsive-layout="scroll">
              <Column field="receipt_number" header="Receipt" />
              <Column field="receipt_book_number" header="Receipt book no." />
              <Column field="status" header="Status">
                <template #body="{ data }">
                  <Tag :value="codeLabel(data.status)" :severity="data.status === 'VOID' ? 'danger' : 'success'" />
                </template>
              </Column>
              <Column field="payment_number" header="Payment #" />
              <Column field="full_name" header="Student" />
              <Column header="Amount"><template #body="{ data }">{{ rupee(data.received_amount) }}</template></Column>
              <Column field="payment_method" header="Method"><template #body="{ data }">{{ codeLabel(data.payment_method) }}</template></Column>
              <Column header="Issued"><template #body="{ data }">{{ formatIst(data.issued_at) }}</template></Column>
            </DataTable>
            <p v-else class="mb-0 text-color-secondary">No receipts yet.</p>
          </template>
        </Card>
      </div>

      <!-- Monthly Trends Tab -->
      <Card v-if="activeTab === 'monthly'">
        <template #title>Monthly Collections (Last 12 Months)</template>
        <template #content>
          <DataTable :value="data.monthly_collections" responsive-layout="scroll" sort-mode="single">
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
        <template #title>Outstanding by Batch / Trade</template>
        <template #content>
          <DataTable :value="data.by_batch" responsive-layout="scroll" sort-field="outstanding" :sort-order="-1">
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
                <span :class="Number(data.outstanding) > 0 ? 'text-red-500 font-semibold' : ''">{{ rupee(data.outstanding) }}</span>
              </template>
            </Column>
            <Column field="debit_balance" header="Debit Balance" :sortable="true">
              <template #body="{ data }">{{ rupee(data.debit_balance) }}</template>
            </Column>
            <Column field="credit_balance" header="Credit Balance" :sortable="true">
              <template #body="{ data }">{{ rupee(data.credit_balance) }}</template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Aging Analysis Tab -->
      <Card v-if="activeTab === 'aging'">
        <template #title>Aging Analysis (Open Accounts)</template>
        <template #content>
          <div class="grid">
            <div v-if="Number(data.aging?.no_due_date) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-red-500">
                <i class="pi pi-exclamation-triangle text-3xl text-red-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.no_due_date) }}</span><span class="text-color-secondary text-sm">No Due Date Set</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.overdue) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-red-500">
                <i class="pi pi-calendar-times text-3xl text-red-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.overdue) }}</span><span class="text-color-secondary text-sm">Overdue</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_today) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-orange-500">
                <i class="pi pi-calendar-day text-3xl text-orange-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_today) }}</span><span class="text-color-secondary text-sm">Due Today</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_this_week) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-orange-500">
                <i class="pi pi-calendar text-3xl text-orange-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_this_week) }}</span><span class="text-color-secondary text-sm">Due This Week</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_this_month) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-cyan-500">
                <i class="pi pi-calendar-plus text-3xl text-cyan-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_this_month) }}</span><span class="text-color-secondary text-sm">Due This Month</span></div>
              </div>
            </div>
            <div v-if="Number(data.aging?.due_later) > 0" class="col-12 sm:col-6 xl:col-4">
              <div class="flex align-items-center gap-3 p-3 surface-50 border-round border-top-3 border-green-500">
                <i class="pi pi-calendar-check text-3xl text-green-500" aria-hidden="true"></i>
                <div class="flex flex-column"><span class="text-2xl font-bold">{{ formatNumber(data.aging.due_later) }}</span><span class="text-color-secondary text-sm">Due Later</span></div>
              </div>
            </div>
          </div>
          <p class="mt-3 mb-0 p-3 surface-100 border-round text-color-secondary text-sm">
            <i class="pi pi-info-circle mr-2" aria-hidden="true"></i> Based on <code>next_due_date</code> of open fee accounts with outstanding debit balance.
          </p>
        </template>
      </Card>

      <!-- Fee Heads Tab -->
      <Card v-if="activeTab === 'heads'">
        <template #title>Fee Head Breakdown</template>
        <template #content>
          <DataTable :value="data.fee_heads" responsive-layout="scroll" sort-field="charged_total" :sort-order="-1">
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
                <span :class="Number(data.outstanding_total) > 0 ? 'text-red-500 font-semibold' : ''">{{ rupee(data.outstanding_total) }}</span>
              </template>
            </Column>
          </DataTable>
        </template>
      </Card>

      <!-- Workflows Tab -->
      <div v-if="activeTab === 'workflows'" class="grid">
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Waivers</template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.waivers?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-500"><span>Pending Review</span><strong>{{ formatNumber(data.waivers?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-500"><span>Approved</span><strong>{{ formatNumber(data.waivers?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-500"><span>Rejected</span><strong>{{ formatNumber(data.waivers?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Approved Amount</span><strong>{{ rupee(data.waivers?.approved_amount) }}</strong></div>
              </div>
              <Button label="Manage waivers" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=waivers')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Refunds</template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.refunds?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-500"><span>Pending Review</span><strong>{{ formatNumber(data.refunds?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-cyan-500"><span>Approved</span><strong>{{ formatNumber(data.refunds?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-500"><span>Paid</span><strong>{{ formatNumber(data.refunds?.paid) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-500"><span>Rejected</span><strong>{{ formatNumber(data.refunds?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Paid Amount</span><strong>{{ rupee(data.refunds?.paid_amount) }}</strong></div>
              </div>
              <Button label="Manage refunds" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=refunds')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Reversals</template>
            <template #content>
              <div class="flex flex-column gap-2">
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Total Requests</span><strong>{{ formatNumber(data.reversals?.total) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-orange-500"><span>Pending Review</span><strong>{{ formatNumber(data.reversals?.pending) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-cyan-500"><span>Approved</span><strong>{{ formatNumber(data.reversals?.approved) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-green-500"><span>Executed</span><strong>{{ formatNumber(data.reversals?.executed) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1 text-red-500"><span>Rejected</span><strong>{{ formatNumber(data.reversals?.rejected) }}</strong></div>
                <div class="flex justify-content-between border-bottom-1 surface-border py-1"><span>Reversed Amount</span><strong>{{ rupee(data.reversals?.reversed_amount) }}</strong></div>
              </div>
              <Button label="Manage reversals" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0 mt-3" @click="go('/fees?tab=reversals')" />
            </template>
          </Card>
        </div>
        <div class="col-12 lg:col-6">
          <Card class="h-full">
            <template #title>Adjustments</template>
            <template #content>
              <p class="mt-0 text-color-secondary">View adjustment requests in Fee Management.</p>
              <Button label="Manage adjustments" icon="pi pi-arrow-right" icon-pos="right" variant="link" class="align-self-start p-0" @click="go('/fees?tab=adjustments')" />
            </template>
          </Card>
        </div>
      </div>

      <!-- Cash Drawers Tab -->
      <Card v-if="activeTab === 'drawers'">
        <template #title>Cash Drawer Summary</template>
        <template #content>
          <div class="grid">
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-orange-500 text-center">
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
                <div class="text-color-secondary text-sm">Total Opening</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_expected_closing) }}</div>
                <div class="text-color-secondary text-sm">Expected Closing</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 border-primary text-center">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_actual_closing) }}</div>
                <div class="text-color-secondary text-sm">Actual Closing</div>
              </div>
            </div>
            <div class="col-12 sm:col-6 xl:col-4">
              <div class="p-3 surface-50 border-round border-top-3 text-center" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'border-green-500' : 'border-red-500'">
                <div class="text-2xl font-bold">{{ rupee(data.cash_drawers?.total_difference) }}</div>
                <div class="text-color-secondary text-sm">Total Difference</div>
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
