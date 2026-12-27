<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { focusLostToError } from '../lib/focus'
import { blankCount, fillBlanks, suggestions, whatsappTemplate } from '../lib/messageTypes'
import { vReveal } from '../lib/reveal'

// The messages staff choose from in Send message. Email needs only the text; SMS and WhatsApp also need their approval.
const props = defineProps({
  instituteId: { type: [Number, String], required: true },
  instituteName: { type: String, required: true },
})
const path = `/api/institutes/${props.instituteId}/message-types`
const languages = [{ value: 'en', label: 'English' }, { value: 'en_US', label: 'English (US)' }, { value: 'hi', label: 'Hindi' }]
const types = ref([])
const channels = ref({}) // which college accounts are set up
const loading = ref(true)
const loadError = ref('')
const editing = ref(false)
const saving = ref(false)
const removing = ref(false) // Delete was pressed once
const error = ref('')
const notice = ref('')
const form = reactive({ id: null, title: '', message: '', sms_template_id: '', whatsapp_template: '', whatsapp_language: 'en', test_mobile: '' })
const ideas = computed(() => suggestions(props.instituteName))
// Approved ways whose account is set up get a test message before the type is saved.
const tests = computed(() => [
  ...(form.sms_template_id.trim() && channels.value.SMS ? ['SMS'] : []),
  ...(form.whatsapp_template.trim() && channels.value.WHATSAPP ? ['WhatsApp'] : []),
])
function show(result) {
  types.value = result.data
  channels.value = result.channels
}
async function load() {
  loading.value = true
  loadError.value = ''
  try { show(await apiGet(path)) }
  catch (cause) { loadError.value = cause.message }
  finally { loading.value = false }
}
onMounted(load)
defineExpose({ load })

function open(type = null) {
  Object.assign(form, {
    id: type?.id ?? null, title: type?.title || '', message: type?.message || '', sms_template_id: type?.sms_template_id || '',
    whatsapp_template: type?.whatsapp_template || '', whatsapp_language: type?.whatsapp_language || 'en', test_mobile: '',
  })
  error.value = ''
  notice.value = ''
  removing.value = false
  editing.value = true
}

async function change(suffix, body, done) {
  if (saving.value) return
  error.value = ''
  saving.value = true
  try {
    // The server sends the test messages before it answers.
    show(await apiMutate(`${path}${suffix}`, body, { timeoutMs: 60000 }))
    editing.value = false
    notice.value = done
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
    focusLostToError()
  }
}
function save() {
  const payload = { title: form.title.trim(), message: form.message.trim(), sms_template_id: form.sms_template_id.trim(), whatsapp_template: form.whatsapp_template.trim() }
  if (!payload.title || !payload.message) { error.value = 'Write the title and the message.'; return }
  if (payload.whatsapp_template) payload.whatsapp_language = form.whatsapp_language
  if (tests.value.length) {
    payload.test_mobile = form.test_mobile.trim()
    if (!payload.test_mobile) { error.value = 'Enter your mobile number for the test message.'; return }
  }
  change(form.id ? `/${form.id}` : '', payload, tests.value.length ? `${payload.title} saved. A test ${tests.value.join(' and ')} was sent to ${payload.test_mobile}: check that it arrived.` : `${payload.title} saved.`)
}
function remove() {
  if (!removing.value) { removing.value = true; return }
  change(`/${form.id}/delete`, {}, `${form.title} deleted.`)
}
</script>

<template>
  <Card>
    <template #title><h2 class="m-0 text-xl font-medium">Message types</h2></template>
    <template #content>
      <Button label="Add message type" icon="pi pi-plus" size="small" class="mb-3" :disabled="loading || Boolean(loadError)" @click="open()" />
      <LoadError v-if="loadError" :message="loadError" @retry="load" />
      <Message v-if="notice" class="mb-2" severity="success" :closable="false" role="status">{{ notice }}</Message>
      <DataTable v-if="!loadError" :value="types" :loading="loading" data-key="id">
        <template #empty>No message type yet. Add one for each notice or invitation you send often.</template>
        <Column header="Title"><template #body="{ data }"><span class="font-bold">{{ data.title }}</span></template></Column>
        <Column header="Message" style="min-width: 18rem"><template #body="{ data }"><span style="white-space: pre-line">{{ fillBlanks(data.message, []) }}</span></template></Column>
        <Column header="Can go by">
          <template #body="{ data }">
            <div class="flex flex-wrap gap-1">
              <Tag value="Email" severity="success" />
              <Tag :value="data.whatsapp_template ? 'WhatsApp' : 'WhatsApp: not approved'" :severity="data.whatsapp_template ? 'success' : 'secondary'" />
              <Tag :value="data.sms_template_id ? 'SMS' : 'SMS: not approved'" :severity="data.sms_template_id ? 'success' : 'secondary'" />
            </div>
          </template>
        </Column>
        <Column header="Actions">
          <template #body="{ data }"><Button label="Edit" icon="pi pi-pencil" size="small" severity="secondary" :aria-label="`Edit ${data.title}`" @click="open(data)" /></template>
        </Column>
      </DataTable>
    </template>
  </Card>
  <Dialog v-model:visible="editing" :header="form.id ? 'Edit message type' : 'Add message type'" :closable="!saving">
    <form id="message-type-form" class="flex flex-column gap-3" novalidate autocomplete="off" @submit.prevent="save">
      <div v-if="!form.id">
        <div class="mb-2">Start from an example, or write your own:</div>
        <div class="flex flex-wrap gap-2">
          <Button v-for="idea in ideas" :key="idea.title" :label="idea.title" size="small" severity="secondary" outlined type="button" @click="Object.assign(form, idea)" />
        </div>
      </div>
      <div class="flex flex-column gap-2">
        <label for="type-title">Title</label>
        <InputText id="type-title" v-model="form.title" maxlength="60" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="type-message">Message</label>
        <Textarea id="type-message" v-model="form.message" rows="4" maxlength="1000" auto-resize fluid />
        <small class="text-color-secondary">{#var#} is a blank, filled in when sending. This message has {{ blankCount(form.message) }}. By email it can go as soon as it is saved.</small>
      </div>
      <div class="flex flex-column gap-2">
        <label for="type-whatsapp">WhatsApp template name (optional)</label>
        <InputText id="type-whatsapp" v-model="form.whatsapp_template" maxlength="512" fluid />
        <small class="text-color-secondary">For WhatsApp, Meta must first approve this text as a template<template v-if="form.message.trim()">: “{{ whatsappTemplate(form.message.trim()) }}”</template>.</small>
      </div>
      <div v-if="form.whatsapp_template.trim()" class="flex flex-column gap-2">
        <label for="type-language">WhatsApp template language</label>
        <Select v-model="form.whatsapp_language" input-id="type-language" :options="languages" option-label="label" option-value="value" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="type-sms">SMS message ID, from Fast2SMS (optional)</label>
        <InputText id="type-sms" v-model="form.sms_template_id" inputmode="numeric" maxlength="30" fluid />
        <small class="text-color-secondary">For SMS, this exact message must first be approved on DLT, then added in Fast2SMS to get this number.</small>
      </div>
      <div v-if="tests.length" class="flex flex-column gap-2">
        <label for="type-test">Your mobile number for the test {{ tests.join(' and ') }}</label>
        <InputText id="type-test" v-model="form.test_mobile" inputmode="numeric" maxlength="10" fluid />
      </div>
      <div v-if="error" v-reveal><Message severity="error" class="error-notice" :closable="false">{{ error }}</Message></div>
    </form>
    <template #footer>
      <Button v-if="form.id" :label="removing ? 'Press again to delete' : 'Delete'" icon="pi pi-trash" severity="danger" text type="button" class="mr-auto" :disabled="saving" @click="remove" />
      <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
      <Button :label="tests.length ? 'Test and save' : 'Save'" icon="pi pi-save" type="submit" form="message-type-form" :loading="saving" :disabled="saving" />
    </template>
  </Dialog>
</template>
