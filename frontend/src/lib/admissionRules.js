// Admission form rules checked in the browser; the API repeats every one of them.
import { field } from './fields'
import { dateOfBirthHint } from './admissionHindi'
import { resultPercent } from './admissionPrint'
import { sessionLabel } from './labels'

const indiaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' })
const SESSION_AGE_CUTOFFS = {
  2025: { date: '2011-09-01', label: '1 September 2025' },
  2026: { date: '2012-08-17', label: '17 August 2026' },
}

const VD = [
  [0, 1, 2, 3, 4, 5, 6, 7, 8, 9],
  [1, 2, 3, 4, 0, 6, 7, 8, 9, 5],
  [2, 3, 4, 0, 1, 7, 8, 9, 5, 6],
  [3, 4, 0, 1, 2, 8, 9, 5, 6, 7],
  [4, 0, 1, 2, 3, 9, 5, 6, 7, 8],
  [5, 9, 8, 7, 6, 0, 4, 3, 2, 1],
  [6, 5, 9, 8, 7, 1, 0, 4, 3, 2],
  [7, 6, 5, 9, 8, 2, 1, 0, 4, 3],
  [8, 7, 6, 5, 9, 3, 2, 1, 0, 4],
  [9, 8, 7, 6, 5, 4, 3, 2, 1, 0],
]
const VP = [
  [0, 1, 2, 3, 4, 5, 6, 7, 8, 9],
  [1, 5, 7, 6, 2, 8, 3, 0, 9, 4],
  [5, 8, 0, 3, 7, 9, 6, 1, 4, 2],
  [8, 9, 1, 6, 0, 4, 3, 5, 2, 7],
  [9, 4, 5, 3, 1, 2, 6, 8, 7, 0],
  [4, 2, 8, 6, 5, 7, 3, 9, 0, 1],
  [2, 7, 9, 3, 8, 0, 6, 4, 1, 5],
  [7, 0, 4, 6, 9, 1, 3, 2, 5, 8],
]
const verhoeffValid = digits =>
  [...digits].reverse().reduce((c, d, i) => VD[c][VP[i % 8][Number(d)]], 0) === 0

// --- DATE & FORM HELPERS ---
const asIsoDate = value =>
  value instanceof Date
    ? `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`
    : String(value || '').slice(0, 10)
export const asDate = value => {
  if (!value) return ''
  const [y, m, d] = String(value).slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d)
}
export const dateText = value => (value ? String(value).slice(0, 10).split('-').reverse().join('/') : '')
export const yesNoOptions = [
  { label: 'No', value: 'No' },
  { label: 'Yes', value: 'Yes' },
]
export const aadhaarOptions = [
  { label: 'Trainee has Aadhaar', value: 'No' },
  { label: 'No Aadhaar (SIDH non-Aadhaar verification)', value: 'Yes' },
]
export const yesNoText = value => (value === null || value === undefined ? '' : Number(value) ? 'Yes' : 'No')
export const blank = value => !String(value ?? '').trim()
export const given = value => value !== null && value !== undefined && value !== ''
export const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
export const notes = (name, label, lines) => ({ name, label, type: 'info', lines })
export const dateOfBirthHintFor = (values, references) => {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const cutoff = SESSION_AGE_CUTOFFS[Number(batch?.dgt_session)]
  return dateOfBirthHint(cutoff?.date, batch?.training_start_date)
}

// --- REGULATORY CONDITIONS ---
export const casteCertificateNeeded = values => ['SC', 'ST', 'BC', 'EBC', 'RCG'].includes(values.state_reservation_category)
export const ewsCertificateNeeded = values =>
  values.economically_weaker_section === 'Yes' || values.state_reservation_category === 'EWS'
export const iticatSource = values => values.admission_source === 'ITICAT_COUNSELLING'
export const notIticat = values => !values.admission_source || values.admission_source === 'MANAGEMENT'
export const correspondenceHidden = values => values.corr_same_as_permanent !== 'No'
export const bankFields = ['bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_number']

export function apaarFormNeeded(values) {
  const born = asIsoDate(values.date_of_birth)
  if (!born || !String(values.apaar_id || '').trim() || values.apaar_consent !== 'Yes') return false
  const on = asIsoDate(values.admitted_on) || indiaDate.format(new Date())
  return born > `${Number(on.slice(0, 4)) - 18}${on.slice(4)}`
}
export const apaarFormSigned = values => apaarFormNeeded(values) && values.apaar_consent_form_attached === 'Yes'

// --- BIHAR STATE CATEGORY & V2 VALIDATION ---
export const stateCategoryOptions = [
  { label: 'UR (Unreserved)', value: 'UR' },
  { label: 'EWS', value: 'EWS' },
  { label: 'BC', value: 'BC' },
  { label: 'EBC', value: 'EBC' },
  { label: 'RCG (Reserved Category Girls)', value: 'RCG' },
  { label: 'SC', value: 'SC' },
  { label: 'ST', value: 'ST' },
]

function stateCategoryError(values) {
  const state = values.state_reservation_category
  if (state && !values.bihar_domicile) return 'Answer whether the trainee is a Bihar permanent resident.'
  if (!state && values.bihar_domicile) return 'Choose the Bihar reservation category, or clear the Bihar permanent resident answer.'
  if (!state || !values.category) return ''
  if (state === 'RCG' && values.gender && values.gender !== 'FEMALE')
    return 'RCG applies only to female trainees.'
  if ((state === 'SC') !== (values.category === 'SC'))
    return 'SC must match in both SIDH and Bihar reservation categories.'
  if ((state === 'ST') !== (values.category === 'ST'))
    return 'ST must match in both SIDH and Bihar reservation categories.'
  if (state === 'EWS' && !(values.category === 'GENERAL' && values.economically_weaker_section === 'Yes'))
    return 'Bihar EWS requires SIDH category General with EWS = Yes.'
  return ''
}

function formV2Errors(values) {
  // The number on record counts while the other bank details are kept; clearing those three removes the account.
  const bankGiven = bankFields.filter(name => !blank(values[name])).length
    + (blank(values.bank_account_number) && values.bank_on_record && !['bank_account_holder', 'bank_name', 'bank_ifsc'].every(name => blank(values[name])) ? 1 : 0)
  const tooLong = (value, max) => String(value ?? '').trim().length > max
  const tooLongMessage = max => `Use ${max} characters or fewer.`
  const limitedFields = {
    allotment_letter_number: 50, guardian_name: 99, bc_ebc_certificate_number: 100, caste_certificate_authority: 150,
    ews_certificate_number: 50, residential_certificate_number: 50, other_quota_detail: 150, udid_number: 30,
    ews_certificate_authority: 150, residential_certificate_authority: 150,
    medical_certificate_number: 50, medical_certificate_issuer: 150,
    tc_certificate_number: 50, tc_certificate_issuing_school: 150,
    previous_iti_name: 200, previous_iti_trade: 150, previous_iti_session: 50, previous_iti_enrolment_number: 50,
    bank_account_holder: 99, bank_name: 100, apaar_consent_form_reference: 100, declared_by_name: 99, declared_place: 100,
  }
  const lengthErrors = {}
  for (const [name, max] of Object.entries(limitedFields)) {
    if (tooLong(values[name], max)) lengthErrors[name] = tooLongMessage(max)
  }
  for (const prefix of ['perm', 'corr']) {
    for (const [part, max] of Object.entries({
      address_line: 255, village_city: 150, post_office: 100, police_station: 100,
      block_locality: 150, district: 100, state: 100, pin_code: 6,
    })) {
      const name = `${prefix}_${part}`
      if (tooLong(values[name], max)) lengthErrors[name] = tooLongMessage(max)
    }
  }
  const signedAt = asIsoDate(values.apaar_consent_signed_at)
  const dateOfBirth = asIsoDate(values.date_of_birth)
  const today = indiaDate.format(new Date())
  return {
    ...lengthErrors,
    iticat_roll_number:
      values.iticat_roll_number && tooLong(values.iticat_roll_number, 30)
        ? tooLongMessage(30)
        : values.iticat_roll_number && !/^[A-Za-z0-9/-]+$/.test(String(values.iticat_roll_number).trim())
          ? 'Use letters, digits, / and - only.'
          : '',
    iticat_registration_number:
      values.iticat_registration_number && tooLong(values.iticat_registration_number, 30)
        ? tooLongMessage(30)
        : values.iticat_registration_number && !/^[A-Za-z0-9/-]+$/.test(String(values.iticat_registration_number).trim())
          ? 'Use letters, digits, / and - only.'
          : '',
    iticat_rank:
      given(values.iticat_rank) &&
      (!Number.isInteger(Number(values.iticat_rank)) || Number(values.iticat_rank) < 1 || Number(values.iticat_rank) > 4294967295)
        ? 'ITICAT rank is a whole number.'
        : '',
    alternate_mobile:
      values.alternate_mobile &&
      (!/^[6-9][0-9]{9}$/.test(String(values.alternate_mobile)) ||
        String(values.alternate_mobile) === String(values.mobile_number))
        ? '10 digits (6-9 first), different from primary mobile.'
        : '',
    nationality:
      values.nationality && tooLong(values.nationality, 50)
        ? tooLongMessage(50)
        : values.nationality && !/^[A-Za-z ]+$/.test(String(values.nationality).trim())
          ? 'Use English letters only (e.g. Indian).'
          : '',
    bc_ebc_certificate_issue_date:
      casteCertificateNeeded(values) &&
      values.bc_ebc_certificate_issue_date &&
      values.admitted_on &&
      new Date(values.bc_ebc_certificate_issue_date) > new Date(values.admitted_on)
        ? 'Certificate issue date cannot be after admission date.'
        : '',
    ews_certificate_issue_date:
      ewsCertificateNeeded(values) &&
      values.ews_certificate_issue_date &&
      values.admitted_on &&
      new Date(values.ews_certificate_issue_date) > new Date(values.admitted_on)
        ? 'Certificate issue date cannot be after admission date.'
        : '',
    residential_certificate_issue_date:
      values.bihar_domicile === 'Yes' &&
      values.residential_certificate_issue_date &&
      values.admitted_on &&
      new Date(values.residential_certificate_issue_date) > new Date(values.admitted_on)
        ? 'Certificate issue date cannot be after admission date.'
        : '',
    medical_certificate_issue_date:
      values.medical_fitness_certified === 'Yes' &&
      values.medical_certificate_issue_date &&
      values.admitted_on &&
      new Date(values.medical_certificate_issue_date) > new Date(values.admitted_on)
        ? 'Certificate issue date cannot be after admission date.'
        : '',
    tc_certificate_issue_date:
      values.tc_certificate_issue_date &&
      values.admitted_on &&
      new Date(values.tc_certificate_issue_date) > new Date(values.admitted_on)
        ? 'Certificate issue date cannot be after admission date.'
        : '',
    pwd_percentage:
      values.has_disability === 'Yes' &&
      given(values.pwd_percentage) &&
      (Number(values.pwd_percentage) < 1 || Number(values.pwd_percentage) > 100)
        ? 'Enter 1 to 100.'
        : '',
    apaar_consent_signed_at:
      apaarFormNeeded(values) && values.apaar_consent_form_attached === 'Yes' && signedAt &&
      (signedAt > today || (dateOfBirth && signedAt < dateOfBirth))
        ? 'Enter the date the consent form was signed (not in the future).'
        : '',
    bank_ifsc:
      values.bank_ifsc && !/^[A-Z]{4}0[A-Z0-9]{6}$/.test(String(values.bank_ifsc).trim().toUpperCase())
        ? 'IFSC must be 11 characters (e.g. SBIN0001234).'
        : '',
    bank_account_number:
      values.bank_account_number && !/^[0-9]{9,18}$/.test(String(values.bank_account_number).trim())
        ? 'Account number must be 9 to 18 digits.'
        : bankGiven && bankGiven < 4
          ? 'Provide all four bank details or leave all blank.'
          : '',
    bank_account_confirm:
      !blank(values.bank_account_number) &&
      String(values.bank_account_confirm || '').trim() !== String(values.bank_account_number).trim()
        ? 'Account numbers do not match.'
        : '',
  }
}

// --- SECTION 5: DGT & BIHAR QUALIFICATION LOGIC (STRICTLY REGULATORY) ---
export const levelOptions = [
  { label: '8th', value: '8TH' },
  { label: '10th', value: '10TH' },
  { label: '12th', value: '12TH' },
  { label: 'Diploma', value: 'DIPLOMA' },
  { label: 'Graduate and Above', value: 'GRADUATE_AND_ABOVE' },
]
export const cardLevelOptions = [
  { label: '8th', value: '8TH' },
  { label: '10th / Matriculation', value: '10TH' },
  { label: '12th / Intermediate', value: '12TH' },
  { label: 'Diploma', value: 'DIPLOMA' },
  { label: 'Graduation', value: 'GRADUATE_AND_ABOVE' },
  { label: 'Other', value: 'OTHER' },
]
export const levelRank = { '8TH': 1, '10TH': 2, '12TH': 3, DIPLOMA: 3, GRADUATE_AND_ABOVE: 4 }
// Youngest plausible age at passing, by level (same table as the API). Other: level unknown, only birth year + 8.
const levelMinimumAge = { '8TH': 12, '10TH': 14, '12TH': 16, DIPLOMA: 17, GRADUATE_AND_ABOVE: 19 }
export const levelLabel = (value, name = '') =>
  value === 'OTHER' ? (name ? `Other (${name})` : 'Other') : levelOptions.find(item => item.value === value)?.label || value

export const basisOptions = [
  { label: 'Science & Maths', value: 'SCIENCE_MATHEMATICS' },
  { label: 'Vocational (same sector)', value: 'VOCATIONAL_SAME_SECTOR' },
  { label: 'Equivalent qualification', value: 'EQUIVALENT' },
  { label: 'Other subjects', value: 'OTHER' },
]

export const BOARDS = ['BSEB', 'BBOSE', 'CBSE', 'ICSE', 'NIOS']
export const ROLL_CODE_BOARDS = ['BSEB', 'BBOSE']
export const boardOptions = [...BOARDS.map(value => ({ label: value, value })), { label: 'Other', value: 'OTHER' }]
export const boardText = row => (row.board_choice === 'OTHER' ? String(row.board_university || '').trim() : row.board_choice || '')

export const emptyQualification = () => ({
  qualification_level: '',
  qualification_name: '',
  subject_basis: '',
  vocational_subject: '',
  vocational_sector: '',
  equivalence_basis: '',
  board_choice: '',
  board_university: '',
  institution_name: '',
  roll_code: '',
  roll_number: '',
  certificate_number: '',
  passing_year: null,
  result_type: 'MARKS',
  total_marks: null,
  obtained_marks: null,
  cgpa: null,
  grade: '',
  science_obtained: null,
  science_total: null,
  mathematics_obtained: null,
  mathematics_total: null,
  saved_subjects: [],
  mathematics_passed: '',
  science_passed: '',
})

const passedOptions = [
  { label: 'Passed', value: 'Yes' },
  { label: 'Not passed', value: 'No' },
]
export const resultOptions = [
  { label: 'Not recorded (older form)', value: '' },
  { label: 'Marks', value: 'MARKS' },
  { label: 'CGPA', value: 'CGPA' },
  { label: 'Grade', value: 'GRADE' },
  { label: 'Appearing', value: 'APPEARING' },
]
export const byMarks = row => row.result_type === 'MARKS'
export const byCgpa = row => row.result_type === 'CGPA'

const subjectResultsNeeded = (row, values) =>
  values?.entry_subject_rule === 'SCIENCE_MATHEMATICS' &&
  row.subject_basis === 'SCIENCE_MATHEMATICS' &&
  row.result_type !== 'APPEARING'
export const subjectMarksShown = (row, values) =>
  row.qualification_level === '10TH' &&
  values?.entry_subject_rule === 'SCIENCE_MATHEMATICS' &&
  row.result_type !== 'APPEARING'
export const subjectMarksNeeded = (row, values) =>
  subjectMarksShown(row, values) && row.result_type === 'MARKS' && row.subject_basis === 'SCIENCE_MATHEMATICS'

export const MARKED_SUBJECTS = [
  ['Science', 'science'],
  ['Mathematics', 'mathematics'],
]
const savedSubjects = row => {
  try {
    return (typeof row.subject_marks === 'string' ? JSON.parse(row.subject_marks) : row.subject_marks) || []
  } catch {
    return []
  }
}
const markedKey = item => MARKED_SUBJECTS.find(([name]) => name.toLowerCase() === String(item.subject).toLowerCase())?.[1]

export const subjectValues = row => {
  const subjects = savedSubjects(row)
  const tenth = row.qualification_level === '10TH'
  return {
    saved_subjects: subjects,
    ...Object.fromEntries(
      MARKED_SUBJECTS.flatMap(([name, key]) => {
        const saved = tenth && subjects.find(item => String(item.subject).toLowerCase() === name.toLowerCase())
        return [
          [`${key}_obtained`, saved ? Number(saved.obtained_marks) : null],
          [`${key}_total`, saved ? Number(saved.max_marks) : null],
        ]
      })
    ),
  }
}

export const subjectPayload = row =>
  row.result_type === 'APPEARING'
    ? []
    : row.qualification_level !== '10TH'
      ? row.saved_subjects || []
      : (() => {
          const entered = (subject, key) =>
            given(row[`${key}_obtained`]) && given(row[`${key}_total`])
              ? [{ subject, max_marks: Number(row[`${key}_total`]), obtained_marks: Number(row[`${key}_obtained`]) }]
              : []
          const saved = row.saved_subjects || []
          return [
            ...saved.flatMap(item => (markedKey(item) ? entered(item.subject, markedKey(item)) : [item])),
            ...MARKED_SUBJECTS.flatMap(([name, key]) =>
              saved.some(item => markedKey(item) === key) ? [] : entered(name, key)
            ),
          ]
        })()

export const qualificationDetails = [
  {
    name: 'vocational_subject',
    label: 'Vocational subject',
    placeholder: 'As on the marksheet / मार्कशीट के अनुसार',
    required: true,
    when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR',
    max: 150,
  },
  {
    name: 'vocational_sector',
    label: 'Sector of the vocational subject',
    placeholder: 'e.g. Electronics, Automotive',
    required: true,
    when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR',
    max: 100,
  },
  {
    name: 'equivalence_basis',
    label: 'Basis of equivalence',
    placeholder: 'Board / certificate and order making it equivalent',
    required: true,
    when: row => row.subject_basis === 'EQUIVALENT',
    max: 200,
  },
  {
    name: 'mathematics_passed',
    label: 'Mathematics (as on the marksheet)',
    type: 'select',
    options: passedOptions,
    required: true,
    when: subjectResultsNeeded,
  },
  {
    name: 'science_passed',
    label: 'Science (as on the marksheet)',
    type: 'select',
    options: passedOptions,
    required: true,
    when: subjectResultsNeeded,
  },
]
export const textDetails = qualificationDetails.filter(detail => detail.type !== 'select')
export const passedText = value => (value === null || value === undefined || value === '' ? '' : Number(value) ? 'passed' : 'not passed')
export const basisText = row => {
  const label = basisOptions.find(item => item.value === row.subject_basis)?.label || row.subject_basis
  const results = [
    ['Maths', row.mathematics_passed],
    ['Science', row.science_passed],
  ]
    .filter(([, value]) => passedText(value))
    .map(([name, value]) => `${name} ${passedText(value)}`)
  return row.subject_basis === 'VOCATIONAL_SAME_SECTOR' && row.vocational_subject
    ? `${label}: ${row.vocational_subject} (${row.vocational_sector})`
    : row.subject_basis === 'EQUIVALENT' && row.equivalence_basis
      ? `${label}: ${row.equivalence_basis}`
      : results.length
        ? `${label} (${results.join(', ')})`
        : label
}

export const savedResult = row => ({
  total_marks: byMarks(row) && given(row.total_marks) ? Number(row.total_marks) : null,
  obtained_marks: byMarks(row) && given(row.obtained_marks) ? Number(row.obtained_marks) : null,
  cgpa: byCgpa(row) && given(row.cgpa) ? Number(row.cgpa) : null,
})
export const percentText = row => resultPercent({ ...row, ...savedResult(row), board_university: boardText(row) })
export const resultText = row => (row.result_type === 'APPEARING' ? 'Appearing (result awaited)' : row.grade ? `Grade ${row.grade}` : '')

const qualificationErrorFor = (index, row, message) =>
  `Qualification #${index + 1}${row.qualification_level ? ` (${levelLabel(row.qualification_level)})` : ''}: ${message}`

function qualificationError(values, birthDate) {
  const rows = values.qualifications || []
  const year = Number(indiaDate.format(new Date()).slice(0, 4))
  const birthYear = Number(String(birthDate).slice(0, 4)) || 1900
  if (!rows.length) return 'Add the qualification used for trade eligibility.'

  for (const [index, row] of rows.entries()) {
    const marksGiven = byMarks(row) ? [row.total_marks, row.obtained_marks].filter(given).length : 0
    const lastYear = year + (row.result_type === 'APPEARING' ? 1 : 0)
    if (!row.qualification_level || !row.subject_basis || !row.board_choice || !row.passing_year) {
      return qualificationErrorFor(index, row, 'Level, subjects, board / university and passing year are required.')
    }
    if (row.qualification_level === 'OTHER' && !String(row.qualification_name || '').trim()) {
      return qualificationErrorFor(index, row, 'Enter the name of the Other qualification.')
    }
    if (String(row.qualification_name || '').trim().length > 100) {
      return qualificationErrorFor(index, row, 'Qualification name: 100 characters or fewer.')
    }
    if (!boardText(row)) return qualificationErrorFor(index, row, 'Enter the name of the board / university.')
    if (boardText(row).length > 150) return qualificationErrorFor(index, row, 'Board / University: 150 characters or fewer.')
    if (String(row.institution_name || '').trim().length > 150) {
      return qualificationErrorFor(index, row, 'School / institute: 150 characters or fewer.')
    }
    if (String(row.roll_code || '').trim().length > 20) return qualificationErrorFor(index, row, 'Roll code: 20 characters or fewer.')
    if (String(row.roll_number || '').trim().length > 50) return qualificationErrorFor(index, row, 'Roll number: 50 characters or fewer.')
    const firstYear = birthYear + (levelMinimumAge[row.qualification_level] ?? 8)
    if (firstYear > lastYear) {
      return qualificationErrorFor(index, row, 'Check the date of birth. The applicant is too young for this examination.')
    }
    if (row.passing_year < firstYear || row.passing_year > lastYear) {
      return qualificationErrorFor(index, row, `Passing year must be between ${firstYear} and ${lastYear}.`)
    }
    if (String(row.certificate_number || '').trim().length > 50) {
      return qualificationErrorFor(index, row, 'Certificate number: 50 characters or fewer.')
    }
    if (blank(row.roll_number) && blank(row.certificate_number)) {
      return qualificationErrorFor(index, row, 'Enter the roll number or the certificate number.')
    }
    if (byCgpa(row) && given(row.cgpa) && !(Number(row.cgpa) > 0 && Number(row.cgpa) <= 10)) {
      return qualificationErrorFor(index, row, 'CGPA must be greater than 0 and at most 10.')
    }
    if (row.result_type === 'GRADE' && String(row.grade || '').trim().length > 20) {
      return qualificationErrorFor(index, row, 'Grade: 20 characters or fewer.')
    }

    for (const detail of qualificationDetails.filter(item => item.when(row, values))) {
      if (detail.type === 'select') {
        if (!row[detail.name]) {
          return qualificationErrorFor(index, row, `Choose whether ${detail.label.split(' (')[0]} was passed.`)
        }
        continue
      }
      const answer = String(row[detail.name] || '').trim()
      if (!answer) return qualificationErrorFor(index, row, `Enter the ${detail.label.toLowerCase()}.`)
      if (answer.length > detail.max) return qualificationErrorFor(index, row, `${detail.label}: ${detail.max} characters or fewer.`)
    }

    if (byMarks(row) && marksGiven < 2) {
      return qualificationErrorFor(index, row, 'Enter the total and obtained marks, or choose another result type.')
    }
    if (marksGiven === 2) {
      const totalMarks = Number(row.total_marks)
      if (!(totalMarks >= 0.01 && totalMarks <= 99999.99)) {
        return qualificationErrorFor(index, row, 'Total marks must be between 0.01 and 99999.99.')
      }
      if (Number(row.obtained_marks) > totalMarks) {
        return qualificationErrorFor(index, row, 'Obtained marks cannot exceed total marks.')
      }
    }

    // Marks entered for the 10th are still sent after the batch changes to a trade that does not ask for them.
    // Validate them whenever they are present, not only while the fields are on screen.
    const subjectMarksEntered = MARKED_SUBJECTS.some(
      ([, key]) => given(row[`${key}_obtained`]) || given(row[`${key}_total`])
    )
    if (row.qualification_level === '10TH' && row.result_type !== 'APPEARING'
      && (subjectMarksShown(row, values) || subjectMarksEntered)) {
      for (const [name, key] of MARKED_SUBJECTS) {
        const marks = [row[`${key}_obtained`], row[`${key}_total`]]
        if (marks.filter(given).length === 1 || (subjectMarksNeeded(row, values) && !marks.every(given))) {
          return qualificationErrorFor(index, row, `Enter the ${name} marks of the 10th, obtained and total.`)
        }
        if (marks.every(given)) {
          if (Number(marks[1]) > 999.99) {
            return qualificationErrorFor(index, row, `${name} marks: total marks must be at most 999.99.`)
          }
          if (Number(marks[1]) <= 0 || Number(marks[0]) > Number(marks[1])) {
            return qualificationErrorFor(index, row, `${name} marks: obtained marks cannot exceed total marks.`)
          }
          if (row[`${key}_passed`] === 'Yes' && (Number(marks[0]) / Number(marks[1])) * 100 < 30) {
            return qualificationErrorFor(index, row, `${name}: marks below 30% cannot be marked Passed.`)
          }
        }
      }
    }
  }

  const seen = new Set()
  for (const [index, row] of rows.entries()) {
    if (row.qualification_level && seen.has(row.qualification_level)) {
      return qualificationErrorFor(index, row, 'This level is already recorded in another card.')
    }
    seen.add(row.qualification_level)
  }
  return ''
}

function eligibilityError(values, batch) {
  const row = (values.qualifications || []).find(
    item => item.qualification_level && item.qualification_level === values.eligibility_qualification
  )
  if (!row || !batch?.entry_qualification_level) return ''
  if (row.qualification_level === 'OTHER' && row.subject_basis !== 'EQUIVALENT') {
    return 'An Other qualification counts for trade eligibility only as an equivalent qualification.'
  }
  if (levelRank[row.qualification_level] < levelRank[batch.entry_qualification_level]) {
    return `${batch.trade_name} requires ${batch.entry_qualification}.`
  }
  if (row.qualification_level === 'DIPLOMA' && batch.entry_qualification_level === '12TH' && row.subject_basis !== 'EQUIVALENT') {
    return 'A Diploma is accepted for a 12th-entry trade only as an equivalent qualification.'
  }
  if (batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'OTHER') {
    return `${batch.trade_name} requires Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.`
  }
  const failed = [
    ['Mathematics', row.mathematics_passed],
    ['Science', row.science_passed],
  ]
    .filter(([, value]) => value === 'No')
    .map(([name]) => name)
  if (batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'SCIENCE_MATHEMATICS' && failed.length) {
    return `${batch.trade_name} requires Science and Mathematics passed; ${failed.join(' and ')} not passed.`
  }
  return ''
}

// An equivalent / Other qualification or a same-sector vocational subject needs the Principal's certificate
// check (the same rule as admissionDecision()). An approved edit keeps the approval, so when it changes one of
// these facts the Principal has to confirm the new basis; the server applies the same comparison.
function eligibilityVerificationNeeded(values) {
  const row = (values.qualifications || []).find(item => item.qualification_level === values.eligibility_qualification)
  if (!row) return false
  return row.qualification_level === 'OTHER'
    || row.subject_basis === 'EQUIVALENT'
    || (values.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'VOCATIONAL_SAME_SECTOR')
}
export const eligibilityVerificationSignature = row => {
  // The saved row carries the board in board_university; the form splits it into board_choice and
  // board_university (only for Other). Read both forms as the same board name.
  const board = row?.board_choice ? (row.board_choice === 'OTHER' ? row.board_university : row.board_choice) : row?.board_university
  return [
    row?.qualification_level, row?.qualification_name, row?.subject_basis, row?.equivalence_basis,
    row?.vocational_subject, row?.vocational_sector, board, row?.institution_name,
    row?.passing_year, row?.roll_code, row?.roll_number, row?.certificate_number,
  ]
    .map(value => String(value ?? ''))
    .join('\u001f')
}
export function eligibilityNeedsFreshVerification(values) {
  if (!values.approved_edit || !eligibilityVerificationNeeded(values)) return false
  const row = (values.qualifications || []).find(item => item.qualification_level === values.eligibility_qualification)
  return !values.original_eligibility_verified
    || eligibilityVerificationSignature(row) !== String(values.original_eligibility_signature || '')
}

// The trade's minimum/maximum age is checked on the session start date, exactly as the API does.
const isoYearsBefore = (iso, years) => {
  const [year, month, day] = String(iso).slice(0, 10).split('-').map(Number)
  return new Date(Date.UTC(year - years, month - 1, day)).toISOString().slice(0, 10)
}

// --- MASTER FORM VALIDATION ---
export function validateApplication(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const today = indiaDate.format(new Date())
  const sessionCode = String(values.dgt_session_code || '')
  const admittedOn = asIsoDate(values.admitted_on)
  const birthDate = asIsoDate(values.date_of_birth)
  const ageCutoff = SESSION_AGE_CUTOFFS[Number(batch?.dgt_session)]
  const trainingStart = batch?.training_start_date ? String(batch.training_start_date).slice(0, 10) : ''
  let tradeAgeError = ''
  if (trainingStart && birthDate) {
    const minimumAge = batch.minimum_age_years
    const maximumAge = batch.maximum_age_years
    if (minimumAge !== null && minimumAge !== undefined && minimumAge !== ''
      && birthDate > isoYearsBefore(trainingStart, Number(minimumAge))) {
      tradeAgeError = `${batch.trade_name} requires a minimum age of ${minimumAge} years on the session start date ${dateText(trainingStart)}.`
    } else if (maximumAge !== null && maximumAge !== undefined && maximumAge !== ''
      && birthDate <= isoYearsBefore(trainingStart, Number(maximumAge) + 1)) {
      tradeAgeError = `${batch.trade_name} allows a maximum age of ${maximumAge} years on the session start date ${dateText(trainingStart)}.`
    }
  }

  return {
    dgt_session_code:
      sessionCode.length > 20
        ? 'Use 20 characters or fewer.'
        : batch && sessionCode !== batch.dgt_session_code
          ? `CTS Session ${sessionLabel(batch.dgt_session)} uses session code ${batch.dgt_session_code}.`
          : '',
    date_of_birth:
      birthDate && admittedOn && birthDate > admittedOn
        ? 'Date of birth cannot be after the admission date.'
        : ageCutoff && birthDate && birthDate > ageCutoff.date
          ? `Trainee must be at least 14 on ${ageCutoff.label}.`
          : tradeAgeError,
    email: String(values.email || '').length > 254 ? 'Use 254 characters or fewer.' : '',
    admitted_on:
      admittedOn &&
      (admittedOn > today ||
        (batch?.admission_start_date && admittedOn < batch.admission_start_date) ||
        (batch?.dgt_session && admittedOn < `${batch.dgt_session}-01-01`) ||
        (batch?.admission_end_date && admittedOn > batch.admission_end_date))
        ? 'Enter a date in the year of the batch’s session, within its admission window and no later than today.'
        : '',
    economically_weaker_section:
      values.economically_weaker_section === 'Yes' && values.category && values.category !== 'GENERAL'
        ? 'EWS applies only to the General (unreserved) category.'
        : '',
    state_reservation_category: stateCategoryError(values),
    trainee_type:
      values.trainee_type === 'DST' && values.is_dual_mode === 'No'
        ? 'This batch is not affiliated under DST. Choose Regular (CTS).'
        : values.trainee_type === 'REGULAR' && values.is_dual_mode === 'Yes'
          ? 'This batch is affiliated under DST. Choose DST.'
          : '',
    uid_number:
      values.uid_number &&
      (!/^[2-9][0-9]{11}$/.test(String(values.uid_number)) || !verhoeffValid(String(values.uid_number)))
        ? 'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit).'
        : '',
    apaar_id:
      values.apaar_id && !/^[0-9]{12}$/.test(String(values.apaar_id).trim()) ? 'APAAR ID must be 12 digits.' : '',
    apaar_consent:
      values.apaar_id && values.apaar_consent !== 'Yes'
        ? 'APAAR ID can be saved only with the trainee’s separate consent.'
        : '',
    perm_pin_code:
      values.perm_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.perm_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    corr_pin_code:
      values.corr_same_as_permanent === 'No' &&
      values.corr_pin_code &&
      !/^[1-9][0-9]{5}$/.test(String(values.corr_pin_code))
        ? 'Enter a 6-digit PIN code.'
        : '',
    // The first card is the one counted for the trade, so its trade check is shown on the cards.
    qualifications: qualificationError(values, birthDate) || eligibilityError(values, batch),
    // SIDH gets this level, so for an Other qualification it has to meet the trade.
    highest_qualification:
      values.eligibility_qualification === 'OTHER' && levelRank[values.highest_qualification] < levelRank[batch?.entry_qualification_level]
        ? `${batch.trade_name} requires ${batch.entry_qualification}.`
        : '',
    declaration_accepted: '',
    ...formV2Errors(values),
    apaar_consent_form_attached:
      apaarFormNeeded(values) && values.apaar_consent_form_attached === 'No'
        ? 'A trainee under 18 needs the signed consent form to give an APAAR ID; leave APAAR ID blank until then.'
        : '',
    ...Object.fromEntries(
      ['full_name', 'father_guardian_name', 'mother_name', 'guardian_name']
        .filter(name => values[name] && (String(values[name]).trim().length > 99
          || !/^[A-Za-z \u2013'.-]+$/.test(String(values[name]).trim())))
        .map(name => [name, 'Names must use English letters and DGT-allowed punctuation, within 99 characters.'])
    ),
  }
}
