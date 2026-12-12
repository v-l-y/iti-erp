import { formatIst, rupee } from './datetime'

const esc = value => String(value ?? '')
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

const methodLabel = value => String(value ?? '').replaceAll('_', ' ')

/**
 * Printable fee receipt. The ERP receipt number is authoritative; the printed receipt-book number is an optional
 * cross-reference. @param {object} r a fee_receipts / payment row @param {object} institute the active institute
 */
export function feeReceiptHtml(r, institute = {}) {
  const receiptStatus = String(r.receipt_status ?? r.status ?? 'ISSUED').toUpperCase()
  const isVoid = receiptStatus === 'VOID'
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${isVoid ? 'VOID ' : ''}Fee receipt ${esc(r.receipt_number || r.id)}</title><style>
  body{font-family:system-ui,-apple-system,'Segoe UI',sans-serif;color:#111;margin:24px;font-size:13px${isVoid ? ';border:6px solid #b91c1c' : ''}}
  .head{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #111;padding-bottom:8px;margin-bottom:12px}
  .head h1{font-size:18px;margin:0}.head small{color:#555}
  .grid{display:grid;grid-template-columns:1fr 1fr;gap:6px 18px;margin:10px 0}
  .grid div{display:flex;justify-content:space-between;border-bottom:1px dotted #bbb;padding:3px 0}
  .grid span:first-child{color:#555}
  .amount{font-size:20px;font-weight:700;margin:12px 0}
  table{width:100%;border-collapse:collapse;margin-top:8px}td,th{border:1px solid #999;padding:6px;text-align:left}
  .void-mark{border:6px solid #b91c1c;color:#b91c1c;font-size:52px;font-weight:900;letter-spacing:10px;text-align:center;padding:8px;margin:12px 0;transform:rotate(-2deg)}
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
    <div><span>Fee head</span><strong>${esc(r.fee_heads || '—')}</strong></div>
    <div><span>Method</span><strong>${esc(methodLabel(r.payment_method))}</strong></div>
    <div><span>Issued by</span><strong>${esc(r.issued_by || '—')}</strong></div>
  </div>
  <div class="amount">Received: ${esc(rupee(r.received_amount ?? r.amount))}</div>
  <div class="grid"><div><span>Payment reference</span><strong>${esc(r.payment_reference || r.reference_number || '—')}</strong></div><div><span>ERP receipt status</span><strong>${esc(receiptStatus)}</strong></div></div>
  <div class="foot"><span>This receipt was issued by the ERP; keep it for fee records.</span><span>${esc(r.void_reason || '')}</span></div>
  <div class="sign"><div>Authorised signatory</div></div>
  </body></html>`
}

/** Opens the printable receipt in a new tab and starts printing; returns false when the browser blocked the tab. */
export function printFeeReceipt(r, institute) {
  const tab = window.open('', '_blank')
  if (!tab) return false
  tab.document.open()
  tab.document.write(feeReceiptHtml(r, institute))
  tab.document.close()
  tab.focus()
  tab.print()
  return true
}
