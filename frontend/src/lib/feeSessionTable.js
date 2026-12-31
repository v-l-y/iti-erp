import { courseSession, sessionLabel } from './labels.js'

// One session's fee as a First Year / Second Year table, like the fee chart an ITI publishes.
// Training fee of private ITIs: DGT letter DGE&T-19/19/2012-CD (Pt), 6 April 2022, 5% more every year from 2024.
const BASE_FEE = { ENGINEERING: 26000, NON_ENGINEERING: 21200 }
const YEARLY_INCREASE = 5
export const CATEGORY_LABELS = { ENGINEERING: 'Engineering', NON_ENGINEERING: 'Non-Engineering' }
const YEAR_NAMES = ['First Year', 'Second Year', 'Third Year', 'Fourth Year']

/** The base fee and each year's increase, when the training fee follows DGT's letter for that session; otherwise []. */
function trainingSteps(category, year, amount) {
  const steps = [{ label: 'DGT base fee (2022)', amount: BASE_FEE[category] }]
  let fee = BASE_FEE[category]
  for (let session = 2024; session <= year; session++) {
    const next = Math.round(fee * (100 + YEARLY_INCREASE) / 100)
    steps.push({ label: `+${YEARLY_INCREASE}% in ${session}-${String(session + 1).slice(2)}`, amount: next - fee })
    fee = next
  }
  return fee === Number(amount) ? steps : []
}

/** Whose fee it is: a trade's structure is for the whole course of the trainees who start in its session. */
export const structureSession = structure => courseSession(structure.session_year, structure.duration_months)

/**
 * What each year of the course is charged; the server posts the same (FeeApi::postFeeAccount).
 * Without a trade (the global fee) two years are shown.
 */
export function sessionTable(structure) {
  const months = Number(structure.duration_months) || 24
  const years = Array.from({ length: Math.ceil(months / 12) }, (_, index) => Math.min(12, months - 12 * index))
  // A course under a year: the yearly fee's steps end with the part that is charged.
  const part = amount => years[0] < 12 ? [{ label: `Charged for ${years[0]} of 12 months`, amount: Math.round(amount * years[0] / 12) }] : []
  // A trade's column says its training year: First Year (2026-2027), Second Year (2027-2028).
  const yearName = index => structure.trade_name ? `${YEAR_NAMES[index]} (${sessionLabel(Number(structure.session_year) + index)})` : YEAR_NAMES[index]
  const rows = (structure.fee_items || []).map(item => ({
    name: item.head_name,
    additional: !item.is_global,
    amounts: years.map((part, index) => {
      if (index && item.charge_basis === 'FIRST_YEAR') return null
      // Only the training fee is by time, rounded to the rupee.
      return item.charge_basis === 'TRAINING' && part < 12 ? Math.round(Number(item.amount) * part / 12) : Number(item.amount)
    }),
    steps: item.charge_basis === 'TRAINING' ? trainingSteps(structure.trade_category, structure.session_year, item.amount).concat(part(Number(item.amount))) : [],
  }))
  const add = amounts => amounts.reduce((sum, amount) => sum + Math.round((amount || 0) * 100), 0) / 100
  const totals = years.map((_, index) => add(rows.map(row => row.amounts[index])))
  return {
    title: structure.trade_name || `${CATEGORY_LABELS[structure.trade_category]} trades`,
    years: years.map((part, index) => part < 12 ? years.length > 1 ? `${yearName(index)}, ${part} months` : `${part} months` : yearName(index)),
    rows, totals, course: add(totals),
  }
}
