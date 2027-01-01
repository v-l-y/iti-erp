import { formatIst } from './datetime.js'

export const esc = value => String(value ?? '')
  .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;')

export const when = value => formatIst(value) || ''
// The day of a payment or receipt: a back-dated one has no real clock time.
export const dayOf = value => when(value).slice(0, 10)
export const now = () => new Date().toISOString().slice(0, 19)

/** One A4 page frame for every fee print (report, statement, receipt, fee structure): institute, title, who printed it and page numbers. */
export function page(title, subtitle, institute, printedBy, body) {
  return `<!doctype html><html lang="en"><head><meta charset="utf-8"><title>${esc(title)}</title><style>
  @page{size:A4;margin:12mm 11mm 15mm;@bottom-right{content:"Page " counter(page) " of " counter(pages);font:8pt Arial,sans-serif;color:#444}}
  body{font:9pt/1.35 Arial,sans-serif;color:#111;margin:24px}@media print{body{margin:0}}
  .head{border-bottom:2px solid #111;padding-bottom:6px;margin-bottom:8px}h1{font-size:14pt;margin:0}.head strong{font-size:11pt}.head small{display:block;color:#444}
  h2{font-size:10.5pt;margin:12px 0 4px;break-after:avoid}p{margin:4px 0}
  table{width:100%;border-collapse:collapse}th,td{border:1px solid #999;padding:3px 5px;text-align:left;vertical-align:top;overflow-wrap:anywhere}th{background:#eee;-webkit-print-color-adjust:exact;print-color-adjust:exact;overflow-wrap:normal}
  .n{text-align:right;white-space:nowrap}thead{display:table-header-group}tr{break-inside:avoid}.keep{break-inside:avoid}.total td{font-weight:700;border-top:2px solid #111}.small{font-size:7.5pt}.small th,.small td{padding:2px 3px}
  .label{width:20%}.value{width:30%}.amount{font-size:12pt;font-weight:700;margin-top:8px}.amount small{display:block;font-size:9pt;font-weight:400}
  .void-mark{border:2px solid #b91c1c;color:#b91c1c;font-weight:700;padding:5px 8px;margin:8px 0}
  .void td{color:#777}.void b{color:#b91c1c}.sign{margin-top:16mm;display:flex;justify-content:space-between;break-inside:avoid}.sign div{border-top:1px solid #111;padding-top:3px;min-width:45mm;text-align:center}
  </style></head><body>
  <div class="head"><h1>${esc(institute?.official_name || 'Institute')}</h1><small>MIS code ${esc(institute?.mis_code || '-')}</small><strong>${esc(title)}</strong>
  ${subtitle ? `<small>${esc(subtitle)}</small>` : ''}<small>Printed on ${esc(when(now()))} by ${esc(printedBy || '-')}</small></div>
  ${body}</body></html>`
}

/** Label and value pairs, two to a row. @param {[string, unknown][]} items */
export const details = items => `<table>${items.reduce((rows, item, index) => {
  if (index % 2 === 0) rows.push('')
  rows[rows.length - 1] += `<th class="label">${esc(item[0])}</th><td class="value">${esc(item[1] || '-')}</td>`
  return rows
}, []).map((row, index, rows) => `<tr>${row}${index === rows.length - 1 && items.length % 2 ? '<th></th><td></td>' : ''}</tr>`).join('')}</table>`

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
