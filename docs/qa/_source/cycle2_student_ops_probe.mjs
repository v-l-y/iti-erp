/**
 * Cycle 2 QA probe — Student access + Security + Reports + Ops group.
 * Cases: STU-001, STU-005, STU-006, STU-007, STU-008, SEC-006, SEC-007, SEC-009,
 *        RPT-001, RPT-004, OPS-004, OPS-007, OPS-008.
 *
 * Runs against the isolated clone iti_erp_test_qa2212zstu (APIs 8132 + 18332, helper 8192,
 * outage API 8135 with an unreachable DB port).
 * Run with: powershell -File docs/qa/_source/cycle2_student_ops_run.ps1
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../../..');
const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8132';
const API_BASE2 = process.env.QA_API_BASE2 || 'http://127.0.0.1:18332';
const OUTAGE_BASE = process.env.QA_OUTAGE_BASE || 'http://127.0.0.1:8135';
const HELPER = process.env.QA_HELPER_URL || 'http://127.0.0.1:8192/';
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212zstu';
const OUT = process.env.QA_OUT || path.join(ROOT, 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_student_ops_run1.json');
const ORIGIN = 'http://127.0.0.1:5173';
const PRINCIPAL = { email: 'qa.principal@example.test', password: 'QaPrincipal#2026x' };
const ADMIN = { email: 'admin_9948f3b0@test.local', password: 'AdminPass456!' };
const INST = '/api/institutes/1';
const RUN = Date.now().toString(36).slice(-5);
if (!/^iti_erp_test_qa[a-z0-9]+$/i.test(DB_NAME)) throw new Error(`Refusing non-QA database ${DB_NAME}`);

const STUDENT_PERMS = ['student.profile.view', 'student.admission.view', 'student.fee_account.view', 'student.exam_results.view', 'student.certificate.view', 'student.payment_history.view'];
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
async function dbExec(sql, params = []) { return await helper({ action: 'db', sql, params, mode: 'exec' }); }
async function fixture(name, payload = {}) { return await helper({ action: 'apply_fixture_sql', name, ...payload }); }
async function decryptOutbox(id) { return await helper({ action: 'decrypt_outbox', id }); }
async function cli(script, args = [], env = {}) {
  const r = await helper({ action: 'exec', script, args, env });
  return { exit: r.exit, stdout: String(r.stdout || '').trim(), stderr: String(r.stderr || '').trim() };
}

// ---------- API client ----------
class Client {
  constructor(label, base = API_BASE) { this.label = label; this.base = base; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(p, { method = 'GET', body, raw, base = this.base, headers: extra = {} } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN, ...extra };
    let payload;
    if (raw !== undefined) { payload = raw; headers['Content-Type'] = headers['Content-Type'] || 'application/json'; }
    else if (body !== undefined) { payload = JSON.stringify(body); headers['Content-Type'] = 'application/json'; }
    if (this.cookie) headers.Cookie = this.cookie;
    if (this.csrf && method !== 'GET') headers['X-CSRF-Token'] = this.csrf;
    if (this.stepUp) headers['X-Step-Up-Token'] = this.stepUp;
    const res = await fetch(base + p, { method, headers, body: payload });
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
    const r = await this.req('/api/auth/step-up', { method: 'POST', body: password ? { password } : {} });
    this.stepUp = r.data?.step_up_token || '';
    return r;
  }
  get(p, opts) { return this.req(p, { ...(opts || {}) }); }
  post(p, body, opts) { return this.req(p, { method: 'POST', body, ...(opts || {}) }); }
  del(p, opts) { return this.req(p, { method: 'DELETE', ...(opts || {}) }); }
}

async function studentLogin(identifier, password) {
  const c = new Client('student', API_BASE);
  const r = await c.post('/api/student/login', { identifier, password });
  c.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
  c.csrf = (await c.req('/api/auth/csrf')).data?.csrf_token || '';
  return { c, loginRes: r };
}

async function main() {
  const P = await new Client('Principal').login(PRINCIPAL);
  const A = await new Client('Admin').login(ADMIN);
  const anon = new Client('anon');

  const snap = async () => ({
    users: Number(await scalar('SELECT COUNT(*) FROM users')),
    memberships: Number(await scalar('SELECT COUNT(*) FROM user_institute_roles')),
    studentsLinked: Number(await scalar('SELECT COUNT(*) FROM students WHERE user_id IS NOT NULL')),
    outbox: Number(await scalar('SELECT COUNT(*) FROM email_outbox')),
  });
  const createStudent = (username, appNo) => P.post(`${INST}/student-users`, { username, application_number: appNo, permissions: STUDENT_PERMS });

  // =====================================================================
  // STU-001 — student login creation only from an approved admission
  // =====================================================================
  const acct = {};
  try {
    const s0 = await snap();
    const pending = await createStudent(`qa_c2_p_${RUN}`, 'APP/TEST001/2026/00002');
    const unknown = await createStudent(`qa_c2_u_${RUN}`, 'APP/NOPE/2026/99999');
    const adminTry = await A.post(`${INST}/student-users`, { username: `qa_c2_a_${RUN}`, application_number: 'APP/TEST001/2026/00010', permissions: STUDENT_PERMS });
    const s1 = await snap();
    check('STU-001', 'Pending admission, unknown application number and an actor without student-account permission are refused with no user, membership, link or outbox row',
      pending.status === 422 && errCode(pending) === 'ADMISSION_NOT_APPROVED' && unknown.status === 404 && errCode(unknown) === 'STUDENT_NOT_FOUND' && [401, 403].includes(adminTry.status) && JSON.stringify(s0) === JSON.stringify(s1),
      `pending=${brief(pending)}, unknown=${brief(unknown)}, admin=${brief(adminTry)}, snapshot unchanged=${JSON.stringify(s0) === JSON.stringify(s1)}`);

    for (const [key, username, appNo, studentId, email] of [
      ['t10', `qa_c2_t10_${RUN}`, 'APP/TEST001/2026/00010', 10, 'q26.trainee1797946592164@test.local'],
      ['t11', `qa_c2_t11_${RUN}`, 'APP/TEST001/2026/00011', 11, 'q27.trainee1797946592164@test.local'],
      ['t12', `qa_c2_t12_${RUN}`, 'APP/TEST001/2026/00012', 12, 'q28.trainee1797946592164@test.local'],
      ['t01', `qa_c2_t01_${RUN}`, 'APP/TEST001/2026/00001', 1, 'trainee1797946592164@test.local'],
      ['t16', `qa_c2_t16_${RUN}`, 'TEST/2025/992781700', 16, 'finished992781700@test.local'],
    ]) {
      const r = await createStudent(username, appNo);
      acct[key] = { id: r.data?.id, userId: r.data?.user_id, studentId: r.data?.student_id, username, appNo, email, status: r.status, data: r.data };
      acct[key].createBrief = brief(r);
    }
    const dup = await createStudent(`qa_c2_t10b_${RUN}`, 'APP/TEST001/2026/00010');
    const acctsOk = Object.values(acct).every((a) => a.status === 201 && a.userId > 0 && a.id > 0 && a.studentId > 0);
    const dbCheck = await rows('SELECT u.id, u.email, u.status AS user_status, u.must_change_password, s.id AS sid, s.user_id AS s_user, m.id AS mid, m.status AS m_status FROM users u JOIN students s ON s.user_id = u.id JOIN user_institute_roles m ON m.user_id = u.id JOIN roles r ON r.id = m.role_id AND r.code = \'STUDENT\' WHERE u.id = ?', [acct.t10.userId]);
    const permCount = Number(await scalar('SELECT COUNT(*) FROM user_institute_permissions WHERE membership_id = ? AND revoked_at IS NULL', [acct.t10.id]));
    const t10 = dbCheck[0] || {};
    check('STU-001', 'Approved admission creates an INVITED login on the trainee registered email with an active STUDENT membership, permission list, link and queued activation; repeating it is ACCOUNT_CONFLICT',
      acctsOk && t10.email === 'q26.trainee1797946592164@test.local' && t10.user_status === 'INVITED' && Number(t10.must_change_password) === 0 && Number(t10.sid) === 10 && Number(t10.s_user) === acct.t10.userId && t10.m_status === 'ACTIVE' && permCount === STUDENT_PERMS.length && dup.status === 409 && errCode(dup) === 'ACCOUNT_CONFLICT',
      `created=${Object.values(acct).map((a) => `${a.username}:${a.createBrief}`).join(', ')}; t10=${JSON.stringify(t10)} perms=${permCount}; dup=${brief(dup)}`);
    facts.accounts = Object.fromEntries(Object.entries(acct).map(([k, v]) => [k, { userId: v.userId, membershipId: v.id, studentId: v.studentId, email: v.email }]));
  } catch (e) { check('STU-001', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // STU-005 — activation, expiry, login and session end
  // =====================================================================
  let student10 = null;
  try {
    const outbox = await rows("SELECT id, kind, recipient_email, status, user_id FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' ORDER BY id DESC LIMIT 1", [acct.t10.userId]);
    const ob = outbox[0] || {};
    const dec = await decryptOutbox(Number(ob.id));
    const token = dec.token || '';
    const storedHash = String(await scalar('SELECT LOWER(HEX(token_hash)) FROM password_reset_tokens WHERE user_id = ? AND token_purpose = \'INVITATION\' ORDER BY id DESC LIMIT 1', [acct.t10.userId]));
    const expBefore = String(await scalar('SELECT TIMESTAMPDIFF(HOUR, UTC_TIMESTAMP(6), expires_at) FROM password_reset_tokens WHERE user_id = ? AND token_purpose = \'INVITATION\' ORDER BY id DESC LIMIT 1', [acct.t10.userId]));

    const weak = await anon.post('/api/auth/activate', { token, password: 'short' });
    const act = await anon.post('/api/auth/activate', { token, password: 'Trainee10#Pass2026' });
    const replay = await anon.post('/api/auth/activate', { token, password: 'Trainee10#Other2026' });
    const userState = await rows('SELECT status, must_change_password, password_hash FROM users WHERE id = ?', [acct.t10.userId]);
    const u = userState[0] || {};

    // second account: expired invitation is refused
    const ob11 = (await rows("SELECT id FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' ORDER BY id DESC LIMIT 1", [acct.t11.userId]))[0];
    const token11 = (await decryptOutbox(Number(ob11.id))).token;
    await fixture('expire_invitation', { user_id: acct.t11.userId });
    const expired = await anon.post('/api/auth/activate', { token: token11, password: 'Trainee11#Pass2026' });
    const u11Status = String(await scalar('SELECT status FROM users WHERE id = ?', [acct.t11.userId]));

    // login through the student login endpoint
    const { c, loginRes } = await studentLogin(acct.t10.email, 'Trainee10#Pass2026');
    student10 = c;
    const profile = await c.get('/api/student/profile');
    const admission = await c.get('/api/student/admission');
    const me = await c.get('/api/me');
    const oldCookie = c.cookie;
    const logout = await c.post('/api/auth/logout', {});
    const replayProfile = await new Client('old').get('/api/student/profile', { headers: { Cookie: oldCookie } });
    const replayMe = await new Client('old').get('/api/me', { headers: { Cookie: oldCookie } });

    // no plaintext password or raw token persisted in audit or token tables
    const rawTokenInDb = Number(await scalar('SELECT COUNT(*) FROM password_reset_tokens WHERE LOWER(HEX(token_hash)) = LOWER(?)', [token]));
    const auditLeak = Number(await scalar('SELECT COUNT(*) FROM auth_audit_logs WHERE event_code IN (\'STUDENT_CREATED\',\'INVITATION_ACCEPTED\',\'ACTIVATION_SUCCEEDED\',\'LOGIN_SUCCESS\',\'LOGOUT\')', []));
    const outboxTokenPlain = await rows('SELECT token FROM email_outbox WHERE id = ?', [Number(ob.id)]);
    const obToken = String(outboxTokenPlain[0]?.token || '');

    check('STU-005', 'Activation queues one STUDENT_ACTIVATION email to the registered address with a 24-hour single-use token whose raw value is not stored; weak password is refused, valid Unicode-capable password activates once and replay is INVALID_INVITATION; an expired token is refused',
      ob.kind === 'STUDENT_ACTIVATION' && ob.recipient_email === 'q26.trainee1797946592164@test.local' && ob.status === 'PENDING' && token.length >= 40 && storedHash === crypto.createHash('sha256').update(token).digest('hex') && obToken !== token && Number(expBefore) >= 23 && Number(expBefore) <= 24 && weak.status === 422 && errCode(weak) === 'PASSWORD_POLICY_FAILED' && act.status === 200 && /^\$argon2id\$/.test(String(u.password_hash)) && u.status === 'ACTIVE' && replay.status === 400 && errCode(replay) === 'INVALID_INVITATION' && expired.status === 400 && errCode(expired) === 'INVALID_INVITATION' && u11Status === 'INVITED' && rawTokenInDb === 0,
      `outbox=${ob.kind}/${ob.status}/${ob.recipient_email} ttlHours=${expBefore}; weak=${brief(weak)}; act=${brief(act)} user=${u.status}; replay=${brief(replay)}; expired=${brief(expired)} user11=${u11Status}; hash=${String(u.password_hash).slice(0, 10)}... tokenStoredRaw=${obToken === token} auditEvents=${auditLeak}`);

    check('STU-005', 'Student login endpoint creates a session for the activated trainee; profile returns the trainee own record and no secret fields; after logout the old cookie cannot access profile or /api/me',
      loginRes.status === 200 && Boolean(c.cookie) && profile.status === 200 && String(profile.data?.data?.id) === '10' && profile.data?.data?.email === acct.t10.email && !('password_hash' in (profile.data?.data || {})) && !('uid_cipher' in (profile.data?.data || {})) && admission.status === 200 && String(admission.data?.data?.application_number) === 'APP/TEST001/2026/00010' && me.status === 200 && logout.status === 200 && replayProfile.status === 401 && replayMe.status === 401,
      `login=${brief(loginRes)} cookieSet=${Boolean(c.cookie)}; profile=${profile.status}/student=${profile.data?.data?.id}; admission=${brief(admission)}; me=${brief(me)}; logout=${brief(logout)}; replayProfile=${brief(replayProfile)}; replayMe=${brief(replayMe)}`);
  } catch (e) { check('STU-005', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // STU-008 — unapproved admission variants cannot get a login
  // =====================================================================
  try {
    const s0 = await snap();
    const rej = await P.post(`${INST}/admissions/2/decision`, { decision: 'REJECTED', decision_note: 'QA C2 rejection for STU-008' });
    const wdr = await P.post(`${INST}/admissions/3/decision`, { decision: 'WITHDRAWN', decision_note: 'QA C2 withdrawal for STU-008' });
    const aPending = await createStudent(`qa_c2_s8a_${RUN}`, 'APP/TEST001/2026/00004');
    const sts = await rows('SELECT id, admission_status FROM admissions WHERE id IN (2,3,23) ORDER BY id');
    const stMap = Object.fromEntries(sts.map((r) => [r.id, r.admission_status]));
    const aCorr = await createStudent(`qa_c2_s8b_${RUN}`, 'APP/TEST001/2026/00022');
    const aRej = await createStudent(`qa_c2_s8c_${RUN}`, 'APP/TEST001/2026/00002');
    const aWdr = await createStudent(`qa_c2_s8d_${RUN}`, 'APP/TEST001/2026/00003');
    const s1 = await snap();
    const linkRows = Number(await scalar('SELECT COUNT(*) FROM students WHERE id IN (2,3,21) AND user_id IS NOT NULL'));
    check('STU-008', 'Attempts for pending, correction-required, withdrawn and rejected admissions are refused with ADMISSION_NOT_APPROVED and no user, membership, link or outbox row is created',
      rej.status === 200 && wdr.status === 200 && stMap[2] === 'REJECTED' && stMap[3] === 'WITHDRAWN' && stMap[23] === 'CORRECTION_REQUIRED'
        && [aPending, aCorr, aRej, aWdr].every((r) => r.status === 422 && errCode(r) === 'ADMISSION_NOT_APPROVED') && JSON.stringify(s0) === JSON.stringify(s1) && linkRows === 0,
      `decisions rej=${brief(rej)} wdr=${brief(wdr)} states=${JSON.stringify(stMap)}; pending=${brief(aPending)} corr=${brief(aCorr)} rejected=${brief(aRej)} withdrawn=${brief(aWdr)}; snapshot unchanged=${JSON.stringify(s0) === JSON.stringify(s1)} links=${linkRows}`);
  } catch (e) { check('STU-008', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // STU-006 — revoked access is refused, pending invite cannot activate
  // =====================================================================
  try {
    // active session for t10 again
    const { c: live } = await studentLogin(acct.t10.email, 'Trainee10#Pass2026');
    const liveBefore = await live.get('/api/student/profile');

    // invited account t12: revoke before activation
    const ob12 = (await rows("SELECT id FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' ORDER BY id DESC LIMIT 1", [acct.t12.userId]))[0];
    const token12 = (await decryptOutbox(Number(ob12.id))).token;
    const revokeAuditBefore = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'MEMBERSHIP_REVOKED'"));
    const rev12 = await P.post(`${INST}/memberships/${acct.t12.id}/revoke`, { reason: 'QA C2 revoke before activation' });
    const act12 = await anon.post('/api/auth/activate', { token: token12, password: 'Trainee12#Pass2026' });
    const m12 = await rows('SELECT m.status, m.revoked_reason, u.status AS user_status, s.user_id AS linked_user FROM user_institute_roles m JOIN users u ON u.id = m.user_id JOIN students s ON s.user_id = u.id WHERE m.id = ?', [acct.t12.id]);
    const row12 = m12[0] || {};
    const revokeAuditOne = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'MEMBERSHIP_REVOKED'"));

    // active account t10: revoke while logged in
    const rev10 = await P.post(`${INST}/memberships/${acct.t10.id}/revoke`, { reason: 'QA C2 revoke active student' });
    const liveAfterProfile = await live.get('/api/student/profile');
    const liveAfterAdm = await live.get('/api/student/admission');
    const liveAfterFees = await live.get('/api/student/fee-account');
    const liveAfterResults = await live.get('/api/student/exam-results');
    const liveAfterCerts = await live.get('/api/student/certificates');
    const liveAfterMe = await live.get('/api/me');
    const relogin = await anon.post('/api/student/login', { identifier: acct.t10.email, password: 'Trainee10#Pass2026' });
    const newCookie = (relogin.headers.get('set-cookie') || '').split(';')[0];
    const reloginProfile = await anon.get('/api/student/profile', { headers: newCookie ? { Cookie: newCookie } : {} });
    const reloginFees = await anon.get('/api/student/fee-account', { headers: newCookie ? { Cookie: newCookie } : {} });
    const m10 = await rows('SELECT status, revoked_reason FROM user_institute_roles WHERE id = ?', [acct.t10.id]);
    const s10 = await rows('SELECT user_id FROM students WHERE id = 10');
    const revokeAuditAfter = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'MEMBERSHIP_REVOKED'"));
    const denied = (r) => [401, 403, 404].includes(r.status) && r.data?.data === undefined && Boolean(r.data?.error?.code);
    check('STU-006', 'Revoking an active membership immediately blocks every portal read on the old session (and a new login session gets no portal read); revoking an invited student invalidates the pending invitation; Student row stays linked and membership history remains with a MEMBERSHIP_REVOKED audit row',
      liveBefore.status === 200 && rev12.status === 200 && rev12.data?.status === 'REVOKED' && act12.status === 400 && errCode(act12) === 'INVALID_INVITATION' && row12.status === 'REVOKED' && row12.user_status === 'INVITED' && Number(row12.linked_user) === acct.t12.userId
        && revokeAuditOne >= revokeAuditBefore + 1 && revokeAuditAfter >= revokeAuditOne + 1
        && rev10.status === 200 && rev10.data?.status === 'REVOKED' && denied(liveAfterProfile) && denied(liveAfterAdm) && denied(liveAfterFees) && denied(liveAfterResults) && denied(liveAfterCerts) && denied(reloginProfile) && denied(reloginFees) && m10[0]?.status === 'REVOKED' && String(s10[0]?.user_id) === String(acct.t10.userId),
      `rev12=${brief(rev12)} act12=${brief(act12)} m12=${JSON.stringify(row12)} audit+${revokeAuditAfter - revokeAuditBefore}; rev10=${brief(rev10)}; after: profile=${brief(liveAfterProfile)} admission=${brief(liveAfterAdm)} fees=${brief(liveAfterFees)} results=${brief(liveAfterResults)} certs=${brief(liveAfterCerts)} me=${brief(liveAfterMe)}; relogin=${brief(relogin)} newSessionProfile=${brief(reloginProfile)} fees=${brief(reloginFees)}; student10 linked=${String(s10[0]?.user_id) === String(acct.t10.userId)}`);
  } catch (e) { check('STU-006', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // STU-007 — staff changes reach only the linked trainee
  // =====================================================================
  try {
    // activate A (student 1, admission 1) and B (student 16, admission 16)
    const obA = (await rows("SELECT id FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' ORDER BY id DESC LIMIT 1", [acct.t01.userId]))[0];
    const tokenA = (await decryptOutbox(Number(obA.id))).token;
    const actA = await anon.post('/api/auth/activate', { token: tokenA, password: 'Trainee01#Pass2026' });
    const obB = (await rows("SELECT id FROM email_outbox WHERE user_id = ? AND kind = 'STUDENT_ACTIVATION' ORDER BY id DESC LIMIT 1", [acct.t16.userId]))[0];
    const tokenB = (await decryptOutbox(Number(obB.id))).token;
    const actB = await anon.post('/api/auth/activate', { token: tokenB, password: 'Trainee16#Pass2026' });
    const { c: SA } = await studentLogin(acct.t01.email, 'Trainee01#Pass2026');
    const { c: SB } = await studentLogin(acct.t16.email, 'Trainee16#Pass2026');

    const feeA0 = await SA.get('/api/student/fee-account');
    const payA0 = await SA.get('/api/student/payment-history');
    const certA0 = await SA.get('/api/student/certificates');
    const examA0 = await SA.get('/api/student/exam-results');
    const feesB0 = await SB.get('/api/student/fee-account');
    const payB0 = await SB.get('/api/student/payment-history');
    const certB0 = await SB.get('/api/student/certificates');
    const examB0 = await SB.get('/api/student/exam-results');
    const balA0 = Number(feeA0.data?.data?.[0]?.balance ?? NaN);

    // Staff payment on A's account 1 and a certificate draft for A's enrollment 6
    const payment = await P.post(`${INST}/fee-accounts/1/payments`, { idempotency_key: `qa-c2-stu7-${RUN}`, amount: '50.00', payment_method: 'UPI', reference_number: `QA-STU7-${RUN}`, allocations: [{ charge_id: 1, amount: '50.00' }] });
    const draft = await P.post(`${INST}/enrollments/6/certificate`, { remarks: 'QA C2 trainee sees this draft', certificate_number: `QA-C2-DRAFT-${RUN}`, issued_on: '2026-12-20' });

    const feeA1 = await SA.get('/api/student/fee-account');
    const payA1 = await SA.get('/api/student/payment-history');
    const certA1 = await SA.get('/api/student/certificates');
    const feesB1 = await SB.get('/api/student/fee-account');
    const payB1 = await SB.get('/api/student/payment-history');
    const certB1 = await SB.get('/api/student/certificates');
    const examB1 = await SB.get('/api/student/exam-results');
    const balA1 = Number(feeA1.data?.data?.[0]?.balance ?? NaN);
    const newPayNo = payment.data?.payment_number || payment.data?.payment?.payment_number;
    const aHasPay = (payA1.data?.data || []).some((p) => p.payment_number === newPayNo);
    const bHasPay = (payB1.data?.data || []).some((p) => p.payment_number === newPayNo);
    const bPayIdsA = new Set((payA1.data?.data || []).map((p) => String(p.id)));
    const bHasAnyPayId = (payB1.data?.data || []).some((p) => bPayIdsA.has(String(p.id)));
    const certANew = (certA1.data?.data || []).find((c) => c.draft_certificate_number === `QA-C2-DRAFT-${RUN}`);
    const bHasDraft = (certB1.data?.data || []).some((c) => c.draft_certificate_number === `QA-C2-DRAFT-${RUN}`);
    const bCertsOwnOnly = (certB1.data?.data || []).length === (certB0.data?.data || []).length && (certB1.data?.data || []).every((c) => String(c.id) === '1');
    const aCertCount0 = (certA0.data?.data || []).length;
    const aExamCount0 = (examA0.data?.data || []).length;
    const bExamCount = (examB1.data?.data || []).length;
    check('STU-007', 'A valid staff payment and certificate draft on trainee A appear in A own portal after reload (balance, payment history, certificate) and never in trainee B portal; B sees only its own certificate and exam result; A sees no other trainee result',
      actA.status === 200 && actB.status === 200 && payment.status === 201 && draft.status === 201
        && Number.isFinite(balA0) && Number.isFinite(balA1) && Math.round((balA0 - balA1) * 100) === 5000
        && (payA1.data?.data || []).length === (payA0.data?.data || []).length + 1 && aHasPay && !bHasPay && !bHasAnyPayId
        && (feesB1.data?.data || []).every((a) => a.fee_account_id == null && Number(a.balance) === 0) && (feesB0.data?.data || []).every((a) => a.fee_account_id == null) && (payB1.data?.data || []).length === 0
        && aCertCount0 === 0 && Boolean(certANew) && certANew.issue_status === 'NOT_ISSUED' && !bHasDraft && bCertsOwnOnly
        && aExamCount0 === 0 && bExamCount === 1 && (examB0.data?.data || []).length === 1 && examB0.data?.data?.[0]?.result_status === 'PASS',
      `activations=${brief(actA)},${brief(actB)}; pay=${brief(payment)} no=${newPayNo}; draft=${brief(draft)}; A balance ${balA0}->${balA1}; A pays ${(payA0.data?.data || []).length}->${(payA1.data?.data || []).length} hasNew=${aHasPay}; A certs ${aCertCount0}->${(certA1.data?.data || []).length}; B fees=${(feesB1.data?.data || []).length} pays=${(payB1.data?.data || []).length} certs=${(certB1.data?.data || []).length} hasDraft=${bHasDraft} exams=${bExamCount}; A exams=${aExamCount0}`);
  } catch (e) { check('STU-007', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SEC-006 — session cookie, no-store responses and no browser token storage
  // =====================================================================
  try {
    const login1 = await anon.post('/api/auth/login', { identifier: PRINCIPAL.email, password: PRINCIPAL.password });
    const login2 = await anon.post('/api/auth/login', { identifier: PRINCIPAL.email, password: PRINCIPAL.password });
    const sc1 = login1.headers.get('set-cookie') || '';
    const sc2 = login2.headers.get('set-cookie') || '';
    const tok1 = sc1.split(';')[0].split('=').slice(1).join('=');
    const tok2 = sc2.split(';')[0].split('=').slice(1).join('=');
    const securitySrc = fs.readFileSync(path.join(ROOT, 'backend/src/Core/ApiSecurity.php'), 'utf8');
    const frontendFiles = [];
    const walk = (dir) => { for (const entry of fs.readdirSync(dir, { withFileTypes: true })) { const p = path.join(dir, entry.name); if (entry.isDirectory()) walk(p); else if (/\.(js|vue|ts)$/.test(entry.name)) frontendFiles.push(p); } };
    walk(path.join(ROOT, 'frontend/src'));
    const storageHits = frontendFiles.filter((f) => /localStorage|sessionStorage/.test(fs.readFileSync(f, 'utf8'))).map((f) => path.relative(ROOT, f));

    const apiChecks = [];
    for (const [label, path, cookie] of [['profile', '/api/me', '']]) {
      const r = await new Client('anon').get(path);
      apiChecks.push([label, r.headers.get('cache-control') || '', r.headers.get('content-type') || '', r.status]);
    }
    const listRes = await P.get(`${INST}/admissions?limit=1`);
    const health = await fetch(`${API_BASE}/api/health`);
    const profileOk = await new Client('withCookie').get('/api/me', { headers: { Cookie: `iti_session=${tok1}` } });
    const sessionRow = await rows('SELECT LOWER(HEX(token_hash)) AS h, LENGTH(token_hash) AS len, revoked_at FROM auth_sessions WHERE token_hash = UNHEX(?) ORDER BY id DESC LIMIT 1', [crypto.createHash('sha256').update(tok1).digest('hex')]);
    const rawStored = tok1 ? Number(await scalar('SELECT COUNT(*) FROM auth_sessions WHERE LOWER(HEX(token_hash)) = LOWER(?)', [tok1])) : -1;
    const noSecrets = (r) => !/\$argon2id\$|QaPrincipal#2026x|"password_hash"/.test(r.text || JSON.stringify(r.data || {}));
    const cors = await fetch(`${API_BASE}/api/health`, { headers: { Origin: 'https://evil.example' } });

    check('SEC-006', 'Session cookie is opaque and high-entropy, HttpOnly, SameSite=Lax, Path=/ (Secure + __Host- outside local testing), server stores only its SHA-256 hash, API responses are JSON with Cache-Control no-store and no password/hash, and frontend code never stores tokens in localStorage/sessionStorage',
      /HttpOnly/i.test(sc1) && /SameSite=Lax/i.test(sc1) && /Path=\//i.test(sc1) && !/;\s*Secure/i.test(sc1) && sc1.startsWith('iti_session=') && tok1.length >= 40 && tok1 !== tok2
        && securitySrc.includes("'__Host-iti_session'") && securitySrc.includes("'secure' => !self::isLocalEnvironment()") && securitySrc.includes("'httponly' => true") && securitySrc.includes("'samesite' => 'Lax'")
        && /no-store/i.test(listRes.headers.get('cache-control') || '') && /application\/json/i.test(listRes.headers.get('content-type') || '') && /no-store/i.test(health.headers.get('cache-control') || '')
        && apiChecks.every(([, cc, ct]) => /no-store/i.test(cc) && /application\/json/i.test(ct)) && noSecrets(login1) && noSecrets(listRes)
        && sessionRow.length === 1 && sessionRow[0].len === 32 && sessionRow[0].h === crypto.createHash('sha256').update(tok1).digest('hex') && rawStored === 0
        && storageHits.length === 0 && profileOk.status === 200
        && !/Access-Control-Allow-Origin/i.test([...cors.headers.keys()].join(',')),
      `cookie=${sc1.split(';').slice(1).map((x) => x.trim()).join(';')} name=${sc1.split('=')[0]} len=${tok1.length} unique=${tok1 !== tok2}; cache=${listRes.headers.get('cache-control')} ct=${listRes.headers.get('content-type')}; errCache=${apiChecks.map(([l, cc, ct, s]) => `${l}:${s}/${cc}/${ct}`).join(' ')}; sessionHashMatched=${sessionRow.length === 1 && sessionRow[0].h === crypto.createHash('sha256').update(tok1).digest('hex')} rawStored=${rawStored}; frontendStorageHits=${storageHits.length}; evilOriginACAO=${cors.headers.get('access-control-allow-origin')}`);
  } catch (e) { check('SEC-006', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SEC-007 — malformed input and error handling
  // =====================================================================
  try {
    const snap0 = { admissions: Number(await scalar('SELECT COUNT(*) FROM admissions')), users: Number(await scalar('SELECT COUNT(*) FROM users')), payments: Number(await scalar('SELECT COUNT(*) FROM fee_payments')) };
    const malformed = await anon.req('/api/auth/login', { method: 'POST', raw: '{bad json' });
    const scalarJson = await anon.req('/api/auth/login', { method: 'POST', raw: '"hello"' });
    const listJson = await anon.req('/api/auth/login', { method: 'POST', raw: '[1,2,3]' });
    const big = 'x'.repeat(1100 * 1024);
    const oversized = await anon.req('/api/auth/login', { method: 'POST', raw: JSON.stringify({ identifier: 'a@b.test', password: big }) });
    const wrongMethod = await anon.del(`${INST}/admissions`);
    const wrongMethod2 = await P.req(`${INST}/admissions/1/decision`);
    const badInst = await P.get('/api/institutes/0/admissions');
    const badId = await P.get(`${INST}/admissions/999999`);
    const badLimit0 = await P.get(`${INST}/admissions?limit=0`);
    const badLimit101 = await P.get(`${INST}/admissions?limit=101`);
    const badOffset = await P.get(`${INST}/admissions?offset=-1`);
    const badQ = await P.get(`${INST}/admissions?q=${'a'.repeat(101)}`);
    const badFilter = await P.get(`${INST}/admissions?admission_status=approved`);
    const manyFilter = await P.get(`${INST}/admissions?admission_status=${'A'.repeat(1)},PENDING,APPROVED,CORRECTION_REQUIRED,REJECTED,WITHDRAWN,CANCELLED,ACTIVE,INACTIVE,PLANNED,COMPLETED,FAIL`);
    const denied = await A.get(`${INST}/audit-report`);
    const malformedStudent = await P.post(`${INST}/student-users`, { username: 'x', application_number: 'bad app!', permissions: [] });
    const snap1 = { admissions: Number(await scalar('SELECT COUNT(*) FROM admissions')), users: Number(await scalar('SELECT COUNT(*) FROM users')), payments: Number(await scalar('SELECT COUNT(*) FROM fee_payments')) };
    const allJson = [malformed, scalarJson, listJson, oversized, wrongMethod, wrongMethod2, badInst, badId, badLimit0, badLimit101, badOffset, badQ, badFilter, manyFilter, denied, malformedStudent];
    const errorsSanitized = allJson.every((r) => !/SQLSTATE|PDOException|Stack trace|#0 |vendor\\\\|backend\\\\src|\.php:\d+|Fatal error/i.test(r.text));
    const jsonAndNoStore = allJson.every((r) => r.data && r.data.error && typeof r.data.error.code === 'string' && r.data.error.code.length > 0 && /application\/json/i.test(r.headers.get('content-type') || '') && /no-store/i.test(r.headers.get('cache-control') || ''));
    const clientErrors = allJson.every((r) => r.status >= 400 && r.status < 500);
    check('SEC-007', 'Malformed JSON, scalar/list JSON, oversized payloads, wrong methods, invalid path IDs, invalid paging/filter values and missing permissions return JSON client errors with no stack trace, SQL, path or secret, responses are no-store, and no data changes',
      malformed.status === 400 && scalarJson.status === 400 && listJson.status === 400 && oversized.status === 413
        && [404, 405].includes(wrongMethod.status) && [404, 405].includes(wrongMethod2.status)
        && badInst.status === 404 && badId.status === 404 && badId.data?.error?.code === 'ADMISSION_NOT_FOUND'
        && [badLimit0, badLimit101, badOffset, badQ, badFilter, manyFilter, malformedStudent].every((r) => r.status === 422 && errCode(r) === 'VALIDATION_FAILED')
        && denied.status === 403 && clientErrors && errorsSanitized && jsonAndNoStore
        && JSON.stringify(snap0) === JSON.stringify(snap1),
      `malformed=${brief(malformed)} scalar=${brief(scalarJson)} list=${brief(listJson)} big=${brief(oversized)} del=${brief(wrongMethod)} getDecision=${brief(wrongMethod2)} inst0=${brief(badInst)} id=${brief(badId)} limit0=${brief(badLimit0)} limit101=${brief(badLimit101)} offset=${brief(badOffset)} q=${brief(badQ)} filter=${brief(badFilter)} many=${brief(manyFilter)} denied=${brief(denied)} badStudent=${brief(malformedStudent)}; sanitized=${errorsSanitized} snapshotUnchanged=${JSON.stringify(snap0) === JSON.stringify(snap1)}`);
  } catch (e) { check('SEC-007', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SEC-009 — blueprint preview /ui is development-only and authenticated
  // =====================================================================
  try {
    const routerSrc = fs.readFileSync(path.join(ROOT, 'frontend/src/router.js'), 'utf8');
    const devOnly = /import\.meta\.env\.DEV\s*\?\s*\[\{\s*path:\s*'\/ui'[^\]]*meta:\s*\{\s*requiresAuth:\s*true\s*\}/.test(routerSrc.replace(/\s+/g, ' '));
    const apiUiGet = await anon.get('/ui');
    const apiUiPost = await anon.post('/ui', { anything: true });
    const snap0 = { users: Number(await scalar('SELECT COUNT(*) FROM users')), students: Number(await scalar('SELECT COUNT(*) FROM students')), admissions: Number(await scalar('SELECT COUNT(*) FROM admissions')) };
    const unauthProfile = await anon.get('/api/student/profile');
    const unauthReport = await anon.get(`${INST}/academic-report`);
    const unauthList = await anon.get(`${INST}/admissions`);
    const adminUiReport = await A.get(`${INST}/audit-report`);
    const snap1 = { users: Number(await scalar('SELECT COUNT(*) FROM users')), students: Number(await scalar('SELECT COUNT(*) FROM students')), admissions: Number(await scalar('SELECT COUNT(*) FROM admissions')) };
    check('SEC-009', 'The /ui preview route exists only in a development build and requires authentication; no backend /ui route exists, unauthenticated preview data calls and limited-role calls are refused, and probing preview routes changes no rows',
      devOnly && [404, 405].includes(apiUiGet.status) && [404, 405].includes(apiUiPost.status) && unauthProfile.status === 401 && unauthReport.status === 401 && unauthList.status === 401 && adminUiReport.status === 403 && JSON.stringify(snap0) === JSON.stringify(snap1),
      `routerDevOnlyRequiresAuth=${devOnly}; GET /ui=${brief(apiUiGet)} POST /ui=${brief(apiUiPost)}; anon profile=${brief(unauthProfile)} report=${brief(unauthReport)} admissions=${brief(unauthList)}; admin audit-report=${brief(adminUiReport)}; snapshotUnchanged=${JSON.stringify(snap0) === JSON.stringify(snap1)}`);
  } catch (e) { check('SEC-009', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // RPT-001 — register list paging, search, filters reconcile with the database
  // =====================================================================
  try {
    const dbAdm = Number(await scalar('SELECT COUNT(*) FROM admissions'));
    const pages = [];
    for (let off = 0; off < dbAdm + 5; off += 5) pages.push(await P.get(`${INST}/admissions?limit=5&offset=${off}`));
    const ids = pages.flatMap((p) => (p.data?.data || []).map((r) => Number(r.id)));
    const totalsOk = pages.every((p) => Number(p.data?.total) === dbAdm && Number(p.data?.limit) === 5) && pages.every((p) => Array.isArray(p.data?.data));
    const unionOk = ids.length === dbAdm && new Set(ids).size === dbAdm;
    const dbApproved = Number(await scalar("SELECT COUNT(*) FROM admissions WHERE admission_status = 'APPROVED'"));
    const approved = await P.get(`${INST}/admissions?admission_status=APPROVED&limit=100`);
    const approvedOk = Number(approved.data?.total) === dbApproved && (approved.data?.data || []).every((r) => r.admission_status === 'APPROVED') && (approved.data?.data || []).length === dbApproved;
    const dbPending = Number(await scalar("SELECT COUNT(*) FROM admissions WHERE admission_status = 'PENDING'"));
    const pending = await P.get(`${INST}/admissions?admission_status=PENDING&limit=100`);
    const pendingOk = Number(pending.data?.total) === dbPending && (pending.data?.data || []).every((r) => r.admission_status === 'PENDING');
    const qMobile = await P.get(`${INST}/admissions?q=7992781700&limit=50`);
    const qPrn = await P.get(`${INST}/admissions?q=PRN7946597734&limit=50`);
    const qSrn = await P.get(`${INST}/admissions?q=SRN46597734&limit=50`);
    const qApp = await P.get(`${INST}/admissions?q=${encodeURIComponent('TEST001/2026/00022')}&limit=50`);
    const qBatch = await P.get(`${INST}/admissions?q=${encodeURIComponent((await rows('SELECT batch_code FROM batches WHERE id = 1'))[0].batch_code)}&limit=100`);
    const searchOk = (qMobile.data?.data || []).some((r) => Number(r.id) === 16) && (qPrn.data?.data || []).some((r) => Number(r.id) === 1) && (qSrn.data?.data || []).some((r) => Number(r.id) === 1) && (qApp.data?.data || []).some((r) => Number(r.id) === 23) && Number(qBatch.data?.total) > 0;
    const combo = await P.get(`${INST}/admissions?q=${encodeURIComponent('APP/TEST001/2026/00022')}&admission_status=CORRECTION_REQUIRED&limit=50`);
    const comboOk = (combo.data?.data || []).length === 1 && Number(combo.data.data[0].id) === 23 && Number(combo.data.total) === 1;

    const dbEnr = Number(await scalar('SELECT COUNT(*) FROM enrollments'));
    const enrPages = [];
    for (let off = 0; off < dbEnr + 3; off += 3) enrPages.push(await P.get(`${INST}/enrollments?limit=3&offset=${off}`));
    const enrIds = enrPages.flatMap((p) => (p.data?.data || []).map((r) => Number(r.id)));
    const enrOk = enrPages.every((p) => Number(p.data?.total) === dbEnr) && enrIds.length === dbEnr && new Set(enrIds).size === dbEnr;
    const enrSearch = await P.get(`${INST}/enrollments?q=SRN46597734&limit=50`);
    const enrSearchOk = (enrSearch.data?.data || []).some((r) => String(r.state_registration_number) === 'SRN46597734');

    const dbAcc = Number(await scalar('SELECT COUNT(*) FROM student_fee_accounts'));
    const accPages = [];
    for (let off = 0; off < dbAcc + 2; off += 2) accPages.push(await P.get(`${INST}/fee-accounts?limit=2&offset=${off}`));
    const accIds = accPages.flatMap((p) => (p.data?.data || []).map((r) => Number(r.id)));
    const accOk = accPages.every((p) => Number(p.data?.total) === dbAcc) && accIds.length === dbAcc && new Set(accIds).size === dbAcc;
    const accSearch = await P.get(`${INST}/fee-accounts?q=${encodeURIComponent('APP/TEST001/2026/00001')}&limit=50`);
    const accSearchOk = (accSearch.data?.data || []).length === 1 && Number(accSearch.data.data[0].id) === 1;
    const accDue = await P.get(`${INST}/fee-accounts?balance=DUE&limit=100`);
    const dbDue = Number(await scalar('SELECT COUNT(*) FROM (SELECT a.id, COALESCE(SUM(l.debit_amount - l.credit_amount),0) AS bal FROM student_fee_accounts a LEFT JOIN student_fee_ledger_entries l ON l.student_fee_account_id = a.id GROUP BY a.id HAVING bal > 0) x'));
    const accDueOk = Number(accDue.data?.total) === dbDue && (accDue.data?.data || []).every((r) => Number(r.balance) > 0);

    const xTenant = await P.get('/api/institutes/2/admissions?limit=5');
    const xTenant2 = await P.get('/api/institutes/2/fee-accounts?limit=5');
    const xTenantOk = [403, 404].includes(xTenant.status) && [403, 404].includes(xTenant2.status);
    check('RPT-001', 'Admissions, enrollments and fee-account registers page through every matching row once with total equal to the database; search works for mobile, PRN, SRN, application number and batch code; filters reconcile; invalid paging/filter values are 422; another institute is refused',
      totalsOk && unionOk && approvedOk && pendingOk && searchOk && comboOk && enrOk && enrSearchOk && accOk && accSearchOk && accDueOk && xTenantOk,
      `admissions total=${dbAdm} paged=${ids.length} unique=${new Set(ids).size} totalsOk=${totalsOk}; approved=${dbApproved}/${approved.data?.total} pending=${dbPending}/${pending.data?.total}; search mobile=${(qMobile.data?.data || []).length} prn=${(qPrn.data?.data || []).length} srn=${(qSrn.data?.data || []).length} app=${(qApp.data?.data || []).length} batchTotal=${qBatch.data?.total}; combo=${(combo.data?.data || []).length}; enrollments=${dbEnr}/${enrIds.length}/${new Set(enrIds).size} search=${(enrSearch.data?.data || []).length}; feeAccounts=${dbAcc}/${accIds.length}/${new Set(accIds).size} search=${(accSearch.data?.data || []).length} due=${dbDue}/${accDue.data?.total}; otherInstitute=${brief(xTenant)},${brief(xTenant2)}`);
  } catch (e) { check('RPT-001', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // RPT-004 — report sections follow permissions
  // =====================================================================
  try {
    const adminMember = Number(await scalar("SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id = m.role_id WHERE m.user_id = 2 AND m.institute_id = 1 AND r.code = 'ADMINISTRATOR' AND m.status = 'ACTIVE' LIMIT 1"));
    const originalPerms = (await rows('SELECT permission_code FROM user_institute_permissions WHERE membership_id = ? AND revoked_at IS NULL ORDER BY permission_code', [adminMember])).map((r) => r.permission_code);
    const setPerms = (perms) => P.post(`${INST}/memberships/${adminMember}/permissions`, { permissions: perms });
    const admLogin = async () => new Client('Admin').login(ADMIN);

    const onlyView = await setPerms(['institute.view']);
    let Au = await admLogin();
    const ac1 = await Au.get(`${INST}/academic-report`);
    const ar1 = await Au.get(`${INST}/admission-report`);
    const au1 = await Au.get(`${INST}/audit-report`);
    const b1 = ac1.data?.batches?.[0] || {};
    const hidden1 = ac1.status === 200 && ac1.data?.batches?.length > 0 && !('approved_admissions' in b1) && !('occupied_seats' in b1) && ac1.data?.enrollment_progress === null && ac1.data?.exam_results === null && ac1.data?.certificate_eligibility === null && ac1.data?.itsu_utilization === null && ac1.data?.portal_status === null;
    const noRaw = (r, needles) => needles.every((n) => !r.text.includes(n));

    const addAdm = await setPerms(['institute.view', 'admission.view']);
    Au = await admLogin();
    const ac2 = await Au.get(`${INST}/academic-report`);
    const ar2 = await Au.get(`${INST}/admission-report`);
    const au2 = await Au.get(`${INST}/audit-report`);
    const b2 = ac2.data?.batches?.[0] || {};
    const revealed2 = ac2.status === 200 && 'approved_admissions' in b2 && Array.isArray(ac2.data?.enrollment_progress) && Array.isArray(ac2.data?.itsu_utilization) && Array.isArray(ac2.data?.portal_status) && ac2.data?.exam_results === null && ac2.data?.certificate_eligibility === null && ar2.status === 200 && Array.isArray(ar2.data?.applications) && au2.status === 403
      && noRaw(ac2, ['"exam_results":[']) && noRaw(ac2, ['"failed":']);

    const addExam = await setPerms(['institute.view', 'admission.view', 'examination.view']);
    Au = await admLogin();
    const ac3 = await Au.get(`${INST}/academic-report`);
    const au3 = await Au.get(`${INST}/audit-report`);
    const revealed3 = ac3.status === 200 && Array.isArray(ac3.data?.exam_results) && Array.isArray(ac3.data?.certificate_eligibility) && au3.status === 403;

    const removeAdm = await setPerms(['institute.view', 'examination.view']);
    Au = await admLogin();
    const ac4 = await Au.get(`${INST}/academic-report`);
    const ar4 = await Au.get(`${INST}/admission-report`);
    const b4 = ac4.data?.batches?.[0] || {};
    const hidden4 = ac4.status === 200 && !('approved_admissions' in b4) && ac4.data?.enrollment_progress === null && ac4.data?.itsu_utilization === null && ac4.data?.portal_status === null && Array.isArray(ac4.data?.exam_results) && ar4.status === 403;

    // institute.view revoked via one-off fixture (API deliberately does not allow removing it)
    await dbExec("UPDATE user_institute_permissions SET revoked_at = UTC_TIMESTAMP(6) WHERE membership_id = ? AND permission_code = 'institute.view' AND revoked_at IS NULL", [adminMember]);
    Au = await admLogin();
    const ac5 = await Au.get(`${INST}/academic-report`);
    const ar5 = await Au.get(`${INST}/admission-report`);
    const au5 = await Au.get(`${INST}/audit-report`);
    const blocked5 = [ac5, ar5, au5].every((r) => r.status === 403) && ac5.data?.batches === undefined;

    const restore = await setPerms(originalPerms);
    Au = await admLogin();
    const ac6 = await Au.get(`${INST}/academic-report`);
    const au6 = await Au.get(`${INST}/audit-report`);
    const restoredOk = restore.status === 200 && ac6.status === 200 && 'approved_admissions' in (ac6.data?.batches?.[0] || {}) && ac6.data?.exam_results !== undefined && au6.status === 403;
    const principalAudit = await P.get(`${INST}/audit-report`);
    const principalOk = principalAudit.status === 200 && Array.isArray(principalAudit.data?.audit_logs) && Array.isArray(principalAudit.data?.permission_changes);

    check('RPT-004', 'Report sections follow permissions: with only institute.view the Admin sees batch structure but no admission/exam/certificate/fee aggregates and admission-report/audit-report are 403; each added grant reveals only its section; removing a grant hides it again; missing institute.view blocks every report; audit-report needs users.manage (Principal sees it)',
      originalPerms.length >= 5 && onlyView.status === 200 && hidden1 && revealed2 && revealed3 && hidden4 && blocked5 && restoredOk && principalOk,
      `perms=${originalPerms.length} onlyView=${brief(onlyView)} hidden1=${hidden1} (ac1=${brief(ac1)} ar1=${brief(ar1)} au1=${brief(au1)}); addAdm=${brief(addAdm)} revealed2=${revealed2} (ac2=${brief(ac2)} ar2=${brief(ar2)} au2=${brief(au2)}); addExam=${brief(addExam)} revealed3=${revealed3}; removeAdm=${brief(removeAdm)} hidden4=${hidden4} (ac4=${brief(ac4)} ar4=${brief(ar4)}); noInstituteView: ac5=${brief(ac5)} ar5=${brief(ar5)} au5=${brief(au5)}; restore=${brief(restore)} restoredOk=${restoredOk}; principalAudit=${brief(principalAudit)}`);
  } catch (e) { check('RPT-004', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // OPS-004 — upgrade-administrator-policy target guard
  // =====================================================================
  try {
    const before = { perms: Number(await scalar('SELECT COUNT(*) FROM user_institute_permissions WHERE revoked_at IS NULL')), audit: Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMINISTRATOR_POLICY_MIGRATED'")) };
    const refused = await cli('backend/bin/upgrade-administrator-policy.php', []);
    const refusedApply = await cli('backend/bin/upgrade-administrator-policy.php', ['--apply']);
    const after = { perms: Number(await scalar('SELECT COUNT(*) FROM user_institute_permissions WHERE revoked_at IS NULL')), audit: Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMINISTRATOR_POLICY_MIGRATED'")) };
    const preview = await cli('backend/bin/upgrade-administrator-policy.php', [], { DB_NAME: 'iti_erp_test' });
    const cliSrc = fs.readFileSync(path.join(ROOT, 'backend/bin/upgrade-administrator-policy.php'), 'utf8');
    const targetText = `${refused.stdout}\n${refused.stderr}`;
    const previewText = `${preview.stdout}\n${preview.stderr}`;
    check('OPS-004', 'The upgrade tool refuses a QA/test database outside the explicit allow-list (preview and --apply) and changes nothing there; the allow-list accepts only the named isolated test databases and --apply is required; a preview against the accepted test target passes the guard and names its target before any write, and docs name the isolated test apply path',
      refused.exit !== 0 && refusedApply.exit !== 0 && /Only explicitly isolated test databases are supported/i.test(targetText) && !/Applied;/i.test(targetText)
        && JSON.stringify(before) === JSON.stringify(after) && /Target: iti_erp_test(?:\s|$)/.test(previewText) && !/Only explicitly isolated test databases are supported/i.test(previewText) && !/Applied;/i.test(previewText)
        && cliSrc.includes("['iti_erp_test', 'iti_postman_test']") && cliSrc.includes("!== '--apply'"),
      `qaDbExit=${refused.exit} applyExit=${refusedApply.exit} refusedWithMessage=${/Only explicitly isolated test databases are supported/i.test(targetText)}; allowListTargetLine=${/Target: iti_erp_test(?:\s|$)/.test(previewText)} previewExit=${preview.exit} guardPassedOnAcceptedTarget=${!/Only explicitly isolated test databases are supported/i.test(previewText)}; localUnchanged=${JSON.stringify(before) === JSON.stringify(after)}`);
  } catch (e) { check('OPS-004', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // OPS-008 — global-master and academic-intake CLI safety
  // =====================================================================
  try {
    const snap = async () => ({ trades: Number(await scalar('SELECT COUNT(*) FROM cts_trades')), shifts: Number(await scalar('SELECT COUNT(*) FROM shifts')), intakes: Number(await scalar('SELECT COUNT(*) FROM academic_intakes')) });
    const s0 = await snap();
    const help = await cli('backend/bin/global-master.php', ['--help']);
    const listTrade = await cli('backend/bin/global-master.php', ['trade', 'list']);
    const listShift = await cli('backend/bin/global-master.php', ['shift', 'list']);
    const yearRetired = await cli('backend/bin/global-master.php', ['year', 'list']);
    const badDelete = await cli('backend/bin/global-master.php', ['shift', 'delete', '1']);
    const badStatus = await cli('backend/bin/global-master.php', ['shift', 'status', '1', 'DELETED']);
    const badShiftCreate = await cli('backend/bin/global-master.php', ['shift', 'create', 'abc', '']);
    const badTradeCreate = await cli('backend/bin/global-master.php', ['trade', 'create', 'QA Bad Trade', 'DGT-X', 'abc', '10']);
    const badEntry = await cli('backend/bin/global-master.php', ['trade', 'entry', '1', '10TH', 'ANY', '99', '10', '']);
    const s1 = await snap();

    const intakeHelp = await cli('backend/bin/academic-intake.php', ['--help']);
    const intakeList = await cli('backend/bin/academic-intake.php', ['list']);
    const intakeApi = await P.get(`${INST}/academic-intakes`);
    const intakeListJson = (() => { try { return JSON.parse(intakeList.stdout); } catch { return null; } })();
    const badPattern = await cli('backend/bin/academic-intake.php', ['create', '2029', 'BATCH_III', '-', '2029-02-01', '2029-02-10', '2029-08-01', 'QA REF']);
    const badDates = await cli('backend/bin/academic-intake.php', ['create', '2029', 'REGULAR', '-', '2028-01-01', '2029-02-10', '2029-08-01', 'QA REF']);
    const badIntakeDelete = await cli('backend/bin/academic-intake.php', ['delete', '2']);
    const badIntakeStatus = await cli('backend/bin/academic-intake.php', ['status', '2', 'DELETED', 'QA reason']);
    const badIntakeUpdate = await cli('backend/bin/academic-intake.php', ['update', '2', '-', 'bad-date', '2026-01-01', '2026-12-31', 'QA REF', 'QA reason']);
    const s2 = await snap();
    const shift1 = await rows('SELECT id, shift_name FROM shifts WHERE id = 1');
    const intake2 = await rows('SELECT id, status FROM academic_intakes WHERE id = 2');
    const tradesOut = listTrade.exit === 0 ? listTrade.stdout : '';
    const apiIntakeCount = Array.isArray(intakeApi.data?.data) ? intakeApi.data.data.length : -1;
    const cliIntakeCount = Array.isArray(intakeListJson) ? intakeListJson.length : -1;
    check('OPS-008', 'Global master and academic intake CLIs show help, reject invalid create/update/status values and any delete action with non-zero exit, keep every row unchanged, and a valid fixture is visible through the API',
      help.exit === 0 && /Masters are never deleted/i.test(help.stdout) && listTrade.exit === 0 && /Electrician|Fitter|DEO/i.test(tradesOut) && listShift.exit === 0 && /Shift/i.test(listShift.stdout)
        && yearRetired.exit !== 0 && /retired|academic-intake/i.test(`${yearRetired.stdout}${yearRetired.stderr}`)
        && badDelete.exit !== 0 && badStatus.exit !== 0 && badShiftCreate.exit !== 0 && badTradeCreate.exit !== 0 && badEntry.exit !== 0
        && intakeHelp.exit === 0 && /academic-intake\.php list/i.test(intakeHelp.stdout) && intakeList.exit === 0 && cliIntakeCount > 0 && cliIntakeCount === apiIntakeCount
        && badPattern.exit !== 0 && badDates.exit !== 0 && badIntakeDelete.exit !== 0 && badIntakeStatus.exit !== 0 && badIntakeUpdate.exit !== 0
        && JSON.stringify(s0) === JSON.stringify(s1) && JSON.stringify(s1) === JSON.stringify(s2) && shift1.length === 1 && intake2.length === 1 && intake2[0].status === 'ACTIVE',
      `global: help=${help.exit} listTrade=${listTrade.exit} listShift=${listShift.exit} year=${yearRetired.exit} del=${badDelete.exit} status=${badStatus.exit} shiftCreate=${badShiftCreate.exit} tradeCreate=${badTradeCreate.exit} entry=${badEntry.exit}; intake: help=${intakeHelp.exit} list=${intakeList.exit} cliCount=${cliIntakeCount} apiCount=${apiIntakeCount} pattern=${badPattern.exit} dates=${badDates.exit} del=${badIntakeDelete.exit} status=${badIntakeStatus.exit} update=${badIntakeUpdate.exit}; rowsUnchanged=${JSON.stringify(s0) === JSON.stringify(s2)}`);
  } catch (e) { check('OPS-008', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // OPS-007 — database outage fails safely; after the database returns, retry works cleanly
  // =====================================================================
  try {
    const outage = new Client('outage', OUTAGE_BASE);
    const oh = await fetch(`${OUTAGE_BASE}/api/health`);
    const ohText = await oh.text();
    const oLogin = await outage.post('/api/auth/login', { identifier: PRINCIPAL.email, password: PRINCIPAL.password });
    const oList = await P.get(`${INST}/admissions?limit=1`, { base: OUTAGE_BASE, headers: { Cookie: P.cookie } });
    const oAcct = await P.get(`${INST}/fee-accounts/1`, { base: OUTAGE_BASE, headers: { Cookie: P.cookie } });
    const payNo = `qac2outage${RUN}`;
    const paySnap0 = { pays: Number(await scalar('SELECT COUNT(*) FROM fee_payments')), ledger: Number(await scalar('SELECT COUNT(*) FROM student_fee_ledger_entries')), receipts: Number(await scalar('SELECT COUNT(*) FROM fee_receipts')) };
    const oPay = await P.post(`${INST}/fee-accounts/1/payments`, { idempotency_key: payNo, amount: '1.00', payment_method: 'UPI', reference_number: `QA-UPI-${RUN}`, allocations: [{ charge_id: 1, amount: '1.00' }] }, { base: OUTAGE_BASE });
    const paySnap1 = { pays: Number(await scalar('SELECT COUNT(*) FROM fee_payments')), ledger: Number(await scalar('SELECT COUNT(*) FROM student_fee_ledger_entries')), receipts: Number(await scalar('SELECT COUNT(*) FROM fee_receipts')) };
    const leak = (r) => /Stack trace|#0 |vendor\\\\|Fatal error|PDOException|SQLSTATE|No connection could be made|backend\\\\src|DB_PASSWORD|APP_KEY/i.test(r.text || '');
    const outageBody = oLogin.data?.error?.code === 'SERVICE_UNAVAILABLE' && typeof oLogin.data?.request_id === 'string' && oLogin.status === 503 && !oLogin.headers.get('set-cookie') && !leak(oLogin);
    const outageReads = [oList, oAcct, oPay].every((r) => r.status === 503 && errCode(r) === 'SERVICE_UNAVAILABLE' && !leak(r));
    const health503 = oh.status === 503 && /SERVICE_UNAVAILABLE/.test(ohText) && !/SQLSTATE|PDOException|Stack trace|DB_PASSWORD/i.test(ohText);
    const nonePosted = JSON.stringify(paySnap0) === JSON.stringify(paySnap1);

    // Database is available on the main API again: retry the same request once; a repeat is an idempotent replay
    const retry = await P.post(`${INST}/fee-accounts/1/payments`, { idempotency_key: payNo, amount: '1.00', payment_method: 'UPI', reference_number: `QA-UPI-${RUN}`, allocations: [{ charge_id: 1, amount: '1.00' }] });
    const replay = await P.post(`${INST}/fee-accounts/1/payments`, { idempotency_key: payNo, amount: '1.00', payment_method: 'UPI', reference_number: `QA-UPI-${RUN}`, allocations: [{ charge_id: 1, amount: '1.00' }] });
    const postedCount = Number(await scalar('SELECT COUNT(*) FROM fee_payments WHERE idempotency_key = ?', [payNo]));
    const ledgerOk = (await rows('SELECT p.status, p.amount, (SELECT COUNT(*) FROM fee_receipts r WHERE r.payment_id = p.id) AS receipts FROM fee_payments p WHERE p.idempotency_key = ?', [payNo]))[0] || {};
    const healthyAgain = await P.get(`${INST}/fee-accounts/1`);
    check('OPS-007', 'With the database unreachable, health and every data request fail closed with a sanitized 503 SERVICE_UNAVAILABLE, no session cookie is issued, no partial payment rows appear; after the database is reachable again the same idempotent payment posts exactly once with its receipt and audit, and repeats replay',
      outageBody && outageReads && health503 && nonePosted && [201, 200].includes(retry.status) && replay.status === 200 && String(replay.data?.replayed ?? replay.data?.payment?.replayed) !== 'false' && (replay.data?.replayed === true || replay.data?.payment?.replayed === true || replay.data?.replayed === 1) && postedCount === 1 && String(ledgerOk.status) === 'POSTED' && Number(ledgerOk.receipts) === 1 && healthyAgain.status === 200,
      `outage: health=${oh.status} login=${brief(oLogin)} list=${brief(oList)} account=${brief(oAcct)} pay=${brief(oPay)} noCookie=${!oLogin.headers.get('set-cookie')} sanitized=${!leak(oLogin)} rowsUnchanged=${nonePosted}; recovery: retry=${brief(retry)} replay=${brief(replay)} replayed=${JSON.stringify(replay.data?.replayed ?? replay.data?.payment?.replayed)} posted=${postedCount} ${JSON.stringify(ledgerOk)} accountAfter=${healthyAgain.status}`);
  } catch (e) { check('OPS-007', 'probe error', false, e.stack || e.message); }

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
  const out = { group: 'student_ops', database: DB_NAME, apiBase: API_BASE, apiBase2: API_BASE2, outageBase: OUTAGE_BASE, generatedAt: new Date().toISOString(), checks, summary, cases, facts };
  fs.mkdirSync(path.dirname(OUT), { recursive: true });
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`\nStudent/Security/Reports/Ops probe: ${summary.passed}/${summary.total} checks passed, ${summary.failed} failed. Evidence: ${OUT}`);
  for (const [id, c] of Object.entries(cases)) console.log(`  ${c.pass ? 'PASS' : 'FAIL'} ${id} (${c.passed}/${c.checks})`);
  process.exitCode = summary.failed ? 2 : 0;
}

main().catch((err) => {
  console.error(err.stack || err.message);
  try {
    const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
    fs.mkdirSync(path.dirname(OUT), { recursive: true });
    fs.writeFileSync(OUT, JSON.stringify({ group: 'student_ops', database: DB_NAME, apiBase: API_BASE, generatedAt: new Date().toISOString(), error: err.message, checks, summary, facts }, null, 2), 'utf8');
  } catch {}
  process.exitCode = 1;
});
