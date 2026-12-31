// Fields of the admission form, and the values it derives or copies from a batch or an earlier application.
import {
  ANTI_RAGGING_POINTS,
  DECLARATION_POINTS,
  courseDuration,
  ROUND_LABELS,
  SOURCE_LABELS,
  TRAINEE_TYPES,
  requiredDocuments,
  traineeType,
} from './admissionPrint'
import {
  BOARDS,
  MARKED_SUBJECTS,
  ROLL_CODE_BOARDS,
  aadhaarOptions,
  apaarFormNeeded,
  apaarFormSigned,
  asDate,
  bankFields,
  basisOptions,
  blank,
  boardOptions,
  byCgpa,
  byMarks,
  cardLevelOptions,
  casteCertificateNeeded,
  correspondenceHidden,
  dateOfBirthHintFor,
  dateText,
  emptyQualification,
  ewsCertificateNeeded,
  given,
  info,
  iticatSource,
  levelLabel,
  levelOptions,
  levelRank,
  notIticat,
  notes,
  percentText,
  qualificationDetails,
  resultOptions,
  stateCategoryOptions,
  subjectMarksNeeded,
  subjectMarksShown,
  subjectValues,
  yesNoOptions,
  yesNoText,
} from './admissionRules'
import { session } from './session'
import { admissionBatchAvailable, vacantSeats } from './seats'
import { courseSession } from './labels'
import { bilingualText } from './admissionHindi'
import { apiGet } from './api'
import { field, select } from './fields'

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
      info_session: '',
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
    info_intake: `${batch.training_pattern_label} · training from ${dateText(batch.training_start_date)}`,
    info_duration: batch.duration_months ? courseDuration(batch.duration_months) : '',
    info_session: batch.duration_months ? courseSession(batch.dgt_session, batch.duration_months) : '',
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
export const addressFields = [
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

// SIDH refuses a trainee without these (DGT CTS calendar 2026, Annexure-II rows 3, 9, 11 and 20), so a new admission needs
// them. An application saved without one, when they could still be added later, can be edited with it blank.
export const awaitedDetails = row => [
  !row.email && 'email',
  !(row.uid_masked && row.uid_masked !== 'Not given') && !Number(row.aadhaar_not_available) && 'uid_number',
  Number(row.has_disability) && !row.pwd_category && 'pwd_category',
  !row.highest_qualification && 'highest_qualification',
].filter(Boolean).join(' ')
const sidhRequired = name => values => !String(values.awaited_details || '').split(' ').includes(name)

export const savedTraineeValues = row => ({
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
  // Only the masked number is sent; a blank field keeps the one on record.
  bank_on_record: row.bank_account_masked || '',
  bank_account_confirm: '',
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

const hasOtherCard = values => (values.qualifications || []).some(row => row.qualification_level === 'OTHER')
// The highest qualification is the highest card recorded (12th and Diploma rank equal; the later one wins). The level of
// an "Other" card is not known, so with one the staff can choose it, never below the other cards.
function highestValues(values) {
  const best = (values.qualifications || [])
    .filter(row => levelRank[row.qualification_level])
    .reduce((top, row) => (!top || levelRank[row.qualification_level] > levelRank[top.qualification_level]
      || (levelRank[row.qualification_level] === levelRank[top.qualification_level] && Number(row.passing_year) > Number(top.passing_year))
      ? row : top), null)
  const fromCards = best?.qualification_level || ''
  const chosen = hasOtherCard(values) && values.highest_qualification !== values.highest_from_cards ? values.highest_qualification : ''
  const level = chosen && levelRank[chosen] >= (levelRank[fromCards] || 0) ? chosen : fromCards
  return {
    highest_qualification: level,
    highest_from_cards: fromCards,
    highest_qualification_text: bilingualText(level ? levelLabel(level) : 'Add a qualification card below'),
  }
}
export const withHighest = derive => (values, references) => {
  // The level on an earlier trainee's record was not taken from the cards that were in the form before.
  const add = found => ({ ...found, ...highestValues({ ...values, ...(found && 'highest_qualification' in found ? { highest_from_cards: '' } : {}), ...found }) })
  const derived = derive(values, references)
  return derived && typeof derived.then === 'function' ? derived.then(add) : add(derived)
}

export function applicationValues(values, references) {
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
          bank_on_record: '',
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

export const sourceFields = [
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
  info('info_session', 'Session'),
  info('dgt_session_code', 'SIDH session code'),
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
  { ...field('email', 'Email ID', 'email', false, [], 'Unique per trainee; used for the student login and the SIDH / DET upload'), required: sidhRequired('email') },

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
    required: sidhRequired('pwd_category'),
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
  // SIDH takes one of five levels, and Other is not among them (DGT CTS calendar 2026, Annexure-II row 11).
  {
    ...select('highest_qualification', 'Highest Qualification', levelOptions, false),
    required: sidhRequired('highest_qualification'),
    hidden: values => !hasOtherCard(values),
    hint: 'SIDH does not accept Other. Choose the level the certificate is equal to, not below the other qualifications.',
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

  // SECTION 7: IDENTITY & DIGITAL VERIFICATION (SIDH Aadhaar & APAAR)
  { name: 'original_aadhaar_recorded', label: 'Aadhaar already recorded', type: 'text', hidden: () => true },
  {
    ...select('aadhaar_not_available', 'Aadhaar', [
      ...aadhaarOptions,
    ]),
    defaultValue: 'No',
    // A stored Aadhaar may be replaced with another number, but it cannot be silently cleared to the non-Aadhaar route.
    dependentOptions: values => (values.original_aadhaar_recorded || values.uid_on_record)
      ? aadhaarOptions.slice(0, 1)
      : aadhaarOptions,
    hint: 'Choose No Aadhaar when the trainee has none or does not agree to Aadhaar verification; a Nodal ITI then verifies the original certificates.',
    group: '7. Identity & digital verification',
  },
  {
    ...field('uid_number', 'UID / Aadhaar Number', 'text', false, [], '12 digits (stored encrypted, shown masked)'),
    // A number on record stays when the field is left blank.
    required: values => !values.uid_on_record && !values.original_aadhaar_recorded && sidhRequired('uid_number')(values),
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
  field('bank_account_number', 'Account Number', 'text', false, [], '9 to 18 digits (stored encrypted, shown masked)'),
  {
    ...info('bank_on_record', 'Account on record'),
    batchInfo: false,
    hint: 'Leave Account Number blank to keep it. To remove the account, clear the holder, bank and IFSC.',
    hidden: values => !values.bank_on_record || !blank(values.bank_account_number),
    value: values => values.bank_on_record,
  },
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

  // SECTION 9: DECLARATION, UNDERTAKING & ANTI-RAGGING
  { ...notes('declaration_points', 'I declare and undertake that / मैं घोषणा करता/करती हूँ और वचन देता/देती हूँ कि', DECLARATION_POINTS), group: '9. Declaration and undertaking' },
  {
    ...select('admission_undertaking', 'Signed declaration and undertaking on file', yesNoOptions, false),
    defaultValue: 'No',
    hint: 'Print form, obtain signature, then set to Yes via Edit. The Principal needs it to approve.',
  },
  {
    ...select('declared_by', 'Signed by', [
      { label: 'Applicant', value: 'APPLICANT' },
      { label: 'Guardian', value: 'GUARDIAN' },
    ], false),
    defaultValue: 'APPLICANT',
    hidden: values => values.admission_undertaking !== 'Yes',
  },
  {
    ...field('declared_by_name', 'Applicant / guardian name', 'text', false, [], 'The signing date is recorded when you save. Needed before the DET upload.'),
    hidden: values => values.admission_undertaking !== 'Yes',
  },
  {
    ...field('declared_place', 'Place', 'text', false),
    required: values => values.admission_undertaking === 'Yes' && !blank(values.declared_by_name),
    hidden: values => values.admission_undertaking !== 'Yes',
  },
  notes('anti_ragging_points', 'Anti-ragging undertaking / रैगिंग विरोधी वचन', ANTI_RAGGING_POINTS),
  {
    ...select('anti_ragging_undertaking', 'Signed anti-ragging undertaking on file', yesNoOptions, false),
    defaultValue: 'No',
  },
]

export const applicationFields = () => [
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
        none: 'No batch has admission open with a free seat. Check the admission dates and seats on the Batch page.',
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
        label: row => `${row.full_name} · ${row.mobile_number} · ${row.application_number}`,
        value: 'student_id',
      }
    ),
    group: '2. Personal details',
    showClear: true,
  },
  ...officialFields.slice(9).map(item => (item.name === 'full_name' ? { ...item, group: undefined } : item)),
]
