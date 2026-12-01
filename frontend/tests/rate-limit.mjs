// Sign-in rate limit checks (development/test database only).
//   API_BASE=http://127.0.0.1:8080 node frontend/tests/rate-limit.mjs
// Uses made-up usernames, so no account is needed. The "no extension" check moves this run's failed attempts
// 16 minutes into the past through the backend's own database connection instead of waiting.
import { execFileSync } from 'node:child_process'
import { existsSync } from 'node:fs'
import { join, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const API = process.env.API_BASE || 'http://127.0.0.1:8000'
const ORIGIN = process.env.APP_ORIGIN || 'http://127.0.0.1:5173'
const PHP = process.env.PHP || (existsSync('C:/xampp/php/php.exe') ? 'C:/xampp/php/php.exe' : 'php')
const RUN = Date.now().toString().slice(-7)
const AGENT = `rate-limit-test-${RUN}`
const results = []
const record = (name, ok, detail) => { results.push(ok); console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}  -- ${detail}`) }
const attempt = async identifier => (await fetch(`${API}/api/auth/login`, {
  method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', Origin: ORIGIN, 'User-Agent': AGENT },
  body: JSON.stringify({ identifier, password: 'definitely-wrong-password' }),
})).status
const ageThisRun = () => execFileSync(PHP, ['-r', `require 'backend/src/Core/bootstrap.php'; Database::connection()->prepare("UPDATE auth_login_attempts SET attempted_at = UTC_TIMESTAMP(6) - INTERVAL 16 MINUTE WHERE user_agent_summary = ? AND outcome = 'BAD_CREDENTIALS'")->execute(['${AGENT}']);`], { cwd: ROOT })

const clerk = `ratelimit_a_${RUN}`, colleague = `ratelimit_b_${RUN}`
const first = []
for (let i = 0; i < 5; i++) first.push(await attempt(clerk))
record('Five wrong passwords are refused as wrong passwords', first.every(s => s === 401), first.join(','))
record('The sixth attempt for that account is blocked', await attempt(clerk) === 429, '429 expected')
record('A colleague signing in from the same address is not blocked', await attempt(colleague) === 401, '401 (wrong password), not 429')
const retries = []
for (let i = 0; i < 5; i++) retries.push(await attempt(clerk))
record('Retries during the block stay blocked', retries.every(s => s === 429), retries.join(','))
ageThisRun()
record('Once the real failures are 15 minutes old, blocked retries do not extend the block', await attempt(clerk) === 401, '401 expected')
console.log(`\n${results.filter(Boolean).length}/${results.length} rate-limit checks passed`)
process.exitCode = results.every(Boolean) ? 0 : 1
