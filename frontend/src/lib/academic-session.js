// Display only. Official year/code are supplied by the linked Academic Session master.
export function academicSessionLabel(row) {
  const year = Number(row?.dgt_session)
  if (!year) return ''
  if (row.training_pattern === 'BATCH_I') return `${year} Batch-I`
  if (row.training_pattern === 'BATCH_II') return `${year} Batch-II`
  const months = Number(row.duration_months)
  return [12, 24].includes(months) ? `${year}–${year + months / 12}` : String(year)
}
