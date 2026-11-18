import { createRouter, createWebHistory } from 'vue-router'
import { refreshSession, session } from './lib/session'
import LoginView from './views/LoginView.vue'
import HomeView from './views/HomeView.vue'
import ModuleView from './views/ModuleView.vue'
import NotFoundView from './views/NotFoundView.vue'
import AppShell from './components/AppShell.vue'

const moduleRoute = (path, key) => ({
  path, component: ModuleView, props: { moduleKey: key },
})

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/ui' },
    { path: '/login', component: LoginView },
    {
      path: '/ui',
      component: AppShell,
      children: [
        { path: '', component: HomeView },
        moduleRoute('authentication', 'authentication'),
        moduleRoute('institute', 'institute'),
        moduleRoute('trade-units', 'tradeUnits'),
        moduleRoute('itsu', 'itsu'),
        moduleRoute('batches', 'batch'),
        moduleRoute('fees', 'fees'),
      ],
    },
    {
      path: '/app',
      component: AppShell,
      meta: { requiresAuth: true },
      children: [
        { path: '', component: HomeView },
        moduleRoute('authentication', 'authentication'),
        moduleRoute('institute', 'institute'),
        moduleRoute('trade-units', 'tradeUnits'),
        moduleRoute('itsu', 'itsu'),
        moduleRoute('batches', 'batch'),
        moduleRoute('fees', 'fees'),
      ],
    },
    { path: '/:pathMatch(.*)*', component: NotFoundView },
  ],
})

router.beforeEach(async (to) => {
  if (!to.meta.requiresAuth && !to.matched.some(m => m.meta.requiresAuth)) return true
  const authenticated = await refreshSession()
  if (!authenticated) {
    return {
      path: '/login',
      query: session.status === 'unavailable' ? { backend: 'unavailable' } : {},
    }
  }
  return true
})

export default router
