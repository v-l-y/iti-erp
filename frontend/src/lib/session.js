import { reactive } from 'vue'
import { apiGet } from './api'

export const session = reactive({
  user: null,
  institutes: [],
  activeInstitute: null,
  role: null,
  permissions: [],
  status: 'unknown',
})

export function clearSession() {
  session.user = null
  session.institutes = []
  session.activeInstitute = null
  session.role = null
  session.permissions = []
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
    session.status = 'authenticated'
    return true
  } catch (error) {
    clearSession()
    if (error.code === 'PASSWORD_CHANGE_REQUIRED') session.status = 'password_change'
    else if (error.status !== 401) session.status = 'unavailable'
    return false
  }
}

export function can(permission) {
  return session.status === 'authenticated'
    && Boolean(session.activeInstitute)
    && session.permissions.includes(permission)
}
