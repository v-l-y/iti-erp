// Text that a spreadsheet would run as a formula is kept as text; plain negative numbers stay numbers.
const cell = value => {
  const text = String(value ?? '')
  const safe = /^[=+\-@\t\r]/.test(text) && !/^-?\d+(\.\d+)?$/.test(text) ? `'${text}` : text
  return /[",\r\n]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe
}
export const csvText = rows => rows.map(row => row.map(cell).join(',')).join('\r\n')

/** Saves rows as a file that Excel opens, with Hindi names readable. */
export function downloadCsv(name, rows) {
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['\uFEFF', csvText(rows)], { type: 'text/csv;charset=utf-8' }))
  link.download = name
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 1000)
}
