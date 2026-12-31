import { rupee } from './datetime'
import { codeLabel } from './labels'
import { dayOf, details, esc, openPrintTab, page } from './printPage'

/**
 * Printable fee receipt. The ERP receipt number is authoritative; the printed receipt-book number is an optional
 * cross-reference. @param {object} r a fee_receipts / payment row @param {object} institute the active institute
 */
export function feeReceiptHtml(r, institute, printedBy) {
  const isVoid = String(r.receipt_status ?? r.status).toUpperCase() === 'VOID'
  const amount = r.received_amount ?? r.amount
  return page(isVoid ? 'Fee Receipt (VOID)' : 'Fee Receipt', '', institute, printedBy, `
  ${isVoid ? `<div class="void-mark">VOID. This receipt is cancelled.${r.void_reason ? ` Reason: ${esc(r.void_reason)}` : ''}</div>` : ''}
  ${details([['Receipt number', r.receipt_number], ['Receipt book no.', r.receipt_book_number], ['Payment number', r.payment_number], ['Date', dayOf(r.issued_at || r.payment_date)],
    ['Trainee', r.full_name], ['Application number', r.application_number], ['Trade', r.trade_name], ['Issued by', r.issued_by],
    ['Payment method', codeLabel(r.payment_method)], ['Payment reference', r.payment_reference || r.reference_number]])}
  ${r.fee_items?.length ? `<h2>${isVoid ? 'Fee cancelled' : 'Fee received'}</h2><table><thead><tr><th>Fee head</th><th class="n">Amount</th></tr></thead><tbody>${r.fee_items.map(item =>
    `<tr><td>${esc(item.head_name)}</td><td class="n">${esc(rupee(item.amount))}</td></tr>`).join('')}<tr class="total"><td>Total</td><td class="n">${esc(rupee(amount))}</td></tr></tbody></table>` : ''}
  <p class="amount">${isVoid ? 'Amount cancelled' : 'Received'}: ${esc(rupee(amount))}<small>${esc(rupeesInWords(amount))}</small></p>
  ${r.payment_method === 'CHEQUE' && !isVoid ? '<p>Subject to realisation of the cheque.</p>' : ''}
  <div class="sign"><div>Trainee</div><div>Authorised signatory</div></div>`)
}

const ONES = ['', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen']
const TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety']

function numberInWords(n) {
  if (n < 20) return ONES[n]
  if (n < 100) return [TENS[Math.floor(n / 10)], ONES[n % 10]].filter(Boolean).join('-')
  for (const [size, name] of [[10000000, 'crore'], [100000, 'lakh'], [1000, 'thousand'], [100, 'hundred']]) {
    if (n >= size) return [numberInWords(Math.floor(n / size)), name, numberInWords(n % size)].filter(Boolean).join(' ')
  }
}

/** Indian wording of an amount: 100050.5 -> "Rupees one lakh fifty and fifty paise only". */
export function rupeesInWords(value) {
  const total = Math.round(Number(value) * 100)
  if (!Number.isFinite(total) || total < 0) return ''
  const paise = total % 100
  return `Rupees ${numberInWords(Math.floor(total / 100)) || 'zero'}${paise ? ` and ${numberInWords(paise)} paise` : ''} only`
}

/** Opens the printable receipt in a new tab and starts printing; returns false when the browser blocked the tab. */
export const printFeeReceipt = (...values) => openPrintTab(feeReceiptHtml(...values))
