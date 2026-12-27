<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { setStepUpHandler } from '../lib/api'
import { session } from '../lib/session'

// Asks for the password again before a sensitive action. api.js waits for the answer; null means cancelled.
const props = defineProps({
  actionLabel: { type: String, default: '' },
  reason: { type: String, default: '' },
})
const visible = ref(false)
const password = ref('')
const contextReason = ref('')
let answer = null

const promptText = computed(() => {
  if (props.reason) return props.reason
  if (contextReason.value) return contextReason.value
  if (props.actionLabel) return `Confirm your password to ${props.actionLabel}.`
  return 'This action needs your password again.'
})

function finish(value) {
  const resolve = answer
  answer = null
  visible.value = false
  password.value = ''
  contextReason.value = ''
  resolve?.(value)
}

setStepUpHandler((context = {}) => new Promise(resolve => {
  finish(null)
  answer = resolve
  contextReason.value = typeof context === 'string'
    ? context
    : (context?.reason || (context?.actionLabel ? `Confirm your password to ${context.actionLabel}.` : ''))
  visible.value = true
}))
watch(() => session.status, status => { if (status !== 'authenticated') finish(null) })
onBeforeUnmount(() => { finish(null); setStepUpHandler(null) })
</script>

<template>
  <Dialog :visible="visible" header="Confirm your password" @update:visible="finish(null)">
    <form id="step-up-form" class="flex flex-column gap-3" @submit.prevent="finish(password)" @keydown.esc.stop.prevent="finish(null)">
      <label for="step-up-password">{{ promptText }}</label>
      <Password input-id="step-up-password" v-model="password" toggle-mask :feedback="false" :input-props="{ autocomplete: 'current-password', autofocus: true }" required fluid />
    </form>
    <template #footer>
      <Button type="button" label="Cancel" severity="secondary" @click="finish(null)" />
      <Button type="submit" form="step-up-form" label="Confirm" :disabled="!password" />
    </template>
  </Dialog>
</template>
