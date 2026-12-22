/** P0 CERT-008: two-year NTC/completion eligibility waits for a passing latest result in both course years. */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_NTC_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212o';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_NTC_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function todayIst() { return new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }); }
class Client {
  constructor(email, password) { this.email = email; this.password = password; this.cookie = ''; this.csrf = ''; this.stepUp = ''; }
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
    const r = await this.req('/api/auth/login', { method: 'POST', body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`login failed ${r.status}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp();
  }
  async refreshStepUp() {
    const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    if (s.status !== 200) throw new Error(`step-up failed ${s.status}`);
    this.stepUp = s.data?.step_up_token || '';
  }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
function subject(name, marks) { return { subject_name: name, maximum_marks: 100, marks_obtained: marks, result_status: 'PASS' }; }
const pass4 = () => [subject('Trade Practical', 70), subject('Formative Assessment', 65), subject('Trade Theory', 45), subject('Employability Skills', 40)];
function attemptBody(year, examDate, declared) {
  return { course_year: year, exam_date: examDate, result_declared_on: declared, result_status: 'PASS', attendance_percentage: 85, subjects: pass4() };
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD);
  await p.login(); await a.login();
  // Seeded active SIDH-verified finished trainee from TEST-FINISHED-2025-I.
  const e = sql(`USE ${DB_NAME}; SELECT e.id,e.admission_id,a.batch_id,u.cts_trade_id,t.duration_months FROM enrollments e JOIN admissions a ON a.id=e.admission_id JOIN batches b ON b.id=a.batch_id JOIN itsu_register g ON g.id=b.itsu_register_id JOIN trade_units u ON u.id=g.trade_unit_id JOIN cts_trades t ON t.id=u.cts_trade_id WHERE e.status='ACTIVE' AND a.portal_status='SIDH_VERIFIED' AND b.batch_code='TEST-FINISHED-2025-I' ORDER BY e.id DESC LIMIT 1;`).split('\t');
  const enrollmentId = Number(e[0]), batchId = Number(e[2]), tradeId = Number(e[3]), originalDuration = Number(e[4]);
  if (!enrollmentId || originalDuration > 12) throw new Error(`Need seeded mock two-year fixture basis: ${e.join(',')}`);
  facts.enrollmentId = enrollmentId;
  facts.tradeId = tradeId;
  facts.originalDurationMonths = originalDuration;
  const certNumber = `QANTC-${SUFFIX}`.toUpperCase();
  const issuedOn = todayIst();
  let year1 = null, completion1 = null, issueActive1 = null, year2 = null, issueActive2 = null, complete2 = null, issueFinal = null;
  try {
    // Disposable simulation of a two-year cohort using the seeded 6-month fixture trade/enrollment.
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET duration_months=24 WHERE id=${tradeId};`);
    const year2Plans = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM batch_course_years WHERE batch_id=${batchId} AND course_year=2;`));
    if (!year2Plans) sql(`USE ${DB_NAME}; INSERT INTO batch_course_years (institute_id,batch_id,course_year,academic_intake_id,planning_status,training_start_date,expected_end_date) VALUES (1,${batchId},2,2,'CONFIRMED','2026-02-01','2026-11-30');`);

    year1 = await a.post(`/api/institutes/1/enrollments/${enrollmentId}/exams`, attemptBody(1, '2026-03-01', '2026-04-01'));
    if (year1.status !== 201) throw new Error(`Year1 PASS setup failed ${year1.status}/${code(year1)}`);
    await p.refreshStepUp();
    completion1 = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/status`, { status: 'COMPLETED', ended_reason: 'QA two-year NTC attempt after first year only' });
    const statusAfter1 = sql(`USE ${DB_NAME}; SELECT status FROM enrollments WHERE id=${enrollmentId};`);
    const certCountAfter1 = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_certificates WHERE enrollment_id=${enrollmentId};`));
    fact_snapshot('afterYear1', { statusAfter1, certCountAfter1, completion1: `${completion1.status}/${code(completion1)}` });
    await p.refreshStepUp();
    issueActive1 = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/certificate/issue`, { certificate_number: certNumber, issued_on: issuedOn, remarks: 'QA two-year NTC attempted after year 1 only' });

    year2 = await a.post(`/api/institutes/1/enrollments/${enrollmentId}/exams`, attemptBody(2, '2026-12-01', '2026-12-10'));
    if (year2.status !== 201) throw new Error(`Year2 PASS setup failed ${year2.status}/${code(year2)}`);
    await p.refreshStepUp();
    issueActive2 = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/certificate/issue`, { certificate_number: certNumber, issued_on: issuedOn, remarks: 'QA two-year NTC attempted before completion' });
    await p.refreshStepUp();
    complete2 = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/status`, { status: 'COMPLETED', ended_reason: 'QA two-year NTC both years passed' });
    const statusAfter2 = sql(`USE ${DB_NAME}; SELECT status FROM enrollments WHERE id=${enrollmentId};`);
    const certPending = sql(`USE ${DB_NAME}; SELECT issue_status FROM student_certificates WHERE enrollment_id=${enrollmentId} ORDER BY id DESC LIMIT 1;`);
    await p.refreshStepUp();
    issueFinal = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/certificate/issue`, { certificate_number: certNumber, issued_on: issuedOn, remarks: 'QA two-year NTC after both years passed' });
    const certFinal = sql(`USE ${DB_NAME}; SELECT issue_status,certificate_number FROM student_certificates WHERE enrollment_id=${enrollmentId} ORDER BY id DESC LIMIT 1;`);
    const latestYears = sql(`USE ${DB_NAME}; SELECT course_year,result_status FROM student_exam_attempts WHERE enrollment_id=${enrollmentId} ORDER BY course_year,attempt_number;`).replace(/\t/g,':').replace(/\n/g,', ');
    check('CERT-008', 'Two-year completion/NTC waits for passing results in both course years; year-1-only blocked, both years completes and issues',
      year1.status === 201 && completion1.status === 409 && code(completion1) === 'COURSE_RESULTS_INCOMPLETE' && statusAfter1 === 'ACTIVE' && certCountAfter1 === 0 &&
      issueActive1.status === 409 && code(issueActive1) === 'ENROLLMENT_NOT_COMPLETED' &&
      year2.status === 201 && complete2.status === 200 && statusAfter2 === 'COMPLETED' && certPending === 'NOT_ISSUED' &&
      issueActive2.status === 409 && code(issueActive2) === 'ENROLLMENT_NOT_COMPLETED' &&
      issueFinal.status === 201 && issueFinal.data?.issue_status === 'ISSUED' && certFinal === `ISSUED\t${certNumber}`,
      `year1=${year1.status}, completeAfterYear1=${completion1.status}/${code(completion1)}, statusAfter1=${statusAfter1}, certRows=${certCountAfter1}, issueActive1=${issueActive1.status}/${code(issueActive1)}, year2=${year2.status}, issueActive2=${issueActive2.status}/${code(issueActive2)}, completeBoth=${complete2.status}, statusAfterBoth=${statusAfter2}, certPending=${certPending}, issueFinal=${issueFinal.status}/${issueFinal.data?.issue_status}, certFinal=${certFinal.replace(/\t/g,'/')}, years=${latestYears}`);
  } finally {
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET duration_months=${originalDuration} WHERE id=${tradeId};`);
  }

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`NTC two-year probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
function fact_snapshot(name, value) { facts[name] = value; }
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
