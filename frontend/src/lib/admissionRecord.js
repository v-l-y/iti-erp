// The saved application: its read-only view, the changes list, and the form section that creates or edits it.
import {
  apaarFormSigned,
  asDate,
  basisText,
  boardText,
  casteCertificateNeeded,
  dateText,
  eligibilityVerificationSignature,
  ewsCertificateNeeded,
  given,
  levelLabel,
  notIticat,
  passedText,
  resultText,
  savedResult,
  stateCategoryOptions,
  subjectPayload,
  textDetails,
  validateApplication,
  yesNoText,
} from './admissionRules'
import {
  ROUND_LABELS,
  SOURCE_LABELS,
  resultPercent,
  subjectMarksText,
  traineeType,
  traineeTypeText,
} from './admissionPrint'
import { codeLabel } from './labels'
import { addressFields, applicationFields, applicationValues, awaitedDetails, savedTraineeValues, withHighest } from './admissionFields'
import { bilingual, bilingualText } from './admissionHindi'
import { apiGet } from './api'
import { session } from './session'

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
        'Bank (DBT)': d.bank_account_masked
          ? `${d.bank_account_holder} · ${d.bank_name} · ${d.bank_ifsc} · A/c ${d.bank_account_masked}`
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

export const applicationView = d => ({
  account: {
    '1. SRN': d.state_registration_number || 'Not issued yet (recorded at DET portal upload)',
    '2. Mobile Number': d.mobile_number,
    '3. UID / Aadhaar Number': d.uid_masked || 'Not given',
    '4. Trainee Name': d.full_name,
    '5. Gender': d.gender || 'Not recorded',
    '6. Date of Birth': dateText(d.date_of_birth) || 'Not recorded',
    '7. Father / Guardian Name': d.father_guardian_name,
    '8. Mother Name': d.mother_name || 'Not recorded',
    '9. Email ID': d.email || 'Not given',
    '10. Category': d.category || 'Not recorded',
    '11. Highest Qualification': d.highest_qualification ? levelLabel(d.highest_qualification) : 'Not recorded',
    '12. ITI MIS Code': d.mis_code,
    '13. Trade': d.trade_name,
    '14. Shift': d.shift_name,
    '15. Unit': d.unit_number,
    '16. Session': d.dgt_session_code,
    '17. Admission Date': dateText(d.admitted_on),
    '18. Trainee Type': traineeTypeText(d),
    '19. Person With Disability': yesNoText(d.has_disability) || 'Not recorded',
    '20. PwD Category': d.pwd_category || '-',
    '21. Is Trainee Dual Mode': yesNoText(d.is_dual_mode),
    '22. Economic Weaker Section': yesNoText(d.economically_weaker_section) || 'Not recorded',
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

// Left out: the server keeps the account number on record. Null: no bank account.
export function bankAccountPayload(data) {
  const text = name => String(data[name] || '').trim()
  if (text('bank_account_number')) return { bank_account_number: text('bank_account_number') }
  return data.bank_on_record && (text('bank_account_holder') || text('bank_name') || text('bank_ifsc')) ? {} : { bank_account_number: null }
}

// `endpoint` is the register the form saves to; the view adds the batch filter of its URL.
export const applicationSection = endpoint => ({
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
  endpoint,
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
          ].map(name => [name, String(data[name] || '').trim() || null])
        ),
        bank_ifsc: String(data.bank_ifsc || '').trim().toUpperCase() || null,
        ...bankAccountPayload(data),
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
})

export async function prefillResubmission(values) {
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
    awaited_details: awaitedDetails(row),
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
