<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { clearSession, refreshSession, session } from '../lib/session'
import { apiLogout } from '../lib/api'
import { navigationGroups } from '../navigation'

const route = useRoute()
const router = useRouter()
const previewMode = computed(() => route.path.startsWith('/ui'))
const mobileOpen = ref(false)
const signingOut = ref(false)
const signOutError = ref('')
const instituteName = computed(() => session.activeInstitute?.official_name || session.activeInstitute?.name || 'Institute workspace')
const pageTitle = computed(() => {
  const currentPath = previewMode.value ? route.path.replace('/ui', '/app') : route.path
  return navigationGroups.flatMap(group => group.items).find(item =>
    item.path === currentPath || (item.path !== '/app' && currentPath.startsWith(item.path))
  )?.label || 'ITI ERP'
})
function navigate() { mobileOpen.value = false }
async function switchInstitute(event) {
  const ok = await refreshSession(Number(event.target.value))
  if (!ok) await router.replace('/login?backend=unavailable')
}
async function signOut() {
  if (signingOut.value) return
  signingOut.value = true
  signOutError.value = ''
  try {
    await apiLogout()
  } catch (error) {
    if (error.status !== 401) {
      signOutError.value = 'Sign-out could not be confirmed. Please try again.'
      return
    }
  } finally {
    signingOut.value = false
  }
  clearSession()
  await router.replace('/login')
}
</script>

<template>
  <div class="desktop-shell">
    <header class="window-titlebar">
      <div class="window-brand"><span class="window-brand-mark pi pi-building" aria-hidden="true"></span><span>ITI ERP</span><span class="window-divider">›</span><span class="window-context">{{ pageTitle }}</span></div>
      <div class="window-controls" aria-hidden="true"><span>—</span><span>□</span><span class="window-close">×</span></div>
    </header>
    <div class="app-shell">
      <div v-if="mobileOpen" class="mobile-overlay" @click="mobileOpen = false"></div>
      <aside :class="['sidebar', { 'sidebar-open': mobileOpen }]" aria-label="Main navigation">
        <div class="brand-lockup"><span class="brand-icon pi pi-building" aria-hidden="true"></span><div><div class="brand-name">ITI ERP</div><span class="brand-small">INSTITUTE MANAGEMENT</span></div></div>
        <nav class="sidebar-nav">
          <section v-for="group in navigationGroups" :key="group.label" class="nav-group">
            <p class="sidebar-section">{{ group.label }}</p>
            <RouterLink v-for="item in group.items" :key="item.path" :to="previewMode ? item.path.replace('/app', '/ui') : item.path" class="nav-link" :class="{ 'nav-link-active': route.path === (previewMode ? item.path.replace('/app', '/ui') : item.path) }" @click="navigate">
              <i :class="item.icon" aria-hidden="true"></i><span>{{ item.label }}</span>
            </RouterLink>
          </section>
        </nav>
        <div class="sidebar-bottom"><span class="sidebar-status-dot"></span><span>{{ previewMode ? 'Blueprint preview' : 'Institute workspace' }}</span></div>
      </aside>
      <div class="workspace">
        <header class="topbar">
          <div class="topbar-start">
            <button class="mobile-menu-button" aria-label="Toggle menu" type="button" @click="mobileOpen = !mobileOpen"><i class="pi pi-bars"></i></button>
            <div class="crumbs"><span>ITI ERP</span><i class="pi pi-angle-right"></i><strong>{{ pageTitle }}</strong></div>
            <select v-if="!previewMode && session.institutes.length > 1" class="institute-picker" aria-label="Active institute" :value="session.activeInstitute?.id || ''" @change="switchInstitute">
              <option v-if="!session.activeInstitute" value="" disabled>Select institute</option>
              <option v-for="institute in session.institutes" :key="institute.id" :value="institute.id">{{ institute.official_name }}</option>
            </select>
            <span v-else class="institute-name">{{ instituteName }}</span>
          </div>
          <div class="topbar-actions"><Tag :value="previewMode ? 'LOCAL PREVIEW' : (session.status === 'authenticated' ? 'CONNECTED' : 'SESSION REQUIRED')" :severity="previewMode ? 'warn' : (session.status === 'authenticated' ? 'success' : 'secondary')" /><span class="role-chip">{{ session.role || 'No role loaded' }}</span><div class="user-avatar" :title="session.user?.email || 'Signed-in user'">{{ (session.user?.display_name || session.user?.email || 'U').charAt(0).toUpperCase() }}</div><button v-if="!previewMode" class="logout-button" type="button" :disabled="signingOut" @click="signOut">Sign out</button></div>
        </header>
        <main id="main-content" class="content">
          <div v-if="signOutError" class="notice error-notice" role="alert">{{ signOutError }}</div><div v-if="previewMode" class="preview-mode-banner" role="status"><i class="pi pi-info-circle"></i><span>Blueprint UI preview. Forms can be reviewed locally; no records are submitted or persisted.</span></div>
          <RouterView :key="(previewMode ? 'preview' : 'live') + (session.activeInstitute?.id || '')" />
        </main>
        <footer class="app-statusbar"><span><i class="pi pi-circle-fill" aria-hidden="true"></i> {{ previewMode ? 'Preview environment' : 'Institute workspace' }}</span><span>{{ previewMode ? 'Preview only · changes are not saved' : 'Server permissions active' }}</span></footer>
      </div>
    </div>
  </div>
</template>
