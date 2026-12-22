/** Ops rehearsal: API behavior when the data service is unreachable, then recovery on the same endpoint. */
import fs from 'node:fs';
import { spawn } from 'node:child_process';

const OUT = process.env.QA_OUTAGE_OUT;
const DB = process.env.QA_OUTAGE_DB || 'iti_erp_test_qa2212vrestore';
if (!OUT) throw new Error('QA_OUTAGE_OUT required');
if (!/^iti_erp_test_[a-z0-9]+$/.test(DB)) throw new Error('Refusing non-QA DB');
const PORT = 8082;
const ORIGIN = 'http://127.0.0.1:5173';
const baseEnv = { ...process.env, APP_ENV: 'testing', DB_NAME: DB, DB_HOST: '127.0.0.1', DB_PORT: '3399', APP_ORIGIN: ORIGIN, APP_URL: ORIGIN, SMTP_HOST: 'smtp.test.local', SMTP_PORT: '2525', SMTP_USERNAME: 'test@test.local', SMTP_PASSWORD: 'dummy' };
function start(port, env) {
  const child = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', 'backend/public'], { cwd: process.cwd(), env, stdio: ['ignore', 'pipe', 'pipe'] });
  let stdout = '', stderr = '';
  child.stdout.on('data', (c) => { stdout += c; }); child.stderr.on('data', (c) => { stderr += c; });
  return { child, logs: () => ({ stdout, stderr }) };
}
async function waitUp(port, timeoutMs = 15000) {
  const until = Date.now() + timeoutMs;
  while (Date.now() < until) {
    // A DB readiness check may take ~2s to fail closed when the database port is closed.
    try { const r = await fetch(`http://127.0.0.1:${port}/api/health`, { signal: AbortSignal.timeout(6000) }); return r; } catch {}
    await new Promise((r) => setTimeout(r, 200));
  }
  throw new Error(`server ${port} did not come up`);
}
async function stop(s) { s.child.kill(); await new Promise((r) => setTimeout(r, 500)); }
async function login(port) {
  return fetch(`http://127.0.0.1:${port}/api/auth/login`, { method: 'POST', headers: { 'Content-Type': 'application/json', Origin: ORIGIN }, body: JSON.stringify({ identifier: 'qa.principal@example.test', password: 'QaPrincipal#2026x' }), signal: AbortSignal.timeout(5000) });
}
async function main() {
  const startedAt = new Date().toISOString();
  // Bad DB port simulates an unreachable database without stopping the shared local MariaDB service.
  const s = start(PORT, baseEnv);
  let healthDown, loginDown, healthText = '', downBody = '';
  try {
    healthDown = await waitUp(PORT);
    healthText = await healthDown.text();
    const lr = await login(PORT);
    downBody = await lr.text();
    loginDown = { status: lr.status, body: downBody, setCookie: lr.headers.get('set-cookie'), contentType: lr.headers.get('content-type') };
    var outageLogs = s.logs();
  } finally { await stop(s); }
  const downJson = (() => { try { return JSON.parse(downBody); } catch { return null; } })();
  const stackOrPath = /Stack trace|#0 |vendor\\|Fatal error|PDOException|SQLSTATE|No connection could be made|backend\\src/i.test(downBody);
  const secretLike = /password|APP_KEY|AUTH_HMAC|DB_PASSWORD|root:/i.test(downBody);
  const graceful = loginDown.status === 503 && downJson?.error?.code === 'SERVICE_UNAVAILABLE' && typeof downJson?.request_id === 'string' && !loginDown.setCookie && !stackOrPath && !secretLike;
  const healthStillOk = healthDown.status === 200 && /"status"\s*:\s*"ok"/.test(healthText);
  const healthDownJson = (() => { try { return JSON.parse(healthText); } catch { return null; } })();
  const healthLeak = /Stack trace|#0 |vendor\\|Fatal error|PDOException|SQLSTATE|No connection could be made|backend\\src|password|APP_KEY|AUTH_HMAC|DB_PASSWORD/i.test(healthText);
  const healthReadiness503 = healthDown.status === 503 && healthDownJson?.error?.code === 'SERVICE_UNAVAILABLE' && typeof healthDownJson?.request_id === 'string' && !healthLeak;

  // Recovery: same endpoint now starts with the good restored database.
  const envUp = { ...baseEnv, DB_PORT: '3307' };
  const r = start(PORT, envUp);
  let recovered = false, loginOk = null, listStatus = null, healthUpStatus = null;
  try {
    const h = await waitUp(PORT); healthUpStatus = h.status; await h.text();
    const loginRes = await login(PORT);
    const lj = await loginRes.json().catch(() => null);
    loginOk = { status: loginRes.status, userId: lj?.user?.id ?? null };
    const cookie = (loginRes.headers.get('set-cookie') || '').split(';')[0];
    const list = await fetch(`http://127.0.0.1:${PORT}/api/institutes/1/admissions?limit=1`, { headers: { Cookie: cookie }, signal: AbortSignal.timeout(5000) });
    listStatus = list.status;
    recovered = healthUpStatus === 200 && loginOk.status === 200 && loginOk.userId > 0 && listStatus === 200;
  } finally { await stop(r); }
  const result = {
    startedAt, finishedAt: new Date().toISOString(), rehearsal: 'database endpoint unreachable then restored on same API port', database: DB, apiPort: PORT, simulatedInvalidDbPort: 3399,
    checks: {
      unavailableDataPathSanitized: graceful,
      noSessionIssuedWhileDbDown: loginDown.setCookie === null,
      serviceUnavailableStatus: loginDown.status,
      serviceUnavailableBody: downJson,
      stackTraceOrPathInResponse: stackOrPath,
      secretLikeTextInResponse: secretLike,
      healthEndpointStatusWhileDbDown: healthDown.status,
      healthStillLivenessOkWithoutDatabase: healthStillOk,
      healthReadinessReturnsSanitized503: healthReadiness503,
      healthOutageBody: healthDownJson,
      healthReadinessObservation: healthReadiness503 ? 'DB-aware /api/health returned sanitized 503 SERVICE_UNAVAILABLE when DB was unreachable; healthy DB returns status ok.' : (healthStillOk ? 'GET /api/health is liveness-only and returned status ok while /api/auth/login correctly returned 503; monitoring must not treat /api/health as database readiness.' : null),
      serverSideErrorLogObserved: outageLogs.stderr.trim().length > 0,
      serverSideLogHasDriverContext: /SQLSTATE|Connection refused|2002/i.test(outageLogs.stderr),
      recovery: { healthStatus: healthUpStatus, login: loginOk, admissionsListStatus: listStatus, recovered },
    },
    recovered,
  };
  fs.writeFileSync(OUT, JSON.stringify(result, null, 2), 'utf8');
  console.log(JSON.stringify(result.checks));
  process.exitCode = graceful && recovered && healthReadiness503 ? 0 : 2;
}
main().catch((e) => { console.error(e.stack || e.message); process.exitCode = 1; });
