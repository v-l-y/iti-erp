<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { focusLostToError } from '../lib/focus'
import { blankCount, fillBlanks, suggestions } from '../lib/smsTypes'
import MessageSenders from './MessageSenders.vue'

// The college SMS account, and each text the Principal had approved on DLT for Send message.
const props = defineProps({
  instituteId: { type: [Number, String], required: true },
  instituteName: { type: String, required: true },
  phone: { type: String, default: '' },
})
const path = `/api/institutes/${props.instituteId}/sms-types`
const types = ref([])
const ready = ref(false) // the college SMS account is set up
const loading = ref(true)
const loadError = ref('')
const editing = ref(false)
const saving = ref(false)
const removing = ref(false) // Delete was pressed once
const error = ref('')
const notice = ref('')
const form = reactive({ id: null, title: '', message: '', template_id: '', test_mobile: '' })
const ideas = computed(() => suggestions(props.instituteName))
function show(result) {
  types.value = result.data
  ready.value = result.ready
}
async function load() {
  try { show(await apiGet(path)) }
  catch (cause) { loadError.value = cause.message }
  finally { loading.value = false }
}
onMounted(load)

function open(type = null) {
  Object.assign(form, { id: type?.id ?? null, title: type?.title || '', message: type?.message || '', template_id: type?.template_id || '', test_mobile: '' })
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
    // The server sends the test SMS before it answers.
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
  const payload = { title: form.title.trim(), message: form.message.trim(), template_id: form.template_id.trim() }
  if (ready.value) payload.test_mobile = form.test_mobile.trim()
  if (Object.values(payload).some(value => !value)) { error.value = 'Fill in every field.'; return }
  change(form.id ? `/${form.id}` : '', payload, ready.value ? `${payload.title} saved. A test SMS was sent to ${payload.test_mobile}: check that it arrived.` : `${payload.title} saved.`)
}
function remove() {
  if (!removing.value) { removing.value = true; return }
  change(`/${form.id}/delete`, {}, `${form.title} deleted.`)
}
</script>

<template>
  <Card>
    <template #title>SMS settings</template>
    <template #content>
      <MessageSenders :institute-id="instituteId" :institute-name="instituteName" :phone="phone" channel="SMS" @saved="load" />
      <Button label="Add SMS type" icon="pi pi-plus" size="small" class="mb-3" :disabled="loading || Boolean(loadError)" @click="open()" />
      <Message v-if="loadError" severity="error" class="error-notice" :closable="false">{{ loadError }}</Message>
      <Message v-if="notice" class="mb-2" severity="success" :closable="false" role="status">{{ notice }}</Message>
      <DataTable v-if="types.length" :value="types" :loading="loading" data-key="id" size="small" scrollable>
        <Column header="Title"><template #body="{ data }"><span class="font-bold">{{ data.title }}</span></template></Column>
        <Column header="Message" style="min-width: 18rem"><template #body="{ data }"><span style="white-space: pre-line">{{ fillBlanks(data.message, []) }}</span></template></Column>
        <Column>
          <template #body="{ data }"><Button icon="pi pi-pencil" size="small" severity="secondary" text :aria-label="`Edit ${data.title}`" @click="open(data)" /></template>
        </Column>
      </DataTable>
    </template>
  </Card>
  <Dialog v-model:visible="editing" modal :header="form.id ? 'Edit SMS type' : 'Add SMS type'" :closable="!saving" :style="{ width: 'min(620px, 95vw)' }">
    <form class="flex flex-column gap-3" novalidate autocomplete="off" @submit.prevent="save">
      <div v-if="!form.id">
        <div class="mb-2">Start from an example, or write your own:</div>
        <div class="flex flex-wrap gap-2">
          <Button v-for="idea in ideas" :key="idea.title" :label="idea.title" size="small" severity="secondary" outlined type="button" @click="Object.assign(form, idea)" />
        </div>
      </div>
      <div class="flex flex-column gap-2">
        <label for="sms-title">Title</label>
        <InputText id="sms-title" v-model="form.title" maxlength="60" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="sms-message">Message, exactly as approved on DLT</label>
        <Textarea id="sms-message" v-model="form.message" rows="4" maxlength="1000" auto-resize fluid />
        <small class="text-color-secondary">{#var#} is a blank, filled in when sending, up to 30 characters. This message has {{ blankCount(form.message) }}.</small>
      </div>
      <div class="flex flex-column gap-2">
        <label for="sms-template">Message ID (from Fast2SMS)</label>
        <InputText id="sms-template" v-model="form.template_id" inputmode="numeric" maxlength="30" fluid />
        <small class="text-color-secondary">Get the message approved on DLT first, then add it in Fast2SMS to get this number.</small>
      </div>
      <div v-if="ready" class="flex flex-column gap-2">
        <label for="sms-test">Your mobile number for the test SMS</label>
        <InputText id="sms-test" v-model="form.test_mobile" inputmode="numeric" maxlength="10" fluid />
      </div>
      <Message v-if="error" severity="error" class="error-notice" :closable="false">{{ error }}</Message>
      <div class="flex flex-wrap justify-content-end gap-2">
        <Button v-if="form.id" :label="removing ? 'Press again to delete' : 'Delete'" icon="pi pi-trash" severity="danger" text type="button" class="mr-auto" :disabled="saving" @click="remove" />
        <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
        <Button :label="ready ? 'Test and save' : 'Save'" icon="pi pi-save" type="submit" :loading="saving" :disabled="saving" />
      </div>
    </form>
  </Dialog>
</template>
