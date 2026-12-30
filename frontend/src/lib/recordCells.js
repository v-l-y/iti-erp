// How one value of a record reads inside a table, the same on every page.
import { h } from 'vue'
import Tag from 'primevue/tag'
import { codeLabel, isStatusColumn, statusSeverity } from './labels'
import { formatDetail } from './recordText'

const valueAt = (row, path) => path.split('.').reduce((value, key) => value?.[key], row)

/** Codes, numbers, dates, trainee names and status tags stay on one line; the table scrolls sideways instead. */
export function cellClass(field) {
  return isStatusColumn(field) || /(^|_)(code|number|date|month)$|_(on|at|no)$|(amount|balance)$|^shift_name$|^prn$|^full_name$|^(session_year|dgt_session)$/.test(field) ? 'white-space-nowrap' : undefined
}

export function cell(row, path) {
  const value = valueAt(row, path)
  const field = path.split('.').pop()
  if (value === null || value === undefined || value === '') return '—'
  return isStatusColumn(field) ? h(Tag, { value: codeLabel(value, field), severity: statusSeverity(value) }) : formatDetail(field, value)
}
