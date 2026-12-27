const baseUrl = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '')
const DEFAULT_TIMEOUT_MS = 20000
let csrfToken
let csrfPromise
let stepUpToken
let stepUpPromise
let stepUpHandler = null
let unauthorizedHandler = () => {}

export function setUnauthorizedHandler(handler) {
  unauthorizedHandler = typeof handler === 'function' ? handler : () => {}
}

export function setStepUpHandler(handler) {
  stepUpHandler = typeof handler === 'function' ? handler : null
}

export function clearCsrfToken() {
  csrfToken = undefined
  csrfPromise = undefined
}

export function clearStepUpToken() {
  stepUpToken = undefined
}

async function request(path, { timeoutMs = DEFAULT_TIMEOUT_MS, signal: callerSignal, skipStepUp = false, stepUpRetry = false, stepUpReason = '', ...options } = {}) {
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
        headers: {
          Accept: 'application/json',
          ...(options.body ? { 'Content-Type': 'application/json' } : {}),
          ...(!skipStepUp && stepUpToken ? { 'X-Step-Up-Token': stepUpToken } : {}),
          ...options.headers,
        },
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
      if (response.status === 401 && path !== '/api/auth/login' && path !== '/api/auth/step-up') unauthorizedHandler()
      const validationErrors = payload?.error?.details?.fields || null
      const message = payload?.error?.message || `Request failed (${response.status})`
      // Add field messages that say something the main message does not already say.
      const fieldMessage = validationErrors ? [...new Set(Object.values(validationErrors))].filter(text => text !== message).join(' ') : ''
      const error = new Error(fieldMessage ? `${message} ${fieldMessage}` : message)
      error.status = response.status
      error.code = payload?.error?.code
      error.validationErrors = validationErrors
      error.requestId = payload?.request_id || null
      // A privileged action needs a recent password confirmation: ask for the password, get a
      // short-lived step-up token, and retry the same request once with that token.
      if (error.code === 'STEP_UP_REQUIRED' && !skipStepUp && !stepUpRetry) {
        stepUpToken = undefined
        const token = await obtainStepUpToken(stepUpReason || inferStepUpReason(path))
        return request(path, {
          timeoutMs,
          signal: callerSignal,
          ...options,
          skipStepUp: true,
          stepUpRetry: true,
          headers: { ...(options.headers || {}), 'X-Step-Up-Token': token },
        })
      }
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

// Infer a clear, contextual prompt for known privileged endpoints when the caller did not specify one.
function inferStepUpReason(path) {
  if (/\/aadhaar\b/i.test(path)) return 'Confirm your password to view the full Aadhaar number.'
  if (/\/bank-account\b/i.test(path)) return 'Confirm your password to view the full bank account number.'
  if (/\/principal-invitations\b/i.test(path)) return 'Confirm your password to invite or replace a Principal.'
  if (/\/memberships\b/i.test(path)) return 'Confirm your password to manage institute user access.'
  return ''
}

// Requests that need the confirmation at the same time share one password dialog.
function obtainStepUpToken(reason = '') {
  stepUpPromise ??= askStepUpToken(reason).finally(() => { stepUpPromise = undefined })
  return stepUpPromise
}

async function askStepUpToken(reason = '') {
  const password = stepUpHandler ? await stepUpHandler({ reason }) : null
  if (typeof password !== 'string' || password === '') {
    const error = new Error('Password confirmation is required for this action.')
    error.code = 'STEP_UP_REQUIRED'
    throw error
  }
  const data = await request('/api/auth/step-up', {
    method: 'POST',
    body: JSON.stringify({ password }),
    headers: { 'X-CSRF-Token': await getCsrfToken() },
    skipStepUp: true,
  })
  stepUpToken = data.step_up_token
  return stepUpToken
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

export async function apiMutate(path, body, options = {}) {
  const send = async () => request(path, {
    ...options,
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
  clearStepUpToken()
  const data = await apiPost('/api/auth/login', { identifier, password })
  clearCsrfToken()
  return data
}

export async function apiLogout() {
  try {
    await apiMutate('/api/auth/logout', {})
  } finally {
    clearCsrfToken()
    clearStepUpToken()
  }
}
