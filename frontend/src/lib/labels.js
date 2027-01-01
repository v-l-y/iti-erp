// Stored codes (MALE, NOT_TRACKED, SIDH_VERIFIED, 10TH...) shown as readable words on screen.
// Identifiers (codes, numbers, references, usernames) are never changed.
const ACRONYMS = new Set([
  'OBC', 'BC', 'EBC', 'UR', 'RCG', 'SC', 'ST', 'EWS', 'PWD',
  'CTS', 'NTC', 'SIDH', 'DET', 'AITT', 'DGT', 'ITI', 'ITSU',
  'I', 'II', 'UID', 'SRN', 'PRN', 'NCVT', 'DST', 'UPI', 'IFSC', 'UDID', 'APAAR'
])
const CODE = /^(?:[A-Z]+(?:_[A-Z]+)*|\d{1,2}TH)$/
const IDENTIFIER_KEY = /(code|number|reference|prn|username|name|_by|^id|_id|university|college|registration|round|guardian|place)$/i

// The academic session is stored as its start year (2026, matched with the SIDH session number 82026) and
// shown as that training year: 2026 -> "2026-2027". DGT also names the whole course cohort "Session 2026-28"
// for a two-year course admitted in 2026 (AITT/SCAA usage); this never becomes a second stored session.
// Source record: docs/SESSION_NOMENCLATURE.md.
export function sessionLabel(year) {
  const y = Number(year)
  return Number.isInteger(y) && y > 1900 ? `${y}-${y + 1}` : (year ?? '')
}
/** Display-only cohort label, as DGT writes it: "2026-2028" for two years, "2026-2027" for one year or six months.
    The academic session above is the single training year; SIDH's numeric Session field remains the session_code. */
export const courseSession = (year, months) => Number(months) > 12 ? `${Number(year)}-${Number(year) + 2}` : sessionLabel(year)
const SESSION_YEAR_KEYS = new Set(['session_year', 'dgt_session', 'training_session_year'])

export function codeLabel(value, key = '') {
  if (SESSION_YEAR_KEYS.has(key) && value !== null && value !== undefined && value !== '') return sessionLabel(value)
  if (typeof value !== 'string' || !CODE.test(value) || IDENTIFIER_KEY.test(key)) return value
  if (/^\d{1,2}TH$/.test(value)) return value.slice(0, -2) + 'th'
  if (ACRONYMS.has(value)) return value
  return value.split('_').map((word, i) => ACRONYMS.has(word) ? word : i === 0 ? word[0] + word.slice(1).toLowerCase() : word.toLowerCase()).join(' ')
}

// Tag severity for a stored status code, so status is never shown by color alone (the label text stays).
const STATUS_SEVERITY = {
  ACTIVE: 'success', APPROVED: 'success', PASS: 'success', VERIFIED: 'success', SIDH_VERIFIED: 'success',
  ISSUED: 'success', COMPLETED: 'success', AFFILIATED: 'success', POSTED: 'success', CONFIRMED: 'success',
  EXECUTED: 'success', PAID: 'success', SUCCESS: 'success',
  PENDING: 'warn', PROCESSING: 'warn', PARTIAL: 'warn', FAILURE: 'warn', PROVISIONAL: 'warn', CORRECTION_REQUIRED: 'warn', SENT_BACK: 'warn', SUSPENDED: 'warn', ABSENT: 'warn',
  NOT_ISSUED: 'warn', NOT_ASSIGNED: 'warn',
  REJECTED: 'danger', FAIL: 'danger', CANCELLED: 'danger', DEAFFILIATED: 'danger', REVERSED: 'danger',
  VOID: 'danger', FAILED: 'danger', DENIED: 'danger', INELIGIBLE: 'danger',
  OPEN: 'info', DET_UPLOADED: 'info', MIGRATED: 'info', PLANNED: 'info',
  NOT_TRACKED: 'secondary', WITHDRAWN: 'secondary', CLOSED: 'secondary', SKIPPED: 'secondary',
}
export function statusSeverity(value) {
  return STATUS_SEVERITY[String(value ?? '').toUpperCase()] || 'secondary'
}

// Table columns that carry a status code and should render as a Tag.
export function isStatusColumn(column) {
  return column === 'status' || column === 'outcome' || String(column).endsWith('_status')
}
