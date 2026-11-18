<script setup>
import { navigation } from '../data/modules'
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
        <h1>ERP Workspace</h1>
        <p class="page-subtitle">Manage institute setup, academic groups and financial operations in one place.</p>
      </div>
      <span class="readiness-pill">Frontend UI prototype</span>
    </div>
    <div class="info-strip" role="status">
      <span class="info-dot">i</span>
      <span>Backend connection is pending. These pages are interactive UI drafts; records are not persisted.</span>
    </div>
    <div class="welcome-panel">
      <div>
        <p class="eyebrow">Overview</p>
        <h2>{{ session.activeInstitute?.name || 'Welcome to ITI ERP' }}</h2>
        <p>Set up institute details, assign trade units, register ITSU mappings and plan batches. Fee and access workspaces follow the same institute boundaries.</p>
      </div>
      <RouterLink class="button button-light" :to="prefix + '/institute'">Open institute details →</RouterLink>
    </div>
    <div class="workspace-heading">
      <h2>Workspaces</h2><p class="muted">Choose a module to review its forms and sections.</p>
    </div>
    <div class="workspace-cards">
      <RouterLink v-for="item in navigation.slice(1)" :key="item.path" :to="prefix + item.path.slice(4)" class="workspace-card">
        <span class="card-symbol" aria-hidden="true">{{ { shield: '◈', building: '▥', layers: '▤', network: '⌘', calendar: '▦', wallet: '₹' }[item.icon] }}</span>
        <strong>{{ item.label }}</strong>
        <span class="muted">Open workspace <span aria-hidden="true">↗</span></span>
      </RouterLink>
    </div>
    <div class="workflow-hint">
      <h3>Institute academic flow</h3>
      <p>Institute → Trade Unit → ITSU → Batch → Admission → Student Fee Account</p>
    </div>
  </div>
</template>
