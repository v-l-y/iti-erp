<script setup>
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import ProgressSpinner from 'primevue/progressspinner'
// The first route waits for the session check; show a message instead of a blank page meanwhile.
const ready = ref(false)
useRouter().isReady().finally(() => { ready.value = true })
</script>

<template>
  <div v-if="!ready" class="app-loading" role="status" aria-live="polite"><ProgressSpinner style="width: 42px; height: 42px" stroke-width="4" /><span>Loading workspace…</span></div>
  <RouterView />
</template>
