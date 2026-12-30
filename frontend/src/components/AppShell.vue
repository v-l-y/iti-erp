<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { canSee, clearSession, refreshSession, session } from '../lib/session'
import { apiLogout } from '../lib/api'
import { supportMailto } from '../lib/support'
import { navigationGroups, currentNavigation, navigationFor } from '../navigation'

const route = useRoute()
const router = useRouter()
// The blueprint preview exists only in a development build.
const previewMode = computed(() => import.meta.env.DEV && route.path.startsWith('/ui'))
// The student portal is a student-only workspace; do not offer it to staff roles.
const studentNavigationVisible = computed(() => previewMode.value || session.role === 'STUDENT')
const visibleNavigationGroups = computed(() => navigationGroups
  .filter(group => group.label !== 'Student Portal' || studentNavigationVisible.value)
  .map(group => ({ ...group, items: group.items.filter(item => previewMode.value || (canSee(item) && !(item.staffOnly && session.role === 'STUDENT'))) }))
  .filter(group => group.items.length))
const mobileOpen = ref(false)
const mainContent = ref(null)
const switchingInstitute = ref(false)
const signingOut = ref(false)
const signOutError = ref('')
const instituteName = computed(() => session.activeInstitute?.official_name || session.activeInstitute?.name || 'Institute workspace')
const currentItem = computed(() => currentNavigation(route))
const pageTitle = computed(() => currentItem.value?.label || 'ITI ERP')
const breadcrumbHome = computed(() => ({ icon: 'pi pi-home', label: 'Overview', route: previewMode.value ? '/ui' : '/app' }))
const breadcrumbItems = computed(() => [{ label: pageTitle.value }])
const roleLabel = computed(() => session.role || (session.firstSetupAvailable ? 'Institute setup pending' : 'No role loaded'))
const reportProblemLink = computed(() => supportMailto({
  institute: session.activeInstitute?.official_name || '',
  username: session.user?.username || '',
  role: session.role || '',
  page: typeof window === 'undefined' ? route.fullPath : window.location.origin + route.fullPath,
}))
const userInitial = computed(() => (session.user?.username || session.user?.email || 'U').charAt(0).toUpperCase())
const statusValue = computed(() => previewMode.value ? 'LOCAL PREVIEW' : (session.status === 'authenticated' ? 'CONNECTED' : 'SESSION REQUIRED'))
const statusSeverity = computed(() => previewMode.value ? 'warn' : (session.status === 'authenticated' ? 'success' : 'secondary'))
const navGroups = computed(() => visibleNavigationGroups.value.map(group => ({
  label: group.label,
  items: group.items.map(item => ({
    label: item.label,
    icon: item.icon,
    route: previewMode.value ? item.path.replace('/app', '/ui') : item.path,
    current: currentItem.value === item,
  })),
})))
// The menu is longer than a laptop screen: keep the open page's entry in view.
const sideNav = ref(null)
watch(navGroups, async () => {
  await nextTick()
  sideNav.value?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest' })
}, { immediate: true })
function follow(navigate, event) {
  mobileOpen.value = false
  navigate(event)
}
async function switchInstitute(id) {
  if (switchingInstitute.value || !id) return
  switchingInstitute.value = true
  const base = previewMode.value ? '/ui' : '/app'
  try {
    const ok = await refreshSession(Number(id))
    if (!ok) {
      // 403 or a transient network failure keeps the signed-in session where it is.
      if (session.user && session.status === 'authenticated') return
      if (session.status === 'password_change') await router.replace({ path: '/login', query: { password: 'change' } })
      else await router.replace({ path: '/login', query: session.status === 'unavailable' ? { backend: 'unavailable' } : {} })
      return
    }
    // The new membership may have a different role or permissions: repeat the router guards.
    if (session.role === 'STUDENT') {
      if (!route.meta.studentOnly) await router.replace(base + '/student-portal')
      return
    }
    if (route.meta.studentOnly) {
      await router.replace(base)
      return
    }
    const items = navigationFor(route.path)
    if (items.length && !items.some(canSee)) await router.replace(base)
  } finally {
    switchingInstitute.value = false
  }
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
  <div class="flex min-h-screen">
    <a href="#main-content" class="skip-link fixed top-0 left-0 m-2 px-3 py-2 border-round bg-primary text-primary-contrast" @click.prevent="mainContent.focus()">Skip to main content</a>
    <aside ref="sideNav" class="hidden lg:flex flex-column surface-card border-right-1 surface-border" style="width: 18rem; position: sticky; top: 0; max-height: 100vh; overflow-y: auto;" aria-label="Main navigation">
      <div class="flex align-items-center gap-2 px-3 py-3 border-bottom-1 surface-border">
        <i class="pi pi-building text-2xl text-primary" aria-hidden="true"></i>
        <div class="flex flex-column">
          <span class="brand-name font-bold text-xl">ITI ERP</span>
          <span class="text-xs text-color-secondary">INSTITUTE MANAGEMENT</span>
        </div>
      </div>
      <nav class="flex flex-column gap-2 p-2">
        <div v-for="group in navGroups" :key="group.label">
          <div class="px-2 py-1 text-xs font-semibold text-color-secondary uppercase">{{ group.label }}</div>
          <Menu :model="group.items" class="w-full">
            <template #item="{ item, props }">
              <RouterLink v-if="item.route" v-slot="{ href, navigate }" :to="item.route" custom>
                <a
                  v-bind="props.action"
                  :href="href"
                  class="flex align-items-center gap-2 px-3 py-2 border-round"
                  :class="item.current ? 'bg-primary text-primary-contrast' : 'text-color'"
                  :aria-current="item.current ? 'page' : undefined"
                  @click="follow(navigate, $event)"
                >
                  <i :class="item.icon" aria-hidden="true"></i>
                  <span>{{ item.label }}</span>
                </a>
              </RouterLink>
            </template>
          </Menu>
        </div>
      </nav>
      <div v-if="previewMode" class="mt-auto px-3 py-2 border-top-1 surface-border flex align-items-center gap-2 text-sm text-color-secondary">
        <i class="pi pi-eye" aria-hidden="true"></i>
        <span>Blueprint preview</span>
      </div>
    </aside>

    <Drawer v-model:visible="mobileOpen" header="ITI ERP" aria-label="Main navigation" position="left" class="lg:hidden">
      <nav class="flex flex-column gap-2">
        <div v-for="group in navGroups" :key="group.label">
          <div class="px-2 py-1 text-xs font-semibold text-color-secondary uppercase">{{ group.label }}</div>
          <Menu :model="group.items" class="w-full">
            <template #item="{ item, props }">
              <RouterLink v-if="item.route" v-slot="{ href, navigate }" :to="item.route" custom>
                <a
                  v-bind="props.action"
                  :href="href"
                  class="flex align-items-center gap-2 px-3 py-2 border-round"
                  :class="item.current ? 'bg-primary text-primary-contrast' : 'text-color'"
                  :aria-current="item.current ? 'page' : undefined"
                  @click="follow(navigate, $event)"
                >
                  <i :class="item.icon" aria-hidden="true"></i>
                  <span>{{ item.label }}</span>
                </a>
              </RouterLink>
            </template>
          </Menu>
        </div>
      </nav>
    </Drawer>

    <div class="flex-1 flex flex-column min-w-0">
      <header class="flex flex-wrap align-items-center justify-content-between gap-2 px-3 py-2 surface-card border-bottom-1 surface-border" style="position: sticky; top: 0; z-index: 10;">
        <div class="flex flex-wrap align-items-center gap-2 min-w-0">
          <Button class="lg:hidden" icon="pi pi-bars" text rounded aria-label="Toggle menu" @click="mobileOpen = true" />
          <Breadcrumb :home="breadcrumbHome" :model="breadcrumbItems" class="hidden sm:block border-none p-0">
            <template #item="{ item, props }">
              <RouterLink v-if="item.route" :to="item.route" :aria-label="item.label" :title="item.label" class="p-1 text-color-secondary"><i :class="item.icon" aria-hidden="true"></i></RouterLink>
              <span v-else v-bind="props.label">{{ item.label }}</span>
            </template>
          </Breadcrumb>
          <Select
            v-if="!previewMode && session.institutes.length > 1"
            class="institute-picker"
            :model-value="session.activeInstitute?.id || null"
            :options="session.institutes"
            option-label="official_name"
            option-value="id"
            aria-label="Active institute"
            :disabled="switchingInstitute"
            style="min-width: 14rem; max-width: 100%;"
            @update:model-value="switchInstitute"
          />
          <span v-else class="institute-name text-color-secondary text-sm white-space-nowrap overflow-hidden text-overflow-ellipsis hidden lg:inline-block">{{ instituteName }}</span>
        </div>
        <div class="flex flex-wrap align-items-center gap-2">
          <Tag class="hidden sm:inline-flex" :value="statusValue" :severity="statusSeverity" />
          <Tag class="role-chip" :value="roleLabel" severity="secondary" />
          <Button
            v-if="!previewMode"
            as="a"
            :href="reportProblemLink"
            label="Report a problem"
            aria-label="Report a problem by email to ERP support"
            :pt="{ label: { class: 'hidden lg:inline' } }"
            icon="pi pi-envelope"
            severity="secondary"
            text
            size="small"
          />
          <Avatar :label="userInitial" shape="circle" class="flex-shrink-0" :title="session.user?.email || 'Signed-in user'" />
          <Button
            v-if="!previewMode"
            class="logout-button"
            label="Sign out"
            aria-label="Sign out"
            :pt="{ label: { class: 'hidden sm:inline' } }"
            icon="pi pi-sign-out"
            severity="secondary"
            variant="outlined"
            size="small"
            :loading="signingOut"
            @click="signOut"
          />
        </div>
      </header>

      <main id="main-content" ref="mainContent" tabindex="-1" class="flex-1 p-3 md:p-4">
        <Message v-if="signOutError" severity="error" class="error-notice" :closable="false">{{ signOutError }}</Message>
        <Message v-if="previewMode" severity="info" :closable="false" class="mb-3">
          <span><i class="pi pi-info-circle mr-2" aria-hidden="true"></i>Blueprint UI preview. Forms can be reviewed locally; no records are submitted or persisted.</span>
        </Message>
        <RouterView :key="(previewMode ? 'preview' : 'live') + (session.activeInstitute?.id || '')" />
      </main>

      <footer class="flex align-items-center justify-content-between px-3 py-2 border-top-1 surface-border text-xs text-color-secondary">
        <span><i class="pi pi-circle-fill mr-1" aria-hidden="true"></i>{{ previewMode ? 'Preview environment' : 'Institute workspace' }}</span>
        <span>{{ previewMode ? 'Preview only · changes are not saved' : '' }}</span>
      </footer>
    </div>
  </div>
</template>
