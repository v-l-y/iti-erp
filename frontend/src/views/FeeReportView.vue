<script setup>
import { onMounted, ref, computed } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')

const loading = ref(true)
const error = ref('')
const data = ref(null)
const activeTab = ref('overview')

async function loadReport() {
  if (!session.activeInstitute?.id) return
  try {
    loading.value = true
    error.value = ''
    const res = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-report`)
    data.value = res
  } catch (e) {
    error.value = e.message || 'Failed to load fee report'
  } finally {
    loading.value = false
  }
}

onMounted(() => loadReport())

const formatNumber = (n) => Number(n ?? 0).toLocaleString()
const formatPercent = (num, den) => den > 0 ? ((num / den) * 100).toFixed(1) : '0.0'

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
</script>

<template>
  <div class="module-page fee-report-page">
    <div class="page-heading">
      <div>
        <h1>Fee Collection Report</h1>
        <p class="page-subtitle">Institute-wide fee summary, trends and aging analysis</p>
      </div>
      <Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" />
    </div>

    <div v-if="loading" class="flex align-items-center justify-content-center" style="min-height:200px;">
      <i class="pi pi-spin pi-spinner" style="font-size:2rem;"></i>
    </div>

    <div v-else-if="error" class="notice error-notice" role="alert">
      <i class="pi pi-exclamation-triangle"></i> {{ error }}
      <button class="p-button p-button-sm p-button-outlined ml-2" @click="loadReport">Retry</button>
    </div>

    <div v-else-if="data" class="fee-report">
      <!-- Tab Navigation -->
      <div class="report-tabs">
        <button v-for="tab in tabs" :key="tab.id"
          :class="['tab-btn', { active: activeTab === tab.id }]"
          @click="activeTab = tab.id">
          <i :class="tab.icon"></i> {{ tab.label }}
        </button>
      </div>

      <!-- Overview Tab -->
      <div v-if="activeTab === 'overview'" class="tab-content">
        <section class="report-section">
          <h2>Overall Summary</h2>
          <div class="metrics-grid">
            <article class="metric-card metric-primary">
              <div class="metric-icon"><i class="pi pi-wallet"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ formatNumber(data.overall?.total_accounts) }}</div>
                <div class="metric-label">Total Fee Accounts</div>
              </div>
            </article>
            <article class="metric-card metric-success">
              <div class="metric-icon"><i class="pi pi-lock-open"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ formatNumber(data.overall?.open_accounts) }}</div>
                <div class="metric-label">Open Accounts</div>
              </div>
            </article>
            <article class="metric-card metric-secondary">
              <div class="metric-icon"><i class="pi pi-lock"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ formatNumber(data.overall?.closed_accounts) }}</div>
                <div class="metric-label">Closed Accounts</div>
              </div>
            </article>
            <article class="metric-card metric-warn">
              <div class="metric-icon"><i class="pi pi-clock"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ formatNumber(data.overall?.pending_structure) }}</div>
                <div class="metric-label">Pending Structure</div>
              </div>
            </article>
            <article class="metric-card metric-danger">
              <div class="metric-icon"><i class="pi pi-money-bill"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ rupee(data.overall?.total_outstanding) }}</div>
                <div class="metric-label">Total Outstanding</div>
              </div>
            </article>
            <article class="metric-card metric-info">
              <div class="metric-icon"><i class="pi pi-arrow-up"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ rupee(data.overall?.total_debit) }}</div>
                <div class="metric-label">Total Debit Balance</div>
              </div>
            </article>
            <article class="metric-card metric-success">
              <div class="metric-icon"><i class="pi pi-arrow-down"></i></div>
              <div class="metric-content">
                <div class="metric-value">{{ rupee(data.overall?.total_credit) }}</div>
                <div class="metric-label">Total Credit Balance</div>
              </div>
            </article>
          </div>
        </section>

        <section class="report-section two-col">
          <div class="chart-card">
            <h3>Waivers</h3>
            <div class="workflow-stats">
              <div class="stat"><span class="stat-label">Total</span><span class="stat-value">{{ formatNumber(data.waivers?.total) }}</span></div>
              <div class="stat warn"><span class="stat-label">Pending</span><span class="stat-value">{{ formatNumber(data.waivers?.pending) }}</span></div>
              <div class="stat success"><span class="stat-label">Approved</span><span class="stat-value">{{ formatNumber(data.waivers?.approved) }}</span></div>
              <div class="stat danger"><span class="stat-label">Rejected</span><span class="stat-value">{{ formatNumber(data.waivers?.rejected) }}</span></div>
              <div class="stat"><span class="stat-label">Approved Amount</span><span class="stat-value">{{ rupee(data.waivers?.approved_amount) }}</span></div>
            </div>
          </div>

          <div class="chart-card">
            <h3>Refunds</h3>
            <div class="workflow-stats">
              <div class="stat"><span class="stat-label">Total</span><span class="stat-value">{{ formatNumber(data.refunds?.total) }}</span></div>
              <div class="stat warn"><span class="stat-label">Pending</span><span class="stat-value">{{ formatNumber(data.refunds?.pending) }}</span></div>
              <div class="stat info"><span class="stat-label">Approved</span><span class="stat-value">{{ formatNumber(data.refunds?.approved) }}</span></div>
              <div class="stat success"><span class="stat-label">Paid</span><span class="stat-value">{{ formatNumber(data.refunds?.paid) }}</span></div>
              <div class="stat danger"><span class="stat-label">Rejected</span><span class="stat-value">{{ formatNumber(data.refunds?.rejected) }}</span></div>
              <div class="stat"><span class="stat-label">Paid Amount</span><span class="stat-value">{{ rupee(data.refunds?.paid_amount) }}</span></div>
            </div>
          </div>

          <div class="chart-card">
            <h3>Reversals</h3>
            <div class="workflow-stats">
              <div class="stat"><span class="stat-label">Total</span><span class="stat-value">{{ formatNumber(data.reversals?.total) }}</span></div>
              <div class="stat warn"><span class="stat-label">Pending</span><span class="stat-value">{{ formatNumber(data.reversals?.pending) }}</span></div>
              <div class="stat info"><span class="stat-label">Approved</span><span class="stat-value">{{ formatNumber(data.reversals?.approved) }}</span></div>
              <div class="stat success"><span class="stat-label">Executed</span><span class="stat-value">{{ formatNumber(data.reversals?.executed) }}</span></div>
              <div class="stat danger"><span class="stat-label">Rejected</span><span class="stat-value">{{ formatNumber(data.reversals?.rejected) }}</span></div>
              <div class="stat"><span class="stat-label">Reversed Amount</span><span class="stat-value">{{ rupee(data.reversals?.reversed_amount) }}</span></div>
            </div>
          </div>

          <div class="chart-card">
            <h3>Cash Drawers</h3>
            <div class="workflow-stats">
              <div class="stat warn"><span class="stat-label">Open</span><span class="stat-value">{{ formatNumber(data.cash_drawers?.open_drawers) }}</span></div>
              <div class="stat"><span class="stat-label">Closed</span><span class="stat-value">{{ formatNumber(data.cash_drawers?.closed_drawers) }}</span></div>
              <div class="stat"><span class="stat-label">Opening Total</span><span class="stat-value">{{ rupee(data.cash_drawers?.total_opening) }}</span></div>
              <div class="stat"><span class="stat-label">Expected Closing</span><span class="stat-value">{{ rupee(data.cash_drawers?.total_expected_closing) }}</span></div>
              <div class="stat"><span class="stat-label">Actual Closing</span><span class="stat-value">{{ rupee(data.cash_drawers?.total_actual_closing) }}</span></div>
              <div class="stat" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'success' : 'danger'">
                <span class="stat-label">Difference</span>
                <span class="stat-value">{{ rupee(data.cash_drawers?.total_difference) }}</span>
              </div>
            </div>
          </div>
        </section>
      </div>

      <!-- Monthly Trends Tab -->
      <div v-if="activeTab === 'monthly'" class="tab-content">
        <section class="report-section">
          <h2>Monthly Collections (Last 12 Months)</h2>
          <DataTable :value="data.monthly_collections" responsive-layout="scroll" class="erp-table">
            <Column field="month" header="Month" :sortable="true">
              <template #body="{ data }">{{ data.month }}</template>
            </Column>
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
        </section>
      </div>

      <!-- By Batch/Trade Tab -->
      <div v-if="activeTab === 'batch'" class="tab-content">
        <section class="report-section">
          <h2>Outstanding by Batch / Trade</h2>
          <DataTable :value="data.by_batch" responsive-layout="scroll" class="erp-table" sort-field="outstanding" :sort-order="-1">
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
        </section>
      </div>

      <!-- Aging Analysis Tab -->
      <div v-if="activeTab === 'aging'" class="tab-content">
        <section class="report-section">
          <h2>Aging Analysis (Open Accounts)</h2>
          <div class="aging-cards">
            <article class="aging-card danger" v-if="Number(data.aging?.no_due_date) > 0">
              <div class="aging-icon"><i class="pi pi-exclamation-triangle"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.no_due_date) }}</div>
                <div class="aging-label">No Due Date Set</div>
              </div>
            </article>
            <article class="aging-card danger" v-if="Number(data.aging?.overdue) > 0">
              <div class="aging-icon"><i class="pi pi-calendar-times"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.overdue) }}</div>
                <div class="aging-label">Overdue</div>
              </div>
            </article>
            <article class="aging-card warn" v-if="Number(data.aging?.due_today) > 0">
              <div class="aging-icon"><i class="pi pi-calendar-day"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.due_today) }}</div>
                <div class="aging-label">Due Today</div>
              </div>
            </article>
            <article class="aging-card warn" v-if="Number(data.aging?.due_this_week) > 0">
              <div class="aging-icon"><i class="pi pi-calendar"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.due_this_week) }}</div>
                <div class="aging-label">Due This Week</div>
              </div>
            </article>
            <article class="aging-card info" v-if="Number(data.aging?.due_this_month) > 0">
              <div class="aging-icon"><i class="pi pi-calendar-plus"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.due_this_month) }}</div>
                <div class="aging-label">Due This Month</div>
              </div>
            </article>
            <article class="aging-card success" v-if="Number(data.aging?.due_later) > 0">
              <div class="aging-icon"><i class="pi pi-calendar-check"></i></div>
              <div class="aging-content">
                <div class="aging-value">{{ formatNumber(data.aging.due_later) }}</div>
                <div class="aging-label">Due Later</div>
              </div>
            </article>
          </div>
          <p class="aging-note"><i class="pi pi-info-circle"></i> Based on <code>next_due_date</code> of open fee accounts with outstanding debit balance.</p>
        </section>
      </div>

      <!-- Fee Heads Tab -->
      <div v-if="activeTab === 'heads'" class="tab-content">
        <section class="report-section">
          <h2>Fee Head Breakdown</h2>
          <DataTable :value="data.fee_heads" responsive-layout="scroll" class="erp-table" sort-field="charged_total" :sort-order="-1">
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
            <Column field="charged_total" header="Outstanding" :sortable="true">
              <template #body="{ data }">
                const outstanding = Number(data.charged_total) - Number(data.paid_total) - Number(data.waived_total) + Number(data.adjusted_total)
                <span :class="outstanding > 0 ? 'text-red-500 font-semibold' : ''">{{ rupee(outstanding) }}</span>
              </template>
            </Column>
          </DataTable>
        </section>
      </div>

      <!-- Workflows Tab -->
      <div v-if="activeTab === 'workflows'" class="tab-content">
        <section class="report-section two-col">
          <div class="chart-card">
            <h3>Waivers</h3>
            <div class="workflow-detail">
              <div class="detail-row"><span>Total Requests</span><strong>{{ formatNumber(data.waivers?.total) }}</strong></div>
              <div class="detail-row warn"><span>Pending Review</span><strong>{{ formatNumber(data.waivers?.pending) }}</strong></div>
              <div class="detail-row success"><span>Approved</span><strong>{{ formatNumber(data.waivers?.approved) }}</strong></div>
              <div class="detail-row danger"><span>Rejected</span><strong>{{ formatNumber(data.waivers?.rejected) }}</strong></div>
              <div class="detail-row"><span>Approved Amount</span><strong>{{ rupee(data.waivers?.approved_amount) }}</strong></div>
            </div>
            <RouterLink :to="prefix + '/fees?tab=waivers'" class="card-footer">Manage waivers →</RouterLink>
          </div>

          <div class="chart-card">
            <h3>Refunds</h3>
            <div class="workflow-detail">
              <div class="detail-row"><span>Total Requests</span><strong>{{ formatNumber(data.refunds?.total) }}</strong></div>
              <div class="detail-row warn"><span>Pending Review</span><strong>{{ formatNumber(data.refunds?.pending) }}</strong></div>
              <div class="detail-row info"><span>Approved</span><strong>{{ formatNumber(data.refunds?.approved) }}</strong></div>
              <div class="detail-row success"><span>Paid</span><strong>{{ formatNumber(data.refunds?.paid) }}</strong></div>
              <div class="detail-row danger"><span>Rejected</span><strong>{{ formatNumber(data.refunds?.rejected) }}</strong></div>
              <div class="detail-row"><span>Paid Amount</span><strong>{{ rupee(data.refunds?.paid_amount) }}</strong></div>
            </div>
            <RouterLink :to="prefix + '/fees?tab=refunds'" class="card-footer">Manage refunds →</RouterLink>
          </div>

          <div class="chart-card">
            <h3>Reversals</h3>
            <div class="workflow-detail">
              <div class="detail-row"><span>Total Requests</span><strong>{{ formatNumber(data.reversals?.total) }}</strong></div>
              <div class="detail-row warn"><span>Pending Review</span><strong>{{ formatNumber(data.reversals?.pending) }}</strong></div>
              <div class="detail-row info"><span>Approved</span><strong>{{ formatNumber(data.reversals?.approved) }}</strong></div>
              <div class="detail-row success"><span>Executed</span><strong>{{ formatNumber(data.reversals?.executed) }}</strong></div>
              <div class="detail-row danger"><span>Rejected</span><strong>{{ formatNumber(data.reversals?.rejected) }}</strong></div>
              <div class="detail-row"><span>Reversed Amount</span><strong>{{ rupee(data.reversals?.reversed_amount) }}</strong></div>
            </div>
            <RouterLink :to="prefix + '/fees?tab=reversals'" class="card-footer">Manage reversals →</RouterLink>
          </div>

          <div class="chart-card">
            <h3>Adjustments</h3>
            <div class="workflow-detail">
              <div class="detail-row"><span>View adjustment requests in Fee Management</span></div>
            </div>
            <RouterLink :to="prefix + '/fees?tab=adjustments'" class="card-footer">Manage adjustments →</RouterLink>
          </div>
        </section>
      </div>

      <!-- Cash Drawers Tab -->
      <div v-if="activeTab === 'drawers'" class="tab-content">
        <section class="report-section">
          <h2>Cash Drawer Summary</h2>
          <div class="drawer-summary-grid">
            <article class="summary-card warn"><div class="summary-value">{{ formatNumber(data.cash_drawers?.open_drawers) }}</div><div class="summary-label">Open Drawers</div></article>
            <article class="summary-card"><div class="summary-value">{{ formatNumber(data.cash_drawers?.closed_drawers) }}</div><div class="summary-label">Closed Drawers</div></article>
            <article class="summary-card"><div class="summary-value">{{ rupee(data.cash_drawers?.total_opening) }}</div><div class="summary-label">Total Opening</div></article>
            <article class="summary-card"><div class="summary-value">{{ rupee(data.cash_drawers?.total_expected_closing) }}</div><div class="summary-label">Expected Closing</div></article>
            <article class="summary-card"><div class="summary-value">{{ rupee(data.cash_drawers?.total_actual_closing) }}</div><div class="summary-label">Actual Closing</div></article>
            <article class="summary-card" :class="Number(data.cash_drawers?.total_difference) >= 0 ? 'success' : 'danger'"><div class="summary-value">{{ rupee(data.cash_drawers?.total_difference) }}</div><div class="summary-label">Total Difference</div></article>
          </div>
          <RouterLink :to="prefix + '/fees?tab=cash'" class="card-footer" style="margin-top:1rem;display:inline-block;">View drawer sessions →</RouterLink>
        </section>
      </div>
    </div>
  </div>
</template>

<style scoped>
.fee-report-page .report-tabs { display: flex; gap: 0.5rem; flex-wrap: wrap; margin-bottom: 1.5rem; padding-bottom: 0.5rem; border-bottom: 1px solid var(--surface-200); }
.fee-report-page .tab-btn { display: inline-flex; align-items: center; gap: 0.5rem; padding: 0.75rem 1rem; border: none; background: var(--surface-ground); border-radius: var(--border-radius); font-size: 0.875rem; font-weight: 500; color: var(--text-color-secondary); cursor: pointer; transition: all 0.2s; border-bottom: 3px solid transparent; }
.fee-report-page .tab-btn:hover { color: var(--text-color); background: var(--surface-100); }
.fee-report-page .tab-btn.active { color: var(--primary-color); border-bottom-color: var(--primary-color); background: var(--surface-0); }
.fee-report-page .tab-content { animation: fadeIn 0.2s ease; }
@keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: none; } }

.fee-report-page .report-section { background: var(--surface-ground); border-radius: var(--border-radius); padding: 1.5rem; margin-bottom: 1.5rem; box-shadow: var(--shadow-1); }
.fee-report-page .report-section h2 { margin: 0 0 1rem; font-size: 1.25rem; color: var(--text-color); }
.fee-report-page .report-section.two-col { display: grid; grid-template-columns: repeat(auto-fit, minmax(350px, 1fr)); gap: 1.5rem; }

/* Metrics Grid */
.fee-report-page .metrics-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; }
.fee-report-page .metric-card { display: flex; align-items: center; gap: 1rem; padding: 1.25rem; background: var(--surface-card); border-radius: var(--border-radius); border-left: 4px solid; transition: transform 0.2s, box-shadow 0.2s; }
.fee-report-page .metric-card:hover { transform: translateY(-2px); box-shadow: var(--shadow-2); }
.fee-report-page .metric-primary { border-color: var(--primary-color); }
.fee-report-page .metric-success { border-color: var(--green-500); }
.fee-report-page .metric-info { border-color: var(--cyan-500); }
.fee-report-page .metric-warn { border-color: var(--orange-500); }
.fee-report-page .metric-danger { border-color: var(--red-500); }
.fee-report-page .metric-secondary { border-color: var(--surface-400); }
.fee-report-page .metric-icon { width: 48px; height: 48px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; color: #fff; background: var(--primary-color); }
.fee-report-page .metric-success .metric-icon { background: var(--green-500); }
.fee-report-page .metric-info .metric-icon { background: var(--cyan-500); }
.fee-report-page .metric-warn .metric-icon { background: var(--orange-500); }
.fee-report-page .metric-danger .metric-icon { background: var(--red-500); }
.fee-report-page .metric-secondary .metric-icon { background: var(--surface-400); }
.fee-report-page .metric-value { font-size: 1.75rem; font-weight: 700; line-height: 1.2; color: var(--text-color); }
.fee-report-page .metric-label { font-size: 0.875rem; color: var(--text-color-secondary); margin-top: 0.25rem; }

/* Workflow Stats */
.fee-report-page .workflow-stats { display: grid; grid-template-columns: repeat(2, 1fr); gap: 0.75rem; }
.fee-report-page .stat { background: var(--surface-card); border-radius: var(--border-radius); padding: 1rem; text-align: center; }
.fee-report-page .stat.warn { border-top: 3px solid var(--orange-500); }
.fee-report-page .stat.success { border-top: 3px solid var(--green-500); }
.fee-report-page .stat.danger { border-top: 3px solid var(--red-500); }
.fee-report-page .stat.info { border-top: 3px solid var(--cyan-500); }
.fee-report-page .stat-label { display: block; font-size: 0.8125rem; color: var(--text-color-secondary); margin-bottom: 0.25rem; }
.fee-report-page .stat-value { font-size: 1.5rem; font-weight: 700; color: var(--text-color); }

/* Chart Card */
.fee-report-page .chart-card { background: var(--surface-card); border-radius: var(--border-radius); padding: 1.5rem; }
.fee-report-page .chart-card h3 { margin: 0 0 1rem; font-size: 1rem; color: var(--text-color); }
.fee-report-page .card-footer { display: inline-block; margin-top: 1rem; font-size: 0.875rem; color: var(--primary-color); }

/* Workflow Detail */
.fee-report-page .workflow-detail { display: flex; flex-direction: column; gap: 0.75rem; }
.fee-report-page .detail-row { display: flex; justify-content: space-between; padding: 0.5rem 0; border-bottom: 1px solid var(--surface-200); }
.fee-report-page .detail-row.warn { color: var(--orange-500); }
.fee-report-page .detail-row.success { color: var(--green-500); }
.fee-report-page .detail-row.danger { color: var(--red-500); }
.fee-report-page .detail-row.info { color: var(--cyan-500); }

/* Aging Cards */
.fee-report-page .aging-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; margin-bottom: 1rem; }
.fee-report-page .aging-card { display: flex; flex-direction: column; align-items: center; padding: 1.5rem; background: var(--surface-card); border-radius: var(--border-radius); border-top: 4px solid; text-align: center; }
.fee-report-page .aging-card.danger { border-color: var(--red-500); }
.fee-report-page .aging-card.warn { border-color: var(--orange-500); }
.fee-report-page .aging-card.info { border-color: var(--cyan-500); }
.fee-report-page .aging-card.success { border-color: var(--green-500); }
.fee-report-page .aging-icon { width: 56px; height: 56px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.75rem; color: #fff; margin-bottom: 0.75rem; background: var(--primary-color); }
.fee-report-page .aging-card.danger .aging-icon { background: var(--red-500); }
.fee-report-page .aging-card.warn .aging-icon { background: var(--orange-500); }
.fee-report-page .aging-card.info .aging-icon { background: var(--cyan-500); }
.fee-report-page .aging-card.success .aging-icon { background: var(--green-500); }
.fee-report-page .aging-value { font-size: 2rem; font-weight: 700; color: var(--text-color); line-height: 1; }
.fee-report-page .aging-label { font-size: 0.875rem; color: var(--text-color-secondary); }
.fee-report-page .aging-note { font-size: 0.8125rem; color: var(--text-color-secondary); background: var(--surface-100); border-radius: var(--border-radius); padding: 0.75rem; }
.fee-report-page .aging-note code { background: var(--surface-200); padding: 0.125rem 0.375rem; border-radius: 4px; font-size: 0.75rem; }

/* Drawer Summary */
.fee-report-page .drawer-summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 1rem; }
.fee-report-page .summary-card { background: var(--surface-card); border-radius: var(--border-radius); padding: 1.5rem; text-align: center; border-top: 4px solid var(--primary-color); }
.fee-report-page .summary-card.warn { border-color: var(--orange-500); }
.fee-report-page .summary-card.success { border-color: var(--green-500); }
.fee-report-page .summary-card.danger { border-color: var(--red-500); }
.fee-report-page .summary-value { font-size: 1.75rem; font-weight: 700; color: var(--text-color); margin-bottom: 0.5rem; }
.fee-report-page .summary-label { font-size: 0.875rem; color: var(--text-color-secondary); }

/* Responsive */
@media (max-width: 768px) {
  .fee-report-page .report-section.two-col { grid-template-columns: 1fr; }
  .fee-report-page .metrics-grid { grid-template-columns: repeat(2, 1fr); }
  .fee-report-page .workflow-stats { grid-template-columns: repeat(2, 1fr); }
  .fee-report-page .aging-cards { grid-template-columns: repeat(2, 1fr); }
  .fee-report-page .drawer-summary-grid { grid-template-columns: repeat(2, 1fr); }
}
</style>