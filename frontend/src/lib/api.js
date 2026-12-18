const baseUrl = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '')
const DEFAULT_TIMEOUT_MS = 20000
let csrfToken
let csrfPromise
let unauthorizedHandler = () => {}

export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = typeof handler === 'function' ? handler : () => {}
}

export function clearCsrfToken() {
  csrfToken = undefined
  csrfPromise = undefined
}

async function request(path, { timeoutMs = DEFAULT_TIMEOUT_MS, signal: callerSignal, ...options } = {}) {
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), timeoutMs)
  const signal = callerSignal ? AbortSignal.any([callerSignal, controller.signal]) : controller.signal
  try {
    let response
    try {
      response = await fetch(`${baseUrl}${path}`, {
        ...options,
        signal,
        credentials: 'include',
        headers: { Accept: 'application/json', ...(options.body ? { 'Content-Type': 'application/json' } : {}), ...options.headers },
      })
    } catch (cause) {
      if (cause?.name === 'AbortError' || cause instanceof TypeError) {
        const error = new Error('The server could not be reached. Check your connection and try again.')
        error.code = 'NETWORK_ERROR'
        error.status = 0
        error.retryable = true
        throw error
      }
      throw cause
    }
    const payload = response.status === 204 ? null : await response.json().catch(() => null)
    if (!response.ok) {
      if (response.status === 401 && path !== '/api/auth/login') unauthorizedHandler()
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
  } finally {
    clearTimeout(timer)
  }
}

export function apiGet(path, options) { return request(path, options) }
export function apiPost(path, body) { return request(path, { method: 'POST', body: JSON.stringify(body) }) }

async function getCsrfToken(force = false) {
  if (force) clearCsrfToken()
  if (csrfToken) return csrfToken
  if (!csrfPromise) {
    csrfPromise = apiGet('/api/auth/csrf')
      .then(data => (csrfToken = data.csrf_token))
      .finally(() => { csrfPromise = undefined })
  }
  return csrfPromise
}

export async function apiMutate(path, body) {
  const send = async () => request(path, {
    method: 'POST',
    body: JSON.stringify(body),
    headers: { 'X-CSRF-Token': await getCsrfToken() },
  })
  try {
    return await send()
  } catch (error) {
    if (error.code !== 'CSRF_FAILED') throw error
    await getCsrfToken(true)
    return send()
  }
}

export async function apiLogin(identifier, password) {
  clearCsrfToken()
  const data = await apiPost('/api/auth/login', { identifier, password })
  clearCsrfToken()
  return data
}

export async function apiLogout() {
  try {
    await apiMutate('/api/auth/logout', {})
  } finally {
    clearCsrfToken()
  }
}
