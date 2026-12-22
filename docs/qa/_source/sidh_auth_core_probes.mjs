/**
 * P0 probes for SIDH SRN/PRN immutability and state-machine guards, role/view
 * separation, and first-institute MIS-code validation. Isolated QA data only.
 */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_SIDH_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212j';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_SIDH_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
function sql(q) {
  return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim();
}
function check(caseId, name, pass, detail = '') {
  results.push({ caseId, name, pass: Boolean(pass), detail });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`);
}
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
    const text = await res.text();
    let data = null; try { data = text ? JSON.parse(text) : null; } catch {}
    return { status: res.status, data, text, headers: res.headers };
  }
  async login(identifier = this.email) {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status} ${r.data?.error?.code || ''}`);
    this.user = r.data.user; this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp();
    return r;
  }
  async refreshStepUp() {
    const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} step-up failed ${r.status} ${code(r)}`);
    this.stepUp = r.data?.step_up_token || '';
  }
  get(p) { return this.req(p); }
  post(p, body) { return this.req(p, { method: 'POST', body }); }
}

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();
  const portal = (id, body) => a.post(`/api/institutes/1/admissions/${id}/portal-status`, body);
  const ref = (label) => `QA-${label}-${SUFFIX}`;

  // Fixture ids are read from the isolated QA DB; no real data exists.
  // Select the verified admission whose enrollment is ACTIVE.
  const verified = Number(sql(`USE ${DB_NAME}; SELECT a.id FROM admissions a JOIN enrollments e ON e.admission_id=a.id WHERE a.admission_status='APPROVED' AND a.portal_status='SIDH_VERIFIED' AND e.status='ACTIVE' ORDER BY a.id LIMIT 1;`));
  const det = Number(sql(`USE ${DB_NAME}; SELECT a.id FROM admissions a JOIN enrollments e ON e.admission_id=a.id WHERE a.admission_status='APPROVED' AND a.portal_status='DET_UPLOADED' AND a.prn IS NULL AND e.status='PROVISIONAL' ORDER BY a.id LIMIT 1;`));
  const detSrn = sql(`USE ${DB_NAME}; SELECT state_registration_number FROM admissions WHERE id=${det};`);
  const ready = Number(sql(`USE ${DB_NAME}; SELECT a.id FROM admissions a JOIN students st ON st.id=a.student_id JOIN enrollments e ON e.admission_id=a.id WHERE a.admission_status='APPROVED' AND a.portal_status='NOT_TRACKED' AND a.prn IS NULL AND e.status='PROVISIONAL' AND a.admission_undertaking=1 AND a.anti_ragging_undertaking=1 AND a.declaration_accepted=1 AND st.email IS NOT NULL ORDER BY a.id LIMIT 1;`));
  const notTracked = Number(sql(`USE ${DB_NAME}; SELECT a.id FROM admissions a JOIN enrollments e ON e.admission_id=a.id WHERE a.admission_status='APPROVED' AND a.portal_status='NOT_TRACKED' AND a.prn IS NULL AND e.status='PROVISIONAL' ORDER BY a.id LIMIT 1;`));
  facts.fixtures = { verified, det, ready, notTracked };
  if (!verified || !det || !ready || !notTracked) throw new Error(`Missing SIDH fixtures ${JSON.stringify(facts.fixtures)}`);
  // The repository fixture left three portal-pending fields on this approved sample.
  // Complete those fixture fields directly in the disposable QA DB so upload/immutability checks can run.
  sql(`USE ${DB_NAME}; UPDATE admissions SET residential_certificate_issue_date='2020-01-01', residential_certificate_authority='Circle Officer, QA', previous_iti_training=0 WHERE id=${ready};`);

  // SIDH-004: skip/backward/return-before-DET/invalid status.
  const skipVerify = await portal(notTracked, { portal_status: 'SIDH_VERIFIED', portal_reference: ref('SKIP'), prn: `QAPRN${SUFFIX}SKIP` });
  const returnBeforeDet = await portal(notTracked, { portal_status: 'SENT_BACK', portal_reference: ref('RET-EARLY'), portal_return_stage: 'DET' });
  const backwardFromVerified = await portal(verified, { portal_status: 'DET_UPLOADED', portal_reference: ref('BACK'), state_registration_number: sql(`USE ${DB_NAME}; SELECT state_registration_number FROM admissions WHERE id=${verified};`) });
  const invalidStatus = await portal(notTracked, { portal_status: 'PENDING', portal_reference: ref('BAD') });
  check('SIDH-004', 'Portal state machine refuses skip, early return, backward move and invalid status',
    skipVerify.status === 409 && code(skipVerify) === 'INVALID_PORTAL_TRANSITION' && returnBeforeDet.status === 409 && code(returnBeforeDet) === 'INVALID_PORTAL_TRANSITION' && backwardFromVerified.status === 409 && code(backwardFromVerified) === 'INVALID_PORTAL_TRANSITION' && invalidStatus.status === 422,
    `skip=${skipVerify.status}/${code(skipVerify)}, earlyReturn=${returnBeforeDet.status}/${code(returnBeforeDet)}, backward=${backwardFromVerified.status}/${code(backwardFromVerified)}, invalidStatus=${invalidStatus.status}/${code(invalidStatus)}`);

  // SIDH-002: locked SRN and reuse refused on another admission.
  const changeSrn = await portal(det, { portal_status: 'DET_UPLOADED', portal_reference: ref('CHG-SRN'), state_registration_number: `QANEWSRN${SUFFIX}`.slice(0, 30) });
  const reuseSrn = await portal(ready, { portal_status: 'DET_UPLOADED', portal_reference: ref('REUSE-SRN'), state_registration_number: detSrn });
  const newSrn = `QA${SUFFIX}DET`.slice(0, 30).toUpperCase();
  const uploadReady = await portal(ready, { portal_status: 'DET_UPLOADED', portal_reference: ref('DET-NEW'), state_registration_number: newSrn });
  check('SIDH-002', 'Recorded SRN is immutable and cannot be reused on another admission',
    changeSrn.status === 409 && code(changeSrn) === 'OFFICIAL_SRN_LOCKED' && reuseSrn.status === 409 && code(reuseSrn) === 'SRN_IN_USE' && uploadReady.status === 200 && uploadReady.data?.portal_status === 'DET_UPLOADED',
    `change=${changeSrn.status}/${code(changeSrn)}, reuse=${reuseSrn.status}/${code(reuseSrn)}, readyUploadWithUniqueSrn=${uploadReady.status}, newSrn=${newSrn}`);

  // SIDH-006: PRN mandatory, unique, immutable; only verified with PRN activates.
  const noPrn = await portal(det, { portal_status: 'SIDH_VERIFIED', portal_reference: ref('NO-PRN'), state_registration_number: detSrn });
  const prn = `QAPRN${SUFFIX}`.slice(0, 30).toUpperCase();
  const verify = await portal(det, { portal_status: 'SIDH_VERIFIED', portal_reference: ref('VERIFY-PRN'), prn, state_registration_number: detSrn });
  const enrollmentAfterVerify = sql(`USE ${DB_NAME}; SELECT status FROM enrollments WHERE admission_id=${det};`);
  const reusePrn = await portal(ready, { portal_status: 'SIDH_VERIFIED', portal_reference: ref('REUSE-PRN'), prn, state_registration_number: newSrn });
  const changePrn = await portal(det, { portal_status: 'SIDH_VERIFIED', portal_reference: ref('CHG-PRN'), prn: `${prn}X`.slice(0, 30), state_registration_number: detSrn });
  const detAfter = sql(`USE ${DB_NAME}; SELECT portal_status,prn FROM admissions WHERE id=${det};`);
  const readyAfter = sql(`USE ${DB_NAME}; SELECT portal_status,prn FROM admissions WHERE id=${ready};`);
  check('SIDH-006', 'PRN mandatory for verification, unique, immutable, and activates only the verified enrollment',
    [422].includes(noPrn.status) && ['VALIDATION_FAILED','PRN_REQUIRED'].includes(code(noPrn)) && verify.status === 200 && enrollmentAfterVerify === 'ACTIVE' &&
    reusePrn.status === 409 && code(reusePrn) === 'PRN_CONFLICT' && changePrn.status === 409 && code(changePrn) === 'OFFICIAL_PRN_LOCKED' && detAfter === `SIDH_VERIFIED\t${prn}` && readyAfter.startsWith('DET_UPLOADED\t'),
    `noPrn=${noPrn.status}/${code(noPrn)}, verify=${verify.status}, enrollment=${enrollmentAfterVerify}, reuse=${reusePrn.status}/${code(reusePrn)}, change=${changePrn.status}/${code(changePrn)}, readyStill=${readyAfter.replace(/\t/g,'/')}`);

  // AUTH-015: role alone cannot act; fees.manage without fees.view cannot read.
  const adminMembershipId = Number(sql(`USE ${DB_NAME}; SELECT m.id FROM user_institute_roles m JOIN roles r ON r.id=m.role_id WHERE m.institute_id=1 AND m.user_id=${a.user.id} AND r.code='ADMINISTRATOR' AND m.status='ACTIVE' LIMIT 1;`));
  const originalPermsRes = await p.get(`/api/institutes/1/memberships/${adminMembershipId}/permissions`);
  const originalPerms = originalPermsRes.data?.permissions || [];
  let manageOnlyResult, viewOnlyResult, roleAloneResult;
  try {
    await p.refreshStepUp();
    await p.post(`/api/institutes/1/memberships/${adminMembershipId}/permissions`, { permissions: ['institute.view','fees.manage'] });
    manageOnlyResult = await a.get('/api/institutes/1/fee-accounts?limit=10');
    await p.refreshStepUp();
    await p.post(`/api/institutes/1/memberships/${adminMembershipId}/permissions`, { permissions: ['institute.view'] });
    const meAfter = await a.get('/api/me');
    roleAloneResult = { status: (await a.get('/api/institutes/1/fee-accounts?limit=10')).status, perms: meAfter.data?.permissions || [] };
  } finally {
    await p.refreshStepUp();
    await p.post(`/api/institutes/1/memberships/${adminMembershipId}/permissions`, { permissions: originalPerms });
  }
  check('AUTH-015', 'Operation grant without view is denied; role/name alone grants no domain access; permissions restored',
    manageOnlyResult?.status === 403 && roleAloneResult.status === 403 && roleAloneResult.perms.length === 1 && roleAloneResult.perms[0] === 'institute.view' && originalPermsRes.status === 200,
    `adminMembership=${adminMembershipId}, manageWithoutView=${manageOnlyResult?.status}, rolePlusInstituteView=${roleAloneResult.status}/${(roleAloneResult.perms || []).join('+')}, restoredPermissions=${originalPerms.length}`);

  // CORE-010: new bootstrap Principal validates MIS format; valid MIS works and is immutable.
  const p2email = `qa.principal2.${SUFFIX}@example.test`;
  const p2user = `qa_p2_${SUFFIX}`.slice(0, 40);
  const p2pass = 'QaSecondPrincipal#2026x';
  const root = process.cwd();
  const inv = execFileSync('php', ['backend/bin/invite-principal.php', p2email, p2user], {
    cwd: root, encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME, DB_PORT: '3307' }, stdio: ['ignore', 'pipe', 'pipe'],
  });
  const token = (inv.match(/shown only once:\s*([A-Za-z0-9_-]+)/) || [])[1];
  if (!token) throw new Error('Could not parse synthetic bootstrap invitation');
  await fetch(API_BASE + '/api/auth/activate', { method: 'POST', headers: { 'Content-Type': 'application/json', Origin: ORIGIN }, body: JSON.stringify({ token, password: p2pass }) });
  const p2 = new Client(p2email, p2pass, 'SecondPrincipal');
  await p2.login(p2user); // username login also proves AUTH-005 for username path
  const baseInst = { official_name: 'QA Second Institute', address_line: '1 QA Road', village_city: 'Patna', district: 'Patna', pin_code: '800001' };
  const badMis = await p2.post('/api/institutes/initial', { ...baseInst, mis_code: 'BAD-CODE' });
  const validMis = await p2.post('/api/institutes/initial', { ...baseInst, mis_code: `QAITI${SUFFIX}`.toUpperCase() });
  let changeMis = null;
  if (validMis.status === 201) {
    const newId = validMis.data.institute.id;
    changeMis = await p2.post(`/api/institutes/${newId}`, { official_name: 'QA Second Institute Renamed', address_line: '1 QA Road', village_city: 'Patna', district: 'Patna', pin_code: '800001', mis_code: `CHANGE${SUFFIX}`.toUpperCase() });
  }
  check('CORE-010', 'MIS code format validated on bootstrap, valid code accepted and read-only on edit',
    badMis.status === 422 && validMis.status === 201 && changeMis?.status === 422 && code(changeMis) === 'MIS_CODE_READ_ONLY',
    `badFormat=${badMis.status}/${code(badMis)}, validBootstrap=${validMis.status}, editMIS=${changeMis ? changeMis.status + '/' + code(changeMis) : 'not-created'}, usernameLogin=${p2.user?.id ? 'ok' : 'no'}`);

  facts.usernameLoginForSecondPrincipal = Boolean(p2.user?.id);
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`SIDH/auth/core probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
