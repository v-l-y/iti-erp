<script setup>
import { onBeforeUnmount, ref, watch } from 'vue'
import { setStepUpHandler } from '../lib/api'
import { session } from '../lib/session'

// Asks for the password again before a sensitive action. api.js waits for the answer; null means cancelled.
const visible = ref(false)
const password = ref('')
let answer = null

function finish(value) {
  const resolve = answer
  answer = null
  visible.value = false
  password.value = ''
  resolve?.(value)
}

setStepUpHandler(() => new Promise(resolve => {
  finish(null)
  answer = resolve
  visible.value = true
}))
watch(() => session.status, status => { if (status !== 'authenticated') finish(null) })
onBeforeUnmount(() => { finish(null); setStepUpHandler(null) })
</script>

<template>
  <Dialog :visible="visible" modal header="Confirm your password" :style="{ width: 'min(420px, 95vw)' }" @update:visible="finish(null)">
    <form class="flex flex-column gap-3" @submit.prevent="finish(password)" @keydown.esc.stop.prevent="finish(null)">
      <label for="step-up-password">This action needs your password again.</label>
      <Password input-id="step-up-password" v-model="password" toggle-mask :feedback="false" :input-props="{ autocomplete: 'current-password', autofocus: true }" required fluid />
      <div class="flex justify-content-end gap-2">
        <Button type="button" label="Cancel" severity="secondary" outlined @click="finish(null)" />
        <Button type="submit" label="Confirm" :disabled="!password" />
      </div>
    </form>
  </Dialog>
</template>
