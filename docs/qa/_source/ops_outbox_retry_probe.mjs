/** Ops rehearsal: outbox transient failure -> retry/backoff -> success; persistent failure -> FAILED after max attempts. */
import fs from 'node:fs';
import net from 'node:net';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const OUT = process.env.QA_OUTBOX_OPS_OUT;
const DB = process.env.QA_OUTBOX_OPS_DB || 'iti_erp_test_qa2212vrestore';
if (!OUT) throw new Error('QA_OUTBOX_OPS_OUT required');
if (!/^iti_erp_test_[a-z0-9]+$/.test(DB)) throw new Error('Refusing non-QA DB');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const FIXTURE = 'backend/tests/outbox-fixtures.php';
const WORKER = 'backend/bin/send-email-outbox.php';
const AUTH_KEY = 'test-hmac-key-minimum-32-characters-long';
const OUTBOX_KEY = 'outbox-worker-test-key-0123456789abcdef';
const suffix = randomBytes(4).toString('hex');
const commonEnv = { ...process.env, APP_ENV: 'testing', DB_PORT: '3307', DB_NAME: DB, TEST_DB_NAME: DB, TEST_DB_DISPOSABLE: '1', AUTH_HMAC_KEY: AUTH_KEY, OUTBOX_ENCRYPTION_KEY: OUTBOX_KEY, APP_URL: 'http://127.0.0.1:5173' };
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp','-h','127.0.0.1','-P','3307','-u','root','-N','-B', DB, '-e', q], { encoding: 'utf8' }).trim(); }
function fixture(...args) {
  const r = spawnSync('php', [FIXTURE, ...args.map(String)], { encoding: 'utf8', env: commonEnv });
  if (r.status !== 0) throw new Error(`outbox fixture ${args[0]} failed: ${r.stderr || r.stdout}`);
  return JSON.parse(r.stdout);
}
function runWorker(env) {
  // Must be asynchronous: the local SMTP capture server lives in this same Node event loop.
  return new Promise((resolve, reject) => {
    const child = spawn('php', [WORKER], { env: { ...commonEnv, ...env }, timeout: 60000 });
    let stdout = '', stderr = '';
    child.stdout.on('data', (chunk) => { stdout += chunk; });
    child.stderr.on('data', (chunk) => { stderr += chunk; });
    child.on('error', reject);
    child.on('close', (status) => {
      let report = null; try { report = JSON.parse((stdout || '').trim().split('\n').pop()); } catch {}
      resolve({ status, stderr, report });
    });
  });
}
function smtpEnv(port) { return { SMTP_HOST: '127.0.0.1', SMTP_PORT: String(port), SMTP_USERNAME: 'outbox-test', SMTP_PASSWORD: 'outbox-test-password', SMTP_ENCRYPTION: '', MAIL_FROM_ADDRESS: 'noreply@test.local', MAIL_FROM_NAME: 'ITI ERP', APP_URL: 'http://127.0.0.1:5173' }; }
function freeClosedPort() { return new Promise((resolve, reject) => { const s = net.createServer(); s.on('error', reject); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => resolve(p)); }); }); }
function startSmtpServer() {
  const messages = [];
  const server = net.createServer((socket) => {
    socket.setEncoding('utf8'); let buffer = '', inData = false, data = '', authStep = 0;
    const reply = (line) => socket.write(line + '\r\n'); reply('220 outbox-ops.local ESMTP ready');
    socket.on('data', (chunk) => {
      buffer += chunk; let idx;
      while ((idx = buffer.indexOf('\r\n')) !== -1) {
        const line = buffer.slice(0, idx); buffer = buffer.slice(idx + 2);
        if (inData) { if (line === '.') { inData = false; messages.push(data); data = ''; reply('250 2.0.0 OK queued'); } else data += line + '\r\n'; continue; }
        const upper = line.toUpperCase();
        if (authStep === 1) { authStep = 2; reply('334 UGFzc3dvcmQ6'); continue; }
        if (authStep === 2) { authStep = 0; reply('235 2.7.0 Authentication successful'); continue; }
        if (upper.startsWith('EHLO') || upper.startsWith('HELO')) socket.write('250-outbox-ops.local\r\n250-AUTH PLAIN LOGIN\r\n250 SIZE 10485760\r\n');
        else if (upper.startsWith('AUTH PLAIN')) reply('235 2.7.0 Authentication successful');
        else if (upper.startsWith('AUTH LOGIN')) { authStep = 1; reply('334 VXNlcm5hbWU6'); }
        else if (upper.startsWith('MAIL FROM') || upper.startsWith('RCPT TO')) reply('250 OK');
        else if (upper === 'DATA') { inData = true; data = ''; reply('354 End data with <CR><LF>.<CR><LF>'); }
        else if (upper === 'QUIT') { reply('221 Bye'); socket.end(); }
        else reply('250 OK');
      }
    });
    socket.on('error', () => {});
  });
  return new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve({ server, port: server.address().port, messages })));
}
function row(id) { return fixture('row', id); }
async function main() {
  const startedAt = new Date().toISOString();
  const existingPending = Number(sql("SELECT COUNT(*) FROM email_outbox WHERE status='PENDING'"));
  if (existingPending !== 0) throw new Error(`Expected clean outbox, found ${existingPending} pending rows`);
  const closedPort = await freeClosedPort();
  const failedEnv = smtpEnv(closedPort);
  const report = {};

  // A) transient outage: first send fails, row retried later and delivered when SMTP is available.
  const a = fixture('seed', 'PASSWORD_RESET', `ops_retry_${suffix}@test.local`, `ops_retry_${suffix}`, 'valid', 'current');
  const aFail = await runWorker(failedEnv);
  const aRowAfterFail = row(a.outbox_id);
  const aDelay = Number(sql(`SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), available_at) FROM email_outbox WHERE id=${a.outbox_id}`));
  const aPendingStillAvailableLater = Number(sql(`SELECT available_at > UTC_TIMESTAMP(6) FROM email_outbox WHERE id=${a.outbox_id}`)) === 1;
  sql(`UPDATE email_outbox SET available_at=UTC_TIMESTAMP(6) WHERE id=${a.outbox_id}`);
  const smtp = await startSmtpServer();
  let aSuccess;
  try {
    aSuccess = await runWorker(smtpEnv(smtp.port));
  } finally { smtp.server.close(); }
  const aRowSent = row(a.outbox_id);
  const aMailed = smtp.messages.some((m) => m.includes(a.token));
  report.transient = { firstWorker: aFail.report, afterFail: aRowAfterFail, backoffSeconds: aDelay, pendingNotBefore: aPendingStillAvailableLater, successWorker: aSuccess.report, afterSuccess: aRowSent, deliveredOnce: aMailed, capturedMessages: smtp.messages.length };

  // B) persistent failure: exponential backoff for attempts 1-4, FAILED/token-erased on attempt 5, ignored afterwards.
  const b = fixture('seed', 'PASSWORD_RESET', `ops_dead_${suffix}@test.local`, `ops_dead_${suffix}`, 'valid', 'current');
  const attempts = [];
  for (let i = 1; i <= 5; i++) {
    const w = await runWorker(failedEnv);
    const r = row(b.outbox_id);
    const delay = Number(sql(`SELECT COALESCE(TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(6), available_at), -1) FROM email_outbox WHERE id=${b.outbox_id}`));
    attempts.push({ attempt: i, worker: w.report, status: r.status, attempts: r.attempts, tokenStored: r.token_stored, lastError: r.last_error, backoffSeconds: delay });
    if (i < 5) sql(`UPDATE email_outbox SET available_at=UTC_TIMESTAMP(6) WHERE id=${b.outbox_id}`);
  }
  sql(`UPDATE email_outbox SET available_at=UTC_TIMESTAMP(6) WHERE id=${b.outbox_id}`);
  const bSixth = await runWorker(failedEnv);
  const bFinal = row(b.outbox_id);
  report.deadLetter = { attempts, sixthRunAfterAvailable: bSixth.report, final: bFinal };
  const transientOk = aFail.status === 0 && aFail.report?.retry === 1 && aRowAfterFail.status === 'PENDING' && aRowAfterFail.attempts === 1 && aRowAfterFail.token_stored === true && aPendingStillAvailableLater && aDelay >= 55 && aDelay <= 65 &&
    aSuccess.status === 0 && aSuccess.report?.sent === 1 && aRowSent.status === 'SENT' && aRowSent.attempts === 2 && aRowSent.token_stored === false && aRowSent.last_error === null && aMailed && smtp.messages.length === 1;
  const bSeq = attempts.map((x) => `${x.status}:${x.attempts}:${x.tokenStored ? 'token' : 'erased'}`).join(' | ');
  const deadOk = attempts.length === 5 && attempts.slice(0, 4).every((x, i) => x.status === 'PENDING' && x.attempts === i + 1 && x.tokenStored === true && x.worker?.retry === 1) &&
    [55, 115, 235, 475].every((min, i) => attempts[i].backoffSeconds >= min) &&
    attempts[4].status === 'FAILED' && attempts[4].attempts === 5 && attempts[4].tokenStored === false && Boolean(attempts[4].lastError) && attempts[4].worker?.failed === 1 &&
    bFinal.status === 'FAILED' && bFinal.attempts === 5 && bFinal.token_stored === false && bSixth.status === 0 && (bSixth.report?.processed === 0);
  const result = { startedAt, finishedAt: new Date().toISOString(), database: DB, rehearsal: 'outbox transient retry/backoff/recovery and max-attempt dead-letter', passed: transientOk && deadOk, checks: { transientOk, deadOk }, report };
  fs.writeFileSync(OUT, JSON.stringify(result, null, 2), 'utf8');
  console.log(JSON.stringify({ passed: result.passed, transientOk, deadOk, retryDelivered: report.transient.deliveredOnce, deadLetterStatus: bFinal.status, attempts: bFinal.attempts, tokenStoredAfterDead: bFinal.token_stored, backoffs: attempts.map((x)=>x.backoffSeconds) }));
  process.exitCode = result.passed ? 0 : 2;
}
main().catch((e) => { console.error(e.stack || e.message); process.exitCode = 1; });
