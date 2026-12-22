/** Operational rehearsal: logical backup and restore into a separate empty database; compare and smoke test. */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync, spawn } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { gzipSync, gunzipSync } from 'node:zlib';

const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const MYSQLDUMP = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
const SOURCE = process.env.QA_BACKUP_SOURCE || 'iti_erp_test_qa2212v';
const RESTORE = process.env.QA_BACKUP_RESTORE || 'iti_erp_test_qa2212vrestore';
const OUT = process.env.QA_BACKUP_OUT;
if (!OUT) throw new Error('QA_BACKUP_OUT required');
for (const db of [SOURCE, RESTORE]) if (!/^iti_erp_test_[a-z0-9]+$/.test(db)) throw new Error(`Refusing non-QA DB ${db}`);
if (SOURCE === RESTORE) throw new Error('Restore database must be different');
const envBase = { ...process.env, APP_ENV: 'testing', DB_PORT: '3307' };
function q(db, sql) { return execFileSync(MYSQL, ['--protocol=tcp','-h','127.0.0.1','-P','3307','-u','root','-N','-B','--default-character-set=utf8mb4', db, '-e', sql], { encoding: 'utf8', env: envBase }).trim(); }
function snap(db) {
  const tables = q(db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME").split(/\r?\n/).map((t) => t.trim()).filter(Boolean);
  const checksums = q(db, 'CHECKSUM TABLE ' + tables.map((t) => '`' + t + '`').join(', ')).split(/\r?\n/).map((l) => l.split('\t').map((v) => v.trim()));
  const cs = new Map(checksums.map(([t, v]) => [t.replace(/`/g, ''), v]));
  return tables.map((t) => ({ table: t, rows: Number(q(db, 'SELECT COUNT(*) FROM `' + t + '`')), checksum: cs.get(t) }));
}
async function waitHealth(port, timeoutMs = 15000) {
  const until = Date.now() + timeoutMs;
  while (Date.now() < until) {
    try { const r = await fetch(`http://127.0.0.1:${port}/api/health`); if (r.ok) return await r.json(); } catch {}
    await new Promise((r) => setTimeout(r, 250));
  }
  throw new Error(`API on ${port} did not become ready`);
}
async function main() {
  const startedAt = new Date().toISOString();
  const suffix = randomBytes(4).toString('hex');
  const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), 'iti-qa-ops-'));
  const backupPath = path.join(tempDir, `iti-erp-${SOURCE}-${suffix}.sql.gz`);
  const dumpArgs = ['--protocol=tcp','-h','127.0.0.1','-P','3307','-u','root','--single-transaction','--routines','--triggers','--no-tablespaces','--default-character-set=utf8mb4', SOURCE];
  const dump = execFileSync(MYSQLDUMP, dumpArgs, { encoding: 'utf8', env: envBase, maxBuffer: 128 * 1024 * 1024 });
  const gz = gzipSync(Buffer.from(dump, 'utf8'), { level: 9 });
  fs.writeFileSync(backupPath, gz, { mode: 0o600 });
  const backupSha = createHash('sha256').update(gz).digest('hex');
  const sourceSnap = snap(SOURCE);
  // Restore exactly the way the backup docs specify: empty separate DB, never the source.
  q('mysql', `DROP DATABASE IF EXISTS \`${RESTORE}\`; CREATE DATABASE \`${RESTORE}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;`);
  const sql = gunzipSync(gz).toString('utf8');
  execFileSync(MYSQL, ['--protocol=tcp','-h','127.0.0.1','-P','3307','-u','root','--default-character-set=utf8mb4', RESTORE], { input: sql, env: envBase, maxBuffer: 128 * 1024 * 1024 });
  let schemaExit = 0, schemaOut = '';
  try {
    schemaOut = execFileSync('php', ['backend/bin/schema-upgrade-check.php'], { cwd: process.cwd(), env: { ...envBase, DB_NAME: RESTORE }, encoding: 'utf8', maxBuffer: 8 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
    fs.writeFileSync('ITI_ERP_QA_v1.0/execution_evidence/ops-restore-schema-preflight.log', schemaOut, 'utf8');
  } catch (e) { schemaExit = e.status ?? 1; schemaOut = (e.stdout || '') + (e.stderr || ''); }
  const restoreSnap = snap(RESTORE);
  const sourceMap = new Map(sourceSnap.map((x) => [x.table, x])), restoreMap = new Map(restoreSnap.map((x) => [x.table, x]));
  const diffs = [];
  for (const t of new Set([...sourceMap.keys(), ...restoreMap.keys()])) {
    const a = sourceMap.get(t), b = restoreMap.get(t);
    if (!a || !b || a.rows !== b.rows || a.checksum !== b.checksum) diffs.push({ table: t, source: a || null, restore: b || null });
  }
  const triggers = { source: Number(q(SOURCE, 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')), restore: Number(q(RESTORE, 'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')) };
  const routines = { source: Number(q(SOURCE, 'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')), restore: Number(q(RESTORE, 'SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()')) };
  const schemaPass = schemaExit === 0 && /all expected definitions present/i.test(schemaOut);
  // Read-only app smoke on restored DB, on a different port.
  let smoke = { started: false };
  const child = spawn('php', ['-S', '127.0.0.1:8081', '-t', 'backend/public'], { cwd: process.cwd(), env: { ...envBase, DB_NAME: RESTORE, APP_ORIGIN: 'http://127.0.0.1:5173', APP_URL: 'http://127.0.0.1:5173' }, stdio: 'ignore' });
  try {
    const health = await waitHealth(8081);
    smoke.started = true;
    smoke.health = health.status;
    smoke.testDatabase = health.test_database;
    const login = await fetch('http://127.0.0.1:8081/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Origin: 'http://127.0.0.1:5173' }, body: JSON.stringify({ identifier: 'qa.principal@example.test', password: 'QaPrincipal#2026x' }) });
    smoke.loginStatus = login.status;
    smoke.loginUser = login.ok ? (await login.json()).user?.id ?? null : null;
    const cookie = (login.headers.get('set-cookie') || '').split(';')[0];
    const list = await fetch('http://127.0.0.1:8081/api/institutes/1/admissions?limit=1', { headers: { Cookie: cookie } });
    smoke.authorisedListStatus = list.status;
    smoke.authorisedListOk = list.ok;
  } finally {
    child.kill();
    await new Promise((r) => setTimeout(r, 300));
  }
  const restoredDataUsable = smoke.started && smoke.health === 'ok' && smoke.testDatabase === RESTORE && smoke.loginStatus === 200 && smoke.loginUser > 0 && smoke.authorisedListStatus === 200;
  const result = {
    startedAt, finishedAt: new Date().toISOString(), rehearsal: 'logical backup and restore into separate database',
    sourceDatabase: SOURCE, restoreDatabase: RESTORE,
    backup: { method: 'mysqldump --single-transaction --routines --triggers --no-tablespaces | gzip', gzipBytes: gz.length, uncompressedBytes: Buffer.byteLength(dump), sha256: backupSha, temporaryFileRemoved: false },
    checks: {
      backupRestorable: schemaPass && diffs.length === 0,
      schemaPreflightExit: schemaExit,
      schemaPreflightAllPresent: schemaPass,
      tablesCompared: sourceSnap.length,
      tablesRestored: restoreSnap.length,
      rowCountAndChecksumMismatches: diffs,
      totalRows: sourceSnap.reduce((n, x) => n + x.rows, 0),
      triggers, routines,
      restoredAppSmoke: smoke,
      restoredDataUsable,
    },
    sourceTableSummary: sourceSnap,
  };
  try { fs.unlinkSync(backupPath); fs.rmdirSync(tempDir); result.backup.temporaryFileRemoved = true; } catch {}
  fs.writeFileSync(OUT, JSON.stringify(result, null, 2), 'utf8');
  console.log(JSON.stringify({ backupBytes: gz.length, backupSha: backupSha, tablesCompared: sourceSnap.length, totalRows: result.checks.totalRows, mismatches: diffs.length, schemaPass, triggers, routines, smoke, restoredDataUsable, backupFileRemoved: result.backup.temporaryFileRemoved }));
  process.exitCode = result.checks.backupRestorable && restoredDataUsable ? 0 : 2;
}
main().catch((e) => { console.error(e.stack || e.message); process.exitCode = 1; });
