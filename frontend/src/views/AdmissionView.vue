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
    uid_number: values.uid_number && (!/^[2-9][0-9]{11}$/.test(String(values.uid_number)) || !verhoeffValid(String(values.uid_number)))
      ? 'Enter a valid 12-digit Aadhaar number (first digit 2-9, valid check digit), or leave it blank.' : '',
  }
}
const yesNoOptions = [{ label: 'No', value: 'No' }, { label: 'Yes', value: 'Yes' }]
const yesNoText = value => value === null || value === undefined ? '' : (Number(value) ? 'Yes' : 'No')
const dateText = value => value ? String(value).slice(0, 10).split('-').reverse().join('/') : ''
// Admission review: the submitted application as the 22 official fields (SIDH Annexure-II order).
const applicationView = d => ({ account: {
  '1. SRN': d.state_registration_number || 'Not issued yet (recorded at the DET portal upload)', '2. Mobile Number': d.mobile_number, '3. UID / Aadhaar Number': d.uid_number || 'Not given',
  '4. Trainee Name': d.full_name, '5. Gender': d.gender, '6. Date of Birth': dateText(d.date_of_birth),
  '7. Father / Guardian Name': d.father_guardian_name, '8. Mother Name': d.mother_name, '9. Email ID': d.email,
  '10. Category': d.category, '11. Highest Qualification': d.highest_qualification, '12. ITI MIS Code': d.mis_code,
  '13. Trade': d.trade_name, '14. Shift': d.shift_name, '15. Unit': d.unit_number, '16. Session': d.dgt_session_code,
  '17. Admission Date': dateText(d.admitted_on), '18. Trainee Type': d.trainee_type, '19. Person With Disability': yesNoText(d.has_disability),
  '20. PwD Category': d.pwd_category || '-', '21. Is Trainee Dual Mode': yesNoText(d.is_dual_mode), '22. Economic Weaker Section': yesNoText(d.economically_weaker_section),
  'Batch': d.batch_code, 'Application status': d.admission_status,
} })
const info = (name, label, hint = '') => ({ ...field(name, label, 'text', false, [], hint, true), batchInfo: true })
// The admission form holds the 22 fields of the SIDH upload checklist (DGT CTS calendar 2026, Annexure-II): 16 entered,
// 6 filled from the chosen batch (owner decision, 3 December 2026). The form groups them in data-entry order (batch,
// trainee, contact, qualification, category, admission details); the Principal's View application keeps the 1-22 order.
const reusedFields = ['full_name','mobile_number','uid_number','gender','father_guardian_name','mother_name','email','category','highest_qualification','pwd_category']
// Re-admission: choosing an existing trainee loads their saved details so they match the stored record. Clearing the
// choice clears what it filled (the batch stays), so the next applicant never starts from the earlier trainee's data.
function applicationValues(values, references) {
  const fromBatch = batchValues(values, references)
  const studentId = Number(values.reuse_student_id)
  if (!studentId) {
    return values.prefilled_student_id
      ? { ...fromBatch, ...Object.fromEntries(reusedFields.map(name => [name, ''])), date_of_birth: null,
        has_disability: 'No', economically_weaker_section: 'No', prefilled_student_id: null }
      : fromBatch
  }
  if (values.prefilled_student_id === studentId) return fromBatch
  const admissionId = references.reuse_student_id?.find(item => Number(item.value) === studentId)?.source?.id
  if (!admissionId) return fromBatch
  return apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${admissionId}`).then(({ data: row }) => {
    if (Number(values.reuse_student_id) !== studentId) return null
    const [y, m, d] = String(row.date_of_birth).slice(0, 10).split('-').map(Number)
    return { ...fromBatch, ...Object.fromEntries(reusedFields.map(name => [name, row[name] ?? ''])), date_of_birth: new Date(y, m - 1, d),
      has_disability: yesNoText(row.has_disability), economically_weaker_section: yesNoText(row.economically_weaker_section), prefilled_student_id: studentId }
  })
}
function batchValues(values, references) {
  const batch = references.batch_id?.find(item => Number(item.value) === Number(values.batch_id))?.source
  const institute = session.activeInstitute
  const base = { info_mis_code: [institute?.name, institute?.mis_code].filter(Boolean).join(' · ') }
  if (!batch) return { ...base, info_trade: '', info_shift: '', info_unit: '', dgt_session_code: '', is_dual_mode: '', info_window: '', info_entry: '' }
  const vacant = Math.max(0, Number(batch.seat_capacity) - Number(batch.approved_admissions))
  return {
    ...base,
    info_trade: batch.trade_name, info_shift: batch.shift_name, info_unit: String(batch.unit_number),
    dgt_session_code: batch.dgt_session_code, is_dual_mode: Number(batch.is_dst_affiliated) === 1 ? 'Yes' : 'No',
    info_window: `${batch.admission_start_date ? `Admission dates ${dateText(batch.admission_start_date)} to` : 'Admissions up to'} ${dateText(batch.admission_end_date)} · ${vacant} of ${batch.seat_capacity} seats vacant`,
    info_entry: [batch.entry_qualification, batch.entry_subjects].filter(Boolean).join(' · ') || 'Not recorded for this trade',
  }
}
const officialFields = [
  { ...info('info_mis_code','ITI name · MIS Code'), group: 'Institute & batch' },
  info('info_trade','Trade'),
  info('info_unit','Unit'),
  info('info_shift','Shift'),
  info('dgt_session_code','Session code'),
  info('is_dual_mode','Dual mode'),
  { ...info('info_window','Admission window and seats'), wide: true },
  { ...field('full_name','Trainee Name','text',true,[],'Letters A–Z and – - \' . only, as on the certificate'), group: 'Trainee details' },
  field('date_of_birth','Date of Birth','date',true),
  select('gender','Gender',[{label:'Male',value:'MALE'},{label:'Female',value:'FEMALE'},{label:'Others',value:'OTHERS'}]),
  field('father_guardian_name','Father / Guardian Name','text',true),
  field('mother_name','Mother Name','text',true),
  { ...field('mobile_number','Mobile Number','tel',true,[],'10 digits without +91 or 0; one number per trainee'), group: 'Contact & Aadhaar' },
  field('email','Email ID','email',true,[],'Valid and unique'),
  field('uid_number','UID / Aadhaar Number','text',false,[],'Optional; 12 digits, first digit 2–9, as printed on the Aadhaar card'),
  { ...select('highest_qualification','Highest Qualification',[{label:'8th',value:'8TH'},{label:'10th',value:'10TH'},{label:'12th',value:'12TH'},{label:'Diploma',value:'DIPLOMA'},{label:'Graduate and Above',value:'GRADUATE_AND_ABOVE'}]), group: 'Qualification' },
  { ...info('info_entry','Entry qualification of the trade','Check the subject condition against the original certificate.'), wide: true },
  { ...select('category','Category',[{label:'General',value:'GENERAL'},{label:'OBC',value:'OBC'},{label:'SC',value:'SC'},{label:'ST',value:'ST'}]), group: 'Category & disability' },
  { ...select('economically_weaker_section','Economic Weaker Section',yesNoOptions), defaultValue: 'No', hint: 'Yes only with the General category',
    dependentOptions: values => values.category && values.category !== 'GENERAL' ? [yesNoOptions[0]] : yesNoOptions },
  { ...select('has_disability','Person With Disability',yesNoOptions), defaultValue: 'No' },
  { ...select('pwd_category','PwD Category',[{label:'Blind',value:'BLIND'},{label:'Deaf',value:'DEAF'},{label:'Motor Disability',value:'MOTOR_DISABILITY'},{label:'Mental Disability',value:'MENTAL_DISABILITY'}]),
    hidden: v => v.has_disability !== 'Yes' },
  { ...field('admitted_on','Admission Date','date',true,[],'Within the admission dates shown above, not later than today'), group: 'Admission details' },
  { ...select('trainee_type','Trainee Type',[{label:'Trainee',value:'TRAINEE'},{label:'Private',value:'PRIVATE'}]), hint: 'As in the trainee’s record (SIDH values: Trainee / Private)' },
]
const application = { id: 'application', serverPaging: true, createLabel: 'New admission', emptyHint: 'Create an admission for each applicant after choosing an open batch.', formTitle: 'New admission · नया प्रशिक्षु प्रवेश', saveLabel: 'Save admission', deriveValues: applicationValues, label: 'Admission applications', title: 'Application & trainee details', description: 'Admission applications with their batch, SRN and review status.', formDescription: 'Choose the batch, then fill the 22 official SIDH admission fields from the original documents.', endpoint: admissionEndpoint,
  savedMessage: result => `Application #${result.id} recorded · Principal review pending. आवेदन दर्ज हुआ · Principal review बाकी है।`,
  columns: ['id', 'full_name', 'batch_code', 'state_registration_number', 'admitted_on', 'admission_status', 'portal_status'],
  initialValues: (query, references) => {
    const id = Number(query.batch_id)
    return id > 0 && references.batch_id?.some(item => Number(item.value) === id) ? { batch_id: id } : null
  },
  validate: validateApplication, toPayload: ({ has_disability, economically_weaker_section, pwd_category, uid_number, reuse_student_id, ...data }) => ({
      ...(reuse_student_id ? { reuse_student_id: Number(reuse_student_id) } : {}),
      batch_id: data.batch_id, dgt_session_code: data.dgt_session_code,
      admitted_on: data.admitted_on, trainee_type: data.trainee_type, is_dual_mode: data.is_dual_mode === 'Yes',
      student: { full_name: data.full_name, mobile_number: data.mobile_number, uid_number: uid_number || null, gender: data.gender,
        date_of_birth: data.date_of_birth, father_guardian_name: data.father_guardian_name, mother_name: data.mother_name,
        email: data.email, category: data.category, highest_qualification: data.highest_qualification,
        has_disability: has_disability === 'Yes', pwd_category: has_disability === 'Yes' ? (pwd_category || null) : null,
        economically_weaker_section: economically_weaker_section === 'Yes' },
    }), fields: [
      { ...field('batch_id','Batch','select',true,[],'Choose an active affiliated batch with vacant seats; the batch details below fill from it.',false,{ endpoint: id => id ? `/api/institutes/${id}/batches` : null, filter: admissionBatchAvailable, label: row => `${row.batch_code} - ${row.trade_name} - Unit ${row.unit_number} - ${row.shift_name} - ${Math.max(0, Number(row.seat_capacity) - Number(row.approved_admissions))} vacant${row.admission_status === 'Closed' ? ` - Admissions closed ${dateText(row.admission_end_date)}: record past admission only` : ''}` }), group: 'Institute & batch' },
      ...officialFields.slice(0, 7).map(item => item.group ? { ...item, group: undefined } : item),
      { ...field('reuse_student_id','Re-admission of an earlier trainee (optional)','select',false,[],
        'Only when an earlier trainee of this institute is admitted again: their saved details fill in. Clear it to start a new applicant.',false,{
          serverSearch: true, endpoint: id => id ? `/api/institutes/${id}/admissions` : null,
          label: row => `#${row.student_id} · ${row.full_name} · ${row.mobile_number}`,
          value: 'student_id',
        }), group: 'Trainee details', showClear: true },
      ...officialFields.slice(7).map(item => item.name === 'full_name' ? { ...item, group: undefined } : item),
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
    'pwd_category','dgt_session_code','trainee_type']
  return {
    ...Object.fromEntries(keep.map(name => [name, row[name] ?? ''])),
    date_of_birth: asDate(row.date_of_birth), admitted_on: asDate(row.admitted_on),
    has_disability: yesNo(row.has_disability), economically_weaker_section: yesNo(row.economically_weaker_section),
    is_dual_mode: yesNo(row.is_dual_mode), prefilled_admission_id: row.id,
    principal_note: row.admission_status === 'CORRECTION_REQUIRED' ? (row.decision_note || '') : '',
  }
}
// One admission register: each step opens its form for the chosen row (the forms' own tabs are hidden).
const registerActions = [{
  label: 'View application', icon: 'pi pi-eye', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}`,
  detailSummaryTitle: 'Submitted application (22 official fields)', detailsTransform: applicationView,
  // Decide from the application being read: the review form opens with this application and decision chosen.
  detailActions: [['Approve','APPROVED','pi pi-check','success'],['Return for correction','CORRECTION_REQUIRED','pi pi-undo','warn'],['Reject','REJECTED','pi pi-times','danger']]
    .map(([label, decision, icon, severity]) => ({ label, icon, severity, permission: 'admission.review', section: 'verification',
      when: row => row.admission_status === 'PENDING',
      openForm: row => ({ admission_id: row.id, admission_status: decision }) })),
}, { label: 'Review', icon: 'pi pi-check-square', permission: 'admission.review', section: 'verification', when: editableAdmission, openForm: row => ({ admission_id: row.id }) },
{ label: 'Edit application', icon: 'pi pi-pencil', permission: 'admission.manage', section: 'resubmit', when: row => editableAdmission(row) && ['NOT_TRACKED','SENT_BACK'].includes(row.portal_status), openForm: row => ({ admission_id: row.id }) },
{ label: 'DET / SIDH status', icon: 'pi pi-send', permission: 'admission.portal', section: 'portal', when: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status), openForm: row => ({ admission_id: row.id }) },
{ label: 'Admission history', icon: 'pi pi-history', detailsEndpoint: (row,id) => `/api/institutes/${id}/admissions/${row.id}/history` }]
const definition = {
  writePermission: 'admission.manage',
  sectionGroups: [
    {title:'Admission',subtitle:'Record a trainee\'s application for a batch, track Bihar DET/SIDH status and approve it. Approval creates the enrollment.',ids:['application','resubmit','portal','verification']},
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
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        { ...field('principal_note','Principal’s correction reason','text',false,[],'Correct what the Principal asked for, then save.',true), wide: true, hidden: values => !values.principal_note },
        // Session code and Dual Mode come from the original batch and stay read-only, as in New admission.
        ...application.fields.filter(item => !['batch_id','reuse_student_id'].includes(item.name) && !(item.batchInfo && !['dgt_session_code','is_dual_mode'].includes(item.name)))
          .map(item => ['dgt_session_code','is_dual_mode'].includes(item.name) ? { ...item, group: undefined, hint: 'From the original admission batch' }
            : item.name === 'full_name' ? { ...item, group: 'Trainee details' } : item),
        field('resubmission_note','Resubmission note','textarea'),
      ],
      submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({ ...values, batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id }),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    { id: 'portal', menuHidden: true, serverPaging: true, writePermission: 'admission.portal', label: 'Bihar DET / SIDH', title: 'Bihar DET and SIDH status',
      description: 'Record the status shown in Bihar DET or SIDH. Enter the official PRN when SIDH verification is confirmed.',
      endpoint: admissionEndpoint, createLabel: 'Update portal status', formTitle: 'Update official portal status',
      columns: ['id','full_name','state_registration_number','admission_status','portal_status','portal_reference','prn','portal_updated_by','portal_updated_at'],
      fields: [
        field('admission_id','Admission','select',true,[],'',false,{
          serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED', endpoint: admissionEndpoint, filter: row => ['PENDING','CORRECTION_REQUIRED','APPROVED'].includes(row.admission_status),
          label: row => `#${row.id} · ${row.full_name} · ${row.batch_code} · ${row.state_registration_number ? `SRN ${row.state_registration_number}` : 'SRN not issued'}`,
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
      columns: ['id','full_name','batch_code','admitted_on','admission_status','portal_status','prn','decision_note'], rowActions: registerActions, validate: (values, options) => {
      const row = options.admission_id?.find(item => item.value === values.admission_id)?.source
      const verified = row?.portal_status === 'SIDH_VERIFIED'
      return {
        admission_status: row?.admission_status === 'CORRECTION_REQUIRED'
          && !['WITHDRAWN', 'CANCELLED'].includes(values.admission_status) && !(verified && values.admission_status === 'APPROVED')
          ? 'Resubmit the returned application before making this decision.'
          : values.admission_status === 'CORRECTION_REQUIRED' && row && !editableAdmission(row)
            ? 'Resolve this correction through Bihar DET or SIDH.' : '',
        decision_note: values.admission_status && values.admission_status !== 'APPROVED' && !values.decision_note?.trim()
          ? (values.admission_status === 'CORRECTION_REQUIRED' ? 'Describe the correction required.' : 'Give the reason for this decision.') : '',
      }
    }, submitEndpoint: (values,id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`, toPayload: ({ admission_status, decision_note }) => ({ decision: admission_status, ...(decision_note ? { decision_note } : {}) }), fields: [
      field('admission_id','Admission to review','select',true,[],'Choose the application to review',false,{ serverSearch: true, serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED', endpoint: id => id ? `/api/institutes/${id}/admissions` : null, filter: row => ['PENDING','CORRECTION_REQUIRED'].includes(row.admission_status), label: row => `#${row.id} · ${row.full_name} · ${row.batch_code} · ${row.admission_status}` }),
      select('admission_status','Decision',['CORRECTION_REQUIRED','APPROVED','REJECTED','WITHDRAWN','CANCELLED']),
      field('decision_note','Decision note','textarea'),
    ]},
    { id: 'enrollment', serverPaging: true, columns: ['id','full_name','prn','state_registration_number','batch_code','trade_name','shift_name','portal_status','status','fee_account_status'],
      columnLabels: { fee_account_status: 'Fee account' },
      cellValue: (row, column) => column === 'fee_account_status'
        ? ({ OPEN: 'Open', CLOSED: 'Closed', PENDING_STRUCTURE: 'Pending: fee structure required' }[row.fee_account_status] || row.fee_account_status) : row[column], label: 'Enrollments', title: 'Approved enrollment register', description: 'Created automatically when an admission is approved. Do not create another admission for Second Year. SIDH verification and PRN are tracked separately.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, readOnly: true, rowActions: [{
      label: 'Fee account', when: row => can('fees.view') && Boolean(row.fee_account_id), detailsEndpoint: (row,id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
    }, { label: 'Complete or end', icon: 'pi pi-flag', permission: 'admission.review', section: 'enrollmentStatus', when: row => row.status === 'ACTIVE', openForm: row => ({ enrollment_id: row.id }) }], fields: [] },
    { id: 'enrollmentStatus', menuHidden: true, serverPaging: true, createLabel: 'Update enrollment status', formTitle: 'Update enrollment status', writePermission: 'admission.review', label: 'Enrollment status', title: 'Complete or end enrollment', description: 'Complete an enrollment after the required Course Years pass, or record a withdrawal or cancellation with a reason. The fee account stays open: settle dues or refund any credit in Fees.', endpoint: id => id ? `/api/institutes/${id}/enrollments` : null, submitEndpoint: (values,id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`, toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }), fields: [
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

