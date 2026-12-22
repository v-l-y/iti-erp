/**
 * Admission-boundary, identity/reservation and last-seat P0 depth tests.
 * Mutates only a disposable synthetic QA database.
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
const OUT = process.env.QA_ADM_OUT;
const DB_NAME = process.env.QA_DB_NAME || 'iti_erp_test_qa2212i';
if (!OUT || !ADMIN_EMAIL) throw new Error('QA_ADM_OUT and QA_ADMIN_EMAIL required');
if (!/^iti_erp_test_qa[a-z0-9_]+$/i.test(DB_NAME)) throw new Error('Refusing non-QA database');
const MYSQL = 'C:\\xampp\\mysql\\bin\\mysql.exe';
const SUFFIX = randomBytes(4).toString('hex');
const SEED = randomBytes(4).readUInt32BE(0);
const results = [];
const facts = {};
let seq = 0;
function check(caseId, name, pass, detail = '') {
  results.push({ caseId, name, pass: Boolean(pass), detail });
  console.log(`${pass ? 'PASS' : 'FAIL'} | ${caseId} | ${name} | ${detail}`);
}
function sql(q) {
  return execFileSync(MYSQL, ['--protocol=tcp', '-h', '127.0.0.1', '-P', '3307', '-u', 'root', '-N', '-B', '-e', q], { encoding: 'utf8' }).trim();
}
function code(r) { return r.data?.error?.code || `HTTP_${r.status}`; }
const D = [
  [0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],
  [4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],
  [8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0],
];
const P = [
  [0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
  [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8],
];
function verhoeffValid(s) { return [...s].reverse().reduce((state, v, i) => D[state][P[i % 8][Number(v)]], 0) === 0; }
function makeAadhaar(seed) {
  const base = '9' + String((seed % 10000000000)).padStart(10, '0');
  for (let d = 0; d <= 9; d++) if (verhoeffValid(base + d)) return base + d;
  throw new Error('could not make synthetic checksum-valid test value');
}
function localDate(offsetDays = 0) {
  return new Date(Date.now() + offsetDays * 86400000).toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
}
function rawAadhaar(body) {
  return body?.student?.uid_number || null;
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
  if (p.user.id === a.user.id) throw new Error('Sessions not distinct');

  const batches = (await p.get('/api/institutes/1/batches?limit=100')).data?.data || [];
  const batch = batches.find((b) => b.status === 'ACTIVE' && b.admission_status === 'Open' && Number(b.approved_admissions) < Number(b.seat_capacity));
  if (!batch) throw new Error('No open active batch with vacancy');
  facts.batchId = Number(batch.id);
  const intakes = (await p.get('/api/institutes/1/academic-intakes')).data?.data || [];
  const intake = intakes.find((i) => Number(i.id) === Number(batch.academic_intake_id));
  if (!intake) throw new Error('Open batch intake missing');
  facts.intakeId = Number(intake.id);
  const today = localDate(0);
  const tomorrow = localDate(1);
  const yesterday = localDate(-1);
  facts.today = today;

  function makeApplicant({ admittedOn = today, dgtSessionCode = batch.dgt_session_code, top = {}, student = {}, qual = {}, batchId = batch.id } = {}) {
    seq++;
    const mobile = '9' + String((SEED + seq * 7919) % 1000000000).padStart(9, '0');
    const email = `qa.adm.${SUFFIX}.${seq}@example.test`;
    const roll = `QA${SUFFIX}${seq}`;
    return {
      batch_id: Number(batchId), dgt_session_code: dgtSessionCode, admitted_on: admittedOn,
      trainee_type: 'TRAINEE', is_dual_mode: false, admission_source: 'MANAGEMENT',
      residential_certificate_number: 'RES/QA/TEST/1', residential_certificate_issue_date: '2020-01-01',
      residential_certificate_authority: 'Circle Officer, QA', previous_iti_training: false,
      medical_fitness_certified: true, anti_ragging_undertaking: true,
      student: {
        full_name: 'QA Admission Depth Trainee', nationality: 'Indian', aadhaar_not_available: true,
        mobile_number: mobile, gender: 'MALE', date_of_birth: '2005-01-01',
        father_guardian_name: 'QA Father', mother_name: 'QA Mother', category: 'GENERAL',
        highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
        state_reservation_category: 'UR', bihar_domicile: true,
        perm_address_line: '123 QA Test Street', perm_village_city: 'Patna', perm_post_office: 'Patna GPO',
        perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
        corr_same_as_permanent: true, email, ...student,
      },
      qualifications: [{
        qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'QA Board',
        institution_name: 'QA Test School', roll_number: roll, passing_year: 2020, total_marks: 500,
        obtained_marks: 300, mathematics_passed: true, science_passed: true, ...qual,
      }],
      eligibility_qualification: '10TH', admission_undertaking: true,
      declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'QA Admission Depth Trainee', place: 'Patna' },
      ...top,
    };
  }
  function uniqueStudent(baseBody, overrides = {}) {
    seq++;
    const mobile = '8' + String((SEED + seq * 7919) % 1000000000).padStart(9, '0');
    const email = `qa.adm.${SUFFIX}.${seq}@example.test`;
    return { ...structuredClone(baseBody), student: { ...baseBody.student, mobile_number: mobile, email, ...overrides } };
  }
  const saveAdm = (actor, body) => actor.post('/api/institutes/1/admissions', body);
  const getAdm = async (id) => (await p.get(`/api/institutes/1/admissions/${id}`)).data?.data;
  const decide = (id, extra = {}) => p.post(`/api/institutes/1/admissions/${id}/decision`, { decision: 'APPROVED', ...extra });
  const admissionsCount = () => Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM admissions WHERE institute_id=1;`));

  // ADM-003: required core fields vs optional awaited details.
  const base = makeApplicant();
  const baseSave = await saveAdm(a, base);
  const missingCore = [];
  for (const [label, mutate] of [
    ['full_name', (b) => { delete b.student.full_name; }],
    ['father_guardian_name', (b) => { delete b.student.father_guardian_name; }],
    ['date_of_birth', (b) => { delete b.student.date_of_birth; }],
    ['mobile_number', (b) => { delete b.student.mobile_number; }],
    ['category', (b) => { delete b.student.category; }],
    ['qualification', (b) => { b.qualifications = []; }],
  ]) {
    const b = uniqueStudent(base);
    mutate(b);
    const r = await saveAdm(a, b);
    missingCore.push({ label, status: r.status, code: code(r) });
  }
  const awaited = makeApplicant();
  awaited.student.email = undefined; delete awaited.student.email;
  delete awaited.student.aadhaar_not_available; delete awaited.student.address_line; delete awaited.student.perm_address_line;
  awaited.student.state_reservation_category = undefined; awaited.student.bihar_domicile = undefined;
  awaited.declaration = { accepted: false }; awaited.admission_undertaking = undefined; awaited.anti_ragging_undertaking = undefined;
  const awaitedSave = await saveAdm(a, awaited);
  check('ADM-003', 'Missing core identity/qualification refuses; optional awaited details may save',
    baseSave.status === 201 && missingCore.every((x) => x.status === 422) && awaitedSave.status === 201,
    `validCore=${baseSave.status}, missingCoreRejected=${missingCore.filter((x)=>x.status===422).length}/${missingCore.length}, optionalOmittedSaved=${awaitedSave.status}`);

  // ADM-016 + ADM-019: opening/future boundaries and recheck after closing; existing pending remains editable.
  const beforeOpen = await saveAdm(a, makeApplicant({ admittedOn: intake.admission_start_date ? new Date(Date.parse(intake.admission_start_date) - 86400000).toISOString().slice(0, 10) : yesterday }));
  const futureDate = await saveAdm(a, makeApplicant({ admittedOn: tomorrow }));
  const validDateBody = makeApplicant({ admittedOn: today });
  const validDate = await saveAdm(a, validDateBody);
  // A pending application actually captured inside the window (admitted yesterday) must stay editable after closing.
  const pendingClosedEditBody = makeApplicant({ admittedOn: yesterday });
  const pendingClosedEdit = await saveAdm(a, pendingClosedEditBody);
  let closedCreate, closedResubmit, closedApprove, afterClosed;
  try {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${yesterday}' WHERE id=${Number(intake.id)};`);
    closedCreate = await saveAdm(a, makeApplicant({ admittedOn: today }));
    const editPending = structuredClone(pendingClosedEditBody);
    editPending.residential_certificate_number = 'RES/QA/EDITED-WHILE-CLOSED';
    closedResubmit = await a.post(`/api/institutes/1/admissions/${pendingClosedEdit.data?.id}/resubmit`, editPending);
    await p.refreshStepUp();
    closedApprove = await decide(validDate.data?.id);
    afterClosed = await getAdm(validDate.data?.id);
  } finally {
    sql(`USE ${DB_NAME}; UPDATE academic_intakes SET admission_end_date='${intake.admission_end_date}' WHERE id=${Number(intake.id)};`);
  }
  const closedEnrollments = Number(sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM enrollments WHERE admission_id=${Number(validDate.data?.id)};`));
  check('ADM-016', 'Admission date before opening/future refused; approval rechecks a now-closed window and creates no enrollment',
    beforeOpen.status === 422 && code(beforeOpen) === 'INVALID_ADMISSION_DATE' && futureDate.status === 422 && code(futureDate) === 'INVALID_ADMISSION_DATE' && validDate.status === 201 &&
    closedApprove.status >= 400 && ['INVALID_ADMISSION_DATE','ADMISSION_CLOSED'].includes(code(closedApprove)) && afterClosed?.admission_status === 'PENDING' && closedEnrollments === 0,
    `beforeOpen=${beforeOpen.status}/${code(beforeOpen)}, future=${futureDate.status}/${code(futureDate)}, validToday=${validDate.status}, closedApprove=${closedApprove.status}/${code(closedApprove)}, pendingAfter=${afterClosed?.admission_status}, enrollments=${closedEnrollments}`);
  check('ADM-019', 'Closed intake refuses new admission while an existing pending application remains editable',
    closedCreate.status === 409 && code(closedCreate) === 'ADMISSION_CLOSED' && pendingClosedEdit.status === 201 && closedResubmit.status === 200,
    `closedCreate=${closedCreate.status}/${code(closedCreate)}, pendingCapturedInWindow=${pendingClosedEdit.status}, pendingEditWhileClosed=${closedResubmit.status}/${closedResubmit.status === 200 ? 'OK' : code(closedResubmit)}`);

  // ADM-018 session code mismatch on an open batch.
  const badSession = await saveAdm(a, makeApplicant({ dgtSessionCode: '82025' }));
  check('ADM-018', 'Session code must match selected intake/session', badSession.status === 422 && code(badSession) === 'DGT_SESSION_ELIGIBILITY_FAILED',
    `staleCode=${badSession.status}/${code(badSession)}`);

  // ADM-006 + ADM-030: valid/optional Aadhaar, invalid Verhoeff, masked lists.
  const validUid = makeAadhaar(SEED + 101);
  const invalidUid = validUid.slice(0, 11) + ((Number(validUid[11]) + 1) % 10);
  const uidBaseBody = makeApplicant({ student: { uid_number: validUid, aadhaar_not_available: false } });
  const uidSave = await saveAdm(a, uidBaseBody);
  const uidDetail = await getAdm(uidSave.data?.id);
  const rawInDetail = uidDetail && JSON.stringify(uidDetail).includes(validUid);
  const invalidUidRes = await saveAdm(a, makeApplicant({ student: { uid_number: invalidUid, aadhaar_not_available: false } }));
  const listRes = await a.get('/api/institutes/1/admissions?limit=100');
  const listRow = (listRes.data?.data || []).find((x) => Number(x.id) === Number(uidSave.data?.id));
  const listKeys = listRow ? Object.keys(listRow) : [];
  const forbiddenKeys = ['date_of_birth','email','uid_number','uid_masked','father_guardian_name','mother_name','perm_address_line'];
  const listExposure = forbiddenKeys.filter((k) => listKeys.includes(k));
  check('ADM-006', 'Aadhaar optional, valid received masked, invalid Verhoeff checksum refused',
    uidSave.status === 201 && uidDetail && !rawInDetail && String(uidDetail.uid_masked || '').endsWith(validUid.slice(-4)) && invalidUidRes.status === 422 && verhoeffValid(validUid) && !verhoeffValid(invalidUid),
    `validAadhaarSave=${uidSave.status}, detailRawLeak=${rawInDetail}, maskedEndsLast4=${String(uidDetail?.uid_masked || '').endsWith(validUid.slice(-4))}, invalidChecksum=${invalidUidRes.status}/${code(invalidUidRes)}`);
  check('ADM-030', 'Admission register list omits sensitive identity/contact/address fields; detail keeps Aadhaar masked',
    listRes.status === 200 && listExposure.length === 0 && !rawInDetail,
    `listKeysChecked=${listKeys.length}, forbiddenListKeysPresent=${listExposure.join(',') || 'none'}, rawAadhaarInDetail=${rawInDetail}`);

  // ADM-005: global uniqueness for mobile/email/SRN and within-institute Aadhaar.
  const mobileUsed = uidBaseBody.student.mobile_number;
  const emailUsed = uidBaseBody.student.email;
  const srn = `QASRN${SUFFIX}`;
  const srnA = await saveAdm(a, makeApplicant());
  const srnB = await saveAdm(a, makeApplicant());
  await p.refreshStepUp();
  const srnApproveA = await decide(srnA.data?.id);
  const srnApproveB = await decide(srnB.data?.id);
  const srnUploadA = await a.post(`/api/institutes/1/admissions/${srnA.data?.id}/portal-status`, { portal_status: 'DET_UPLOADED', state_registration_number: srn, portal_reference: `QA-SRN-REF-${SUFFIX}` });
  const srnUploadB = await a.post(`/api/institutes/1/admissions/${srnB.data?.id}/portal-status`, { portal_status: 'DET_UPLOADED', state_registration_number: srn, portal_reference: `QA-SRN-REF2-${SUFFIX}` });
  const dupMobile = await saveAdm(a, makeApplicant({ student: { mobile_number: mobileUsed } }));
  const dupEmail = await saveAdm(a, makeApplicant({ student: { email: emailUsed } }));
  const dupUid = await saveAdm(a, makeApplicant({ student: { uid_number: validUid, aadhaar_not_available: false } }));
  const dupDetails = { mobile: `${dupMobile.status}/${code(dupMobile)}`, email: `${dupEmail.status}/${code(dupEmail)}`, uid: `${dupUid.status}/${code(dupUid)}` };
  check('ADM-005', 'Duplicate mobile/email globally, SRN at portal upload and Aadhaar within institute are refused',
    srnA.status === 201 && srnB.status === 201 && srnApproveA.status === 200 && srnApproveB.status === 200 &&
    srnUploadA.status >= 200 && srnUploadA.status < 300 && srnUploadB.status === 409 && code(srnUploadB) === 'SRN_IN_USE' &&
    dupMobile.status === 409 && code(dupMobile) === 'MOBILE_IN_USE' && dupEmail.status === 409 && code(dupEmail) === 'EMAIL_IN_USE' &&
    dupUid.status === 409 && ['UID_IN_USE','STUDENT_REUSE_REQUIRED'].includes(code(dupUid)),
    `${JSON.stringify(dupDetails)}, srnUploadFirst=${srnUploadA.status}, srnReuse=${srnUploadB.status}/${code(srnUploadB)}`);

  // ADM-009 + ADM-010: category/EWS/reservation/domicile logic.
  const ewsValid = await saveAdm(a, makeApplicant({ student: { category: 'GENERAL', economically_weaker_section: true, state_reservation_category: 'EWS' } }));
  const obcEws = await saveAdm(a, makeApplicant({ student: { category: 'OBC', economically_weaker_section: true, state_reservation_category: 'OBC' } }));
  const categoryEws = await saveAdm(a, makeApplicant({ student: { category: 'EWS', economically_weaker_section: true } }));
  const rcgMale = await saveAdm(a, makeApplicant({ student: { gender: 'MALE', state_reservation_category: 'RCG', bihar_domicile: true } }));
  const scMismatch = await saveAdm(a, makeApplicant({ student: { category: 'SC', state_reservation_category: 'ST', bihar_domicile: true } }));
  const ewsStateMismatch = await saveAdm(a, makeApplicant({ student: { category: 'GENERAL', economically_weaker_section: false, state_reservation_category: 'EWS', bihar_domicile: true } }));
  const noDomicile = await saveAdm(a, makeApplicant({ student: { category: 'OBC', state_reservation_category: 'BC', bihar_domicile: null } }));
  const distinctListsBody = makeApplicant({ student: { category: 'OBC', state_reservation_category: 'BC', bihar_domicile: true, economically_weaker_section: false } });
  const distinctLists = await saveAdm(a, distinctListsBody);
  const distinctDetail = await getAdm(distinctLists.data?.id);
  const ewsValidDetail = await getAdm(ewsValid.data?.id);
  check('ADM-009', 'SIDH category and EWS answer logic enforced',
    ewsValid.status === 201 && ewsValidDetail?.category === 'GENERAL' && Number(ewsValidDetail?.economically_weaker_section) === 1 && obcEws.status === 422 && categoryEws.status === 422,
    `generalEws=${ewsValid.status}/${ewsValidDetail?.category}/${ewsValidDetail?.economically_weaker_section}, obcEws=${obcEws.status}/${code(obcEws)}, categoryEWS=${categoryEws.status}/${code(categoryEws)}, distinctStored=${distinctDetail?.category}/${distinctDetail?.state_reservation_category}`);
  check('ADM-010', 'Bihar reservation/domicile matrix enforced; OBC and BC remain distinct',
    rcgMale.status === 422 && code(rcgMale) === 'STATE_CATEGORY_MISMATCH' && scMismatch.status === 422 && code(scMismatch) === 'STATE_CATEGORY_MISMATCH' && ewsStateMismatch.status === 422 && noDomicile.status === 422 && distinctLists.status === 201 && distinctDetail?.category === 'OBC' && distinctDetail?.state_reservation_category === 'BC',
    `rcgMale=${rcgMale.status}/${code(rcgMale)}, scMismatch=${scMismatch.status}/${code(scMismatch)}, ewsStateMismatch=${ewsStateMismatch.status}/${code(ewsStateMismatch)}, noDomicile=${noDomicile.status}/${code(noDomicile)}, obcBcSaved=${distinctLists.status}/${distinctDetail?.category}/${distinctDetail?.state_reservation_category}`);

  // ADM-012: qualification card count/highest qualification guard (representative).
  const inflated = await saveAdm(a, makeApplicant({ student: { highest_qualification: 'GRADUATE_AND_ABOVE' } }));
  check('ADM-012', 'Highest qualification cannot exceed the recorded qualification cards',
    inflated.status === 422 && code(inflated) === 'HIGHEST_QUALIFICATION_MISMATCH',
    `inflatedHighest=${inflated.status}/${code(inflated)}`);

  // ADM-024 + ADM-035: fee-version pinning around an approved pre-upload edit.
  const tradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE trade_name='Data Entry Operator' LIMIT 1;`));
  const heads = ((await p.get('/api/institutes/1/fee-heads')).data?.data || []).filter((h) => h.status === 'ACTIVE').slice(0, 2);
  let versionReady = false, beforeAcct = null, afterAcct = null, editNoDate = null, mismatch = null, newStructureId = null;
  if (heads.length >= 2) {
    const sf = await a.post('/api/institutes/1/fee-structures', {
      cts_trade_id: tradeId, structure_code: `QA-ADM-${SUFFIX}`, structure_name: `QA admission-date version ${SUFFIX}`,
      effective_from: '2026-12-01', items: heads.map((h) => ({ fee_head_id: h.id, amount: '1500.00' })),
    });
    if (sf.status === 201) {
      newStructureId = Number(sf.data.id);
      await p.refreshStepUp();
      const act = await p.post(`/api/institutes/1/fee-structures/${sf.data.id}/activate`, {});
      if (act.status === 200 || act.status === 201) versionReady = true;
    }
  }
  if (versionReady) {
    const feeBody = makeApplicant();
    const feeSave = await saveAdm(a, feeBody);
    await p.refreshStepUp();
    const feeApprove = await decide(feeSave.data?.id);
    const feeDetail = await getAdm(feeSave.data?.id);
    const accountsBefore = (await p.get('/api/institutes/1/fee-accounts?limit=100')).data?.data || [];
    const feeAccountIdFromApproval = Number(feeApprove.data?.fee_account?.id || 0);
    const enrolledIdFromApproval = Number(feeApprove.data?.fee_account?.enrollment_id || 0);
    const acctBefore = accountsBefore.find((x) => Number(x.id) === feeAccountIdFromApproval);
    beforeAcct = acctBefore;
    const changedDate = structuredClone(feeBody);
    changedDate.admitted_on = '2026-11-25';
    mismatch = await a.post(`/api/institutes/1/admissions/${feeSave.data?.id}/resubmit`, changedDate);
    const changedOther = structuredClone(feeBody);
    changedOther.residential_certificate_number = 'RES/QA/EDITED-OPTIONAL';
    editNoDate = await a.post(`/api/institutes/1/admissions/${feeSave.data?.id}/resubmit`, changedOther);
    const feeDetailAfter = await getAdm(feeSave.data?.id);
    const accountsAfter = (await p.get('/api/institutes/1/fee-accounts?limit=100')).data?.data || [];
    afterAcct = accountsAfter.find((x) => Number(x.id) === feeAccountIdFromApproval);
    facts.feeEditedEnrollment = enrolledIdFromApproval;
    check('ADM-035', 'Approved edit cannot move admission date to a different applicable fee structure',
      feeSave.status === 201 && feeApprove.status === 200 && beforeAcct && Number(beforeAcct.fee_structure_id) === newStructureId && mismatch.status === 409 && code(mismatch) === 'ADMISSION_DATE_FEE_STRUCTURE_MISMATCH',
      `save=${feeSave.status}, approve=${feeApprove.status}, account=${beforeAcct?.id}, structure=${beforeAcct?.fee_structure_id}/${newStructureId}, dateMove=${mismatch?.status}/${mismatch ? code(mismatch) : '-'}`);
    check('ADM-024', 'Approved pre-upload edit preserves enrollment, seat and fee account; approved state retained',
      editNoDate?.status === 200 && feeDetailAfter?.admission_status === 'APPROVED' && feeAccountIdFromApproval > 0 && beforeAcct && afterAcct && Number(beforeAcct.id) === Number(afterAcct.id) && feeDetailAfter?.admitted_on === feeBody.admitted_on,
      `edit=${editNoDate?.status}/${code(editNoDate || {})}, admission=${feeDetailAfter?.admission_status}, approvalEnrollment=${enrolledIdFromApproval}, feeAccountId=${feeAccountIdFromApproval}, feeAccountUnchanged=${beforeAcct && afterAcct && Number(beforeAcct.id) === Number(afterAcct.id)}`);
  } else {
    check('ADM-024', 'Approved pre-upload edit preserves enrollment, seat and fee account', false, 'NOT EXECUTED: fee version fixture could not be created');
    check('ADM-035', 'Approved edit cannot switch fee structure by date', false, 'NOT EXECUTED: fee version fixture could not be created');
  }
  // ADM-021: capacity-one synthetic trade with two pending applicants approved concurrently.
  let capTradeId;
  const tradeCode = `QAC${SUFFIX}`.toUpperCase().slice(0, 30);
  sql(`USE ${DB_NAME}; INSERT INTO cts_trades (trade_name,dgt_trade_code,trade_code,duration_months,unit_strength,entry_qualification,entry_subjects,minimum_age_years,maximum_age_years,entry_qualification_level,entry_subject_rule,status) VALUES ('QA Capacity One Trade','DGT/QA-${SUFFIX}','${tradeCode}',6,1,'QA fixture: 10th pass',NULL,14,NULL,'10TH','ANY','ACTIVE');`);
  capTradeId = Number(sql(`USE ${DB_NAME}; SELECT id FROM cts_trades WHERE dgt_trade_code='DGT/QA-${SUFFIX}';`));
  const shifts = (await p.get('/api/master/shifts?institute_id=1')).data?.data || [];
  const shift = shifts.find((s) => s.status === 'ACTIVE' && s.shift_number === 1);
  const capUnit = await p.post('/api/institutes/1/trade-units', { cts_trade_id: capTradeId, unit_number: 1, affiliation_order_number: 'QA-AFF-ORDER' });
  let capItsu, capBatch, capApp1, capApp2, capDec;
  if (capUnit.status === 201) {
    const unitId = Number(capUnit.data.id);
    await p.post(`/api/institutes/1/trade-units/${unitId}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'QA-AFF-ORDER', reason: 'QA capacity fixture affiliation' });
    capItsu = await p.post('/api/institutes/1/itsu', { trade_unit_id: unitId, shift_id: shift.id, is_dst_affiliated: false });
    if (capItsu.status === 201) {
      const capItsuId = Number(capItsu.data.id);
      capBatch = await p.post('/api/institutes/1/batches', { itsu_register_id: capItsuId, academic_intake_id: intake.id, status: 'PLANNED' });
      if (capBatch.status === 201) {
        await p.refreshStepUp();
        capDec = await p.post(`/api/institutes/1/batches/${capBatch.data.id}/status`, { status: 'ACTIVE' });
        if (capDec.status === 200) {
          capApp1 = await saveAdm(a, makeApplicant({ batchId: capBatch.data.id }));
          capApp2 = await saveAdm(a, makeApplicant({ batchId: capBatch.data.id }));
          await p.refreshStepUp();
          const approvals = await Promise.all([decide(capApp1.data?.id), decide(capApp2.data?.id)]);
          facts.capacityBatchId = Number(capBatch.data.id);
          facts.capacityApprovalStatuses = approvals.map((r) => `${r.status}:${code(r)}`);
          const rows = sql(`USE ${DB_NAME}; SELECT a.id,a.admission_status,COUNT(e.id) AS enrollments FROM admissions a LEFT JOIN enrollments e ON e.admission_id=a.id WHERE a.batch_id=${Number(capBatch.data.id)} GROUP BY a.id,a.admission_status ORDER BY a.id;`);
          const batchAfter = ((await p.get('/api/institutes/1/batches?limit=100')).data?.data || []).find((b) => Number(b.id) === Number(capBatch.data.id));
          const okApprovals = approvals.filter((r) => r.status === 200).length;
          const rejected = approvals.filter((r) => r.status === 409 && code(r) === 'SEAT_CAPACITY_REACHED').length;
          const enrollmentRows = sql(`USE ${DB_NAME}; SELECT COUNT(*) FROM enrollments e JOIN admissions a ON a.id=e.admission_id WHERE a.batch_id=${Number(capBatch.data.id)};`);
          check('ADM-021', 'Last-seat approvals never exceed capacity or leak enrollment/fee side effects',
            approvals.length === 2 && okApprovals === 1 && rejected === 1 && Number(enrollmentRows) === 1 && Number(batchAfter?.approved_admissions) === 1 && Number(batchAfter?.occupied_seats) === 1 && Number(batchAfter?.seat_capacity) === 1,
            `approvals=${facts.capacityApprovalStatuses.join(' / ')}, enrollments=${enrollmentRows}, batchApproved=${batchAfter?.approved_admissions}, occupied=${batchAfter?.occupied_seats}, capacity=${batchAfter?.seat_capacity}`);
        }
      }
    }
  }
  if (!facts.capacityBatchId) check('ADM-021', 'Last-seat approvals never exceed capacity', false, 'NOT EXECUTED: capacity-one fixture could not be created');

  // ADM-029: ended enrollment terminal and fee account remains open.
  const withdrawnEnrollments = (await p.get('/api/institutes/1/enrollments?status=WITHDRAWN&limit=20')).data?.data || [];
  const ended = withdrawnEnrollments[0];
  if (ended) {
    const still = await p.post(`/api/institutes/1/enrollments/${ended.id}/status`, { status: 'ACTIVE', ended_reason: 'QA reactivation attempt' });
    const acct = (await p.get('/api/institutes/1/fee-accounts?limit=100')).data?.data?.find((x) => Number(x.enrollment_id) === Number(ended.id));
    const examAttempt = await a.post(`/api/institutes/1/enrollments/${ended.id}/exams`, { course_year: 1, exam_date: '2026-03-01', result_declared_on: '2026-04-01', result_status: 'PASS', attendance_percentage: 85, subjects: [1,2,3,4].map((i) => ({ subject_name: ['Trade Practical','Formative Assessment','Trade Theory','Employability Skills'][i-1], maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' })) });
    check('ADM-029', 'WITHDRAWN enrollment cannot return ACTIVE; fee account remains OPEN; exam is refused',
      [409,422].includes(still.status) && acct?.account_status === 'OPEN' && Number(acct.balance) > 0 && examAttempt.status >= 400 && examAttempt.status < 500,
      `reactivate=${still.status}/${code(still)}, feeAccountStatus=${acct?.account_status}, balance=${acct?.balance}, examOnEnded=${examAttempt.status}/${code(examAttempt)}`);
  } else {
    check('ADM-029', 'WITHDRAWN enrollment terminal; fee account remains OPEN', false, 'NOT EXECUTED: no withdrawn enrollment fixture');
  }

  const out = { executedAt: new Date().toISOString(), database: DB_NAME, total: results.length, passed: results.filter((r) => r.pass).length, failed: results.filter((r) => !r.pass).length, facts, results };
  fs.writeFileSync(OUT, JSON.stringify(out, null, 2), 'utf8');
  console.log(`Admission depth checks: ${out.passed}/${out.total} passed; output=${OUT}`);
  process.exitCode = out.failed ? 2 : 0;
}

main().catch((error) => {
  console.error(error.stack || error.message);
  try { fs.writeFileSync(OUT, JSON.stringify({ error: error.message, results, facts }, null, 2), 'utf8'); } catch {}
  process.exitCode = 1;
});
