// The Excel file of new admissions. Its columns, starting values, checks and request are those of the admission form
// (admissionFields.js, admissionRules.js, admissionRecord.js), so a rule changed there changes here too.
// Not in the file: the second and later qualifications, and the re-admission of an earlier trainee.
import { applicationFields } from './admissionFields'
import { applicationSection } from './admissionRecord'
import { BATCH_COLUMNS, batchOf, tradeText } from './admissionFile'
import { apiValues, formErrors, isHidden, isRequired, startingValues } from './formChecks'
import { admissionBlockReason } from './seats'

const section = applicationSection('')
// Worked out by the form, only for a re-admission, or typed a second time to catch a slip of the hand.
const NOT_IN_FILE = ['batch_id', 'reuse_student_id', 'qualifications', 'eligibility_qualification', 'original_aadhaar_recorded', 'bank_account_confirm']
// Not required by the form in any case; the other columns of the qualification card are.
const OPTIONAL_CARD_COLUMNS = ['institution_name', 'roll_code']
const CAPITALS = ['full_name', 'father_guardian_name', 'mother_name', 'guardian_name']
const DIGITS = ['mobile_number', 'alternate_mobile', 'uid_number', 'apaar_id', 'bank_account_number']
// Headings that are clear in the form only from the section or the box beside them.
const HEADERS = { full_name: 'Trainee Name', caste_certificate_authority: 'Caste Certificate Issued by', declared_by_name: 'Declaration Signed by (name)', declared_by: 'Declaration Signed by', declared_place: 'Place of Declaration' }
const SCIENCE_MATHS = 'Needed for Science & Maths, when the trade asks for these subjects.'
const TENTH_MARKS = 'Needed for the 10th with Marks, when the trade asks for Science and Mathematics.'
const NOTES = {
  qualification_name: 'Needed when Qualification is Other.',
  board_university: 'Needed when Board / University is Other.',
  vocational_subject: 'Needed when Subjects is Vocational.', vocational_sector: 'Needed when Subjects is Vocational.',
  equivalence_basis: 'Needed when Subjects is Equivalent qualification.',
  mathematics_passed: SCIENCE_MATHS, science_passed: SCIENCE_MATHS,
  science_obtained: TENTH_MARKS, science_total: TENTH_MARKS, mathematics_obtained: TENTH_MARKS, mathematics_total: TENTH_MARKS,
  roll_number: 'Roll number or certificate number: one of the two is needed.', certificate_number: 'Roll number or certificate number: one of the two is needed.',
  roll_code: 'For BSEB and BBOSE.',
  total_marks: 'Needed when Result Type is Marks.', obtained_marks: 'Needed when Result Type is Marks.', cgpa: 'When Result Type is CGPA, out of 10.', grade: 'When Result Type is Grade.',
}
// The form shows these only then.
const SHOWN_WHEN = [
  [/^(iticat_|allotment_)/, 'For ITICAT counselling and the spot / mop-up round.'],
  [/^(bc_ebc_|caste_)/, 'For Bihar category SC, ST, BC, EBC or RCG.'],
  [/^ews_/, 'When EWS is Yes.'],
  [/^residential_/, 'When Bihar permanent resident is Yes.'],
  [/^uid_/, 'When the trainee has Aadhaar.'],
  [/^(pwd_|udid_)/, 'When Person With Disability is Yes.'],
  [/^highest_/, 'When Qualification is Other.'],
  [/^other_quota_/, 'When another quota is claimed.'],
  [/^corr_/, 'When the correspondence address is not the same.'],
  [/^medical_/, 'When the medical fitness certificate is received.'],
  [/^previous_iti_/, 'When previous training was taken.'],
  [/^apaar_/, 'For a trainee under 18 whose APAAR ID is given.'],
  [/^declared_/, 'When the signed declaration and undertaking is on file.'],
]
const shownWhen = item => (typeof item.hidden === 'function' ? SHOWN_WHEN.find(([pattern]) => pattern.test(item.name))?.[1] || '' : '')

/** What the form shows after staff choose this batch and type nothing. */
function formFor(batch) {
  const references = { batch_id: [{ value: batch.id, source: batch }] }
  const values = { ...startingValues(section), batch_id: batch.id }
  return { references, values: Object.assign(values, section.deriveValues(values, references)) }
}
const optionsOf = item => (item.type === 'select' ? item.options : [])
const textOf = (item, value) => (value === null || value === undefined ? '' : optionsOf(item).find(option => option.value === value)?.label ?? String(value))

function fileColumn(item, inCard) {
  const choices = optionsOf(item).map(option => option.label)
  // Without an address in the file there is nothing to compare, and the form starts with Yes.
  const asked = isRequired(item, {}) && item.name !== 'corr_same_as_permanent'
  const always = asked && !item.when && !item.hidden
  return {
    item,
    inCard,
    key: item.name,
    header: HEADERS[item.name] || (item.name.startsWith('perm_') ? `Permanent: ${item.label}` : item.label),
    required: always,
    // In the short template: what the form requires, always or because of another answer.
    needed: always || (asked && typeof item.required === 'function') || (inCard && !OPTIONAL_CARD_COLUMNS.includes(item.name)),
    choices,
    format: CAPITALS.includes(item.name) ? 'CAPITAL LETTERS'
      : item.type === 'email' ? 'small letters'
        : item.type === 'tel' ? '10 digits'
          : item.type === 'date' ? 'DD/MM/YYYY'
            : choices.length === 2 && choices.includes('Yes') && choices.includes('No') ? 'Yes or No'
              : choices.length ? 'choose from the list' : '',
    note: NOTES[item.name] || [shownWhen(item), typeof item.hint === 'string' ? item.hint : ''].filter(Boolean).join(' '),
  }
}
/** Whether the form asks for this column with these answers. */
const asked = (column, values) => {
  const card = values.qualifications[0]
  return column.inCard ? !column.item.when || column.item.when(card, values) : !isHidden(column.item, values)
}
const starting = (column, batch) => {
  const { values } = formFor(batch)
  return asked(column, values) ? textOf(column.item, column.inCard ? values.qualifications[0][column.key] : values[column.key]) : ''
}
// Any batch will do to learn which columns the form fills in by itself.
const SAMPLE = { id: 1, dgt_session: 2026, entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS' }
const ALL_COLUMNS = [
  ...BATCH_COLUMNS,
  ...applicationFields().flatMap(field => (field.name === 'qualifications'
    ? [...field.columns.filter(column => column.type !== 'computed'), ...field.rowDetails].map(column => fileColumn(column, true))
    : field.type === 'info' || field.readOnly || NOT_IN_FILE.includes(field.name) ? [] : [fileColumn(field, false)]))
    .map(column => (starting(column, SAMPLE)
      ? { ...column, fill: batch => starting(column, batch), note: `Filled in as the form does; change it where needed. ${column.note}`.trim() } : column)),
]
/** @param {boolean} optional also the columns that the form never requires */
export const newAdmissionColumns = optional => ALL_COLUMNS.filter(column => optional || column.required || column.needed)

const plain = value => String(value).trim().replace(/\s+/g, ' ').toLowerCase()
/** The value a form field would hold, or the reason why the cell cannot be one. */
function cellValue({ item, key, choices }, text) {
  if (item.type === 'select') {
    const option = item.options.find(({ label, value }) => [label, value].some(name => plain(name) === plain(text)))
    return option ? { value: option.value } : { error: `must be one of: ${choices.join(', ')}` }
  }
  if (item.type === 'number') {
    if (!/^\d+(\.\d+)?$/.test(text)) return { error: 'must be a number' }
    if ((text.split('.')[1] || '').replace(/0+$/, '').length > (item.decimals || 0)) return { error: item.decimals ? `can have ${item.decimals} decimals at most` : 'must be a whole number' }
    return { value: Number(text) }
  }
  if (item.type === 'date') {
    // Spreadsheets in India write 01-08-2026 as day, month, year; a date cell is read as 2026-08-01.
    const [, day, month, year] = text.match(/^(\d{1,2})[-/.](\d{1,2})[-/.](\d{4})$/) || []
    const [y, m, d] = (year ? [year, month, day] : text.split('-')).map(Number)
    const date = new Date(y, m - 1, d)
    return date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d ? { value: date } : { error: 'must be a date as DD/MM/YYYY' }
  }
  const value = text.replace(/\s+/g, ' ')
  if (CAPITALS.includes(key)) return { value: value.toUpperCase() }
  if (item.type === 'email') return { value: value.toLowerCase() }
  return { value: DIGITS.includes(key) ? value.replace(/ /g, '') : value }
}
// The form leaves a blank answer out or sends it as null, and the server reads both the same way for a new trainee.
// Left out here, so that a file of 500 trainees stays within the size of one request.
const withoutBlanks = value => (Array.isArray(value) ? value.map(withoutBlanks)
  : value && typeof value === 'object' ? Object.fromEntries(Object.entries(value).filter(([, item]) => item !== null && item !== undefined && item !== '').map(([name, item]) => [name, withoutBlanks(item)])) : value)

/** Fills the admission form with one row and submits it: the request, or the reason why the form would not send it. */
export function submitRow(row, batches) {
  const batch = batchOf(row, batches)
  if (!batch) return { error: 'No batch has this trade, unit, shift and session code. Correct these four cells or download the template again.' }
  const closed = admissionBlockReason(batch)
  if (closed) return { error: `${tradeText(batch)} cannot take an admission: ${closed}.` }

  const { values, references } = formFor(batch)
  const card = values.qualifications[0]
  const problems = []
  const given = ALL_COLUMNS.filter(column => column.item && row[column.key])
  for (const column of ALL_COLUMNS) {
    if (!column.item) continue
    const text = row[column.key]
    if (!text) {
      if (column.required) problems.push(`${column.header} is blank`)
      continue
    }
    const { value, error } = cellValue(column, text)
    if (error) problems.push(`${column.header} ${error}`)
    else (column.inCard ? card : values)[column.key] = value
  }
  if (problems.length) return { error: `${problems.join('; ')}.` }
  values.bank_account_confirm = values.bank_account_number
  // A level written in the file is the staff's own choice, also when it equals the form's starting level.
  if (row.highest_qualification) values.highest_from_cards = ''
  Object.assign(values, section.deriveValues(values, references))

  // The form does not ask for these, so nothing could be typed there; in a file they would be lost without a word.
  // A cell left as the template filled it in was not typed by anyone.
  problems.push(...given.filter(column => !asked(column, values) && row[column.key] !== column.fill?.(batch)).map(column => `${column.header}: clear this cell, the form does not ask for it with this trainee's other answers.`))
  for (const [name, message] of Object.entries(formErrors(section, values, references))) {
    const header = ALL_COLUMNS.find(column => column.key === name)?.header
    problems.push(message === 'This field is required' ? `${header} is blank.` : header ? `${header}: ${message}` : message.replace(/^Qualification #1(?: \([^)]*\))?: /, ''))
  }
  if (problems.length) return { error: problems.join(' ') }
  return { application: { row: row.row, ...withoutBlanks(section.toPayload(apiValues(section, values), references)) } }
}
