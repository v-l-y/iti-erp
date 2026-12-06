<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'
import { formatIst } from '../lib/datetime'
import { codeLabel } from '../lib/labels'

const activeTab = ref('attempts')
const enrollments = ref([])
const attempts = ref([])
const certificates = ref([])
// One search box per tab: matches any shown value (trainee, subject, result, NTC number…).
const search = ref('')
const matches = row => { const q = search.value.trim().toLocaleLowerCase(); return !q || Object.values(row).some(value => String(value ?? '').toLocaleLowerCase().includes(q)) }
const filteredAttempts = computed(() => attempts.value.filter(matches))
const filteredCertificates = computed(() => certificates.value.filter(matches))
watch(activeTab, () => { search.value = '' })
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
const form = reactive({ enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', attendance_percentage: null, attendance_relaxation_reason: '', subjects: [] })
// CTS assessment subjects (DGT curriculum): Trade Practical and Formative Assessment pass at 60%, the others at 33%.
const ctsSubjects = ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills', 'Workshop Calculation and Science', 'Engineering Drawing']

const route = useRoute()
const router = useRouter()
watch(() => route.query.tab, value => {
  activeTab.value = value === 'certificates' ? 'certificates' : 'attempts'
  dialogVisible.value = false
}, { immediate: true })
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

async function loadAll() {
  if (!base.value) return
  registerError.value = ''
  loading.value = true
  error.value = ''
  try {
    const [enrollmentData, attemptData, certificateData] = await Promise.all([
      session.permissions.includes('examination.view') ? apiGet(`${base.value}/enrollments`) : { data: [] },
      apiGet(`${base.value}/exam-records`),
      apiGet(`${base.value}/certificate-records`),
    ])
    enrollments.value = enrollmentData.data || []
    attempts.value = attemptData.data || []
    certificates.value = certificateData.data || []
  } catch (cause) {
    registerError.value = cause.message
  } finally {
    loading.value = false
  }
}
watch(() => session.activeInstitute?.id, loadAll, { immediate: true })
watch(() => form.enrollment_id, () => {
  if (!courseYearOptions.value.includes(Number(form.course_year))) form.course_year = 1
})
// After a failed or absent attempt, the next attempt is supplementary and may contain only the papers that were
// failed or absent (the API refuses any other paper); otherwise start from the main-attempt papers.
const priorPapers = computed(() => {
  const rows = attempts.value.filter(row => Number(row.enrollment_id) === Number(form.enrollment_id) && Number(row.course_year) === Number(form.course_year))
  const last = Math.max(0, ...rows.map(row => Number(row.attempt_number)))
  return rows.filter(row => Number(row.attempt_number) === last)
})
const supplementaryPapers = computed(() => priorPapers.value.filter(row => ['FAIL', 'ABSENT'].includes(row.subject_result)).map(row => row.subject_name))
watch(() => [form.enrollment_id, form.course_year], () => {
  if (dialogMode.value !== 'attempt' || !form.enrollment_id) return
  form.subjects = []
  for (const name of supplementaryPapers.value.length ? supplementaryPapers.value : ctsSubjects.slice(0, 4)) addSubject(name)
})

const latestResults = computed(() => {
  const latest = new Map()
  for (const row of attempts.value) {
    const key = `${row.enrollment_id}/${row.course_year}`
    if (Number(row.attempt_number) > Number(latest.get(key)?.attempt_number || 0)) latest.set(key, row)
  }
  return latest
})
const issuedEnrollments = computed(() => new Set(certificates.value
  .filter(row => row.issue_status === 'ISSUED').map(row => row.enrollment_id)))
function correctionLocked(row) {
  return !session.permissions.includes('examination.correct') || row.enrollment_status !== 'ACTIVE' || issuedEnrollments.value.has(row.enrollment_id)
    || latestResults.value.get(`${row.enrollment_id}/${row.course_year}`)?.id !== row.id
}
function eligibility(record) {
  if (record.issue_status === 'ISSUED') return 'Issued'
  const enrollment = enrollments.value.find(row => row.id === record.enrollment_id)
  if (!enrollment) return 'Checked on issue'
  if (!['ACTIVE', 'COMPLETED'].includes(enrollment.status)) return 'Enrollment inactive'
  const years = Number(enrollment.duration_months) > 12 ? [1, 2] : [1]
  if (!years.every(year => latestResults.value.get(`${enrollment.id}/${year}`)?.result_status === 'PASS')) return 'Passing result required'
  return enrollment.status === 'COMPLETED' ? 'Eligible' : 'Complete enrollment first'
}
function enrollmentLabel(row) { return `#${row.id} · ${row.full_name} · ${row.trade_name} · ${row.batch_code}` }
function addSubject(name = '') { form.subjects.push({ subject_name: name, maximum_marks: null, marks_obtained: null, result_status: '' }) }
function openAttempt() {
  Object.assign(form, { enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', attendance_percentage: null, attendance_relaxation_reason: '', subjects: [] })
  for (const name of ctsSubjects.slice(0, 4)) addSubject(name)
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
  if (!base.value) return
  if (dialogMode.value === 'attempt') {
    error.value = validateAttempt()
    if (error.value) return
  }
  if (dialogMode.value !== 'attempt' && !form.enrollment_id) {
    error.value = 'Choose an enrollment.'
    return
  }
  if (dialogMode.value === 'issue' && (!form.certificate_number.trim() || !form.issued_on)) {
    error.value = 'Enter the certificate number and issue date.'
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
        attendance_relaxation_reason: form.attendance_relaxation_reason.trim() || null,
      })
      notice.value = 'Exam attempt recorded. The server assigned its attempt number and type.'
      await router.replace({query:{...route.query,tab:'attempts'}})
    } else if (dialogMode.value === 'certificate') {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate`, { remarks: form.remarks || null, certificate_number: form.certificate_number.trim() || null, issued_on: form.issued_on || null })
      notice.value = 'Certificate draft saved as NOT_ISSUED.'
      await router.replace({query:{...route.query,tab:'certificates'}})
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
  }
}
</script>

<template>
  <section class="module-page">
    <div class="page-heading"><div><h1>{{ activeTab === 'attempts' ? 'Exam' : 'Certificate' }}</h1><p class="page-subtitle">{{ activeTab === 'attempts' ? 'Record AITT subject outcomes and keep every supplementary attempt.' : 'Keep the CTS certificate register: draft details, then the official NTC number and issue date.' }}</p></div><div v-if="base" class="command-actions"><Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadAll" /><Button v-if="activeTab === 'attempts'" :disabled="!session.permissions.includes('examination.manage')" label="Record attempt" icon="pi pi-plus" @click="openAttempt" /><Button v-else :disabled="!session.permissions.includes('examination.manage')" label="Add certificate record" icon="pi pi-plus" @click="openCertificate" /></div></div>
    <div v-if="base && !loading && !registerError && !enrollments.some(row => ['ACTIVE','COMPLETED'].includes(row.status))" class="surface-100 border-round p-3 mb-3" role="status">No enrolled trainees yet. Approve an admission to create an enrollment before recording exam results or certificates. <RouterLink v-if="session.permissions.includes('admission.review')" to="/app/admissions?tab=verification">Open admission review</RouterLink></div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div><div v-if="error && !dialogVisible" class="notice error-notice" role="alert">{{ error }}</div>
    <div class="section-menu section-tabs" role="tablist" aria-label="Exams and certificates"><button type="button" role="tab" :aria-selected="activeTab==='attempts'" :class="['section-button',{selected:activeTab==='attempts'}]" @click="router.replace({query:{...route.query,tab:'attempts'}})">Exam attempts</button><button type="button" role="tab" :aria-selected="activeTab==='certificates'" :class="['section-button',{selected:activeTab==='certificates'}]" @click="router.replace({query:{...route.query,tab:'certificates'}})">CTS certificates</button></div>
    <div v-if="registerError" class="notice error-notice" role="alert">{{ registerError }}</div>
    <section v-else-if="activeTab==='attempts'" class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Attempt and paper results</h2><p>Overall results are derived from the subject outcomes and checked by the backend.</p></div><div class="list-tools"><InputText v-model="search" name="search" class="erp-search" type="search" aria-label="Search exam attempts" placeholder="Search trainee, subject or result" /></div></div><DataTable :value="filteredAttempts" :loading="loading" paginator :rows="25" scrollable class="erp-table"><Column field="enrollment_id" header="Enrollment"/><Column field="full_name" header="Trainee"/><Column field="course_year" header="Course year" body-class="cell-nowrap"/><Column field="attempt_number" header="Attempt"/><Column field="attempt_type" header="Type"><template #body="{data}">{{ codeLabel(data.attempt_type) }}</template></Column><Column field="subject_name" header="Subject"/><Column field="subject_result" header="Subject result"><template #body="{data}">{{ codeLabel(data.subject_result) }}</template></Column><Column field="result_status" header="Overall result"><template #body="{data}">{{ codeLabel(data.result_status) }}</template></Column><Column field="result_declared_on" header="Declared on" body-class="cell-nowrap" style="min-width:7.5rem"/><Column header="Actions" frozen align-frozen="right" body-class="cell-actions cell-nowrap"><template #body="{data}"><Button v-if="session.permissions.includes('examination.manage') && data.subject_result_id" :label="correctionLocked(data) ? 'View result' : 'Correct result'" :icon="correctionLocked(data) ? 'pi pi-eye' : 'pi pi-pencil'" size="small" severity="secondary" @click="openCorrection(data)"/></template></Column><template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>No exam attempts yet</strong><span>Choose an active enrollment to record its main or supplementary attempt.</span></div></template></DataTable></section>
    <section v-else class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Certificate register</h2><p>Completing an enrollment adds its certificate record here. Record the NTC number and date once every course year is passed and the enrollment is completed.</p></div><div class="list-tools"><InputText v-model="search" name="search" class="erp-search" type="search" aria-label="Search certificates" placeholder="Search trainee or NTC number" /></div></div><DataTable :value="filteredCertificates" :loading="loading" paginator :rows="25" scrollable class="erp-table"><Column field="enrollment_id" header="Enrollment"/><Column field="full_name" header="Trainee"/><Column field="certificate_type" header="Type"><template #body="{data}">{{ codeLabel(data.certificate_type) }}</template></Column><Column field="issue_status" header="Status"><template #body="{data}">{{ codeLabel(data.issue_status) }}</template></Column><Column header="Eligibility"><template #body="{data}">{{ eligibility(data) }}</template></Column><Column field="certificate_number" header="Certificate number" body-class="cell-nowrap"/><Column field="issued_on" header="Issued on" body-class="cell-nowrap"/><Column field="draft_certificate_number" header="Draft number"/><Column field="draft_issued_on" header="Draft issue date"/><Column header="Actions" frozen align-frozen="right" body-class="cell-actions cell-nowrap"><template #body="{data}"><Button v-if="session.permissions.includes('examination.manage') && data.issue_status==='NOT_ISSUED'" label="Edit draft details" size="small" @click="openDraft(data)"/><Button v-if="session.permissions.includes('certificate.issue') && data.issue_status==='NOT_ISSUED'" :disabled="!['Eligible', 'Checked on issue'].includes(eligibility(data))" label="Record issue details" icon="pi pi-check" size="small" @click="openIssue(data)"/></template></Column><template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>No certificate records yet</strong><span>Add a certificate record, then record official issue details when available.</span></div></template></DataTable></section>
    <div v-if="!registerError" class="erp-list-footer"><span>{{ activeTab==='attempts' ? attempts.length : certificates.length }} saved records</span></div>

    <Dialog v-model:visible="dialogVisible" modal :header="dialogMode==='attempt'?'Record exam attempt':dialogMode==='certificate'?(draftEditing?'Edit draft details':'Add certificate record'):'Record official issue details'" :style="{width:'min(900px,95vw)'}" :breakpoints="{'640px':'96vw'}">
      <form class="details-form" novalidate @submit.prevent="submit" @keydown.esc.capture="escapeDialog(() => dialogVisible = false)">
        <div v-if="dialogMode==='attempt'" class="form-grid">
          <div class="form-field wide-field"><label for="exam-enrollment">Active enrollment <span class="required">*</span></label><Select input-id="exam-enrollment" aria-label="Active enrollment" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" placeholder="Choose a trainee"/><small class="field-hint">{{ supplementaryPapers.length ? `Supplementary attempt: only the papers still failed or absent are listed (${supplementaryPapers.join(', ')}).` : 'Supplementary attempts are accepted only for previously failed or absent papers.' }}</small></div>
          <div class="form-field"><label for="course-year">Course year</label><Select input-id="course-year" aria-label="Course year" v-model="form.course_year" :options="courseYearOptions.map(year=>({label:`Year ${year}`,value:year}))" option-label="label" option-value="value"/></div>
          <div class="form-field"><label for="exam-date">AITT exam date <span class="required">*</span></label><input id="exam-date" v-model="form.exam_date" type="date" required/><small class="field-hint">After the Course Year training end date; a supplementary exam after the previous result.</small></div>
          <div class="form-field"><label for="exam-attendance">Attendance (%)</label><InputNumber input-id="exam-attendance" v-model="form.attendance_percentage" :min="0" :max="100" :max-fraction-digits="2"/><small class="field-hint">Required for regular trainees' main attempt; AITT needs at least 80%.</small></div>
          <div v-if="form.attendance_percentage != null && form.attendance_percentage < 80" class="form-field wide-field"><label for="exam-relaxation">Principal's attendance relaxation</label><InputText id="exam-relaxation" v-model="form.attendance_relaxation_reason"/><small class="field-hint">Only the Principal can record this (MSDE order dated 05.07.2017).</small></div>
          <div class="form-field"><label for="exam-overall">Overall result</label><InputText id="exam-overall" :model-value="aggregateResult" readonly/></div>
          <div class="form-field"><label for="result-date">Result declaration date</label><input id="result-date" v-model="form.result_declared_on" type="date" required/><small class="field-hint">Record only declared AITT results.</small></div>
          <div class="form-field wide-field"><label for="exam-remarks">Remarks</label><Textarea id="exam-remarks" v-model="form.remarks" rows="2" auto-resize/></div>
        </div>
        <div v-if="dialogMode==='attempt'" class="subject-editor"><div class="workspace-section-heading"><h3>Subject outcomes</h3><Button label="Add subject" icon="pi pi-plus" severity="secondary" type="button" @click="addSubject()"/></div><div v-for="(subject,index) in form.subjects" :key="index" class="subject-row"><div class="form-field"><label :for="`subject-${index}`">Subject / paper</label><Select :input-id="`subject-${index}`" aria-label="Subject / paper" v-model="subject.subject_name" :options="ctsSubjects" placeholder="Choose subject"/></div><div class="form-field"><label :for="`max-${index}`">Maximum marks</label><InputNumber :input-id="`max-${index}`" v-model="subject.maximum_marks" :min="0" :max-fraction-digits="2"/></div><div class="form-field"><label :for="`marks-${index}`">Marks obtained</label><InputNumber :input-id="`marks-${index}`" v-model="subject.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="subject.result_status==='ABSENT'"/></div><div class="form-field"><label :for="`result-${index}`">Result</label><Select :input-id="`result-${index}`" aria-label="Result" v-model="subject.result_status" :options="['PASS','FAIL','ABSENT']" placeholder="Declared result"/></div><Button v-if="form.subjects.length>1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove subject ${index+1}`" @click="form.subjects.splice(index,1)"/></div></div>
        <div v-else class="form-grid"><div class="form-field wide-field"><label for="certificate-enrollment">Enrollment <span class="required">*</span></label><Select input-id="certificate-enrollment" aria-label="Enrollment" :disabled="dialogMode==='issue'" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" placeholder="Choose a trainee"/></div><div class="form-field"><label for="certificate-number">Certificate number <span v-if="dialogMode==='issue'" class="required">*</span></label><InputText id="certificate-number" v-model="form.certificate_number" :required="dialogMode==='issue'"/></div><div class="form-field"><label for="issued-on">Issue date <span v-if="dialogMode==='issue'" class="required">*</span></label><input id="issued-on" v-model="form.issued_on" type="date" :required="dialogMode==='issue'"/></div><div class="form-field wide-field"><label for="certificate-remarks">Remarks</label><Textarea id="certificate-remarks" v-model="form.remarks" rows="2" auto-resize/></div></div>
        <div v-if="error && dialogVisible" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="dialogVisible=false"/><Button :label="dialogMode==='attempt'?'Save attempt':dialogMode==='certificate'?'Save draft':'Record issue details'" icon="pi pi-save" type="submit" :loading="saving"/></div>
      </form>
    </Dialog>
    <Dialog v-model:visible="correctionDialogVisible" modal :header="resultReadOnly ? 'Exam result' : 'Correct exam result'" :style="{width:'min(900px,95vw)'}" :breakpoints="{'640px':'96vw'}">
      <form class="details-form" @submit.prevent="submitCorrection" @keydown.esc.capture="escapeDialog(() => correctionDialogVisible = false)">
        <div class="notice" role="note">Correct only the latest attempt for an active enrollment. The backend recalculates the overall outcome and retains before/after snapshots with your reason.</div>
        <fieldset class="form-grid correction-fields" :disabled="resultReadOnly">
          <div class="form-field wide-field"><label for="correction-subject">Subject / paper</label><InputText id="correction-subject" :model-value="correctionForm.subject_name" readonly/></div>
          <div class="form-field"><label for="correction-status">Subject result</label><Select :disabled="resultReadOnly" input-id="correction-status" aria-label="Subject result" v-model="correctionForm.result_status" :options="['PASS','FAIL','ABSENT']"/></div>
          <div class="form-field"><label for="correction-maximum">Maximum marks</label><InputNumber input-id="correction-maximum" v-model="correctionForm.maximum_marks" :min="0" :max-fraction-digits="2"/></div>
          <div class="form-field"><label for="correction-marks">Marks obtained</label><InputNumber input-id="correction-marks" v-model="correctionForm.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="correctionForm.result_status==='ABSENT'"/></div>
          <div class="form-field"><label for="correction-overall">Overall result</label><InputText id="correction-overall" :model-value="correctionOverall" readonly/></div>
          <div class="form-field"><label for="correction-date">Result declaration date</label><input id="correction-date" v-model="correctionForm.result_declared_on" type="date"/></div>
          <div v-if="!resultReadOnly" class="form-field wide-field"><label for="correction-reason">Correction reason <span class="required">*</span></label><Textarea id="correction-reason" v-model="correctionForm.reason" rows="3" auto-resize maxlength="500" required/></div>
        </fieldset>
        <section class="account-history-section">
          <h3>Correction history <span>({{ correctionHistory.length }})</span></h3>
          <div v-for="item in correctionHistory" :key="item.id" class="correction-history-item">
            <strong>{{ formatIst(item.corrected_at) }} · {{ item.reason }}</strong>
            <details><summary>Before</summary><pre>{{ snapshotText(item.before_snapshot) }}</pre></details>
            <details><summary>After</summary><pre>{{ snapshotText(item.after_snapshot) }}</pre></details>
          </div>
          <p v-if="!correctionHistory.length" class="field-hint">No corrections recorded for this attempt.</p>
        </section>
        <div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>
        <div class="form-actions"><Button :label="resultReadOnly ? 'Close' : 'Cancel'" severity="secondary" type="button" @click="correctionDialogVisible=false"/><Button v-if="!resultReadOnly" label="Save correction" icon="pi pi-save" type="submit" :loading="correctionSaving"/></div>
      </form>
    </Dialog>
  </section>
</template>
