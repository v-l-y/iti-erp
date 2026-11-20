<script setup>
import { can } from '../lib/session'
import RecordDraft from '../components/RecordDraft.vue'
import { field, text, select, date } from '../lib/fields'
const studentFields = [
  text('full_name','Trainee name',true), field('mobile_number','Mobile number','tel',true,[],'10 digits'),
  field('uid_number','UID / Aadhaar number','text',false,[],'Optional · 12 digits'),
  select('gender','Gender',['MALE','FEMALE','OTHERS']), date('date_of_birth','Date of birth',true),
  text('father_guardian_name','Father / guardian name',true), text('mother_name','Mother name',true),
  field('email','Email address','email',true), select('category','Category',['GENERAL','OBC','SC','ST']),
  select('highest_qualification','Highest qualification',['8TH','10TH','12TH','DIPLOMA','GRADUATE_AND_ABOVE']),
  select('has_disability','Person with disability',['No','Yes']),
  select('pwd_category','PWD category',['BLIND','DEAF','MOTOR_DISABILITY','MENTAL_DISABILITY'],false),
  select('economically_weaker_section','EWS',['No','Yes']),
]
const application = { id: 'application', label: 'Admission applications', title: 'Application & trainee details', description: 'Save the trainee and application together. Choose an eligible active batch in the official admission window. Course Year 1 is created automatically when a batch is registered.', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, validate: values => ({ state_registration_number: String(values.state_registration_number || '').length > 30 ? 'Use 30 characters or fewer.' : '', dgt_session_code: String(values.dgt_session_code || '').length > 15 ? 'Use 15 characters or fewer.' : '', email: String(values.email || '').length > 191 ? 'Use 191 characters or fewer.' : '' }), toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, reuse_student_id, ...data }) => ({
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id, state_registration_number: data.state_registration_number, dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      student: { full_name: data.full_name, mobile_number: data.mobile_number, uid_number: uid_number || null, gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: data.email, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: economically_weaker_section === 'Yes' },
    }), fields: [
      field('reuse_student_id','Existing trainee (optional)','select',false,[],
        'Choose only when readmitting a previously recorded trainee. Enter the matching trainee details below.',false,{
          endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }),
      ...studentFields,
      field('batch_id','Batch','select',true,[],'Choose an active batch in its authorised admission window',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: row => row.status === 'ACTIVE' && row.intake_status === 'ACTIVE' && Boolean(row.admission_start_date) && new Date().toISOString().slice(0,10) >= row.admission_start_date && new Date().toISOString().slice(0,10) <= row.admission_end_date, label: row => `${row.batch_code} · ${row.trade_name} · Session ${row.dgt_session} · ${row.training_pattern}` }), text('state_registration_number','State Registration Number (SRN)',true),
      text('dgt_session_code','DGT session code',true), date('admitted_on','Admission date',true),
      select('trainee_type','Trainee type',['PRIVATE','TRAINEE']),
      field('is_dual_mode','Dual Mode','select',true,['No','Yes'],'Must match the selected ITSU DST affiliation.'),
    ]}
const definition = {
  writePermission: 'admission.manage',
  title: 'Admissions', subtitle: 'Capture trainee information, review the application and link approved enrollment', readiness: 'Applications & decisions connected',
  sections: [
    application,
    {
      ...application, id: 'resubmit', label: 'Correct application', title: 'Resubmit corrected application',
      description: 'Choose a returned application and enter its complete corrected details, including any existing UID. The original batch is retained.',
      fields: [
        field('admission_id','Returned application','select',true,[],'',false,{
          endpoint: application.endpoint, filter: row => row.admission_status === 'CORRECTION_REQUIRED',
          label: row => `#${row.id} - ${row.full_name} - ${row.batch_code} - ${row.decision_note}`,
        }),
        ...application.fields.filter(item => item.name !== 'batch_id' && item.name !== 'reuse_student_id'),
        field('resubmission_note','Resubmission note','textarea'),
      ],
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({ ...values, batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id }),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    { id: 'verification', writePermission: 'admission.review', label: 'Review & verification', title: 'Admission review', description: 'Request corrections, approve, or end an application. Approval records the PRN and creates its enrollment in one transaction.', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, rowActions: [{
      label: 'Admission history', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}/history`,
    }], validate: (values, options) => ({
      admission_status: options.admission_id?.find(item => item.value === values.admission_id)?.source.admission_status === 'CORRECTION_REQUIRED'
        && !['WITHDRAWN','CANCELLED'].includes(values.admission_status) ? 'Returned applications can only be withdrawn or cancelled until resubmitted.' : '',
      prn: values.admission_status === 'APPROVED' && !values.prn?.trim() ? 'Enter the PRN to approve.' : '',
      decision_note: values.admission_status === 'CORRECTION_REQUIRED' && !values.decision_note?.trim() ? 'Describe the correction required.' : '',
    }), submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`, toPayload: ({ admission_status, prn, decision_note }) => ({ decision: admission_status, ...(prn ? { prn } : {}), ...(decision_note ? { decision_note } : {}) }), fields: [
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `#${row.id} · ${row.full_name}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      text('prn','PRN (required for approval)'),
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', columns: ['id','full_name','prn','state_registration_number','batch_code','trade_name','shift_name','status'], label: 'Enrollments', title: 'Approved enrollment register', description: 'Approval creates the enrollment atomically. This register reflects the server status and original admission batch.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, readOnly: true, rowActions: [{
      label: 'Fee account', when: () => can('fees.view'), detailsEndpoint: (row,id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
    }], fields: [] },
    { id: 'enrollmentStatus', writePermission: 'admission.review', label: 'Enrollment status', title: 'Complete or end enrollment', description: 'Complete an enrollment after the required Course Years pass, or record a withdrawal or cancellation with a reason.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`, toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }), fields: [
      field('enrollment_id','Active enrollment','select',true,[],'Choose the enrollment to update',false,{ endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, filter: row => row.status === 'ACTIVE', label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}` }),
      select('status','Final status',['COMPLETED','WITHDRAWN','CANCELLED']),
      field('reason','Reason','textarea',true),
    ]},
  ],
}
</script>
<template><RecordDraft :definition="definition" /></template>

