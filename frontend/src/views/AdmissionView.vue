<script setup>
import { can, session } from '../lib/session'
import { apiGet, apiMutate } from '../lib/api'
import RecordDraft from '../components/RecordDraft.vue'
import { admissionBatchAvailable, vacantSeats } from '../lib/seats'
import { field, text, select } from '../lib/fields'
import { codeLabel, sessionLabel } from '../lib/labels'
import { studentPermissionChoices } from '../lib/permissions'
import { bilingual, bilingualText, dateOfBirthHint } from '../lib/admissionHindi'
import { ref } from 'vue'
import { rupee } from '../lib/datetime'
import { useRoute } from 'vue-router'
import {
  requiredDocuments,
  resultPercent,
  subjectMarksText,
  printAdmissionForm,
  UNDERTAKING_POINTS,
  DECLARATION_POINTS,
  ANTI_RAGGING_POINTS,
  SOURCE_LABELS,
  ROUND_LABELS,
  TRAINEE_TYPES,
  traineeType,
  traineeTypeText,
} from '../lib/admissionPrint'

const indiaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' })
const SESSION_AGE_CUTOFFS = {
  2025: { date: '2011-09-01', label: '1 September 2025' },
  2026: { date: '2012-08-17', label: '17 August 2026' },
}
const route = useRoute()
const routeBatchId = () => {
  const value = Number(route.query.batch_id)
  return Number.isInteger(value) && value > 0 ? value : null
}
// A batch filter in the URL narrows the register (and every server-searched admission picker) to that batch.
const admissionEndpoint = id => {
  if (!id) return null
  const batchId = routeBatchId()
  return `/api/institutes/${id}/admissions${batchId ? `?batch_id=${batchId}` : ''}`
}
const reviewEndpoint = id => {
  const base = admissionEndpoint(id)
  return base ? `${base}${base.includes('?') ? '&' : '?'}admission_status=PENDING,CORRECTION_REQUIRED` : null
}
const enrollmentEnded = row => ['WITHDRAWN', 'CANCELLED'].includes(row.enrollment_status)
const editableAdmission = row =>
  !row.prn &&
  !enrollmentEnded(row) &&
  (row.admission_status === 'APPROVED'
    ? ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status)
    : ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status) &&
      ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status))

// --- VERHOEFF AADHAAR CHECKSUM ---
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
const asDate = value => {
  if (!value) return ''
  const [y, m, d] = String(value).slice(0, 10).split('-').map(Number)
  return new Date(y, m - 1, d)
}
const dateText = value => (value ? String(value).slice(0, 10).split('-').reverse().join('/') : '')
const yesNoOptions = [
  { label: 'No', value: 'No' },
  { label: 'Yes', value: 'Yes' },
]
const aadhaarOptions = [
  { label: 'Trainee has Aadhaar', value: 'No' },
  { label: 'No Aadhaar (SIDH non-Aadhaar verification)', value: 'Yes' },
]
const yesNoText = value => (value === null || value === undefined ? '' : Number(value) ? 'Yes' : 'No')
const blank = value => !String(value ?? '').trim()
const given = value => value !== null && value !== undefined && value !== ''
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
const notes = (name, label, lines) => ({ name, label, type: 'info', lines })
const dateOfBirthHintFor = (values, references) => {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const cutoff = SESSION_AGE_CUTOFFS[Number(batch?.dgt_session)]
  return dateOfBirthHint(cutoff?.date, batch?.training_start_date)
}

// --- REGULATORY CONDITIONS ---
const casteCertificateNeeded = values => ['SC', 'ST', 'BC', 'EBC', 'RCG'].includes(values.state_reservation_category)
const ewsCertificateNeeded = values =>
  values.economically_weaker_section === 'Yes' || values.state_reservation_category === 'EWS'
const iticatSource = values => values.admission_source === 'ITICAT_COUNSELLING'
const notIticat = values => !values.admission_source || values.admission_source === 'MANAGEMENT'
const correspondenceHidden = values => values.corr_same_as_permanent !== 'No'
const bankFields = ['bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_number']

function apaarFormNeeded(values) {
  const born = asIsoDate(values.date_of_birth)
  if (!born || !String(values.apaar_id || '').trim() || values.apaar_consent !== 'Yes') return false
  const on = asIsoDate(values.admitted_on) || indiaDate.format(new Date())
  return born > `${Number(on.slice(0, 4)) - 18}${on.slice(4)}`
}
const apaarFormSigned = values => apaarFormNeeded(values) && values.apaar_consent_form_attached === 'Yes'

// --- BIHAR STATE CATEGORY & V2 VALIDATION ---
const stateCategoryOptions = [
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
  const bankGiven = bankFields.filter(name => !blank(values[name])).length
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
const levelOptions = [
  { label: '8th', value: '8TH' },
  { label: '10th', value: '10TH' },
  { label: '12th', value: '12TH' },
  { label: 'Diploma', value: 'DIPLOMA' },
  { label: 'Graduate and Above', value: 'GRADUATE_AND_ABOVE' },
]
const cardLevelOptions = [
  { label: '8th', value: '8TH' },
  { label: '10th / Matriculation', value: '10TH' },
  { label: '12th / Intermediate', value: '12TH' },
  { label: 'Diploma', value: 'DIPLOMA' },
  { label: 'Graduation', value: 'GRADUATE_AND_ABOVE' },
  { label: 'Other', value: 'OTHER' },
]
const levelRank = { '8TH': 1, '10TH': 2, '12TH': 3, DIPLOMA: 3, GRADUATE_AND_ABOVE: 4 }
// Youngest plausible age at passing, by level (same table as the API). Other: level unknown, only birth year + 8.
const levelMinimumAge = { '8TH': 12, '10TH': 14, '12TH': 16, DIPLOMA: 17, GRADUATE_AND_ABOVE: 19 }
const levelLabel = (value, name = '') =>
  value === 'OTHER' ? (name ? `Other (${name})` : 'Other') : levelOptions.find(item => item.value === value)?.label || value

const basisOptions = [
  { label: 'Science & Maths', value: 'SCIENCE_MATHEMATICS' },
  { label: 'Vocational (same sector)', value: 'VOCATIONAL_SAME_SECTOR' },
  { label: 'Equivalent qualification', value: 'EQUIVALENT' },
  { label: 'Other subjects', value: 'OTHER' },
]

const BOARDS = ['BSEB', 'BBOSE', 'CBSE', 'ICSE', 'NIOS']
const ROLL_CODE_BOARDS = ['BSEB', 'BBOSE']
const boardOptions = [...BOARDS.map(value => ({ label: value, value })), { label: 'Other', value: 'OTHER' }]
const boardText = row => (row.board_choice === 'OTHER' ? String(row.board_university || '').trim() : row.board_choice || '')

const emptyQualification = () => ({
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
const resultOptions = [
  { label: 'Not recorded (older form)', value: '' },
  { label: 'Marks', value: 'MARKS' },
  { label: 'CGPA', value: 'CGPA' },
  { label: 'Grade', value: 'GRADE' },
  { label: 'Appearing', value: 'APPEARING' },
]
const byMarks = row => row.result_type === 'MARKS'
const byCgpa = row => row.result_type === 'CGPA'

const subjectResultsNeeded = (row, values) =>
  values?.entry_subject_rule === 'SCIENCE_MATHEMATICS' &&
  row.subject_basis === 'SCIENCE_MATHEMATICS' &&
  row.result_type !== 'APPEARING'
const subjectMarksShown = (row, values) =>
  row.qualification_level === '10TH' &&
  values?.entry_subject_rule === 'SCIENCE_MATHEMATICS' &&
  row.result_type !== 'APPEARING'
const subjectMarksNeeded = (row, values) =>
  subjectMarksShown(row, values) && row.result_type === 'MARKS' && row.subject_basis === 'SCIENCE_MATHEMATICS'

const MARKED_SUBJECTS = [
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

const subjectValues = row => {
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

const subjectPayload = row =>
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

const qualificationDetails = [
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
const textDetails = qualificationDetails.filter(detail => detail.type !== 'select')
const passedText = value => (value === null || value === undefined || value === '' ? '' : Number(value) ? 'passed' : 'not passed')
const basisText = row => {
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

const savedResult = row => ({
  total_marks: byMarks(row) && given(row.total_marks) ? Number(row.total_marks) : null,
  obtained_marks: byMarks(row) && given(row.obtained_marks) ? Number(row.obtained_marks) : null,
  cgpa: byCgpa(row) && given(row.cgpa) ? Number(row.cgpa) : null,
})
const percentText = row => resultPercent({ ...row, ...savedResult(row), board_university: boardText(row) })
const resultText = row => (row.result_type === 'APPEARING' ? 'Appearing (result awaited)' : row.grade ? `Grade ${row.grade}` : '')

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
const eligibilityVerificationSignature = row => {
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
function eligibilityNeedsFreshVerification(values) {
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
function validateApplication(values, references) {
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
      tradeAgeError = `${batch.trade_name} requires a minimum age of ${minimumAge} years on the session start date ${trainingStart}.`
    } else if (maximumAge !== null && maximumAge !== undefined && maximumAge !== ''
      && birthDate <= isoYearsBefore(trainingStart, Number(maximumAge) + 1)) {
      tradeAgeError = `${batch.trade_name} allows a maximum age of ${maximumAge} years on the session start date ${trainingStart}.`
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
        : ageCutoff && birthDate && birthDate >= ageCutoff.date
          ? `Trainee must be older than 14 on ${ageCutoff.label}.`
          : tradeAgeError,
    email: String(values.email || '').length > 254 ? 'Use 254 characters or fewer.' : '',
    admitted_on:
      admittedOn &&
      (admittedOn > today ||
        (batch?.admission_start_date && admittedOn < batch.admission_start_date) ||
        (batch?.admission_end_date && admittedOn > batch.admission_end_date))
        ? 'Enter a date within the intake admission window and no later than today.'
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

// --- BATCH & QUALIFICATION AUTO-DERIVATION ---
const batchTraineeType = (values, batch) =>
  values.trainee_type_batch === batch.id
    ? {}
    : {
        trainee_type_batch: batch.id,
        ...(values.trainee_type === 'PRIVATE'
          ? {}
          : { trainee_type: traineeType('TRAINEE', batch.is_dst_affiliated) }),
      }

function autoFillQualificationFromBatch(values, batch) {
  const rows = [...(values.qualifications || [])]
  if (!rows.length) return {}

  // The first card is filled from the trade's entry qualification. If the batch changes while that card is still
  // exactly as it was filled (nothing typed into it), it follows the new trade; once staff edit it, it is theirs.
  const level = batch?.entry_qualification_level
  const untouched = values.auto_qualification && values.auto_qualification === JSON.stringify(rows[0])
  if (level && (!rows[0].qualification_level || (untouched && rows[0].qualification_level !== level))) {
    rows[0] = {
      ...(untouched ? emptyQualification() : rows[0]),
      qualification_level: level,
      subject_basis:
        level === '10TH' && batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' ? 'SCIENCE_MATHEMATICS' : 'OTHER',
    }
    return { qualifications: rows, eligibility_qualification: level, auto_qualification: JSON.stringify(rows[0]) }
  }

  // The first card is the qualification counted for the trade; the cards after it are optional higher ones.
  const first = rows[0].qualification_level || ''
  return first === values.eligibility_qualification ? {} : { eligibility_qualification: first }
}

function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const institute = session.activeInstitute
  const base = { info_mis_code: [institute?.official_name, institute?.mis_code].filter(Boolean).join(' · ') }
  if (!batch) {
    return {
      ...base,
      info_trade: '',
      info_shift: '',
      info_unit: '',
      info_intake: '',
      info_duration: '',
      dgt_session_code: '',
      is_dual_mode: '',
      info_window: '',
      info_entry: '',
      entry_subject_rule: '',
    }
  }
  const vacant = vacantSeats(batch)
  return {
    ...base,
    info_trade: batch.trade_name,
    info_shift: batch.shift_name,
    info_unit: String(batch.unit_number),
    info_intake: `CTS ${sessionLabel(batch.dgt_session)} · ${batch.training_pattern_label} · from ${dateText(batch.training_start_date)}`,
    info_duration: batch.duration_months ? `${batch.duration_months} months` : '',
    dgt_session_code: batch.dgt_session_code,
    is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
    ...batchTraineeType(values, batch),
    info_window: `${batch.admission_start_date ? `Admissions ${dateText(batch.admission_start_date)} to` : 'Up to'} ${dateText(batch.admission_end_date)} · ${vacant} of ${batch.seat_capacity} seats vacant`,
    info_entry: [batch.entry_qualification, batch.entry_subjects].filter(Boolean).join(' · ') || 'Not recorded for this trade',
    entry_subject_rule: batch.entry_subject_rule || '',
    ...autoFillQualificationFromBatch(values, batch),
  }
}

// --- RE-ADMISSION & PREFILL ---
const addressFields = [
  'address_line',
  'village_city',
  'post_office',
  'police_station',
  'block_locality',
  'district',
  'state',
  'pin_code',
]
const reusedFields = [
  'full_name',
  'mobile_number',
  'alternate_mobile',
  'gender',
  'father_guardian_name',
  'mother_name',
  'guardian_name',
  'marital_status',
  'blood_group',
  'nationality',
  'religion',
  'email',
  'category',
  'state_reservation_category',
  'highest_qualification',
  'pwd_category',
  'udid_number',
  ...bankFields,
  ...addressFields.flatMap(part => [`perm_${part}`, `corr_${part}`]),
  'apaar_id',
]

const savedTraineeValues = row => ({
  ...Object.fromEntries(reusedFields.map(name => [name, row[name] ?? ''])),
  has_disability: yesNoText(row.has_disability),
  economically_weaker_section: yesNoText(row.economically_weaker_section),
  bihar_domicile: yesNoText(row.bihar_domicile),
  corr_same_as_permanent: yesNoText(row.corr_same_as_permanent),
  apaar_consent: row.apaar_id ? 'Yes' : 'No',
  apaar_consent_form_attached: row.apaar_consent_form_reference ? 'Yes' : '',
  apaar_consent_form_reference: row.apaar_consent_form_reference || '',
  apaar_consent_signed_at: asDate(row.apaar_consent_signed_at),
  apaar_consent_signed_by: row.apaar_consent_signed_by || '',
  uid_number: '',
  // The API reports a masked Aadhaar or the placeholder "Not given"; only a real masked number means one is on record.
  uid_on_record: row.uid_masked && row.uid_masked !== 'Not given' ? row.uid_masked : '',
  original_aadhaar_recorded: row.uid_masked && row.uid_masked !== 'Not given' ? 'Yes' : '',
  aadhaar_not_available: yesNoText(row.aadhaar_not_available) || 'No',
  pwd_percentage: row.pwd_percentage === null || row.pwd_percentage === undefined ? null : Number(row.pwd_percentage),
  bank_account_confirm: row.bank_account_number || '',
  nationality: row.nationality || 'Indian',
  // The card used for trade eligibility comes first: the form counts the first card for the trade.
  qualifications: row.qualifications?.length
    ? [...row.qualifications]
      .sort((a, b) => (b.qualification_level === row.eligibility_qualification) - (a.qualification_level === row.eligibility_qualification))
      .map(item => ({
        ...emptyQualification(),
        ...item,
        ...subjectValues(item),
        institution_name: item.institution_name || '',
        qualification_name: item.qualification_name || '',
        roll_code: item.roll_code || '',
        grade: item.grade || '',
        board_choice: BOARDS.includes(item.board_university)
          ? item.board_university
          : item.board_university
            ? 'OTHER'
            : '',
        board_university: BOARDS.includes(item.board_university) ? '' : item.board_university || '',
        passing_year: Number(item.passing_year),
        roll_number: item.roll_number ?? '',
        certificate_number: item.certificate_number ?? '',
        result_type: item.result_type || (given(item.cgpa) ? 'CGPA' : given(item.total_marks) || given(item.obtained_marks) ? 'MARKS' : ''),
        cgpa: given(item.cgpa) ? Number(item.cgpa) : null,
        mathematics_passed: yesNoText(item.mathematics_passed),
        science_passed: yesNoText(item.science_passed),
        total_marks: item.total_marks === null ? null : Number(item.total_marks),
        obtained_marks: item.obtained_marks === null ? null : Number(item.obtained_marks),
      }))
    : [emptyQualification()],
})

// The highest qualification is never typed: it is the highest card recorded (12th and Diploma rank equal; the later
// one wins). An "Other" card has no known level and does not count.
function highestValues(values) {
  const best = (values.qualifications || [])
    .filter(row => levelRank[row.qualification_level])
    .reduce((top, row) => (!top || levelRank[row.qualification_level] > levelRank[top.qualification_level]
      || (levelRank[row.qualification_level] === levelRank[top.qualification_level] && Number(row.passing_year) > Number(top.passing_year))
      ? row : top), null)
  const level = best?.qualification_level || ''
  return {
    highest_qualification: level,
    highest_qualification_text: bilingualText(level ? levelLabel(level) : 'Add a qualification card below'),
  }
}
const withHighest = derive => (values, references) => {
  const derived = derive(values, references)
  if (derived && typeof derived.then === 'function') {
    return derived.then(found => ({ ...(found || {}), ...highestValues({ ...values, ...(found || {}) }) }))
  }
  return { ...(derived || {}), ...highestValues({ ...values, ...(derived || {}) }) }
}

function applicationValues(values, references) {
  const fromBatch = batchValues(values, references)
  const studentId = Number(values.reuse_student_id)
  if (!studentId) {
    return values.prefilled_student_id
      ? {
          ...fromBatch,
          ...Object.fromEntries(reusedFields.map(name => [name, ''])),
          uid_number: '',
          uid_on_record: '',
          original_aadhaar_recorded: '',
          date_of_birth: null,
          has_disability: 'No',
          economically_weaker_section: 'No',
          bihar_domicile: '',
          corr_same_as_permanent: 'Yes',
          apaar_consent: 'No',
          marital_status: 'UNMARRIED',
          apaar_consent_form_attached: '',
          apaar_consent_form_reference: '',
          apaar_consent_signed_at: '',
          apaar_consent_signed_by: '',
          aadhaar_not_available: 'No',
          pwd_percentage: null,
          bank_account_confirm: '',
          nationality: 'Indian',
          qualifications: [emptyQualification()],
          eligibility_qualification: '',
          prefilled_student_id: null,
        }
      : fromBatch
  }
  if (values.prefilled_student_id === studentId) return fromBatch
  const admissionId = references.reuse_student_id?.find(item => Number(item.value) === studentId)?.source?.id
  if (!admissionId) return fromBatch
  return apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${admissionId}`).then(({ data: row }) => {
    if (Number(values.reuse_student_id) !== studentId) return null
    return {
      ...fromBatch,
      ...savedTraineeValues(row),
      date_of_birth: asDate(row.date_of_birth),
      corr_same_as_permanent: yesNoText(row.corr_same_as_permanent) || 'Yes',
      prefilled_student_id: studentId,
    }
  })
}

// --- 9 REGULATORY SECTIONS DEFINITION ---
const addressGroup = (prefix, hidden) =>
  addressFields.map(part => ({
    ...field(
      `${prefix}_${part}`,
      {
        address_line: 'Address line (house, street)',
        village_city: 'Village / Mohalla / City',
        post_office: 'Post Office',
        police_station: 'Police Station (Thana)',
        block_locality: 'Block / Locality',
        district: 'District',
        state: 'State',
        pin_code: 'PIN Code',
      }[part],
      'text',
      false,
      [],
      part === 'block_locality' ? 'Optional' : ''
    ),
    ...(hidden ? { hidden } : {}),
    ...(part === 'address_line' ? { wide: true } : {}),
  }))

const sourceFields = [
  {
    ...select(
      'admission_source',
      'Admission source',
      Object.entries(SOURCE_LABELS).map(([value, label]) => ({ label, value })),
      false
    ),
    showClear: true,
    group: 'Admission source · ITICAT',
    hint: 'BCECEB ITICAT counselling; management seat only where State rules allow. Leave blank if not known yet.',
  },
  {
    ...field('iticat_roll_number', 'ITICAT Roll Number', 'text', false, [], 'As on ITICAT admit card'),
    required: iticatSource,
    hidden: notIticat,
  },
  { ...field('iticat_rank', 'ITICAT Rank', 'number', false), min: 1, hidden: notIticat },
  { ...field('iticat_registration_number', 'ITICAT Registration Number', 'text', false), hidden: notIticat },
  { ...field('allotment_letter_number', 'Allotment Letter Number', 'text', false), required: iticatSource, hidden: notIticat },
  {
    ...select(
      'allotment_round',
      'Counselling Round',
      Object.entries(ROUND_LABELS).map(([value, label]) => ({ label, value })),
      false
    ),
    required: iticatSource,
    hidden: notIticat,
  },
]

const officialFields = [
  // SECTION 1: INSTITUTE & BATCH
  { ...info('info_mis_code', 'ITI name · MIS Code'), group: '1. Institute & batch' },
  info('info_trade', 'Trade'),
  info('info_unit', 'Unit'),
  info('info_shift', 'Shift'),
  { ...info('info_intake', 'Academic intake'), wide: true },
  info('info_duration', 'Course duration'),
  info('dgt_session_code', 'Session code'),
  info('is_dual_mode', 'Dual mode'),
  { ...info('info_window', 'Admission window and seats'), wide: true },

  // SECTION 2: PERSONAL DETAILS (SIDH Fields 4–9)
  {
    ...field('full_name', 'Trainee Name (English)', 'text', true, [], 'As on 10th/8th certificate (Letters A–Z, –, \', .)'),
    group: '2. Personal details',
  },
  {
    ...notes('match_warning', 'Certificate Match Rule', [
      'Name, Date of Birth, and Aadhaar must match the qualifying certificate exactly to prevent SIDH rejection.',
    ]),
    wide: true,
  },
  field('father_guardian_name', 'Father Name', 'text', true, [], 'As on certificate (SIDH: Father / Guardian)'),
  field('mother_name', 'Mother Name', 'text', true),
  field('guardian_name', 'Guardian Name (if any)', 'text', false, [], 'Only when a guardian other than parents is responsible'),
  field('date_of_birth', 'Date of Birth', 'date', true, [], dateOfBirthHintFor),
  select('gender', 'Gender', [
    { label: 'Male', value: 'MALE' },
    { label: 'Female', value: 'FEMALE' },
    { label: 'Others', value: 'OTHERS' },
  ]),
  {
    ...select(
      'marital_status',
      'Marital Status',
      [
        { label: 'Unmarried', value: 'UNMARRIED' },
        { label: 'Married', value: 'MARRIED' },
        { label: 'Widowed', value: 'WIDOWED' },
        { label: 'Divorced', value: 'DIVORCED' },
      ],
      false
    ),
    defaultValue: 'UNMARRIED',
  },
  select(
    'blood_group',
    'Blood Group',
    ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'].map(value => ({ label: value, value })),
    false
  ),
  { ...field('nationality', 'Nationality', 'text', false), defaultValue: 'Indian' },
  select(
    'religion',
    'Religion (optional)',
    [
      { label: 'Hindu', value: 'HINDU' },
      { label: 'Muslim', value: 'MUSLIM' },
      { label: 'Christian', value: 'CHRISTIAN' },
      { label: 'Sikh', value: 'SIKH' },
      { label: 'Buddhist', value: 'BUDDHIST' },
      { label: 'Jain', value: 'JAIN' },
      { label: 'Other', value: 'OTHER' },
    ],
    false
  ),
  field('mobile_number', 'Mobile Number', 'tel', true, [], '10 digits; unique per trainee'),
  field('alternate_mobile', 'Alternate Mobile', 'tel', false, [], 'Optional parent/guardian mobile'),
  field('email', 'Email ID', 'email', false, [], 'Required for student login and SIDH / DET upload; can be added before DET upload'),

  // SECTION 3: CATEGORY & DISABILITY (SIDH Fields 10, 19, 20, 22 + Bihar Reservation)
  {
    ...select('category', 'Category (SIDH)', [
      { label: 'General', value: 'GENERAL' },
      { label: 'OBC', value: 'OBC' },
      { label: 'SC', value: 'SC' },
      { label: 'ST', value: 'ST' },
    ]),
    group: '3. Category & disability',
  },
  {
    ...select('economically_weaker_section', 'Economic Weaker Section (EWS)', yesNoOptions),
    defaultValue: 'No',
    dependentOptions: values => (values.category && values.category !== 'GENERAL' ? [yesNoOptions[0]] : yesNoOptions),
  },
  {
    ...select('state_reservation_category', 'Bihar reservation category', stateCategoryOptions, false),
    showClear: true,
    hint: 'From Bihar caste/EWS certificate (UR if none)',
  },
  { ...select('bihar_domicile', 'Bihar permanent resident', yesNoOptions, false), showClear: true },
  {
    ...field('bc_ebc_certificate_number', 'Caste Certificate Number', 'text', false),
    hidden: values => !casteCertificateNeeded(values),
  },
  {
    ...field('bc_ebc_certificate_issue_date', 'Caste Certificate Issue Date', 'date', false),
    hidden: values => !casteCertificateNeeded(values),
  },
  {
    ...field('caste_certificate_authority', 'Issued by (authority)', 'text', false, [], 'e.g. Circle Officer / SDO'),
    hidden: values => !casteCertificateNeeded(values),
  },
  {
    ...field('ews_certificate_number', 'EWS Certificate Number', 'text', false),
    hidden: values => !ewsCertificateNeeded(values),
  },
  {
    ...field('ews_certificate_issue_date', 'EWS Certificate Issue Date', 'date', false),
    hidden: values => !ewsCertificateNeeded(values),
  },
  {
    ...field('ews_certificate_authority', 'EWS Certificate Issuing Authority', 'text', false, [], 'e.g. Circle Officer / SDO'),
    hidden: values => !ewsCertificateNeeded(values),
  },
  {
    ...field('residential_certificate_number', 'Residential (Domicile) Certificate Number', 'text', false),
    hint: 'Can be added later via Edit if awaited',
    hidden: values => values.bihar_domicile !== 'Yes',
  },
  {
    ...field('residential_certificate_issue_date', 'Residential Certificate Issue Date', 'date', false),
    hidden: values => values.bihar_domicile !== 'Yes',
  },
  {
    ...field('residential_certificate_authority', 'Residential Certificate Issuing Authority', 'text', false, [], 'e.g. Circle Officer / SDO'),
    hidden: values => values.bihar_domicile !== 'Yes',
  },
  { ...select('has_disability', 'Person With Disability (PwD)', yesNoOptions), defaultValue: 'No' },
  {
    ...select('pwd_category', 'PwD Category', [
      { label: 'Blind', value: 'BLIND' },
      { label: 'Deaf', value: 'DEAF' },
      { label: 'Motor Disability', value: 'MOTOR_DISABILITY' },
      { label: 'Mental Disability', value: 'MENTAL_DISABILITY' },
    ], false),
    showClear: true,
    hint: 'Optional if not known yet; can be added before DET upload',
    hidden: v => v.has_disability !== 'Yes',
  },
  {
    ...field('pwd_percentage', 'Disability Percentage', 'number', false),
    min: 1,
    max: 100,
    hidden: v => v.has_disability !== 'Yes',
  },
  {
    ...field('udid_number', 'UDID / Disability Certificate Number', 'text', false),
    hidden: v => v.has_disability !== 'Yes',
  },
  {
    ...select(
      'other_quota',
      'Other quota claimed',
      [
        { label: 'None', value: 'NONE' },
        { label: 'Ward of ex-serviceman', value: 'EX_SERVICEMAN_WARD' },
        { label: 'Ward of freedom fighter', value: 'FREEDOM_FIGHTER_WARD' },
        { label: 'Sports', value: 'SPORTS' },
        { label: 'Other (as notified by State)', value: 'OTHER' },
      ],
      false
    ),
    defaultValue: 'NONE',
  },
  {
    ...field('other_quota_detail', 'Quota certificate number / details', 'text', false),
    hidden: v => !v.other_quota || v.other_quota === 'NONE',
  },

  // SECTION 4: ADDRESS
  ...addressGroup('perm').map((item, index) => (index ? item : { ...item, group: '4. Address · Permanent' })),
  { ...select('corr_same_as_permanent', 'Correspondence address same as permanent?', yesNoOptions), defaultValue: 'Yes' },
  ...addressGroup('corr', correspondenceHidden).map(item => ({ ...item, label: `Correspondence: ${item.label}` })),

  // SECTION 5: EDUCATIONAL QUALIFICATION (DGT CTS & SIDH Compliant)
  // The trade's requirement, then the cards. The highest qualification is worked out from the cards and saved
  // without a field of its own (owner, 17 December 2026: three qualification summaries side by side confused staff).
  {
    ...info('info_entry', 'Required for this trade'),
    wide: true,
    group: '5. Educational qualification',
  },
  {
    name: 'qualifications',
    label: 'Qualification records',
    type: 'rows',
    required: true,
    rowLabel: 'Qualification / योग्यता',
    cardTitle: (row, index) =>
      index
        ? `Higher qualification ${index} (optional) / ऊँची योग्यता ${index} (वैकल्पिक)`
        : 'Qualification for trade eligibility / ट्रेड पात्रता की योग्यता',
    addLabel: 'Add higher qualification (optional) / ऊँची योग्यता जोड़ें (वैकल्पिक)',
    maxRows: 5,
    // A higher card does not count for the trade, so its subjects are not asked: recorded as Other subjects.
    newRow: () => ({ ...emptyQualification(), subject_basis: 'OTHER' }),
    layout: 'cards',
    hint: 'First card: the qualification that meets the trade requirement above. Add higher qualifications after it only if the trainee has them. Roll number or certificate number is required.',
    columns: [
      { name: 'qualification_level', label: 'Qualification', type: 'select', options: cardLevelOptions, required: true },
      {
        name: 'qualification_name',
        label: 'Name of the qualification',
        required: true,
        when: row => row.qualification_level === 'OTHER',
      },
      {
        name: 'subject_basis',
        label: 'Subjects',
        type: 'select',
        options: basisOptions,
        required: true,
        when: (row, values) => (values?.qualifications || []).indexOf(row) <= 0,
      },
      { name: 'board_choice', label: 'Board / University', type: 'select', options: boardOptions, required: true },
      {
        name: 'board_university',
        label: 'Name of the board / university',
        required: true,
        when: row => row.board_choice === 'OTHER',
      },
      { name: 'institution_name', label: 'School / Institute Name' },
      {
        name: 'roll_code',
        label: 'Roll Code',
        when: row => ROLL_CODE_BOARDS.includes(row.board_choice) || Boolean(row.roll_code),
      },
      { name: 'roll_number', label: 'Roll Number' },
      { name: 'certificate_number', label: 'Certificate Number' },
      { name: 'passing_year', label: 'Passing year', type: 'number', required: true },
      { name: 'result_type', label: 'Result Type', type: 'select', options: resultOptions },
      { name: 'total_marks', label: 'Total marks', type: 'number', decimals: 2, when: byMarks },
      { name: 'obtained_marks', label: 'Obtained marks', type: 'number', decimals: 2, when: byMarks },
      { name: 'cgpa', label: 'CGPA', type: 'number', decimals: 2, when: byCgpa },
      { name: 'grade', label: 'Grade', when: row => row.result_type === 'GRADE' },
      {
        name: 'percentage',
        label: 'Percentage',
        type: 'computed',
        value: row => percentText(row) || '—',
        when: row => byMarks(row) || (byCgpa(row) && Boolean(percentText(row))),
      },
      ...MARKED_SUBJECTS.flatMap(([name, key]) =>
        [['obtained', 'Obtained'], ['total', 'Total']].map(([part, label]) => ({
          name: `${key}_${part}`,
          label: `${name} Marks (${label})`,
          type: 'number',
          decimals: 2,
          max: 999.99,
          required: subjectMarksNeeded,
          when: subjectMarksShown,
        }))
      ),
    ],
    rowDetails: qualificationDetails,
  },
  // Kept as a value (sent to the API) without a field: it is always the first card.
  { name: 'eligibility_qualification', label: 'Qualification for trade eligibility', type: 'text', hidden: () => true },
  {
    ...notes('eligibility_check', 'Principal’s check', [
      'Equivalent qualification or same-sector vocational subject is verified by the Principal against the certificate before approval.',
    ]),
    hidden: values =>
      !(values.qualifications || []).some(row => ['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(row.subject_basis)),
  },

  // SECTION 6: ADMISSION DETAILS
  {
    ...field('admitted_on', 'Admission Date', 'date', true, [], 'Within batch admission window, not later than today'),
    group: '6. Admission details',
  },
  {
    ...select(
      'trainee_type',
      'Trainee type',
      Object.entries(TRAINEE_TYPES).map(([value, label]) => ({ label, value }))
    ),
    defaultValue: 'REGULAR',
  },
  {
    ...select('medical_fitness_certified', 'Medical fitness certificate received', yesNoOptions, false),
    defaultValue: 'No',
    hint: 'Recorded on the form; not required for Principal approval',
  },
  {
    ...field('medical_certificate_number', 'Medical Certificate Number', 'text', false),
    hidden: values => values.medical_fitness_certified !== 'Yes',
  },
  {
    ...field('medical_certificate_issue_date', 'Medical Certificate Issue Date', 'date', false),
    hidden: values => values.medical_fitness_certified !== 'Yes',
  },
  {
    ...field('medical_certificate_issuer', 'Medical Certificate Issuer / Doctor', 'text', false, [], 'Name and designation as on the certificate'),
    hidden: values => values.medical_fitness_certified !== 'Yes',
  },
  {
    ...field('tc_certificate_number', 'TC / Character Certificate Number', 'text', false),
  },
  {
    ...field('tc_certificate_issue_date', 'TC / Character Certificate Issue Date', 'date', false),
  },
  {
    ...field('tc_certificate_issuing_school', 'TC / Character Certificate Issuing School', 'text', false),
  },
  {
    ...select('previous_iti_training', 'Previous ITI / CTS training taken?', yesNoOptions, false),
    hint: 'Yes if the trainee has previously taken ITI / CTS training; fill the details below',
  },
  {
    ...field('previous_iti_name', 'Previous ITI Name', 'text', false),
    hidden: values => values.previous_iti_training !== 'Yes',
  },
  {
    ...field('previous_iti_trade', 'Previous Trade', 'text', false),
    hidden: values => values.previous_iti_training !== 'Yes',
  },
  {
    ...field('previous_iti_session', 'Previous Session / Year', 'text', false),
    hidden: values => values.previous_iti_training !== 'Yes',
  },
  {
    ...field('previous_iti_enrolment_number', 'Previous Enrolment / Roll / Certificate Number', 'text', false),
    hidden: values => values.previous_iti_training !== 'Yes',
  },
  { ...select('hostel_required', 'Hostel required', yesNoOptions, false), defaultValue: 'No' },
  notes('undertaking_points', 'Admission undertaking', UNDERTAKING_POINTS),
  {
    ...select('admission_undertaking', 'Signed admission undertaking on file', yesNoOptions, false),
    defaultValue: 'No',
    hint: 'Print form, obtain signature, then set to Yes via Edit. Can be recorded after admission until DET upload.',
  },

  // SECTION 7: IDENTITY & DIGITAL VERIFICATION (SIDH Aadhaar & APAAR)
  { name: 'original_aadhaar_recorded', label: 'Aadhaar already recorded', type: 'text', hidden: () => true },
  {
    ...select('aadhaar_not_available', 'Aadhaar', [
      ...aadhaarOptions,
    ], false),
    defaultValue: 'No',
    // A stored Aadhaar may be replaced with another number, but it cannot be silently cleared to the non-Aadhaar route.
    dependentOptions: values => (values.original_aadhaar_recorded || values.uid_on_record)
      ? aadhaarOptions.slice(0, 1)
      : aadhaarOptions,
    hint: 'If the Aadhaar number is not available yet, leave the number blank; it must be recorded before the DET upload.',
    group: '7. Identity & digital verification',
  },
  {
    ...field('uid_number', 'UID / Aadhaar Number', 'text', false, [], '12 digits (stored encrypted, shown masked)'),
    hidden: values => values.aadhaar_not_available === 'Yes',
  },
  {
    ...info('uid_on_record', 'Aadhaar on record'),
    batchInfo: false,
    hint: 'Leave blank to keep existing Aadhaar; click Edit to replace',
    hidden: values => !values.uid_on_record,
    value: values => values.uid_on_record,
    action: {
      label: 'Edit',
      icon: 'pi pi-pencil',
      handler: form => {
        form.uid_number = ''
        form.uid_on_record = ''
      },
    },
  },
  field('apaar_id', 'APAAR ID', 'text', false, [], 'Optional; 12 digits'),
  {
    ...select('apaar_consent', 'Trainee’s consent to record APAAR ID', yesNoOptions, false),
    defaultValue: 'No',
    required: values => String(values.apaar_id || '').trim().length === 12,
  },
  {
    ...select('apaar_consent_form_attached', 'Consent form signed by parent / guardian? (Under 18)', yesNoOptions),
    hidden: values => !apaarFormNeeded(values),
  },
  {
    ...field('apaar_consent_form_reference', 'Consent form number', 'text', true),
    hidden: values => !apaarFormSigned(values),
  },
  {
    ...field('apaar_consent_signed_at', 'Consent form signed on', 'date', true),
    hidden: values => !apaarFormSigned(values),
  },
  {
    ...select('apaar_consent_signed_by', 'Consent form signed by', [
      { label: 'Father', value: 'FATHER' },
      { label: 'Mother', value: 'MOTHER' },
      { label: 'Guardian', value: 'GUARDIAN' },
    ]),
    hidden: values => !apaarFormSigned(values),
  },
  {
    ...field('bank_account_holder', 'Account Holder Name', 'text', false, [], 'Optional (for DBT/scholarship; provide all 4 or none)'),
    group: 'Bank details for scholarship / DBT (optional)',
  },
  field('bank_name', 'Bank Name', 'text', false),
  field('bank_ifsc', 'IFSC', 'text', false, [], '11 characters, e.g. SBIN0001234'),
  field('bank_account_number', 'Account Number', 'text', false, [], '9 to 18 digits'),
  {
    ...field('bank_account_confirm', 'Account Number (again)', 'text', false),
    required: values => !blank(values.bank_account_number),
    hidden: values => blank(values.bank_account_number),
  },

  // SECTION 8: SUPPORTING DOCUMENTS CHECKLIST (PHYSICAL CUSTODY)
  {
    ...notes('documents', 'Documents to attach to printed admission form (not uploaded to ERP)', values => [
      ...requiredDocuments(values).map(doc => `${doc.name} / ${doc.hindi}: ${doc.rule} / ${doc.ruleHindi}`),
      'Print from View application → Print admission form and attach originals/copies for verification.',
    ]),
    group: '8. Supporting documents',
  },

  // SECTION 9: DECLARATION & ANTI-RAGGING
  { ...notes('declaration_points', 'Applicant Declaration / घोषणा', DECLARATION_POINTS), group: '9. Declaration' },
  select('declaration_accepted', 'Declaration accepted', yesNoOptions, false),
  notes('anti_ragging_points', 'Anti-ragging undertaking / रैगिंग विरोधी वचन', ANTI_RAGGING_POINTS),
  {
    ...select('anti_ragging_undertaking', 'Signed anti-ragging undertaking on file', yesNoOptions, false),
    defaultValue: 'No',
  },
  {
    ...select('declared_by', 'Declared by', [
      { label: 'Applicant', value: 'APPLICANT' },
      { label: 'Guardian', value: 'GUARDIAN' },
    ], false),
    required: values => values.declaration_accepted === 'Yes',
    defaultValue: 'APPLICANT',
  },
  {
    ...field('declared_by_name', 'Applicant / guardian name', 'text', false),
    required: values => values.declaration_accepted === 'Yes',
  },
  {
    ...field('declared_place', 'Place', 'text', false),
    required: values => values.declaration_accepted === 'Yes',
  },
]

const applicationFields = () => [
  {
    ...field(
      'batch_id',
      'Batch',
      'select',
      true,
      [],
      'Choose an active affiliated batch with vacant seats',
      false,
      {
        endpoint: id => (id ? `/api/institutes/${id}/batches` : null),
        filter: admissionBatchAvailable,
        label: row =>
          `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${vacantSeats(row)} vacant`,
      }
    ),
    group: '1. Institute & batch',
  },
  ...officialFields.slice(0, 9).map(item => (item.group ? { ...item, group: undefined } : item)),
  ...sourceFields,
  {
    ...field(
      'reuse_student_id',
      'Re-admission of an earlier trainee (optional)',
      'select',
      false,
      [],
      'Prefills saved profile for an existing trainee of this institute',
      false,
      {
        serverSearch: true,
        endpoint: id => (id ? `/api/institutes/${id}/admissions` : null),
        label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
        value: 'student_id',
      }
    ),
    group: '2. Personal details',
    showClear: true,
  },
  ...officialFields.slice(9).map(item => (item.name === 'full_name' ? { ...item, group: undefined } : item)),
]

// --- REVIEW VIEW, PAYLOAD & REGISTER DEFINITIONS (UNCHANGED COMPATIBILITY) ---
const addressText = (d, prefix) =>
  [
    d[`${prefix}_address_line`],
    d[`${prefix}_village_city`],
    d[`${prefix}_post_office`] && `PO ${d[`${prefix}_post_office`]}`,
    d[`${prefix}_police_station`] && `PS ${d[`${prefix}_police_station`]}`,
    d[`${prefix}_block_locality`],
    d[`${prefix}_district`],
    d[`${prefix}_state`],
    d[`${prefix}_pin_code`],
  ]
    .filter(Boolean)
    .join(', ')

const certificateViewText = (number, issuedOn, authority) =>
  [number, issuedOn && `issued ${dateText(issuedOn)}`, authority && `by ${authority}`].filter(Boolean).join(' · ')

const applicationViewV2 = d => ({
        'Admission source': d.admission_source ? (SOURCE_LABELS[d.admission_source] || d.admission_source) : 'Not recorded',
        ...(!d.admission_source || d.admission_source === 'MANAGEMENT'
          ? {}
          : {
              'ITICAT roll / rank / registration':
                [d.iticat_roll_number, d.iticat_rank && `Rank ${d.iticat_rank}`, d.iticat_registration_number]
                  .filter(Boolean)
                  .join(' · ') || '-',
              'Allotment letter / round':
                [d.allotment_letter_number, ROUND_LABELS[d.allotment_round]].filter(Boolean).join(' · ') || '-',
            }),
        Guardian: d.guardian_name || '-',
        'Marital status / Blood group': [codeLabel(d.marital_status), d.blood_group].filter(Boolean).join(' · ') || '-',
        'Nationality / Religion': [d.nationality, codeLabel(d.religion)].filter(Boolean).join(' · ') || '-',
        Aadhaar: Number(d.aadhaar_not_available)
          ? 'No Aadhaar: SIDH non-Aadhaar verification'
          : d.uid_masked || 'Not given',
        'Alternate mobile': d.alternate_mobile || '-',
        ...(d.bc_ebc_certificate_number
          ? {
              'Caste certificate': `${d.bc_ebc_certificate_number}, issued ${dateText(d.bc_ebc_certificate_issue_date)} by ${d.caste_certificate_authority || '-'}`,
            }
          : {}),
        ...(d.ews_certificate_number || d.ews_certificate_issue_date || d.ews_certificate_authority
          ? { 'EWS certificate': certificateViewText(d.ews_certificate_number, d.ews_certificate_issue_date, d.ews_certificate_authority) }
          : {}),
        ...(d.residential_certificate_number || d.residential_certificate_issue_date || d.residential_certificate_authority
          ? {
              'Residential certificate': certificateViewText(
                d.residential_certificate_number, d.residential_certificate_issue_date, d.residential_certificate_authority
              ),
            }
          : {}),
        ...(Number(d.has_disability) ? { 'Disability % / UDID': `${d.pwd_percentage ?? '-'}% · ${d.udid_number || '-'}` } : {}),
        'Other quota':
          d.other_quota && d.other_quota !== 'NONE' ? `${codeLabel(d.other_quota)}: ${d.other_quota_detail || ''}` : 'None',
        'Bank (DBT)': d.bank_account_number
          ? `${d.bank_account_holder} · ${d.bank_name} · ${d.bank_ifsc} · A/c ${d.bank_account_number}`
          : 'Not given',
        'Medical fitness certificate':
          certificateViewText(d.medical_certificate_number, d.medical_certificate_issue_date, d.medical_certificate_issuer) ||
          (yesNoText(d.medical_fitness_certified) === 'Yes' ? 'Received' : 'Not recorded'),
        'TC / character certificate': [
          d.tc_certificate_number || (d.tc_certificate_issue_date || d.tc_certificate_issuing_school ? 'Number not recorded' : 'Not recorded'),
          d.tc_certificate_issue_date && `issued ${dateText(d.tc_certificate_issue_date)}`,
          d.tc_certificate_issuing_school && `by ${d.tc_certificate_issuing_school}`,
        ].filter(Boolean).join(' · '),
        'Previous ITI / CTS training':
          d.previous_iti_training === null || d.previous_iti_training === undefined
            ? 'Not recorded'
            : Number(d.previous_iti_training)
              ? ['Yes', d.previous_iti_name, d.previous_iti_trade, d.previous_iti_session, d.previous_iti_enrolment_number]
                  .filter(Boolean)
                  .join(' · ')
              : 'No',
        'Hostel required': yesNoText(d.hostel_required) || '-',
        'Anti-ragging undertaking': Number(d.anti_ragging_undertaking)
          ? 'Signed undertaking on file'
          : 'Not signed yet',
})

const applicationView = d => ({
  account: {
    '1. SRN': d.state_registration_number || 'Not issued yet (recorded at DET portal upload)',
    '2. Mobile Number': d.mobile_number,
    '3. UID / Aadhaar Number': d.uid_masked || 'Not given',
    '4. Trainee Name': d.full_name,
    '5. Gender': d.gender,
    '6. Date of Birth': dateText(d.date_of_birth),
    '7. Father / Guardian Name': d.father_guardian_name,
    '8. Mother Name': d.mother_name,
    '9. Email ID': d.email || 'Not given',
    '10. Category': d.category,
    '11. Highest Qualification': d.highest_qualification ? levelLabel(d.highest_qualification) : 'Not recorded',
    '12. ITI MIS Code': d.mis_code,
    '13. Trade': d.trade_name,
    '14. Shift': d.shift_name,
    '15. Unit': d.unit_number,
    '16. Session': d.dgt_session_code,
    '17. Admission Date': dateText(d.admitted_on),
    '18. Trainee Type': traineeTypeText(d),
    '19. Person With Disability': yesNoText(d.has_disability),
    '20. PwD Category': d.pwd_category || '-',
    '21. Is Trainee Dual Mode': yesNoText(d.is_dual_mode),
    '22. Economic Weaker Section': yesNoText(d.economically_weaker_section),
    'Bihar reservation category':
      stateCategoryOptions.find(item => item.value === d.state_reservation_category)?.label || 'Not recorded',
    'Bihar permanent resident': yesNoText(d.bihar_domicile) || 'Not recorded',
    ...applicationViewV2(d),
    'Application number': d.application_number || '-',
    Batch: d.batch_code,
    'Application status': d.admission_status,
    'Pending details': (d.pending_details || []).length ? d.pending_details.join(', ') : 'None',
    PRN: d.prn || 'After SIDH verification',
    'Permanent address': addressText(d, 'perm') || 'Not recorded',
    'Correspondence address':
      d.corr_same_as_permanent === null || d.corr_same_as_permanent === undefined
        ? 'Not recorded'
        : Number(d.corr_same_as_permanent)
          ? 'Same as permanent'
          : addressText(d, 'corr'),
    'Qualification used for trade eligibility': d.eligibility_qualification
      ? levelLabel(
          d.eligibility_qualification,
          (d.qualifications || []).find(row => row.qualification_level === d.eligibility_qualification)?.qualification_name || ''
        )
      : 'Not recorded',
    ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis)
      ? {
          'Eligibility verified by Principal': d.eligibility_verified_on
            ? `${d.eligibility_verified_by} on ${dateText(d.eligibility_verified_on)}`
            : 'Pending Principal check on approval',
        }
      : {}),
    ...(d.entry_subject_rule === 'SCIENCE_MATHEMATICS' && d.eligibility_subject_basis === 'SCIENCE_MATHEMATICS'
      ? {
          'Mathematics / Science': (record =>
            ['mathematics_passed', 'science_passed']
              .map((name, index) => `${['Mathematics', 'Science'][index]} ${passedText(record?.[name]) || 'not recorded'}`)
              .join(', '))((d.qualifications || []).find(row => row.qualification_level === d.eligibility_qualification)),
        }
      : {}),
    'Trade entry qualification': [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' '),
    'APAAR ID': d.apaar_id
      ? `${d.apaar_id} (consent recorded${d.apaar_consent_form_reference ? `; form ${d.apaar_consent_form_reference} signed by ${codeLabel(d.apaar_consent_signed_by)} on ${dateText(d.apaar_consent_signed_at)}` : ''})`
      : 'Not given',
    'Admission undertaking': Number(d.admission_undertaking)
      ? 'Signed undertaking on file'
      : 'Not signed yet',
    Declaration: Number(d.declaration_accepted)
      ? `Accepted by ${d.declared_by === 'GUARDIAN' ? 'guardian' : 'applicant'} ${d.declared_by_name} on ${dateText(d.declared_on)}${d.declared_place ? ` at ${d.declared_place}` : ''}`
      : 'Not recorded',
  },
  qualifications: (d.qualifications || []).map(row => ({
    level: levelLabel(row.qualification_level, row.qualification_name),
    subjects: [basisText(row), subjectMarksText(row)].filter(Boolean).join(' · '),
    board_university: row.board_university,
    school_college: row.institution_name || 'Not recorded',
    roll_number: [row.roll_code && `Roll code ${row.roll_code}`, row.roll_number].filter(Boolean).join(' · ') || '-',
    certificate_number: row.certificate_number || '-',
    passing_year: row.passing_year,
    total_marks: row.total_marks ?? '-',
    obtained_marks: row.obtained_marks ?? '-',
    cgpa: row.cgpa ?? '-',
    percentage: resultPercent(row) || resultText(row) || '-',
  })),
  qualification_changes: (d.qualification_changes || []).map(change => ({
    on: change.created_at,
    level: levelLabel(change.qualification_level),
    change: { ADDED: 'Added', CHANGED: 'Corrected', REMOVED: 'Removed', RESTORED: 'Restored' }[change.action] || change.action,
    details: changeText(change),
    by: change.changed_by,
  })),
})

const QUALIFICATION_LABELS = {
  qualification_name: 'Qualification name',
  subject_basis: 'Subjects',
  vocational_subject: 'Vocational subject',
  vocational_sector: 'Sector',
  equivalence_basis: 'Equivalence basis',
  board_university: 'Board / University',
  institution_name: 'School / Institute',
  roll_code: 'Roll code',
  roll_number: 'Roll number',
  certificate_number: 'Certificate number',
  roll_number_absent_reason: 'No roll number (reason)',
  passing_year: 'Passing year',
  result_type: 'Result type',
  grade: 'Grade',
  total_marks: 'Total marks',
  obtained_marks: 'Obtained marks',
  cgpa: 'CGPA',
  subject_marks: 'Subject marks',
  mathematics_passed: 'Mathematics',
  science_passed: 'Science',
}
const PASSED_FIELDS = ['mathematics_passed', 'science_passed']
function changeText(change) {
  const parse = value => {
    try {
      return value ? (typeof value === 'string' ? JSON.parse(value) : value) : {}
    } catch {
      return {}
    }
  }
  const before = parse(change.before_values)
  const after = parse(change.after_values)
  const shown = (value, key) =>
    value === null || value === undefined || value === ''
      ? '—'
      : key === 'subject_marks'
        ? subjectMarksText({ subject_marks: value })
        : PASSED_FIELDS.includes(key)
          ? Number(value)
            ? 'Passed'
            : 'Not passed'
          : String(value)
  if (change.action === 'CHANGED')
    return Object.keys(QUALIFICATION_LABELS)
      .filter(key => shown(before[key], key) !== shown(after[key], key))
      .map(key => `${QUALIFICATION_LABELS[key]}: ${shown(before[key], key)} → ${shown(after[key], key)}`)
      .join('; ')
  const values = change.action === 'REMOVED' ? before : after
  return [values.board_university, values.roll_number || values.certificate_number, values.passing_year].filter(Boolean).join(' · ')
}

const application = {
  id: 'application',
  serverPaging: true,
  createLabel: 'New admission',
  emptyHint: 'Create an admission for each applicant after choosing an open batch.',
  formTitle: 'New admission · नया प्रशिक्षु प्रवेश',
  saveLabel: 'Save admission / प्रवेश सहेजें',
  deriveValues: withHighest(applicationValues),
  // Both are worked out from the cards, so a server error about either is shown on the cards.
  errorAliases: { eligibility_qualification: 'qualifications', highest_qualification: 'qualifications' },
  label: 'Admission applications',
  title: 'Application & trainee details',
  description: 'Admission applications with their batch, SRN and review status.',
  formDescription:
    'Choose the batch, then fill each section from the original documents. * indicates required fields. / बैच चुनें, फिर मूल दस्तावेज़ देखकर हर भाग भरें। * वाले खाने ज़रूरी हैं।',
  translate: bilingualText,
  confirmDiscard: true,
  endpoint: admissionEndpoint,
  savedMessage: result =>
    `Application ${result.application_number || '#' + result.id} recorded · Principal review pending. आवेदन दर्ज हुआ · Principal review बाकी है।`,
  columns: ['application_number', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  columnLabels: { pending_details_count: 'Pending details' },
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return query.new === '1' && id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication,
  toPayload: ({
    has_disability,
    economically_weaker_section,
    bihar_domicile,
    pwd_category,
    uid_number,
    reuse_student_id,
    ...data
  }) => {
    const same = data.corr_same_as_permanent === 'Yes'
    const apaar = String(data.apaar_id || '').trim()
    const apaarConsentFields = apaarFormSigned(data)
      ? {
          apaar_consent_form_reference: String(data.apaar_consent_form_reference || '').trim() || null,
          apaar_consent_signed_at: data.apaar_consent_signed_at || null,
          apaar_consent_signed_by: data.apaar_consent_signed_by || null,
        }
      : {}
    const ewsApplies = ewsCertificateNeeded({ ...data, economically_weaker_section })
    const domicileApplies = bihar_domicile === 'Yes'
    const medicalApplies = data.medical_fitness_certified === 'Yes'
    const previousTraining = data.previous_iti_training === 'Yes' ? true : data.previous_iti_training === 'No' ? false : null
    const trimmedOrNull = name => String(data[name] || '').trim() || null
    return {
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id,
      dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on,
      trainee_type: data.trainee_type === 'PRIVATE' ? 'PRIVATE' : 'TRAINEE',
      is_dual_mode: data.is_dual_mode === 'Yes',
      admission_source: data.admission_source,
      ...Object.fromEntries(
        ['iticat_roll_number', 'iticat_registration_number', 'allotment_letter_number'].map(name => [
          name,
          notIticat(data) ? null : String(data[name] || '').trim() || null,
        ])
      ),
      iticat_rank:
        notIticat(data) || !given(data.iticat_rank) ? null : Number(data.iticat_rank),
      allotment_round: notIticat(data) ? null : data.allotment_round || null,
      ...(casteCertificateNeeded(data)
        ? {
            bc_ebc_certificate_number: String(data.bc_ebc_certificate_number || '').trim() || null,
            bc_ebc_certificate_issue_date: data.bc_ebc_certificate_issue_date || null,
            caste_certificate_authority: String(data.caste_certificate_authority || '').trim() || null,
          }
        : {}),
      ews_certificate_number: ewsApplies ? trimmedOrNull('ews_certificate_number') : null,
      ews_certificate_issue_date: ewsApplies ? data.ews_certificate_issue_date || null : null,
      ews_certificate_authority: ewsApplies ? trimmedOrNull('ews_certificate_authority') : null,
      residential_certificate_number: domicileApplies ? trimmedOrNull('residential_certificate_number') : null,
      residential_certificate_issue_date: domicileApplies ? data.residential_certificate_issue_date || null : null,
      residential_certificate_authority: domicileApplies ? trimmedOrNull('residential_certificate_authority') : null,
      other_quota: data.other_quota || 'NONE',
      other_quota_detail:
        data.other_quota && data.other_quota !== 'NONE' ? String(data.other_quota_detail || '').trim() || null : null,
      medical_fitness_certified:
        data.medical_fitness_certified === 'Yes' ? true : data.medical_fitness_certified === 'No' ? false : null,
      medical_certificate_number: medicalApplies ? trimmedOrNull('medical_certificate_number') : null,
      medical_certificate_issue_date: medicalApplies ? data.medical_certificate_issue_date || null : null,
      medical_certificate_issuer: medicalApplies ? trimmedOrNull('medical_certificate_issuer') : null,
      tc_certificate_number: trimmedOrNull('tc_certificate_number'),
      tc_certificate_issue_date: data.tc_certificate_issue_date || null,
      tc_certificate_issuing_school: trimmedOrNull('tc_certificate_issuing_school'),
      previous_iti_training: previousTraining,
      previous_iti_name: previousTraining === true ? trimmedOrNull('previous_iti_name') : null,
      previous_iti_trade: previousTraining === true ? trimmedOrNull('previous_iti_trade') : null,
      previous_iti_session: previousTraining === true ? trimmedOrNull('previous_iti_session') : null,
      previous_iti_enrolment_number: previousTraining === true ? trimmedOrNull('previous_iti_enrolment_number') : null,
      hostel_required: data.hostel_required === 'Yes' ? true : data.hostel_required === 'No' ? false : null,
      anti_ragging_undertaking: data.anti_ragging_undertaking === 'Yes',
      student: {
        full_name: data.full_name,
        mobile_number: String(data.mobile_number || '').trim(),
        ...(data.aadhaar_not_available !== 'Yes' && String(uid_number || '').trim()
          ? { uid_number: String(uid_number).trim() }
          : {}),
        gender: data.gender,
        aadhaar_not_available:
          data.aadhaar_not_available === 'Yes' ? true : data.aadhaar_not_available === 'No' ? false : null,
        ...Object.fromEntries(
          [
            'guardian_name',
            'nationality',
            'alternate_mobile',
            'udid_number',
            'bank_account_holder',
            'bank_name',
            'bank_account_number',
          ].map(name => [name, String(data[name] || '').trim() || null])
        ),
        bank_ifsc: String(data.bank_ifsc || '').trim().toUpperCase() || null,
        marital_status: data.marital_status || null,
        blood_group: data.blood_group || null,
        religion: data.religion || null,
        pwd_percentage: has_disability === 'Yes' && given(data.pwd_percentage) ? Number(data.pwd_percentage) : null,
        date_of_birth: data.date_of_birth,
        father_guardian_name: data.father_guardian_name,
        mother_name: data.mother_name,
        email: String(data.email || '').trim() || null,
        category: data.category,
        highest_qualification: data.highest_qualification || null,
        has_disability: has_disability === 'Yes',
        pwd_category: has_disability === 'Yes' ? pwd_category || null : null,
        ...(has_disability === 'Yes' ? {} : { udid_number: null }),
        economically_weaker_section: economically_weaker_section === 'Yes',
        state_reservation_category: data.state_reservation_category || null,
        bihar_domicile: bihar_domicile === 'Yes' ? true : bihar_domicile === 'No' ? false : null,
        ...Object.fromEntries(addressFields.map(part => [`perm_${part}`, String(data[`perm_${part}`] || '').trim() || null])),
        corr_same_as_permanent: same,
        ...Object.fromEntries(
          addressFields.map(part => [`corr_${part}`, same ? null : String(data[`corr_${part}`] || '').trim() || null])
        ),
        apaar_id: apaar || null,
        ...(apaar ? { apaar_consent: data.apaar_consent === 'Yes' } : {}),
        ...apaarConsentFields,
      },
      qualifications: (data.qualifications || []).map(row => ({
        qualification_level: row.qualification_level,
        ...(row.qualification_level === 'OTHER' ? { qualification_name: String(row.qualification_name || '').trim() } : {}),
        subject_basis: row.subject_basis,
        ...Object.fromEntries(
          textDetails.filter(detail => detail.when(row, data)).map(detail => [detail.name, String(row[detail.name] || '').trim()])
        ),
        ...(row.subject_basis === 'SCIENCE_MATHEMATICS' && row.result_type !== 'APPEARING'
          ? Object.fromEntries(
              ['mathematics_passed', 'science_passed']
                .filter(name => ['Yes', 'No'].includes(row[name]))
                .map(name => [name, row[name] === 'Yes'])
            )
          : {}),
        board_university: boardText(row),
        institution_name: String(row.institution_name || '').trim() || null,
        roll_code: String(row.roll_code || '').trim() || null,
        roll_number: String(row.roll_number || '').trim() || null,
        certificate_number: String(row.certificate_number || '').trim() || null,
        passing_year: Number(row.passing_year),
        result_type: row.result_type || null,
        grade: row.result_type === 'GRADE' ? String(row.grade || '').trim() || null : null,
        ...savedResult(row),
        subject_marks: subjectPayload(row),
      })),
      eligibility_qualification: data.eligibility_qualification,
      admission_undertaking: data.admission_undertaking === 'Yes',
      declaration: {
        accepted: data.declaration_accepted === 'Yes',
        declared_by: data.declared_by,
        declared_by_name: String(data.declared_by_name || '').trim(),
        place: String(data.declared_place || '').trim(),
      },
    }
  },
  fields: bilingual(applicationFields()),
}

async function prefillResubmission(values) {
  const id = Number(values.admission_id)
  if (!id) return null
  // The first qualification card is the one counted for the trade. Keep the hidden eligibility
  // pointer in step when the card is removed, changed or re-added in an edit, not only on prefill.
  if (values.prefilled_admission_id === id) {
    const first = (values.qualifications || [])[0]?.qualification_level || ''
    return first === values.eligibility_qualification ? null : { eligibility_qualification: first }
  }
  const row = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${id}`)).data
  if (Number(values.admission_id) !== id) return null
  const yesNo = value => (value === null || value === undefined ? '' : Number(value) ? 'Yes' : 'No')
  const oldEligibility = (row.qualifications || []).find(item => item.qualification_level === row.eligibility_qualification)
  const saved = savedTraineeValues(row)
  return {
    ...saved,
    batch_id: row.batch_id,
    dgt_session_code: row.dgt_session_code ?? '',
    trainee_type: row.trainee_type ? traineeType(row.trainee_type, row.is_dual_mode) : '',
    corr_same_as_permanent: yesNo(row.corr_same_as_permanent) || 'Yes',
    eligibility_qualification: saved.qualifications[0]?.qualification_level || '',
    original_eligibility_signature: oldEligibility ? eligibilityVerificationSignature(oldEligibility) : '',
    original_eligibility_verified: Boolean(row.eligibility_verified_on),
    entry_subject_rule: row.entry_subject_rule || '',
    info_entry: [row.entry_qualification, row.entry_subjects].filter(Boolean).join(' · ') || 'Not recorded for this trade',
    admission_undertaking: Number(row.admission_undertaking) ? 'Yes' : 'No',
    declaration_accepted: Number(row.declaration_accepted) ? 'Yes' : '',
    declared_by: row.declared_by || 'APPLICANT',
    approved_edit: row.admission_status === 'APPROVED',
    declared_by_name: row.declared_by_name || '',
    date_of_birth: asDate(row.date_of_birth),
    admitted_on: asDate(row.admitted_on),
    is_dual_mode: yesNo(row.is_dual_mode),
    prefilled_admission_id: row.id,
    principal_note: row.admission_status === 'CORRECTION_REQUIRED' ? row.decision_note || '' : '',
    bc_ebc_certificate_number: row.bc_ebc_certificate_number || '',
    bc_ebc_certificate_issue_date: asDate(row.bc_ebc_certificate_issue_date),
    ews_certificate_issue_date: asDate(row.ews_certificate_issue_date),
    residential_certificate_issue_date: asDate(row.residential_certificate_issue_date),
    medical_certificate_issue_date: asDate(row.medical_certificate_issue_date),
    tc_certificate_issue_date: asDate(row.tc_certificate_issue_date),
    ...Object.fromEntries(
      [
        'admission_source',
        'iticat_registration_number',
        'iticat_roll_number',
        'allotment_letter_number',
        'allotment_round',
        'caste_certificate_authority',
        'ews_certificate_number',
        'ews_certificate_authority',
        'residential_certificate_number',
        'residential_certificate_authority',
        'medical_certificate_number',
        'medical_certificate_issuer',
        'tc_certificate_number',
        'tc_certificate_issuing_school',
        'previous_iti_name',
        'previous_iti_trade',
        'previous_iti_session',
        'previous_iti_enrolment_number',
        'other_quota_detail',
        'declared_place',
      ].map(name => [name, row[name] ?? ''])
    ),
    iticat_rank: row.iticat_rank === null || row.iticat_rank === undefined ? null : Number(row.iticat_rank),
    other_quota: row.other_quota || 'NONE',
    medical_fitness_certified: yesNo(row.medical_fitness_certified),
    previous_iti_training: yesNo(row.previous_iti_training),
    hostel_required: yesNo(row.hostel_required),
    anti_ragging_undertaking: Number(row.anti_ragging_undertaking) ? 'Yes' : 'No',
  }
}

// --- STUDENT PORTAL LOGIN DIALOG ---
const studentLoginDialog = ref(false)
const studentLoginSaving = ref(false)
const studentLoginError = ref('')
const studentLoginCreated = ref(false)
const studentLoginForm = ref({ application_number: '', email: '', username: '' })

function suggestedUsername(row) {
  const base = String(row.application_number || `student${row.student_id || ''}`)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
  return (/^[a-z0-9]/.test(base) ? base : `s_${base}`).slice(0, 50)
}
async function openStudentLogin(row) {
  studentLoginError.value = ''
  studentLoginCreated.value = false
  let detail = row
  if (!row.email) {
    try {
      detail = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${row.id}`)).data
    } catch (error) {
      window.alert(error.message || 'The trainee email could not be loaded.')
      return
    }
  }
  studentLoginForm.value = {
    application_number: row.application_number || '',
    email: detail.email || '',
    username: suggestedUsername(row),
  }
  studentLoginDialog.value = true
}
async function createStudentLogin() {
  studentLoginError.value = ''
  if (!studentLoginForm.value.email) {
    studentLoginError.value = 'This trainee has no email address on record. Add the trainee email to the application before creating a student login.'
    return
  }
  studentLoginSaving.value = true
  try {
    await apiMutate(`/api/institutes/${session.activeInstitute?.id}/student-users`, {
      username: studentLoginForm.value.username.trim(),
      application_number: studentLoginForm.value.application_number,
      permissions: studentPermissionChoices.map(([code]) => code),
    })
    studentLoginCreated.value = true
  } catch (error) {
    studentLoginError.value = error.message || 'The student login could not be created.'
  } finally {
    studentLoginSaving.value = false
  }
}

// --- REGISTER ACTIONS & SECTIONS ---
const registerActions = [
  {
    label: 'View application',
    icon: 'pi pi-eye',
    detailsEndpoint: (row, id) => `/api/institutes/${id}/admissions/${row.id}`,
    detailSummaryTitle: 'Application details (official SIDH fields first, then the admission form)',
    detailsTransform: applicationView,
    detailActions: [
      {
        label: 'Print admission form',
        icon: 'pi pi-print',
        run: data =>
          printAdmissionForm(data) || window.alert('Allow pop-ups for this site to print the admission form.'),
      },
      {
        label: 'Show full Aadhaar',
        icon: 'pi pi-id-card',
        permission: 'admission.review',
        run: data =>
          apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${data.id}/aadhaar`)
            .then(({ data: result }) =>
              window.alert(
                `Aadhaar of ${data.full_name}: ${String(result.uid_number).replace(/(\d{4})(?=\d)/g, '$1 ')}\n(This view is recorded in the audit log.)`
              )
            )
            .catch(error => window.alert(error.message)),
      },
      ...[
        ['Approve', 'APPROVED', 'pi pi-check', 'success'],
        ['Return for correction', 'CORRECTION_REQUIRED', 'pi pi-undo', 'warn'],
        ['Reject', 'REJECTED', 'pi pi-times', 'danger'],
      ].map(([label, decision, icon, severity]) => ({
        label,
        icon,
        severity,
        permission: 'admission.review',
        section: 'verification',
        when: row => row.admission_status === 'PENDING',
        openForm: row => ({ admission_id: row.id, admission_status: decision }),
      })),
    ],
  },
  {
    label: 'Review',
    icon: 'pi pi-check-square',
    permission: 'admission.review',
    section: 'verification',
    when: row => editableAdmission(row) && row.admission_status !== 'APPROVED',
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Edit application',
    icon: 'pi pi-pencil',
    permission: 'admission.manage',
    section: 'resubmit',
    when: row => editableAdmission(row) && ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status),
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Add email',
    icon: 'pi pi-envelope',
    permission: 'admission.manage',
    section: 'email',
    when: row => !Number(row.has_email) && ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'].includes(row.admission_status),
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Create student login',
    icon: 'pi pi-user-plus',
    permission: 'student.accounts.manage',
    when: row => row.admission_status === 'APPROVED' && Number(row.has_user_login) === 0,
    run: row => openStudentLogin(row),
  },
  {
    label: 'DET / SIDH status',
    icon: 'pi pi-send',
    permission: 'admission.portal',
    section: 'portal',
    when: row => row.admission_status === 'APPROVED' && !enrollmentEnded(row),
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Admission history',
    icon: 'pi pi-history',
    detailsEndpoint: (row, id) => `/api/institutes/${id}/admissions/${row.id}/history`,
  },
]

const admissionListCell = (row, column) => {
  if (column === 'pending_details_count') {
    const count = Number(row.pending_details_count || 0)
    return count > 0 ? `${count} pending` : 'Complete'
  }
  return row[column] ?? '-'
}

const definition = {
  // A report's View button links to ?tab=application&admission_id=<id>; open that admission's details.
  detailLink: { query: 'admission_id', action: 'View application', section: 'application' },
  writePermission: 'admission.manage',
  sectionGroups: [
    {
      title: 'Admission',
      subtitle:
        "Record a trainee's application, make the institute decision and track official DET/SIDH registration separately. Approval creates a provisional enrollment.",
      ids: ['application', 'resubmit', 'email', 'portal', 'verification'],
    },
    {
      title: 'Enrollment',
      subtitle:
        'One enrollment per approved admission: provisional until SIDH verification and PRN confirm it, then active for the whole course. Withdraw or cancel it here; its fee account stays in Fees.',
      ids: ['enrollment', 'enrollmentStatus'],
    },
  ],
  title: 'Admissions',
  subtitle: 'Capture trainee information, review the application and link approved enrollment',
  readiness: 'Applications & decisions connected',
  sections: [
    { ...application, columns: [...application.columns, 'prn', 'pending_details_count'], rowActions: registerActions, cellValue: admissionListCell },
    {
      ...application,
      id: 'resubmit',
      menuHidden: true,
      savedMessage: result =>
        result?.admission_status === 'APPROVED'
          ? 'Approved admission details saved. स्वीकृत प्रवेश का विवरण सहेजा गया।'
          : 'Application saved · Principal review pending. आवेदन सहेजा गया · Principal review बाकी है।',
      formDescription:
        'The saved details fill in; change only what needs correcting. / दर्ज विवरण अपने आप भर जाता है; केवल जो सुधारना हो वही बदलें।',
      createLabel: 'Edit admission',
      formTitle: 'Edit admission · प्रवेश में सुधार',
      deriveValues: withHighest(prefillResubmission),
      label: 'Edit application',
      title: 'Edit admission details',
      description:
        'Pending or returned applications go back to Principal review. An approved application stays approved and can be corrected before the first DET upload (portal NOT_TRACKED) or after an official SENT_BACK; once uploaded or SIDH verified only the official process applies.',
      fields: bilingual([
        field('admission_id', 'Application', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED&portal_status=NOT_TRACKED,SENT_BACK',
          endpoint: application.endpoint,
          filter: editableAdmission,
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        {
          // Loads the original batch for the form's client-side rules (eligibility, dates, session,
          // Dual Mode). The batch is never shown or submitted from this section; the server keeps
          // the original batch and re-checks everything.
          ...field('batch_id', 'Batch', 'select', false, [], '', false, {
            endpoint: id => (id ? `/api/institutes/${id}/batches` : null),
            label: row => row.batch_code,
          }),
          hidden: true,
        },
        {
          ...field(
            'principal_note',
            'Principal’s correction reason',
            'text',
            false,
            [],
            'Correct what the Principal asked for, then save.',
            true
          ),
          wide: true,
          hidden: values => !values.principal_note,
        },
        {
          ...notes('approved_edit_note', 'Approved admission', [
            "The qualification used for trade eligibility can still be corrected; a correction is checked again against the trade's entry rules, and its result must be passed.",
            'The admission date can be changed only while the same fee structure applies.',
          ]),
          hidden: values => !values.approved_edit,
        },
        ...sourceFields,
        ...applicationFields()
          .filter(
            item =>
              !['batch_id', 'reuse_student_id'].includes(item.name) &&
              !sourceFields.includes(item) &&
              !(item.batchInfo && !['dgt_session_code', 'is_dual_mode', 'info_entry'].includes(item.name))
          )
          .map(item =>
            ['dgt_session_code', 'is_dual_mode'].includes(item.name)
              ? { ...item, group: undefined, hint: 'From the original admission batch' }
              : item.name === 'full_name'
                ? { ...item, group: '2. Personal details' }
                : item
          ),
        {
          ...select('eligibility_verified', 'Vocational / equivalent qualification checked against the certificate', yesNoOptions, false),
          hidden: values => !(can('admission.review') && eligibilityNeedsFreshVerification(values)),
          hint: 'Required when this approved edit changes the qualification used for trade eligibility, its vocational subject or its equivalence basis. The Principal confirms it against the original certificate.',
        },
        { ...field('original_eligibility_signature', 'Original eligibility basis', 'text'), hidden: true },
        { ...field('original_eligibility_verified', 'Original verification recorded', 'text'), hidden: true },
        { ...field('resubmission_note', 'Resubmission note', 'textarea'), maxlength: 500 },
      ]),
      validate: (values, references) => {
        const note = String(values.resubmission_note || '').trim()
        return {
          ...validateApplication(values, references),
          ...(note.length > 500 ? { resubmission_note: 'Use 500 characters or fewer.' } : {}),
          eligibility_verified:
            eligibilityNeedsFreshVerification(values) && values.eligibility_verified !== 'Yes'
              ? 'Check the vocational / equivalent qualification against the original certificate, then choose Yes.'
              : '',
        }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({
          ...values,
          batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id,
        }),
        ...(values.eligibility_verified === 'Yes' ? { eligibility_verified: true } : {}),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    {
      id: 'email',
      menuHidden: true,
      serverPaging: true,
      writePermission: 'admission.manage',
      label: 'Add email',
      title: 'Add the trainee’s email',
      description: 'Required for student login, DET migration and SIDH registration.',
      endpoint: admissionEndpoint,
      createLabel: 'Add email',
      formTitle: 'Add the trainee’s email',
      savedMessage: () => 'Email recorded.',
      columns: ['application_number', 'full_name', 'batch_code', 'admission_status', 'portal_status'],
      fields: [
        field('admission_id', 'Application', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED',
          endpoint: admissionEndpoint,
          filter: row => !Number(row.has_email) && ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'].includes(row.admission_status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        field('email', 'Email ID', 'email', true, [], 'Unique for each trainee'),
      ],
      validate: values => ({
        email:
          values.email && (String(values.email).length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(values.email).trim()))
            ? 'Enter a valid email address.'
            : '',
      }),
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/email`,
      toPayload: ({ email }) => ({ email: String(email).trim() }),
    },
    {
      id: 'portal',
      menuHidden: true,
      serverPaging: true,
      writePermission: 'admission.portal',
      label: 'Bihar DET / SIDH',
      title: 'Official registration — Bihar DET / SIDH',
      description: 'Record the observed official stage after institute approval: DET uploaded with SRN, then SIDH verified with PRN. A sent-back record keeps its source.',
      endpoint: admissionEndpoint,
      createLabel: 'Update portal status',
      formTitle: 'Update official portal status',
      columns: [
        'application_number',
        'full_name',
        'state_registration_number',
        'admission_status',
        'portal_status',
        'portal_return_stage',
        'portal_reference',
        'prn',
        'portal_updated_by',
        'portal_updated_at',
      ],
      fields: [
        field('admission_id', 'Admission', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=APPROVED',
          endpoint: admissionEndpoint,
          filter: row => row.admission_status === 'APPROVED' && !enrollmentEnded(row),
          label: row =>
            `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${
              row.state_registration_number ? `SRN ${row.state_registration_number}` : 'SRN not issued'
            }`,
        }),
        select('portal_status', 'Official registration stage', ['SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED']),
        {
          ...select('portal_return_stage', 'Returned from', [
            { label: 'DET portal', value: 'DET' },
            { label: 'SIDH', value: 'SIDH' },
          ]),
          required: values => values.portal_status === 'SENT_BACK',
          hidden: values => values.portal_status !== 'SENT_BACK',
        },
        text('portal_reference', 'Official portal reference', true),
        {
          ...text('state_registration_number', 'State Registration Number (SRN)'),
          hint: 'Issued by the DET portal when uploaded. Letters and numbers only.',
        },
        text('prn', 'PRN for SIDH verification'),
      ],
      validate: (values, options) => {
        const admission = options.admission_id?.find(item => Number(item.value) === Number(values.admission_id))?.source
        const status = values.portal_status
        const srn = String(values.state_registration_number || '').trim()
        const prn = String(values.prn || '').trim()
        const reference = String(values.portal_reference || '').trim()
        // The same transition matrix as AdmissionPortalPolicy::decide().
        const allowedFrom = {
          SENT_BACK: ['DET_UPLOADED', 'SENT_BACK'],
          DET_UPLOADED: ['NOT_TRACKED', 'SENT_BACK', 'DET_UPLOADED'],
          SIDH_VERIFIED: ['DET_UPLOADED', 'SENT_BACK', 'SIDH_VERIFIED'],
        }
        let transitionError = ''
        if (admission && status) {
          const current = admission.portal_status || 'NOT_TRACKED'
          if (current === 'SIDH_VERIFIED' && status !== 'SIDH_VERIFIED') {
            transitionError = 'SIDH verification is final: its PRN is retained and the stage cannot leave SIDH_VERIFIED.'
          } else if (!(allowedFrom[status] || []).includes(current)) {
            transitionError = status === 'SENT_BACK'
              ? 'A return can be recorded only after the DET upload.'
              : status === 'SIDH_VERIFIED'
                ? 'Record the DET upload and SRN before SIDH verification.'
                : 'DET upload can follow local approval or a returned record, not SIDH verification.'
          }
        }
        const srnLocked = Boolean(admission?.state_registration_number && srn
          && srn.toUpperCase() !== String(admission.state_registration_number).toUpperCase())
        const prnLocked = Boolean(status === 'SIDH_VERIFIED' && admission?.prn && prn && prn !== String(admission.prn))
        return {
          portal_status:
            transitionError
              ? transitionError
              : ['DET_UPLOADED', 'SIDH_VERIFIED'].includes(status) && admission && !Number(admission.has_email)
                ? 'Record the trainee’s email first: DET upload and SIDH registration need it.'
                : '',
          portal_return_stage:
            status === 'SENT_BACK' && !['DET', 'SIDH'].includes(values.portal_return_stage)
              ? 'Choose whether DET or SIDH sent the record back.'
              : '',
          portal_reference: reference.length > 191 ? 'Use 191 characters or fewer.' : '',
          prn: status === 'SIDH_VERIFIED' && !prn
            ? 'Enter the official PRN.'
            : prn.length > 30
              ? 'Use 30 characters or fewer.'
              : prnLocked ? 'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.' : '',
          state_registration_number:
            srn && !/^[A-Za-z0-9]{1,30}$/.test(srn)
              ? 'Use letters and numbers only, up to 30 characters.'
              : srnLocked
                ? 'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.'
                : ['DET_UPLOADED', 'SIDH_VERIFIED'].includes(status) && !srn && !admission?.state_registration_number
                  ? 'Enter the SRN issued by the DET portal.'
                  : '',
        }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/portal-status`,
      toPayload: ({ portal_status, portal_return_stage, portal_reference, prn, state_registration_number }) => ({
        portal_status,
        portal_reference,
        ...(portal_status === 'SENT_BACK' ? { portal_return_stage } : {}),
        ...(portal_status === 'SIDH_VERIFIED' ? { prn } : {}),
        ...(String(state_registration_number || '').trim()
          ? { state_registration_number: String(state_registration_number).trim().toUpperCase() }
          : {}),
      }),
    },
    {
      id: 'verification',
      menuHidden: !can('admission.review'),
      serverPaging: true,
      emptyHint: 'No application is waiting for review.',
      createLabel: 'Review admission',
      formTitle: 'Review admission',
      writePermission: 'admission.review',
      label: 'Admission review',
      title: 'Admission review',
      description: 'Approval records the institute decision and creates one PROVISIONAL enrollment holding a seat. SIDH verification with the official PRN is still required to confirm it.',
      endpoint: reviewEndpoint,
      columns: [
        'application_number',
        'full_name',
        'batch_code',
        'admitted_on',
        'admission_status',
        'portal_status',
        'prn',
        'decision_note',
      ],
      rowActions: registerActions,
      validate: (values, options) => {
        const row = options.admission_id?.find(item => item.value === values.admission_id)?.source
        const verified = row?.portal_status === 'SIDH_VERIFIED'
        const note = String(values.decision_note || '').trim()
        return {
          admission_status:
            row?.admission_status === 'CORRECTION_REQUIRED' &&
            !['WITHDRAWN', 'CANCELLED'].includes(values.admission_status) &&
            !(verified && values.admission_status === 'APPROVED')
              ? 'Resubmit the returned application before making this decision.'
              : values.admission_status === 'CORRECTION_REQUIRED' && row && !editableAdmission(row)
                ? 'Resolve this correction through Bihar DET or SIDH.'
                : '',
          eligibility_verified:
            values.admission_status === 'APPROVED' &&
            values.eligibility_check_needed === 'Yes' &&
            values.eligibility_verified !== 'Yes'
              ? 'Check the vocational or equivalent qualification against the certificate, then choose Yes.'
              : '',
          decision_note:
            note.length > 500
              ? 'Use 500 characters or fewer.'
              : values.admission_status && values.admission_status !== 'APPROVED' && !note
              ? values.admission_status === 'CORRECTION_REQUIRED'
                ? 'Describe the correction required.'
                : 'Give the reason for this decision.'
              : '',
        }
      },
      deriveValues: (values, references) => {
        const row = references.admission_id?.find(item => item.value === values.admission_id)?.source
        const target = String(values.admission_id || '')
        // A decision and its note belong to the application they were typed for. When the reviewer picks a
        // different application, clear them instead of carrying one applicant's answer on to the next.
        // The Approve / Return / Reject buttons open the form with their decision: keep it on the first run.
        if (values.review_target === undefined && target) {
          return { review_target: target, eligibility_check_needed: Number(row?.eligibility_needs_verification) ? 'Yes' : '' }
        }
        if (values.review_target !== target) {
          return {
            review_target: target,
            admission_status: '',
            eligibility_verified: '',
            decision_note: '',
            eligibility_check_needed: Number(row?.eligibility_needs_verification) ? 'Yes' : '',
          }
        }
        return { eligibility_check_needed: Number(row?.eligibility_needs_verification) ? 'Yes' : '' }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`,
      toPayload: ({ admission_status, decision_note, eligibility_verified }) => ({
        decision: admission_status,
        ...(decision_note ? { decision_note } : {}),
        ...(admission_status === 'APPROVED' && eligibility_verified
          ? { eligibility_verified: eligibility_verified === 'Yes' }
          : {}),
      }),
      fields: [
        field('admission_id', 'Admission to review', 'select', true, [], 'Choose the application to review', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED',
          endpoint: admissionEndpoint,
          filter: row => ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status),
          label: row =>
            `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.admission_status)}`,
        }),
        select('admission_status', 'Decision', ['CORRECTION_REQUIRED', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'CANCELLED']),
        {
          ...select(
            'eligibility_verified',
            'Vocational / equivalent qualification checked against the certificate',
            yesNoOptions,
            false
          ),
          hidden: values => !(values.admission_status === 'APPROVED' && values.eligibility_check_needed === 'Yes'),
        },
        { ...field('decision_note', 'Decision note', 'textarea'), maxlength: 500 },
      ],
    },
    {
      id: 'enrollment',
      serverPaging: true,
      columns: [
        'id',
        'full_name',
        'prn',
        'state_registration_number',
        'batch_code',
        'trade_name',
        'shift_name',
        'portal_status',
        'portal_return_stage',
        'status',
        'confirmed_at',
        'confirmed_by_username',
        'fee_account_status',
      ],
      columnLabels: { fee_account_status: 'Fee account', confirmed_by_username: 'Confirmed by' },
      cellValue: (row, column) =>
        column === 'fee_account_status'
          ? { OPEN: 'Open', CLOSED: 'Closed', PENDING_STRUCTURE: 'Pending: fee structure required' }[
              row.fee_account_status
            ] || row.fee_account_status
          : row[column],
      label: 'Enrollments',
      title: 'Provisional and confirmed enrollments',
      description: 'Institute approval creates a PROVISIONAL enrollment. Recording SIDH verification and its official PRN changes it to confirmed ACTIVE; only confirmed trainees may take exams or complete the course.',
      endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
      readOnly: true,
      rowActions: [
        {
          label: 'Fee account',
          when: row => can('fees.view') && Boolean(row.fee_account_id),
          detailsEndpoint: (row, id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
        },
        {
          label: 'Complete or end',
          icon: 'pi pi-flag',
          permission: 'admission.review',
          section: 'enrollmentStatus',
          when: row => ['PROVISIONAL', 'ACTIVE'].includes(row.status),
          openForm: row => ({ enrollment_id: row.id }),
        },
      ],
      fields: [],
    },
    {
      id: 'enrollmentStatus',
      menuHidden: true,
      serverPaging: true,
      createLabel: 'Update enrollment status',
      formTitle: 'Update enrollment status',
      writePermission: 'admission.review',
      label: 'Enrollment status',
      title: 'Complete or end enrollment',
      description: 'A provisional enrollment may be withdrawn or cancelled. Its seat is freed while admissions of the batch are open; after the closing date it stays occupied. Completion needs SIDH-confirmed ACTIVE status and passing results for every Course Year.',
      endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
      submitEndpoint: (values, id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`,
      toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }),
      validate: (values, options) => {
        const row = options.enrollment_id?.find(item => Number(item.value) === Number(values.enrollment_id))?.source
        return {
          status:
            values.status === 'COMPLETED' && row?.status === 'PROVISIONAL'
              ? 'SIDH verification and the official PRN are required before this provisional enrollment can be completed.'
              : '',
        }
      },
      fields: [
        field('enrollment_id', 'Provisional or active enrollment', 'select', true, [], 'Choose the enrollment to update', false, {
          serverSearch: true,
          serverQuery: 'status=PROVISIONAL,ACTIVE',
          endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
          filter: row => ['PROVISIONAL', 'ACTIVE'].includes(row.status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.status)}`,
        }),
        {
          ...select('status', 'Final status', ['COMPLETED', 'WITHDRAWN', 'CANCELLED']),
          // Fee dues are not a DGT condition for completion or the NTC, so they only warn here.
          hint: (values, options) => {
            const row = options.enrollment_id?.find(item => Number(item.value) === Number(values.enrollment_id))?.source
            return values.status === 'COMPLETED' && Number(row?.fee_balance) > 0
              ? `Fee balance ${rupee(row.fee_balance)} is still due. Completion is not blocked; collect it under Fees.`
              : ''
          },
        },
        field('reason', 'Reason', 'textarea', true),
      ],
    },
  ],
}
</script>

<template>
  <RecordDraft :definition="definition" />

  <Dialog v-model:visible="studentLoginDialog" modal header="Create student login" :style="{ width: 'min(600px, 96vw)' }">
    <form v-if="!studentLoginCreated" class="flex flex-column gap-3" @submit.prevent="createStudentLogin">
      <p class="mt-0 text-color-secondary">An activation link is emailed to the trainee's registered email address. The student login becomes active only after the trainee opens the link and sets a password.</p>
      <div class="flex flex-column gap-2">
        <label for="student-login-application">Application number</label>
        <InputText id="student-login-application" :model-value="studentLoginForm.application_number" readonly />
      </div>
      <div class="flex flex-column gap-2">
        <label for="student-login-email">Trainee email</label>
        <InputText id="student-login-email" :model-value="studentLoginForm.email" readonly />
        <small v-if="!studentLoginForm.email" class="text-red-600">No email is recorded for this trainee. Add the trainee email to the application before creating a student login.</small>
      </div>
      <div class="flex flex-column gap-2">
        <label for="student-login-username">Username</label>
        <InputText id="student-login-username" v-model="studentLoginForm.username" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
        <small class="text-color-secondary">Suggested from the application number; 3–50 letters, numbers or underscore.</small>
      </div>
      <Message v-if="studentLoginError" severity="error" class="error-notice" :closable="false" role="alert">{{ studentLoginError }}</Message>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" @click="studentLoginDialog = false" />
        <Button label="Create login" icon="pi pi-user-plus" type="submit" :loading="studentLoginSaving" :disabled="!studentLoginForm.email || studentLoginSaving" />
      </div>
    </form>
    <div v-else class="flex flex-column gap-3">
      <Message severity="success" :closable="false" role="status">Activation link emailed to the trainee's registered email address. The student login becomes active only after the trainee opens the link and sets a password.</Message>
      <div class="flex justify-content-end">
        <Button label="Done" severity="secondary" @click="studentLoginDialog = false" />
      </div>
    </div>
  </Dialog>
</template>
