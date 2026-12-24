<script setup>
import { computed, ref, watch } from 'vue'
import FeeReminderSettings from '../components/FeeReminderSettings.vue'
import SmsSettings from '../components/SmsSettings.vue'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'

// The college's own email, WhatsApp and SMS accounts and their texts. Only the Principal opens this page.
const instituteId = computed(() => session.activeInstitute?.id)
const profile = ref(null) // the messages carry the institute's name and contact number
const error = ref('')

watch(instituteId, async id => {
  profile.value = null
  error.value = ''
  if (!id) return
  try { profile.value = (await apiGet(`/api/institutes/${id}`)).data }
  catch (cause) { error.value = cause.message }
}, { immediate: true })
</script>

<template>
  <div class="flex flex-column gap-3">
    <h1 class="m-0 text-3xl font-bold">Message settings</h1>
    <Message v-if="error" severity="error" class="error-notice" :closable="false" role="alert">{{ error }}</Message>
    <template v-if="profile">
      <FeeReminderSettings :key="`reminder-${instituteId}`" :institute-id="instituteId" :institute-name="profile.official_name" :email="profile.email || ''" :phone="profile.contact_number || ''" />
      <SmsSettings :key="`sms-${instituteId}`" :institute-id="instituteId" :institute-name="profile.official_name" :phone="profile.contact_number || ''" />
    </template>
  </div>
</template>
