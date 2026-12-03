<script setup>
import { can, session } from '../lib/session'
import { apiGet } from '../lib/api'
import RecordDraft from '../components/RecordDraft.vue'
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
  }
}
const yesNoOptions = [{ label: 'No', value: 'No' }, { label: 'Yes', value: 'Yes' }]
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
// The admission form holds the 22 fields of the SIDH upload checklist (DGT CTS calendar 2026, Annexure-II), in its
// order: 16 entered, 6 filled from the chosen batch (owner decision, 3 December 2026).
function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const institute = session.activeInstitute
  const base = { info_mis_code: institute?.mis_code || '' }
  if (!batch) return { ...base, info_trade: '', info_shift: '', info_unit: '', dgt_session_code: '', is_dual_mode: '' }
  return {
    ...base,
    info_trade: batch.trade_name, info_shift: batch.shift_name, info_unit: String(batch.unit_number),
    dgt_session_code: batch.dgt_session_code, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
  }
}
const officialFields = [
  { ...field('state_registration_number','1. State Registration Number (SRN)','text',true,[],'Alphanumeric (A–Z, 0–9), as allotted by the State/UT'), group: 'Official admission fields (SIDH)' },
  field('mobile_number','2. Mobile Number','tel',true,[],'10 digits without +91 or 0; one number per trainee'),
  field('uid_number','3. UID / Aadhaar Number','text',false,[],'Optional; 12 digits, not starting with 0'),
  field('full_name','4. Trainee Name','text',true,[],'Letters A–Z and – - \' . only'),
  select('gender','5. Gender',[{label:'Male',value:'MALE'},{label:'Female',value:'FEMALE'},{label:'Others',value:'OTHERS'}]),
  field('date_of_birth','6. Date of Birth','date',true),
  field('father_guardian_name','7. Father / Guardian Name','text',true),
  field('mother_name','8. Mother Name','text',true),
  field('email','9. Email ID','email',true,[],'Valid and unique'),
  select('category','10. Category',[{label:'General',value:'GENERAL'},{label:'OBC',value:'OBC'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]),
  select('highest_qualification','11. Highest Qualification',[{label:'8th',value:'8TH'},{label:'10th',value:'10TH'},{label:'12th',value:'12TH'},{label:'Diploma',value:'DIPLOMA'},{label:'Graduate and Above',value:'GRADUATE_AND_ABOVE'}]),
  info('info_mis_code','12. ITI MIS Code'),
  info('info_trade','13. Trade'),
  info('info_shift','14. Shift'),
  info('info_unit','15. Unit'),
  info('dgt_session_code','16. Session'),
  field('admitted_on','17. Admission Date','date',true,[],'Within the intake admission window, not later than today'),
  { ...select('trainee_type','18. Trainee Type',[{label:'Trainee',value:'TRAINEE'},{label:'Private',value:'PRIVATE'}]), hint: 'SIDH values: Private / Trainee' },
  { ...select('has_disability','19. Person With Disability',yesNoOptions), defaultValue: 'No' },
  { ...select('pwd_category','20. PwD Category',[{label:'Blind',value:'BLIND'},{label:'Deaf',value:'DEAF'},{label:'Motor Disability',value:'MOTOR_DISABILITY'},{label:'Mental Disability',value:'MENTAL_DISABILITY'}]),
    hidden: v => v.has_disability !== 'Yes' },
  info('is_dual_mode','21. Is Trainee Dual Mode'),
  { ...select('economically_weaker_section','22. Economic Weaker Section',yesNoOptions), defaultValue: 'No', hint: 'Yes only with the General category' },
]
const application = { id: 'application', serverPaging: true, createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission · नया प्रशिक्षु प्रवेश', saveLabel: 'Save admission', deriveValues: batchValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Admission applications with their batch, SRN and review status.', formDescription: 'Choose the batch, then fill the 22 official SIDH admission fields from the original documents.', endpoint: admissionEndpoint,
  columns: ['id', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, reuse_student_id, ...data }) => ({
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id, state_registration_number: data.state_registration_number, dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      student: { full_name: data.full_name, mobile_number: data.mobile_number, uid_number: uid_number || null, gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: data.email, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: economically_weaker_section === 'Yes' },
    }), fields: [
      { ...field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats; fields 12–16 and 21 fill from it.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${Math.max(0, Number(row.seat_capacity) - Number(row.approved_admissions))} vacant` }), group: 'Batch' },
      field('reuse_student_id','Existing trainee (re-admission only)','select',false,[],
        'Only when an earlier trainee of this institute is admitted again; their recorded details are reused.',false,{
          serverSearch: true, endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }),
      ...officialFields,
    ]}
// Edit admission: once an application is chosen, load its full record (personal details are not in the list).
async function prefillResubmission(values) {
  const id = Number(values.admission_id)
  if (!id || values.prefilled_admission_id === id) return null
  const row = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${id}`)).data
  if (Number(values.admission_id) !== id) return null
  const yesNo = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
  const asDate = value => { if (!value) return ''; const [y, m, d] = String(value).slice(0, 10).split('-').map(Number); return new Date(y, m - 1, d) }
  const keep = ['full_name','mobile_number','uid_number','gender','father_guardian_name','mother_name','email','category','highest_qualification',
    'pwd_category','state_registration_number','dgt_session_code','trainee_type']
  return {
    ...Object.fromEntries(keep.map(name => [name, row[name] ?? ''])),
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    has_disability: yesNo(row.has_disability), economically_weaker_section: yesNo(row.economically_weaker_section),
    is_dual_mode: yesNo(row.is_dual_mode), prefilled_admission_id: row.id,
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
      ...application, id: 'resubmit', createLabel: 'Edit admission', formTitle: 'Edit admission', deriveValues: prefillResubmission, label: 'Edit application', title: 'Edit pending or returned application',
      description: 'Choosing an application fills in its saved details; change only what needs correcting. Keep the saved trainee details if the profile is shared with an earlier admission. Resolve migrated or verified record corrections through Bihar DET or SIDH.',
      fields: [
        field('admission_id','Application','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED&portal_status=NOT_TRACKED,SENT_BACK', endpoint: application.endpoint, filter: editableAdmission,
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        ...application.fields.filter(item => !['batch_id','reuse_student_id'].includes(item.name) && !(item.batchInfo && !['dgt_session_code','is_dual_mode'].includes(item.name))).map(item => ['dgt_session_code','is_dual_mode'].includes(item.name) ? {...item, readOnly:item.name==='dgt_session_code', ...(item.name==='is_dual_mode'?{type:'select',options:['No','Yes']}:{}),hint:'Match the original admission batch'} : item),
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
      columns: ['id','full_name','state_registration_number','admission_status','portal_status','portal_reference','prn','portal_updated_by','portal_updated_at'],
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
      columns: ['id','full_name','batch_code','admitted_on','admission_status','portal_status','prn','decision_note'], rowActions: [{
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

