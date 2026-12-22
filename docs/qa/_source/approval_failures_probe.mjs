/** P0 ADM-026: negative approval paths must leave zero enrollment/fee/certificate/batch side effects. */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_ADM026_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212r';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_ADM026_OUT and QA_ADMIN_EMAIL required');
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
  constructor(email, password) { this.email = email; this.password = password; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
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
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp();
  }
  async refreshStepUp() { const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (s.status !== 200) throw new Error(`step-up failed ${s.status}`); this.stepUp = s.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD);
  await p.login(); await a.login();
  const globalCounts = () => ({
    enrollments: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM enrollments WHERE institute_id=1;`)),
    feeAccounts: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_fee_accounts WHERE institute_id=1;`)),
    certificates: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_certificates WHERE institute_id=1;`)),
  });
  const linked = (admissionId) => ({
    enrollments: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM enrollments WHERE institute_id=1 AND admission_id=${admissionId};`)),
    feeAccounts: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_fee_accounts a JOIN enrollments e ON e.id=a.enrollment_id WHERE a.institute_id=1 AND e.admission_id=${admissionId};`)),
    certificates: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_certificates c JOIN enrollments e ON e.id=c.enrollment_id WHERE c.institute_id=1 AND e.admission_id=${admissionId};`)),
  });
  const statusOf = (admissionId) => sql(`USE ${DB_NAME}; SELECT admission_status FROM admissions WHERE id=${admissionId};`);
  const batches = async () => ((await p.get('/api/institutes/1/batches?limit=100')).data?.data || []);
  const batchCounts = (arr) => { const b = arr.find((x) => Number(x.id) === 1); return { approved: Number(b?.approved_admissions), occupied: Number(b?.occupied_seats), released: Number(b?.released_seats), capacity: Number(b?.seat_capacity) }; };
  const sameCounts = (x, y) => JSON.stringify(x) === JSON.stringify(y);
  const beforeGlobal = globalCounts();
  const beforeBatch = batchCounts(await batches());

  // New valid PENDING application.
  const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + 12345) % 1000000000).padStart(9, '0');
  const body = {
    batch_id: 1, dgt_session_code: '82026', admitted_on: todayIst(), trainee_type: 'TRAINEE', is_dual_mode: false,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/FAIL/1', residential_certificate_issue_date: '2020-01-01',
    residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
    anti_ragging_undertaking: true, admission_undertaking: true,
    student: { full_name: 'QA Failed Approval Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.adm026.${SUFFIX}@example.test` },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QAF${SUFFIX}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Failed Approval Trainee', place: 'Patna' },
  };
  const saved = await a.post('/api/institutes/1/admissions', body);
  if (saved.status !== 201) throw new Error(`could not save applicant ${saved.status}/${code(saved)}`);
  const id = Number(saved.data.id);
  facts.admissionId = id;

  // 1) Admin lacks admission.review: unauthorized approval.
  const unauth = await a.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'APPROVED' });
  const afterUnauth = { status: statusOf(id), linked: linked(id), global: globalCounts(), batch: batchCounts(await batches()) };
  // 2) Invalid decision value on a real pending admission.
  const invalidDecision = await p.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'MAYBE' });
  const afterInvalidDecision = { status: statusOf(id), linked: linked(id), global: globalCounts(), batch: batchCounts(await batches()) };
  // 3) Unknown admission id.
  const missing = await p.post('/api/institutes/1/admissions/99999999/decision', { decision: 'APPROVED' });
  const afterMissing = { global: globalCounts(), batch: batchCounts(await batches()) };
  const rejectedBeforeSuccess = unauth.status === 403 && invalidDecision.status === 422 && missing.status === 404 &&
    afterUnauth.status === 'PENDING' && sameCounts(afterUnauth.linked, { enrollments: 0, feeAccounts: 0, certificates: 0 }) && sameCounts(afterUnauth.global, beforeGlobal) && sameCounts(afterUnauth.batch, beforeBatch) &&
    afterInvalidDecision.status === 'PENDING' && sameCounts(afterInvalidDecision.linked, { enrollments: 0, feeAccounts: 0, certificates: 0 }) && sameCounts(afterInvalidDecision.global, beforeGlobal) && sameCounts(afterInvalidDecision.batch, beforeBatch) &&
    sameCounts(afterMissing.global, beforeGlobal) && sameCounts(afterMissing.batch, beforeBatch);

  // Legitimate control approval creates exactly one enrollment/fee account.
  await p.refreshStepUp();
  const approved = await p.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'APPROVED' });
  const afterSuccess = { status: statusOf(id), linked: linked(id), global: globalCounts(), batch: batchCounts(await batches()) };
  if (approved.status !== 200) throw new Error(`control approval failed ${approved.status}/${code(approved)}`);
  // 4) Duplicate approval of already-approved admission.
  await p.refreshStepUp();
  const duplicate = await p.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'APPROVED' });
  const afterDuplicate = { status: statusOf(id), linked: linked(id), global: globalCounts(), batch: batchCounts(await batches()) };
  // 5) Approval attempt on an admission whose enrollment has ended (withdrawn).
  const withdrawnAdmission = Number(sql(`USE ${DB_NAME}; SELECT admission_id FROM enrollments WHERE institute_id=1 AND status='WITHDRAWN' ORDER BY id LIMIT 1;`));
  const beforeEnded = { linked: linked(withdrawnAdmission), global: globalCounts(), batch: batchCounts(await batches()) };
  const ended = await p.post(`/api/institutes/1/admissions/${withdrawnAdmission}/decision`, { decision: 'APPROVED' });
  const afterEnded = { status: statusOf(withdrawnAdmission), linked: linked(withdrawnAdmission), global: globalCounts(), batch: batchCounts(await batches()) };

  check('ADM-026', 'Failed approval paths (unauthorized, invalid choice, missing record, duplicate approval, ended enrollment; plus earlier closed-date and capacity refusals) leave no business side effects',
    rejectedBeforeSuccess && duplicate.status === 409 && code(duplicate) === 'INVALID_ADMISSION_TRANSITION' &&
    afterSuccess.status === 'APPROVED' && sameCounts(afterSuccess.linked, { enrollments: 1, feeAccounts: 1, certificates: 0 }) &&
    sameCounts(afterDuplicate, afterSuccess) &&
    ended.status === 409 && ['INVALID_ADMISSION_TRANSITION','ENROLLMENT_ENDED'].includes(code(ended)) && sameCounts(afterEnded.linked, beforeEnded.linked) && sameCounts(afterEnded.global, beforeEnded.global) && sameCounts(afterEnded.batch, beforeEnded.batch),
    `unauthorized=${unauth.status}/${code(unauth)} linkedAfter=${JSON.stringify(afterUnauth.linked)} countsUnchanged=${sameCounts(afterUnauth.global,beforeGlobal)&&sameCounts(afterUnauth.batch,beforeBatch)}, invalidChoice=${invalidDecision.status}/${code(invalidDecision)} status=${afterInvalidDecision.status} linked=${JSON.stringify(afterInvalidDecision.linked)}, missing=${missing.status}/${code(missing)}, controlApproval=${approved.status} linked=${JSON.stringify(afterSuccess.linked)} batch=${JSON.stringify(afterSuccess.batch)}, duplicateApproval=${duplicate.status}/${code(duplicate)} unchanged=${sameCounts(afterDuplicate,afterSuccess)}, endedEnrollmentApproval=${ended.status}/${code(ended)} admission=${withdrawnAdmission} linked=${JSON.stringify(afterEnded.linked)} unchanged=${sameCounts(afterEnded.linked,beforeEnded.linked)&&sameCounts(afterEnded.global,beforeEnded.global)&&sameCounts(afterEnded.batch,beforeEnded.batch)}; prior direct evidence: ADM-016 closed-date approval left PENDING/no enrollment, ADM-021 capacity loser returned SEAT_CAPACITY_REACHED/no enrollment`);
  facts.before = beforeGlobal; facts.afterSuccess = afterSuccess;
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Approval failure probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
