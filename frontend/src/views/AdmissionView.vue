<script setup>
import { can, session } from '../lib/session'
import { apiGet, apiMutate } from '../lib/api'
import RecordDraft from '../components/RecordDraft.vue'
import { admissionBatchAvailable } from '../lib/seats'
import { field, text, select } from '../lib/fields'
import { codeLabel } from '../lib/labels'
import { studentPermissionChoices } from '../lib/permissions'
import { ref } from 'vue'
import { requiredDocuments, printAdmissionForm, UNDERTAKING_POINTS, DECLARATION_POINTS, ANTI_RAGGING_POINTS, SOURCE_LABELS, ROUND_LABELS } from '../lib/admissionPrint'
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
    dgt_session_code: sessionCode.length > 20 ? 'Use 20 characters or fewer.'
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
    state_reservation_category: stateCategoryError(values),
    uid_number: values.uid_number && (!/^[2-9][0-9]{11}$/.test(String(values.uid_number)) || !verhoeffValid(String(values.uid_number)))
      ? 'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit).' : '',
    apaar_id: values.apaar_id && !/^[0-9]{12}$/.test(String(values.apaar_id).trim()) ? 'APAAR ID is 12 digits.' : '',
    apaar_consent: values.apaar_id && values.apaar_consent !== 'Yes' ? 'APAAR ID is saved only with the trainee’s separate consent.' : '',
    perm_pin_code: values.perm_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.perm_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    corr_pin_code: values.corr_same_as_permanent === 'No' && values.corr_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.corr_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    qualifications: qualificationError(values, birthDate),
    eligibility_qualification: eligibilityError(values, batch),
    admission_undertaking: values.admission_undertaking && values.admission_undertaking !== 'Yes' ? 'The signed admission undertaking is required.' : '',
    declaration_accepted: values.declaration_accepted && values.declaration_accepted !== 'Yes' ? 'The applicant or guardian must accept the declaration.' : '',
    ...formV2Errors(values),
    // APAAR Consent Form for Minors
    apaar_consent_form_attached: values.apaar_id && values.apaar_consent === 'Yes' && values.apaar_consent_form_attached !== 'Yes'
      ? 'Consent form is required for trainees under 18 with APAAR ID.' : '',
    apaar_consent_form_reference: values.apaar_consent_form_attached === 'Yes' && !values.apaar_consent_form_reference
      ? 'Consent form reference number is required.' : '',
    apaar_consent_signed_at: values.apaar_consent_form_attached === 'Yes' && !values.apaar_consent_signed_at
      ? 'Consent form signed date is required.' : '',
    apaar_consent_signed_by: values.apaar_consent_form_attached === 'Yes' && !values.apaar_consent_signed_by
      ? 'Consent form signed by (parent/guardian/self) is required.' : '',
  }
}
// Fields added by the admission form update (owner's field list, 9 December 2026); the server runs the same checks.
const casteCertificateNeeded = values => ['SC','ST','BC','EBC','RCG'].includes(values.state_reservation_category)
const ewsCertificateNeeded = values => values.economically_weaker_section === 'Yes' || values.state_reservation_category === 'EWS'
const iticatSource = values => values.admission_source === 'ITICAT_COUNSELLING'
const blank = value => !String(value ?? '').trim()
const bankFields = ['bank_account_holder', 'bank_name', 'bank_ifsc', 'bank_account_number']
function formV2Errors(values) {
  const bankGiven = bankFields.filter(name => !blank(values[name])).length
  return {
    iticat_roll_number: values.iticat_roll_number && !/^[A-Za-z0-9/-]+$/.test(String(values.iticat_roll_number).trim()) ? 'Use letters, digits, / and - only, as on the admit card.' : '',
    full_name_hindi: values.full_name_hindi && !/^[\u0900-\u097F .'-]+$/.test(String(values.full_name_hindi).trim()) ? 'Write the name in Hindi (Devanagari) as on the 10th certificate.' : '',
    alternate_mobile: values.alternate_mobile && (!/^[6-9][0-9]{9}$/.test(String(values.alternate_mobile)) || String(values.alternate_mobile) === String(values.mobile_number))
      ? '10 digits (6-9 first), different from the main mobile.' : '',
    nationality: values.nationality && !/^[A-Za-z ]+$/.test(String(values.nationality).trim()) ? 'Use English letters, e.g. Indian.' : '',
    bc_ebc_certificate_issue_date: casteCertificateNeeded(values) && values.bc_ebc_certificate_issue_date && values.admitted_on && new Date(values.bc_ebc_certificate_issue_date) > new Date(values.admitted_on)
      ? 'The certificate cannot be issued after the admission date.' : '',
    pwd_percentage: values.has_disability === 'Yes' && values.pwd_percentage !== null && values.pwd_percentage !== '' && values.pwd_percentage !== undefined
      && (Number(values.pwd_percentage) < 1 || Number(values.pwd_percentage) > 100) ? 'Enter 1 to 100.' : '',
    bank_ifsc: values.bank_ifsc && !/^[A-Z]{4}0[A-Z0-9]{6}$/.test(String(values.bank_ifsc).trim().toUpperCase()) ? 'IFSC: 4 letters, 0, then 6 letters or digits.' : '',
    bank_account_number: values.bank_account_number && !/^[0-9]{9,18}$/.test(String(values.bank_account_number).trim()) ? 'Account number is 9 to 18 digits.'
      : bankGiven && bankGiven < 4 ? 'Give all four bank details, or leave them all blank.' : '',
    bank_account_confirm: !blank(values.bank_account_number) && String(values.bank_account_confirm || '').trim() !== String(values.bank_account_number).trim()
      ? 'The two account numbers do not match.' : '',
    anti_ragging_undertaking: values.anti_ragging_undertaking && values.anti_ragging_undertaking !== 'Yes' ? 'The signed anti-ragging undertaking is required.' : '',
  }
}
// Bihar reservation category beside the SIDH category (owner decision 5 December 2026); the server runs the same checks.
const stateCategoryOptions = [{label:'UR (Unreserved)',value:'UR'},{label:'EWS',value:'EWS'},{label:'BC',value:'BC'},{label:'EBC',value:'EBC'},
  {label:'RCG (reserved category girls)',value:'RCG'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]
function stateCategoryError(values) {
  const state = values.state_reservation_category
  if (!state || !values.category) return ''
  if (state === 'RCG' && values.gender && values.gender !== 'FEMALE') return 'RCG (reserved category girls) applies only to female trainees.'
  if ((state === 'SC') !== (values.category === 'SC')) return 'SC must be chosen in both the SIDH category and the Bihar category.'
  if ((state === 'ST') !== (values.category === 'ST')) return 'ST must be chosen in both the SIDH category and the Bihar category.'
  if (state === 'EWS' && !(values.category === 'GENERAL' && values.economically_weaker_section === 'Yes')) return 'Bihar EWS needs SIDH category General with EWS Yes.'
  return ''
}
const levelOptions = [{label:'8th',value:'8TH'},{label:'10th',value:'10TH'},{label:'12th',value:'12TH'},{label:'Diploma',value:'DIPLOMA'},{label:'Graduate and Above',value:'GRADUATE_AND_ABOVE'}]
// 12th and Diploma share a rank for ordering only; they are different credentials (see eligibilityError).
const levelRank = { '8TH': 1, '10TH': 2, '12TH': 3, DIPLOMA: 3, GRADUATE_AND_ABOVE: 4 }
const levelLabel = value => levelOptions.find(item => item.value === value)?.label || value
const basisOptions = [{label:'Science & Maths',value:'SCIENCE_MATHEMATICS'},{label:'Vocational (same sector)',value:'VOCATIONAL_SAME_SECTOR'},{label:'Equivalent qualification',value:'EQUIVALENT'},{label:'Other subjects',value:'OTHER'}]
const emptyQualification = () => ({ qualification_level: '', subject_basis: '', vocational_subject: '', vocational_sector: '', equivalence_basis: '',
  board_university: '', institution_name: '', roll_number: '', roll_number_absent_reason: '', passing_year: null, total_marks: null, obtained_marks: null,
  mathematics_passed: '', science_passed: '' })
const passedOptions = [{ label: 'Passed', value: 'Yes' }, { label: 'Not passed', value: 'No' }]
// Mathematics and Science results are asked only where the batch's CTS trade needs them (trade master subject rule)
// and the record is on the Science-and-Mathematics basis.
const subjectResultsNeeded = (row, values) => values?.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'SCIENCE_MATHEMATICS'
// A same-sector vocational subject is recorded with its sector, and an equivalent qualification with the basis of its
// equivalence (trade syllabus: "... or with vocational subject in same sector or its equivalent"); the Principal checks them.
const qualificationDetails = [
  { name: 'vocational_subject', label: 'Vocational subject', placeholder: 'As on the marksheet', when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR', max: 150 },
  { name: 'vocational_sector', label: 'Sector of the vocational subject', placeholder: 'e.g. Electronics, Automotive', when: row => row.subject_basis === 'VOCATIONAL_SAME_SECTOR', max: 100 },
  { name: 'equivalence_basis', label: 'Basis of equivalence', placeholder: 'Board / certificate and the order or notification that makes it equivalent', when: row => row.subject_basis === 'EQUIVALENT', max: 200 },
  { name: 'mathematics_passed', label: 'Mathematics (as on the marksheet)', type: 'select', options: passedOptions, when: subjectResultsNeeded },
  { name: 'science_passed', label: 'Science (as on the marksheet)', type: 'select', options: passedOptions, when: subjectResultsNeeded },
  // Only when the board issued no roll number: the reason is recorded instead of an invented number.
  { name: 'roll_number_absent_reason', label: 'No roll number on the certificate? Reason', placeholder: 'Only if the board issued no roll number',
    when: row => !String(row.roll_number || '').trim(), max: 200 },
]
const textDetails = qualificationDetails.filter(detail => detail.type !== 'select')
const passedText = value => value === null || value === undefined || value === '' ? '' : Number(value) ? 'passed' : 'not passed'
const basisText = row => {
  const label = basisOptions.find(item => item.value === row.subject_basis)?.label || row.subject_basis
  const results = [['Maths', row.mathematics_passed], ['Science', row.science_passed]].filter(([, value]) => passedText(value)).map(([name, value]) => `${name} ${passedText(value)}`)
  return row.subject_basis === 'VOCATIONAL_SAME_SECTOR' && row.vocational_subject ? `${label}: ${row.vocational_subject} (${row.vocational_sector})`
    : row.subject_basis === 'EQUIVALENT' && row.equivalence_basis ? `${label}: ${row.equivalence_basis}`
    : results.length ? `${label} (${results.join(', ')})` : label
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
    if (!row.qualification_level || !row.subject_basis || !String(row.board_university || '').trim()
      || !String(row.institution_name || '').trim() || !row.passing_year)
      return 'Each qualification needs its level, subjects, board / university, school / college and passing year.'
    if (String(row.institution_name).trim().length > 150) return 'School / college: use 150 characters or fewer.'
    if (String(row.roll_number || '').trim().length > 50) return 'Roll number: use 50 characters or fewer.'
    if (row.passing_year < birthYear + 8 || row.passing_year > year) return `Passing year must be between ${birthYear + 8} and ${year}.`
    if (!String(row.roll_number || '').trim() && !String(row.roll_number_absent_reason || '').trim())
      return `${levelLabel(row.qualification_level)}: enter the roll number, or the reason the certificate has none.`
    for (const detail of qualificationDetails.filter(item => item.when(row, values))) {
      if (detail.type === 'select') {
        if (!row[detail.name]) return `${levelLabel(row.qualification_level)}: choose whether ${detail.label.split(' (')[0]} was passed.`
        continue
      }
      const given = String(row[detail.name] || '').trim()
      if (detail.name === 'roll_number_absent_reason') { if (given.length > detail.max) return `Roll number reason: use ${detail.max} characters or fewer.`; continue }
      if (!given) return `${levelLabel(row.qualification_level)}: enter the ${detail.label.toLowerCase()}.`
      if (given.length > detail.max) return `${detail.label}: use ${detail.max} characters or fewer.`
    }
    if (marksGiven === 1) return 'Enter both total and obtained marks, or neither.'
    if (marksGiven === 2 && (Number(row.total_marks) <= 0 || Number(row.obtained_marks) > Number(row.total_marks))) return 'Obtained marks cannot exceed total marks.'
    if (values.highest_qualification && levelRank[row.qualification_level] > levelRank[values.highest_qualification])
      return `${levelLabel(row.qualification_level)} is above the highest qualification; correct either.`
  }
  if (new Set(rows.map(row => row.qualification_level)).size !== rows.length) return 'Record each qualification level once.'
  if (values.highest_qualification && !rows.some(row => row.qualification_level === values.highest_qualification))
    return `Add the ${levelLabel(values.highest_qualification)} record (the highest qualification), or correct the highest qualification.`
  return ''
}
// The trade's entry qualification comes from the CTS trade master; the same check runs on the server.
function eligibilityError(values, batch) {
  const row = (values.qualifications || []).find(item => item.qualification_level && item.qualification_level === values.eligibility_qualification)
  if (!row || !batch?.entry_qualification_level) return ''
  if (levelRank[row.qualification_level] < levelRank[batch.entry_qualification_level]) return `${batch.trade_name} needs ${batch.entry_qualification}.`
  if (row.qualification_level === 'DIPLOMA' && batch.entry_qualification_level === '12TH' && row.subject_basis !== 'EQUIVALENT')
    return 'A Diploma is accepted for a 12th-entry trade only as an equivalent qualification, with the basis of its equivalence.'
  if (batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'OTHER')
    return `${batch.trade_name} needs Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.`
  const failed = [['Mathematics', row.mathematics_passed], ['Science', row.science_passed]].filter(([, value]) => value === 'No').map(([name]) => name)
  if (batch.entry_subject_rule === 'SCIENCE_MATHEMATICS' && row.subject_basis === 'SCIENCE_MATHEMATICS' && failed.length)
    return `${batch.trade_name} needs Science and Mathematics passed; ${failed.join(' and ')} not passed in this qualification.`
  return ''
}
const yesNoOptions = [{ label: 'No', value: 'No' }, { label: 'Yes', value: 'Yes' }]
const yesNoText = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
const dateText = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
// Admission review: the submitted application as the 22 official fields (SIDH Annexure-II order).
const addressText = (d, prefix) => [d[`${prefix}_address_line`], d[`${prefix}_village_city`], d[`${prefix}_post_office`] && `PO ${d[`${prefix}_post_office`]}`, d[`${prefix}_police_station`] && `PS ${d[`${prefix}_police_station`]}`, d[`${prefix}_block_locality`], d[`${prefix}_district`], d[`${prefix}_state`], d[`${prefix}_pin_code`]].filter(Boolean).join(', ')
const applicationViewV2 = d => d.admission_source === null || d.admission_source === undefined ? { 'Admission form update (9 Dec 2026) details': 'Not recorded: saved earlier; edit the application to add them' } : {
  'Admission source': SOURCE_LABELS[d.admission_source] || d.admission_source,
  ...(d.admission_source === 'MANAGEMENT' ? {} : { 'ITICAT roll / rank / registration': [d.iticat_roll_number, d.iticat_rank && `Rank ${d.iticat_rank}`, d.iticat_registration_number].filter(Boolean).join(' · ') || '-',
    'Allotment letter / round': [d.allotment_letter_number, ROUND_LABELS[d.allotment_round]].filter(Boolean).join(' · ') || '-' }),
  'Name in Hindi': d.full_name_hindi || '-', 'Guardian': d.guardian_name || '-',
  'Marital status / Blood group': [codeLabel(d.marital_status), d.blood_group].filter(Boolean).join(' · ') || '-',
  'Nationality / Religion': [d.nationality, codeLabel(d.religion)].filter(Boolean).join(' · ') || '-',
  'Aadhaar': Number(d.aadhaar_not_available) ? 'No Aadhaar: SIDH non-Aadhaar verification' : (d.uid_masked || 'Not given'),
  'Alternate mobile': d.alternate_mobile || '-',
  ...(d.bc_ebc_certificate_number ? { 'Caste certificate': `${d.bc_ebc_certificate_number}, issued ${dateText(d.bc_ebc_certificate_issue_date)} by ${d.caste_certificate_authority || '-'}` } : {}),
  ...(d.ews_certificate_number ? { 'EWS certificate': d.ews_certificate_number } : {}),
  ...(d.residential_certificate_number ? { 'Residential certificate': d.residential_certificate_number } : {}),
  ...(Number(d.has_disability) ? { 'Disability % / UDID': `${d.pwd_percentage ?? '-'}% · ${d.udid_number || '-'}` } : {}),
  'Other quota': d.other_quota && d.other_quota !== 'NONE' ? `${codeLabel(d.other_quota)}: ${d.other_quota_detail || ''}` : 'None',
  'Bank (DBT)': d.bank_account_number ? `${d.bank_account_holder} · ${d.bank_name} · ${d.bank_ifsc} · A/c ${d.bank_account_number}` : 'Not given',
  'Medical fitness certificate': yesNoText(d.medical_fitness_certified) || '-', 'Hostel required': yesNoText(d.hostel_required) || '-',
  'Anti-ragging undertaking': Number(d.anti_ragging_undertaking) ? 'Signed undertaking on file' : 'Not recorded',
}
const applicationView = d => ({ account: {
  '1. SRN': d.state_registration_number || 'Not issued yet (recorded at the DET portal upload)', '2. Mobile Number': d.mobile_number, '3. UID / Aadhaar Number': d.uid_masked || 'Not given',
  '4. Trainee Name': d.full_name, '5. Gender': d.gender, '6. Date of Birth': dateText(d.date_of_birth),
  '7. Father / Guardian Name': d.father_guardian_name, '8. Mother Name': d.mother_name, '9. Email ID': d.email || 'Not given',
  '10. Category': d.category, '11. Highest Qualification': d.highest_qualification, '12. ITI MIS Code': d.mis_code,
  '13. Trade': d.trade_name, '14. Shift': d.shift_name, '15. Unit': d.unit_number, '16. Session': d.dgt_session_code,
  '17. Admission Date': dateText(d.admitted_on), '18. Trainee Type': d.trainee_type, '19. Person With Disability': yesNoText(d.has_disability),
  '20. PwD Category': d.pwd_category || '-', '21. Is Trainee Dual Mode': yesNoText(d.is_dual_mode), '22. Economic Weaker Section': yesNoText(d.economically_weaker_section),
  'Bihar reservation category': stateCategoryOptions.find(item => item.value === d.state_reservation_category)?.label || 'Not recorded (edit the application)',
  'Bihar permanent resident': yesNoText(d.bihar_domicile) || 'Not recorded',
  ...applicationViewV2(d),
  'Application number': d.application_number || 'Not numbered (recorded before the final form)', 'Batch': d.batch_code, 'Application status': d.admission_status,
  'PRN': d.prn || 'After SIDH verification', 'Permanent address': addressText(d, 'perm') || 'Not recorded',
  'Correspondence address': d.corr_same_as_permanent === null || d.corr_same_as_permanent === undefined ? 'Not recorded' : Number(d.corr_same_as_permanent) ? 'Same as permanent' : addressText(d, 'corr'),
  'Qualification used for trade eligibility': d.eligibility_qualification ? levelLabel(d.eligibility_qualification) : 'Not recorded',
  ...(['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(d.eligibility_subject_basis) ? { 'Eligibility verified by Principal': d.eligibility_verified_on
    ? `${d.eligibility_verified_by} on ${dateText(d.eligibility_verified_on)} (checked against the certificate)` : 'Not yet: checked on approval' } : {}),
  'Trade entry qualification': [d.entry_qualification, d.entry_subjects].filter(Boolean).join(' '),
  'APAAR ID': d.apaar_id ? `${d.apaar_id} (consent recorded; signed consent form attached to the printed form)` : 'Not given',
  'Admission undertaking': Number(d.admission_undertaking) ? `Signed undertaking on file: ${UNDERTAKING_POINTS.join(' ')}` : 'Not recorded',
  'Declaration': Number(d.declaration_accepted) ? `Accepted by ${d.declared_by === 'GUARDIAN' ? 'guardian' : 'applicant'} ${d.declared_by_name} on ${dateText(d.declared_on)}${d.declared_place ? ` at ${d.declared_place}` : ''}` : 'Not recorded',
}, qualifications: (d.qualifications || []).map(row => ({ level: levelLabel(row.qualification_level),
  subjects: basisText(row), board_university: row.board_university, school_college: row.institution_name || 'Not recorded',
  roll_number: row.roll_number || `Not issued (${row.roll_number_absent_reason || 'no reason recorded'})`, passing_year: row.passing_year, total_marks: row.total_marks ?? '-', obtained_marks: row.obtained_marks ?? '-',
  percentage: row.percentage === null || row.percentage === undefined ? '-' : `${row.percentage}%` })),
  // Qualification records are never deleted: every addition, correction and removal is listed with who made it.
  qualification_changes: (d.qualification_changes || []).map(change => ({ on: change.created_at, level: levelLabel(change.qualification_level),
    change: { ADDED: 'Added', CHANGED: 'Corrected', REMOVED: 'Removed', RESTORED: 'Restored' }[change.action] || change.action,
    details: changeText(change), by: change.changed_by })) })

// Print preview: build a minimal admission record from form + batch reference and open printAdmissionForm
function printPreview(form, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(form.batch_id))?.source
  if (!batch) return window.alert('Choose a batch first to preview the admission form.')
  const institute = session.activeInstitute
  const d = {
    ...form,
    institute_name: institute?.name || '',
    mis_code: institute?.mis_code || '',
    trade_name: batch.trade_name,
    shift_name: batch.shift_name,
    unit_number: batch.unit_number,
    batch_code: batch.batch_code,
    academic_year: batch.dgt_session,
    is_dual_mode: Number(batch.is_dst_affiliated) === 1,
    entry_qualification: batch.entry_qualification,
    entry_subjects: batch.entry_subjects,
    eligibility_subject_basis: form.qualifications?.find(q => q.qualification_level === form.eligibility_qualification)?.subject_basis || '',
    eligibility_verified_on: null,
    eligibility_verified_by: '',
    state_registration_number: '',
    prn: '',
    portal_status: 'NOT_TRACKED',
    application_number: '',
    admission_status: 'PENDING',
    admission_undertaking: form.admission_undertaking === 'Yes',
    declared_on: new Date().toISOString().slice(0, 10),
    uid_masked: form.uid_on_record || 'Not given',
  }
  printAdmissionForm(d) || window.alert('Allow pop-ups for this site to print the admission form.')
}
const QUALIFICATION_LABELS = { subject_basis: 'Subjects', vocational_subject: 'Vocational subject', vocational_sector: 'Sector', equivalence_basis: 'Equivalence basis',
  board_university: 'Board / University', institution_name: 'School / College', roll_number: 'Roll number', roll_number_absent_reason: 'No roll number (reason)', passing_year: 'Passing year',
  total_marks: 'Total marks', obtained_marks: 'Obtained marks', mathematics_passed: 'Mathematics', science_passed: 'Science' }
const PASSED_FIELDS = ['mathematics_passed', 'science_passed']
function changeText(change) {
  const parse = value => { try { return value ? (typeof value === 'string' ? JSON.parse(value) : value) : {} } catch { return {} } }
  const before = parse(change.before_values), after = parse(change.after_values)
  const shown = (value, key) => value === null || value === undefined || value === '' ? '—'
    : PASSED_FIELDS.includes(key) ? (Number(value) ? 'Passed' : 'Not passed') : String(value)
  if (change.action === 'CHANGED') return Object.keys(QUALIFICATION_LABELS).filter(key => shown(before[key], key) !== shown(after[key], key))
    .map(key => `${QUALIFICATION_LABELS[key]}: ${shown(before[key], key)} → ${shown(after[key], key)}`).join('; ')
  const values = change.action === 'REMOVED' ? before : after
  return [values.board_university, values.roll_number, values.passing_year].filter(Boolean).join(' · ')
}
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
// The final admission form (owner's approved baseline, 4 December 2026) in nine numbered sections. It includes the 22 fields
// of the SIDH upload checklist (DGT CTS calendar 2026, Annexure-II); the Principal's View application keeps their 1-22 order.
// Section 8 lists the documents to attach to the printed form; the ERP does not store documents (owner decision 4 December 2026).
const addressFields = ['address_line','village_city','post_office','police_station','block_locality','district','state','pin_code']
// The saved Aadhaar is never sent back to the form: it shows masked, and a blank Aadhaar field keeps it.
const reusedFields = ['full_name','full_name_hindi','mobile_number','alternate_mobile','gender','father_guardian_name','mother_name','guardian_name','marital_status','blood_group','nationality','religion',
  'email','category','state_reservation_category','highest_qualification','pwd_category','udid_number', ...bankFields,
  ...addressFields.flatMap(part => [`perm_${part}`, `corr_${part}`]), 'apaar_id']
// Saved trainee details as form values: yes/no answers, and qualification records (numbers as numbers).
const savedTraineeValues = row => ({
  ...Object.fromEntries(reusedFields.map(name => [name, row[name] ?? ''])),
  has_disability: yesNoText(row.has_disability), economically_weaker_section: yesNoText(row.economically_weaker_section),
  bihar_domicile: yesNoText(row.bihar_domicile),
  corr_same_as_permanent: yesNoText(row.corr_same_as_permanent), apaar_consent: row.apaar_id ? 'Yes' : '', uid_number: '', uid_on_record: row.uid_masked || '',
  aadhaar_not_available: yesNoText(row.aadhaar_not_available) || 'No', pwd_percentage: row.pwd_percentage === null || row.pwd_percentage === undefined ? null : Number(row.pwd_percentage),
  bank_account_confirm: row.bank_account_number || '', nationality: row.nationality || 'Indian',
  qualifications: row.qualifications?.length ? row.qualifications.map(item => ({ ...emptyQualification(), ...item, institution_name: item.institution_name || '', passing_year: Number(item.passing_year),
    roll_number: item.roll_number ?? '', roll_number_absent_reason: item.roll_number_absent_reason ?? '',
    mathematics_passed: yesNoText(item.mathematics_passed), science_passed: yesNoText(item.science_passed),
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
        has_disability: 'No', economically_weaker_section: 'No', bihar_domicile: '', corr_same_as_permanent: 'Yes', apaar_consent: '',
        aadhaar_not_available: 'No', pwd_percentage: null, bank_account_confirm: '', nationality: 'Indian',
        qualifications: [emptyQualification()], eligibility_qualification: '', prefilled_student_id: null }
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
  if (!batch) return { ...base, info_trade: '', info_shift: '', info_unit: '', info_intake: '', info_duration: '', dgt_session_code: '', is_dual_mode: '', info_window: '', info_entry: '', entry_subject_rule: '' }
  const vacant = Math.max(0, Number(batch.seat_capacity) - Number(batch.approved_admissions))
  return {
    ...base,
    info_trade: batch.trade_name, info_shift: batch.shift_name, info_unit: String(batch.unit_number),
    info_intake: `CTS ${batch.dgt_session} · ${batch.training_pattern_label} · training from ${dateText(batch.training_start_date)}`,
    info_duration: batch.duration_months ? `${batch.duration_months} months` : '',
    dgt_session_code: batch.dgt_session_code, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
    info_window: `${batch.admission_start_date ? `Admission dates ${dateText(batch.admission_start_date)} to` : 'Admissions up to'} ${dateText(batch.admission_end_date)} · ${vacant} of ${batch.seat_capacity} seats vacant`,
    info_entry: [batch.entry_qualification, batch.entry_subjects].filter(Boolean).join(' · ') || 'Not recorded for this trade',
    // Not a field: tells Section 5 whether to ask for the Mathematics and Science results.
    entry_subject_rule: batch.entry_subject_rule || '',
  }
}
const notes = (name, label, lines) => ({ name, label, type: 'info', lines })
const addressGroup = (prefix, hidden) => addressFields.map(part => ({
  ...field(`${prefix}_${part}`, { address_line: 'Address line (house, street)', village_city: 'Village / Mohalla / City', post_office: 'Post Office', police_station: 'Police Station (Thana)', block_locality: 'Block / Locality',
    district: 'District', state: 'State', pin_code: 'PIN Code' }[part], 'text', part !== 'block_locality', [], part === 'block_locality' ? 'Optional' : ''),
  ...(hidden ? { hidden } : {}), ...(part === 'address_line' ? { wide: true } : {}),
}))
const correspondenceHidden = values => values.corr_same_as_permanent !== 'No'
// How the seat was obtained: BCECEB ITICAT counselling, spot / mop-up round, or a management seat where State rules allow it.
const notIticat = values => !values.admission_source || values.admission_source === 'MANAGEMENT'
const sourceFields = [
  { ...select('admission_source','Admission source',Object.entries(SOURCE_LABELS).map(([value, label]) => ({ label, value }))), group: '1. Admission source · ITICAT',
    hint: 'ITICAT (BCECEB) counselling; management seat only where State rules allow it' },
  { ...field('iticat_roll_number','ITICAT Roll Number','text',false,[],'As on the ITICAT admit card; one admission per roll number'), required: iticatSource, hidden: notIticat },
  { ...field('iticat_rank','ITICAT Rank','number',false,[],'From the rank card'), min: 1, hidden: notIticat },
  { ...field('iticat_registration_number','ITICAT Registration Number','text',false), hidden: notIticat },
  { ...field('allotment_letter_number','Allotment Letter Number','text',false), required: iticatSource, hidden: notIticat },
  { ...select('allotment_round','Counselling Round',Object.entries(ROUND_LABELS).map(([value, label]) => ({ label, value })),false), required: iticatSource, hidden: notIticat },
]
const officialFields = [
  { ...info('info_mis_code','ITI name · MIS Code'), group: '1. Institute & batch' },
  info('info_trade','Trade'),
  info('info_unit','Unit'),
  info('info_shift','Shift'),
  { ...info('info_intake','Academic intake'), wide: true },
  info('info_duration','Course duration'),
  info('dgt_session_code','Session code'),
  info('is_dual_mode','Dual mode'),
  { ...info('info_window','Admission window and seats'), wide: true },
  { ...field('full_name','Trainee Name (English)','text',true,[],'Letters A–Z and – - \' . only, as on the 10th certificate'), group: '2. Personal details' },
  field('full_name_hindi','Trainee Name (Hindi) · प्रशिक्षु का नाम','text',true,[],'देवनागरी में, 10वीं के प्रमाण-पत्र के अनुसार'),
  { ...notes('match_warning', 'Match with the 10th certificate', ['Name, date of birth and Aadhaar must match the 10th certificate exactly: a mismatch is the most common reason SIDH verification fails.']), wide: true },
  field('father_guardian_name','Father Name','text',true,[],'SIDH: Father / Guardian name'),
  field('mother_name','Mother Name','text',true),
  field('guardian_name','Guardian Name (if any)','text',false,[],'Optional; only when a guardian other than the parents is responsible'),
  field('date_of_birth','Date of Birth','date',true,[],'As on the 10th certificate'),
  select('gender','Gender',[{label:'Male',value:'MALE'},{label:'Female',value:'FEMALE'},{label:'Others',value:'OTHERS'}]),
  select('marital_status','Marital Status',[{label:'Unmarried',value:'UNMARRIED'},{label:'Married',value:'MARRIED'},{label:'Widowed',value:'WIDOWED'},{label:'Divorced',value:'DIVORCED'}],false),
  select('blood_group','Blood Group',['A+','A-','B+','B-','AB+','AB-','O+','O-'].map(value => ({ label: value, value })),false),
  { ...field('nationality','Nationality','text',true), defaultValue: 'Indian' },
  select('religion','Religion (optional)',[{label:'Hindu',value:'HINDU'},{label:'Muslim',value:'MUSLIM'},{label:'Christian',value:'CHRISTIAN'},{label:'Sikh',value:'SIKH'},{label:'Buddhist',value:'BUDDHIST'},{label:'Jain',value:'JAIN'},{label:'Other',value:'OTHER'}],false),
  field('mobile_number','Mobile Number','tel',true,[],'10 digits without +91 or 0; one number per trainee'),
  field('alternate_mobile','Alternate Mobile','tel',false,[],'Optional; a different number, e.g. a parent'),
  field('email','Email ID','email',false,[],'Required for DET/SIDH portal migration; unique when given', false, null, { warnIfEmpty: 'Needed for DET/SIDH portal migration and SIDH registration' }),
  { ...select('category','Category',[{label:'General',value:'GENERAL'},{label:'OBC',value:'OBC'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]), group: '3. Category & disability' },
  { ...select('economically_weaker_section','Economic Weaker Section',yesNoOptions), defaultValue: 'No', hint: 'Yes only with the General category',
    dependentOptions: values => values.category && values.category !== 'GENERAL' ? [yesNoOptions[0]] : yesNoOptions },
  { ...select('state_reservation_category','Bihar reservation category',stateCategoryOptions), hint: 'From the Bihar caste / EWS certificate; UR when none applies. Kept beside the SIDH category above.' },
  { ...select('bihar_domicile','Bihar permanent resident',yesNoOptions), hint: 'Yes only with a Bihar permanent-resident (domicile) certificate' },
  
  // Caste certificate for a reserved Bihar category; the issuing authority is written as printed on the certificate.
  { ...field('bc_ebc_certificate_number','Caste Certificate Number','text',false,[],'As printed on the caste certificate'), required: casteCertificateNeeded, hidden: values => !casteCertificateNeeded(values) },
  { ...field('bc_ebc_certificate_issue_date','Caste Certificate Issue Date','date',false), required: casteCertificateNeeded, hidden: values => !casteCertificateNeeded(values) },
  { ...field('caste_certificate_authority','Issued by (authority)','text',false,[],'e.g. Circle Officer / SDO, with the place'), required: casteCertificateNeeded, hidden: values => !casteCertificateNeeded(values) },
  { ...field('ews_certificate_number','EWS Certificate Number','text',false,[],'Income and asset certificate'), required: ewsCertificateNeeded, hidden: values => !ewsCertificateNeeded(values) },
  { ...field('residential_certificate_number','Residential (Domicile) Certificate Number','text',false), required: values => values.bihar_domicile === 'Yes', hidden: values => values.bihar_domicile !== 'Yes' },
  { ...select('has_disability','Person With Disability',yesNoOptions), defaultValue: 'No' },
  { ...select('pwd_category','PwD Category',[{label:'Blind',value:'BLIND'},{label:'Deaf',value:'DEAF'},{label:'Motor Disability',value:'MOTOR_DISABILITY'},{label:'Mental Disability',value:'MENTAL_DISABILITY'}]),
    hidden: v => v.has_disability !== 'Yes' },
  { ...field('pwd_percentage','Disability Percentage','number',false,[],'From the disability certificate'), min: 1, max: 100, required: v => v.has_disability === 'Yes', hidden: v => v.has_disability !== 'Yes' },
  { ...field('udid_number','UDID / Disability Certificate Number','text',false), required: v => v.has_disability === 'Yes', hidden: v => v.has_disability !== 'Yes' },
  { ...select('other_quota','Other quota claimed',[{label:'None',value:'NONE'},{label:'Ward of ex-serviceman',value:'EX_SERVICEMAN_WARD'},{label:'Ward of freedom fighter',value:'FREEDOM_FIGHTER_WARD'},{label:'Sports',value:'SPORTS'},{label:'Other (as notified by the State)',value:'OTHER'}],false),
    defaultValue: 'NONE', hint: 'Only as allowed by the State notification for the session; percentages are not fixed in the ERP' },
  { ...field('other_quota_detail','Quota certificate number / details','text',false), required: v => v.other_quota && v.other_quota !== 'NONE', hidden: v => !v.other_quota || v.other_quota === 'NONE' },
  ...addressGroup('perm').map((item, index) => index ? item : { ...item, group: '4. Address · Permanent' }),
  { ...select('corr_same_as_permanent','Correspondence address same as permanent?',yesNoOptions), defaultValue: 'Yes' },
  ...addressGroup('corr', correspondenceHidden).map(item => ({ ...item, label: `Correspondence: ${item.label}` })),
  { ...select('highest_qualification','Highest Qualification',levelOptions), group: '5. Educational qualification' },
  { name: 'qualifications', label: 'Qualification records', type: 'rows', required: true, rowLabel: 'qualification', addLabel: 'Add qualification', maxRows: 5, newRow: emptyQualification, layout: 'cards',
    hint: 'One row per qualification, including the highest (marks optional, both or neither). Percentage is calculated. A trade that needs Science and Mathematics asks for both results.', columns: [
      { name: 'qualification_level', label: 'Level', type: 'select', options: levelOptions, width: 1.4 },
      { name: 'subject_basis', label: 'Subjects', type: 'select', options: basisOptions, width: 2.1 },
      { name: 'board_university', label: 'Board / University', width: 1.6, optionsFrom: { endpoint: id => `/api/institutes/${id}/boards`, serverSearch: true, label: r => r.name, value: 'name', filter: r => r.active !== false } },
      { name: 'institution_name', label: 'School / College', width: 1.8, optionsFrom: { endpoint: id => `/api/institutes/${id}/institutions`, serverSearch: true, label: r => r.name, value: 'name', filter: r => r.active !== false } },
      { name: 'roll_number', label: 'Roll number', width: 1.2 },
      { name: 'passing_year', label: 'Passing year', type: 'number', width: 0.9, min: 1950, max: new Date().getFullYear() },
      { name: 'total_marks', label: 'Total marks', type: 'number', decimals: 0, width: 0.8 },
      { name: 'obtained_marks', label: 'Obtained', type: 'number', decimals: 0, width: 0.8 },
      { name: 'percentage', label: '%', type: 'computed', value: percentText, width: 0.7 },
    ], rowDetails: qualificationDetails },
  { ...select('eligibility_qualification','Qualification used for trade eligibility',[]), hint: 'Checked against the trade’s CTS entry qualification below',
    dependentOptions: values => (values.qualifications || []).filter(row => row.qualification_level)
      .map(row => ({ label: `${levelLabel(row.qualification_level)} · ${basisOptions.find(item => item.value === row.subject_basis)?.label || 'subjects not chosen'}`, value: row.qualification_level })) },
  { ...notes('eligibility_check', 'Principal’s check', ['An equivalent qualification, or a same-sector vocational subject for a trade that needs Science and Mathematics, is verified by the Principal against the certificate before approval.']),
    hidden: values => !(values.qualifications || []).some(row => ['VOCATIONAL_SAME_SECTOR', 'EQUIVALENT'].includes(row.subject_basis)) },
  { ...info('info_entry','Entry qualification of the trade (CTS trade master)'), wide: true },
  { ...field('admitted_on','Admission Date','date',true,[],'Within the admission dates shown above, not later than today'), group: '6. Admission details' },
  { ...select('trainee_type','Trainee type (SIDH)',[{label:'Trainee',value:'TRAINEE'},{label:'Private',value:'PRIVATE'}]), hint: 'SIDH trainee type: Trainee / Private' },
  { ...select('medical_fitness_certified','Medical fitness certificate received',yesNoOptions), hint: 'Save with No if still awaited; the Principal approves only after it is Yes' },
  { ...select('hostel_required','Hostel required',yesNoOptions,false) },
  notes('undertaking_points', 'Admission undertaking: the trainee (or guardian) signs that', UNDERTAKING_POINTS),
  { ...select('admission_undertaking','Signed admission undertaking (all points above) on file',yesNoOptions), hint: 'Required; the undertaking is printed with the admission form' },
  notes('admission_numbers','Numbers and status', ['Application number: generated when the application is saved.', 'Status: Pending Principal review when saved.',
    'SRN: issued when the admission is uploaded to the DET portal (recorded in DET / SIDH status).', 'PRN: recorded after SIDH verification; never on approval.']),
  { ...select('aadhaar_not_available','Aadhaar',[{label:'Trainee has Aadhaar',value:'No'},{label:'No Aadhaar (SIDH non-Aadhaar verification)',value:'Yes'}]), defaultValue: 'No', group: '7. Identity & digital verification' },
  { ...field('uid_number','UID / Aadhaar Number','text',false,[],'12 digits, first digit 2–9, as printed on the Aadhaar card. Stored encrypted and shown masked.'),
    required: values => values.aadhaar_not_available !== 'Yes' && !values.uid_on_record, hidden: values => values.aadhaar_not_available === 'Yes' },
  { ...info('uid_on_record','Aadhaar on record'), batchInfo: false, hint: 'Leave the Aadhaar field blank to keep it; enter the number again only to correct it.', hidden: values => !values.uid_on_record, value: values => values.uid_on_record, action: { label: 'Edit', icon: 'pi pi-pencil', handler: (form) => { form.uid_number = ''; form.uid_on_record = ''; } } },
  field('apaar_id','APAAR ID','text',false,[],'Optional; 12 digits'),
  { ...select('apaar_consent','Trainee’s consent to record the APAAR ID',yesNoOptions,false), hint: 'Separate consent; required when an APAAR ID is entered', required: values => String(values.apaar_id || '').trim().length === 12 },
  
  // APAAR Consent Form for Minors (Open Decision #7)
  { ...field('apaar_consent_form_attached','Consent Form Attached','select',false,[],'Required for trainees under 18 with APAAR ID',false,{ options: [{label:'Yes',value:'Yes'},{label:'No',value:'No'}] }), hidden: values => !values.apaar_id || values.apaar_consent !== 'Yes' },
  { ...field('apaar_consent_form_reference','Consent Form Reference','text',false,[],'Document reference number from signed consent form'), hidden: values => !values.apaar_consent_form_attached || values.apaar_consent_form_attached !== 'Yes' },
  { ...field('apaar_consent_signed_at','Consent Form Signed Date','date',false,[],'Date the consent form was signed'), hidden: values => !values.apaar_consent_form_attached || values.apaar_consent_form_attached !== 'Yes' },
  { ...field('apaar_consent_signed_by','Consent Form Signed By','select',false,[],'Who signed the consent form',false,{ options: [{label:'Father',value:'PARENT'},{label:'Mother',value:'PARENT'},{label:'Guardian',value:'GUARDIAN'},{label:'Self (18+)',value:'SELF'}] }), hidden: values => !values.apaar_consent_form_attached || values.apaar_consent_form_attached !== 'Yes' },
  
  { ...field('bank_account_holder','Account Holder Name','text',false,[],'Optional; for scholarship / DBT. Give all four or none.'), group: 'Bank details for scholarship / DBT (optional)' },
  field('bank_name','Bank Name','text',false),
  field('bank_ifsc','IFSC','text',false,[],'11 characters, e.g. SBIN0001234'),
  field('bank_account_number','Account Number','text',false,[],'9 to 18 digits'),
  { ...field('bank_account_confirm','Account Number (again)','text',false,[],'Type it again to confirm'), required: values => !blank(values.bank_account_number), hidden: values => blank(values.bank_account_number) },
  // Documents are not stored in the ERP: the list follows the answers above, and they are attached to the printed form.
  { ...notes('documents','Documents to attach to the printed admission form (not uploaded or stored in the ERP)',
    values => [...requiredDocuments(values).map(doc => `${doc.name}: ${doc.rule}.`),
      'After saving, print the form from View application → Print admission form and attach these documents to it.']), group: '8. Supporting documents' },
  { ...notes('declaration_points','The applicant confirms · आवेदक घोषणा करता/करती है', DECLARATION_POINTS), group: '9. Declaration' },
  select('declaration_accepted','Declaration accepted',yesNoOptions),
  notes('anti_ragging_points','Anti-ragging and institute rules · रैगिंग विरोधी शपथ', ANTI_RAGGING_POINTS),
  { ...select('anti_ragging_undertaking','Signed anti-ragging undertaking on file',yesNoOptions), hint: 'Required; printed with the admission form' },
  select('declared_by','Declared by',[{label:'Applicant',value:'APPLICANT'},{label:'Guardian',value:'GUARDIAN'}]),
  field('declared_by_name','Applicant / guardian name','text',true,[],'Submission date is recorded on save'),
  field('declared_place','Place','text',true,[],'Where the declaration is signed'),
]
const application = { id: 'application', serverPaging: true, createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission · नया प्रशिक्षु प्रवेश', saveLabel: 'Save admission', deriveValues: applicationValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Admission applications with their batch, SRN and review status.', formDescription: 'Choose the batch, then fill the nine sections from the original documents. Fields marked * are required.', endpoint: admissionEndpoint,
  savedMessage: result => `Application ${result.application_number || '#' + result.id} recorded · Principal review pending. आवेदन दर्ज हुआ · Principal review बाकी है।`,
  columns: ['application_number', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, bihar_domicile, pwd_category, uid_number, reuse_student_id, ...data }) => {
    const same = data.corr_same_as_permanent === 'Yes'
    const apaar = String(data.apaar_id || '').trim()
    // APAAR Consent Form fields for minors
    const apaarConsentFields = data.apaar_consent === 'Yes' && data.apaar_consent_form_attached === 'Yes'
      ? {
          apaar_consent_form_attached: true,
          apaar_consent_form_reference: data.apaar_consent_form_reference || null,
          apaar_consent_signed_at: data.apaar_consent_signed_at || null,
          apaar_consent_signed_by: data.apaar_consent_signed_by || null,
        }
      : { apaar_consent_form_attached: false }
    return {
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id, dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      admission_source: data.admission_source,
      ...Object.fromEntries(['iticat_roll_number','iticat_registration_number','allotment_letter_number'].map(name => [name, notIticat(data) ? null : String(data[name] || '').trim() || null])),
      iticat_rank: notIticat(data) || data.iticat_rank === null || data.iticat_rank === '' || data.iticat_rank === undefined ? null : Number(data.iticat_rank),
      allotment_round: notIticat(data) ? null : data.allotment_round || null,
      ...(casteCertificateNeeded(data) ? { bc_ebc_certificate_number: String(data.bc_ebc_certificate_number || '').trim() || null,
        bc_ebc_certificate_issue_date: data.bc_ebc_certificate_issue_date || null, caste_certificate_authority: String(data.caste_certificate_authority || '').trim() || null } : {}),
      ews_certificate_number: ewsCertificateNeeded({ ...data, economically_weaker_section }) ? String(data.ews_certificate_number || '').trim() || null : null,
      residential_certificate_number: bihar_domicile === 'Yes' ? String(data.residential_certificate_number || '').trim() || null : null,
      other_quota: data.other_quota || 'NONE', other_quota_detail: data.other_quota && data.other_quota !== 'NONE' ? String(data.other_quota_detail || '').trim() || null : null,
      medical_fitness_certified: data.medical_fitness_certified === 'Yes' ? true : data.medical_fitness_certified === 'No' ? false : null,
      hostel_required: data.hostel_required === 'Yes' ? true : data.hostel_required === 'No' ? false : null,
      anti_ragging_undertaking: data.anti_ragging_undertaking === 'Yes',
      // A blank Aadhaar is left out: a new applicant has none, and an edit keeps the Aadhaar on record.
      student: { full_name: data.full_name, mobile_number: data.mobile_number, ...(data.aadhaar_not_available !== 'Yes' && String(uid_number || '').trim() ? { uid_number: String(uid_number).trim() } : {}), gender: data.gender,
        aadhaar_not_available: data.aadhaar_not_available === 'Yes',
        ...Object.fromEntries(['full_name_hindi','guardian_name','nationality','alternate_mobile','udid_number','bank_account_holder','bank_name','bank_account_number']
          .map(name => [name, String(data[name] || '').trim() || null])),
        bank_ifsc: String(data.bank_ifsc || '').trim().toUpperCase() || null,
        marital_status: data.marital_status || null, blood_group: data.blood_group || null, religion: data.religion || null,
        pwd_percentage: has_disability === 'Yes' && data.pwd_percentage !== null && data.pwd_percentage !== '' && data.pwd_percentage !== undefined ? Number(data.pwd_percentage) : null,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: String(data.email || '').trim() || null, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        ...(has_disability === 'Yes' ? {} : { udid_number: null }),
        economically_weaker_section: economically_weaker_section === 'Yes',
        state_reservation_category: data.state_reservation_category || null, bihar_domicile: bihar_domicile === 'Yes',
        ...Object.fromEntries(addressFields.map(part => [`perm_${part}`, String(data[`perm_${part}`] || '').trim() || null])),
        corr_same_as_permanent: same,
        ...Object.fromEntries(addressFields.map(part => [`corr_${part}`, same ? null : String(data[`corr_${part}`] || '').trim() || null])),
        apaar_id: apaar || null, ...(apaar ? { apaar_consent: data.apaar_consent === 'Yes' } : {}),
        ...apaarConsentFields },
      qualifications: (data.qualifications || []).map(row => ({ qualification_level: row.qualification_level, subject_basis: row.subject_basis,
        ...Object.fromEntries(textDetails.filter(detail => detail.when(row, data)).map(detail => [detail.name, String(row[detail.name] || '').trim()])),
        // Mathematics / Science results go with a Science-and-Mathematics record when recorded.
        ...(row.subject_basis === 'SCIENCE_MATHEMATICS' ? Object.fromEntries(['mathematics_passed', 'science_passed']
          .filter(name => ['Yes', 'No'].includes(row[name])).map(name => [name, row[name] === 'Yes'])) : {}),
        board_university: String(row.board_university || '').trim(), institution_name: String(row.institution_name || '').trim(),
        roll_number: String(row.roll_number || '').trim(), passing_year: Number(row.passing_year),
        total_marks: row.total_marks === null || row.total_marks === '' ? null : Number(row.total_marks),
        obtained_marks: row.obtained_marks === null || row.obtained_marks === '' ? null : Number(row.obtained_marks) })),
      eligibility_qualification: data.eligibility_qualification,
      admission_undertaking: data.admission_undertaking === 'Yes',
      declaration: { accepted: data.declaration_accepted === 'Yes', declared_by: data.declared_by, declared_by_name: String(data.declared_by_name || '').trim(), place: String(data.declared_place || '').trim() },
    }
  }, fields: [
      { ...field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats; the batch details below fill from it.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${Math.max(0, Number(row.seat_capacity) - Number(row.approved_admissions))} vacant` }), group: '1. Institute & batch' },
      ...officialFields.slice(0, 9).map(item => item.group ? { ...item, group: undefined } : item),
      ...sourceFields,
      { ...field('reuse_student_id','Re-admission of an earlier trainee (optional)','select',false,[],
        'Only when an earlier trainee of this institute is admitted again: their saved details fill in. Clear it to start a new applicant.',false,{
          serverSearch: true, endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }), group: '2. Personal details', showClear: true },
      ...officialFields.slice(9).map(item => item.name === 'full_name' ? { ...item, group: undefined } : item),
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
    ...savedTraineeValues(row), dgt_session_code: row.dgt_session_code ?? '', trainee_type: row.trainee_type ?? '',
    corr_same_as_permanent: yesNo(row.corr_same_as_permanent) || 'Yes', eligibility_qualification: row.eligibility_qualification || '',
    entry_subject_rule: row.entry_subject_rule || '',
    admission_undertaking: Number(row.admission_undertaking) ? 'Yes' : '', declaration_accepted: '', declared_by: row.declared_by || '', declared_by_name: row.declared_by_name || '',
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    is_dual_mode: yesNo(row.is_dual_mode), prefilled_admission_id: row.id,
    principal_note: row.admission_status === 'CORRECTION_REQUIRED' ? (row.decision_note || '') : '',
    bc_ebc_certificate_number: row.bc_ebc_certificate_number || '', bc_ebc_certificate_issue_date: asDate(row.bc_ebc_certificate_issue_date),
    ...Object.fromEntries(['admission_source','iticat_registration_number','iticat_roll_number','allotment_letter_number','allotment_round','caste_certificate_authority',
      'ews_certificate_number','residential_certificate_number','other_quota_detail','declared_place'].map(name => [name, row[name] ?? ''])),
    iticat_rank: row.iticat_rank === null || row.iticat_rank === undefined ? null : Number(row.iticat_rank), other_quota: row.other_quota || 'NONE',
    medical_fitness_certified: yesNo(row.medical_fitness_certified), hostel_required: yesNo(row.hostel_required),
    anti_ragging_undertaking: Number(row.anti_ragging_undertaking) ? 'Yes' : '',
    // APAAR Consent Form fields
    apaar_consent_form_attached: row.apaar_consent_form_attached ? 'Yes' : 'No',
    apaar_consent_form_reference: row.apaar_consent_form_reference || null,
    apaar_consent_signed_at: row.apaar_consent_signed_at || null,
    apaar_consent_signed_by: row.apaar_consent_signed_by || null,
  }
}
// Create a portal login for an approved admission. The temporary password is generated in the browser and shown
// once; the server never stores or logs it.
const studentLoginDialog = ref(false)
const studentLoginSaving = ref(false)
const studentLoginError = ref('')
const studentLoginNotice = ref('')
const studentLoginResult = ref(null)
const studentLoginCopied = ref(false)
const studentLoginForm = ref({ application_number: '', email: '', username: '', temporary_password: '' })
function temporaryPassword() {
  const alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%&*'
  const bytes = new Uint8Array(16)
  crypto.getRandomValues(bytes)
  return Array.from(bytes, byte => alphabet[byte % alphabet.length]).join('')
}
function suggestedUsername(row) {
  const base = String(row.application_number || `student${row.student_id || ''}`).toLowerCase()
    .replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '')
  return (/^[a-z0-9]/.test(base) ? base : `s_${base}`).slice(0, 50)
}
async function openStudentLogin(row) {
  studentLoginError.value = ''
  studentLoginNotice.value = ''
  studentLoginResult.value = null
  studentLoginCopied.value = false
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
    application_number: row.application_number || '', email: detail.email || '',
    username: suggestedUsername(row), temporary_password: temporaryPassword(),
  }
  studentLoginDialog.value = true
}
async function copyStudentPassword() {
  try {
    await navigator.clipboard.writeText(studentLoginForm.value.temporary_password)
    studentLoginCopied.value = true
    setTimeout(() => { studentLoginCopied.value = false }, 1500)
  } catch {
    studentLoginError.value = 'Copy failed; select the password and copy it manually.'
  }
}
async function createStudentLogin() {
  studentLoginError.value = ''
  studentLoginSaving.value = true
  try {
    const result = await apiMutate(`/api/institutes/${session.activeInstitute?.id}/student-users`, {
      email: studentLoginForm.value.email.trim(),
      username: studentLoginForm.value.username.trim(),
      temporary_password: studentLoginForm.value.temporary_password,
      application_number: studentLoginForm.value.application_number,
      permissions: studentPermissionChoices.map(([code]) => code),
    })
    studentLoginResult.value = {
      email_sent: Boolean(result.email_sent),
      username: studentLoginForm.value.username.trim(),
      temporary_password: studentLoginForm.value.temporary_password,
    }
    studentLoginNotice.value = result.email_sent
      ? 'Student login created. The sign-in details were emailed to the trainee.'
      : 'Email was not sent; give these details to the trainee in person.'
  } catch (error) {
    studentLoginError.value = error.message || 'The student login could not be created.'
  } finally {
    studentLoginSaving.value = false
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
{ label: 'Create student login', icon: 'pi pi-user-plus', permission: 'student.accounts.manage', when: row => row.admission_status === 'APPROVED' && Number(row.has_user_login) === 0, run: row => openStudentLogin(row) },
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
        ...sourceFields,
        // Session code and Dual Mode come from the original batch and stay read-only, as in New admission.
        ...application.fields.filter(item => !['batch_id','reuse_student_id'].includes(item.name) && !sourceFields.includes(item) && !(item.batchInfo && !['dgt_session_code','is_dual_mode'].includes(item.name)))
          .map(item => ['dgt_session_code','is_dual_mode'].includes(item.name) ? { ...item, group: undefined, hint: 'From the original admission batch' }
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
      // An equivalent qualification, or a same-sector vocational subject used for a Science-and-Mathematics trade, is
      // approved only after the Principal confirms it against the certificate.
      deriveValues: (values, references) => ({ eligibility_check_needed: Number(references.admission_id?.find(item => item.value === values.admission_id)?.source?.eligibility_needs_verification) ? 'Yes' : '' }),
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`,
      toPayload: ({ admission_status, decision_note, eligibility_verified }) => ({ decision: admission_status, ...(decision_note ? { decision_note } : {}),
        ...(admission_status === 'APPROVED' && eligibility_verified ? { eligibility_verified: eligibility_verified === 'Yes' } : {}) }), fields: [
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.admission_status)}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      { ...select('eligibility_verified','Vocational / equivalent qualification checked against the certificate',yesNoOptions,false),
        hint: 'This applicant uses an equivalent qualification, or a same-sector vocational subject for a trade that needs Science and Mathematics. See View application.',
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
    <template #form-context="{ section, form, references }">
      <div v-if="['application', 'resubmit'].includes(section.id)">
        <Button label="Print preview" icon="pi pi-print" severity="secondary" outlined @click="printPreview(form, references)" />
      </div>
    </template>
  </RecordDraft>

  <Dialog v-model:visible="studentLoginDialog" modal header="Create student login" :style="{ width: 'min(600px, 96vw)' }">
    <form v-if="!studentLoginResult" class="flex flex-column gap-3" @submit.prevent="createStudentLogin">
      <p class="mt-0 text-color-secondary">Application {{ studentLoginForm.application_number }} · only an approved admission can receive a login.</p>
      <div class="flex flex-column gap-2">
        <label for="student-login-email">Email</label>
        <InputText id="student-login-email" v-model="studentLoginForm.email" type="email" autocomplete="email" required />
      </div>
      <div class="flex flex-column gap-2">
        <label for="student-login-username">Username</label>
        <InputText id="student-login-username" v-model="studentLoginForm.username" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
        <small class="text-color-secondary">Suggested from the application number; 3–50 letters, numbers or underscore.</small>
      </div>
      <div class="flex flex-column gap-2">
        <label for="student-login-password">Temporary password</label>
        <div class="flex gap-2">
          <InputText id="student-login-password" :model-value="studentLoginForm.temporary_password" readonly class="flex-1" />
          <Button type="button" label="Copy" icon="pi pi-copy" severity="secondary" @click="copyStudentPassword" />
          <Button type="button" label="New" icon="pi pi-refresh" severity="secondary" text @click="studentLoginForm.temporary_password = temporaryPassword()" />
        </div>
        <small class="text-color-secondary">At least 12 characters. The trainee must change it at first login.</small>
      </div>
      <Message v-if="studentLoginError" severity="error" class="error-notice" :closable="false" role="alert">{{ studentLoginError }}</Message>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" @click="studentLoginDialog = false" />
        <Button label="Create login" icon="pi pi-user-plus" type="submit" :loading="studentLoginSaving" />
      </div>
    </form>
    <div v-else class="flex flex-column gap-3">
      <Message :severity="studentLoginResult.email_sent ? 'success' : 'warn'" :closable="false" role="status">{{ studentLoginNotice }}</Message>
      <div v-if="!studentLoginResult.email_sent" class="surface-50 border-round p-3 flex flex-column gap-2">
        <div><span class="text-color-secondary text-sm">Username</span><div class="font-semibold">{{ studentLoginResult.username }}</div></div>
        <div>
          <span class="text-color-secondary text-sm">Temporary password</span>
          <div class="flex align-items-center gap-2">
            <code class="font-semibold">{{ studentLoginResult.temporary_password }}</code>
            <Button type="button" :label="studentLoginCopied ? 'Copied' : 'Copy password'" icon="pi pi-copy" size="small" severity="secondary" @click="copyStudentPassword" />
          </div>
        </div>
        <small class="text-color-secondary">This password is shown only once. It is not stored or logged.</small>
      </div>
      <div class="flex justify-content-end">
        <Button label="Done" severity="secondary" @click="studentLoginDialog = false" />
      </div>
    </div>
  </Dialog>
</template>

