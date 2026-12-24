<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { approvedReminder } from '../lib/feeReminder'
import { focusLostToError } from '../lib/focus'
import ReminderWay from './ReminderWay.vue'
import { vReveal } from '../lib/reveal'

// The college's own SMS or WhatsApp account. It carries fee reminders and the messages of Send message. A saved key never comes back to the screen.
const props = defineProps({
  instituteId: { type: [Number, String], required: true },
  instituteName: { type: String, required: true },
  phone: { type: String, default: '' },
  channel: { type: String, required: true, validator: value => ['SMS', 'WHATSAPP'].includes(value) },
})
const emit = defineEmits(['saved'])
const ways = {
  SMS: {
    label: 'SMS', icon: 'pi pi-comment', senderLabel: 'Sender ID (6 letters, from DLT)', templateLabel: 'Message ID (from Fast2SMS)', secretLabel: 'Fast2SMS API key', blanks: ['{#var#}', '{#var#}'],
    help: 'Needs a Fast2SMS account, DLT registration in the college name, and this message approved on DLT and added in Fast2SMS:',
    needs: 'Needs a Fast2SMS account and DLT registration in the college name.',
    approval: 'Fixed text: a change must first be approved on DLT.',
    summary: row => `Sent from sender ID ${row.sender_id}`,
  },
  WHATSAPP: {
    label: 'WhatsApp', icon: 'pi pi-whatsapp', senderLabel: 'Phone number ID (from Meta, not the mobile number)', templateLabel: 'Template name', secretLabel: 'Permanent access token', blanks: ['{{1}}', '{{2}}'],
    help: 'Needs the college number on the WhatsApp Business Platform (Meta), and this message approved there as a Utility template:',
    needs: 'Needs the college number on the WhatsApp Business Platform (Meta).',
    approval: 'Fixed text: a change must first be approved by Meta.',
    summary: row => `Set up with template ${row.template_id}`,
  },
}
const languages = [{ value: 'en', label: 'English' }, { value: 'en_US', label: 'English (US)' }, { value: 'hi', label: 'Hindi' }]
const path = `/api/institutes/${props.instituteId}/message-senders`
const senders = ref(null)
const loadError = ref('')
const editing = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const form = reactive({ sender_id: '', template_id: '', template_language: 'en', secret: '', test_mobile: '' })
const way = computed(() => ways[props.channel])
const template = blanks => approvedReminder(blanks, props.instituteName, props.phone)

async function load() {
  loadError.value = ''
  try { senders.value = (await apiGet(path)).data }
  catch (cause) { loadError.value = cause.message }
}
onMounted(load)

function open() {
  const current = senders.value[props.channel]
  Object.assign(form, { sender_id: current?.sender_id || '', template_id: current?.template_id || '', template_language: current?.template_language || 'en', secret: '', test_mobile: '' })
  error.value = ''
  notice.value = ''
  editing.value = true
}

async function save() {
  if (saving.value) return
  error.value = ''
  const payload = Object.fromEntries(Object.entries(form).map(([key, value]) => [key, value.trim()]))
  if (props.channel === 'SMS') delete payload.template_language
  if (Object.values(payload).some(value => !value)) { error.value = 'Fill in every field.'; return }
  saving.value = true
  try {
    // The server sends the test message before it answers.
    senders.value = (await apiMutate(`${path}/${props.channel.toLowerCase()}`, payload, { timeoutMs: 60000 })).data
    editing.value = false
    form.secret = ''
    emit('saved')
    notice.value = `Saved. A test message was sent to ${payload.test_mobile}: check that it arrived.`
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
    focusLostToError()
  }
}
</script>

<template>
  <LoadError v-if="loadError" class="mb-2" :message="`College ${ways[channel].label}: ${loadError}`" @retry="load" />
  <LoadingState v-else-if="!senders" />
  <ReminderWay v-else :label="way.label" :icon="way.icon" :on="Boolean(senders[channel])" :notice="notice" @open="open">
    <template #setting>{{ senders[channel] ? way.summary(senders[channel]) : way.needs }}</template>
    <template #message>{{ template(['{name}', '{amount}']) }}<small class="block mt-1 text-color-secondary">{{ way.approval }}</small></template>
  </ReminderWay>
  <Dialog v-model:visible="editing" :header="`College ${way.label} account`" :closable="!saving">
    <form id="sender-form" class="flex flex-column gap-3" novalidate autocomplete="off" @submit.prevent="save">
      <div>
        <p class="mt-0 mb-2">{{ way.help }}</p>
        <div class="surface-100 border-round p-2">{{ template(way.blanks) }}</div>
        <small class="text-color-secondary">This is the fee reminder; it also tests the account. The first blank is the trainee's name, the second the amount. Other messages are added under Message types.</small>
      </div>
      <div class="flex flex-column gap-2">
        <label for="sender-id">{{ way.senderLabel }}</label>
        <InputText id="sender-id" v-model="form.sender_id" autocomplete="off" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="sender-template">{{ way.templateLabel }}</label>
        <InputText id="sender-template" v-model="form.template_id" autocomplete="off" fluid />
      </div>
      <div v-if="channel === 'WHATSAPP'" class="flex flex-column gap-2">
        <label for="sender-language">Template language</label>
        <Select v-model="form.template_language" input-id="sender-language" :options="languages" option-label="label" option-value="value" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="sender-secret">{{ way.secretLabel }}</label>
        <InputText id="sender-secret" v-model="form.secret" type="password" autocomplete="new-password" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="sender-test">Your mobile number for the test message</label>
        <InputText id="sender-test" v-model="form.test_mobile" inputmode="numeric" maxlength="10" autocomplete="off" fluid />
      </div>
      <div v-if="error" v-reveal><Message severity="error" class="error-notice" :closable="false">{{ error }}</Message></div>
    </form>
    <template #footer>
      <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
      <Button label="Test and save" icon="pi pi-send" type="submit" form="sender-form" :loading="saving" :disabled="saving" />
    </template>
  </Dialog>
</template>
