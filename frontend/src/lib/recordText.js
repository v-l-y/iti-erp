// How a record's columns and values read in lists and details dialogs.
import { formatIst } from './datetime'
import { codeLabel } from './labels'

const rupees = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' })

export function humanize(value) {
  const acronyms = { dgt: 'DGT', itsu: 'ITSU', uid: 'UID', inr: 'INR', iprn: 'IPRN', sidh: 'SIDH', cts: 'CTS', aitt: 'AITT', ebc: 'EBC', obc: 'OBC', sc: 'SC', st: 'ST', ur: 'UR', ews: 'EWS', rcg: 'RCG' }
  return String(value).split('_').filter(Boolean).map(part => acronyms[part.toLowerCase()] || part.charAt(0).toUpperCase() + part.slice(1)).join(' ')
}

export function formatDetail(key, value) {
  if (value !== null && value !== '' && /(amount|balance)$/.test(key) && Number.isFinite(Number(value))) {
    // A negative balance is money paid beyond the charges: shown as the trainee's credit.
    return /balance$/.test(key) && Number(value) < 0 ? `Credit ${rupees.format(-Number(value))}` : rupees.format(Number(value))
  }
  // A plain date column (e.g. next_due_date) reads as DD/MM/YYYY, the format of the date pickers.
  if (/_date$/.test(key) && typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) return value.split('-').reverse().join('/')
  return codeLabel(formatIst(value), key) ?? '-'
}
