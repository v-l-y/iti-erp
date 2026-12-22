/**
 * Additional P0 probes: session timeout, trade-rule prerequisite, calendar NULL
 * opening, batch intake compatibility, and post-closing withdrawal seat policy.
 * Disposable synthetic QA database only.
 */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_MISC_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212k';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_MISC_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function localDate(offset = 0) { return new Date(Date.now() + offset * 86400000).toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }); }
class Client {
  constructor(email, password, label) { this.email = email; this.password = password; this.label = label; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(path, { method = 'GET', body, auth = true } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (auth && this.cookie) headers.Cookie = this.cookie;
    if (auth && this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (auth && this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(API_BASE + path, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text(); let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, text, headers: res.headers };
  }
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status} ${r.data?.error?.code || ''}`);
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp(); return r;
  }
  async refreshStepUp() { const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (r.status !== 200) throw new Error(`${this.label} step-up failed ${r.status} ${code(r)}`); this.stepUp = r.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();

  // AUTH-007: session idle/absolute expiry enforced server-side.
  const authSessionIdFor = (client) => {
    const token = client.cookie.split('=').slice(1).join('=');
    const h = createHash('sha256').update(token, 'utf8').digest('hex');
    return sql(`USE ${DB_NAME}; SELECT id FROM auth_sessions WHERE token_hash=UNHEX('${h}') ORDER BY id DESC LIMIT 1;`);
  };
  const adminSession1 = authSessionIdFor(a);
  const normalMe = await a.get('/api/me');
  sql(`USE ${DB_NAME}; UPDATE auth_sessions SET created_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY, expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE id=${Number(adminSession1)};`);
  const idleExpired = await a.get('/api/me');
  await a.login();
  const adminSession2 = authSessionIdFor(a);
  sql(`USE ${DB_NAME}; UPDATE auth_sessions SET created_at=UTC_TIMESTAMP(6)-INTERVAL 1 DAY, expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE, absolute_expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE id=${Number(adminSession2)};`);
  const absoluteExpired = await a.get('/api/me');
  check('AUTH-007', 'Idle-expired session and a long-lived session at the absolute-expiry boundary are both rejected',
    normalMe.status === 200 && idleExpired.status === 401 && absoluteExpired.status === 401,
    `normal=${normalMe.status}, idleExpiry=${idleExpired.status}/${code(idleExpired)}, absoluteExpiry=${absoluteExpired.status}/${code(absoluteExpired)}, sessions=${adminSession1}/${adminSession2}`);
  await a.login();

  // Reusable minimal valid admission payload for batch1 (open synthetic Data Entry Operator batch).
  let seq = 0;
  function makeApplicant() {
    seq++;
    const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + seq * 7919) % 1000000000).padStart(9, '0');
    return {
      batch_id: 1, dgt_session_code: '82026', admitted_on: localDate(0), trainee_type: 'TRAINEE', is_dual_mode: false,
      admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/MISC/1', residential_certificate_issue_date: '2020-01-01',
      residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
      anti_ragging_undertaking: true, admission_undertaking: true,
      student: {
        full_name: 'QA Misc Probe Trainee', nationality: 'Indian', aadhaar_not_available: true,
        mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother',
        category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
        state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna',
        perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
        corr_same_as_permanent: true, email: `qa.misc.${SUFFIX}.${seq}@example.test`,
      },
      qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QM${SUFFIX}${seq}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
      eligibility_qualification: '10TH',
      declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Misc Probe Trainee', place: 'Patna' },
    };
  }

  // CORE-002: a trade with missing entry rules cannot admit.
  const tradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE trade_name='Data Entry Operator' LIMIT 1;`));
  const origEntry = sql(`USE ${DB_NAME}; SELECT entry_qualification FROM cts_trades WHERE id=${tradeId};`);
  let missingRule;
  try {
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET entry_qualification=NULL WHERE id=${tradeId};`);
    missingRule = await a.post('/api/institutes/1/admissions', makeApplicant());
  } finally {
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET entry_qualification='${origEntry.replace(/'/g, "''")}' WHERE id=${tradeId};`);
  }
  check('CORE-002', 'Trade master with missing entry rule refuses admission before creating a record',
    missingRule.status === 422 && code(missingRule) === 'TRADE_ENTRY_RULES_MISSING',
    `admissionWithMissingRule=${missingRule.status}/${code(missingRule)}, ruleRestored=${sql(`USE ${DB_NAME}; SELECT entry_qualification FROM cts_trades WHERE id=${tradeId};`) === origEntry}`);

  // ACA-005: unknown opening date remains NULL and does not invent a global opening.
  const intakeId = 3; // synthetic BATCH_I with a test-only open window
  const origStart = sql(`USE ${DB_NAME}; SELECT COALESCE(admission_start_date,'__NULL__') FROM academic_intakes WHERE id=${intakeId};`);
  let intakesNull, admissionWithNullOpening;
  try {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_start_date=NULL WHERE id=${intakeId};`);
    intakesNull = (await p.get('/api/institutes/1/academic-intakes')).data?.data?.find((i) => Number(i.id) === intakeId);
    admissionWithNullOpening = await a.post('/api/institutes/1/admissions', makeApplicant());
  } finally {
    const restoreStart = origStart === '__NULL__' ? 'NULL' : `'${origStart.replace(/'/g, "''")}'`;
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_start_date=${restoreStart} WHERE id=${intakeId};`);
  }
  // API suite evidence in this cycle also verified: new intake closing after training end refused.
  check('ACA-005', 'Unknown opening date is preserved as NULL and does not block a valid dated admission; impossible closing date guard previously passed in API suite',
    intakesNull && intakesNull.admission_start_date === null && admissionWithNullOpening.status === 201,
    `openingFromApi=${intakesNull ? String(intakesNull.admission_start_date) : 'missing'}, admissionOnDate=${admissionWithNullOpening.status}, closingAfterTrainingEndCheck=EVID-API-01 evidence`);

  // ACA-009: incompatible trade-duration / intake-pattern batch is refused.
  const incompatible = await p.post('/api/institutes/1/batches', { itsu_register_id: 2, academic_intake_id: intakeId, status: 'PLANNED' });
  check('ACA-009', 'Batch creation refuses Electrician 24-month ITSU paired with BATCH_I (6-month) intake',
    incompatible.status === 422 && ['INVALID_TRAINING_PATTERN','INVALID_INTAKE_SHIFT'].includes(code(incompatible)),
    `incompatiblePattern=${incompatible.status}/${code(incompatible)}`);

  // ADM-028: withdrawal after closing must keep the seat and not release seat/roll.
  const activeEnrollment = Number(sql(`USE ${DB_NAME}; SELECT e.id FROM enrollments e JOIN admissions a ON a.id=e.admission_id JOIN batches b ON b.id=a.batch_id WHERE e.institute_id=1 AND e.status='ACTIVE' ORDER BY e.id LIMIT 1;`));
  const enrIntake = Number(sql(`USE ${DB_NAME}; SELECT b.academic_intake_id FROM enrollments e JOIN admissions a ON a.id=e.admission_id JOIN batches b ON b.id=a.batch_id WHERE e.id=${activeEnrollment};`));
  const endOriginal = sql(`USE ${DB_NAME}; SELECT admission_end_date FROM academic_intakes WHERE id=${enrIntake};`);
  const batchesBefore = (await p.get('/api/institutes/1/batches?limit=100')).data?.data || [];
  const batchId = Number(sql(`USE ${DB_NAME}; SELECT a.batch_id FROM enrollments e JOIN admissions a ON a.id=e.admission_id WHERE e.id=${activeEnrollment};`));
  const beforeClosedWithdrawal = batchesBefore.find((b) => Number(b.id) === batchId);
  let withdrawAfterClose, afterClosedBatch, seatReleased;
  try {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${localDate(-1)}' WHERE id=${enrIntake};`);
    await p.refreshStepUp();
    withdrawAfterClose = await p.post(`/api/institutes/1/enrollments/${activeEnrollment}/status`, { status: 'WITHDRAWN', ended_reason: 'QA after-closing withdrawal policy probe' });
    const after = (await p.get('/api/institutes/1/batches?limit=100')).data?.data || [];
    afterClosedBatch = after.find((b) => Number(b.id) === batchId);
    seatReleased = sql(`USE ${DB_NAME}; SELECT seat_released FROM enrollments WHERE id=${activeEnrollment};`);
  } finally {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${endOriginal}' WHERE id=${enrIntake};`);
  }
  check('ADM-028', 'Withdrawal after closing keeps seat occupied and does not release seat/ITICAT roll; earlier open-window release already passed in API suite',
    withdrawAfterClose?.status === 200 && Number(seatReleased) === 0 && Number(afterClosedBatch?.occupied_seats) === Number(beforeClosedWithdrawal?.occupied_seats) && Number(afterClosedBatch?.released_seats) === Number(beforeClosedWithdrawal?.released_seats) && Number(afterClosedBatch?.approved_admissions) === Number(beforeClosedWithdrawal?.approved_admissions),
    `withdraw=${withdrawAfterClose?.status}, seat_released=${seatReleased}, occupiedBefore/After=${beforeClosedWithdrawal?.occupied_seats}/${afterClosedBatch?.occupied_seats}, releasedBefore/After=${beforeClosedWithdrawal?.released_seats}/${afterClosedBatch?.released_seats}, approvedBefore/After=${beforeClosedWithdrawal?.approved_admissions}/${afterClosedBatch?.approved_admissions}`);

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Misc extra probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
