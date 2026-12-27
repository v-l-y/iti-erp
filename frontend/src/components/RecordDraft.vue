<script setup>
import { missingPermission } from '../lib/permissions'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { rupee } from '../lib/datetime'
import { focusLostToError } from '../lib/focus'
import { apiValues, formErrors, isHidden as hiddenFor, isRequired as requiredFor, startingValues } from '../lib/formChecks'
import { columnTitle, formatDetail } from '../lib/recordText'
import { codeLabel, isStatusColumn, statusSeverity } from '../lib/labels'
import Menu from 'primevue/menu'
import SectionTabs from './SectionTabs.vue'
import RecordFormDialog from './RecordFormDialog.vue'
import RecordDetailDialog from './RecordDetailDialog.vue'
import RecordActionDialogs from './RecordActionDialogs.vue'

const props = defineProps({ definition: { type: Object, required: true } })
const route = useRoute()
const router = useRouter()
const module = computed(() => props.definition)
const selected = ref('')
const currentGroup = computed(() => module.value.sectionGroups?.find(group => group.ids.includes(selected.value)))
const screenTitle = computed(() => currentGroup.value?.title || module.value.title)
// A section marked menuHidden lists the same records as another one; it is reached through that list's row
// actions (its form opens prefilled) and appears in the menu only while it is open.
const menuSections = computed(() => (currentGroup.value
  ? module.value.sections.filter(item => currentGroup.value.ids.includes(item.id))
  : module.value.sections).filter(item => !item.menuHidden || item.id === selected.value))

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
const optionStates = ref({}) // field name: 'loading' or 'failed'
const requestAttemptFingerprint = ref('')
const requestAttemptKey = ref('')
const detailRecord = ref(null)
const detailSummaryTitle = ref('Account summary')
// Follow-up actions offered inside a details dialog (for example deciding on the application being read).
const detailFollowUps = ref([])
const detailTitle = ref('')
let loadVersion = 0
const dependentLoadVersions = new Map()
const openedInitialForms = new Set()
const detailVisible = ref(false)
const detailLoading = ref(false)
const detailError = ref('')
const actionDialogVisible = ref(false)
const actionConfirmVisible = ref(false)
const actionConfirmText = ref('')
const actionDueDate = ref(null)
const actionPending = ref(null)
const actionPromptVisible = ref(false)
const actionPromptValue = ref('')
const actionPromptError = ref('')
const actionPromptReason = ref('')
const actionPromptReasonError = ref('')
watch(actionPromptValue, () => { if (actionPromptError.value) actionPromptError.value = '' })
watch(actionPromptReason, () => { if (actionPromptReasonError.value) actionPromptReasonError.value = '' })
const actionSaving = ref(false)
// The error of the row-action request that is waiting in an open dialog. The dialog stays open with the typed answer.
const actionDialogError = ref('')
// The row action whose request (a pre-dialog fetch) is still running, and how it was started.
const rowBusy = ref(null)
const actionMenuRowId = ref(null)
const previewMode = computed(() => import.meta.env.DEV && route.path.startsWith('/ui'))
const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const canCreate = computed(() => {
  if (section.value.readOnly) return false
  if (previewMode.value) return true
  const permission = section.value.writePermission || module.value.writePermission
  return Boolean(endpoint.value) && (!permission || [permission].flat().some(can))
})
const endpoint = computed(() => {
  const configured = section.value.endpoint
  return typeof configured === 'function' ? configured(session.activeInstitute?.id) : configured
})
const columns = computed(() => {
  const row = records.value[0]
  if (section.value.columns) return section.value.columns
  if (!row) return []
  const hidden = new Set(['id', 'created_at', 'updated_at', 'institute_id'])
  // A user is shown by name; the bare user number beside it says nothing.
  const named = key => `${key}_username` in row || `${key}_name` in row
  const keys = Object.keys(row).filter(key => !hidden.has(key) && !key.endsWith('_id') && !(key.endsWith('_by') && named(key)))
  return keys.filter((key, index) => index < 7 || key === 'status' || key.endsWith('_status'))
})
const counted = count => `${count} record${count === 1 ? '' : 's'}`
const searchText = ref('')
const firstRow = ref(0)
watch([searchText, section, () => session.activeInstitute?.id], () => { firstRow.value = 0 })
// Large registers (section.serverPaging) load one page at a time; the server applies the search to every record.
const PAGE_SIZE = 25
const serverPaged = computed(() => Boolean(section.value.serverPaging))
const totalRecords = ref(0)
let pageVersion = 0
let pagedQuery = ''
let pagedOffset = 0
// null means no page request is in flight; an empty string is a valid in-flight query.
let pendingQuery = null
let searchTimer = null
const optionSearchTimers = {}
const optionSearchVersions = {}
const pagedPath = query => `${endpoint.value}${endpoint.value.includes('?') ? '&' : '?'}limit=${PAGE_SIZE}&offset=${firstRow.value}&q=${encodeURIComponent(query)}`
async function loadPage() {
  if (!serverPaged.value || !endpoint.value || previewMode.value) return
  const query = searchText.value.trim()
  const offset = firstRow.value
  const version = ++pageVersion
  pendingQuery = query
  loading.value = true
  listError.value = ''
  try {
    const result = await apiGet(pagedPath(query))
    if (version !== pageVersion) return
    records.value = Array.isArray(result?.data) ? result.data : []
    totalRecords.value = Number(result?.total ?? records.value.length)
    pagedQuery = query
    pagedOffset = offset
  } catch (error) {
    if (version === pageVersion) listError.value = error.message
  } finally {
    if (version === pageVersion) {
      loading.value = false
      pendingQuery = null
    }
  }
}
watch(searchText, value => {
  if (!serverPaged.value) return
  const query = value.trim()
  // A changed search invalidates any in-flight page response so stale rows never replace the current query.
  if (pendingQuery !== null && query !== pendingQuery) {
    pageVersion++
    pendingQuery = null
    loading.value = false
  }
  clearTimeout(searchTimer)
  if (query === pagedQuery && firstRow.value === pagedOffset) return
  searchTimer = setTimeout(() => { firstRow.value = 0; loadPage() }, 300)
})
function onPage(event) {
  if (!serverPaged.value) return
  firstRow.value = event.first
  loadPage()
}
const recordCount = computed(() => serverPaged.value ? totalRecords.value : records.value.length)
const filteredRecords = computed(() => {
  const query = searchText.value.trim().toLocaleLowerCase()
  if (!query || serverPaged.value) return records.value
  return records.value.filter(row => [...Object.values(row), ...(section.value.cellValue
    ? (section.value.columns || []).map(column => section.value.cellValue(row, column)) : [])].some(value =>
    value !== null && value !== undefined && String(value).toLocaleLowerCase().includes(query),
  ))
})
// deriveValues may return values directly or a promise of them (for example a record loaded on demand).
// A slow response is ignored when the form or section has changed since it was requested.
let deriveVersion = 0
watch(() => [section.value.deriveValues?.(form.value, referenceOptions.value), section.value.id], ([values, sectionId]) => {
  const version = ++deriveVersion
  const isCurrent = () => version === deriveVersion && section.value.id === sectionId
  if (values && typeof values.then === 'function') values.then(resolved => {
    if (!isCurrent() || !resolved) return
    Object.assign(form.value, resolved)
  }).catch(error => { if (isCurrent()) apiError.value = error.message })
  else if (values) Object.assign(form.value, values)
})
// A field's error goes away as soon as that field is changed, instead of staying until the next save.
let erroredValues = {}
watch(errors, found => {
  erroredValues = Object.fromEntries(
    Object.keys(found)
      .filter(name => !name.endsWith('_cells'))
      .map(name => [name, JSON.stringify(form.value[name] ?? '')])
  )
})
watch(form, values => {
  for (const name of Object.keys(errors.value)) {
    if (name.endsWith('_cells')) continue
    if (name in erroredValues && JSON.stringify(values[name] ?? '') !== erroredValues[name]) {
      delete errors.value[name]
      delete errors.value[`${name}_cells`]
    }
  }
}, { deep: true })
// A field may be shown or required only for some form states (for example the chosen action).
function isHidden(f) { return hiddenFor(f, form.value) }
function isRequired(f) { return requiredFor(f, form.value) }
const visibleFields = computed(() => section.value.fields.filter(item => !isHidden(item)))
// A section may show its own wording for the shared texts and messages (the admission form is English / Hindi).
const tr = text => section.value.translate?.(text) ?? text

// Codes, registration numbers and dates read wrongly when broken across lines (PrimeFlex utility, no custom CSS).
// A form that acts on an existing record (menuHidden, actsOnRecord) cannot add the first one.
const canAddFirst = computed(() => canCreate.value && !section.value.noCreate && !section.value.menuHidden && !section.value.actsOnRecord)
function createDisabledReason() {
  if (canCreate.value || previewMode.value) return undefined
  const permission = [section.value.writePermission || module.value.writePermission].flat().filter(Boolean)[0]
  return permission ? missingPermission(permission) : undefined
}
function cellRaw(data, column) {
  return section.value.cellValue ? section.value.cellValue(data, column) : data[column]
}
function cellText(data, column) {
  const raw = cellRaw(data, column)
  return raw === null || raw === undefined || raw === '' ? '—' : formatDetail(column, raw)
}

function initForm() {
  invalidDates.value = {}
  form.value = startingValues(section.value)
  errors.value = {}
  preview.value = false
  apiError.value = ''
  notice.value = ''
  requestAttemptFingerprint.value = ''
  requestAttemptKey.value = ''
}
async function loadRecords() {
  listError.value = ''
  clearTimeout(searchTimer)
  searchText.value = ''; pagedQuery = ''; pagedOffset = 0; pendingQuery = null; firstRow.value = 0
  const version = ++loadVersion
  pageVersion++
  loading.value = false
  records.value = []
  referenceOptions.value = {}
  optionStates.value = {}
  apiError.value = ''
  if (!endpoint.value || previewMode.value || section.value.writeOnly) return
  loading.value = true
  try {
    // Pickers with optionsFrom.serverSearch load matches as the user types instead of the whole list.
    const dynamicFields = canCreate.value ? section.value.fields.filter(item => item.optionsFrom && !item.optionsFrom.serverSearch) : []
    for (const item of dynamicFields) optionStates.value[item.name] = 'loading'
    const recordsPath = serverPaged.value ? pagedPath('') : endpoint.value
    const paths = [...new Set([recordsPath, ...dynamicFields.map(item => {
      const path = item.optionsFrom.endpoint
      return typeof path === 'function' ? path(session.activeInstitute?.id) : path
    })].filter(Boolean))]
    const responses = await Promise.allSettled(paths.map(path => apiGet(path)))
    if (version !== loadVersion) return
    if (responses[0].status === 'rejected') throw responses[0].reason
    const resultByPath = Object.fromEntries(paths.map((path, index) => [path, responses[index].value]))
    const failedLookup = responses.find(result => result.status === 'rejected')
    if (failedLookup) apiError.value = failedLookup.reason.message
    // This is the unfiltered first page. It must not replace the result of a search typed or restored meanwhile.
    if (pendingQuery === null && pagedQuery === '') {
      records.value = Array.isArray(resultByPath[recordsPath]?.data) ? resultByPath[recordsPath].data : []
      totalRecords.value = Number(resultByPath[recordsPath]?.total ?? records.value.length)
    }
    for (const item of dynamicFields) {
      const source = item.optionsFrom
      const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
      if (!resultByPath[path]) { optionStates.value[item.name] = 'failed'; continue }
      delete optionStates.value[item.name]
      const rows = resultByPath[path].data || []
      referenceOptions.value[item.name] = rows.filter(row => !source.filter || source.filter(row)).map(row => ({ label: source.label(row), value: row[source.value || 'id'], source: row }))
    }
    const initial = section.value.initialValues?.(route.query, referenceOptions.value)
    const initialKey = `${session.activeInstitute?.id}:${section.value.id}:${JSON.stringify(initial)}`
    if (initial && canCreate.value && !openedInitialForms.has(initialKey)) {
      openedInitialForms.add(initialKey)
      openForm(initial)
    }
  } catch (error) {
    if (version !== loadVersion) return
    for (const name of Object.keys(optionStates.value)) optionStates.value[name] = 'failed'
    listError.value = error.status === 403
      ? 'You do not have permission to view this register in this institute. Ask the Principal to grant the matching view permission.'
      : error.message
  } finally {
    if (version === loadVersion && pendingQuery === null) loading.value = false
  }
}
// What a list without choices says: it must not claim there is nothing while they load or after a failure.
function emptyOptions(field, none = field.optionsFrom?.none || 'Nothing to choose from yet') {
  const state = optionStates.value[field.name]
  if (state === 'loading') return tr('Loading…')
  if (state === 'failed') return tr('The list could not be loaded. Close this and press Refresh.')
  if (field.loadOptionsFrom && !form.value[field.loadOptionsFrom.accountField] && field.loadOptionsFrom.accountField) return tr('Choose the account first')
  return tr(none)
}
function optionsFor(field) {
  if (field.loadOptionsFrom) return referenceOptions.value[field.name] || []
  if (field.dependentOptions) return field.dependentOptions(form.value, referenceOptions.value)
  return referenceOptions.value[field.name] || (typeof field.options === 'function' ? field.options() : field.options || []).map(value => typeof value === 'object' ? value : ({ label: codeLabel(value), value }))
}
async function loadDependentOptions(field) {
  const source = field.loadOptionsFrom
  const currentForm = form.value
  const currentSection = section.value
  const instituteId = session.activeInstitute?.id
  // The account comes from a form field, or is derived from another choice (for example a pending waiver).
  const accountOf = () => source.accountFrom ? source.accountFrom(form.value, referenceOptions.value) : form.value[source.accountField]
  const accountId = accountOf()
  const version = (dependentLoadVersions.get(field.name) || 0) + 1
  dependentLoadVersions.set(field.name, version)
  const isCurrent = () => dependentLoadVersions.get(field.name) === version
    && form.value === currentForm && section.value === currentSection
    && session.activeInstitute?.id === instituteId && accountOf() === accountId
  referenceOptions.value[field.name] = []
  form.value[field.name] = ''
  delete optionStates.value[field.name]
  if (!accountId) return
  optionStates.value[field.name] = 'loading'
  try {
    const response = await apiGet(source.endpoint(accountId, instituteId))
    if (!isCurrent()) return
    delete optionStates.value[field.name]
    const rows = response.data?.[source.rowsKey || 'charges'] || []
    referenceOptions.value[field.name] = rows
      .map(row => ({ row, remaining: Number(row.amount) - Number(row.paid_amount) - Number(row.waived_amount) + Number(row.adjusted_amount || 0) + Number(row.refunded_amount || 0) }))
      .filter(item => source.includeSettled || item.remaining > 0)
      .map(({ row, remaining }) => ({
        label: `${row.head_name}${row.description && row.description !== row.head_name ? ` · ${row.description}` : ''} · ${rupee(remaining)} remaining`,
        value: Number(row.id),
        source: { ...row, remaining: Number(remaining.toFixed(2)) },
      }))
  } catch (error) {
    if (!isCurrent()) return
    optionStates.value[field.name] = 'failed'
    apiError.value = error.message
  }
}
const dependentLoads = new Set()
async function loadDependentOptionsFor(changedField) {
  for (const candidate of section.value.fields) {
    if (candidate.loadOptionsFrom?.accountField !== changedField.name) continue
    const load = loadDependentOptions(candidate)
    dependentLoads.add(load)
    await load
    dependentLoads.delete(load)
  }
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
function clearDebounceTimers() {
  clearTimeout(searchTimer)
  for (const key of Object.keys(optionSearchTimers)) {
    clearTimeout(optionSearchTimers[key])
    delete optionSearchTimers[key]
  }
}
onBeforeUnmount(clearDebounceTimers)
watch(() => [props.definition, route.query.tab], () => {
  clearDebounceTimers()
  const requested = String(route.query.tab || '')
  selected.value = module.value.sections.some(s => s.id === requested) ? requested : module.value.sections[0].id
  dialogVisible.value = false
  initForm()
}, { immediate: true })
watch(() => [selected.value, session.activeInstitute?.id, route.path], loadRecords, { immediate: true })
// On narrow screens the section menu scrolls sideways; keep the open section in view.
function pick(id) { router.replace({ query: { ...route.query, tab: id } }) }
// Row actions: up to two show as buttons; with more, the first stays a button and the rest go under "More".
const actionMenu = ref(null)
const actionMenuItems = ref([])
const detailRetry = ref(null)
function visibleActions(row) {
  return (section.value.rowActions || []).filter(item => (!item.permission || can(item.permission)) && (!item.when || item.when(row)))
}
function openActionMenu(event, row) {
  const moreButton = event.currentTarget
  actionMenuItems.value = visibleActions(row).slice(1).map(action => ({ label: action.label, icon: action.icon, command: () => doAction(row, action, moreButton, true) }))
  actionMenuRowId.value = row.id
  actionMenu.value.toggle(event)
}
// A row action may load before it opens a dialog. Keep the row busy meanwhile so it cannot be started twice.
const rowBusyAnnouncement = computed(() => rowBusy.value ? `${rowBusy.value.label} is in progress…` : '')
// Saving, or a form of another section, reloads this list and replaces the button that was used. The keyboard focus
// then goes to the same place in the same row, or to the page content when the row has left the list.
let rowTrigger = null
const returning = ref(false)
const rowButtons = id => [...document.querySelectorAll(`[data-row-actions="${id}"] button`)]
const rowActionOpen = computed(() => dialogVisible.value || detailVisible.value || actionDialogVisible.value || actionConfirmVisible.value || actionPromptVisible.value || actionSaving.value)
function restoreRowFocus() {
  if (!rowTrigger) return
  if (rowActionOpen.value) { rowTrigger.used = true; return }
  if (!rowTrigger.used) return
  const focused = document.activeElement
  if (focused === rowTrigger.button) return
  // The focus has moved on by itself; a closing dialog still holds it for a moment.
  if (focused !== document.body && !focused.closest('[role=dialog]')) { rowTrigger = null; return }
  if (loading.value || returning.value || (serverPaged.value && searchText.value.trim() !== pagedQuery)) return
  // A closing dialog keeps the focus inside itself until it is gone.
  if (document.querySelector('[role=dialog]')) { setTimeout(restoreRowFocus, 50); return }
  const buttons = rowButtons(rowTrigger.id)
  ;(buttons[Math.min(rowTrigger.index, buttons.length - 1)] || document.getElementById('main-content'))?.focus()
  rowTrigger = null
}
watch([loading, returning, rowActionOpen], restoreRowFocus, { flush: 'post' })
function doAction(row, action, button, fromMenu = false) {
  if (rowBusy.value) return
  rowTrigger = button ? { id: row.id, button, index: rowButtons(row.id).indexOf(button) } : null
  if (action.run) {
    rowBusy.value = { id: row.id, label: action.label, fromMenu }
    try {
      return Promise.resolve(action.run(row)).finally(() => { rowBusy.value = null })
    } catch (error) {
      rowBusy.value = null
      throw error
    }
  }
  if (action.to) return router.push(action.to(row))
  if (action.section) return openSectionForm(action.section, action.openForm?.(row) || {}, row)
  return action.openForm ? openForm(action.openForm(row)) : runAction(row, action)
}
// Opens another section's form from this list; when that form closes, the list it was opened from returns
// with its search, and the saved message stays.
const returnSection = ref(null)
async function openSectionForm(sectionId, values, row = null) {
  const listPath = endpoint.value?.split('?')[0]
  if (sectionId && sectionId !== section.value.id) {
    const from = { id: section.value.id, search: searchText.value }
    await router.replace({ query: { ...route.query, tab: sectionId } })
    await nextTick()
    returnSection.value = from
  }
  // The record the form was opened on is already here: its picker need not search for it (a search by a short id
  // matches many records and may leave this one out).
  for (const field of row ? section.value.fields.filter(item => item.optionsFrom?.serverSearch) : []) {
    const source = field.optionsFrom, id = row[source.value || 'id']
    const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
    if (values[field.name] === id && path?.split('?')[0] === listPath) referenceOptions.value[field.name] = [{ label: source.label(row), value: id, source: row }]
  }
  openForm(values)
}
watch(dialogVisible, async open => {
  if (open || !returnSection.value) return
  const back = returnSection.value
  returnSection.value = null
  returning.value = true
  await nextTick()
  const kept = notice.value
  await router.replace({ query: { ...route.query, tab: back.id } })
  await nextTick()
  notice.value = kept
  searchText.value = back.search
  returning.value = false
})
// Server-searched pickers: up to 20 matches per query; the chosen record is kept so the field always shows it.
const SEARCH_LIMIT = 20
async function searchOptions(field, query = '') {
  const source = field.optionsFrom
  const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
  if (!path) return
  const version = (optionSearchVersions[field.name] || 0) + 1
  optionSearchVersions[field.name] = version
  optionStates.value[field.name] = 'loading'
  try {
    const result = await apiGet(`${path}${path.includes('?') ? '&' : '?'}limit=${SEARCH_LIMIT}&offset=0&q=${encodeURIComponent(query.trim())}${source.serverQuery ? `&${source.serverQuery}` : ''}`)
    if (optionSearchVersions[field.name] !== version) return
    delete optionStates.value[field.name]
    const found = (result?.data || []).filter(row => !source.filter || source.filter(row))
      .map(row => ({ label: source.label(row), value: row[source.value || 'id'], source: row, searchText: Object.values(row).filter(v => v !== null && typeof v !== 'object').join(' ') }))
    const current = (referenceOptions.value[field.name] || []).find(option => option.value === form.value[field.name])
    referenceOptions.value[field.name] = current && !found.some(option => option.value === current.value) ? [current, ...found] : found
  } catch (error) {
    if (optionSearchVersions[field.name] !== version) return
    optionStates.value[field.name] = 'failed'
    apiError.value = error.message
  }
}
function searchOptionsSoon(field, query) {
  clearTimeout(optionSearchTimers[field.name])
  optionSearchTimers[field.name] = setTimeout(() => searchOptions(field, query), 250)
}
// When a form opens, each searched picker loads its first matches; a value set beforehand (an edit form or a
// row action) is looked up by its id so its label shows.
function resolveSearchedValues() {
  for (const field of section.value.fields.filter(item => item.optionsFrom?.serverSearch)) {
    const value = form.value[field.name]
    if (value && !(referenceOptions.value[field.name] || []).some(option => option.value === value)) searchOptions(field, String(value))
    else if (!value) searchOptions(field)
  }
}
function openForm(initialValues = {}) {
  initForm()
  const normalized = { ...initialValues }
  for (const item of section.value.fields) {
    const value = normalized[item.name]
    if (item.type === 'date' && typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
      const [year, month, day] = value.split('-').map(Number)
      normalized[item.name] = new Date(year, month - 1, day)
    }
  }
  form.value = { ...form.value, ...normalized }
  dialogVisible.value = true
  resolveSearchedValues()
  // A preset account (row action) loads the charges that depend on it.
  for (const item of section.value.fields) if (normalized[item.name]) loadDependentOptionsFor(item)
}
function validate() {
  const found = formErrors(section.value, form.value, referenceOptions.value, invalidDates.value)
  for (const f of section.value.fields) if (isHidden(f)) delete invalidDates.value[f.name]
  for (const name of Object.keys(found)) {
    if (!name.endsWith('_cells')) found[name] = tr(found[name])
  }
  errors.value = found
  preview.value = !Object.keys(found).filter(k => !k.endsWith('_cells')).length
  return preview.value
}
// After a failed save, scroll to the top error summary banner so the user sees every message clearly and can click to jump.
// An answer that hides a field also hides its error: the control is no longer there to correct or focus.
const errorList = computed(() => Object.entries(errors.value).filter(([name, message]) => {
  if (name.endsWith('_cells') || !message) return false
  const affected = section.value.fields.find(item => item.name === name)
  return !(affected && isHidden(affected))
}))
const errorCount = computed(() => errorList.value.length)
async function focusFirstError() {
  await nextTick()
  const dialogContent = document.querySelector('.p-dialog-content')
  const banner = dialogContent?.querySelector('.error-notice')
  if (banner) {
    // The summary is the form's first block: scroll to the dialog top so the count and the first
    // messages are visible instead of the middle of a long banner.
    dialogContent.scrollTo({ top: 0, behavior: 'smooth' })
    banner.tabIndex = -1
    banner.focus({ preventScroll: true })
    return
  }
  const first = visibleFields.value.find(item => errors.value[item.name])
  const element = first && document.getElementById(`${section.value.id}-${first.name}`)
  if (!element) return
  element.scrollIntoView({ block: 'center', behavior: 'smooth' })
  element.focus({ preventScroll: true })
}
async function submitForm() {
  if (saving.value || !canCreate.value) return
  // The checks need the charges of the chosen account; saving waits for them instead of judging an empty list.
  if (dependentLoads.size) {
    saving.value = true
    await Promise.all(dependentLoads)
    saving.value = false
    if (!dialogVisible.value) return
  }
  if (!validate()) { await focusFirstError(); return }
  if (!endpoint.value || previewMode.value) return
  saving.value = true
  apiError.value = ''
  try {
    const values = apiValues(section.value, form.value)
    const payload = section.value.toPayload ? section.value.toPayload(values, referenceOptions.value) : values
    const submitPath = section.value.submitEndpoint
      ? section.value.submitEndpoint(values, session.activeInstitute?.id)
      : endpoint.value
    if (section.value.requestKeyField) {
      const fingerprint = JSON.stringify({ submitPath, payload })
      if (fingerprint !== requestAttemptFingerprint.value || !requestAttemptKey.value) {
        requestAttemptFingerprint.value = fingerprint
        requestAttemptKey.value = globalThis.crypto?.randomUUID?.()
          || `${Date.now()}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`
      }
      payload[section.value.requestKeyField] = requestAttemptKey.value
      form.value[section.value.requestKeyField] = requestAttemptKey.value
    }
    const result = await apiMutate(submitPath, payload)
    dialogVisible.value = false
    notice.value = result?.message || section.value.savedMessage?.(result) || (result?.id ? 'Record saved.' : 'Changes saved.')
    if (result?.batch_code) notice.value = `Batch ${result.batch_code} saved.`
    if (section.value.afterSave) await section.value.afterSave()
    await loadRecords()
  } catch (error) {
    preview.value = false
    // A server error may name a value the form works out itself (for example the qualification used for trade
    // eligibility); errorAliases shows it on the field the user fills in.
    errors.value = Object.entries(error.validationErrors || {}).reduce((found, [name, message]) => {
      const target = section.value.errorAliases?.[name] || name
      found[target] = found[target] ? `${found[target]} ${tr(message)}` : tr(message)
      return found
    }, {})
    apiError.value = tr(error.message)
    if (errorCount.value || apiError.value) await focusFirstError()
  } finally {
    saving.value = false
    focusLostToError()
  }
}
async function runAction(row, action) {
  if (actionSaving.value || previewMode.value) return
  if (action.detailsEndpoint) {
    detailRetry.value = { row, action }
    detailTitle.value = action.label
    detailLoading.value = true
    detailError.value = ''
    detailVisible.value = true
    detailFollowUps.value = []
    try {
      const path = action.detailsEndpoint(row, session.activeInstitute?.id)
      const result = await apiGet(path)
      const data = result.data ?? result
      // A row action may reshape a single record into a labelled summary (for example a full application).
      const shaped = action.detailsTransform ? action.detailsTransform(data, row) : data
      detailSummaryTitle.value = action.detailSummaryTitle || 'Account summary'
      detailFollowUps.value = (action.detailActions || []).filter(item => (!item.permission || can(item.permission)) && (!item.when || item.when(row)))
        // A follow-up either opens a form for the row or works on the loaded record itself (for example printing it).
        .map(item => ({ label: item.label, icon: item.icon, severity: item.severity, open: item.run ? () => item.run(data, row)
          : () => { detailVisible.value = false; openSectionForm(item.section, item.openForm(row), row) } }))
      detailRecord.value = Array.isArray(shaped) ? { [action.label]: shaped } : shaped
    } catch (error) {
      detailRecord.value = null
      detailError.value = error.message
    } finally {
      detailLoading.value = false
      focusLostToError()
    }
    return
  }
  if (action.confirm) {
    actionDialogError.value = ''
    actionPending.value = { row, action, promptedValue: undefined }
    actionConfirmText.value = typeof action.confirm === 'function' ? action.confirm(row) : action.confirm
    actionConfirmVisible.value = true
    return
  }
  await continueRowAction(row, action)
}
function retryDetail() {
  if (detailRetry.value) runAction(detailRetry.value.row, detailRetry.value.action)
}

// A report or register can link straight to one record's read-only details, for example
// /app/admissions?tab=application&admission_id=12. The definition names the query parameter and the
// details action to use; the record is fetched directly, without waiting for or filtering the list.
let deepLinkOpened = ''
async function openLinkedDetail() {
  const link = module.value.detailLink
  if (!link?.query) { deepLinkOpened = ''; return }
  const raw = route.query[link.query]
  const id = Number(Array.isArray(raw) ? raw[0] : raw)
  if (!Number.isInteger(id) || id < 1) { deepLinkOpened = ''; return }
  if (link.section && selected.value !== link.section) return
  const key = `${section.value.id}:${id}`
  if (deepLinkOpened === key) return
  const action = (section.value.rowActions || []).find(item => item.label === link.action)
  if (!action?.detailsEndpoint) return
  deepLinkOpened = key
  await runAction({ id }, action)
  // A failed detail load must not suppress a later attempt with the same link.
  if (detailError.value) deepLinkOpened = ''
}
watch(() => [selected.value, route.query[module.value.detailLink?.query]], openLinkedDetail, { immediate: true })
watch(detailVisible, visible => { if (!visible) deepLinkOpened = '' })

async function continueRowAction(row, action, confirmed = false) {
  let promptedValue
  if (action.prompt) {
    actionConfirmVisible.value = false
    actionDialogError.value = ''
    actionPending.value = { row, action }
    actionPromptValue.value = String(action.prompt.defaultValue ?? action.payload?.(row)?.[action.prompt.field] ?? '')
    actionPromptError.value = ''
    actionPromptReason.value = ''
    actionPromptReasonError.value = ''
    actionPromptVisible.value = true
    return
  }
  if (action.collectDueDate && (typeof action.collectDueDate !== 'function' || action.collectDueDate(row))) {
    actionConfirmVisible.value = false
    actionDialogError.value = ''
    actionPending.value = { row, action, promptedValue }
    actionDueDate.value = null
    actionDialogVisible.value = true
    return
  }
  await submitRowAction(row, action, null, promptedValue)
}

async function submitPromptAction() {
  if (!actionPending.value) return
  const { row, action } = actionPending.value
  actionDialogError.value = ''
  actionPromptError.value = ''
  actionPromptReasonError.value = ''
  const value = actionPromptValue.value.trim()
  if (action.prompt.required !== false && !value) {
    actionPromptError.value = 'Enter a value to continue.'
  }
  if (action.prompt.reason && !actionPromptReason.value.trim()) {
    actionPromptReasonError.value = 'Enter the reason to continue.'
  }
  if (actionPromptError.value || actionPromptReasonError.value) return
  if (action.collectDueDate && (typeof action.collectDueDate !== 'function' || action.collectDueDate(row))) {
    actionPromptVisible.value = false
    actionPending.value = { row, action, promptedValue: value }
    actionDueDate.value = null
    actionDialogVisible.value = true
    return
  }
  // The prompt stays open while the request runs: a refusal leaves the typed answer in place.
  await submitRowAction(row, action, null, value)
}

async function confirmRowAction() {
  if (!actionPending.value) return
  const { row, action } = actionPending.value
  actionDialogError.value = ''
  // A question that follows (a prompt or a due date) replaces the confirmation; otherwise the confirmation
  // stays visible until the request succeeds or fails.
  await continueRowAction(row, action, true)
}

function formatActionDate(value) {
  if (!(value instanceof Date)) return value ? String(value) : null
  const year = value.getFullYear()
  const month = String(value.getMonth() + 1).padStart(2, '0')
  const day = String(value.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

async function submitRowAction(row, action, dueDate = null, promptedValue = undefined) {
  if (actionSaving.value || previewMode.value) return
  apiError.value = ''
  notice.value = ''
  actionDialogError.value = ''
  actionSaving.value = true
  try {
    const path = action.endpoint(row, session.activeInstitute?.id)
    const payload = action.payload ? action.payload(row) : {}
    if (action.prompt) payload[action.prompt.field] = promptedValue
    if (action.prompt?.reason) payload[action.prompt.reason.field] = actionPromptReason.value.trim()
    if (dueDate) payload.next_due_date = dueDate
    const result = await apiMutate(path, payload)
    notice.value = result?.message || (result?.status ? `${action.label}: ${result.status}.` : `${action.label} completed.`)
    actionDialogVisible.value = false
    actionPromptVisible.value = false
    actionConfirmVisible.value = false
    actionPromptError.value = ''
    actionPromptReasonError.value = ''
    actionPending.value = null
    await loadRecords()
  } catch (error) {
    // A prompt, confirmation or due-date dialog keeps the error in front of the user. An endpoint-only row
    // action has no dialog, so its refusal belongs on the page it was started from.
    if (actionPromptVisible.value || actionConfirmVisible.value || actionDialogVisible.value) actionDialogError.value = error.message
    else {
      apiError.value = error.message
      await nextTick()
      const alert = document.getElementById('record-action-error')
      alert?.focus({ preventScroll: true })
      alert?.scrollIntoView({ block: 'center' })
    }
  } finally {
    actionSaving.value = false
    focusLostToError()
  }
}

async function submitActionDueDate() {
  if (!actionPending.value) return
  const { row, action, promptedValue } = actionPending.value
  await submitRowAction(row, action, formatActionDate(actionDueDate.value), promptedValue)
}
function cancelAction() {
  actionPending.value = null
  actionDialogError.value = ''
  actionPromptError.value = ''
  actionPromptReasonError.value = ''
}
</script>

<template>
  <section class="flex flex-column gap-3">
    <!-- The top bar already shows the breadcrumb; the section title, count and source appear once, in the list panel. -->
    <div class="flex flex-column md:flex-row md:align-items-start justify-content-between gap-2">
      <div>
        <h1 class="m-0 text-3xl font-bold">{{ screenTitle }}</h1>
        <p class="mt-1 mb-0 text-color-secondary">{{ currentGroup?.subtitle || module.subtitle }}</p>
      </div>
      <div class="flex flex-wrap lg:flex-nowrap lg:flex-shrink-0 gap-2">
        <slot v-if="!previewMode" name="header-actions" />
        <Button v-if="section.endpoint && !previewMode" label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadRecords" />
        <span v-if="!section.noCreate && !section.readOnly" :title="createDisabledReason()">
          <Button :label="section.createLabel || 'New record'" icon="pi pi-plus" :disabled="!canCreate" @click="openForm" />
        </span>
      </div>
    </div>

    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="apiError" id="record-action-error" tabindex="-1" severity="error" class="error-notice" :closable="false" role="alert">{{ apiError }}</Message>

    <SectionTabs :model-value="section.id" :label="screenTitle + ' sections'" :tabs="menuSections" @update:model-value="pick" />
    <p class="visually-hidden" role="status" aria-live="polite">{{ rowBusyAnnouncement }}</p>

    <Card>
      <template #title>
        <div class="flex flex-column xl:flex-row xl:align-items-start justify-content-between gap-2">
          <div>
            <h2 class="m-0 text-xl font-medium">{{ section.title }}</h2>
            <p class="mt-1 mb-0 text-color-secondary text-sm font-normal">{{ section.description }}</p>
          </div>
          <div class="flex align-items-center gap-2">
            <InputText
              v-if="(recordCount || searchText) && (!$slots[section.id] || section.searchableSlot)"
              v-model="searchText"
              name="search"
              class="w-full xl:w-20rem"
              type="search"
              :aria-label="`Search ${section.title}`"
              placeholder="Search…"
            />
            <span v-if="previewMode || !endpoint" class="text-xs text-color-secondary flex align-items-center gap-1 white-space-nowrap">
              <i class="pi pi-database" aria-hidden="true"></i> Local preview
            </span>
          </div>
        </div>
      </template>
      <template #content>
        <div class="flex flex-column gap-3">
          <LoadError v-if="listError" :message="listError" @retry="loadRecords" />
          <slot v-else-if="$slots[section.id]" :name="section.id" :records="filteredRecords" :loading="loading" :searching="Boolean(searchText)" :open-form="openForm" />
          <DataTable
            v-else
            :value="filteredRecords"
            v-model:first="firstRow"
            :lazy="serverPaged"
            :total-records="serverPaged ? totalRecords : undefined"
            :paginator="(serverPaged ? totalRecords : filteredRecords.length) > PAGE_SIZE"
            :rows="PAGE_SIZE"
            @page="onPage"
            :row-hover="true"
            scrollable
            responsive-layout="scroll"
            :loading="loading"
          >
            <Column v-for="(column, index) in columns" :key="column" :field="column" :header="section.columnLabels?.[column] || columnTitle(column)" :class="{ 'pinned-first-column': section.pinFirstColumn && index === 0 }" :style="{ minWidth: section.columnWidths?.[column] }">
              <template #body="{ data }">
                <Tag v-if="isStatusColumn(column) && cellRaw(data, column) !== null && cellRaw(data, column) !== undefined && cellRaw(data, column) !== ''" :value="cellText(data, column)" :severity="statusSeverity(cellRaw(data, column))" />
                <template v-else>{{ section.cellValue ? cellText(data, column) : formatDetail(column, data[column]) }}</template>
              </template>
            </Column>
            <Column v-if="filteredRecords.some(row => visibleActions(row).length)" header="Actions" frozen align-frozen="right">
              <template #body="{ data }">
                <div class="flex align-items-center gap-2" :data-row-actions="data.id" :aria-busy="rowBusy?.id === data.id ? 'true' : undefined">
                  <template v-for="(action, index) in visibleActions(data)" :key="action.label">
                    <template v-if="index === 0 || visibleActions(data).length <= 2">
                      <Button v-if="action.to" :label="action.label" size="small" severity="secondary" :disabled="rowBusy?.id === data.id" @click="router.push(action.to(data))" />
                      <Button v-else :label="action.label" :icon="action.icon" size="small" severity="secondary" :loading="rowBusy?.id === data.id && rowBusy?.label === action.label && !rowBusy?.fromMenu" :disabled="rowBusy?.id === data.id" @click="doAction(data, action, $event.currentTarget)" />
                    </template>
                  </template>
                  <Button v-if="visibleActions(data).length > 2" label="More" icon="pi pi-angle-down" icon-pos="right" size="small" severity="secondary" text aria-haspopup="true" aria-controls="row-actions-menu" :aria-expanded="actionMenuRowId === data.id ? 'true' : 'false'" :loading="rowBusy?.id === data.id && rowBusy?.fromMenu" :disabled="rowBusy?.id === data.id" :aria-label="`More actions`" @click="openActionMenu($event, data)" />
                </div>
              </template>
            </Column>
            <template #empty>
              <div class="flex flex-column align-items-center justify-content-center gap-2 py-6 text-center">
                <i :class="searchText ? 'pi pi-search' : 'pi pi-inbox'" class="text-4xl text-color-secondary" aria-hidden="true"></i>
                <strong class="text-lg">{{ searchText ? 'No matching records' : (previewMode ? 'Preview has no saved records' : (endpoint ? (section.emptyTitle || 'No records yet') : 'This workflow is not connected yet')) }}</strong>
                <span class="text-color-secondary max-w-30rem">{{ searchText ? 'Try another name, code or status.' : (previewMode ? 'Open the protected workspace to work with saved records.' : (endpoint ? (section.emptyHint || (canAddFirst ? `Use “${section.createLabel || 'Create record'}” to add the first one.` : 'Saved records will appear here.')) : 'This workflow needs a backend connection before it can save records.')) }}</span>
                <Button v-if="canAddFirst && !previewMode && !searchText" :label="section.createLabel || 'Create record'" icon="pi pi-plus" severity="secondary" @click="openForm" />
              </div>
            </template>
          </DataTable>
          <div v-if="!listError && !$slots[section.id]" class="flex justify-content-between gap-2 text-xs text-color-secondary">
            <span>{{ loading ? '\u00a0' : serverPaged ? (searchText.trim() ? `${totalRecords} matching records` : counted(totalRecords)) : (filteredRecords.length === records.length ? counted(records.length) : `${filteredRecords.length} of ${records.length} records`) }}</span>
            <span v-if="previewMode || !endpoint">Local preview: changes are not saved</span>
          </div>
          <Menu id="row-actions-menu" ref="actionMenu" :model="actionMenuItems" popup @hide="actionMenuRowId = null" />
        </div>
      </template>
    </Card>

    <RecordFormDialog
      v-model:visible="dialogVisible"
      :section="section"
      :form="form"
      :fields="visibleFields"
      :references="referenceOptions"
      :errors="errors"
      :error-list="errorList"
      :invalid-dates="invalidDates"
      :api-error="apiError"
      :loading="loading"
      :saving="saving"
      :reviewed="preview"
      :preview-mode="previewMode"
      :connected="Boolean(endpoint)"
      :options-for="optionsFor"
      :empty-options="emptyOptions"
      :is-required="isRequired"
      :tr="tr"
      @submit="submitForm"
      @search="searchOptions"
      @search-soon="searchOptionsSoon"
      @picked="loadDependentOptionsFor"
    >
      <template #form-context="context"><slot name="form-context" v-bind="context" /></template>
      <template #form-summary="context"><slot name="form-summary" v-bind="context" /></template>
    </RecordFormDialog>

    <RecordDetailDialog
      v-model:visible="detailVisible"
      :title="detailTitle"
      :summary-title="detailSummaryTitle"
      :record="detailRecord"
      :follow-ups="detailFollowUps"
      :loading="detailLoading"
      :error="detailError"
      @retry="retryDetail"
    >
      <template #default="{ record }"><slot name="details" :record="record" /></template>
    </RecordDetailDialog>

    <RecordActionDialogs
      v-model:due-date-visible="actionDialogVisible"
      v-model:due-date="actionDueDate"
      v-model:confirm-visible="actionConfirmVisible"
      v-model:prompt-visible="actionPromptVisible"
      v-model:prompt-value="actionPromptValue"
      v-model:prompt-reason="actionPromptReason"
      :pending="actionPending"
      :confirm-text="actionConfirmText"
      :prompt-error="actionPromptError"
      :prompt-reason-error="actionPromptReasonError"
      :dialog-error="actionDialogError"
      :saving="actionSaving"
      @submit-due-date="submitActionDueDate"
      @confirm="confirmRowAction"
      @submit-prompt="submitPromptAction"
      @cancel="cancelAction"
    />
  </section>
</template>
