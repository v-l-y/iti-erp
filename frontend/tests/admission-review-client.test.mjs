// Pure Node checks for the admission form's client-side review fixes (no browser or database needed).
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { bilingual, bilingualText } from '../src/lib/admissionHindi.js'
import { courseSession, sessionLabel } from '../src/lib/labels.js'

let checks = 0
const ok = (condition, label) => {
  assert.ok(condition, label)
  checks++
}

// Every active validation message (including the new parity and portal messages) must carry a Hindi half.
const messages = [
  'Use letters, digits, / and - only.', 'ITICAT rank is a whole number.', '10 digits (6-9 first), different from primary mobile.',
  'Use English letters only (e.g. Indian).', 'Certificate issue date cannot be after admission date.', 'Enter 1 to 100.',
  'Enter the date the consent form was signed (not in the future).', 'IFSC must be 11 characters (e.g. SBIN0001234).',
  'Account number must be 9 to 18 digits.', 'Provide all four bank details or leave all blank.', 'Account numbers do not match.',
  'RCG applies only to female trainees.', 'SC must match in both SIDH and Bihar reservation categories.',
  'ST must match in both SIDH and Bihar reservation categories.', 'Bihar EWS requires SIDH category General with EWS = Yes.',
  'Enter a valid email address.',
  'A trainee under 18 needs the signed consent form to give an APAAR ID; leave APAAR ID blank until then.',
  'APAAR ID must be 12 digits.', 'APAAR ID can be saved only with the trainee’s separate consent.',
  'Use 20 characters or fewer.', 'Use 30 characters or fewer.', 'Use 50 characters or fewer.', 'Use 99 characters or fewer.',
  'Use 100 characters or fewer.', 'Use 150 characters or fewer.', 'Use 191 characters or fewer.', 'Use 254 characters or fewer.',
  'Trainee must be at least 14 on 17/08/2026.', 'Passing year must be between 2008 and 2026.',
  'Data Entry Operator requires a minimum age of 14 years on the session start date 17/08/2026.',
  'Data Entry Operator allows a maximum age of 25 years on the session start date 17/08/2026.',
  'Data Entry Operator requires Science and Mathematics passed; Mathematics not passed.',
  'Data Entry Operator requires 10th class examination passed.',
  'Data Entry Operator requires Science and Mathematics, a vocational subject in the same sector, or an equivalent qualification.',
  'An Other qualification counts for trade eligibility only as an equivalent qualification.',
  'A Diploma is accepted for a 12th-entry trade only as an equivalent qualification.',
  'Enter the vocational subject.', 'Enter the sector of the vocational subject.', 'Enter the basis of equivalence.',
  'Choose whether Mathematics was passed.', 'Choose whether Science was passed.',
  'Enter the name of the Other qualification.', 'Enter the name of the board / university.',
  'Enter the roll number or the certificate number.', 'Enter the total and obtained marks, or choose another result type.', '10th: Passing year must be between 2019 and 2026.', 'Obtained marks cannot exceed total marks.',
  'Qualification name: 100 characters or fewer.', 'Board / University: 150 characters or fewer.', 'School / institute: 150 characters or fewer.',
  'Roll code: 20 characters or fewer.', 'Roll number: 50 characters or fewer.', 'Certificate number: 50 characters or fewer.', 'Grade: 20 characters or fewer.',
  'Vocational subject: 150 characters or fewer.', 'Sector of the vocational subject: 100 characters or fewer.', 'Basis of equivalence: 200 characters or fewer.',
  'CGPA must be greater than 0 and at most 10.', 'This level is already recorded in another card.',
  'Enter the Science marks of the 10th, obtained and total.', 'Enter the Mathematics marks of the 10th, obtained and total.',
  'Science marks: obtained marks cannot exceed total marks.', 'Mathematics marks: obtained marks cannot exceed total marks.',
  'Science marks: total marks must be at most 999.99.', 'Mathematics marks: total marks must be at most 999.99.',
  'Science: marks below 30% cannot be marked Passed.', 'Mathematics: marks below 30% cannot be marked Passed.',
  'Total marks must be between 0.01 and 99999.99.',
  'Choose whether DET or SIDH sent the record back.', 'Record the trainee’s email first: DET upload and SIDH registration need it.',
  'Enter the official PRN.', 'Use letters and numbers only, up to 30 characters.', 'Enter the SRN issued by the DET portal.',
  'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.',
  'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.',
  'SIDH verification is final: its PRN is retained and the stage cannot leave SIDH_VERIFIED.',
  'Choose the return reason shown by DET / SIDH, or leave it blank.', 'Enter a nonnegative amount, up to 99999999.99.',
  'The PRN generation date cannot be before the admission date.', 'The PRN generation date cannot be in the future.',
  'A return can be recorded only after the DET upload.', 'Record the DET upload and SRN before SIDH verification.',
  'DET upload can follow local approval or a returned record, not SIDH verification.',
  'Resubmit the returned application before making this decision.', 'Resolve this correction through Bihar DET or SIDH.',
  'Check the vocational or equivalent qualification against the certificate, then choose Yes.', 'Describe the correction required.', 'Give the reason for this decision.',
  'SIDH verification and the official PRN are required before this provisional enrollment can be completed.',
  'Clear the PWD category when disability is No', 'Show the other 2 fields', 'Show fewer', 'This field is required',
  'Enter a valid number', 'Must not be negative', 'Enter a 6-digit PIN code.', 'Enter a 10-digit mobile number',
  'Enter a 12-digit Aadhaar number starting with 2-9', 'Use letters and numbers only', 'Enter a valid email address',
  'Use 99 characters or fewer', 'Select a PWD category', 'Date of birth cannot be after the admission date.',
  'Enter a 6-digit PIN code.', '1 field to fix', '3 fields to fix',
  'This batch is not affiliated under DST. Choose Regular (CTS).', 'This batch is affiliated under DST. Choose DST.',
  'EWS applies only to the General (unreserved) category.',
  'Enter a date in the year of the batch’s session, within its admission window and no later than today.',
  'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit).',
  'The result of the qualification used for trade eligibility is awaited. Record the result (edit the application) before approving it.',
  'Qualification #1 (10th): Board / University: 150 characters or fewer.',
  'Qualification #1 (10th): Level, subjects, board / university and passing year are required.',
  'Qualification #1 (10th): Choose whether Mathematics was passed.',
  'Qualification #1 (10th): Enter the vocational subject.',
  'Qualification #1 (10th): Vocational subject: 150 characters or fewer.',
  'Qualification #1 (10th): Passing year must be between 2008 and 2026.',
  'Qualification #1 (10th): Total marks must be between 0.01 and 99999.99.',
  'Qualification #1 (10th): Science: marks below 30% cannot be marked Passed.',
  'Qualification #1 (Other): Enter the name of the Other qualification.',
  'Academic session 2026-2027 uses session code 82026.', '"31/02/2026" is invalid. Enter a date in DD/MM/YYYY format.',
]
for (const message of messages) ok(/[\u0900-\u097F]/.test(bilingualText(message)), `Hindi translation: ${message}`)

// The qualification translator must not split an inner message that itself contains " / ".
const slashMessage = bilingualText('Qualification #1 (10th): Board / University: 150 characters or fewer.')
ok(slashMessage.includes('बोर्ड / विश्वविद्यालय: 150 अक्षर या कम।'), 'qualification inner slash message keeps its Hindi label')
ok(slashMessage.endsWith(' / 10वीं (कार्ड #1): बोर्ड / विश्वविद्यालय: 150 अक्षर या कम।'), 'qualification inner slash message is not mis-split')
ok(bilingualText('2 fields to fix').includes('2 खाने ठीक करें'), 'dynamic error count uses Hindi')
ok(bilingualText('Show the other 3 fields').includes('बाकी 3 खाने दिखाएँ'), 'dynamic show-other-fields uses Hindi')

// DGT names a course cohort by its start and completion year, while the stored/SIDH session is the start-year code.
ok(sessionLabel(2026) === '2026-2027' && sessionLabel(2027) === '2027-2028',
  'an academic session is displayed as its single training year')
ok(courseSession(2026, 24) === '2026-2028', 'a two-year course admitted in 2026 is the 2026-2028 cohort')
ok(courseSession(2026, 12) === '2026-2027' && courseSession(2026, 6) === '2026-2027',
  'one-year and six-month courses use the one-year cohort range')
ok(courseSession(2026, 24) !== sessionLabel(2026), 'the two-year cohort label is distinct from the first training-year master')

// Option labels that were missing from OPTIONS in the review.
const [optionField] = bilingual([{
  name: 'state_reservation_category', label: 'Label', options: [
    'RCG (Reserved Category Girls)', 'Other (as notified by State)', '10th / Matriculation', '12th / Intermediate', 'DET portal',
  ].map(label => ({ label, value: label })),
}])
for (const value of optionField.options) ok(/[\u0900-\u097F]/.test(value.label), `Hindi option: ${value.label}`)

// Lightweight source guards for the validation-parity rules. Behaviour is also exercised in the browser.
const source = ['views/AdmissionView.vue', 'lib/admissionRules.js', 'lib/admissionFields.js', 'lib/admissionRecord.js']
  .map(file => readFileSync(fileURLToPath(new URL(`../src/${file}`, import.meta.url)), 'utf8')).join('\n')
ok(source.includes('birthDate > admittedOn') && source.includes('Date of birth cannot be after the admission date.'),
  'admission validation rejects DOB after the admission date')
ok(source.includes('birthDate > latestBirth'), 'a 14th birthday on the session cut-off date is eligible, as in the API')
ok(source.includes('isoYearsBefore(trainingStart, Number(minimumAge))') && source.includes('isoYearsBefore(trainingStart, Number(maximumAge) + 1)'),
  'admission validation checks trade minimum and maximum age on the session start date')
ok(source.includes("const levelMinimumAge = { '8TH': 12, '10TH': 14, '12TH': 16, DIPLOMA: 17, GRADUATE_AND_ABOVE: 19 }") && source.includes('levelMinimumAge[row.qualification_level] ?? 8'),
  'passing-year minimum by level matches the API (QUALIFICATION_MIN_AGE)')
ok(source.includes('allowedFrom[status]') && source.includes('SENT_BACK: [\'DET_UPLOADED\', \'SENT_BACK\']'),
  'portal validation carries the server transition matrix')
ok(source.includes("'16. Session': d.dgt_session_code")
  && source.includes("'Academic session (training year)': sessionLabel(d.academic_year)")
  && source.includes("'Course session (DGT exam cohort)': courseSession(d.academic_year, d.duration_months)"),
  'the numbered SIDH Session field carries only the official number; the training year and cohort are separate labels')
const formChecks = readFileSync(fileURLToPath(new URL('../src/lib/formChecks.js', import.meta.url)), 'utf8')
ok(formChecks.includes('f.name === \'mobile_number\' && value && !/^[6-9]\\d{9}$/.test(value)'), 'mobile validation matches the API')
ok(/[\u0900-\u097F]/.test(bilingualText('Aadhaar is already on record and cannot be cleared or changed to the no-Aadhaar route. Enter a new Aadhaar number to replace it.')),
  'the recorded-Aadhaar guard message has a Hindi translation')
ok(source.includes("if (values.prefilled_admission_id === id) {")
  && source.includes("return first === values.eligibility_qualification ? null : { eligibility_qualification: first }")
  && source.includes("eligibility_qualification: saved.qualifications[0]?.qualification_level || ''"),
  'Edit/Resubmit keeps the hidden eligibility pointer in step with the first qualification card')
ok(source.includes('dependentOptions: values => (values.original_aadhaar_recorded || values.uid_on_record)')
  && source.includes('aadhaarOptions.slice(0, 1)'),
  'the no-Aadhaar option is withheld when an Aadhaar is already recorded')
ok(source.includes("when: row => row.admission_status === 'APPROVED' && !enrollmentEnded(row),"),
  'the DET/SIDH row action is offered only after institute approval')
const studentApi = readFileSync(fileURLToPath(new URL('../../backend/src/Modules/Student/StudentApi.php', import.meta.url)), 'utf8')
ok(studentApi.includes('ORDER BY a.created_at DESC, a.id DESC') && studentApi.includes('LIMIT 1'),
  'student admission lookup returns the latest admission deterministically')
ok(!studentApi.includes('SELECT a.*, s.uid_last4') && studentApi.includes('a.application_number')
  && !/SELECT[^;]*a\.decision_note/.test(studentApi), 'student admission lookup uses an explicit column whitelist')

// The payload function is read out of its module, which needs Vite to import.
const payloadSource = readFileSync(fileURLToPath(new URL('../src/lib/admissionRecord.js', import.meta.url)), 'utf8')
  .match(/export function bankAccountPayload[\s\S]*?\n}\r?\n/)[0].replace('export ', 'return ')
const bankAccountPayload = new Function(payloadSource)()
const bankDetails = { bank_account_holder: 'A', bank_name: 'SBI', bank_ifsc: 'SBIN0001234' }
ok(bankAccountPayload({ ...bankDetails, bank_account_number: ' 123456789 ' }).bank_account_number === '123456789', 'a typed bank account number is sent')
ok(!('bank_account_number' in bankAccountPayload({ ...bankDetails, bank_on_record: 'XXXXXX6789' })), 'a blank number keeps the account on record')
ok(bankAccountPayload({ bank_on_record: 'XXXXXX6789' }).bank_account_number === null, 'clearing the other bank details removes the account')

console.log(`admission client review checks: ${checks} passed`)
