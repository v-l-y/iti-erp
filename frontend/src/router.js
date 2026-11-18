import { createRouter, createWebHistory } from 'vue-router'
import { refreshSession, session } from './lib/session'
import AppShell from './components/AppShell.vue'
import HomeView from './views/HomeView.vue'
import LoginView from './views/LoginView.vue'
import NotFoundView from './views/NotFoundView.vue'
import AuthenticationView from './views/AuthenticationView.vue'
import InstituteView from './views/InstituteView.vue'
import CtsTradesView from './views/CtsTradesView.vue'
import TradeUnitsView from './views/TradeUnitsView.vue'
import ITSUView from './views/ITSUView.vue'
import BatchView from './views/BatchView.vue'
import FeeManagementView from './views/FeeManagementView.vue'
import AdmissionView from './views/AdmissionView.vue'
import ExaminationView from './views/ExaminationView.vue'

const workspaceChildren = () => [
  { path: '', component: HomeView },
  { path: 'authentication', component: AuthenticationView },
  { path: 'institute', component: InstituteView },
  { path: 'cts-trades', component: CtsTradesView },
  { path: 'trade-units', component: TradeUnitsView },
  { path: 'itsu', component: ITSUView },
  { path: 'batches', component: BatchView },
  { path: 'admissions', component: AdmissionView },
  { path: 'examinations', component: ExaminationView },
  { path: 'fees', component: FeeManagementView },
]

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/ui' },
    { path: '/login', component: LoginView },
    { path: '/ui', component: AppShell, children: workspaceChildren() },
    { path: '/app', component: AppShell, meta: { requiresAuth: true }, children: workspaceChildren() },
    { path: '/:pathMatch(.*)*', component: NotFoundView },
  ],
})

router.beforeEach(async (to) => {
  if (!to.matched.some(record => record.meta.requiresAuth)) return true
  const authenticated = await refreshSession()
  if (!authenticated) {
    return { path: '/login', query: session.status === 'unavailable' ? { backend: 'unavailable' } : {} }
  }
  return true
})

export default router
