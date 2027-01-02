/** Units by shift as a DGT affiliation order writes them: [2, 2, 0] -> "4 (2+2)", [2, 2, 2] -> "6 (2+2+2)". */
export function unitsText(shifts) {
  const counts = shifts.map(count => Number(count || 0))
  const shown = counts[2] ? counts : counts.slice(0, 2)
  return `${counts.reduce((sum, count) => sum + count, 0)} (${shown.join('+')})`
}
