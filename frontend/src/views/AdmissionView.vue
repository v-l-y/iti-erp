<script setup>
import { can, session } from '../lib/session'
import { apiGet } from '../lib/api'
import RecordDraft from '../components/RecordDraft.vue'
import { admissionBatchAvailable } from '../lib/seats'
import { field, text, select } from '../lib/fields'
import { codeLabel } from '../lib/labels'
import { requiredDocuments, printAdmissionForm } from '../lib/admissionPrint'
const indiaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' })
const admissionEndpoint = id => id ? `/api/institutes/${id}/admissions` : null
const editableAdmission = row => ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status)
  && ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status) && !row.prn

// Aadhaar check digit (Verhoeff), the same check the server applies, so a mistyped number is caught at the field.
const VD = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]]
const VP = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],[9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]]
const verhoeffValid = digits => [...digits].reverse().reduce((c, d, i) => VD[c][VP[i % 8][Number(d)]], 0) === 0
function validateApplication(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const today = indiaDate.format(new Date())
  const sessionCode = String(values.dgt_session_code || '')
  const value = values.admitted_on
  const admittedOn = value instanceof Date
    ? `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`
    : value
  const birthDateValue = values.date_of_birth
  const birthDate = birthDateValue instanceof Date
    ? `${birthDateValue.getFullYear()}-${String(birthDateValue.getMonth() + 1).padStart(2, '0')}-${String(birthDateValue.getDate()).padStart(2, '0')}`
    : String(birthDateValue || '')
  const ageCutoff = Number(batch?.dgt_session) === 2025 ? '2011-09-01'
    : Number(batch?.dgt_session) === 2026 ? '2012-08-17' : null
  return {
    info_academic_year: sessionCode.length > 20 ? 'Use 20 characters or fewer.'
      : batch && sessionCode !== batch.dgt_session_code ? `CTS Session ${batch.dgt_session} uses session code ${batch.dgt_session_code}.` : '',
    date_of_birth: ageCutoff && birthDate && birthDate >= ageCutoff
      ? Number(batch?.dgt_session) === 2025
        ? 'Trainee must be older than 14 on 1 September 2025.'
        : 'Trainee must be older than 14 on 17 August 2026.' : '',
    email: String(values.email || '').length > 254 ? 'Use 254 characters or fewer.' : '',
    admitted_on: admittedOn && (admittedOn > today || (batch?.admission_start_date && admittedOn < batch.admission_start_date)
      || (batch?.admission_end_date && admittedOn > batch.admission_end_date))
      ? 'Enter a date within the intake admission window and no later than today.' : '',
    economically_weaker_section: values.economically_weaker_section === 'Yes' && values.category && values.category !== 'GENERAL'
      ? 'EWS applies only to the General (unreserved) category.' : '',
    uid_number: values.uid_number && (!/^[2-9][0-9]{11}$/.test(String(values.uid_number)) || !verhoeffValid(String(values.uid_number)))
      ? 'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit), or leave it blank.' : '',
    apaar_id: values.apaar_id && !/^[0-9]{12}$/.test(String(values.apaar_id).trim()) ? 'APAAR ID is 12 digits.' : '',
    apaar_consent: values.apaar_id && values.apaar_consent !== 'Yes' ? 'APAAR ID is saved only with the trainee’s separate consent.' : '',
    perm_pin_code: values.perm_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.perm_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    corr_pin_code: values.corr_same_as_permanent === 'No' && values.corr_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.corr_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    qualifications: qualificationError(values, birthDate) || eligibilityError(values, entryOf(values)),
    highest_qualification: highestError(values),
    admission_undertaking: values.admission_undertaking && values.admission_undertaking !== 'Yes' ? 'The signed admission undertaking is required.' : '',
    declaration_accepted: values.declaration_accepted && values.declaration_accepted !== 'Yes' ? 'The applicant or guardian must accept the declaration.' : '',
  }
}
const levelOptions = [{label:'8th',value:'8TH'},{label:'10th',value:'10TH'},{label:'12th',value:'12TH'},{label:'Diploma',value:'DIPLOMA'},{label:'Graduate and Above',value:'GRADUATE_AND_ABOVE'}]
const levelRank = { '8TH': 1, '10TH': 2, '12TH': 3, DIPLOMA: 3, GRADUATE_AND_ABOVE: 4 }
const levelLabel = value => levelOptions.find(item => item.value === value)?.label || value
const basisOptions = [{label:'Science & Maths',value:'SCIENCE_MATHEMATICS'},{label:'Vocational (same sector)',value:'VOCATIONAL_SAME_SECTOR'},{label:'Equivalent qualification',value:'EQUIVALENT'},{label:'Other subjects',value:'OTHER'}]
// The form asks one plain question per examination; the stored values are the same four subject bases.
const scienceOptions = [{label:'Yes',value:'SCIENCE_MATHEMATICS'},{label:'No',value:'OTHER'},{label:'Vocational subject (same sector)',value:'VOCATIONAL_SAME_SECTOR'},{label:'Equivalent qualification',value:'EQUIVALENT'}]
const emptyQualification = () => ({ qualification_level: '', subject_basis: '', vocational_subject: '', vocational_sector: '', equivalence_basis: '',
  board_university: '', institution_name: '', roll_number: '', passing_year: null, total_marks: null, obtained_marks: null, subject_marks: [] })
// Subject-wise marks are optional (some boards give grades only); each subject has its maximum and obtained marks.
const emptySubject = () => ({ subject: '', max_marks: null, obtained_marks: null })
const SUBJECT_LIMIT = 12
const blank = value => value === null || value === undefined || value === ''
const subjectPercent = row => Number(row.max_marks) > 0 && !blank(row.obtained_marks) ? `${(Number(row.obtained_marks) * 100 / Number(row.max_marks)).toFixed(2)}%` : '—'
const marksText = value => String(Number(value))
const subjectsText = rows => (rows || []).map(row => `${row.subject} ${marksText(row.obtained_marks)}/${marksText(row.max_marks)}`).join('; ')
// The sum of the subjects, shown under the list so it can be compared with the marksheet's total (which may count fewer
// subjects, e.g. the best five).
function subjectSummary(row) {
  const subjects = (row.subject_marks || []).filter(item => Number(item.max_marks) > 0 && !blank(item.obtained_marks))
  if (!subjects.length) return ''
  const max = subjects.reduce((sum, item) => sum + Number(item.max_marks), 0)
  const got = subjects.reduce((sum, item) => sum + Number(item.obtained_marks), 0)
  return `Subjects total: ${Number(got.toFixed(2))} / ${Number(max.toFixed(2))} (${(got * 100 / max).toFixed(2)}%)`
}
function subjectError(row) {
  const subjects = row.subject_marks || []
  const where = levelLabel(row.qualification_level) || 'Examination'
  if (subjects.length > SUBJECT_LIMIT) return `${where}: record up to ${SUBJECT_LIMIT} subjects.`
  const names = new Set()
  for (const item of subjects) {
    const name = String(item.subject || '').trim()
    if (!name || blank(item.max_marks) || blank(item.obtained_marks)) return `${where}: each subject needs its name, maximum marks and marks obtained (or remove the empty subject).`
    if (name.length > 60) return `${where}: subject names use 60 characters or fewer.`
    if (names.has(name.toLowerCase())) return `${where}: ${name} is listed twice.`
    names.add(name.toLowerCase())
    if (Number(item.max_marks) <= 0 || Number(item.max_marks) > 999.99) return `${where}: maximum marks of ${name} must be more than 0 and at most 999.99.`
    if (Number(item.obtained_marks) > Number(item.max_marks)) return `${where}: marks obtained in ${name} cannot exceed its maximum marks.`
  }
  return ''
}
// A same-sector vocational subject is recorded with its sector, and an equivalent qualification with the basis of its
// equivalence (trade syllabus: "... or with vocational subject in same sector or its equivalent"); the Principal checks them.
const qualificationDetails = [
  { name: 'vocational_subject', label: 'Vocational subject', placeholder: 'As on the marksheet', when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR', max: 150 },
  { name: 'vocational_sector', label: 'Sector of the vocational subject', placeholder: 'e.g. Electronics, Automotive', when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR', max: 100 },
  { name: 'equivalence_basis', label: 'Basis of equivalence', placeholder: 'Board / certificate and the order or notification that makes it equivalent', when: row => row.subject_basis === 'EQUIVALENT', max: 200 },
]
const basisText = row => {
  const label = basisOptions.find(item => item.value === row.subject_basis)?.label || row.subject_basis
  return row.subject_basis === 'VOCATIONAL_SAME_SECTOR' && row.vocational_subject ? `${label}: ${row.vocational_subject} (${row.vocational_sector})`
    : row.subject_basis === 'EQUIVALENT' && row.equivalence_basis ? `${label}: ${row.equivalence_basis}` : label
}
const percentText = row => Number(row.total_marks) > 0 && row.obtained_marks !== null && row.obtained_marks !== ''
  ? `${(Number(row.obtained_marks) * 100 / Number(row.total_marks)).toFixed(2)}%` : '—'
function qualificationError(values, birthDate) {
  const rows = values.qualifications || []
  const year = Number(indiaDate.format(new Date()).slice(0, 4))
  const birthYear = Number(String(birthDate).slice(0, 4)) || 1900
  if (!rows.length) return 'Add the qualification used for trade eligibility.'
  for (const row of rows) {
    const marksGiven = [row.total_marks, row.obtained_marks].filter(value => value !== null && value !== '').length
    if (!row.qualification_level || !row.subject_basis || !String(row.board_university || '').trim() || !String(row.institution_name || '').trim()
      || !String(row.roll_number || '').trim() || !row.passing_year)
      return 'Each examination needs its name, Science & Maths answer, board / university, school / college, roll number and passing year.'
    if (String(row.institution_name).trim().length > 150) return 'School / college: use 150 characters or fewer.'
    if (row.passing_year < birthYear + 8 || row.passing_year > year) return `Passing year must be between ${birthYear + 8} and ${year}.`
    for (const detail of qualificationDetails.filter(item => item.when(row))) {
      const given = String(row[detail.name] || '').trim()
      if (!given) return `${levelLabel(row.qualification_level)}: enter the ${detail.label.toLowerCase()}.`
      if (given.length > detail.max) return `${detail.label}: use ${detail.max} characters or fewer.`
    }
    if (marksGiven === 1) return 'Enter both total and obtained marks, or neither.'
    if (marksGiven === 2 && (Number(row.total_marks) <= 0 || Number(row.obtained_marks) > Number(row.total_marks))) return 'Obtained marks cannot exceed total marks.'
    const subjectProblem = subjectError(row)
    if (subjectProblem) return subjectProblem
  }
  if (new Set(rows.map(row => row.qualification_level)).size !== rows.length) return 'Record each examination once.'
  return ''
}
// Highest Qualification (SIDH field 11) is asked separately: the card holds only the examination that makes the trainee
// eligible for the trade (a 12th Arts trainee qualifies for a Science-and-Mathematics trade on 10th), so the highest can
// be above it but never below it (the server refuses QUALIFICATION_ABOVE_HIGHEST).
const highestQualification = values => values.highest_qualification || ''
const highestError = values => {
  const below = (values.qualifications || []).find(row => levelRank[row.qualification_level] > levelRank[values.highest_qualification])
  return values.highest_qualification && below ? `Highest Qualification cannot be below the ${levelLabel(below.qualification_level)} examination entered above.` : ''
}
// The card asks for the examination of the trade's entry qualification (DGT trade syllabi: 8th or 10th class, a few 12th).
const examOptions = levelOptions.filter(item => ['8TH', '10TH', '12TH'].includes(item.value))
const meetsEntry = (row, batch) => levelRank[row.qualification_level] >= levelRank[batch.entry_qualification_level]
  && (batch.entry_subject_rule !== 'SCIENCE_MATHEMATICS' || row.subject_basis !== 'OTHER')
// The examination used for trade eligibility is chosen, not asked: the highest one that meets the trade's entry
// qualification, preferring Science & Maths over records the Principal must verify; else the highest examination.
function eligibilityRecord(values, batch) {
  const rows = (values.qualifications || []).filter(row => levelRank[row.qualification_level] && row.subject_basis)
  const order = (a, b) => (levelRank[b.qualification_level] - levelRank[a.qualification_level])
  const needsCheck = row => ['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(row.subject_basis)
  if (!batch?.entry_qualification_level) return [...rows].sort(order)[0] || null
  const meeting = rows.filter(row => meetsEntry(row, batch)).sort((a, b) => Number(needsCheck(a)) - Number(needsCheck(b)) || order(a, b))
  return meeting[0] || [...rows].sort(order)[0] || null
}
// The trade's entry rule travels with the form (from the batch, or from the saved admission when editing).
const entryOf = values => values.entry_trade ? { entry_qualification_level: values.entry_level || null, entry_subject_rule: values.entry_rule || null,
  trade_name: values.entry_trade, entry_qualification: values.entry_text } : null
const entryValues = source => ({ entry_level: source?.entry_qualification_level || '', entry_rule: source?.entry_subject_rule || '',
  entry_trade: source?.trade_name || '', entry_text: source ? [source.entry_qualification, source.entry_subjects].filter(Boolean).join(' ') : '' })
const hiddenValue = name => ({ name, label: name, type: 'text', hidden: true })
// Section 5 summary: the trade's entry qualification and whether the examination entered meets it.
function qualificationSummary(values) {
  const entry = entryOf(values)
  const row = eligibilityRecord(values, entry)
  if (!entry) return ['Trade entry qualification: choose the batch first.']
  const lines = [`Trade entry qualification (${entry.trade_name}): ${entry.entry_qualification || 'not recorded'}`]
  if (!entry.entry_qualification_level) return [...lines, 'Admissions to this trade are refused until its DGT entry qualification is recorded in the trade master.']
  if (!row) return [...lines, 'Trade eligibility: checked when the examination is filled in.']
  const problem = eligibilityError(values, entry)
  const used = `${levelLabel(row.qualification_level)} (${basisOptions.find(item => item.value === row.subject_basis)?.label})`
  lines.push(problem ? `Trade eligibility: not met by ${used}. ${problem}` : `Trade eligibility: met by ${used}.`)
  if (!problem && ['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(row.subject_basis) && entry.entry_subject_rule === 'SCIENCE_MATHEMATICS')
    lines.push('The Principal checks this against the certificate before approval.')
  return lines
}
// The trade's entry qualification comes from the CTS trade master; the same check runs on the server.
function eligibilityError(values, batch) {
  const row = eligibilityRecord(values, batch)
  if (!row || !batch?.entry_qualification_level) return ''
  if (levelRank[row.qualification_level] < levelRank[batch.entry_qualification_level]) return `${batch.trade_name} entry qualification: ${String(batch.entry_qualification || '').replace(/\.$/, '')}.`
  if (batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'OTHER')
    return `${batch.trade_name} needs Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.`
  return ''
}
const yesNoOptions = [{ label: 'No', value: 'No' }, { label: 'Yes', value: 'Yes' }]
const yesNoText = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
const dateText = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
// Admission review: the submitted application as the 22 official fields (SIDH Annexure-II order).
const addressText = (d, prefix) => [d[`${prefix}_address_line`], d[`${prefix}_village_city`], d[`${prefix}_block_locality`], d[`${prefix}_district`], d[`${prefix}_state`], d[`${prefix}_pin_code`]].filter(Boolean).join(', ')
const applicationView = d => ({ account: {
  '1. SRN': d.state_registration_number || 'Not issued yet (recorded at the DET portal upload)', '2. Mobile Number': d.mobile_number, '3. UID / Aadhaar Number': d.uid_masked || 'Not given',
  '4. Trainee Name': d.full_name, '5. Gender': d.gender, '6. Date of Birth': dateText(d.date_of_birth),
  '7. Father / Guardian Name': d.father_guardian_name, '8. Mother Name': d.mother_name, '9. Email ID': d.email || 'Not given',
  '10. Category': d.category, '11. Highest Qualification': d.highest_qualification, '12. ITI MIS Code': d.mis_code,
  '13. Trade': d.trade_name, '14. Shift': d.shift_name, '15. Unit': d.unit_number, '16. Session': d.dgt_session_code,
  '17. Admission Date': dateText(d.admitted_on), '18. Trainee Type': d.trainee_type, '19. Person With Disability': yesNoText(d.has_disability),
  '20. PwD Category': d.pwd_category || '-', '21. Is Trainee Dual Mode': yesNoText(d.is_dual_mode), '22. Economic Weaker Section': yesNoText(d.economically_weaker_section),
  'Application number': d.application_number || 'Not numbered (recorded before the final form)', 'Batch': d.batch_code, 'Application status': d.admission_status,
  'PRN': d.prn || 'After SIDH verification', 'Permanent address': addressText(d, 'perm') || 'Not recorded',
  'Correspondence address': d.corr_same_as_permanent === null || d.corr_same_as_permanent === undefined ? 'Not recorded' : Number(d.corr_same_as_permanent) ? 'Same as permanent' : addressText(d, 'corr'),
  'Qualification used for trade eligibility': d.eligibility_qualification ? levelLabel(d.eligibility_qualification) : 'Not recorded',
  ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis) ? { 'Eligibility verified by Principal': d.eligibility_verified_on
    ? `${d.eligibility_verified_by} on ${dateText(d.eligibility_verified_on)} (checked against the certificate)` : 'Not yet: checked on approval' } : {}),
  'Trade entry qualification': [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' '),
  'APAAR ID': d.apaar_id ? `${d.apaar_id} (consent recorded)` : 'Not given', 'Admission undertaking': Number(d.admission_undertaking) ? 'On file' : 'Not recorded',
  'Declaration': Number(d.declaration_accepted) ? `Accepted by ${d.declared_by === 'GUARDIAN' ? 'guardian' : 'applicant'} ${d.declared_by_name} on ${dateText(d.declared_on)}` : 'Not recorded',
}, qualifications: (d.qualifications || []).map(row => ({ level: levelLabel(row.qualification_level),
  subjects: basisText(row), board_university: row.board_university, school_college: row.institution_name || 'Not recorded',
  roll_number: row.roll_number, passing_year: row.passing_year, total_marks: row.total_marks ?? '-', obtained_marks: row.obtained_marks ?? '-',
  percentage: row.percentage === null || row.percentage === undefined ? '-' : `${row.percentage}%`,
  subject_marks: subjectsText(row.subject_marks) || '-' })),
  // Qualification records are never deleted: every addition, correction and removal is listed with who made it.
  qualification_changes: (d.qualification_changes || []).map(change => ({ on: change.created_at, level: levelLabel(change.qualification_level),
    change: { ADDED: 'Added', CHANGED: 'Corrected', REMOVED: 'Removed', RESTORED: 'Restored' }[change.action] || change.action,
    details: changeText(change), by: change.changed_by })) })
const QUALIFICATION_LABELS = { subject_basis: 'Subjects', vocational_subject: 'Vocational subject', vocational_sector: 'Sector', equivalence_basis: 'Equivalence basis',
  board_university: 'Board / University', institution_name: 'School / College', subject_marks: 'Subject-wise marks', roll_number: 'Roll number', passing_year: 'Passing year', total_marks: 'Total marks', obtained_marks: 'Obtained marks' }
// History keeps subject-wise marks as the stored JSON text.
const subjectList = value => { if (Array.isArray(value)) return value; if (typeof value !== 'string' || !value.startsWith('[')) return null; try { return JSON.parse(value) } catch { return null } }
function changeText(change) {
  const parse = value => { try { return value ? (typeof value === 'string' ? JSON.parse(value) : value) : {} } catch { return {} } }
  const before = parse(change.before_values), after = parse(change.after_values)
  const shown = value => value === null || value === undefined || value === '' ? '—' : Array.isArray(subjectList(value)) ? subjectsText(subjectList(value)) || '—' : String(value)
  if (change.action === 'CHANGED') return Object.keys(QUALIFICATION_LABELS).filter(key => shown(before[key]) !== shown(after[key]))
    .map(key => `${QUALIFICATION_LABELS[key]}: ${shown(before[key])} → ${shown(after[key])}`).join('; ')
  const values = change.action === 'REMOVED' ? before : after
  return [values.board_university, values.roll_number, values.passing_year].filter(Boolean).join(' · ')
}
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
// The final admission form (owner's approved baseline, 4 December 2026) in nine numbered sections. It includes the 22 fields
// of the SIDH upload checklist (DGT CTS calendar 2026, Annexure-II); the Principal's View application keeps their 1-22 order.
// Section 8 lists the documents to attach to the printed form; the ERP does not store documents (owner decision 4 December 2026).
const addressFields = ['address_line','village_city','block_locality','district','state','pin_code']
// The saved Aadhaar is never sent back to the form: it shows masked, and a blank Aadhaar field keeps it.
const reusedFields = ['full_name','mobile_number','gender','father_guardian_name','mother_name','email','category','highest_qualification','pwd_category',
  ...addressFields.flatMap(part => [`perm_${part}`, `corr_${part}`]), 'apaar_id']
// Saved trainee details as form values: yes/no answers, and qualification records (numbers as numbers).
const savedTraineeValues = row => ({
  ...Object.fromEntries(reusedFields.map(name => [name, row[name] ?? ''])),
  has_disability: yesNoText(row.has_disability), economically_weaker_section: yesNoText(row.economically_weaker_section),
  corr_same_as_permanent: yesNoText(row.corr_same_as_permanent), apaar_consent: row.apaar_id ? 'Yes' : '', uid_number: '', uid_on_record: row.uid_masked || '',
  qualifications: row.qualifications?.length ? row.qualifications.map(item => ({ ...emptyQualification(), ...item, institution_name: item.institution_name || '', passing_year: Number(item.passing_year),
    subject_marks: (item.subject_marks || []).map(subject => ({ subject: subject.subject, max_marks: Number(subject.max_marks), obtained_marks: Number(subject.obtained_marks) })),
    total_marks: item.total_marks === null ? null : Number(item.total_marks), obtained_marks: item.obtained_marks === null ? null : Number(item.obtained_marks) })) : [emptyQualification()],
})
// Re-admission: choosing an existing trainee loads their saved details so they match the stored record. Clearing the
// choice clears what it filled (the batch stays), so the next applicant never starts from the earlier trainee's data.
function applicationValues(values, references) {
  const fromBatch = batchValues(values, references)
  const studentId = Number(values.reuse_student_id)
  if (!studentId) {
    return values.prefilled_student_id
      ? { ...fromBatch, ...Object.fromEntries(reusedFields.map(name => [name, ''])), uid_number: '', uid_on_record: '', date_of_birth: null,
        has_disability: 'No', economically_weaker_section: 'No', corr_same_as_permanent: 'Yes', apaar_consent: '',
        qualifications: [emptyQualification()], prefilled_student_id: null }
      : fromBatch
  }
  if (values.prefilled_student_id === studentId) return fromBatch
  const admissionId = references.reuse_student_id?.find(item => Number(item.value) === studentId)?.source?.id
  if (!admissionId) return fromBatch
  return apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${admissionId}`).then(({ data: row }) => {
    if (Number(values.reuse_student_id) !== studentId) return null
    const [y, m, d] = String(row.date_of_birth).slice(0, 10).split('-').map(Number)
    return { ...fromBatch, ...savedTraineeValues(row), date_of_birth: new Date(y, m - 1, d),
      corr_same_as_permanent: yesNoText(row.corr_same_as_permanent) || 'Yes', prefilled_student_id: studentId }
  })
}
function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const institute = session.activeInstitute
  const base = { info_mis_code: [institute?.name, institute?.mis_code].filter(Boolean).join(' · ') }
  if (!batch) return { ...base, info_trade: '', info_shift: '', info_unit: '', info_duration: '', info_academic_year: '', dgt_session_code: '', is_dual_mode: '', ...entryValues(null) }
  return {
    ...base,
    info_trade: batch.trade_name, info_shift: batch.shift_name, info_unit: String(batch.unit_number),
    info_duration: batch.duration_months ? `${batch.duration_months} months` : '',
    info_academic_year: String(batch.dgt_session || ''), dgt_session_code: batch.dgt_session_code, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
    ...entryValues(batch),
  }
}
const notes = (name, label, lines) => ({ name, label, type: 'info', lines })
const addressGroup = (prefix, hidden) => addressFields.map(part => ({
  ...field(`${prefix}_${part}`, { address_line: 'Address line (house, street)', village_city: 'Village / City', block_locality: 'Block / Locality',
    district: 'District', state: 'State', pin_code: 'PIN Code' }[part], 'text', part !== 'block_locality', [], part === 'block_locality' ? 'Optional' : ''),
  ...(hidden ? { hidden } : {}), ...(part === 'address_line' ? { wide: true } : {}),
}))
const correspondenceHidden = values => values.corr_same_as_permanent !== 'No'
const officialFields = [
  { ...info('info_mis_code','ITI name · MIS Code'), group: '1. Institute & batch' },
  info('info_trade','Trade'),
  info('info_unit','Unit'),
  info('info_shift','Shift'),
  info('info_duration','Course duration'),
  // The academic (session) year is shown; its SIDH session code is sent with the application (SIDH field 16).
  info('info_academic_year','Academic year'),
  { ...hiddenValue('dgt_session_code'), batchInfo: true },
  info('is_dual_mode','Dual mode'),
  { ...field('full_name','Trainee Name','text',true,[],'Letters A–Z and – - \' . only, as on the certificate'), group: '2. Personal details' },
  field('father_guardian_name','Father / Guardian Name','text',true),
  field('mother_name','Mother Name','text',true),
  field('date_of_birth','Date of Birth','date',true),
  select('gender','Gender',[{label:'Male',value:'MALE'},{label:'Female',value:'FEMALE'},{label:'Others',value:'OTHERS'}]),
  field('mobile_number','Mobile Number','tel',true,[],'10 digits without +91 or 0; one number per trainee. It cannot be changed until the NTC is issued (DGT CTS calendar 2026, para 6.2(b)).'),
  field('email','Email ID','email',false,[],'Optional here, but needed before the DET upload; unique. It cannot be changed until the NTC is issued.'),
  { ...select('category','Category',[{label:'General',value:'GENERAL'},{label:'OBC',value:'OBC'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]), group: '3. Category & disability' },
  { ...select('economically_weaker_section','Economic Weaker Section',yesNoOptions), defaultValue: 'No', hint: 'Yes only with the General category',
    dependentOptions: values => values.category && values.category !== 'GENERAL' ? [yesNoOptions[0]] : yesNoOptions },
  { ...select('has_disability','Person With Disability',yesNoOptions), defaultValue: 'No' },
  { ...select('pwd_category','PwD Category',[{label:'Blind',value:'BLIND'},{label:'Deaf',value:'DEAF'},{label:'Motor Disability',value:'MOTOR_DISABILITY'},{label:'Mental Disability',value:'MENTAL_DISABILITY'}]),
    hidden: v => v.has_disability !== 'Yes' },
  ...addressGroup('perm').map((item, index) => index ? item : { ...item, group: '4. Address · Permanent' }),
  { ...select('corr_same_as_permanent','Correspondence address same as permanent?',yesNoOptions), defaultValue: 'Yes' },
  ...addressGroup('corr', correspondenceHidden).map(item => ({ ...item, label: `Correspondence: ${item.label}` })),
  // One card: the examination that makes the trainee eligible for the trade, with the columns of the usual ITI admission
  // form (examination, board, school / college, roll number, year, marks). No further cards are added; a re-admitted
  // trainee recorded with more examinations keeps them, because the server matches the saved records.
  { name: 'qualifications', label: 'Qualifying examination', type: 'rows', layout: 'cards', fixedRows: true, required: true, rowLabel: 'examination', maxRows: 5, newRow: emptyQualification,
    group: '5. Educational qualification', cardTitle: row => row.qualification_level ? `${levelLabel(row.qualification_level)} examination` : 'Qualifying examination',
    hint: 'The examination required for the trade (8th or 10th class as in the trade’s entry qualification below), as on the marksheet. Marks are optional when the board gives grades only.', columns: [
      // A record saved earlier at another level (e.g. Diploma) keeps showing its level.
      { name: 'qualification_level', label: 'Examination passed', type: 'select', required: true,
        options: row => !row.qualification_level || examOptions.some(item => item.value === row.qualification_level) ? examOptions : levelOptions },
      { name: 'board_university', label: 'Board / University', required: true, placeholder: 'e.g. BSEB Patna' },
      { name: 'institution_name', label: 'School / College', required: true, wide: true },
      { name: 'roll_number', label: 'Roll number', required: true },
      { name: 'passing_year', label: 'Passing year', type: 'number', required: true },
      { name: 'subject_basis', label: 'Science & Maths studied?', type: 'select', options: scienceOptions, required: true, wide: true },
      { name: 'total_marks', label: 'Total marks', type: 'number', decimals: 2 },
      { name: 'obtained_marks', label: 'Marks obtained', type: 'number', decimals: 2 },
      { name: 'percentage', label: 'Percentage', type: 'computed', value: percentText },
    ], rowDetails: qualificationDetails,
    subRows: { name: 'subject_marks', label: 'Subject-wise marks (optional)', hint: 'as on the marksheet', rowLabel: 'subject', addLabel: 'Add subject',
      maxRows: SUBJECT_LIMIT, newRow: emptySubject, summary: subjectSummary, columns: [
        { name: 'subject', label: 'Subject', placeholder: 'e.g. Mathematics' },
        { name: 'max_marks', label: 'Maximum marks', type: 'number', decimals: 2 },
        { name: 'obtained_marks', label: 'Marks obtained', type: 'number', decimals: 2 },
        { name: 'percent', label: '%', type: 'computed', value: subjectPercent },
      ] } },
  { ...select('highest_qualification','Highest Qualification',levelOptions), hint: 'SIDH field 11: the highest examination passed, which may be above the one entered above (e.g. 12th)' },
  notes('qualification_summary', 'Trade eligibility', qualificationSummary),
  hiddenValue('entry_level'), hiddenValue('entry_rule'), hiddenValue('entry_trade'), hiddenValue('entry_text'),
  { ...field('admitted_on','Admission Date','date',true,[],'Within the batch’s admission dates, not later than today'), group: '6. Admission details' },
  { ...select('trainee_type','Admission type',[{label:'Trainee',value:'TRAINEE'},{label:'Private',value:'PRIVATE'}]), hint: 'SIDH trainee type: Trainee / Private' },
  { ...select('admission_undertaking','Signed admission undertaking on file',yesNoOptions),
    hint: 'Required: the trainee’s signed undertaking that they hold no active admission in another CTS course (DGT CTS calendar 2026, para 6.2(b)). It is printed with the admission form.' },
  notes('admission_numbers','Numbers and status', ['Application number: generated when the application is saved.', 'Status: Pending Principal review when saved.',
    'SRN: issued when the admission is uploaded to the DET portal (recorded in DET / SIDH status).', 'PRN: recorded after SIDH verification; never on approval.']),
  { ...field('uid_number','UID / Aadhaar Number','text',false,[],'Optional; 12 digits, first digit 2–9, as printed on the Aadhaar card. Name and date of birth on the Aadhaar must match the Class X certificate (DGT CTS calendar 2026, para 6.2(b)). Without Aadhaar, SIDH verifies through its non-Aadhaar process. Stored encrypted and shown masked.'), group: '7. Identity & digital verification' },
  { ...info('uid_on_record','Aadhaar on record'), batchInfo: false, hint: 'Leave the Aadhaar field blank to keep it; enter the number again only to correct it.', hidden: values => !values.uid_on_record },
  field('apaar_id','APAAR ID','text',false,[],'Optional; 12 digits'),
  { ...select('apaar_consent','Trainee’s consent to record the APAAR ID',yesNoOptions,false), hint: 'Separate consent; required when an APAAR ID is entered. Keep the consent form signed by the trainee / parent (DGT CTS calendar 2026, para 6.2(f)).' },
  // Documents are not stored in the ERP: the list follows the answers above, and they are attached to the printed form.
  { ...notes('documents','Documents to attach to the printed admission form (not uploaded or stored in the ERP)',
    values => [...requiredDocuments(values).map(doc => `${doc.name}: ${doc.rule}.`),
      'After saving, print the form from View application → Print admission form and attach these documents to it.']), group: '8. Supporting documents' },
  { ...notes('declaration_points','The applicant confirms', ['All information provided is correct.', 'Educational documents are genuine.',
    'Trade eligibility requirements are fulfilled.', 'Institute rules and applicable DGT regulations are accepted.']), group: '9. Declaration' },
  select('declaration_accepted','Declaration accepted',yesNoOptions),
  select('declared_by','Declared by',[{label:'Applicant',value:'APPLICANT'},{label:'Guardian',value:'GUARDIAN'}]),
  field('declared_by_name','Applicant / guardian name','text',true,[],'Submission date is recorded on save'),
]
const personalStart = officialFields.findIndex(item => item.name === 'full_name')
const application = { id: 'application', serverPaging: true, errorAliases: { eligibility_qualification: 'qualifications', dgt_session_code: 'info_academic_year' }, createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission · नया प्रशिक्षु प्रवेश', saveLabel: 'Save admission', deriveValues: applicationValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Admission applications with their batch, SRN and review status.', formDescription: 'Choose the batch, then fill the nine sections from the original documents. Fields marked * are required.', endpoint: admissionEndpoint,
  savedMessage: result => `Application ${result.application_number || '#' + result.id} recorded · Principal review pending. आवेदन दर्ज हुआ · Principal review बाकी है।`,
  columns: ['application_number', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, reuse_student_id, ...data }) => {
    const same = data.corr_same_as_permanent === 'Yes'
    const apaar = String(data.apaar_id || '').trim()
    return {
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id, dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      // A blank Aadhaar is left out: a new applicant has none, and an edit keeps the Aadhaar on record.
      student: { full_name: data.full_name, mobile_number: data.mobile_number, ...(String(uid_number || '').trim() ? { uid_number: String(uid_number).trim() } : {}), gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: String(data.email || '').trim() || null, category: data.category, highest_qualification: highestQualification(data),
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: economically_weaker_section === 'Yes',
        ...Object.fromEntries(addressFields.map(part => [`perm_${part}`, String(data[`perm_${part}`] || '').trim() || null])),
        corr_same_as_permanent: same,
        ...Object.fromEntries(addressFields.map(part => [`corr_${part}`, same ? null : String(data[`corr_${part}`] || '').trim() || null])),
        apaar_id: apaar || null, ...(apaar ? { apaar_consent: data.apaar_consent === 'Yes' } : {}) },
      qualifications: (data.qualifications || []).map(row => ({ qualification_level: row.qualification_level, subject_basis: row.subject_basis,
        ...Object.fromEntries(qualificationDetails.filter(detail => detail.when(row)).map(detail => [detail.name, String(row[detail.name] || '').trim()])),
        board_university: String(row.board_university || '').trim(), institution_name: String(row.institution_name || '').trim(), roll_number: String(row.roll_number || '').trim(), passing_year: Number(row.passing_year),
        total_marks: row.total_marks === null || row.total_marks === '' ? null : Number(row.total_marks),
        obtained_marks: row.obtained_marks === null || row.obtained_marks === '' ? null : Number(row.obtained_marks),
        subject_marks: (row.subject_marks || []).map(item => ({ subject: String(item.subject || '').trim(), max_marks: Number(item.max_marks), obtained_marks: Number(item.obtained_marks) })) })),
      eligibility_qualification: eligibilityRecord(data, entryOf(data))?.qualification_level || null,
      admission_undertaking: data.admission_undertaking === 'Yes',
      declaration: { accepted: data.declaration_accepted === 'Yes', declared_by: data.declared_by, declared_by_name: String(data.declared_by_name || '').trim() },
    }
  }, fields: [
      { ...field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats; the batch details below fill from it.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${Math.max(0, Number(row.seat_capacity) - Number(row.approved_admissions))} vacant` }), group: '1. Institute & batch' },
      ...officialFields.slice(0, personalStart).map(item => item.group ? { ...item, group: undefined } : item),
      { ...field('reuse_student_id','Re-admission of an earlier trainee (optional)','select',false,[],
        'Only when an earlier trainee of this institute is admitted again: their saved details fill in. Clear it to start a new applicant.',false,{
          serverSearch: true, endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }), group: '2. Personal details', showClear: true },
      ...officialFields.slice(personalStart).map(item => item.name === 'full_name' ? { ...item, group: undefined } : item),
    ]}
// Edit admission: once an application is chosen, load its full record (personal details are not in the list).
async function prefillResubmission(values) {
  const id = Number(values.admission_id)
  if (!id || values.prefilled_admission_id === id) return null
  const row = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${id}`)).data
  if (Number(values.admission_id) !== id) return null
  const yesNo = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
  const asDate = value => { if (!value) return ''; const [y, m, d] = String(value).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d) }
  return {
    ...savedTraineeValues(row), dgt_session_code: row.dgt_session_code ?? '', info_academic_year: String(row.academic_year ?? ''), trainee_type: row.trainee_type ?? '',
    corr_same_as_permanent: yesNo(row.corr_same_as_permanent) || 'Yes', ...entryValues(row),
    admission_undertaking: Number(row.admission_undertaking) ? 'Yes' : '', declaration_accepted: '', declared_by: row.declared_by || '', declared_by_name: row.declared_by_name || '',
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    is_dual_mode: yesNo(row.is_dual_mode), prefilled_admission_id: row.id,
    principal_note: row.admission_status === 'CORRECTION_REQUIRED' ? (row.decision_note || '') : '',
  }
}
// One admission register: each step opens its form for the chosen row (the forms' own tabs are hidden).
const registerActions = [{
  label: 'View application', icon: 'pi pi-eye', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}`,
  detailSummaryTitle: 'Application details (official SIDH fields first, then the admission form)', detailsTransform: applicationView,
  // Decide from the application being read: the review form opens with this application and decision chosen.
  detailActions: [{ label: 'Print admission form', icon: 'pi pi-print', run: data => printAdmissionForm(data)
      || window.alert('Allow pop-ups for this site to print the admission form.') },
    // The full Aadhaar number is for the Principal only; each view is recorded in the audit log.
    { label: 'Show full Aadhaar', icon: 'pi pi-id-card', permission: 'admission.review', run: data => apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${data.id}/aadhaar`)
      .then(({ data: result }) => window.alert(`Aadhaar of ${data.full_name}: ${String(result.uid_number).replace(/(\d{4})(?=\d)/g, '$1 ')}\n(This view is recorded in the audit log.)`))
      .catch(error => window.alert(error.message)) },
    ...[['Approve','APPROVED','pi pi-check','success'],['Return for correction','CORRECTION_REQUIRED','pi pi-undo','warn'],['Reject','REJECTED','pi pi-times','danger']]
    .map(([label, decision, icon, severity]) => ({ label, icon, severity, permission: 'admission.review', section: 'verification',
      when: row => row.admission_status === 'PENDING',
      openForm: row => ({ admission_id: row.id, admission_status: decision }) }))],
}, { label: 'Review', icon: 'pi pi-check-square', permission: 'admission.review', section: 'verification', when: editableAdmission, openForm: row => ({ admission_id: row.id }) },
{ label: 'Edit application', icon: 'pi pi-pencil', permission: 'admission.manage', section: 'resubmit', when: row => editableAdmission(row) && ['NOT_TRACKED','SENT_BACK'].includes(row.portal_status), openForm: row => ({ admission_id: row.id }) },
{ label: 'Add email', icon: 'pi pi-envelope', permission: 'admission.manage', section: 'email', when: row => !Number(row.has_email) && ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status), openForm: row => ({ admission_id: row.id }) },
{ label: 'DET / SIDH status', icon: 'pi pi-send', permission: 'admission.portal', section: 'portal', when: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status), openForm: row => ({ admission_id: row.id }) },
{ label: 'Admission history', icon: 'pi pi-history', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}/history` }]
const definition = {
  writePermission: 'admission.manage',
  sectionGroups: [
    {title:'Admission',subtitle:'Record a trainee\'s application for a batch, track Bihar DET/SIDH status and approve it. Approval creates the enrollment.',ids:['application','resubmit','email','portal','verification']},
    {title:'Enrollment',subtitle:'One enrollment per approved admission, kept for the whole course (no new admission for Second Year). Complete, withdraw or cancel it here; its fee account stays in Fees.',ids:['enrollment','enrollmentStatus']},
  ],
  title: 'Admissions', subtitle: 'Capture trainee information, review the application and link approved enrollment', readiness: 'Applications & decisions connected',
  sections: [
    { ...application, columns: [...application.columns, 'prn'], rowActions: registerActions },
    {
      ...application, id: 'resubmit', menuHidden: true, savedMessage: () => 'Application saved · Principal review pending.', createLabel: 'Edit admission', formTitle: 'Edit admission', deriveValues: prefillResubmission, label: 'Edit application', title: 'Edit pending or returned application',
      description: 'Choosing an application fills in its saved details; change only what needs correcting. Keep the saved trainee details if the profile is shared with an earlier admission. Resolve migrated or verified record corrections through Bihar DET or SIDH.',
      fields: [
        field('admission_id','Application','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED&portal_status=NOT_TRACKED,SENT_BACK', endpoint: application.endpoint, filter: editableAdmission,
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        { ...field('principal_note','Principal’s correction reason','text',false,[],'Correct what the Principal asked for, then save.',true), wide: true, hidden: values => !values.principal_note },
        // Session code and Dual Mode come from the original batch and stay read-only, as in New admission.
        ...application.fields.filter(item => !['batch_id','reuse_student_id'].includes(item.name) && !(item.batchInfo && !['dgt_session_code','info_academic_year','is_dual_mode'].includes(item.name)))
          .map(item => ['info_academic_year','is_dual_mode'].includes(item.name) ? { ...item, group: undefined, hint: 'From the original admission batch' }
            : item.name === 'full_name' ? { ...item, group: '2. Personal details' } : item),
        field('resubmission_note','Resubmission note','textarea'),
      ],
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({ ...values, batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id }),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    { id: 'email', menuHidden: true, serverPaging: true, writePermission: 'admission.manage', label: 'Add email', title: 'Add the trainee’s email',
      description: 'Email is optional on the application, but DET migration and SIDH registration need it (DGT CTS calendar 2026, paras 6.1(b) and 6.2(b)). Record it here when the application has none.',
      endpoint: admissionEndpoint, createLabel: 'Add email', formTitle: 'Add the trainee’s email', savedMessage: () => 'Email recorded.',
      columns: ['application_number','full_name','batch_code','admission_status','portal_status'],
      fields: [
        field('admission_id','Application','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED', endpoint: admissionEndpoint,
          filter: row => !Number(row.has_email) && ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        field('email','Email ID','email',true,[],'Unique for each trainee'),
      ],
      validate: values => ({ email: values.email && (String(values.email).length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(values.email).trim())) ? 'Enter a valid email address.' : '' }),
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/email`,
      toPayload: ({ email }) => ({ email: String(email).trim() }),
    },
    { id: 'portal', menuHidden: true, serverPaging: true, writePermission: 'admission.portal', label: 'Bihar DET / SIDH', title: 'Bihar DET and SIDH status',
      description: 'Record the status shown in Bihar DET or SIDH. Enter the official PRN when SIDH verification is confirmed.',
      endpoint: admissionEndpoint, createLabel: 'Update portal status', formTitle: 'Update official portal status',
      columns: ['application_number','full_name','state_registration_number','admission_status','portal_status','portal_reference','prn','portal_updated_by','portal_updated_at'],
      fields: [
        field('admission_id','Admission','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED', endpoint: admissionEndpoint, filter: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${row.state_registration_number ? `SRN ${row.state_registration_number}` : 'SRN not issued'}`,
        }),
        select('portal_status','Official status',['SENT_BACK','MIGRATED','SIDH_VERIFIED']),
        text('portal_reference','Official portal reference',true),
        { ...text('state_registration_number','State Registration Number (SRN)'), hint: 'Issued by the DET portal when the admission is uploaded. Letters and numbers only.' },
        text('prn','PRN for SIDH verification'),
      ],
      validate: (values, options) => {
        const admission = options.admission_id?.find(item => Number(item.value) === Number(values.admission_id))?.source
        const srn = String(values.state_registration_number || '').trim()
        return {
          portal_status: ['MIGRATED','SIDH_VERIFIED'].includes(values.portal_status) && admission && !Number(admission.has_email)
            ? 'Record the trainee’s email first (Add email in the admission register): DET migration and SIDH registration need it.' : '',
          prn: values.portal_status === 'SIDH_VERIFIED' && !values.prn?.trim() ? 'Enter the official PRN.' : '',
          state_registration_number: srn && !/^[A-Za-z0-9]{1,30}$/.test(srn) ? 'Use letters and numbers only, up to 30 characters.'
            : ['MIGRATED','SIDH_VERIFIED'].includes(values.portal_status) && !srn && !admission?.state_registration_number ? 'Enter the SRN issued by the DET portal.' : '',
        }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/portal-status`,
      toPayload: ({ portal_status, portal_reference, prn, state_registration_number }) => ({ portal_status, portal_reference, ...(portal_status === 'SIDH_VERIFIED' ? { prn } : {}),
        ...(String(state_registration_number || '').trim() ? { state_registration_number: String(state_registration_number).trim().toUpperCase() } : {}) }),
    },
    { id: 'verification', menuHidden: true, serverPaging: true, createLabel: 'Review admission', formTitle: 'Review admission', writePermission: 'admission.review', label: 'Admission review', title: 'Admission review', description: 'Request corrections, approve, or end an application. Approval creates one enrollment and occupies one seat after the details are checked. Record Bihar DET/SIDH status and PRN separately.', endpoint: admissionEndpoint,
      columns: ['application_number','full_name','batch_code','admitted_on','admission_status','portal_status','prn','decision_note'], rowActions: registerActions, validate: (values, options) => {
      const row = options.admission_id?.find(item => item.value === values.admission_id)?.source
      const verified = row?.portal_status === 'SIDH_VERIFIED'
      return {
        admission_status: row?.admission_status === 'CORRECTION_REQUIRED'
          && !['WITHDRAWN', 'CANCELLED'].includes(values.admission_status) && !(verified && values.admission_status === 'APPROVED')
          ? 'Resubmit the returned application before making this decision.'
          : values.admission_status === 'CORRECTION_REQUIRED' && row && !editableAdmission(row)
            ? 'Resolve this correction through Bihar DET or SIDH.' : '',
        eligibility_verified: values.admission_status === 'APPROVED' && values.eligibility_check_needed === 'Yes' && values.eligibility_verified !== 'Yes'
          ? 'Check the vocational or equivalent qualification against the certificate, then choose Yes.' : '',
        decision_note: values.admission_status && values.admission_status !== 'APPROVED' && !values.decision_note?.trim()
          ? (values.admission_status === 'CORRECTION_REQUIRED' ? 'Describe the correction required.' : 'Give the reason for this decision.') : '',
      }
    },
      // A same-sector vocational or equivalent qualification used for a Science-and-Mathematics trade is approved only
      // after the Principal confirms it against the certificate.
      deriveValues: (values, references) => ({ eligibility_check_needed: Number(references.admission_id?.find(item => item.value === values.admission_id)?.source?.eligibility_needs_verification) ? 'Yes' : '' }),
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`,
      toPayload: ({ admission_status, decision_note, eligibility_verified }) => ({ decision: admission_status, ...(decision_note ? { decision_note } : {}),
        ...(admission_status === 'APPROVED' && eligibility_verified ? { eligibility_verified: eligibility_verified === 'Yes' } : {}) }), fields: [
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.admission_status)}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      { ...select('eligibility_verified','Vocational / equivalent qualification checked against the certificate',yesNoOptions,false),
        hint: 'The trade needs Science and Mathematics; this applicant uses a same-sector vocational subject or an equivalent qualification. See View application.',
        hidden: values => !(values.admission_status === 'APPROVED' && values.eligibility_check_needed === 'Yes') },
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', serverPaging: true, columns: ['id','full_name','prn','state_registration_number','batch_code','trade_name','shift_name','portal_status','status','fee_account_status'],
      columnLabels: { fee_account_status: 'Fee account' },
      cellValue: (row, column) => column === 'fee_account_status'
        ? ({ OPEN: 'Open', CLOSED: 'Closed', PENDING_STRUCTURE: 'Pending: fee structure required' }[row.fee_account_status] || row.fee_account_status) : row[column], label: 'Enrollments', title: 'Approved enrollment register', description: 'Created automatically when an admission is approved. Do not create another admission for Second Year. SIDH verification and PRN are tracked separately.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, readOnly: true, rowActions: [{
      label: 'Fee account', when: row => can('fees.view') && Boolean(row.fee_account_id), detailsEndpoint: (row,id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
    }, { label: 'Complete or end', icon: 'pi pi-flag', permission: 'admission.review', section: 'enrollmentStatus', when: row => row.status === 'ACTIVE', openForm: row => ({ enrollment_id: row.id }) }], fields: [] },
    { id: 'enrollmentStatus', menuHidden: true, serverPaging: true, createLabel: 'Update enrollment status', formTitle: 'Update enrollment status', writePermission: 'admission.review', label: 'Enrollment status', title: 'Complete or end enrollment', description: 'Complete an enrollment after the required Course Years pass, or record a withdrawal or cancellation with a reason. The fee account stays open: settle dues or refund any credit in Fees.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`, toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }), fields: [
      field('enrollment_id','Active enrollment','select',true,[],'Choose the enrollment to update',false,{ serverSearch: true, serverQuery: 'status=ACTIVE', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, filter: row => row.status === 'ACTIVE', label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}` }),
      select('status','Final status',['COMPLETED','WITHDRAWN','CANCELLED']),
      field('reason','Reason','textarea',true),
    ]},
  ],
}
</script>
<template>
  <RecordDraft :definition="definition">
  </RecordDraft>
</template>

