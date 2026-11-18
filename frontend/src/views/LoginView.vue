<script setup>
import { useRoute } from 'vue-router'
const route = useRoute()
</script>

<template>
  <main class="centered-page">
    <section class="panel login-panel">
      <p class="eyebrow">ITI ERP</p>
      <h1>Sign in</h1>
      <p>Authentication screens and API integration are not implemented yet.</p>
      <p v-if="route.query.backend === 'unavailable'" role="status" class="notice">
        The authentication service could not be reached or returned an unexpected response.
      </p>
      <p class="muted">Only the frontend application structure is available in this phase.</p>
    </section>
  </main>
</template>
