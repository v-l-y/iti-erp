<script setup>
import { useRoute } from 'vue-router'
import { applicationSection, applicationView, prefillResubmission } from '../lib/admissionRecord'
import { nextTick, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { studentPermissionChoices } from '../lib/permissions'
import { printAdmissionForm } from '../lib/admissionPrint'
import { applicationFields, sourceFields, withHighest } from '../lib/admissionFields'
import { bilingual } from '../lib/admissionHindi'
import { field, select, text } from '../lib/fields'
import { eligibilityNeedsFreshVerification, notes, validateApplication, yesNoOptions } from '../lib/admissionRules'
import { codeLabel } from '../lib/labels'
import { rupee } from '../lib/datetime'
import { focusLostToError } from '../lib/focus'
import RecordDraft from '../components/RecordDraft.vue'

const route = useRoute()
const routeBatchId = () => {
  const value = Number(route.query.batch_id)
  return Number.isInteger(value) && value > 0 ? value : null
}
// A batch filter in the URL narrows the register (and every server-searched admission picker) to that batch.
const admissionEndpoint = id => {
  if (!id) return null
  const batchId = routeBatchId()
  return `/api/institutes/${id}/admissions${batchId ? `?batch_id=${batchId}` : ''}`
}
const reviewEndpoint = id => {
  const base = admissionEndpoint(id)
  return base ? `${base}${base.includes('?') ? '&' : '?'}admission_status=PENDING,CORRECTION_REQUIRED` : null
}
const enrollmentEnded = row => ['WITHDRAWN', 'CANCELLED'].includes(row.enrollment_status)
// An old admission stays open, also after SIDH verification, until its awaited details are complete.
const awaitsOldDetails = row => Number(row.old_record) === 1 && Number(row.pending_details_count) > 0
const editableAdmission = row =>
  !enrollmentEnded(row) &&
  (awaitsOldDetails(row) || (!row.prn &&
  (row.admission_status === 'APPROVED'
    ? ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status)
    : ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status) &&
      ['NOT_TRACKED', 'SENT_BACK'].includes(row.portal_status))))

// --- VERHOEFF AADHAAR CHECKSUM ---

const application = applicationSection(admissionEndpoint)

// --- STUDENT PORTAL LOGIN DIALOG ---
const studentLoginDialog = ref(false)
const studentLoginSaving = ref(false)
const studentLoginError = ref('')
const studentLoginCreated = ref(false)
// true = the login exists but was never activated, so only its activation link is sent again.
const studentLoginResend = ref(false)
let studentLoginRow = null
const studentLoginForm = ref({ application_number: '', email: '', username: '' })
const actionNotice = ref('')
const infoVisible = ref(false)
const infoTitle = ref('')
const infoText = ref('')
const infoError = ref('')
const infoLoading = ref(false)
let infoReload = null
async function showActionNotice(message) {
  actionNotice.value = message
  await nextTick()
  const alert = document.getElementById('admission-action-notice')
  alert?.focus({ preventScroll: true })
  alert?.scrollIntoView({ block: 'center' })
}
// A protected value is shown in its own dialog: loading keeps that dialog open, and a failure can be retried there.
async function showSensitive(title, loader, format) {
  infoTitle.value = title
  infoText.value = ''
  infoError.value = ''
  infoLoading.value = true
  infoVisible.value = true
  infoReload = () => showSensitive(title, loader, format)
  try {
    infoText.value = format(await loader())
  } catch (error) {
    infoError.value = error.message || 'The details could not be loaded.'
    focusLostToError()
  } finally {
    infoLoading.value = false
  }
}
function retryInfo() { infoReload?.() }
function hideInfo() { infoText.value = ''; infoError.value = ''; infoReload = null }

function suggestedUsername(row) {
  const base = String(row.application_number || `student${row.student_id || ''}`)
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
  return (/^[a-z0-9]/.test(base) ? base : `s_${base}`).slice(0, 50)
}
async function openStudentLogin(row, resend = false) {
  studentLoginResend.value = resend
  studentLoginRow = row
  studentLoginError.value = ''
  studentLoginCreated.value = false
  let detail = row
  if (!row.email) {
    try {
      detail = (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${row.id}`)).data
    } catch (error) {
      showActionNotice(error.message || 'The trainee email could not be loaded.')
      return
    }
  }
  studentLoginForm.value = {
    application_number: row.application_number || '',
    email: detail.email || '',
    username: suggestedUsername(row),
  }
  studentLoginDialog.value = true
}
async function createStudentLogin() {
  studentLoginError.value = ''
  if (!studentLoginForm.value.email) {
    studentLoginError.value = 'This trainee has no email address on record. Add the trainee email to the application before sending the activation link.'
    return
  }
  studentLoginSaving.value = true
  try {
    const endpoint = `/api/institutes/${session.activeInstitute?.id}/student-users`
    const { application_number } = studentLoginForm.value
    if (studentLoginResend.value) {
      await apiMutate(`${endpoint}/resend-activation`, { application_number })
    } else {
      await apiMutate(endpoint, {
        username: studentLoginForm.value.username.trim(),
        application_number,
        permissions: studentPermissionChoices.map(([code]) => code),
      })
    }
    // The open list then offers "Send activation link again" for this trainee without a refresh.
    Object.assign(studentLoginRow, { has_user_login: 1, login_pending: 1 })
    studentLoginCreated.value = true
  } catch (error) {
    studentLoginError.value = error.message || (studentLoginResend.value ? 'The activation link could not be sent.' : 'The student login could not be created.')
  } finally {
    studentLoginSaving.value = false
    focusLostToError()
  }
}

// --- REGISTER ACTIONS & SECTIONS ---
const registerActions = [
  {
    label: 'View application',
    icon: 'pi pi-eye',
    detailsEndpoint: (row, id) => `/api/institutes/${id}/admissions/${row.id}`,
    detailSummaryTitle: 'Application details (official SIDH fields first, then the admission form)',
    detailsTransform: applicationView,
    detailActions: [
      {
        label: 'Print admission form',
        icon: 'pi pi-print',
        run: data => {
          actionNotice.value = ''
          if (!printAdmissionForm(data)) showActionNotice('Allow pop-ups for this site to print the admission form.')
        },
      },
      {
        label: 'Show full Aadhaar',
        icon: 'pi pi-id-card',
        permission: 'admission.review',
        run: data => showSensitive(
          `Aadhaar of ${data.full_name}`,
          async () => (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${data.id}/aadhaar`)).data,
          result => `Aadhaar number: ${String(result.uid_number).replace(/(\d{4})(?=\d)/g, '$1 ')}\n(This view is recorded in the audit log.)`,
        ),
      },
      {
        label: 'Show full bank account',
        icon: 'pi pi-building-columns',
        permission: 'admission.review',
        run: data => showSensitive(
          `Bank account of ${data.full_name}`,
          async () => (await apiGet(`/api/institutes/${session.activeInstitute?.id}/admissions/${data.id}/bank-account`)).data,
          result => `${result.bank_account_number}\n${data.bank_account_holder} · ${data.bank_name} · IFSC ${data.bank_ifsc}\n(This view is recorded in the audit log.)`,
        ),
      },
      ...[
        ['Approve', 'APPROVED', 'pi pi-check', 'success'],
        ['Return for correction', 'CORRECTION_REQUIRED', 'pi pi-undo', 'warn'],
        ['Reject', 'REJECTED', 'pi pi-times', 'danger'],
      ].map(([label, decision, icon, severity]) => ({
        label,
        icon,
        severity,
        permission: 'admission.review',
        section: 'verification',
        when: row => row.admission_status === 'PENDING',
        openForm: row => ({ admission_id: row.id, admission_status: decision }),
      })),
    ],
  },
  {
    label: 'Review',
    icon: 'pi pi-check-square',
    permission: 'admission.review',
    section: 'verification',
    when: row => editableAdmission(row) && row.admission_status !== 'APPROVED',
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Edit application',
    icon: 'pi pi-pencil',
    permission: 'admission.manage',
    section: 'resubmit',
    when: editableAdmission,
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Add email',
    icon: 'pi pi-envelope',
    permission: 'admission.manage',
    section: 'email',
    when: row => !Number(row.has_email) && ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'].includes(row.admission_status),
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Create student login',
    icon: 'pi pi-user-plus',
    permission: 'student.accounts.manage',
    when: row => row.admission_status === 'APPROVED' && Number(row.has_user_login) === 0,
    run: row => openStudentLogin(row),
  },
  {
    label: 'Send activation link again',
    icon: 'pi pi-envelope',
    permission: 'student.accounts.manage',
    when: row => row.admission_status === 'APPROVED' && Number(row.login_pending) === 1,
    run: row => openStudentLogin(row, true),
  },
  {
    label: 'DET / SIDH status',
    icon: 'pi pi-send',
    permission: 'admission.portal',
    section: 'portal',
    when: row => row.admission_status === 'APPROVED' && !enrollmentEnded(row),
    openForm: row => ({ admission_id: row.id }),
  },
  {
    label: 'Admission history',
    icon: 'pi pi-history',
    detailsEndpoint: (row, id) => `/api/institutes/${id}/admissions/${row.id}/history`,
  },
]

const admissionListCell = (row, column) => {
  if (column === 'pending_details_count') {
    const count = Number(row.pending_details_count || 0)
    return count > 0 ? `${count} pending` : 'Complete'
  }
  return row[column] ?? '—'
}

const definition = {
  // A report's View button links to ?tab=application&admission_id=<id>; open that admission's details.
  detailLink: { query: 'admission_id', action: 'View application', section: 'application' },
  writePermission: 'admission.manage',
  sectionGroups: [
    {
      title: 'Admission',
      subtitle:
        "Record a trainee's application, make the institute decision and track official DET/SIDH registration separately. Approval creates a provisional enrollment.",
      ids: ['application', 'resubmit', 'email', 'portal', 'verification'],
    },
    {
      title: 'Enrollment',
      subtitle:
        'One enrollment per approved admission: provisional until SIDH verification and PRN confirm it, then active for the whole course. Withdraw or cancel it here; its fee account stays in Fees.',
      ids: ['enrollment', 'enrollmentStatus'],
    },
  ],
  title: 'Admissions',
  subtitle: 'Capture trainee information, review the application and link approved enrollment',
  readiness: 'Applications & decisions connected',
  sections: [
    { ...application, columns: ['application_number', 'full_name', 'pending_details_count', 'batch_code', 'admission_status', 'portal_status', 'admitted_on', 'prn', 'state_registration_number'], rowActions: registerActions, cellValue: admissionListCell },
    {
      ...application,
      id: 'resubmit',
      menuHidden: true,
      savedMessage: result =>
        result?.admission_status === 'APPROVED'
          ? 'Approved admission details saved. स्वीकृत प्रवेश का विवरण सहेजा गया।'
          : 'Application saved · Principal review pending. आवेदन सहेजा गया · Principal review बाकी है।',
      formDescription:
        'The saved details fill in; change only what needs correcting. / दर्ज विवरण अपने आप भर जाता है; केवल जो सुधारना हो वही बदलें।',
      createLabel: 'Edit admission',
      formTitle: 'Edit admission · प्रवेश में सुधार',
      deriveValues: withHighest(prefillResubmission),
      label: 'Edit application',
      title: 'Edit admission details',
      description:
        'Pending or returned applications go back to Principal review. An approved application stays approved and can be corrected before the first DET upload (portal NOT_TRACKED) or after an official SENT_BACK; once uploaded or SIDH verified only the official process applies.',
      fields: bilingual([
        field('admission_id', 'Application', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED',
          endpoint: application.endpoint,
          filter: editableAdmission,
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        {
          // Loads the original batch for the form's client-side rules (eligibility, dates, session,
          // Dual Mode). The batch is never shown or submitted from this section; the server keeps
          // the original batch and re-checks everything.
          ...field('batch_id', 'Batch', 'select', false, [], '', false, {
            endpoint: id => (id ? `/api/institutes/${id}/batches` : null),
            none: 'Create a batch first · पहले batch बनाएं',
            label: row => row.batch_code,
          }),
          hidden: true,
        },
        {
          ...field(
            'principal_note',
            'Principal’s correction reason',
            'text',
            false,
            [],
            'Correct what the Principal asked for, then save.',
            true
          ),
          wide: true,
          hidden: values => !values.principal_note,
        },
        {
          ...notes('approved_edit_note', 'Approved admission', [
            "The qualification used for trade eligibility can still be corrected; a correction is checked again against the trade's entry rules, and its result must be passed.",
            'The admission date can be changed only while the same fee structure applies.',
          ]),
          hidden: values => !values.approved_edit,
        },
        ...sourceFields,
        ...applicationFields()
          .filter(
            item =>
              !['batch_id', 'reuse_student_id'].includes(item.name) &&
              !sourceFields.includes(item) &&
              !(item.batchInfo && !['dgt_session_code', 'is_dual_mode', 'info_entry'].includes(item.name))
          )
          .map(item =>
            ['dgt_session_code', 'is_dual_mode'].includes(item.name)
              ? { ...item, group: undefined, hint: 'From the original admission batch' }
              : item.name === 'full_name'
                ? { ...item, group: '2. Personal details' }
                : item
          ),
        {
          ...select('eligibility_verified', 'Vocational / equivalent qualification checked against the certificate', yesNoOptions, false),
          hidden: values => !(can('admission.review') && eligibilityNeedsFreshVerification(values)),
          hint: 'Required when this approved edit changes the qualification used for trade eligibility, its vocational subject or its equivalence basis. The Principal confirms it against the original certificate.',
        },
        { ...field('original_eligibility_signature', 'Original eligibility basis', 'text'), hidden: true },
        { ...field('original_eligibility_verified', 'Original verification recorded', 'text'), hidden: true },
        { ...field('resubmission_note', 'Resubmission note', 'textarea'), maxlength: 500 },
      ]),
      validate: (values, references) => {
        const note = String(values.resubmission_note || '').trim()
        return {
          ...validateApplication(values, references),
          ...(note.length > 500 ? { resubmission_note: 'Use 500 characters or fewer.' } : {}),
          eligibility_verified:
            eligibilityNeedsFreshVerification(values) && values.eligibility_verified !== 'Yes'
              ? 'Check the vocational / equivalent qualification against the original certificate, then choose Yes.'
              : '',
        }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/resubmit`,
      toPayload: (values, options) => ({
        ...application.toPayload({
          ...values,
          batch_id: options.admission_id.find(item => item.value === values.admission_id).source.batch_id,
        }),
        ...(values.eligibility_verified === 'Yes' ? { eligibility_verified: true } : {}),
        resubmission_note: values.resubmission_note || null,
      }),
    },
    {
      id: 'email',
      menuHidden: true,
      serverPaging: true,
      writePermission: 'admission.manage',
      label: 'Add email',
      title: 'Add the trainee’s email',
      description: 'Required for student login, DET migration and SIDH registration.',
      endpoint: admissionEndpoint,
      createLabel: 'Add email',
      formTitle: 'Add the trainee’s email',
      savedMessage: () => 'Email recorded.',
      columns: ['application_number', 'full_name', 'batch_code', 'admission_status', 'portal_status'],
      fields: [
        field('admission_id', 'Application', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED,APPROVED',
          endpoint: admissionEndpoint,
          filter: row => !Number(row.has_email) && ['PENDING', 'CORRECTION_REQUIRED', 'APPROVED'].includes(row.admission_status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code}`,
        }),
        field('email', 'Email ID', 'email', true, [], 'Unique for each trainee'),
      ],
      validate: values => ({
        email:
          values.email && (String(values.email).length > 254 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(values.email).trim()))
            ? 'Enter a valid email address.'
            : '',
      }),
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/email`,
      toPayload: ({ email }) => ({ email: String(email).trim() }),
    },
    {
      id: 'portal',
      menuHidden: true,
      serverPaging: true,
      writePermission: 'admission.portal',
      label: 'Bihar DET / SIDH',
      title: 'Official registration — Bihar DET / SIDH',
      description: 'Record the observed official stage after institute approval: DET uploaded with SRN, then SIDH verified with PRN. A sent-back record keeps its source.',
      endpoint: admissionEndpoint,
      createLabel: 'Update portal status',
      formTitle: 'Update official portal status',
      columns: [
        'application_number',
        'full_name',
        'state_registration_number',
        'admission_status',
        'portal_status',
        'portal_return_stage',
        'portal_reference',
        'prn',
        'portal_updated_by',
        'portal_updated_at',
      ],
      fields: [
        field('admission_id', 'Admission', 'select', true, [], '', false, {
          serverSearch: true,
          serverQuery: 'admission_status=APPROVED',
          endpoint: admissionEndpoint,
          filter: row => row.admission_status === 'APPROVED' && !enrollmentEnded(row),
          label: row =>
            `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${
              row.state_registration_number ? `SRN ${row.state_registration_number}` : 'SRN not issued'
            }`,
        }),
        select('portal_status', 'Official registration stage', ['SENT_BACK', 'DET_UPLOADED', 'SIDH_VERIFIED']),
        {
          ...select('portal_return_stage', 'Returned from', [
            { label: 'DET portal', value: 'DET' },
            { label: 'SIDH', value: 'SIDH' },
          ]),
          required: values => values.portal_status === 'SENT_BACK',
          hidden: values => values.portal_status !== 'SENT_BACK',
        },
        text('portal_reference', 'Official portal reference', true),
        {
          ...text('state_registration_number', 'State Registration Number (SRN)'),
          hint: 'Issued by the DET portal when uploaded. Letters and numbers only.',
        },
        text('prn', 'PRN for SIDH verification'),
      ],
      validate: (values, options) => {
        const admission = options.admission_id?.find(item => Number(item.value) === Number(values.admission_id))?.source
        const status = values.portal_status
        const srn = String(values.state_registration_number || '').trim()
        const prn = String(values.prn || '').trim()
        const reference = String(values.portal_reference || '').trim()
        // The same transition matrix as AdmissionPortalPolicy::decide().
        const allowedFrom = {
          SENT_BACK: ['DET_UPLOADED', 'SENT_BACK'],
          DET_UPLOADED: ['NOT_TRACKED', 'SENT_BACK', 'DET_UPLOADED'],
          SIDH_VERIFIED: ['DET_UPLOADED', 'SENT_BACK', 'SIDH_VERIFIED'],
        }
        // An old admission was registered on DET / SIDH before it was entered here.
        const oldRecord = Number(admission?.old_record) === 1
        if (oldRecord) allowedFrom.SIDH_VERIFIED.push('NOT_TRACKED')
        let transitionError = ''
        if (admission && status) {
          const current = admission.portal_status || 'NOT_TRACKED'
          if (current === 'SIDH_VERIFIED' && status !== 'SIDH_VERIFIED') {
            transitionError = 'SIDH verification is final: its PRN is retained and the stage cannot leave SIDH_VERIFIED.'
          } else if (!(allowedFrom[status] || []).includes(current)) {
            transitionError = status === 'SENT_BACK'
              ? 'A return can be recorded only after the DET upload.'
              : status === 'SIDH_VERIFIED'
                ? 'Record the DET upload and SRN before SIDH verification.'
                : 'DET upload can follow local approval or a returned record, not SIDH verification.'
          }
        }
        const srnLocked = Boolean(admission?.state_registration_number && srn
          && srn.toUpperCase() !== String(admission.state_registration_number).toUpperCase())
        const prnLocked = Boolean(status === 'SIDH_VERIFIED' && admission?.prn && prn && prn !== String(admission.prn))
        return {
          portal_status:
            transitionError
              ? transitionError
              : ['DET_UPLOADED', 'SIDH_VERIFIED'].includes(status) && admission && !oldRecord && !Number(admission.has_email)
                ? 'Record the trainee’s email first: DET upload and SIDH registration need it.'
                : '',
          portal_return_stage:
            status === 'SENT_BACK' && !['DET', 'SIDH'].includes(values.portal_return_stage)
              ? 'Choose whether DET or SIDH sent the record back.'
              : '',
          portal_reference: reference.length > 191 ? 'Use 191 characters or fewer.' : '',
          prn: status === 'SIDH_VERIFIED' && !prn
            ? 'Enter the official PRN.'
            : prn.length > 30
              ? 'Use 30 characters or fewer.'
              : prnLocked ? 'The recorded PRN is retained. Resolve discrepancies through the official SIDH process.' : '',
          state_registration_number:
            srn && !/^[A-Za-z0-9]{1,30}$/.test(srn)
              ? 'Use letters and numbers only, up to 30 characters.'
              : srnLocked
                ? 'The recorded State Registration Number is retained. Resolve discrepancies through the state portal.'
                : ['DET_UPLOADED', 'SIDH_VERIFIED'].includes(status) && !srn && !admission?.state_registration_number
                  ? 'Enter the SRN issued by the DET portal.'
                  : '',
        }
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${values.admission_id}/portal-status`,
      toPayload: ({ portal_status, portal_return_stage, portal_reference, prn, state_registration_number }) => ({
        portal_status,
        portal_reference,
        ...(portal_status === 'SENT_BACK' ? { portal_return_stage } : {}),
        ...(portal_status === 'SIDH_VERIFIED' ? { prn } : {}),
        ...(String(state_registration_number || '').trim()
          ? { state_registration_number: String(state_registration_number).trim().toUpperCase() }
          : {}),
      }),
    },
    {
      id: 'verification',
      menuHidden: !can('admission.review'),
      serverPaging: true,
      actsOnRecord: true,
      emptyTitle: 'Nothing to review',
      emptyHint: 'No application is waiting for review.',
      createLabel: 'Review admission',
      formTitle: 'Review admission',
      writePermission: 'admission.review',
      label: 'Admission review',
      title: 'Admission review',
      description: 'Approval records the institute decision and creates one provisional enrollment holding a seat. SIDH verification with the official PRN is still required to confirm it.',
      endpoint: reviewEndpoint,
      columns: [
        'application_number',
        'full_name',
        'batch_code',
        'admitted_on',
        'admission_status',
        'portal_status',
        'prn',
        'decision_note',
      ],
      rowActions: registerActions,
      validate: (values, options) => {
        const row = options.admission_id?.find(item => item.value === values.admission_id)?.source
        const verified = row?.portal_status === 'SIDH_VERIFIED'
        const note = String(values.decision_note || '').trim()
        return {
          admission_status:
            row?.admission_status === 'CORRECTION_REQUIRED' &&
            !['WITHDRAWN', 'CANCELLED'].includes(values.admission_status) &&
            !(verified && values.admission_status === 'APPROVED')
              ? 'Resubmit the returned application before making this decision.'
              : values.admission_status === 'CORRECTION_REQUIRED' && row && !editableAdmission(row)
                ? 'Resolve this correction through Bihar DET or SIDH.'
                : '',
          eligibility_verified:
            values.admission_status === 'APPROVED' &&
            values.eligibility_check_needed === 'Yes' &&
            values.eligibility_verified !== 'Yes'
              ? 'Check the vocational or equivalent qualification against the certificate, then choose Yes.'
              : '',
          admission_undertaking:
            values.admission_status === 'APPROVED' && values.undertaking_needed === 'Yes' && values.admission_undertaking !== 'Yes'
              ? 'Get the undertaking signed, then choose Yes.'
              : '',
          decision_note:
            note.length > 500
              ? 'Use 500 characters or fewer.'
              : values.admission_status && values.admission_status !== 'APPROVED' && !note
              ? values.admission_status === 'CORRECTION_REQUIRED'
                ? 'Describe the correction required.'
                : 'Give the reason for this decision.'
              : '',
        }
      },
      deriveValues: (values, references) => {
        const row = references.admission_id?.find(item => item.value === values.admission_id)?.source
        const target = String(values.admission_id || '')
        const checks = {
          eligibility_check_needed: Number(row?.eligibility_needs_verification) ? 'Yes' : '',
          undertaking_needed: row && !Number(row.admission_undertaking) ? 'Yes' : '',
        }
        // A decision and its note belong to the application they were typed for. When the reviewer picks a
        // different application, clear them instead of carrying one applicant's answer on to the next.
        // The Approve / Return / Reject buttons open the form with their decision: keep it on the first run.
        if (values.review_target === undefined && target) {
          return { review_target: target, ...checks }
        }
        if (values.review_target !== target) {
          return {
            review_target: target,
            admission_status: '',
            eligibility_verified: '',
            admission_undertaking: '',
            decision_note: '',
            ...checks,
          }
        }
        return checks
      },
      submitEndpoint: (values, id) => `/api/institutes/${id}/admissions/${Number(values.admission_id)}/decision`,
      toPayload: ({ admission_status, decision_note, eligibility_verified, admission_undertaking }) => ({
        decision: admission_status,
        ...(decision_note ? { decision_note } : {}),
        ...(admission_status === 'APPROVED' && eligibility_verified
          ? { eligibility_verified: eligibility_verified === 'Yes' }
          : {}),
        ...(admission_status === 'APPROVED' && admission_undertaking === 'Yes' ? { admission_undertaking: true } : {}),
      }),
      fields: [
        field('admission_id', 'Admission to review', 'select', true, [], 'Choose the application to review', false, {
          serverSearch: true,
          serverQuery: 'admission_status=PENDING,CORRECTION_REQUIRED',
          endpoint: admissionEndpoint,
          filter: row => ['PENDING', 'CORRECTION_REQUIRED'].includes(row.admission_status),
          label: row =>
            `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.admission_status)}`,
        }),
        select('admission_status', 'Decision', ['CORRECTION_REQUIRED', 'APPROVED', 'REJECTED', 'WITHDRAWN', 'CANCELLED']),
        {
          ...select(
            'eligibility_verified',
            'Vocational / equivalent qualification checked against the certificate',
            yesNoOptions,
            false
          ),
          hidden: values => !(values.admission_status === 'APPROVED' && values.eligibility_check_needed === 'Yes'),
        },
        {
          ...select('admission_undertaking', 'Admission undertaking signed by the trainee', yesNoOptions, false),
          required: true,
          hint: 'It says that the trainee has no active admission in another CTS course. DGT asks the ITI to obtain it at the time of admission (CTS calendar 2026, para 6.2).',
          hidden: values => !(values.admission_status === 'APPROVED' && values.undertaking_needed === 'Yes'),
        },
        { ...field('decision_note', 'Decision note', 'textarea'), maxlength: 500 },
      ],
    },
    {
      id: 'enrollment',
      serverPaging: true,
      columns: [
        'full_name',
        'status',
        'prn',
        'batch_code',
        'trade_name',
        'shift_name',
        'portal_status',
        'fee_account_status',
        'state_registration_number',
        'portal_return_stage',
        'confirmed_at',
        'confirmed_by_username',
      ],
      columnLabels: { fee_account_status: 'Fee account', confirmed_by_username: 'Confirmed by' },
      cellValue: (row, column) =>
        column === 'fee_account_status'
          ? { OPEN: 'Open', CLOSED: 'Closed', PENDING_STRUCTURE: 'Pending: fee structure required' }[
              row.fee_account_status
            ] || row.fee_account_status
          : row[column],
      label: 'Enrollments',
      title: 'Provisional and confirmed enrollments',
      emptyHint: 'An enrollment is created when an admission is approved.',
      description: 'Institute approval creates a provisional enrollment. Recording SIDH verification and its official PRN changes it to confirmed active; only confirmed trainees may take exams or complete the course.',
      endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
      readOnly: true,
      rowActions: [
        {
          label: 'Fee account',
          when: row => can('fees.view') && Boolean(row.fee_account_id),
          detailsEndpoint: (row, id) => `/api/institutes/${id}/enrollments/${row.id}/fee-account`,
        },
        {
          label: 'Complete or end',
          icon: 'pi pi-flag',
          permission: 'admission.review',
          section: 'enrollmentStatus',
          when: row => ['PROVISIONAL', 'ACTIVE'].includes(row.status),
          openForm: row => ({ enrollment_id: row.id }),
        },
      ],
      fields: [],
    },
    {
      id: 'enrollmentStatus',
      menuHidden: true,
      serverPaging: true,
      createLabel: 'Update enrollment status',
      formTitle: 'Update enrollment status',
      writePermission: 'admission.review',
      label: 'Enrollment status',
      title: 'Complete or end enrollment',
      description: 'A provisional enrollment may be withdrawn or cancelled. Its seat is freed while admissions of the batch are open; after the closing date it stays occupied. Completion needs SIDH-confirmed active status and passing results for every Course Year.',
      endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
      submitEndpoint: (values, id) => `/api/institutes/${id}/enrollments/${Number(values.enrollment_id)}/status`,
      toPayload: ({ enrollment_id, reason, status }) => ({ status, ended_reason: reason }),
      validate: (values, options) => {
        const row = options.enrollment_id?.find(item => Number(item.value) === Number(values.enrollment_id))?.source
        return {
          status:
            values.status === 'COMPLETED' && row?.status === 'PROVISIONAL'
              ? 'SIDH verification and the official PRN are required before this provisional enrollment can be completed.'
              : '',
        }
      },
      fields: [
        field('enrollment_id', 'Provisional or active enrollment', 'select', true, [], 'Choose the enrollment to update', false, {
          serverSearch: true,
          serverQuery: 'status=PROVISIONAL,ACTIVE',
          endpoint: id => (id ? `/api/institutes/${id}/enrollments` : null),
          filter: row => ['PROVISIONAL', 'ACTIVE'].includes(row.status),
          label: row => `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.batch_code} · ${codeLabel(row.status)}`,
        }),
        {
          ...select('status', 'Final status', ['COMPLETED', 'WITHDRAWN', 'CANCELLED']),
          // Fee dues are not a DGT condition for completion or the NTC, so they only warn here.
          hint: (values, options) => {
            const row = options.enrollment_id?.find(item => Number(item.value) === Number(values.enrollment_id))?.source
            return values.status === 'COMPLETED' && Number(row?.fee_balance) > 0
              ? `Fee balance ${rupee(row.fee_balance)} is still due. Completion is not blocked; collect it under Fees.`
              : ''
          },
        },
        field('reason', 'Reason', 'textarea', true),
      ],
    },
  ],
}
</script>

<template>
  <RecordDraft :definition="definition" />
  <Message v-if="actionNotice" id="admission-action-notice" tabindex="-1" severity="error" class="error-notice mt-3" :closable="false" role="alert">{{ actionNotice }}</Message>

  <Dialog v-model:visible="studentLoginDialog" :header="studentLoginResend ? 'Send activation link again' : 'Create student login'">
    <form v-if="!studentLoginCreated" id="student-login-form" class="flex flex-column gap-3" @submit.prevent="createStudentLogin">
      <p v-if="studentLoginResend" class="mt-0 text-color-secondary">This trainee has a login that was never activated. A new link, valid for 24 hours, is emailed to the registered email address; the earlier link stops working. The username does not change.</p>
      <p v-else class="mt-0 text-color-secondary">An activation link is emailed to the trainee's registered email address. The student login becomes active only after the trainee opens the link and sets a password.</p>
      <div class="flex flex-column gap-2">
        <label for="student-login-application">Application number</label>
        <InputText id="student-login-application" :model-value="studentLoginForm.application_number" readonly />
      </div>
      <div class="flex flex-column gap-2">
        <label for="student-login-email">Trainee email</label>
        <InputText id="student-login-email" :model-value="studentLoginForm.email" readonly />
        <small v-if="!studentLoginForm.email" class="text-red-600">No email is recorded for this trainee. Add the trainee email to the application before sending the activation link.</small>
      </div>
      <div v-if="!studentLoginResend" class="flex flex-column gap-2">
        <label for="student-login-username">Username</label>
        <InputText id="student-login-username" v-model="studentLoginForm.username" autocomplete="off" required minlength="3" maxlength="50" pattern="[A-Za-z0-9][A-Za-z0-9_]{2,49}" />
        <small class="text-color-secondary">Suggested from the application number; 3–50 letters, numbers or underscore.</small>
      </div>
      <Message v-if="studentLoginError" severity="error" class="error-notice" :closable="false" role="alert">{{ studentLoginError }}</Message>
    </form>
    <div v-else class="flex flex-column gap-3">
      <Message severity="success" :closable="false" role="status">The activation link is being emailed to {{ studentLoginForm.email }} and works for 24 hours. The student login becomes active only after the trainee opens the link and sets a password. If it does not arrive or expires, use Send activation link again.</Message>
    </div>
    <template #footer>
      <Button v-if="studentLoginCreated" label="Done" severity="secondary" @click="studentLoginDialog = false" />
      <template v-else>
        <Button label="Cancel" severity="secondary" type="button" @click="studentLoginDialog = false" />
        <Button :label="studentLoginResend ? 'Send link' : 'Create login'" :icon="studentLoginResend ? 'pi pi-envelope' : 'pi pi-user-plus'" type="submit" form="student-login-form" :loading="studentLoginSaving" :disabled="!studentLoginForm.email || studentLoginSaving" />
      </template>
    </template>
  </Dialog>

  <Dialog v-model:visible="infoVisible" :header="infoTitle" size="medium" @hide="hideInfo">
    <LoadingState v-if="infoLoading" />
    <template v-else-if="infoError">
      <Message severity="error" class="error-notice" :closable="false" role="alert">{{ infoError }}</Message>
      <Button label="Retry" icon="pi pi-refresh" type="button" severity="secondary" size="small" @click="retryInfo" />
    </template>
    <p v-else class="m-0" style="white-space: pre-line;">{{ infoText }}</p>
  </Dialog>
</template>
