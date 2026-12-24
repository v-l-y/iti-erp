<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { approvedReminder } from '../lib/feeReminder'
import { focusLostToError } from '../lib/focus'
import ReminderWay from './ReminderWay.vue'

// The college's own SMS and WhatsApp accounts for bulk fee reminders. A saved key never comes back to the screen.
const props = defineProps({
  instituteId: { type: [Number, String], required: true },
  instituteName: { type: String, required: true },
  phone: { type: String, default: '' },
})
const emit = defineEmits(['sms-saved'])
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
const channel = ref('SMS')
const saving = ref(false)
const error = ref('')
const notice = ref({})
const form = reactive({ sender_id: '', template_id: '', template_language: 'en', secret: '', test_mobile: '' })
const way = computed(() => ways[channel.value])
const template = blanks => approvedReminder(blanks, props.instituteName, props.phone)

onMounted(async () => {
  try { senders.value = (await apiGet(path)).data }
  catch (cause) { loadError.value = cause.message }
})

function open(name) {
  const current = senders.value[name]
  channel.value = name
  Object.assign(form, { sender_id: current?.sender_id || '', template_id: current?.template_id || '', template_language: current?.template_language || 'en', secret: '', test_mobile: '' })
  error.value = ''
  notice.value = {}
  editing.value = true
}

async function save() {
  if (saving.value) return
  error.value = ''
  const payload = Object.fromEntries(Object.entries(form).map(([key, value]) => [key, value.trim()]))
  if (channel.value === 'SMS') delete payload.template_language
  if (Object.values(payload).some(value => !value)) { error.value = 'Fill in every field.'; return }
  saving.value = true
  try {
    // The server sends the test message before it answers.
    senders.value = (await apiMutate(`${path}/${channel.value.toLowerCase()}`, payload, { timeoutMs: 60000 })).data
    editing.value = false
    form.secret = ''
    if (channel.value === 'SMS') emit('sms-saved')
    notice.value = { [channel.value]: `Saved. A test message was sent to ${payload.test_mobile}: check that it arrived.` }
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
    focusLostToError()
  }
}
</script>

<template>
  <Message v-if="loadError" severity="error" class="error-notice" :closable="false">{{ loadError }}</Message>
  <template v-if="senders">
    <ReminderWay v-for="(item, name) in ways" :key="name" :label="item.label" :icon="item.icon" :on="Boolean(senders[name])" :notice="notice[name]" @open="open(name)">
      <template #setting>{{ senders[name] ? item.summary(senders[name]) : item.needs }}</template>
      <template #message>{{ template(['{name}', '{amount}']) }}<small class="block mt-1 text-color-secondary">{{ item.approval }}</small></template>
    </ReminderWay>
  </template>
  <Dialog v-model:visible="editing" modal :header="`College ${way.label} for bulk reminders`" :closable="!saving" :style="{ width: 'min(560px, 95vw)' }">
    <form class="flex flex-column gap-3" novalidate autocomplete="off" @submit.prevent="save">
      <div>
        <p class="mt-0 mb-2">{{ way.help }}</p>
        <div class="surface-100 border-round p-2">{{ template(way.blanks) }}</div>
        <small class="text-color-secondary">The first blank is the trainee's name, the second the amount.</small>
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
      <Message v-if="error" severity="error" class="error-notice" :closable="false">{{ error }}</Message>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
        <Button label="Test and save" icon="pi pi-send" type="submit" :loading="saving" :disabled="saving" />
      </div>
    </form>
  </Dialog>
</template>
