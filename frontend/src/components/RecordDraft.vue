<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'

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
const listError = ref('')
const invalidDates = ref({})
const notice = ref('')
const referenceOptions = ref({})
const detailRecord = ref(null)
const detailTitle = ref('')
let loadVersion = 0
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const detailSections = computed(() => Object.entries(detailRecord.value || {}).filter(([, rows]) => Array.isArray(rows)))
const previewMode = computed(() => route.path.startsWith('/ui'))
const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const canCreate = computed(() => {
  if (section.value.readOnly) return false
  if (previewMode.value) return true
  const permission = section.value.writePermission || module.value.writePermission
  return Boolean(endpoint.value) && (!permission || [permission].flat().some(can))
})
const previewFields = computed(() => section.value.fields.filter(f => String(form.value[f.name] ?? '').trim() !== '').map(f => ({ label: f.label, value: String(form.value[f.name]) })))
const endpoint = computed(() => {
  const configured = section.value.endpoint
  return typeof configured === 'function' ? configured(session.activeInstitute?.id) : configured
})
const columns = computed(() => {
  const row = records.value[0]
  if (!row) return []
  if (section.value.columns) return section.value.columns
  const hidden = new Set(['created_at', 'updated_at', 'institute_id'])
  const keys = Object.keys(row).filter(key => !hidden.has(key))
  return keys.filter((key, index) => index < 7 || key === 'status' || key.endsWith('_status'))
})

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) defaults[f.name] = f.defaultValue ?? ''
  invalidDates.value = {}
  form.value = defaults
  errors.value = {}
  preview.value = false
  apiError.value = ''
  notice.value = ''
}
async function loadRecords() {
  listError.value = ''
  const version = ++loadVersion
  loading.value = false
  records.value = []
  referenceOptions.value = {}
  apiError.value = ''
  if (!endpoint.value || previewMode.value || section.value.writeOnly) return
  loading.value = true
  try {
    const dynamicFields = canCreate.value ? section.value.fields.filter(item => item.optionsFrom) : []
    const paths = [...new Set([endpoint.value, ...dynamicFields.map(item => {
      const path = item.optionsFrom.endpoint
      return typeof path === 'function' ? path(session.activeInstitute?.id) : path
    })].filter(Boolean))]
    const responses = await Promise.allSettled(paths.map(path => apiGet(path)))
    if (version !== loadVersion) return
    if (responses[0].status === 'rejected') throw responses[0].reason
    const resultByPath = Object.fromEntries(paths.map((path, index) => [path, responses[index].value]))
    const failedLookup = responses.find(result => result.status === 'rejected')
    if (failedLookup) apiError.value = failedLookup.reason.message
    records.value = Array.isArray(resultByPath[endpoint.value]?.data) ? resultByPath[endpoint.value].data : []
    for (const item of dynamicFields) {
      const source = item.optionsFrom
      const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
      const rows = resultByPath[path]?.data || []
      referenceOptions.value[item.name] = rows.filter(row => !source.filter || source.filter(row)).map(row => ({ label: source.label(row), value: row[source.value || 'id'], source: row }))
    }
  } catch (error) {
    if (version === loadVersion) listError.value = error.message
  } finally {
    if (version === loadVersion) loading.value = false
  }
}
function optionsFor(field) {
  if (field.dependentOptions) return field.dependentOptions(form.value, referenceOptions.value)
  return referenceOptions.value[field.name] || (typeof field.options === 'function' ? field.options() : field.options || []).map(value => ({ label: value, value }))
}
watch(() => section.value.fields.filter(field => field.dependentOptions).map(field => ({
  name: field.name, options: optionsFor(field),
})), fields => {
  for (const { name, options } of fields) {
    if (!options.some(option => option.value === form.value[name])) {
      form.value[name] = options.length === 1 ? options[0].value : ''
    }
  }
})
watch(() => [props.definition, route.query.tab], () => {
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested) ? requested : module.value.sections[0].id
  initForm()
}, { immediate: true })
watch(() => [selected.value, session.activeInstitute?.id, route.path], loadRecords, { immediate: true })
function pick(id) { selected.value = id; initForm() }
function openForm() { initForm(); dialogVisible.value = true }
function checkTypedDate(name, event) {
  const text = event.target.value.trim()
  const date = form.value[name]
  const parts = text.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/)
  if (!text || (parts && date instanceof Date && +parts[1] === date.getDate()
    && +parts[2] === date.getMonth() + 1 && +parts[3] === date.getFullYear())) {
    delete invalidDates.value[name]
  } else {
    invalidDates.value[name] = text
  }
}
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
  if (section.value.validate) {
    for (const [name, message] of Object.entries(section.value.validate(values, referenceOptions.value))) if (message) found[name] = message
  }
  for (const name of Object.keys(invalidDates.value)) found[name] = `"${invalidDates.value[name]}" is invalid. Enter a date in DD/MM/YYYY format.`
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
  if (!canCreate.value || !validate()) return
  if (!endpoint.value || previewMode.value) return
  saving.value = true
  apiError.value = ''
  try {
    const values = Object.fromEntries(Object.entries(form.value).map(([key, value]) => [key, apiValue(value)]))
    const payload = section.value.toPayload ? section.value.toPayload(values, referenceOptions.value) : values
    const submitPath = section.value.submitEndpoint
      ? section.value.submitEndpoint(values, session.activeInstitute?.id)
      : endpoint.value
    const result = await apiMutate(submitPath, payload)
    dialogVisible.value = false
    notice.value = result?.id ? `Saved as record #${result.id}.` : 'Changes saved.'
    if (result?.batch_code) notice.value = `Batch ${result.batch_code} saved.`
    if (section.value.afterSave) await section.value.afterSave()
    await loadRecords()
  } catch (error) {
    preview.value = false
    errors.value = error.validationErrors || {}
    apiError.value = error.message
  } finally {
    saving.value = false
  }
}
async function runAction(row, action) {
  if (action.detailsEndpoint) {
    detailTitle.value = action.label
    detailLoading.value = true
    detailError.value = ''
    detailVisible.value = true
    try {
      const path = action.detailsEndpoint(row, session.activeInstitute?.id)
      const result = await apiGet(path)
      const data = result.data ?? result
      detailRecord.value = Array.isArray(data) ? { [action.label]: data } : data
    } catch (error) {
      detailRecord.value = null
      detailError.value = error.message
    } finally {
      detailLoading.value = false
    }
    return
  }
  if (action.confirm && !window.confirm(action.confirm(row))) return
  let dueDate = null
  if (action.collectDueDate && (typeof action.collectDueDate !== 'function' || action.collectDueDate(row))) {
    const response = window.prompt(
      'Next due date (YYYY-MM-DD). Required if this operation creates an outstanding balance without a due date. Leave blank to retain an existing date:',
      ''
    )
    if (response === null) return
    dueDate = response.trim() || null
    if (dueDate && !/^\d{4}-\d{2}-\d{2}$/.test(dueDate)) {
      apiError.value = 'Next due date must use YYYY-MM-DD.'
      return
    }
  }
  apiError.value = ''
  notice.value = ''
  try {
    const path = action.endpoint(row, session.activeInstitute?.id)
    const payload = action.payload ? action.payload(row) : {}
    if (dueDate) payload.next_due_date = dueDate
    const result = await apiMutate(path, payload)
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
      <div class="command-context"><i class="pi pi-table"></i><strong>{{ section.label }}</strong><span class="command-count">{{ listError ? 'Register unavailable' : previewMode ? 'Preview only' : (loading ? 'Loading…' : `${records.length} records`) }}</span></div>
      <div class="command-actions"><Button v-if="section.endpoint && !previewMode" label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadRecords" /><Button label="New record" icon="pi pi-plus" :disabled="!canCreate" @click="openForm" /></div>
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
        <div v-if="listError" class="notice error-notice" role="alert">{{ listError }}</div>
        <DataTable v-else :value="records" class="erp-table" :row-hover="true" responsive-layout="scroll" :loading="loading">
          <Column v-for="column in columns" :key="column" :field="column" :header="column.replaceAll('_',' ')" />
          <Column v-if="section.rowActions?.length" header="Actions"><template #body="{ data }"><Button v-for="action in section.rowActions.filter(item => (!item.permission || can(item.permission)) && (!item.when || item.when(data)))" :key="action.label" :label="action.label" :icon="action.icon" size="small" severity="secondary" @click="runAction(data, action)" /></template></Column>
          <template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>{{ previewMode ? 'Preview has no saved records' : (endpoint ? 'No records found' : 'This workflow is not connected yet') }}</strong><span>{{ previewMode ? 'Open the protected workspace to work with saved records.' : (endpoint ? (section.readOnly ? 'Saved history will appear here.' : 'Create the first record for this institute.') : 'This workflow needs a backend endpoint before it can save records.') }}</span><Button v-if="canCreate && !previewMode" label="Create record" icon="pi pi-plus" severity="secondary" @click="openForm" /></div></template>
        </DataTable>
        <div v-if="!listError" class="erp-list-footer"><span>{{ records.length }} saved records</span><span>{{ endpoint && !previewMode ? 'Connected to backend' : 'Local preview · no database connection' }}</span></div>
      </section>
    </div>
    <Dialog v-model:visible="dialogVisible" modal :header="'New ' + section.title" :style="{ width: 'min(860px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="dialog-context"><i class="pi pi-file-edit"></i><span>{{ section.description }}</span></div>
      <div v-if="apiError" class="notice error-notice" role="alert">{{ apiError }}</div>
      <form class="details-form" novalidate @submit.prevent="submitForm">
        <div class="form-grid">
          <div v-for="field in section.fields" :key="section.id + field.name" :class="['form-field', { 'wide-field': field.type === 'textarea' }]">
            <label :id="section.id + '-label-' + field.name" :for="section.id + '-' + field.name">{{ field.label }} <span v-if="field.required" class="required">*</span></label>
            <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :invalid="Boolean(errors[field.name])" />
            <Select :aria-labelledby="section.id + '-label-' + field.name" v-else-if="field.type==='select'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" option-label="label" option-value="value" placeholder="Select an option" :invalid="Boolean(errors[field.name])" />
            <InputNumber v-else-if="field.type==='number'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :min="0" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:0" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" />
            <DatePicker v-else-if="field.type==='date'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" @input="checkTypedDate(field.name, $event)" @update:model-value="delete invalidDates[field.name]" show-icon :invalid="Boolean(errors[field.name])" />
            <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.hint||undefined" :readonly="field.readOnly" :invalid="Boolean(errors[field.name])" />
            <small v-if="errors[field.name]" class="field-error">{{ errors[field.name] }}</small><small v-else-if="field.hint" class="field-hint">{{ field.hint }}</small>
          </div>
        </div>
        <div v-if="preview" class="erp-draft-review" aria-live="polite"><strong><i class="pi pi-check-circle"></i> {{ endpoint && !previewMode ? 'Ready to save' : 'Draft reviewed' }}</strong><span>{{ endpoint && !previewMode ? 'Validation passed. Saving will submit this record to the institute API.' : 'Validation passed. This preview has not been saved or submitted.' }}</span><dl class="preview-grid"><div v-for="item in previewFields" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div></dl></div>
        <div class="form-actions"><Button label="Close" severity="secondary" type="button" @click="dialogVisible=false" /><Button :label="endpoint && !previewMode ? 'Save record' : 'Review draft'" :icon="endpoint && !previewMode ? 'pi pi-save' : 'pi pi-check'" type="submit" :loading="saving" /></div>
      </form>
    </Dialog>
    <Dialog v-model:visible="detailVisible" modal :header="detailTitle" :style="{ width: 'min(1100px, 96vw)' }" :breakpoints="{ '640px': '98vw' }">
      <div v-if="detailLoading" class="loading-state">Loading records…</div>
      <div v-else-if="detailError" class="notice error-notice" role="alert">{{ detailError }}</div>
      <div v-else-if="detailRecord" class="account-history">
        <section v-if="detailRecord.account" class="account-history-summary"><h3>Account summary</h3><dl class="access-summary"><div v-for="(value,key) in detailRecord.account" :key="key"><dt>{{ key.replaceAll('_',' ') }}</dt><dd>{{ value ?? '—' }}</dd></div></dl></section>
        <section v-for="([name,rows]) in detailSections" :key="name" class="account-history-section"><h3>{{ name.replaceAll('_',' ') }} <span>({{ rows.length }})</span></h3><DataTable v-if="rows.length" :value="rows" responsive-layout="scroll" class="erp-table"><Column v-for="column in Object.keys(rows[0])" :key="column" :field="column" :header="column.replaceAll('_',' ')"/></DataTable><p v-else class="field-hint">No {{ name.replaceAll('_',' ') }} recorded.</p></section>
      </div>
    </Dialog>
  </section>
</template>
