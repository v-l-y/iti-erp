/**
 * Targeted privacy/security P0 probes against the isolated QA database.
 * Never logs the synthetic Aadhaar value, cookies, passwords or tokens.
 */
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_SEC_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212g';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_SEC_OUT and QA_ADMIN_EMAIL are required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');

const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
function sql(query) {
  return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', query], {
    encoding: 'utf8', env: { ...process.env },
  }).trim();
}
const results = [];
function check(caseId, name, pass, detail = '') {
  results.push({ caseId, name, pass: Boolean(pass), detail });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`);
}
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function findAadhaar(obj) {
  let found = null;
  const visit = (x) => {
    if (found) return;
    if (typeof x === 'string') {
      const m = x.match(/(?<!\d)\d{12}(?!\d)/);
      if (m) found = m[0];
    } else if (x && typeof x === 'object') {
      for (const v of Object.values(x)) visit(v);
    }
  };
  visit(obj);
  return found;
}
class Client {
  constructor(email, password, label) { this.email = email; this.password = password; this.label = label; this.cookie = ''; this.csrf = ''; this.stepUp = ''; }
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
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status}`);
    this.user = r.data.user;
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    this.stepUp = s.data?.step_up_token || '';
  }
}

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch: ${health.test_database} != ${DB_NAME}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();

  const admissionId = sql(`USE ${DB_NAME}; SELECT a.id FROM admissions a JOIN students s ON s.id=a.student_id WHERE s.uid_hash IS NOT NULL ORDER BY a.id LIMIT 1;`);
  const studentId = sql(`USE ${DB_NAME}; SELECT student_id FROM admissions WHERE id=${Number(admissionId)};`);
  if (!admissionId || !studentId) throw new Error('No synthetic Aadhaar admission found');

  // "Before" audit count for the view event (auth_audit_logs is the general audit table in this schema).
  const beforeViews = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM auth_audit_logs WHERE event_code='AADHAAR_VIEWED' AND outcome='SUCCESS';`));
  const adminRead = await a.req(`/api/institutes/1/admissions/${admissionId}/aadhaar`);
  // The endpoint intentionally requires a fresh password step-up; refresh the Principal token immediately before the read.
  p.stepUp = (await p.req('/api/auth/step-up', { method: 'POST', body: { password: PRINCIPAL_PASSWORD } })).data?.step_up_token || '';
  const principalRead = await p.req(`/api/institutes/1/admissions/${admissionId}/aadhaar`);
  const full = findAadhaar(principalRead.data);
  const afterViews = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM auth_audit_logs WHERE event_code='AADHAAR_VIEWED' AND outcome='SUCCESS';`));
  const actors = sql(`USE ${DB_NAME}; SELECT GROUP_CONCAT(DISTINCT actor_user_id ORDER BY actor_user_id) FROM auth_audit_logs WHERE event_code='AADHAAR_VIEWED' AND outcome='SUCCESS' AND actor_user_id IS NOT NULL;`);

  const list = await p.req(`/api/institutes/1/admissions?limit=100`);
  const detail = await p.req(`/api/institutes/1/admissions/${admissionId}`);
  const detailText = detail.text;
  const listText = list.text;
  const rawNumberNotLeaked = full ? (!listText.includes(full) && !detailText.includes(full)) : false;
  const maskedInDetail = full ? detailText.includes(`XXXX XXXX ${full.slice(-4)}`) || detailText.includes(full.slice(-4)) : false;
  check('SEC-010', 'Full Aadhaar is Principal-only, audited, encrypted and masked elsewhere',
    adminRead.status === 403 && principalRead.status === 200 && /^\d{12}$/.test(full || '') && rawNumberNotLeaked && maskedInDetail &&
    afterViews === beforeViews + 1 && actors === String(p.user ? p.user.id : '') && !principalRead.text.includes('uid_cipher'),
    `admission=${admissionId}, adminRead=${adminRead.status}/${code(adminRead)}, principalRead=${principalRead.status}/${code(principalRead)}, returnedDigits=${full?.length || 0}, rawInListOrDetail=${!rawNumberNotLeaked}, maskedInDetail=${maskedInDetail}, auditBefore=${beforeViews}, auditAfter=${afterViews}`);

  if (full) {
    const dbRow = sql(`USE ${DB_NAME}; SELECT uid_cipher,uid_last4,uid_hash FROM students WHERE id=${Number(studentId)};`);
    const [cipher, last4, hash] = dbRow.split('\t');
    const cipherLooksPlain = cipher === full || /^\d{12}$/.test(cipher);
    const hashesMatch = /^[a-f0-9]{64}$/i.test(hash || '');
    check('SEC-010', 'Aadhaar at rest is not plaintext; only last four and keyed hash are exposed',
      !cipherLooksPlain && last4 === full.slice(-4) && hashesMatch && cipher.length > 20,
      `cipherLength=${cipher?.length || 0}, cipherIsPlain=${cipherLooksPlain}, last4Match=${last4 === full.slice(-4)}, hashSha256Format=${hashesMatch}`);

    // Stored authentication secrets should never equal the known synthetic plaintext.
    const hashPw = sql(`USE ${DB_NAME}; SELECT password_hash FROM users WHERE id=${Number(p.user.id)};`);
    const cookieValue = (p.cookie.split('=').slice(1).join('=') || '');
    const cookieHash = cookieValue ? createHash('sha256').update(cookieValue, 'utf8').digest('hex') : '';
    const hashedSessionFound = cookieHash ? Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM auth_sessions WHERE token_hash=UNHEX('${cookieHash}');`)) : 0;
    const rawTokenRows = cookieValue ? Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM auth_sessions WHERE HEX(token_hash)='${cookieValue.replace(/'/g, "''")}';`)) : 0;
    const hashLooksStrong = /^\$(2[aby]|argon2id)\$/.test(hashPw);
    check('SEC-008', 'Synthetic password is one-way hashed; raw session cookie is not stored in plaintext columns',
      hashPw !== PRINCIPAL_PASSWORD && !hashPw.includes(PRINCIPAL_PASSWORD) && hashLooksStrong && hashedSessionFound > 0 && rawTokenRows === 0,
      `passwordHashAlgorithm=${hashPw.split('$').slice(1,2).join('')}, sha256SessionHashFound=${hashedSessionFound}, rawCookieColumnMatches=${rawTokenRows}`);
  }

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((x) => x.pass).length, failed: results.filter((x) => !x.pass).length, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Privacy/security probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
