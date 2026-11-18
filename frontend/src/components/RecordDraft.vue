<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

const props = defineProps({ definition: { type: Object, required: true } })
const route = useRoute()
const module = computed(() => props.definition)
const selected = ref('')
const form = ref({})
const dialogVisible = ref(false)
const preview = ref(false)
const errors = ref({})
const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const previewFields = computed(() => section.value.fields.filter(f => String(form.value[f.name] ?? '').trim() !== '').map(f => ({ label: f.label, value: String(form.value[f.name]) })))

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) defaults[f.name] = f.defaultValue ?? ''
  form.value = defaults
  errors.value = {}
  preview.value = false
}
watch(() => [props.definition, route.query.tab], () => {
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested) ? requested : module.value.sections[0].id
  initForm()
}, { immediate: true })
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
  errors.value = found
  preview.value = !Object.keys(found).length
}
</script>

<template>
  <section class="module-page">
    <div class="page-heading">
      <div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> {{ module.title }}</p><h1>{{ module.title }}</h1><p class="page-subtitle">{{ module.subtitle }}</p></div>
      <Tag :value="module.readiness || 'UI preview'" severity="secondary" />
    </div>
    <div class="erp-command-bar">
      <div class="command-context"><i class="pi pi-table"></i><strong>{{ section.label }}</strong><span class="command-count">Preview only</span></div>
      <div class="command-actions"><Button label="New record" icon="pi pi-plus" @click="openForm" /></div>
    </div>
    <div class="erp-record-layout">
      <aside class="section-menu" :aria-label="module.title + ' sections'">
        <p class="section-label">{{ module.title }}</p>
        <button v-for="item in module.sections" :key="item.id" type="button" :class="['section-button',{selected:section.id===item.id}]" :aria-current="section.id===item.id?'page':undefined" @click="pick(item.id)">
          <i class="pi pi-folder section-menu-icon"></i><span>{{ item.label }}</span><i class="pi pi-angle-right section-chevron"></i>
        </button>
      </aside>
      <section class="erp-list-panel">
        <div class="erp-list-toolbar"><div><h2>{{ section.title }}</h2><p>{{ section.description }}</p></div><span class="table-filter-hint"><i class="pi pi-search"></i> Search available after API integration</span></div>
        <DataTable :value="[]" class="erp-table" :row-hover="true" responsive-layout="scroll">
          <Column field="record" header="Record" /><Column field="status" header="Status" /><Column field="updated" header="Updated" /><Column header="Actions" />
          <template #empty><div class="erp-empty-state"><i class="pi pi-inbox"></i><strong>No saved records in preview</strong><span>Open a form to review the fields for this workflow.</span><Button label="Create record" icon="pi pi-plus" severity="secondary" @click="openForm" /></div></template>
        </DataTable>
        <div class="erp-list-footer"><span>0 saved records</span><span>Local preview · no database connection</span></div>
      </section>
    </div>
    <Dialog v-model:visible="dialogVisible" modal :header="'New ' + section.title" :style="{ width: 'min(860px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="dialog-context"><i class="pi pi-file-edit"></i><span>{{ section.description }}</span></div>
      <form class="details-form" novalidate @submit.prevent="validate">
        <div class="form-grid">
          <div v-for="field in section.fields" :key="section.id + field.name" :class="['form-field', { 'wide-field': field.type === 'textarea' }]">
            <label :for="section.id + '-' + field.name">{{ field.label }} <span v-if="field.required" class="required">*</span></label>
            <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :invalid="Boolean(errors[field.name])" />
            <Select v-else-if="field.type==='select'" :id="section.id+'-'+field.name" v-model="form[field.name]" :options="(field.options||[]).map(value=>({label:value,value}))" option-label="label" option-value="value" placeholder="Select an option" :invalid="Boolean(errors[field.name])" />
            <InputNumber v-else-if="field.type==='number'" :id="section.id+'-'+field.name" v-model="form[field.name]" :min="0" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:0" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" />
            <DatePicker v-else-if="field.type==='date'" :id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" show-icon :invalid="Boolean(errors[field.name])" />
            <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.hint||undefined" :readonly="field.readOnly" :invalid="Boolean(errors[field.name])" />
            <small v-if="errors[field.name]" class="field-error">{{ errors[field.name] }}</small><small v-else-if="field.hint" class="field-hint">{{ field.hint }}</small>
          </div>
        </div>
        <div v-if="preview" class="erp-draft-review" aria-live="polite"><strong><i class="pi pi-check-circle"></i> Draft reviewed</strong><span>Validation passed. This preview has not been saved or submitted.</span><dl class="preview-grid"><div v-for="item in previewFields" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div></dl></div>
        <div class="form-actions"><Button label="Close" severity="secondary" type="button" @click="dialogVisible=false" /><Button label="Review draft" icon="pi pi-check" type="submit" /></div>
      </form>
    </Dialog>
  </section>
</template>
