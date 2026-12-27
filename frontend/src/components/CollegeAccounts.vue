<script setup>
import { onMounted, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { fillMessage } from '../lib/feeReminder'
import { focusLostToError } from '../lib/focus'
import InstituteMailbox from './InstituteMailbox.vue'
import MessageSenders from './MessageSenders.vue'
import { vReveal } from '../lib/reveal'

// The college's own email, WhatsApp and SMS accounts, each with the fee reminder it sends. The message here is used by email and by messages from the staff member's own app.
const props = defineProps({
  instituteId: { type: [Number, String], required: true },
  instituteName: { type: String, required: true },
  email: { type: String, default: '' },
  phone: { type: String, default: '' },
})
const emit = defineEmits(['saved'])
const path = `/api/institutes/${props.instituteId}/reminder-message`
const wording = ref(null)
const editing = ref(false)
const draft = ref('')
const saving = ref(false)
const error = ref('')
const loadError = ref('')
const example = text => fillMessage(text, { full_name: 'Ravi Kumar', balance: '5000.00' }, props.instituteName)

async function load() {
  loadError.value = ''
  try { wording.value = (await apiGet(path)).data }
  catch (cause) { loadError.value = cause.message }
}
onMounted(load)
function edit() {
  draft.value = wording.value.message
  error.value = ''
  editing.value = true
}
async function save() {
  if (saving.value) return
  error.value = ''
  if (!draft.value.trim()) { error.value = 'Write the message.'; return }
  saving.value = true
  try {
    wording.value = (await apiMutate(path, { message: draft.value })).data
    editing.value = false
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
    focusLostToError()
  }
}
</script>

<template>
  <Card>
    <template #title><h2 class="m-0 text-xl font-medium">College accounts</h2></template>
    <template #content>
      <p class="mt-0 mb-1">Fee reminders and the messages of this page are sent from these accounts. Sending from your own app needs no setting.</p>
      <p class="mt-0 text-color-secondary">जिसकी setting भरेंगे, वह college की तरफ से जाएगा। अपने app से भेजना हमेशा चलता है।</p>
      <LoadError v-if="loadError" class="mb-2" :message="`Reminder text: ${loadError}`" @retry="load" />
      <InstituteMailbox :institute-id="instituteId" :suggested="email">
        <template #message>
          <template v-if="wording">
            <div style="white-space: pre-line">{{ wording.message }}</div>
            <small class="block mt-1 text-color-secondary">Also used when staff send from their own app. College SMS and WhatsApp keep their approved text.</small>
            <Button label="Edit message" icon="pi pi-pencil" size="small" text class="mt-1 px-0" @click="edit" />
          </template>
        </template>
      </InstituteMailbox>
      <MessageSenders :institute-id="instituteId" :institute-name="instituteName" :phone="phone" channel="WHATSAPP" @saved="emit('saved')" />
      <MessageSenders :institute-id="instituteId" :institute-name="instituteName" :phone="phone" channel="SMS" @saved="emit('saved')" />
    </template>
  </Card>
  <Dialog v-model:visible="editing" header="Edit reminder message" :closable="!saving">
    <form id="reminder-message-form" class="flex flex-column gap-3" novalidate @submit.prevent="save">
      <div class="flex flex-column gap-2">
        <label for="reminder-message">Message</label>
        <Textarea id="reminder-message" v-model="draft" rows="6" maxlength="1000" auto-resize fluid />
        <small class="text-color-secondary">{name}, {amount} and {institute} are filled in for each trainee. The due date and application number are added below the message.</small>
      </div>
      <div>
        <div class="text-color-secondary text-sm mb-1">Example</div>
        <div class="surface-100 border-round p-2" style="white-space: pre-line">{{ example(draft) }}</div>
      </div>
      <div v-if="error" v-reveal><Message severity="error" class="error-notice" :closable="false">{{ error }}</Message></div>
    </form>
    <template #footer>
      <Button label="Use standard text" severity="secondary" text type="button" class="mr-auto" :disabled="saving" @click="draft = wording.default_message" />
      <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
      <Button label="Save message" icon="pi pi-save" type="submit" form="reminder-message-form" :loading="saving" :disabled="saving" />
    </template>
  </Dialog>
</template>
