<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { workflowNavigation } from '../navigation'
import { canSee, session } from '../lib/session'
const route = useRoute()
const prefix = computed(() => route.path.startsWith('/ui') ? '/ui' : '/app')
const previewMode = computed(() => prefix.value === '/ui')
const workflowSteps = computed(() => workflowNavigation
  .filter(item => previewMode.value || canSee(item))
  .map(item => [item.label, item.path.slice(4)]))
</script>

<template>
  <div class="module-page overview-page">
    <div class="page-heading"><div><p class="eyebrow">ITI ERP <span class="crumb-separator">/</span> Workspace</p><h1>Institute operations</h1><p class="page-subtitle">Set up the institute and move through the academic and finance workflows.</p></div><Tag :value="previewMode ? 'Blueprint preview' : 'Live workspace'" :severity="previewMode ? 'warn' : 'success'" /></div>
    <section v-if="!previewMode && session.firstSetupAvailable && !session.institutes.length" class="notice success-notice" role="status"><strong>Set up your institute.</strong> Your account is authorised to create its first institute; enter its official details to start. <RouterLink to="/app/institute" class="p-button p-button-sm ml-2">Start institute setup</RouterLink></section>
    <section class="workflow-panel"><div><h2>Institute workflow</h2><p>Start with Institute and follow the steps below. Each step uses the record created in the step before it.</p></div><ol class="workflow-steps flex-column" aria-label="Institute workflow"><li v-for="[label,path] in workflowSteps" :key="label"><RouterLink :to="prefix + path" class="text-color">{{ label }}</RouterLink></li></ol></section>
    <p v-if="previewMode" class="overview-footnote"><i class="pi pi-info-circle"></i> Preview screens use local drafts only. Sign in to work with saved records.</p>
  </div>
</template>

