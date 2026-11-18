<script setup>
import { computed } from 'vue'
import { session } from '../lib/session'

const instituteName = computed(() => session.activeInstitute?.name || 'No institute selected')
</script>

<template>
  <div class="app-shell">
    <aside class="sidebar" aria-label="Main navigation">
      <div class="brand">ITI ERP</div>
      <nav>
        <RouterLink to="/app" class="nav-link">Overview</RouterLink>
      </nav>
    </aside>
    <div class="workspace">
      <header class="topbar">
        <span class="institute-name">{{ instituteName }}</span>
        <span class="account">{{ session.user?.name || session.user?.email || 'User' }}</span>
      </header>
      <main class="content">
        <RouterView />
      </main>
    </div>
  </div>
</template>
