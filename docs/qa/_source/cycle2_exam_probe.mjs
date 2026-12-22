/**
 * Cycle 2 QA probe — SIDH + Examination + Certificate group.
 * Cases: SIDH-008, 011, 012, 013, 014; EXAM-002, 011, 020, 022; CERT-009, 010.
 * Runs on the isolated clone iti_erp_test_qa2212zexam (APIs 8133 + 18333, helper 8193, mock SIDH 8099).
 * Run: powershell -File docs/qa/_source/cycle2_exam_run.ps1
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.resolve(HERE, '../../..');
const API_BASE = process.env.QA_API_BASE || 'http://127.0.0.1:8133';
const API_BASE2 = process.env.QA_API_BASE2 || 'http://127.0.0.1:18333';
const HELPER = process.env.QA_HELPER_URL || 'http://127.0.0.1:8193/';
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212zexam';
const OUT = process.env.QA_OUT || path.join(ROOT, 'ITI_ERP_QA_v1.0/execution_evidence/cycle2_exam_run1.json');
const ORIGIN = 'http://127.0.0.1:5173';
const PRINCIPAL = { email: 'qa.principal@example.test', password: 'QaPrincipal#2026x' };
const ADMIN = { email: 'admin_9948f3b0@test.local', password: 'AdminPass456!' };
const INST = '/api/institutes/1';
const RUN = Date.now().toString(36).slice(-5);
const IST = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Kolkata' }).format(new Date());
const addDays = (d, n) => { const t = new Date(`${d}T12:00:00Z`); t.setUTCDate(t.getUTCDate() + n); return t.toISOString().slice(0, 10); };
if (!/^iti_erp_test_qa[a-z0-9]+$/i.test(DB_NAME)) throw new Error(`Refusing non-QA database ${DB_NAME}`);

const checks = [];
const facts = {};
function check(caseId, name, pass, detail = '') {
  checks.push({ caseId, name, pass: Boolean(pass), detail: String(detail).slice(0, 1900) });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${String(detail).slice(0, 400)}`);
  return Boolean(pass);
}
const errCode = (r) => r?.data?.error?.code || `HTTP_${r?.status}`;
const brief = (r) => `${r?.status}/${errCode(r)}`;

async function helper(payload) {
  const res = await fetch(HELPER, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
  const text = await res.text();
  let data; try { data = JSON.parse(text); } catch { throw new Error(`Helper non-JSON (${res.status}): ${text.slice(0, 220)}`); }
  if (!res.ok || data.ok === false) throw new Error(`Helper error (${res.status}): ${data.error || text.slice(0, 300)}`);
  return data;
}
async function rows(sql, params = []) { return (await helper({ action: 'db', sql, params, mode: 'rows' })).rows || []; }
async function scalar(sql, params = []) { const r = await rows(sql, params); if (!r.length) return null; const v = Object.values(r[0])[0]; return v === null || v === undefined ? null : String(v); }
async function dbExec(sql, params = []) { return await helper({ action: 'db', sql, params, mode: 'exec' }); }
async function cli(script, args = [], env = {}) { const r = await helper({ action: 'exec', script, args, env }); return { exit: r.exit, stdout: String(r.stdout || '').trim(), stderr: String(r.stderr || '').trim() }; }

class Client {
  constructor(label, base = API_BASE) { this.label = label; this.base = base; this.cookie = ''; this.csrf = ''; this.stepUp = ''; this.user = null; }
  async req(p, { method = 'GET', body, base = this.base, headers: extra = {} } = {}) {
    const headers = { Accept: 'application/json', Origin: ORIGIN, ...extra };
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
    const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: creds.password } });
    this.stepUp = s.data?.step_up_token || '';
    this.user = (await this.req('/api/me')).data?.user || null;
    return this;
  }
  get(p, opts) { return this.req(p, { ...(opts || {}) }); }
  post(p, body, opts) { return this.req(p, { method: 'POST', body, ...(opts || {}) }); }
}

const S = (name, maximum_marks, marks_obtained, result_status) => ({ subject_name: name, maximum_marks, marks_obtained, result_status });
const FOUR_MAIN = [S('Trade Practical', 100, 80, 'PASS'), S('Formative Assessment', 50, 40, 'PASS'), S('Trade Theory', 100, 70, 'PASS'), S('Employability Skills', 100, 60, 'PASS')];
const SIX_MAIN = [...FOUR_MAIN, S('Workshop Calculation and Science', 100, 50, 'PASS'), S('Engineering Drawing', 100, 55, 'PASS')];
const SIX_FAIL = [S('Trade Practical', 100, 50, 'FAIL'), S('Formative Assessment', 50, 40, 'PASS'), S('Trade Theory', null, null, 'ABSENT'), S('Employability Skills', 100, 60, 'PASS'), S('Workshop Calculation and Science', 100, 50, 'PASS'), S('Engineering Drawing', 100, 55, 'PASS')];
const attemptBody = (year, exam_date, declared, subjects, extra = {}) => ({ course_year: year, exam_date, result_declared_on: declared, attendance_percentage: 90, result_status: subjects.every((x) => x.result_status === 'PASS') ? 'PASS' : 'FAIL', subjects, ...extra });

function buildAdmission() {
  const mobile = `7${String(Date.now() + checks.length * 7919).slice(-9)}`;
  return {
    batch_id: 1, dgt_session_code: '82026', admitted_on: IST(), trainee_type: 'TRAINEE', is_dual_mode: false, admission_source: 'MANAGEMENT',
    residential_certificate_number: 'RES/QA/1', residential_certificate_issue_date: '2026-01-01', residential_certificate_authority: 'QA Authority', previous_iti_training: false, medical_fitness_certified: true, anti_ragging_undertaking: true,
    admission_undertaking: true, declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA SIDH Trainee', place: 'Patna' },
    student: {
      full_name: 'QA SIDH Flow Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01',
      father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false,
      economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '1 QA Road', perm_village_city: 'Patna',
      perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true,
      email: `qa.sidh.${RUN}.${checks.length}@test.local`,
    },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB', institution_name: 'QA School', roll_number: `QAS${RUN}`.toUpperCase(), passing_year: 2022, total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH',
  };
}

async function main() {
  const h = await (await fetch(`${API_BASE}/api/health`)).json();
  if (h.test_database !== DB_NAME) throw new Error(`API uses ${h.test_database}, expected ${DB_NAME}`);
  const hp = await helper({ action: 'ping' });
  if (hp.database !== DB_NAME) throw new Error(`Helper uses ${hp.database}, expected ${DB_NAME}`);
  const P = await new Client('Principal').login(PRINCIPAL);
  const A = await new Client('Admin').login(ADMIN);
  const today = IST();
  const tomorrow = addDays(today, 1);

  // ---------- fixtures on the disposable clone ----------
  await dbExec("UPDATE batch_course_years SET training_start_date = '2025-09-01', expected_end_date = '2026-02-28' WHERE id = 1");
  await dbExec("UPDATE batch_course_years SET training_start_date = '2025-08-01', expected_end_date = '2025-12-31' WHERE id = 2");
  await dbExec("UPDATE batch_course_years SET training_start_date = '2026-01-01', expected_end_date = '2026-06-30' WHERE id = 3");
  await dbExec("UPDATE admissions SET admitted_on = '2025-08-01', prn = ?, batch_id = 2 WHERE id = 10", [`QAPRN10${RUN}`]);
  await dbExec("UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), ended_at = NULL WHERE id = 1");
  // admission 12 / enrollment 3: 6-month trade used for EXAM-011
  await dbExec("UPDATE admissions SET admitted_on = '2025-08-01', prn = ? WHERE id = 12", [`QAPRN12${RUN}`]);
  await dbExec("UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), ended_at = NULL WHERE id = 3");
  // admission 14 / enrollment 5: DET uploaded, used for EXAM-022 and SIDH-012 sync
  await dbExec("UPDATE admissions SET prn = ? WHERE id = 14", [`QAPRN14${RUN}`]);
  await dbExec("UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), ended_at = NULL WHERE id = 5");
  // admissions 11..14 complete awaited details so portal transitions use the business gates only
  for (const id of [11, 12, 13, 14]) {
    await dbExec("UPDATE admissions SET declaration_accepted = 1, admission_undertaking = 1, anti_ragging_undertaking = 1, admission_source = COALESCE(admission_source, 'MANAGEMENT'), previous_iti_training = 0, other_quota = COALESCE(other_quota, 'NONE') WHERE id = ?", [id]);
  }
  // portal 13 also needs a residential certificate for its Bihar domicile (fixture)
  await dbExec("UPDATE admissions SET residential_certificate_number = COALESCE(residential_certificate_number, 'RES/QA/13'), residential_certificate_issue_date = COALESCE(residential_certificate_issue_date, '2026-01-01'), residential_certificate_authority = COALESCE(residential_certificate_authority, 'QA Authority') WHERE id = 13");

  // =====================================================================
  // EXAM-002 — course year exists and is valid for the trade duration
  // =====================================================================
  try {
    const att = (enr, body) => P.post(`${INST}/enrollments/${enr}/exams`, body);
    const before = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts'));
    const cy1 = await att(1, attemptBody(1, '2026-02-15', '2026-03-01', SIX_MAIN));
    const cy2 = await att(1, attemptBody(2, '2026-07-15', '2026-08-01', SIX_MAIN));
    const dupCy1 = await att(1, attemptBody(1, '2026-09-15', '2026-10-01', SIX_MAIN));
    const mid = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts'));
    const shortCy2 = await att(6, attemptBody(2, today, today, FOUR_MAIN));
    const badYear = await att(1, attemptBody(3, today, today, SIX_MAIN));
    const badYearMissing = await att(1, { ...attemptBody(1, today, today, SIX_MAIN), course_year: 0 });
    const otherEnr = await att(999999, attemptBody(1, '2026-09-15', '2026-10-01', SIX_MAIN));
    const after = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts'));
    const rowsCy = await rows('SELECT enrollment_id, course_year, attempt_number, attempt_type, result_status FROM student_exam_attempts WHERE enrollment_id = 1 ORDER BY course_year');
    check('EXAM-002', 'A 24-month trade accepts CY1 and CY2 main attempts; CY2 is refused for a 6-month trade; non-existent course year and an unknown/other enrollment are refused with no new row; year identity is bound to the same enrollment',
      cy1.status === 201 && cy2.status === 201 && rowsCy.length === 2 && rowsCy[0].course_year === 1 && rowsCy[1].course_year === 2 && rowsCy.every((r) => r.attempt_type === 'MAIN' && r.result_status === 'PASS')
        && dupCy1.status === 409 && errCode(dupCy1) === 'SUPPLEMENTARY_NOT_ALLOWED'
        && shortCy2.status === 422 && ['ENROLLMENT_OR_YEAR_INVALID', 'COURSE_YEAR_NOT_FOUND', 'INVALID_TRAINING_PATTERN'].includes(errCode(shortCy2))
        && badYear.status === 422 && badYearMissing.status === 422 && otherEnr.status === 422 && after === mid && mid === before + 2,
      `cy1=${brief(cy1)} cy2=${brief(cy2)} rows=${JSON.stringify(rowsCy)}; doubleMain=${brief(dupCy1)}; shortTradeCY2=${brief(shortCy2)}; year3=${brief(badYear)} year0=${brief(badYearMissing)} otherEnrollment=${brief(otherEnr)}; attempts ${before}->${mid}->${after}`);
  } catch (e) { check('EXAM-002', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // EXAM-020 — future-result and IST date boundaries
  // =====================================================================
  try {
    const att = (enr, body) => P.post(`${INST}/enrollments/${enr}/exams`, body);
    const before = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 6'));
    const future = await att(6, attemptBody(1, today, tomorrow, FOUR_MAIN));
    const beforeExam = await att(6, attemptBody(1, today, addDays(today, -1), FOUR_MAIN));
    const validToday = await att(6, attemptBody(1, today, today, FOUR_MAIN));
    const after = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 6'));
    const bs = fs.readFileSync(path.join(ROOT, 'backend/src/Modules/Academic/ExaminationApi.php'), 'utf8');
    const dts = fs.readFileSync(path.join(ROOT, 'frontend/src/lib/datetime.js'), 'utf8');
    const usesIst = /new DateTimeZone\('Asia\/Kolkata'\)/.test(bs) && /timeZone:\s*'Asia\/Kolkata'/.test(dts);
    const row = (await rows('SELECT exam_date, result_declared_on FROM student_exam_attempts WHERE enrollment_id = 6 ORDER BY id DESC LIMIT 1'))[0] || {};
    check('EXAM-020', 'Declared result dated tomorrow (IST) is refused RESULT_NOT_DECLARED, a declaration before the exam date is refused, the current Asia/Kolkata date is accepted, and result/display dates use Asia/Kolkata rather than UTC or the browser zone',
      future.status === 422 && errCode(future) === 'RESULT_NOT_DECLARED' && beforeExam.status === 422 && errCode(beforeExam) === 'RESULT_NOT_DECLARED' && validToday.status === 201 && after === before + 1 && String(row.result_declared_on) === today && usesIst,
      `today(IST)=${today} tomorrow=${tomorrow}; future=${brief(future)} beforeExamDate=${brief(beforeExam)} todayAccepted=${brief(validToday)}; stored=${JSON.stringify(row)}; attempts ${before}->${after}; IST logic in API/display=${usesIst}`);
  } catch (e) { check('EXAM-020', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // EXAM-011 — supplementary covers each outstanding paper once
  // =====================================================================
  try {
    const att = (enr, body) => P.post(`${INST}/enrollments/${enr}/exams`, body);
    const main = await att(3, attemptBody(1, '2026-03-15', '2026-04-01', SIX_FAIL));
    const mainId = Number(main.data?.id ?? main.data?.attempt_id ?? main.data?.data?.id ?? 0) || Number(await scalar('SELECT id FROM student_exam_attempts WHERE enrollment_id = 3 AND course_year = 1 ORDER BY id DESC LIMIT 1'));
    const priorBefore = await rows('SELECT subject_name, result_status, marks_obtained FROM student_exam_subject_results WHERE exam_attempt_id = ? ORDER BY id', [mainId]);
    const supOmits = await att(3, attemptBody(1, '2026-09-15', '2026-10-01', [S('Trade Practical', 100, 80, 'PASS')]));
    const supExtra = await att(3, attemptBody(1, '2026-10-15', '2026-11-01', [S('Trade Practical', 100, 80, 'PASS'), S('Trade Theory', 100, 70, 'PASS'), S('Employability Skills', 100, 60, 'PASS')]));
    const dup = await att(3, attemptBody(1, '2026-09-15', '2026-10-01', [S('Trade Practical', 100, 80, 'PASS'), S('Trade Practical', 100, 80, 'PASS'), S('Trade Theory', 100, 70, 'PASS')]));
    const countAfterBad = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 3'));
    const supGood = await att(3, attemptBody(1, '2026-09-15', '2026-10-01', [S('Trade Practical', 100, 80, 'PASS'), S('Trade Theory', 100, 70, 'PASS')]));
    const priorAfter = await rows('SELECT subject_name, result_status, marks_obtained FROM student_exam_subject_results WHERE exam_attempt_id = ? ORDER BY id', [mainId]);
    const supRows = await rows('SELECT attempt_number, attempt_type, result_status FROM student_exam_attempts WHERE enrollment_id = 3 ORDER BY attempt_number');
    const supSubjects = await rows('SELECT s.subject_name, s.result_status FROM student_exam_subject_results s JOIN student_exam_attempts a ON a.id = s.exam_attempt_id WHERE a.enrollment_id = 3 AND a.attempt_number = 2 ORDER BY s.id');
    check('EXAM-011', 'A supplementary attempt omitting an outstanding paper or including an already-passed paper is refused SUPPLEMENTARY_SUBJECT_INVALID, a duplicate paper is DUPLICATE_SUBJECT_RESULT, and the correct supplementary saves each outstanding paper once while the prior attempt rows stay intact',
      main.status === 201 && supOmits.status === 422 && errCode(supOmits) === 'SUPPLEMENTARY_SUBJECT_INVALID' && supExtra.status === 422 && errCode(supExtra) === 'SUPPLEMENTARY_SUBJECT_INVALID' && dup.status === 422 && errCode(dup) === 'DUPLICATE_SUBJECT_RESULT'
        && countAfterBad === 1 && supGood.status === 201 && JSON.stringify(priorBefore) === JSON.stringify(priorAfter) && supRows.length === 2 && supRows[1].attempt_number === 2 && supRows[1].attempt_type === 'SUPPLEMENTARY' && supRows[1].result_status === 'PASS'
        && supSubjects.length === 2 && supSubjects.every((s) => s.result_status === 'PASS') && supSubjects.map((s) => s.subject_name).sort().join('|') === ['Trade Practical', 'Trade Theory'].sort().join('|'),
      `main=${brief(main)} priorRows=${priorBefore.length}; omitAbsent=${brief(supOmits)} extraPassed=${brief(supExtra)} duplicate=${brief(dup)} rowsAfterBad=${countAfterBad}; good=${brief(supGood)} supRows=${JSON.stringify(supRows)} supSubjects=${JSON.stringify(supSubjects)} priorUnchanged=${JSON.stringify(priorBefore) === JSON.stringify(priorAfter)}`);
  } catch (e) { check('EXAM-011', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // EXAM-022 — atomic attempt/subject/correction writes and concurrency
  // =====================================================================
  try {
    const att = (enr, body) => P.post(`${INST}/enrollments/${enr}/exams`, body);
    // concurrency: two identical main attempts at the same time on enrollment 5 CY1
    const before = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 5'));
    const [c1, c2] = await Promise.all([att(5, attemptBody(1, today, today, FOUR_MAIN)), att(5, attemptBody(1, today, today, FOUR_MAIN))]);
    const afterConc = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 5'));
    const attemptId = Number(await scalar('SELECT id FROM student_exam_attempts WHERE enrollment_id = 5 AND course_year = 1 ORDER BY id DESC LIMIT 1'));
    const subjectCount = Number(await scalar('SELECT COUNT(*) FROM student_exam_subject_results WHERE exam_attempt_id = ?', [attemptId]));
    const results = [c1, c2].map((r) => r.status).sort();
    const concOk = results[0] === 201 && results[1] !== 201 && afterConc === before + 1 && subjectCount === 4;

    // failure before attempt insert (new main on enrollment 4 CY1 needs its own fixture; use enrollment 6? it has attempt)
    // forced failure at subject insert: trigger fails the first subject INSERT after the attempt row was written
    await dbExec("CREATE TRIGGER qa_c2_fail_subject BEFORE INSERT ON student_exam_subject_results FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA forced subject failure'");
    // fresh main attempt target: enrollment 2 CY1 with a fixture PRN/admitted_on (not otherwise examined here)
    await dbExec("UPDATE admissions SET admitted_on = '2025-08-01', prn = ? WHERE id = 11", [`QAPRN11${RUN}`]);
    await dbExec("UPDATE enrollments SET status = 'ACTIVE', confirmed_at = UTC_TIMESTAMP(), confirmed_by = COALESCE(confirmed_by, 1), ended_at = NULL, ended_by = NULL, ended_reason = NULL WHERE id = 2");
    const attBeforeFail = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 2'));
    const failedSubj = await att(2, attemptBody(1, '2026-04-15', '2026-05-01', FOUR_MAIN));
    const attAfterFail = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 2'));
    const subjectsAfterFail = Number(await scalar('SELECT COUNT(*) FROM student_exam_subject_results s JOIN student_exam_attempts a ON a.id = s.exam_attempt_id WHERE a.enrollment_id = 2'));
    await dbExec('DROP TRIGGER qa_c2_fail_subject');
    const retry1 = await att(2, attemptBody(1, '2026-04-15', '2026-05-01', FOUR_MAIN));
    const retry2 = await att(2, attemptBody(1, '2026-04-16', '2026-05-02', FOUR_MAIN));
    const retryCount = Number(await scalar('SELECT COUNT(*) FROM student_exam_attempts WHERE enrollment_id = 2'));
    const retrySubjects = Number(await scalar('SELECT COUNT(*) FROM student_exam_subject_results s JOIN student_exam_attempts a ON a.id = s.exam_attempt_id WHERE a.enrollment_id = 2'));

    // forced failure at the correction snapshot write (AFTER INSERT) rolls back subject + attempt changes
    const subjRow = (await rows('SELECT id, result_status, marks_obtained FROM student_exam_subject_results WHERE exam_attempt_id = ? ORDER BY id LIMIT 1', [attemptId]))[0];
    const corrBefore = Number(await scalar('SELECT COUNT(*) FROM student_exam_result_corrections WHERE exam_attempt_id = ?', [attemptId]));
    await dbExec("CREATE TRIGGER qa_c2_fail_correction AFTER INSERT ON student_exam_result_corrections FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA forced correction failure'");
    const corrFail = await P.post(`${INST}/enrollments/5/exams/${attemptId}/subjects/${subjRow.id}/correction`, { reason: 'QA C2 forced snapshot failure', result_status: 'ABSENT', result_declared_on: today, maximum_marks: 100, marks_obtained: null });
    const subjAfterFail = (await rows('SELECT result_status, marks_obtained FROM student_exam_subject_results WHERE id = ?', [subjRow.id]))[0];
    const attStatus = String(await scalar('SELECT result_status FROM student_exam_attempts WHERE id = ?', [attemptId]));
    const corrAfterFail = Number(await scalar('SELECT COUNT(*) FROM student_exam_result_corrections WHERE exam_attempt_id = ?', [attemptId]));
    await dbExec('DROP TRIGGER qa_c2_fail_correction');
    const corrGood = await P.post(`${INST}/enrollments/5/exams/${attemptId}/subjects/${subjRow.id}/correction`, { reason: 'QA C2 corrected subject result', result_status: 'ABSENT', result_declared_on: today, maximum_marks: 100, marks_obtained: null });
    const corrGoodCount = Number(await scalar('SELECT COUNT(*) FROM student_exam_result_corrections WHERE exam_attempt_id = ?', [attemptId]));
    const subjGood = (await rows('SELECT result_status, marks_obtained FROM student_exam_subject_results WHERE id = ?', [subjRow.id]))[0] || {};
    check('EXAM-022', 'Concurrent duplicate main submissions commit one complete attempt; a forced subject-insert failure leaves no attempt or partial subject rows and the retry succeeds once; a forced correction-snapshot failure rolls back the subject and attempt change and a later correction succeeds once',
      concOk && [500, 503, 409].includes(failedSubj.status) && attAfterFail === attBeforeFail && subjectsAfterFail === 0 && retry1.status === 201 && [409, 422].includes(retry2.status) && retryCount === attBeforeFail + 1 && retrySubjects === 4
        && [500, 503].includes(corrFail.status) && String(subjAfterFail.result_status) === String(subjRow.result_status) && attStatus === 'PASS' && corrAfterFail === corrBefore && corrGood.status === 200 && corrGoodCount === corrBefore + 1 && subjGood.result_status === 'ABSENT' && subjGood.marks_obtained === null,
      `concurrent=${results.join(',')} attempts ${before}->${afterConc} subjects=${subjectCount}; subjectFail=${brief(failedSubj)} rows ${attBeforeFail}->${attAfterFail} subjects=${subjectsAfterFail}; retry=${brief(retry1)} again=${brief(retry2)} attempts=${retryCount} subjects=${retrySubjects}; corrFail=${brief(corrFail)} subject=${JSON.stringify(subjAfterFail)} attempt=${attStatus} corrRows=${corrBefore}->${corrAfterFail}; corrGood=${brief(corrGood)} rows=${corrGoodCount} subject=${JSON.stringify(subjGood)}`);
  } catch (e) { check('EXAM-022', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CERT-009 — NTC issue-date boundaries
  // =====================================================================
  try {
    // single-year completed fixtures: enrollment 2 (student 11) and enrollment 4 (student 13), plus enrollment 1 (2-year, CY1+CY2 PASS from EXAM-002)
    await dbExec("UPDATE enrollments SET status = 'COMPLETED', confirmed_at = COALESCE(confirmed_at, UTC_TIMESTAMP()), confirmed_by = COALESCE(confirmed_by, 1), ended_at = UTC_TIMESTAMP(), ended_by = 1, ended_reason = 'QA C2 completion fixture' WHERE id IN (2,4)");
    await dbExec("INSERT INTO student_exam_attempts (institute_id, enrollment_id, course_year, attempt_number, attempt_type, result_status, exam_date, result_declared_on, recorded_by) VALUES (1, 4, 1, 1, 'MAIN', 'PASS', '2026-03-05', '2026-03-12', 1)");
    await dbExec("UPDATE enrollments SET status = 'COMPLETED', confirmed_at = COALESCE(confirmed_at, UTC_TIMESTAMP()), confirmed_by = COALESCE(confirmed_by, 1), ended_at = UTC_TIMESTAMP(), ended_by = 1, ended_reason = 'QA C2 completion fixture' WHERE id = 1");
    const issue = (enr, date, num) => P.post(`${INST}/enrollments/${enr}/certificate/issue`, { certificate_number: num, issued_on: date });
    const beforeR = await issue(4, '2026-03-11', `QA-C2-NTC-${RUN}-0`);
    const future = await issue(4, tomorrow, `QA-C2-NTC-${RUN}-1`);
    const equalR = await issue(4, '2026-03-12', `QA-C2-NTC-${RUN}-2`);
    const later = await issue(2, '2026-05-10', `QA-C2-NTC-${RUN}-3`);
    const multiBefore = await issue(1, '2026-07-31', `QA-C2-NTC-${RUN}-4`); // latest CY2 result is 2026-08-01
    const multiEqual = await issue(1, '2026-08-01', `QA-C2-NTC-${RUN}-5`);
    const cert2 = (await rows('SELECT issue_status, issued_on FROM student_certificates WHERE enrollment_id = 2'))[0] || {};
    const cert4 = (await rows('SELECT issue_status, issued_on FROM student_certificates WHERE enrollment_id = 4'))[0] || {};
    const cert1 = (await rows('SELECT issue_status, issued_on FROM student_certificates WHERE enrollment_id = 1'))[0] || {};
    const code = fs.readFileSync(path.join(ROOT, 'backend/src/Modules/Academic/ExaminationApi.php'), 'utf8');
    check('CERT-009', 'Certificate issue date before the latest declaration and a future date are both refused CERTIFICATE_DATE_INVALID with no change; equal to the latest declaration and a later non-future date are accepted; for a 2-year trade the latest required declaration (CY2) drives the earliest date; validation uses Asia/Kolkata',
      beforeR.status === 422 && errCode(beforeR) === 'CERTIFICATE_DATE_INVALID' && future.status === 422 && errCode(future) === 'CERTIFICATE_DATE_INVALID' && equalR.status === 201 && String(cert4.issued_on) === '2026-03-12' && cert4.issue_status === 'ISSUED'
        && later.status === 201 && String(cert2.issued_on) === '2026-05-10' && cert2.issue_status === 'ISSUED' && multiBefore.status === 422 && errCode(multiBefore) === 'CERTIFICATE_DATE_INVALID' && multiEqual.status === 201 && String(cert1.issued_on) === '2026-08-01' && cert1.issue_status === 'ISSUED'
        && /new DateTimeZone\('Asia\/Kolkata'\)/.test(code),
      `beforeLatest=${brief(beforeR)} future(${tomorrow})=${brief(future)} equalLatest=${brief(equalR)} later=${brief(later)}; multiBefore=${brief(multiBefore)} multiEqual=${brief(multiEqual)}; cert2=${JSON.stringify(cert2)} cert4=${JSON.stringify(cert4)} cert1=${JSON.stringify(cert1)}`);
  } catch (e) { check('CERT-009', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // CERT-010 — tracking-level certificate presentation (labels, fields)
  // =====================================================================
  try {
    const draft = await P.post(`${INST}/enrollments/6/certificate`, { remarks: 'QA C2 tracking draft', certificate_number: `QA-C2-TRK-${RUN}`, issued_on: today });
    const reg = await P.get(`${INST}/certificate-records?limit=100`);
    const records = reg.data?.data || [];
    const issued = records.find((c) => c.issue_status === 'ISSUED');
    const notIssued = records.find((c) => c.issue_status === 'NOT_ISSUED' && c.draft_certificate_number === `QA-C2-TRK-${RUN}`);
    const regKeys = records.length ? Object.keys(records[0]) : [];
    const forbiddenKeys = /qr|signature|emblem|logo|authority|issuing_agency|verified_by_dgt|ncvet|certificate_hash/i;
    const view = fs.readFileSync(path.join(ROOT, 'frontend/src/views/ExaminationView.vue'), 'utf8');
    const forbiddenUi = /QR code|QR-code|digital signature|Authorised signatory|DGT logo|NCVET logo|emblem|fabricated/i.test(view);
    const wordingOk = /Record official issue details/.test(view) && /Add certificate record/.test(view) && /draft details/i.test(view);
    const certSrc = fs.readFileSync(path.join(ROOT, 'backend/src/Modules/Academic/ExaminationApi.php'), 'utf8');
    const noFakeGen = !/QR|signature|emblem|logo/i.test(certSrc.match(/certificateRegistry[\s\S]{0,1800}/)?.[0] || '');
    const decisions = fs.readFileSync(path.join(ROOT, 'docs/OPEN_DECISIONS.md'), 'utf8');
    const oi05Open = /22-vs-23|23rd field/i.test(decisions) && /TraineeType/.test(decisions);
    check('CERT-010', 'Certificate tracking shows only approved tracking fields (no QR, signature, emblem, logo or authority fields), labels it as a register of externally issued NTCs with distinct draft/NOT_ISSUED vs ISSUED states, and missing authority details stay an open decision (OI-05) instead of invented data',
      draft.status === 201 && draft.data?.issue_status === 'NOT_ISSUED' && reg.status === 200 && Boolean(issued) && Boolean(notIssued) && !forbiddenKeys.test(regKeys.join(',')) && !forbiddenUi && wordingOk && noFakeGen && oi05Open && notIssued.certificate_number == null && Boolean(notIssued.draft_certificate_number) && Boolean(issued.certificate_number),
      `draft=${brief(draft)} registry=${records.length} keys=${regKeys.join(',')}; issued=${issued?.certificate_number}; draft=${notIssued?.draft_certificate_number}/${notIssued?.issue_status} certNo=${notIssued?.certificate_number}; forbiddenKeys=${forbiddenKeys.test(regKeys.join(','))} forbiddenUi=${forbiddenUi} wordingOk=${wordingOk} oi05=${oi05Open}`);
  } catch (e) { check('CERT-010', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SIDH-008 — append-only portal history across observations and resubmission
  // =====================================================================
  try {
    const payload = buildAdmission();
    const created = await P.post(`${INST}/admissions`, payload);
    const admId = Number(created.data?.id ?? created.data?.data?.id ?? created.data?.admission_id ?? 0) || Number(await scalar('SELECT id FROM admissions ORDER BY id DESC LIMIT 1'));
    const approved = await P.post(`${INST}/admissions/${admId}/decision`, { decision: 'APPROVED' });
    // complete the awaited details for this fresh admission (same fields as the admission form)
    await dbExec("UPDATE admissions SET declaration_accepted = 1, admission_undertaking = 1, anti_ragging_undertaking = 1, admission_source = COALESCE(admission_source, 'MANAGEMENT'), previous_iti_training = 0, other_quota = COALESCE(other_quota, 'NONE'), residential_certificate_issue_date = COALESCE(residential_certificate_issue_date, '2026-01-01'), residential_certificate_authority = COALESCE(residential_certificate_authority, 'QA Authority') WHERE id = ?", [admId]);
    const srn = `QASRN8${RUN}`.toUpperCase();
    const ref = `QA-REF-8-${RUN}`;
    const prn = `QAPRN8${RUN}`.toUpperCase();
    const p1 = await P.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'DET_UPLOADED', portal_reference: ref + '-DET1', state_registration_number: srn });
    const p2 = await A.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'SENT_BACK', portal_reference: ref + '-SB', portal_return_stage: 'DET' });
    const histAfterSb = await rows('SELECT event_type, portal_status, return_stage, portal_reference, prn, recorded_by, recorded_at FROM admission_portal_history WHERE admission_id = ? ORDER BY id', [admId]);
    const histBeforeResub = await P.get(`${INST}/admissions/${admId}/history`);
    const reviewBeforeResub = histBeforeResub.data?.data?.review_history || [];
    // corrected application resubmitted (same payload with a clarified name) -> previous review history is preserved
    const corrPayload = { ...payload, student: { ...payload.student, full_name: 'QA SIDH Flow Trainee Corrected' } };
    const resub = await A.post(`${INST}/admissions/${admId}/resubmit`, { ...corrPayload, resubmission_note: 'Corrected as requested by DET' });
    const p3 = await P.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'DET_UPLOADED', portal_reference: ref + '-DET2', state_registration_number: srn });
    const p4 = await A.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: ref + '-VER', prn });
    const hist = await P.get(`${INST}/admissions/${admId}/history`);
    const portalHist = hist.data?.data?.portal_history || [];
    const reviewHist = hist.data?.data?.review_history || [];
    const histLenBeforeReplay = portalHist.length;
    const replay = await P.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'DET_UPLOADED', portal_reference: 'REPLAY', state_registration_number: srn });
    const badStage = await P.post(`${INST}/admissions/${admId}/portal-status`, { portal_status: 'SENT_BACK', portal_reference: 'NO-STAGE' });
    const histAfter = await P.get(`${INST}/admissions/${admId}/history`);
    const portalAfter = histAfter.data?.data?.portal_history || [];
    const statuses = portalHist.map((h) => [h.portal_status, h.return_stage || '', h.portal_reference, h.prn || '', h.actor_name]);
    check('SIDH-008', 'Every accepted portal observation is appended with actor, status, return stage, reference and PRN: DET_UPLOADED, SENT_BACK(DET) by another user, resubmission review history, DET_UPLOADED and SIDH_VERIFIED; earlier entries stay unchanged, replayed or invalid transitions add no false success entry and timestamps are present',
      created.status === 201 && approved.status === 200 && p1.status === 200 && p2.status === 200 && resub.status === 200 && p3.status === 200 && p4.status === 200
        && portalHist.length === 4 && statuses[0][0] === 'DET_UPLOADED' && statuses[1][0] === 'SENT_BACK' && statuses[1][1] === 'DET' && statuses[2][0] === 'DET_UPLOADED' && statuses[2][2] === ref + '-DET2' && statuses[3][0] === 'SIDH_VERIFIED' && statuses[3][3] === prn
        && statuses[0][4] === 'qaprincipal' && statuses[1][4].startsWith('admin') && statuses[3][4].startsWith('admin')
        && portalHist.every((h) => h.recorded_at && h.actor_name) && reviewBeforeResub.length >= 2 && reviewHist.length >= reviewBeforeResub.length && JSON.stringify(reviewHist.slice(0, reviewBeforeResub.length)) === JSON.stringify(reviewBeforeResub)
        && replay.status === 409 && errCode(replay) === 'INVALID_PORTAL_TRANSITION' && badStage.status === 422 && errCode(badStage) === 'RETURN_STAGE_REQUIRED' && portalAfter.length === histLenBeforeReplay
        && JSON.stringify(portalAfter.slice(0, histLenBeforeReplay)) === JSON.stringify(portalHist),
      `created=${brief(created)} id=${admId} approved=${brief(approved)}; p1=${brief(p1)} p2=${brief(p2)} resub=${brief(resub)} p3=${brief(p3)} p4=${brief(p4)}; portalHist=${JSON.stringify(statuses)}; reviewHist=${reviewHist.map((h) => `${h.from_status}->${h.to_status}:${h.decision_note}:${h.actor_name}`).join(' | ')}; replay=${brief(replay)} badStage=${brief(badStage)} historyLen=${histLenBeforeReplay}->${portalAfter.length}`);
  } catch (e) { check('SIDH-008', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SIDH-011 — Add email only before upload
  // =====================================================================
  try {
    // admission 13 pre-upload with blank registered email; admission 11 second record with blank email
    await dbExec('UPDATE students SET email = NULL WHERE id IN (11, 13, 17)');
    // admission 14 keeps its registered email; it is the DET-uploaded record for the locked negative check
    const enrollBefore = await rows('SELECT id, status FROM enrollments WHERE id IN (4, 5) ORDER BY id');
    const feesBefore = Number(await scalar('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id IN (4, 5)'));
    const auditBefore = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMISSION_EMAIL_RECORDED'"));
    const list13Before = (await P.get(`${INST}/admissions/13`)).data?.data?.pending_details_count;
    const pendingBefore = Number(list13Before) || 0;
    const email14Before = await scalar('SELECT email FROM students WHERE id = 14');
    const badFormat = await P.post(`${INST}/admissions/13/email`, { email: 'not-an-email' });
    const valid = await P.post(`${INST}/admissions/13/email`, { email: `qa.email13.${RUN}@test.local` });
    const email13 = String(await scalar('SELECT email FROM students WHERE id = 13'));
    const auditAfter = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMISSION_EMAIL_RECORDED'"));
    const detail13 = await P.get(`${INST}/admissions/13`);
    const dup = await P.post(`${INST}/admissions/17/email`, { email: `qa.email13.${RUN}@test.local` });
    const email17 = await scalar('SELECT email FROM students WHERE id = 17');
    const locked = await P.post(`${INST}/admissions/14/email`, { email: `qa.email14.${RUN}@test.local` });
    const email14 = await scalar('SELECT email FROM students WHERE id = 14');
    const enrollAfter = await rows('SELECT id, status FROM enrollments WHERE id IN (4, 5) ORDER BY id');
    const feesAfter = Number(await scalar('SELECT COUNT(*) FROM student_fee_accounts WHERE enrollment_id IN (4, 5)'));
    const afterCount = detail13.data?.data?.pending_details_count;
    const pendingAfter = Number(afterCount ?? 0);
    check('SIDH-011', 'Add email records a valid unique email on a pre-upload admission, clears the missing-email pending item, writes one audit row and leaves enrollment/fee state unchanged; invalid format is 422, a duplicate email is refused, and after DET upload the action is refused OFFICIAL_ADMISSION_LOCKED',
      badFormat.status === 422 && errCode(badFormat) === 'VALIDATION_FAILED' && valid.status === 200 && email13 === `qa.email13.${RUN}@test.local` && auditAfter === auditBefore + 1
        && Number(detail13.data?.data?.pending_details_count) === Number(list13Before) - 1 && pendingAfter <= pendingBefore && dup.status === 409 && errCode(dup) === 'EMAIL_IN_USE' && email17 === null
        && locked.status === 409 && errCode(locked) === 'OFFICIAL_ADMISSION_LOCKED' && email14 === email14Before && JSON.stringify(enrollBefore) === JSON.stringify(enrollAfter) && feesBefore === feesAfter,
      `badFormat=${brief(badFormat)} valid=${brief(valid)} email13=${email13} audit+${auditAfter - auditBefore}; pending13=${list13Before}->${afterCount} (beforeCount=${pendingBefore}); duplicate=${brief(dup)} email17=${email17} locked=${brief(locked)} email14=${email14}; enrollment/fees unchanged=${JSON.stringify(enrollBefore) === JSON.stringify(enrollAfter) && feesBefore === feesAfter}`);
  } catch (e) { check('SIDH-011', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SIDH-013 — legacy SENT_BACK without source is UNKNOWN; new one is refused
  // =====================================================================
  try {
    // admission 11: upgraded legacy fixture (SENT_BACK with no recorded source is stored as UNKNOWN)
    await dbExec("UPDATE admissions SET portal_status = 'SENT_BACK', portal_return_stage = 'UNKNOWN', portal_reference = 'LEGACY-SB-1' WHERE id = 11");
    await dbExec("INSERT INTO admission_portal_history (institute_id, admission_id, event_type, portal_status, return_stage, portal_reference, recorded_by) VALUES (1, 11, 'OBSERVED', 'SENT_BACK', 'UNKNOWN', 'LEGACY-SB-1', 1)");
    const legacyDetail = await P.get(`${INST}/admissions/11`);
    const legacyHistory = await P.get(`${INST}/admissions/11/history`);
    const legacyRow = (legacyHistory.data?.data?.portal_history || []).find((h) => h.portal_reference === 'LEGACY-SB-1') || {};
    const dbStage = String(await scalar('SELECT portal_return_stage FROM admissions WHERE id = 11'));
    const histBefore = (legacyHistory.data?.data?.portal_history || []).length;
    // admission 13: DET uploaded then a new SENT_BACK without a return stage is refused and not guessed
    const srn13 = `QASRN13${RUN}`.toUpperCase();
    const det13 = await P.post(`${INST}/admissions/13/portal-status`, { portal_status: 'DET_UPLOADED', portal_reference: `QA-13-DET-${RUN}`, state_registration_number: srn13 });
    const noStage = await P.post(`${INST}/admissions/13/portal-status`, { portal_status: 'SENT_BACK', portal_reference: 'QA-13-NO-STAGE' });
    const after13 = await rows('SELECT portal_status, portal_return_stage, portal_reference FROM admissions WHERE id = 13');
    const hist13 = await rows('SELECT portal_status, return_stage FROM admission_portal_history WHERE admission_id = 13');
    const auditGuessed = Number(await scalar("SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 13 AND portal_status = 'SENT_BACK'"));
    check('SIDH-013', 'A legacy SENT_BACK row without a recorded source is stored and shown as UNKNOWN (never guessed DET/SIDH) and remains readable; a new SENT_BACK without a source is refused RETURN_STAGE_REQUIRED and neither guesses nor overwrites the return stage',
      legacyDetail.status === 200 && String(legacyDetail.data?.data?.portal_status) === 'SENT_BACK' && String(legacyDetail.data?.data?.portal_return_stage) === 'UNKNOWN' && legacyRow.return_stage === 'UNKNOWN' && dbStage === 'UNKNOWN' && histBefore >= 1
        && det13.status === 200 && noStage.status === 422 && errCode(noStage) === 'RETURN_STAGE_REQUIRED' && after13.length === 1 && after13[0].portal_status === 'DET_UPLOADED' && after13[0].portal_return_stage === null && after13[0].portal_reference === `QA-13-DET-${RUN}`
        && hist13.length === 1 && auditGuessed === 0,
      `legacy: detail=${legacyDetail.status}/stage=${legacyDetail.data?.data?.portal_return_stage} historyRow=${legacyRow.return_stage}/${legacyRow.portal_status} db=${dbStage}; newWithoutStage: det=${brief(det13)} sentBack=${brief(noStage)} admission=${JSON.stringify(after13)} history=${JSON.stringify(hist13)}`);
  } catch (e) { check('SIDH-013', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SIDH-012 — trusted sync entry point applies the same gates
  // =====================================================================
  try {
    const mockFile = path.join(ROOT, '.qa_work/sidh_mock.json');
    const setMock = (bySrn) => fs.writeFileSync(mockFile, JSON.stringify({ bySrn, full: [] }), 'utf8');
    const env = { SIDH_API_ENABLED: 'true', SIDH_API_BASE_URL: 'http://127.0.0.1:8099', SIDH_API_CLIENT_ID: 'qa-client', SIDH_API_CLIENT_SECRET: 'qa-secret', SIDH_API_INSTITUTE_CODE: 'QA-MOCK', SIDH_API_USERNAME: 'qa', SIDH_API_PASSWORD: 'qa' };
    const sync = (args) => cli('backend/bin/sidh-sync.php', args, env);

    // 1) missing details (admission 11: SENT_BACK UNKNOWN, email blank) + SRN fixture
    const srn11 = `QASRN11${RUN}`.toUpperCase();
    await dbExec('UPDATE admissions SET state_registration_number = ? WHERE id = 11', [srn11]);
    setMock({ [srn11]: { srn: srn11, portal_status: 'DET_UPLOADED', portal_reference: `QA-11-SYNC-${RUN}` } });
    const hist11Before = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 11'));
    const syncMissing = await sync([`--srn=${srn11}`, '--institute-id=1']);
    const hist11After = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 11'));
    const portal11 = String(await scalar('SELECT portal_status FROM admissions WHERE id = 11'));

    // 2) invalid transition / invalid PRN on the verified admission 1 and on admission 14
    setMock({ SRN46597734: { srn: 'SRN46597734', portal_status: 'DET_UPLOADED', portal_reference: `QA-REVERSE-${RUN}` } });
    const hist1Before = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 1'));
    const syncInvalid = await sync(['--srn=SRN46597734', '--institute-id=1']);
    const hist1After = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 1'));
    const portal1 = String(await scalar('SELECT portal_status FROM admissions WHERE id = 1'));

    const srn14 = 'DOC226093358';
    // invalid PRN: admission 13 is DET_UPLOADED (from SIDH-013) with no PRN yet; SIDH_VERIFIED without a PRN must be refused
    const srn13 = `QASRN13${RUN}`.toUpperCase();
    setMock({ [srn13]: { srn: srn13, portal_status: 'SIDH_VERIFIED', portal_reference: `QA-13-NOPRN-${RUN}`, prn: null } });
    const hist13Before = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 13'));
    const syncNoPrn = await sync([`--srn=${srn13}`, '--institute-id=1']);
    const hist13AfterNoPrn = Number(await scalar('SELECT COUNT(*) FROM admission_portal_history WHERE admission_id = 13'));
    const prn13AfterNoPrn = await scalar('SELECT prn FROM admissions WHERE id = 13');

    // 3) eligible record: valid synthetic official observation on admission 14 -> same outcome as manual path
    const prn14 = String(await scalar('SELECT prn FROM admissions WHERE id = 14'));
    setMock({ [srn14]: { srn: srn14, portal_status: 'SIDH_VERIFIED', portal_reference: `QA-14-VER-${RUN}`, prn: prn14 } });
    const auditBefore = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMISSION_PORTAL_SIDH_VERIFIED'"));
    const syncGood = await sync([`--srn=${srn14}`, '--institute-id=1']);
    const adm14 = (await rows('SELECT portal_status, verification_status, prn, portal_reference FROM admissions WHERE id = 14'))[0] || {};
    const row14h = (await rows("SELECT event_type, portal_status, portal_reference, recorded_by, COALESCE((SELECT username FROM users WHERE id = admission_portal_history.recorded_by), 'System sync') AS actor FROM admission_portal_history WHERE admission_id = 14 ORDER BY id DESC LIMIT 1"))[0] || {};
    const enroll5 = String(await scalar('SELECT status FROM enrollments WHERE id = 5'));
    const auditAfter = Number(await scalar("SELECT COUNT(*) FROM auth_audit_logs WHERE event_code = 'ADMISSION_PORTAL_SIDH_VERIFIED'"));

    // manual path on admission 13 (already DET_UPLOADED by SIDH-013): SENT_BACK missing-stage already refused; now SIDH_VERIFIED manually
    const prn13 = `QAPRN13B${RUN}`.toUpperCase();
    const manualVer = await P.post(`${INST}/admissions/13/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: `QA-13-MAN-${RUN}`, prn: prn13 });
    const adm13 = (await rows('SELECT portal_status, verification_status, prn FROM admissions WHERE id = 13'))[0] || {};
    const row13h = (await rows("SELECT event_type, portal_status, portal_reference, COALESCE((SELECT username FROM users WHERE id = admission_portal_history.recorded_by), 'System sync') AS actor FROM admission_portal_history WHERE admission_id = 13 ORDER BY id DESC LIMIT 1"))[0] || {};
    const enroll4 = String(await scalar('SELECT status FROM enrollments WHERE id = 4'));
    const syncOut = `${syncGood.stdout}\n${syncGood.stderr}`;
    const syncRefusedText = `${syncMissing.stdout}\n${syncMissing.stderr}`;
    const missingOk = syncMissing.exit !== 0 && /EMAIL_REQUIRED_FOR_PORTAL|DETAILS_PENDING|UNDERTAKING|required/i.test(syncRefusedText) && hist11After === hist11Before && portal11 === 'SENT_BACK';
    const invalidOk = syncInvalid.exit !== 0 && /INVALID_PORTAL_TRANSITION/i.test(`${syncInvalid.stdout}${syncInvalid.stderr}`) && hist1After === hist1Before && portal1 === 'SIDH_VERIFIED';
    const noPrnOk = syncNoPrn.exit !== 0 && /PRN_REQUIRED/i.test(`${syncNoPrn.stdout}${syncNoPrn.stderr}`) && hist13AfterNoPrn === hist13Before && prn13AfterNoPrn === null;
    const sameOutcome = syncGood.exit === 0 && /Syncing admission with SRN/.test(syncOut) && adm14.portal_status === 'SIDH_VERIFIED' && adm14.verification_status === 'VERIFIED' && adm14.prn === prn14 && row14h.event_type === 'OBSERVED' && row14h.portal_status === 'SIDH_VERIFIED' && row14h.actor === 'System sync' && enroll5 === 'ACTIVE' && auditAfter === auditBefore + 1
      && manualVer.status === 200 && adm13.portal_status === 'SIDH_VERIFIED' && adm13.verification_status === 'VERIFIED' && adm13.prn === prn13 && row13h.event_type === 'OBSERVED' && row13h.portal_status === 'SIDH_VERIFIED' && row13h.actor === 'qaprincipal' && enroll4 === 'COMPLETED';
    // institute scoping: run sync for the same SRN with a mock institute mismatch is not available; assert tool passes --institute-id and refuses unknown institute id
    const badScope = await sync([`--srn=${srn14}`, '--institute-id=999']);
    const scopeOk = badScope.exit !== 0 && /not found|different institute|refused/i.test(`${badScope.stdout}${badScope.stderr}`);
    check('SIDH-012', 'The trusted SIDH sync refuses a missing-detail record and an invalid transition/PRN with non-zero exit and no observation, applies a valid observation to the eligible record with the same state, history row and audit as the manual endpoint (actor System sync), and refuses an out-of-scope institute',
      missingOk && invalidOk && noPrnOk && sameOutcome && scopeOk,
      `missingDetails=${brief(syncMissing)} exit=${syncMissing.exit} text=${syncRefusedText.replace(/\s+/g, ' ').slice(0, 180)} hist11=${hist11Before}->${hist11After}; invalid exit=${syncInvalid.exit} text=${`${syncInvalid.stdout}${syncInvalid.stderr}`.replace(/\s+/g, ' ').slice(0, 160)} hist1=${hist1Before}->${hist1After} portal1=${portal1}; noPrnText=${`${syncNoPrn.stdout}${syncNoPrn.stderr}`.replace(/\s+/g, ' ').slice(0, 120)}; noPrn exit=${syncNoPrn.exit} hist13=${hist13Before}->${hist13AfterNoPrn} prn13=${prn13AfterNoPrn}; syncGood exit=${syncGood.exit} out=${syncOut.replace(/\s+/g, ' ').slice(0, 120)} adm14=${JSON.stringify(adm14)} row=${JSON.stringify(row14h)} enroll5=${enroll5} audit+${auditAfter - auditBefore}; manual=${brief(manualVer)} adm13=${JSON.stringify(adm13)} row=${JSON.stringify(row13h)} enroll4=${enroll4}; badScope exit=${badScope.exit}`);
  } catch (e) { check('SIDH-012', 'probe error', false, e.stack || e.message); }

  // =====================================================================
  // SIDH-014 — no unapproved export/upload or 23rd-field claim
  // =====================================================================
  try {
    const apiSrc = ['backend/routes/api.php', 'backend/src/Modules/Academic/AdmissionPortal.php', 'backend/src/Modules/Academic/AdmissionReview.php'].map((f) => fs.readFileSync(path.join(ROOT, f), 'utf8')).join('\n');
    const routeHasUploadExport = /sidh[_-]?(export|upload)|(export|upload)[_-]?sidh/i.test(apiSrc);
    const crafted = [];
    for (const [method, p] of [['GET', '/api/institutes/1/sidh-export'], ['POST', '/api/institutes/1/sidh-upload'], ['POST', '/api/institutes/1/admissions/export'], ['POST', '/api/institutes/1/admissions/upload'], ['GET', '/api/institutes/1/sidh-sync']]) {
      crafted.push([p, method === 'GET' ? await P.get(p) : await P.post(p, {})]);
    }
    const probePort = await (await fetch(`${API_BASE}/api/health`)).json();
    const sidhDoc = fs.readFileSync(path.join(ROOT, 'docs/SIDH_INTEGRATION.md'), 'utf8');
    const decisions = fs.readFileSync(path.join(ROOT, 'docs/OPEN_DECISIONS.md'), 'utf8');
    const traineeTypes = (await rows('SELECT DISTINCT trainee_type FROM admissions')).map((r) => r.trainee_type);
    const admCols = (await rows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions'")).map((r) => r.COLUMN_NAME);
    const guessedCols = admCols.filter((c) => /sidh_field|field_23|export_format|quota_from_trainee|trainee_type_mapped/i.test(c));
    const routesAll404 = crafted.every(([, r]) => r.status === 404);
    const reviewFields = (await rows("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admissions' AND COLUMN_NAME IN ('trainee_type','portal_status','portal_reference','portal_return_stage','prn','state_registration_number')")).length;
    check('SIDH-014', 'No SIDH export/upload API or tooling is exposed (route inventory has none and crafted export/upload requests are 404), docs describe manual observation only, the data follows the approved admission fields without a guessed 23rd field or TraineeType mapping, and TraineeType values stay as recorded',
      !routeHasUploadExport && routesAll404 && /does not upload to|does not generate a portal upload file|records observed state/i.test(sidhDoc) && /OI-01|OI-10|23rd|22 fields|22-field/i.test(decisions) && guessedCols.length === 0 && reviewFields === 6 && traineeTypes.includes('TRAINEE') && Boolean(probePort?.status === 'ok' || probePort?.test_database),
      `routeHasUploadExport=${routeHasUploadExport}; crafted=${crafted.map(([p, r]) => `${p}=${brief(r)}`).join(' ')}; docsManual=${/does not upload to|records observed state/i.test(sidhDoc)} decisionsOpen=${/OI-01|OI-10|23rd|22 fields|22-field/i.test(decisions)} guessedCols=${guessedCols.join(',') || 'none'} approvedFields=${reviewFields} traineeTypes=${traineeTypes.join(',')}`);
  } catch (e) { check('SIDH-014', 'probe error', false, e.stack || e.message); }

  // ---------- evidence ----------
  const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
  const cases = {};
  for (const c of checks) {
    const entry = cases[c.caseId] || { pass: true, checks: 0, passed: 0, failed: 0, evidence: [] };
    entry.checks += 1;
    if (c.pass) entry.passed += 1; else { entry.pass = false; entry.failed += 1; }
    if (entry.evidence.length < 12) entry.evidence.push(`${c.pass ? 'PASS' : 'FAIL'} ${c.name} — ${c.detail}`);
    cases[c.caseId] = entry;
  }
  const out = { group: 'exam_sidh_cert', database: DB_NAME, apiBase: API_BASE, apiBase2: API_BASE2, generatedAt: new Date().toISOString(), checks, summary, cases, facts };
  fs.mkdirSync(path.dirname(OUT), { recursive: true });
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`\nSIDH/Exam/Cert probe: ${summary.passed}/${summary.total} checks passed, ${summary.failed} failed. Evidence: ${OUT}`);
  for (const [id, c] of Object.entries(cases)) console.log(`  ${c.pass ? 'PASS' : 'FAIL'} ${id} (${c.passed}/${c.checks})`);
  process.exitCode = summary.failed ? 2 : 0;
}

main().catch((err) => {
  console.error(err.stack || err.message);
  try {
    const summary = { total: checks.length, passed: checks.filter((c) => c.pass).length, failed: checks.filter((c) => !c.pass).length };
    fs.mkdirSync(path.dirname(OUT), { recursive: true });
    fs.writeFileSync(OUT, JSON.stringify({ group: 'exam_sidh_cert', database: DB_NAME, apiBase: API_BASE, generatedAt: new Date().toISOString(), error: err.message, checks, summary, facts }, null, 2), 'utf8');
  } catch {}
  process.exitCode = 1;
});
