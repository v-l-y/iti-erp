// The API stores and returns timestamps in UTC ("YYYY-MM-DD HH:MM:SS[.ffffff]", MySQL session time zone +00:00).
// Every timestamp shown in the UI is rendered in India Standard Time. Plain dates (YYYY-MM-DD) are shown as-is.
const TIMESTAMP = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|\+00:00)?$/
const formatter = new Intl.DateTimeFormat('en-IN', {
  timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', hour12: false,
})
const currencyFormatter = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 })

export function formatIst(value) {
  const match = typeof value === 'string' ? TIMESTAMP.exec(value.trim()) : null
  if (!match) return value
  const [, y, mo, d, h, mi, s = '0'] = match
  const parts = Object.fromEntries(formatter.formatToParts(new Date(Date.UTC(+y, +mo - 1, +d, +h, +mi, +s))).map(p => [p.type, p.value]))
  return `${parts.year}-${parts.month}-${parts.day} ${parts.hour === '24' ? '00' : parts.hour}:${parts.minute} IST`
}

export function rupee(cents) {
  const rupees = (Number(cents ?? 0) / 100).toFixed(2)
  return currencyFormatter.format(rupees)
}
