export const todayInIndia = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date())

export const vacantSeats = row => Math.max(0, Number(row.seat_capacity || 0) - Number(row.approved_admissions || 0))

export function admissionBlockReason(row, today = todayInIndia()) {
  if (row.affiliation_status !== 'AFFILIATED' || !row.affiliation_order_number?.trim()) return 'Affiliation required'
  if (row.status !== 'ACTIVE') return `Batch ${String(row.status || 'unavailable').toLowerCase()}`
  if ([row.intake_status, row.itsu_status, row.unit_status, row.trade_status, row.shift_status].some(status => status !== 'ACTIVE')) return 'Intake or mapping inactive'
  const shifts = row.training_pattern === 'BATCH_II' ? [6, 7, 8] : [1, 2, 3]
  if (!shifts.includes(Number(row.shift_number))) return 'Shift incompatible with intake'
  if (row.admission_start_date && today < row.admission_start_date) return 'Admissions not open yet'
  if (row.admission_end_date && today > row.admission_end_date) return 'Admission closed'
  if (vacantSeats(row) === 0) return 'Full'
  return ''
}

export function admissionBatchAvailable(row, today = todayInIndia()) {
  return !admissionBlockReason(row, today)
}
