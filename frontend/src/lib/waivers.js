// The ways to ask for a waiver and what it covers: one list for the Fees screen and Bulk Operations.
export const waiverKinds = [{ label: 'Amount (₹)', value: 'AMOUNT' }, { label: 'Percent (%)', value: 'PERCENT' }, { label: 'Concession of the institute', value: 'CONCESSION' }]
export const waiverScopes = [{ label: 'Whole fee', value: 'ALL' }, { label: 'Training fee only', value: 'TRAINING' }]
export const waiverYears = [{ label: 'Whole course', value: 'ALL' }, { label: 'First year', value: '1' }, { label: 'Second year', value: '2' }]
const yearLabel = year => year && year !== 'ALL' ? `, ${waiverYears.find(item => item.value === String(year)).label.toLowerCase()}` : ''
export const waiverCovers = row => `${row.charge_scope === 'TRAINING' ? 'Training fee' : 'Whole fee'}${yearLabel(row.course_year)}`
export const percentText = value => `${Number(value)}%`
export const concessionLabel = row => `${row.concession_name} · ${percentText(row.percent)} of ${waiverCovers(row).toLowerCase()}`
export const yearPayload = value => !value || value === 'ALL' ? null : Number(value)
export const percentError = value => value !== undefined && value !== '' && value !== null && (Number(value) <= 0 || Number(value) > 100) ? 'Enter a percent above 0 and up to 100.' : ''
/** What a waiver request sends besides the trainee and the reason. */
export const waiverTerms = v => v.waiver_by === 'CONCESSION' ? { fee_concession_id: Number(v.fee_concession_id) } : {
  ...(v.waiver_by === 'PERCENT' ? { percent: String(v.percent) } : { amount: Number(v.amount || 0).toFixed(2) }),
  charge_scope: v.charge_scope, course_year: yearPayload(v.course_year),
}
