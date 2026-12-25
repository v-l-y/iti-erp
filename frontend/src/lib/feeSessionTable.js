// The fee of a category and session as a First Year / Second Year table, like the fee chart an ITI publishes.
// Normative training fee of private ITIs: DGT letter DGE&T-19/19/2012-CD (Pt), 6 April 2022, 5% more every year from 2024.
const NORM = { ENGINEERING: 26000, NON_ENGINEERING: 21200 }
export const YEARLY_INCREASE = 5
export const withIncrease = amount => Math.round(amount * (100 + YEARLY_INCREASE) / 100)

/** The highest training fee a year without a State order, or null before the 2022 letter. The server checks it too. */
export function normativeFee(category, year) {
  if (!NORM[category] || !year || year < 2022) return null
  let fee = NORM[category]
  for (let session = 2024; session <= year; session++) fee = withIncrease(fee)
  return fee
}

/** The base fee and each year's increase, when the training fee is the normative one of that session; otherwise []. */
export function trainingSteps(category, year, amount) {
  const steps = [{ label: 'DGT base fee (2022)', amount: NORM[category] }]
  let fee = NORM[category]
  for (let session = 2024; session <= year; session++) {
    const next = withIncrease(fee)
    steps.push({ label: `+${YEARLY_INCREASE}% in ${session}-${String(session + 1).slice(2)}`, amount: next - fee })
    fee = next
  }
  return fee === Number(amount) ? steps : []
}

export function sessionTable(structure) {
  const rows = (structure.fee_items || []).map(item => ({
    name: item.head_name,
    first: Number(item.amount),
    second: item.charge_basis === 'FIRST_YEAR' ? null : Number(item.amount),
    steps: item.charge_basis === 'TRAINING' ? trainingSteps(structure.trade_category, structure.session_year, item.amount) : [],
  }))
  const total = key => rows.reduce((sum, row) => sum + Math.round((row[key] || 0) * 100), 0) / 100
  const training = (structure.fee_items || []).filter(item => item.charge_basis === 'TRAINING').reduce((sum, item) => sum + Number(item.amount), 0)
  return { rows, training, norm: normativeFee(structure.trade_category, structure.session_year), first: total('first'), second: total('second'), course: Math.round((total('first') + total('second')) * 100) / 100 }
}
