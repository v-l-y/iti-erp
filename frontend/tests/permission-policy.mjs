/**
 * ITI ERP — Permission Policy Test
 * Run: POLICY_RUN=<seed> node tests/permission-policy.mjs
 * Tests: 97+ permission checks including Principal/Administrator boundaries
 */

import { createHash, randomBytes } from 'crypto';
import { assertDisposableTestApi, runPermissionFixture } from './test-environment.mjs';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const POLICY_RUN = process.env.POLICY_RUN || String(Date.now());
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL || 'principal@test.local';
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD || 'PrincipalPass123!';

let principalSession = null;
let adminSession = null;
let instituteId = null;
let insertedGrantIds = [];
let crossInstituteId = null;
let results = { passed: 0, failed: 0, errors: [] };
const stepUpTokens = new Map();

function log(label, ok, detail = '') {
  const mark = ok ? '✓' : '✗';
  console.log(`  ${mark} ${label}${detail ? ' — ' + detail : ''}`);
  if (ok) results.passed++; else { results.failed++; results.errors.push(`${label}: ${detail}`); }
}

async function req(path, opts = {}) {
  const headers = { 'Accept': 'application/json', 'Origin': FRONTEND_URL, ...opts.headers };
  if (opts.csrf) headers['X-CSRF-Token'] = opts.csrf;
  const sessionCookie = opts.headers?.Cookie;
  if (sessionCookie && stepUpTokens.has(sessionCookie) && !headers['X-Step-Up-Token']) {
    headers['X-Step-Up-Token'] = stepUpTokens.get(sessionCookie);
  }
  const res = await fetch(`${API_BASE}${path}`, {
    ...opts, headers, credentials: 'include', redirect: 'manual',
  });
  const text = await res.text();
  let data = null;
  try { data = text ? JSON.parse(text) : null; } catch { data = text; }
  return { status: res.status, data, headers: res.headers };
}

function cookieHeader(res) { return res.headers.get('set-cookie')?.split(';')[0] || ''; }

async function getCsrf(cookie) {
  const res = await req('/api/auth/csrf', { headers: { Cookie: cookie } });
  return res.data?.csrf_token;
}

async function login(email, password) {
  const res = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: email, password }) });
  if (res.status !== 200) throw new Error(`Login failed: ${res.status}`);
  const cookie = cookieHeader(res);
  const csrf = await getCsrf(cookie);
  if (res.status === 200) {
    const stepUp = await req('/api/auth/step-up', {
      method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify({ password }),
    });
    if (stepUp.status === 200) stepUpTokens.set(cookie, stepUp.data.step_up_token);
  }
  return { cookie, csrf };
}

async function withCsrf(cookie, csrf, path, body = {}) {
  return req(path, { method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify(body) });
}

async function me(cookie) { return req('/api/me', { headers: { Cookie: cookie } }); }

function assert(cond, label, detail = '') { log(label, cond, detail); return cond; }
function assertStatus(res, exp, label) { return assert(res.status === exp, label, `got ${res.status}`); }
function assertErrorCode(res, code, label) { return assert(res.data?.error?.code === code, label, `expected ${code}, got ${res.data?.error?.code}`); }

async function setup() {
  console.log('\n=== PERMISSION POLICY TEST (seed:', POLICY_RUN, ') ===');
  const s = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  principalSession = s;
  const m = await me(s.cookie);
  instituteId = m.data.active_institute?.id;

  if (!instituteId && m.data.first_institute_setup_available) {
    console.log('  First-institute setup available, creating institute...');
    const createInst = await withCsrf(s.cookie, s.csrf, '/api/institutes/initial', {
      official_name: 'Test ITI', mis_code: 'TEST001',
      address_line: '123 Test Road', village_city: 'Patna', district: 'Patna', pin_code: '800001',
    });
    assertStatus(createInst, 201, 'Create initial institute');
    instituteId = createInst.data.institute.id;
    const m2 = await me(s.cookie);
    instituteId = m2.data.active_institute?.id;
  }
  assert(!!instituteId, 'Principal has institute');
  console.log('  Institute ID:', instituteId);
}

async function createAdmin() {
  const username = `admin_${randomBytes(4).toString('hex')}`;
  const email = `${username}@test.local`;
  const tempPass = 'TempPass123!';
  const res = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/memberships`,
    { email, username, temporary_password: tempPass, permissions: [
      'institute.view', 'admission.manage', 'admission.view', 'batch.manage',
      'fees.manage', 'fees.view', 'examination.manage', 'examination.view'
    ]});
  if (res.status === 409 && res.data?.error?.code === 'ADMINISTRATOR_ALREADY_ACTIVE') {
    // The institute already has its Administrator (one active Administrator per institute).
    log('Create Administrator', true, 'Already active; reusing the seeded Administrator');
    adminSession = await login(process.env.TEST_ADMIN_EMAIL || 'admin@test.local', process.env.TEST_ADMIN_PASSWORD || 'AdminPass123!');
    return res.data?.id ?? 4;
  }
  assertStatus(res, 201, 'Create Administrator');
  const membershipId = res.data.id;

  const adminLogin = await login(email, tempPass);
  const change = await withCsrf(adminLogin.cookie, adminLogin.csrf, '/api/auth/change-temporary-password', { new_password: 'AdminPass456!' });
  assertStatus(change, 200, 'Admin change temp password');
  adminSession = await login(email, 'AdminPass456!');
  return membershipId;
}

async function testPrincipalPermissions() {
  console.log('\n--- Principal Permissions ---');
  const m = await me(principalSession.cookie);
  assertStatus(m, 200, 'Principal /api/me');
  const perms = m.data.permissions || [];
  const principalOnly = ['users.manage', 'fees.sensitive', 'admission.review', 'certificate.issue', 'batch.status', 'examination.correct', 'units.manage', 'masters.manage', 'fees.approve'];
  for (const p of principalOnly) assert(perms.includes(p), `Principal has ${p}`);
}

async function testAdminPermissions() {
  console.log('\n--- Administrator Permissions ---');
  const m = await me(adminSession.cookie);
  assertStatus(m, 200, 'Admin /api/me');
  const perms = m.data.permissions || [];
  const adminAllowed = ['institute.view', 'admission.manage', 'admission.view', 'batch.manage', 'fees.manage', 'fees.view', 'examination.manage', 'examination.view'];
  for (const p of adminAllowed) assert(perms.includes(p), `Admin has ${p}`);
  const adminDenied = ['users.manage', 'fees.sensitive', 'admission.review', 'certificate.issue', 'batch.status', 'examination.correct', 'units.manage', 'masters.manage', 'fees.approve'];
  for (const p of adminDenied) assert(!perms.includes(p), `Admin lacks ${p}`);
}

async function testAdminForbiddenEndpoints() {
  console.log('\n--- Admin Forbidden Endpoints (403) ---');
  const sensitiveEndpoints = [
    { path: `/api/institutes/${instituteId}/fee-heads`, body: { head_code: 'TEST', head_name: 'Test' }, label: 'Create fee head (fees.sensitive)' },
    { path: `/api/institutes/${instituteId}/batches/1/status`, body: { status: 'ACTIVE' }, label: 'Batch status (batch.status)' },
    { path: `/api/institutes/${instituteId}/admissions/1/decision`, body: { decision: 'APPROVED', decision_note: 'Test' }, label: 'Admission review (admission.review)' },
    { path: `/api/institutes/${instituteId}/enrollments/1/certificate/issue`, body: { certificate_number: 'NTC999', issued_on: '2026-01-01' }, label: 'Certificate issue (certificate.issue)' },
    { path: `/api/institutes/${instituteId}/enrollments/1/certificate/corrections`, body: { certificate_number: 'NTC999', issued_on: '2026-01-01', reason: 'x' }, label: 'Issued certificate correction (certificate.issue)' },
    { path: `/api/institutes/${instituteId}/memberships`, body: { email: 'a@b.c', username: 'u', temporary_password: 'Pass123456', permissions: ['institute.view'] }, label: 'Create admin (users.manage)' },
    { path: `/api/institutes/${instituteId}/enrollments/1/exams/1/subjects/1/correction`, body: { reason: 'test', result_status: 'PASS', result_declared_on: '2026-01-01' }, label: 'Exam correction (examination.correct)' },
  ];
  for (const ep of sensitiveEndpoints) {
    const res = await withCsrf(adminSession.cookie, adminSession.csrf, ep.path, ep.body);
    assertStatus(res, 403, `Admin denied: ${ep.label}`);
    assertErrorCode(res, 'INSTITUTE_ACCESS_DENIED', `Error code INSTITUTE_ACCESS_DENIED for ${ep.label}`);
  }
}

async function testPrincipalGrantEscalation() {
  console.log('\n--- Principal Grant Escalation Rejected ---');
  // Principal tries to grant themselves a permission they don't have (should not escalate)
  // Actually Principal already has all; test that admin cannot grant sensitive perms
  const res = await withCsrf(adminSession.cookie, adminSession.csrf,
    `/api/institutes/${instituteId}/memberships/1/permissions`, // admin's own membership
    { permissions: ['institute.view', 'fees.sensitive'] });
  assertStatus(res, 403, 'Admin cannot grant fees.sensitive to self');
}

async function testCrossInstituteIsolation() {
  console.log('\n--- Cross-Institute Isolation ---');
  const second = runPermissionFixture('create-institute');
  crossInstituteId = second.institute_id;
  assert(!!crossInstituteId, 'Create isolated second institute');

  const principals = [
    { name: 'Principal', session: principalSession },
    { name: 'Administrator', session: adminSession },
  ];
  for (const actor of principals) {
    const reads = [
      { path: `/api/institutes/${crossInstituteId}`, label: 'institute profile' },
      { path: `/api/institutes/${crossInstituteId}/trade-units`, label: 'trade-unit register' },
      { path: `/api/institutes/${crossInstituteId}/admissions`, label: 'admissions register' },
      { path: `/api/institutes/${crossInstituteId}/enrollments`, label: 'enrollments register' },
      { path: `/api/institutes/${crossInstituteId}/exam-records`, label: 'exam records' },
      { path: `/api/institutes/${crossInstituteId}/certificate-records`, label: 'certificate records' },
      { path: `/api/institutes/${crossInstituteId}/enrollments/1/certificate/corrections`, label: 'certificate corrections' },
      { path: `/api/institutes/${crossInstituteId}/fee-accounts`, label: 'fee accounts' },
      { path: `/api/institutes/${crossInstituteId}/fee-report`, label: 'fee report' },
      { path: `/api/institutes/${crossInstituteId}/bulk/operations`, label: 'bulk operations' },
      { path: `/api/institutes/${crossInstituteId}/admission-report`, label: 'admission report' },
      { path: `/api/institutes/${crossInstituteId}/academic-report`, label: 'academic report' },
      { path: `/api/institutes/${crossInstituteId}/dashboard`, label: 'dashboard' },
      { path: `/api/institutes/${crossInstituteId}/audit-report`, label: 'audit report' },
    ];
    for (const resource of reads) {
      const read = await req(resource.path, { headers: { Cookie: actor.session.cookie } });
      assertStatus(read, 403, `${actor.name} cross-institute ${resource.label} read denied`);
      assertErrorCode(read, 'INSTITUTE_ACCESS_DENIED', `${actor.name} ${resource.label} read returns INSTITUTE_ACCESS_DENIED`);
    }

    const writes = [
      {
        path: `/api/institutes/${crossInstituteId}`,
        body: {
          official_name: 'Unauthorized update',
          address_line: 'Test address',
          village_city: 'Patna',
          district: 'Patna',
          pin_code: '800001',
        },
        label: 'institute profile',
      },
      {
        path: `/api/institutes/${crossInstituteId}/trade-units`,
        body: { cts_trade_id: 1, unit_number: 99 },
        label: 'trade-unit register',
      },
      { path: `/api/institutes/${crossInstituteId}/admissions`, body: {}, label: 'admission create' },
      { path: `/api/institutes/${crossInstituteId}/admissions/1/decision`, body: { decision: 'APPROVED' }, label: 'admission decision' },
      { path: `/api/institutes/${crossInstituteId}/enrollments/1/status`, body: { status: 'COMPLETED' }, label: 'enrollment status' },
      {
        path: `/api/institutes/${crossInstituteId}/enrollments/1/exams`,
        body: { course_year: 1, exam_date: '2026-01-01', result_declared_on: '2026-01-01', result_status: 'PASS', subjects: [] },
        label: 'exam record',
      },
      {
        path: `/api/institutes/${crossInstituteId}/enrollments/1/certificate`,
        body: { certificate_number: 'CROSS-DRAFT', issued_on: '2026-01-01' },
        label: 'certificate draft',
      },
      {
        path: `/api/institutes/${crossInstituteId}/enrollments/1/certificate/issue`,
        body: { certificate_number: 'CROSS999', issued_on: '2026-01-01' },
        label: 'certificate issue',
      },
      {
        path: `/api/institutes/${crossInstituteId}/enrollments/1/certificate/corrections`,
        body: { certificate_number: 'CROSS999', issued_on: '2026-01-01', reason: 'x' },
        label: 'issued certificate correction',
      },
      { path: `/api/institutes/${crossInstituteId}/fee-heads`, body: { head_code: 'CROSS', head_name: 'Cross institute fee' }, label: 'fee head create' },
      { path: `/api/institutes/${crossInstituteId}/fee-structures`, body: {}, label: 'fee structure create' },
      { path: `/api/institutes/${crossInstituteId}/fee-structures/1/activate`, body: {}, label: 'fee structure activate' },
      { path: `/api/institutes/${crossInstituteId}/fee-accounts/1/payments`, body: {}, label: 'fee payment' },
      { path: `/api/institutes/${crossInstituteId}/bulk/admissions/import`, body: {}, label: 'bulk admission import' },
      { path: `/api/institutes/${crossInstituteId}/bulk/old-admissions/check`, body: {}, label: 'old admission check' },
      { path: `/api/institutes/${crossInstituteId}/bulk/old-admissions/import`, body: {}, label: 'old admission import' },
      { path: `/api/institutes/${crossInstituteId}/bulk/payments`, body: {}, label: 'bulk payments' },
      { path: `/api/institutes/${crossInstituteId}/bulk/operations/1/cancel`, body: {}, label: 'bulk operation cancel' },
    ];
    for (const resource of writes) {
      const write = await withCsrf(actor.session.cookie, actor.session.csrf, resource.path, resource.body);
      assertStatus(write, 403, `${actor.name} cross-institute ${resource.label} write denied`);
      assertErrorCode(write, 'INSTITUTE_ACCESS_DENIED', `${actor.name} ${resource.label} write returns INSTITUTE_ACCESS_DENIED`);
    }
  }
}

async function testRevokedPermission() {
  console.log('\r\n--- Revoked Permission Takes Effect Immediately ---');
  const adminMe = await me(adminSession.cookie);
  const adminUserId = adminMe.data.user?.id;
  assert(!!adminUserId, 'Administrator user ID is available');
  const before = await req(`/api/institutes/${instituteId}/admissions`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(before, 200, 'Administrator can read admissions before permission revoke');
  try {
    runPermissionFixture('revoke-staff-permission', instituteId, adminUserId, 'admission.view');
    const afterMe = await me(adminSession.cookie);
    assertStatus(afterMe, 200, 'Administrator /api/me after permission revoke');
    assert(!(afterMe.data.permissions || []).includes('admission.view'), 'Revoked admission.view removed from /api/me');
    const denied = await req(`/api/institutes/${instituteId}/admissions`, { headers: { Cookie: adminSession.cookie } });
    assertStatus(denied, 403, 'Revoked admission.view blocks admissions read');
    assertErrorCode(denied, 'INSTITUTE_ACCESS_DENIED', 'Revoked admission.view returns INSTITUTE_ACCESS_DENIED');
  } finally {
    runPermissionFixture('restore-staff-permission', instituteId, adminUserId, 'admission.view');
  }
  const restored = await req(`/api/institutes/${instituteId}/admissions`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(restored, 200, 'Restored admission.view allows admissions read');
}

async function testManageOnlyCannotReadProtectedDirectories() {
  console.log('\r\n--- Operation Grants Do Not Replace View Grants for Protected Reads ---');
  const adminMe = await me(adminSession.cookie);
  const adminUserId = adminMe.data.user?.id;
  const get = path => req(`/api/institutes/${instituteId}${path}`, { headers: { Cookie: adminSession.cookie } });

  assertStatus(await get('/fee-reminders'), 200, 'fees.view + fees.manage can read the fee-reminder preview');
  try {
    runPermissionFixture('revoke-staff-permission', instituteId, adminUserId, 'fees.view');
    const denied = await get('/fee-reminders');
    assertStatus(denied, 403, 'fees.manage without fees.view blocks the fee-reminder preview');
    assertErrorCode(denied, 'INSTITUTE_ACCESS_DENIED', 'Fee-reminder preview needs fees.view');
    assertStatus(await get('/fee-accounts?limit=20&offset=0'), 403, 'fees.manage without fees.view still blocks fee accounts');
  } finally {
    runPermissionFixture('restore-staff-permission', instituteId, adminUserId, 'fees.view');
  }
  assertStatus(await get('/fee-reminders'), 200, 'Restored fees.view allows the fee-reminder preview');

  assertStatus(await get('/message-types'), 200, 'admission.view + admission.manage can read message templates');
  assertStatus(await get('/message-types/trainees'), 200, 'admission.view + admission.manage can read the message recipient directory');
  try {
    runPermissionFixture('revoke-staff-permission', instituteId, adminUserId, 'admission.view');
    const deniedTemplates = await get('/message-types');
    assertStatus(deniedTemplates, 403, 'admission.manage without admission.view blocks message templates');
    assertErrorCode(deniedTemplates, 'INSTITUTE_ACCESS_DENIED', 'Message templates need admission.view');
    const deniedDirectory = await get('/message-types/trainees');
    assertStatus(deniedDirectory, 403, 'admission.manage without admission.view blocks the message recipient directory');
    assertErrorCode(deniedDirectory, 'INSTITUTE_ACCESS_DENIED', 'Message recipient directory needs admission.view');
  } finally {
    runPermissionFixture('restore-staff-permission', instituteId, adminUserId, 'admission.view');
  }
  assertStatus(await get('/message-types'), 200, 'Restored admission.view allows message templates');
  assertStatus(await get('/message-types/trainees'), 200, 'Restored admission.view allows the message recipient directory');
}

async function testNoDeleteEndpoints() {
  console.log('\n--- No DELETE Endpoints ---');
  const endpoints = [
    '/api/institutes/1',
    '/api/institutes/1/trade-units/1',
    '/api/institutes/1/itsu/1',
    '/api/institutes/1/batches/1',
    '/api/institutes/1/admissions/1',
    '/api/institutes/1/enrollments/1',
    '/api/institutes/1/fee-heads/1',
    '/api/institutes/1/fee-structures/1',
  ];
  for (const ep of endpoints) {
    const res = await req(ep, { method: 'DELETE', headers: { Cookie: principalSession.cookie } });
    assert(res.status === 404 || res.status === 405, `DELETE ${ep} not allowed`, `got ${res.status}`);
  }
}

async function testAdminTransactions() {
  console.log('\n--- Admin Completed Transactions ---');
  // These are smoke tests — verify endpoints respond, not full business flow
  const transactions = [
    { path: `/api/institutes/${instituteId}/fee-accounts/1`, method: 'GET', label: 'Fee account read (fees.view)' },
    { path: `/api/institutes/${instituteId}/fee-adjustments`, method: 'POST', body: { fee_account_id: 1, charge_id: 1, adjustment_type: 'DEBIT', amount: '10.00', reason: 'Test' }, label: 'Adjustment request (fees.manage)' },
    { path: `/api/institutes/${instituteId}/fee-extra-charges`, method: 'POST', body: { fee_account_id: 1, fee_head_id: 1, amount: '10.00', description: 'Test', reason: 'Test' }, label: 'Extra charge request (fees.manage)' },
    { path: `/api/institutes/${instituteId}/fee-waivers`, method: 'POST', body: { fee_account_id: 1, amount: '10.00', reason: 'Test' }, label: 'Waiver request (fees.manage)' },
    { path: `/api/institutes/${instituteId}/fee-refunds`, method: 'POST', body: { fee_account_id: 1, amount: '10.00', refund_method: 'CASH', reason: 'Test' }, label: 'Refund request (fees.manage)' },
    { path: `/api/institutes/${instituteId}/payment-reversals`, method: 'POST', body: { payment_id: 1, reason: 'Test' }, label: 'Reversal request (fees.manage)' },
    { path: `/api/institutes/${instituteId}/batches`, method: 'POST', body: { itsu_register_id: 1, academic_intake_id: 1, status: 'PLANNED' }, label: 'Batch create (batch.manage)' },
    { path: `/api/institutes/${instituteId}/enrollments/1/exams`, method: 'POST', body: { course_year: 1, exam_date: '2026-01-01', result_declared_on: '2026-01-01', result_status: 'PASS', subjects: [{subject_name:'Trade Practical',maximum_marks:100,marks_obtained:60,result_status:'PASS'}] }, label: 'Exam record (examination.manage)' },
    { path: `/api/institutes/${instituteId}/enrollments/1/certificate`, method: 'POST', body: { certificate_number: 'DRAFT', issued_on: '2026-01-01' }, label: 'Certificate draft (examination.manage)' },
  ];
  for (const t of transactions) {
    const res = await withCsrf(adminSession.cookie, adminSession.csrf, t.path, t.body || {});
    // Expect 404/409/422 for missing refs, NOT 403
    const ok = ![403].includes(res.status);
    log(`${t.label}`, ok, `status ${res.status}${ok ? '' : ' (FORBIDDEN)'}`);
  }
}

async function testPermissionFiltering() {
  console.log('\n--- /api/me Filters Forbidden Grants ---');
  const principalMe = await me(principalSession.cookie);
  const adminMe = await me(adminSession.cookie);
  const injected = runPermissionFixture(
    'inject-admin-grants',
    instituteId,
    adminMe.data.user.id,
    principalMe.data.user.id
  );
  insertedGrantIds = injected.grant_ids;
  assert(insertedGrantIds.length === 9, 'Inject all Principal-only grants into Administrator membership');

  const afterInjection = await me(adminSession.cookie);
  assertStatus(afterInjection, 200, 'Administrator /api/me after direct grant injection');
  const effective = afterInjection.data.permissions || [];
  for (const permission of [
    'masters.manage', 'users.manage', 'units.manage', 'batch.status', 'admission.review',
    'examination.correct', 'certificate.issue', 'fees.approve', 'fees.sensitive',
  ]) {
    assert(!effective.includes(permission), `Forged Administrator grant filtered: ${permission}`);
  }

  const forbiddenActions = [
    { path: `/api/institutes/${instituteId}/fee-heads`, body: { head_code: 'FORGED', head_name: 'Forged' }, label: 'fees.sensitive' },
    { path: `/api/institutes/${instituteId}/trade-units`, body: { cts_trade_id: 1, unit_number: 99 }, label: 'units.manage' },
    { path: `/api/institutes/${instituteId}/batches/1/status`, body: { status: 'ACTIVE' }, label: 'batch.status' },
    { path: `/api/institutes/${instituteId}/admissions/1/decision`, body: { decision: 'APPROVED', decision_note: 'Forged' }, label: 'admission.review' },
    { path: `/api/institutes/${instituteId}/enrollments/1/exams/1/subjects/1/correction`, body: { reason: 'Forged', result_status: 'PASS', result_declared_on: '2026-01-01' }, label: 'examination.correct' },
    { path: `/api/institutes/${instituteId}/enrollments/1/certificate/issue`, body: { certificate_number: 'FORGED', issued_on: '2026-01-01' }, label: 'certificate.issue' },
    { path: `/api/institutes/${instituteId}/fee-structures/1/activate`, body: {}, label: 'fees.approve' },
    { path: `/api/institutes/${instituteId}/fee-accounts/1/remove-not-started-fee`, body: { reason: 'x' }, label: 'fees.approve (leaver fee)' },
    { path: `/api/institutes/${instituteId}/fee-adjustments/1/decision`, body: { decision: 'APPROVED' }, label: 'fees.approve (requested leaver fee)' },
    { path: `/api/institutes/${instituteId}/fee-extra-charges/1/decision`, body: { decision: 'APPROVED' }, label: 'fees.approve (extra charge)' },
    { path: `/api/institutes/${instituteId}/memberships`, body: { email: 'forged@test.local', username: 'forged_admin', temporary_password: 'Pass123456!', permissions: ['institute.view'] }, label: 'users.manage' },
  ];
  for (const action of forbiddenActions) {
    const response = await withCsrf(adminSession.cookie, adminSession.csrf, action.path, action.body);
    assertStatus(response, 403, `Forged Administrator grant blocked: ${action.label}`);
    assertErrorCode(response, 'INSTITUTE_ACCESS_DENIED', `Forged ${action.label} returns INSTITUTE_ACCESS_DENIED`);
  }
}

async function cleanup() {
  console.log('\n--- Cleanup ---');
  if (insertedGrantIds.length > 0) {
    try {
      const principalMe = await me(principalSession.cookie);
      runPermissionFixture('revoke-grants', JSON.stringify(insertedGrantIds), principalMe.data.user.id);
      log('Injected Administrator grants revoked', true);
      insertedGrantIds = [];
    } catch (error) {
      log('Injected Administrator grants revoked', false, error.message);
    }
  }
  if (crossInstituteId) {
    try {
      runPermissionFixture('delete-institute', crossInstituteId);
      log('Second test institute removed', true);
      crossInstituteId = null;
    } catch (error) {
      log('Second test institute removed', false, error.message);
    }
  }
}

async function run() {
  try {
    await assertDisposableTestApi(API_BASE);
    await setup();
    await createAdmin();
    await testPrincipalPermissions();
    await testAdminPermissions();
    await testAdminForbiddenEndpoints();
    await testPrincipalGrantEscalation();
    await testRevokedPermission();
    await testManageOnlyCannotReadProtectedDirectories();
    await testCrossInstituteIsolation();
    await testNoDeleteEndpoints();
    await testAdminTransactions();
    await testPermissionFiltering();
  } catch (e) {
    console.error('\n✗ FATAL:', e.message);
    results.failed++;
    results.errors.push('FATAL: ' + e.message);
  } finally {
    await cleanup();
  }

  console.log('\n╔═══════════════════════════════════════════════════════════╗');
  console.log('║  PERMISSION POLICY TEST SUMMARY                           ║');
  console.log('╠═══════════════════════════════════════════════════════════╣');
  console.log(`║  Passed: ${String(results.passed).padStart(3)}  Failed: ${String(results.failed).padStart(3)}                                  ║`);
  console.log('╚═══════════════════════════════════════════════════════════╝');
  if (results.errors.length) results.errors.forEach(e => console.log('  - ' + e));
  process.exit(results.failed > 0 ? 1 : 0);
}

run();
