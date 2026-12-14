<script setup>
import { permissionLabel } from '../lib/permissions'
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { apiGet, apiMutate } from '../lib/api'
import { can, session } from '../lib/session'
import { formatIst } from '../lib/datetime'
import { codeLabel, isStatusColumn, statusSeverity } from '../lib/labels'
import Menu from 'primevue/menu'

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
// The error summary lists the first few fields: a long admission form can fail dozens at once.
const showAllErrors = ref(false)
const records = ref([])
const loading = ref(false)
const saving = ref(false)
const apiError = ref('')
const listError = ref('')
const invalidDates = ref({})
const notice = ref('')
const referenceOptions = ref({})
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
const actionSaving = ref(false)
const detailSections = computed(() => Object.entries(detailRecord.value || {}).filter(([, rows]) => Array.isArray(rows)))
const previewMode = computed(() => route.path.startsWith('/ui'))
const section = computed(() => module.value.sections.find(item => item.id === selected.value) || module.value.sections[0])
const formSections = computed(() => {
  if (!section.value.formSectionNavigation) return []
  const found = new Map()
  for (const field of section.value.fields) {
    const number = String(field.group || '').match(/^(\d+)\./)?.[1]
    if (number && !found.has(number)) {
      found.set(number, {
        id: `${section.value.id}-form-section-${number}`,
        label: field.group,
      })
    }
  }
  return [...found.values()]
})
const activeFormSectionId = ref('')
const formScrollContent = ref(null)
const formNavigation = ref(null)
let formScrollRoot = null
function formSectionId(group) {
  const number = String(group || '').match(/^(\d+)\./)?.[1]
  return number ? `${section.value.id}-form-section-${number}` : ''
}
function findFormScrollRoot() {
  let element = formScrollContent.value?.parentElement
  while (element && element !== document.body) {
    const overflowY = getComputedStyle(element).overflowY
    if (['auto', 'scroll'].includes(overflowY) && element.scrollHeight > element.clientHeight) return element
    element = element.parentElement
  }
  return formScrollContent.value?.closest('.p-dialog-content') || document.scrollingElement
}
function setActiveFormSection(id) {
  if (!id || activeFormSectionId.value === id) return
  activeFormSectionId.value = id
  const button = [...(formNavigation.value?.querySelectorAll('[data-form-section-id]') || [])]
    .find(item => item.dataset.formSectionId === id)
  button?.scrollIntoView({ block: 'nearest', inline: 'nearest' })
}
function updateActiveFormSection() {
  if (!formScrollRoot || !formSections.value.length) return
  const rootRect = formScrollRoot.getBoundingClientRect()
  const threshold = rootRect.top + (formNavigation.value?.getBoundingClientRect().height || 0) + 8
  let active = formSections.value[0].id
  for (const item of formSections.value) {
    const heading = document.getElementById(item.id)
    if (heading && heading.getBoundingClientRect().top <= threshold) active = item.id
  }
  if (formScrollRoot.scrollTop + formScrollRoot.clientHeight >= formScrollRoot.scrollHeight - 2) {
    active = formSections.value[formSections.value.length - 1].id
  }
  setActiveFormSection(active)
}
function detachFormScroll() {
  formScrollRoot?.removeEventListener('scroll', updateActiveFormSection)
  formScrollRoot = null
}
function jumpToFormSection(item) {
  const heading = document.getElementById(item.id)
  if (!heading) return
  setActiveFormSection(item.id)
  const root = formScrollRoot || findFormScrollRoot()
  if (!root) {
    heading.scrollIntoView({ behavior: 'smooth', block: 'start' })
    return
  }
  const rootTop = root === document.scrollingElement ? 0 : root.getBoundingClientRect().top
  const navHeight = formNavigation.value?.getBoundingClientRect().height || 0
  const top = root.scrollTop + heading.getBoundingClientRect().top - rootTop - navHeight - 8
  root.scrollTo({ top: Math.max(0, top), behavior: 'smooth' })
}
watch([dialogVisible, formSections], async ([open]) => {
  detachFormScroll()
  if (!open || !formSections.value.length) return
  activeFormSectionId.value = formSections.value[0].id
  await nextTick()
  if (!dialogVisible.value) return
  formScrollRoot = findFormScrollRoot()
  formScrollRoot?.addEventListener('scroll', updateActiveFormSection, { passive: true })
  updateActiveFormSection()
}, { flush: 'post' })
onBeforeUnmount(detachFormScroll)
const canCreate = computed(() => {
  if (section.value.readOnly) return false
  if (previewMode.value) return true
  const permission = section.value.writePermission || module.value.writePermission
  return Boolean(endpoint.value) && (!permission || [permission].flat().some(can))
})
const previewFields = computed(() => section.value.fields.filter(f => {
  const value = form.value[f.name]
  return Array.isArray(value) ? value.length > 0 : String(value ?? '').trim() !== ''
}).map(f => ({ label: f.label, value: Array.isArray(form.value[f.name]) ? JSON.stringify(form.value[f.name]) : String(form.value[f.name]) })))
// A 'rows' field holds several records of the same shape (for example a trainee's qualifications); its section validates them.
const rowsGrid = field => ({ gridTemplateColumns: `${field.columns.map(column => `minmax(0, ${column.width || 1}fr)`).join(' ')} 2.5rem` })
const endpoint = computed(() => {
  const configured = section.value.endpoint
  return typeof configured === 'function' ? configured(session.activeInstitute?.id) : configured
})
const columns = computed(() => {
  const row = records.value[0]
  if (section.value.columns) return section.value.columns
  if (!row) return []
  const hidden = new Set(['created_at', 'updated_at', 'institute_id'])
  const keys = Object.keys(row).filter(key => !hidden.has(key) && !key.endsWith('_id'))
  return keys.filter((key, index) => index < 7 || key === 'status' || key.endsWith('_status'))
})
const searchText = ref('')
const firstRow = ref(0)
watch([searchText, section, () => session.activeInstitute?.id], () => { firstRow.value = 0 })
// Large registers (section.serverPaging) load one page at a time; the server applies the search to every record.
const PAGE_SIZE = 25
const serverPaged = computed(() => Boolean(section.value.serverPaging))
const totalRecords = ref(0)
let pageVersion = 0
let pagedQuery = ''
let searchTimer = null
const pagedPath = () => `${endpoint.value}${endpoint.value.includes('?') ? '&' : '?'}limit=${PAGE_SIZE}&offset=${firstRow.value}&q=${encodeURIComponent(searchText.value.trim())}`
async function loadPage() {
  if (!serverPaged.value || !endpoint.value || previewMode.value) return
  const version = ++pageVersion
  loading.value = true
  try {
    const result = await apiGet(pagedPath())
    if (version !== pageVersion) return
    records.value = Array.isArray(result?.data) ? result.data : []
    totalRecords.value = Number(result?.total ?? records.value.length)
    pagedQuery = searchText.value.trim()
  } catch (error) {
    if (version === pageVersion) listError.value = error.message
  } finally {
    if (version === pageVersion) loading.value = false
  }
}
watch(searchText, value => {
  if (!serverPaged.value || value.trim() === pagedQuery) return
  clearTimeout(searchTimer)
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
watch(() => section.value.deriveValues?.(form.value, referenceOptions.value), values => {
  if (values && typeof values.then === 'function') values.then(resolved => { if (resolved) Object.assign(form.value, resolved) }).catch(error => { apiError.value = error.message })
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
function isHidden(f) { return typeof f.hidden === 'function' ? f.hidden(form.value) : Boolean(f.hidden) }
function isRequired(f) { return typeof f.required === 'function' ? f.required(form.value) : Boolean(f.required) }
const visibleFields = computed(() => section.value.fields.filter(item => !isHidden(item)))
// A section may show its own wording for the shared texts and messages (the admission form is English / Hindi).
const tr = text => section.value.translate?.(text) ?? text

// Card-level and cell-level invalid highlighting for 'rows' / 'cards' fields so one mistake doesn't turn all 38 inputs red.
function isRowCardInvalid(fieldName, rowIndex) {
  const err = errors.value[fieldName]
  if (!err) return false
  const cardMatch = String(err).match(/#(\d+)/)
  if (!cardMatch) return true
  return Number(cardMatch[1]) - 1 === rowIndex
}
function isRowCellInvalid(fieldName, rowIndex, colName) {
  const cellMap = errors.value[`${fieldName}_cells`]
  if (cellMap && Object.keys(cellMap).length > 0) {
    return Boolean(cellMap[`${rowIndex}.${colName}`])
  }
  return false
}

// A long form (section.confirmDiscard) asks before Cancel, X or Escape throws away what was filled in. The form as it
// was before the first click or key is kept, so values loaded by the form itself do not count as filled in.
const discardVisible = ref(false)
let baseline = null
let discardAskedAt = 0
function markBaseline() { baseline ??= JSON.stringify(form.value) }
watch(dialogVisible, () => { baseline = null })
watch(discardVisible, () => { discardAskedAt = Date.now() })
function requestClose() {
  // The Escape that closes the question also reaches the form behind it.
  if (discardVisible.value || Date.now() - discardAskedAt < 300) return
  if (section.value.confirmDiscard && baseline !== null && JSON.stringify(form.value) !== baseline) {
    // After this key press, or the Escape that asks would also close the question.
    setTimeout(() => { discardVisible.value = true })
  }
  else dialogVisible.value = false
}
// Escape closes the form unless an open dropdown or date panel should close first.
function escapeDialog(close) { if (!document.querySelector('.p-select-overlay, .p-datepicker-panel')) close() }
// Detail dialogs: hide internal record numbers and show money in rupees.
const rupees = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' })
const detailKeys = row => Object.keys(row).filter(key => !/(^id$|_id$|^version_no$)/.test(key))
// Codes, registration numbers and dates read wrongly when broken across lines (PrimeFlex utility, no custom CSS).
function nowrapColumn(name) {
  return /(^|_)code$|(^|_)number$|(^|_)date$|_on$|_at$|^shift_name$|^prn$/.test(name) ? 'white-space-nowrap' : undefined
}
function formatDetail(key, value) {
  if (value !== null && value !== '' && /(amount|balance)$/.test(key) && Number.isFinite(Number(value))) {
    // A negative balance is money paid beyond the charges: shown as the trainee's credit.
    return /balance$/.test(key) && Number(value) < 0 ? `Credit ${rupees.format(-Number(value))}` : rupees.format(Number(value))
  }
  return codeLabel(formatIst(value), key) ?? '-'
}
function createDisabledReason() {
  if (canCreate.value || previewMode.value) return undefined
  const permission = [section.value.writePermission || module.value.writePermission].flat().filter(Boolean)[0]
  return permission ? `Needs the "${permissionLabel(permission)}" permission for this institute.` : undefined
}
function cellRaw(data, column) {
  return section.value.cellValue ? section.value.cellValue(data, column) : data[column]
}
function cellText(data, column) {
  const raw = cellRaw(data, column)
  return raw === null || raw === undefined || raw === '' ? '-' : codeLabel(formatIst(raw), column)
}
function humanize(value) {
  const acronyms = { dgt: 'DGT', itsu: 'ITSU', uid: 'UID', inr: 'INR', iprn: 'IPRN', sidh: 'SIDH', cts: 'CTS', aitt: 'AITT', ebc: 'EBC', obc: 'OBC', sc: 'SC', st: 'ST', ur: 'UR', ews: 'EWS', rcg: 'RCG' }
  return String(value).split('_').filter(Boolean).map(part => acronyms[part.toLowerCase()] || part.charAt(0).toUpperCase() + part.slice(1)).join(' ')
}

function initForm() {
  const defaults = {}
  for (const f of section.value.fields) {
    defaults[f.name] = f.type === 'feeItems'
      ? [{ fee_head_id: '', amount: null }]
      : f.type === 'rows' ? [f.newRow()] : f.defaultValue ?? ''
  }
  invalidDates.value = {}
  form.value = defaults
  errors.value = {}
  showAllErrors.value = false
  preview.value = false
  apiError.value = ''
  notice.value = ''
  requestAttemptFingerprint.value = ''
  requestAttemptKey.value = ''
}
async function loadRecords() {
  listError.value = ''
  searchText.value = ''; pagedQuery = ''; firstRow.value = 0
  const version = ++loadVersion
  pageVersion++
  loading.value = false
  records.value = []
  referenceOptions.value = {}
  apiError.value = ''
  if (!endpoint.value || previewMode.value || section.value.writeOnly) return
  loading.value = true
  try {
    // Pickers with optionsFrom.serverSearch load matches as the user types instead of the whole list.
    const dynamicFields = canCreate.value ? section.value.fields.filter(item => item.optionsFrom && !item.optionsFrom.serverSearch) : []
    const recordsPath = serverPaged.value ? pagedPath() : endpoint.value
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
    records.value = Array.isArray(resultByPath[recordsPath]?.data) ? resultByPath[recordsPath].data : []
    totalRecords.value = Number(resultByPath[recordsPath]?.total ?? records.value.length)
    pagedQuery = searchText.value.trim()
    for (const item of dynamicFields) {
      const source = item.optionsFrom
      const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
      const rows = resultByPath[path]?.data || []
      referenceOptions.value[item.name] = rows.filter(row => !source.filter || source.filter(row)).map(row => ({ label: source.label(row), value: row[source.value || 'id'], source: row }))
    }
    const initial = section.value.initialValues?.(route.query, referenceOptions.value)
    const initialKey = `${session.activeInstitute?.id}:${section.value.id}:${JSON.stringify(initial)}`
    if (initial && canCreate.value && !openedInitialForms.has(initialKey)) {
      openedInitialForms.add(initialKey)
      openForm(initial)
    }
  } catch (error) {
    if (version === loadVersion) listError.value = error.status === 403
      ? 'You do not have permission to view this register in this institute. Ask the Principal to grant the matching view permission.'
      : error.message
  } finally {
    if (version === loadVersion) loading.value = false
  }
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
  if (!accountId) return
  try {
    const response = await apiGet(source.endpoint(accountId, instituteId))
    if (!isCurrent()) return
    const rows = response.data?.[source.rowsKey || 'charges'] || []
    referenceOptions.value[field.name] = rows
      .map(row => ({ row, remaining: Number(row.amount) - Number(row.paid_amount) - Number(row.waived_amount) + Number(row.adjusted_amount || 0) }))
      .filter(item => source.includeSettled || item.remaining > 0)
      .map(({ row, remaining }) => ({
        label: `${row.head_name} · Charge #${row.id}${row.description && row.description !== row.head_name ? ` · ${row.description}` : ''} · Rs. ${remaining.toFixed(2)} remaining`,
        value: Number(row.id),
        source: { ...row, remaining: Number(remaining.toFixed(2)) },
      }))
  } catch (error) {
    if (isCurrent()) apiError.value = error.message
  }
}
async function loadDependentOptionsFor(changedField) {
  for (const candidate of section.value.fields) {
    if (candidate.loadOptionsFrom?.accountField === changedField.name) await loadDependentOptions(candidate)
  }
}
function addFeeItem(fieldName) {
  form.value[fieldName].push({ fee_head_id: '', amount: null })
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
  dialogVisible.value = false
  initForm()
}, { immediate: true })
watch(() => [selected.value, session.activeInstitute?.id, route.path], loadRecords, { immediate: true })
// On narrow screens the section menu scrolls sideways; keep the open section in view.
const sectionMenu = ref(null)
watch([selected, () => menuSections.value.length], async () => {
  await nextTick()
  if (typeof window === 'undefined' || window.innerWidth > 850) return
  sectionMenu.value?.querySelector('.section-button.selected')?.scrollIntoView({ inline: 'nearest', block: 'nearest' })
}, { immediate: true })
function pick(id) { router.replace({ query: { ...route.query, tab: id } }) }
// Row actions: up to two show as buttons; with more, the first stays a button and the rest go under "More".
const actionMenu = ref(null)
const actionMenuItems = ref([])
function visibleActions(row) {
  return (section.value.rowActions || []).filter(item => (!item.permission || can(item.permission)) && (!item.when || item.when(row)))
}
function openActionMenu(event, row) {
  actionMenuItems.value = visibleActions(row).slice(1).map(action => ({ label: action.label, icon: action.icon, command: () => doAction(row, action) }))
  actionMenu.value.toggle(event)
}
function doAction(row, action) {
  if (action.run) return action.run(row)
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
  await nextTick()
  const kept = notice.value
  await router.replace({ query: { ...route.query, tab: back.id } })
  await nextTick()
  notice.value = kept
  searchText.value = back.search
})
// Server-searched pickers: up to 20 matches per query; the chosen record is kept so the field always shows it.
const SEARCH_LIMIT = 20
const optionSearchTimers = {}
const optionSearchVersions = {}
async function searchOptions(field, query = '') {
  const source = field.optionsFrom
  const path = typeof source.endpoint === 'function' ? source.endpoint(session.activeInstitute?.id) : source.endpoint
  if (!path) return
  const version = (optionSearchVersions[field.name] || 0) + 1
  optionSearchVersions[field.name] = version
  try {
    const result = await apiGet(`${path}${path.includes('?') ? '&' : '?'}limit=${SEARCH_LIMIT}&offset=0&q=${encodeURIComponent(query.trim())}${source.serverQuery ? `&${source.serverQuery}` : ''}`)
    if (optionSearchVersions[field.name] !== version) return
    const found = (result?.data || []).filter(row => !source.filter || source.filter(row))
      .map(row => ({ label: source.label(row), value: row[source.value || 'id'], source: row, searchText: Object.values(row).filter(v => v !== null && typeof v !== 'object').join(' ') }))
    const current = (referenceOptions.value[field.name] || []).find(option => option.value === form.value[field.name])
    referenceOptions.value[field.name] = current && !found.some(option => option.value === current.value) ? [current, ...found] : found
  } catch (error) {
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
    if (isHidden(f)) continue
    const raw = form.value[f.name]
    const value = raw instanceof Date ? raw.toISOString() : String(raw ?? '').trim()
    if (f.type === 'feeItems') {
      if (!Array.isArray(raw) || raw.length < 1) found[f.name] = 'Add at least one fee head.'
      else {
        const heads = raw.map(item => String(item.fee_head_id || ''))
        if (heads.some(head => !head)) found[f.name] = 'Choose a fee head for every item.'
        else if (new Set(heads).size !== heads.length) found[f.name] = 'Each fee head can appear only once.'
        else if (raw.some(item => item.amount === null || item.amount === '' || !Number.isFinite(Number(item.amount)) || Number(item.amount) < 0)) found[f.name] = 'Enter a valid nonnegative amount for every fee head.'
      }
      continue
    }
    if (isRequired(f) && !value) found[f.name] = 'This field is required'
    if (value && f.type === 'number' && !Number.isFinite(Number(raw))) found[f.name] = 'Enter a valid number'
    if (value && f.type === 'number' && Number(raw) < 0) found[f.name] = 'Must not be negative'
    if (f.name === 'pin_code' && value && !/^\d{6}$/.test(value)) found[f.name] = 'Enter a six-digit PIN code'
    if (f.name === 'mobile_number' && value && !/^\d{10}$/.test(value)) found[f.name] = 'Enter a 10-digit mobile number'
    if (f.name === 'uid_number' && value && !/^[2-9]\d{11}$/.test(value)) found[f.name] = 'Enter a 12-digit Aadhaar number starting with 2-9'
    if (f.name === 'state_registration_number' && value && !/^[A-Za-z0-9]+$/.test(value)) found[f.name] = 'Use letters and numbers only'
    if (f.type === 'email' && value && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value)) found[f.name] = 'Enter a valid email address'
    if (['full_name','father_guardian_name','mother_name'].includes(f.name) && value.length > 99) found[f.name] = 'Use 99 characters or fewer'
    if (f.name === 'pwd_category' && ['Yes','YES',true,1].includes(form.value.has_disability) && !value) found[f.name] = 'Select a PWD category'
    if (f.name === 'pwd_category' && ['No','NO',false,0].includes(form.value.has_disability) && value) found[f.name] = 'Clear the PWD category when disability is No'
  }
  const values = form.value
  if (section.value.validate) {
    for (const [name, message] of Object.entries(section.value.validate(values, referenceOptions.value))) {
      if (!message) continue
      if (name.endsWith('_cells') && typeof message === 'object') {
        found[name] = message
      } else {
        found[name] = message
      }
    }
  }
  for (const name of Object.keys(invalidDates.value)) found[name] = `"${invalidDates.value[name]}" is invalid. Enter a date in DD/MM/YYYY format.`
  // A hidden field cannot be corrected, and its value is not asked for, so it never blocks saving.
  for (const f of section.value.fields) if (isHidden(f)) { delete found[f.name]; delete found[`${f.name}_cells`]; delete invalidDates.value[f.name] }
  for (const name of Object.keys(found)) {
    if (!name.endsWith('_cells')) found[name] = tr(found[name])
  }
  errors.value = found
  preview.value = !Object.keys(found).filter(k => !k.endsWith('_cells')).length
  return preview.value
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
// After a failed save, scroll to the top error summary banner so the user sees every message clearly and can click to jump.
const errorList = computed(() => Object.entries(errors.value).filter(([name, message]) => !name.endsWith('_cells') && message))
const errorCount = computed(() => errorList.value.length)
const listedErrors = computed(() => (showAllErrors.value ? errorList.value : errorList.value.slice(0, 6)))
// A label's for attribute may only point at a native control: PrimeVue renders a Select as a span and
// a rows field as a container, and Chrome reports a for pointing at those as a page error.
const labelFor = field => (['select', 'rows', 'feeItems'].includes(field.type) ? undefined : `${section.value.id}-${field.name}`)
// Native inputs inside repeated rows need their own id. A WeakMap gives each row object a stable
// number, so the id does not shift when a row above it is removed.
const rowIds = new WeakMap()
let rowIdSeq = 0
const rowId = item => {
  if (!item || typeof item !== 'object') return 'row'
  if (!rowIds.has(item)) rowIds.set(item, ++rowIdSeq)
  return rowIds.get(item)
}
const cellId = (field, item, column) => `${section.value.id}-${field.name}-${rowId(item)}-${column.name}`
// A failed field is announced with its message, and a required field says so before the asterisk is read.
const describedBy = field => {
  if (errors.value[field.name]) return `${section.value.id}-${field.name}-error`
  return hintFor(field) ? `${section.value.id}-${field.name}-hint` : undefined
}
function hintFor(field) {
  return typeof field.hint === 'function' ? field.hint(form.value, referenceOptions.value) : field.hint
}
function getFieldLabel(name) {
  const field = section.value.fields.find(f => f.name === name)
  return field?.label || name
}
function scrollToField(name) {
  const element = document.getElementById(`${section.value.id}-${name}`)
  if (element) {
    element.scrollIntoView({ block: 'center', behavior: 'smooth' })
    element.focus({ preventScroll: true })
  }
}
async function focusFirstError() {
  await nextTick()
  const dialogContent = document.querySelector('.p-dialog-content')
  const banner = dialogContent?.querySelector('.error-notice')
  if (banner) {
    // The summary is the form's first block: scroll to the dialog top so the count and the first
    // messages are visible instead of the middle of a long banner.
    dialogContent.scrollTo({ top: 0, behavior: 'smooth' })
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
  if (!validate()) { await focusFirstError(); return }
  if (!endpoint.value || previewMode.value) return
  saving.value = true
  apiError.value = ''
  try {
    const values = Object.fromEntries(section.value.fields.map(field => [field.name, apiValue(form.value[field.name])]))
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
    notice.value = result?.message || section.value.savedMessage?.(result) || (result?.id ? `Saved as record #${result.id}.` : 'Changes saved.')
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
  }
}
async function runAction(row, action) {
  if (actionSaving.value || previewMode.value) return
  if (action.detailsEndpoint) {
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
    }
    return
  }
  if (action.confirm) {
    actionPending.value = { row, action, promptedValue: undefined }
    actionConfirmText.value = typeof action.confirm === 'function' ? action.confirm(row) : action.confirm
    actionConfirmVisible.value = true
    return
  }
  await continueRowAction(row, action)
}

async function continueRowAction(row, action, confirmed = false) {
  let promptedValue
  if (action.prompt) {
    actionPending.value = { row, action }
    actionPromptValue.value = String(action.prompt.defaultValue ?? action.payload?.(row)?.[action.prompt.field] ?? '')
    actionPromptError.value = ''
    actionPromptReason.value = ''
    actionPromptVisible.value = true
    return
  }
  if (action.collectDueDate && (typeof action.collectDueDate !== 'function' || action.collectDueDate(row))) {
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
  const value = actionPromptValue.value.trim()
  if (action.prompt.required !== false && !value) {
    actionPromptError.value = 'Enter a value to continue.'
    return
  }
  if (action.prompt.reason && !actionPromptReason.value.trim()) {
    actionPromptError.value = 'Enter the reason to continue.'
    return
  }
  actionPromptVisible.value = false
  actionPending.value = null
  if (action.collectDueDate && (typeof action.collectDueDate !== 'function' || action.collectDueDate(row))) {
    actionPending.value = { row, action, promptedValue: value }
    actionDueDate.value = null
    actionDialogVisible.value = true
    return
  }
  await submitRowAction(row, action, null, value)
}

async function confirmRowAction() {
  if (!actionPending.value) return
  const { row, action } = actionPending.value
  actionConfirmVisible.value = false
  actionPending.value = null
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
    actionPending.value = null
    await loadRecords()
  } catch (error) {
    apiError.value = error.message
  } finally {
    actionSaving.value = false
  }
}

async function submitActionDueDate() {
  if (!actionPending.value) return
  const { row, action, promptedValue } = actionPending.value
  await submitRowAction(row, action, formatActionDate(actionDueDate.value), promptedValue)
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
      <div class="flex flex-wrap gap-2">
        <slot v-if="!previewMode" name="header-actions" />
        <Button v-if="section.endpoint && !previewMode" label="Refresh" icon="pi pi-refresh" severity="secondary" :disabled="loading" @click="loadRecords" />
        <span v-if="!section.noCreate && !section.readOnly" :title="createDisabledReason()">
          <Button :label="section.createLabel || 'New record'" icon="pi pi-plus" :disabled="!canCreate" @click="openForm" />
        </span>
      </div>
    </div>

    <Message v-if="notice" severity="success" :closable="false" role="status">{{ notice }}</Message>
    <Message v-if="apiError" severity="error" class="error-notice" :closable="false">{{ apiError }}</Message>

    <div class="flex flex-column lg:flex-row gap-3">
      <aside v-if="menuSections.length > 1" ref="sectionMenu" class="flex flex-column gap-1 lg:w-15rem flex-shrink-0" :aria-label="screenTitle + ' sections'">
        <p class="m-0 px-2 py-1 text-xs font-semibold text-color-secondary uppercase">{{ screenTitle }}</p>
        <Button
          v-for="item in menuSections"
          :key="item.id"
          type="button"
          :class="['section-button', 'w-full', { selected: section.id === item.id }]"
          :label="item.label"
          icon="pi pi-folder"
          :severity="section.id === item.id ? 'primary' : 'secondary'"
          :variant="section.id === item.id ? 'filled' : 'text'"
          :aria-current="section.id === item.id ? 'page' : undefined"
          @click="pick(item.id)"
        />
      </aside>

      <section class="flex-1 min-w-0 flex flex-column gap-3 surface-card border-1 surface-border border-round p-3">
        <div class="flex flex-column xl:flex-row xl:align-items-start justify-content-between gap-2">
          <div>
            <h2 class="m-0 text-xl font-bold">{{ section.title }}</h2>
            <p class="mt-1 mb-0 text-color-secondary text-sm">{{ section.description }}</p>
          </div>
          <div class="flex align-items-center gap-2">
            <InputText
              v-if="(recordCount || searchText) && (!$slots[section.id] || section.searchableSlot)"
              v-model="searchText"
              name="search"
              class="w-full xl:w-20rem"
              type="search"
              :aria-label="`Search ${section.title}`"
              :placeholder="`Search ${section.title.toLocaleLowerCase()}…`"
            />
            <span v-if="previewMode || !endpoint" class="text-xs text-color-secondary flex align-items-center gap-1 white-space-nowrap">
              <i class="pi pi-database" aria-hidden="true"></i> Local preview
            </span>
          </div>
        </div>

        <Message v-if="listError" severity="error" class="error-notice" :closable="false" role="alert">{{ listError }}</Message>
        <slot v-else-if="$slots[section.id]" :name="section.id" :records="filteredRecords" :loading="loading" :open-form="openForm" />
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
          <Column v-for="column in columns" :key="column" :field="column" :header="section.columnLabels?.[column] || humanize(column)" :body-class="nowrapColumn(column)">
            <template #body="{ data }">
              <Tag v-if="isStatusColumn(column) && cellRaw(data, column) !== null && cellRaw(data, column) !== undefined && cellRaw(data, column) !== ''" :value="cellText(data, column)" :severity="statusSeverity(cellRaw(data, column))" />
              <template v-else>{{ section.cellValue ? codeLabel(formatIst(section.cellValue(data, column)), column) : formatDetail(column, data[column]) }}</template>
            </template>
          </Column>
          <Column v-if="section.rowActions?.length" header="Actions" frozen align-frozen="right">
            <template #body="{ data }">
              <div class="flex align-items-center gap-2">
                <template v-for="(action, index) in visibleActions(data)" :key="action.label">
                  <template v-if="index === 0 || visibleActions(data).length <= 2">
                    <Button v-if="action.to" :label="action.label" size="small" severity="secondary" @click="router.push(action.to(data))" />
                    <Button v-else :label="action.label" :icon="action.icon" size="small" severity="secondary" @click="doAction(data, action)" />
                  </template>
                </template>
                <Button v-if="visibleActions(data).length > 2" label="More" icon="pi pi-angle-down" icon-pos="right" size="small" severity="secondary" text aria-haspopup="true" :aria-label="`More actions`" @click="openActionMenu($event, data)" />
              </div>
            </template>
          </Column>
          <template #empty>
            <div class="flex flex-column align-items-center justify-content-center gap-2 py-6 text-center">
              <i :class="searchText ? 'pi pi-search' : 'pi pi-inbox'" class="text-4xl text-color-secondary" aria-hidden="true"></i>
              <strong class="text-lg">{{ searchText ? 'No matching records' : (previewMode ? 'Preview has no saved records' : (endpoint ? 'No records yet' : 'This workflow is not connected yet')) }}</strong>
              <span class="text-color-secondary max-w-30rem">{{ searchText ? 'Try another name, code or status.' : (previewMode ? 'Open the protected workspace to work with saved records.' : (endpoint ? (canCreate && !section.noCreate ? (section.emptyHint || 'Create a record to start using this register.') : 'Saved records will appear here when available.') : 'This workflow needs a backend connection before it can save records.')) }}</span>
              <Button v-if="canCreate && !section.noCreate && !previewMode && !searchText" :label="section.createLabel || 'Create record'" icon="pi pi-plus" severity="secondary" @click="openForm" />
            </div>
          </template>
        </DataTable>
        <div v-if="!listError && !$slots[section.id]" class="flex justify-content-between gap-2 text-xs text-color-secondary">
          <span>{{ serverPaged ? (searchText.trim() ? `${totalRecords} matching records` : `${totalRecords} records`) : (filteredRecords.length === records.length ? `${records.length} records` : `${filteredRecords.length} of ${records.length} records`) }}</span>
          <span v-if="previewMode || !endpoint">Local preview: changes are not saved</span>
        </div>
        <Menu ref="actionMenu" :model="actionMenuItems" popup />
      </section>
    </div>

    <Dialog :visible="dialogVisible" @update:visible="requestClose" :close-on-escape="!discardVisible" modal :header="section.formTitle || ('New ' + section.title)" :style="{ width: 'min(860px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2 mb-3">
        <i class="pi pi-file-edit" aria-hidden="true"></i><span>{{ section.formDescription || section.description }}</span>
      </div>
      <Message v-if="apiError" severity="error" class="error-notice" :closable="false">{{ apiError }}</Message>
      <Message v-if="errorCount" severity="error" class="error-notice" :closable="false">
        <div class="flex flex-column gap-1">
          <span class="flex align-items-center gap-2 font-bold"><i class="pi pi-exclamation-triangle" aria-hidden="true"></i>{{ tr(errorCount === 1 ? '1 field to fix' : `${errorCount} fields to fix`) }}</span>
          <ul class="m-0 pl-4 overflow-auto max-h-10rem">
            <li v-for="[name, message] in listedErrors" :key="name">
              <a :href="'#' + section.id + '-' + name" class="text-red-700 underline" @click.prevent="scrollToField(name)">{{ getFieldLabel(name) }}: {{ message }}</a>
            </li>
          </ul>
          <Button
            v-if="errorList.length > listedErrors.length"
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
      <nav
        v-if="formSections.length"
        ref="formNavigation"
        :aria-label="tr('Admission form sections')"
        class="surface-overlay border-bottom-1 surface-border py-2 mb-2"
        style="position: sticky; top: 0; z-index: 3"
      >
        <div class="flex gap-2 overflow-x-auto pb-1">
          <Button
            v-for="item in formSections"
            :key="item.id"
            :label="item.label"
            :data-form-section-id="item.id"
            :severity="activeFormSectionId === item.id ? undefined : 'secondary'"
            :outlined="activeFormSectionId !== item.id"
            size="small"
            type="button"
            style="flex: 0 0 auto; white-space: nowrap"
            :aria-current="activeFormSectionId === item.id ? 'location' : undefined"
            @click="jumpToFormSection(item)"
          />
        </div>
      </nav>
      <form ref="formScrollContent" :id="section.id + '-form'" class="flex flex-column gap-3" novalidate @focusin.capture="markBaseline" @pointerdown.capture="markBaseline" @keydown.capture="markBaseline" @submit.prevent="submitForm" @keydown.esc.capture="escapeDialog(requestClose)">
        <slot name="form-context" :section="section" :form="form" :references="referenceOptions" :loading="loading" />
        <div class="grid">
          <template v-for="field in visibleFields" :key="section.id + field.name">
          <div v-if="field.group" class="col-12 flex flex-column gap-2">
            <h2
              v-if="formSectionId(field.group)"
              :id="formSectionId(field.group)"
              class="text-lg font-bold m-0"
              tabindex="-1"
              style="scroll-margin-top: 5.5rem"
            >{{ field.group }}</h2>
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
              <label :id="section.id + '-label-' + field.name" :for="labelFor(field)">{{ field.label }} <span v-if="isRequired(field)" class="text-red-500">*</span></label>
              <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :invalid="Boolean(errors[field.name])" :pt="{ root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
              <Select :aria-labelledby="section.id + '-label-' + field.name" v-else-if="field.type==='select'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" option-label="label" option-value="value" :placeholder="field.optionsFrom?.serverSearch ? tr('Type a name, SRN or mobile') : tr('Select an option')" :invalid="Boolean(errors[field.name])" :show-clear="Boolean(field.showClear)" :filter="Boolean(field.optionsFrom?.serverSearch)" :filter-fields="['label', 'searchText']" :auto-filter-focus="Boolean(field.optionsFrom?.serverSearch)" @filter="event => field.optionsFrom?.serverSearch && searchOptionsSoon(field, event.value)" @show="field.optionsFrom?.serverSearch && !optionsFor(field).length && searchOptions(field)" @update:model-value="loadDependentOptionsFor(field)" :pt="{ label: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
              <InputNumber v-else-if="field.type==='number'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :min="field.min ?? 0" :max="field.max" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:(field.decimals||0)" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" :required="isRequired(field)" />
              <div v-else-if="field.type==='feeItems'" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
                <div v-for="(item,index) in form[field.name]" :key="index" class="flex gap-2 align-items-center">
                  <Select v-model="item.fee_head_id" class="flex-1" :options="optionsFor(field)" option-label="label" option-value="value" placeholder="Choose fee head" :aria-label="`Fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
                  <InputNumber v-model="item.amount" class="flex-1" :input-id="`${section.id}-${field.name}-fee-${index}`" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" :use-grouping="true" mode="currency" currency="INR" locale="en-IN" :aria-label="`Amount for fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
                  <Button v-if="form[field.name].length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove fee head ${index+1}`" @click="form[field.name].splice(index,1)" />
                </div>
                <Button label="Add fee head" icon="pi pi-plus" severity="secondary" type="button" @click="addFeeItem(field.name)" />
              </div>
              <!-- layout 'cards': each record is a card of labelled boxes (for example one per examination passed), so nothing is cut short.
                   fixedRows: no Add button; the records given (one new card, or those loaded) are all there is. -->
              <div v-else-if="field.type==='rows' && field.layout==='cards'" :id="section.id+'-'+field.name" class="flex flex-column gap-3" role="group" :aria-labelledby="section.id + '-label-' + field.name" tabindex="-1">
                <fieldset v-for="(item,index) in form[field.name]" :key="index" :class="['border-1 border-round p-3 flex flex-column gap-2 m-0', isRowCardInvalid(field.name, index) ? 'border-red-500' : 'surface-border']">
                  <legend class="font-semibold px-1">{{ field.cardTitle ? field.cardTitle(item, index) : `${field.rowLabel || 'Row'} ${index+1}` }}</legend>
                  <div v-if="form[field.name].length > 1" class="flex justify-content-end">
                    <Button icon="pi pi-trash" :label="tr('Remove')" severity="danger" text size="small" type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" />
                  </div>
                  <div class="grid">
                    <template v-for="column in field.columns.filter(column => !column.when || column.when(item, form))" :key="column.name">
                      <label :class="['flex flex-column gap-1', column.wide ? 'col-12' : 'col-12 md:col-6']"><span>{{ column.label }}<span v-if="typeof column.required === 'function' ? column.required(item, form) : column.required" class="text-red-500"> *</span></span>
                        <Select v-if="column.type==='select'" v-model="item[column.name]" :options="typeof column.options === 'function' ? column.options(item) : column.options" option-label="label" option-value="value" :placeholder="tr('Select')" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                        <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                        <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                        <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.placeholder || undefined" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      </label>
                    </template>
                    <label v-for="detail in (field.rowDetails || []).filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 flex flex-column gap-1"><span>{{ detail.label }}<span v-if="detail.required" class="text-red-500"> *</span></span>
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
                <Button v-if="!field.fixedRows" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
              </div>
              <div v-else-if="field.type==='rows'" :id="section.id+'-'+field.name" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
                <div class="grid text-xs font-semibold text-color-secondary" :style="rowsGrid(field)" aria-hidden="true"><span v-for="column in field.columns" :key="column.name" class="col">{{ column.label }}</span><span class="col-fixed"></span></div>
                <div v-for="(item,index) in form[field.name]" :key="index" class="grid align-items-center" :style="rowsGrid(field)" role="group" :aria-label="`${field.rowLabel || 'Row'} ${index+1}`">
                  <!-- Each cell carries its column name, shown on narrow screens where the header row is hidden. -->
                  <div v-for="column in field.columns" :key="column.name" class="col flex flex-column gap-1">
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
                <Button v-if="!field.fixedRows" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
              </div>
              <DatePicker v-else-if="field.type==='date'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" @input="checkTypedDate(field.name, $event)" @update:model-value="delete invalidDates[field.name]" show-icon :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } } }" />
              <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.placeholder||undefined" :readonly="field.readOnly" :variant="field.readOnly ? 'filled' : undefined" :invalid="Boolean(errors[field.name])" :aria-describedby="describedBy(field)" :aria-required="isRequired(field) || undefined" />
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
            <label :id="section.id + '-label-' + field.name" :for="labelFor(field)">{{ field.label }} <span v-if="isRequired(field)" class="text-red-500">*</span></label>
            <Textarea v-if="field.type==='textarea'" :id="section.id+'-'+field.name" v-model="form[field.name]" rows="3" auto-resize :invalid="Boolean(errors[field.name])" :pt="{ root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
            <Select :aria-labelledby="section.id + '-label-' + field.name" v-else-if="field.type==='select'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :options="optionsFor(field)" option-label="label" option-value="value" :placeholder="field.optionsFrom?.serverSearch ? tr('Type a name, SRN or mobile') : tr('Select an option')" :invalid="Boolean(errors[field.name])" :show-clear="Boolean(field.showClear)" :filter="Boolean(field.optionsFrom?.serverSearch)" :filter-fields="['label', 'searchText']" :auto-filter-focus="Boolean(field.optionsFrom?.serverSearch)" @filter="event => field.optionsFrom?.serverSearch && searchOptionsSoon(field, event.value)" @show="field.optionsFrom?.serverSearch && !optionsFor(field).length && searchOptions(field)" @update:model-value="loadDependentOptionsFor(field)" :pt="{ label: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } }" />
            <InputNumber v-else-if="field.type==='number'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" :min="field.min ?? 0" :max="field.max" :min-fraction-digits="field.money?2:0" :max-fraction-digits="field.money?2:(field.decimals||0)" :use-grouping="field.money||false" :invalid="Boolean(errors[field.name])" :required="isRequired(field)" />
            <div v-else-if="field.type==='feeItems'" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
              <div v-for="(item,index) in form[field.name]" :key="index" class="flex gap-2 align-items-center">
                <Select v-model="item.fee_head_id" class="flex-1" :options="optionsFor(field)" option-label="label" option-value="value" placeholder="Choose fee head" :aria-label="`Fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
                <InputNumber v-model="item.amount" class="flex-1" :input-id="`${section.id}-${field.name}-fee-${index}`" :min="0" :min-fraction-digits="2" :max-fraction-digits="2" :use-grouping="true" mode="currency" currency="INR" locale="en-IN" :aria-label="`Amount for fee head ${index+1}`" :invalid="Boolean(errors[field.name])" />
                <Button v-if="form[field.name].length > 1" icon="pi pi-trash" severity="danger" text type="button" :aria-label="`Remove fee head ${index+1}`" @click="form[field.name].splice(index,1)" />
              </div>
              <Button label="Add fee head" icon="pi pi-plus" severity="secondary" type="button" @click="addFeeItem(field.name)" />
            </div>
            <!-- layout 'cards': each record is a card of labelled boxes (for example one per examination passed), so nothing is cut short.
                 fixedRows: no Add button; the records given (one new card, or those loaded) are all there is. -->
            <div v-else-if="field.type==='rows' && field.layout==='cards'" :id="section.id+'-'+field.name" class="flex flex-column gap-3" role="group" :aria-labelledby="section.id + '-label-' + field.name" tabindex="-1">
              <fieldset v-for="(item,index) in form[field.name]" :key="index" :class="['border-1 border-round p-3 flex flex-column gap-2 m-0', isRowCardInvalid(field.name, index) ? 'border-red-500' : 'surface-border']">
                <legend class="font-semibold px-1">{{ field.cardTitle ? field.cardTitle(item, index) : `${field.rowLabel || 'Row'} ${index+1}` }}</legend>
                <div v-if="form[field.name].length > 1" class="flex justify-content-end"><Button icon="pi pi-trash" :label="tr('Remove')" severity="danger" text size="small" type="button" :aria-label="`Remove ${field.rowLabel || 'row'} ${index+1}`" @click="form[field.name].splice(index,1)" /></div>
                <div class="grid">
                  <template v-for="column in field.columns.filter(column => !column.when || column.when(item, form))" :key="column.name">
                    <label :class="['flex flex-column gap-1', column.wide ? 'col-12' : 'col-12 md:col-6']"><span>{{ column.label }}<span v-if="typeof column.required === 'function' ? column.required(item, form) : column.required" class="text-red-500"> *</span></span>
                      <Select v-if="column.type==='select'" v-model="item[column.name]" :options="typeof column.options === 'function' ? column.options(item) : column.options" option-label="label" option-value="value" :placeholder="tr('Select')" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      <InputNumber v-else-if="column.type==='number'" v-model="item[column.name]" :input-id="cellId(field, item, column)" :min="column.min ?? 0" :max="column.max" :max-fraction-digits="column.decimals||0" :use-grouping="false" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                      <output v-else-if="column.type==='computed'" class="surface-100 border-round p-2" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`">{{ column.value(item) }}</output>
                      <InputText v-else v-model="item[column.name]" :id="cellId(field, item, column)" :placeholder="column.placeholder || undefined" :aria-label="`${column.label} (${field.rowLabel || 'row'} ${index+1})`" :invalid="isRowCellInvalid(field.name, index, column.name)" />
                    </label>
                  </template>
                  <label v-for="detail in (field.rowDetails || []).filter(item2 => item2.when(item, form))" :key="detail.name" class="col-12 flex flex-column gap-1"><span>{{ detail.label }}<span v-if="detail.required" class="text-red-500"> *</span></span>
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
              <Button v-if="!field.fixedRows" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
            </div>
            <div v-else-if="field.type==='rows'" :id="section.id+'-'+field.name" class="flex flex-column gap-2" role="group" :aria-labelledby="section.id + '-label-' + field.name">
              <div class="grid text-xs font-semibold text-color-secondary" :style="rowsGrid(field)" aria-hidden="true"><span v-for="column in field.columns" :key="column.name" class="col">{{ column.label }}</span><span class="col-fixed"></span></div>
              <div v-for="(item,index) in form[field.name]" :key="index" class="grid align-items-center" :style="rowsGrid(field)" role="group" :aria-label="`${field.rowLabel || 'Row'} ${index+1}`">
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
              <Button v-if="!field.fixedRows" :label="field.addLabel || 'Add row'" icon="pi pi-plus" severity="secondary" type="button" :disabled="Boolean(field.maxRows) && form[field.name].length >= field.maxRows" @click="form[field.name].push(field.newRow())" />
            </div>
            <DatePicker v-else-if="field.type==='date'" :input-id="section.id+'-'+field.name" v-model="form[field.name]" date-format="dd/mm/yy" @input="checkTypedDate(field.name, $event)" @update:model-value="delete invalidDates[field.name]" show-icon :invalid="Boolean(errors[field.name])" :pt="{ pcInputText: { root: { 'aria-required': isRequired(field) || undefined, 'aria-describedby': describedBy(field) } } }" />
            <InputText v-else :id="section.id+'-'+field.name" v-model="form[field.name]" :type="field.type||'text'" :autocomplete="field.type==='email'?'email':'off'" :placeholder="field.placeholder||undefined" :readonly="field.readOnly" :variant="field.readOnly ? 'filled' : undefined" :invalid="Boolean(errors[field.name])" :aria-describedby="describedBy(field)" :aria-required="isRequired(field) || undefined" />
            <small :id="section.id+'-'+field.name+'-error'" v-if="errors[field.name]" class="text-red-700 text-xs">{{ errors[field.name] }}</small>
            <small :id="section.id+'-'+field.name+'-hint'" v-else-if="hintFor(field)" class="text-color-secondary text-xs">{{ hintFor(field) }}</small>
          </div>
          </template>
        </div>
        <div v-if="preview && previewMode" class="surface-100 border-round p-3 flex flex-column gap-2" aria-live="polite">
          <strong class="flex align-items-center gap-2"><i class="pi pi-check-circle" aria-hidden="true"></i> {{ endpoint && !previewMode ? 'Ready to save' : 'Draft reviewed' }}</strong>
          <span class="text-color-secondary">{{ endpoint && !previewMode ? 'Validation passed. Saving will submit this record to the institute API.' : 'Validation passed. This preview has not been saved or submitted.' }}</span>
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
            :label="endpoint && !previewMode ? (section.saveLabel || 'Save record') : 'Review draft'"
            :icon="endpoint && !previewMode ? 'pi pi-save' : 'pi pi-check'"
            type="submit"
            :form="section.id + '-form'"
            :loading="saving"
          />
        </div>
      </template>
    </Dialog>

    <Dialog v-model:visible="discardVisible" modal :header="tr('Close without saving?')" :style="{ width: 'min(480px, 95vw)' }">
      <p class="mt-0">{{ tr('What you filled in this form will be lost.') }}</p>
      <div class="flex flex-wrap justify-content-end gap-2">
        <Button :label="tr('Keep filling')" autofocus type="button" @click="discardVisible = false" />
        <Button :label="tr('Close without saving')" severity="danger" type="button" @click="discardVisible = false; dialogVisible = false" />
      </div>
    </Dialog>

    <Dialog v-model:visible="detailVisible" modal :header="detailTitle" :style="{ width: 'min(1100px, 96vw)' }" :breakpoints="{ '640px': '98vw' }">
      <div v-if="detailLoading" class="text-color-secondary">Loading records…</div>
      <Message v-else-if="detailError" severity="error" class="error-notice" :closable="false" role="alert">{{ detailError }}</Message>
      <div v-else-if="detailRecord" class="flex flex-column gap-3">
        <div v-if="detailFollowUps.length" class="flex flex-wrap gap-2">
          <Button v-for="item in detailFollowUps" :key="item.label" :label="item.label" :icon="item.icon" :severity="item.severity || 'secondary'" size="small" type="button" @click="item.open" />
        </div>
        <section v-if="detailRecord.account" class="flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">{{ detailSummaryTitle }}</h3>
          <dl class="grid m-0">
            <div v-for="key in detailKeys(detailRecord.account)" :key="key" class="col-12 md:col-6 flex flex-column">
              <dt class="text-color-secondary text-sm">{{ humanize(key) }}</dt>
              <dd class="m-0 font-medium">{{ formatDetail(key, detailRecord.account[key]) }}</dd>
            </div>
          </dl>
        </section>
        <section v-for="([name,rows]) in detailSections" :key="name" class="flex flex-column gap-2">
          <h3 class="m-0 text-lg font-bold">{{ humanize(name) }} <span class="text-color-secondary">({{ rows.length }})</span></h3>
          <DataTable v-if="rows.length" :value="rows" responsive-layout="scroll" size="small">
            <Column v-for="column in detailKeys(rows[0])" :key="column" :field="column" :header="humanize(column)">
              <template #body="{ data }">
                <Tag v-if="isStatusColumn(column) && data[column] !== null && data[column] !== undefined && data[column] !== ''" :value="codeLabel(formatIst(data[column]), column)" :severity="statusSeverity(data[column])" />
                <template v-else>{{ formatDetail(column, data[column]) }}</template>
              </template>
            </Column>
          </DataTable>
          <p v-else class="text-color-secondary text-sm m-0">No {{ humanize(name).toLocaleLowerCase() }} recorded yet.</p>
        </section>
      </div>
    </Dialog>

    <Dialog v-model:visible="actionDialogVisible" modal header="Set next due date" :style="{ width: 'min(520px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2 mb-3">
        <i class="pi pi-calendar" aria-hidden="true"></i><span>Choose a next due date for any balance created by this action. Leave blank to retain the account’s current date.</span>
      </div>
      <div class="flex flex-column gap-2 mb-3">
        <label for="row-action-due-date">Next due date</label>
        <DatePicker input-id="row-action-due-date" v-model="actionDueDate" date-format="dd/mm/yy" show-icon />
      </div>
      <Message v-if="apiError" severity="error" class="error-notice" :closable="false" role="alert">{{ apiError }}</Message>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" :disabled="actionSaving" @click="actionDialogVisible=false"/>
        <Button :label="actionPending?.action.label || 'Continue'" icon="pi pi-check" type="button" :loading="actionSaving" @click="submitActionDueDate"/>
      </div>
    </Dialog>

    <Dialog v-model:visible="actionConfirmVisible" modal header="Confirm action" :style="{ width: 'min(560px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <div class="surface-100 border-round p-3 text-sm flex align-items-start gap-2 mb-3">
        <i class="pi pi-exclamation-triangle" aria-hidden="true"></i><span>{{ actionConfirmText }}</span>
      </div>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" @click="actionConfirmVisible=false; actionPending=null"/>
        <Button label="Confirm and continue" icon="pi pi-check" type="button" @click="confirmRowAction"/>
      </div>
    </Dialog>

    <Dialog v-if="actionPending?.action.prompt" v-model:visible="actionPromptVisible" modal :header="actionPending.action.prompt.title || 'Enter required information'" :style="{ width: 'min(560px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <form class="flex flex-column gap-3" novalidate @submit.prevent="submitPromptAction">
        <div class="surface-100 border-round p-3 text-sm text-color-secondary flex align-items-start gap-2">
          <i class="pi pi-info-circle" aria-hidden="true"></i><span>{{ actionPending?.action.prompt.message }}</span>
        </div>
        <p v-if="actionPending?.action.prompt.context" class="surface-100 border-round p-3 m-0">{{ actionPending.action.prompt.context(actionPending.row) }}</p>
        <div class="flex flex-column gap-2">
          <label for="row-action-prompt">{{ actionPending?.action.prompt.label || 'Value' }} <span v-if="actionPending?.action.prompt.required !== false" class="text-red-500">*</span></label>
          <InputText id="row-action-prompt" v-model="actionPromptValue" :type="actionPending?.action.prompt.type || 'text'" :invalid="Boolean(actionPromptError)" :maxlength="actionPending?.action.prompt.maxLength || 255" autofocus />
          <small v-if="actionPromptError" class="text-red-500 text-xs" role="alert">{{ actionPromptError }}</small>
        </div>
        <div v-if="actionPending?.action.prompt.reason" class="flex flex-column gap-2">
          <label for="row-action-reason">{{ actionPending.action.prompt.reason.label || 'Reason' }} <span class="text-red-500">*</span></label>
          <InputText id="row-action-reason" v-model="actionPromptReason" maxlength="500" />
        </div>
        <div class="flex justify-content-end gap-2">
          <Button label="Cancel" severity="secondary" type="button" @click="actionPromptVisible=false; actionPending=null"/>
          <Button label="Continue" icon="pi pi-check" type="submit"/>
        </div>
      </form>
    </Dialog>
  </section>
</template>
