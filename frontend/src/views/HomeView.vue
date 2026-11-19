<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { navigationGroups } from '../navigation'
const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')
const groups = computed(() => navigationGroups.filter(group => group.label !== 'Workspace'))
</script>

<template>
  <div class="module-page overview-page">
    <div class="page-heading"><div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> Workspace</p><h1>Institute operations</h1><p class="page-subtitle">Set up the institute and move through the academic and finance workflows.</p></div><Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" /></div>
    <section class="welcome-panel"><div><p class="eyebrow">Workspace</p><h2>Welcome to ITI ERP</h2><p>Manage core institute records, student admissions, exam outcomes, certificates and fee operations from one desktop workspace.</p></div><div class="welcome-mark pi pi-building" aria-hidden="true"></div></section>
    <section class="workflow-panel"><div><h2>Academic flow</h2><p>Use the approved sequence to set up records. Create the batch Course Year 1 plan before recording admissions; no seat matrix step is required.</p></div><ol class="workflow-steps"><li>Institute</li><li>Trade unit</li><li>ITSU</li><li>Batch</li><li>Course Year</li><li>Admission</li><li>Fee account</li><li>Exam & certificate</li></ol></section>
    <section v-for="group in groups" :key="group.label" class="workspace-section"><div class="workspace-section-heading"><h2>{{ group.label }}</h2><span>Open a workspace</span></div><div class="workspace-cards">
      <RouterLink v-for="item in group.items" :key="item.path" :to="prefix + item.path.slice(4)" class="workspace-card"><span class="card-symbol"><i :class="item.icon"></i></span><span class="workspace-card-copy"><strong>{{ item.label }}</strong><small>Open workspace <i class="pi pi-arrow-right"></i></small></span></RouterLink>
    </div></section>
    <p class="overview-footnote"><i class="pi pi-info-circle"></i> {{ previewMode ? 'Preview screens use local drafts only. Sign in to work with records saved by the backend.' : 'The server controls access and validates every saved record. Some workflows remain in preview until their API is available.' }}</p>
  </div>
</template>

