<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { formatIst, rupee } from '../lib/datetime'
import { codeLabel } from '../lib/labels'
import { permissionLabel } from '../lib/permissions'
import { focusLostToError } from '../lib/focus'

const manageReason = computed(() => can('examination.manage') ? undefined : `Needs the "${permissionLabel('examination.manage')}" permission for this institute.`)
const activeTab = ref('attempts')
const enrollments = ref([])
const enrollmentsLoaded = ref(false)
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
const saving = ref(false)
const error = ref('')
const notice = ref('')
const dialogVisible = ref(false)
const dialogMode = ref('attempt')
const draftEditing = ref(false)
const correctionDialogVisible = ref(false)
const correctionSaving = ref(false)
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
const recordCount = computed(() => {
  const total = paging[activeTab.value].total
  return search.value.trim() || batchFilter.value ? `${total} matching records` : `${total} saved records`
})
function clearBatchFilter() {
  const query = { ...route.query }
  delete query.batch_id
  router.replace({ query })
}
const base = computed(() => !route.path.startsWith('/ui') && session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}` : null)
const allowedEnrollments = computed(() => enrollments.value.filter(item => dialogMode.value === 'attempt' ? item.status === 'ACTIVE' : ['ACTIVE','COMPLETED'].includes(item.status)))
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
async function loadEnrollments() {
  if (!base.value || !can('examination.view')) return
  try {
    enrollments.value = (await apiGet(`${base.value}/enrollments`)).data || []
    enrollmentsLoaded.value = true
  } catch (cause) {
    error.value = cause.message
  }
}
async function loadAll() {
  error.value = ''
  await Promise.all([loadEnrollments(), loadRegister(paging[activeTab.value].first)])
}
let searchTimer
function searchRegister() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => loadRegister(), 300)
}
onBeforeUnmount(() => clearTimeout(searchTimer))
watch(() => session.activeInstitute?.id, () => {
  enrollments.value = []
  enrollmentsLoaded.value = false
  Object.assign(paging, { attempts: { first: 0, total: 0 }, certificates: { first: 0, total: 0 } })
  loadAll()
}, { immediate: true })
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
function enrollmentLabel(row) { return `#${row.id} · ${row.full_name} · ${row.trade_name} · ${row.batch_code}` }
// The date pickers show DD/MM/YYYY like the admission form; the API takes YYYY-MM-DD.
function pickerDate(value) {
  const [year, month, day] = String(value || '').split('-').map(Number)
  return year && month && day ? new Date(year, month - 1, day) : null
}
function isoDate(value) {
  if (!(value instanceof Date) || Number.isNaN(value.getTime())) return ''
  return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`
}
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
  dialogVisible.value = true
}
function openCertificate() {
  Object.assign(form, { enrollment_id: '', remarks: '', certificate_number: '', issued_on: '' })
  dialogMode.value = 'certificate'
  draftEditing.value = false
  error.value = ''
  dialogVisible.value = true
}
async function openCorrection(row) {
  error.value = ''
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
  }
}
function snapshotText(value) {
  try { return JSON.stringify(typeof value === 'string' ? JSON.parse(value) : value, null, 2) }
  catch { return String(value || '') }
}
async function submitCorrection() {
  if (resultReadOnly.value) return
  if (!correctionForm.reason.trim()) {
    error.value = 'Enter the reason for correcting this result.'
    return
  }
  if (!correctionForm.result_declared_on) {
    error.value = 'Add the result declaration date.'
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

function validateAttempt() {
  if (!form.enrollment_id) return 'Choose an enrollment.'
  if (!form.exam_date) return 'Enter the AITT exam date.'
  if (!form.subjects.length || form.subjects.some(item => !item.subject_name.trim())) return 'Choose a subject for every row.'
  if (form.attendance_percentage != null && (Number(form.attendance_percentage) < 0 || Number(form.attendance_percentage) > 100)) return 'Attendance must be between 0 and 100%.'
  for (const subject of form.subjects) {
    if (subject.maximum_marks != null && Number(subject.maximum_marks) < 0) return 'Maximum marks cannot be negative.'
    if (subject.marks_obtained != null && Number(subject.marks_obtained) < 0) return 'Obtained marks cannot be negative.'
    if (subject.maximum_marks != null && subject.result_status !== 'ABSENT' && subject.marks_obtained != null && Number(subject.marks_obtained) > Number(subject.maximum_marks)) return 'Obtained marks cannot exceed maximum marks.'
  }
  if (!aggregateResult.value) return 'Choose the declared result (PASS, FAIL or ABSENT) for every subject.'
  if (!form.result_declared_on) return 'Add the result declaration date.'
  return ''
}
async function submit() {
  error.value = ''
  if (!base.value || issuedReadOnly.value) return
  if (dialogMode.value === 'attempt') {
    error.value = validateAttempt()
    if (error.value) return
  }
  if (dialogMode.value !== 'attempt' && !form.enrollment_id) {
    error.value = 'Choose an enrollment.'
    return
  }
  if (officialDetails.value && (!form.certificate_number.trim() || !form.issued_on)) {
    error.value = 'Enter the certificate number and issue date.'
    return
  }
  if (dialogMode.value === 'issued' && !form.reason.trim()) {
    error.value = 'Enter the reason for the correction.'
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
      <div v-if="base" class="flex flex-wrap gap-2">
        <Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadAll" />
        <span :title="manageReason">
          <Button v-if="activeTab === 'attempts'" :disabled="!can('examination.manage')" label="Record attempt" icon="pi pi-plus" @click="openAttempt" />
          <Button v-else :disabled="!can('examination.manage')" label="Add certificate record" icon="pi pi-plus" @click="openCertificate" />
        </span>
      </div>
    </div>

    <Message v-if="base && enrollmentsLoaded && !registerError && !enrollments.some(row => ['ACTIVE','COMPLETED'].includes(row.status))" severity="info" :closable="false" role="status">
      <template v-if="enrollments.some(row => row.status === 'PROVISIONAL')">
        No confirmed trainees yet. Record SIDH verification and the PRN on the admission to confirm its provisional enrollment before recording exam results or certificates.
        <RouterLink v-if="can('admission.view')" to="/app/admissions?tab=application">Open admissions</RouterLink>
      </template>
      <template v-else>
        No enrolled trainees yet. Approve an admission to create an enrollment before recording exam results or certificates.
        <RouterLink v-if="can('admission.review')" to="/app/admissions?tab=verification">Open admission review</RouterLink>
      </template>
    </Message>
    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="error && !dialogVisible" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>

    <div class="flex gap-2" role="tablist" aria-label="Exams and certificates">
      <Button type="button" role="tab" :aria-selected="activeTab === 'attempts'" class="section-button" :class="{ selected: activeTab === 'attempts' }" :severity="activeTab === 'attempts' ? 'primary' : 'secondary'" :variant="activeTab === 'attempts' ? 'filled' : 'text'" label="Exam attempts" @click="router.replace({ query: { ...route.query, tab: 'attempts' } })" />
      <Button type="button" role="tab" :aria-selected="activeTab === 'certificates'" class="section-button" :class="{ selected: activeTab === 'certificates' }" :severity="activeTab === 'certificates' ? 'primary' : 'secondary'" :variant="activeTab === 'certificates' ? 'filled' : 'text'" label="CTS certificates" @click="router.replace({ query: { ...route.query, tab: 'certificates' } })" />
    </div>

    <Message v-if="batchFilter" severity="info" :closable="false" role="status">
      <span class="flex flex-wrap align-items-center gap-2">
        <span>Showing records for batch #{{ batchFilter }}.</span>
        <Button label="Clear batch filter" size="small" text type="button" @click="clearBatchFilter" />
      </span>
    </Message>

    <Message v-if="registerError" severity="error" class="error-notice" :closable="false" role="alert">{{ registerError }}</Message>

    <Card v-else-if="activeTab === 'attempts'">
      <template #title>
        <div class="flex flex-column md:flex-row md:align-items-center justify-content-between gap-2">
          <span>Attempt and paper results</span>
          <InputText v-model="search" name="search" type="search" class="w-full md:w-20rem" aria-label="Search exam attempts" @input="searchRegister" placeholder="Search trainee, subject or result" />
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">Overall results are derived from the subject outcomes and checked by the backend.</p>
        <DataTable :value="attempts" :loading="loading" lazy paginator :first="paging.attempts.first" :total-records="paging.attempts.total" :rows="PAGE_SIZE" scrollable responsive-layout="scroll" @page="event => loadRegister(event.first)">
          <Column field="enrollment_id" header="Enrollment" />
          <Column field="full_name" header="Trainee" />
          <Column field="course_year" header="Course year" />
          <Column field="attempt_number" header="Attempt" />
          <Column field="attempt_type" header="Type">
            <template #body="{ data }">{{ codeLabel(data.attempt_type) }}</template>
          </Column>
          <Column field="subject_name" header="Subject" />
          <Column field="subject_result" header="Subject result">
            <template #body="{ data }">{{ codeLabel(data.subject_result) }}</template>
          </Column>
          <Column field="result_status" header="Overall result">
            <template #body="{ data }">{{ codeLabel(data.result_status) }}</template>
          </Column>
          <Column field="result_declared_on" header="Declared on" />
          <Column header="Actions" frozen align-frozen="right">
            <template #body="{ data }">
              <Button v-if="can('examination.manage') && data.subject_result_id" :label="correctionLocked(data) ? 'View result' : 'Correct result'" :icon="correctionLocked(data) ? 'pi pi-eye' : 'pi pi-pencil'" size="small" severity="secondary" @click="openCorrection(data)" />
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
          <span>Certificate register</span>
          <InputText v-model="search" name="search" type="search" class="w-full md:w-20rem" aria-label="Search certificates" @input="searchRegister" placeholder="Search trainee or NTC number" />
        </div>
      </template>
      <template #content>
        <p class="mt-0 text-color-secondary text-sm">Completing an enrollment adds its certificate record here. Record the NTC number and date once every course year is passed and the enrollment is completed.</p>
        <DataTable :value="certificates" :loading="loading" lazy paginator :first="paging.certificates.first" :total-records="paging.certificates.total" :rows="PAGE_SIZE" scrollable responsive-layout="scroll" @page="event => loadRegister(event.first)">
          <Column field="enrollment_id" header="Enrollment" />
          <Column field="full_name" header="Trainee" />
          <Column field="certificate_type" header="Type">
            <template #body="{ data }">{{ codeLabel(data.certificate_type) }}</template>
          </Column>
          <Column field="issue_status" header="Status">
            <template #body="{ data }">{{ codeLabel(data.issue_status) }}</template>
          </Column>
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
                <Button v-if="can('certificate.issue') && data.issue_status === 'NOT_ISSUED'" :disabled="eligibility(data) !== 'Eligible'" label="Record issue details" icon="pi pi-check" size="small" @click="openIssue(data)" />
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

    <div v-if="!registerError" class="text-color-secondary text-sm">{{ recordCount }}</div>

    <Dialog :visible="dialogVisible" @update:visible="requestClose" :close-on-escape="!discardVisible" modal :header="dialogHeader" :style="{ width: 'min(900px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <form class="flex flex-column gap-3" novalidate @submit.prevent="submit" @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @keydown.esc.capture="escapeDialog(requestClose)">
        <div v-if="dialogMode === 'attempt'" class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="exam-enrollment">Active enrollment <span class="text-red-500">*</span></label>
            <Select input-id="exam-enrollment" aria-label="Active enrollment" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" filter auto-filter-focus filter-placeholder="Search by name" placeholder="Choose a trainee" />
            <small class="text-color-secondary">{{ supplementaryPapers.length ? `Supplementary attempt: only the papers still failed or absent are listed (${supplementaryPapers.join(', ')}).` : 'Supplementary attempts are accepted only for previously failed or absent papers.' }}</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="course-year">Course year</label>
            <Select input-id="course-year" aria-label="Course year" v-model="form.course_year" :options="courseYearOptions.map(year => ({ label: `Year ${year}`, value: year }))" option-label="label" option-value="value" />
            <small v-if="firstYearPending" class="text-orange-700" role="status">Year 1 has no pass result here. The course cannot be completed until both years are passed.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-date">AITT exam date <span class="text-red-500">*</span></label>
            <DatePicker input-id="exam-date" :model-value="pickerDate(form.exam_date)" @update:model-value="value => form.exam_date = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon required />
            <small class="text-color-secondary">Not before the admission date; after the Course Year training end date; a supplementary exam after the previous result.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-attendance">Attendance (%)</label>
            <InputNumber fluid input-id="exam-attendance" v-model="form.attendance_percentage" :min="0" :max="100" :max-fraction-digits="2" />
            <small class="text-color-secondary">Required for regular trainees' main attempt; AITT needs at least 80%.</small>
          </div>
          <div v-if="isPrincipal && form.attendance_percentage != null && form.attendance_percentage < 80" class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-relaxation">Principal's attendance relaxation</label>
            <InputText id="exam-relaxation" v-model="form.attendance_relaxation_reason" />
            <small class="text-color-secondary">Only the Principal can record this (MSDE order dated 05.07.2017).</small>
            <small v-if="form.attendance_percentage < 50" class="text-orange-700" role="status">Below 50%, DGT does not take a trainee even in the supplementary exam (order dated 02.12.2026). Check the result on SIDH first.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="exam-overall">Overall result</label>
            <InputText id="exam-overall" :model-value="aggregateResult" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="result-date">Result declaration date</label>
            <DatePicker input-id="result-date" :model-value="pickerDate(form.result_declared_on)" @update:model-value="value => form.result_declared_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon required />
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
              <Select :input-id="`subject-${index}`" aria-label="Subject / paper" v-model="subject.subject_name" :options="ctsSubjects" placeholder="Choose subject" />
            </div>
            <div class="col-12 md:col-2 flex flex-column gap-2">
              <label :for="`max-${index}`">Maximum marks</label>
              <InputNumber fluid :input-id="`max-${index}`" v-model="subject.maximum_marks" :min="0" :max-fraction-digits="2" />
            </div>
            <div class="col-12 md:col-2 flex flex-column gap-2">
              <label :for="`marks-${index}`">Marks obtained</label>
              <InputNumber fluid :input-id="`marks-${index}`" v-model="subject.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="subject.result_status === 'ABSENT'" />
            </div>
            <div class="col-12 md:col-3 flex flex-column gap-2">
              <label :for="`result-${index}`">Result</label>
              <Select :input-id="`result-${index}`" aria-label="Result" v-model="subject.result_status" :options="['PASS','FAIL','ABSENT']" placeholder="Declared result" />
            </div>
            <div class="col-12 md:col-1 flex">
              <Button v-if="form.subjects.length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove subject ${index + 1}`" @click="form.subjects.splice(index, 1)" />
            </div>
          </div>
        </div>

        <div v-else class="grid">
          <div class="col-12 flex flex-column gap-2">
            <label for="certificate-enrollment">Enrollment <span class="text-red-500">*</span></label>
            <Select input-id="certificate-enrollment" aria-label="Enrollment" :disabled="officialDetails" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" filter auto-filter-focus filter-placeholder="Search by name" placeholder="Choose a trainee" />
            <small v-if="feeDue && dialogMode !== 'issued'" class="text-orange-700" role="status">{{ feeDue }}</small>
            <small v-if="dialogMode === 'issue'" class="text-color-secondary">DGT gives the marksheet and certificate only after the trainee's OJT / project work marks are entered on SIDH.</small>
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="certificate-number">Certificate number <span v-if="officialDetails" class="text-red-500">*</span></label>
            <InputText id="certificate-number" v-model="form.certificate_number" maxlength="100" :readonly="issuedReadOnly" :required="officialDetails" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="issued-on">Issue date <span v-if="officialDetails" class="text-red-500">*</span></label>
            <DatePicker input-id="issued-on" :model-value="pickerDate(form.issued_on)" @update:model-value="value => form.issued_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon :max-date="new Date()" :disabled="issuedReadOnly" :required="officialDetails" />
          </div>
          <div class="col-12 flex flex-column gap-2">
            <label for="certificate-remarks">Remarks</label>
            <Textarea id="certificate-remarks" v-model="form.remarks" rows="2" auto-resize maxlength="500" :readonly="issuedReadOnly" />
          </div>
          <div v-if="dialogMode === 'issued' && !issuedReadOnly" class="col-12 flex flex-column gap-2">
            <label for="certificate-reason">Correction reason <span class="text-red-500">*</span></label>
            <Textarea id="certificate-reason" v-model="form.reason" rows="2" auto-resize maxlength="500" required />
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

        <Message v-if="error && dialogVisible" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button :label="issuedReadOnly ? 'Close' : 'Cancel'" severity="secondary" type="button" @click="requestClose" />
          <Button v-if="!issuedReadOnly" :label="saveLabel" icon="pi pi-save" type="submit" :loading="saving" />
        </div>
      </form>
    </Dialog>

    <Dialog :visible="correctionDialogVisible" @update:visible="requestClose" :close-on-escape="!discardVisible" modal :header="resultReadOnly ? 'Exam result' : 'Correct exam result'" :style="{ width: 'min(900px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <form class="flex flex-column gap-3" @submit.prevent="submitCorrection" @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @keydown.esc.capture="escapeDialog(requestClose)">
        <Message severity="info" :closable="false" role="note">Correct only the latest attempt for an active or completed enrollment before the certificate is issued. If a correction makes a completed enrollment fail, it reopens as ACTIVE. The backend recalculates the overall outcome and retains before/after snapshots with your reason.</Message>
        <fieldset class="grid border-1 surface-border border-round p-3 m-0" :disabled="resultReadOnly">
          <div class="col-12 flex flex-column gap-2">
            <label for="correction-subject">Subject / paper</label>
            <InputText id="correction-subject" :model-value="correctionForm.subject_name" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-status">Subject result</label>
            <Select :disabled="resultReadOnly" input-id="correction-status" aria-label="Subject result" v-model="correctionForm.result_status" :options="['PASS','FAIL','ABSENT']" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-maximum">Maximum marks</label>
            <InputNumber fluid input-id="correction-maximum" v-model="correctionForm.maximum_marks" :min="0" :max-fraction-digits="2" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-marks">Marks obtained</label>
            <InputNumber fluid input-id="correction-marks" v-model="correctionForm.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="correctionForm.result_status === 'ABSENT'" />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-overall">Overall result</label>
            <InputText id="correction-overall" :model-value="correctionOverall" readonly />
          </div>
          <div class="col-12 md:col-6 flex flex-column gap-2">
            <label for="correction-date">Result declaration date</label>
            <DatePicker input-id="correction-date" :model-value="pickerDate(correctionForm.result_declared_on)" @update:model-value="value => correctionForm.result_declared_on = isoDate(value)" date-format="dd/mm/yy" placeholder="DD/MM/YYYY" show-icon />
          </div>
          <div v-if="!resultReadOnly" class="col-12 flex flex-column gap-2">
            <label for="correction-reason">Correction reason <span class="text-red-500">*</span></label>
            <Textarea id="correction-reason" v-model="correctionForm.reason" rows="3" auto-resize maxlength="500" required />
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

        <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
        <div class="flex justify-content-end gap-2">
          <Button :label="resultReadOnly ? 'Close' : 'Cancel'" severity="secondary" type="button" @click="requestClose" />
          <Button v-if="!resultReadOnly" label="Save correction" icon="pi pi-save" type="submit" :loading="correctionSaving" />
        </div>
      </form>
    </Dialog>

    <Dialog v-model:visible="discardVisible" @after-hide="afterDiscardQuestion" modal header="Close without saving?" :style="{ width: 'min(480px, 95vw)' }">
      <p class="mt-0">What you filled in this form will be lost.</p>
      <div class="flex flex-wrap justify-content-end gap-2">
        <Button label="Keep filling" autofocus type="button" @click="discardVisible = false" />
        <Button label="Close without saving" severity="danger" type="button" @click="discarding = openForm().visible; discardVisible = false" />
      </div>
    </Dialog>
  </div>
</template>
