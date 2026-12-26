// The API stores and returns timestamps in UTC ("YYYY-MM-DD HH:MM:SS[.ffffff]", MySQL session time zone +00:00).
// Every timestamp shown in the UI is rendered in India Standard Time. Plain dates have no time zone.
// Both read day first (24/12/2026), like the date pickers.
const TIMESTAMP = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|\+00:00)?$/
const formatter = new Intl.DateTimeFormat('en-IN', {
  timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', hour12: false,
})
const currencyFormatter = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2, maximumFractionDigits: 2 })

const DATE = /^(\d{4})-(\d{2})-(\d{2})$/

export function formatIst(value) {
  if (typeof value === 'string' && DATE.test(value)) return value.replace(DATE, '$3/$2/$1')
  const match = typeof value === 'string' ? TIMESTAMP.exec(value.trim()) : null
  if (!match) return value
  const [, y, mo, d, h, mi, s = '0'] = match
  const parts = Object.fromEntries(formatter.formatToParts(new Date(Date.UTC(+y, +mo - 1, +d, +h, +mi, +s))).map(p => [p.type, p.value]))
  return `${parts.day}/${parts.month}/${parts.year} ${parts.hour === '24' ? '00' : parts.hour}:${parts.minute} IST`
}

const wholeRupeeFormatter = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 })

// For a headline figure on a small card, where the paise do not fit.
export const wholeRupees = amount => wholeRupeeFormatter.format(Number(amount) || 0)

// The API returns money in rupees as DECIMAL strings ("27500.00"), not in paise.
export function rupee(amount) {
  const value = Number(amount ?? 0)
  return currencyFormatter.format(Number.isFinite(value) ? value : 0)
}

// Between the stored YYYY-MM-DD and the Date that a date picker works with.
export function pickerDate(value) {
  const [year, month, day] = String(value || '').split('-').map(Number)
  return year && month && day ? new Date(year, month - 1, day) : null
}
export function isoDate(value) {
  if (!(value instanceof Date) || Number.isNaN(value.getTime())) return ''
  return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`
}

/** The notice for the staff while a waiver of a fee account waits: a fee that is already paid cannot be waived. */
export const waiverWaiting = account => Number(account?.pending_waiver) > 0
  ? `Waiver of ${rupee(account.pending_waiver)} waits for the Principal. It should be decided before the full fee is taken.` : ''
