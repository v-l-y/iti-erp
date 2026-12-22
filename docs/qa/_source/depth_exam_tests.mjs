/**
 * Exam, result-correction and NTC-tracking P0 depth tests (Cycle 1, tranche 3).
 * Runs only against a disposable synthetic QA database and never prints PII.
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
const OUT = process.env.QA_EXAM_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212h';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_EXAM_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const EXAM_DATE = '2026-03-01';
const DECLARED = '2026-04-01';
const results = [];
const facts = {};

function sql(q) {
  return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8', env: { ...process.env } }).trim();
}
function check(caseId, name, pass, detail = '') {
  results.push({ caseId, name, pass: Boolean(pass), detail });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name}${detail ? ' | ' + detail : ''}`);
}
function errCode(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function subject(name, marks, status = 'PASS', max = 100) {
  return { subject_name: name, maximum_marks: max, marks_obtained: marks, result_status: status };
}
const boundary4 = () => [
  subject('Trade Practical', 60), subject('Formative Assessment', 60),
  subject('Trade Theory', 33), subject('Employability Skills', 33),
];
const pass4 = () => [
  subject('Trade Practical', 70), subject('Formative Assessment', 65),
  subject('Trade Theory', 45), subject('Employability Skills', 40),
];
const boundary6 = () => [...boundary4(), subject('Workshop Calculation and Science', 33), subject('Engineering Drawing', 33)];
const failTheory4 = (marks = 20) => [
  subject('Trade Practical', 70), subject('Formative Assessment', 65),
  subject('Trade Theory', marks, 'FAIL'), subject('Employability Skills', 40),
];
function attemptBody({ subjects, overall = 'PASS', attendance = 85, examDate = EXAM_DATE, declared = DECLARED, relaxation, remarks }) {
  const b = { course_year: 1, exam_date: examDate, result_declared_on: declared, result_status: overall, subjects };
  if (attendance !== undefined) b.attendance_percentage = attendance;
  if (relaxation !== undefined) b.attendance_relaxation_reason = relaxation;
  if (remarks !== undefined) b.remarks = remarks;
  return b;
}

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
  async login() {
    const r = await this.req('/api/auth/login', { method: 'POST', auth: false, body: { identifier: this.email, password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} login failed ${r.status} ${r.data?.error?.code || ''}`);
    this.user = r.data.user;
    this.cookie = (r.headers.get('set-cookie') || '').split(';')[0];
    this.csrf = (await this.req('/api/auth/csrf')).data?.csrf_token || '';
    await this.refreshStepUp();
  }
  async refreshStepUp() {
    const r = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } });
    if (r.status !== 200) throw new Error(`${this.label} step-up failed ${r.status} ${errCode(r)}`);
    this.stepUp = r.data?.step_up_token || '';
  }
  get(path) { return this.req(path); }
  post(path, body) { return this.req(path, { method: 'POST', body }); }
}

async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD, 'Principal');
  const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD, 'Admin');
  await p.login(); await a.login();
  if (p.user.id === a.user.id) throw new Error('Sessions not distinct');

  const ids = sql(`USE ${DB_NAME}; SELECT e.id FROM enrollments e JOIN admissions ad ON ad.id=e.admission_id JOIN batches b ON b.id=ad.batch_id WHERE e.institute_id=1 AND e.status='ACTIVE' AND ad.prn IS NOT NULL AND b.batch_code='TEST-FINISHED-2025-I' ORDER BY e.id;`).split(/\s+/).map(Number);
  if (ids.length < 5) throw new Error(`Need at least 5 fresh finished trainees, found ${ids.join(',')}`);
  const [tA, tB, tD, tE, tF] = ids;
  facts.trainees = { tA, tB, tD, tE, tF };
  const examOf = async (id) => (await p.get(`/api/institutes/1/enrollments/${id}/exams`)).data;
  const postExam = (who, id, body) => who.post(`/api/institutes/1/enrollments/${id}/exams`, body);

  // --- Setup an applicable fee structure for 2025-admitted finished trainees; open tA account with dues.
  let feeReady = false, feeAccountId = null, feeBefore = null;
  const tradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE trade_name='Data Entry Operator' LIMIT 1;`));
  const headsRes = await p.get('/api/institutes/1/fee-heads');
  const heads = (headsRes.data?.data || []).filter((h) => h.status === 'ACTIVE').slice(0, 2);
  if (heads.length >= 2) {
    const sf = await a.post('/api/institutes/1/fee-structures', {
      cts_trade_id: tradeId, structure_code: `QA-EX-${SUFFIX}`, structure_name: `QA exam-depth rate ${SUFFIX}`,
      effective_from: '2025-01-01', items: heads.map((h) => ({ fee_head_id: h.id, amount: '1000.00' })),
    });
    if (sf.status === 201) {
      await p.refreshStepUp();
      const act = await p.post(`/api/institutes/1/fee-structures/${sf.data.id}/activate`, {});
      if (act.status === 200 || act.status === 201) {
        const open = await p.post(`/api/institutes/1/enrollments/${tA}/fee-account`, {});
        if (open.status === 201) {
          feeAccountId = Number(open.data.id);
          const d = await p.get(`/api/institutes/1/fee-accounts/${feeAccountId}`);
          feeBefore = d.data?.data?.account?.balance;
          feeReady = Number(feeBefore) > 0;
          facts.feeAccountId = feeAccountId;
        } else {
          console.log(`INFO fee account open failed: ${open.status} ${errCode(open)}`);
        }
      } else {
        console.log(`INFO fee structure activate failed: ${act.status} ${errCode(act)}`);
      }
    } else {
      console.log(`INFO fee structure create failed: ${sf.status} ${errCode(sf)}`);
    }
  }
  console.log(`INFO feeReady=${feeReady} account=${feeAccountId} balance=${feeBefore}`);

  // --- EXAM-004 boundaries + EXAM-005 aggregate + EXAM-003 non-engineering subject set on tA.
  const startA = await examOf(tA);
  const invalidPractical = await postExam(a, tA, attemptBody({ subjects: [subject('Trade Practical', 59), subject('Formative Assessment', 60), subject('Trade Theory', 33), subject('Employability Skills', 33)] }));
  const invalidFormative = await postExam(a, tA, attemptBody({ subjects: [subject('Trade Practical', 60), subject('Formative Assessment', 59), subject('Trade Theory', 33), subject('Employability Skills', 33)] }));
  const invalidTheory = await postExam(a, tA, attemptBody({ subjects: [subject('Trade Practical', 60), subject('Formative Assessment', 60), subject('Trade Theory', 32), subject('Employability Skills', 33)] }));
  const invalidEmploy = await postExam(a, tA, attemptBody({ subjects: [subject('Trade Practical', 60), subject('Formative Assessment', 60), subject('Trade Theory', 33), subject('Employability Skills', 32)] }));
  const afterInvalid = await examOf(tA);
  check('EXAM-004', 'Boundary marks below 60/33 with PASS are refused; exact-boundary PASS is accepted separately',
    startA.attempts.length === 0 && [invalidPractical, invalidFormative, invalidTheory, invalidEmploy].every((r) => r.status === 422 && errCode(r) === 'SUBJECT_PASS_MARK_MISMATCH') && afterInvalid.attempts.length === 0,
    `practical59=${invalidPractical.status}/${errCode(invalidPractical)}, formative59=${invalidFormative.status}/${errCode(invalidFormative)}, theory32=${invalidTheory.status}/${errCode(invalidTheory)}, employability32=${invalidEmploy.status}/${errCode(invalidEmploy)}, attemptsAfter=${afterInvalid.attempts.length}`);

  const wrongOverallPass = await postExam(a, tA, attemptBody({ subjects: pass4(), overall: 'FAIL' }));
  const wrongOverallFail = await postExam(a, tA, attemptBody({ subjects: [subject('Trade Practical', 70), subject('Formative Assessment', 65), subject('Trade Theory', 20, 'FAIL'), subject('Employability Skills', 40)], overall: 'PASS' }));
  const undeclared = await postExam(a, tA, attemptBody({ subjects: pass4(), overall: 'PENDING' }));
  check('EXAM-005', 'Overall PASS/FAIL must equal aggregate subject outcome; undeclared outcome refused',
    wrongOverallPass.status === 422 && errCode(wrongOverallPass) === 'RESULT_MISMATCH' && wrongOverallFail.status === 422 && errCode(wrongOverallFail) === 'RESULT_MISMATCH' && undeclared.status === 422 && errCode(undeclared) === 'RESULT_NOT_DECLARED',
    `allPass+overallFail=${wrongOverallPass.status}/${errCode(wrongOverallPass)}, oneFail+overallPass=${wrongOverallFail.status}/${errCode(wrongOverallFail)}, PENDING=${undeclared.status}/${errCode(undeclared)}`);

  const missing = await postExam(a, tA, attemptBody({ subjects: pass4().slice(0, 3) }));
  const unknown = await postExam(a, tA, attemptBody({ subjects: [...pass4(), subject('Mathematics', 80)] }));
  const duplicate = await postExam(a, tA, attemptBody({ subjects: [...pass4(), subject('trade   theory', 40)] }));
  const afterBadSets = await examOf(tA);
  check('EXAM-003', 'Non-engineering main attempt requires the four CTS subjects; missing, unrelated and duplicate subjects refused',
    missing.status === 422 && errCode(missing) === 'CTS_SUBJECTS_REQUIRED' && unknown.status === 422 && errCode(unknown) === 'SUBJECT_NOT_IN_CTS_SCHEME' && duplicate.status === 422 && errCode(duplicate) === 'DUPLICATE_SUBJECT_RESULT' && afterBadSets.attempts.length === 0,
    `missing=${missing.status}/${errCode(missing)}, unrelated=${unknown.status}/${errCode(unknown)}, duplicate=${duplicate.status}/${errCode(duplicate)}, attemptsAfter=${afterBadSets.attempts.length}`);

  const validA = await postExam(a, tA, attemptBody({ subjects: boundary4() }));
  const afterA = await examOf(tA);
  check('EXAM-004', 'Exact 60% practical/formative and 33% other-subject PASS boundaries are accepted',
    validA.status === 201 && validA.data?.attempt_number === 1 && validA.data?.attempt_type === 'MAIN' && validA.data?.result_status === 'PASS' && afterA.attempts.length === 1 && afterA.subjects.length === 4,
    `status=${validA.status}, attempt=${validA.data?.attempt_number}/${validA.data?.attempt_type}, overall=${validA.data?.result_status}, subjects=${afterA.subjects.length}`);
  if (validA.status !== 201) throw new Error('Main valid attempt on tA failed; cannot continue certificate flow');

  // --- EXAM-008 attendance boundary on tD (regular trainee).
  const admNoRelax = await postExam(a, tD, attemptBody({ subjects: pass4(), attendance: 79.99 }));
  const admTryRelax = await postExam(a, tD, attemptBody({ subjects: pass4(), attendance: 79.99, relaxation: 'QA admin attempt' }));
  await p.refreshStepUp();
  const princRelax = await postExam(p, tD, attemptBody({ subjects: pass4(), attendance: 79.99, relaxation: 'QA Principal relaxation after attendance review' }));
  const afterD = await examOf(tD);
  const relaxAttempt = afterD.attempts[0];
  check('EXAM-008', 'Attendance below 80% blocked for Admin; Principal-only relaxation accepted and recorded',
    admNoRelax.status === 409 && errCode(admNoRelax) === 'ATTENDANCE_BELOW_80' && admTryRelax.status === 403 && errCode(admTryRelax) === 'RELAXATION_PRINCIPAL_ONLY' && princRelax.status === 201 && relaxAttempt?.attendance_percentage === '79.99' && relaxAttempt?.attendance_relaxation_reason === 'QA Principal relaxation after attendance review',
    `adminNoRelax=${admNoRelax.status}/${errCode(admNoRelax)}, adminRelax=${admTryRelax.status}/${errCode(admTryRelax)}, principalRelax=${princRelax.status}, storedAttendance=${relaxAttempt?.attendance_percentage}, storedRelaxation=${Boolean(relaxAttempt?.attendance_relaxation_reason)}`);

  const exact80 = await postExam(a, tE, attemptBody({ subjects: pass4(), attendance: 80 }));
  check('EXAM-008', 'Attendance exactly 80% is accepted for regular main attempt',
    exact80.status === 201 && exact80.data?.attempt_number === 1 && exact80.data?.attempt_type === 'MAIN',
    `attendance80=${exact80.status}, attempt=${exact80.data?.attempt_number}/${exact80.data?.attempt_type}`);
  if (exact80.status !== 201) throw new Error('Attendance-80 fixture attempt failed');

  // --- EXAM-003 engineering/S&M branch on tB. The isolated test trade flag is toggled only for this check and restored.
  const origRule = sql(`USE ${DB_NAME}; SELECT entry_subject_rule FROM cts_trades WHERE id=${tradeId};`);
  let engMissing, engValid;
  try {
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET entry_subject_rule='SCIENCE_MATHEMATICS' WHERE id=${tradeId};`);
    engMissing = await postExam(a, tB, attemptBody({ subjects: pass4() }));
    engValid = await postExam(a, tB, attemptBody({ subjects: boundary6() }));
  } finally {
    sql(`USE ${DB_NAME}; UPDATE cts_trades SET entry_subject_rule='${origRule.replace(/'/g, "''")}' WHERE id=${tradeId};`);
  }
  check('EXAM-003', 'Science-and-Mathematics fixture main attempt requires Workshop Calculation and Science + Engineering Drawing; six-subject set accepted',
    engMissing.status === 422 && errCode(engMissing) === 'CTS_SUBJECTS_REQUIRED' && engValid.status === 201 && engValid.data?.attempt_number === 1 && engValid.data?.attempt_type === 'MAIN',
    `missingEngineering=${engMissing.status}/${errCode(engMissing)}, sixSubject=${engValid.status}, attempt=${engValid.data?.attempt_number}/${engValid.data?.attempt_type}; isolated trade flag restored=${sql(`USE ${DB_NAME}; SELECT entry_subject_rule FROM cts_trades WHERE id=${tradeId};`)}`);

  // --- EXAM-009/010/012/013 on tF: main FAIL + three permissible supplementary attempts, fourth refused; chronology and history.
  const mainF = await postExam(a, tF, attemptBody({ subjects: failTheory4(20), overall: 'FAIL' }));
  const earlySupp = await postExam(a, tF, attemptBody({ subjects: [subject('Trade Theory', 30, 'FAIL')], overall: 'FAIL', examDate: '2026-04-01', declared: '2026-05-01' }));
  const supp1 = await postExam(a, tF, attemptBody({ subjects: [subject('Trade Theory', 30, 'FAIL')], overall: 'FAIL', examDate: '2026-05-01', declared: '2026-06-01' }));
  const supp2 = await postExam(a, tF, attemptBody({ subjects: [subject('Trade Theory', 31, 'FAIL')], overall: 'FAIL', examDate: '2026-07-01', declared: '2026-08-01' }));
  const supp3 = await postExam(a, tF, attemptBody({ subjects: [subject('Trade Theory', 32, 'FAIL')], overall: 'FAIL', examDate: '2026-09-01', declared: '2026-10-01' }));
  const supp4 = await postExam(a, tF, attemptBody({ subjects: [subject('Trade Theory', 30, 'FAIL')], overall: 'FAIL', examDate: '2026-11-01', declared: '2026-12-01' }));
  const afterF = await examOf(tF);
  check('EXAM-009', 'Attempt numbering is server-issued sequentially: MAIN then SUPPLEMENTARY',
    mainF.status === 201 && mainF.data?.attempt_number === 1 && mainF.data?.attempt_type === 'MAIN' && [supp1, supp2, supp3].every((r, i) => r.status === 201 && r.data?.attempt_number === i + 2 && r.data?.attempt_type === 'SUPPLEMENTARY'),
    `main=${mainF.status}/${mainF.data?.attempt_number}/${mainF.data?.attempt_type}, supp=${[supp1,supp2,supp3].map((r)=>`${r.status}:${r.data?.attempt_number}/${r.data?.attempt_type}`).join(', ')}`);
  check('EXAM-010', 'Supplementary follows prior declaration date, only after FAIL/ABSENT, max three supplementary attempts',
    earlySupp.status === 422 && errCode(earlySupp) === 'SUPPLEMENTARY_BEFORE_RESULT' && supp3.status === 201 && supp4.status === 409 && errCode(supp4) === 'SUPPLEMENTARY_LIMIT_REACHED' && afterF.attempts.length === 4,
    `early=${earlySupp.status}/${errCode(earlySupp)}, supp3=${supp3.status}, supp4=${supp4.status}/${errCode(supp4)}, attempts=${afterF.attempts.length}`);
  check('EXAM-012', 'Every attempt and subject result is retained as separate immutable history',
    afterF.attempts.map((x) => x.attempt_number).join(',') === '1,2,3,4' && afterF.attempts.every((x) => x.result_status === 'FAIL') && afterF.subjects.filter((s) => s.exam_attempt_id === afterF.attempts[0].id).length === 4 && afterF.subjects.filter((s) => s.exam_attempt_id === afterF.attempts[3].id).length === 1,
    `attempts=${afterF.attempts.map((x)=>`${x.attempt_number}:${x.result_status}`).join(',')}, mainSubjects=${afterF.subjects.filter((s)=>s.exam_attempt_id===afterF.attempts[0].id).length}, latestSubjects=${afterF.subjects.filter((s)=>s.exam_attempt_id===afterF.attempts[3].id).length}`);

  const attempt1 = afterF.attempts.find((x) => x.attempt_number === 1);
  const attempt1Subject = afterF.subjects.find((s) => s.exam_attempt_id === attempt1.id);
  const issuee = sql(`USE ${DB_NAME}; SELECT a.id, r.id FROM student_exam_attempts a JOIN student_exam_subject_results r ON r.exam_attempt_id=a.id WHERE a.enrollment_id=7 ORDER BY a.id,r.id LIMIT 1;`).split(/\s+/).map(Number);
  await p.refreshStepUp();
  const corrOldAttempt = await p.post(`/api/institutes/1/enrollments/${tF}/exams/${attempt1.id}/subjects/${attempt1Subject.id}/correction`, { reason: 'QA late correction attempt', result_status: 'PASS', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 40 });
  const corrProvisional = await p.post(`/api/institutes/1/enrollments/1/exams/${attempt1.id}/subjects/${attempt1Subject.id}/correction`, { reason: 'QA provisional correction attempt', result_status: 'PASS', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 40 });
  await p.refreshStepUp();
  const corrIssued = await p.post(`/api/institutes/1/enrollments/7/exams/${issuee[0]}/subjects/${issuee[1]}/correction`, { reason: 'QA issued-certificate correction attempt', result_status: 'PASS', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 40 });
  check('EXAM-013', 'Correction refused for non-latest attempt, provisional enrollment and after certificate issue',
    corrOldAttempt.status === 409 && errCode(corrOldAttempt) === 'EXAM_CORRECTION_NOT_LATEST' && corrProvisional.status === 409 && errCode(corrProvisional) === 'EXAM_CORRECTION_UNAVAILABLE' && corrIssued.status === 409 && errCode(corrIssued) === 'EXAM_CORRECTION_CERTIFICATE_ISSUED',
    `oldAttempt=${corrOldAttempt.status}/${errCode(corrOldAttempt)}, provisional=${corrProvisional.status}/${errCode(corrProvisional)}, issued=${corrIssued.status}/${errCode(corrIssued)}`);

  // --- EXAM-014 correction reason/recalculation/snapshots on tE (active main PASS).
  const examE0 = await examOf(tE);
  const theoryE = examE0.subjects.find((s) => s.exam_attempt_id === examE0.attempts[0].id && /^trade theory$/i.test(s.subject_name));
  const correctionPath = `/api/institutes/1/enrollments/${tE}/exams/${examE0.attempts[0].id}/subjects/${theoryE.id}/correction`;
  await p.refreshStepUp();
  const corrNoReason = await p.post(correctionPath, { result_status: 'FAIL', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 20 });
  await p.refreshStepUp();
  const corrToFail = await p.post(correctionPath, { reason: 'QA correction: result review', result_status: 'FAIL', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 20 });
  const examE1 = await examOf(tE);
  await p.refreshStepUp();
  const corrToPass = await p.post(correctionPath, { reason: 'QA correction restored after review', result_status: 'PASS', result_declared_on: DECLARED, maximum_marks: 100, marks_obtained: 33 });
  const examE2 = await examOf(tE);
  const snap1 = examE1.corrections[0];
  let snapDiff = false;
  if (snap1) {
    try { snapDiff = JSON.stringify(JSON.parse(snap1.before_snapshot)) !== JSON.stringify(JSON.parse(snap1.after_snapshot)) && snap1.before_snapshot.includes('PASS') && snap1.after_snapshot.includes('FAIL'); } catch {}
  }
  check('EXAM-014', 'Correction requires reason, recalculates aggregate outcome and preserves before/after snapshots',
    corrNoReason.status === 422 && corrToFail.status === 200 && corrToFail.data?.result_status === 'FAIL' && examE1.attempts[0].result_status === 'FAIL' && snap1?.reason === 'QA correction: result review' && snapDiff && examE1.subjects.find((s) => s.id === theoryE.id)?.result_status === 'FAIL' && corrToPass.status === 200 && corrToPass.data?.result_status === 'PASS' && examE2.attempts[0].result_status === 'PASS' && examE2.corrections.length === 2,
    `noReason=${corrNoReason.status}/${errCode(corrNoReason)}, toFail=${corrToFail.status}/${corrToFail.data?.result_status}, stored1=${examE1.attempts[0].result_status}, beforeAfterDifferent=${snapDiff}, correctionReason=${Boolean(snap1?.reason)}, toPass=${corrToPass.status}/${corrToPass.data?.result_status}, corrections=${examE2.corrections.length}`);

  // --- CERT-001 completion auto-creates one NOT_ISSUED record; CERT-005/FEE-028 dues do not block NTC/tracking.
  await p.refreshStepUp();
  const completeA = await p.post(`/api/institutes/1/enrollments/${tA}/status`, { status: 'COMPLETED', ended_reason: 'QA exam-depth completion' });
  const examAComplete = await examOf(tA);
  const certAfterComplete = examAComplete.certificate;
  check('CERT-001', 'Completing a passing enrollment creates exactly one NOT_ISSUED NTC tracking record',
    completeA.status === 200 && examAComplete.certificate?.issue_status === 'NOT_ISSUED' && !examAComplete.certificate?.certificate_number && Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_certificates WHERE enrollment_id=${tA} AND institute_id=1;`)) === 1,
    `complete=${completeA.status}, issueStatus=${certAfterComplete?.issue_status}, certificateRows=${sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM student_certificates WHERE enrollment_id=${tA} AND institute_id=1;`)}`);

  const ntcA = `NTC-QA-${SUFFIX}-A`;
  await p.refreshStepUp();
  const issueA = await p.post(`/api/institutes/1/enrollments/${tA}/certificate/issue`, { certificate_number: ntcA, issued_on: '2026-04-15', remarks: 'QA exam-depth NTC issue' });
  const examAIssued = await examOf(tA);
  const feeAfter = feeAccountId ? Number((await p.get(`/api/institutes/1/fee-accounts/${feeAccountId}`)).data?.data?.account?.balance) : 0;
  check('CERT-005', 'Outstanding institute fees do not block NTC issue; eligible completed record issues successfully',
    issueA.status === 201 && examAIssued.certificate?.issue_status === 'ISSUED' && examAIssued.certificate?.certificate_number === ntcA && feeReady && feeAfter > 0,
    `issue=${issueA.status}, status=${examAIssued.certificate?.issue_status}, feeReady=${feeReady}, feeBalance=${feeAfter}`);
  check('FEE-028', 'Outstanding fees did not block valid exam recording, completion or NTC issue',
    feeReady && validA.status === 201 && completeA.status === 200 && issueA.status === 201 && feeAfter > 0,
    `feesBefore=${feeBefore}, feesAfter=${feeAfter}, exam=${validA.status}, complete=${completeA.status}, issue=${issueA.status}`);
  facts.ntcA = ntcA;

  // --- CERT-006 issued record immutable via draft/issue surfaces.
  const draftAfterIssue = await a.post(`/api/institutes/1/enrollments/${tA}/certificate`, { certificate_number: `SHOULD-NOT-${SUFFIX}`, issued_on: '2026-04-16' });
  await p.refreshStepUp();
  const issueAgain = await p.post(`/api/institutes/1/enrollments/${tA}/certificate/issue`, { certificate_number: `OTHER-${SUFFIX}`, issued_on: '2026-04-15' });
  const examAAfter = await examOf(tA);
  check('CERT-006', 'Issued NTC record cannot be edited as draft or re-issued', draftAfterIssue.status === 409 && errCode(draftAfterIssue) === 'CERTIFICATE_EXISTS' && issueAgain.status === 409 && errCode(issueAgain) === 'CERTIFICATE_EXISTS' && examAAfter.certificate?.certificate_number === ntcA && examAAfter.certificate?.issue_status === 'ISSUED',
    `draftAfterIssue=${draftAfterIssue.status}/${errCode(draftAfterIssue)}, issueAgain=${issueAgain.status}/${errCode(issueAgain)}, storedNumberUnchanged=${examAAfter.certificate?.certificate_number === ntcA}`);

  // --- CERT-007 duplicate NTC number across enrollments and competing issue requests on tB.
  await p.refreshStepUp();
  const completeB = await p.post(`/api/institutes/1/enrollments/${tB}/status`, { status: 'COMPLETED', ended_reason: 'QA engineering-fixture completion' });
  await p.refreshStepUp();
  const duplicateNtc = await p.post(`/api/institutes/1/enrollments/${tB}/certificate/issue`, { certificate_number: ntcA, issued_on: '2026-04-15' });
  const ntcB = `NTC-QA-${SUFFIX}-B`;
  await p.refreshStepUp();
  const [iss1, iss2] = await Promise.all([
    p.post(`/api/institutes/1/enrollments/${tB}/certificate/issue`, { certificate_number: ntcB, issued_on: '2026-04-15' }),
    p.post(`/api/institutes/1/enrollments/${tB}/certificate/issue`, { certificate_number: ntcB, issued_on: '2026-04-15' }),
  ]);
  const issueStatuses = [iss1.status, iss2.status].sort((x, y) => x - y);
  const examBAfter = await examOf(tB);
  check('CERT-007', 'NTC number is unique across enrollments; competing issue attempts create only one ISSUED result',
    completeB.status === 200 && duplicateNtc.status === 409 && errCode(duplicateNtc) === 'CERTIFICATE_NUMBER_IN_USE' && issueStatuses[0] === 201 && issueStatuses[1] === 409 && examBAfter.certificate?.certificate_number === ntcB && examBAfter.certificate?.issue_status === 'ISSUED',
    `duplicateNumber=${duplicateNtc.status}/${errCode(duplicateNtc)}, competingStatuses=${issueStatuses.join('/')}, storedNumber=${examBAfter.certificate?.certificate_number}`);

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Exam/NTC depth checks: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
