/** P0 SEC-008: at-rest password/token/Aadhaar protection and absence from logs/audit/outbox. */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';

const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8080';
const ORIGIN = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'qa.principal@example.test';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'QaPrincipal#2026x';
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL;
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'AdminPass456!';
const OUT = process.env.QA_SECRET_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212r';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_SECRET_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const MYSQLDUMP = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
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
    const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    this.stepUp = s.data?.step_up_token || '';
  }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
const D = [[0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]];
const P = [[0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],[9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]];
function verhoeff(s) { return [...s].reverse().reduce((state, v, i) => D[state][P[i % 8][Number(v)]], 0) === 0; }
function syntheticAadhaar(seed) {
  const base = '9' + String(seed % 10000000000).padStart(10, '0');
  for (let d = 0; d <= 9; d++) if (verhoeff(base + d)) return base + d;
  throw new Error('could not generate synthetic checksum-valid test number');
}
function walkLogs(dir, acc = []) {
  for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
    if (['node_modules', 'vendor', '.git'].includes(ent.name)) continue;
    const full = path.join(dir, ent.name);
    if (ent.isDirectory()) walkLogs(full, acc); else if (ent.isFile() && ent.name.toLowerCase().endsWith('.log')) acc.push(full);
  }
  return acc;
}
function occurrences(text, needle) { return needle ? text.split(needle).length - 1 : 0; }
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD); const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD);
  await p.login(); await a.login();
  const sessionToken = p.cookie.split('=').slice(1).join('=');
  const sessionHash = createHash('sha256').update(sessionToken, 'utf8').digest('hex');
  const sessionRows = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM auth_sessions WHERE token_hash=UNHEX('${sessionHash}') AND revoked_at IS NULL;`));
  const sessionColumns = sql(`USE ${DB_NAME}; SHOW COLUMNS FROM auth_sessions;`);
  const sessionOnlyHash = !/\btoken\b/i.test(sessionColumns.split('\n').map((l) => l.split('\t')[0]).join(',')) && /\btoken_hash\b/i.test(sessionColumns);

  // Passwords: Argon2 one-way hashes, never raw/plaintext.
  const userRows = sql(`USE ${DB_NAME}; SELECT id,password_hash FROM users WHERE password_hash IS NOT NULL ORDER BY id;`).split('\n').map((x) => x.split('\t'));
  const argonOk = userRows.length >= 2 && userRows.every(([, h]) => /^\$argon2(id|i|d)\$/.test(h) && h.length > 60);
  const rawPasswordNotInDb = !userRows.some(([, h]) => h === PRINCIPAL_PASSWORD || h === ADMIN_PASSWORD);

  // New invitation issued through trusted CLI: raw token known only in this process; DB must hold only SHA-256.
  const invEmail = `qa.secret.${SUFFIX}@example.test`;
  const invUser = `qa_sec_${SUFFIX}`.slice(0, 40);
  const invCli = execFileSync('php', ['backend/bin/invite-principal.php', invEmail, invUser], { cwd: process.cwd(), encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME, DB_PORT: '3307' }, stdio: ['ignore', 'pipe', 'pipe'] });
  const inviteToken = (invCli.match(/shown only once:\s*([A-Za-z0-9_-]+)/) || [])[1];
  if (!inviteToken) throw new Error('Invitation CLI token not captured');
  const invHash = createHash('sha256').update(inviteToken, 'utf8').digest('hex');
  const invHashMatches = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM password_reset_tokens t JOIN users u ON u.id=t.user_id WHERE u.email='${invEmail}' AND t.token_purpose='INVITATION' AND t.token_hash=UNHEX('${invHash}');`));
  const invTokenCols = sql(`USE ${DB_NAME}; SHOW COLUMNS FROM password_reset_tokens;`).split('\n').map((l) => l.split('\t')[0]);
  const invOnlyHash = invTokenCols.includes('token_hash') && !invTokenCols.includes('token');

  // Forgot-password creates a reset token hash and encrypted outbox copy. Decrypt in-process via the app key
  // only to prove the stored outbox value is ciphertext and its raw token is not in the DB dump/logs.
  const forgot = await p.req('/api/auth/forgot-password', { method: 'POST', body: { identifier: PRINCIPAL_EMAIL } });
  const ob = sql(`USE ${DB_NAME}; SELECT kind,status,token FROM email_outbox WHERE kind='PASSWORD_RESET' ORDER BY id DESC LIMIT 1;`).split('\t');
  if (ob.length < 3 || !ob[2]) throw new Error('No encrypted reset outbox row after forgot-password');
  const ciphertext = ob[2];
  const phpDecrypt = 'require "backend/src/Core/bootstrap.php"; echo OutboxTokens::decrypt(trim(stream_get_contents(STDIN)));';
  const resetToken = execFileSync('php', ['-r', phpDecrypt], { cwd: process.cwd(), encoding: 'utf8', input: ciphertext, env: { ...process.env, APP_ENV: 'testing', DB_NAME, DB_PORT: '3307' }, stdio: ['pipe', 'pipe', 'pipe'] });
  if (!resetToken) throw new Error('Outbox token did not decrypt in controlled process');
  const resetHash = createHash('sha256').update(resetToken, 'utf8').digest('hex');
  const resetHashMatches = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM password_reset_tokens WHERE token_hash=UNHEX('${resetHash}') AND token_purpose='PASSWORD_RESET';`));
  const outboxEncrypted = /^v[12]:/.test(ciphertext) && ciphertext !== resetToken && !ciphertext.includes(resetToken);
  const resetPlainInOutbox = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM email_outbox WHERE token='${resetToken.replace(/'/g, "''")}';`));

  // Synthetic checksum-valid Aadhaar, saved through normal admission API; only ciphertext, keyed hash and last4 at rest.
  const rawUid = syntheticAadhaar(Number.parseInt(SUFFIX, 16));
  const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + 54321) % 1000000000).padStart(9, '0');
  const body = {
    batch_id: 1, dgt_session_code: '82026', admitted_on: todayIst(), trainee_type: 'TRAINEE', is_dual_mode: false,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/SEC/1', residential_certificate_issue_date: '2020-01-01',
    residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
    anti_ragging_undertaking: true, admission_undertaking: true,
    student: { full_name: 'QA Vault Probe Trainee', nationality: 'Indian', aadhaar_not_available: false, uid_number: rawUid, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01', father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.secvault.${SUFFIX}@example.test` },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QSV${SUFFIX}`, passing_year: 2020, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Vault Probe Trainee', place: 'Patna' },
  };
  const saved = await a.post('/api/institutes/1/admissions', body);
  if (saved.status !== 201) throw new Error(`Aadhaar admission save failed ${saved.status}/${code(saved)}`);
  const detail = (await p.get(`/api/institutes/1/admissions/${saved.data.id}`)).data?.data;
  const vault = sql(`USE ${DB_NAME}; SELECT s.uid_cipher,s.uid_hash,s.uid_last4 FROM admissions a JOIN students s ON s.id=a.student_id WHERE a.id=${Number(saved.data.id)};`).split('\t');
  const uidPlainAtRest = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM students WHERE uid_last4='${rawUid.slice(-4)}' AND (uid_cipher='${rawUid}' OR uid_hash='${rawUid}');`));
  const rawUidInResponse = JSON.stringify(detail || '').includes(rawUid);
  const vaultOk = verhoeff(rawUid) && vault.length >= 3 && vault[0] && vault[0] !== rawUid && !vault[0].includes(rawUid) && /^[A-Za-z0-9+/=:_-]{40,}$/.test(vault[0]) &&
    /^[a-f0-9]{64}$/.test(vault[1]) && vault[1] !== createHash('sha256').update(rawUid, 'utf8').digest('hex') && vault[2] === rawUid.slice(-4) && uidPlainAtRest === 0 &&
    detail?.uid_masked?.endsWith(rawUid.slice(-4)) && !rawUidInResponse;

  // Full QA database dump + existing application runtime logs scanned for all raw secret values.
  const dump = execFileSync(MYSQLDUMP, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '--skip-comments', '--skip-extended-insert', '--no-tablespaces', '--default-character-set=utf8mb4', DB_NAME], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  const secrets = { principalPassword: PRINCIPAL_PASSWORD, adminPassword: ADMIN_PASSWORD, sessionToken, inviteToken, resetToken, rawAadhaar: rawUid };
  const dumpHits = Object.fromEntries(Object.entries(secrets).map(([k, v]) => [k, occurrences(dump, v)]));
  const logFiles = [...walkLogs(path.join(process.cwd(), 'backend')), ...walkLogs(path.join(process.cwd(), 'frontend'))];
  const logs = logFiles.filter((f) => fs.existsSync(f)).map((f) => fs.readFileSync(f, 'utf8')).join('\n');
  const logHits = Object.fromEntries(Object.entries(secrets).map(([k, v]) => [k, occurrences(logs, v)]));
  const dbLeakFree = Object.values(dumpHits).every((n) => n === 0) && argonOk && rawPasswordNotInDb && sessionRows === 1 && sessionOnlyHash && invHashMatches === 1 && invOnlyHash && resetHashMatches === 1 && outboxEncrypted && resetPlainInOutbox === 0 && vaultOk;
  const logLeakFree = Object.values(logHits).every((n) => n === 0);
  facts.aadhaarLast4 = rawUid.slice(-4); facts.sessionOnlyHash = sessionOnlyHash; facts.dumpBytes = Buffer.byteLength(dump); facts.logFiles = logFiles.length;
  check('SEC-008', 'Passwords use Argon2; session/invite/reset tokens stored as SHA-256 hash or encrypted outbox; Aadhaar ciphertext+keyed hash+last4; no raw secrets in DB dump or runtime logs',
    dbLeakFree && logLeakFree,
    `argonHashes=${userRows.length}/ok=${argonOk}, sessionHashRow=${sessionRows}, sessionOnlyHashColumn=${sessionOnlyHash}, invitationHashMatch=${invHashMatches}, invitationOnlyHash=${invOnlyHash}, resetHashMatch=${resetHashMatches}, outboxPrefix=${ciphertext.slice(0,3)}/encrypted=${outboxEncrypted}/plaintextRow=${resetPlainInOutbox}, aadhaarValid=${verhoeff(rawUid)}/cipherLen=${vault[0]?.length}/hashLen=${vault[1]?.length}/last4Stored=${vault[2]===rawUid.slice(-4)}/maskedDisplayLast4=${Boolean(detail?.uid_masked?.endsWith(rawUid.slice(-4)))}/rawInApiResponse=${rawUidInResponse}/plainAtRest=${uidPlainAtRest}, dbDumpHits=${JSON.stringify(dumpHits)}, runtimeLogFiles=${logFiles.length}, logHits=${JSON.stringify(logHits)}`);
  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Secrets/log probe: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
