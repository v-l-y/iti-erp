const base = (import.meta.env.VITE_API_BASE_URL || '/api').replace(/\/$/, '')
export async function getHealth() {
  const res = await fetch(`${base}/health`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
  if (!res.ok) throw new Error(`HTTP ${res.status}`)
  return res.json()
}
