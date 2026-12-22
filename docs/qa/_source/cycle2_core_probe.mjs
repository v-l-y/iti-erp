/**
 * Cycle 2 QA probe — Auth policy + Core masters/units/ITSU/profile group.
 * Cases: AUTH-009, AUTH-012, CORE-001, 003, 004, 006, 007, 008, 009, 011, 013, 014, 015, 016.
 *
 * Runs against the isolated clone iti_erp_test_qa2212zcore (APIs 8131 + 18331, helper 8191).
 * Run with: powershell -File docs/qa/_source/cycle2_core_run.ps1
 *
 * Node sandbox blocks child_process, so DB assertions + trusted CLIs go through the QA-only helper
 * docs/qa/_source/cycle2_core_helper.php.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../../..');
const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8131';
const API_BASE2 = process.env.QA_API_BASE2 || 'http://127.0.0.1:18331';
const HELPER = process.env.QA_HELPER_URL || 'http://127.0.0.1:8191/';
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212zcore';
const OUT = process.env.QA_OUT ? path.resolve(ROOT, process.env.QA_OUT) : path.join(ROOT, 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_core_run1.json');
const ORIGIN = 'http://127.0.0.1:5173';
const PRINCIPAL = { email: 'qa.principal@example.test', password: 'QaPrincipal#2026x' };
const ADMIN = { email: 'admin_9948f3b0@test.local', password: 'AdminPass456!' };
const INST = '/api/institutes/1';
const RUN = Date.now().toString(36).slice(-5);
const s = (label) => `qa-c2-${label}-${RUN}`;
if (!/^iti_erp_test_qa[a-z0-9]+$/i.test(DB_NAME)) throw new Error(`Refusing non-QA database ${DB_NAME}`);

const checks = [];
const facts = {};
function check(caseId, name, pass, detail = '') {
  checks.push({ caseId, name, pass: Boolean(pass), detail: String(detail).slice(0, 1800) });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${String(detail).slice(0, 420)}`);
  return Boolean(pass);
}
const errCode = (r) => r?.data?.error?.code || `HTTP_${r?.status}`;
const brief = (r) => `${r?.status}/${errCode(r)}`;

// ---------- QA helper ----------
async function helper(payload) {
  const res = await fetch(HELPER, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
  const text = await res.text();
  let data; try { data = JSON.parse(text); } catch { throw new Error(`Helper non-JSON (${res.status}): ${text.slice(0, 200)}`); }
  if (!res.ok || data.ok === false) throw new Error(`Helper error (${res.status}): ${data.error || text.slice(0, 300)}`);
  return data;
}
async function rows(sql, params = []) { return (await helper({ action: 'db', sql, params, mode: 'rows' })).rows || []; }
async function scalar(sql, params = []) {
  const r = await rows(sql, params);
  if (!r.length) return null;
  const v = Object.values(r[0])[0];
  return v === null || v === undefined ? null : String(v);
}
async function cli(script, args = []) {
  const r = await helper({ action: 'exec', script, args });
  return { exit: r.exit, stdout: String(r.stdout || '').trim(), stderr: String(r.stderr || '').trim() };
}

// ---------- API client ----------
class Client {
  constructor(label, base = API_BASE) { this.label = label; this.base = base; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(p, { method = 'GET', body, base = this.base } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN };
    if (body !== undefined) headers['Content-Type'] = 'application/json';
    if (this.cookie) headers.Cookie = this.cookie;
    if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(base + p, { method, headers, body: body === undefined ? undefined : JSON.stringify(body) });
    const text = await res.text();
    let data = null; try { data = text ? JSON.parse(text) : null; } catch { data = null; }
    return { status: res.status, data, text, headers: res.headers };
  }
  async login(creds) {
    const r = await this.req('/api/auth/login', { method: 'POST', body: { identifier: creds.email, password: creds.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed: ${r.status} ${r.text.slice(0, 200)}`);
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp(creds.password);
    this.user = (await this.req('/api/me')).data?.user || this.user;
    return this;
  }
  async refreshStepUp(password) {
    const body = password ? { password } : {};
    const r = await this.req('/api/auth/step-up', { method: 'POST', body });
    this.stepUp = r.data?.step_up_token || '';
    return r;
  }
  get(p, base) { return this.req(p, { base }); }
  post(p, body, base) { return this.req(p, { method: 'POST', body, base }); }
  del(p, base) { return this.req(p, { method: 'DELETE', base }); }
}

async function auditCount(code) {
  return Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = ?", [code]));
}

function buildAdmission(overrides = {}, studentOverrides = {}) {
  const mobile = `9${String(Date.now() + checks.length * 7919).slice(-9)}`;
  return {
    batch_id: 1, dgt_session_code: '82026', admitted_on: new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date()), trainee_type: 'TRAINEE',
    is_dual_mode: false, admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/TEST/1',
    medical_fitness_certified: true, anti_ragging_undertaking: true, admission_undertaking: true,
    student: {
      full_name: 'QA Core Probe Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile,
      gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'Father Name', mother_name: 'Mother Name',
      category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
      state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 Test St', perm_village_city: 'Patna',
      perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
      corr_same_as_permanent: true, email: `${s('adm')}${checks.length}@test.local`, ...studentOverrides,
    },
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB', institution_name: 'Test School',
      roll_number: `QAC${RUN}${checks.length}`.toUpperCase(), passing_year: 2022, total_marks: 500, obtained_marks: 300,
      mathematics_passed: true, science_passed: true,
    }],
    eligibility_qualification: '10TH',
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Core Probe Trainee', place: 'Patna' },
    ...overrides,
  };
}

async function main() {
  const h = await (await fetch(`${API_BASE}/api/health`)).json();
  if (h.test_database !== DB_NAME) throw new Error(`API uses ${h.test_database}, expected ${DB_NAME}`);
  const hp = await helper({ action: 'ping' });
  if (hp.database !== DB_NAME) throw new Error(`Helper uses ${hp.database}, expected ${DB_NAME}`);
  facts.database = DB_NAME;
  const b0 = (await rows(`SELECT
      (SELECT COUNT(*) FROM trade_units) AS units, (SELECT COUNT(*) FROM itsu_register) AS itsu,
      (SELECT COUNT(*) FROM batches) AS batches, (SELECT COUNT(*) FROM admissions) AS admissions,
      (SELECT COUNT(*) FROM student_fee_accounts) AS accounts, (SELECT COUNT(*) FROM cts_trades) AS trades,
      (SELECT COUNT(*) FROM shifts) AS shifts, (SELECT COUNT(*) FROM institutes) AS institutes`))[0];
  facts.baseline = b0;
  if (Number(b0.trades) !== 3 || Number(b0.shifts) !== 3 || Number(b0.institutes) !== 1) throw new Error('Probe needs a fresh baseline clone; got ' + JSON.stringify(b0));

  const P = await new Client('Principal', API_BASE).login(PRINCIPAL);
  const P2 = await new Client('Principal#2', API_BASE2).login(PRINCIPAL);
  const A = await new Client('Admin', API_BASE).login(ADMIN);
  facts.ids = { principal: P.user?.id, admin: A.user?.id, adminMembership: Number(await scalar("SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE r.code='ADMINISTRATOR' AND m.status='ACTIVE' LIMIT 1")) };

  const newUnit = async (tradeId, unitNumber) => {
    const r = await P.post(`${INST}/trade-units`, { cts_trade_id: tradeId, unit_number: unitNumber });
    if (r.status !== 201) throw new Error(`could not create trade unit trade ${tradeId} unit ${unitNumber}: ${brief(r)} ${r.text.slice(0, 160)}`);
    return Number(r.data.id);
  };
  const affiliate = (unitId, order, reason = 'QA C2 affiliation') => P.post(`${INST}/trade-units/${unitId}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: order, reason });
  const newItsu = async (unitId, shiftId, dst = false) => {
    const r = await P.post(`${INST}/itsu`, { trade_unit_id: unitId, shift_id: shiftId, is_dst_affiliated: dst });
    if (r.status !== 201) throw new Error(`could not create ITSU unit ${unitId} shift ${shiftId}: ${brief(r)} ${r.text.slice(0, 160)}`);
    return Number(r.data.id);
  };

  // =====================================================================
  // CORE-001 — shared CTS trades and shifts: trusted CLI creates, HTTP read-only
  // =====================================================================
  try {
    const tradeName = `QA C2 Trade ${RUN}`;
    const cTrade = await cli('backend/bin/global-master.php', ['trade', 'create', tradeName, `QA/${RUN}`, '12', '18', `QAT${RUN}`.toUpperCase()]);
    const cShift = await cli('backend/bin/global-master.php', ['shift', 'create', '9', `QA C2 Shift ${RUN}`]);
    const tId = Number(await scalar('SELECT id FROM cts_trades WHERE trade_name = ?', [tradeName]));
    const shId = Number(await scalar('SELECT id FROM shifts WHERE shift_number = 9 AND shift_name = ?', [`QA C2 Shift ${RUN}`]));
    facts.core001 = { tId, shId };
    const listT = await cli('backend/bin/global-master.php', ['trade', 'list']);
    const listS = await cli('backend/bin/global-master.php', ['shift', 'list']);
    const apiT = await P.get('/api/master/cts-trades?institute_id=1&include_inactive=1');
    const apiS = await P.get('/api/master/shifts?institute_id=1&include_inactive=1');
    const tRow = (apiT.data?.data || []).find((x) => Number(x.id) === tId);
    const sRow = (apiS.data?.data || []).find((x) => Number(x.id) === shId);
    const writes = [];
    for (const method of ['POST', 'PUT', 'PATCH', 'DELETE']) {
      writes.push(await P.req('/api/master/cts-trades?institute_id=1', { method, body: method === 'DELETE' ? undefined : { trade_name: 'HACK', dgt_trade_code: 'X', duration_months: 6, unit_strength: 1 } }));
      writes.push(await P.req('/api/master/shifts?institute_id=1', { method, body: method === 'DELETE' ? undefined : { shift_number: 9, shift_name: 'HACK' } }));
    }
    const del = await cli('backend/bin/global-master.php', ['trade', 'delete', String(tId)]);
    const still = await scalar('SELECT COUNT(*) FROM cts_trades WHERE id = ? AND trade_name = ?', [tId, tradeName]);
    check('CORE-001', 'Trusted CLI creates and lists a verified trade and shift; the institute API reads them back read-only', cTrade.exit === 0 && cShift.exit === 0 && tId > 0 && shId > 0 && listT.exit === 0 && listS.exit === 0 && listT.stdout.includes(tradeName) && listS.stdout.includes(`QA C2 Shift ${RUN}`) && apiT.status === 200 && apiS.status === 200 && tRow?.trade_name === tradeName && tRow?.duration_months === 12 && tRow?.unit_strength === 18 && sRow?.shift_name === `QA C2 Shift ${RUN}`,
      `tradeCLI=${cTrade.stdout || cTrade.stderr}, shiftCLI=${cShift.stdout || cShift.stderr}, apiTrade=${brief(apiT)} ${JSON.stringify(tRow && { id: tRow.id, name: tRow.trade_name, d: tRow.duration_months, s: tRow.unit_strength })}, apiShift=${brief(apiS)} ${JSON.stringify(sRow && { id: sRow.id, n: sRow.shift_name })}`);
    check('CORE-001', 'No HTTP write exists for global masters, the CLI has no delete action and the created trade is unchanged', writes.every((r) => r.status === 405 && errCode(r) === 'METHOD_NOT_ALLOWED') && del.exit !== 0 && Number(still) === 1 && (await scalar('SELECT COUNT(*) FROM cts_trades WHERE trade_name = ?', ['HACK'])) === '0',
      `writes=${[...new Set(writes.map(brief))].join(',')} n=${writes.length}; deleteCLI exit=${del.exit} err="${del.stderr.slice(0, 80)}"; tradeStill=${still}`);
  } catch (e) { check('CORE-001', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-004 — trade unit number unique within institute/trade, not globally
  // =====================================================================
  try {
    const uA = await P.post(`${INST}/trade-units`, { cts_trade_id: 3, unit_number: 5 });
    const dup = await P.post(`${INST}/trade-units`, { cts_trade_id: 3, unit_number: 5 });
    const uOtherTrade = await P.post(`${INST}/trade-units`, { cts_trade_id: 2, unit_number: 5 });
    const blank = await P.post(`${INST}/trade-units`, { cts_trade_id: 3, unit_number: '' });
    const big = await P.post(`${INST}/trade-units`, { cts_trade_id: 3, unit_number: 41 });
    const alpha = await P.post(`${INST}/trade-units`, { cts_trade_id: 3, unit_number: 'abc' });
    const keyCols = (await rows("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trade_units' AND INDEX_NAME='uq_trade_unit' ORDER BY SEQ_IN_INDEX")).map((r) => r.COLUMN_NAME);
    // DB-level scope: a second institute can hold the same trade-unit number (institute 2 fixture, isolated QA DB only)
    await helper({ action: 'db', sql: "INSERT INTO institutes (id, official_name, mis_code, address_line, village_city, district, pin_code, status) VALUES (2, 'QA Second Institute', 'QASECOND01', 'QA Road', 'QA City', 'QA District', '800001', 'ACTIVE')", mode: 'exec' }).catch(() => {});
    const ins2 = await helper({ action: 'db', sql: 'INSERT INTO trade_units (institute_id, cts_trade_id, unit_number, affiliation_status, status) VALUES (2, 3, 5, \'PENDING\', \'ACTIVE\')', mode: 'exec' }).then(() => true).catch((e) => String(e.message));
    const c2 = Number(await scalar('SELECT COUNT(*) FROM trade_units WHERE institute_id=2 AND cts_trade_id=3 AND unit_number=5'));
    check('CORE-004', 'Unit number is unique per institute and trade: duplicate in the same institute/trade is refused TRADE_UNIT_EXISTS; the same number is accepted for another trade and for another institute', uA.status === 201 && dup.status === 409 && errCode(dup) === 'TRADE_UNIT_EXISTS' && uOtherTrade.status === 201 && ins2 === true && c2 === 1 && keyCols.join(',') === 'institute_id,cts_trade_id,unit_number',
      `create=${brief(uA)} id=${uA.data?.id}, duplicate=${brief(dup)}, otherTradeSameNumber=${brief(uOtherTrade)}, uniqueKey=(${keyCols.join(',')}), secondInstituteRows=${c2}`);
    check('CORE-004', 'Blank, non-numeric and out-of-range unit numbers are refused VALIDATION_FAILED and create no row', [blank, big, alpha].every((r) => r.status === 422 && errCode(r) === 'VALIDATION_FAILED') && Number(await scalar('SELECT COUNT(*) FROM trade_units WHERE institute_id=1 AND unit_number IN (41,5) AND cts_trade_id=3')) === 1,
      `blank=${brief(blank)}, 41=${brief(big)}, abc=${brief(alpha)}, rows(trade3,unit5,institute1)=${await scalar('SELECT COUNT(*) FROM trade_units WHERE institute_id=1 AND cts_trade_id=3 AND unit_number=5')}`);
  } catch (e) { check('CORE-004', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-003 — inactive trade/shift blocks new mapping/batch; history readable
  // =====================================================================
  try {
    const t3Before = Number(await scalar('SELECT COUNT(*) FROM batches'));
    const inactTrade = await cli('backend/bin/global-master.php', ['trade', 'status', '3', 'INACTIVE']);
    const mapWhileInactive = await P.post(`${INST}/itsu`, { trade_unit_id: 1, shift_id: 2, is_dst_affiliated: false });
    const batchWhileInactive = await P.post(`${INST}/batches`, { itsu_register_id: 1, academic_intake_id: 3 });
    const histBatches = await P.get(`${INST}/batches`);
    const histUnits = await P.get(`${INST}/trade-units`);
    const histItsu = await P.get(`${INST}/itsu`);
    const reactTrade = await cli('backend/bin/global-master.php', ['trade', 'status', '3', 'ACTIVE']);
    const mapAfterReact = await P.post(`${INST}/itsu`, { trade_unit_id: 1, shift_id: 2, is_dst_affiliated: false });
    const inactShift = await cli('backend/bin/global-master.php', ['shift', 'status', '2', 'INACTIVE']);
    const mapInactShift = await P.post(`${INST}/itsu`, { trade_unit_id: 3, shift_id: 2, is_dst_affiliated: false });
    const reactShift = await cli('backend/bin/global-master.php', ['shift', 'status', '2', 'ACTIVE']);
    const mapOtherShift = await P.post(`${INST}/itsu`, { trade_unit_id: 3, shift_id: 2, is_dst_affiliated: false });
    const tradeStill = Number(await scalar('SELECT COUNT(*) FROM cts_trades WHERE id=3'));
    const shiftStill = Number(await scalar('SELECT COUNT(*) FROM shifts WHERE id=2'));
    const batchesStill = Number(await scalar('SELECT COUNT(*) FROM batches'));
    check('CORE-003', 'Inactive trade blocks a new ITSU mapping and a new batch (ITSU_NOT_ELIGIBLE) while existing batches, units and ITSUs stay readable and nothing is deleted', inactTrade.exit === 0 && mapWhileInactive.status === 422 && errCode(mapWhileInactive) === 'TRADE_UNIT_NOT_ELIGIBLE' && batchWhileInactive.status === 422 && errCode(batchWhileInactive) === 'ITSU_NOT_ELIGIBLE' && histBatches.status === 200 && (histBatches.data?.data || []).some((b) => Number(b.id) === 1) && histUnits.status === 200 && (histUnits.data?.data || []).some((u) => Number(u.id) === 1 && u.status === 'ACTIVE') && histItsu.status === 200 && tradeStill === 1 && Number(batchesStill) === t3Before,
      `trade INACTIVE exit=${inactTrade.exit}; new itsu=${brief(mapWhileInactive)}; new batch=${brief(batchWhileInactive)}; reads=${brief(histBatches)}/${(histBatches.data?.data || []).length}, ${brief(histUnits)}/${(histUnits.data?.data || []).length}, ${brief(histItsu)}/${(histItsu.data?.data || []).length}; batches ${t3Before}->${batchesStill}; tradeRows=${tradeStill}`);
    check('CORE-003', 'Reactivation restores eligibility; an inactive shift blocks a new mapping SHIFT_NOT_FOUND and reactivation lets it succeed, with no delete of the shift', reactTrade.exit === 0 && mapAfterReact.status === 201 && inactShift.exit === 0 && mapInactShift.status === 422 && errCode(mapInactShift) === 'SHIFT_NOT_FOUND' && reactShift.exit === 0 && mapOtherShift.status === 201 && shiftStill === 1,
      `reactivateTrade=${brief(mapAfterReact)}; shift INACTIVE -> ${brief(mapInactShift)}; reactivate -> ${brief(mapOtherShift)}; shiftRows=${shiftStill}`);
  } catch (e) { check('CORE-003', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-006 — affiliation transitions need reason, keep history, block dependents
  // =====================================================================
  try {
    const unit = 1;
    const histBefore = Number(await scalar('SELECT COUNT(*) FROM trade_unit_affiliation_history WHERE trade_unit_id = ?', [unit]));
    const auditBefore = await auditCount('TRADE_UNIT_AFFILIATION_SUSPENDED');
    const admBefore = Number(await scalar('SELECT COUNT(*) FROM admissions'));
    const suspend = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'SUSPENDED', affiliation_order_number: 'AFF-ORDER-001', reason: 'QA C2 suspension' });
    const histAfter = await rows('SELECT h.previous_status, h.new_status, h.previous_order_number, h.new_order_number, h.reason, h.changed_at, u.username FROM trade_unit_affiliation_history h JOIN users u ON u.id=h.changed_by WHERE h.trade_unit_id=? ORDER BY h.id DESC LIMIT 1', [unit]);
    const hrow = histAfter[0] || {};
    const histAfterSuspend = Number(await scalar('SELECT COUNT(*) FROM trade_unit_affiliation_history WHERE trade_unit_id = ?', [unit]));
    const mapSusp = await P.post(`${INST}/itsu`, { trade_unit_id: unit, shift_id: 3, is_dst_affiliated: false });
    const batchSusp = await P.post(`${INST}/batches`, { itsu_register_id: 1, academic_intake_id: 3 });
    const admSusp = await P.post(`${INST}/admissions`, buildAdmission());
    const admRows = Number(await scalar('SELECT COUNT(*) FROM admissions'));
    const restoreAff = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'AFF-ORDER-002', reason: 'QA C2 restore with new order' });
    const unchanged = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'AFF-ORDER-002', reason: 'QA C2 unchanged request' });
    const noReason = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'SUSPENDED', affiliation_order_number: 'AFF-ORDER-002', reason: '   ' });
    const deaff = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'DEAFFILIATED', affiliation_order_number: 'AFF-ORDER-002', reason: 'QA C2 deaffiliation' });
    const mapDeaff = await P.post(`${INST}/itsu`, { trade_unit_id: unit, shift_id: 3, is_dst_affiliated: false });
    const batchDeaff = await P.post(`${INST}/batches`, { itsu_register_id: 1, academic_intake_id: 3 });
    const histRead = await P.get(`${INST}/trade-units/${unit}/affiliation-history`);
    const histRows = (histRead.data?.data || []);
    const finalRestore = await P.post(`${INST}/trade-units/${unit}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'AFF-ORDER-001', reason: 'QA C2 restore original affiliation' });
    const auditAfter = await auditCount('TRADE_UNIT_AFFILIATION_SUSPENDED');
    check('CORE-006', 'Affiliation change requires a reason and appends old/new status, order, actor, reason and timestamp; unchanged request is AFFILIATION_UNCHANGED', suspend.status === 200 && hrow.previous_status === 'AFFILIATED' && hrow.new_status === 'SUSPENDED' && hrow.previous_order_number === 'AFF-ORDER-001' && hrow.new_order_number === 'AFF-ORDER-001' && hrow.reason === 'QA C2 suspension' && hrow.username === 'qaprincipal' && Boolean(hrow.changed_at) && histAfterSuspend === histBefore + 1 && unchanged.status === 409 && errCode(unchanged) === 'AFFILIATION_UNCHANGED' && noReason.status === 422 && errCode(noReason) === 'VALIDATION_FAILED' && auditAfter === auditBefore + 1,
      `suspend=${brief(suspend)} history=${JSON.stringify(hrow)}; unchanged=${brief(unchanged)}; noReason=${brief(noReason)}; audit SUSPENDED +${auditAfter - auditBefore}; hist ${histBefore}->${histAfterSuspend}`);
    check('CORE-006', 'SUSPENDED and DEAFFILIATED units block new ITSU, new batch and new admission without deleting history; AFFILIATED with an order text enables them again', mapSusp.status === 422 && errCode(mapSusp) === 'TRADE_UNIT_NOT_ELIGIBLE' && batchSusp.status === 422 && errCode(batchSusp) === 'ITSU_NOT_ELIGIBLE' && admSusp.status >= 400 && admSusp.status < 500 && admRows === admBefore && restoreAff.status === 200 && deaff.status === 200 && mapDeaff.status === 422 && errCode(mapDeaff) === 'TRADE_UNIT_NOT_ELIGIBLE' && batchDeaff.status === 422 && errCode(batchDeaff) === 'ITSU_NOT_ELIGIBLE' && histRead.status === 200 && histRows.length >= histBefore + 3 && finalRestore.status === 200,
      `suspended: itsu=${brief(mapSusp)} batch=${brief(batchSusp)} admission=${brief(admSusp)} (rows ${admBefore}->${admRows}); restore=${brief(restoreAff)}; deaff=${brief(deaff)}; deaff: itsu=${brief(mapDeaff)} batch=${brief(batchDeaff)}; history rows=${histRows.length}; finalRestore=${brief(finalRestore)}`);
  } catch (e) { check('CORE-006', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-007 — ITSU creation validates unit/trade/shift and prevents duplicates
  // =====================================================================
  try {
    const u9 = await newUnit(1, 9);
    const pendItsu = await P.post(`${INST}/itsu`, { trade_unit_id: u9, shift_id: 1, is_dst_affiliated: false });
    const aff9 = await affiliate(u9, `QA-C2-ORDER-${RUN}`);
    const itsuA = await P.post(`${INST}/itsu`, { trade_unit_id: u9, shift_id: 1, is_dst_affiliated: true });
    const itsuId = Number(itsuA.data?.id);
    const read = (await P.get(`${INST}/itsu`)).data?.data?.find((g) => Number(g.id) === itsuId);
    const dup = await P.post(`${INST}/itsu`, { trade_unit_id: u9, shift_id: 1, is_dst_affiliated: true });
    const itsuB = await P.post(`${INST}/itsu`, { trade_unit_id: u9, shift_id: 2, is_dst_affiliated: false });
    const readB = (await P.get(`${INST}/itsu`)).data?.data?.find((g) => Number(g.id) === Number(itsuB.data?.id));
    const susp = await P.post(`${INST}/trade-units/${u9}/affiliation`, { affiliation_status: 'SUSPENDED', affiliation_order_number: `QA-C2-ORDER-${RUN}`, reason: 'QA C2 suspend for ITSU test' });
    const itsuSusp = await P.post(`${INST}/itsu`, { trade_unit_id: u9, shift_id: 3, is_dst_affiliated: false });
    const count9 = Number(await scalar('SELECT COUNT(*) FROM itsu_register WHERE trade_unit_id=?', [u9]));
    const u2 = 2;
    const offShift = await cli('backend/bin/global-master.php', ['shift', 'status', '3', 'INACTIVE']);
    const itsuInOff = await P.post(`${INST}/itsu`, { trade_unit_id: u2, shift_id: 3, is_dst_affiliated: false });
    const onShift = await cli('backend/bin/global-master.php', ['shift', 'status', '3', 'ACTIVE']);
    const itsuOkShift = await P.post(`${INST}/itsu`, { trade_unit_id: u2, shift_id: 3, is_dst_affiliated: true });
    check('CORE-007', 'Valid mapping becomes ACTIVE with unit/trade/shift identity and the given DST flag; duplicate is refused ITSU_EXISTS; second shift for the same unit is allowed with its own flag', pendItsu.status === 422 && errCode(pendItsu) === 'TRADE_UNIT_NOT_ELIGIBLE' && aff9.status === 200 && itsuA.status === 201 && read && Number(read.trade_unit_id) === u9 && Number(read.shift_id) === 1 && Number(read.is_dst_affiliated) === 1 && read.status === 'ACTIVE' && read.unit_number === 9 && read.trade_name === 'Electrician' && read.shift_number === 1 && dup.status === 409 && errCode(dup) === 'ITSU_EXISTS' && itsuB.status === 201 && readB && Number(readB.is_dst_affiliated) === 0 && Number(readB.shift_id) === 2,
      `pending unit -> ${brief(pendItsu)}; create=${brief(itsuA)} id=${itsuId}; duplicate=${brief(dup)}; second shift=${brief(itsuB)} dst=${readB?.is_dst_affiliated}; rows(trade_unit ${u9})=${count9}`);
    check('CORE-007', 'Suspended unit and inactive shift are refused for a new ITSU (TRADE_UNIT_NOT_ELIGIBLE / SHIFT_NOT_FOUND) and write no row; reactivated shift succeeds', susp.status === 200 && itsuSusp.status === 422 && errCode(itsuSusp) === 'TRADE_UNIT_NOT_ELIGIBLE' && count9 === 2 && offShift.exit === 0 && itsuInOff.status === 422 && errCode(itsuInOff) === 'SHIFT_NOT_FOUND' && onShift.exit === 0 && itsuOkShift.status === 201,
      `suspended unit itsu=${brief(itsuSusp)} rows=${count9}; inactive shift itsu=${brief(itsuInOff)}; reactivated shift itsu=${brief(itsuOkShift)}`);
  } catch (e) { check('CORE-007', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-008 — inactive ITSU blocks new batches/activation, keeps history readable
  // =====================================================================
  try {
    const u10 = await newUnit(1, 10);
    await affiliate(u10, `QA-C2-ORDER-${RUN}-08`);
    const itsuX = await newItsu(u10, 2, false);
    const batchB = await P.post(`${INST}/batches`, { itsu_register_id: itsuX, academic_intake_id: 2, status: 'PLANNED' });
    const batchX = Number(batchB.data?.id);
    if (batchB.status !== 201) throw new Error('could not create batch for CORE-008: ' + brief(batchB) + ' ' + batchB.text.slice(0, 200));
    const itsuOff = await P.post(`${INST}/itsu/${itsuX}/status`, { status: 'INACTIVE' });
    const newBatchOff = await P.post(`${INST}/batches`, { itsu_register_id: itsuX, academic_intake_id: 2 });
    const actOff = await P.post(`${INST}/batches/${batchX}/status`, { status: 'ACTIVE' });
    const readBatches = await P.get(`${INST}/batches`);
    const readCy = await P.get(`${INST}/course-years`);
    const readEnroll = await P.get(`${INST}/enrollments`);
    const admBefore = Number(await scalar('SELECT COUNT(*) FROM admissions'));
    const admOff = await P.post(`${INST}/admissions`, buildAdmission({ batch_id: batchX }));
    const admAfter = Number(await scalar('SELECT COUNT(*) FROM admissions'));
    const itsuOn = await P.post(`${INST}/itsu/${itsuX}/status`, { status: 'ACTIVE' });
    const actOn = await P.post(`${INST}/batches/${batchX}/status`, { status: 'ACTIVE' });
    const bRow = (await P.get(`${INST}/batches`)).data?.data?.find((b) => Number(b.id) === batchX);
    check('CORE-008', 'Deactivating the ITSU refuses new batch creation and activation while existing batch, course-year and enrollment data stays readable', itsuOff.status === 200 && newBatchOff.status === 422 && errCode(newBatchOff) === 'ITSU_NOT_ELIGIBLE' && actOff.status === 422 && errCode(actOff) === 'BATCH_NOT_READY' && readBatches.status === 200 && (readBatches.data?.data || []).some((b) => Number(b.id) === batchX) && (readBatches.data?.data || []).some((b) => Number(b.id) === 1) && readCy.status === 200 && (readCy.data?.data || []).some((c) => Number(c.batch_id) === batchX) && readEnroll.status === 200, `itsu INACTIVE=${brief(itsuOff)}; create batch=${brief(newBatchOff)}; activate=${brief(actOff)}; reads batches=${brief(readBatches)} cy=${brief(readCy)} enrollments=${brief(readEnroll)}`);
    check('CORE-008', 'Admission against the old batch is refused while the ITSU is inactive; reactivation restores new-batch eligibility and activation, with no history deleted', admOff.status >= 400 && admOff.status < 500 && admAfter === admBefore && itsuOn.status === 200 && actOn.status === 200 && bRow?.status === 'ACTIVE' && bRow?.itsu_register_id !== undefined,
      `admission=${brief(admOff)} rows ${admBefore}->${admAfter}; reactivate ITSU=${brief(itsuOn)}; activate batch=${brief(actOn)} status=${bRow?.status}`);
  } catch (e) { check('CORE-008', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-011 — institute profile read/edit permissions and audit
  // =====================================================================
  try {
    const adminGet = await A.get(INST);
    const before = adminGet.data?.data || (adminGet.data?.data === undefined ? null : null) || {};
    const prof = (await P.get(INST)).data?.data || {};
    const noManage = await A.post(INST, { official_name: 'HACKED NAME', address_line: prof.address_line, village_city: prof.village_city, district: prof.district, pin_code: prof.pin_code, contact_number: '9999999999' });
    const afterDenied = (await P.get(INST)).data?.data || {};
    const auditBefore = await auditCount('INSTITUTE_UPDATED');
    const newContact = `98765${String(Date.now()).slice(-5)}`;
    const update = await P.post(INST, { official_name: prof.official_name, address_line: prof.address_line, village_city: prof.village_city, block_locality: prof.block_locality, district: prof.district, pin_code: prof.pin_code, contact_number: newContact, email: prof.email });
    const afterEdit = (await P.get(INST)).data?.data || {};
    const misCode = await P.post(INST, { official_name: prof.official_name, address_line: prof.address_line, village_city: prof.village_city, district: prof.district, pin_code: prof.pin_code, mis_code: 'HACKED01' });
    const afterMis = (await P.get(INST)).data?.data || {};
    const auditAfter = await auditCount('INSTITUTE_UPDATED');
    const restore = await P.post(INST, { official_name: prof.official_name, address_line: prof.address_line, village_city: prof.village_city, block_locality: prof.block_locality, district: prof.district, pin_code: prof.pin_code, contact_number: prof.contact_number || '', email: prof.email || '' });
    check('CORE-011', 'View-only actor can read the profile but an edit without institute.manage is denied and changes nothing', adminGet.status === 200 && before.official_name && noManage.status === 403 && errCode(noManage) === 'INSTITUTE_ACCESS_DENIED' && afterDenied.official_name === prof.official_name && afterDenied.contact_number === prof.contact_number,
      `admin GET=${brief(adminGet)}; admin POST=${brief(noManage)}; unchanged=${afterDenied.official_name === prof.official_name && afterDenied.contact_number === prof.contact_number}`);
    check('CORE-011', 'Authorised ordinary field update persists and is audited; a mis_code change is rejected MIS_CODE_READ_ONLY and never changed silently', update.status === 200 && afterEdit.contact_number === newContact && auditAfter === auditBefore + 1 && misCode.status === 422 && errCode(misCode) === 'MIS_CODE_READ_ONLY' && afterMis.mis_code === prof.mis_code && afterMis.contact_number === newContact && restore.status === 200,
      `update=${brief(update)} contact=${afterEdit.contact_number}; audit +${auditAfter - auditBefore}; mis_code=${brief(misCode)} stored=${afterMis.mis_code} (was ${prof.mis_code}); restore=${brief(restore)}`);
  } catch (e) { check('CORE-011', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-013 — batch capacity derives only from CTS unit strength
  // =====================================================================
  try {
    const trades = (await P.get('/api/master/cts-trades?institute_id=1&scope=institute')).data?.data || [];
    const strengths = Object.fromEntries(trades.map((t) => [Number(t.id), Number(t.unit_strength)]));
    const u13 = await newUnit(1, 16);
    await affiliate(u13, `QA-C2-ORDER-${RUN}-13`);
    const itsu13 = await newItsu(u13, 2, false);
    const craft = await P.post(`${INST}/batches`, { itsu_register_id: itsu13, academic_intake_id: 2, status: 'PLANNED', seat_limit: 1, seat_matrix: [{ shift: 1, seats: 1 }], instructor_iprn: 'FAKE-IPRN', duration_months: 6, unit_strength: 1 });
    const batchId = Number(craft.data?.id);
    const row = (await P.get(`${INST}/batches`)).data?.data?.find((b) => Number(b.id) === batchId);
    const row1 = (await P.get(`${INST}/batches`)).data?.data?.find((b) => Number(b.id) === 1);
    const cyCount = Number(await scalar('SELECT COUNT(*) FROM batch_course_years WHERE batch_id = ?', [batchId]));
    const cols = (await rows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='batches'")).map((r) => r.COLUMN_NAME);
    const forbiddenCols = cols.filter((c) => /seat_limit|seat_matrix|instructor|iprn/i.test(c));
    const guessed = await Promise.all([
      P.get(`${INST}/batches/${batchId}/seat-matrix`), P.post(`${INST}/batches/${batchId}/seat-limit`, { seat_limit: 1 }),
      P.get(`${INST}/instructors`), P.post(`${INST}/instructors`, { iprn: 'X' }),
    ]);
    check('CORE-013', 'seat_capacity equals the linked CTS unit strength; crafted seat-limit/seat-matrix/instructor/duration fields are ignored and cannot change capacity or course-year count', craft.status === 201 && row && row.seat_capacity === strengths[1] && row.unit_strength === strengths[1] && row.seat_capacity === 20 && row1?.seat_capacity === 24 && strengths[3] === 24 && cyCount === 2 && !('seat_limit' in (row || {})) && !('seat_matrix' in (row || {})) && !('instructor_iprn' in (row || {})),
      `create=${brief(craft)} id=${batchId}; trades=${JSON.stringify(strengths)}; newBatch capacity=${row?.seat_capacity} unit_strength=${row?.unit_strength} (crafted 1 ignored), courseYears=${cyCount}; baseline batch1 capacity=${row1?.seat_capacity}`);
    check('CORE-013', 'No seat-matrix or instructor/IPRN column, route or endpoint is offered; guessed routes fail closed', forbiddenCols.length === 0 && guessed.every((r) => [404, 405].includes(r.status)),
      `batch columns matching seat_limit/seat_matrix/instructor/iprn=${JSON.stringify(forbiddenCols)}; guessed routes=${guessed.map(brief).join(',')}`);
  } catch (e) { check('CORE-013', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-014 — removed admission import and seat-matrix artefacts are absent
  // =====================================================================
  try {
    const legacy = [
      ['GET', '/admissions/imports', undefined], ['POST', '/admissions/imports', { rows: [] }],
      ['GET', '/admissions/imports/1', undefined], ['POST', '/admissions/import', { rows: [] }],
      ['GET', '/seat-matrix', undefined], ['POST', '/seat-matrix', { seats: 1 }],
      ['GET', '/instructors', undefined], ['POST', '/instructors', { iprn: 'X' }],
      ['GET', '/itsu/1/instructor', undefined],
    ];
    const results = [];
    for (const [method, suffix, body] of legacy) results.push(await P.req(`${INST}${suffix}`, { method, body }));
    const tableExists = Number(await scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admission_import_rows'"));
    const routes = fs.readFileSync(path.join(ROOT, 'backend/routes/api.php'), 'utf8');
    const routeHasImport = /admissions\/import|seat-matrix|instructor/i.test(routes.replace(/\/\/.*$/gm, ''));
    const banned = /seat[\s-]?matrix|instructor\s+iprn|imported\s+admission\s+list/i;
    const hits = [];
    const walk = (dir) => {
      for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
        if (['node_modules', 'dist', 'test-results'].includes(ent.name)) continue;
        const p = path.join(dir, ent.name);
        if (ent.isDirectory()) walk(p);
        else if (/\.(vue|js|mjs|ts|php|md)$/i.test(ent.name)) {
          const text = fs.readFileSync(p, 'utf8');
          if (banned.test(text)) hits.push(path.relative(ROOT, p));
        }
      }
    };
    walk(path.join(ROOT, 'frontend/src'));
    walk(path.join(ROOT, 'backend/src'));
    check('CORE-014', 'Retired imported-admission, seat-matrix and instructor-IPRN features are absent: legacy URLs are unavailable (404/405), no route or table exists, and no UI/backend source offers them', results.every((r) => [404, 405].includes(r.status)) && tableExists === 0 && !routeHasImport && hits.length === 0,
      `legacy results=${results.map((r, i) => `${legacy[i][0]} ${legacy[i][1]}=${brief(r)}`).join(' | ')}; admission_import_rows table=${tableExists}; route match=${routeHasImport}; source hits=${JSON.stringify(hits)}`);
  } catch (e) { check('CORE-014', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-015 — trade duration and intake pattern stay aligned with master data
  // =====================================================================
  try {
    const uLong = await newUnit(1, 17); await affiliate(uLong, `QA-C2-ORDER-${RUN}-15A`);
    const itsuLong = await newItsu(uLong, 2, false);
    const incompatLong = await P.post(`${INST}/batches`, { itsu_register_id: itsuLong, academic_intake_id: 3 });
    const uShort = await newUnit(3, 18); await affiliate(uShort, `QA-C2-ORDER-${RUN}-15B`);
    const itsuShort = await newItsu(uShort, 2, false);
    const incompatShort = await P.post(`${INST}/batches`, { itsu_register_id: itsuShort, academic_intake_id: 2 });
    const okLong = await P.post(`${INST}/batches`, { itsu_register_id: itsuLong, academic_intake_id: 2, status: 'PLANNED', duration_months: 6 });
    const cyLong = Number(await scalar('SELECT COUNT(*) FROM batch_course_years WHERE batch_id = ?', [Number(okLong.data?.id)]));
    const okShort = await P.post(`${INST}/batches`, { itsu_register_id: itsuShort, academic_intake_id: 3, status: 'PLANNED' });
    const cyShort = Number(await scalar('SELECT COUNT(*) FROM batch_course_years WHERE batch_id = ?', [Number(okShort.data?.id)]));
    const masterTrades = (await P.get('/api/master/cts-trades?institute_id=1&include_inactive=1')).data?.data || [];
    const tLong = masterTrades.find((t) => Number(t.id) === 1);
    const tShort = masterTrades.find((t) => Number(t.id) === 3);
    check('CORE-015', 'Trade duration/pattern is read consistently from master data; incompatible intake pattern is refused INVALID_TRAINING_PATTERN with no batch created', incompatLong.status === 422 && errCode(incompatLong) === 'INVALID_TRAINING_PATTERN' && incompatShort.status === 422 && errCode(incompatShort) === 'INVALID_TRAINING_PATTERN' && tLong?.duration_months === 24 && tShort?.duration_months === 6 && (await scalar('SELECT COUNT(*) FROM batches WHERE itsu_register_id = ? AND academic_intake_id = 3', [itsuLong])) === '0' && (await scalar('SELECT COUNT(*) FROM batches WHERE itsu_register_id = ? AND academic_intake_id = 2', [itsuShort])) === '0',
      `24m + BATCH_I=${brief(incompatLong)}; 6m + REGULAR=${brief(incompatShort)}; master durations 24m trade=${tLong?.duration_months}, 6m trade=${tShort?.duration_months}`);
    check('CORE-015', 'Compatible batches return the expected course-year count (2 for the 24-month trade, 1 for the 6-month trade); crafted duration payload cannot override the master duration', okLong.status === 201 && okShort.status === 201 && cyLong === 2 && cyShort === 1 && Number(await scalar('SELECT COUNT(*) FROM batches WHERE id = ?', [Number(okLong.data.id)])) === 1,
      `24m REGULAR batch=${brief(okLong)} courseYears=${cyLong}; 6m BATCH_I batch=${brief(okShort)} courseYears=${cyShort}`);
  } catch (e) { check('CORE-015', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-016 — concurrent duplicate unit / ITSU creates leave one record
  // =====================================================================
  try {
    const unitAuditBefore = await auditCount('TRADE_UNIT_CREATED');
    const [c1, c2] = await Promise.all([
      P.post(`${INST}/trade-units`, { cts_trade_id: 1, unit_number: 21 }),
      P2.post(`${INST}/trade-units`, { cts_trade_id: 1, unit_number: 21 }),
    ]);
    const st1 = [c1, c2].map((r) => r.status).sort((a, b) => a - b);
    const loser1 = c1.status === 201 ? c2 : c1; const winner1 = c1.status === 201 ? c1 : c2;
    const unitRows = Number(await scalar('SELECT COUNT(*) FROM trade_units WHERE institute_id=1 AND cts_trade_id=1 AND unit_number=21'));
    const unitAuditAfter = await auditCount('TRADE_UNIT_CREATED');
    const u22 = Number(winner1.data?.id || 0);
    await affiliate(u22 || (await newUnit(1, 22)), `QA-C2-ORDER-${RUN}-16`);
    const unitForItsu = u22 || Number(await scalar('SELECT id FROM trade_units WHERE institute_id=1 AND cts_trade_id=1 AND unit_number=22'));
    const itsuAuditBefore = await auditCount('ITSU_CREATED');
    const [i1, i2] = await Promise.all([
      P.post(`${INST}/itsu`, { trade_unit_id: unitForItsu, shift_id: 1, is_dst_affiliated: false }),
      P2.post(`${INST}/itsu`, { trade_unit_id: unitForItsu, shift_id: 1, is_dst_affiliated: false }),
    ]);
    const st2 = [i1, i2].map((r) => r.status).sort((a, b) => a - b);
    const loser2 = i1.status === 201 ? i2 : i1;
    const itsuRows = Number(await scalar('SELECT COUNT(*) FROM itsu_register WHERE institute_id=1 AND trade_unit_id=? AND shift_id=1', [unitForItsu]));
    const itsuAuditAfter = await auditCount('ITSU_CREATED');
    check('CORE-016', 'Two simultaneous identical trade-unit creates leave exactly one row with one success and one clean TRADE_UNIT_EXISTS conflict (no 500, no duplicate, one audit row)', st1[0] === 201 && st1[1] === 409 && errCode(loser1) === 'TRADE_UNIT_EXISTS' && unitRows === 1 && unitAuditAfter === unitAuditBefore + 1,
      `statuses=${st1.join('/')} loser=${brief(loser1)}; rows=${unitRows}; audit TRADE_UNIT_CREATED +${unitAuditAfter - unitAuditBefore}`);
    check('CORE-016', 'Two simultaneous identical ITSU creates leave exactly one row with one success and one clean ITSU_EXISTS conflict and one audit row', st2[0] === 201 && st2[1] === 409 && errCode(loser2) === 'ITSU_EXISTS' && itsuRows === 1 && itsuAuditAfter === itsuAuditBefore + 1,
      `statuses=${st2.join('/')} loser=${brief(loser2)}; rows=${itsuRows}; audit ITSU_CREATED +${itsuAuditAfter - itsuAuditBefore}`);
  } catch (e) { check('CORE-016', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CORE-009 — operational records are deactivated or ended, not deleted
  // =====================================================================
  try {
    const before = (await rows(`SELECT
        (SELECT COUNT(*) FROM trade_units) AS units, (SELECT COUNT(*) FROM itsu_register) AS itsu,
        (SELECT COUNT(*) FROM batches) AS batches, (SELECT COUNT(*) FROM admissions) AS admissions,
        (SELECT COUNT(*) FROM enrollments) AS enrollments, (SELECT COUNT(*) FROM fee_payments) AS payments,
        (SELECT COUNT(*) FROM student_fee_accounts) AS accounts, (SELECT COUNT(*) FROM fee_structures) AS structures,
        (SELECT COUNT(*) FROM student_certificates) AS certificates`))[0];
    const targets = ['/trade-units/1', '/itsu/1', '/batches/1', '/admissions/1', '/enrollments/1', '/fee-accounts/1', '/fee-payments/1', '/academic-intakes/2', '/academic-sessions/2', '/fee-heads/1'];
    const guesses = [];
    for (const t of targets) {
      guesses.push(await P.del(`${INST}${t}`));
      guesses.push(await P.post(`${INST}${t}/delete`, {}));
    }
    const after = (await rows(`SELECT
        (SELECT COUNT(*) FROM trade_units) AS units, (SELECT COUNT(*) FROM itsu_register) AS itsu,
        (SELECT COUNT(*) FROM batches) AS batches, (SELECT COUNT(*) FROM admissions) AS admissions,
        (SELECT COUNT(*) FROM enrollments) AS enrollments, (SELECT COUNT(*) FROM fee_payments) AS payments,
        (SELECT COUNT(*) FROM student_fee_accounts) AS accounts, (SELECT COUNT(*) FROM fee_structures) AS structures,
        (SELECT COUNT(*) FROM student_certificates) AS certificates`))[0];
    // scoped delete: DRAFT fee structure succeeds; active structure is refused
    const heads = (await P.get(`${INST}/fee-heads`)).data?.data || [];
    const tuition = heads.find((h) => h.head_code === 'TUITION');
    const draft = await P.post(`${INST}/fee-structures`, { cts_trade_id: 3, structure_code: `QAC2DEL${RUN}`, structure_name: 'QA C2 delete draft', effective_from: '2026-01-01', items: [{ fee_head_id: tuition.id, amount: '10.00' }] });
    const draftDel = await P.post(`${INST}/fee-structures/${Number(draft.data?.id)}/delete`, {});
    const draftGone = Number(await scalar('SELECT COUNT(*) FROM fee_structures WHERE id=?', [Number(draft.data?.id)]));
    const activeStruct = ((await P.get(`${INST}/fee-structures`)).data?.data || []).find((x) => x.status === 'ACTIVE');
    const activeDel = await P.post(`${INST}/fee-structures/${Number(activeStruct.id)}/delete`, {});
    // scoped delete: unreferenced issuing authority succeeds; referenced one is refused
    const authAName = `QA C2 Authority ${RUN}`; const authBName = `QA C2 Authority Used ${RUN}`;
    const authA = await P.post(`${INST}/certificate-authorities`, { category: 'SC', authority_name: authAName, authority_code: `QA-${RUN}`, valid_from: '2026-01-01' });
    const authB = await P.post(`${INST}/certificate-authorities`, { category: 'ST', authority_name: authBName, authority_code: `QAU-${RUN}`, valid_from: '2026-01-01' });
    const authAId = Number(await scalar('SELECT id FROM certificate_issuing_authorities WHERE institute_id=1 AND category=\'SC\' AND authority_name=?', [authAName]));
    const authBId = Number(await scalar('SELECT id FROM certificate_issuing_authorities WHERE institute_id=1 AND category=\'ST\' AND authority_name=?', [authBName]));
    await helper({ action: 'db', sql: 'UPDATE admissions SET bc_ebc_certificate_authority_id = ? WHERE id = 1', params: [authBId], mode: 'exec' });
    const delUnref = await P.del(`${INST}/certificate-authorities/${authAId}`);
    const delRef = await P.del(`${INST}/certificate-authorities/${authBId}`);
    const authBStill = Number(await scalar('SELECT COUNT(*) FROM certificate_issuing_authorities WHERE id=?', [authBId]));
    check('CORE-009', 'Used operational records (trade unit, ITSU, batch, admission, enrollment, fee account, payment, intake, session, fee head) cannot be deleted: guessed DELETE/delete routes are refused and all counts stay intact', guesses.every((r) => r.status >= 400 && r.status < 500) && JSON.stringify(before) === JSON.stringify(after),
      `guessed routes statuses=${[...new Set(guesses.map((r) => r.status))].sort().join(',')} n=${guesses.length}; counts unchanged=${JSON.stringify(before) === JSON.stringify(after)}`);
    check('CORE-009', 'Only documented scoped deletions work: a DRAFT fee structure deletes, an ACTIVE one is refused; an unreferenced issuing authority deletes, a referenced one is refused AUTHORITY_IN_USE and remains', draft.status === 201 && draftDel.status === 200 && draftGone === 0 && activeDel.status === 409 && authA.status === 201 && authB.status === 201 && delUnref.status === 200 && delRef.status === 409 && errCode(delRef) === 'AUTHORITY_IN_USE' && authBStill === 1,
      `draft create=${brief(draft)} delete=${brief(draftDel)} rows=${draftGone}; active delete=${brief(activeDel)}; authority unref=${brief(delUnref)}, ref=${brief(delRef)} remains=${authBStill}`);
  } catch (e) { check('CORE-009', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // AUTH-012 — only one active Administrator; replacement needs revocation
  // =====================================================================
  let replacement = null; // { email, tempPassword, userId }
  try {
    const perms = ['institute.view'];
    const mk = (label) => ({ email: `${s(label)}@test.local`, username: s(label).replace(/[^a-z0-9_]/g, '_').slice(0, 40), temporary_password: 'QaC2Temp!Pass26', permissions: perms });
    const admins = async () => Number(await scalar("SELECT COUNT(*) FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE r.code='ADMINISTRATOR' AND m.status='ACTIVE' AND m.institute_id=1"));
    await P.refreshStepUp(PRINCIPAL.password);
    const second = await P.post(`${INST}/memberships`, mk('second'));
    const activeAdminCount = await admins();
    // revoke the current active Administrator
    const curMembership = Number(await scalar("SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE r.code='ADMINISTRATOR' AND m.status='ACTIVE' AND m.institute_id=1 LIMIT 1"));
    const revokeOld = await P.post(`${INST}/memberships/${curMembership}/revoke`, { reason: 'QA AUTH-012 revoke active Administrator' });
    const oldRow = (await rows('SELECT status, revoked_reason, revoked_at FROM user_institute_roles WHERE id=?', [curMembership]))[0] || {};
    // two simultaneous valid Administrator creations on two Principal sessions/servers
    await P.refreshStepUp(PRINCIPAL.password); await P2.refreshStepUp(PRINCIPAL.password);
    const candA = mk('admina'); const candB = mk('adminb');
    const [rA, rB] = await Promise.all([P.post(`${INST}/memberships`, candA), P2.post(`${INST}/memberships`, candB)]);
    const st = [rA.status, rB.status].sort((a, b) => a - b);
    const winnerReq = rA.status === 201 ? rA : rB; const loserReq = rA.status === 201 ? rB : rA;
    const winnerCreds = rA.status === 201 ? candA : candB;
    const afterRaceCount = await admins();
    // revoke the winner, then create a replacement exactly once
    const winMembership = Number(winnerReq.data?.id || 0);
    await P.refreshStepUp(PRINCIPAL.password);
    const revokeWin = winMembership ? await P.post(`${INST}/memberships/${winMembership}/revoke`, { reason: 'QA AUTH-012 revoke for replacement' }) : { status: 0 };
    const candC = mk('adminc');
    await P.refreshStepUp(PRINCIPAL.password);
    const repl1 = await P.post(`${INST}/memberships`, candC);
    const replAgain = await P.post(`${INST}/memberships`, mk('admind'));
    const finalCount = await admins();
    const revokedRows = await rows("SELECT m.id, m.status, m.revoked_reason, m.revoked_at FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE r.code='ADMINISTRATOR' AND m.status='REVOKED'");
    if (repl1.status === 201) replacement = { email: candC.email, tempPassword: candC.temporary_password, userId: Number(repl1.data?.user_id || 0) };
    check('AUTH-012', 'Creating a second Administrator while one is active is refused ADMINISTRATOR_ALREADY_ACTIVE and no new row is created', second.status === 409 && errCode(second) === 'ADMINISTRATOR_ALREADY_ACTIVE' && activeAdminCount === 1,
      `second admin=${brief(second)} activeAdmins=${activeAdminCount}`);
    check('AUTH-012', 'Under concurrency at most one new active Administrator commits: one 201 and one ADMINISTRATOR_ALREADY_ACTIVE; revocation keeps history and the old membership is REVOKED with reason/time', revokeOld.status === 200 && oldRow.status === 'REVOKED' && oldRow.revoked_reason === 'QA AUTH-012 revoke active Administrator' && Boolean(oldRow.revoked_at) && st[0] === 201 && st[1] === 409 && errCode(loserReq) === 'ADMINISTRATOR_ALREADY_ACTIVE' && afterRaceCount === 1,
      `revokeOld=${brief(revokeOld)} row=${JSON.stringify(oldRow)}; race statuses=${st.join('/')} loser=${brief(loserReq)}; activeAdmins=${afterRaceCount}`);
    check('AUTH-012', 'After revocation a replacement can be created exactly once; a further create is refused; revoked memberships remain in history and only one active Administrator exists', revokeWin.status === 200 && repl1.status === 201 && replAgain.status === 409 && errCode(replAgain) === 'ADMINISTRATOR_ALREADY_ACTIVE' && finalCount === 1 && revokedRows.length >= 2,
      `revokeWinner=${brief(revokeWin)}; replacement=${brief(repl1)} user#${repl1.data?.user_id}; further=${brief(replAgain)}; activeAdmins=${finalCount}; revokedHistoryRows=${revokedRows.length}`);
  } catch (e) { check('AUTH-012', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // AUTH-009 — password policy boundaries (12 Unicode chars min, 1024 byte max, hashed storage)
  // =====================================================================
  try {
    if (!replacement) throw new Error('AUTH-009 needs the replacement Administrator from AUTH-012');
    const T = new Client('TempAdmin', API_BASE);
    T.user = { id: replacement.userId };
    const firstLogin = await T.login({ email: replacement.email, password: replacement.tempPassword });
    const userId = replacement.userId;
    const hashBefore = String(await scalar('SELECT password_hash FROM users WHERE id=?', [userId]));
    const short = await T.post('/api/auth/change-temporary-password', { new_password: 'Abcdefgh123' });
    const tooLong = await T.post('/api/auth/change-temporary-password', { new_password: 'Aa1!'.repeat(300) });
    const hashAfterRejects = String(await scalar('SELECT password_hash FROM users WHERE id=?', [userId]));
    check('AUTH-009', 'Setting an 11-character password or a value above 1024 UTF-8 bytes via temporary-password change is refused PASSWORD_POLICY_FAILED and nothing changes', Boolean(firstLogin.cookie) && short.status === 422 && errCode(short) === 'PASSWORD_POLICY_FAILED' && tooLong.status === 422 && errCode(tooLong) === 'PASSWORD_POLICY_FAILED' && hashAfterRejects === hashBefore,
      `login=${firstLogin.status}; 11-char=${brief(short)}; 1200-byte=${brief(tooLong)}; hash unchanged=${hashAfterRejects === hashBefore}`);

    const validAscii = 'QaC2NewPass#26';
    const change = await T.post('/api/auth/change-temporary-password', { new_password: validAscii });
    const hashAfter = String(await scalar('SELECT password_hash FROM users WHERE id=?', [userId]));
    const storedPlain = await scalar("SELECT COUNT(*) FROM users WHERE id=? AND password_hash = ?", [userId, validAscii]);
    const relogin = await new Client('TempAdmin2', API_BASE).login({ email: replacement.email, password: validAscii });
    const loginResp = await new Client('x', API_BASE).post('/api/auth/login', { identifier: replacement.email, password: validAscii });
    check('AUTH-009', 'A compliant 12+ character password is accepted, stored only as a password hash (never plaintext), the response does not echo it, and login works with it', change.status === 200 && /^\$argon2id\$/.test(hashAfter) && hashAfter !== hashBefore && Number(storedPlain) === 0 && !change.text.includes(validAscii) && relogin.cookie.length > 0 && !String(loginResp.text).includes(validAscii),
      `change=${brief(change)}; hashPrefix=${hashAfter.slice(0, 10)}...; plaintextStored=${storedPlain}; responseEcho=${change.text.includes(validAscii)}; loginWithNew=${brief(loginResp)}`);

    // Password reset flow: 12 Unicode code points (Devanagari) accepted; reset with 11 chars refused
    const forgot = await new Client('anon', API_BASE).post('/api/auth/forgot-password', { identifier: replacement.email });
    const outbox = (await rows("SELECT id, kind, status, recipient_email FROM email_outbox WHERE user_id=? AND kind='PASSWORD_RESET' AND status='PENDING' ORDER BY id DESC LIMIT 1", [userId]))[0];
    if (!outbox) throw new Error('no PENDING PASSWORD_RESET outbox row');
    const dec = await helper({ action: 'decrypt_outbox', id: Number(outbox.id) });
    const token = dec.token;
    const resetShort = await new Client('anon', API_BASE).post('/api/auth/password-reset', { token, password: 'Abcdefgh123' });
    const hashAfterShortReset = String(await scalar('SELECT password_hash FROM users WHERE id=?', [userId]));
    const unicodePw = 'कखगघचछजझटठडढ';
    const resetUni = await new Client('anon', API_BASE).post('/api/auth/password-reset', { token, password: unicodePw });
    const hashUni = String(await scalar('SELECT password_hash FROM users WHERE id=?', [userId]));
    const loginUni = await new Client('TempAdmin3', API_BASE).post('/api/auth/login', { identifier: replacement.email, password: unicodePw });
    const resetReplay = await new Client('anon', API_BASE).post('/api/auth/password-reset', { token, password: 'Another!Pass293' });
    check('AUTH-009', 'Reset with an 11-character password is refused without changing the stored hash; a 12-Unicode-code-point password is accepted and hashed, and the token cannot be replayed', forgot.status === 200 && Boolean(token) && resetShort.status === 422 && errCode(resetShort) === 'PASSWORD_POLICY_FAILED' && hashAfterShortReset === hashAfter && resetUni.status === 200 && /^\$argon2id\$/.test(hashUni) && hashUni !== hashAfterShortReset && loginUni.status === 200 && resetReplay.status === 400 && errCode(resetReplay) === 'INVALID_RESET_TOKEN',
      `forgot=${brief(forgot)} outbox=${outbox.kind}/${outbox.status}; reset11=${brief(resetShort)}; reset12unicode=${brief(resetUni)} login=${brief(loginUni)}; replay=${brief(resetReplay)}; hashPrefix=${hashUni.slice(0, 10)}...`);
  } catch (e) { check('AUTH-009', 'probe error', false, e.stack || e.message); }

  // ---------- write evidence ----------
  const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
  const cases = {};
  for (const c of checks) {
    const entry = cases[c.caseId] || { pass: true, checks: 0, passed: 0, failed: 0, evidence: [] };
    entry.checks += 1;
    if (c.pass) entry.passed += 1; else { entry.pass = false; entry.failed += 1; }
    if (entry.evidence.length < 12) entry.evidence.push(`${c.pass ? 'PASS' : 'FAIL'} ${c.name} — ${c.detail}`);
    cases[c.caseId] = entry;
  }
  const out = { group: 'core', database: DB_NAME, apiBase: API_BASE, apiBase2: API_BASE2, generatedAt: new Date().toISOString(), checks, summary, cases, facts };
  fs.mkdirSync(path.dirname(OUT), { recursive: true });
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`\nCore/Auth probe: ${summary.passed}/${summary.total} checks passed, ${summary.failed} failed. Evidence: ${OUT}`);
  for (const [id, c] of Object.entries(cases)) console.log(`  ${c.pass ? 'PASS' : 'FAIL'} ${id} (${c.passed}/${c.checks})`);
  process.exitCode = summary.failed ? 2 : 0;
}

main().catch((err) => {
  console.error(err.stack || err.message);
  try {
    const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
    fs.mkdirSync(path.dirname(OUT), { recursive: true });
    fs.writeFileSync(OUT, JSON.stringify({ group: 'core', database: DB_NAME, apiBase: API_BASE, generatedAt: new Date().toISOString(), error: err.message, checks, summary, facts }, null, 2), 'utf8');
  } catch {}
  process.exitCode = 1;
});
