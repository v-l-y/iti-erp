<script setup>
import { session } from '../lib/session'
</script>

<template>
  <section class="panel">
    <p class="eyebrow">Workspace</p>
    <h1>ITI ERP</h1>
    <p>Frontend foundation is ready. Module screens will follow approved blueprints.</p>
    <p v-if="session.activeInstitute" class="muted">
      Active institute: {{ session.activeInstitute.name || session.activeInstitute.id }}
    </p>
    <p v-else class="muted">
      Institute context is not yet selected. Institute selection requires backend support.
    </p>
  </section>
</template>
