<script setup>
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { modules } from '../data/modules'

const props = defineProps({ moduleKey: { type: String, required: true } })
const route = useRoute()
const module = computed(() => modules[props.moduleKey])
const selected = ref('')
const form = ref({})
const preview = ref(false)
const errors = ref({})

const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) {
    defaults[f.name] = f.options?.length ? f.options[0] : ''
    if (f.name === 'state' && f.label === 'State') defaults[f.name] = 'Bihar'
  }
  form.value = defaults
  errors.value = {}
  preview.value = false
}

watch(() => [props.moduleKey, route.query.tab], () => {
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested)
    ? requested : module.value.sections[0].id
  initForm()
}, { immediate: true })

function pick(id) {
  selected.value = id
  initForm()
}

function validate() {
  const found = {}
  for (const f of section.value.fields) {
    const value = String(form.value[f.name] ?? '').trim()
    if (f.required && !value) found[f.name] = 'This field is required'
    if (value && f.type === 'number' && !Number.isFinite(Number(value))) found[f.name] = 'Enter a valid number'
    if (value && f.type === 'number' && Number(value) < 0) found[f.name] = 'Must not be negative'
    if (f.name === 'pin_code' && value && !/^\d{6}$/.test(value)) found[f.name] = 'Enter a six-digit PIN code'
  }
  errors.value = found
  preview.value = !Object.keys(found).length
}

const previewFields = computed(() => section.value.fields
  .filter(f => String(form.value[f.name] ?? '').trim() !== '')
  .map(f => ({ label: f.label, value: String(form.value[f.name]) })))
</script>

<template>
  <div class="module-page">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Institute ERP / Workspace</p>
        <h1>{{ module.title }}</h1>
        <p class="page-subtitle">{{ module.subtitle }}</p>
      </div>
      <span class="readiness-pill">{{ module.readiness }}</span>
    </div>

    <div class="info-strip" role="status">
      <span class="info-dot">i</span>
      <span>UI prototype only. Review is local to this page; nothing is saved, posted, approved or sent to a backend.</span>
    </div>

    <div class="module-layout">
      <aside class="section-menu" aria-label="Module sections">
        <p class="section-label">WORKSPACES</p>
        <button
          v-for="item in module.sections"
          :key="item.id"
          type="button"
          :class="['section-button', { selected: section.id === item.id }]"
          :aria-current="section.id === item.id ? 'page' : undefined"
          @click="pick(item.id)"
        >
          <span>{{ item.label }}</span><span aria-hidden="true">›</span>
        </button>
      </aside>

      <div class="module-main">
        <div class="panel record-panel">
          <div class="panel-heading">
            <div>
              <p class="eyebrow">Details & configuration</p>
              <h2>{{ section.title }}</h2>
              <p class="page-subtitle">{{ section.description }}</p>
            </div>
            <span class="draft-tag">Draft form</span>
          </div>

          <form class="details-form" novalidate @submit.prevent="validate">
            <div class="form-grid">
              <div
                v-for="field in section.fields"
                :key="section.id + field.name"
                :class="['form-field', { 'wide-field': field.type === 'textarea' }]"
              >
                <label :for="section.id + '-' + field.name">
                  {{ field.label }} <span v-if="field.required" class="required">*</span>
                </label>
                <textarea
                  v-if="field.type === 'textarea'"
                  :id="section.id + '-' + field.name"
                  v-model.trim="form[field.name]"
                  rows="3"
                  :aria-invalid="Boolean(errors[field.name])"
                />
                <select
                  v-else-if="field.type === 'select'"
                  :id="section.id + '-' + field.name"
                  v-model="form[field.name]"
                  :aria-invalid="Boolean(errors[field.name])"
                >
                  <option v-for="option in field.options" :key="option" :value="option">{{ option }}</option>
                </select>
                <input
                  v-else
                  :id="section.id + '-' + field.name"
                  v-model="form[field.name]"
                  :type="field.type"
                  :step="field.type === 'number' ? 'any' : undefined"
                  :autocomplete="field.type === 'email' ? 'email' : 'off'"
                  :aria-invalid="Boolean(errors[field.name])"
                  :placeholder="field.hint || undefined"
                />
                <small v-if="errors[field.name]" class="field-error">{{ errors[field.name] }}</small>
                <small v-else-if="field.hint" class="field-hint">{{ field.hint }}</small>
              </div>
            </div>
            <div class="form-actions">
              <button class="button button-secondary" type="button" @click="initForm">Reset fields</button>
              <button class="button button-primary" type="submit">Review draft <span aria-hidden="true">→</span></button>
            </div>
          </form>
        </div>

        <div v-if="preview" class="panel preview-panel" aria-live="polite">
          <div class="panel-heading">
            <div><p class="eyebrow">Local preview</p><h2>Draft summary</h2></div>
            <span class="draft-tag">Not saved</span>
          </div>
          <dl class="preview-grid">
            <div v-for="item in previewFields" :key="item.label">
              <dt>{{ item.label }}</dt><dd>{{ item.value }}</dd>
            </div>
          </dl>
          <p class="muted">Submission will be enabled only after the corresponding API, authorization and validation workflows exist.</p>
        </div>

        <div class="panel empty-records">
          <div class="empty-icon" aria-hidden="true">▤</div>
          <h3>No records available</h3>
          <p>Live institute records will appear here after backend integration. No sample financial or enrollment records are fabricated.</p>
        </div>
      </div>
    </div>
  </div>
</template>
