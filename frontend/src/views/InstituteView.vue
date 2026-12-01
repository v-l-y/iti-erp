<script setup>
import { computed, reactive, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import RecordDraft from '../components/RecordDraft.vue'
import { apiGet, apiMutate } from '../lib/api'
import { field, text } from '../lib/fields'
import { can, refreshSession, session } from '../lib/session'
const route = useRoute()
const fields = [
  text('official_name','Official institute name',true), text('mis_code','ITI MIS code',true),
  field('address_line','Address line','text',true), text('village_city','Village / city',true),
  text('block_locality','Block / locality'), text('district','District',true),
  field('pin_code','PIN code','text',true,[],'6 digits'), field('contact_number','Contact number','tel'),
  field('email','Email address','email'),
]
const definition = {
  title: 'Institute profile', subtitle: 'Institute identity, address and contact details', readiness: 'First institute setup connected',
  sections: [{ id: 'profile', label: 'Institute profile', title: 'First institute setup', description: 'A verified, trusted-invited Principal can create their first institute once.', writeOnly: true, endpoint: () => session.institutes.length ? null : '/api/institutes/initial', toPayload: values => ({ ...values, email: values.email.trim() || null, contact_number: values.contact_number.trim() || null }), afterSave: refreshSession, validate: values => ({ official_name: String(values.official_name || '').length > 200 ? 'Use 200 characters or fewer.' : '', mis_code: String(values.mis_code || '').length > 30 ? 'Use 30 characters or fewer.' : '', address_line: String(values.address_line || '').length > 255 ? 'Use 255 characters or fewer.' : '', village_city: String(values.village_city || '').length > 150 ? 'Use 150 characters or fewer.' : '', block_locality: String(values.block_locality || '').length > 150 ? 'Use 150 characters or fewer.' : '', district: String(values.district || '').length > 100 ? 'Use 100 characters or fewer.' : '', contact_number: String(values.contact_number || '').length > 15 ? 'Use 15 characters or fewer.' : '', email: String(values.email || '').length > 191 ? 'Use 191 characters or fewer.' : '' }), fields }],
}
const editable = fields.filter(item => item.name !== 'mis_code')
const profile = ref(null)
const loadError = ref('')
const error = ref('')
const notice = ref('')
const saving = ref(false)
const editing = ref(false)
const form = reactive({})
const instituteId = computed(() => route.path.startsWith('/app') ? session.activeInstitute?.id : null)

async function load() {
  loadError.value = ''
  if (!instituteId.value) return
  try { profile.value = (await apiGet(`/api/institutes/${instituteId.value}`)).data }
  catch (cause) { loadError.value = cause.message }
}
watch(instituteId, load, { immediate: true })

function openEdit() {
  for (const item of editable) form[item.name] = profile.value?.[item.name] ?? ''
  error.value = ''
  editing.value = true
}
async function save() {
  error.value = ''
  if (!/^[0-9]{6}$/.test(String(form.pin_code || ''))) { error.value = 'PIN code must be 6 digits.'; return }
  saving.value = true
  try {
    const payload = Object.fromEntries(editable.map(item => [item.name, String(form[item.name] ?? '').trim() || null]))
    profile.value = (await apiMutate(`/api/institutes/${instituteId.value}`, payload)).data
    editing.value = false
    notice.value = 'Institute profile updated.'
    await refreshSession(instituteId.value)
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
  }
}
</script>
<template>
  <section v-if="instituteId" class="module-page">
    <div class="page-heading"><h1>Institute profile</h1></div>
    <div v-if="notice" class="notice success-notice" role="status">{{ notice }}</div>
    <div v-if="loadError" class="notice error-notice" role="alert">{{ loadError }}</div>
    <div class="erp-list-panel">
      <div class="erp-list-toolbar">
        <h2>{{ profile?.official_name || session.activeInstitute.official_name }}</h2>
        <Button v-if="profile && can('institute.manage')" label="Edit profile" icon="pi pi-pencil" severity="secondary" @click="openEdit" />
      </div>
      <dl class="access-summary">
        <template v-for="item in fields" :key="item.name">
          <div><dt>{{ item.label }}</dt><dd>{{ (profile || session.activeInstitute)[item.name] || '—' }}</dd></div>
        </template>
      </dl>
    </div>
    <Dialog v-model:visible="editing" modal header="Edit institute profile" :style="{ width: 'min(720px, 95vw)' }" :breakpoints="{ '640px': '96vw' }">
      <form class="details-form" novalidate @submit.prevent="save">
        <div class="form-grid">
          <div class="form-field wide-field"><label for="institute-mis-code">ITI MIS code</label><InputText id="institute-mis-code" :model-value="profile?.mis_code" readonly /><small class="field-hint">The official MIS code cannot be changed.</small></div>
          <div v-for="item in editable" :key="item.name" class="form-field">
            <label :for="`institute-${item.name}`">{{ item.label }} <span v-if="item.required" class="required">*</span></label>
            <InputText :id="`institute-${item.name}`" v-model="form[item.name]" :type="item.type === 'email' ? 'email' : 'text'" :required="item.required" />
          </div>
        </div>
        <div v-if="error" class="notice error-notice" role="alert">{{ error }}</div>
        <div class="form-actions"><Button label="Cancel" severity="secondary" type="button" @click="editing = false" /><Button label="Save profile" icon="pi pi-save" type="submit" :loading="saving" /></div>
      </form>
    </Dialog>
  </section>
  <RecordDraft v-else :definition="definition" />
</template>
