<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'

const activeTab = ref('attempts')
const enrollments = ref([])
const attempts = ref([])
const certificates = ref([])
const loading = ref(false)
const registerError = ref('')
const saving = ref(false)
const error = ref('')
const notice = ref('')
const dialogVisible = ref(false)
const dialogMode = ref('attempt')
const correctionDialogVisible = ref(false)
const correctionSaving = ref(false)
const resultReadOnly = ref(false)
const correctionHistory = ref([])
const correctionSubjects = ref([])
const correctionForm = reactive({ enrollment_id: '', attempt_id: '', subject_result_id: '', subject_name: '', result_status: 'PENDING', maximum_marks: null, marks_obtained: null, result_declared_on: '', reason: '' })
const form = reactive({ enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', subjects: [] })

const route = useRoute()
const base = computed(() => !route.path.startsWith('/ui') && session.activeInstitute?.id ? `/api/institutes/${session.activeInstitute.id}` : null)
const allowedEnrollments = computed(() => enrollments.value.filter(item => dialogMode.value === 'attempt' ? item.status === 'ACTIVE' : ['ACTIVE','COMPLETED'].includes(item.status)))
const courseYearOptions = computed(() => {
  const selected = enrollments.value.find(item => Number(item.id) === Number(form.enrollment_id))
  return selected && Number(selected.duration_months) > 12 ? [1, 2] : [1]
})
const aggregateResult = computed(() => {
  const statuses = form.subjects.map(item => item.result_status)
  if (!statuses.length || statuses.includes('PENDING')) return 'PENDING'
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
watch(correctionOverall, value => {
  if (value === 'PENDING') correctionForm.result_declared_on = ''
})

async function loadAll() {
  if (!base.value) return
  registerError.value = ''
  loading.value = true
  error.value = ''
  try {
    const [enrollmentData, attemptData, certificateData] = await Promise.all([
      session.permissions.includes('institute.view') ? apiGet(`${base.value}/enrollments`) : { data: [] },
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
  return row.enrollment_status !== 'ACTIVE' || issuedEnrollments.value.has(row.enrollment_id)
    || latestResults.value.get(`${row.enrollment_id}/${row.course_year}`)?.id !== row.id
}
function eligibility(record) {
  if (record.issue_status === 'ISSUED') return 'Issued'
  const enrollment = enrollments.value.find(row => row.id === record.enrollment_id)
  if (!enrollment) return 'Checked on issue'
  if (!['ACTIVE', 'COMPLETED'].includes(enrollment.status)) return 'Enrollment inactive'
  const years = Number(enrollment.duration_months) > 12 ? [1, 2] : [1]
  return years.every(year => latestResults.value.get(`${enrollment.id}/${year}`)?.result_status === 'PASS')
    ? 'Eligible' : 'Passing result required'
}
function enrollmentLabel(row) { return `#${row.id} · ${row.full_name} · ${row.trade_name} · ${row.batch_code}` }
function addSubject() { form.subjects.push({ subject_name: '', maximum_marks: null, marks_obtained: null, result_status: 'PENDING' }) }
function openAttempt() {
  Object.assign(form, { enrollment_id: '', course_year: 1, exam_date: '', result_declared_on: '', remarks: '', subjects: [] })
  addSubject()
  dialogMode.value = 'attempt'
  error.value = ''
  dialogVisible.value = true
}
function openCertificate() {
  Object.assign(form, { enrollment_id: '', remarks: '', certificate_number: '', issued_on: '' })
  dialogMode.value = 'certificate'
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
  if (correctionOverall.value !== 'PENDING' && !correctionForm.result_declared_on) {
    error.value = 'Add a result declaration date for a decided result.'
    return
  }
  if (correctionOverall.value === 'PENDING' && correctionForm.result_declared_on) {
    error.value = 'Clear the declaration date while the result is pending.'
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

function openIssue(certificate) {
  Object.assign(form, { enrollment_id: certificate.enrollment_id, certificate_number: '', issued_on: '', remarks: certificate.remarks || '' })
  dialogMode.value = 'issue'
  error.value = ''
  dialogVisible.value = true
}

function validateAttempt() {
  if (!form.enrollment_id) return 'Choose an enrollment.'
  if (!form.subjects.length || form.subjects.some(item => !item.subject_name.trim())) return 'Enter a subject name for every row.'
  for (const subject of form.subjects) {
    if (subject.maximum_marks != null && Number(subject.maximum_marks) < 0) return 'Maximum marks cannot be negative.'
    if (subject.marks_obtained != null && Number(subject.marks_obtained) < 0) return 'Obtained marks cannot be negative.'
    if (subject.maximum_marks != null && subject.result_status !== 'ABSENT' && subject.marks_obtained != null && Number(subject.marks_obtained) > Number(subject.maximum_marks)) return 'Obtained marks cannot exceed maximum marks.'
  }
  if (aggregateResult.value === 'PENDING' && form.result_declared_on) return 'Pending results cannot have a declaration date.'
  if (aggregateResult.value !== 'PENDING' && !form.result_declared_on) return 'Add the result declaration date.'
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
      })
      notice.value = 'Exam attempt recorded. The server assigned its attempt number and type.'
      activeTab.value = 'attempts'
    } else if (dialogMode.value === 'certificate') {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate`, { remarks: form.remarks || null })
      notice.value = 'Certificate record created as NOT_ISSUED.'
      activeTab.value = 'certificates'
    } else {
      await apiMutate(`${base.value}/enrollments/${enrollmentId}/certificate/issue`, {
        certificate_number: form.certificate_number.trim(), issued_on: form.issued_on,
        remarks: form.remarks || null,
      })
      notice.value = 'Certificate issued.'
      activeTab.value = 'certificates'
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
    <div class="page-heading"><div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> Examinations</p><h1>Exams & certificates</h1><p class="page-subtitle">Record subject outcomes, preserve supplementary attempts and manage CTS certificates.</p></div><Tag value="Connected to backend" severity="success" /></div>
    <div class="erp-command-bar"><div class="command-context"><i class="pi pi-graduation-cap"></i><strong>{{ activeTab === 'attempts' ? 'Exam attempts' : 'CTS certificates' }}</strong><span class="command-count">{{ registerError ? 'Register unavailable' : loading ? 'Loading…' : activeTab === 'attempts' ? `${attempts.length} results` : `${certificates.length} records` }}</span></div><div v-if="base" class="command-actions"><Button label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadAll" /><Button v-if="activeTab === 'attempts'" :disabled="!session.permissions.includes('examination.manage')" label="Record attempt" icon="pi pi-plus" @click="openAttempt" /><Button v-else :disabled="!session.permissions.includes('examination.manage')" label="Create certificate record" icon="pi pi-plus" @click="openCertificate" /></div></div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div><div v-if="error && !dialogVisible" class="notice error-notice" role="alert">{{ error }}</div>
    <div class="section-menu" role="tablist" aria-label="Exams and certificates"><button type="button" role="tab" :aria-selected="activeTab==='attempts'" :class="['section-button',{selected:activeTab==='attempts'}]" @click="activeTab='attempts'">Exam attempts</button><button type="button" role="tab" :aria-selected="activeTab==='certificates'" :class="['section-button',{selected:activeTab==='certificates'}]" @click="activeTab='certificates'">CTS certificates</button></div>
    <div v-if="registerError" class="notice error-notice" role="alert">{{ registerError }}</div>
    <section v-else-if="activeTab==='attempts'" class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Attempt and paper results</h2><p>Overall results are derived from the subject outcomes and checked by the backend.</p></div></div><DataTable :value="attempts" :loading="loading" responsive-layout="scroll" class="erp-table"><Column field="enrollment_id" header="Enrollment"/><Column field="full_name" header="Trainee"/><Column field="course_year" header="Course year"/><Column field="attempt_number" header="Attempt"/><Column field="attempt_type" header="Type"/><Column field="subject_name" header="Subject"/><Column field="subject_result" header="Subject result"/><Column field="result_status" header="Overall result"/><Column field="result_declared_on" header="Declared"/><Column header="Actions"><template #body="{data}"><Button v-if="session.permissions.includes('examination.manage') && data.subject_result_id" :label="correctionLocked(data) ? 'View result' : 'Correct result'" :icon="correctionLocked(data) ? 'pi pi-eye' : 'pi pi-pencil'" size="small" severity="secondary" @click="openCorrection(data)"/></template></Column><template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>No exam attempts yet</strong><span>Choose an active enrollment to record its main or supplementary attempt.</span></div></template></DataTable></section>
    <section v-else class="erp-list-panel"><div class="erp-list-toolbar"><div><h2>Certificate register</h2><p>Certificate issue eligibility is verified by the backend against required passing results.</p></div></div><DataTable :value="certificates" :loading="loading" responsive-layout="scroll" class="erp-table"><Column field="enrollment_id" header="Enrollment"/><Column field="full_name" header="Trainee"/><Column field="certificate_type" header="Type"/><Column field="issue_status" header="Status"/><Column header="Eligibility"><template #body="{data}">{{ eligibility(data) }}</template></Column><Column field="certificate_number" header="Certificate number"/><Column field="issued_on" header="Issued on"/><Column header="Actions"><template #body="{data}"><Button v-if="session.permissions.includes('certificate.issue') && data.issue_status==='NOT_ISSUED'" :disabled="!['Eligible', 'Checked on issue'].includes(eligibility(data))" label="Issue certificate" icon="pi pi-check" size="small" @click="openIssue(data)"/></template></Column><template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>No certificate records yet</strong><span>Create a NOT_ISSUED record before issuing a certificate.</span></div></template></DataTable></section>
    <div v-if="!registerError" class="erp-list-footer"><span>{{ activeTab==='attempts' ? attempts.length : certificates.length }} saved records</span><span>Server authorization and eligibility checks apply</span></div>

    <Dialog v-model:visible="dialogVisible" modal :header="dialogMode==='attempt'?'Record exam attempt':dialogMode==='certificate'?'Create certificate record':'Issue CTS certificate'" :style="{width:'min(900px,95vw)'}" :breakpoints="{'640px':'96vw'}">
      <form class="details-form" novalidate @submit.prevent="submit">
        <div v-if="dialogMode==='attempt'" class="form-grid">
          <div class="form-field wide-field"><label for="exam-enrollment">Active enrollment <span class="required">*</span></label><Select id="exam-enrollment" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" placeholder="Choose a trainee"/><small class="field-hint">Supplementary attempts are accepted only for previously failed or absent papers.</small></div>
          <div class="form-field"><label for="course-year">Course year</label><Select id="course-year" v-model="form.course_year" :options="courseYearOptions.map(year=>({label:`Year ${year}`,value:year}))" option-label="label" option-value="value"/></div>
          <div class="form-field"><label for="exam-date">Exam date</label><input id="exam-date" v-model="form.exam_date" type="date"/></div>
          <div class="form-field"><label>Overall result</label><InputText :model-value="aggregateResult" readonly/></div>
          <div class="form-field"><label for="result-date">Result declaration date</label><input id="result-date" v-model="form.result_declared_on" type="date" :disabled="aggregateResult==='PENDING'"/></div>
          <div class="form-field wide-field"><label for="exam-remarks">Remarks</label><Textarea id="exam-remarks" v-model="form.remarks" rows="2" auto-resize/></div>
        </div>
        <div v-if="dialogMode==='attempt'" class="subject-editor"><div class="workspace-section-heading"><h3>Subject outcomes</h3><Button label="Add subject" icon="pi pi-plus" severity="secondary" type="button" @click="addSubject"/></div><div v-for="(subject,index) in form.subjects" :key="index" class="subject-row"><div class="form-field"><label :for="`subject-${index}`">Subject / paper</label><InputText :id="`subject-${index}`" v-model="subject.subject_name" required/></div><div class="form-field"><label :for="`max-${index}`">Maximum marks</label><InputNumber :id="`max-${index}`" v-model="subject.maximum_marks" :min="0" :max-fraction-digits="2"/></div><div class="form-field"><label :for="`marks-${index}`">Marks obtained</label><InputNumber :id="`marks-${index}`" v-model="subject.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="subject.result_status==='ABSENT'"/></div><div class="form-field"><label :for="`result-${index}`">Result</label><Select :id="`result-${index}`" v-model="subject.result_status" :options="['PENDING','PASS','FAIL','ABSENT']"/></div><Button v-if="form.subjects.length>1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove subject ${index+1}`" @click="form.subjects.splice(index,1)"/></div></div>
        <div v-else class="form-grid"><div class="form-field wide-field"><label for="certificate-enrollment">Enrollment <span class="required">*</span></label><Select id="certificate-enrollment" :disabled="dialogMode==='issue'" v-model="form.enrollment_id" :options="allowedEnrollments" :option-label="enrollmentLabel" option-value="id" placeholder="Choose a trainee"/></div><div v-if="dialogMode==='issue'" class="form-field"><label for="certificate-number">Certificate number <span class="required">*</span></label><InputText id="certificate-number" v-model="form.certificate_number" required/></div><div v-if="dialogMode==='issue'" class="form-field"><label for="issued-on">Issue date <span class="required">*</span></label><input id="issued-on" v-model="form.issued_on" type="date" required/></div><div class="form-field wide-field"><label for="certificate-remarks">Remarks</label><Textarea id="certificate-remarks" v-model="form.remarks" rows="2" auto-resize/></div></div>
        <div v-if="error && dialogVisible" class="notice error-notice" role="alert">{{ error }}</div><div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="dialogVisible=false"/><Button :label="dialogMode==='attempt'?'Save attempt':dialogMode==='certificate'?'Create record':'Issue certificate'" icon="pi pi-save" type="submit" :loading="saving"/></div>
      </form>
    </Dialog>
    <Dialog v-model:visible="correctionDialogVisible" modal :header="resultReadOnly ? 'Exam result' : 'Correct exam result'" :style="{width:'min(900px,95vw)'}" :breakpoints="{'640px':'96vw'}">
      <form class="details-form" @submit.prevent="submitCorrection">
        <div class="notice" role="note">Correct only the latest attempt for an active enrollment. The backend recalculates the overall outcome and retains before/after snapshots with your reason.</div>
        <fieldset class="form-grid correction-fields" :disabled="resultReadOnly">
          <div class="form-field wide-field"><label>Subject / paper</label><InputText :model-value="correctionForm.subject_name" readonly/></div>
          <div class="form-field"><label for="correction-status">Subject result</label><Select :disabled="resultReadOnly" id="correction-status" v-model="correctionForm.result_status" :options="['PENDING','PASS','FAIL','ABSENT']"/></div>
          <div class="form-field"><label for="correction-maximum">Maximum marks</label><InputNumber id="correction-maximum" v-model="correctionForm.maximum_marks" :min="0" :max-fraction-digits="2"/></div>
          <div class="form-field"><label for="correction-marks">Marks obtained</label><InputNumber id="correction-marks" v-model="correctionForm.marks_obtained" :min="0" :max-fraction-digits="2" :disabled="correctionForm.result_status==='ABSENT'"/></div>
          <div class="form-field"><label>Overall result</label><InputText :model-value="correctionOverall" readonly/></div>
          <div class="form-field"><label for="correction-date">Result declaration date</label><input id="correction-date" v-model="correctionForm.result_declared_on" type="date" :disabled="correctionOverall==='PENDING'"/></div>
          <div v-if="!resultReadOnly" class="form-field wide-field"><label for="correction-reason">Correction reason <span class="required">*</span></label><Textarea id="correction-reason" v-model="correctionForm.reason" rows="3" auto-resize maxlength="500" required/></div>
        </fieldset>
        <section class="account-history-section">
          <h3>Correction history <span>({{ correctionHistory.length }})</span></h3>
          <div v-for="item in correctionHistory" :key="item.id" class="correction-history-item">
            <strong>{{ item.corrected_at }} · {{ item.reason }}</strong>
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
