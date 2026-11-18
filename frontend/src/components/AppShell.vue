<script setup>
import { computed, ref } from 'vue'
import { useRoute } from 'vue-router'
import { session } from '../lib/session'
import { navigation } from '../data/modules'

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
        <span class="brand-icon" aria-hidden="true">I</span>
        <div><div class="brand-name">ITI ERP</div><span class="brand-small">INSTITUTE MANAGEMENT</span></div>
      </div>
      <p class="sidebar-section">WORKSPACE</p>
      <nav class="sidebar-nav">
        <RouterLink v-for="item in navigation" :key="item.path" :to="previewMode ? item.path.replace('/app', '/ui') : item.path" class="nav-link" @click="navigate">
          <span class="nav-glyph" aria-hidden="true">{{ { home: '⌂', shield: '◇', building: '▥', layers: '▤', network: '⌘', calendar: '▦', wallet: '₹' }[item.icon] }}</span>
          <span>{{ item.label }}</span>
        </RouterLink>
      </nav>
      <div class="sidebar-bottom">
        <span class="sidebar-status-dot"></span><span>UI foundation · Preview</span>
      </div>
    </aside>
    <div class="workspace">
      <header class="topbar">
        <div class="topbar-start">
          <button class="mobile-menu-button" aria-label="Toggle menu" type="button" @click="mobileOpen = !mobileOpen">☰</button>
          <div><span class="topbar-caption">ACTIVE INSTITUTE</span><strong class="institute-name">{{ instituteName }}</strong></div>
        </div>
        <div class="topbar-actions">
          <span class="role-chip">{{ session.role || 'No role loaded' }}</span>
          <div class="user-avatar" :title="session.user?.email || 'Signed-in user'">{{ (session.user?.name || session.user?.email || 'U').charAt(0).toUpperCase() }}</div>
        </div>
      </header>
      <main id="main-content" class="content"><div v-if="previewMode" class="preview-mode-banner" role="status">PUBLIC UI PREVIEW — No account data, real records or backend operations are available.</div><RouterView /></main>
    </div>
  </div>
</template>
