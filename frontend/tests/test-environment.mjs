import { spawnSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'

const fixtureScript = fileURLToPath(new URL('../../backend/tests/permission-fixtures.php', import.meta.url))
const testDatabasePattern = /^iti_erp_test(?:_[a-z0-9]+)?$/i

export async function assertDisposableTestApi(apiBase) {
  const expectedDatabase = process.env.TEST_DB_NAME
  if (process.env.TEST_DB_DISPOSABLE !== '1'
    || !expectedDatabase
    || !testDatabasePattern.test(expectedDatabase)) {
    throw new Error('Set TEST_DB_DISPOSABLE=1 and TEST_DB_NAME to a dedicated disposable iti_erp_test[_<run-id>] database.')
  }

  const response = await fetch(new URL('/api/health', apiBase))
  const health = await response.json().catch(() => null)
  if (!response.ok || health?.status !== 'ok' || health.test_database !== expectedDatabase) {
    throw new Error(
      `Refusing to run mutating tests: API must run with APP_ENV=testing and DB_NAME=${expectedDatabase}.`
    )
  }
}

export function runPermissionFixture(action, ...args) {
  const result = spawnSync('php', [fixtureScript, action, ...args.map(String)], {
    encoding: 'utf8',
    env: {
      ...process.env,
      APP_ENV: 'testing',
      DB_NAME: process.env.TEST_DB_NAME,
    },
  })
  if (result.error) throw result.error
  if (result.status !== 0) {
    throw new Error(result.stderr.trim() || `Permission fixture failed (${action}).`)
  }
  try {
    return JSON.parse(result.stdout)
  } catch {
    throw new Error(`Permission fixture returned invalid JSON (${action}).`)
  }
}
