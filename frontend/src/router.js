import { createRouter, createWebHistory } from 'vue-router'
import { refreshSession, session } from './lib/session'
const AppShell = () => import('./components/AppShell.vue')
const HomeView = () => import('./views/HomeView.vue')
const LoginView = () => import('./views/LoginView.vue')
const NotFoundView = () => import('./views/NotFoundView.vue')
const AuthenticationView = () => import('./views/AuthenticationView.vue')
const InstituteView = () => import('./views/InstituteView.vue')
const CtsTradesView = () => import('./views/CtsTradesView.vue')
const TradeUnitsView = () => import('./views/TradeUnitsView.vue')
const ITSUView = () => import('./views/ITSUView.vue')
const BatchView = () => import('./views/BatchView.vue')
const FeeManagementView = () => import('./views/FeeManagementView.vue')
const AdmissionView = () => import('./views/AdmissionView.vue')
const ExaminationView = () => import('./views/ExaminationView.vue')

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
    { path: '/', redirect: '/app' },
    { path: '/login', component: LoginView },
    { path: '/ui', component: AppShell, children: workspaceChildren() },
    { path: '/app', component: AppShell, meta: { requiresAuth: true }, children: workspaceChildren() },
    { path: '/:pathMatch(.*)*', component: NotFoundView },
  ],
})

router.beforeEach(async (to) => {
  if (!to.matched.some(record => record.meta.requiresAuth)) return true
  const authenticated = await refreshSession(session.activeInstitute?.id)
  if (!authenticated) {
    return { path: '/login', query: session.status === 'unavailable' ? { backend: 'unavailable' } : {} }
  }
  return true
})

export default router
