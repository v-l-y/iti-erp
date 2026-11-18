const baseUrl = (import.meta.env.VITE_API_BASE_URL || '').replace(/\/$/, '')

/**
 * Transport only. Server owns authentication, CSRF, roles and tenant checks.
 * Backend endpoints are not implemented in this foundation repository.
 */
export async function apiGet(path) {
  const response = await fetch(`${baseUrl}${path}`, {
    method: 'GET',
    credentials: 'include',
    headers: { Accept: 'application/json' },
  })

  if (!response.ok) {
    const error = new Error(`Request failed (${response.status})`)
    error.status = response.status
    throw error
  }

  return response.json()
}
