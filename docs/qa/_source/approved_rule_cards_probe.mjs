/**
 * Execution of the three P0 cases unblocked by the user-supplied signed
 * rule-card register ITIERP-QA-RC-001 dated 22-Dec-2026:
 * CORE-012 (master vs signed CTS2.0 card), ADM-014 (S&M entry matrix),
 * ADM-017 (inclusive >=14 years boundary at 2026-08-17).
 * Runs only on a disposable synthetic QA database.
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
const OUT = process.env.QA_RULE_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212u';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_RULE_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const results = [];
const facts = {};
let seq = 0;
function sql(q) { return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim(); }
function check(caseId, name, pass, detail = '') { results.push({ caseId, name, pass: Boolean(pass), detail }); console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`); }
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
function todayIst() { return new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }); }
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
  async refreshStepUp() { const s = await this.req('/api/auth/step-up', { method: 'POST', body: { password: this.password } }); if (s.status !== 200) throw new Error(`step-up ${s.status}`); this.stepUp = s.data?.step_up_token || ''; }
  get(p) { return this.req(p); } post(p, body) { return this.req(p, { method: 'POST', body }); }
}
async function main() {
  const health = await (await fetch(API_BASE + '/api/health')).json();
  if (health.test_database !== DB_NAME) throw new Error(`DB mismatch ${health.test_database}`);
  const p = new Client(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD); const a = new Client(ADMIN_EMAIL, ADMIN_PASSWORD);
  await p.login(); await a.login();

  // CORE-012: compare active QA master rows with the repository's verified CTS 2.0 baseline
  // (backend/README.md "Development master data (verified DGT sources)"), now authorised by RCARD-02 Option A.
  const masterSql = `USE ${DB_NAME}; SELECT id,trade_name,dgt_trade_code,trade_code,duration_months,unit_strength,entry_qualification,entry_subjects,minimum_age_years,COALESCE(maximum_age_years,'NULL'),entry_qualification_level,entry_subject_rule,status FROM cts_trades WHERE status='ACTIVE' ORDER BY id;`;
  const masterRaw = sql(masterSql).split('\n').filter(Boolean).map((line) => { const c = line.split('\t'); return { id: Number(c[0]), trade_name: c[1], dgt_trade_code: c[2], trade_code: c[3], duration_months: Number(c[4]), unit_strength: Number(c[5]), entry_qualification: c[6], entry_subjects: c[7] === 'NULL' ? null : c[7], minimum_age_years: Number(c[8]), maximum_age_years: c[9] === 'NULL' ? null : Number(c[9]), entry_qualification_level: c[10], entry_subject_rule: c[11], status: c[12] }; });
  facts.master = masterRaw;
  const approvedMaster = {
    'Electrician': { dgt_trade_code: 'DGT/1001', trade_code: '1001', duration_months: 24, unit_strength: 20, entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', minimum_age_years: 14, maximum_age_years: null, subjectNeedle: 'Science and Mathematics' },
    'Fitter': { dgt_trade_code: 'DGT/1002', trade_code: '1002', duration_months: 24, unit_strength: 20, entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', minimum_age_years: 14, maximum_age_years: null, subjectNeedle: 'Science and Mathematics' },
    'Data Entry Operator': { dgt_trade_code: 'DGT/2015', trade_code: '2015', duration_months: 6, unit_strength: 24, entry_qualification_level: '10TH', entry_subject_rule: 'ANY', minimum_age_years: 14, maximum_age_years: null, entry_qualification: '10th class examination passed' },
  };
  const mismatches = [];
  for (const row of masterRaw) {
    const expected = approvedMaster[row.trade_name];
    if (!expected) { mismatches.push(`${row.trade_name}: no approved expectation`); continue; }
    for (const key of ['dgt_trade_code','trade_code','duration_months','unit_strength','entry_qualification_level','entry_subject_rule','minimum_age_years','maximum_age_years']) {
      if (row[key] !== expected[key]) mismatches.push(`${row.trade_name}.${key}: actual=${row[key]} expected=${expected[key]}`);
    }
    if (expected.subjectNeedle && (!String(row.entry_subjects || '').includes(expected.subjectNeedle) || !String(row.entry_qualification || '').includes(expected.subjectNeedle))) mismatches.push(`${row.trade_name}: entry wording/subjects do not state Science and Mathematics`);
    if (expected.entry_qualification && row.entry_qualification !== expected.entry_qualification) mismatches.push(`${row.trade_name}.entry_qualification: actual=${row.entry_qualification} expected=${expected.entry_qualification}`);
  }
  const missingTrades = Object.keys(approvedMaster).filter((name) => !masterRaw.some((r) => r.trade_name === name));
  const approvedCard = fs.readFileSync('ITI_ERP_QA_v1.0/execution_evidence/Rule_Card_and_Decision_Pack_v1.0.md', 'utf8');
  check('CORE-012', 'Active QA trade masters match the signed RCARD-02 Option A (CTS 2.0) source matrix; no stale/obsolete code silently drives admissions',
    approvedCard.includes('APPROVED (Option A)') && approvedCard.includes('CTS 2.0 (Jan-2024)') && masterRaw.length === 3 && missingTrades.length === 0 && mismatches.length === 0,
    `activeTrades=${masterRaw.map((r)=>r.trade_name).join(', ')}, mismatches=${mismatches.length ? mismatches.join(' ; ') : 'none'}, missing=${missingTrades.join(',')||'none'}`);

  // Approved ADM-017 / ADM-014 use the active 2026 Electrician batch (intake training start 2026-08-17). Its official
  // window is closed today, so temporarily extend only its closing date inside this disposable QA DB and restore it.
  const intakeId = 2;
  const originalEnd = sql(`USE ${DB_NAME}; SELECT admission_end_date FROM academic_intakes WHERE id=${intakeId};`);
  const batchId = 2;
  const trainingStart = sql(`USE ${DB_NAME}; SELECT training_start_date FROM academic_intakes WHERE id=${intakeId};`);
  let applicantCount = 0;
  function payload({ dob = '2005-01-01', studentExtra = {}, qualExtra = {}, drop = [] } = {}) {
    seq++; applicantCount++;
    const mobile = '9' + String((Number.parseInt(SUFFIX, 16) + seq * 1013) % 1000000000).padStart(9, '0');
    const student = { full_name: 'QA Rule Card Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobile, gender: 'MALE', date_of_birth: dob, father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 QA Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `qa.rule.${SUFFIX}.${seq}@example.test`, ...studentExtra };
    const qual = { qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board', institution_name: 'QA School', roll_number: `QRC${SUFFIX}${seq}`, passing_year: 2020, result_type: 'MARKS', total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true, subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 75 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 76 }], ...qualExtra };
    for (const [scope, key, mode] of drop) { if (scope === 'qual') { if (mode === 'delete') delete qual[key]; else qual[key] = null; } else { if (mode === 'delete') delete student[key]; else student[key] = null; } }
    return {
      batch_id: batchId, dgt_session_code: '82026', admitted_on: todayIst(), trainee_type: 'TRAINEE', is_dual_mode: false,
      admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/QA/RULE/1', residential_certificate_issue_date: '2020-01-01',
      residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false, medical_fitness_certified: true,
      anti_ragging_undertaking: true, admission_undertaking: true, student,
      qualifications: [qual], eligibility_qualification: '10TH',
      declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Rule Card Trainee', place: 'Patna' },
    };
  }
  async function submit(label, options = {}) { const b = payload(options); const r = await a.post('/api/institutes/1/admissions', b); return { label, status: r.status, code: code(r), id: Number(r.data?.id || 0), text: r.text, body: b }; }
  async function approve(id) { await p.refreshStepUp(); return p.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'APPROVED' }); }
  facts.trainingStart = trainingStart;
  facts.originalIntakeEnd = originalEnd;
  let coreAge, casesAdm014, maxAgeCase;
  try {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${todayIst()}' WHERE id=${intakeId};`);
    // ADM-017 — approved inclusive boundary (>=14 completed years at 2026-08-17).
    const dob16 = await submit('dob2012-08-16', { dob: '2012-08-16', qualExtra: { passing_year: 2026 } }); const appr16 = dob16.status === 201 ? await approve(dob16.id) : null;
    const dob17 = await submit('dob2012-08-17', { dob: '2012-08-17', qualExtra: { passing_year: 2026 } }); const appr17 = dob17.status === 201 ? await approve(dob17.id) : null;
    const dob18 = await submit('dob2012-08-18', { dob: '2012-08-18', qualExtra: { passing_year: 2026 } });
    const older = await submit('older-control-dob2005', { dob: '2005-01-01' }); const olderApprove = older.status === 201 ? await approve(older.id) : null;
    coreAge = { dob16: `${dob16.status}${appr16 ? '/' + appr16.status + ':' + code(appr16) : ''}`, dob17: `${dob17.status}${appr17 ? '/' + appr17.status + ':' + code(appr17) : ''}`, dob18: `${dob18.status}/${dob18.code}`, older: `${older.status}${olderApprove ? '/' + olderApprove.status + ':' + code(olderApprove) : ''}`, dob17Id: dob17.id, dob18Id: dob18.id, dob16Id: dob16.id };
    check('ADM-017', 'Approved age oracle at 2026-08-17: DOB 2012-08-16 and exact 2012-08-17 pass (>=14 inclusive), 2012-08-18 fails; older control approves',
      dob16.status === 201 && appr16?.status === 200 && dob17.status === 201 && appr17?.status === 200 && dob18.status === 422 && ['DGT_SESSION_ELIGIBILITY_FAILED','TRADE_MINIMUM_AGE_NOT_MET'].includes(dob18.code) && older.status === 201 && olderApprove?.status === 200,
      `DOB2012-08-16=${coreAge.dob16}, DOB2012-08-17=${coreAge.dob17}, DOB2012-08-18=${coreAge.dob18} (expected FAIL), olderControl=${coreAge.older}, trainingStart=${trainingStart}, signedBoundary="${approvedCard.includes('2012-08-17') && approvedCard.includes('>= 14') ? '>=14 inclusive' : 'missing'}"`);

    // Optional maximum-age mechanism: temporarily configure a test maximum on the disposable master and restore.
    const originalMax = sql(`USE ${DB_NAME}; SELECT COALESCE(maximum_age_years,'NULL') FROM cts_trades WHERE id=1;`);
    let oldDob = null;
    try {
      sql(`USE ${DB_NAME}; UPDATE cts_trades SET maximum_age_years=25 WHERE id=1;`);
      oldDob = await submit('older-than-temp-max', { dob: '1990-01-01' });
    } finally {
      sql(`USE ${DB_NAME}; UPDATE cts_trades SET maximum_age_years=${originalMax === 'NULL' ? 'NULL' : Number(originalMax)} WHERE id=1;`);
    }
    facts.maxAgeCase = { originalMax, status: oldDob?.status, code: oldDob?.code };
    maxAgeCase = oldDob?.status === 422 && oldDob?.code === 'TRADE_MAXIMUM_AGE_EXCEEDED';

    // ADM-014 — S&M entry matrix on Electrician. Each invalid submit is expected to write no row.
    const beforeCount = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM admissions WHERE institute_id=1;`));
    const bothPass = await submit('both-passed');
    const bothApprove = bothPass.status === 201 ? await approve(bothPass.id) : null;
    const mathFail = await submit('math-failed', { qualExtra: { mathematics_passed: false, science_passed: true, subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 75 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 25 }] } });
    const scienceFail = await submit('science-failed', { qualExtra: { mathematics_passed: true, science_passed: false, subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 25 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 75 }] } });
    const unknownAnswers = await submit('subject-answers-unknown', { drop: [['qual','mathematics_passed','delete'],['qual','science_passed','delete']] });
    const missingMarks = await submit('subject-marks-missing', { qualExtra: { subject_marks: null } });
    const otherBasis = await submit('other-basis-no-equivalence', { qualExtra: { subject_basis: 'OTHER' } });
    const appearing = await submit('appearing-result', { qualExtra: { result_type: 'APPEARING', total_marks: null, obtained_marks: null, subject_marks: null, mathematics_passed: null, science_passed: null } });
    let appearingApprove = null;
    if (appearing.status === 201) appearingApprove = await approve(appearing.id);
    const afterCount = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM admissions WHERE institute_id=1;`));
    // Rows created inside the ADM-014 block: bothPass + appearing = 2; invalid submissions add 0.
    const acceptedExpected = 2;
    casesAdm014 = {
      bothPass: `${bothPass.status}${bothApprove ? '/' + bothApprove.status + ':' + code(bothApprove) : ''}`,
      mathFail: `${mathFail.status}/${mathFail.code}`, scienceFail: `${scienceFail.status}/${scienceFail.code}`,
      unknownAnswers: `${unknownAnswers.status}/${unknownAnswers.code}`, missingMarks: `${missingMarks.status}/${missingMarks.code}`,
      otherBasis: `${otherBasis.status}/${otherBasis.code}`, appearing: `${appearing.status}${appearingApprove ? '/' + appearingApprove.status + ':' + code(appearingApprove) : ''}`,
      beforeCount, afterCount,
    };
    const adm014Flags = {
      bothPass: bothPass.status === 201 && bothApprove?.status === 200,
      mathFail: mathFail.status === 422 && mathFail.code === 'TRADE_SUBJECTS_NOT_MET',
      scienceFail: scienceFail.status === 422 && scienceFail.code === 'TRADE_SUBJECTS_NOT_MET',
      unknownAnswers: unknownAnswers.status === 422 && unknownAnswers.code === 'TRADE_SUBJECTS_NOT_MET',
      missingMarks: missingMarks.status === 422 && missingMarks.code === 'SUBJECT_MARKS_REQUIRED',
      otherBasis: otherBasis.status === 422 && otherBasis.code === 'TRADE_SUBJECTS_NOT_MET',
      appearing: appearing.status === 201 && appearingApprove?.status === 422 && code(appearingApprove || {}) === 'RESULT_AWAITED',
      rowDelta: beforeCount + acceptedExpected === afterCount,
    };
    facts.adm014Flags = adm014Flags;
    check('ADM-014', 'Electrician S&M entry matrix: both passed accepted; one failed, unknown answers, missing marks, unsupported OTHER basis and appearing blocked with designated codes',
      Object.values(adm014Flags).every(Boolean),
      `flags=${JSON.stringify(adm014Flags)}, bothPassed=${casesAdm014.bothPass}, mathFail=${casesAdm014.mathFail}, scienceFail=${casesAdm014.scienceFail}, unknownAnswers=${casesAdm014.unknownAnswers}, missingSubjectMarks=${casesAdm014.missingMarks}, otherBasis=${casesAdm014.otherBasis}, appearing=${casesAdm014.appearing}, admissionCount=${beforeCount}->${afterCount}, expectedAccepted=${acceptedExpected}`);
    facts.ageCase = coreAge; facts.maxAgePass = maxAgeCase; facts.adm014 = casesAdm014;
  } finally {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${originalEnd}' WHERE id=${intakeId};`);
  }
  // A synthetic temporary maximum-age config check supports ADM-017's optional max-age branch.
  check('ADM-017', 'Optional max-age configuration still refuses an older-than-configured applicant; test max restored', maxAgeCase === true, JSON.stringify(facts.maxAgeCase));

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, ruleCardStatus: 'APPROVED BY COMPLIANCE & PRODUCT OWNER (22-Dec-2026; user-supplied register)', total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Approved-rule probes: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}
main().catch((error) => { console.error(error.stack || error.message); try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {} process.exitCode = 1; });
