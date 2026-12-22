/** P0 FEE-007: missing structure defers opening; later recovery uses the rate in force on the original admission date. */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_RECOVERY_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212p';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_RECOVERY_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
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
  const heads = ((await p.get('/api/institutes/1/fee-heads')).data?.data || []).filter((h) => h.status === 'ACTIVE').slice(0, 2);
  if (heads.length < 2) throw new Error('Need two active fee heads');
  const shifts = (await p.get('/api/master/shifts?institute_id=1')).data?.data || [];
  const shift = shifts.find((s) => s.status === 'ACTIVE' && Number(s.shift_number) === 1);
  if (!shift) throw new Error('Shift 1 missing');
  const intake = ((await p.get('/api/institutes/1/academic-intakes')).data?.data || []).find((i) => i.training_pattern === 'BATCH_I' && i.status === 'ACTIVE');
  if (!intake) throw new Error('Open BATCH_I intake missing');
  // Synthetic 6-month trade with entry rules but deliberately no fee structure.
  const dgtCode = `DGT/QR-${SUFFIX}`;
  const tradeCode = `QR${SUFFIX}`.toUpperCase();
  sql(`USE ${DB_NAME}; INSERT INTO cts_trades (trade_name,dgt_trade_code,trade_code,duration_months,unit_strength,entry_qualification,entry_subjects,minimum_age_years,maximum_age_years,entry_qualification_level,entry_subject_rule,status) VALUES ('QA Fee Recovery Trade','${dgtCode}','${tradeCode}',6,5,'Passed 10th class',NULL,14,NULL,'10TH','ANY','ACTIVE');`);
  const tradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE dgt_trade_code='${dgtCode}';`));
  const unit = await p.post('/api/institutes/1/trade-units', { cts_trade_id: tradeId, unit_number: 1, affiliation_order_number: 'QA-RECOVERY-AFF' });
  if (unit.status !== 201) throw new Error(`unit create ${unit.status}/${code(unit)}`);
  const unitId = Number(unit.data.id);
  const aff = await p.post(`/api/institutes/1/trade-units/${unitId}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'QA-RECOVERY-AFF', reason: 'QA fee recovery fixture affiliation' });
  if (aff.status !== 200) throw new Error(`unit affiliation ${aff.status}/${code(aff)}`);
  const itsu = await p.post('/api/institutes/1/itsu', { trade_unit_id: unitId, shift_id: shift.id, is_dst_affiliated: false });
  if (itsu.status !== 201) throw new Error(`itsu create ${itsu.status}/${code(itsu)}`);
  const batch = await p.post('/api/institutes/1/batches', { itsu_register_id: Number(itsu.data.id), academic_intake_id: Number(intake.id), status: 'PLANNED' });
  if (batch.status !== 201) throw new Error(`batch create ${batch.status}/${code(batch)}`);
  await p.refreshStepUp();
  const activated = await p.post(`/api/institutes/1/batches/${Number(batch.data.id)}/status`, { status: 'ACTIVE' });
  if (activated.status !== 200) throw new Error(`batch activate ${activated.status}/${code(activated)}`);
  const admittedOn = '2026-12-10';
  const seq = 1;
  const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + seq * 7919) % 1000000000).padStart(9, '0');
  const body = {
    batch_id: Number(batch.data.id), dgt_session_code: '82026', admitted_on: admittedOn, trainee_type: 'TRAINEE', is_dual_mode: false,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/REC/1', residential_certificate_issue_date: '2020-01-01',
    residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
    anti_ragging_undertaking: true, admission_undertaking: true,
    student: { full_name: 'QA Recovery Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.recovery.${SUFFIX}@example.test` },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QR${SUFFIX}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Recovery Trainee', place: 'Patna' },
  };
  const saved = await a.post('/api/institutes/1/admissions', body);
  if (saved.status !== 201) throw new Error(`admission save ${saved.status}/${code(saved)}`);
  await p.refreshStepUp();
  const approved = await p.post(`/api/institutes/1/admissions/${saved.data.id}/decision`, { decision: 'APPROVED' });
  if (approved.status !== 200) throw new Error(`admission approve ${approved.status}/${code(approved)}`);
  const enrollmentId = Number(approved.data?.fee_account?.enrollment_id || 0);
  const feeAccountStatusAtApproval = approved.data?.fee_account?.status;
  const accountCountAfterApproval = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id=${enrollmentId};`));
  const enrollmentStatus = sql(`USE ${DB_NAME}; SELECT status FROM enrollments WHERE id=${enrollmentId};`);

  // Two structures exist at recovery time. Only A was effective on the original admission date (Dec 10);
  // B is later/current and must not re-price that admission.
  const mk = (label, from, amount) => a.post('/api/institutes/1/fee-structures', { cts_trade_id: tradeId, structure_code: `QR-${label}-${SUFFIX}`.slice(0,50), structure_name: `QA Recovery ${label} ${SUFFIX}`, effective_from: from, items: heads.map((h) => ({ fee_head_id: h.id, amount })) });
  const oldStructure = await mk('OLD', '2026-12-01', '1000.00');
  const newStructure = await mk('NEW', '2026-12-20', '1500.00');
  if (oldStructure.status !== 201 || newStructure.status !== 201) throw new Error(`structures ${oldStructure.status}/${newStructure.status}`);
  await p.refreshStepUp();
  const actOld = await p.post(`/api/institutes/1/fee-structures/${oldStructure.data.id}/activate`, {});
  await p.refreshStepUp();
  const actNew = await p.post(`/api/institutes/1/fee-structures/${newStructure.data.id}/activate`, {});
  if (actOld.status !== 200 || actNew.status !== 200) throw new Error(`activate structures ${actOld.status}/${code(actOld)} ${actNew.status}/${code(actNew)}`);
  await p.refreshStepUp();
  const recovery = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/fee-account`, {});
  let recovered = null, recoveredCharges = [], repeat = null;
  if (recovery.status === 201) {
    recovered = (await p.get(`/api/institutes/1/fee-accounts/${Number(recovery.data.id)}`)).data?.data;
    recoveredCharges = recovered?.charges || [];
    await p.refreshStepUp();
    repeat = await p.post(`/api/institutes/1/enrollments/${enrollmentId}/fee-account`, {});
  }
  const accountCountAfterRecovery = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id=${enrollmentId};`));
  const amountList = recoveredCharges.map((c) => c.amount);
  check('FEE-007', 'Missing fee structure defers account opening; later recovery selects original admission-date structure/rate, not newer current rate',
    saved.status === 201 && approved.status === 200 && feeAccountStatusAtApproval === 'PENDING_STRUCTURE' && enrollmentId > 0 && enrollmentStatus === 'PROVISIONAL' && accountCountAfterApproval === 0 &&
    actOld.status === 200 && actNew.status === 200 && recovery.status === 201 && accountCountAfterRecovery === 1 && recovered &&
    Number(recovered?.account?.fee_structure_id) === Number(oldStructure.data.id) &&
    recoveredCharges.length === 2 && amountList.every((v) => v === '1000.00') &&
    recovered?.account?.balance === '2000.00' && repeat?.status === 409 && code(repeat) === 'FEE_ACCOUNT_EXISTS',
    `approvalFeeStatus=${feeAccountStatusAtApproval}, enrollmentStatus=${enrollmentStatus}, accountCountBefore/After=${accountCountAfterApproval}/${accountCountAfterRecovery}, oldStructure=${oldStructure.data.id} (from 2026-12-01 @1000), newCurrent=${newStructure.data.id} (from 2026-12-20 @1500), recovery=${recovery.status}/${code(recovery)}, account=${recovery.data?.id}, pinnedStructure=${recovered?.account?.fee_structure_id}, charges=${JSON.stringify(amountList)}, balance=${recovered?.account?.balance}, repeat=${repeat?.status}/${code(repeat || {})}`);

  facts.tradeId = tradeId; facts.batchId = Number(batch.data.id); facts.enrollmentId = enrollmentId; facts.oldStructureId = Number(oldStructure.data.id); facts.newStructureId = Number(newStructure.data.id); facts.feeAccountId = Number(recovery.data?.id || 0);
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Fee recovery probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
