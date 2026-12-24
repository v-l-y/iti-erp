<script setup>
import { computed, ref, watch } from 'vue'
import CollegeAccounts from './CollegeAccounts.vue'
import MessageTypes from './MessageTypes.vue'
import { apiGet } from '../lib/api'
import { session } from '../lib/session'

// The college's own email, WhatsApp and SMS accounts and their texts. Only the Principal sees them.
const instituteId = computed(() => session.activeInstitute?.id)
const profile = ref(null) // the messages carry the institute's name and contact number
const error = ref('')
const types = ref(null)

async function load() {
  profile.value = null
  error.value = ''
  if (!instituteId.value) return
  try { profile.value = (await apiGet(`/api/institutes/${instituteId.value}`)).data }
  catch (cause) { error.value = cause.message }
}
watch(instituteId, load, { immediate: true })
</script>

<template>
  <div class="flex flex-column gap-3">
    <LoadError v-if="error" :message="error" @retry="load" />
    <LoadingState v-else-if="!profile" />
    <template v-else>
      <CollegeAccounts :key="`accounts-${instituteId}`" :institute-id="instituteId" :institute-name="profile.official_name" :email="profile.email || ''" :phone="profile.contact_number || ''" @saved="types.load()" />
      <MessageTypes ref="types" :key="`types-${instituteId}`" :institute-id="instituteId" :institute-name="profile.official_name" />
    </template>
  </div>
</template>
