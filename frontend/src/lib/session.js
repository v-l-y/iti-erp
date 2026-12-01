import { reactive } from 'vue'
import { apiGet } from './api'

export const session = reactive({
  user: null,
  institutes: [],
  activeInstitute: null,
  role: null,
  permissions: [],
  firstSetupAvailable: false,
  status: 'unknown',
})

export function clearSession() {
  session.user = null
  session.institutes = []
  session.activeInstitute = null
  session.role = null
  session.permissions = []
  session.firstSetupAvailable = false
  session.status = 'guest'
}

export async function refreshSession(instituteId = null) {
  try {
    const query = instituteId ? `?institute_id=${encodeURIComponent(instituteId)}` : ''
    const data = await apiGet(`/api/me${query}`)
    if (!data || !data.user) throw new Error('Invalid session response')
    session.user = data.user
    session.institutes = Array.isArray(data.institutes) ? data.institutes : []
    session.activeInstitute = data.active_institute ?? null
    session.role = data.role ?? null
    session.permissions = Array.isArray(data.permissions) ? data.permissions : []
    session.firstSetupAvailable = data.first_institute_setup_available === true
    session.status = 'authenticated'
    return true
  } catch (error) {
    clearSession()
    if (error.code === 'PASSWORD_CHANGE_REQUIRED') session.status = 'password_change'
    else if (error.status !== 401) session.status = 'unavailable'
    return false
  }
}

// A navigation item is shown when its permission is granted, or when it is the first-institute
// setup screen and this account may still create its first institute (no membership yet).
export function canSee(item) {
  return !item.permission || can(item.permission) || Boolean(item.firstSetup && session.firstSetupAvailable)
}

export function can(permission) {
  return session.status === 'authenticated'
    && Boolean(session.activeInstitute)
    && (session.role === 'PRINCIPAL' || !['units.manage','batch.status','admission.review','fees.approve','fees.sensitive','users.manage','masters.manage','examination.correct','certificate.issue'].includes(permission))
    && session.permissions.includes(permission)
}
