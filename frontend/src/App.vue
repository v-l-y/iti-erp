<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import ProgressSpinner from 'primevue/progressspinner'
import StepUpDialog from './components/StepUpDialog.vue'
// The first route waits for the session check; show a message instead of a blank page meanwhile.
const ready = ref(false)
useRouter().isReady().finally(() => { ready.value = true })
</script>

<template>
  <div v-if="!ready" class="flex flex-column align-items-center justify-content-center gap-3 min-h-screen" role="status" aria-live="polite">
    <ProgressSpinner style="width: 42px; height: 42px" stroke-width="4" />
    <span class="text-color-secondary">Loading workspace…</span>
  </div>
  <RouterView />
  <StepUpDialog />
</template>
