import { createRouter, createWebHistory } from 'vue-router'
import { refreshSession, session } from './lib/session'
const AppShell = () => import('./components/AppShell.vue')
const HomeView = () => import('./views/HomeView.vue')
const LoginView = () => import('./views/LoginView.vue')
const NotFoundView = () => import('./views/NotFoundView.vue')
const AuthenticationView = () => import('./views/AuthenticationView.vue')
const InstituteView = () => import('./views/InstituteView.vue')
const TradeUnitsView = () => import('./views/TradeUnitsView.vue')
const ITSUView = () => import('./views/ITSUView.vue')
const BatchView = () => import('./views/BatchView.vue')
const FeeManagementView = () => import('./views/FeeManagementView.vue')
const FeeReportView = () => import('./views/FeeReportView.vue')
const AcademicReportView = () => import('./views/AcademicReportView.vue')
const AdmissionReportView = () => import('./views/AdmissionReportView.vue')
const AuditReportView = () => import('./views/AuditReportView.vue')
const AdmissionView = () => import('./views/AdmissionView.vue')
const ExaminationView = () => import('./views/ExaminationView.vue')
const BulkOperationsView = () => import('./views/BulkOperationsView.vue')
const StudentPortalView = () => import('./views/StudentPortalView.vue')

const workspaceChildren = () => [
  { path: '', component: HomeView },
  { path: 'authentication', component: AuthenticationView },
  { path: 'institute', component: InstituteView },
  { path: 'trade-units', component: TradeUnitsView },
  { path: 'itsu', component: ITSUView },
  { path: 'batches', component: BatchView },
  { path: 'admissions', component: AdmissionView },
  { path: 'examinations', component: ExaminationView },
  { path: 'fees', component: FeeManagementView },
  { path: 'fee-report', component: FeeReportView },
  { path: 'academic-report', component: AcademicReportView },
  { path: 'admission-report', component: AdmissionReportView },
  { path: 'audit-report', component: AuditReportView },
  { path: 'bulk-operations', component: BulkOperationsView },
  { path: 'student-portal', component: StudentPortalView, meta: { studentOnly: true } },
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
    if (session.status === 'password_change') return { path: '/login', query: { password: 'change' } }
    return { path: '/login', query: session.status === 'unavailable' ? { backend: 'unavailable' } : {} }
  }
  if (to.meta.studentOnly && session.role !== 'STUDENT') {
    // Non-student tried to access student portal
    return { path: '/login', query: { error: 'student_only' } }
  }
  return true
})

export default router
