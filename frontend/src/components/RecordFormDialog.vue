<script setup>
// The form of one register section: its fields, the error summary and the question before unsaved input is lost.
// RecordDraft owns the values, the checks, the pickers' options and saving; this dialog shows them.
import { computed, ref, watch } from 'vue'

const visible = defineModel('visible', { type: Boolean, required: true })
const props = defineProps({
  section: { type: Object, required: true },
  // The values being filled in; the fields write to this object, which belongs to RecordDraft.
  form: { type: Object, required: true },
  // The section's fields that apply to the current values.
  fields: { type: Array, required: true },
  references: { type: Object, required: true },
  errors: { type: Object, required: true },
  errorList: { type: Array, required: true },
  invalidDates: { type: Object, required: true },
  apiError: { type: String, default: '' },
  loading: { type: Boolean, default: false },
  saving: { type: Boolean, default: false },
  // The last check of the form found nothing to fix.
  reviewed: { type: Boolean, default: false },
  previewMode: { type: Boolean, default: false },
  // The section has an API endpoint to save to.
  connected: { type: Boolean, default: false },
  optionsFor: { type: Function, required: true },
  emptyOptions: { type: Function, required: true },
  isRequired: { type: Function, required: true },
  tr: { type: Function, required: true },
})
const emit = defineEmits(['submit', 'search', 'searchSoon', 'picked'])

// The error summary lists the first few fields: a long admission form can fail dozens at once.
const showAllErrors = ref(false)

function isMainFormHeading(group) {
  return /^\d+\./.test(String(group || ''))
}
const previewFields = computed(() => props.section.fields.filter(f => {
  const value = props.form[f.name]
  return Array.isArray(value) ? value.length > 0 : String(value ?? '').trim() !== ''
}).map(f => ({ label: f.label, value: Array.isArray(props.form[f.name]) ? JSON.stringify(props.form[f.name]) : String(props.form[f.name]) })))
// A 'rows' field holds several records of the same shape (for example a trainee's qualifications); its section validates them.
const rowsGrid = field => ({ gridTemplateColumns: `${field.columns.map(column => `minmax(0, ${column.width || 1}fr)`).join(' ')} 2.5rem`, maxWidth: '100%' })

// Card-level and cell-level invalid highlighting for 'rows' / 'cards' fields so one mistake doesn't turn all 38 inputs red.
function isRowCardInvalid(fieldName, rowIndex) {
  const err = props.errors[fieldName]
  if (!err) return false
  const cardMatch = String(err).match(/#(\d+)/)
  if (!cardMatch) return true
  return Number(cardMatch[1]) - 1 === rowIndex
}
function isRowCellInvalid(fieldName, rowIndex, colName) {
  const cellMap = props.errors[`${fieldName}_cells`]
  if (cellMap && Object.keys(cellMap).length > 0) {
    return Boolean(cellMap[`${rowIndex}.${colName}`])
  }
  return false
}

// A long form (section.confirmDiscard) asks before Cancel, X or Escape throws away what was filled in. The form as it
// was before the first click or key is kept, so values loaded by the form itself do not count as filled in.
const discardVisible = ref(false)
// The form closes after the question has gone: each dialog hands the focus back to what opened it, in that order.
let discarding = false
function afterDiscardQuestion() {
  if (discarding) visible.value = false
  discarding = false
}
let baseline = null
let discardAskedAt = 0
function markBaseline() { baseline ??= JSON.stringify(props.form) }
watch(visible, () => { baseline = null; showAllErrors.value = false })
watch(discardVisible, () => { discardAskedAt = Date.now() })
function requestClose() {
  // The Escape that closes the question also reaches the form behind it.
  if (discardVisible.value || Date.now() - discardAskedAt < 300) return
  if (props.section.confirmDiscard && baseline !== null && JSON.stringify(props.form) !== baseline) {
    // After this key press, or the Escape that asks would also close the question.
    setTimeout(() => { discardVisible.value = true })
  }
  else visible.value = false
}

// Escape closes the form unless an open dropdown or date panel should close first.
function escapeDialog(close) { if (!document.querySelector('.p-select-overlay, .p-datepicker-panel')) close() }

function addFeeItem(fieldName) {
  props.form[fieldName].push({ fee_head_id: '', amount: null })
}

function checkTypedDate(name, event) {
  const text = event.target.value.trim()
  const date = props.form[name]
  const parts = text.match(/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/)
  if (!text || (parts && date instanceof Date && +parts[1] === date.getDate()
    && +parts[2] === date.getMonth() + 1 && +parts[3] === date.getFullYear())) {
    delete props.invalidDates[name]
  } else {
    props.invalidDates[name] = text
  }
}

const errorCount = computed(() => props.errorList.length)
const listedErrors = computed(() => (showAllErrors.value ? props.errorList : props.errorList.slice(0, 6)))
// A label's for attribute may only point at a native control: PrimeVue renders a Select as a span and
// a rows field as a container, and Chrome reports a for pointing at those as a page error.
const labelFor = field => (['select', 'rows', 'feeItems'].includes(field.type) ? undefined : `${props.section.id}-${field.name}`)
// Native inputs inside repeated rows need their own id. A WeakMap gives each row object a stable
// number, so the id does not shift when a row above it is removed.
const rowIds = new WeakMap()
let rowIdSeq = 0
const rowId = item => {
  if (!item || typeof item !== 'object') return 'row'
  if (!rowIds.has(item)) rowIds.set(item, ++rowIdSeq)
  return rowIds.get(item)
}
const cellId = (field, item, column) => `${props.section.id}-${field.name}-${rowId(item)}-${column.name}`
// A failed field is announced with its message, and a required field says so before the asterisk is read.
const describedBy = field => {
  if (props.errors[field.name]) return `${props.section.id}-${field.name}-error`
  return hintFor(field) ? `${props.section.id}-${field.name}-hint` : undefined
}
function hintFor(field) {
  return typeof field.hint === 'function' ? field.hint(props.form, props.references) : field.hint
}
function getFieldLabel(name) {
  const field = props.section.fields.find(f => f.name === name)
  return field?.label || name
}
function scrollToField(name) {
  const element = document.getElementById(`${props.section.id}-${name}`)
  if (element) {
    element.scrollIntoView({ block: 'center', behavior: 'smooth' })
    element.focus({ preventScroll: true })
  }
}
</script>

<template>
  <Dialog :visible="visible" @update:visible="requestClose" :close-on-escape="!discardVisible" :header="(typeof section.formTitle === 'function' ? section.formTitle(form) : section.formTitle) || ('New ' + section.title)" size="medium">
    <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2 mb-3">
      <i class="pi pi-file-edit" aria-hidden="true"></i><span>{{ section.formDescription || section.description }}</span>
    </div>
    <Message v-if="apiError" severity="error" class="error-notice" :closable="false" role="alert">{{ apiError }}</Message>
    <Message v-if="errorCount" severity="error" class="error-notice" :closable="false" tabindex="-1" role="alert">
      <div class="flex flex-column gap-1">
        <span class="flex align-items-center gap-2 font-bold"><i class="pi pi-exclamation-triangle" aria-hidden="true"></i>{{ tr(errorCount === 1 ? '1 field to fix' : `${errorCount} fields to fix`) }}</span>
        <ul class="m-0 pl-4 overflow-auto max-h-10rem">
          <li v-for="[name, message] in listedErrors" :key="name">
            <a :href="'#' + section.id + '-' + name" class="text-red-700 underline" @click.prevent="scrollToField(name)">{{ getFieldLabel(name) }}: {{ message }}</a>
          </li>
        </ul>
        <Button
          v-if="errorList.length > listedErrors.length"
          :pt="{ root: { class: 'white-space-normal' } }"
          :label="tr(`Show the other ${errorList.length - listedErrors.length} fields`)"
          severity="danger"
          text
          size="small"
          type="button"
          class="align-self-start px-0"
          @click="showAllErrors = true"
        />
        <Button
          v-else-if="showAllErrors && errorList.length > 6"
          :label="tr('Show fewer')"
          severity="danger"
          text
          size="small"
          type="button"
          class="align-self-start px-0"
          @click="showAllErrors = false"
        />
      </div>
    </Message>
    <form :id="section.id + '-form'" class="flex flex-column gap-3" novalidate @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @submit.prevent="emit('submit')" @keydown.esc.capture="escapeDialog(requestClose)">
      <slot name="form-context" :section="section" :form="form" :references="references" :loading="loading" />
      <div class="grid">
        <template v-for="field in fields" :key="section.id + field.name">
        <div v-if="field.group" class="col-12 flex flex-column gap-2">
          <h2 v-if="isMainFormHeading(field.group)" class="text-lg font-bold m-0">{{ field.group }}</h2>
          <h3 v-else class="text-lg font-bold m-0">{{ field.group }}</h3>
          <div v-if="field.type === 'info'" class="surface-100 border-round p-3 flex flex-column md:flex-row justify-content-between gap-2" role="note">
            <div class="flex flex-column gap-1">
              <strong>{{ field.label }}</strong>
              <span v-if="field.value !== undefined && field.value !== null" class="text-color-secondary">{{ field.value }}</span>
              <ul v-else class="m-0 pl-4 text-color-secondary"><li v-for="line in (typeof field.lines === 'function' ? field.lines(form) : field.lines)" :key="line">{{ line }}</li></ul>
            </div>
            <div v-if="field.action">
              <Button :label="field.action.label" :icon="field.action.icon" severity="secondary" text size="small" @click="field.action.handler(form, field)" />
            </div>
          </div>
          <div v-else :class="['flex flex-column gap-2', field.wide || field.type === 'textarea' || field.type === 'feeItems' || field.type === 'rows' ? 'col-12' : 'col-12 md:col-6']">
            <label :id="section.id + '-label-' + field.name" :for="labelFor(field)">{{ field.label }} <span v-if="isRequired(field)" class="text-red-700">*</span></label>
            <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :maxlength="field.maxlength || undefined" :invalid="Boolean(errors[field.name])" :pt="{ root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
            <Select :aria-labelledby="section.id + '-label-' + field.name" v-else-if="field.type==='select'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" :empty-message="emptyOptions(field)" :empty-filter-message="emptyOptions(field, 'No results found')" option-label="label" option-value="value" :placeholder="field.optionsFrom?.serverSearch ? tr('Type a name, SRN or mobile') : tr('Select an option')" :invalid="Boolean(errors[field.name])" :show-clear="Boolean(field.showClear)" :filter="Boolean(field.optionsFrom?.serverSearch)" :filter-fields="['label', 'searchText']" :auto-filter-focus="Boolean(field.optionsFrom?.serverSearch)" @filter="event => field.optionsFrom?.serverSearch && emit('searchSoon', field, event.value)" :reset-filter-on-hide="Boolean(field.optionsFrom?.serverSearch)" @before-show="field.optionsFrom?.serverSearch && emit('search', field)" @update:model-value="emit('picked', field)" :pt="{ label: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
            <InputNumber v-else-if="field.type==='number'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :min="field.min ?? 0" :max="field.max" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:(field.decimals||0)" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" :required="isRequired(field)" :pt="{ pcInputText: { root: { 'aria-describedby': describedBy(field), 'aria-required': isRequired(field) || undefined } } }" />
            <div v-else-if="field.type==='feeItems'" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
              <div v-for="(item,index) in form[field.name]" :key="index" class="flex gap-2 align-items-center">
                <Select v-model="item.fee_head_id" class="flex-1 min-w-0" :options="optionsFor(field)" :empty-message="emptyOptions(field)" :empty-filter-message="emptyOptions(field, 'No results found')" option-label="label" option-value="value" placeholder="Choose fee head" :aria-label="`Fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
                <InputNumber v-model="item.amount" class="flex-1 min-w-0" fluid :input-id="`${section.id}-${field.name}-fee-${index}`" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" :use-grouping="true" mode="currency" currency="INR" locale="en-IN" :aria-label="`Amount for fee head ${index+1}`" :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-describedby': describedBy(field) } } }" />
                <Button v-if="form[field.name].length > 1 || !isRequired(field)" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove fee head ${index+1}`" @click="form[field.name].splice(index,1)" />
              </div>
              <Button label="Add fee head" icon="pi pi-plus" severity="secondary" type="button" @click="addFeeItem(field.name)" />
            </div>
            <!-- layout 'cards': each record is a card of labelled boxes (for example one per examination passed), so nothing is cut short.
                 fixedRows: no Add button; the records given (one new card, or those loaded) are all there is. -->
            <div v-else-if="field.type==='rows' && field.layout==='cards'" :id="section.id+'-'+field.name" class="flex flex-column gap-3" role="group" :aria-labelledby="section.id + '-label-' + field.name" tabindex="-1">
              <fieldset v-for="(item,index) in form[field.name]" :key="index" :class="['border-1 border-round p-3 flex flex-column gap-2 m-0', isRowCardInvalid(field.name, index) ? 'border-red-700' : 'surface-border']">
                <legend class="font-semibold px-1">{{ field.cardTitle ? field.cardTitle(item, index) : `${field.rowLabel || 'Row'} ${index+1}` }}</legend>
                <div v-if="form[field.name].length > 1" class="flex justify-content-end">
                  <Button icon="pi pi-trash" :label="tr('Remove')" severity="danger" text size="small" type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" />
                </div>
                <div class="grid">
                  <template v-for="column in field.columns.filter(column => !column.when || column.when(item, form))" :key="column.name">
                    <label :class="['flex flex-column gap-1', column.wide ? 'col-12' : 'col-12 md:col-6']"><span>{{ column.label }}<span v-if="typeof column.required === 'function' ? column.required(item, form) : column.required" class="text-red-700"> *</span></span>
                      <Select v-if="column.type==='select'" v-model="item[column.name]" :options="typeof column.options === 'function' ? column.options(item) : column.options" option-label="label" option-value="value" :placeholder="tr('Select')" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                      <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.placeholder || undefined" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                    </label>
                  </template>
                  <label v-for="detail in (field.rowDetails || []).filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 flex flex-column gap-1"><span>{{ detail.label }}<span v-if="detail.required" class="text-red-700"> *</span></span>
                    <Select v-if="detail.type==='select'" v-model="item[detail.name]" :options="detail.options" option-label="label" option-value="value" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" />
                    <InputText v-else v-model="item[detail.name]" :id="cellId(field, item, detail)" :placeholder="detail.placeholder || undefined" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" /></label>
                </div>
                <!-- subRows: an optional list inside each card (for example subject-wise marks of an examination). -->
                <div v-if="field.subRows" class="flex flex-column gap-2" role="group" :aria-label="`${field.subRows.label} (${field.rowLabel || 'row'} ${index+1})`">
                  <div class="font-semibold text-sm">{{ field.subRows.label }}<small v-if="field.subRows.hint" class="text-color-secondary"> · {{ field.subRows.hint }}</small></div>
                  <div v-if="(item[field.subRows.name] || []).length" class="grid text-xs font-semibold text-color-secondary" aria-hidden="true">
                    <span v-for="column in field.subRows.columns" :key="column.name" class="col">{{ column.label }}</span><span class="col"></span>
                  </div>
                  <div v-for="(sub,subIndex) in (item[field.subRows.name] || [])" :key="subIndex" class="grid align-items-center">
                    <template v-for="column in field.subRows.columns" :key="column.name">
                      <div class="col">
                        <InputNumber v-if="column.type==='number'" v-model="sub[column.name]" :input-id="cellId(field, sub, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :placeholder="column.label" :aria-label="`${column.label} (${field.subRows.rowLabel} ${subIndex+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                        <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2">{{ column.value(sub) }}</output>
                        <InputText v-else v-model="sub[column.name]" :id="cellId(field, sub, column)" :placeholder="column.placeholder || column.label" :aria-label="`${column.label} (${field.subRows.rowLabel} ${subIndex+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      </div>
                    </template>
                    <div class="col-fixed">
                      <Button icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove ${field.subRows.rowLabel} ${subIndex+1}`" @click="item[field.subRows.name].splice(subIndex,1)" />
                    </div>
                  </div>
                  <div class="flex align-items-center justify-content-between gap-2">
                    <Button :label="field.subRows.addLabel" icon="pi pi-plus" severity="secondary" text size="small" type="button" :disabled="(item[field.subRows.name] || []).length >= field.subRows.maxRows" @click="(item[field.subRows.name] ||= []).push(field.subRows.newRow())" />
                    <span v-if="field.subRows.summary && field.subRows.summary(item)" class="text-color-secondary text-sm">{{ field.subRows.summary(item) }}</span>
                  </div>
                </div>
              </fieldset>
              <Button v-if="!field.fixedRows" :pt="{ root: { class: 'white-space-normal' } }" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
            </div>
            <div v-else-if="field.type==='rows'" :id="section.id+'-'+field.name" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
              <div class="grid text-xs font-semibold text-color-secondary w-full min-w-0" :style="rowsGrid(field)" aria-hidden="true"><span v-for="column in field.columns" :key="column.name" class="col min-w-0">{{ column.label }}</span><span class="col-fixed"></span></div>
              <div v-for="(item,index) in form[field.name]" :key="index" class="grid align-items-center w-full min-w-0" :style="rowsGrid(field)" role="group" :aria-label="`${field.rowLabel || 'Row'} ${index+1}`">
                <!-- Each cell carries its column name, shown on narrow screens where the header row is hidden. -->
                <div v-for="column in field.columns" :key="column.name" class="col flex flex-column gap-1 min-w-0">
                  <span class="text-xs text-color-secondary md:hidden" aria-hidden="true">{{ column.label }}</span>
                  <Select v-if="column.type==='select'" v-model="item[column.name]" :options="column.options" option-label="label" option-value="value" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                  <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                  <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                  <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                </div>
                <div class="col-fixed">
                  <Button v-if="form[field.name].length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" />
                </div>
                <!-- Extra details a row needs only for some answers (for example the sector of a vocational subject), on a line of their own. -->
                <div v-if="(field.rowDetails || []).some(detail => detail.when(item, form))" class="col-12 grid">
                  <div v-for="detail in field.rowDetails.filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 md:col-6 flex flex-column gap-1"><span class="text-sm">{{ detail.label }}</span>
                    <Select v-if="detail.type==='select'" v-model="item[detail.name]" :options="detail.options" option-label="label" option-value="value" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" />
                    <InputText v-else v-model="item[detail.name]" :id="cellId(field, item, detail)" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" /></div>
                </div>
              </div>
              <Button v-if="!field.fixedRows" :pt="{ root: { class: 'white-space-normal' } }" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
            </div>
            <DatePicker v-else-if="field.type==='date'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" @input="checkTypedDate(field.name, $event)" @update:model-value="delete invalidDates[field.name]" show-icon :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } } }" />
            <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.placeholder||undefined" :readonly="field.readOnly" :variant="field.readOnly ? 'filled' : undefined" :invalid="Boolean(errors[field.name])" :aria-describedby="describedBy(field)" :aria-required="isRequired(field) || undefined" />
            <Button v-if="field.action" :label="tr(field.action.label)" :icon="field.action.icon" severity="secondary" text size="small" type="button" class="align-self-start" @click="field.action.handler(form, field)" />
            <small :id="section.id+'-'+field.name+'-error'" v-if="errors[field.name]" class="text-red-700 text-xs">{{ errors[field.name] }}</small><small :id="section.id+'-'+field.name+'-hint'" v-else-if="hintFor(field)" class="text-color-secondary text-xs">{{ hintFor(field) }}</small>
          </div>
        </div>
        <!-- A note without a section heading (for example the undertaking points) shows as a note, not an input. -->
        <div v-else-if="field.type === 'info'" class="col-12">
          <div class="surface-100 border-round p-3 flex flex-column md:flex-row justify-content-between gap-2" role="note">
            <div class="flex flex-column gap-1">
              <strong>{{ field.label }}</strong>
              <span v-if="field.value !== undefined && field.value !== null" class="text-color-secondary">{{ field.value }}</span>
              <ul v-else class="m-0 pl-4 text-color-secondary"><li v-for="line in (typeof field.lines === 'function' ? field.lines(form) : field.lines)" :key="line">{{ line }}</li></ul>
            </div>
            <div v-if="field.action">
              <Button :label="field.action.label" :icon="field.action.icon" severity="secondary" text size="small" @click="field.action.handler(form, field)" />
            </div>
          </div>
        </div>
        <div v-else :class="['flex flex-column gap-2', field.wide || field.type === 'textarea' || field.type === 'feeItems' || field.type === 'rows' ? 'col-12' : 'col-12 md:col-6']">
          <label :id="section.id + '-label-' + field.name" :for="labelFor(field)">{{ field.label }} <span v-if="isRequired(field)" class="text-red-700">*</span></label>
          <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :maxlength="field.maxlength || undefined" :invalid="Boolean(errors[field.name])" :pt="{ root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
          <Select :aria-labelledby="section.id + '-label-' + field.name" v-else-if="field.type==='select'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" :empty-message="emptyOptions(field)" :empty-filter-message="emptyOptions(field, 'No results found')" option-label="label" option-value="value" :placeholder="field.optionsFrom?.serverSearch ? tr('Type a name, SRN or mobile') : tr('Select an option')" :invalid="Boolean(errors[field.name])" :show-clear="Boolean(field.showClear)" :filter="Boolean(field.optionsFrom?.serverSearch)" :filter-fields="['label', 'searchText']" :auto-filter-focus="Boolean(field.optionsFrom?.serverSearch)" @filter="event => field.optionsFrom?.serverSearch && emit('searchSoon', field, event.value)" :reset-filter-on-hide="Boolean(field.optionsFrom?.serverSearch)" @before-show="field.optionsFrom?.serverSearch && emit('search', field)" @update:model-value="emit('picked', field)" :pt="{ label: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
          <InputNumber v-else-if="field.type==='number'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :min="field.min ?? 0" :max="field.max" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:(field.decimals||0)" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" :required="isRequired(field)" :pt="{ pcInputText: { root: { 'aria-describedby': describedBy(field), 'aria-required': isRequired(field) || undefined } } }" />
          <div v-else-if="field.type==='feeItems'" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
            <div v-for="(item,index) in form[field.name]" :key="index" class="flex gap-2 align-items-center">
              <Select v-model="item.fee_head_id" class="flex-1 min-w-0" :options="optionsFor(field)" :empty-message="emptyOptions(field)" :empty-filter-message="emptyOptions(field, 'No results found')" option-label="label" option-value="value" placeholder="Choose fee head" :aria-label="`Fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
              <InputNumber v-model="item.amount" class="flex-1 min-w-0" fluid :input-id="`${section.id}-${field.name}-fee-${index}`" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" :use-grouping="true" mode="currency" currency="INR" locale="en-IN" :aria-label="`Amount for fee head ${index+1}`" :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-describedby': describedBy(field) } } }" />
              <Button v-if="form[field.name].length > 1 || !isRequired(field)" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove fee head ${index+1}`" @click="form[field.name].splice(index,1)" />
            </div>
            <Button label="Add fee head" icon="pi pi-plus" severity="secondary" type="button" @click="addFeeItem(field.name)" />
          </div>
          <!-- layout 'cards': each record is a card of labelled boxes (for example one per examination passed), so nothing is cut short.
               fixedRows: no Add button; the records given (one new card, or those loaded) are all there is. -->
          <div v-else-if="field.type==='rows' && field.layout==='cards'" :id="section.id+'-'+field.name" class="flex flex-column gap-3" role="group" :aria-labelledby="section.id + '-label-' + field.name" tabindex="-1">
            <fieldset v-for="(item,index) in form[field.name]" :key="index" :class="['border-1 border-round p-3 flex flex-column gap-2 m-0', isRowCardInvalid(field.name, index) ? 'border-red-700' : 'surface-border']">
              <legend class="font-semibold px-1">{{ field.cardTitle ? field.cardTitle(item, index) : `${field.rowLabel || 'Row'} ${index+1}` }}</legend>
              <div v-if="form[field.name].length > 1" class="flex justify-content-end"><Button icon="pi pi-trash" :label="tr('Remove')" severity="danger" text size="small" type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" /></div>
              <div class="grid">
                <template v-for="column in field.columns.filter(column => !column.when || column.when(item, form))" :key="column.name">
                  <label :class="['flex flex-column gap-1', column.wide ? 'col-12' : 'col-12 md:col-6']"><span>{{ column.label }}<span v-if="typeof column.required === 'function' ? column.required(item, form) : column.required" class="text-red-700"> *</span></span>
                    <Select v-if="column.type==='select'" v-model="item[column.name]" :options="typeof column.options === 'function' ? column.options(item) : column.options" option-label="label" option-value="value" :placeholder="tr('Select')" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                    <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                    <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                    <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.placeholder || undefined" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                  </label>
                </template>
                <label v-for="detail in (field.rowDetails || []).filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 flex flex-column gap-1"><span>{{ detail.label }}<span v-if="detail.required" class="text-red-700"> *</span></span>
                  <Select v-if="detail.type==='select'" v-model="item[detail.name]" :options="detail.options" option-label="label" option-value="value" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" />
                  <InputText v-else v-model="item[detail.name]" :id="cellId(field, item, detail)" :placeholder="detail.placeholder || undefined" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" /></label>
              </div>
              <!-- subRows: an optional list inside each card (for example subject-wise marks of an examination). -->
              <div v-if="field.subRows" class="flex flex-column gap-2" role="group" :aria-label="`${field.subRows.label} (${field.rowLabel || 'row'} ${index+1})`">
                <div class="font-semibold text-sm">{{ field.subRows.label }}<small v-if="field.subRows.hint" class="text-color-secondary"> · {{ field.subRows.hint }}</small></div>
                <div v-if="(item[field.subRows.name] || []).length" class="grid text-xs font-semibold text-color-secondary" aria-hidden="true">
                  <span v-for="column in field.subRows.columns" :key="column.name" class="col">{{ column.label }}</span><span class="col"></span>
                </div>
                <div v-for="(sub,subIndex) in (item[field.subRows.name] || [])" :key="subIndex" class="grid align-items-center">
                  <template v-for="column in field.subRows.columns" :key="column.name">
                    <div class="col">
                      <InputNumber v-if="column.type==='number'" v-model="sub[column.name]" :input-id="cellId(field, sub, column)" :min="0" :max-fraction-digits="column.decimals||0" :use-grouping="false" :placeholder="column.label" :aria-label="`${column.label} (${field.subRows.rowLabel} ${subIndex+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2">{{ column.value(sub) }}</output>
                      <InputText v-else v-model="sub[column.name]" :id="cellId(field, sub, column)" :placeholder="column.placeholder || column.label" :aria-label="`${column.label} (${field.subRows.rowLabel} ${subIndex+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                    </div>
                  </template>
                  <div class="col-fixed">
                    <Button icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove ${field.subRows.rowLabel} ${subIndex+1}`" @click="item[field.subRows.name].splice(subIndex,1)" />
                  </div>
                </div>
                <div class="flex align-items-center justify-content-between gap-2">
                  <Button :label="field.subRows.addLabel" icon="pi pi-plus" severity="secondary" text size="small" type="button" :disabled="(item[field.subRows.name] || []).length >= field.subRows.maxRows" @click="(item[field.subRows.name] ||= []).push(field.subRows.newRow())" />
                  <span v-if="field.subRows.summary && field.subRows.summary(item)" class="text-color-secondary text-sm">{{ field.subRows.summary(item) }}</span>
                </div>
              </div>
            </fieldset>
            <Button v-if="!field.fixedRows" :pt="{ root: { class: 'white-space-normal' } }" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
          </div>
          <div v-else-if="field.type==='rows'" :id="section.id+'-'+field.name" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
            <div class="grid text-xs font-semibold text-color-secondary w-full min-w-0" :style="rowsGrid(field)" aria-hidden="true"><span v-for="column in field.columns" :key="column.name" class="col min-w-0">{{ column.label }}</span><span class="col-fixed"></span></div>
            <div v-for="(item,index) in form[field.name]" :key="index" class="grid align-items-center w-full min-w-0" :style="rowsGrid(field)" role="group" :aria-label="`${field.rowLabel || 'Row'} ${index+1}`">
              <!-- Each cell carries its column name, shown on narrow screens where the header row is hidden. -->
              <div v-for="column in field.columns" :key="column.name" class="col flex flex-column gap-1">
                <span class="text-xs text-color-secondary md:hidden" aria-hidden="true">{{ column.label }}</span>
                <Select v-if="column.type==='select'" v-model="item[column.name]" :options="column.options" option-label="label" option-value="value" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="0" :max-fraction-digits="column.decimals||0" :use-grouping="false" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.label" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
              </div>
              <div class="col-fixed">
                <Button v-if="form[field.name].length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" />
              </div>
              <!-- Extra details a row needs only for some answers (for example the sector of a vocational subject), on a line of their own. -->
              <div v-if="(field.rowDetails || []).some(detail => detail.when(item, form))" class="col-12 grid">
                <div v-for="detail in field.rowDetails.filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 md:col-6 flex flex-column gap-1"><span class="text-sm">{{ detail.label }}</span>
                  <Select v-if="detail.type==='select'" v-model="item[detail.name]" :options="detail.options" option-label="label" option-value="value" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" />
                  <InputText v-else v-model="item[detail.name]" :id="cellId(field, item, detail)" :placeholder="detail.placeholder || detail.label" :aria-label="`${detail.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, detail.name)" /></div>
              </div>
            </div>
            <Button v-if="!field.fixedRows" :pt="{ root: { class: 'white-space-normal' } }" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
          </div>
          <DatePicker v-else-if="field.type==='date'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" @input="checkTypedDate(field.name, $event)" @update:model-value="delete invalidDates[field.name]" show-icon :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } } }" />
          <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.placeholder||undefined" :readonly="field.readOnly" :variant="field.readOnly ? 'filled' : undefined" :invalid="Boolean(errors[field.name])" :aria-describedby="describedBy(field)" :aria-required="isRequired(field) || undefined" />
          <Button v-if="field.action" :label="tr(field.action.label)" :icon="field.action.icon" severity="secondary" text size="small" type="button" class="align-self-start" @click="field.action.handler(form, field)" />
          <small :id="section.id+'-'+field.name+'-error'" v-if="errors[field.name]" class="text-red-700 text-xs">{{ errors[field.name] }}</small>
          <small :id="section.id+'-'+field.name+'-hint'" v-else-if="hintFor(field)" class="text-color-secondary text-xs">{{ hintFor(field) }}</small>
        </div>
        </template>
      </div>
      <slot name="form-summary" :section="section" :form="form" :references="references" />
      <div v-if="reviewed && previewMode" class="surface-100 border-round p-3 flex flex-column gap-2" aria-live="polite">
        <strong class="flex align-items-center gap-2"><i class="pi pi-check-circle" aria-hidden="true"></i> {{ connected && !previewMode ? 'Ready to save' : 'Draft reviewed' }}</strong>
        <span class="text-color-secondary">{{ connected && !previewMode ? 'Validation passed. Saving will submit this record to the institute API.' : 'Validation passed. This preview has not been saved or submitted.' }}</span>
        <dl class="grid m-0">
          <div v-for="item in previewFields" :key="item.label" class="col-12 md:col-6 flex flex-column">
            <dt class="text-color-secondary text-sm">{{ item.label }}</dt>
            <dd class="m-0 font-medium">{{ item.value }}</dd>
          </div>
        </dl>
      </div>
    </form>
    <template #footer>
      <div class="flex flex-wrap justify-content-end gap-2">
        <Button :label="tr('Cancel')" severity="secondary" type="button" @click="requestClose" />
        <Button
          :label="connected && !previewMode ? (section.saveLabel || 'Save record') : 'Review draft'"
          :icon="connected && !previewMode ? 'pi pi-save' : 'pi pi-check'"
          type="submit"
          :form="section.id + '-form'"
          :loading="saving"
        />
      </div>
    </template>
  </Dialog>

  <Dialog v-model:visible="discardVisible" @after-hide="afterDiscardQuestion" :header="tr('Close without saving?')">
    <p class="mt-0">{{ tr('What you filled in this form will be lost.') }}</p>
    <template #footer>
      <Button :label="tr('Keep filling')" autofocus type="button" @click="discardVisible = false" />
      <Button :label="tr('Close without saving')" severity="danger" type="button" @click="discarding = true; discardVisible = false" />
    </template>
  </Dialog>
</template>
