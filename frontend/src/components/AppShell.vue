<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { session } from '../lib/session'
import { navigation } from '../navigation'

const route = useRoute()
const previewMode = computed(() => route.path.startsWith('/ui'))
const mobileOpen = ref(false)
const instituteName = computed(() => session.activeInstitute?.official_name || session.activeInstitute?.name || 'Institute not selected')
function navigate() { mobileOpen.value = false }
</script>

<template>
  <div class="app-shell">
    <div v-if="mobileOpen" class="mobile-overlay" @click="mobileOpen = false"></div>
    <aside :class="['sidebar', { 'sidebar-open': mobileOpen }]" aria-label="Main navigation">
      <div class="brand-lockup">
        <span class="brand-icon pi pi-building" aria-hidden="true"></span>
        <div><div class="brand-name">ITI ERP</div><span class="brand-small">INSTITUTE MANAGEMENT</span></div>
      </div>
      <p class="sidebar-section">MODULES</p>
      <nav class="sidebar-nav">
        <RouterLink v-for="item in navigation" :key="item.path" :to="previewMode ? item.path.replace('/app', '/ui') : item.path" class="nav-link" @click="navigate">
          <span class="nav-glyph" aria-hidden="true">{{ item.icon }}</span>
          <span>{{ item.label }}</span>
        </RouterLink>
      </nav>
      <div class="sidebar-bottom"><span class="sidebar-status-dot"></span><span>{{ previewMode ? 'Design preview' : 'Institute workspace' }}</span></div>
    </aside>
    <div class="workspace">
      <header class="topbar">
        <div class="topbar-start">
          <button class="mobile-menu-button" aria-label="Toggle menu" type="button" @click="mobileOpen = !mobileOpen">☰</button>
          <span class="topbar-app-mark pi pi-th-large" aria-hidden="true"></span>
          <div><span class="topbar-caption">ITI ERP / WORKSPACE</span><strong class="institute-name">{{ instituteName }}</strong></div>
        </div>
        <div class="topbar-actions">
          <span class="topbar-status"><span class="sidebar-status-dot"></span>{{ previewMode ? 'Preview mode' : 'Connected' }}</span>
          <span class="role-chip">{{ session.role || 'No role loaded' }}</span>
          <div class="user-avatar" :title="session.user?.email || 'Signed-in user'">{{ (session.user?.name || session.user?.email || 'U').charAt(0).toUpperCase() }}</div>
        </div>
      </header>
      <main id="main-content" class="content">
        <div v-if="previewMode" class="preview-mode-banner" role="status">Design preview · forms and actions do not save to the server.</div>
        <RouterView />
      </main>
      <footer class="app-statusbar"><span><i class="pi pi-check-circle" aria-hidden="true"></i> ITI ERP</span><span>{{ previewMode ? 'Design preview' : 'Institute workspace' }}</span></footer>
    </div>
  </div>
</template>
