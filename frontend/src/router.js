import { createRouter, createWebHistory } from 'vue-router'
import { canSee, refreshSession, session } from './lib/session'
import { currentNavigation, navigationFor } from './navigation'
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
const SendMessageView = () => import('./views/SendMessageView.vue')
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
  { path: 'send-message', component: SendMessageView },
  { path: 'student-portal', component: StudentPortalView, meta: { studentOnly: true } },
]

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', redirect: '/app' },
    { path: '/login', component: LoginView },
    // Links in emails sent before 10.12.2026 used these paths with ?token=…; open the matching login form.
    { path: '/activate', redirect: to => ({ path: '/login', query: {}, hash: `#invite_token=${encodeURIComponent(String(to.query.token || ''))}` }) },
    { path: '/reset-password', redirect: to => ({ path: '/login', query: {}, hash: `#reset_token=${encodeURIComponent(String(to.query.token || ''))}` }) },
    // The blueprint preview is available only in a development build and still needs a signed-in session.
    ...(import.meta.env.DEV ? [{ path: '/ui', component: AppShell, meta: { requiresAuth: true }, children: workspaceChildren() }] : []),
    { path: '/app', component: AppShell, meta: { requiresAuth: true }, children: workspaceChildren() },
    { path: '/:pathMatch(.*)*', component: NotFoundView },
  ],
})

router.beforeEach(async (to, from) => {
  if (!to.matched.some(record => record.meta.requiresAuth)) return true
  // Another section of the page that is already open: show it at once. Its own requests still check the sign-in and permissions.
  if (to.path === from.path && session.status === 'authenticated') return true
  const authenticated = await refreshSession(session.activeInstitute?.id)
  if (!authenticated) {
    if (session.status === 'password_change') return { path: '/login', query: { password: 'change' } }
    if (session.user && session.status === 'authenticated') return true
    return { path: '/login', query: session.status === 'unavailable' ? { backend: 'unavailable' } : {} }
  }
  // A trainee account works only in the student portal; staff screens would only answer "no permission".
  if (session.role === 'STUDENT') return to.meta.studentOnly ? true : { path: '/app/student-portal' }
  // Staff are already signed in: the student portal is not theirs, so return them to their overview.
  if (to.meta.studentOnly) return { path: '/app' }
  // A screen whose menu entry this account cannot see (missing permission) goes back to the overview, which says so.
  const items = navigationFor(to.path)
  if (items.length && !items.some(canSee)) return { path: '/app', query: { denied: '1' } }
  return true
})

// The browser tab, history and bookmarks say which screen it is.
router.afterEach(to => {
  const label = currentNavigation(to)?.label
  document.title = label ? `${label} | ITI ERP` : 'ITI ERP'
})

// A page's file can fail to load: the connection dropped, or a new version replaced the files while this tab was open.
// Load the page afresh, once: a second failure within ten seconds is left to the browser.
router.onError((error, to) => {
  if (!/dynamically imported module|importing a module script/i.test(String(error?.message))) return
  const last = Number(sessionStorage.getItem('page_reload_at') || 0)
  if (Date.now() - last < 10000) return
  sessionStorage.setItem('page_reload_at', String(Date.now()))
  window.location.assign(to.fullPath)
})

export default router
