<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

const props = defineProps({ definition: { type: Object, required: true } })
const route = useRoute()
const module = computed(() => props.definition)
const selected = ref('')
const form = ref({})
const dialogElement = ref(null)
const preview = ref(false)
const errors = ref({})

const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const previewFields = computed(() => section.value.fields
  .filter(f => String(form.value[f.name] ?? '').trim() !== '')
  .map(f => ({ label: f.label, value: String(form.value[f.name]) })))

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) {
    const firstOption = f.options?.[0]
    defaults[f.name] = firstOption?.startsWith?.('Select ') ? '' : (firstOption || '')
    if (f.name === 'state' && f.label === 'State') defaults[f.name] = 'Bihar'
  }
  form.value = defaults
  errors.value = {}
  preview.value = false
}

watch(() => [props.definition, route.query.tab], () => {
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested)
    ? requested : module.value.sections[0].id
  initForm()
}, { immediate: true })

function pick(id) {
  selected.value = id
  initForm()
}

function openForm() {
  initForm()
  nextTick(() => dialogElement.value?.showModal())
}

function closeForm() {
  dialogElement.value?.close()
}

function validate() {
  const found = {}
  for (const f of section.value.fields) {
    const value = String(form.value[f.name] ?? '').trim()
    if (f.required && !value) found[f.name] = 'This field is required'
    if (value && f.type === 'number' && !Number.isFinite(Number(value))) found[f.name] = 'Enter a valid number'
    if (value && f.type === 'number' && Number(value) < 0) found[f.name] = 'Must not be negative'
    if (f.name === 'pin_code' && value && !/^\d{6}$/.test(value)) found[f.name] = 'Enter a six-digit PIN code'
    if (f.name === 'mobile_number' && value && !/^\d{10}$/.test(value)) found[f.name] = 'Enter a 10-digit mobile number'
    if (f.name === 'uid_number' && value && !/^[1-9]\d{11}$/.test(value)) found[f.name] = 'Enter a valid 12-digit UID'
    if (f.name === 'state_registration_number' && value && !/^[A-Za-z0-9]+$/.test(value)) found[f.name] = 'Use letters and numbers only'
    if (f.name === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) found[f.name] = 'Enter a valid email address'
    if (['full_name', 'father_guardian_name', 'mother_name'].includes(f.name) && value.length > 99) found[f.name] = 'Use 99 characters or fewer'
    if (['full_name', 'father_guardian_name'].includes(f.name) && value && !/^[A-Za-z –."-]+$/.test(value)) found[f.name] = 'Use English letters, spaces, hyphens, quotes or periods only'
    if (f.name === 'mother_name' && value && !/^[A-Za-z _."-]+$/.test(value)) found[f.name] = 'Use English letters, spaces, underscores, hyphens, quotes or periods only'
    if (f.name === 'pwd_category' && form.value.has_disability === 'Yes' && !value) found[f.name] = 'Select a PWD category'
  }
  errors.value = found
  preview.value = !Object.keys(found).length
}
</script>

<template>
  <div class="module-page erp-records-page">
    <div class="page-heading erp-page-heading">
      <div>
        <p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> {{ module.title }}</p>
        <h1>{{ module.title }}</h1>
        <p class="page-subtitle">{{ module.subtitle }}</p>
      </div>
      <span class="readiness-pill">{{ module.readiness }}</span>
    </div>

    <div class="erp-command-bar">
      <div class="command-context"><span class="pi pi-table" aria-hidden="true"></span><strong>{{ section.label }}</strong><span class="command-count">0 records</span></div>
      <div class="command-actions">
        <button class="button button-secondary erp-small-button" type="button" disabled><span class="pi pi-refresh"></span> Refresh</button>
        <button class="button button-primary erp-small-button" type="button" @click="openForm"><span class="pi pi-plus"></span> New record</button>
      </div>
    </div>

    <div class="erp-record-layout">
      <aside class="section-menu erp-module-menu" aria-label="Module sections">
        <p class="section-label">{{ module.title }}</p>
        <button
          v-for="item in module.sections"
          :key="item.id"
          type="button"
          :class="['section-button', { selected: section.id === item.id }]"
          :aria-current="section.id === item.id ? 'page' : undefined"
          @click="pick(item.id)"
        >
          <span class="section-menu-icon pi pi-folder" aria-hidden="true"></span>
          <span>{{ item.label }}</span><span class="section-chevron pi pi-angle-right" aria-hidden="true"></span>
        </button>
      </aside>

      <section class="erp-list-panel" aria-label="Records">
        <div class="erp-list-toolbar">
          <div><h2>{{ section.title }}</h2><p>{{ section.description }}</p></div>
          <label class="erp-search"><span class="pi pi-search" aria-hidden="true"></span><input class="erp-search-input" placeholder="Search records" disabled /></label>
        </div>
        <div class="erp-table-wrap">
          <table class="erp-table">
            <thead><tr><th>RECORD</th><th>STATUS</th><th>UPDATED</th><th>ACTIONS</th></tr></thead>
            <tbody><tr><td colspan="4"><div class="erp-empty-state"><span class="pi pi-inbox" aria-hidden="true"></span><strong>No {{ section.label.toLowerCase() }} yet</strong><span>Use “New record” to open the entry form.</span><button class="button button-primary erp-small-button" type="button" @click="openForm"><span class="pi pi-plus"></span> Create record</button></div></td></tr></tbody>
          </table>
        </div>
        <div class="erp-list-footer"><span>0 records</span><span>Page 1 of 1</span></div>
      </section>
    </div>

    <dialog ref="dialogElement" class="erp-form-dialog" @close="preview = false">
      <div class="erp-dialog-heading"><strong>New {{ section.title }}</strong><button class="dialog-close" type="button" aria-label="Close" @click="closeForm"><span class="pi pi-times"></span></button></div>
      <div class="erp-dialog-content">
      <div class="dialog-context"><span class="pi pi-file-edit" aria-hidden="true"></span><span>{{ section.description }}</span></div>
      <form class="details-form" novalidate @submit.prevent="validate">
        <div class="form-grid erp-form-grid">
          <div v-for="field in section.fields" :key="section.id + field.name" :class="['form-field', { 'wide-field': field.type === 'textarea' }]">
            <label :for="section.id + '-' + field.name">{{ field.label }} <span v-if="field.required" class="required">*</span></label>
            <textarea v-if="field.type === 'textarea'" :id="section.id + '-' + field.name" v-model.trim="form[field.name]" rows="3" :aria-invalid="Boolean(errors[field.name])" />
            <select
              v-else-if="field.type === 'select'"
              :id="section.id + '-' + field.name"
              v-model="form[field.name]"
              :aria-invalid="Boolean(errors[field.name])"
            >
              <option value="" disabled>Select an option</option>
              <option v-for="option in field.options" :key="option" :value="option">{{ option }}</option>
            </select>
            <input
              v-else
              :id="section.id + '-' + field.name"
              v-model="form[field.name]"
              :type="field.type"
              :autocomplete="field.type === 'email' ? 'email' : 'off'"
              :placeholder="field.hint || undefined"
              :readonly="field.readOnly"
              :aria-invalid="Boolean(errors[field.name])"
            />
            <small v-if="errors[field.name]" class="field-error">{{ errors[field.name] }}</small>
            <small v-else-if="field.hint" class="field-hint">{{ field.hint }}</small>
          </div>
        </div>

        <div v-if="preview" class="erp-draft-review" aria-live="polite">
          <strong><span class="pi pi-check-circle" aria-hidden="true"></span> Draft reviewed</strong>
          <span>This is a local preview. The record has not been saved.</span>
          <dl class="preview-grid"><div v-for="item in previewFields" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div></dl>
        </div>
        <div class="form-actions erp-dialog-actions">
          <button class="button button-secondary" type="button" @click="closeForm">Cancel</button>
          <button class="button button-primary" type="submit"><span class="pi pi-check"></span> Review draft</button>
        </div>
      </form>
      </div>
    </dialog>
  </div>
</template>
