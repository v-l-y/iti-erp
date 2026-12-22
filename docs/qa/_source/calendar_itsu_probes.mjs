/** P0 probes for versioned/scoped intake date amendments (ACA-007) and occupied-ITSU overlap refusal for two-year training (ACA-017). */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const OUT = process.env.QA_CALENDAR_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212n';
if (!OUT) throw new Error('QA_CALENDAR_OUT required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function phpCli(args) {
  const r = execFileSync('php', args, { cwd: process.cwd(), encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME, DB_PORT: '3307' }, stdio: ['ignore', 'pipe', 'pipe'] });
  return r;
}
class Client {
  constructor() { this.cookie = ''; this.csrf = ''; this.stepUp = ''; }
  async req(path, { method = 'GET', body } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (this.cookie) headers.Cookie = this.cookie;
    if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text(); let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, text, headers: res.headers };
  }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', body: { identifier: EMAIL, password: PASSWORD } });
    if (r.status !== 200) throw new Error(`login failed ${r.status}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: PASSWORD } });
    this.stepUp = s.data?.step_up_token || '';
  }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(); await p.login();

  // ACA-007: API-suite revised 2026 BATCH_II opening/closing twice; history must contain both versions for that intake only.
  const histRes = await p.get('/api/institutes/1/academic-intake-date-history');
  const history = histRes.data?.data || [];
  const keys = [...new Set(history.map((h) => `${h.dgt_session}:${h.training_pattern}`))];
  const scopedIntakes = sql(`USE ${DB_NAME}; SELECT COUNT(DISTINCT academic_intake_id) FROM academic_intake_date_history;`);
  const changedId = Number(sql(`USE ${DB_NAME}; SELECT DISTINCT academic_intake_id FROM academic_intake_date_history LIMIT 1;`));
  const current = (await p.get('/api/institutes/1/academic-intakes')).data?.data || [];
  const currentChanged = current.find((i) => Number(i.id) === changedId);
  const newest = history[0];
  check('ACA-007', 'Calendar amendment keeps old/new date versions with reason and scope is limited to the affected intake',
    histRes.status === 200 && history.length >= 2 && keys.length === 1 && keys[0] === '2026:BATCH_II' && Number(scopedIntakes) === 1 &&
    history.every((h) => h.previous_admission_end_date !== undefined && h.new_admission_end_date !== undefined && h.change_reason && h.changed_by) &&
    currentChanged?.training_pattern === 'BATCH_II' && String(currentChanged?.dgt_session) === '2026' &&
    newest?.new_admission_end_date === currentChanged?.admission_end_date && newest?.previous_admission_end_date !== newest?.new_admission_end_date,
    `historyRows=${history.length}, keys=${keys.join('|')}, distinctIntakesChanged=${scopedIntakes}, changedIntake=${changedId}, newest=${newest?.previous_admission_end_date}->${newest?.new_admission_end_date}, current=${currentChanged?.admission_end_date}, reason="${String(newest?.change_reason || '').slice(0,40)}"`);

  // ACA-017: make a new 2027 REGULAR intake whose year-1 dates overlap an existing active 2-year Electrician batch on itsu 2.
  const existingSession = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM academic_sessions WHERE session_year=2027;`));
  if (!existingSession) phpCli(['backend/bin/academic-session.php', 'create', '2027', '82027']);
  phpCli(['backend/bin/academic-intake.php', 'create', '2027', 'REGULAR', '2027-08-01', '2027-10-15', '2027-08-17', '2028-05-29', 'QA-OVERLAP-ORDER']);
  const overlapIntakeId = Number(sql(`USE ${DB_NAME}; SELECT ai.id FROM academic_intakes ai JOIN academic_sessions acs ON acs.id=ai.academic_session_id WHERE acs.session_year=2027 AND ai.training_pattern='REGULAR' ORDER BY ai.id DESC LIMIT 1;`));
  phpCli(['backend/bin/academic-intake.php', 'status', String(overlapIntakeId), 'ACTIVE', 'QA occupied-ITSU overlap probe']);
  const existingTwoYear = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM batch_course_years cp JOIN batches b ON b.id=cp.batch_id WHERE b.status='ACTIVE' AND cp.course_year=2;`));
  const beforeBatches = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM batches WHERE academic_intake_id=${overlapIntakeId};`));
  const overlap = await p.post('/api/institutes/1/batches', { itsu_register_id: 2, academic_intake_id: overlapIntakeId, status: 'PLANNED' });
  const afterBatches = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM batches WHERE academic_intake_id=${overlapIntakeId};`));
  check('ACA-017', 'Occupied ITSU is refused for overlapping two-year training, including the planned second course year', overlap.status === 409 && code(overlap) === 'ITSU_OCCUPIED' && existingTwoYear > 0 && beforeBatches === 0 && afterBatches === 0,
    `overlap=${overlap.status}/${code(overlap)}, existingTwoYearCourseYears=${existingTwoYear}, newIntake=${overlapIntakeId}, batchesBefore/After=${beforeBatches}/${afterBatches}`);

  facts.overlapIntakeId = overlapIntakeId;
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Calendar/ITSU probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
