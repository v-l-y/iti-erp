<script setup>
import { can, session } from '../lib/session'
import { apiGet } from '../lib/api'
import RecordDraft from '../components/RecordDraft.vue'
import { academicSessionLabel } from '../lib/academic-session'
import { admissionBatchAvailable } from '../lib/seats'
import { field, text, select } from '../lib/fields'
const indiaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' })
const admissionEndpoint = id => id ? `/api/institutes/${id}/admissions` : null
const editableAdmission = row => ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status)
  && ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status) && !row.prn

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
    state_registration_number: String(values.state_registration_number || '').length > 30 ? 'Use 30 characters or fewer.' : '',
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
    uid_number: values.uid_number && !/^[2-9][0-9]{11}$/.test(String(values.uid_number)) ? 'Enter a 12-digit Aadhaar number starting with 2-9, or leave it blank.' : '',
    address_pin_code: values.address_pin_code && !/^[1-9][0-9]{5}$/.test(String(values.address_pin_code)) ? 'Enter a 6-digit PIN code.' : '',
    qualifying_year: /^[0-9]{4}$/.test(String(values.qualifying_year || '')) && Number(values.qualifying_year) <= Number(String(admittedOn || today).slice(0,4)) ? '' : 'Enter a passing year no later than admission.',
    highest_qualification: ({'8TH':1,'10TH':2,'12TH':3,'DIPLOMA':4,'GRADUATE_AND_ABOVE':5}[values.highest_qualification] || 0) < ({'8TH':1,'10TH':2,'12TH':3}[values.qualifying_examination] || 0) ? 'Highest qualification cannot be lower than the qualifying examination.' : '',
    total_marks: (values.obtained_marks !== '' && values.obtained_marks != null) !== (values.total_marks !== '' && values.total_marks != null) || (values.total_marks !== '' && values.total_marks != null && (Number(values.total_marks) <= 0 || Number(values.obtained_marks) > Number(values.total_marks))) ? 'Enter valid obtained and total marks together.' : '',
    correspondence_pin: values.same_address === false && !/^[1-9][0-9]{5}$/.test(String(values.correspondence_pin || '')) ? 'Enter a 6-digit PIN code.' : '',
    disability_percentage: values.has_disability === 'Yes' && Number(values.disability_percentage) > 100 ? 'Enter a percentage from 0 to 100.' : '',

  }
}
const categoryOptions = [{label:'GEN',value:'GENERAL'},{label:'BC',value:'BC'},{label:'EBC',value:'EBC'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]
const yesNoOptions = [{ label: 'No', value: 'No' }, { label: 'Yes', value: 'Yes' }]
const tenthApplies = v => ['10TH', '12TH'].includes(v.qualifying_examination)
const subjectBasisOptions = [
  { label: 'Science and Mathematics', value: 'SCIENCE_MATHEMATICS' },
  { label: 'Same-sector vocational subject', value: 'SAME_SECTOR_VOCATIONAL' },
  { label: 'Neither', value: 'NEITHER' },
]
// 2. Trainee details and 3. Category & disability.
const studentFields = [
  { ...text('full_name','Trainee name',true), group: '2. Trainee details', hint: 'जैसा qualifying certificate पर दर्ज है।' },
  field('father_guardian_name','Father / guardian name','text',true,[],'English letters; DGT-supported punctuation'),
  field('mother_name','Mother name','text',true,[],'English letters; DGT-supported punctuation'),
  field('date_of_birth','Date of birth','date',true,[],'प्रमाणपत्र के अनुसार जन्मतिथि'),
  { ...field('info_age','Age eligibility','text',false,[],'',true), wide: true },
  select('gender','Gender',[{label:'Male',value:'MALE'},{label:'Female',value:'FEMALE'},{label:'Others',value:'OTHERS'}]),
  field('mobile_number','Mobile number','tel',true,[],'10 digits; trainee का अलग और operational number।'),
  field('email','Email address','email',true,[],'Trainee का अलग और operational email।'),
  { ...field('uid_number','Aadhaar number (optional)','text',false,[],'Optional; उपलब्ध हो तो सही 12-digit number भरें। बिना Aadhaar वाले trainee की verification निर्धारित non-Aadhaar प्रक्रिया से होगी।'), wide: true },
  { ...select('category','Category',categoryOptions), group: '3. Category & disability', dependentOptions: v => v.category === 'OBC' ? [...categoryOptions,{label:'OBC (existing record)',value:'OBC'}] : categoryOptions },
  { ...select('economically_weaker_section','Economically Weaker Section',yesNoOptions), defaultValue: 'No', hidden: v => v.category !== 'GENERAL', hint: 'General category में लागू होने पर ही Yes चुनें।' },
  { ...select('has_disability','Person with disability',yesNoOptions), defaultValue: 'No' },
  { ...select('pwd_category','PWD category',[{label:'Blind',value:'BLIND'},{label:'Deaf',value:'DEAF'},{label:'Motor disability',value:'MOTOR_DISABILITY'},{label:'Mental disability',value:'MENTAL_DISABILITY'}]),
    hidden: v => v.has_disability !== 'Yes' },
  { ...field('disability_percentage','Disability percentage','number'), hidden: v => v.has_disability !== 'Yes' },
  { ...text('disability_certificate','Disability certificate number'), hidden: v => v.has_disability !== 'Yes' },
]
const highestQualification = select('highest_qualification','Highest qualification',[{label:'8th',value:'8TH'},{label:'10th',value:'10TH'},{label:'12th',value:'12TH'},{label:'Diploma',value:'DIPLOMA'},{label:'Graduate and above',value:'GRADUATE_AND_ABOVE'}])
const formatDate = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
// 4. Address and 5. Educational qualification: SIDH verifies trainee details against the 10th certificate.
const documentOptions = [{ label: 'Pending', value: 'PENDING' }, { label: 'Verified', value: 'VERIFIED' }]
const profileFields = [
  { ...field('address_line','Permanent address','textarea',true), group: '4. Address', hint: 'मकान / सड़क / मोहल्ला / गाँव / शहर / पोस्ट ऑफिस' },
  text('permanent_locality','Village / City',true), text('address_district','District',true), text('address_state','State / UT',true),
  field('address_pin_code','PIN code','text',true,[],'6 अंक'),
  { ...field('same_address','Correspondence address is same as permanent address','checkbox'), defaultValue: true, wide: true },
  ...[['correspondence_address','Correspondence address','textarea'],['correspondence_locality','Correspondence village / city','text'],['correspondence_district','Correspondence district','text'],['correspondence_state','Correspondence state / UT','text'],['correspondence_pin','Correspondence PIN code','text']]
    .map(([name,label,type]) => ({ ...field(name,label,type,true), hidden: v => v.same_address !== false })),
  { ...info('info_entry_qualification','Trade entry requirement'), group: '5. Educational qualification', wide: true },
  select('qualifying_examination','Qualifying examination', [{label:'8th / equivalent',value:'8TH'},{label:'10th / equivalent',value:'10TH'},{label:'12th / equivalent',value:'12TH'}]),
  text('qualifying_board','Board / Examining body',true), text('qualifying_roll','Roll number',true),
  field('qualifying_year','Passing year','number',true,[],'YYYY'),
  { ...field('obtained_marks','Obtained marks','number'), decimals: 2 }, { ...field('total_marks','Total marks','number'), decimals: 2 },
  { ...info('info_percentage','Percentage'), batchInfo: false }, highestQualification,
  { ...select('tenth_subject_basis','Qualifying subjects',subjectBasisOptions), hidden: v => !tenthApplies(v), wide: true,
    hint: 'Trade के syllabus के अनुसार subject eligibility का सत्यापन करें।' },
]
const extraNames = ['permanent_locality','same_address','correspondence_address','correspondence_locality','correspondence_district','correspondence_state','correspondence_pin',
  'tenth_subject_basis','qualifying_examination','qualifying_board','qualifying_roll','qualifying_year','obtained_marks','total_marks',
  'disability_percentage','disability_certificate','document_qualification','document_dob','document_photo','document_category','document_disability',
  'remarks','declaration_confirmed','documents_checked']
function formDetails(v) {
  const details = Object.fromEntries(extraNames.filter(k => v[k] !== '' && v[k] != null).map(k => [k,v[k]]))
  if (v.same_address !== false) for (const k of ['correspondence_address','correspondence_locality','correspondence_district','correspondence_state','correspondence_pin']) delete details[k]
  if (v.has_disability !== 'Yes') for (const k of ['disability_percentage','disability_certificate','document_disability']) delete details[k]
  if (v.category === 'GENERAL' && v.economically_weaker_section !== 'Yes') delete details.document_category
  return details
}
function formComputed(values, batch) {
  const obtained = Number(values.obtained_marks), total = Number(values.total_marks)
  const date = values.date_of_birth instanceof Date ? values.date_of_birth : values.date_of_birth ? new Date(`${values.date_of_birth}T00:00:00`) : null
  let age = 'DOB और batch चुनने पर उम्र की जाँच होगी।'
  if (date && batch?.training_start_date) {
    const cutoff = new Date(`${batch.training_start_date}T00:00:00`)
    const years = cutoff.getFullYear()-date.getFullYear() - (cutoff.getMonth()<date.getMonth() || (cutoff.getMonth()===date.getMonth() && cutoff.getDate()<date.getDate()) ? 1:0)
    age = `${years} years on ${formatDate(batch.training_start_date)} · Minimum ${batch.minimum_age_years ?? 'pending'}${batch.maximum_age_years ? ` · Maximum ${batch.maximum_age_years}` : ''}. Session-specific cutoff is checked on save.`
  }
  return { info_percentage: values.obtained_marks !== '' && total > 0 ? `${(obtained/total*100).toFixed(2)}%` : '',
    info_age: age, info_review: `${values.full_name || 'Trainee name pending'} · ${batch?.trade_name || 'Batch pending'} · ${batch ? academicSessionLabel(batch) : ''}`,
    ...(values.category !== 'GENERAL' ? { economically_weaker_section: 'No' } : {}),
    ...(values.has_disability !== 'Yes' ? { pwd_category: '' } : {}) }
}

function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const institute = session.activeInstitute
  const base = { ...formComputed(values, batch), info_institute: institute ? `${institute.official_name || institute.name} · MIS ${institute.mis_code || '-'}` : '' }
  if (!batch) return { ...base, info_trade: '', info_unit_shift: '', info_session: '', info_duration: '', info_window: '', info_seats: '', info_entry_qualification: '', dgt_session_code: '', is_dual_mode: '' }
  const entry = batch.entry_qualification
    ? `${batch.entry_qualification}${batch.entry_subjects ? ` ${batch.entry_subjects}` : ''}${batch.minimum_age_years ? ` · minimum age ${batch.minimum_age_years} years` : ''}${batch.maximum_age_years ? ` · maximum age ${batch.maximum_age_years} years` : ''}`
    : 'Not recorded for this trade yet'
  return {
    ...base,
    info_trade: `${batch.trade_name} (${batch.dgt_trade_code})`,
    info_unit_shift: `Unit ${batch.unit_number} · ${batch.shift_name}`,
    info_session: `${academicSessionLabel(batch)} · ${batch.training_pattern_label}`,
    info_duration: `${batch.duration_months} months`,
    info_window: `${formatDate(batch.admission_start_date) || 'Opening unverified'} to ${formatDate(batch.admission_end_date)}`,
    info_seats: `${Math.max(0, Number(batch.seat_capacity) - Number(batch.approved_admissions))} of ${batch.seat_capacity} vacant${Number(batch.pending_applications) ? ` · ${batch.pending_applications} pending` : ''}`,
    info_entry_qualification: entry,
    dgt_session_code: batch.dgt_session_code, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
  }
}
// 1. Institute & batch: the details after the batch come from the selected batch and cannot be typed.
const batchInfoFields = [
  info('info_trade','Trade'), info('info_unit_shift','Unit / shift'), info('info_session','Admission session'),
  info('info_duration','Course duration'), info('info_window','Admission window'), info('info_seats','Available seats'),
]
const application = { id: 'application', serverPaging: true, createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission · नया प्रशिक्षु प्रवेश', saveLabel: 'Save for Principal Approval', deriveValues: batchValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Admission applications with their batch, SRN and review status.', formDescription: 'सभी विवरण मूल प्रमाणपत्र और संबंधित admission records के अनुसार भरें।', endpoint: admissionEndpoint,
  columns: ['id', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, ...data }) => ({
      recorded_admission_reference: data.recorded_admission_reference?.trim() || '',
      form_details: formDetails({...data, has_disability, economically_weaker_section}),
      batch_id: data.batch_id, state_registration_number: data.state_registration_number, dgt_session_code: data.dgt_session_code,
      active_admission_undertaking_received: data.declaration_confirmed === true,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type || 'TRAINEE', is_dual_mode: data.is_dual_mode === 'Yes',
      student: { full_name: data.full_name, mobile_number: data.mobile_number, uid_number: uid_number || null, gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: data.email, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: data.category === 'GENERAL' && economically_weaker_section === 'Yes',
        address_line: data.address_line?.trim(), address_district: data.address_district?.trim(),
        address_state: data.address_state?.trim(), address_pin_code: String(data.address_pin_code || '').trim(),
        ...(data.qualifying_examination === '10TH' ? {
          tenth_board: data.qualifying_board?.trim() || null, tenth_roll_number: data.qualifying_roll?.trim() || null,
          tenth_passing_year: data.qualifying_year ? Number(data.qualifying_year) : null,
          tenth_marks_percentage: Number(data.total_marks) > 0 && data.obtained_marks !== '' ? Number((Number(data.obtained_marks) / Number(data.total_marks) * 100).toFixed(2)) : null,
          tenth_subject_basis: data.tenth_subject_basis || null,
        } : { tenth_board: null, tenth_roll_number: null, tenth_passing_year: null, tenth_marks_percentage: null, tenth_subject_basis: null }) },
    }), fields: [
      { ...info('info_institute','Institute / ITI MIS code'), group: '1. Institute & batch', wide: true },
      field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats. See Batches > Seat Availability.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.trade_name} · ${academicSessionLabel(row)} · Unit ${row.unit_number} · ${row.shift_name}` }),
      ...batchInfoFields,
      info('dgt_session_code','Session Code'),
      info('is_dual_mode','Dual mode / DST'),
      ...studentFields,
      ...profileFields,
      { ...field('state_registration_number','State Registration Number (SRN)','text',true,[],'State/UT द्वारा allotted वास्तविक SRN भरें।'), group: '6. Admission details' },
      field('admitted_on','Actual admission date','date',true,[],'लागू admission window के भीतर की वास्तविक तारीख।'),
      field('recorded_admission_reference','Admission reference','text',false,[],'जहाँ लागू हो'),
      field('remarks','Remarks','textarea'),
      ...[['document_qualification','Qualifying marksheet / certificate'],['document_dob','DOB proof'],['document_photo','Photo / Signature'],['document_category','Category / EWS certificate'],['document_disability','Disability certificate']]
        .map(([name,label]) => ({ ...select(name,label,name === 'document_photo' ? [{label:'Pending',value:'PENDING'},{label:'Available',value:'AVAILABLE'}] : documentOptions), defaultValue: 'PENDING',
          hidden: v => name === 'document_disability' ? v.has_disability !== 'Yes' : name === 'document_category' ? !v.category || (v.category === 'GENERAL' && v.economically_weaker_section !== 'Yes') : false })),
      { ...field('declaration_confirmed','Trainee ने दी गई जानकारी सही होने की घोषणा की है।','checkbox',true), group: '7. Declaration & review', wide: true, hint: 'Confirm the signed trainee declaration, including no active CTS admission at another ITI.' },
      { ...field('documents_checked','मूल दस्तावेजों से जानकारी का मिलान किया गया है।','checkbox',true), wide: true },
      { ...info('info_review','Review summary'), batchInfo: false, wide: true },
      { name: 'review_checklist', type: 'info', label: 'Save करने से पहले जाँचें:', lines: [
        'नाम और DOB मूल प्रमाणपत्र से मेल खाते हैं।', 'Trade qualification, subjects और age eligibility जाँची गई है।',
        'Batch, unit, shift, session, SRN और admission date सही हैं।', 'Documents के pending status का Principal review में सत्यापन करें।',
        'Save करने पर Pending Approval होगा। SIDH verification / PRN अलग से update होगा।'] },
    ]}
// Edit admission: once an application is chosen, load its full record (personal details are not in the list).
function legacyFormDetails(row) {
  return { qualifying_examination: row.highest_qualification === '8TH' ? '8TH' : '10TH', qualifying_board: row.tenth_board || '', qualifying_roll: row.tenth_roll_number || '', qualifying_year: row.tenth_passing_year || '', obtained_marks: row.tenth_marks_percentage ?? '', total_marks: row.tenth_marks_percentage == null ? '' : 100, same_address: true, permanent_locality: '' }
}
async function prefillResubmission(values) {
  const id = Number(values.admission_id)
  if (!id || values.prefilled_admission_id === id) return null
  const row = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${id}`)).data
  const batches = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/batches`)).data
  const batch = batches.find(item => Number(item.id) === Number(row.batch_id))
  if (Number(values.admission_id) !== id) return null
  const yesNo = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
  const asDate = value => { if (!value) return ''; const [y, m, d] = String(value).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d) }
  const keep = ['full_name','mobile_number','uid_number','gender','father_guardian_name','mother_name','email','category','highest_qualification',
    'pwd_category','address_line','address_district','address_state','address_pin_code','tenth_board','tenth_roll_number','tenth_passing_year',
    'tenth_marks_percentage','state_registration_number','dgt_session_code','trainee_type','recorded_admission_reference']
  return {
    ...Object.fromEntries(extraNames.map(name => [name, name.startsWith('document_') ? 'PENDING' : ['declaration_confirmed','documents_checked'].includes(name) ? false : ''])),
    ...batchValues({batch_id:row.batch_id}, {batch_id:[{value:row.batch_id,source:batch}]}),
    selected_batch_context: batch,
    ...Object.fromEntries(keep.map(name => [name, row[name] ?? ''])),
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    has_disability: yesNo(row.has_disability), economically_weaker_section: yesNo(row.economically_weaker_section),
    tenth_subject_basis: row.tenth_subject_basis || (row.tenth_science_mathematics == null ? '' : Number(row.tenth_science_mathematics) ? 'SCIENCE_MATHEMATICS' : 'NEITHER'), is_dual_mode: yesNo(row.is_dual_mode),
    ...legacyFormDetails(row), ...row.form_details, prefilled_admission_id: row.id,
  }
}
const definition = {
  writePermission: 'admission.manage',
  sectionGroups: [
    {title:'Admission',subtitle:'Record a trainee\'s application for a batch, track Bihar DET/SIDH status and approve it. Approval creates the enrollment.',ids:['application','resubmit','portal','verification']},
    {title:'Enrollment',subtitle:'One enrollment per approved admission, kept for the whole course (no new admission for Second Year). Complete, withdraw or cancel it here; its fee account stays in Fees.',ids:['enrollment','enrollmentStatus']},
  ],
  title: 'Admissions', subtitle: 'Capture trainee information, review the application and link approved enrollment', readiness: 'Applications & decisions connected',
  sections: [
    application,
    {
      ...application, id: 'resubmit', createLabel: 'Edit admission', formTitle: 'Edit admission', saveLabel: 'Save for Principal Approval', deriveValues: async (values, refs) => { const saved = await prefillResubmission(values); return { ...saved, ...formComputed(saved ? {...values,...saved} : values, saved?.selected_batch_context || values.selected_batch_context) } }, label: 'Edit application', title: 'Edit pending or returned application',
      description: 'Choosing an application fills in its saved details; change only what needs correcting. Keep the saved trainee details if the profile is shared with an earlier admission. Resolve migrated or verified record corrections through Bihar DET or SIDH.',
      fields: [
        field('admission_id','Application','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED&portal_status=NOT_TRACKED,SENT_BACK', endpoint: application.endpoint, filter: editableAdmission,
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        ...application.fields.filter(item => item.name !== 'batch_id'),
        field('resubmission_note','Resubmission note','textarea'),
      ],
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({ ...values, batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id }),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    { id: 'portal', serverPaging: true, writePermission: 'admission.portal', label: 'Bihar DET / SIDH', title: 'Bihar DET and SIDH status',
      description: 'Record the status shown in Bihar DET or SIDH. Enter the official PRN when SIDH verification is confirmed.',
      endpoint: admissionEndpoint, createLabel: 'Update portal status', formTitle: 'Update official portal status',
      columns: ['id','full_name','state_registration_number','admission_status','portal_status','portal_reference','recorded_admission_reference','prn','portal_updated_by','portal_updated_at'],
      fields: [
        field('admission_id','Admission','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED', endpoint: admissionEndpoint, filter: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status),
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code} · SRN ${row.state_registration_number}`,
        }),
        select('portal_status','Official status',['SENT_BACK','MIGRATED','SIDH_VERIFIED']),
        text('portal_reference','Official portal reference',true),
        text('prn','PRN for SIDH verification'),
      ],
      validate: values => ({ prn: values.portal_status === 'SIDH_VERIFIED' && !values.prn?.trim() ? 'Enter the official PRN.' : '' }),
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/portal-status`,
      toPayload: ({ portal_status, portal_reference, prn }) => ({ portal_status, portal_reference, ...(portal_status === 'SIDH_VERIFIED' ? { prn } : {}) }),
    },
    { id: 'verification', serverPaging: true, createLabel: 'Review admission', formTitle: 'Review admission', writePermission: 'admission.review', label: 'Admission review', title: 'Admission review', description: 'Request corrections, approve, or end an application. Approval creates one enrollment and occupies one seat after the details are checked. Record Bihar DET/SIDH status and PRN separately.', endpoint: admissionEndpoint,
      columns: ['id','full_name','batch_code','admitted_on','recorded_admission_reference','admission_status','portal_status','prn','decision_note'], rowActions: [{
      label: 'Admission history', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}/history`,
    }], validate: (values, options) => {
      const row = options.admission_id?.find(item => item.value === values.admission_id)?.source
      const verified = row?.portal_status === 'SIDH_VERIFIED'
      return {
        admission_status: row?.admission_status === 'CORRECTION_REQUIRED'
          && !['WITHDRAWN', 'CANCELLED'].includes(values.admission_status) && !(verified && values.admission_status === 'APPROVED')
          ? 'Resubmit the returned application before making this decision.'
          : values.admission_status === 'CORRECTION_REQUIRED' && row && !editableAdmission(row)
            ? 'Resolve this correction through Bihar DET or SIDH.' : '',
        decision_note: values.admission_status === 'CORRECTION_REQUIRED' && !values.decision_note?.trim() ? 'Describe the correction required.' : '',
      }
    }, submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`, toPayload: ({ admission_status, decision_note }) => ({ decision: admission_status, ...(decision_note ? { decision_note } : {}) }), fields: [
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `#${row.id} · ${row.full_name} · ${row.batch_code} · ${row.admission_status}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', serverPaging: true, columns: ['id','full_name','prn','state_registration_number','batch_code','trade_name','shift_name','portal_status','status'], label: 'Enrollments', title: 'Approved enrollment register', description: 'Created automatically when an admission is approved. Do not create another admission for Second Year. SIDH verification and PRN are tracked separately.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, readOnly: true, rowActions: [{
      label: 'Fee account', when: () => can('fees.view'), detailsEndpoint: (row,id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
    }], fields: [] },
    { id: 'enrollmentStatus', serverPaging: true, createLabel: 'Update enrollment status', formTitle: 'Update enrollment status', writePermission: 'admission.review', label: 'Enrollment status', title: 'Complete or end enrollment', description: 'Complete an enrollment after the required Course Years pass, or record a withdrawal or cancellation with a reason. The fee account stays open: settle dues or refund any credit in Fees.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`, toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }), fields: [
      field('enrollment_id','Active enrollment','select',true,[],'Choose the enrollment to update',false,{ serverSearch: true, serverQuery: 'status=ACTIVE', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, filter: row => row.status === 'ACTIVE', label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}` }),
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

