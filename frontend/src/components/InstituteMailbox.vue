<script setup>
import { onMounted, reactive, ref } from 'vue'
import { apiGet, apiMutate } from '../lib/api'
import { focusLostToError } from '../lib/focus'

// The college's own mailbox: fee reminders are sent from it. The saved password never comes back to the screen.
const props = defineProps({ instituteId: { type: [Number, String], required: true }, suggested: { type: String, default: '' } })
const services = [
  { value: 'gmail', label: 'Gmail', smtp_host: 'smtp.gmail.com', smtp_encryption: 'ssl' },
  { value: 'hostinger', label: 'Hostinger email', smtp_host: 'smtp.hostinger.com', smtp_encryption: 'ssl' },
  { value: 'other', label: 'Other' },
]
const securities = [{ value: 'ssl', label: 'SSL (port 465)' }, { value: 'tls', label: 'TLS (port 587)' }]
const path = `/api/institutes/${props.instituteId}/mailbox`
const mailbox = ref(null)
const loaded = ref(false)
const loadError = ref('')
const editing = ref(false)
const saving = ref(false)
const error = ref('')
const notice = ref('')
const form = reactive({ service: 'gmail', email_address: '', password: '', smtp_host: '', smtp_encryption: 'ssl' })

onMounted(async () => {
  try {
    mailbox.value = (await apiGet(path)).data
    loaded.value = true
  } catch (cause) {
    loadError.value = cause.message
  }
})

function open() {
  const current = mailbox.value
  const known = services.find(item => item.smtp_host === current?.smtp_host && item.smtp_encryption === current?.smtp_encryption)
  Object.assign(form, {
    service: current ? known?.value || 'other' : 'gmail',
    email_address: current?.email_address || props.suggested,
    password: '',
    smtp_host: current?.smtp_host || '',
    smtp_encryption: current?.smtp_encryption || 'ssl',
  })
  error.value = ''
  notice.value = ''
  editing.value = true
}

async function save() {
  if (saving.value) return
  error.value = ''
  const service = services.find(item => item.value === form.service)
  const payload = {
    email_address: form.email_address.trim(),
    password: form.password,
    smtp_host: service.smtp_host || form.smtp_host.trim(),
    smtp_encryption: service.smtp_encryption || form.smtp_encryption,
  }
  if (!payload.email_address || !payload.password || !payload.smtp_host) { error.value = 'Fill in every field.'; return }
  saving.value = true
  try {
    // The server signs in to the mailbox and sends the test email before it answers.
    mailbox.value = (await apiMutate(path, payload, { timeoutMs: 60000 })).data
    editing.value = false
    notice.value = `Saved. A test email was sent to ${mailbox.value.email_address}.`
  } catch (cause) {
    error.value = cause.message
  } finally {
    saving.value = false
    form.password = editing.value ? form.password : ''
    focusLostToError()
  }
}
</script>

<template>
  <Card>
    <template #title>
      <div class="flex align-items-center justify-content-between gap-2 flex-wrap">
        <span>College email for fee reminders</span>
        <Button v-if="loaded" :label="mailbox ? 'Change' : 'Set up'" icon="pi pi-envelope" severity="secondary" @click="open" />
      </div>
    </template>
    <template #content>
      <Message v-if="loadError" severity="error" class="error-notice" :closable="false">{{ loadError }}</Message>
      <Message v-if="notice" class="mb-2" severity="success" :closable="false" role="status">{{ notice }}</Message>
      <p v-if="mailbox" class="m-0">Fee reminder emails are sent from <strong>{{ mailbox.email_address }}</strong>.</p>
      <p v-else-if="loaded" class="m-0">Not set up. Fee reminder emails cannot be sent until the college email is added here.</p>
    </template>
  </Card>
  <Dialog v-model:visible="editing" modal header="College email for fee reminders" :closable="!saving" :style="{ width: 'min(560px, 95vw)' }">
    <form class="flex flex-column gap-3" novalidate autocomplete="off" @submit.prevent="save">
      <div class="flex flex-column gap-2">
        <label for="mailbox-service">Email service</label>
        <Select v-model="form.service" input-id="mailbox-service" :options="services" option-label="label" option-value="value" fluid />
      </div>
      <template v-if="form.service === 'other'">
        <div class="flex flex-column gap-2">
          <label for="mailbox-host">Mail server (SMTP)</label>
          <InputText id="mailbox-host" v-model="form.smtp_host" placeholder="smtp.example.com" fluid />
        </div>
        <div class="flex flex-column gap-2">
          <label for="mailbox-security">Security</label>
          <Select v-model="form.smtp_encryption" input-id="mailbox-security" :options="securities" option-label="label" option-value="value" fluid />
        </div>
      </template>
      <div class="flex flex-column gap-2">
        <label for="mailbox-email">College email</label>
        <InputText id="mailbox-email" v-model="form.email_address" type="email" autocomplete="off" fluid />
      </div>
      <div class="flex flex-column gap-2">
        <label for="mailbox-password">{{ form.service === 'gmail' ? 'App password' : 'Password' }}</label>
        <InputText id="mailbox-password" v-model="form.password" type="password" autocomplete="new-password" fluid />
        <small v-if="form.service === 'gmail'" class="text-color-secondary">Not the normal Gmail password. Turn on 2-Step Verification, then create one at <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer">myaccount.google.com/apppasswords</a>.</small>
      </div>
      <Message v-if="error" severity="error" class="error-notice" :closable="false">{{ error }}</Message>
      <div class="flex justify-content-end gap-2">
        <Button label="Cancel" severity="secondary" type="button" :disabled="saving" @click="editing = false" />
        <Button label="Test and save" icon="pi pi-send" type="submit" :loading="saving" :disabled="saving" />
      </div>
    </form>
  </Dialog>
</template>
