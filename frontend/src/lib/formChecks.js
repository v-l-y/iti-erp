// What a form starts with, checks and sends. RecordDraft uses it for the form on the screen and newAdmissionFile.js for
// the rows of an Excel file, so both follow the same rules.
export const isHidden = (field, values) => (typeof field.hidden === 'function' ? field.hidden(values) : Boolean(field.hidden))
export const isRequired = (field, values) => (typeof field.required === 'function' ? field.required(values) : Boolean(field.required))

export const startingValues = section => Object.fromEntries(section.fields.map(field => [field.name, field.type === 'feeItems'
  ? field.required ? [{ fee_head_id: '', amount: null }] : []
  : field.type === 'rows' ? [field.newRow()] : field.defaultValue ?? '']))

/** @param {Record<string, string>} invalidDates text typed into a date field that is not a date */
export function formErrors(section, values, references, invalidDates = {}) {
  const found = {}
  for (const f of section.fields) {
    if (isHidden(f, values)) continue
    const raw = values[f.name]
    const value = raw instanceof Date ? raw.toISOString() : String(raw ?? '').trim()
    if (f.type === 'feeItems') {
      if (!Array.isArray(raw) || (raw.length < 1 && isRequired(f, values))) found[f.name] = 'Add at least one fee head.'
      else {
        const heads = raw.map(item => String(item.fee_head_id || ''))
        if (heads.some(head => !head)) found[f.name] = 'Choose a fee head for every item.'
        else if (new Set(heads).size !== heads.length) found[f.name] = 'Each fee head can appear only once.'
        else if (raw.some(item => item.amount === null || item.amount === '' || !Number.isFinite(Number(item.amount)) || Number(item.amount) < 0)) found[f.name] = 'Enter a valid nonnegative amount for every fee head.'
      }
      continue
    }
    if (isRequired(f, values) && !value) found[f.name] = 'This field is required'
    if (value && f.type === 'number' && !Number.isFinite(Number(raw))) found[f.name] = 'Enter a valid number'
    if (value && f.type === 'number' && Number(raw) < 0) found[f.name] = 'Must not be negative'
    if (f.name === 'pin_code' && value && !/^\d{6}$/.test(value)) found[f.name] = 'Enter a six-digit PIN code'
    if (f.name === 'mobile_number' && value && !/^[6-9]\d{9}$/.test(value)) found[f.name] = 'Enter a 10-digit mobile number'
    if (f.name === 'uid_number' && value && !/^[2-9]\d{11}$/.test(value)) found[f.name] = 'Enter a 12-digit Aadhaar number starting with 2-9'
    if (f.name === 'state_registration_number' && value && !/^[A-Za-z0-9]+$/.test(value)) found[f.name] = 'Use letters and numbers only'
    if (f.type === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) found[f.name] = 'Enter a valid email address'
    if (['full_name', 'father_guardian_name', 'mother_name'].includes(f.name) && value.length > 99) found[f.name] = 'Use 99 characters or fewer'
    if (f.name === 'pwd_category' && ['No', 'NO', false, 0].includes(values.has_disability) && value) found[f.name] = 'Clear the PWD category when disability is No'
  }
  for (const [name, message] of Object.entries(section.validate?.(values, references) || {})) if (message) found[name] = message
  for (const [name, text] of Object.entries(invalidDates)) found[name] = `"${text}" is invalid. Enter a date in DD/MM/YYYY format.`
  // A hidden field cannot be corrected, and its value is not asked for, so it never blocks saving.
  for (const f of section.fields) if (isHidden(f, values)) { delete found[f.name]; delete found[`${f.name}_cells`] }
  return found
}

function apiValue(value) {
  if (!(value instanceof Date)) return value
  return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`
}
/** The values as the API takes them, before the section's own toPayload. */
export const apiValues = (section, values) => Object.fromEntries(section.fields.map(field => [field.name, apiValue(values[field.name])]))
