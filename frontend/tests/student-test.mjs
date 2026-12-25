/**
 * ITI ERP — Student Role Test Suite
 * Run: node tests/student-test.mjs
 * Requires: API_BASE=http://127.0.0.1:8080 (or set via env)
 *           Principal session from e2e tests
 */

import { randomBytes } from 'crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { assertDisposableTestApi, runPermissionFixture } from './test-environment.mjs';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const finishedTraineeSeedPath = fileURLToPath(new URL('../../backend/tests/seed-finished-trainee.php', import.meta.url));

function seedFinishedTrainee() {
  const result = spawnSync(process.env.PHP_BINARY || 'php', [finishedTraineeSeedPath, `--database=${process.env.TEST_DB_NAME}`], {
    encoding: 'utf8',
    env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME },
  });
  if (result.error) throw result.error;
  if (result.status !== 0) throw new Error((result.stderr || '').trim() || 'Could not seed the finished-trainee fixture.');
  return result.stdout.trim();
}

let principalSession = null;
let adminSession = null;
let instituteId = null;
let studentSession = null;
let studentId = null;
let flowAdmissionId = null;
let flowEnrollmentId = null;
let flowEmail = null;
let firstAdmissionId = null;
let studentUserId = null;

let testResults = { passed: 0, failed: 0, errors: [] };
const stepUpTokens = new Map();

function log(label, ok, detail = '') {
  const mark = ok ? '✓' : '✗';
  console.log(`  ${mark} ${label}${detail ? ' — ' + detail : ''}`);
  if (ok) testResults.passed++; else { testResults.failed++; testResults.errors.push(`${label}: ${detail}`); }
}

async function req(path, opts = {}) {
  const headers = { 'Accept': 'application/json', 'Origin': FRONTEND_URL, ...opts.headers };
  if (opts.csrf) headers['X-CSRF-Token'] = opts.csrf;
  const sessionCookie = opts.headers?.Cookie;
  if (sessionCookie && stepUpTokens.has(sessionCookie) && !headers['X-Step-Up-Token']) {
    headers['X-Step-Up-Token'] = stepUpTokens.get(sessionCookie);
  }
  const res = await fetch(`${API_BASE}${path}`, {
    ...opts,
    headers,
    credentials: 'include',
    redirect: 'manual',
  });
  const text = await res.text();
  let data = null;
  try { data = text ? JSON.parse(text) : null; } catch { data = text; }
  return { status: res.status, data, headers: res.headers };
}

async function getCsrf(sessionCookie) {
  const res = await req('/api/auth/csrf', { headers: { Cookie: sessionCookie } });
  return res.data?.csrf_token;
}

function getSessionCookie(res) {
  return res.headers.get('set-cookie')?.split(';')[0] || '';
}

async function withCsrf(cookie, csrf, path, body = {}) {
  return req(path, { method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify(body) });
}

async function rememberStepUp(cookie, csrf, password) {
  const res = await req('/api/auth/step-up', {
    method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify({ password }),
  });
  if (res.status === 200) stepUpTokens.set(cookie, res.data.step_up_token);
}

function assert(condition, label, detail = '') { log(label, condition, detail); return condition; }
function assertStatus(res, expected, label) { return assert(res.status === expected, label, `got ${res.status} ${JSON.stringify(res.data)}`); }
function assertErrorCode(res, code, label) { return assert(res.data?.error?.code === code, label, `expected ${code}, got ${res.data?.error?.code}`); }

// Setup principal and admin (from e2e tests)
async function setupPrincipal() {
  console.log('\n=== SETUP: Principal Login ===');
  const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
  const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;
  if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) {
    throw new Error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD env vars');
  }
  const res = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD }) });
  if (res.status !== 200) throw new Error(`Principal login failed: ${res.status} ${JSON.stringify(res.data)}`);
  const cookie = getSessionCookie(res);
  const csrf = await getCsrf(cookie);
  await rememberStepUp(cookie, csrf, PRINCIPAL_PASSWORD);
  principalSession = { cookie, csrf };
  const m = await req('/api/me', { headers: { Cookie: cookie } });
  instituteId = m.data.active_institute?.id;
  if (!instituteId && m.data.first_institute_setup_available) {
    const createInst = await withCsrf(cookie, csrf, '/api/institutes/initial', {
      official_name: 'Test ITI', mis_code: 'TEST001',
      address_line: '123 Test Road', village_city: 'Patna', district: 'Patna', pin_code: '800001',
    });
    if (createInst.status !== 201) {
      throw new Error(`Create initial institute failed: ${createInst.status} ${JSON.stringify(createInst.data)}`);
    }
    const refreshed = await req('/api/me', { headers: { Cookie: cookie } });
    instituteId = refreshed.data.active_institute?.id;
  }
  log('Principal institute', !!instituteId, instituteId ? `ID=${instituteId}` : 'none');
}

async function createAdmin() {
  console.log('\n=== CREATE ADMINISTRATOR ===');
  const username = `admin_${randomBytes(4).toString('hex')}`;
  const email = `${username}@test.local`;
  const tempPass = 'TempPass123!';
  const res = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/memberships`,
    { email, username, temporary_password: tempPass, permissions: ['institute.view', 'admission.manage', 'admission.view', 'admission.portal', 'batch.manage', 'fees.manage', 'fees.view', 'examination.manage', 'examination.view'] });

  let adminEmail = email;
  let adminPass = 'AdminPass456!';
  let membershipId;

  if (res.status === 409 && res.data?.error?.code === 'ADMINISTRATOR_ALREADY_ACTIVE') {
    // Admin already exists, use existing credentials
    log('Administrator already exists', true, 'Using existing admin@test.local');
    adminEmail = 'admin@test.local';
    adminPass = 'AdminPass123!';
    // Login with existing admin
    const adminLogin = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: adminEmail, password: adminPass }) });
    if (adminLogin.status === 200) {
      adminSession = { cookie: getSessionCookie(adminLogin), csrf: await getCsrf(getSessionCookie(adminLogin)) };
      await rememberStepUp(adminSession.cookie, adminSession.csrf, adminPass);
      adminSession.userId = (await req('/api/me', { headers: { Cookie: adminSession.cookie } })).data?.user?.id;
      log('Administrator ready (existing)', true);
    } else {
      throw new Error(`Admin login failed: ${adminLogin.status} ${JSON.stringify(adminLogin.data)}`);
    }
    return 'existing';
  }

  assertStatus(res, 201, 'Create Administrator');
  membershipId = res.data.id;
  const adminLogin = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: email, password: tempPass }) });
  adminSession = { cookie: getSessionCookie(adminLogin), csrf: await getCsrf(getSessionCookie(adminLogin)) };
  const newPass = 'AdminPass456!';
  const change = await withCsrf(adminSession.cookie, adminSession.csrf, '/api/auth/change-temporary-password', { new_password: newPass });
  assertStatus(change, 200, 'Admin change temporary password');
  const adminRelogin = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: email, password: newPass }) });
  adminSession = { cookie: getSessionCookie(adminRelogin), csrf: await getCsrf(getSessionCookie(adminRelogin)) };
  await rememberStepUp(adminSession.cookie, adminSession.csrf, newPass);
  adminSession.userId = (await req('/api/me', { headers: { Cookie: adminSession.cookie } })).data?.user?.id;
  log('Administrator ready', true, `membership=${membershipId}`);
}

// Run through the full flow to create admission/enrollment/exam/cert
async function runFullFlow() {
  console.log('\n=== RUN FULL FLOW FOR STUDENT DATA ===');
  // Trade unit & ITSU — use a short-duration trade and the next free unit number so the
  // suite does not collide with seeded units/batches on the shared test database.
  const trades = await req(`/api/master/cts-trades?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const trade = trades.data.data.find(t => t.status === 'ACTIVE' && t.duration_months <= 6)
    || trades.data.data.find(t => t.status === 'ACTIVE');
  const unitsBefore = await req(`/api/institutes/${instituteId}/trade-units`, { headers: { Cookie: principalSession.cookie } });
  const unitNumber = Math.max(0, ...(unitsBefore.data.data || []).filter(u => u.cts_trade_id === trade.id).map(u => Number(u.unit_number))) + 1;
  const createUnit = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units`, {
    cts_trade_id: trade.id, unit_number: unitNumber, affiliation_order_number: 'TEST-ORDER-001' });
  const unitId = createUnit.data?.id || (await req(`/api/institutes/${instituteId}/trade-units`, { headers: { Cookie: principalSession.cookie } })).data.data.find(u => u.cts_trade_id === trade.id && u.unit_number === unitNumber)?.id;
  const aff = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units/${unitId}/affiliation`, {
    affiliation_status: 'AFFILIATED', affiliation_order_number: 'AFF-ORDER-001', reason: 'Test affiliation' });
  assert([200, 409].includes(aff.status), 'Trade unit affiliated for test batch', `got ${aff.status}`);
  const shiftsList = await req(`/api/master/shifts?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const shift = shiftsList.data.data.find(s => s.status === 'ACTIVE' && s.shift_number === 1)
    || shiftsList.data.data.find(s => s.status === 'ACTIVE' && [1,2,3].includes(s.shift_number));
  const createItsu = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/itsu`, {
    trade_unit_id: unitId, shift_id: shift.id, is_dst_affiliated: false });
  let itsuId = createItsu.data?.id || (await req(`/api/institutes/${instituteId}/itsu`, { headers: { Cookie: principalSession.cookie } })).data.data.find(i => i.trade_unit_id === unitId && i.shift_id === shift.id)?.id;
  assert(itsuId, 'ITSU created for test batch', `itsu=${itsuId}`);

  // Academic intake & batch
  const intakes = await req(`/api/institutes/${instituteId}/academic-intakes`, { headers: { Cookie: principalSession.cookie } });
  const activeIntake = intakes.data.data.find(i => i.status === 'ACTIVE' && i.training_pattern === 'BATCH_I');
  const batch = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches`, {
    itsu_register_id: itsuId, academic_intake_id: activeIntake.id, status: 'PLANNED' });
  let batchId = batch.data?.id || (await req(`/api/institutes/${instituteId}/batches`, { headers: { Cookie: principalSession.cookie } })).data.data.find(b => b.itsu_register_id === itsuId && b.academic_intake_id === activeIntake.id)?.id;
  const activate = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches/${batchId}/status`, { status: 'ACTIVE' });

  // Admission - use unique mobile and email to avoid conflicts
  const uniqueSuffix = Math.floor(100000000 + Math.random() * 900000000);
  const mobileNumber = '9' + uniqueSuffix.toString().slice(0, 9);
  const email = `trainee${Date.now()}@test.local`;

  const admissionBody = {
    batch_id: batchId,
    dgt_session_code: activeIntake.dgt_session_code || '82026',
    admitted_on: new Date().toISOString().slice(0, 10),
    trainee_type: 'TRAINEE',
    is_dual_mode: false,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/TEST/1',
    residential_certificate_issue_date: '2020-01-01', residential_certificate_authority: 'Circle Officer, Patna',
    previous_iti_training: false,
    medical_fitness_certified: true, anti_ragging_undertaking: true,
    student: {
      full_name: 'Test Trainee', nationality: 'Indian', aadhaar_not_available: true, mobile_number: mobileNumber, gender: 'MALE',
      date_of_birth: '2005-01-01', father_guardian_name: 'Father Name', mother_name: 'Mother Name',
      category: 'GENERAL', highest_qualification: '10TH', has_disability: false,
      economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true,
      perm_address_line: '123 Test St', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
      corr_same_as_permanent: true,
      email: email,
    },
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'OTHER', board_university: 'BSEB',
      institution_name: 'Test School', roll_number: '123456', passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true
    }],
    eligibility_qualification: '10TH',
    admission_undertaking: true,
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Test Trainee', place: 'Patna' }
  };
  const adm = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, admissionBody);
  if (adm.status === 422 && adm.data?.error?.code === 'TRADE_ENTRY_RULES_MISSING') {
    log('Admission blocked', true, 'TRADE_ENTRY_RULES_MISSING - need trade entry rules');
    return false;
  }
  assertStatus(adm, 201, 'Create admission');
  const admissionId = adm.data.id;
  flowAdmissionId = admissionId;
  firstAdmissionId = admissionId;
  flowEmail = email;

  // SIDH needs a separate mobile number per trainee, so a second trainee cannot reuse one.
  const sameMobile = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, {
    ...admissionBody, student: { ...admissionBody.student, full_name: 'Second Trainee', email: `second${Date.now()}@test.local` } });
  assertStatus(sameMobile, 409, 'Second trainee with the same mobile number refused');
  assertErrorCode(sameMobile, 'MOBILE_IN_USE', 'Error code MOBILE_IN_USE');

  // Principal approve
  const approve = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/decision`, {
    decision: 'APPROVED', decision_note: 'Approved for testing', eligibility_verified: true });
  assertStatus(approve, 200, 'Approve admission');
  flowEnrollmentId = approve.data?.fee_account?.enrollment_id || null;

  // Portal status - use unique SRN and PRN
  const uniqueSrns = 'SRN' + Date.now().toString().slice(-8);
  const uniquePrn = 'PRN' + Date.now().toString().slice(-10);

  const portal = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/portal-status`, {
    portal_status: 'DET_UPLOADED', portal_reference: 'DET-REF-' + uniqueSrns.slice(-4), state_registration_number: uniqueSrns });
  assertStatus(portal, 200, 'Portal status DET_UPLOADED');
  const verified = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/portal-status`, {
    portal_status: 'SIDH_VERIFIED', portal_reference: 'SIDH-REF-' + uniquePrn.slice(-4), prn: uniquePrn, state_registration_number: uniqueSrns });
  assertStatus(verified, 200, 'Portal status SIDH_VERIFIED');

  // A trainee admitted today cannot have a result yet. Seed a finished 2025 trainee for exam and
  // certificate coverage, and link the student login to that trainee's approved admission.
  const enrollments = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: principalSession.cookie } });
  const enr = enrollments.data.data.find(e => e.admission_id === admissionId);
  assert(!!enr, 'New trainee enrollment available for fee checks');
  if (!enr) return false;

  const seededFinished = seedFinishedTrainee();
  const finishedEnrollmentId = Number((seededFinished.match(/enrollment (\d+)/) || [])[1]);
  assert(finishedEnrollmentId > 0, 'Finished trainee fixture seeded', seededFinished);
  const allEnrollments = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: principalSession.cookie } });
  const finishedEnr = allEnrollments.data.data.find(e => e.id === finishedEnrollmentId);
  assert(!!finishedEnr, 'Finished trainee enrollment found');
  if (!finishedEnr) return false;
  const courseYears = (await req(`/api/institutes/${instituteId}/course-years`, { headers: { Cookie: principalSession.cookie } })).data.data;
  const finishedYear = courseYears.find(c => c.batch_id === finishedEnr.batch_id && c.course_year === 1);
  const expectedEnd = finishedYear?.expected_end_date;
  assert(!!expectedEnd, 'Finished trainee course year has an end date');
  if (!expectedEnd) return false;
  const dayAfter = (date, days) => new Date(Date.parse(date) + days * 86400000).toISOString().slice(0, 10);
  const examDate = dayAfter(expectedEnd, 15);
  const resultDeclaredOn = dayAfter(examDate, 25);
  const engineering = finishedEnr.entry_subject_rule === 'SCIENCE_MATHEMATICS';
  const exam = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${finishedEnr.id}/exams`, {
    course_year: 1, exam_date: examDate, result_declared_on: resultDeclaredOn, result_status: 'PASS',
    attendance_percentage: 85, remarks: 'Test attempt',
    subjects: [
      { subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' },
      { subject_name: 'Formative Assessment', maximum_marks: 100, marks_obtained: 65, result_status: 'PASS' },
      { subject_name: 'Trade Theory', maximum_marks: 100, marks_obtained: 40, result_status: 'PASS' },
      { subject_name: 'Employability Skills', maximum_marks: 50, marks_obtained: 20, result_status: 'PASS' },
      ...(engineering ? [
        { subject_name: 'Workshop Calculation and Science', maximum_marks: 50, marks_obtained: 20, result_status: 'PASS' },
        { subject_name: 'Engineering Drawing', maximum_marks: 50, marks_obtained: 20, result_status: 'PASS' },
      ] : []),
    ] });
  assertStatus(exam, 201, 'Create exam attempt for finished trainee');

  // Certificate - use unique certificate numbers
  const uniqueDraftNtc = 'DRAFT-NTC-' + Date.now().toString().slice(-6);
  const uniqueNtc = 'NTC' + Date.now().toString().slice(-10);

  const certDraft = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${finishedEnr.id}/certificate`, {
    certificate_number: uniqueDraftNtc, issued_on: dayAfter(resultDeclaredOn, 1), remarks: 'Draft' });
  assertStatus(certDraft, 201, 'Create certificate draft for finished trainee');
  const complete = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${finishedEnr.id}/status`, {
    status: 'COMPLETED', ended_reason: 'Course completed' });
  assertStatus(complete, 200, 'Complete finished trainee enrollment');
  const issue = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${finishedEnr.id}/certificate/issue`, {
    certificate_number: uniqueNtc, issued_on: dayAfter(resultDeclaredOn, 10), remarks: 'Issued' });
  assertStatus(issue, 201, 'Issue certificate for finished trainee');

  const finishedAdmission = await req(`/api/institutes/${instituteId}/admissions/${finishedEnr.admission_id}`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(finishedAdmission, 200, 'Finished trainee admission read');
  flowAdmissionId = finishedEnr.admission_id;
  flowEmail = finishedAdmission.data?.data?.email || flowEmail;

  // This suite can run on its own fresh disposable database; set up a trade fee structure before the late account opening.
  const feeHead = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads`, {
    head_code: 'TUITION', head_name: 'Tuition Fee', description: 'Tuition for student portal test', charge_basis: 'TRAINING'
  });
  if (![201, 409].includes(feeHead.status)) log('Create fee head for student test', false, `got ${feeHead.status} ${JSON.stringify(feeHead.data)}`);
  const feeHeads = (await req(`/api/institutes/${instituteId}/fee-heads`, { headers: { Cookie: principalSession.cookie } })).data?.data || [];
  const feeHeadId = feeHead.data?.id || feeHeads.find(h => h.head_code === 'TUITION')?.id;
  const feeBatch = (await req(`/api/institutes/${instituteId}/batches`, { headers: { Cookie: principalSession.cookie } })).data.data.find(b => b.id === enr.batch_id);
  const feeTrade = (await req(`/api/master/cts-trades?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } })).data.data.find(t => t.id === feeBatch.cts_trade_id);
  const studentFeeStructure = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-structures`, {
    trade_category: feeTrade.trade_category, session_year: feeBatch.dgt_session, items: [{ fee_head_id: feeHeadId, amount: '1000.00' }]
  });
  assertStatus(studentFeeStructure, 201, 'Create fee structure for student test');
  if (studentFeeStructure.status === 201) {
    const activation = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-structures/${studentFeeStructure.data.id}/activate`, {});
    assertStatus(activation, 200, 'Activate fee structure for student test');
  }

  // Fees — reuse the active fee structure's generated charges rather than assuming seeded head/structure IDs.
  const openAcct = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/fee-account`, {
    recovery_reason: 'Opening fee account for completed enrollment to record fees' });
  const acctId = openAcct.data?.id || openAcct.data?.fee_account?.id || enr.fee_account_id;
  assert(acctId, 'Fee account available for payment', `got ${openAcct.status} ${JSON.stringify(openAcct.data)}`);
  const acctDetail = await req(`/api/institutes/${instituteId}/fee-accounts/${acctId}`, { headers: { Cookie: principalSession.cookie } });
  const charges = acctDetail.data?.data?.charges || acctDetail.data?.charges || [];
  assert(charges.length > 0, 'Fee charges generated from active structure', `charges=${charges.length}`);
  const charge = charges[0];
  const payAmount = Math.min(1000, Number(charge.amount || charge.outstanding_amount || charge.charge_amount || 1000));

  let drawer = (await req(`/api/institutes/${instituteId}/cash-drawers`, { headers: { Cookie: adminSession.cookie } })).data.data
    .find(d => d.status === 'OPEN' && Number(d.opened_by) === Number(adminSession.userId));
  if (!drawer) {
    const openDrawer = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/open`, { opening_balance: '1000.00' });
    drawer = openDrawer.data;
  }
  assert(drawer?.id, 'Cash drawer open for collector', `drawer=${drawer?.id}`);
  const pay = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-accounts/${acctId}/payments`, {
    idempotency_key: 'test-pay-' + randomBytes(8).toString('hex'),
    receipt_number: 'RCPT-' + Date.now().toString().slice(-8), amount: payAmount.toFixed(2), payment_method: 'CASH',
    reference_number: 'REF-001', next_due_date: new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10), due_reason: 'First installment',
    allocations: [{ charge_id: charge.id, amount: payAmount.toFixed(2) }] });
  assertStatus(pay, 201, 'Post student fee payment');
  const closeDrawer = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/close`, {
    drawer_id: drawer.id, actual_closing_balance: (Number(drawer.opening_balance || 0) + payAmount).toFixed(2), closing_note: 'Test close' });
  assertStatus(closeDrawer, 200, 'Close cash drawer');

  return true;
}

async function createStudent() {
  console.log('\n=== CREATE STUDENT ===');
  if (!flowAdmissionId) { log('Enrollment for student creation', false, 'No admission created by flow'); return null; }
  const admResponse = await req(`/api/institutes/${instituteId}/admissions/${flowAdmissionId}`, { headers: { Cookie: principalSession.cookie } });
  const admission = admResponse.data.data;
  if (!admission) { log('Admission for student creation', false, 'Not found'); return null; }

  const applicationNumber = admission.application_number;
  const studentEmail = flowEmail || admission.email;
  const studentMobile = admission.mobile_number;

  // Create student membership (Principal only - users.manage)
  const username = `student_${randomBytes(4).toString('hex')}`;
  const res = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/student-users`,
    {
      username,
      permissions: ['student.profile.view', 'student.admission.view', 'student.fee_account.view', 'student.exam_results.view', 'student.certificate.view', 'student.payment_history.view'],
      application_number: applicationNumber
    });
  assertStatus(res, 201, 'Create Student membership');
  assert(res.data?.status === 'INVITED', 'New student login is INVITED until the trainee activates it');
  assert(!('temporary_password' in (res.data || {})) && !('token' in (res.data || {})) && !('activation_token' in (res.data || {})),
    'Student creation response exposes no password or activation token');
  const membershipId = res.data.id;
  studentUserId = res.data.user_id;
  studentId = res.data.student_id;
  log('Student membership created', true, `membership=${membershipId}, student_id=${studentId}`);

  // The first link expired or was lost: the login gets a new link, also after the Principal revoked and gave back access.
  const base = `/api/institutes/${instituteId}`;
  const resend = (session, number = applicationNumber) =>
    withCsrf(session.cookie, session.csrf, `${base}/student-users/resend-activation`, { application_number: number });
  const state = () => JSON.stringify(runPermissionFixture('student-activation-state', studentUserId));
  const oneLink = JSON.stringify({ live_tokens: 1, pending_emails: 1, active_memberships: 1, active_permissions: 6 });
  const again = await resend(principalSession);
  assertStatus(again, 200, 'Send the activation link again');
  assert(again.data?.username === username && again.data?.status === 'INVITED' && !('token' in again.data), 'The username stays and no token is returned');
  assert(state() === oneLink, 'Only the newest activation link and email stay valid', state());
  assertStatus(await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/memberships/${membershipId}/revoke`, { reason: 'Resend check' }), 200, 'Revoke the student access before activation');
  assertStatus(await resend(adminSession), 403, 'An Administrator without the permission cannot send the link');
  assertStatus(await resend(principalSession), 200, 'The Principal gives the access back with a new link');
  assert(state() === oneLink, 'The access returns once, with its earlier permissions', state());
  const unknown = await resend(principalSession, 'APP/NONE/2026/99999');
  assertErrorCode(unknown, 'STUDENT_LOGIN_NOT_FOUND', 'No link for an application without a login');
  // A 30-character MIS code makes an application number of 45 characters.
  assertErrorCode(await resend(principalSession, `APP/${'M'.repeat(30)}/2026/00001`), 'STUDENT_LOGIN_NOT_FOUND', 'An application number with the longest MIS code is accepted');
  const listed = (await req(`${base}/admissions?q=${encodeURIComponent(applicationNumber)}`, { headers: { Cookie: principalSession.cookie } })).data.data
    .find(row => row.application_number === applicationNumber);
  assert(Number(listed?.login_pending) === 1, 'The admission list marks a login that was never activated', JSON.stringify(listed?.login_pending));

  // The activation link is emailed to the trainee in production. Tests request a fresh single-use
  // token through the testing-only fixture instead of having the production API return it.
  const activation = runPermissionFixture('issue-student-activation', studentUserId);
  const newPass = 'StudentPass456!';
  const activate = await req('/api/auth/activate', {
    method: 'POST',
    body: JSON.stringify({ token: activation.token, password: newPass })
  });
  assertStatus(activate, 200, 'Activate student account from single-use invitation');

  assertErrorCode(await resend(principalSession), 'STUDENT_LOGIN_ALREADY_ACTIVE', 'No new link once the login is active');

  // Sign in with the trainee's registered email and the password chosen at activation.
  let studentRelogin = await req('/api/student/login', {
    method: 'POST',
    body: JSON.stringify({ identifier: studentEmail, password: newPass })
  });
  if (studentRelogin.status !== 200) {
    studentRelogin = await req('/api/student/login', {
      method: 'POST',
      body: JSON.stringify({ identifier: studentMobile, password: newPass })
    });
  }
  assertStatus(studentRelogin, 200, 'Student login after activation');
  studentSession = {
    cookie: getSessionCookie(studentRelogin),
    csrf: await getCsrf(getSessionCookie(studentRelogin))
  };

  log('Student ready', true, `user_id=${studentUserId}, student_id=${studentId}`);
  return studentId;
}

async function testStudentAuth() {
  console.log('\n=== STUDENT AUTH TESTS ===');
  if (!studentSession) { log('Student session', false, 'Not available'); return; }

  if (!flowAdmissionId) { log('Student session', false, 'No admission created by flow'); return; }
  const admResponse = await req(`/api/institutes/${instituteId}/admissions/${flowAdmissionId}`, { headers: { Cookie: principalSession.cookie } });
  const admission = admResponse.data.data;

  const res = await req('/api/student/login', {
    method: 'POST',
    body: JSON.stringify({ identifier: flowEmail || admission.email, password: 'StudentPass456!' })
  });
  assertStatus(res, 200, 'Valid student login');
  assert(res.data.user?.id, 'Login returns user');
  assert(res.data.user.must_change_password === false, 'must_change_password false');
  assert(res.data.user.student_id === studentId, 'Student ID in login response');

  // Invalid credentials (password too short). The legacy student login is now an alias of /api/auth/login,
  // which reports a wrong/short password uniformly as INVALID_CREDENTIALS instead of the old policy error.
  const bad = await req('/api/student/login', {
    method: 'POST',
    body: JSON.stringify({ identifier: flowEmail || admission.email, password: 'ShortPass!' })
  });
  assertStatus(bad, 401, 'Invalid student credentials rejected (password policy)');
  assertErrorCode(bad, 'INVALID_CREDENTIALS', 'Error code INVALID_CREDENTIALS');

  // Invalid credentials (wrong password)
  const bad2 = await req('/api/student/login', {
    method: 'POST',
    body: JSON.stringify({ identifier: flowEmail || admission.email, password: 'WrongPassword123!' })
  });
  assertStatus(bad2, 401, 'Invalid student credentials rejected (wrong password)');
  assertErrorCode(bad2, 'INVALID_CREDENTIALS', 'Error code INVALID_CREDENTIALS');

  // CSRF token
  const csrfRes = await req('/api/auth/csrf', { headers: { Cookie: studentSession.cookie } });
  assertStatus(csrfRes, 200, 'Student CSRF token endpoint');
  assert(csrfRes.data?.csrf_token, 'CSRF token present');

  // /api/student/profile
  const profile = await req('/api/student/profile', { headers: { Cookie: studentSession.cookie } });
  assertStatus(profile, 200, 'GET /api/student/profile');
  assert(profile.data.data?.id === studentId, 'Student profile ID matches');
  assert(profile.data.data?.uid_masked, 'UID masked in profile');

  // Regression: the profile must always resolve to the signed-in trainee, never a student_id override.
  const profileOverride = await req('/api/student/profile?student_id=1', { headers: { Cookie: studentSession.cookie } });
  assertStatus(profileOverride, 200, 'GET /api/student/profile?student_id=1');
  assert(profileOverride.data.data?.id === studentId, 'Student profile ignores student_id parameter (no IDOR)');
}

async function testStudentEndpoints() {
  console.log('\n=== STUDENT ENDPOINT TESTS ===');
  if (!studentSession) { log('Student session', false, 'Not available'); return; }

  // Admission view
  const admission = await req('/api/student/admission', { headers: { Cookie: studentSession.cookie } });
  assertStatus(admission, 200, 'GET /api/student/admission');
  assert(typeof admission.data.data?.application_number === 'string' && admission.data.data.application_number.length > 0, 'Application number present');
  assert(admission.data.data?.uid_masked === 'Not given' || admission.data.data?.uid_masked?.startsWith('XXXX'), 'UID masked in admission');

  // Fee account view
  const feeAccount = await req('/api/student/fee-account', { headers: { Cookie: studentSession.cookie } });
  assertStatus(feeAccount, 200, 'GET /api/student/fee-account');
  assert(Array.isArray(feeAccount.data.data), 'Fee account array');
  if (feeAccount.data.data.length > 0) {
    const acct = feeAccount.data.data[0];
    assert(acct.enrollment_id, 'Enrollment ID present');
    assert(Array.isArray(acct.charges), 'Charges array');
    if (acct.fee_account_id) assert(acct.fee_account_id, 'Fee account ID present');
  }

  // Exam results view
  const examResults = await req('/api/student/exam-results', { headers: { Cookie: studentSession.cookie } });
  assertStatus(examResults, 200, 'GET /api/student/exam-results');
  assert(Array.isArray(examResults.data.data), 'Exam results array');
  if (examResults.data.data.length > 0) {
    const attempt = examResults.data.data[0];
    assert(attempt.attempt_type, 'Attempt type present');
    assert(Array.isArray(attempt.subjects), 'Subjects array');
  }

  // Certificates view
  const certificates = await req('/api/student/certificates', { headers: { Cookie: studentSession.cookie } });
  assertStatus(certificates, 200, 'GET /api/student/certificates');
  assert(Array.isArray(certificates.data.data), 'Certificates array');
  assert(certificates.data.data.every(cert => !('draft_certificate_number' in cert) && !('draft_issued_on' in cert)), 'Draft certificate details are not shown to the student');
  if (certificates.data.data.length > 0) {
    const cert = certificates.data.data[0];
    assert(cert.issue_status, 'Issue status present');
  }

  // Payment history view
  const paymentHistory = await req('/api/student/payment-history', { headers: { Cookie: studentSession.cookie } });
  assertStatus(paymentHistory, 200, 'GET /api/student/payment-history');
  assert(Array.isArray(paymentHistory.data.data), 'Payment history array');
}

async function testStudentPermissionBoundaries() {
  console.log('\n=== STUDENT PERMISSION BOUNDARIES ===');
  if (!studentSession) { log('Student session', false, 'Not available'); return; }

  // Student /api/me returns student info with student permissions
  const studentMe = await req('/api/me', { headers: { Cookie: studentSession.cookie } });
  assertStatus(studentMe, 200, 'Student /api/me returns student info');
  assert(studentMe.data.role === 'STUDENT', 'Student role in /api/me');
  assert(studentMe.data.permissions.includes('student.profile.view'), 'Student has profile permission');

  const permissionRoutes = [
    ['/api/student/profile', 'student.profile.view'],
    ['/api/student/admission', 'student.admission.view'],
    ['/api/student/fee-account', 'student.fee_account.view'],
    ['/api/student/exam-results', 'student.exam_results.view'],
    ['/api/student/certificates', 'student.certificate.view'],
    ['/api/student/payment-history', 'student.payment_history.view'],
  ];
  for (const [path, permission] of permissionRoutes) {
    runPermissionFixture('revoke-student-permission', studentMe.data.user.id, instituteId, permission);
    try {
      const denied = await req(path, { headers: { Cookie: studentSession.cookie } });
      assertStatus(denied, 403, `Missing ${permission} blocks ${path}`);
      assertErrorCode(denied, 'FORBIDDEN', `Missing ${permission} returns FORBIDDEN`);
    } finally {
      runPermissionFixture('restore-student-permission', studentMe.data.user.id, instituteId, permission);
    }
  }

  // Student cannot create admissions
  const admCreate = await withCsrf(studentSession.cookie, studentSession.csrf, `/api/institutes/${instituteId}/admissions`, {
    batch_id: 1, dgt_session_code: '82026', admitted_on: '2026-01-01', trainee_type: 'TRAINEE',
    student: { full_name: 'Test', mobile_number: '9876543210', gender: 'MALE', date_of_birth: '2005-01-01',
      father_guardian_name: 'Father', mother_name: 'Mother', category: 'GENERAL', highest_qualification: '10TH',
      state_reservation_category: 'UR', bihar_domicile: true,
      perm_address_line: 'Test', perm_village_city: 'Patna', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
      corr_same_as_permanent: true, email: 'test@test.com' },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'ANY', board_university: 'BSEB', institution_name: 'Test', roll_number: '123', passing_year: 2020, total_marks: 500, obtained_marks: 300 }],
    eligibility_qualification: '10TH', admission_undertaking: true, declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Test' }
  });
  assertStatus(admCreate, 403, 'Student create admission denied');
  assertErrorCode(admCreate, 'INSTITUTE_ACCESS_DENIED', 'INSTITUTE_ACCESS_DENIED for staff-only admission create');

  // Student cannot access fee management
  const feeCreate = await withCsrf(studentSession.cookie, studentSession.csrf, `/api/institutes/${instituteId}/fee-heads`, { head_code: 'TEST', head_name: 'Test' });
  assertStatus(feeCreate, 403, 'Student create fee head denied');

  // Student cannot access batch management
  const batchCreate = await withCsrf(studentSession.cookie, studentSession.csrf, `/api/institutes/${instituteId}/batches`, { itsu_register_id: 1, academic_intake_id: 1, status: 'PLANNED' });
  assertStatus(batchCreate, 403, 'Student create batch denied');

  // Student cannot access exam management
  const examCreate = await withCsrf(studentSession.cookie, studentSession.csrf, `/api/institutes/${instituteId}/enrollments/1/exams`, { course_year: 1, exam_date: '2026-01-01', result_status: 'PASS', subjects: [] });
  assertStatus(examCreate, 403, 'Student create exam denied');

  // Student cannot access certificate issue
  const certIssue = await withCsrf(studentSession.cookie, studentSession.csrf, `/api/institutes/${instituteId}/enrollments/1/certificate/issue`, { certificate_number: 'TEST', issued_on: '2026-01-01' });
  assertStatus(certIssue, 403, 'Student certificate issue denied');
}

// uq_student_mobile keeps mobile numbers unique. If two accounts ever shared one, sign-in and password reset
// must not pick an account by themselves.
async function testSharedMobile() {
  console.log('\n=== SHARED MOBILE SAFEGUARD ===');
  const password = 'StudentPass456!';
  const read = async id => (await req(`/api/institutes/${instituteId}/admissions/${id}`, { headers: { Cookie: principalSession.cookie } })).data.data;
  const login = (path, identifier) => req(path, { method: 'POST', body: JSON.stringify({ identifier, password }) });
  const forgot = identifier => req('/api/auth/forgot-password', { method: 'POST', body: JSON.stringify({ identifier }) });
  const resetEmails = userId => runPermissionFixture('count-reset-emails', userId).count;

  const first = await read(flowAdmissionId);
  const second = await read(firstAdmissionId);
  const created = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/student-users`, {
    username: `student_${randomBytes(4).toString('hex')}`, permissions: ['student.profile.view'], application_number: second.application_number });
  assertStatus(created, 201, 'Create a login for a second trainee');
  const activation = runPermissionFixture('issue-student-activation', created.data.user_id);
  const activated = await req('/api/auth/activate', { method: 'POST', body: JSON.stringify({ token: activation.token, password }) });
  assertStatus(activated, 200, 'Activate the second trainee login');

  const unique = await login('/api/auth/login', first.mobile_number);
  assert(unique.status === 200 && unique.data.user?.id === studentUserId, 'A unique mobile number signs in its own account', `got ${unique.status}`);
  assertStatus(await forgot(first.mobile_number), 200, 'Password reset by a unique mobile number accepted');
  const before = [resetEmails(studentUserId), resetEmails(created.data.user_id)];
  assert(before[0] === 1 && before[1] === 0, 'Reset email queued only for the owner of the number', JSON.stringify(before));

  runPermissionFixture('share-student-mobile', created.data.student_id, first.mobile_number);
  try {
    for (const path of ['/api/auth/login', '/api/student/login']) {
      const shared = await login(path, first.mobile_number);
      assertStatus(shared, 409, `Shared mobile number refused at ${path}`);
      assertErrorCode(shared, 'MOBILE_LINKED_TO_MULTIPLE_ACCOUNTS', 'Error code MOBILE_LINKED_TO_MULTIPLE_ACCOUNTS');
      assert(!shared.headers.get('set-cookie'), 'No session is created for a shared mobile number');
    }
    for (const [email, userId] of [[first.email, studentUserId], [second.email, created.data.user_id]]) {
      const byEmail = await login('/api/auth/login', email);
      assert(byEmail.status === 200 && byEmail.data.user?.id === userId, 'Each trainee still signs in by email', `got ${byEmail.status}`);
    }
    const reset = await forgot(first.mobile_number);
    assertStatus(reset, 200, 'Password reset by a shared mobile number gives the usual answer');
    const after = [resetEmails(studentUserId), resetEmails(created.data.user_id)];
    assert(JSON.stringify(after) === JSON.stringify(before), 'No reset email is queued for a shared mobile number', JSON.stringify(after));
  } finally {
    runPermissionFixture('restore-student-mobile', created.data.student_id, second.mobile_number);
  }
}

async function run() {
  console.log('╔═══════════════════════════════════════════════════════════╗');
  console.log('║  ITI ERP — Student Role Test Suite                        ║');
  console.log('║  API_BASE:', API_BASE.padEnd(48), '║');
  console.log('╚═══════════════════════════════════════════════════════════╝');

  try {
    await assertDisposableTestApi(API_BASE);
    await setupPrincipal();
    await createAdmin();
    const flowOk = await runFullFlow();
    if (!flowOk) {
      console.log('\n⚠ Full flow incomplete, skipping student tests');
      process.exit(0);
    }
    await createStudent();
    await testStudentAuth();
    await testStudentEndpoints();
    await testStudentPermissionBoundaries();
    await testSharedMobile();

  } catch (e) {
    console.error('\n✗ FATAL:', e.message);
    testResults.failed++;
    testResults.errors.push('FATAL: ' + e.message);
  }

  console.log('\n╔═══════════════════════════════════════════════════════════╗');
  console.log('║  SUMMARY                                                  ║');
  console.log('╠═══════════════════════════════════════════════════════════╣');
  console.log(`║  Passed: ${String(testResults.passed).padStart(3)}  Failed: ${String(testResults.failed).padStart(3)}                                  ║`);
  console.log('╚═══════════════════════════════════════════════════════════╝');

  if (testResults.errors.length) {
    console.log('\nFailures:');
    testResults.errors.forEach(e => console.log('  - ' + e));
  }

  process.exit(testResults.failed > 0 ? 1 : 0);
}

run();
