<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { formatIst, isoDate, pickerDate, rupee } from '../lib/datetime'
import { missingPermission } from '../lib/permissions'
import { focusLostToError } from '../lib/focus'
import { codeLabel, statusSeverity } from '../lib/labels'
import SectionTabs from '../components/SectionTabs.vue'

const manageReason = computed(() => can('examination.manage') ? undefined : missingPermission('examination.manage'))
const activeTab = ref('attempts')
// A phone cannot show all ten register columns: keep the trainee, paper, result and action together so each paper row is distinct.
const compact = ref(false)
let compactQuery
function syncCompact(event) { compact.value = event.matches }
onMounted(() => {
  compactQuery = window.matchMedia('(max-width: 767px)')
  syncCompact(compactQuery)
  compactQuery.addEventListener('change', syncCompact)
})
// Trainees offered in the form's picker: the first matches of what is typed, searched on the server.
const enrollments = ref([])
const enrollmentsLoading = ref(false)
// How many enrollments the institute has, for the notice when nobody can take an exam yet.
const enrollmentCounts = ref(null)
const filterBatchCode = ref('')
const attempts = ref([])
const certificates = ref([])
// The server sends one page of each register and searches every record, not only the page shown.
const PAGE_SIZE = 25
const search = ref('')
const paging = reactive({ attempts: { first: 0, total: 0 }, certificates: { first: 0, total: 0 } })
// Escape closes the form unless an open dropdown or date panel should close first.
function escapeDialog(close) { if (!document.querySelector(".p-select-overlay, .p-datepicker-panel")) close() }
const loading = ref(false)
const registerError = ref('')
const enrollmentsFailed = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const dialogVisible = ref(false)
const dialogMode = ref('attempt')
const draftEditing = ref(false)
const correctionDialogVisible = ref(false)
const correctionSaving = ref(false)
// The exam row whose correction details are loading; the row button stays busy and ignores repeat clicks.
const correctionOpeningId = ref(null)
// The field named by the dialog's last client-side error, so its control is marked invalid and described by the message.
const invalidFieldId = ref('')
const resultReadOnly = ref(false)
const correctionHistory = ref([])
const correctionSubjects = ref([])
const correctionForm = reactive({ enrollment_id: '', attempt_id: '', subject_result_id: '', subject_name: '', result_status: 'PASS', maximum_marks: null, marks_obtained: null, result_declared_on: '', reason: '' })
// Cancel, X or Escape asks before it throws away what was filled in. The form as it was before the first click or key is
// kept, so values loaded by the form itself do not count as filled in.
const discardVisible = ref(false)
let discarding = null
let baseline = null
let discardAskedAt = 0
const openForm = () => correctionDialogVisible.value ? { visible: correctionDialogVisible, values: correctionForm } : { visible: dialogVisible, values: form }
function markBaseline() { baseline ??= JSON.stringify(openForm().values) }
watch([dialogVisible, correctionDialogVisible], () => { baseline = null })
watch(discardVisible, () => { discardAskedAt = Date.now() })
function requestClose() {
  // The Escape that closes the question also reaches the form behind it.
  if (discardVisible.value || Date.now() - discardAskedAt < 300) return
  const { visible, values } = openForm()
  // After this key press, or the Escape that asks would also close the question.
  if (baseline !== null && JSON.stringify(values) !== baseline) setTimeout(() => { discardVisible.value = true })
  else visible.value = false
}
// The form closes after the question has gone, so the focus goes back in order.
function afterDiscardQuestion() {
  if (discarding) discarding.value = false
  discarding = null
}
const certificateHistory = ref([])
const form = reactive({ enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', attendance_percentage: null, attendance_relaxation_reason: '', subjects: [] })
// Attendance relaxation below 80% is a Principal-only decision.
const isPrincipal = computed(() => session.role === 'PRINCIPAL')
// CTS assessment subjects (DGT curriculum): Trade Practical and Formative Assessment pass at 60%, the others at 33%.
const ctsSubjects = ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills', 'Workshop Calculation and Science', 'Engineering Drawing']
// A main attempt starts with the four results DGT declares. Workshop Calculation and Science and Engineering Drawing are
// part of the Trade Theory paper; they stay in the list for admission years that had them as separate papers.
const mainPapers = ctsSubjects.slice(0, 4)

const route = useRoute()
const router = useRouter()
watch(() => route.query.tab, value => {
  activeTab.value = value === 'certificates' ? 'certificates' : 'attempts'
  dialogVisible.value = false
}, { immediate: true })
// The academic report opens this screen for one batch. Filter both registers by that batch as well as by search.
const batchFilter = computed(() => {
  const value = Number(route.query.batch_id)
  return Number.isInteger(value) && value > 0 ? value : null
})
const filteredBatchCode = computed(() => [...attempts.value, ...certificates.value]
  .find(row => Number(row.batch_id) === batchFilter.value)?.batch_code || filterBatchCode.value)
const recordCount = computed(() => {
  const total = paging[activeTab.value].total
  return search.value.trim() || batchFilter.value ? `${total} matching records` : `${total} records`
})
function clearBatchFilter() {
  const query = { ...route.query }
  delete query.batch_id
  router.replace({ query })
}
const base = computed(() => !route.path.startsWith('/ui') && session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}` : null)
const courseYearOptions = computed(() => {
  const selected = enrollments.value.find(item => Number(item.id) === Number(form.enrollment_id))
  return selected && Number(selected.duration_months) > 12 ? [1, 2] : [1]
})
const aggregateResult = computed(() => {
  const statuses = form.subjects.map(item => item.result_status)
  if (!statuses.length || statuses.some(status => !status)) return ''
  if (statuses.includes('FAIL')) return 'FAIL'
  if (statuses.includes('ABSENT')) return 'ABSENT'
  return 'PASS'
})

const correctionOverall = computed(() => {
  const statuses = correctionSubjects.value.map(item => Number(item.id) === Number(correctionForm.subject_result_id) ? correctionForm.result_status : item.result_status)
  if (!statuses.length || statuses.includes('PENDING')) return 'PENDING'
  if (statuses.includes('FAIL')) return 'FAIL'
  if (statuses.includes('ABSENT')) return 'ABSENT'
  return 'PASS'
})

let registerVersion = 0
async function loadRegister(first = 0) {
  if (!base.value) return
  const version = ++registerVersion
  const tab = activeTab.value
  const params = new URLSearchParams({ limit: PAGE_SIZE, offset: first })
  if (search.value.trim()) params.set('q', search.value.trim())
  if (batchFilter.value) params.set('batch_id', batchFilter.value)
  registerError.value = ''
  loading.value = true
  try {
    const page = await apiGet(`${base.value}/${tab === 'attempts' ? 'exam-records' : 'certificate-records'}?${params}`)
    if (version !== registerVersion) return
    if (tab === 'attempts') attempts.value = page.data || []
    else certificates.value = page.data || []
    paging[tab] = { first, total: Number(page.total) || 0 }
  } catch (cause) {
    if (version === registerVersion) registerError.value = cause.message
  } finally {
    if (version === registerVersion) loading.value = false
  }
}
async function loadEnrollmentCounts() {
  if (!base.value || !can('examination.view')) return
  const path = base.value
  const count = async status => Number((await apiGet(`${path}/enrollments?limit=1&status=${status}`)).total) || 0
  try {
    const confirmed = await count('ACTIVE,COMPLETED')
    const counts = { confirmed, provisional: confirmed ? 0 : await count('PROVISIONAL') }
    if (path === base.value) enrollmentCounts.value = counts
  } catch (cause) {
    if (path === base.value) error.value = cause.message
  }
}
// A batch without any result yet is not in the registers, so its code comes from one of its trainees.
async function loadFilterBatchCode() {
  const batchId = batchFilter.value
  filterBatchCode.value = ''
  if (!base.value || !batchId || !can('examination.view')) return
  try {
    const page = await apiGet(`${base.value}/enrollments?limit=1&batch_id=${batchId}`)
    if (batchId === batchFilter.value) filterBatchCode.value = page.data?.[0]?.batch_code || ''
  } catch { /* The notice then shows without the code. */ }
}
const PICKER_LIMIT = 20
let pickerVersion = 0
let pickerTimer
async function searchEnrollments(query = '') {
  if (!base.value) return
  clearTimeout(pickerTimer)
  const version = ++pickerVersion
  enrollmentsFailed.value = false
  enrollmentsLoading.value = true
  try {
    const params = new URLSearchParams({ limit: PICKER_LIMIT, status: dialogMode.value === 'attempt' ? 'ACTIVE' : 'ACTIVE,COMPLETED', q: query.trim() })
    const found = ((await apiGet(`${base.value}/enrollments?${params}`)).data || [])
      .map(row => ({ ...row, label: enrollmentLabel(row), searchText: [row.mobile_number, row.prn, row.state_registration_number].filter(Boolean).join(' ') }))
    if (version !== pickerVersion) return
    // The chosen trainee stays in the list, so the field always shows it.
    const chosen = enrollments.value.find(row => Number(row.id) === Number(form.enrollment_id))
    enrollments.value = chosen && !found.some(row => row.id === chosen.id) ? [chosen, ...found] : found
  } catch (cause) {
    if (version !== pickerVersion) return
    enrollmentsFailed.value = true
    error.value = cause.message
  } finally {
    if (version === pickerVersion) enrollmentsLoading.value = false
  }
}
function searchEnrollmentsSoon(query) {
  clearTimeout(pickerTimer)
  enrollmentsLoading.value = true
  pickerTimer = setTimeout(() => searchEnrollments(query), 250)
}
// Each form starts with its own list; an existing record is looked up by its application number.
function resetPicker(record = null) {
  enrollments.value = []
  searchEnrollments(record?.application_number || '')
}
// What the trainee list says when it has nothing to choose from.
const noEnrollment = computed(() => enrollmentsFailed.value ? 'The trainees could not be loaded. Type again to retry.'
  : enrollmentsLoading.value ? 'Loading…'
    : enrollmentCounts.value && !enrollmentCounts.value.confirmed ? 'No trainee with a confirmed enrollment yet' : 'No matching trainee found')
async function loadAll() {
  error.value = ''
  await Promise.all([loadEnrollmentCounts(), loadRegister(paging[activeTab.value].first)])
}
let searchTimer
function searchRegister() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => loadRegister(), 300)
}
onBeforeUnmount(() => { clearTimeout(searchTimer); clearTimeout(pickerTimer); compactQuery?.removeEventListener('change', syncCompact) })
watch(() => session.activeInstitute?.id, () => {
  enrollments.value = []
  enrollmentCounts.value = null
  Object.assign(paging, { attempts: { first: 0, total: 0 }, certificates: { first: 0, total: 0 } })
  loadAll()
}, { immediate: true })
watch([() => session.activeInstitute?.id, batchFilter], loadFilterBatchCode, { immediate: true })
watch([activeTab, batchFilter], ([tab], [previousTab]) => {
  clearTimeout(searchTimer)
  if (tab !== previousTab) search.value = ''
  loadRegister()
})
watch(() => form.enrollment_id, () => {
  if (!courseYearOptions.value.includes(Number(form.course_year))) form.course_year = 1
})
// After a failed or absent attempt, the next attempt is supplementary and may contain only the papers that were
// failed or absent (the API refuses any other paper); otherwise start from the main-attempt papers.
const examHistory = ref({ enrollmentId: null, attempts: [], subjects: [] })
const supplementaryPapers = computed(() => {
  if (examHistory.value.enrollmentId !== Number(form.enrollment_id)) return []
  const last = examHistory.value.attempts.filter(item => Number(item.course_year) === Number(form.course_year))
    .reduce((top, item) => Number(item.attempt_number) > Number(top?.attempt_number || 0) ? item : top, null)
  return examHistory.value.subjects
    .filter(item => last && Number(item.exam_attempt_id) === Number(last.id) && ['FAIL', 'ABSENT'].includes(item.result_status))
    .map(item => item.subject_name)
})
// DGT examines each course year on its own, so a Year 2 result is accepted before Year 1 is passed; the NTC needs both.
const firstYearPending = computed(() => Number(form.course_year) === 2
  && examHistory.value.enrollmentId === Number(form.enrollment_id)
  && !examHistory.value.attempts.some(item => Number(item.course_year) === 1 && item.result_status === 'PASS'))
let historyVersion = 0
watch(() => [form.enrollment_id, form.course_year], async () => {
  const version = ++historyVersion
  if (dialogMode.value !== 'attempt' || !form.enrollment_id) return
  // Cleared first: papers of the trainee chosen before must not stay when the history is slow or cannot be loaded.
  form.subjects = []
  const enrollmentId = Number(form.enrollment_id)
  if (examHistory.value.enrollmentId !== enrollmentId) {
    try {
      const data = await apiGet(`${base.value}/enrollments/${enrollmentId}/exams`)
      if (version !== historyVersion) return
      examHistory.value = { enrollmentId, attempts: data.attempts || [], subjects: data.subjects || [] }
    } catch (cause) {
      if (version === historyVersion) error.value = cause.message
      return
    }
  }
  for (const name of supplementaryPapers.value.length ? supplementaryPapers.value : mainPapers) addSubject(name)
})

function correctionLocked(row) {
  return !can('examination.correct') || !['ACTIVE', 'COMPLETED'].includes(row.enrollment_status)
    || Boolean(Number(row.certificate_issued)) || !Number(row.is_latest_attempt)
}
function eligibility(record) {
  if (record.issue_status === 'ISSUED') return 'Issued'
  if (!['ACTIVE', 'COMPLETED'].includes(record.enrollment_status)) return 'Enrollment inactive'
  if (Number(record.passed_years) < Number(record.required_years)) return 'Passing result required'
  return record.enrollment_status === 'COMPLETED' ? 'Eligible' : 'Complete enrollment first'
}
function enrollmentLabel(row) { return `${row.application_number || '#' + row.id} · ${row.full_name} · ${row.trade_name} · ${row.batch_code}` }
// The date pickers show DD/MM/YYYY like the admission form; the API takes YYYY-MM-DD.
// Fee dues do not block the certificate (not a DGT condition); the issue dialog only warns.
const feeDue = computed(() => {
  const selected = enrollments.value.find(item => Number(item.id) === Number(form.enrollment_id))
  return Number(selected?.fee_balance) > 0 ? `Fee balance ${rupee(selected.fee_balance)} is still due. Recording the certificate is not blocked; collect it under Fees.` : ''
})
function addSubject(name = '') { form.subjects.push({ subject_name: name, maximum_marks: null, marks_obtained: null, result_status: '' }) }
function openAttempt() {
  Object.assign(form, { enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', attendance_percentage: null, attendance_relaxation_reason: '', subjects: [] })
  for (const name of mainPapers) addSubject(name)
  examHistory.value = { enrollmentId: null, attempts: [], subjects: [] }
  dialogMode.value = 'attempt'
  error.value = ''
  invalidFieldId.value = ''
  resetPicker()
  dialogVisible.value = true
}
function openCertificate() {
  Object.assign(form, { enrollment_id: '', remarks: '', certificate_number: '', issued_on: '' })
  dialogMode.value = 'certificate'
  draftEditing.value = false
  error.value = ''
  invalidFieldId.value = ''
  resetPicker()
  dialogVisible.value = true
}
async function openCorrection(row) {
  if (correctionOpeningId.value !== null) return
  correctionOpeningId.value = row.id
  error.value = ''
  invalidFieldId.value = ''
  try {
    const data = await apiGet(`${base.value}/enrollments/${row.enrollment_id}/exams`)
    const attempt = (data.attempts || []).find(item => Number(item.id) === Number(row.id))
    const subject = (data.subjects || []).find(item => Number(item.id) === Number(row.subject_result_id))
    if (!attempt || !subject) throw new Error('Exam result was not found. Refresh and try again.')
    Object.assign(correctionForm, {
      enrollment_id: row.enrollment_id, attempt_id: row.id, subject_result_id: subject.id,
      subject_name: subject.subject_name, result_status: subject.result_status,
      maximum_marks: subject.maximum_marks === null ? null : Number(subject.maximum_marks),
      marks_obtained: subject.marks_obtained === null ? null : Number(subject.marks_obtained),
      result_declared_on: attempt.result_declared_on || '', reason: '',
    })
    correctionSubjects.value = (data.subjects || []).filter(item => Number(item.exam_attempt_id) === Number(row.id))
    correctionHistory.value = (data.corrections || []).filter(item => Number(item.exam_attempt_id) === Number(row.id))
    resultReadOnly.value = correctionLocked(row)
    correctionDialogVisible.value = true
  } catch (cause) {
    error.value = cause.message
  } finally {
    correctionOpeningId.value = null
    focusLostToError()
  }
}
function snapshotText(value) {
  try { return JSON.stringify(typeof value === 'string' ? JSON.parse(value) : value, null, 2) }
  catch { return String(value || '') }
}
async function submitCorrection() {
  if (resultReadOnly.value) return
  invalidFieldId.value = ''
  if (!correctionForm.reason.trim()) {
    error.value = 'Enter the reason for correcting this result.'
    invalidFieldId.value = 'correction-reason'
    await focusDialogError()
    return
  }
  if (!correctionForm.result_declared_on) {
    error.value = 'Add the result declaration date.'
    invalidFieldId.value = 'correction-date'
    await focusDialogError()
    return
  }
  error.value = ''
  correctionSaving.value = true
  try {
    const path = `${base.value}/enrollments/${correctionForm.enrollment_id}/exams/${correctionForm.attempt_id}/subjects/${correctionForm.subject_result_id}/correction`
    await apiMutate(path, {
      reason: correctionForm.reason.trim(),
      result_status: correctionForm.result_status,
      maximum_marks: correctionForm.maximum_marks === '' ? null : correctionForm.maximum_marks,
      marks_obtained: correctionForm.result_status === 'ABSENT' || correctionForm.marks_obtained === '' ? null : correctionForm.marks_obtained,
      result_declared_on: correctionForm.result_declared_on || null,
    })
    correctionDialogVisible.value = false
    notice.value = 'Exam result corrected. Previous and new values were retained in history.'
    await loadAll()
  } catch (cause) {
    error.value = cause.message
    const fieldIds = {
      result_status: 'correction-status', maximum_marks: 'correction-maximum', marks_obtained: 'correction-marks',
      result_declared_on: 'correction-date', reason: 'correction-reason',
    }
    invalidFieldId.value = fieldIds[Object.keys(cause.validationErrors || {}).find(name => fieldIds[name])] || ''
    if (invalidFieldId.value) await focusDialogError()
  } finally {
    correctionSaving.value = false
    focusLostToError()
  }
}

function openDraft(certificate) {
  openIssue(certificate)
  draftEditing.value = true
  dialogMode.value = 'certificate'
}
function openIssue(certificate) {
  Object.assign(form, { enrollment_id: certificate.enrollment_id, certificate_number: certificate.draft_certificate_number || '', issued_on: certificate.draft_issued_on || '', remarks: certificate.remarks || '' })
  dialogMode.value = 'issue'
  error.value = ''
  invalidFieldId.value = ''
  resetPicker(certificate)
  dialogVisible.value = true
}
// Issued details stay on record: the Principal can correct them with a reason, everyone else sees the history.
async function openIssued(certificate) {
  error.value = ''
  try {
    certificateHistory.value = (await apiGet(`${base.value}/enrollments/${certificate.enrollment_id}/certificate/corrections`)).data || []
  } catch (cause) {
    error.value = cause.message
    return
  }
  Object.assign(form, { enrollment_id: certificate.enrollment_id, certificate_number: certificate.certificate_number || '', issued_on: certificate.issued_on || '', remarks: certificate.remarks || '', reason: '' })
  dialogMode.value = 'issued'
  invalidFieldId.value = ''
  resetPicker(certificate)
  dialogVisible.value = true
}
const officialDetails = computed(() => ['issue', 'issued'].includes(dialogMode.value))
const issuedReadOnly = computed(() => dialogMode.value === 'issued' && !can('certificate.issue'))
const dialogHeader = computed(() => ({
  attempt: 'Record exam attempt',
  certificate: draftEditing.value ? 'Edit draft details' : 'Add certificate record',
  issue: 'Record official issue details',
  issued: issuedReadOnly.value ? 'Issued certificate' : 'Correct issued details',
}[dialogMode.value]))
const saveLabel = computed(() => ({ attempt: 'Save attempt', certificate: 'Save draft', issue: 'Record issue details', issued: 'Save correction' }[dialogMode.value]))

function certificateDetails(values) {
  const issuedOn = String(values.issued_on || '').split('-').reverse().join('/')
  return [values.certificate_number, issuedOn, values.remarks].filter(Boolean).join(' · ')
}

// [the control id to mark invalid, the message for the dialog's error alert]
function attemptProblem() {
  if (!form.enrollment_id) return ['exam-enrollment', 'Choose an enrollment.']
  if (!form.exam_date) return ['exam-date', 'Enter the AITT exam date.']
  if (!form.subjects.length) return ['', 'Choose a subject for every row.']
  const emptySubject = form.subjects.findIndex(item => !item.subject_name.trim())
  if (emptySubject >= 0) return [`subject-${emptySubject}`, 'Choose a subject for every row.']
  if (form.attendance_percentage != null && (Number(form.attendance_percentage) < 0 || Number(form.attendance_percentage) > 100)) return ['exam-attendance', 'Attendance must be between 0 and 100%.']
  for (let index = 0; index < form.subjects.length; index++) {
    const subject = form.subjects[index]
    if (subject.maximum_marks != null && Number(subject.maximum_marks) < 0) return [`max-${index}`, 'Maximum marks cannot be negative.']
    if (subject.marks_obtained != null && Number(subject.marks_obtained) < 0) return [`marks-${index}`, 'Obtained marks cannot be negative.']
    if (subject.maximum_marks != null && subject.result_status !== 'ABSENT' && subject.marks_obtained != null && Number(subject.marks_obtained) > Number(subject.maximum_marks)) return [`marks-${index}`, 'Obtained marks cannot exceed maximum marks.']
  }
  const missingResult = form.subjects.findIndex(item => !item.result_status)
  if (missingResult >= 0) return [`result-${missingResult}`, 'Choose the declared result (PASS, FAIL or ABSENT) for every subject.']
  if (!form.result_declared_on) return ['result-date', 'Add the result declaration date.']
  return ['', '']
}
// Which dialog's error message describes a field in the form that is currently open.
const dialogErrorId = computed(() => error.value
  ? (correctionDialogVisible.value ? 'exam-correction-error' : (dialogVisible.value ? 'exam-dialog-error' : ''))
  : '')
const invalid = id => invalidFieldId.value === id || undefined
const errorFor = id => invalidFieldId.value === id && dialogErrorId.value ? dialogErrorId.value : undefined
async function focusDialogError() {
  await nextTick()
  const message = document.getElementById(dialogErrorId.value)
  if (!message) return
  message.focus({ preventScroll: true })
  message.scrollIntoView({ block: 'center' })
}
async function submit() {
  error.value = ''
  invalidFieldId.value = ''
  if (!base.value || issuedReadOnly.value) return
  if (dialogMode.value === 'attempt') {
    const [field, message] = attemptProblem()
    error.value = message
    invalidFieldId.value = field
    if (error.value) { await focusDialogError(); return }
  }
  if (dialogMode.value !== 'attempt' && !form.enrollment_id) {
    error.value = 'Choose an enrollment.'
    invalidFieldId.value = 'certificate-enrollment'
    await focusDialogError()
    return
  }
  if (officialDetails.value && (!form.certificate_number.trim() || !form.issued_on)) {
    error.value = 'Enter the certificate number and issue date.'
    invalidFieldId.value = !form.certificate_number.trim() ? 'certificate-number' : 'issued-on'
    await focusDialogError()
    return
  }
  if (dialogMode.value === 'issued' && !form.reason.trim()) {
    error.value = 'Enter the reason for the correction.'
    invalidFieldId.value = 'certificate-reason'
    await focusDialogError()
    return
  }
  saving.value = true
  try {
    const enrollmentId = Number(form.enrollment_id)
    if (dialogMode.value === 'attempt') {
      const subjects = form.subjects.map(item => ({
        subject_name: item.subject_name.trim(),
        maximum_marks: item.maximum_marks ?? null,
        marks_obtained: item.result_status === 'ABSENT' ? null : item.marks_obtained ?? null,
        result_status: item.result_status,
      }))
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/exams`, {
        course_year: Number(form.course_year), exam_date: form.exam_date || null,
        result_status: aggregateResult.value, result_declared_on: form.result_declared_on || null,
        remarks: form.remarks || null, subjects,
        attendance_percentage: form.attendance_percentage ?? null,
        attendance_relaxation_reason: isPrincipal.value ? (form.attendance_relaxation_reason.trim() || null) : null,
      })
      notice.value = 'Exam attempt recorded. The server assigned its attempt number and type.'
      await router.replace({query:{...route.query,tab:'attempts'}})
    } else if (dialogMode.value === 'certificate') {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate`, { remarks: form.remarks || null, certificate_number: form.certificate_number.trim() || null, issued_on: form.issued_on || null })
      notice.value = 'Certificate draft saved as NOT_ISSUED.'
      await router.replace({query:{...route.query,tab:'certificates'}})
    } else if (dialogMode.value === 'issued') {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate/corrections`, {
        certificate_number: form.certificate_number.trim(), issued_on: form.issued_on,
        remarks: form.remarks || null, reason: form.reason.trim(),
      })
      notice.value = 'Issued certificate corrected. The previous details were kept in its history.'
    } else {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate/issue`, {
        certificate_number: form.certificate_number.trim(), issued_on: form.issued_on,
        remarks: form.remarks || null,
      })
      notice.value = 'Official certificate issue details recorded.'
      await router.replace({query:{...route.query,tab:'certificates'}})
    }
    dialogVisible.value = false
    await loadAll()
  } catch (cause) {
    error.value = cause.message
    // A server-side field error (for example marks below the pass threshold) names its control too.
    const fieldIds = {
      enrollment_id: dialogMode.value === 'attempt' ? 'exam-enrollment' : 'certificate-enrollment',
      course_year: 'course-year', exam_date: 'exam-date', attendance_percentage: 'exam-attendance',
      attendance_relaxation_reason: 'exam-relaxation', result_declared_on: 'result-date',
      certificate_number: 'certificate-number', issued_on: 'issued-on', reason: 'certificate-reason',
    }
    invalidFieldId.value = fieldIds[Object.keys(cause.validationErrors || {}).find(name => fieldIds[name])] || ''
    if (invalidFieldId.value) await focusDialogError()
  } finally {
    saving.value = false
    focusLostToError()
  }
}
</script>

<template>
  <div class="flex flex-column gap-3">
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">{{ activeTab === 'attempts' ? 'Exam' : 'Certificate' }}</h1>
        <p class="mt-1 mb-0 text-color-secondary">{{ activeTab === 'attempts' ? 'Record AITT subject outcomes and keep every supplementary attempt.' : 'Keep the CTS certificate register: draft details, then the official NTC number and issue date.' }}</p>
      </div>
      <div v-if="base" class="flex flex-wrap lg:flex-nowrap lg:flex-shrink-0 gap-2">
        <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadAll" />
        <span :title="manageReason">
          <Button v-if="activeTab === 'attempts'" :disabled="!can('examination.manage')" label="Record attempt" icon="pi pi-plus" @click="openAttempt" />
          <Button v-else :disabled="!can('examination.manage')" label="Add certificate record" icon="pi pi-plus" @click="openCertificate" />
        </span>
      </div>
    </div>

    <p class="visually-hidden" role="status" aria-live="polite">{{ correctionOpeningId !== null ? 'Opening result correction…' : '' }}</p>
    <Message v-if="base && enrollmentCounts && !registerError && !enrollmentCounts.confirmed" severity="info" :closable="false" role="status">
      <template v-if="enrollmentCounts.provisional">
        No confirmed trainees yet. Record SIDH verification and the PRN on the admission to confirm its provisional enrollment before recording exam results or certificates.
        <RouterLink v-if="can('admission.view')" to="/app/admissions?tab=application">Open admissions</RouterLink>
      </template>
      <template v-else>
        No enrolled trainees yet. Approve an admission to create an enrollment before recording exam results or certificates.
        <RouterLink v-if="can('admission.review')" to="/app/admissions?tab=verification">Open admission review</RouterLink>
      </template>
    </Message>
    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="error && error !== registerError && !dialogVisible" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>

    <SectionTabs :model-value="activeTab" label="Exams and certificates" :tabs="[{ id: 'attempts', label: 'Exam attempts' }, { id: 'certificates', label: 'CTS certificates' }]" @update:model-value="tab => router.replace({ query: { ...route.query, tab } })" />

    <Message v-if="batchFilter" severity="info" :closable="false" role="status">
      <span class="flex flex-wrap align-items-center gap-2">
        <span>Showing records of one batch{{ filteredBatchCode ? `: ${filteredBatchCode}` : '' }}.</span>
        <Button label="Clear batch filter" size="small" text type="button" @click="clearBatchFilter" />
      </span>
    </Message>

    <LoadError v-if="registerError" :message="registerError" @retry="loadAll" />

    <Card v-else-if="activeTab === 'attempts'">
      <template #title>
        <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
          <h2 class="m-0 text-xl font-medium">Attempt and paper results</h2>
          <InputText v-model="search" name="search" type="search" class="w-full md:w-20rem" aria-label="Search exam attempts" @input="searchRegister" placeholder="Search trainee, subject or result" />
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">The overall result is worked out from the subject results.</p>
        <DataTable class="attempts-table" :value="attempts" :loading="loading" lazy :first="paging.attempts.first" :total-records="paging.attempts.total" :rows="PAGE_SIZE" @page="event => loadRegister(event.first)">
          <Column v-if="compact" header="Trainee & attempt">
            <template #body="{ data }">
              <div class="font-semibold">{{ data.full_name }}</div>
              <div class="text-color-secondary text-xs white-space-nowrap">{{ data.application_number }}</div>
              <div class="text-color-secondary text-xs white-space-nowrap">Year {{ data.course_year }} · Attempt {{ data.attempt_number }}</div>
              <div class="text-color-secondary text-xs white-space-nowrap">{{ codeLabel(data.attempt_type) }} · {{ formatIst(data.result_declared_on) }}</div>
            </template>
          </Column>
          <Column v-if="compact" header="Paper & result">
            <template #body="{ data }">
              <div>{{ data.subject_name }}</div>
              <div class="flex flex-wrap gap-1 mt-1">
                <Tag :value="codeLabel(data.subject_result)" :severity="statusSeverity(data.subject_result)" />
                <Tag v-if="data.result_status !== data.subject_result" :value="`Overall ${codeLabel(data.result_status)}`" :severity="statusSeverity(data.result_status)" />
              </div>
            </template>
          </Column>
          <Column v-if="compact && can('examination.correct')" header="Actions">
            <template #body="{ data }">
              <Button v-if="can('examination.correct') && data.subject_result_id" :label="correctionLocked(data) ? 'View' : 'Correct'" :aria-label="correctionLocked(data) ? 'View result' : 'Correct result'" :icon="correctionLocked(data) ? 'pi pi-eye' : 'pi pi-pencil'" size="small" severity="secondary" :loading="correctionOpeningId === data.id" :disabled="correctionOpeningId !== null" :aria-busy="correctionOpeningId === data.id ? 'true' : undefined" @click="openCorrection(data)" />
            </template>
          </Column>
          <Column v-if="!compact" field="application_number" header="Application Number" />
          <Column v-if="!compact" field="full_name" header="Trainee" />
          <Column v-if="!compact" field="course_year" header="Course year" />
          <Column v-if="!compact" field="attempt_number" header="Attempt" />
          <Column v-if="!compact" field="attempt_type" header="Type" />
          <Column v-if="!compact" field="subject_name" header="Subject" />
          <Column v-if="!compact" field="subject_result" header="Subject result" />
          <Column v-if="!compact" field="result_status" header="Overall result" />
          <Column v-if="!compact" field="result_declared_on" header="Declared on" />
          <Column v-if="!compact && can('examination.correct')" header="Actions" frozen align-frozen="right">
            <template #body="{ data }">
              <Button v-if="can('examination.correct') && data.subject_result_id" :label="correctionLocked(data) ? 'View result' : 'Correct result'" :icon="correctionLocked(data) ? 'pi pi-eye' : 'pi pi-pencil'" size="small" severity="secondary" :loading="correctionOpeningId === data.id" :disabled="correctionOpeningId !== null" :aria-busy="correctionOpeningId === data.id ? 'true' : undefined" @click="openCorrection(data)" />
            </template>
          </Column>
          <template #empty>
            <div class="flex flex-column align-items-center gap-1 py-6 text-center">
              <i class="pi pi-inbox text-3xl text-color-secondary" aria-hidden="true"></i>
              <strong>{{ search.trim() ? 'No matching exam attempts' : 'No exam attempts yet' }}</strong>
              <span class="text-color-secondary text-sm">Choose an active enrollment to record its main or supplementary attempt.</span>
            </div>
          </template>
        </DataTable>
      </template>
    </Card>

    <Card v-else>
      <template #title>
        <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
          <h2 class="m-0 text-xl font-medium">Certificate register</h2>
          <InputText v-model="search" name="search" type="search" class="w-full md:w-20rem" aria-label="Search certificates" @input="searchRegister" placeholder="Search trainee or NTC number" />
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">Completing an enrollment adds its certificate record here. Record the NTC number and date once every course year is passed and the enrollment is completed.</p>
        <DataTable :value="certificates" :loading="loading" lazy :first="paging.certificates.first" :total-records="paging.certificates.total" :rows="PAGE_SIZE" @page="event => loadRegister(event.first)">
          <Column field="application_number" header="Application Number" />
          <Column field="full_name" header="Trainee" />
          <Column field="certificate_type" header="Type" />
          <Column field="issue_status" header="Status" />
          <Column header="Eligibility">
            <template #body="{ data }">{{ eligibility(data) }}</template>
          </Column>
          <Column field="certificate_number" header="Certificate number" />
          <Column field="issued_on" header="Issued on" />
          <Column field="draft_certificate_number" header="Draft number" />
          <Column field="draft_issued_on" header="Draft issue date" />
          <Column header="Actions" frozen align-frozen="right">
            <template #body="{ data }">
              <div class="flex flex-wrap gap-2">
                <Button v-if="can('examination.manage') && data.issue_status === 'NOT_ISSUED'" label="Edit draft details" size="small" severity="secondary" @click="openDraft(data)" />
                <Button v-if="can('certificate.issue') && data.issue_status === 'NOT_ISSUED'" :disabled="eligibility(data) !== 'Eligible'" label="Record issue details" icon="pi pi-check" size="small" severity="secondary" @click="openIssue(data)" />
                <Button v-if="data.issue_status === 'ISSUED'" :label="can('certificate.issue') ? 'Correct issued details' : 'View issued details'" size="small" severity="secondary" @click="openIssued(data)" />
              </div>
            </template>
          </Column>
          <template #empty>
            <div class="flex flex-column align-items-center gap-1 py-6 text-center">
              <i class="pi pi-inbox text-3xl text-color-secondary" aria-hidden="true"></i>
              <strong>{{ search.trim() ? 'No matching certificate records' : 'No certificate records yet' }}</strong>
              <span class="text-color-secondary text-sm">Add a certificate record, then record official issue details when available.</span>
            </div>
          </template>
        </DataTable>
      </template>
    </Card>

    <div v-if="!registerError" class="text-color-secondary text-sm">{{ loading ? '\u00a0' : recordCount }}</div>

    <Dialog :visible="dialogVisible" @update:visible="requestClose" :close-on-escape="!discardVisible" :header="dialogHeader" size="medium">
      <form id="exam-form" class="flex flex-column gap-3" novalidate @submit.prevent="submit" @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @keydown.esc.capture="escapeDialog(requestClose)">
        <div v-if="dialogMode === 'attempt'" class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="exam-enrollment">Active enrollment <span class="text-red-700">*</span></label>
            <Select input-id="exam-enrollment" aria-label="Active enrollment" v-model="form.enrollment_id" :options="enrollments" option-label="label" option-value="id" filter :filter-fields="['label', 'searchText']" auto-filter-focus filter-placeholder="Name, application number, mobile or PRN" :empty-filter-message="noEnrollment" reset-filter-on-hide @before-show="searchEnrollments()" @filter="event => searchEnrollmentsSoon(event.value)" placeholder="Choose a trainee" :empty-message="noEnrollment" :invalid="Boolean(invalid('exam-enrollment'))" :pt="{ label: { 'aria-describedby': errorFor('exam-enrollment'), 'aria-invalid': invalid('exam-enrollment') } }" />
            <small class="text-color-secondary">{{ supplementaryPapers.length ? `Supplementary attempt: only the papers still failed or absent are listed (${supplementaryPapers.join(', ')}).` : 'Supplementary attempts are accepted only for previously failed or absent papers.' }}</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="course-year">Course year</label>
            <Select input-id="course-year" aria-label="Course year" v-model="form.course_year" :options="courseYearOptions.map(year => ({ label: `Year ${year}`, value: year }))" option-label="label" option-value="value" :invalid="Boolean(invalid('course-year'))" :pt="{ label: { 'aria-describedby': errorFor('course-year'), 'aria-invalid': invalid('course-year') } }" />
            <small v-if="firstYearPending" class="text-orange-700" role="status">Year 1 has no pass result here. The course cannot be completed until both years are passed.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-date">AITT exam date <span class="text-red-700">*</span></label>
            <DatePicker input-id="exam-date" :model-value="pickerDate(form.exam_date)" @update:model-value="value => form.exam_date = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon required :invalid="Boolean(invalid('exam-date'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('exam-date'), 'aria-invalid': invalid('exam-date') } } }" />
            <small class="text-color-secondary">Not before the admission date; after the Course Year training end date; a supplementary exam after the previous result.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-attendance">Attendance (%)</label>
            <InputNumber fluid input-id="exam-attendance" v-model="form.attendance_percentage" :min="0" :max="100" :max-fraction-digits="2" :invalid="Boolean(invalid('exam-attendance'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('exam-attendance'), 'aria-invalid': invalid('exam-attendance') } } }" />
            <small class="text-color-secondary">Required for regular trainees' main attempt; AITT needs at least 80%.</small>
          </div>
          <div v-if="isPrincipal && form.attendance_percentage != null && form.attendance_percentage < 80" class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-relaxation">Principal's attendance relaxation</label>
            <InputText id="exam-relaxation" v-model="form.attendance_relaxation_reason" :aria-describedby="errorFor('exam-relaxation')" :aria-invalid="invalid('exam-relaxation')" />
            <small class="text-color-secondary">Only the Principal can record this (MSDE order dated 05.07.2017).</small>
            <small v-if="form.attendance_percentage < 50" class="text-orange-700" role="status">Below 50%, DGT does not take a trainee even in the supplementary exam (order dated 02.12.2026). Check the result on SIDH first.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-overall">Overall result</label>
            <InputText id="exam-overall" :model-value="aggregateResult" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="result-date">Result declaration date</label>
            <DatePicker input-id="result-date" :model-value="pickerDate(form.result_declared_on)" @update:model-value="value => form.result_declared_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon required :invalid="Boolean(invalid('result-date'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('result-date'), 'aria-invalid': invalid('result-date') } } }" />
            <small class="text-color-secondary">Record only declared AITT results.</small>
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="exam-remarks">Remarks</label>
            <Textarea id="exam-remarks" v-model="form.remarks" rows="2" auto-resize />
          </div>
        </div>

        <div v-if="dialogMode === 'attempt'" class="flex flex-column gap-3">
          <div class="flex align-items-center justify-content-between gap-2">
            <h3 class="m-0 text-lg font-bold">Subject outcomes</h3>
            <Button label="Add subject" icon="pi pi-plus" severity="secondary" type="button" @click="addSubject()" />
          </div>
          <div v-for="(subject, index) in form.subjects" :key="index" class="grid align-items-end surface-50 border-round p-3">
            <div class="col-12 md:col-4 flex flex-column gap-2">
              <label :for="`subject-${index}`">Subject / paper</label>
              <Select :input-id="`subject-${index}`" aria-label="Subject / paper" v-model="subject.subject_name" :options="ctsSubjects" placeholder="Choose subject" :invalid="Boolean(invalid(`subject-${index}`))" :pt="{ label: { 'aria-describedby': errorFor(`subject-${index}`), 'aria-invalid': invalid(`subject-${index}`) } }" />
            </div>
            <div class="col-12 md:col-2 flex flex-column gap-2">
              <label :for="`max-${index}`">Maximum marks</label>
              <InputNumber fluid :input-id="`max-${index}`" v-model="subject.maximum_marks" :min="0" :max-fraction-digits="2" :invalid="Boolean(invalid(`max-${index}`))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor(`max-${index}`), 'aria-invalid': invalid(`max-${index}`) } } }" />
            </div>
            <div class="col-12 md:col-2 flex flex-column gap-2">
              <label :for="`marks-${index}`">Marks obtained</label>
              <InputNumber fluid :input-id="`marks-${index}`" v-model="subject.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="subject.result_status === 'ABSENT'" :invalid="Boolean(invalid(`marks-${index}`))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor(`marks-${index}`), 'aria-invalid': invalid(`marks-${index}`) } } }" />
            </div>
            <div class="col-12 md:col-3 flex flex-column gap-2">
              <label :for="`result-${index}`">Result</label>
              <Select :input-id="`result-${index}`" aria-label="Result" v-model="subject.result_status" :options="['PASS','FAIL','ABSENT']" placeholder="Declared result" :invalid="Boolean(invalid(`result-${index}`))" :pt="{ label: { 'aria-describedby': errorFor(`result-${index}`), 'aria-invalid': invalid(`result-${index}`) } }" />
            </div>
            <div class="col-12 md:col-1 flex">
              <Button v-if="form.subjects.length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove subject ${index + 1}`" @click="form.subjects.splice(index, 1)" />
            </div>
          </div>
        </div>

        <div v-else class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="certificate-enrollment">Enrollment <span class="text-red-700">*</span></label>
            <Select input-id="certificate-enrollment" aria-label="Enrollment" :disabled="officialDetails" v-model="form.enrollment_id" :options="enrollments" option-label="label" option-value="id" filter :filter-fields="['label', 'searchText']" auto-filter-focus filter-placeholder="Name, application number, mobile or PRN" :empty-filter-message="noEnrollment" reset-filter-on-hide @before-show="searchEnrollments()" @filter="event => searchEnrollmentsSoon(event.value)" placeholder="Choose a trainee" :empty-message="noEnrollment" :invalid="Boolean(invalid('certificate-enrollment'))" :pt="{ label: { 'aria-describedby': errorFor('certificate-enrollment'), 'aria-invalid': invalid('certificate-enrollment') } }" />
            <small v-if="feeDue && dialogMode !== 'issued'" class="text-orange-700" role="status">{{ feeDue }}</small>
            <small v-if="dialogMode === 'issue'" class="text-color-secondary">DGT gives the marksheet and certificate only after the trainee's OJT / project work marks are entered on SIDH.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="certificate-number">Certificate number <span v-if="officialDetails" class="text-red-700">*</span></label>
            <InputText id="certificate-number" v-model="form.certificate_number" maxlength="100" :readonly="issuedReadOnly" :required="officialDetails" :invalid="Boolean(invalid('certificate-number'))" :aria-describedby="errorFor('certificate-number')" :aria-invalid="invalid('certificate-number')" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="issued-on">Issue date <span v-if="officialDetails" class="text-red-700">*</span></label>
            <DatePicker input-id="issued-on" :model-value="pickerDate(form.issued_on)" @update:model-value="value => form.issued_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon :max-date="new Date()" :disabled="issuedReadOnly" :required="officialDetails" :invalid="Boolean(invalid('issued-on'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('issued-on'), 'aria-invalid': invalid('issued-on') } } }" />
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="certificate-remarks">Remarks</label>
            <Textarea id="certificate-remarks" v-model="form.remarks" rows="2" auto-resize maxlength="500" :readonly="issuedReadOnly" />
          </div>
          <div v-if="dialogMode === 'issued' && !issuedReadOnly" class="col-12 flex flex-column gap-2">
            <label for="certificate-reason">Correction reason <span class="text-red-700">*</span></label>
            <Textarea id="certificate-reason" v-model="form.reason" rows="2" auto-resize maxlength="500" required :invalid="Boolean(invalid('certificate-reason'))" :aria-describedby="errorFor('certificate-reason')" :aria-invalid="invalid('certificate-reason')" />
          </div>
        </div>

        <div v-if="dialogMode === 'issued'" class="flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">Correction history <span class="text-color-secondary">({{ certificateHistory.length }})</span></h3>
          <div v-for="item in certificateHistory" :key="item.id" class="flex flex-column gap-1 p-3 surface-50 border-round">
            <strong>{{ formatIst(item.corrected_at) }} · {{ item.corrected_by }} · {{ item.reason }}</strong>
            <span class="text-sm">Before: {{ certificateDetails(item.before) }}</span>
            <span class="text-sm">After: {{ certificateDetails(item.after) }}</span>
          </div>
          <p v-if="!certificateHistory.length" class="m-0 text-color-secondary text-sm">No corrections recorded for this certificate.</p>
        </div>

        <Message v-if="error && dialogVisible" id="exam-dialog-error" tabindex="-1" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button :label="issuedReadOnly ? 'Close' : 'Cancel'" severity="secondary" type="button" @click="requestClose" />
        <Button v-if="!issuedReadOnly" :label="saveLabel" icon="pi pi-save" type="submit" form="exam-form" :loading="saving" />
      </template>
    </Dialog>

    <Dialog :visible="correctionDialogVisible" @update:visible="requestClose" :close-on-escape="!discardVisible" :header="resultReadOnly ? 'Exam result' : 'Correct exam result'" size="medium">
      <form id="exam-form-2" class="flex flex-column gap-3" @submit.prevent="submitCorrection" @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @keydown.esc.capture="escapeDialog(requestClose)">
        <Message severity="info" :closable="false" role="note">Correct only the latest attempt for an active or completed enrollment before the certificate is issued. If a correction makes a completed enrollment fail, it reopens as Active. The overall result is worked out again, and the old and new results are kept with your reason.</Message>
        <fieldset class="grid border-1 surface-border border-round p-3 m-0" :disabled="resultReadOnly">
          <div class="col-12 flex flex-column gap-2">
            <label for="correction-subject">Subject / paper</label>
            <InputText id="correction-subject" :model-value="correctionForm.subject_name" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-status">Subject result</label>
            <Select :disabled="resultReadOnly" input-id="correction-status" aria-label="Subject result" v-model="correctionForm.result_status" :options="['PASS','FAIL','ABSENT']" :invalid="Boolean(invalid('correction-status'))" :pt="{ label: { 'aria-describedby': errorFor('correction-status'), 'aria-invalid': invalid('correction-status') } }" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-maximum">Maximum marks</label>
            <InputNumber fluid input-id="correction-maximum" v-model="correctionForm.maximum_marks" :min="0" :max-fraction-digits="2" :invalid="Boolean(invalid('correction-maximum'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('correction-maximum'), 'aria-invalid': invalid('correction-maximum') } } }" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-marks">Marks obtained</label>
            <InputNumber fluid input-id="correction-marks" v-model="correctionForm.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="correctionForm.result_status === 'ABSENT'" :invalid="Boolean(invalid('correction-marks'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('correction-marks'), 'aria-invalid': invalid('correction-marks') } } }" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-overall">Overall result</label>
            <InputText id="correction-overall" :model-value="correctionOverall" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-date">Result declaration date</label>
            <DatePicker input-id="correction-date" :model-value="pickerDate(correctionForm.result_declared_on)" @update:model-value="value => correctionForm.result_declared_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon :invalid="Boolean(invalid('correction-date'))" :pt="{ pcInputText: { root: { 'aria-describedby': errorFor('correction-date'), 'aria-invalid': invalid('correction-date') } } }" />
          </div>
          <div v-if="!resultReadOnly" class="col-12 flex flex-column gap-2">
            <label for="correction-reason">Correction reason <span class="text-red-700">*</span></label>
            <Textarea id="correction-reason" v-model="correctionForm.reason" rows="3" auto-resize maxlength="500" required :invalid="Boolean(invalid('correction-reason'))" :aria-describedby="errorFor('correction-reason')" :aria-invalid="invalid('correction-reason')" />
          </div>
        </fieldset>

        <div class="flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">Correction history <span class="text-color-secondary">({{ correctionHistory.length }})</span></h3>
          <div v-for="item in correctionHistory" :key="item.id" class="flex flex-column gap-2 p-3 surface-50 border-round">
            <strong>{{ formatIst(item.corrected_at) }} · {{ item.reason }}</strong>
            <details><summary>Before</summary><pre class="mt-2 mb-0 surface-100 border-round p-2 overflow-auto text-xs">{{ snapshotText(item.before_snapshot) }}</pre></details>
            <details><summary>After</summary><pre class="mt-2 mb-0 surface-100 border-round p-2 overflow-auto text-xs">{{ snapshotText(item.after_snapshot) }}</pre></details>
          </div>
          <p v-if="!correctionHistory.length" class="m-0 text-color-secondary text-sm">No corrections recorded for this attempt.</p>
        </div>

        <Message v-if="error" id="exam-correction-error" tabindex="-1" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
      </form>
      <template #footer>
        <Button :label="resultReadOnly ? 'Close' : 'Cancel'" severity="secondary" type="button" @click="requestClose" />
        <Button v-if="!resultReadOnly" label="Save correction" icon="pi pi-save" type="submit" form="exam-form-2" :loading="correctionSaving" />
      </template>
    </Dialog>

    <Dialog v-model:visible="discardVisible" @after-hide="afterDiscardQuestion" header="Close without saving?">
      <p class="mt-0">What you filled in this form will be lost.</p>
      <template #footer>
        <Button label="Keep filling" autofocus type="button" @click="discardVisible = false" />
        <Button label="Close without saving" severity="danger" type="button" @click="discarding = openForm().visible; discardVisible = false" />
      </template>
    </Dialog>
  </div>
</template>

<style scoped>
/* On phones the compact register has three columns, so its cells use tighter padding to stay on screen. */
@media (max-width: 767px) {
  .attempts-table :deep(.p-datatable-thead th),
  .attempts-table :deep(.p-datatable-tbody td) {
    padding: 0.5rem 0.35rem;
  }
  .attempts-table :deep(.p-datatable-tbody td .p-button) {
    padding: 0.4rem 0.5rem;
  }
}
</style>
