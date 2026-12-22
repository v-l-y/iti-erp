/**
 * P0 probes for audit-report permission/domain filtering (RPT-005) and
 * atomic Principal handover (AUTH-013). Runs only on disposable QA DB.
 */
import fs from 'node:fs';
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_HANDOVER_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212m';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_HANDOVER_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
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
  async login(identifier = this.email) {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status} ${r.data?.error?.code || ''}`);
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp(); return r;
  }
  async refreshStepUp() { const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (r.status !== 200) throw new Error(`${this.label} step-up failed ${r.status} ${code(r)}`); this.stepUp = r.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
const feeEventPrefixes = ['FEE_'];
const feeHiddenExact = new Set(['DUE_DATE_CHANGED','CASH_DRAWER_OPENED','CASH_DRAWER_CLOSED','CASH_DRAWER_ADJUSTED','BULK_PAYMENT_POSTING_STARTED','BULK_WAIVER_REQUEST_STARTED','BULK_REFUND_REQUEST_STARTED','STUDENT_FEE_ACCOUNT_VIEW','STUDENT_PAYMENT_HISTORY_VIEW']);
const examHidden = new Set(['EXAM_ATTEMPT_RECORDED','EXAM_RESULT_CORRECTED','ENROLLMENT_REOPENED_AFTER_RESULT_CORRECTION','STUDENT_EXAM_RESULTS_VIEW']);
const certHidden = new Set(['CERTIFICATE_DRAFT_SAVED','CERTIFICATE_ISSUED','STUDENT_CERTIFICATE_VIEW']);
function isHiddenDomainEvent(event) { return feeEventPrefixes.some((p) => event.startsWith(p)) || feeHiddenExact.has(event) || examHidden.has(event) || certHidden.has(event); }

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();

  // RPT-005: report is gated by users.manage and domain permissions hide sensitive domains.
  const principalAudit = await p.get('/api/institutes/1/audit-report?limit=500');
  const baseLogs = principalAudit.data?.audit_logs || [];
  const baseFeeEvents = baseLogs.filter((x) => typeof x.event_code === 'string' && (x.event_code.startsWith('FEE_') || feeHiddenExact.has(x.event_code))).length;
  const adminWithoutManage = await a.get('/api/institutes/1/audit-report?limit=10');
  // users.manage is PRINCIPAL_ONLY, so the only legitimate holder is a Principal.
  // Simulate an invitation that granted only institute.view + users.manage by temporarily
  // revoking the other active Principal permission rows in the disposable QA DB.
  const principalMembershipId = Number(sql(`USE ${DB_NAME}; SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND m.user_id=${p.user.id} AND r.code='PRINCIPAL' AND m.status='ACTIVE' LIMIT 1;`));
  const permissionRows = sql(`USE ${DB_NAME}; SELECT id,permission_code FROM user_institute_permissions WHERE membership_id=${principalMembershipId} AND revoked_at IS NULL;`).split('\n').filter(Boolean).map((line) => line.split('\t'));
  const principalKeep = new Set(['institute.view','users.manage']);
  const revokedPermissionIds = permissionRows.filter((row) => !principalKeep.has(row[1])).map((row) => Number(row[0]));
  let limitedAudit, hiddenEventQuery, allowedEventQuery;
  try {
    if (revokedPermissionIds.length > 0) {
      sql(`USE ${DB_NAME}; UPDATE user_institute_permissions SET revoked_at=UTC_TIMESTAMP(6), revoked_by=${p.user.id} WHERE id IN (${revokedPermissionIds.join(',')});`);
    }
    limitedAudit = await p.get('/api/institutes/1/audit-report?limit=500');
    hiddenEventQuery = await p.get('/api/institutes/1/audit-report?event_code=FEE_PAYMENT_POSTED&limit=50');
    allowedEventQuery = await p.get('/api/institutes/1/audit-report?event_code=ADMISSION_APPROVED&limit=50');
  } finally {
    if (revokedPermissionIds.length > 0) {
      sql(`USE ${DB_NAME}; UPDATE user_institute_permissions SET revoked_at=NULL, revoked_by=NULL WHERE id IN (${revokedPermissionIds.join(',')});`);
    }
  }
  const limitedLogs = limitedAudit?.data?.audit_logs || [];
  const limitedSummary = limitedAudit?.data?.event_summary || [];
  const leakedLogs = limitedLogs.filter((x) => isHiddenDomainEvent(String(x.event_code || ''))).map((x) => x.event_code);
  const leakedSummary = limitedSummary.filter((x) => isHiddenDomainEvent(String(x.event_code || ''))).map((x) => x.event_code);
  const adminAgainWithoutManage = await a.get('/api/institutes/1/audit-report?limit=10');
  check('RPT-005', 'Audit report requires users.manage; limited Principal-auditor cannot see fee/exam/cert domains or query them; allowed domain still readable',
    adminWithoutManage.status === 403 && adminAgainWithoutManage.status === 403 && principalAudit.status === 200 && baseFeeEvents > 0 &&
    limitedAudit?.status === 200 && leakedLogs.length === 0 && leakedSummary.length === 0 && Number(limitedAudit?.data?.pagination?.total ?? -1) > 0 &&
    hiddenEventQuery?.status === 200 && Number(hiddenEventQuery?.data?.pagination?.total) === 0 &&
    allowedEventQuery?.status === 200 && Number(allowedEventQuery?.data?.pagination?.total) > 0 &&
    (limitedAudit?.data?.fee_sensitive_ops || []).length === 0 &&
    (limitedAudit?.data?.exam_corrections || []).length === 0 &&
    (limitedAudit?.data?.certificate_issues || []).length === 0,
    `noUsersManage=${adminWithoutManage.status}/${code(adminWithoutManage)}, principalBaseFeeEvents=${baseFeeEvents}, limitedStatus=${limitedAudit?.status}, limitedTotal=${limitedAudit?.data?.pagination?.total}, leakedLogs=${leakedLogs.length}, leakedSummary=${leakedSummary.length}, hiddenEventQuery=${hiddenEventQuery?.data?.pagination?.total}, allowedAdmissionQuery=${allowedEventQuery?.data?.pagination?.total}, sensitiveSections=${(limitedAudit?.data?.fee_sensitive_ops||[]).length}/${(limitedAudit?.data?.exam_corrections||[]).length}/${(limitedAudit?.data?.certificate_issues||[]).length}, restored=${adminAgainWithoutManage.status}, tempRevoked=${revokedPermissionIds.length}`);

  // AUTH-013: handover invitation leaves old Principal active until accepted; acceptance
  // atomically revokes old membership, grants new membership and removes pending rows.
  const oldPrincipalMembership = Number(sql(`USE ${DB_NAME}; SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND m.user_id=${p.user.id} AND r.code='PRINCIPAL' AND m.status='ACTIVE' LIMIT 1;`));
  const mis = sql(`USE ${DB_NAME}; SELECT mis_code FROM institutes WHERE id=1;`);
  const newEmail = `qa.handover.${SUFFIX}@example.test`;
  const newUser = `qa_ho_${SUFFIX}`.slice(0, 40);
  const newPass = 'QaNewPrincipal#2026x';
  const change = spawnSync('php', ['backend/bin/change-principal.php'], {
    cwd: process.cwd(), encoding: 'utf8', input: `${mis}\n${PRINCIPAL_EMAIL}\n${newEmail}\n${newUser}\n`, timeout: 30000,
    env: { ...process.env, APP_ENV: 'testing', DB_NAME, DB_PORT: '3307' },
  });
  if (change.status !== 0) throw new Error(`change-principal CLI failed (${change.status}): ${change.stderr || change.stdout}`);
  const token = (change.stdout.match(/shown only once and expires in 24 hours:\s*([A-Za-z0-9_-]+)/) || [])[1];
  if (!token) throw new Error('Could not parse handover invitation token');
  const tokenHash = createHash('sha256').update(token, 'utf8').digest('hex');
  const newUserId = Number(sql(`USE ${DB_NAME}; SELECT user_id FROM password_reset_tokens WHERE token_hash=UNHEX('${tokenHash}') AND token_purpose='INVITATION' ORDER BY id DESC LIMIT 1;`));
  if (!newUserId) throw new Error('New handover user/token not found');
  const pendingBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM pending_principal_changes WHERE institute_id=1 AND new_user_id=${newUserId};`));
  const pendingPermsBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM pending_principal_permissions WHERE token_id=(SELECT id FROM password_reset_tokens WHERE token_hash=UNHEX('${tokenHash}') ORDER BY id DESC LIMIT 1);`));
  const oldStillActiveBefore = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM user_institute_roles WHERE id=${oldPrincipalMembership} AND status='ACTIVE';`));
  const newInvitedBefore = sql(`USE ${DB_NAME}; SELECT status FROM users WHERE id=${newUserId};`);
  const oldMeBefore = await p.get('/api/me');
  facts.newUserId = newUserId;
  facts.oldPrincipalMembership = oldPrincipalMembership;

  const badActivate = await p.req('/api/auth/activate', { method: 'POST', auth: false, body: { token: `invalid-${SUFFIX}`, password: newPass } });
  const afterBad = {
    oldActive: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM user_institute_roles WHERE id=${oldPrincipalMembership} AND status='ACTIVE';`)),
    pending: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM pending_principal_changes WHERE institute_id=1 AND new_user_id=${newUserId};`)),
    newStatus: sql(`USE ${DB_NAME}; SELECT status FROM users WHERE id=${newUserId};`),
    activePrincipals: Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND r.code='PRINCIPAL' AND m.status='ACTIVE';`)),
  };
  const activate = await p.req('/api/auth/activate', { method: 'POST', auth: false, body: { token, password: newPass } });
  const activePrincipalsAfter = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND r.code='PRINCIPAL' AND m.status='ACTIVE';`));
  const newMembershipAfter = sql(`USE ${DB_NAME}; SELECT m.status FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND m.user_id=${newUserId} AND r.code='PRINCIPAL';`);
  const oldStatusAfter = sql(`USE ${DB_NAME}; SELECT status FROM user_institute_roles WHERE id=${oldPrincipalMembership};`);
  const pendingAfter = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM pending_principal_changes WHERE new_user_id=${newUserId};`));
  const pendingPermsAfter = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM pending_principal_permissions WHERE token_id NOT IN (SELECT id FROM password_reset_tokens WHERE consumed_at IS NULL AND invalidated_at IS NULL);`));
  const oldAccessAfter = await p.get('/api/institutes/1/batches?limit=1');
  const newClient = new Client(newEmail, newPass, 'NewPrincipal');
  let newLogin = null; try { newLogin = await newClient.login(); } catch (e) { newLogin = null; }
  check('AUTH-013', 'Principal handover stays pending until acceptance; invalid token changes nothing; valid acceptance atomically revokes old, grants new, clears pending, old loses access',
    change.status === 0 && oldStillActiveBefore === 1 && newInvitedBefore === 'INVITED' && pendingBefore === 1 && pendingPermsBefore > 0 && oldMeBefore.status === 200 &&
    badActivate.status >= 400 && afterBad.oldActive === 1 && afterBad.pending === 1 && afterBad.newStatus === 'INVITED' && afterBad.activePrincipals === 1 &&
    activate.status === 200 && activePrincipalsAfter === 1 && newMembershipAfter === 'ACTIVE' && oldStatusAfter === 'REVOKED' && pendingAfter === 0 &&
    (!newLogin || newLogin.status === 200) && oldAccessAfter.status !== 200,
    `cliToken=${Boolean(token)}, pendingBefore=${pendingBefore}/${pendingPermsBefore}, oldActiveBefore=${oldStillActiveBefore}, newUserBefore=${newInvitedBefore}, badActivate=${badActivate.status}/${code(badActivate)}, afterBadOldActive=${afterBad.oldActive}/pending=${afterBad.pending}/new=${afterBad.newStatus}/activePrincipals=${afterBad.activePrincipals}, activate=${activate.status}/${code(activate)}, activePrincipalsAfter=${activePrincipalsAfter}, newMembership=${newMembershipAfter}, oldMembership=${oldStatusAfter}, pendingAfter=${pendingAfter}, newLogin=${newLogin?.status ?? 'failed'}, oldAccessAfter=${oldAccessAfter.status}`);

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Handover/audit probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
