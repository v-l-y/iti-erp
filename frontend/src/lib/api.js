const baseUrl = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '')
let csrfToken

async function request(path, options = {}) {
  const response = await fetch(`${baseUrl}${path}`, {
    ...options,
    credentials: 'include',
    headers: { Accept: 'application/json', ...(options.body ? { 'Content-Type': 'application/json' } : {}), ...options.headers },
  })
  const payload = response.status === 204 ? null : await response.json().catch(() => null)
  if (!response.ok) {
    const validationErrors = payload?.error?.details?.fields || null
    const message = payload?.error?.message || `Request failed (${response.status})`
    // Add field messages that say something the main message does not already say.
    const fieldMessage = validationErrors ? [...new Set(Object.values(validationErrors))].filter(text => text !== message).join(' ') : ''
    const error = new Error(fieldMessage ? `${message} ${fieldMessage}` : message)
    error.status = response.status
    error.code = payload?.error?.code
    error.validationErrors = validationErrors
    error.requestId = payload?.request_id || null
    throw error
  }
  if (response.status !== 204 && (!payload || typeof payload !== 'object')) {
    throw new Error('The API returned an unexpected response. Check the backend connection.')
  }
  return payload
}

export function apiGet(path) { return request(path) }
export function apiPost(path, body) { return request(path, { method: 'POST', body: JSON.stringify(body) }) }

export async function apiMutate(path, body) {
  if (!csrfToken) csrfToken = (await apiGet('/api/auth/csrf')).csrf_token
  try {
    return await request(path, { method: 'POST', body: JSON.stringify(body), headers: { 'X-CSRF-Token': csrfToken } })
  } catch (error) {
    if (error.code === 'CSRF_FAILED') csrfToken = null
    throw error
  }
}

export async function apiLogin(identifier, password) {
  csrfToken = null
  const data = await apiPost('/api/auth/login', { identifier, password })
  csrfToken = null
  return data
}

export async function apiLogout() {
  await apiMutate('/api/auth/logout', {})
  csrfToken = null
}
