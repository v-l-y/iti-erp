<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { session } from '../lib/session'

const props = defineProps({ definition: { type: Object, required: true } })
const route = useRoute()
const module = computed(() => props.definition)
const selected = ref('')
const form = ref({})
const dialogVisible = ref(false)
const preview = ref(false)
const errors = ref({})
const records = ref([])
const loading = ref(false)
const saving = ref(false)
const apiError = ref('')
const notice = ref('')
const referenceOptions = ref({})
const detailRecord = ref(null)
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detailSections = computed(() => Object.entries(detailRecord.value || {}).filter(([, rows]) => Array.isArray(rows)))
const previewMode = computed(() => route.path.startsWith('/ui'))
const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const previewFields = computed(() => section.value.fields.filter(f => String(form.value[f.name] ?? '').trim() !== '').map(f => ({ label: f.label, value: String(form.value[f.name]) })))
const endpoint = computed(() => {
  const configured = section.value.endpoint
  return typeof configured === 'function' ? configured(session.activeInstitute?.id) : configured
})
const columns = computed(() => {
  const row = records.value[0]
  if (!row) return []
  const hidden = new Set(['created_at', 'updated_at', 'institute_id'])
  return Object.keys(row).filter(key => !hidden.has(key)).slice(0, 7)
})

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) defaults[f.name] = f.defaultValue ?? ''
  form.value = defaults
  errors.value = {}
  preview.value = false
  apiError.value = ''
  notice.value = ''
}
async function loadRecords() {
  records.value = []
  referenceOptions.value = {}
  apiError.value = ''
  if (!endpoint.value || previewMode.value || section.value.writeOnly) return
  loading.value = true
  try {
    const dynamicFields = section.value.fields.filter(item => item.optionsFrom)
    const paths = [...new Set([endpoint.value, ...dynamicFields.map(item => {
      const path = item.optionsFrom.endpoint
      return typeof path === 'function' ? path(session.activeInstitute?.id) : path
    })].filter(Boolean))]
    const responses = await Promise.all(paths.map(path => apiGet(path)))
    const resultByPath = Object.fromEntries(paths.map((path, index) => [path, responses[index]]))
    records.value = Array.isArray(resultByPath[endpoint.value]?.data) ? resultByPath[endpoint.value].data : []
    for (const item of dynamicFields) {
      const source = item.optionsFrom
      const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
      const rows = resultByPath[path]?.data || []
      referenceOptions.value[item.name] = rows.filter(row => !source.filter || source.filter(row)).map(row => ({ label: source.label(row), value: row[source.value || 'id'] }))
    }
  } catch (error) {
    apiError.value = error.message
  } finally {
    loading.value = false
  }
}
function optionsFor(field) {
  return referenceOptions.value[field.name] || (field.options || []).map(value => ({ label: value, value }))
}
watch(() => [props.definition, route.query.tab], () => {
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested) ? requested : module.value.sections[0].id
  initForm()
}, { immediate: true })
watch(() => [selected.value, session.activeInstitute?.id, route.path], loadRecords, { immediate: true })
function pick(id) { selected.value = id; initForm() }
function openForm() { initForm(); dialogVisible.value = true }
function validate() {
  const found = {}
  for (const f of section.value.fields) {
    const raw = form.value[f.name]
    const value = raw instanceof Date ? raw.toISOString() : String(raw ?? '').trim()
    if (f.required && !value) found[f.name] = 'This field is required'
    if (value && f.type === 'number' && !Number.isFinite(Number(raw))) found[f.name] = 'Enter a valid number'
    if (value && f.type === 'number' && Number(raw) < 0) found[f.name] = 'Must not be negative'
    if (f.name === 'pin_code' && value && !/^\d{6}$/.test(value)) found[f.name] = 'Enter a six-digit PIN code'
    if (f.name === 'mobile_number' && value && !/^\d{10}$/.test(value)) found[f.name] = 'Enter a 10-digit mobile number'
    if (f.name === 'uid_number' && value && !/^[1-9]\d{11}$/.test(value)) found[f.name] = 'Enter a valid 12-digit UID'
    if (f.name === 'state_registration_number' && value && !/^[A-Za-z0-9]+$/.test(value)) found[f.name] = 'Use letters and numbers only'
    if (f.type === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) found[f.name] = 'Enter a valid email address'
    if (['full_name','father_guardian_name','mother_name'].includes(f.name) && value.length > 99) found[f.name] = 'Use 99 characters or fewer'
    if (f.name === 'pwd_category' && ['Yes','YES',true,1].includes(form.value.has_disability) && !value) found[f.name] = 'Select a PWD category'
    if (f.name === 'pwd_category' && ['No','NO',false,0].includes(form.value.has_disability) && value) found[f.name] = 'Clear the PWD category when disability is No'
  }
  const values = form.value
  if (section.value.id === 'verification' && values.verification_status === 'VERIFIED' && !String(values.prn || '').trim()) found.prn = 'PRN is required for a verified trainee'
  if (section.value.id === 'verification') {
    if (values.admission_status === 'PENDING' && values.decision_on) found.decision_on = 'A pending application cannot have a decision date'
    if (values.admission_status !== 'PENDING' && !values.decision_on) found.decision_on = 'A decision date is required'
  }
  if (section.value.id === 'attempts') {
    const number = Number(values.attempt_number)
    if (number === 1 && values.attempt_type !== 'MAIN') found.attempt_type = 'Attempt 1 must be MAIN'
    if (number > 1 && values.attempt_type !== 'SUPPLEMENTARY') found.attempt_type = 'Later attempts must be SUPPLEMENTARY'
    if (values.result_status === 'PENDING' && values.result_declared_on) found.result_declared_on = 'Pending results must not have a declaration date'
    if (values.result_status && values.result_status !== 'PENDING' && !values.result_declared_on) found.result_declared_on = 'A declared result requires a declaration date'
  }
  if (section.value.id === 'certificates') {
    const issueFields = ['certificate_number','issued_on','issued_by']
    if (values.issue_status === 'ISSUED') for (const name of issueFields) if (!String(values[name] || '').trim()) found[name] = 'Required when the certificate is issued'
    if (values.issue_status === 'NOT_ISSUED') for (const name of issueFields) if (values[name]) found[name] = 'Clear issue details while status is NOT_ISSUED'
  }
  if (section.value.id === 'receipts') {
    if (values.status === 'ISSUED' && (values.voided_at || values.void_reason)) {
      if (values.voided_at) found.voided_at = 'An issued receipt cannot have a void date'
      if (values.void_reason) found.void_reason = 'An issued receipt cannot have a void reason'
    }
    if (values.status === 'VOID' && !values.voided_at) found.voided_at = 'A void receipt requires a void date'
  }
  if (section.value.id === 'payments') {
    const drawer = String(values.cash_drawer_session_id || '').trim()
    if (values.payment_method === 'CASH' && !drawer) found.cash_drawer_session_id = 'Cash payments require an open drawer session'
    if (values.payment_method && values.payment_method !== 'CASH' && drawer) found.cash_drawer_session_id = 'Only cash payments use a drawer session'
  }
  if (section.value.id === 'refunds') {
    const drawer = String(values.cash_drawer_session_id || '').trim()
    if (values.refund_method === 'CASH' && values.status === 'PAID' && !drawer) found.cash_drawer_session_id = 'A paid cash refund requires an open drawer session'
    if (values.refund_method && values.refund_method !== 'CASH' && drawer) found.cash_drawer_session_id = 'Only cash refunds use a drawer session'
  }
  if (section.value.validate) {
    for (const [name, message] of Object.entries(section.value.validate(values))) if (message) found[name] = message
  }
  errors.value = found
  preview.value = !Object.keys(found).length
  return !Object.keys(found).length
}
function apiValue(value) {
  if (value instanceof Date) {
    const year = value.getFullYear()
    const month = String(value.getMonth() + 1).padStart(2, '0')
    const day = String(value.getDate()).padStart(2, '0')
    return `${year}-${month}-${day}`
  }
  return value
}
async function submitForm() {
  if (!validate()) return
  if (!endpoint.value || previewMode.value) return
  saving.value = true
  apiError.value = ''
  try {
    const values = Object.fromEntries(Object.entries(form.value).map(([key, value]) => [key, apiValue(value)]))
    const payload = section.value.toPayload ? section.value.toPayload(values) : values
    const submitPath = section.value.submitEndpoint
      ? section.value.submitEndpoint(values, session.activeInstitute?.id)
      : endpoint.value
    const result = await apiMutate(submitPath, payload)
    dialogVisible.value = false
    notice.value = result?.id ? `Saved as record #${result.id}.` : 'Changes saved.'
    if (section.value.afterSave) await section.value.afterSave()
    await loadRecords()
  } catch (error) {
    apiError.value = error.message
  } finally {
    saving.value = false
  }
}
async function runAction(row, action) {
  if (action.detailsEndpoint) {
    detailLoading.value = true
    detailError.value = ''
    detailVisible.value = true
    try {
      const path = action.detailsEndpoint(row, session.activeInstitute?.id)
      const result = await apiGet(path)
      detailRecord.value = result?.data || {}
    } catch (error) {
      detailRecord.value = null
      detailError.value = error.message
    } finally {
      detailLoading.value = false
    }
    return
  }
  if (action.confirm && !window.confirm(action.confirm(row))) return
  apiError.value = ''
  notice.value = ''
  try {
    const path = action.endpoint(row, session.activeInstitute?.id)
    const result = await apiMutate(path, action.payload ? action.payload(row) : {})
    notice.value = result?.status ? `${action.label}: ${result.status}.` : `${action.label} completed.`
    await loadRecords()
  } catch (error) {
    apiError.value = error.message
  }
}
</script>

<template>
  <section class="module-page">
    <div class="page-heading">
      <div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> {{ module.title }}</p><h1>{{ module.title }}</h1><p class="page-subtitle">{{ module.subtitle }}</p></div>
      <Tag :value="module.readiness || 'UI preview'" severity="secondary" />
    </div>
    <div class="erp-command-bar">
      <div class="command-context"><i class="pi pi-table"></i><strong>{{ section.label }}</strong><span class="command-count">{{ previewMode ? 'Preview only' : (loading ? 'Loading…' : `${records.length} records`) }}</span></div>
      <div class="command-actions"><Button v-if="section.endpoint && !previewMode" label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadRecords" /><Button label="New record" icon="pi pi-plus" :disabled="Boolean(section.readOnly && !previewMode)" @click="openForm" /></div>
    </div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div>
    <div v-if="apiError" class="notice error-notice" role="alert">{{ apiError }}</div>
    <div class="erp-record-layout">
      <aside class="section-menu" :aria-label="module.title + ' sections'">
        <p class="section-label">{{ module.title }}</p>
        <button v-for="item in module.sections" :key="item.id" type="button" :class="['section-button',{selected:section.id===item.id}]" :aria-current="section.id===item.id?'page':undefined" @click="pick(item.id)">
          <i class="pi pi-folder section-menu-icon"></i><span>{{ item.label }}</span><i class="pi pi-angle-right section-chevron"></i>
        </button>
      </aside>
      <section class="erp-list-panel">
        <div class="erp-list-toolbar"><div><h2>{{ section.title }}</h2><p>{{ section.description }}</p></div><span class="table-filter-hint"><i class="pi pi-database"></i> {{ endpoint && !previewMode ? 'Live institute data' : 'Local preview' }}</span></div>
        <DataTable :value="records" class="erp-table" :row-hover="true" responsive-layout="scroll" :loading="loading">
          <Column v-for="column in columns" :key="column" :field="column" :header="column.replaceAll('_',' ')" />
          <Column v-if="section.rowActions?.length" header="Actions"><template #body="{ data }"><Button v-for="action in section.rowActions.filter(item => !item.when || item.when(data))" :key="action.label" :label="action.label" :icon="action.icon" size="small" severity="secondary" @click="runAction(data, action)" /></template></Column>
          <template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>{{ previewMode ? 'Preview has no saved records' : (endpoint ? 'No records found' : 'This workflow is not connected yet') }}</strong><span>{{ previewMode ? 'Open the protected workspace to work with saved records.' : (endpoint ? (section.readOnly ? 'Saved history will appear here.' : 'Create the first record for this institute.') : 'This workflow needs a backend endpoint before it can save records.') }}</span><Button v-if="endpoint && !previewMode && !section.readOnly" label="Create record" icon="pi pi-plus" severity="secondary" @click="openForm" /></div></template>
        </DataTable>
        <div class="erp-list-footer"><span>{{ records.length }} saved records</span><span>{{ endpoint && !previewMode ? 'Connected to backend' : 'Local preview · no database connection' }}</span></div>
      </section>
    </div>
    <Dialog v-model:visible="dialogVisible" modal :header="'New ' + section.title" :style="{ width: 'min(860px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="dialog-context"><i class="pi pi-file-edit"></i><span>{{ section.description }}</span></div>
      <form class="details-form" novalidate @submit.prevent="submitForm">
        <div class="form-grid">
          <div v-for="field in section.fields" :key="section.id + field.name" :class="['form-field', { 'wide-field': field.type === 'textarea' }]">
            <label :for="section.id + '-' + field.name">{{ field.label }} <span v-if="field.required" class="required">*</span></label>
            <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :invalid="Boolean(errors[field.name])" />
            <Select v-else-if="field.type==='select'" :id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" option-label="label" option-value="value" placeholder="Select an option" :invalid="Boolean(errors[field.name])" />
            <InputNumber v-else-if="field.type==='number'" :id="section.id+'-'+field.name" v-model="form[field.name]" :min="0" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:0" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" />
            <DatePicker v-else-if="field.type==='date'" :id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" show-icon :invalid="Boolean(errors[field.name])" />
            <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.hint||undefined" :readonly="field.readOnly" :invalid="Boolean(errors[field.name])" />
            <small v-if="errors[field.name]" class="field-error">{{ errors[field.name] }}</small><small v-else-if="field.hint" class="field-hint">{{ field.hint }}</small>
          </div>
        </div>
        <div v-if="preview" class="erp-draft-review" aria-live="polite"><strong><i class="pi pi-check-circle"></i> {{ endpoint && !previewMode ? 'Ready to save' : 'Draft reviewed' }}</strong><span>{{ endpoint && !previewMode ? 'Validation passed. Saving will submit this record to the institute API.' : 'Validation passed. This preview has not been saved or submitted.' }}</span><dl class="preview-grid"><div v-for="item in previewFields" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div></dl></div>
        <div class="form-actions"><Button label="Close" severity="secondary" type="button" @click="dialogVisible=false" /><Button :label="endpoint && !previewMode ? 'Save record' : 'Review draft'" :icon="endpoint && !previewMode ? 'pi pi-save' : 'pi pi-check'" type="submit" :loading="saving" /></div>
      </form>
    </Dialog>
    <Dialog v-model:visible="detailVisible" modal header="Fee account history" :style="{ width: 'min(1100px, 96vw)' }" :breakpoints="{ '640px': '98vw' }">
      <div v-if="detailLoading" class="loading-state">Loading account history…</div>
      <div v-else-if="detailError" class="notice error-notice" role="alert">{{ detailError }}</div>
      <div v-else-if="detailRecord" class="account-history">
        <section v-if="detailRecord.account" class="account-history-summary"><h3>Account summary</h3><dl class="access-summary"><div v-for="(value,key) in detailRecord.account" :key="key"><dt>{{ key.replaceAll('_',' ') }}</dt><dd>{{ value ?? '—' }}</dd></div></dl></section>
        <section v-for="([name,rows]) in detailSections" :key="name" class="account-history-section"><h3>{{ name.replaceAll('_',' ') }} <span>({{ rows.length }})</span></h3><DataTable v-if="rows.length" :value="rows" responsive-layout="scroll" class="erp-table"><Column v-for="column in Object.keys(rows[0])" :key="column" :field="column" :header="column.replaceAll('_',' ')"/></DataTable><p v-else class="field-hint">No {{ name.replaceAll('_',' ') }} recorded.</p></section>
      </div>
    </Dialog>
  </section>
</template>
