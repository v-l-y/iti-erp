import { reactive } from 'vue'
import { apiGet, clearCsrfToken } from './api'

export const session = reactive({
  user: null,
  institutes: [],
  activeInstitute: null,
  role: null,
  permissions: [],
  principalOnly: [],
  firstSetupAvailable: false,
  status: 'unknown',
})

export function clearSession() {
  clearCsrfToken()
  session.user = null
  session.institutes = []
  session.activeInstitute = null
  session.role = null
  session.permissions = []
  session.principalOnly = []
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
    session.principalOnly = Array.isArray(data.principal_only) ? data.principal_only : []
    session.firstSetupAvailable = data.first_institute_setup_available === true
    session.status = 'authenticated'
    return true
  } catch (error) {
    if (error.status === 401 || error.code === 'PASSWORD_CHANGE_REQUIRED') {
      clearSession()
      if (error.code === 'PASSWORD_CHANGE_REQUIRED') session.status = 'password_change'
      return false
    }
    if (error.status === 403) {
      // Selecting an institute the account cannot access fails without discarding the current session.
      return false
    }
    if (session.user) {
      // Transient network/server failure: keep the signed-in session for the current view.
      return true
    }
    clearSession()
    session.status = 'unavailable'
    return false
  }
}

// A navigation item is shown when its permission is granted (a string, or a list where any one is enough),
// or when it is the first-institute setup screen and this account may still create its first institute.
export function canSee(item) {
  const wanted = Array.isArray(item.permission) ? item.permission : item.permission ? [item.permission] : []
  return wanted.length === 0 || wanted.some(can) || Boolean(item.firstSetup && session.firstSetupAvailable)
}

// Principal-only actions come from /api/me (backend PermissionPolicy::PRINCIPAL_ONLY), so this file
// does not keep its own copy of that list. The backend checks every request again.
export function can(permission) {
  return session.status === 'authenticated'
    && Boolean(session.activeInstitute)
    && (session.role === 'PRINCIPAL' || !session.principalOnly.includes(permission))
    && session.permissions.includes(permission)
}
