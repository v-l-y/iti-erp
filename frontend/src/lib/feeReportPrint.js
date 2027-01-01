import { codeLabel, sessionLabel } from './labels.js'
import { CATEGORY_LABELS, sessionTable, structureSession } from './feeSessionTable.js'
import { rupee } from './datetime.js'
import { formatDetail } from './recordText.js'
import { dayOf, details, esc, now, openPrintTab, page, when } from './printPage.js'

const paise = value => Math.round(Number(value ?? 0) * 100)
const sum = (rows, key) => rows.reduce((total, row) => total + paise(row[key]), 0) / 100
const count = value => Number(value ?? 0).toLocaleString('en-IN')
const day = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''

// columns: [heading, cell(row), 'n' for a number column, total cell text]
function table(rows, columns, { empty = 'No records.', rowClass = () => '', className = '' } = {}) {
  if (!rows?.length) return `<p>${esc(empty)}</p>`
  const cells = (tag, value) => columns.map(column => `<${tag}${column[2] ? ' class="n"' : ''}>${value(column)}</${tag}>`).join('')
  const total = columns.some(column => column[3] !== undefined) ? `<tr class="total">${cells('td', column => esc(column[3] ?? ''))}</tr>` : ''
  return `<table class="${className}"><thead><tr>${cells('th', column => esc(column[0]))}</tr></thead><tbody>${rows.map(row =>
    `<tr class="${rowClass(row)}">${cells('td', column => column[1](row))}</tr>`).join('')}${total}</tbody></table>`
}
const money = (heading, key, rows) => [heading, row => esc(rupee(row[key])), 'n', rows ? rupee(sum(rows, key)) : undefined]
const number = (heading, key, rows) => [heading, row => esc(count(row[key])), 'n', rows ? count(rows.reduce((total, row) => total + Number(row[key] ?? 0), 0)) : undefined]
const plain = (heading, key, total) => [heading, row => esc(codeLabel(row[key], key) ?? ''), '', total]
const pairs = items => `<table class="keep">${items.reduce((lines, item, index) => {
  if (index % 2 === 0) lines.push([])
  lines.at(-1).push(`<th style="width:28%">${esc(item[0])}</th><td style="width:22%" class="n">${esc(item[1])}</td>`)
  return lines
}, []).map(line => `<tr>${line.join('')}${line.length < 2 ? '<th></th><td></td>' : ''}</tr>`).join('')}</table>`

/** The whole Fee Collection Report (every tab) as one A4 document. @param {object} d the fee-report response */
export function feeReportHtml(d, institute, printedBy, loadedAt = now()) {
  const overall = d.overall || {}, aging = d.aging || {}, drawers = d.cash_drawers || {}
  const months = d.monthly_collections || [], batches = d.by_batch || [], heads = d.fee_heads || [], receipts = d.recent_receipts || []
  const requests = [
    { name: 'Waivers', ...d.waivers, done: d.waivers?.approved, amount: d.waivers?.approved_amount, note: 'approved' },
    { name: 'Refunds', ...d.refunds, done: d.refunds?.paid, amount: d.refunds?.paid_amount, note: 'paid' },
    { name: 'Charge adjustments', ...d.adjustments, done: d.adjustments?.approved, amount: d.adjustments?.net_amount, note: 'approved' },
    { name: 'Payment reversals', ...d.reversals, done: d.reversals?.executed, amount: d.reversals?.reversed_amount, note: 'executed' },
  ]
  return page('Fee Report', `All trades, batches and trainees of the institute. Figures as of ${when(loadedAt)}`, institute, printedBy, `
  <h2>1. Summary</h2>${pairs([
    ['Fee accounts', count(overall.total_accounts)], ['Total outstanding', rupee(overall.total_outstanding)],
    ['Open accounts', count(overall.open_accounts)], ['Credit owed to trainees', rupee(overall.total_credit)],
    ['Closed accounts', count(overall.closed_accounts)], ['Trainees whose fee is not assigned', count(overall.fee_not_assigned)]])}
  <h2>2. Collection by month (last 12 months; reversed payments not counted)</h2>${table(months, [
    ['Month', row => esc(formatDetail('month', row.month)), '', 'Total'], number('Payments', 'payment_count', months), money('Cash', 'cash_amount', months), money('UPI', 'upi_amount', months),
    money('Bank', 'bank_amount', months), money('Card', 'card_amount', months), money('Cheque', 'cheque_amount', months), money('Other', 'other_amount', months), money('Collected', 'collected_amount', months)],
  { empty: 'No payment in the last 12 months.', className: 'small' })}
  <h2>3. Outstanding by batch</h2>${table(batches, [
    ['Trade', row => `${esc(row.trade_name)} (${esc(row.dgt_trade_code)})`, '', 'Total'], plain('Shift', 'shift_name'), plain('Unit', 'unit_number'), plain('Batch', 'batch_code'),
    number('Accounts', 'accounts', batches), number('Open', 'open_accounts', batches), money('Outstanding', 'outstanding', batches), money('Credit', 'credit_balance', batches)], { empty: 'No fee account yet.', className: 'small' })}
  <h2>4. Fee heads</h2>${table(heads, [
    ['Fee head', row => `${esc(row.head_name)} (${esc(row.head_code)})`, '', 'Total'], number('Charges', 'charge_count', heads), money('Charged', 'charged_total', heads), money('Paid', 'paid_total', heads),
    money('Waived', 'waived_total', heads), money('Adjusted', 'adjusted_total', heads), money('Outstanding', 'outstanding_total', heads)], { empty: 'No charge yet.' })}
  <p>Refunds are paid from an account's credit, not from a fee head, so this total can differ from the outstanding in the summary.</p>
  <h2>5. Open accounts by due date</h2>${pairs([
    ['Overdue', count(aging.overdue)], ['Due today', count(aging.due_today)], ['Due in the next 7 days', count(aging.due_this_week)],
    ['Due in 8 to 30 days', count(aging.due_this_month)], ['Due later', count(aging.due_later)], ['No due date set', count(aging.no_due_date)]])}
  <h2>6. Waivers, refunds, adjustments and reversals</h2>${table(requests, [plain('Type', 'name'), number('Requests', 'total'), number('Pending', 'pending'), number('Rejected', 'rejected'),
    ['Completed', row => `${esc(count(row.done))} ${esc(row.note)}`, 'n'], money('Amount', 'amount')])}
  <h2>7. Cash drawers</h2>${pairs([
    ['Open drawers', count(drawers.open_drawers)], ['Opening cash of open drawers', rupee(drawers.total_opening)],
    ['Closed drawers', count(drawers.closed_drawers)], ['Expected cash at closing', rupee(drawers.total_expected_closing)],
    ['Counted cash at closing', rupee(drawers.total_actual_closing)], ['Difference', rupee(drawers.total_difference)]])}
  <h2>8. Latest receipts (up to 20)</h2>${table(receipts, receiptColumns(receipts), { empty: 'No receipts yet.', rowClass: row => row.status === 'VOID' ? 'void' : '' })}
  <div class="sign"><div>Prepared by</div><div>Principal</div></div>`)
}

function receiptColumns(rows) {
  return [['Receipt', row => `${esc(row.receipt_number)}${row.status === 'VOID' ? ' <b>VOID</b>' : ''}`, '', 'Total without VOID'], plain('Book no.', 'receipt_book_number'), ['Date', row => esc(dayOf(row.issued_at))],
    ['Trainee', row => esc(row.full_name)], plain('Method', 'payment_method'), ['Amount', row => esc(rupee(row.received_amount)), 'n', rupee(sum(rows.filter(row => row.status !== 'VOID'), 'received_amount'))]]
}

/** One trainee's fee statement. @param {object} d the fee account detail response */
function feeStatementHtml(d, institute, printedBy) {
  const account = d.account, charges = d.charges || [], payments = d.payments || [], corrections = d.corrections || []
  const counted = payments.filter(row => row.status === 'POSTED')
  const amountOf = type => corrections.filter(row => row.entry_type === type).reduce((total, row) => total + paise(row.amount), 0)
  const balance = paise(account.balance)
  return page('Fee Statement', `Fee account: ${codeLabel(account.account_status)}`, institute, printedBy, `
  ${details([['Trainee', account.full_name], ['Application number', account.application_number], ['Trade', account.trade_name], ['Batch', account.batch_code],
    ['Mobile', account.mobile_number], ['Next due date', day(account.next_due_date) || 'Not set']])}
  <h2>Charges</h2>${table(charges, [['Date', row => esc(dayOf(row.charged_at)), '', 'Total'], ['Fee head', row => esc(row.head_name)], money('Amount', 'amount', charges), money('Refunded', 'refunded_amount', charges)], { empty: 'No charge yet.' })}
  <h2>Payments</h2>${table(payments, [['Date', row => esc(dayOf(row.payment_date)), '', 'Total without reversed'],
    ['Receipt', row => `${esc(row.receipt_number || '-')}${row.receipt_book_number ? ` / book ${esc(row.receipt_book_number)}` : ''}${row.status === 'POSTED' ? '' : ' <b>VOID</b>'}`],
    plain('Method', 'payment_method'), plain('Reference', 'reference_number'), ['Amount', row => esc(rupee(row.amount)), 'n', rupee(sum(counted, 'amount'))]],
  { empty: 'No payment yet.', rowClass: row => row.status === 'POSTED' ? '' : 'void' })}
  <h2>Waivers, adjustments, refunds and reversals</h2>${table(corrections, [['Date', row => esc(dayOf(row.decided_at))], ['Type', row => esc(CORRECTION[row.entry_type])], plain('Number', 'entry_number'),
    ['Reason', row => esc(row.reason)], money('Amount', 'amount')], { empty: 'None.' })}
  <h2>Balance</h2>${pairs([['Charges', rupee(sum(charges, 'amount'))], ['Payments (reversed not counted)', rupee(sum(counted, 'amount'))],
    ['Adjustments added', rupee(amountOf('DEBIT') / 100)], ['Adjustments reduced', rupee(amountOf('CREDIT') / 100)], ['Refunds paid', rupee(amountOf('REFUND') / 100)], ['Waivers', rupee(amountOf('WAIVER') / 100)]])}
  <p class="amount">${balance < 0 ? 'Credit to return to the trainee' : 'Balance to pay'}: ${esc(rupee(Math.abs(balance) / 100))}</p>
  <div class="sign"><div>Issued by: ${esc(printedBy || '')}</div><div>Authorised signatory</div></div>`)
}
const CORRECTION = { WAIVER: 'Waiver', DEBIT: 'Adjustment: charge added', CREDIT: 'Adjustment: charge reduced', REFUND: 'Refund paid', REVERSAL: 'Payment reversed' }

/** A trade's length as "2 years (24 months)"; a course that is not whole years only in months. */
const durationText = months => !months ? '-' : months % 12 ? `${months} months` : `${months / 12} year${months === 12 ? '' : 's'} (${months} months)`

/** A trade's fee for the session of a trainee's whole course, year by year, for the fee board that Bihar's DET asks private ITIs to show
    with the institute's name, the Principal's or Director's signature and the office phone (letter 2970, 24 October 2024). */
export function feeChartHtml(structure, institute, printedBy) {
  const chart = sessionTable(structure)
  const cells = amounts => amounts.map(amount => `<td class="n">${amount === null ? '-' : esc(rupee(amount))}</td>`).join('')
  const rows = chart.rows.map(row => `<tr><td>${esc(row.name)}${row.steps.map(step => `<br><small>${esc(step.label)}: ${esc(rupee(step.amount))}</small>`).join('')}</td>${cells(row.amounts)}</tr>`).join('')
  const startingSession = structure.session_year ? sessionLabel(Number(structure.session_year)) : ''
  const state = structure.status === 'DRAFT' ? 'DRAFT'
    : structure.status === 'INACTIVE' ? 'INACTIVE'
      : structure.not_yet_effective ? 'ACTIVE — NOT YET EFFECTIVE' : ''
  const trainingNote = startingSession
    ? `Training fee: DGT letter DGE&amp;T-19/19/2012-CD (Pt), 6 April 2022 — base rate with 5% annual escalation up to the starting academic session ${esc(startingSession)}. This fee structure applies that starting-session training rate to every course year.`
    : 'Training fee as per DGT letter DGE&amp;T-19/19/2012-CD (Pt), 6 April 2022.'
  return page(`Fee Structure, Course Session ${structureSession(structure)}`, state, institute, printedBy, `
  <table><tr><th style="width:20%">Trade</th><td colspan="3">${esc(chart.title)}</td></tr><tr>${[['Trade category', CATEGORY_LABELS[structure.trade_category] || '-'], ['Trade duration', durationText(Number(structure.duration_months))]]
    .map(([label, value]) => `<th style="width:20%">${esc(label)}</th><td style="width:30%">${esc(value)}</td>`).join('')}</tr></table>
  <table style="margin-top:8px"><thead><tr><th>Particulars</th>${chart.years.map(year => `<th class="n">${esc(year)}</th>`).join('')}</tr></thead><tbody>${rows}
  <tr class="total"><td>Total</td>${cells(chart.totals)}</tr></tbody></table>
  <p>Whole course: <strong>${esc(rupee(chart.course))}</strong></p>
  <p>${trainingNote}</p>
  <p>Exam fees are as DGT sets them from time to time.</p>
  <p>Office phone: <strong>${esc(institute?.contact_number || '____________________')}</strong></p>
  <div class="sign"><div>Date</div><div>Principal / Director</div></div>`)
}
export const ENTRY_TYPES = { PAYMENT: 'Payment', REVERSAL: 'Payment reversed', REFUND: 'Refund paid' }

/** The collection register of a period. @param {object} d the fee-collections response */
function collectionRegisterHtml(d, institute, printedBy) {
  const amount = row => row.entry_type === 'PAYMENT' ? row.amount : -row.amount
  return page('Fee Collection Register', `${day(d.date_from)} to ${day(d.date_to)}`, institute, printedBy, `
  ${table(d.entries, [['Date', row => esc(dayOf(row.entry_at)), '', 'Net'], ['Entry', row => `${esc(ENTRY_TYPES[row.entry_type])}<br>${esc(row.entry_number)}`], plain('Book no. / receipt', 'receipt_book_number'),
    ['Trainee', row => `${esc(row.full_name)}<br>${esc(row.application_number)}`], ['Fee', row => esc(row.heads || '-')], ['Method', row => `${esc(codeLabel(row.method))}<br>${esc(row.reference_number)}`],
    ['Amount', row => esc(rupee(amount(row))), 'n', rupee(d.totals.net)], plain('Recorded by', 'recorded_by')], { empty: 'No money was received or paid back in this period.', className: 'small' })}
  <h2>By payment method</h2>${table(d.methods, [['Method', row => esc(codeLabel(row.method)), '', 'Total'], money('Received', 'received', d.methods), money('Reversed', 'reversed', d.methods), money('Refunded', 'refunded', d.methods), money('Net', 'net', d.methods)])}
  <h2>Received by fee head</h2>${table(d.heads, [['Fee head', row => esc(row.head_name), '', 'Total'], money('Received', 'received', d.heads)])}
  <div class="sign"><div>Prepared by</div><div>Principal</div></div>`)
}
export const printCollectionRegister = (...values) => openPrintTab(collectionRegisterHtml(...values))
export const printFeeChart = (...values) => openPrintTab(feeChartHtml(...values))
export const printFeeReport = (...values) => openPrintTab(feeReportHtml(...values))
export const printFeeStatement = (...values) => openPrintTab(feeStatementHtml(...values))
