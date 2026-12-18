import { formatIst, rupee } from './datetime'

export const esc = value => String(value ?? '')
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')

const methodLabel = value => String(value ?? '').replaceAll('_', ' ')

/**
 * Printable fee receipt. The ERP receipt number is authoritative; the printed receipt-book number is an optional
 * cross-reference. @param {object} r a fee_receipts / payment row @param {object} institute the active institute
 */
export function feeReceiptHtml(r, institute = {}) {
  const receiptStatus = String(r.receipt_status ?? r.status ?? 'ISSUED').toUpperCase()
  const isVoid = receiptStatus === 'VOID'
  const amount = r.received_amount ?? r.amount
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${isVoid ? 'VOID ' : ''}Fee receipt ${esc(r.receipt_number || r.id)}</title><style>
  body{font-family:system-ui,-apple-system,'Segoe UI',sans-serif;color:#111;margin:24px;font-size:13px${isVoid ? ';border:6px solid #b91c1c;padding:12px' : ''}}
  .head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:8px;margin-bottom:12px}
  .head h1{font-size:18px;margin:0}.head small{color:#555}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:6px 18px;margin:10px 0}
  .grid div{display:flex;justify-content:space-between;border-bottom:1px dotted #bbb;padding:3px 0}
  .grid span:first-child{color:#555}
  .amount{font-size:20px;font-weight:700;margin:12px 0}.amount small{display:block;font-size:13px;font-weight:400;margin-top:2px}
  table{width:100%;border-collapse:collapse;margin-top:8px}td,th{border:1px solid #999;padding:6px;text-align:left}
  .void-mark{border:6px solid #b91c1c;color:#b91c1c;font-size:52px;font-weight:900;letter-spacing:10px;text-align:center;padding:8px;margin:12px 0}
  .void-reason{border:2px solid #b91c1c;background:#fef2f2;color:#991b1b;padding:8px;margin:10px 0;font-weight:600}
  .foot{margin-top:28px;display:flex;justify-content:space-between;color:#555;font-size:12px}
  .sign{margin-top:48px;text-align:right}.sign div{border-top:1px solid #111;display:inline-block;padding-top:4px}
  </style></head><body>
  <div class="head"><div><h1>${esc(institute.official_name || 'Institute')}</h1><small>MIS code ${esc(institute.mis_code || '')}</small></div><div><strong>${isVoid ? 'VOID FEE RECEIPT' : 'FEE RECEIPT'}</strong><br><small>${esc(receiptStatus)}</small></div></div>
  ${isVoid ? '<div class="void-mark">VOID</div>' : ''}
  ${isVoid && r.void_reason ? `<div class="void-reason">Void reason: ${esc(r.void_reason)}</div>` : ''}
  <div class="grid">
    <div><span>Receipt number</span><strong>${esc(r.receipt_number || '—')}</strong></div>
    <div><span>Receipt book no.</span><strong>${esc(r.receipt_book_number || '—')}</strong></div>
    <div><span>Payment number</span><strong>${esc(r.payment_number || '—')}</strong></div>
    <div><span>Date</span><strong>${esc(formatIst(r.issued_at || r.payment_date) || '—')}</strong></div>
    <div><span>Student</span><strong>${esc(r.full_name || '—')}</strong></div>
    <div><span>Application number</span><strong>${esc(r.application_number || '—')}</strong></div>
    <div><span>Trade</span><strong>${esc(r.trade_name || '—')}</strong></div>
    <div><span>Method</span><strong>${esc(methodLabel(r.payment_method))}</strong></div>
    <div><span>Issued by</span><strong>${esc(r.issued_by || '—')}</strong></div>
  </div>
  ${r.fee_items?.length ? `<table><thead><tr><th>Fee head</th><th>Amount</th></tr></thead><tbody>${r.fee_items.map(item => `<tr><td>${esc(item.head_name)}</td><td>${esc(rupee(item.amount))}</td></tr>`).join('')}</tbody></table>` : ''}
  <div class="amount">Received: ${esc(rupee(amount))}<small>${esc(rupeesInWords(amount))}</small></div>
  <div class="grid"><div><span>Payment reference</span><strong>${esc(r.payment_reference || r.reference_number || '—')}</strong></div><div><span>ERP receipt status</span><strong>${esc(receiptStatus)}</strong></div></div>
  <div class="foot"><span>This receipt was issued by the ERP; keep it for fee records.</span></div>
  <div class="sign"><div>Authorised signatory</div></div>
  </body></html>`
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
export const printFeeReceipt = (r, institute) => openPrintTab(feeReceiptHtml(r, institute))

/** Opens a printable document in a new tab (or fills the given one) and starts printing; false when the browser blocked the tab. */
export function openPrintTab(html, tab = window.open('', '_blank')) {
  if (!tab) return false
  tab.opener = null
  tab.document.open()
  tab.document.write(html)
  tab.document.close()
  tab.focus()
  tab.print()
  return true
}
