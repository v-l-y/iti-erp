<script setup>
// Entry rows for batch payments, waivers and refunds. The trainee is chosen by name; the account number, the split
// over charges and the final checks belong to the server.
import { computed, onMounted, ref } from 'vue'
import DateField from './DateField.vue'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { codeLabel } from '../lib/labels'
import { formatIst, rupee, waiverWaiting } from '../lib/datetime'
import { concessionLabel, percentError, percentText, waiverCovers, waiverKinds, waiverScopes, waiverTerms, waiverYears } from '../lib/waivers'

const props = defineProps({
  kind: { type: String, required: true }, // payment, waiver or refund
  disabled: Boolean,
  process: { type: Function, required: true }, // (operationId) => processes the queued rows and shows the result
})

const options = {
  payment: { title: 'Batch payments', noun: 'payment', add: 'Add payment', submit: 'Post', methods: ['CASH', 'UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE', 'OTHER'],
    intro: 'Choose each trainee, enter the amount, then check the list before posting. Each payment settles the oldest charge first and gets its own receipt.' },
  waiver: { title: 'Batch waiver requests', noun: 'waiver request', add: 'Add waiver', submit: 'Send', methods: null,
    intro: 'Choose each trainee and how the waiver is given: an amount, a percent or a concession of the institute. The Principal approves every request under Fees.' },
  refund: { title: 'Batch refund requests', noun: 'refund request', add: 'Add refund', submit: 'Send', methods: ['CASH', 'UPI', 'BANK_TRANSFER', 'OTHER'],
    intro: 'Choose each trainee who has paid more than the fee. The Principal approves every request under Fees.' },
}
const config = computed(() => options[props.kind])
const methods = computed(() => (config.value.methods || []).map(value => ({ value, label: codeLabel(value) })))

let nextKey = 0
const newRow = () => ({ key: ++nextKey, account: null, choices: [], amount: null, method: 'CASH', reference: '', paidOn: '', book: '', due: '', dueReason: '', reason: '',
  waiver_by: 'AMOUNT', percent: null, fee_concession_id: null, charge_scope: 'ALL', course_year: 'ALL', rupees: null })
const rows = ref([newRow()])
const error = ref('')
const showMissing = ref(false)
const reviewing = ref(false)
const sending = ref(false)
const checking = ref(false)

const indiaToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())
const cents = value => Math.round(Number(value || 0) * 100)
// Requests already waiting use up their part of the balance (waiver) or of the credit (refund).
const waiting = account => props.kind === 'payment' ? 0 : cents(props.kind === 'refund' ? account?.pending_refund : account?.pending_waiver)
// What can still be paid or waived, or (for a refund) the credit that can be returned.
const available = account => Math.max(0, (props.kind === 'refund' ? -1 : 1) * cents(account?.balance) - waiting(account))
const balanceText = account => `${props.kind === 'refund' ? 'credit' : 'balance'} ${rupee(available(account) / 100)}`
const waitingText = account => waiting(account) ? `after ${props.kind}s of ${rupee(waiting(account) / 100)} already waiting` : ''
// A waiver by percent or concession: the server works out its rupees when the list is checked.
const byAmount = row => props.kind !== 'waiver' || row.waiver_by === 'AMOUNT'
const enteredCents = row => byAmount(row) ? cents(row.amount) : 0
const usedBefore = (row, index) => rows.value.slice(0, index).filter(other => other.account?.id === row.account?.id).reduce((sum, other) => sum + enteredCents(other), 0)
const needsReference = row => props.kind === 'payment' && ['UPI', 'BANK_TRANSFER', 'CARD', 'CHEQUE'].includes(row.method)
const left = (row, index) => available(row.account) - usedBefore(row, index) - enteredCents(row)
const needsDue = (row, index) => props.kind === 'payment' && Boolean(row.account) && cents(row.amount) > 0 && left(row, index) > cents(row.account.later_year_fee) && !row.account.next_due_date
  && !rows.value.slice(0, index).some(other => other.account?.id === row.account.id && other.due)

function problems(row, index) {
  const list = {}
  if (!row.account) list.account = 'Choose the trainee.'
  if (!byAmount(row)) {
    if (row.waiver_by === 'PERCENT') list.percent = row.percent === null ? 'Enter the percent.' : percentError(row.percent)
    else if (!row.fee_concession_id) list.concession = 'Choose the concession.'
    if (!list.percent) delete list.percent
  } else if (cents(row.amount) < 1) list.amount = 'Enter the amount.'
  else if (row.account && left(row, index) < 0) list.amount = `More than the ${balanceText(row.account)}${usedBefore(row, index) ? ' together with the rows above' : ''}.`
  if (needsReference(row) && !row.reference.trim()) list.reference = 'Enter the transaction or cheque number.'
  const same = props.kind === 'payment' && row.method !== 'CASH' && row.reference.trim()
    ? rows.value.slice(0, index).findIndex(other => other.method === row.method && other.reference.trim().toLowerCase() === row.reference.trim().toLowerCase()) : -1
  if (same >= 0) list.reference = `Payment ${same + 1} already has this number.`
  if (props.kind === 'payment' && row.paidOn > indiaToday()) list.paidOn = 'The payment date cannot be in the future.'
  if (needsDue(row, index) && !row.due) list.due = 'Enter the next due date for the remaining balance.'
  if (props.kind !== 'payment' && !row.reason.trim()) list.reason = 'Enter the reason.'
  return list
}
const rowProblems = computed(() => rows.value.map(problems))
const rowRupees = row => props.kind === 'waiver' && reviewing.value ? Number(row.rupees) : enteredCents(row) / 100
const total = computed(() => rows.value.reduce((sum, row) => sum + cents(rowRupees(row)), 0) / 100)
const notCounted = computed(() => rows.value.some(row => !byAmount(row)) ? ' · percent and concession are worked out in the next step' : '')
const countText = computed(() => `${rows.value.length} ${config.value.noun}${rows.value.length === 1 ? '' : 's'}`)

// Only the Principal moves a due date that is already recorded.
const dueFixed = row => Boolean(row.account?.next_due_date) && !can('fees.sensitive')
// The fee of a course year that has not started needs no due date from staff: the server sets the start of that year.
async function accountChosen(row) {
  const account = row.account
  row.due = ''
  if (props.kind !== 'payment' || !account) return
  try {
    const detail = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-accounts/${account.id}`)
    if (row.account?.id === account.id) row.account = { ...row.account, later_year_fee: detail.data?.account?.later_year_fee }
  } catch { /* Without it the form asks for a date, and the server still decides. */ }
}

const concessions = ref([])
const concessionsError = ref('')
async function loadConcessions() {
  concessionsError.value = ''
  try {
    const result = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-concessions`)
    concessions.value = (result.data || []).filter(item => item.status === 'ACTIVE').map(item => ({ ...item, label: concessionLabel(item) }))
  } catch (cause) {
    concessionsError.value = cause.message
  }
}
onMounted(() => { if (props.kind === 'waiver' && session.activeInstitute?.id) loadConcessions() })
const givenOn = row => row.waiver_by === 'CONCESSION'
  ? concessions.value.find(item => item.id === row.fee_concession_id)?.label : `${row.waiver_by === 'PERCENT' ? `${percentText(row.percent)} of ` : ''}${row.waiver_by === 'PERCENT' ? waiverCovers(row).toLowerCase() : waiverCovers(row)}`

const timers = new Map()
const versions = new Map()
async function search(row, query = '') {
  if (!session.activeInstitute?.id) return
  const version = (versions.get(row.key) || 0) + 1
  versions.set(row.key, version)
  row.searching = true
  row.failed = false
  try {
    const status = props.kind === 'refund' ? '&balance=CREDIT' : '&balance=DUE&account_status=OPEN'
    const result = await apiGet(`/api/institutes/${session.activeInstitute.id}/fee-accounts?limit=20&offset=0&q=${encodeURIComponent(query.trim())}${status}`)
    if (versions.get(row.key) !== version) return
    const found = (result.data || []).map(account => ({ ...account, label: `${account.full_name} · ${account.application_number || account.batch_code} · ${balanceText(account)}`,
      searchText: [account.mobile_number, account.state_registration_number, account.batch_code, account.id].filter(Boolean).join(' ') }))
    row.choices = row.account && !found.some(account => account.id === row.account.id) ? [row.account, ...found] : found
  } catch (cause) {
    if (versions.get(row.key) !== version) return
    row.failed = true
    error.value = cause.message
  } finally {
    if (versions.get(row.key) === version) row.searching = false
  }
}
function noChoice(row, text) {
  return row.searching ? 'Loading…' : row.failed ? 'The trainees could not be loaded.' : text
}
function searchSoon(row, query) {
  clearTimeout(timers.get(row.key))
  timers.set(row.key, setTimeout(() => search(row, query), 250))
}

async function review() {
  error.value = ''
  showMissing.value = true
  if (rowProblems.value.some(list => Object.keys(list).length)) {
    error.value = 'Some rows are incomplete. Correct the marked fields.'
    return
  }
  if (props.kind === 'waiver') {
    checking.value = true
    try {
      const list = [...rows.value]
      const checked = await apiMutate(`/api/institutes/${session.activeInstitute.id}/bulk/waiver-refund`, { type: 'waiver', check: true, requests: list.map(payload) })
      list.forEach((row, index) => { row.rupees = checked.data.amounts[index] })
    } catch (cause) {
      error.value = cause.message
      return
    } finally {
      checking.value = false
    }
  }
  reviewing.value = true
}

function payload(row) {
  if (props.kind === 'waiver') return { student_fee_account_id: Number(row.account.id), ...waiverTerms(row), reason: row.reason.trim() }
  const common = { student_fee_account_id: Number(row.account.id), amount: (cents(row.amount) / 100).toFixed(2) }
  if (props.kind === 'refund') return { ...common, refund_method: row.method, reference_number: row.reference.trim(), reason: row.reason.trim() }
  return { ...common, payment_method: row.method, payment_date: row.paidOn || null, reference_number: row.reference.trim(), receipt_book_number: row.book.trim(), next_due_date: row.due, due_reason: row.dueReason.trim() }
}
async function submit() {
  if (props.disabled || sending.value) return
  sending.value = true
  error.value = ''
  try {
    const base = `/api/institutes/${session.activeInstitute.id}/bulk`
    const list = rows.value.map(payload)
    const queued = props.kind === 'payment'
      ? await apiMutate(`${base}/payments`, { payments: list })
      : await apiMutate(`${base}/waiver-refund`, { type: props.kind, requests: list })
    // Saved on the server from here on: clear the rows so the same list cannot be sent twice.
    rows.value = [newRow()]
    showMissing.value = false
    reviewing.value = false
    await props.process(queued.id)
  } catch (cause) {
    reviewing.value = false
    error.value = cause.code === 'NETWORK_ERROR'
      ? 'The server did not answer. Check Operation History before sending this list again: it may already be saved there.' : cause.message
  } finally {
    sending.value = false
  }
}
const fieldError = (index, name) => showMissing.value ? rowProblems.value[index][name] : ''
</script>

<template>
  <Card>
    <template #title>{{ config.title }}</template>
    <template #content>
      <p class="mt-0 text-color-secondary">{{ config.intro }}</p>
      <Message v-if="error" severity="error" class="error-notice mb-3" :closable="false" role="alert">{{ error }}</Message>
      <fieldset v-for="(row, index) in rows" :key="row.key" class="border-1 surface-border border-round p-3 mb-3 mx-0 min-w-0">
        <legend class="px-2 font-semibold">{{ codeLabel(kind.toUpperCase()) }} {{ index + 1 }}</legend>
        <div class="grid">
          <div class="col-12 xl:col-6 flex flex-column gap-2">
            <label :for="`bulk-trainee-${row.key}`">Trainee *</label>
            <Select v-model="row.account" :input-id="`bulk-trainee-${row.key}`" :options="row.choices" option-label="label" data-key="id" filter :filter-fields="['label', 'searchText']" auto-filter-focus
              :empty-message="noChoice(row, kind === 'refund' ? 'No trainee has credit to return' : 'No trainee has a fee balance')"
              placeholder="Type a name, application number or mobile" :invalid="Boolean(fieldError(index, 'account'))" :empty-filter-message="noChoice(row, kind === 'refund' ? 'No trainee with credit found' : 'No trainee with a balance found')" fluid @change="accountChosen(row)" @before-show="search(row)" @filter="event => searchSoon(row, event.value)" />
            <small v-if="fieldError(index, 'account')" class="text-red-700">{{ fieldError(index, 'account') }}</small>
            <small v-else-if="row.account" class="text-color-secondary">{{ row.account.batch_code }} · {{ balanceText(row.account) }}{{ waitingText(row.account) ? ` ${waitingText(row.account)}` : '' }}<template v-if="kind === 'payment'"> · due {{ formatIst(row.account.next_due_date) || 'date not set' }}</template></small>
            <small v-if="kind === 'payment' && waiverWaiting(row.account)" class="text-orange-700">{{ waiverWaiting(row.account) }}</small>
          </div>
          <div v-if="kind === 'waiver'" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :id="`bulk-by-label-${row.key}`">Waiver by *</label>
            <Select v-model="row.waiver_by" :aria-labelledby="`bulk-by-label-${row.key}`" :options="waiverKinds" option-label="label" option-value="value" fluid />
          </div>
          <div v-if="kind === 'waiver' && row.waiver_by === 'PERCENT'" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :for="`bulk-percent-${row.key}`">Percent (%) *</label>
            <InputNumber v-model="row.percent" :input-id="`bulk-percent-${row.key}`" :min="0" :max-fraction-digits="2" :invalid="Boolean(fieldError(index, 'percent'))" fluid />
            <small v-if="fieldError(index, 'percent')" class="text-red-700">{{ fieldError(index, 'percent') }}</small>
          </div>
          <div v-else-if="kind === 'waiver' && row.waiver_by === 'CONCESSION'" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :id="`bulk-concession-label-${row.key}`">Concession *</label>
            <Select v-model="row.fee_concession_id" :aria-labelledby="`bulk-concession-label-${row.key}`" :options="concessions" option-label="label" option-value="id"
              :empty-message="concessionsError || 'Add a concession under Fees, Concessions first'" :invalid="Boolean(fieldError(index, 'concession'))" fluid />
            <small v-if="fieldError(index, 'concession')" class="text-red-700">{{ fieldError(index, 'concession') }}</small>
          </div>
          <div v-else class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :for="`bulk-amount-${row.key}`">{{ kind === 'waiver' ? 'Waiver amount' : 'Amount' }} (₹) *</label>
            <InputNumber v-model="row.amount" :input-id="`bulk-amount-${row.key}`" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" :invalid="Boolean(fieldError(index, 'amount'))" fluid />
            <small v-if="fieldError(index, 'amount')" class="text-red-700">{{ fieldError(index, 'amount') }}</small>
          </div>
          <template v-if="kind === 'waiver' && row.waiver_by !== 'CONCESSION'">
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :id="`bulk-scope-label-${row.key}`">Given on *</label>
              <Select v-model="row.charge_scope" :aria-labelledby="`bulk-scope-label-${row.key}`" :options="waiverScopes" option-label="label" option-value="value" fluid />
              <small class="text-color-secondary">A waiver on the exam fees is paid by the institute.</small>
            </div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :id="`bulk-year-label-${row.key}`">Course year *</label>
              <Select v-model="row.course_year" :aria-labelledby="`bulk-year-label-${row.key}`" :options="waiverYears" option-label="label" option-value="value" fluid />
            </div>
          </template>
          <div v-if="config.methods" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :id="`bulk-method-label-${row.key}`">{{ kind === 'refund' ? 'Refund method' : 'Payment method' }} *</label>
            <Select v-model="row.method" :aria-labelledby="`bulk-method-label-${row.key}`" :options="methods" option-label="label" option-value="value" fluid />
          </div>
          <div v-if="config.methods && row.method !== 'CASH'" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
            <label :for="`bulk-reference-${row.key}`">Reference number{{ needsReference(row) ? ' *' : '' }}</label>
            <InputText :id="`bulk-reference-${row.key}`" v-model="row.reference" maxlength="100" placeholder="Transaction or cheque number" :invalid="Boolean(fieldError(index, 'reference'))" />
            <small v-if="fieldError(index, 'reference')" class="text-red-700">{{ fieldError(index, 'reference') }}</small>
          </div>
          <template v-if="kind === 'payment'">
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :for="`bulk-paid-on-${row.key}`">Payment date</label>
              <DateField v-model="row.paidOn" :input-id="`bulk-paid-on-${row.key}`" :invalid="Boolean(fieldError(index, 'paidOn'))" />
              <small v-if="fieldError(index, 'paidOn')" class="text-red-700">{{ fieldError(index, 'paidOn') }}</small>
              <small v-else class="text-color-secondary">Empty means today. For an older payment, enter the day it was received.</small>
            </div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :for="`bulk-book-${row.key}`">Receipt book no.</label>
              <InputText :id="`bulk-book-${row.key}`" v-model="row.book" maxlength="60" placeholder="Optional, from the printed book" />
            </div>
            <div class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :for="`bulk-due-${row.key}`">Next due date{{ needsDue(row, index) ? ' *' : '' }}</label>
              <InputText v-if="dueFixed(row)" :id="`bulk-due-${row.key}`" :model-value="formatIst(row.account.next_due_date)" readonly variant="filled" />
              <DateField v-else v-model="row.due" :input-id="`bulk-due-${row.key}`" :invalid="Boolean(fieldError(index, 'due'))" />
              <small v-if="fieldError(index, 'due')" class="text-red-700">{{ fieldError(index, 'due') }}</small>
              <small v-else class="text-color-secondary">{{ dueFixed(row) ? 'Only the Principal can change it.' : 'Only when some balance remains. Empty keeps the recorded date.' }}</small>
            </div>
            <div v-if="row.due" class="col-12 md:col-6 xl:col-3 flex flex-column gap-2">
              <label :for="`bulk-due-reason-${row.key}`">Reason for the due date</label>
              <InputText :id="`bulk-due-reason-${row.key}`" v-model="row.dueReason" maxlength="500" />
            </div>
          </template>
          <div v-else class="col-12 xl:col-6 flex flex-column gap-2">
            <label :for="`bulk-reason-${row.key}`">Reason *</label>
            <InputText :id="`bulk-reason-${row.key}`" v-model="row.reason" maxlength="400" :invalid="Boolean(fieldError(index, 'reason'))" />
            <small v-if="fieldError(index, 'reason')" class="text-red-700">{{ fieldError(index, 'reason') }}</small>
          </div>
        </div>
        <Button v-if="rows.length > 1" :label="`Remove ${config.noun} ${index + 1}`" icon="pi pi-trash" size="small" severity="danger" text type="button" @click="rows.splice(index, 1)" />
      </fieldset>
      <div class="flex flex-wrap align-items-center gap-2">
        <Button :label="config.add" icon="pi pi-plus" severity="secondary" type="button" @click="rows.push(newRow())" />
        <Button label="Check and continue" icon="pi pi-arrow-right" icon-pos="right" type="button" :loading="checking" :disabled="disabled" @click="review" />
        <span class="text-color-secondary">{{ countText }} · total {{ rupee(total) }}{{ notCounted }}</span>
      </div>
    </template>
  </Card>

  <Dialog v-model:visible="reviewing" :closable="!sending" :close-on-escape="!sending" :header="`Check ${countText}`" size="medium">
    <DataTable :value="rows" data-key="key" scroll-height="50vh" :paginator="false">
      <Column header="Trainee"><template #body="{ data }">{{ data.account?.full_name }}<div class="text-color-secondary text-sm">{{ data.account?.application_number }}</div></template></Column>
      <Column v-if="config.methods" header="Method"><template #body="{ data }">{{ codeLabel(data.method) }}<div v-if="data.method !== 'CASH'" class="text-color-secondary text-sm">{{ data.reference }}</div></template></Column>
      <Column v-if="kind === 'payment'" header="Payment Date"><template #body="{ data }">{{ formatIst(data.paidOn || indiaToday()) }}</template></Column>
      <Column v-if="kind === 'payment'" header="Receipt Book No."><template #body="{ data }">{{ data.book.trim() || '—' }}</template></Column>
      <Column v-if="kind === 'payment'" header="Next Due Date"><template #body="{ data }">{{ formatIst(data.due || data.account?.next_due_date) || '—' }}</template></Column>
      <Column v-if="kind === 'waiver'" header="Given on"><template #body="{ data }">{{ givenOn(data) }}</template></Column>
      <Column v-if="kind !== 'payment'" header="Reason"><template #body="{ data }">{{ data.reason }}</template></Column>
      <Column header="Amount"><template #body="{ data }">{{ rupee(rowRupees(data)) }}</template></Column>
    </DataTable>
    <p class="text-lg font-bold mb-0">Total {{ rupee(total) }}</p>
    <template #footer>
      <Button label="Back" severity="secondary" type="button" :disabled="sending" @click="reviewing = false" />
      <Button :label="`${config.submit} ${countText}`" icon="pi pi-check" type="button" :loading="sending" :disabled="disabled" @click="submit" />
    </template>
  </Dialog>
</template>
