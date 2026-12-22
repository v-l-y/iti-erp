/** Shared helpers of the Cycle 2 UX probes (cycle2_ux_*_probe.mjs); start them through cycle2_ux_run.ps1. */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
export const EVIDENCE = path.join(ROOT, 'ITI_ERP_QA_v1.0/execution_evidence');
/** Screenshots; QA_SHOTS sends those of a trial or a "before" run elsewhere. */
export const SHOTS = process.env.QA_SHOTS ? path.resolve(ROOT, process.env.QA_SHOTS) : EVIDENCE;
export const playwright = createRequire(path.join(ROOT, 'frontend/package.json'))('playwright');
export const BASE = process.env.QA_BASE || 'http://127.0.0.1:8146';
export const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212zux';
export const INST = '/api/institutes/1';
export const PRINCIPAL = { email: 'qa.principal@example.test', password: 'QaPrincipal#2026x' };
export const ADMIN = { email: 'admin_9948f3b0@test.local', password: 'AdminPass456!' };
export const IST = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
export const addDays = (d, n) => { const t = new Date(`${d}T12:00:00Z`); t.setUTCDate(t.getUTCDate() + n); return t.toISOString().slice(0, 10); };
export const dmy = (iso) => iso.split('-').reverse().join('/');
export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
if (!/^iti_erp_test_qa[a-z0-9]+$/i.test(DB_NAME)) throw new Error(`Refusing non-QA database ${DB_NAME}`);
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(BASE)) throw new Error(`Refusing non-local base ${BASE}`);

/** One SQL statement (or several) on the disposable clone; rows as arrays of strings. */
export function sql(statement) {
  const text = execFileSync('C:/xampp/mysql/bin/mysql.exe', ['--host=127.0.0.1', '--port=3307', '--user=root', '--default-character-set=utf8mb4', '-N', '-B', DB_NAME, '-e', statement], { encoding: 'utf8' });
  return text.split(/\r?\n/).filter(Boolean).map((line) => line.split('\t'));
}
export const scalar = (statement) => sql(statement)[0]?.[0] ?? null;

/** Checks and evidence in the shape of the other Cycle 2 groups. */
export function recorder(group, defaultOut) {
  const checks = [];
  const facts = {};
  function check(caseId, name, pass, detail = '') {
    const text = typeof detail === 'string' ? detail : JSON.stringify(detail);
    checks.push({ caseId, name, pass: Boolean(pass), detail: text.slice(0, 4000) });
    console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${text.slice(0, 700)}`);
    return Boolean(pass);
  }
  /** caseStatus: an outcome other than the checks' own result, for example a measured case whose thresholds are not agreed. */
  function finish(caseStatus = {}) {
    const cases = {};
    for (const c of checks) {
      const item = cases[c.caseId] ||= { pass: true, checks: 0, names: [] };
      item.pass &&= c.pass; item.checks += 1; item.names.push(c.name);
    }
    for (const [id, status] of Object.entries(caseStatus)) cases[id] = { ...cases[id], ...status };
    const failed = checks.filter((c) => !c.pass).length;
    const out = process.env.QA_OUT ? path.resolve(ROOT, process.env.QA_OUT) : path.join(EVIDENCE, defaultOut);
    fs.writeFileSync(out, `${JSON.stringify({ group, database: DB_NAME, apiBase: BASE, generatedAt: new Date().toISOString(), summary: { total: checks.length, passed: checks.length - failed, failed }, cases, facts, checks }, null, 2)}\n`);
    console.log(`SUMMARY ${checks.length - failed}/${checks.length} passed -> ${out}`);
    return failed;
  }
  return { check, checks, facts, finish };
}

/** Enrollment 1 becomes an ACTIVE regular trainee whose first course year has ended, so a main attempt can be recorded. */
export function examFixture() {
  sql(`UPDATE batch_course_years SET training_start_date='2025-08-01', expected_end_date='2025-12-31' WHERE id=2;
    UPDATE batch_course_years SET training_start_date='2026-01-01', expected_end_date='2026-06-30' WHERE id=3;
    UPDATE admissions SET admitted_on='2025-08-01', prn='QAPRNUX10', batch_id=2 WHERE id=10;
    UPDATE students SET full_name='Exam Ready Trainee' WHERE id=10;
    UPDATE enrollments SET status='ACTIVE', confirmed_at=UTC_TIMESTAMP(), ended_at=NULL WHERE id=1;`);
}

export class Client {
  constructor(label, base = BASE) { this.label = label; this.base = base; this.cookie = ''; this.csrf = ''; this.stepUp = ''; }
  async req(p, { method = 'GET', body, timeoutMs = 60000 } = {}) {
    const headers = { Accept: 'application/json', Origin: this.base };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (this.cookie) headers.Cookie = this.cookie;
    if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const started = performance.now();
    const res = await fetch(this.base + p, { method, headers, body: body === undefined ? undefined : JSON.stringify(body), signal: AbortSignal.timeout(timeoutMs) });
    const text = await res.text();
    const ms = performance.now() - started;
    let data = null; try { data = text ? JSON.parse(text) : null; } catch { data = null; }
    return { status: res.status, data, text, ms, headers: res.headers };
  }
  async login(who) {
    const r = await this.req('/api/auth/login', { method: 'POST', body: { identifier: who.email, password: who.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed: ${r.status} ${r.text.slice(0, 200)}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    this.stepUp = (await this.req('/api/auth/step-up', { method: 'POST', body: { password: who.password } })).data?.step_up_token || '';
    return this;
  }
  get(p) { return this.req(p); }
  post(p, body) { return this.req(p, { method: 'POST', body }); }
}
