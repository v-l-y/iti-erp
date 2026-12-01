<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { canSee, clearSession, refreshSession, session } from '../lib/session'
import { apiLogout } from '../lib/api'
import { navigationGroups, currentNavigation } from '../navigation'

const route = useRoute()
const router = useRouter()
const previewMode = computed(() => route.path.startsWith('/ui'))
const visibleNavigationGroups = computed(() => navigationGroups
  .map(group => ({ ...group, items: group.items.filter(item => previewMode.value || canSee(item)) }))
  .filter(group => group.items.length))
const mobileOpen = ref(false)
const signingOut = ref(false)
const signOutError = ref('')
const instituteName = computed(() => session.activeInstitute?.official_name || session.activeInstitute?.name || 'Institute workspace')
const currentItem = computed(() => currentNavigation(route))
const pageTitle = computed(() => currentItem.value?.label || 'ITI ERP')
function navigate(event, follow) { mobileOpen.value = false; follow(event) }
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
    <div class="app-shell">
      <div v-if="mobileOpen" class="mobile-overlay" @click="mobileOpen = false"></div>
      <aside :class="['sidebar pt-2', { 'sidebar-open': mobileOpen }]" aria-label="Main navigation">
        <div class="brand-lockup pb-2"><span class="brand-icon pi pi-building" aria-hidden="true"></span><div><div class="brand-name">ITI ERP</div><span class="brand-small">INSTITUTE MANAGEMENT</span></div></div>
        <nav class="sidebar-nav">
          <section v-for="group in visibleNavigationGroups" :key="group.label" class="nav-group mb-1">
            <p class="sidebar-section">{{ group.label }}</p>
            <RouterLink v-for="item in group.items" :key="item.path" :to="previewMode ? item.path.replace('/app', '/ui') : item.path" custom v-slot="{ href, navigate: follow }">
              <a :href="href" class="nav-link py-1 min-h-0" :class="{ 'nav-link-active': currentItem === item }" :aria-current="currentItem === item ? 'page' : undefined" @click="event => navigate(event, follow)">
                <i :class="item.icon" aria-hidden="true"></i><span>{{ item.label }}</span>
              </a>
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
          <div class="topbar-actions"><Tag :value="previewMode ? 'LOCAL PREVIEW' : (session.status === 'authenticated' ? 'CONNECTED' : 'SESSION REQUIRED')" :severity="previewMode ? 'warn' : (session.status === 'authenticated' ? 'success' : 'secondary')" /><span class="role-chip">{{ session.role || (session.firstSetupAvailable ? 'Institute setup pending' : 'No role loaded') }}</span><div class="user-avatar" :title="session.user?.email || 'Signed-in user'">{{ (session.user?.username || session.user?.email || 'U').charAt(0).toUpperCase() }}</div><button v-if="!previewMode" class="logout-button" type="button" :disabled="signingOut" @click="signOut">Sign out</button></div>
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
