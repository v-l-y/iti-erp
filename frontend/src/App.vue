<script setup>
import { onMounted, ref } from 'vue'
import { getHealth } from './api/client'
const status = ref('Checking…')
onMounted(async () => { try { const data = await getHealth(); status.value = data.status === 'ok' ? 'Connected' : 'Unavailable' } catch { status.value = 'Unavailable' } })
</script>
<template>
  <header class="bar"><strong class="logo">ITI ERP</strong><span>Foundation</span></header>
  <main><div class="eyebrow">BIHAR · PRIVATE ITI</div><h1>Institute management workspace</h1><p>Project shell for approved academic and administrative workflows.</p><section class="panel"><h2>System status</h2><p>Backend API: <strong>{{ status }}</strong></p><small>Business modules, roles and sign-in are not enabled yet.</small></section></main>
</template>
