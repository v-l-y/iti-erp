<script setup>
import { navigation } from '../navigation'
import { session } from '../lib/session'
import { computed } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
</script>

<template>
  <div class="module-page">
    <div class="page-heading">
      <div>
        <p class="eyebrow">Institute operations</p>
        <h1>ERP workspace</h1>
        <p class="page-subtitle">Institute setup, academic operations, admissions and fee collection.</p>
      </div>
      <span class="readiness-pill">Frontend preview</span>
    </div>
    <div class="info-strip" role="status"><span class="info-dot">i</span><span>UI preview only. Forms are for reviewing the workflow and do not save records.</span></div>
    <div class="welcome-panel">
      <div>
        <p class="eyebrow">Welcome</p>
        <h2>{{ session.activeInstitute?.official_name || session.activeInstitute?.name || 'ITI ERP' }}</h2>
        <p>Start with the institute profile, then set up trade units, ITSU, batches, admissions and student fee accounts.</p>
      </div>
      <RouterLink class="button button-light" :to="prefix + '/institute'">Institute details →</RouterLink>
    </div>
    <div class="workspace-heading"><h2>Workspaces</h2><p class="muted">Open a module to review its screens and forms.</p></div>
    <div class="workspace-cards">
      <RouterLink v-for="item in navigation.slice(1)" :key="item.path" :to="prefix + item.path.slice(4)" class="workspace-card">
        <span class="card-symbol" aria-hidden="true">{{ item.icon }}</span>
        <strong>{{ item.label }}</strong>
        <span class="muted">Open workspace →</span>
      </RouterLink>
    </div>
    <div class="workflow-hint"><h3>Institute academic flow</h3><p>Institute → Trade Unit → ITSU → Batch → Admission → Student Fee Account</p></div>
  </div>
</template>
