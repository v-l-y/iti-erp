import { createRouter, createWebHistory } from 'vue-router'
import { refreshSession, session } from './lib/session'
import LoginView from './views/LoginView.vue'
import HomeView from './views/HomeView.vue'
import NotFoundView from './views/NotFoundView.vue'
import AppShell from './components/AppShell.vue'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/app' },
    { path: '/login', component: LoginView },
    {
      path: '/app',
      component: AppShell,
      meta: { requiresAuth: true },
      children: [
        { path: '', component: HomeView },
      ],
    },
    { path: '/:pathMatch(.*)*', component: NotFoundView },
  ],
})

router.beforeEach(async (to) => {
  if (!to.meta.requiresAuth) return true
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
