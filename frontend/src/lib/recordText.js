// How a record's columns and values read in lists and details dialogs.
import { formatIst } from './datetime'
import { codeLabel } from './labels'

const rupees = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' })

export function humanize(value) {
  const acronyms = { dgt: 'DGT', itsu: 'ITSU', uid: 'UID', inr: 'INR', iprn: 'IPRN', cgpa: 'CGPA', sidh: 'SIDH', cts: 'CTS', aitt: 'AITT', ebc: 'EBC', obc: 'OBC', sc: 'SC', st: 'ST', ur: 'UR', ews: 'EWS', rcg: 'RCG', prn: 'PRN', srn: 'SRN', det: 'DET', ntc: 'NTC', iti: 'ITI', mis: 'MIS', pwd: 'PwD', udid: 'UDID', dst: 'DST', upi: 'UPI', ip: 'IP', id: 'ID' }
  return String(value).split('_').filter(Boolean).map(part => acronyms[part.toLowerCase()] || part.charAt(0).toUpperCase() + part.slice(1)).join(' ')
}

// In a list the person is always "Trainee" and the batch "Batch", as on the reports.
const COLUMN_TITLES = { full_name: 'Trainee', batch_code: 'Batch', trade_name: 'Trade', shift_name: 'Shift', unit_number: 'Unit' }
export const columnTitle = column => COLUMN_TITLES[column] || humanize(column.replace(/_by_(username|name)$/, '_by'))

// Every table heading reads in Title Case, whichever page wrote it.
export const titleCase = text => text.replace(/(^|\s)([a-z])/g, (_, gap, letter) => gap + letter.toUpperCase())

export function formatDetail(key, value) {
  if (value !== null && value !== '' && /(amount|balance|later_year_fee)$/.test(key) && Number.isFinite(Number(value))) {
    // A negative balance is money paid beyond the charges: shown as the trainee's credit.
    return /balance$/.test(key) && Number(value) < 0 ? `Credit ${rupees.format(-Number(value))}` : rupees.format(Number(value))
  }
  if (key === 'month' && /^\d{4}-\d{2}$/.test(value)) return new Date(`${value}-01T00:00:00Z`).toLocaleDateString('en-IN', { month: 'short', year: 'numeric', timeZone: 'UTC' })
  // A back-dated payment or receipt has no real clock time, so only its day is shown.
  if (/^(payment_date|issued_at)$/.test(key) && value) return String(formatIst(value)).slice(0, 10)
  return codeLabel(formatIst(value), key) ?? '—'
}
