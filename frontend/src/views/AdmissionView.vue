<script setup>
import { can } from '../lib/session'
import RecordDraft from '../components/RecordDraft.vue'
import { admissionBatchAvailable } from '../lib/seats'
import { field, text, select, date } from '../lib/fields'
const indiaDate = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' })
const importEndpoint = id => id ? `/api/institutes/${id}/admissions/imports` : null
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
    dgt_session_code: sessionCode.length > 15 ? 'Use 15 characters or fewer.'
      : ageCutoff && sessionCode !== `8${batch.dgt_session}` ? `CTS Session ${batch.dgt_session} uses DGT session code 8${batch.dgt_session}.` : '',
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
    ...(values.highest_qualification && values.highest_qualification !== '8TH' ? {
      tenth_board: String(values.tenth_board || '').trim() ? '' : 'Enter the 10th / SSC board.',
      tenth_roll_number: String(values.tenth_roll_number || '').trim() ? '' : 'Enter the 10th roll number.',
      tenth_passing_year: /^[0-9]{4}$/.test(String(values.tenth_passing_year || '')) ? '' : 'Enter the 4-digit passing year.',
      tenth_science_mathematics: values.tenth_science_mathematics ? '' : 'Answer whether 10th was passed with Science and Mathematics.',
    } : {}),
    tenth_marks_percentage: values.tenth_marks_percentage !== '' && values.tenth_marks_percentage != null
      && !(Number(values.tenth_marks_percentage) >= 0 && Number(values.tenth_marks_percentage) <= 100) ? 'Enter a percentage from 0 to 100.' : '',
  }
}
const studentFields = [
  {...text('full_name','Trainee name',true),group:'Trainee details'}, field('mobile_number','Mobile number','tel',true,[],'10 digits; unique for this trainee'),
  field('uid_number','UID / Aadhaar number','text',false,[],'Optional (SIDH allows the non-Aadhaar flow) · 12 digits'),
  select('gender','Gender',['MALE','FEMALE','OTHERS']), field('date_of_birth','Date of birth','date',true,[],'Must meet the trade\'s DGT minimum age on the session start date'),
  field('father_guardian_name','Father / guardian name','text',true,[],'English letters; DGT-supported punctuation'), field('mother_name','Mother name','text',true,[],'English letters; DGT-supported punctuation'),
  field('email','Email address','email',true,[],'Unique for this trainee'), { ...select('category','Category',['GENERAL','EBC','BC','SC','ST','OBC']), hint: 'Bihar: EBC = BC-I, BC = BC-II; OBC for other states' },
  select('highest_qualification','Highest qualification',['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE']),
  select('has_disability','Person with disability',['No','Yes']),
  select('pwd_category','PWD category',['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'],false),
  select('economically_weaker_section','EWS',['No','Yes']),
]
// Address (domicile) and 10th/SSC details: SIDH verifies trainee details against the 10th certificate.
const profileFields = [
  {...field('address_line','Address (house, village / town, post office)','text',true),group:'Address'},
  text('address_district','District',true), { ...text('address_state','State',true), hint: 'State of domicile' },
  field('address_pin_code','PIN code','text',true,[],'6 digits'),
  {...field('tenth_board','10th / SSC board','text',false,[],'Required unless highest qualification is 8th'),group:'10th / SSC certificate'},
  field('tenth_roll_number','10th roll number','text',false,[],'As printed on the 10th certificate'),
  field('tenth_passing_year','10th passing year','number',false,[],'YYYY'),
  { ...field('tenth_marks_percentage','10th marks (%)','number',false,[],'Optional · used for merit'), decimals: 2 },
  { ...select('tenth_science_mathematics','10th passed with Science and Mathematics',['Yes','No'],false), hint: 'Or a vocational subject in the same sector; required by trades such as Electrician' },
]
function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  return batch ? { dgt_session_code: `8${batch.dgt_session}`, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No' } : {}
}
const application = { id: 'application', createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission', deriveValues: batchValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Capture the trainee details and confirm receipt of the signed undertaking.', endpoint: admissionEndpoint,
  columns: ['id', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const imported = references.source_import_id?.find(item => Number(item.value) === Number(query.source_import_id))?.source
    if (imported) {
      const batch = references.batch_id?.find(item => Number(item.source.academic_intake_id) === Number(imported.academic_intake_id)
        && item.source.trade_name.replace(/\s*\([^)]*\)/g, '').trim().toLowerCase() === String(imported.trade_name || '').toLowerCase()
        && Number(item.source.unit_number) === Number(imported.unit_number) && Number(item.source.shift_number) === Number(imported.shift_number))
      return { ...imported, source_import_id: imported.id, batch_id: batch?.value || '' }
    }
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, reuse_student_id, undertaking_received, ...data }) => ({
      ...(data.source_import_id ? { source_import_id: Number(data.source_import_id) } : {}),
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      ...(data.recorded_admission_reference?.trim() ? { recorded_admission_reference: data.recorded_admission_reference.trim() } : {}),
      batch_id: data.batch_id, state_registration_number: data.state_registration_number, dgt_session_code: data.dgt_session_code,
      active_admission_undertaking_received: undertaking_received === 'Yes',
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      student: { full_name: data.full_name, mobile_number: data.mobile_number, uid_number: uid_number || null, gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: data.email, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: economically_weaker_section === 'Yes',
        address_line: data.address_line?.trim(), address_district: data.address_district?.trim(),
        address_state: data.address_state?.trim(), address_pin_code: String(data.address_pin_code || '').trim(),
        tenth_board: data.tenth_board?.trim() || null, tenth_roll_number: data.tenth_roll_number?.trim() || null,
        tenth_passing_year: data.tenth_passing_year ? Number(data.tenth_passing_year) : null,
        tenth_marks_percentage: data.tenth_marks_percentage !== '' && data.tenth_marks_percentage != null ? Number(data.tenth_marks_percentage) : null,
        tenth_science_mathematics: data.tenth_science_mathematics === 'Yes' ? true : data.tenth_science_mathematics === 'No' ? false : null },
    }), fields: [
      { ...field('source_import_id','Source import','select',false,[], '',false,{
        endpoint: importEndpoint, filter: row => !row.admission_id, label: row => `${row.source_row_number} - ${row.full_name}`,
      }), hidden: true },
      field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats. See Batches > Seat Availability.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${Math.max(0, Number(row.seat_capacity) - Number(row.approved_admissions))} vacant` }),
      field('reuse_student_id','Existing trainee (optional)','select',false,[],
        'Choose only when readmitting a previously recorded trainee. Enter the matching trainee details below.',false,{
          endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }),
      ...studentFields,
      ...profileFields,
      {...text('state_registration_number','State Registration Number (SRN)',true),group:'Admission details'},
      { ...text('dgt_session_code','DGT session code',true), readOnly: true, hint: 'From the selected admission session' }, date('admitted_on','Admission date',true),
      field('recorded_admission_reference','Admission reference','text',false,[],'Optional supporting reference.'),
      select('trainee_type','Trainee type',['PRIVATE','TRAINEE']),
      field('is_dual_mode','Dual Mode','text',true,[],'From the selected ITSU DST affiliation',true),
      field('undertaking_received','Signed undertaking received','select',true,['No','Yes'],'Confirm the signed declaration that the trainee has no active CTS admission at another ITI.'),
    ]}
const importedSources = {
  id: 'imports', label: 'Imported admission list', title: 'Imported source records', endpoint: importEndpoint,
  description: 'Source-based draft records. Complete missing details and check transcription against the original list. Saving a draft does not approve admission or reserve a seat.',
  noCreate: true, formTitle: 'Complete imported source details',
  columns: ['source_row_number','dgt_session','full_name','father_guardian_name','trade_name','unit_number','shift_number','date_of_birth','mobile_number','import_status','missing_details','source_review_notes'],
  fields: [
    { ...field('source_import_id','Source ID'), hidden: true }, { ...field('version','Version'), hidden: true },
    ...studentFields.map(item => ({ ...item, required: false, hint: item.name === 'mobile_number' ? 'Complete from the original record when unclear.' : item.hint })),
    field('source_date_of_birth','DOB as printed in source','text',false,[], 'Original text retained; correct the date field above when verified.',true),
    select('trade_name','Trade',['Electrician','Fitter'],false), field('unit_number','Unit number','number'), field('shift_number','Shift number','number'),
    text('state_registration_number','State Registration Number (SRN)'), text('dgt_session_code','DGT session code'), date('admitted_on','Actual admission date'),
    text('recorded_admission_reference','Official evidence of actual admission date'), select('trainee_type','Trainee type',['PRIVATE','TRAINEE'],false),
    select('is_dual_mode','Dual Mode',['No','Yes'],false), select('undertaking_received','Signed undertaking received',['No','Yes'],false),
    select('source_review_confirmed','Transcription checked against source',['No','Yes'],false),
  ],
  submitEndpoint: (values,id) => `${importEndpoint(id)}/${Number(values.source_import_id)}`,
  toPayload: ({ source_import_id, source_date_of_birth, version, ...details }) => ({ ...details, version: Number(version) }),
  rowActions: [
    { label: 'Complete details', icon: 'pi pi-pencil', permission: 'admission.manage', when: row => !row.admission_id, openForm: row => ({ ...row, source_import_id: row.id }) },
    { label: 'Start admission', permission: 'admission.manage', when: row => !row.admission_id && !row.missing_details, to: row => `/app/admissions?tab=application&source_import_id=${row.id}` },
  ],
}
// Edit admission: once an application is chosen, fill the form with its saved details (dates as Date objects for the date pickers).
function prefillResubmission(values, options) {
  const row = options.admission_id?.find(item => Number(item.value) === Number(values.admission_id))?.source
  if (!row || values.prefilled_admission_id === row.id) return null
  const yesNo = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
  const asDate = value => { if (!value) return ''; const [y, m, d] = String(value).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d) }
  const keep = ['full_name','mobile_number','uid_number','gender','father_guardian_name','mother_name','email','category','highest_qualification',
    'pwd_category','address_line','address_district','address_state','address_pin_code','tenth_board','tenth_roll_number','tenth_passing_year',
    'tenth_marks_percentage','state_registration_number','dgt_session_code','trainee_type']
  return {
    ...Object.fromEntries(keep.map(name => [name, row[name] ?? ''])),
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    has_disability: yesNo(row.has_disability), economically_weaker_section: yesNo(row.economically_weaker_section),
    tenth_science_mathematics: yesNo(row.tenth_science_mathematics), is_dual_mode: yesNo(row.is_dual_mode),
    undertaking_received: yesNo(row.active_admission_undertaking_received), prefilled_admission_id: row.id,
  }
}
const definition = {
  writePermission: 'admission.manage',
  sectionGroups: [
    {title:'Admission',subtitle:'Record a trainee\'s application for a batch, track Bihar DET/SIDH status and approve it. Approval creates the enrollment.',ids:['application','imports','resubmit','portal','verification']},
    {title:'Enrollment',subtitle:'One enrollment per approved admission, kept for the whole course (no new admission for Second Year). Complete, withdraw or cancel it here; its fee account stays in Fees.',ids:['enrollment','enrollmentStatus']},
  ],
  title: 'Admissions', subtitle: 'Capture trainee information, review the application and link approved enrollment', readiness: 'Applications & decisions connected',
  sections: [
    application,
    importedSources,
    {
      ...application, id: 'resubmit', createLabel: 'Edit admission', formTitle: 'Edit admission', deriveValues: prefillResubmission, label: 'Edit application', title: 'Edit pending or returned application',
      description: 'Choosing an application fills in its saved details; change only what needs correcting. Keep the saved trainee details if the profile is shared with an earlier admission. Resolve migrated or verified record corrections through Bihar DET or SIDH.',
      fields: [
        field('admission_id','Application','select',true,[],'',false,{
          endpoint: application.endpoint, filter: editableAdmission,
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        ...application.fields.filter(item => !['batch_id','reuse_student_id','recorded_admission_reference','source_import_id'].includes(item.name)).map(item => ['dgt_session_code','is_dual_mode'].includes(item.name) ? {...item, readOnly:false, ...(item.name==='is_dual_mode'?{type:'select',options:['No','Yes']}:{}),hint:'Match the original admission batch'} : item),
        field('resubmission_note','Resubmission note','textarea'),
      ],
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({ ...values, batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id }),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    { id: 'portal', writePermission: 'admission.review', label: 'Bihar DET / SIDH', title: 'Bihar DET and SIDH status',
      description: 'Record the status shown in Bihar DET or SIDH. Enter the official PRN when SIDH verification is confirmed.',
      endpoint: admissionEndpoint, createLabel: 'Update portal status', formTitle: 'Update official portal status',
      columns: ['id','full_name','state_registration_number','admission_status','portal_status','portal_reference','recorded_admission_reference','prn','portal_updated_by','portal_updated_at'],
      fields: [
        field('admission_id','Admission','select',true,[],'',false,{
          endpoint: admissionEndpoint, filter: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status),
          label: row => `#${row.id} · ${row.full_name} · ${row.state_registration_number}`,
        }),
        select('portal_status','Official status',['SENT_BACK','MIGRATED','SIDH_VERIFIED']),
        text('portal_reference','Official portal reference',true),
        text('prn','PRN for SIDH verification'),
      ],
      validate: values => ({ prn: values.portal_status === 'SIDH_VERIFIED' && !values.prn?.trim() ? 'Enter the official PRN.' : '' }),
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/portal-status`,
      toPayload: ({ portal_status, portal_reference, prn }) => ({ portal_status, portal_reference, ...(portal_status === 'SIDH_VERIFIED' ? { prn } : {}) }),
    },
    { id: 'verification', createLabel: 'Review admission', formTitle: 'Review admission', writePermission: 'admission.review', label: 'Admission review', title: 'Admission review', description: 'Request corrections, approve, or end an application. Approval creates one enrollment and occupies one seat after the details are checked. Record Bihar DET/SIDH status and PRN separately.', endpoint: admissionEndpoint,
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
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `#${row.id} · ${row.full_name}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', columns: ['id','full_name','prn','state_registration_number','batch_code','trade_name','shift_name','portal_status','status'], label: 'Enrollments', title: 'Approved enrollment register', description: 'Created automatically when an admission is approved. Do not create another admission for Second Year. SIDH verification and PRN are tracked separately.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, readOnly: true, rowActions: [{
      label: 'Fee account', when: () => can('fees.view'), detailsEndpoint: (row,id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
    }], fields: [] },
    { id: 'enrollmentStatus', createLabel: 'Update enrollment status', formTitle: 'Update enrollment status', writePermission: 'admission.review', label: 'Enrollment status', title: 'Complete or end enrollment', description: 'Complete an enrollment after the required Course Years pass, or record a withdrawal or cancellation with a reason. The fee account stays open: settle dues or refund any credit in Fees.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`, toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }), fields: [
      field('enrollment_id','Active enrollment','select',true,[],'Choose the enrollment to update',false,{ endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, filter: row => row.status === 'ACTIVE', label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}` }),
      select('status','Final status',['COMPLETED','WITHDRAWN','CANCELLED']),
      field('reason','Reason','textarea',true),
    ]},
  ],
}
</script>
<template>
  <RecordDraft :definition="definition">
    <template #form-context="{ section, form, references }">
      <div v-if="section.id === 'imports'" class="surface-100 border-round p-3 mb-3">
        <strong>Source row {{ form.source_row_number }}: {{ form.full_name }}</strong>
        <p>{{ form.source_reference }}</p><p>{{ form.source_review_notes }}</p>
        <p class="mb-0">Leave unknown details blank. No gender, category, qualification, date or portal verification is assumed from a name or photograph.</p>
      </div>
      <div v-if="section.id === 'application' && form.batch_id" class="surface-100 border-round p-3 mb-3" aria-live="polite">
        <template v-for="item in (references.batch_id || []).filter(item => Number(item.value) === Number(form.batch_id))" :key="item.value">
          <strong>{{ item.source.trade_name }} · Unit {{ item.source.unit_number }} · {{ item.source.shift_name }}</strong>
          <p>Admission session: {{ item.source.dgt_session }} · {{ item.source.training_pattern_label }}</p>
          <p class="mb-0">Calendar dates (reference): {{ item.source.admission_start_date }} to {{ item.source.admission_end_date }} · {{ Math.max(0, Number(item.source.seat_capacity) - Number(item.source.approved_admissions)) }} vacant seats</p>
        </template>
      </div>
    </template>
  </RecordDraft>
</template>

