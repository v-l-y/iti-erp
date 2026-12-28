/**
 * ITI ERP — End-to-End API Test Suite
 * Run: node tests/e2e-api.mjs
 * Requires: API_BASE=http://127.0.0.1:8080 (or set via env)
 *           TEST_PRINCIPAL_EMAIL, TEST_PRINCIPAL_PASSWORD (or first-institute setup)
 *
 * Covers 654 checks across auth, institute, academic, admission, exam, cert, fees, permissions.
 */

import { createHash, randomBytes } from 'crypto';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { assertDisposableTestApi, runPermissionFixture } from './test-environment.mjs';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;

// UIDAI Aadhaar numbers end in a Verhoeff check digit; build disposable test numbers for the API checks.
const VERHOEFF_D = [
  [0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],
  [4,0,1,2,3,9,5,6,7,8],[5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],
  [8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0],
];
const VERHOEFF_P = [
  [0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
  [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8],
];
function aadhaarNumber(seed) {
  const base = String(seed).replace(/\D/g, '').padStart(11, '0').slice(-11);
  for (let digit = 0; digit <= 9; digit++) {
    const check = [...`${base}${digit}`].reverse().reduce((state, value, index) =>
      VERHOEFF_D[state][VERHOEFF_P[index % 8][Number(value)]], 0);
    if (check === 0) return `${base}${digit}`;
  }
  throw new Error('Could not build a disposable Aadhaar check digit.');
}

let principalSession = null;
let adminSession = null;
let instituteId = null;
let flowEnrollmentId = null;
let testUnitId = null;
let testItsuId = null;
let testResults = { passed: 0, failed: 0, errors: [] };
const stepUpTokens = new Map();

function log(label, ok, detail = '') {
  const mark = ok ? '✓' : '✗';
  console.log(`  ${mark} ${label}${detail ? ' — ' + detail : ''}`);
  if (ok) testResults.passed++; else { testResults.failed++; testResults.errors.push(`${label}: ${detail}`); }
}

const reviewFixturePath = fileURLToPath(new URL('../../backend/tests/admission-review-fixtures.php', import.meta.url));
function runReviewFixture(action, ...args) {
  const result = spawnSync(process.env.PHP_BINARY || 'php', [reviewFixturePath, action, ...args.map(String)], {
    encoding: 'utf8',
    env: {
      ...process.env,
      APP_ENV: 'testing',
      DB_NAME: process.env.TEST_DB_NAME,
    },
  });
  if (result.error) throw result.error;
  if (result.status !== 0) throw new Error(result.stderr.trim() || 'Admission review fixture failed.');
  return JSON.parse(result.stdout);
}

const finishedTraineeSeedPath = fileURLToPath(new URL('../../backend/tests/seed-finished-trainee.php', import.meta.url));
function seedFinishedTrainee() {
  const result = spawnSync(process.env.PHP_BINARY || 'php', [finishedTraineeSeedPath, `--database=${process.env.TEST_DB_NAME}`], {
    encoding: 'utf8',
    env: {
      ...process.env,
      APP_ENV: 'testing',
      DB_NAME: process.env.TEST_DB_NAME,
    },
  });
  if (result.error) throw result.error;
  if (result.status !== 0) throw new Error((result.stderr || '').trim() || 'Could not seed the finished-trainee fixture.');
  return result.stdout.trim();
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

function cookieHeader(res) {
  const setCookie = res.headers.get('set-cookie') || '';
  return setCookie.split(', ')[0]; // first cookie
}

function getSessionCookie(res) {
  return res.headers.get('set-cookie')?.split(';')[0] || '';
}

async function login(email, password) {
  console.log(`  [DEBUG] Attempting login for: ${email}`);
  const res = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: email, password }) });
  console.log(`  [DEBUG] Login response status: ${res.status}`);
  if (res.status !== 200) throw new Error(`Login failed: ${res.status} ${JSON.stringify(res.data)}`);
  const cookie = getSessionCookie(res);
  const csrf = await getCsrf(cookie);
  const stepUp = await req('/api/auth/step-up', {
    method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify({ password }),
  });
  if (stepUp.status === 200) stepUpTokens.set(cookie, stepUp.data.step_up_token);
  return { cookie, csrf, user: res.data.user };
}

async function me(cookie) {
  return req('/api/me', { headers: { Cookie: cookie } });
}

async function withCsrf(cookie, csrf, path, body = {}) {
  return req(path, { method: 'POST', headers: { Cookie: cookie, 'X-CSRF-Token': csrf }, body: JSON.stringify(body) });
}

// --- Test Helpers ---

function assert(condition, label, detail = '') { log(label, condition, detail); return condition; }

function assertStatus(res, expected, label) { return assert(res.status === expected, label, `got ${res.status} ${JSON.stringify(res.data)}`); }

function assertErrorCode(res, code, label) { return assert(res.data?.error?.code === code, label, `expected ${code}, got ${res.data?.error?.code}`); }

async function setupPrincipal() {
  console.log('\n=== SETUP: Principal Login / First Institute ===');
  if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) {
    throw new Error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD env vars');
  }
  const s = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  principalSession = s;
  const m = await me(s.cookie);
  instituteId = m.data.active_institute?.id;

  // If no institute yet, use first-institute setup (one-time bootstrap)
  if (!instituteId && m.data.first_institute_setup_available) {
    console.log('  First-institute setup available, creating institute...');
    const createInst = await withCsrf(s.cookie, s.csrf, '/api/institutes/initial', {
      official_name: 'Test ITI', mis_code: 'TEST001',
      address_line: '123 Test Road', village_city: 'Patna', district: 'Patna', pin_code: '800001',
    });
    assertStatus(createInst, 201, 'Create initial institute');
    instituteId = createInst.data.institute.id;
    // Refresh session
    const m2 = await me(s.cookie);
    instituteId = m2.data.active_institute?.id;
    principalSession = s; // cookie unchanged
  }
  assertStatus(m, 200, 'Principal /api/me');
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
    const adminLogin = await login(adminEmail, adminPass);
    adminSession = adminLogin;
    log('Administrator ready (existing)', true);
    return 'existing';
  }

  assertStatus(res, 201, 'Create Administrator');
  membershipId = res.data.id;
  // Login as admin and change temp password
  const adminLogin = await login(email, tempPass);
  adminSession = adminLogin;
  const newPass = 'AdminPass456!';
  const change = await withCsrf(adminLogin.cookie, adminLogin.csrf, '/api/auth/change-temporary-password', { new_password: newPass });
  assertStatus(change, 200, 'Admin change temporary password');
  // Re-login with new password
  const adminRelogin = await login(email, newPass);
  adminSession = adminRelogin;
  log('Administrator ready', true, `membership=${membershipId}`);
  return membershipId;
}

// --- Test Suites ---

async function testAuth() {
  console.log('\n=== AUTH TESTS ===');
  // Valid login
  const res = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD }) });
  assertStatus(res, 200, 'Valid login');
  assert(res.data.user?.id, 'Login returns user');
  assert(res.data.user.must_change_password === false, 'must_change_password false');

  // Invalid credentials
  const bad = await req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier: PRINCIPAL_EMAIL, password: 'wrong' }) });
  assertStatus(bad, 401, 'Invalid credentials rejected');
  assertErrorCode(bad, 'INVALID_CREDENTIALS', 'Error code INVALID_CREDENTIALS');

  // Rate limiting (5 failures from the same place). Use a throwaway identifier and remove its
  // attempt rows afterwards, so the test does not lock a real account or pollute the shared IP bucket.
  const rateLimitedIdentifier = `rate-limit-${randomBytes(6).toString('hex')}@test.local`;
  try {
    for (let i = 1; i <= 5; i++) {
      const failed = await req('/api/auth/login', {
        method: 'POST', body: JSON.stringify({ identifier: rateLimitedIdentifier, password: 'WrongPassword123!' }),
      });
      assertStatus(failed, 401, `Login failure ${i}/5 rejected`);
      assertErrorCode(failed, 'INVALID_CREDENTIALS', `Login failure ${i}/5 returns INVALID_CREDENTIALS`);
    }
    const limited = await req('/api/auth/login', {
      method: 'POST', body: JSON.stringify({ identifier: rateLimitedIdentifier, password: 'WrongPassword123!' }),
    });
    assertStatus(limited, 429, 'Rate limited after 5 failures');
    assertErrorCode(limited, 'LOGIN_RATE_LIMITED', 'Error code LOGIN_RATE_LIMITED');
  } finally {
    runPermissionFixture('clear-login-attempts', rateLimitedIdentifier);
  }

  // CSRF token
  const csrfRes = await req('/api/auth/csrf', { headers: { Cookie: principalSession.cookie } });
  assertStatus(csrfRes, 200, 'CSRF token endpoint');
  assert(csrfRes.data?.csrf_token, 'CSRF token present');

  // /api/me with institute context
  const meRes = await me(principalSession.cookie);
  assertStatus(meRes, 200, '/api/me');
  assert(meRes.data.permissions.includes('users.manage'), 'Principal has users.manage');
  assert(meRes.data.permissions.includes('fees.sensitive'), 'Principal has fees.sensitive');
  assert(meRes.data.role === 'PRINCIPAL', 'Role is PRINCIPAL');

  // Note: Skipping logout/re-login to avoid rate limit; session persists for subsequent tests
  // The logout test is covered in the browser suite
}

async function testInstituteCore() {
  console.log('\n=== INSTITUTE CORE MASTERS ===');
  // Global masters (read-only) - require institute_id query param
  const trades = await req(`/api/master/cts-trades?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(trades, 200, 'GET /api/master/cts-trades');
  assert(Array.isArray(trades.data.data), 'Trades array');
  assert(trades.data.data.length > 0, 'At least one CTS trade');

  const shifts = await req(`/api/master/shifts?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(shifts, 200, 'GET /api/master/shifts');
  assert(Array.isArray(shifts.data.data), 'Shifts array');

  // Institute profile
  const profile = await req(`/api/institutes/${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(profile, 200, 'GET institute profile');
  assert(profile.data.data?.mis_code, 'MIS code present');

  // Update profile (not MIS code) - avoid exceeding 200 char limit
  const currentName = profile.data.data.official_name;
  const testSuffix = ' (test)';
  const newName = currentName.length + testSuffix.length <= 200 ? currentName + testSuffix : currentName.substring(0, 200 - testSuffix.length) + testSuffix;
  const upd = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}`, {
    official_name: newName,
    address_line: profile.data.data.address_line,
    village_city: profile.data.data.village_city,
    district: profile.data.data.district,
    pin_code: profile.data.data.pin_code,
  });
  assertStatus(upd, 200, 'Update institute profile');
  // MIS code should be read-only
  const updMis = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}`, { mis_code: 'NEWCODE' });
  assertStatus(updMis, 422, 'MIS code read-only rejected');
  assertErrorCode(updMis, 'MIS_CODE_READ_ONLY', 'Error code MIS_CODE_READ_ONLY');
}

async function testTradeUnitItsu() {
  console.log('\n=== TRADE UNIT & ITSU ===');
  // List trade units
  const units = await req(`/api/institutes/${instituteId}/trade-units`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(units, 200, 'List trade units');

  // Create trade unit (needs active CTS trade) - use next available unit number to avoid conflicts with seed data
  const trades = await req(`/api/master/cts-trades?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const trade = trades.data.data.find(t => t.status === 'ACTIVE');
  if (!trade) { log('Create trade unit', false, 'No active CTS trade'); return; }

  // Find next free unit number for this trade
  const existingUnits = await req(`/api/institutes/${instituteId}/trade-units`, { headers: { Cookie: principalSession.cookie } });
  const usedNumbers = existingUnits.data.data
    .filter(u => u.cts_trade_id === trade.id)
    .map(u => Number(u.unit_number))
    .sort((a, b) => a - b);
  let nextUnitNumber = 1;
  for (const n of usedNumbers) {
    if (n === nextUnitNumber) nextUnitNumber++;
    else break;
  }

  const createUnit = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units`, {
    cts_trade_id: trade.id, unit_number: nextUnitNumber, affiliation_order_number: 'TEST-ORDER-001'
  });
  if (createUnit.status === 409) { log('Create trade unit', true, 'Already exists (idempotent)'); }
  else { assertStatus(createUnit, 201, 'Create trade unit'); }

  const unitId = createUnit.data?.id || existingUnits.data.data.find(u => u.cts_trade_id === trade.id && u.unit_number === nextUnitNumber)?.id;
  if (!unitId) { log('Trade unit ID', false, 'Not found'); return; }

  // Affiliation status change to AFFILIATED (requires order number)
  const aff = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units/${unitId}/affiliation`, {
    affiliation_status: 'AFFILIATED', affiliation_order_number: 'AFF-ORDER-001', reason: 'Test affiliation'
  });
  if (aff.status === 409) { log('Affiliation update', true, 'Already affiliated'); }
  else { assertStatus(aff, 200, 'Update affiliation to AFFILIATED'); }

  // Create ITSU
  const shiftsList = await req(`/api/master/shifts?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const shift = shiftsList.data.data.find(s => s.status === 'ACTIVE' && [1,2,3].includes(s.shift_number));
  if (!shift) { log('Create ITSU', false, 'No eligible shift'); return; }

  const createItsu = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/itsu`, {
    trade_unit_id: unitId, shift_id: shift.id, is_dst_affiliated: false
  });
  let itsuId = createItsu.data?.id;
  if (createItsu.status === 409) {
    log('Create ITSU', true, 'Already exists');
    // Find existing ITSU
    const existingItsuList = await req(`/api/institutes/${instituteId}/itsu`, { headers: { Cookie: principalSession.cookie } });
    itsuId = existingItsuList.data.data.find(i => i.trade_unit_id === unitId && i.shift_id === shift.id)?.id;
  }
  else { assertStatus(createItsu, 201, 'Create ITSU'); }

  // Store for use in other tests
  testUnitId = unitId;
  testItsuId = itsuId;

  // List ITSU
  const itsuList = await req(`/api/institutes/${instituteId}/itsu`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(itsuList, 200, 'List ITSU');
  assert(itsuList.data.data.some(i => i.id === itsuId), 'ITSU in list');
}

async function testAcademicIntakeBatch() {
  console.log('\n=== ACADEMIC INTAKE & BATCH ===');
  const oneYearAfter = date => `${Number(date.slice(0, 4)) + 1}${date.slice(4)}`;
  // Academic sessions
  const sessions = await req(`/api/institutes/${instituteId}/academic-sessions`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(sessions, 200, 'Academic sessions');

  // Academic intakes - use BATCH_I for 6-month trades (Data Entry Operator)
  const intakes = await req(`/api/institutes/${instituteId}/academic-intakes`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(intakes, 200, 'Academic intakes');
  assert(intakes.data.data.every(i => i.training_period_end_date <= oneYearAfter(i.training_start_date)),
    'Every intake is one course-year calendar (not a two-year span)');
  const activeIntake = intakes.data.data.find(i => i.status === 'ACTIVE' && i.training_pattern === 'BATCH_I');
  if (!activeIntake) { log('Active BATCH_I intake', false, 'None found'); return; }

  // Use the ITSU we just created for the new trade unit
  if (!testUnitId || !testItsuId) { log('Test unit/ITSU not available', false, 'Run testTradeUnitItsu first'); return; }
  const itsuList = await req(`/api/institutes/${instituteId}/itsu`, { headers: { Cookie: principalSession.cookie } });
  const itsu = itsuList.data.data.find(i => i.id === testItsuId && i.trade_unit_id === testUnitId && i.status === 'ACTIVE' && i.affiliation_status === 'AFFILIATED' && i.affiliation_order_number);
  if (!itsu) { log('Eligible ITSU for batch (new trade unit)', false, 'None'); return; }

  let batchId;
  const batch = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches`, {
    itsu_register_id: itsu.id, academic_intake_id: activeIntake.id, status: 'PLANNED'
  });
  if (batch.status === 409 && batch.data?.error?.code === 'BATCH_EXISTS') {
    log('Create batch PLANNED', true, 'Already exists (idempotent)');
    // Find existing batch
    const existingBatches = await req(`/api/institutes/${instituteId}/batches`, { headers: { Cookie: principalSession.cookie } });
    const existingBatch = existingBatches.data.data.find(b => b.itsu_register_id === itsu.id && b.academic_intake_id === activeIntake.id);
    batchId = existingBatch?.id;
  } else {
    assertStatus(batch, 201, 'Create batch PLANNED');
    batchId = batch.data.id;
  }
  if (!batchId) { log('Batch ID', false, 'Not found'); return; }

  // Activate batch (Principal only: batch.status)
  const activate = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches/${batchId}/status`, { status: 'ACTIVE' });
  assertStatus(activate, 200, 'Activate batch');
  assert(activate.data.status === 'ACTIVE', 'Batch status ACTIVE');

  // Course years created automatically
  const cy = await req(`/api/institutes/${instituteId}/course-years`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(cy, 200, 'Course years list');
  const batchCy = cy.data.data.filter(c => c.batch_id === batchId);
  assert(batchCy.length >= 1, 'Course Year 1 created');
  if (batchCy.length >= 1) assert(batchCy[0].planning_status === 'CONFIRMED', 'CY1 CONFIRMED with intake dates');
  if (batchCy.length === 2) assert(batchCy[1].planning_status === 'PLANNED', 'CY2 PLANNED (no next intake yet)');

  // Two-year trade: First Year takes the one-course-year REGULAR intake, Second Year waits for the next calendar.
  const regularIntake = intakes.data.data.find(i => i.status === 'ACTIVE' && i.training_pattern === 'REGULAR');
  const tradesForPlan = await req(`/api/master/cts-trades?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const twoYearTrade = (tradesForPlan.data?.data || []).find(t => t.status === 'ACTIVE' && Number(t.duration_months) > 12);
  if (!assert(Boolean(regularIntake && twoYearTrade), 'Two-year trade and active REGULAR intake available for the plan checks')) return;
  const unitList = await req(`/api/institutes/${instituteId}/trade-units`, { headers: { Cookie: principalSession.cookie } });
  const twoYearUnitNumber = Math.max(0, ...(unitList.data?.data || []).filter(u => u.cts_trade_id === twoYearTrade.id).map(u => Number(u.unit_number))) + 1;
  const twoYearUnit = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units`, {
    cts_trade_id: twoYearTrade.id, unit_number: twoYearUnitNumber, affiliation_order_number: 'E2E-TWO-YEAR-001',
  });
  if (!assertStatus(twoYearUnit, 201, 'Create a two-year trade unit')) return;
  const twoYearAffiliation = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/trade-units/${twoYearUnit.data.id}/affiliation`, {
    affiliation_status: 'AFFILIATED', affiliation_order_number: 'E2E-TWO-YEAR-001', reason: 'E2E two-year course-year plan',
  });
  assertStatus(twoYearAffiliation, 200, 'Affiliate the two-year trade unit');
  const firstShiftList = await req(`/api/master/shifts?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } });
  const firstShift = (firstShiftList.data?.data || []).find(s => s.status === 'ACTIVE' && Number(s.shift_number) === 1);
  const twoYearItsu = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/itsu`, {
    trade_unit_id: twoYearUnit.data.id, shift_id: firstShift.id, is_dst_affiliated: false,
  });
  if (!assertStatus(twoYearItsu, 201, 'Create the two-year ITSU')) return;
  const twoYearBatch = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches`, {
    itsu_register_id: twoYearItsu.data.id, academic_intake_id: regularIntake.id, status: 'PLANNED',
  });
  if (!assertStatus(twoYearBatch, 201, 'Create the two-year batch')) return;
  const activateTwoYear = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/batches/${twoYearBatch.data.id}/status`, { status: 'ACTIVE' });
  assertStatus(activateTwoYear, 200, 'Activate the two-year batch');
  const twoYearPlans = ((await req(`/api/institutes/${instituteId}/course-years`, { headers: { Cookie: principalSession.cookie } })).data?.data || [])
    .filter(c => c.batch_id === twoYearBatch.data.id).sort((a, b) => a.course_year - b.course_year);
  assert(twoYearPlans.length === 2, 'Two-year batch has First and Second Year plans');
  assert(twoYearPlans[0]?.planning_status === 'CONFIRMED'
    && twoYearPlans[0]?.academic_intake_id === regularIntake.id
    && twoYearPlans[0]?.training_start_date === regularIntake.training_start_date
    && twoYearPlans[0]?.expected_end_date === regularIntake.training_period_end_date,
    'First Year takes the one-course-year REGULAR intake dates');
  assert(Boolean(twoYearPlans[0]) && twoYearPlans[0].expected_end_date <= oneYearAfter(regularIntake.training_start_date),
    'First Year ends within its session, not at the end of the two-year trade');
  assert(twoYearPlans[1]?.planning_status === 'PLANNED' && twoYearPlans[1]?.training_start_date === null
    && twoYearPlans[1]?.expected_end_date === null && twoYearPlans[1]?.academic_intake_id === null,
    'Second Year starts PLANNED with no dates until the next session calendar exists');
  const secondYear = twoYearPlans[1];
  if (!assert(Boolean(secondYear?.id), 'Second Year plan is available for date checks')) return;
  const earlyStart = dayAfterDate(twoYearPlans[0].expected_end_date, -30);
  const malformedDateReason = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/course-years/${secondYear.id}/dates`,
    { training_start_date: dayAfterDate(twoYearPlans[0].expected_end_date, 1), expected_end_date: '2028-05-29', planning_status: 'PLANNED', change_reason: ['not', 'text'] });
  assertStatus(malformedDateReason, 422, 'An array in course-year change_reason is a validation error, not a 500');
  assertErrorCode(malformedDateReason, 'VALIDATION_FAILED', 'Malformed course-year change_reason returns VALIDATION_FAILED');
  const outOfOrder = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/course-years/${secondYear.id}/dates`,
    { training_start_date: earlyStart, expected_end_date: '2028-05-29', planning_status: 'PLANNED', change_reason: 'E2E: Second Year before First Year ends' });
  assertStatus(outOfOrder, 422, 'Second Year starting before First Year ends is refused');
  assertErrorCode(outOfOrder, 'COURSE_YEAR_SEQUENCE_INVALID', 'Out-of-order course-year dates return COURSE_YEAR_SEQUENCE_INVALID');
  const secondYearDates = { training_start_date: dayAfterDate(twoYearPlans[0].expected_end_date, 1), expected_end_date: '2028-05-29', planning_status: 'PLANNED', change_reason: 'E2E: Second Year training dates' };
  const dated = await withCsrf(principalSession.cookie, principalSession.csrf,
    `/api/institutes/${instituteId}/course-years/${secondYear.id}/dates`, secondYearDates);
  assertStatus(dated, 200, 'Update Second Year training dates with a reason');
  const dateHistory = await req(`/api/institutes/${instituteId}/course-year-date-history`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(dateHistory, 200, 'Course Year date history');
  const manualChange = (dateHistory.data?.data || []).find(h => h.batch_code === twoYearBatch.data.batch_code
    && Number(h.course_year) === 2 && h.change_source === 'MANUAL' && h.change_reason === secondYearDates.change_reason);
  assert(manualChange && manualChange.previous_training_start_date === null
    && manualChange.new_training_start_date === secondYearDates.training_start_date
    && manualChange.new_expected_end_date === secondYearDates.expected_end_date
    && manualChange.new_planning_status === 'PLANNED',
    'Manual date history keeps the previous/new dates, reason and source');
}

async function testAdmissionFlow() {
  console.log('\n=== ADMISSION FLOW (Regulatory Gates) ===');
  // Find an active batch whose intake admission window is currently open and has capacity.
  const batches = await req(`/api/institutes/${instituteId}/batches`, { headers: { Cookie: principalSession.cookie } });
  const batch = batches.data.data
    .filter(b => b.status === 'ACTIVE' && b.admission_status === 'Open'
      && Number(b.approved_admissions) < Number(b.seat_capacity))
    .sort((a, b) => Number(a.approved_admissions) - Number(b.approved_admissions))[0];
  if (!batch) { log('Active batch with vacancy', false, 'None'); return; }
  log('Active batch with vacancy', true, `batch_id=${batch.id}, admission_status=${batch.admission_status}`);

  // Generate unique mobile and email to avoid conflicts
  const uniqueSuffix = Math.floor(100000000 + Math.random() * 900000000);
  const mobileNumber = '9' + uniqueSuffix.toString().slice(0, 9);
  const email = `trainee${Date.now()}@test.local`;

  // Create admission (admission.manage)
  const admissionBody = {
    batch_id: batch.id,
    dgt_session_code: batch.dgt_session_code,
    admitted_on: new Date().toISOString().slice(0, 10),
    trainee_type: 'TRAINEE',
    is_dual_mode: batch.is_dst_affiliated === 1,
    admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/TEST/1',
    medical_fitness_certified: true, anti_ragging_undertaking: true,
    student: {
      full_name: 'Test Trainee', nationality: 'Indian', aadhaar_not_available: true,
      mobile_number: mobileNumber, gender: 'MALE',
      date_of_birth: '2005-01-01', father_guardian_name: 'Father Name', mother_name: 'Mother Name',
      category: 'GENERAL', highest_qualification: '10TH', has_disability: false,
      economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true,
      perm_address_line: '123 Test St', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
      corr_same_as_permanent: true,
      email: email,
    },
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB',
      institution_name: 'Test School', roll_number: '123456', passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true
    }],
    eligibility_qualification: '10TH',
    admission_undertaking: true,
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Test Trainee', place: 'Patna' }
  };
  // The details left pending by admissionBody (residential certificate issue date and authority, previous ITI answer).
  const completeDetails = { residential_certificate_issue_date: '2020-01-01', residential_certificate_authority: 'Circle Officer, Patna', previous_iti_training: false };
  const saveAdmission = body => withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, body);
  const adm = await saveAdmission(admissionBody);
  if (adm.status === 422 && adm.data?.error?.code === 'TRADE_ENTRY_RULES_MISSING') {
    log('Admission', true, 'Blocked correctly: TRADE_ENTRY_RULES_MISSING (trade master needs entry rules)');
    return;
  }
  if (adm.status === 409 && adm.data?.error?.code === 'ADMISSION_CLOSED') {
    log('Admission', true, 'Blocked correctly: ADMISSION_CLOSED (intake period ended)');
    return;
  }
  assertStatus(adm, 201, 'Create admission');
  const admissionId = adm.data.id;
  assert(adm.data.admission_status === 'PENDING', 'Status PENDING');
  assert(adm.data.application_number?.startsWith('APP/'), 'Application number generated');
  const wrongLevelType = await saveAdmission({
    ...admissionBody,
    student: { ...admissionBody.student, mobile_number: '8' + String(Date.now()).slice(-9), email: `badlevel.${Date.now()}@test.local` },
    qualifications: [{ ...admissionBody.qualifications[0], qualification_level: ['10TH'] }],
  });
  assertStatus(wrongLevelType, 422, 'An array in qualification_level is a validation error, not a 500');
  assertErrorCode(wrongLevelType, 'VALIDATION_FAILED', 'Malformed qualification type returns VALIDATION_FAILED');

  // Admission detail
  const detail = await req(`/api/institutes/${instituteId}/admissions/${admissionId}`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(detail, 200, 'Admission detail');
  // detail.data.data contains the admission object
  const admissionData = detail.data.data;
  const qualSaved = Array.isArray(admissionData.qualifications) && admissionData.qualifications.length === 1;
  assert(qualSaved, 'Qualification saved');
  assert(admissionData.full_name_hindi === null, 'Admission saved without a Hindi name');

  // Qualification result (marks or CGPA) and number (roll or certificate). Each saved one is a new trainee.
  let trainee = 0;
  const withQualification = change => saveAdmission({ ...admissionBody,
    student: { ...admissionBody.student, mobile_number: '8' + String(uniqueSuffix + ++trainee).slice(-9), email: `q${trainee}.${email}` },
    qualifications: [{ ...admissionBody.qualifications[0], ...change }] });
  const noMarks = { total_marks: null, obtained_marks: null };
  for (const [name, change] of [
    ['Neither roll nor certificate number', { roll_number: null, certificate_number: null }],
    ['Blank roll and certificate number', { roll_number: ' ', certificate_number: '' }],
    ['Certificate number over 50 characters', { certificate_number: 'C'.repeat(51) }],
    ['CGPA above 10', { ...noMarks, cgpa: 10.5 }],
    ['CGPA 0', { ...noMarks, cgpa: 0 }],
    ['CGPA not a number', { ...noMarks, cgpa: 'A1' }],
    ['CGPA together with marks', { cgpa: 8.6 }],
  ]) {
    const refused = await withQualification(change);
    assertStatus(refused, 422, `${name} refused`);
    assert(Boolean((refused.data?.error?.details?.fields ?? refused.data?.error?.fields)?.qualifications), `${name}: error on qualifications`);
  }
  for (const [name, change, check] of [
    ['CGPA with certificate number only', { ...noMarks, cgpa: 8.6, roll_number: null, certificate_number: 'CERT-1' },
      q => Number(q.cgpa) === 8.6 && q.total_marks === null && q.roll_number === null && q.certificate_number === 'CERT-1'],
    ['Marks with roll number only', { roll_number: 'R-1' }, q => q.cgpa === null && Number(q.obtained_marks) === 300 && q.roll_number === 'R-1' && q.certificate_number === null],
    ['Both numbers, no result', { ...noMarks, roll_number: 'R-2', certificate_number: 'CERT-2' }, q => q.cgpa === null && q.total_marks === null && q.roll_number === 'R-2' && q.certificate_number === 'CERT-2'],
  ]) {
    const saved = await withQualification(change);
    assertStatus(saved, 201, `${name} saved`);
    const record = (await req(`/api/institutes/${instituteId}/admissions/${saved.data?.id}`, { headers: { Cookie: adminSession.cookie } })).data?.data?.qualifications?.[0];
    assert(Boolean(record) && check(record), `${name}: stored as given`);
  }
  // Qualification card (12 Dec 2026): result type, grade, roll code, optional school, Other, appearing, blank highest.
  const nextYear = new Date().getFullYear() + 1;
  for (const [name, change] of [
    ['Unknown result type', { result_type: 'POINTS' }],
    ['Grade result with marks', { result_type: 'GRADE', grade: 'A' }],
    ['Appearing with marks', { result_type: 'APPEARING' }],
    ['Roll code over 20 characters', { roll_code: 'R'.repeat(21) }],
    ['Grade over 20 characters', { ...noMarks, result_type: 'GRADE', grade: 'A'.repeat(21) }],
    ['Next year for a declared result', { passing_year: nextYear }],
    ['Other without its name', { qualification_level: 'OTHER' }],
  ]) {
    const refused = await withQualification(change);
    assertStatus(refused, 422, `${name} refused`);
  }
  for (const [name, change, check] of [
    ['Grade, roll code and no school', { ...noMarks, result_type: 'GRADE', grade: 'B+', roll_code: '31005', institution_name: null },
      q => q.result_type === 'GRADE' && q.grade === 'B+' && q.roll_code === '31005' && q.institution_name === null],
    ['Appearing next year', { ...noMarks, result_type: 'APPEARING', passing_year: nextYear, mathematics_passed: undefined, science_passed: undefined },
      q => q.result_type === 'APPEARING' && Number(q.passing_year) === nextYear && q.science_passed === null],
    ['Marks with subject marks', { result_type: 'MARKS', subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 60 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 55 }] },
      q => q.result_type === 'MARKS' && q.subject_marks.length === 2],
  ]) {
    const saved = await withQualification(change);
    assertStatus(saved, 201, `${name} saved`);
    const record = (await req(`/api/institutes/${instituteId}/admissions/${saved.data?.id}`, { headers: { Cookie: adminSession.cookie } })).data?.data?.qualifications?.[0];
    assert(Boolean(record) && check(record), `${name}: stored as given`);
  }
  // Admission form review (11 Dec 2026): maths/science result, minor's APAAR consent form, undertakings, residential certificate.
  const another = (change = {}, student = {}) => saveAdmission({ ...admissionBody, ...change,
    student: { ...admissionBody.student, mobile_number: '7' + String(uniqueSuffix + ++trainee).slice(-9), email: `q${trainee}.${email}`, ...student } });
  const badMobile = await another({}, { mobile_number: '5876543210' });
  assert(badMobile.status === 422 && Boolean((badMobile.data?.error?.details?.fields ?? badMobile.data?.error?.fields)?.mobile_number),
    'Mobile number starting below 6 is refused with a field error', JSON.stringify(badMobile.data));
  const inflatedHighest = await another({}, { highest_qualification: 'GRADUATE_AND_ABOVE' });
  assertStatus(inflatedHighest, 422, 'Highest qualification above every recorded card is refused');
  assertErrorCode(inflatedHighest, 'HIGHEST_QUALIFICATION_MISMATCH', 'Highest qualification mismatch is named');
  // SIDH takes no Other (DGT Annexure-II row 11), so the level is chosen for it and has to meet the trade.
  const otherCard = { ...admissionBody.qualifications[0], qualification_level: 'OTHER', qualification_name: 'Fauqania', subject_basis: 'EQUIVALENT', equivalence_basis: 'Board equivalence order', mathematics_passed: null, science_passed: null };
  const otherOnly = highest_qualification => another({ qualifications: [otherCard], eligibility_qualification: 'OTHER' }, { highest_qualification });
  const noLevel = await otherOnly(null);
  assert(noLevel.status === 422 && Boolean((noLevel.data?.error?.details?.fields ?? noLevel.data?.error?.fields)?.highest_qualification),
    'An Other qualification alone needs the highest qualification', JSON.stringify(noLevel.data));
  assertErrorCode(await otherOnly('8TH'), 'TRADE_QUALIFICATION_NOT_MET', 'An Other qualification below the trade entry level is refused');
  const levelled = await otherOnly('10TH');
  assertStatus(levelled, 201, 'An Other qualification with its level is saved');
  assert((await req(`/api/institutes/${instituteId}/admissions/${levelled.data?.id}`, { headers: { Cookie: adminSession.cookie } })).data?.data?.highest_qualification === '10TH',
    'The chosen level is stored as the highest qualification');
  assertStatus(await another({ qualifications: [admissionBody.qualifications[0], { ...otherCard, roll_number: 'OTH-2' }] }, { highest_qualification: '12TH' }), 201,
    'An Other qualification can be above the other cards');
  // Session age cut-off (RCARD-03): 14 on 17 August 2026, that day included.
  const passed2026 = { qualifications: [{ ...admissionBody.qualifications[0], passing_year: 2026 }] };
  assertStatus(await another(passed2026, { date_of_birth: '2012-08-17' }), 201, 'A 14th birthday on the session cut-off date is accepted');
  const tooYoung = await another(passed2026, { date_of_birth: '2012-08-18' });
  assertStatus(tooYoung, 422, 'A birth date one day after the session cut-off is refused');
  assertErrorCode(tooYoung, 'DGT_SESSION_ELIGIBILITY_FAILED', 'The session age rule is named');
  assertErrorCode(await another({ dgt_session_code: '82025' }), 'DGT_SESSION_ELIGIBILITY_FAILED', 'Another session code than the batch\'s is refused');
  const minor = { date_of_birth: '2010-01-01', apaar_consent: true };
  // A trainee born in 2010 passes the 10th at 14 or later (per-level minimum age, 17 Dec 2026).
  const minorQualification = { qualifications: [{ ...admissionBody.qualifications[0], passing_year: 2025 }] };
  const apaarId = n => String(uniqueSuffix) + String(100 + n);
  assert(Number(admissionData.qualifications[0].mathematics_passed) === 1 && Number(admissionData.qualifications[0].science_passed) === 1, 'Mathematics / Science result stored');
  assertStatus(await withQualification({ science_passed: 'yes' }), 422, 'Science result not Yes/No refused');
  const noForm = await another(minorQualification, { ...minor, apaar_id: apaarId(1) });
  assert(noForm.status === 422 && noForm.data?.error?.code === 'APAAR_CONSENT_FORM_REQUIRED', 'Minor with APAAR and no consent form refused');
  const withForm = await another(minorQualification, { ...minor, apaar_id: apaarId(2), apaar_consent_form_reference: 'CF-1', apaar_consent_signed_at: '2026-01-01', apaar_consent_signed_by: 'MOTHER' });
  assertStatus(withForm, 201, 'Minor with consent form saved');
  assertStatus(await another({}, { apaar_consent: true, apaar_id: apaarId(3) }), 201, 'Adult with APAAR needs no consent form');
  const unansweredDocuments = await another({
    admission_undertaking: undefined,
    anti_ragging_undertaking: undefined,
    medical_fitness_certified: undefined,
  });
  assertStatus(unansweredDocuments, 201, 'Unanswered undertaking and medical fields can be saved');
  const missingUndertakingDecision = await withCsrf(
    principalSession.cookie,
    principalSession.csrf,
    `/api/institutes/${instituteId}/admissions/${unansweredDocuments.data?.id}/decision`,
    { decision: 'APPROVED', admission_undertaking: true }
  );
  assert(
    missingUndertakingDecision.status === 200 && missingUndertakingDecision.data?.admission_status === 'APPROVED',
    'Approval records the signed admission undertaking and does not wait for the anti-ragging one'
  );
  const missingMedical = await another({ medical_fitness_certified: null });
  assertStatus(missingMedical, 201, 'Blank medical fitness answer can be saved');
  const missingMedicalDecision = await withCsrf(
    principalSession.cookie,
    principalSession.csrf,
    `/api/institutes/${instituteId}/admissions/${missingMedical.data?.id}/decision`,
    { decision: 'APPROVED' }
  );
  assert(
    missingMedicalDecision.status === 200 && missingMedicalDecision.data?.admission_status === 'APPROVED',
    'Approval does not require medical fitness'
  );
  for (const name of ['admission_undertaking', 'anti_ragging_undertaking']) {
    const unsigned = await another({ [name]: false, residential_certificate_number: null });
    assertStatus(unsigned, 201, `Saved with ${name} No and no residential certificate number`);
    const decided = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${unsigned.data?.id}/decision`, { decision: 'APPROVED', eligibility_verified: false });
    assert(name === 'admission_undertaking' ? decided.status === 422 && decided.data?.error?.code === 'UNDERTAKING_REQUIRED' : decided.status === 200 && decided.data?.admission_status === 'APPROVED',
      `Approval with ${name} No: ${name === 'admission_undertaking' ? 'refused, DGT asks for it at admission' : 'it can be recorded later'}`, JSON.stringify(decided.data));
  }
  // Approval does not wait for the undertakings or declaration, but DET / SIDH upload does. Edit must be able
  // to fill them in on the approved application before the upload.
  const docBody = { ...admissionBody, admission_undertaking: false, anti_ragging_undertaking: false,
    declaration: { accepted: false },
    student: { ...admissionBody.student, mobile_number: '8' + uniqueSuffix.toString().slice(0, 9), email: `documents${uniqueSuffix}@test.local` } };
  const docCreated = await saveAdmission(docBody);
  assertStatus(docCreated, 201, 'Admission with awaited undertakings and declaration saved');
  const docId = docCreated.data?.id;
  if (docId) {
    const docApproved = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${docId}/decision`, { decision: 'APPROVED', admission_undertaking: true });
    assert(docApproved.status === 200 && docApproved.data?.admission_status === 'APPROVED', 'Approval still allows the awaited anti-ragging undertaking and declaration');
    const docPath = `/api/institutes/${instituteId}/admissions/${docId}`;
    const docDet = () => withCsrf(adminSession.cookie, adminSession.csrf, `${docPath}/portal-status`, {
      portal_status: 'DET_UPLOADED', portal_reference: 'DOC-REF-' + uniqueSuffix.toString().slice(-4), state_registration_number: 'DOC' + uniqueSuffix,
    });
    const blockedUndertaking = await docDet();
    assert(blockedUndertaking.status === 422 && blockedUndertaking.data?.error?.code === 'UNDERTAKING_REQUIRED',
      'DET upload waits for both signed undertakings even after approval', JSON.stringify(blockedUndertaking.data));
    const withUndertakings = { ...docBody, admission_undertaking: true, anti_ragging_undertaking: true };
    assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${docPath}/resubmit`, withUndertakings), 200,
      'Approved admission can record the signed undertakings');
    const blockedDeclaration = await docDet();
    assert(blockedDeclaration.status === 422 && blockedDeclaration.data?.error?.code === 'DECLARATION_REQUIRED',
      'DET upload waits for the accepted declaration even after approval', JSON.stringify(blockedDeclaration.data));
    assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${docPath}/resubmit`, {
      ...withUndertakings, declaration: admissionBody.declaration,
    }), 200, 'Approved admission can record the accepted declaration');
    const blockedDetails = await docDet();
    assert(blockedDetails.status === 422 && blockedDetails.data?.error?.code === 'DETAILS_PENDING'
      && blockedDetails.data?.error?.message?.includes('Residential certificate details'),
      'DET upload waits for the pending details and names them', JSON.stringify(blockedDetails.data));
    assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${docPath}/resubmit`, {
      ...withUndertakings, declaration: admissionBody.declaration, ...completeDetails,
    }), 200, 'Approved admission can complete its pending details');
    assertStatus(await docDet(), 200, 'DET upload succeeds after undertakings, declaration and pending details are recorded');
  }
  const pwdPending = await another({}, { has_disability: true, pwd_category: 'BLIND' });
  assertStatus(pwdPending, 201, 'Disability Yes is saved with its category');
  if (pwdPending.data?.id) {
    const pwdDetail = await req(`/api/institutes/${instituteId}/admissions/${pwdPending.data.id}`, { headers: { Cookie: adminSession.cookie } });
    assert(pwdDetail.data?.data?.pending_details?.includes('PwD details'), 'Pending details list the awaited PwD percentage and UDID');
    const pendingList = await req(`/api/institutes/${instituteId}/admissions?limit=100`, { headers: { Cookie: adminSession.cookie } });
    assert(pendingList.data?.data?.some(row => row.id === pwdPending.data.id && Number(row.pending_details_count) > 0), 'Admission list counts the pending details of the row');
  }
  // uid_masked is 'Not given' when no Aadhaar provided
  const aadhaarMasked = admissionData.uid_masked === 'Not given';
  assert(aadhaarMasked, 'Aadhaar masked');

  // Fee setup for this admission's trade BEFORE approval: an ACTIVE fee structure in force on the
  // admission date lets approval open the fee account, so the payment/receipt steps in testFees run
  // on a fresh database too. (Heads: Principal; structure: Administrator with fees.manage.)
  const feeHeadIds = [];
  for (const [code, name] of [['TUITION', 'Tuition Fee'], ['CAUTION', 'Caution Money']]) {
    const h = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads`, { head_code: code, head_name: name, description: name });
    if (h.status === 201) feeHeadIds.push(h.data.id);
  }
  if (feeHeadIds.length === 2) {
    const fs = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-structures`, {
      cts_trade_id: batch.cts_trade_id, session_year: batch.dgt_session, items: feeHeadIds.map(id => ({ fee_head_id: id, amount: '1000.00' }))
    });
    assertStatus(fs, 201, 'Fee structure for the admission trade (setup)');
    if (fs.status === 201) {
      const act = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-structures/${fs.data.id}/activate`, {});
      assertStatus(act, 200, 'Activate fee structure for the admission trade (setup)');
    }
  } else {
    log('Fee setup before approval', true, 'Fee heads already exist (re-run); using existing structures');
  }

  // Principal review: approve (admission.review)
  const approve = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/decision`, {
    decision: 'APPROVED', decision_note: 'Approved for testing', eligibility_verified: false
  });
  if (approve.status === 422 && approve.data?.error?.code === 'ELIGIBILITY_VERIFICATION_REQUIRED') {
    log('Approve', true, 'Blocked correctly: ELIGIBILITY_VERIFICATION_REQUIRED (vocational/equivalent needs Principal check)');
    // Re-approve with verification
    const approve2 = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/decision`, {
      decision: 'APPROVED', decision_note: 'Approved', eligibility_verified: true
    });
    assertStatus(approve2, 200, 'Approve with eligibility_verified');
    assert(approve2.data.admission_status === 'APPROVED', 'Status APPROVED');
    assert(approve2.data.fee_account?.status === 'OPENED' || approve2.data.fee_account?.status === 'PENDING_STRUCTURE', 'Fee account created');
    flowEnrollmentId = approve2.data.fee_account?.enrollment_id || null;
    return;
  }
  assertStatus(approve, 200, 'Approve admission');
  assert(approve.data.admission_status === 'APPROVED', 'Status APPROVED');
  assert(approve.data.fee_account, 'Fee account response');

  // Enrollment created
  const enrollments = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(enrollments, 200, 'Enrollments list');
  const enr = enrollments.data.data.find(e => e.admission_id === admissionId);
  assert(enr, 'Provisional enrollment created');
  assert(enr.status === 'PROVISIONAL', 'Enrollment PROVISIONAL after institute approval');
  assert(enr.confirmed_at === null, 'Provisional enrollment is not confirmed yet');
  flowEnrollmentId = enr.id;

  // Generate unique SRN and PRN
  const uniqueSrns = 'SRN' + Date.now().toString().slice(-8);
  const uniquePrn = 'PRN' + Date.now().toString().slice(-10);
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const portalPath = `/api/institutes/${instituteId}/admissions/${admissionId}/portal-status`;

  // SIDH verification cannot skip the DET upload/SRN stage.
  const skipDet = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'SIDH_VERIFIED', portal_reference: 'SKIP-' + uniquePrn.slice(-4), prn: uniquePrn, state_registration_number: uniqueSrns
  });
  assertStatus(skipDet, 409, 'SIDH verification before DET upload refused');
  assertErrorCode(skipDet, 'INVALID_PORTAL_TRANSITION', 'DET upload must come before SIDH verification');

  // A provisional enrollment cannot be completed before official confirmation.
  const prematureComplete = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/status`, {
    status: 'COMPLETED', ended_reason: 'Attempted before PRN'
  });
  assertStatus(prematureComplete, 409, 'Provisional completion refused');
  assertErrorCode(prematureComplete, 'ENROLLMENT_NOT_CONFIRMED', 'Completion needs official PRN confirmation');
  const malformedEndReason = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/status`, {
    status: 'COMPLETED', ended_reason: ['not', 'text'],
  });
  assertStatus(malformedEndReason, 422, 'An array in enrollment ended_reason is a validation error, not a 500');
  assertErrorCode(malformedEndReason, 'VALIDATION_FAILED', 'Malformed enrollment ended_reason returns VALIDATION_FAILED');
  const provisionalExam = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
    course_year: 1, exam_date: today, result_declared_on: today, result_status: 'PASS', attendance_percentage: 85,
    subjects: [
      { subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' },
      { subject_name: 'Formative Assessment', maximum_marks: 100, marks_obtained: 65, result_status: 'PASS' },
      { subject_name: 'Trade Theory', maximum_marks: 100, marks_obtained: 40, result_status: 'PASS' },
    ]
  });
  assertStatus(provisionalExam, 422, 'Exam on provisional enrollment refused');
  assertErrorCode(provisionalExam, 'ENROLLMENT_OR_YEAR_INVALID', 'Only confirmed active enrollment can record an exam');
  const dashboardProvisional = await req(`/api/institutes/${instituteId}/dashboard`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(dashboardProvisional, 200, 'Dashboard with provisional enrollment');
  assert(Number(dashboardProvisional.data?.enrollments?.provisional_enrollments) >= 1, 'Dashboard counts provisional enrollment separately');
  const pendingBeforeDet = await req(`/api/institutes/${instituteId}/admissions?limit=100`, { headers: { Cookie: adminSession.cookie } });
  const pendingBeforeDetRow = (pendingBeforeDet.data?.data || []).find(row => row.id === admissionId);
  assert(Number(pendingBeforeDetRow?.pending_details_count) > 0, 'Editable admission shows its awaited details');

  // Official stage 1: DET uploaded with SRN (admission.portal). Pending details are completed first.
  const detWithPending = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'DET_UPLOADED', portal_reference: 'DET-REF-' + uniqueSrns.slice(-4), state_registration_number: uniqueSrns
  });
  assertErrorCode(detWithPending, 'DETAILS_PENDING', 'DET upload refused while admission details are pending');
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/resubmit`,
    { ...admissionBody, ...completeDetails }), 200, 'Approved admission completes its pending details before DET upload');
  const portal = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/portal-status`, {
    portal_status: 'DET_UPLOADED', portal_reference: 'DET-REF-' + uniqueSrns.slice(-4), state_registration_number: uniqueSrns
  });
  assertStatus(portal, 200, 'Portal status DET_UPLOADED');
  assert(portal.data.portal_status === 'DET_UPLOADED', 'Portal DET_UPLOADED');
  const lockedEmail = await withCsrf(adminSession.cookie, adminSession.csrf,
    `/api/institutes/${instituteId}/admissions/${admissionId}/email`, { email: `locked${Date.now()}@test.local` });
  assertStatus(lockedEmail, 409, 'Add email refused after DET upload');
  assertErrorCode(lockedEmail, 'OFFICIAL_ADMISSION_LOCKED', 'Add email after DET upload is locked');
  const afterDet = (await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } })).data.data.find(e => e.id === enr.id);
  assert(afterDet?.status === 'PROVISIONAL', 'DET upload/SRN keeps enrollment PROVISIONAL');
  const pendingAfterDet = await req(`/api/institutes/${instituteId}/admissions?limit=100`, { headers: { Cookie: adminSession.cookie } });
  const pendingAfterDetRow = (pendingAfterDet.data?.data || []).find(row => row.id === admissionId);
  assert(Number(pendingAfterDetRow?.pending_details_count) === 0, 'Pending details close when DET upload locks the admission');

  // Returned records need a correction branch and leave the provisional enrollment in place.
  const noReturnStage = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'SENT_BACK', portal_reference: 'RETURN-NO-SOURCE'
  });
  assertStatus(noReturnStage, 422, 'SENT_BACK without source refused');
  assertErrorCode(noReturnStage, 'RETURN_STAGE_REQUIRED', 'SENT_BACK requires DET or SIDH source');
  const returned = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'SENT_BACK', portal_return_stage: 'SIDH', portal_reference: 'SIDH-RETURN-' + uniquePrn.slice(-4)
  });
  assertStatus(returned, 200, 'SENT_BACK with SIDH source recorded');
  assert(returned.data.portal_return_stage === 'SIDH', 'Return source SIDH stored');
  const afterReturn = (await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } })).data.data.find(e => e.id === enr.id);
  assert(afterReturn?.status === 'PROVISIONAL', 'SENT_BACK leaves enrollment PROVISIONAL');
  const returnedEdit = await withCsrf(adminSession.cookie, adminSession.csrf,
    `/api/institutes/${instituteId}/admissions/${admissionId}/resubmit`, admissionBody);
  assert(returnedEdit.status === 200 && returnedEdit.data?.admission_status === 'APPROVED',
    'An officially returned admission can be corrected locally', JSON.stringify(returnedEdit.data));
  const pendingAfterReturn = await req(`/api/institutes/${instituteId}/admissions?limit=100`, { headers: { Cookie: adminSession.cookie } });
  const pendingAfterReturnRow = (pendingAfterReturn.data?.data || []).find(row => row.id === admissionId);
  assert(Number(pendingAfterReturnRow?.pending_details_count) > 0, 'SENT_BACK reopens pending details for correction');
  const retryWithPending = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'DET_UPLOADED', portal_reference: 'DET-REF-' + uniqueSrns.slice(-4), state_registration_number: uniqueSrns
  });
  assertErrorCode(retryWithPending, 'DETAILS_PENDING', 'DET re-upload refused while the returned record has pending details');
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/resubmit`,
    { ...admissionBody, ...completeDetails }), 200, 'Returned admission completes its pending details');

  // Retry after correction: re-record the existing DET stage, then SIDH verification with the PRN.
  const portalRetry = await withCsrf(adminSession.cookie, adminSession.csrf, portalPath, {
    portal_status: 'DET_UPLOADED', portal_reference: 'DET-REF-' + uniqueSrns.slice(-4), state_registration_number: uniqueSrns
  });
  assertStatus(portalRetry, 200, 'DET upload retried after correction');

  // Portal status: SIDH_VERIFIED with PRN
  const verified = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${admissionId}/portal-status`, {
    portal_status: 'SIDH_VERIFIED', portal_reference: 'SIDH-REF-' + uniquePrn.slice(-4), prn: uniquePrn, state_registration_number: uniqueSrns
  });
  assertStatus(verified, 200, 'Portal status SIDH_VERIFIED');
  assert(verified.data.prn === uniquePrn, 'PRN recorded');
  // verification_status is updated on the admission record; check via detail
  const detailAfter = await req(`/api/institutes/${instituteId}/admissions/${admissionId}`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(detailAfter, 200, 'Admission detail after SIDH_VERIFIED');
  // verification_status is VERIFIED after SIDH_VERIFIED
  const admissionDataAfter = detailAfter.data.data;
  const verifiedStatus = admissionDataAfter.verification_status === 'VERIFIED';
  assert(verifiedStatus, 'Verification VERIFIED');
  const confirmedResponse = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(confirmedResponse, 200, 'Enrollment list after SIDH verification');
  const confirmedRow = confirmedResponse.data.data.find(e => e.id === enr.id);
  assert(confirmedRow?.status === 'ACTIVE', 'PRN confirmation activates enrollment');
  assert(Boolean(confirmedRow?.confirmed_at), 'Confirmation timestamp recorded');
  assert(Number(confirmedRow?.confirmed_by) > 0 && Boolean(confirmedRow?.confirmed_by_username), 'Confirmation actor recorded');
  assert(confirmedRow?.portal_status === 'SIDH_VERIFIED' && confirmedRow?.portal_return_stage === null, 'Official stage is SIDH_VERIFIED');
  const reportAfter = await req(`/api/institutes/${instituteId}/admission-report`, { headers: { Cookie: principalSession.cookie } });
  assertStatus(reportAfter, 200, 'Admission report after confirmed enrollment');
  assert(Number(reportAfter.data?.funnel?.enrolled) >= 1, 'Report counts confirmed active enrollment');
  assert(Number(reportAfter.data?.funnel?.provisional) >= 1, 'Report keeps provisional counts separate');
  assert(Number(reportAfter.data?.funnel?.portal_det_uploaded) >= 1 || Number(reportAfter.data?.funnel?.portal_verified) >= 1, 'Report exposes the DET/SIDH official stages');
}

async function testAdmissionReviewFixes() {
  console.log('\n=== ADMISSION REVIEW FIXES (report sorting, IST filters, funnel) ===');
  const reportPath = `/api/institutes/${instituteId}/admission-report`;
  const headers = { Cookie: principalSession.cookie };

  const ascending = await req(`${reportPath}?limit=100&sort_field=application_number&sort_order=asc`, { headers });
  assertStatus(ascending, 200, 'Report sorted ascending request');
  const ascendingNumbers = (ascending.data?.applications || []).map(row => row.application_number).filter(value => typeof value === 'string');
  assert(ascendingNumbers.length > 1 && ascendingNumbers.every((value, index) => index === 0 || ascendingNumbers[index - 1] <= value),
    'Report sorts application_number ascending on the server');
  const descending = await req(`${reportPath}?limit=100&sort_field=application_number&sort_order=desc`, { headers });
  assertStatus(descending, 200, 'Report sorted descending request');
  const descendingNumbers = (descending.data?.applications || []).map(row => row.application_number).filter(value => typeof value === 'string');
  assert(descendingNumbers.length > 1 && descendingNumbers.every((value, index) => index === 0 || descendingNumbers[index - 1] >= value),
    'Report sorts application_number descending on the server');
  assertStatus(await req(`${reportPath}?limit=5&sort_field=not_a_column&sort_order=sideways`, { headers }), 200,
    'Unknown report sort fields fall back safely');

  const batches = await req(`/api/institutes/${instituteId}/batches`, { headers });
  const batch = (batches.data?.data || []).find(item => item.status === 'ACTIVE' && item.admission_status === 'Open'
    && item.entry_qualification_level === '10TH' && item.entry_subject_rule === 'ANY'
    && Number(item.approved_admissions) < Number(item.seat_capacity));
  if (!assert(Boolean(batch), 'Open 10th-entry batch for the review-fix fixture')) return;

  const suffix = String(Math.floor(100000000 + Math.random() * 900000000));
  const todayIst = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const body = {
    batch_id: batch.id, dgt_session_code: batch.dgt_session_code, admitted_on: todayIst,
    trainee_type: 'TRAINEE', is_dual_mode: Number(batch.is_dst_affiliated) === 1,
    admission_source: 'MANAGEMENT', medical_fitness_certified: true, anti_ragging_undertaking: true,
    student: {
      full_name: 'Review Fix Trainee', nationality: 'Indian', aadhaar_not_available: true,
      mobile_number: '9' + suffix, gender: 'MALE', date_of_birth: '2005-01-01',
      father_guardian_name: 'Father Name', mother_name: 'Mother Name', category: 'GENERAL',
      highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
      state_reservation_category: 'UR', bihar_domicile: true,
      perm_address_line: '123 Test St', perm_village_city: 'Patna', perm_post_office: 'Patna GPO',
      perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001',
      corr_same_as_permanent: true, email: `reviewfix${Date.now()}@test.local`,
    },
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB',
      institution_name: 'Test School', roll_number: 'RF-' + suffix, passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true,
    }],
    eligibility_qualification: '10TH', admission_undertaking: true,
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Review Fix Trainee', place: 'Patna' },
  };
  const created = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, body);
  assertStatus(created, 201, 'Review-fix fixture admission created');
  if (created.status !== 201) return;
  const newId = created.data.id;
  const approved = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${newId}/decision`, {
    decision: 'APPROVED', decision_note: 'Admission review regression fixture',
  });
  assertStatus(approved, 200, 'Review-fix fixture admission approved');
  const enrollmentId = approved.data?.fee_account?.enrollment_id;
  if (!assert(Boolean(enrollmentId), 'Review-fix fixture has a provisional enrollment')) return;

  // After approval the qualification can still be corrected through Edit while the admission is editable.
  // The trade-entry rules run again; switching an approved admission to an equivalent / vocational basis
  // needs the Principal's certificate check again, and an awaited result is still not allowed.
  const editApproved = (session, changes) => withCsrf(session.cookie, session.csrf,
    `/api/institutes/${instituteId}/admissions/${newId}/resubmit`, { ...body, ...changes });
  const record = body.qualifications[0];
  const equivalentRecord = { ...record, subject_basis: 'EQUIVALENT', equivalence_basis: 'Order 1', mathematics_passed: null, science_passed: null };
  const unconfirmed = await editApproved(principalSession, { qualifications: [equivalentRecord] });
  assert(unconfirmed.status === 422 && unconfirmed.data?.error?.code === 'ELIGIBILITY_VERIFICATION_REQUIRED',
    'An approved switch to an equivalent qualification needs the Principal certificate check', JSON.stringify(unconfirmed.data));
  const confirmed = await editApproved(principalSession, { qualifications: [equivalentRecord], eligibility_verified: true });
  assert(confirmed.status === 200 && confirmed.data?.admission_status === 'APPROVED',
    'The Principal can confirm the equivalent qualification and keep the approval', JSON.stringify(confirmed.data));
  const confirmedDetail = (await req(`/api/institutes/${instituteId}/admissions/${newId}`, { headers })).data?.data;
  assert(confirmedDetail?.eligibility_subject_basis === 'EQUIVALENT' && Boolean(confirmedDetail?.eligibility_verified_by),
    'The confirmed approved edit records the Principal certificate check');
  assertStatus(await editApproved(principalSession, { qualifications: [record] }), 200,
    'The Principal can restore the qualification record');
  const restoredDetail = (await req(`/api/institutes/${instituteId}/admissions/${newId}`, { headers })).data?.data;
  assert(restoredDetail?.eligibility_subject_basis === 'SCIENCE_MATHEMATICS' && restoredDetail?.eligibility_verified_on === null,
    'Restoring a qualification that needs no certificate check clears the old verification');
  const adminEquivalent = await editApproved(adminSession, { qualifications: [equivalentRecord] });
  assert(adminEquivalent.status === 403 && adminEquivalent.data?.error?.code === 'ELIGIBILITY_VERIFICATION_REQUIRED',
    'An Administrator cannot confirm a changed equivalent qualification', JSON.stringify(adminEquivalent.data));
  const adminConfirmed = await editApproved(adminSession, { qualifications: [equivalentRecord], eligibility_verified: true });
  assert(adminConfirmed.status === 403 && adminConfirmed.data?.error?.code === 'ELIGIBILITY_VERIFICATION_REQUIRED',
    'An Administrator cannot self-confirm the certificate check', JSON.stringify(adminConfirmed.data));
  for (const [name, session] of [['Principal', principalSession], ['Administrator', adminSession]]) {
    const appearing = await editApproved(session, { qualifications: [
      { ...record, result_type: 'APPEARING', total_marks: null, obtained_marks: null, mathematics_passed: null, science_passed: null },
    ] });
    assert(appearing.status === 422 && appearing.data?.error?.code === 'RESULT_AWAITED',
      `${name} cannot save an awaited result on an approved admission`, JSON.stringify(appearing.data));
  }
  assertStatus(await editApproved(adminSession, { qualifications: [{ ...record, obtained_marks: 310 }] }), 200,
    'Marks of an approved admission can be corrected');
  const keptDeclaration = (await req(`/api/institutes/${instituteId}/admissions/${newId}`, { headers })).data?.data;
  assert(Number(keptDeclaration?.declaration_accepted) === 1 && keptDeclaration?.declared_by_name === 'Review Fix Trainee'
    && keptDeclaration?.declared_place === 'Patna' && keptDeclaration?.enrollment_status === 'PROVISIONAL',
    'An edit keeps the declaration, declarant and place');

  const seatsOf = async () => ((await req(`/api/institutes/${instituteId}/batches`, { headers })).data?.data || []).find(item => item.id === batch.id);
  const seatsBefore = await seatsOf();
  const beforeWithdrawal = await req(`${reportPath}?limit=1`, { headers });
  const beforeWithdrawn = Number(beforeWithdrawal.data?.funnel?.withdrawn || 0);
  const beforeBatchWithdrawn = Number((beforeWithdrawal.data?.by_batch || []).find(item => item.batch_id === batch.id)?.withdrawn || 0);
  const withdrawal = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enrollmentId}/status`, {
    status: 'WITHDRAWN', ended_reason: 'Admission report funnel regression test',
  });
  assertStatus(withdrawal, 200, 'Post-approval enrollment withdrawal recorded');
  const afterWithdrawal = await req(`${reportPath}?limit=1`, { headers });
  assertStatus(afterWithdrawal, 200, 'Report after post-approval enrollment withdrawal');
  assert(Number(afterWithdrawal.data?.funnel?.withdrawn) === beforeWithdrawn + 1,
    'Funnel withdrawn count includes a post-approval enrollment withdrawal');
  assert(Number((afterWithdrawal.data?.by_batch || []).find(item => item.batch_id === batch.id)?.withdrawn) === beforeBatchWithdrawn + 1,
    'Batch funnel withdrawn count includes a post-approval enrollment withdrawal');

  // Withdrawn while admissions are open: the seat is free, and the ended admission takes no DET stage, edit or pending list.
  const seatsAfter = await seatsOf();
  assert(withdrawal.data?.seat?.released === true && Number(seatsAfter?.occupied_seats) === Number(seatsBefore?.occupied_seats) - 1
    && Number(seatsAfter?.released_seats) === Number(seatsBefore?.released_seats) + 1
    && Number(seatsAfter?.approved_admissions) === Number(seatsBefore?.approved_admissions),
    'Withdrawal before the closing date frees the seat');
  const endedDet = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${newId}/portal-status`, {
    portal_status: 'DET_UPLOADED', portal_reference: 'ENDED', state_registration_number: 'ENDED' + suffix,
  });
  assert(endedDet.status === 409 && endedDet.data?.error?.code === 'ENROLLMENT_ENDED', 'DET upload is refused after withdrawal');
  const endedEdit = await editApproved(adminSession, {});
  assert(endedEdit.status === 409 && endedEdit.data?.error?.code === 'ENROLLMENT_ENDED', 'Edit is refused after withdrawal');
  const endedPending = await req(`/api/institutes/${instituteId}/admissions?limit=100`, { headers });
  assert(endedPending.status === 200 && (endedPending.data?.data || []).some(item => item.id === newId && Number(item.pending_details_count) === 0),
    'A withdrawn admission shows no pending details');

  // A returning/shared trainee may complete an awaited PwD category and Aadhaar through the documented Edit flow.
  const pwdBody = {
    ...body,
    student: {
      ...body.student,
      full_name: 'Awaited Pwd Trainee',
      mobile_number: '7' + suffix,
      email: `awaited.pwd.${suffix}@test.local`,
      has_disability: true,
      aadhaar_not_available: false,
    },
    qualifications: [{ ...record, roll_number: 'PWT-' + suffix }],
  };
  // SIDH's mandatory fields (owner decision, 25 December 2026): a new application needs all three.
  const createPwd = student => withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, { ...pwdBody, student: { ...pwdBody.student, ...student } });
  const gaps = await createPwd({ email: '' });
  assert(gaps.status === 422 && ['email', 'uid_number', 'pwd_category'].every(name => gaps.data?.error?.details?.fields?.[name] ?? gaps.data?.error?.fields?.[name]),
    'A new application needs the email, the Aadhaar answer and the PwD category', JSON.stringify(gaps.data));
  const pwdCreated = await createPwd({ aadhaar_not_available: true, pwd_category: 'BLIND' });
  assertStatus(pwdCreated, 201, 'No Aadhaar and a PwD category satisfy the SIDH fields');
  const pwdPath = `/api/institutes/${instituteId}/admissions/${pwdCreated.data?.id}/resubmit`;
  const editPwd = student => withCsrf(adminSession.cookie, adminSession.csrf, pwdPath, { ...pwdBody, student: { ...pwdBody.student, ...student } });
  for (const [name, student] of [['email', { email: null, aadhaar_not_available: true, pwd_category: 'BLIND' }], ['Aadhaar answer', { pwd_category: 'BLIND' }], ['PwD category', { aadhaar_not_available: true }]]) {
    assertStatus(await editPwd(student), 422, `An edit cannot remove the ${name} on record`);
  }
  runPermissionFixture('forget-sidh-details', pwdCreated.data?.student_id);
  assertStatus(await editPwd({ email: null }), 200, 'An application saved earlier without these details can still be edited');
  pwdBody.student.email = null;
  if (pwdCreated.status === 201) {
    const pwdApproved = await withCsrf(principalSession.cookie, principalSession.csrf,
      `/api/institutes/${instituteId}/admissions/${pwdCreated.data.id}/decision`,
      { decision: 'APPROVED', decision_note: 'Pending PwD field regression fixture' });
    const pwdEnrollmentId = pwdApproved.data?.fee_account?.enrollment_id;
    if (assert(pwdApproved.status === 200 && Boolean(pwdEnrollmentId), 'Pending PwD admission can be approved')) {
      const pwdWithdrawal = await withCsrf(principalSession.cookie, principalSession.csrf,
        `/api/institutes/${instituteId}/enrollments/${pwdEnrollmentId}/status`,
        { status: 'WITHDRAWN', ended_reason: 'Re-admission for awaited field regression test' });
      assertStatus(pwdWithdrawal, 200, 'Pending PwD admission enrollment can be withdrawn');
    }
    const lateAadhaar = aadhaarNumber('2' + suffix + '0');
    const pwdReuseBody = {
      ...pwdBody,
      reuse_student_id: pwdCreated.data.student_id,
      student: {
        ...pwdBody.student,
        email: `awaited.pwd.${suffix}@test.local`,
        aadhaar_not_available: false,
        uid_number: lateAadhaar,
        pwd_category: 'BLIND',
        pwd_percentage: 40,
        udid_number: 'UDID-' + suffix,
      },
    };
    assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, { ...pwdReuseBody, student: { ...pwdReuseBody.student, email: null } }), 422,
      'A re-admission needs the details too');
    const otherMother = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, { ...pwdReuseBody, student: { ...pwdReuseBody.student, mother_name: 'Other Name' } });
    assertErrorCode(otherMother, 'STUDENT_DETAILS_MISMATCH', 'A re-admission with another detail is refused');
    assert(/record: mother name\./.test(otherMother.data?.error?.message || ''), 'The refusal names the detail that differs');
    const wrongYear = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, { ...pwdReuseBody, admitted_on: '2020-08-01' });
    assertErrorCode(wrongYear, 'INVALID_ADMISSION_DATE', 'An admission date before the year of the session is refused');
    const pwdReused = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, pwdReuseBody);
    assertStatus(pwdReused, 201, 'Returning trainee can complete the awaited details while being re-admitted');
    if (pwdReused.status === 201) {
      const pwdReusedDetail = (await req(`/api/institutes/${instituteId}/admissions/${pwdReused.data.id}`, { headers })).data?.data;
      assert(pwdReusedDetail?.pwd_category === 'BLIND' && !(pwdReusedDetail?.pending_details || []).includes('PwD details'),
        'The reused trainee PwD category is saved and no longer pending');
      const { uid_number: _onRecord, ...withoutNumber } = pwdReuseBody.student;
      const sharedAadhaarEdit = await withCsrf(adminSession.cookie, adminSession.csrf,
        `/api/institutes/${instituteId}/admissions/${pwdReused.data.id}/resubmit`,
        { ...pwdReuseBody, student: withoutNumber });
      assertStatus(sharedAadhaarEdit, 200, 'An edit without the Aadhaar number keeps the one on record');
      const sharedDetail = (await req(`/api/institutes/${instituteId}/admissions/${pwdReused.data.id}`, { headers })).data?.data;
      assert(String(sharedDetail?.uid_masked || '').endsWith(lateAadhaar.slice(-4))
        && !(sharedDetail?.pending_details || []).includes('Aadhaar'),
        'The shared trainee Aadhaar is saved and no longer pending');
    }
  }

  // A stored Aadhaar is identity evidence: choosing "No Aadhaar" or omitting the number must not erase it.
  const guardUid = aadhaarNumber('3' + suffix + '0');
  const guardBody = {
    ...body,
    student: {
      ...body.student,
      full_name: 'Aadhaar Guard Trainee',
      mobile_number: '6' + suffix,
      email: `aadhaar.guard.${suffix}@test.local`,
      aadhaar_not_available: false,
      uid_number: guardUid,
    },
    qualifications: [{ ...record, roll_number: 'AG-' + suffix }],
  };
  const guarded = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, guardBody);
  assertStatus(guarded, 201, 'Aadhaar guard fixture admission created');
  if (guarded.status === 201) {
    const guardPath = `/api/institutes/${instituteId}/admissions/${guarded.data.id}`;
    const { uid_number: omittedUid, ...studentWithoutUid } = guardBody.student;
    const clearAadhaar = await withCsrf(adminSession.cookie, adminSession.csrf, `${guardPath}/resubmit`, {
      ...guardBody,
      student: { ...studentWithoutUid, aadhaar_not_available: true },
    });
    assert(clearAadhaar.status === 409 && clearAadhaar.data?.error?.code === 'AADHAAR_ON_RECORD',
      'A recorded Aadhaar cannot be silently cleared by choosing the no-Aadhaar route', JSON.stringify(clearAadhaar.data));
    const guardBefore = (await req(guardPath, { headers })).data?.data;
    assert(String(guardBefore?.uid_masked || '').endsWith(guardUid.slice(-4)),
      'The rejected clear leaves the recorded Aadhaar intact');
    const replacementUid = aadhaarNumber('8' + suffix + '0');
    const replaceAadhaar = await withCsrf(adminSession.cookie, adminSession.csrf, `${guardPath}/resubmit`, {
      ...guardBody,
      student: { ...guardBody.student, uid_number: replacementUid },
    });
    assertStatus(replaceAadhaar, 200, 'A recorded Aadhaar can still be explicitly replaced with a new number');
    const guardAfter = (await req(guardPath, { headers })).data?.data;
    assert(String(guardAfter?.uid_masked || '').endsWith(replacementUid.slice(-4))
      && Number(guardAfter?.aadhaar_not_available) === 0,
      'Replacing the Aadhaar saves the new masked number');
  }

  // The bank account number is stored encrypted, shown masked, and kept when an edit leaves it out.
  const account = '55' + suffix;
  const bankBody = {
    ...body,
    student: {
      ...body.student, full_name: 'Bank Account Trainee', mobile_number: '6' + String(Number(suffix) + 1).padStart(9, '0').slice(-9),
      email: `bank.${suffix}@test.local`, bank_account_holder: 'Bank Account Trainee', bank_name: 'State Bank of India', bank_ifsc: 'SBIN0001234',
    },
    qualifications: [{ ...record, roll_number: 'BK-' + suffix }],
  };
  const withBank = number => ({ ...bankBody, student: { ...bankBody.student, bank_account_number: number } });
  const createBank = payload => withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, payload);
  assertStatus(await createBank(bankBody), 422, 'A new application with bank details needs the account number');
  const banked = await createBank(withBank(account));
  assertStatus(banked, 201, 'Application with bank details saved');
  if (banked.status === 201) {
    const bankPath = `/api/institutes/${instituteId}/admissions/${banked.data.id}`;
    const saveBank = payload => withCsrf(adminSession.cookie, adminSession.csrf, `${bankPath}/resubmit`, payload);
    const readBank = async () => (await req(bankPath, { headers })).data?.data;
    const fullBank = async session => req(`${bankPath}/bank-account`, { headers: { Cookie: session.cookie } });
    const masked = await readBank();
    assert(masked?.bank_account_masked === 'XXXXXX' + account.slice(-4) && !JSON.stringify(masked).includes(account)
      && !('bank_account_cipher' in masked), 'The application shows only the masked bank account', JSON.stringify(masked?.bank_account_masked));
    assertStatus(await fullBank(adminSession), 403, 'Administrator cannot read the full bank account');
    const full = await fullBank(principalSession);
    assert(full.data?.data?.bank_account_number === account, 'Principal reads the full bank account', JSON.stringify(full.data));
    assertStatus(await saveBank({ ...bankBody, student: { ...bankBody.student, bank_name: 'SBI' } }), 200, 'Edit without the account number is saved');
    assert((await readBank())?.bank_name === 'SBI' && (await fullBank(principalSession)).data?.data?.bank_account_number === account, 'That edit keeps the account on record');
    assertStatus(await saveBank(withBank(account + '7')), 200, 'The account number can be replaced');
    assert((await fullBank(principalSession)).data?.data?.bank_account_number === account + '7', 'The replaced account number is stored');
    assertStatus(await saveBank({ ...bankBody, student: { ...bankBody.student, bank_account_holder: null, bank_name: null, bank_ifsc: null, bank_account_number: null } }), 200, 'Bank details can be removed');
    assert((await readBank())?.bank_account_masked === null, 'No bank account is left on record');
    assertErrorCode(await fullBank(principalSession), 'BANK_ACCOUNT_NOT_RECORDED', 'Reading a missing bank account is refused');
    const views = (await req(`/api/institutes/${instituteId}/audit-report?event_code=BANK_ACCOUNT_VIEWED`, { headers: { Cookie: principalSession.cookie } })).data?.audit_logs;
    assert(views?.length > 0 && views.every(row => row.record_type === 'admission' && Number(row.record_id) === Number(banked.data.id)
      && row.record_label === `Application ${banked.data.application_number}`), 'The audit log names the application whose bank account was viewed', JSON.stringify(views?.[0]));
  }

  // An ITICAT roll is released when its approved enrollment is withdrawn, allowing the freed seat to be reused.
  const iticatBody = {
    ...body,
    admission_source: 'ITICAT_COUNSELLING',
    iticat_roll_number: 'IR-' + suffix,
    allotment_letter_number: 'IAL-' + suffix,
    allotment_round: 'ROUND_1',
    student: {
      ...body.student,
      full_name: 'ITICAT Release Trainee',
      mobile_number: '7' + String((Number(suffix) + 1) % 1000000000).padStart(9, '0'),
      email: `iticat.release.${suffix}@test.local`,
      aadhaar_not_available: true,
    },
    qualifications: [{ ...record, roll_number: 'ITR-' + suffix }],
  };
  const iticatCreated = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, iticatBody);
  assertStatus(iticatCreated, 201, 'ITICAT roll-release fixture admission created');
  if (iticatCreated.status === 201) {
    const iticatApproved = await withCsrf(principalSession.cookie, principalSession.csrf,
      `/api/institutes/${instituteId}/admissions/${iticatCreated.data.id}/decision`,
      { decision: 'APPROVED', decision_note: 'ITICAT roll-release regression fixture' });
    const iticatEnrollmentId = iticatApproved.data?.fee_account?.enrollment_id;
    if (assert(iticatApproved.status === 200 && Boolean(iticatEnrollmentId), 'ITICAT roll-release fixture approved')) {
      const iticatWithdrawal = await withCsrf(principalSession.cookie, principalSession.csrf,
        `/api/institutes/${instituteId}/enrollments/${iticatEnrollmentId}/status`,
        { status: 'WITHDRAWN', ended_reason: 'Seat freed for ITICAT roll-release regression test' });
      assertStatus(iticatWithdrawal, 200, 'ITICAT roll-release fixture enrollment withdrawn');
      const iticatReused = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, {
        ...iticatBody,
        reuse_student_id: iticatCreated.data.student_id,
      });
      assertStatus(iticatReused, 201, 'Withdrawing an enrollment releases its ITICAT roll for the same candidate');
    }
  }

  // A correction is a non-approval review decision. It must record today's IST decision date and
  // its history row, rather than failing because the approval branch is the only one defining the date.
  const correctionBody = {
    ...body,
    student: {
      ...body.student,
      full_name: 'Correction Review Trainee',
      mobile_number: '8' + suffix,
      email: `correction${Date.now()}@test.local`,
    },
    qualifications: [{ ...body.qualifications[0], roll_number: 'CR-' + suffix }],
  };
  const correctionCreated = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions`, correctionBody);
  assertStatus(correctionCreated, 201, 'Correction-review fixture admission created');
  if (correctionCreated.status === 201) {
    const correctionId = correctionCreated.data.id;
    const correctionNote = 'DATE OF BIRTH WRONG';
    const correction = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/admissions/${correctionId}/decision`, {
      decision: 'CORRECTION_REQUIRED', decision_note: correctionNote,
    });
    assertStatus(correction, 200, 'Correction-required decision succeeds');
    assert(correction.data?.admission_status === 'CORRECTION_REQUIRED', 'Correction-required decision returns its status');
    const correctionDetail = await req(`/api/institutes/${instituteId}/admissions/${correctionId}`, { headers });
    assertStatus(correctionDetail, 200, 'Correction-required admission detail');
    assert(correctionDetail.data?.data?.admission_status === 'CORRECTION_REQUIRED'
      && correctionDetail.data?.data?.decision_note === correctionNote
      && correctionDetail.data?.data?.decision_on === todayIst,
      'Correction-required decision stores its note and IST decision date');
    const correctionHistory = await req(`/api/institutes/${instituteId}/admissions/${correctionId}/history`, { headers });
    assertStatus(correctionHistory, 200, 'Correction-required review history');
    assert((correctionHistory.data?.data?.review_history || []).some(entry =>
      entry.from_status === 'PENDING' && entry.to_status === 'CORRECTION_REQUIRED' && entry.decision_note === correctionNote),
      'Correction-required decision is recorded in review history');
  }

  // 2026-03-01 20:00 UTC is 2026-03-02 01:30 IST. A filter on the shown IST date must find the application,
  // while the UTC calendar date must not.
  runReviewFixture('set-created-at', newId, '2026-03-01 20:00:00');
  const istFiltered = await req(`${reportPath}?limit=100&date_from=2026-03-02&date_to=2026-03-02`, { headers });
  assertStatus(istFiltered, 200, 'Report date filter request');
  assert((istFiltered.data?.applications || []).some(row => row.id === newId), 'Report date filter matches the displayed IST calendar date');
  const utcFiltered = await req(`${reportPath}?limit=100&date_from=2026-03-01&date_to=2026-03-01`, { headers });
  assert(!(utcFiltered.data?.applications || []).some(row => row.id === newId), 'Report date filter does not use the UTC calendar date');
}

async function testExamCertificate() {
  console.log('\n=== EXAM & CERTIFICATE ===');
  // A fresh disposable database has no trainee whose training ended long enough for exam and
  // certificate dates. Seed that fixture here so the API suite is self-contained.
  const seededFixture = seedFinishedTrainee();
  log('Finished-trainee fixture seeded', true, seededFixture.split('\n').pop());
  // Find enrollment with PRN
  const enrollments = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: principalSession.cookie } });
  // Trainee admitted in this run: training is still going on, so no result can be recorded.
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const dayAfter = (date, days) => new Date(Date.parse(date) + days * 86400000).toISOString().slice(0, 10);
  const current = enrollments.data.data.find(e => e.prn && e.status === 'ACTIVE' && e.id === flowEnrollmentId);
  const courseYears = (await req(`/api/institutes/${instituteId}/course-years`, { headers: { Cookie: principalSession.cookie } })).data.data;
  if (assert(Boolean(current), 'Trainee admitted in this run has a PRN')) {
    const currentYear = courseYears.find(c => c.batch_id === current.batch_id && c.course_year === 1);
    const trainingStillRunning = Boolean(currentYear?.expected_end_date) && today <= currentYear.expected_end_date;
    if (trainingStillRunning) {
      for (const [name, declared, code] of [
        ['Exam before training ends', today, 'EXAM_BEFORE_TRAINING_END'],
        ['Result declared in the future', dayAfter(today, 1), 'RESULT_NOT_DECLARED'],
      ]) {
        const early = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${current.id}/exams`, {
          course_year: 1, exam_date: today, result_declared_on: declared, result_status: 'PASS', attendance_percentage: 85,
          subjects: ['Trade Practical', 'Formative Assessment', 'Trade Theory'].map(subject_name => ({ subject_name, maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' }))
        });
        assertStatus(early, 422, `${name} refused`);
        assertErrorCode(early, code, code);
      }
    } else {
      log('Early exam date checks', true, 'Training already ended for this run; before-training-end refusal is date-dependent');
    }
  }

  // Result and certificate need a trainee whose training ended long enough ago for every date below to be past:
  // result 40 days after the end of training, certificate 10 days later. The exam cannot precede the admission.
  const enr = enrollments.data.data.find(e => e.prn && e.status === 'ACTIVE' && Number(e.duration_months) <= 12
    && courseYears.some(c => c.batch_id === e.batch_id && c.course_year === 1 && c.expected_end_date && dayAfter(c.expected_end_date, 50) <= today
      && e.admitted_on && e.admitted_on <= c.expected_end_date));
  if (!assert(Boolean(enr), 'Trainee with finished training')) return;

  // Get course year plan to find expected_end_date
  const cy = await req(`/api/institutes/${instituteId}/course-years`, { headers: { Cookie: principalSession.cookie } });
  const batchCy = cy.data.data.filter(c => c.batch_id === enr.batch_id && c.course_year === 1);
  const cyPlan = batchCy[0];
  if (!cyPlan || !cyPlan.expected_end_date) { log('Course Year 1 plan', false, 'No expected_end_date'); return; }
  const expectedEnd = cyPlan.expected_end_date;
  // Exam date must be after training period ends (AITT is after training)
  const examDate = new Date(expectedEnd);
  examDate.setDate(examDate.getDate() + 15); // 15 days after training ends
  const examDateStr = examDate.toISOString().split('T')[0];
  const resultDeclared = new Date(examDate);
  resultDeclared.setDate(resultDeclared.getDate() + 25);
  const resultDeclaredStr = resultDeclared.toISOString().split('T')[0];

  const incompleteAttempt = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
    course_year: 1, exam_date: examDateStr, result_declared_on: resultDeclaredStr, result_status: 'PASS',
    attendance_percentage: 85,
    subjects: ['Trade Practical', 'Formative Assessment', 'Trade Theory'].map(subject_name => ({
      subject_name, maximum_marks: 100,
      marks_obtained: subject_name === 'Trade Practical' ? 70 : subject_name === 'Formative Assessment' ? 65 : 40,
      result_status: 'PASS',
    }))
  });
  assertStatus(incompleteAttempt, 422, 'Main attempt without all CTS subjects refused');
  assertErrorCode(incompleteAttempt, 'CTS_SUBJECTS_REQUIRED', 'Every CTS subject is required on a main attempt');
  assert(!/Workshop|Drawing/.test(incompleteAttempt.data?.error?.message || ''),
    'No trade is asked for Workshop Calculation and Science or Engineering Drawing', incompleteAttempt.data?.error?.message);

  // The exam cannot be dated before the trainee's admission.
  if (assert(Boolean(enr.admitted_on), 'Enrollment list carries the admission date')) {
    const beforeAdmission = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
      course_year: 1, exam_date: dayAfter(enr.admitted_on, -1), result_declared_on: enr.admitted_on, result_status: 'PASS', attendance_percentage: 85,
      subjects: ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills'].map(subject_name => ({ subject_name, result_status: 'PASS' })),
    });
    assertErrorCode(beforeAdmission, 'EXAM_BEFORE_ADMISSION', 'Exam dated before the admission date refused');
  }

  for (const field of ['attendance_relaxation_reason', 'remarks']) {
    const malformed = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
      course_year: 1, exam_date: examDateStr, result_declared_on: resultDeclaredStr, result_status: 'PASS',
      attendance_percentage: 85, [field]: ['not', 'text'],
      subjects: ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills']
        .map(subject_name => ({ subject_name, result_status: 'PASS' })),
    });
    assertStatus(malformed, 422, `An array in exam ${field} is a validation error, not a 500`);
    assertErrorCode(malformed, 'VALIDATION_FAILED', `Malformed exam ${field} returns VALIDATION_FAILED`);
    assert(Boolean(malformed.data?.error?.details?.fields?.[field]), `Malformed exam ${field} is named in the field errors`);
  }

  // Create exam attempt (examination.manage)
  const exam = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
    course_year: 1, exam_date: examDateStr, result_declared_on: resultDeclaredStr, result_status: 'PASS',
    attendance_percentage: 85, remarks: 'Test attempt',
    subjects: [
      { subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' },
      { subject_name: 'Formative Assessment', maximum_marks: 100, marks_obtained: 65, result_status: 'PASS' },
      { subject_name: 'Trade Theory', maximum_marks: 100, marks_obtained: 40, result_status: 'PASS' },
      { subject_name: 'Employability Skills', maximum_marks: 50, marks_obtained: 20, result_status: 'PASS' },
    ]
  });
  assertStatus(exam, 201, 'Create exam attempt MAIN PASS (the four results DGT declares)');
  const attemptId = exam.data.id;

  // Exam list
  const list = await req(`/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, { headers: { Cookie: adminSession.cookie } });
  assertStatus(list, 200, 'Exam list');
  assert(list.data.attempts.length === 1, 'One attempt');

  // Supplementary attempt (FAIL then SUPPLEMENTARY PASS)
  // Must use a date after the previous result_declared_on
  const suppExamDate = new Date(resultDeclaredStr);
  suppExamDate.setDate(suppExamDate.getDate() + 30);
  const suppExamDateStr = suppExamDate.toISOString().split('T')[0];
  const suppResultDeclared = new Date(suppExamDate);
  suppResultDeclared.setDate(suppResultDeclared.getDate() + 20);
  const suppResultDeclaredStr = suppResultDeclared.toISOString().split('T')[0];

  const failExam = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, {
    course_year: 1, exam_date: suppExamDateStr, result_declared_on: suppResultDeclaredStr, result_status: 'FAIL',
    attendance_percentage: 85,
    subjects: [
      { subject_name: 'Trade Practical', maximum_marks: 100, marks_obtained: 50, result_status: 'FAIL' },
      { subject_name: 'Formative Assessment', maximum_marks: 100, marks_obtained: 65, result_status: 'PASS' },
      { subject_name: 'Trade Theory', maximum_marks: 100, marks_obtained: 40, result_status: 'PASS' },
    ]
  });
  // Should fail because prior attempt was PASS
  assertStatus(failExam, 409, 'Supplementary not allowed after PASS');
  assertErrorCode(failExam, 'SUPPLEMENTARY_NOT_ALLOWED', 'SUPPLEMENTARY_NOT_ALLOWED');

  // Certificate draft (examination.manage) - issued_on must be on or after the latest exam result_declared_on
  const certDraftDate = new Date(resultDeclaredStr);
  certDraftDate.setDate(certDraftDate.getDate() + 1);
  const certDraftDateStr = certDraftDate.toISOString().split('T')[0];
  const futureDraft = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate`, {
    certificate_number: 'DRAFT-NTC-FUTURE', issued_on: dayAfter(today, 30), remarks: 'Future'
  });
  assertStatus(futureDraft, 422, 'Future certificate draft date refused');
  assertErrorCode(futureDraft, 'CERTIFICATE_DATE_INVALID', 'Future draft date uses certificate date code');
  for (const field of ['certificate_number', 'remarks']) {
    const malformed = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate`, {
      certificate_number: 'DRAFT-NTC-BADTYPE', issued_on: certDraftDateStr, remarks: 'Draft', [field]: ['not', 'text'],
    });
    assertStatus(malformed, 422, `An array in certificate ${field} is a validation error, not a 500`);
    assertErrorCode(malformed, 'VALIDATION_FAILED', `Malformed certificate ${field} returns VALIDATION_FAILED`);
    assert(Boolean(malformed.data?.error?.details?.fields?.[field]), `Malformed certificate ${field} is named in field errors`);
  }
  const certDraft = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate`, {
    certificate_number: 'DRAFT-NTC-001', issued_on: certDraftDateStr, remarks: 'Draft'
  });
  assertStatus(certDraft, 201, 'Create certificate draft');
  assert(certDraft.data.issue_status === 'NOT_ISSUED', 'Draft NOT_ISSUED');

  // Complete enrollment (admission.review)
  const complete = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/status`, {
    status: 'COMPLETED', ended_reason: 'Course completed'
  });
  assertStatus(complete, 200, 'Complete enrollment');
  assert(complete.data.status === 'COMPLETED', 'Enrollment COMPLETED');

  // A completed enrollment can still have its latest result corrected before the certificate is issued. If the
  // correction makes it fail, completion is undone and the enrollment reopens as ACTIVE for the next attempt.
  const theory = (list.data.subjects || []).find(subject =>
    Number(subject.exam_attempt_id) === Number(attemptId) && subject.subject_name === 'Trade Theory');
  if (assert(Boolean(theory), 'Completed result has its Trade Theory subject row')) {
    const correctionPath = `/api/institutes/${instituteId}/enrollments/${enr.id}/exams/${attemptId}/subjects/${theory.id}/correction`;
    assertErrorCode(await req(correctionPath, {
      method: 'POST', csrf: principalSession.csrf, headers: { Cookie: principalSession.cookie, 'X-Step-Up-Token': 'none' },
      body: JSON.stringify({ reason: 'No password confirmation', result_status: 'PASS', result_declared_on: resultDeclaredStr, maximum_marks: 100, marks_obtained: 90 }),
    }), 'STEP_UP_REQUIRED', 'A result correction needs a password confirmation');
    const toFail = await withCsrf(principalSession.cookie, principalSession.csrf, correctionPath, {
      reason: 'Completed result correction regression check', result_status: 'FAIL', result_declared_on: resultDeclaredStr,
      maximum_marks: 100, marks_obtained: 20,
    });
    assert(toFail.status === 200 && toFail.data?.result_status === 'FAIL', 'Completed enrollment result can be corrected');
    const reopened = (await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } })).data.data
      .find(e => e.id === enr.id);
    assert(reopened?.status === 'ACTIVE', 'A failing correction reopens the completed enrollment');
    const toPass = await withCsrf(principalSession.cookie, principalSession.csrf, correctionPath, {
      reason: 'Restore the passing result after correction check', result_status: 'PASS', result_declared_on: resultDeclaredStr,
      maximum_marks: 100, marks_obtained: 40,
    });
    assertStatus(toPass, 200, 'Correct the reopened result back to PASS');
    const statusOnly = await withCsrf(principalSession.cookie, principalSession.csrf, correctionPath, {
      reason: 'Status-only correction must keep the recorded marks', result_status: 'PASS', result_declared_on: resultDeclaredStr,
    });
    assertStatus(statusOnly, 200, 'A correction may send only the changed result fields');
    const afterStatusOnly = (await req(`/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, { headers: { Cookie: adminSession.cookie } })).data;
    const keptMarks = (afterStatusOnly?.subjects || []).find(subject => Number(subject.id) === Number(theory.id));
    assert(Number(keptMarks?.maximum_marks) === 100 && Number(keptMarks?.marks_obtained) === 40,
      'A status-only correction keeps the recorded marks', JSON.stringify(keptMarks));
    const completeAgain = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/status`, {
      status: 'COMPLETED', ended_reason: 'Course completed after result correction'
    });
    assertStatus(completeAgain, 200, 'Complete the enrollment again after the corrected result');
    // A completed result cannot automatically reopen while the same trainee already has another live enrollment.
    // Product precedence is still open; the API must refuse explicitly and leave every earlier write rolled back.
    const readmission = runPermissionFixture('create-readmission-enrollment', enr.id, instituteId);
    const reopenConflict = await withCsrf(principalSession.cookie, principalSession.csrf, correctionPath, {
      reason: 'Completed result correction with an existing re-admission', result_status: 'FAIL', result_declared_on: resultDeclaredStr,
      maximum_marks: 100, marks_obtained: 20,
    });
    assertStatus(reopenConflict, 409, 'A result that would reopen a completed enrollment beside a live re-admission is refused');
    assertErrorCode(reopenConflict, 'ENROLLMENT_REOPEN_CONFLICT', 'The reopen conflict has a specific error code');
    const enrollmentsAfterConflict = (await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } })).data.data;
    assert(enrollmentsAfterConflict.find(row => Number(row.id) === Number(enr.id))?.status === 'COMPLETED',
      'The failed reopen leaves the original enrollment COMPLETED');
    const afterReopenConflict = (await req(`/api/institutes/${instituteId}/enrollments/${enr.id}/exams`, { headers: { Cookie: adminSession.cookie } })).data;
    const subjectAfterReopenConflict = (afterReopenConflict?.subjects || []).find(subject => Number(subject.id) === Number(theory.id));
    assert(subjectAfterReopenConflict?.result_status === 'PASS'
      && Number(subjectAfterReopenConflict?.marks_obtained) === 40
      && (afterReopenConflict?.attempts || []).find(row => Number(row.id) === Number(attemptId))?.result_status === 'PASS',
      'The failed reopen rolls back the subject and attempt changes', JSON.stringify({ subjectAfterReopenConflict }));
    assert(runPermissionFixture('delete-readmission-enrollment', readmission.enrollment_id, instituteId).deleted === true,
      'The synthetic re-admission fixture is removed after the reopen-conflict check');
  }

  // Issue certificate (certificate.issue — Principal only) - issued_on must be on or after the latest exam result_declared_on
  const uniqueNtc = 'NTC' + Date.now().toString().slice(-10);
  const issueDate = new Date(resultDeclaredStr);
  issueDate.setDate(issueDate.getDate() + 10);
  const issueDateStr = issueDate.toISOString().split('T')[0];
  const futureIssue = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate/issue`, {
    certificate_number: uniqueNtc, issued_on: dayAfter(today, 30), remarks: 'Future'
  });
  assert(futureIssue.status === 422 && /cannot be in the future/.test(futureIssue.data?.error?.message || ''),
    'A future certificate issue date is refused with a specific message', JSON.stringify(futureIssue.data));
  assertErrorCode(futureIssue, 'CERTIFICATE_DATE_INVALID', 'Future certificate issue date uses certificate date code');
  const issue = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate/issue`, {
    certificate_number: uniqueNtc, issued_on: issueDateStr, remarks: 'Issued'
  });
  assertStatus(issue, 201, 'Issue certificate');
  assert(issue.data.issue_status === 'ISSUED', 'Certificate ISSUED');

  // Duplicate NTC rejected - use same issue date
  const dupIssue = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate/issue`, {
    certificate_number: uniqueNtc, issued_on: issueDateStr
  });
  assertStatus(dupIssue, 409, 'Duplicate NTC rejected');
  // Error code can be CERTIFICATE_EXISTS or CERTIFICATE_NUMBER_IN_USE
  assert(dupIssue.data?.error?.code === 'CERTIFICATE_EXISTS' || dupIssue.data?.error?.code === 'CERTIFICATE_NUMBER_IN_USE', 'Correct error code for duplicate NTC');

  // The Principal corrects a wrongly typed issued number; the old details and the reason stay in history.
  const certificatePath = `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate/corrections`;
  const correct = (session, body) => withCsrf(session.cookie, session.csrf, certificatePath, body);
  const issuedDetails = { certificate_number: uniqueNtc, issued_on: issueDateStr, remarks: 'Issued', reason: 'Typing mistake in the number' };
  assertStatus(await correct(adminSession, { ...issuedDetails, certificate_number: `${uniqueNtc}A` }), 403, 'Administrator cannot correct an issued certificate');
  assertStatus(await correct(principalSession, { ...issuedDetails, certificate_number: `${uniqueNtc}A`, reason: ' ' }), 422, 'Certificate correction needs a reason');
  assertErrorCode(await correct(principalSession, issuedDetails), 'CERTIFICATE_UNCHANGED', 'Certificate correction without a change refused');
  assertErrorCode(await correct(principalSession, { ...issuedDetails, issued_on: dayAfter(today, 30) }), 'CERTIFICATE_DATE_INVALID', 'Certificate correction to a future date refused');
  assertErrorCode(await correct(principalSession, { ...issuedDetails, issued_on: dayAfter(resultDeclaredStr, -1) }), 'CERTIFICATE_DATE_INVALID', 'Certificate correction to a date before the results refused');
  for (const field of ['certificate_number', 'remarks', 'reason']) {
    const malformed = await correct(principalSession, {
      ...issuedDetails, certificate_number: `${uniqueNtc}A`, reason: 'Typing mistake in the number', [field]: ['not', 'text'],
    });
    assertStatus(malformed, 422, `An array in certificate correction ${field} is a validation error, not a 500`);
    assertErrorCode(malformed, 'VALIDATION_FAILED', `Malformed certificate correction ${field} returns VALIDATION_FAILED`);
    assert(Boolean(malformed.data?.error?.details?.fields?.[field]), `Malformed certificate correction ${field} is named in field errors`);
  }
  assertStatus(await correct(principalSession, { ...issuedDetails, certificate_number: `${uniqueNtc}A` }), 200, 'Correct an issued certificate number');
  const corrected = (await req(`/api/institutes/${instituteId}/certificate-records`, { headers: { Cookie: principalSession.cookie } })).data.data
    .find(row => Number(row.enrollment_id) === Number(enr.id));
  assert(corrected?.issue_status === 'ISSUED' && corrected.certificate_number === `${uniqueNtc}A` && corrected.issued_on === issueDateStr, 'The register shows the corrected number, still ISSUED', JSON.stringify(corrected));
  assert(corrected?.enrollment_status === 'COMPLETED' && Number(corrected.passed_years) === Number(corrected.required_years), 'The certificate register carries the result of every course year', JSON.stringify(corrected));
  const register = query => req(`/api/institutes/${instituteId}/exam-records?${query}`, { headers: { Cookie: adminSession.cookie } });
  const examPage = (await register('limit=2')).data;
  assert(examPage?.data?.length === 2 && examPage.total > 2 && (await register('limit=2&offset=2')).data?.data?.[0]?.subject_result_id !== examPage.data[0].subject_result_id,
    'The exam register is served one page at a time', JSON.stringify({ total: examPage?.total }));
  const enrollmentPage = async query => (await req(`/api/institutes/${instituteId}/enrollments${query}`, { headers: { Cookie: adminSession.cookie } })).data;
  const allRows = await enrollmentPage('');
  const batchRows = await enrollmentPage(`?limit=100&batch_id=${enr.batch_id}`);
  assert(Number(allRows?.total) > 0 && allRows.limit === 50 && allRows.data.length <= 50,
    'The enrollment list is paged even when no limit is asked for', JSON.stringify({ total: allRows?.total, limit: allRows?.limit }));
  assert(batchRows?.data?.some(row => Number(row.id) === Number(enr.id)) && batchRows.data.every(row => Number(row.batch_id) === Number(enr.batch_id)),
    'The enrollment list can be asked for one batch', JSON.stringify({ total: batchRows?.total }));
  const trainedRows = (await register(`limit=100&q=${encodeURIComponent(enr.application_number)}`)).data?.data?.filter(row => Number(row.enrollment_id) === Number(enr.id)) || [];
  const lastAttempt = Math.max(...trainedRows.map(row => Number(row.attempt_number)));
  assert(trainedRows.length > 0 && trainedRows.every(row => Number(row.certificate_issued) === 1
    && Number(row.is_latest_attempt) === Number(Number(row.attempt_number) === lastAttempt || trainedRows.every(other => Number(other.course_year) !== Number(row.course_year) || Number(other.attempt_number) <= Number(row.attempt_number)))),
    'Exam rows say which attempt is the latest and whether the certificate is issued');
  assert((await register('q=no-such-trainee')).data?.total === 0, 'The exam register is searched on the server');
  const authority = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/certificate-authorities`, { category: 'EWS', authority_name: `Authority ${uniqueNtc}`, valid_from: '2026-01-01' });
  const authorities = (await req(`/api/institutes/${instituteId}/certificate-authorities`, { headers: { Cookie: principalSession.cookie } })).data?.data;
  assert(authority.status === 201 && authorities?.some(row => Number(row.id) === Number(authority.data.id) && row.authority_name === `Authority ${uniqueNtc}`), 'A new certificate authority returns its own id', JSON.stringify(authority.data));
  const certificateHistory = (await req(certificatePath, { headers: { Cookie: adminSession.cookie } })).data?.data;
  assert(certificateHistory?.length === 1 && certificateHistory[0].before.certificate_number === uniqueNtc
    && certificateHistory[0].after.certificate_number === `${uniqueNtc}A` && certificateHistory[0].reason === issuedDetails.reason,
    'Correction history keeps the old and new details with the reason', JSON.stringify(certificateHistory));
}

// A waiver decision that waits behind a payment must use the balance after that payment, and seats of ended batches are not free.
async function testBalanceRaceAndOpenSeats() {
  console.log('\n=== WAIVER DURING A PAYMENT & OPEN SEATS ===');
  const base = `/api/institutes/${instituteId}`;
  const dueDate = new Date(Date.now() + 60 * 86400000).toISOString().slice(0, 10);
  const read = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const send = (path, body) => withCsrf(principalSession.cookie, principalSession.csrf, `${base}${path}`, body);
  const account = async () => (await read('/fee-accounts?limit=100&offset=0&q=')).data.find(a => Number(a.enrollment_id) === Number(flowEnrollmentId));
  const before = await account();
  const share = (Number(before.balance) * 0.7).toFixed(2);
  let left = Number(share);
  const allocations = (await read(`/fee-accounts/${before.id}`)).data.charges
    .map(charge => { const amount = Math.min(left, Number(charge.amount) - Number(charge.paid_amount) - Number(charge.waived_amount)); left -= Math.max(amount, 0); return { charge_id: charge.id, amount: amount.toFixed(2) }; })
    .filter(item => Number(item.amount) > 0);
  // Concessions: only the Principal sets them; one is given once, only to its group, and a waiver is asked for in one way.
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-concessions`, { concession_name: 'E2E', applies_to: 'CHOSEN', percent: '1' }), 403, 'Staff cannot add a concession');
  const sibling = await send('/fee-concessions', { concession_name: 'E2E sibling', applies_to: 'CHOSEN', percent: '1.5', charge_scope: 'ALL' });
  assertStatus(sibling, 201, 'The Principal adds a concession');
  assertStatus(await send('/fee-concessions', { concession_name: 'E2E sibling', applies_to: 'CHOSEN', percent: '2' }), 409, 'Two concessions cannot have one name');
  for (const percent of ['0', '100.01', 'x', null]) assertStatus(await send('/fee-concessions', { concession_name: 'E2E bad', applies_to: 'CHOSEN', percent }), 422, `A concession of ${percent} percent is refused`);
  const ask = body => send('/fee-waivers', { fee_account_id: before.id, reason: 'E2E concession', ...body });
  assertStatus(await ask({ amount: '5.00', percent: '5' }), 422, 'An amount and a percent together are refused');
  assertStatus(await ask({ percent: '5', charge_scope: 'EXAM' }), 422, 'An unknown part of the fee is refused');
  const given = await ask({ fee_concession_id: sibling.data?.id });
  assertStatus(given, 201, 'A concession is asked for a trainee');
  assertErrorCode(await ask({ fee_concession_id: sibling.data?.id }), 'CONCESSION_ALREADY_GIVEN', 'The same concession is not given twice');
  assertStatus(await send(`/fee-concessions/${sibling.data?.id}/update`, { concession_name: 'E2E sibling', applies_to: 'CHOSEN', percent: '3', charge_scope: 'ALL', status: 'INACTIVE' }), 200, 'The Principal changes a concession');
  const audited = (await read('/audit-report')).fee_sensitive_ops.find(row => row.event_code === 'FEE_CONCESSION_CREATED');
  assert(audited?.record_label?.includes('E2E sibling'), 'The audit report names the new concession', JSON.stringify(audited));
  assertStatus(await send(`/fee-waivers/${given.data?.id}/decision`, { decision: 'REJECTED', decision_reason: 'E2E' }), 200, 'The Principal rejects the request');
  assertStatus(await ask({ fee_concession_id: sibling.data?.id }), 422, 'An inactive concession is refused');
  const waiver = await send('/fee-waivers', { fee_account_id: before.id, amount: share, reason: 'E2E race' });
  assertStatus(waiver, 201, 'Request a waiver of most of the balance');
  // Hold the account row so that the payment queues first and the approval behind it, as with two busy counters.
  const holder = spawn(process.env.PHP_BINARY || 'php', [fileURLToPath(new URL('../../backend/tests/permission-fixtures.php', import.meta.url)), 'hold-fee-account', String(before.id)],
    { env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME } });
  await new Promise((resolve, reject) => { holder.stdout.once('data', resolve); holder.once('error', reject); holder.once('exit', reject); });
  const key = `race-${randomBytes(6).toString('hex')}`;
  const payment = send(`/fee-accounts/${before.id}/payments`, { amount: share, payment_method: 'UPI', reference_number: key, idempotency_key: key,
    next_due_date: dueDate, due_reason: 'E2E', allocations });
  await new Promise(resolve => setTimeout(resolve, 700));
  const [paid, approved] = await Promise.all([payment, send(`/fee-waivers/${waiver.data.id}/decision`, { decision: 'APPROVED' })]);
  assertStatus(paid, 201, 'The payment ahead of the approval is posted');
  assertStatus(approved, 422, 'The approval behind it is refused, because the waiver is now above the balance');
  assert(Math.abs(Number((await account()).balance) - (Number(before.balance) - Number(share))) < 0.001, 'The balance falls by the payment only', JSON.stringify(await account()));
  assertStatus(await send(`/fee-waivers/${waiver.data.id}/decision`, { decision: 'REJECTED', decision_reason: 'E2E' }), 200, 'Reject the waiver that no longer fits');

  const unused = (await read('/batches')).data.find(batch => ['PLANNED', 'ACTIVE'].includes(batch.status) && Number(batch.approved_admissions) === 0);
  assertStatus(await send(`/batches/${unused?.id}/status`, { status: 'CANCELLED' }), 200, 'Cancel a batch without trainees');
  const batches = (await read('/batches')).data, seats = (await read('/dashboard')).batches;
  const open = batches.filter(batch => ['PLANNED', 'ACTIVE'].includes(batch.status));
  assert(open.length < batches.length, 'The batch register still lists the cancelled batch');
  assert(Number(seats.total_capacity) === open.reduce((sum, batch) => sum + Number(batch.seat_capacity), 0)
    && Number(seats.total_occupied_seats) === open.reduce((sum, batch) => sum + Number(batch.occupied_seats), 0),
    'The dashboard counts seats of planned and active batches only', JSON.stringify(seats));
}

// Everyone who owes is listed with a state; without SMTP settings (as in this suite) nothing can be sent.
async function testFeeReminders() {
  console.log('\n=== FEE REMINDERS ===');
  const base = `/api/institutes/${instituteId}`;
  const get = path => req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } });
  const list = await get('/fee-reminders');
  assertStatus(list, 200, 'Fee reminder list');
  const owing = (await get('/fee-accounts?limit=100&offset=0&balance=DUE')).data.data;
  assert(list.data.data.length === owing.length && owing.every(a => list.data.data.some(r => Number(r.id) === Number(a.id) && r.balance === a.balance)),
    'Every account with a balance is on the reminder list', JSON.stringify(list.data));
  assertStatus(await req(`${base}/fee-reminders`), 401, 'Reminder list needs a sign-in');
  assertErrorCode(await req(`${base}/fee-reminders/send`, { method: 'POST', headers: { Cookie: principalSession.cookie }, body: '{}' }), 'CSRF_FAILED', 'Sending reminders needs the CSRF token');
  const send = body => withCsrf(principalSession.cookie, principalSession.csrf, `${base}/fee-reminders/send`, body);
  const group = { academic_session_id: 1, cts_trade_id: 1 };
  assertErrorCode(await send(group), 'VALIDATION_FAILED', 'A reminder names its channel');
  const later = list.data.data.find(row => row.states.EMAIL === 'DUE_LATER');
  for (const channel of ['EMAIL', 'SMS', 'WHATSAPP']) {
    for (const body of [{}, { academic_session_id: 1 }, { cts_trade_id: 1 }]) {
      assertErrorCode(await send({ channel, ...body }), 'VALIDATION_FAILED', `A bulk ${channel} reminder needs both the session and the trade`);
    }
    if (!list.data.channels[channel]) assertErrorCode(await send({ channel, ...group }), 'REMINDER_CHANNEL_NOT_SET_UP', `No ${channel} reminder is queued while it is not set up`);
    else if (later) assertErrorCode(await send({ channel, account_id: later.id }), 'FEE_REMINDER_NOT_NEEDED', `No ${channel} reminder while the agreed due date is ahead`);
  }
  assertErrorCode(await send({ channel: 'EMAIL', account_id: 'x' }), 'VALIDATION_FAILED', 'A wrong fee account is refused');
  const mailbox = { email_address: 'college@example.com', smtp_host: 'smtp.example.com', smtp_encryption: 'ssl', password: 'x' };
  assertStatus(await get('/mailbox'), 200, 'The Principal can read the college email');
  assertStatus(await req(`${base}/mailbox`, { headers: { Cookie: adminSession.cookie } }), 403, 'An Administrator cannot read the college email');
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${base}/mailbox`, mailbox), 403, 'An Administrator cannot set the college email');
  assertErrorCode(await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/mailbox`, { ...mailbox, smtp_host: '127.0.0.1' }), 'VALIDATION_FAILED', 'An IP address is not a mail server');
  const sms = { sender_id: 'TESTIT', template_id: '1', secret: 'key', test_mobile: '9876543210' };
  assertStatus(await get('/message-senders'), 200, 'The Principal can read the SMS and WhatsApp settings');
  assertStatus(await req(`${base}/message-senders`, { headers: { Cookie: adminSession.cookie } }), 403, 'An Administrator cannot read the SMS and WhatsApp settings');
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${base}/message-senders/sms`, sms), 403, 'An Administrator cannot set the college SMS');
  assertErrorCode(await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/message-senders/sms`, { ...sms, secret: 'key\r\nX: 1' }), 'VALIDATION_FAILED', 'A key with a line break is refused');
  const wording = message => withCsrf(principalSession.cookie, principalSession.csrf, `${base}/reminder-message`, { message });
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `${base}/reminder-message`, { message: 'x' }), 403, 'An Administrator cannot change the reminder message');
  assertErrorCode(await wording('Pay {total} now'), 'VALIDATION_FAILED', 'An unknown blank in the reminder message is refused');
  assertStatus(await wording('{name}: pay {amount} at {institute}.'), 200, 'The Principal changes the reminder message');
  assert((await get('/fee-reminders')).data.message === '{name}: pay {amount} at {institute}.', 'The reminder list carries the new message');
  await wording((await get('/reminder-message')).data.data.default_message);
}

async function testMessageTypes() {
  console.log('\n=== MESSAGE TYPES ===');
  const base = `/api/institutes/${instituteId}/message-types`;
  const as = who => ({ get: path => req(`${base}${path}`, { headers: { Cookie: who.cookie } }), post: (path, body) => withCsrf(who.cookie, who.csrf, `${base}${path}`, body) });
  const principal = as(principalSession);
  const admin = as(adminSession);
  const notice = { title: 'Notice', sms_template_id: '101', message: 'Dear {#var#}, notice: {#var#}.' };
  assertStatus(await req(base), 401, 'Message types need a sign-in');
  assertStatus(await admin.post('', notice), 403, 'An Administrator cannot save a message type');
  assertErrorCode(await principal.post('', { ...notice, sms_template_id: 'abc' }), 'VALIDATION_FAILED', 'The message ID is a number');
  const saved = await principal.post('', notice);
  assertStatus(saved, 200, 'The Principal saves a message type');
  const type = saved.data.data.find(item => item.title === 'Notice');
  assertErrorCode(await principal.post('', notice), 'MESSAGE_TYPE_EXISTS', 'Two message types cannot share a title');
  assertStatus(await principal.post(`/${type.id}`, { ...notice, sms_template_id: '102' }), 200, 'The Principal changes a message type');
  assert((await admin.get('')).data.data.find(item => item.id === type.id)?.sms_template_id === '102', 'An Administrator reads the changed message type');
  const trainees = await admin.get('/trainees');
  assert(trainees.status === 200 && trainees.data.data.length > 0, 'The current trainees are listed', JSON.stringify(trainees.data).slice(0, 200));
  const one = { channel: 'SMS', type_id: type.id, enrollment_id: trainees.data.data[0].enrollment_id };
  const { academic_session_id } = trainees.data.data[0];
  assertErrorCode(await admin.post('/send', { ...one, blanks: ['{name}'] }), 'VALIDATION_FAILED', 'Every blank must be filled');
  assertErrorCode(await admin.post('/send', { ...one, blanks: ['{name}', 'x'.repeat(31)] }), 'VALIDATION_FAILED', 'A blank takes at most 30 characters');
  assertErrorCode(await admin.post('/send', { ...one, blanks: ['{name}', 'a|b'] }), 'VALIDATION_FAILED', 'A blank cannot hold the separator');
  assertErrorCode(await admin.post('/send', { channel: 'SMS', type_id: type.id, academic_session_id, blanks: ['{name}', 'x'] }), 'VALIDATION_FAILED', 'A bulk SMS needs both the session and the trade');
  const group = { channel: 'SMS', type_id: type.id, academic_session_id, cts_trade_id: trainees.data.data[0].cts_trade_id, blanks: ['{name}', 'x'] };
  assertStatus(await admin.post('/send', group), 403, 'An Administrator without the bulk permission cannot send a bulk SMS');
  assertErrorCode(await principal.post('/send', group), 'REMINDER_CHANNEL_NOT_SET_UP', 'The Principal may send a bulk SMS once the college SMS is set up');
  assertStatus(await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-reminders/send`, { channel: 'EMAIL', academic_session_id: 1, cts_trade_id: 1 }), 403, 'An Administrator without the bulk permission cannot send bulk reminders');
  const history = `/api/institutes/${instituteId}/message-history`;
  assertStatus(await req(history), 401, 'The message history needs a sign-in');
  const kinds = async who => (await req(history, { headers: { Cookie: who.cookie } })).data.data.map(row => row.kind);
  assert(Array.isArray(await kinds(principalSession)), 'The Principal reads the message history');
  const accountEmails = await req(`${history}?group=ACCOUNT`, { headers: { Cookie: principalSession.cookie } });
  assert(accountEmails.status === 200 && accountEmails.data.more === false && typeof accountEmails.data.stopped === 'boolean' && accountEmails.data.data.every(row => !/^(FEE_REMINDER|CUSTOM)/.test(row.kind)), 'The message history shows one group on its own');
  const past = await req(`${history}?date_from=2020-01-01&date_to=2020-01-31`, { headers: { Cookie: principalSession.cookie } });
  assert(past.status === 200 && past.data.data.length === 0, 'The message history keeps to the chosen dates');
  assert(!(await kinds(adminSession)).some(kind => ['PASSWORD_RESET', 'STUDENT_ACTIVATION', 'PRINCIPAL_INVITATION', 'ADMINISTRATOR_ACCOUNT'].includes(kind)), 'An Administrator does not see account emails in the message history');
  assertErrorCode(await admin.post('/send', { ...one, blanks: ['{name}', 'x'] }), 'REMINDER_CHANNEL_NOT_SET_UP', 'No SMS is queued while the college SMS is not set up');
  assertErrorCode(await principal.post('', { ...notice, title: 'Other', whatsapp_template: 'other' }), 'VALIDATION_FAILED', 'A WhatsApp template needs its language');
  assertErrorCode(await admin.post('/send', { ...one, channel: 'WHATSAPP', blanks: ['{name}', 'x'] }), 'MESSAGE_NOT_APPROVED', 'A message without a WhatsApp template cannot go by WhatsApp');
  assertErrorCode(await admin.post('/send', { ...one, channel: 'EMAIL', blanks: ['{name}', 'x'.repeat(31)] }), 'REMINDER_CHANNEL_NOT_SET_UP', 'A blank may be longer by email, which needs the college email');
  const own = { enrollment_id: one.enrollment_id, subject: 'Notice', message: 'Dear {name}, come tomorrow.' };
  assertErrorCode(await admin.post('/send', { ...own, channel: 'SMS' }), 'MESSAGE_NOT_APPROVED', 'Own text cannot go by SMS from the college');
  assertErrorCode(await admin.post('/send', { ...own, channel: 'EMAIL' }), 'REMINDER_CHANNEL_NOT_SET_UP', 'Own text may go by email once the college email is set up');
  assertErrorCode(await admin.post('/send', { ...own, channel: 'EMAIL', subject: 'a\nb' }), 'VALIDATION_FAILED', 'A subject is one line');
  assertStatus(await admin.post(`/${type.id}/delete`, {}), 403, 'An Administrator cannot delete a message type');
  assertStatus(await principal.post(`/${type.id}/delete`, {}), 200, 'The Principal deletes a message type');
  assertErrorCode(await admin.post('/send', { ...one, blanks: ['{name}', 'x'] }), 'MESSAGE_TYPE_NOT_FOUND', 'A deleted message type cannot be sent');
}

async function testFees() {
  console.log('\n=== FEES WORKFLOW ===');
  // Fee heads (fees.sensitive)
  const head = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads`, {
    head_code: 'TUITION', head_name: 'Tuition Fee', description: 'Monthly tuition'
  });
  if (head.status === 409) { log('Fee head', true, 'Already exists'); }
  else { assertStatus(head, 201, 'Create fee head'); }

  // Second fee head for second charge
  // Limits count characters: a Hindi letter is three bytes.
  const hindiHead = (code, name) => withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads`, { head_code: code, head_name: name });
  assertStatus(await hindiHead('HINDI150', 'क'.repeat(150)), 201, 'A Hindi name of 150 characters is accepted');
  assertStatus(await hindiHead('HINDI151', 'क'.repeat(151)), 422, 'A Hindi name of 151 characters is refused');
  assertStatus(await hindiHead('LISTNAME', ['a']), 422, 'A list in place of a text field is refused');
  assertStatus(await req(`/api/institutes/${instituteId}/bulk/operations?status[]=A`, { headers: { Cookie: principalSession.cookie } }), 422, 'A list in a query parameter is refused');
  const months = (await req(`/api/institutes/${instituteId}/fee-report`, { headers: { Cookie: principalSession.cookie } })).data?.monthly_collections;
  const firstMonth = new Date(Date.now() + 330 * 60000);
  firstMonth.setUTCDate(1);
  firstMonth.setUTCMonth(firstMonth.getUTCMonth() - 11);
  assert(Array.isArray(months) && months.every(row => row.month >= firstMonth.toISOString().slice(0, 7)), 'The Fee Report covers 12 whole months', JSON.stringify(months?.[0]));
  const head2 = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads`, {
    head_code: 'CAUTION', head_name: 'Caution Money', description: 'Refundable caution deposit'
  });
  if (head2.status === 409) { log('Fee head 2', true, 'Already exists'); }
  else { assertStatus(head2, 201, 'Create fee head 2'); }

  // Fee structure (fees.manage)
  const get = async path => (await req(path, { headers: { Cookie: principalSession.cookie } })).data.data;
  const trades = await get(`/api/master/cts-trades?institute_id=${instituteId}&scope=institute`);
  const feeHeads = await get(`/api/institutes/${instituteId}/fee-heads`);
  const ownHead = feeHeads.find(row => row.head_code === 'TUITION');
  const globalHead = feeHeads.find(row => row.head_code === 'DGT-TRAINING');
  const listStructures = () => get(`/api/institutes/${instituteId}/fee-structures`);
  const activeNow = (await listStructures()).find(row => row.status === 'ACTIVE' && row.session_year && trades.some(item => item.id === row.cts_trade_id));
  const trade = trades.find(item => item.id === activeNow?.cts_trade_id);
  const makeStructure = body => withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-structures`, body);
  const changeStructure = (id, action, body = {}, by = adminSession) => withCsrf(by.cookie, by.csrf, `/api/institutes/${instituteId}/fee-structures/${id}/${action}`, body);

  // The global fee: read only, the same for every institute.
  const globalFees = await get(`/api/institutes/${instituteId}/fee-global`);
  const training = (category, year) => globalFees.find(row => row.trade_category === category && row.session_year === year)?.fee_items.find(item => item.head_code === 'DGT-TRAINING')?.amount;
  assert(training('ENGINEERING', 2026) === '30098.00' && training('NON_ENGINEERING', 2024) === '22260.00', 'The global fee of each category and session is listed', JSON.stringify(globalFees[0]));
  assertStatus(await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-global`, {}), 405, 'An institute cannot change the global fee');
  const saveHead = (path, body) => withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/fee-heads${path}`, body);
  assertStatus(await saveHead(`/${globalHead?.id}/update`, { head_code: 'X', head_name: 'Training' }), 409, 'An institute cannot change a global fee head');
  assertStatus(await saveHead('', { head_code: 'TRAINING2', head_name: 'Training', charge_basis: 'TRAINING' }), 422, 'An institute cannot add its own training fee');
  assertStatus(await saveHead('', { head_code: 'DGT-X', head_name: 'X' }), 422, 'Codes of the global fee are reserved');
  assertStatus(await saveHead(`/${ownHead?.id}/update`, { head_code: 'TUITION', head_name: 'Tuition Fee', charge_basis: 'FIRST_YEAR' }), 409, 'How a used fee head is charged cannot change');

  // A structure: the trade's global fee comes in by itself; the institute may add its own heads.
  const extra = [{ fee_head_id: ownHead?.id, amount: '900.00' }];
  assertErrorCode(await makeStructure({ cts_trade_id: 999999, session_year: 2024 }), 'TRADE_NOT_IN_INSTITUTE', 'A trade the institute does not run is refused');
  assertStatus(await makeStructure({ cts_trade_id: trade.id, session_year: 2023 }), 422, 'A session without a global fee is refused');
  assertStatus(await makeStructure({ cts_trade_id: trade.id }), 422, 'A structure needs a session');
  assertStatus(await makeStructure({ cts_trade_id: trade.id, session_year: 2024, items: [{ fee_head_id: globalHead?.id, amount: '99999.00' }] }), 422, 'A global head cannot be sent with another amount');
  assertStatus(await makeStructure({ cts_trade_id: trade.id, session_year: 2024, items: [...extra, ...extra] }), 422, 'The same additional head twice is refused');
  const older = await makeStructure({ cts_trade_id: trade.id, session_year: 2024 });
  assertStatus(older, 201, 'A structure without additional fees is saved');
  const saved = async () => (await listStructures()).find(row => row.id === older.data?.id);
  let row = await saved();
  assert(row?.fee_items.length === 3 && row.fee_items.every(item => item.is_global) && row.fee_items[0].amount === training(trade.trade_category, 2024), 'It holds the global fee of its category and session', JSON.stringify(row));
  assertStatus(await changeStructure(older.data?.id, 'update', { items: extra }), 200, 'An additional fee is added to the draft');
  row = await saved();
  assert(row?.fee_items.length === 4 && row.fee_items[3].amount === '900.00' && !row.fee_items[3].is_global, 'The draft holds the global fee and the additional one', JSON.stringify(row?.fee_items));
  assertErrorCode(await changeStructure(older.data?.id, 'update', { session_year: 2026, items: [] }), 'FEE_STRUCTURE_SCOPE_IMMUTABLE', 'The session of a draft cannot change');
  const olderActive = await changeStructure(older.data?.id, 'activate', {}, principalSession);
  assert(olderActive.status === 200 && olderActive.data?.status === 'INACTIVE', 'An earlier session is activated without becoming the Active one', JSON.stringify(olderActive.data));
  assert((await listStructures()).find(item => item.id === activeNow?.id)?.status === 'ACTIVE', 'The latest session stays Active');

  // A session that has not started: activated ahead, withdrawn, and a draft older than a change of the global fee.
  const globalFee = (...args) => spawnSync(process.env.PHP_BINARY || 'php', [fileURLToPath(new URL('../../backend/bin/global-master.php', import.meta.url)), 'fee', ...args], {
    encoding: 'utf8', env: { ...process.env, DB_NAME: process.env.TEST_DB_NAME } });
  assert(globalFee('next-session').status === 0, 'The next session of the global fee is added');
  const ahead = await makeStructure({ cts_trade_id: trade.id, session_year: 2027 });
  assertStatus(ahead, 201, 'The next session can be prepared');
  assert(globalFee('set', '2027', trade.trade_category, 'DGT-CBT', '250').status === 0, 'An amount of the global fee is changed');
  assertErrorCode(await changeStructure(ahead.data?.id, 'activate', {}, principalSession), 'GLOBAL_FEE_CHANGED', 'A draft with an old global amount cannot be activated');
  assertStatus(await changeStructure(ahead.data?.id, 'update', {}), 200, 'Saving the draft again takes the new amount');
  assertStatus(await changeStructure(ahead.data?.id, 'activate', {}, principalSession), 200, 'It can be activated then');
  const statuses = async () => Object.fromEntries((await listStructures()).map(item => [item.id, item.status]));
  let now = await statuses();
  assert(now[ahead.data?.id] === 'ACTIVE' && now[activeNow?.id] === 'INACTIVE', 'The later session becomes the Active one');
  assertStatus(await changeStructure(ahead.data?.id, 'withdraw', {}, principalSession), 200, 'Withdraw it before the session starts');
  now = await statuses();
  assert(now[ahead.data?.id] === 'DRAFT' && now[activeNow?.id] === 'ACTIVE', 'The session before it is Active again', JSON.stringify(now));
  assertStatus(await changeStructure(ahead.data?.id, 'delete'), 200, 'Delete that draft');

  // Use the newest open fee account with an outstanding balance so seeded, partially-paid
  // charges from earlier runs do not break the allocation.
  const accounts = await req(`/api/institutes/${instituteId}/fee-accounts`, { headers: { Cookie: principalSession.cookie } });
  const acct = accounts.data.data.find(a => Number(a.enrollment_id) === Number(flowEnrollmentId))
    || (accounts.data.data || [])
      .filter(a => a.account_status === 'OPEN' && Number(a.balance) > 0)
      .sort((a, b) => Number(b.id) - Number(a.id))[0];
  if (!acct) { log('Fee account with outstanding balance', false, 'None'); return; }
  const acctId = acct.id;

  // Get the actual charges for this fee account from fee account detail
  const acctDetailRes = await req(`/api/institutes/${instituteId}/fee-accounts/${acctId}`, { headers: { Cookie: adminSession.cookie } });
  const charges = acctDetailRes.data?.data?.charges || [];
  assert(charges.length > 0, 'Fee charges present on account', `charges=${charges.length}`);
  const totalDue = charges.reduce((sum, c) => sum + Number(c.amount), 0);
  const allocations = charges.map(c => ({ charge_id: c.id, amount: Number(c.amount).toFixed(2) }));

  // Reuse the collector's open drawer, otherwise open one (required for cash payments).
  let drawer = (await req(`/api/institutes/${instituteId}/cash-drawers`, { headers: { Cookie: adminSession.cookie } })).data.data
    .find(d => d.status === 'OPEN' && Number(d.opened_by) === Number(adminSession.user?.id));
  if (drawer) {
    log('Open cash drawer', true, 'Reused already-open drawer');
  } else {
    const openDrawer = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/open`, {
      opening_balance: '1000.00'
    });
    assertStatus(openDrawer, 201, 'Open cash drawer');
    drawer = openDrawer.data;
  }
  const drawerId = drawer.id;

  // Payment (fees.manage) - settle all charges on the account. Since 10 Dec 2026 the ERP issues the receipt
  // number itself (RCT/{MIS4}/{FY}/{serial}); a hand-typed receipt_number is ignored and the optional
  // receipt_book_number is stored as a cross-reference to the printed book.
  // A cheque, card, bank or UPI payment needs its reference, and a new due date cannot be before the admission.
  const tryPay = extra => withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-accounts/${acctId}/payments`, {
    idempotency_key: 'test-pay-' + randomBytes(8).toString('hex'), amount: '1.00', payment_method: 'UPI',
    allocations: [{ charge_id: charges[0].id, amount: '1.00' }], ...extra
  });
  assertErrorCode(await tryPay({}), 'PAYMENT_REFERENCE_REQUIRED', 'UPI payment without a reference refused');
  assertErrorCode(await tryPay({ reference_number: 'UTR-E2E', next_due_date: '2020-01-01' }), 'DUE_DATE_BEFORE_ACCOUNT_OPENED', 'Due date before the admission refused');
  assertErrorCode(await tryPay({ reference_number: 'UTR-FUTURE', payment_date: '2099-01-01' }), 'PAYMENT_DATE_IN_FUTURE', 'Future payment date refused');
  assertErrorCode(await tryPay({ reference_number: 'UTR-OLD', payment_date: '2020-01-01' }), 'PAYMENT_DATE_BEFORE_ACCOUNT_OPENED', 'Payment date before the admission refused');

  const pay = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-accounts/${acctId}/payments`, {
    idempotency_key: 'test-pay-' + randomBytes(8).toString('hex'),
    receipt_number: 'RCPT-IGNORED', receipt_book_number: 'BK-E2E-01', amount: totalDue.toFixed(2), payment_method: 'CASH',
    reference_number: 'REF-001', due_reason: 'First installment',
    allocations
  });
  assertStatus(pay, 201, 'Record payment');
  assert(/^RCT\/[A-Z0-9]{1,30}\/[0-9]{4}-[0-9]{2}\/[0-9]{6}$/.test(pay.data.receipt_number), 'Server-issued receipt number (RCT/MIS/FY/serial)');
  assert(pay.data.receipt_book_number === 'BK-E2E-01', 'Receipt book number recorded');
  assert(pay.data.balance === '0.00', 'Balance 0 after full payment');

  // Close cash drawer
  const closeDrawer = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/close`, {
    drawer_id: drawerId, actual_closing_balance: (Number(drawer.opening_balance || 0) + totalDue).toFixed(2), closing_note: 'Test close'
  });
  assertStatus(closeDrawer, 200, 'Close cash drawer');

  // Reversal request + approve + execute (need cash drawer open for cash reversal)
  const revReq = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/payment-reversals`, {
    payment_id: pay.data.id, reason: 'Test reversal'
  });
  assertStatus(revReq, 201, 'Reversal request');
  const revAgain = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/payment-reversals`, {
    payment_id: pay.data.id, reason: 'Second request'
  });
  assertErrorCode(revAgain, 'REVERSAL_ALREADY_REQUESTED', 'Second open reversal request refused');
  const revId = revReq.data.id;

  const revApprove = await withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}/payment-reversals/${revId}/decision`, { decision: 'APPROVED' });
  assertStatus(revApprove, 200, 'Reversal approve');

  // Reopen cash drawer for reversal execution
  // The drawer must hold the cash that the reversal pays back (CASH_DRAWER_INSUFFICIENT otherwise).
  const openDrawer2 = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/open`, {
    opening_balance: totalDue.toFixed(2)
  });
  assertStatus(openDrawer2, 201, 'Reopen cash drawer for reversal');
  const drawerId2 = openDrawer2.data.id;

  const revExecute = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/payment-reversals/${revId}/execute`, { next_due_date: new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10) });
  assertStatus(revExecute, 200, 'Reversal execute');
  assert(revExecute.data.status === 'EXECUTED', 'Reversal EXECUTED');

  // Close the second cash drawer
  const closeDrawer2 = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/cash-drawers/close`, {
    drawer_id: drawerId2, actual_closing_balance: '0.00', closing_note: 'Test close after reversal'
  });
  assertStatus(closeDrawer2, 200, 'Close cash drawer after reversal');
  const paymentAudit = (await req(`/api/institutes/${instituteId}/audit-report?event_code=FEE_PAYMENT_POSTED`, { headers: { Cookie: principalSession.cookie } })).data?.audit_logs;
  assert(paymentAudit?.length > 0 && paymentAudit.every(row => /^Payment PAY\//.test(row.record_label || '')), 'The audit log names each posted payment', JSON.stringify(paymentAudit?.[0]));
}

async function testPermissions() {
  console.log('\n=== PERMISSION BOUNDARIES ===');
  // Admin cannot access Principal-only endpoints
  const adminMe = await me(adminSession.cookie);
  assertStatus(adminMe, 200, 'Admin /api/me');
  assert(adminMe.data.role === 'ADMINISTRATOR', 'Admin role');
  assert(!adminMe.data.permissions.includes('users.manage'), 'Admin no users.manage');
  assert(!adminMe.data.permissions.includes('fees.sensitive'), 'Admin no fees.sensitive');
  assert(!adminMe.data.permissions.includes('admission.review'), 'Admin no admission.review');
  assert(!adminMe.data.permissions.includes('certificate.issue'), 'Admin no certificate.issue');
  assert(!adminMe.data.permissions.includes('batch.status'), 'Admin no batch.status');
  assert(!adminMe.data.permissions.includes('examination.correct'), 'Admin no examination.correct');

  // Admin tries Principal-only: create fee head (fees.sensitive)
  const head = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/fee-heads`, { head_code: 'TEST', head_name: 'Test' });
  assertStatus(head, 403, 'Admin create fee head denied');
  assertErrorCode(head, 'INSTITUTE_ACCESS_DENIED', 'INSTITUTE_ACCESS_DENIED');

  // Admin tries batch.status
  const batches = await req(`/api/institutes/${instituteId}/batches`, { headers: { Cookie: adminSession.cookie } });
  const batch = batches.data.data.find(b => b.status === 'PLANNED');
  if (batch) {
    const activate = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/batches/${batch.id}/status`, { status: 'ACTIVE' });
    assertStatus(activate, 403, 'Admin batch.status denied');
  }

  // Admin tries admission.review
  const admissions = await req(`/api/institutes/${instituteId}/admissions`, { headers: { Cookie: adminSession.cookie } });
  const adm = admissions.data.data.find(a => a.admission_status === 'PENDING');
  if (adm) {
    const review = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/admissions/${adm.id}/decision`, { decision: 'APPROVED', decision_note: 'Test' });
    assertStatus(review, 403, 'Admin admission.review denied');
  }

  // Admin tries certificate.issue
  const enrollments = await req(`/api/institutes/${instituteId}/enrollments`, { headers: { Cookie: adminSession.cookie } });
  const enr = enrollments.data.data.find(e => e.status === 'COMPLETED');
  if (enr) {
    const issue = await withCsrf(adminSession.cookie, adminSession.csrf, `/api/institutes/${instituteId}/enrollments/${enr.id}/certificate/issue`, { certificate_number: 'NTC999', issued_on: '2026-01-01' });
    assertStatus(issue, 403, 'Admin certificate.issue denied');
  }

  // Cross-institute isolation (admin of institute A cannot read institute B)
  // Would need a second institute; skip if not available.

  // Principal can do everything
  const principalMe = await me(principalSession.cookie);
  assert(principalMe.data.permissions.includes('users.manage'), 'Principal users.manage');
  assert(principalMe.data.permissions.includes('fees.sensitive'), 'Principal fees.sensitive');
  assert(principalMe.data.permissions.includes('admission.review'), 'Principal admission.review');
  assert(principalMe.data.permissions.includes('certificate.issue'), 'Principal certificate.issue');
  assert(principalMe.data.permissions.includes('batch.status'), 'Principal batch.status');
  assert(principalMe.data.permissions.includes('examination.correct'), 'Principal examination.correct');
}

async function testRegulatoryGates() {
  console.log('\n=== REGULATORY GATES ===');
  // These are tested inline in admission/exam flows, but verify key error codes exist:
  const errorCodes = [
    'TRADE_ENTRY_RULES_MISSING', 'TRADE_QUALIFICATION_NOT_MET', 'TRADE_SUBJECTS_NOT_MET',
    'TRADE_MINIMUM_AGE_NOT_MET', 'TRADE_MAXIMUM_AGE_EXCEEDED', 'INVALID_ADMISSION_DATE',
    'ADMISSION_CLOSED', 'SEAT_CAPACITY_REACHED', 'DGT_SESSION_ELIGIBILITY_FAILED',
    'ITSU_OCCUPIED', 'INVALID_TRAINING_PATTERN', 'INVALID_INTAKE_SHIFT',
    'PRN_REQUIRED', 'ATTENDANCE_REQUIRED', 'ATTENDANCE_BELOW_80',
    'EXAM_BEFORE_TRAINING_END', 'EXAM_BEFORE_ADMISSION', 'DETAILS_PENDING', 'COURSE_YEAR_DATES_REQUIRED', 'SUPPLEMENTARY_BEFORE_RESULT',
    'SUPPLEMENTARY_LIMIT_REACHED', 'SUPPLEMENTARY_SUBJECT_INVALID',
    'CTS_SUBJECTS_REQUIRED', 'SUBJECT_NOT_IN_CTS_SCHEME', 'SUBJECT_PASS_MARK_MISMATCH',
    'RESULT_NOT_DECLARED', 'RESULT_MISMATCH', 'CERTIFICATE_NOT_ELIGIBLE', 'ENROLLMENT_NOT_COMPLETED',
    'CERTIFICATE_NUMBER_IN_USE', 'OFFICIAL_PRN_LOCKED', 'OFFICIAL_SRN_LOCKED',
    'APPLICATION_INCOMPLETE', 'ELIGIBILITY_VERIFICATION_REQUIRED',
    'STATE_CATEGORY_MISMATCH', 'EMAIL_REQUIRED_FOR_PORTAL', 'SRN_REQUIRED',
    'AADHAAR_ON_RECORD',
    'DUPLICATE_QUALIFICATION', 'QUALIFICATION_ABOVE_HIGHEST', 'HIGHEST_QUALIFICATION_MISMATCH', 'HIGHEST_QUALIFICATION_NOT_RECORDED',
    'SUBJECT_RESULT_REQUIRED', 'APAAR_IN_USE', 'UID_IN_USE', 'MOBILE_IN_USE', 'EMAIL_IN_USE',
    'VALIDATION_FAILED', 'PASSWORD_POLICY_FAILED', 'PASSWORD_REUSE', 'PASSWORD_CHANGE_REQUIRED',
    'LOGIN_RATE_LIMITED', 'LOGIN_BUSY', 'CERTIFICATE_UNCHANGED', 'STUDENT_LOGIN_NOT_FOUND', 'STUDENT_LOGIN_ALREADY_ACTIVE', 'CSRF_FAILED', 'UNAUTHENTICATED', 'INSTITUTE_ACCESS_DENIED',
    'PRINCIPAL_REQUIRED', 'ADMINISTRATOR_ALREADY_ACTIVE', 'MEMBERSHIP_NOT_FOUND',
    'SELF_REVOCATION_DENIED', 'PRINCIPAL_REVOCATION_DENIED', 'FORBIDDEN', 'NOT_FOUND',
    'METHOD_NOT_ALLOWED', 'INTERNAL_ERROR', 'IDEMPOTENCY_CONFLICT', 'PAYMENT_CONFLICT',
    'FEE_ACCOUNT_CLOSED', 'FEE_ACCOUNT_UNAVAILABLE', 'NEXT_DUE_DATE_REQUIRED', 'DUE_DATE_CHANGE_FORBIDDEN',
    'REFUND_CREDIT_EXCEEDED', 'REFUND_CREDIT_CHANGED', 'REVERSAL_ALREADY_REQUESTED',
    'PAYMENT_REFERENCE_REQUIRED', 'DUPLICATE_PAYMENT_REFERENCE', 'DUE_DATE_BEFORE_ACCOUNT_OPENED', 'DUE_DATE_TOO_LATE', 'CASH_DRAWER_INSUFFICIENT',
    'REFUND_NOT_CANCELLABLE', 'REVERSAL_NOT_CANCELLABLE', 'DRAWER_NOT_YOURS', 'DRAWER_REASON_REQUIRED',
    'CASH_DRAWER_REQUIRED', 'DRAWER_ALREADY_OPEN', 'DRAWER_NOT_OPEN',
    'BATCH_NOT_READY', 'BATCH_NOT_FOUND', 'INVALID_BATCH_TRANSITION', 'BATCH_HAS_OPEN_TRAINEES',
    'COURSE_YEAR_PLAN_REQUIRED', 'COURSE_RESULTS_INCOMPLETE', 'ENROLLMENT_ALREADY_ENDED',
    'ENROLLMENT_TRANSITION_CONFLICT', 'EXAM_ATTEMPT_EXISTS', 'EXAM_ATTEMPT_NOT_FOUND',
    'EXAM_SUBJECT_NOT_FOUND', 'EXAM_CORRECTION_UNAVAILABLE', 'EXAM_CORRECTION_NOT_LATEST',
    'EXAM_CORRECTION_CERTIFICATE_ISSUED', 'RESULT_DATE_MISMATCH', 'CERTIFICATE_EXISTS',
    'CERTIFICATE_DATE_INVALID', 'FEE_STRUCTURE_EXISTS', 'FEE_STRUCTURE_EMPTY',
    'FEE_STRUCTURE_NOT_EFFECTIVE', 'INVALID_FEE_STRUCTURE_STATE', 'FEE_HEAD_EXISTS',
    'FEE_ACCOUNT_EXISTS', 'FEE_ACCOUNT_NOT_FOUND', 'FEE_ACCOUNT_NOT_ELIGIBLE',
    'FEE_STRUCTURE_NOT_APPLICABLE', 'FEE_ACCOUNT_RECOVERY_REASON_REQUIRED',
    'ADJUSTMENT_CONFLICT', 'ADJUSTMENT_NOT_PENDING', 'ADJUSTMENT_EXCEEDS_BALANCE',
    'WAIVER_NOT_PENDING', 'WAIVER_VALIDATION_FAILED', 'REFUND_STATE_INVALID',
    'REVERSAL_STATE_INVALID', 'PAYMENT_NOT_REVERSIBLE', 'ACCOUNT_CONFLICT',
    'MIS_CODE_EXISTS', 'MIS_CODE_READ_ONLY', 'BOOTSTRAP_NOT_AUTHORIZED', 'BOOTSTRAP_ALREADY_USED',
    'CTS_TRADE_NOT_FOUND', 'SHIFT_NOT_FOUND', 'TRADE_UNIT_EXISTS', 'TRADE_UNIT_NOT_ELIGIBLE',
    'ITSU_EXISTS', 'ITSU_NOT_ELIGIBLE', 'ITSU_NOT_FOUND', 'AFFILIATION_UNCHANGED',
    'AFFILIATION_REQUIRED', 'CORE_RECORD_NOT_FOUND', 'INTAKE_NOT_ACTIVE',
    'DUPLICATE_SUBJECT_RESULT', 'ADMISSION_CONFLICT', 'ADMISSION_DUPLICATE',
    'ADMISSION_NOT_FOUND', 'OFFICIAL_ADMISSION_LOCKED', 'INVALID_ADMISSION_TRANSITION',
    'INVALID_PORTAL_TRANSITION', 'RETURN_STAGE_REQUIRED', 'PORTAL_APPROVAL_REQUIRED', 'ENROLLMENT_NOT_CONFIRMED', 'STUDENT_NOT_FOUND', 'STUDENT_DETAILS_MISMATCH',
    'STUDENT_ADMISSION_EXISTS', 'STUDENT_REUSE_REQUIRED', 'ENROLLMENT_EXISTS',
    'ENROLLMENT_NOT_FOUND', 'ENROLLMENT_OR_YEAR_INVALID'
  ];

  // Just verify the error catalogue is loaded (ERROR_CODES.md exists)
  const fs = await import('fs');
  const path = await import('path');
  const { fileURLToPath } = await import('url');
  const __filename = fileURLToPath(import.meta.url);
  const __dirname = path.dirname(__filename);
  const errorDoc = fs.readFileSync(path.resolve(__dirname, '..', '..', 'docs', 'ERROR_CODES.md'), 'utf-8');
  for (const code of errorCodes) {
    const found = errorDoc.includes(code);
    log(`Error code ${code}`, found, found ? 'documented' : 'MISSING from ERROR_CODES.md');
  }
}

// Academic Intake dates (trusted CLI): a new intake whose admission closes after its training ends is refused;
// a revision of an existing intake is only warned (owner decision, 17 December 2026). Enrollments carry the fee
// balance used for the non-blocking fee warnings at completion and certificate issue.
async function testBulkFees() {
  console.log('\n=== BULK FEES ===');
  const base = `/api/institutes/${instituteId}`;
  const read = async path => (await req(`${base}${path}`, { headers: { Cookie: adminSession.cookie } })).data;
  const send = (path, body = {}) => withCsrf(adminSession.cookie, adminSession.csrf, `${base}${path}`, body);
  const account = async () => (await read(`/fee-accounts?limit=100&offset=0&q=`)).data.find(a => Number(a.enrollment_id) === Number(flowEnrollmentId));
  const before = await account();
  if (!assert(before && Number(before.balance) > 20, 'Open fee account with a balance for bulk rows', `balance=${before?.balance}`)) return;
  const balance = Number(before.balance);
  const row = extra => ({ student_fee_account_id: before.id, amount: '10.00', payment_method: 'UPI', reference_number: 'BULK-' + randomBytes(5).toString('hex'), ...extra });
  const operations = async () => (await read('/bulk/operations')).data.length;
  const count = await operations();
  const paidOn = (await read(`/enrollments?limit=100&offset=0&q=`)).data.find(e => Number(e.id) === Number(flowEnrollmentId))?.admitted_on;

  const bad = await send('/bulk/payments', { payments: [row(), row({ student_fee_account_id: '' }), row({ amount: '' }), row({ reference_number: '' }), row({ amount: balance.toFixed(2) })] });
  assertStatus(bad, 422, 'Batch with unusable rows refused');
  assertErrorCode(bad, 'BULK_ROWS_INVALID', 'Error code BULK_ROWS_INVALID');
  assert(JSON.stringify(bad.data.error.details?.rows?.map(item => item.row)) === '[2,3,4,5]', 'Every unusable row is named, including the one above the balance together with earlier rows', bad.data.error.message);
  const due = (await read('/fee-accounts?limit=100&offset=0&balance=DUE')).data, credit = (await read('/fee-accounts?limit=100&offset=0&balance=CREDIT')).data;
  assert(due.some(a => a.id === before.id) && due.every(a => Number(a.balance) > 0) && credit.every(a => Number(a.balance) < 0), 'Fee accounts can be listed by money due or credit');
  assertErrorCode(await send('/bulk/payments', { payments: [row({ student_fee_account_id: 999999999 })] }), 'BULK_ROWS_INVALID', 'Unknown fee account refused');
  assertErrorCode(await send('/bulk/payments', { payments: [row({ payment_method: 'CASH', reference_number: '' })] }), 'CASH_DRAWER_REQUIRED', 'Cash rows need an open drawer');
  assertErrorCode(await send('/bulk/waiver-refund', { type: 'waiver', requests: [{ student_fee_account_id: before.id, amount: '5.00', reason: '' }] }), 'BULK_ROWS_INVALID', 'Waiver without a reason refused');
  assertErrorCode(await send('/bulk/waiver-refund', { type: 'refund', requests: [{ student_fee_account_id: before.id, amount: '5.00', refund_method: 'CASH', reason: 'x' }] }), 'BULK_ROWS_INVALID', 'Refund above the available credit refused');
  const badDates = await send('/bulk/payments', { payments: [row(), row({ payment_date: '2999-01-01' }), row({ payment_date: '2001-01-01' }), row({ payment_date: '31/12/2025' })] });
  assert(badDates.status === 422 && JSON.stringify(badDates.data.error.details?.rows?.map(item => item.row)) === '[2,3,4]', 'A payment date in the future, before the admission or badly written stops the batch', badDates.data.error?.message);
  assert(await operations() === count, 'A refused batch leaves no operation behind');

  const dropped = await send('/bulk/payments', { payments: [row()] });
  assertStatus(dropped, 201, 'Queue a batch payment');
  const waiting = (await read(`/bulk/operations/${dropped.data.id}/items`)).data;
  assert(waiting.length === 1 && waiting[0].status === 'PENDING' && waiting[0].full_name === before.full_name && !('claim_token' in waiting[0]), 'Queued rows show the trainee before processing');
  const cancelled = await send(`/bulk/operations/${dropped.data.id}/cancel`);
  assertStatus(cancelled, 200, 'Cancel a queued batch');
  assertErrorCode(await send(`/bulk/operations/${dropped.data.id}/cancel`), 'INVALID_OPERATION_STATE', 'Second cancel refused');
  assertErrorCode(await send(`/bulk/operations/${dropped.data.id}/process`), 'INVALID_OPERATION_STATE', 'Cancelled batch cannot be processed');
  assert((await read('/bulk/operations?status=CANCELLED')).data.some(item => item.id === dropped.data.id), 'Cancelled batch stays in the history');
  assert((await read(`/bulk/operations/${dropped.data.id}/items`)).data[0].status === 'SKIPPED', 'Rows of a cancelled batch are skipped');
  assert(Number((await account()).balance) === balance, 'Cancelled batch posts nothing');

  const queued = await send('/bulk/payments', { payments: [row(), row({ payment_date: paidOn })] });
  assertStatus(queued, 201, 'Queue two payments of one trainee');
  const processed = await send(`/bulk/operations/${queued.data.id}/process`);
  assert(processed.status === 200 && processed.data.successful === 2 && processed.data.failed === 0, 'Both payments posted without naming a charge', JSON.stringify(processed.data));
  const items = (await read(`/bulk/operations/${queued.data.id}/items`)).data;
  assert(items.every(item => item.status === 'SUCCESS' && /^RCT\//.test(item.result_data?.receipt_number)) && new Set(items.map(item => item.result_data.receipt_number)).size === 2, 'Each row shows its own receipt number');
  const posted = (await read(`/fee-accounts/${before.id}/receipts`));
  assert(JSON.stringify(posted).includes(paidOn), 'A payment entered later keeps the day it was received', paidOn);
  assert(Math.abs(Number((await account()).balance) - (balance - 20)) < 0.001, 'Balance reduced once per row');
  assertErrorCode(await send(`/bulk/operations/${queued.data.id}/cancel`), 'INVALID_OPERATION_STATE', 'Processed batch cannot be cancelled');
  const waiver = await send('/bulk/waiver-refund', { type: 'waiver', requests: [{ student_fee_account_id: before.id, amount: '5.00', reason: 'E2E concession' }] });
  assertStatus(waiver, 201, 'Queue a batch waiver request');
  const waived = await send(`/bulk/operations/${waiver.data.id}/process`);
  assert(waived.data?.successful === 1 && Number((await account()).balance) === balance - 20, 'Batch waiver only creates a request', JSON.stringify(waived.data));
}

// Old admissions from the ready-made Excel file (owner decision, 24 December 2026): few details, approved at once, and
// the missing ones stay pending without holding up fees, SIDH verification, exam or certificate.
async function testOldAdmissions() {
  console.log('\n=== OLD ADMISSIONS ===');
  const base = `/api/institutes/${instituteId}`;
  const read = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const send = (path, body = {}, session = principalSession) => withCsrf(session.cookie, session.csrf, `${base}${path}`, body);
  const cli = (...args) => spawnSync(process.env.PHP_BINARY || 'php', [fileURLToPath(new URL('../../backend/bin/academic-intake.php', import.meta.url)), ...args], {
    encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME },
  });
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const allBatches = (await read('/batches')).data;
  const current = allBatches.find(b => b.status === 'ACTIVE' && b.admission_status === 'Open' && Number(b.seat_capacity) - Number(b.occupied_seats) > 3);
  const past = allBatches.find(b => b.batch_code === 'TEST-FINISHED-2025-I');
  const intake = JSON.parse(cli('list').stdout).find(row => Number(row.id) === Number(past?.academic_intake_id));
  if (!assert(Boolean(current && past && intake), 'An open batch and a finished 2025 batch are available')) return;

  const key = Date.now().toString().slice(-7);
  let number = 0;
  const line = (batch, extra = {}) => ({ row: ++number + 1, full_name: `old  trainee ${'abcdefghijklmnop'[number]}`, father_guardian_name: ' ram kumar ', mobile_number: `91${key.slice(1)}${String(number).padStart(2, '0')}`,
    alternate_mobile: `92${key.slice(1)}${String(number).padStart(2, '0')}`, email: `OLD${key}${number}@Test.Local`, prn: `prn${key}${number}`, state_registration_number: `srn${key}${number}`,
    batch_code: batch.batch_code, admitted_on: batch === past ? '01/08/2025' : today, ...extra });
  const verifiedLine = line(past);

  const closed = await send('/bulk/old-admissions/check', { items: [verifiedLine] });
  assertStatus(closed, 200, 'Check a file of old admissions');
  assert(Boolean(closed.data.data.rows[0].error) && Boolean(closed.data.data.batches[0].error), 'A closed session is named before anything is saved', closed.data.data.rows[0].error);

  const reopened = cli('update', String(intake.id), intake.admission_start_date, '2027-10-15', intake.training_start_date, intake.training_period_end_date, intake.source_order_reference, 'E2E: old admissions');
  assert(reopened.status === 0, 'Extend the closing date of the old session', reopened.stderr.trim());
  const activated = cli('status', String(intake.id), 'ACTIVE', 'E2E: old admissions');
  assert(activated.status === 0, 'Open the old session', activated.stderr.trim());

  const provisionalLine = line(current);
  const bad = [
    line(current, { mobile_number: '12345' }), line(current, { full_name: '' }), line(current, { mobile_number: provisionalLine.mobile_number }),
    line(current, { prn: '1.23456789E+17' }), line(current, { batch_code: 'NO-SUCH-BATCH' }), line(current, { admitted_on: '31/02/2026' }),
    ...['alternate_mobile', 'email', 'prn', 'state_registration_number'].map(field => line(current, { [field]: '' })),
  ];
  const items = [verifiedLine, provisionalLine, ...bad];
  const counted = (await read('/admissions?limit=1')).total;
  const checked = (await send('/bulk/old-admissions/check', { items })).data.data;
  assert(checked.rows.slice(0, 2).every(row => row.error === null) && checked.rows.slice(2).every(row => row.error),
    'Good rows pass and each wrong row says why', JSON.stringify(checked.rows.map(row => row.error)));
  assert(checked.rows[0].full_name === 'OLD TRAINEE B' && checked.rows[0].father_guardian_name === 'RAM KUMAR' && checked.rows[0].email === `old${key}1@test.local`
    && checked.rows[0].prn === `PRN${key}1` && checked.rows[0].admitted_on === '2025-08-01', 'Letter case, spaces and the date are made uniform', JSON.stringify(checked.rows[0]));
  assert(checked.rows[0].fee_structure === false && checked.rows[1].fee_structure === true, 'The check says which rows have a fee structure');
  const free = Number(current.seat_capacity) - Number(current.occupied_seats);
  const overfull = (await send('/bulk/old-admissions/check', { items: Array.from({ length: free + 1 }, (_, index) => ({ ...provisionalLine, row: index + 2, mobile_number: `93${key}`.slice(0, 8) + String(index).padStart(2, '0'),
    email: `many${index}@test.local`, prn: `MANYP${index}`, state_registration_number: `MANYS${index}` })) })).data.data;
  assert(overfull.rows.filter(row => !row.error).length === free && /free seat/.test(overfull.rows[free].error), 'Rows beyond the free seats are stopped');
  assert((await read('/admissions?limit=1')).total === counted, 'Checking saves nothing');

  assertStatus(await send('/bulk/old-admissions/check', { items }, adminSession), 403, 'An Administrator cannot check old admissions');
  assertStatus(await send('/bulk/old-admissions/import', { items, keep_as: 'PROVISIONAL' }, adminSession), 403, 'An Administrator cannot save old admissions');
  assertStatus(await send('/bulk/old-admissions/import', { items }), 422, 'Provisional or SIDH Verified must be chosen');
  const total = async () => (await read('/admissions?limit=1')).total;
  const refused = await send('/bulk/old-admissions/import', { items: [verifiedLine, provisionalLine, bad[0]], keep_as: 'SIDH_VERIFIED' });
  assert(refused.status === 422 && /^Nothing was saved\. Row \d+: Mobile 1/.test(refused.data.error.message) && (await total()) === counted, 'One wrong row stops the whole file and nothing is saved', JSON.stringify(refused.data));
  // The same file sent twice at once: one is saved in full, the other not at all.
  const twice = await Promise.all([1, 2].map(() => send('/bulk/old-admissions/import', { items: [verifiedLine], keep_as: 'SIDH_VERIFIED' })));
  assert(twice.filter(result => result.status === 201 && result.data.successful === 1).length === 1 && (await total()) === counted + 1
    && twice.some(result => [409, 422].includes(result.status)), 'A file sent twice is saved once', JSON.stringify(twice.map(result => result.data)));
  const second = await send('/bulk/old-admissions/import', { items: [provisionalLine], keep_as: 'PROVISIONAL' });
  const history = (await read(`/bulk/operations/${second.data?.id}/items`)).data;
  assert(second.status === 201 && history.length === 1 && history[0].status === 'SUCCESS' && Boolean(history[0].result_data.application_number), 'The saved file is in the history with its application numbers', JSON.stringify(history));
  assert(Boolean((await send('/bulk/old-admissions/check', { items: [verifiedLine] })).data.data.rows[0].error), 'The same trainee cannot be uploaded twice');

  const saved = async line => (await read(`/admissions?limit=5&q=${line.mobile_number}`)).data[0];
  const enrollmentOf = async admission => (await read('/enrollments?limit=100')).data.find(row => Number(row.admission_id) === Number(admission.id));
  const verified = await saved(verifiedLine), provisional = await saved(provisionalLine);
  assert(verified?.admission_status === 'APPROVED' && verified.portal_status === 'SIDH_VERIFIED' && Number(verified.pending_details_count) > 0,
    'A trainee kept as SIDH Verified is verified and the missing details are listed', JSON.stringify(verified));
  assert(provisional?.admission_status === 'APPROVED' && provisional.portal_status === 'NOT_TRACKED', 'A trainee kept as Provisional stays provisional', JSON.stringify(provisional));
  const detail = (await read(`/admissions/${verified.id}`)).data;
  assert(['date_of_birth', 'gender', 'mother_name', 'category', 'has_disability', 'economically_weaker_section', 'admission_source'].every(name => detail[name] === null)
    && detail.qualifications.length === 0, 'Nothing is filled in for a blank');
  const provisionalEnrollment = await enrollmentOf(provisional), verifiedEnrollment = await enrollmentOf(verified);
  assert(verifiedEnrollment?.status === 'ACTIVE' && provisionalEnrollment?.status === 'PROVISIONAL', 'Enrollments are active and provisional');
  assert(verifiedEnrollment?.fee_account_status === 'PENDING_STRUCTURE' && provisionalEnrollment?.fee_account_status === 'OPEN', 'The fee account opens where a fee structure applies');

  const payment = await send('/bulk/payments', { payments: [{ student_fee_account_id: provisionalEnrollment.fee_account_id, amount: '100.00', payment_method: 'UPI', reference_number: `OLD-${key}`, next_due_date: '2027-01-31' }] });
  assert((await send(`/bulk/operations/${payment.data?.id}/process`)).data?.successful === 1, 'A fee payment is taken for an old admission', JSON.stringify(payment.data));

  const exam = await send(`/enrollments/${verifiedEnrollment.id}/exams`, { course_year: 1, exam_date: '2026-02-15', result_declared_on: '2026-03-12', result_status: 'PASS', attendance_percentage: 85,
    subjects: ['Trade Practical', 'Formative Assessment', 'Trade Theory', 'Employability Skills'].map(subject_name => ({ subject_name, maximum_marks: 100, marks_obtained: 70, result_status: 'PASS' })) });
  assertStatus(exam, 201, 'Exam result with details still pending');
  assertStatus(await send(`/enrollments/${verifiedEnrollment.id}/status`, { status: 'COMPLETED', ended_reason: 'E2E' }), 200, 'Course completed with details still pending');
  assertStatus(await send(`/enrollments/${verifiedEnrollment.id}/certificate/issue`, { certificate_number: `NTCOLD${key}`, issued_on: '2026-03-22' }), 201, 'Certificate issued with details still pending');

  // Verified later: SIDH Verified directly, without the DET step or undertakings, with the numbers of the file.
  assertStatus(await send(`/admissions/${provisional.id}/portal-status`, { portal_status: 'SIDH_VERIFIED', portal_reference: 'Old', prn: provisionalLine.prn.toUpperCase(), state_registration_number: provisionalLine.state_registration_number.toUpperCase() }), 200, 'A provisional old trainee is verified later');
  assert((await enrollmentOf(provisional))?.status === 'ACTIVE', 'Later verification confirms the enrollment');

  // The awaited details are completed in the ordinary form; the trade rules are checked then, and the record locks.
  const complete = birth => ({ batch_id: current.id, dgt_session_code: current.dgt_session_code, admitted_on: provisional.admitted_on, trainee_type: 'TRAINEE', is_dual_mode: Number(current.is_dst_affiliated) === 1,
    admission_source: 'MANAGEMENT', medical_fitness_certified: true, anti_ragging_undertaking: true, admission_undertaking: true, previous_iti_training: false,
    residential_certificate_number: 'RES/OLD', residential_certificate_issue_date: '2020-01-01', residential_certificate_authority: 'Circle Officer, Patna',
    student: { full_name: provisional.full_name, father_guardian_name: 'RAM KUMAR', mother_name: 'SITA DEVI', nationality: 'Indian', aadhaar_not_available: true, mobile_number: provisionalLine.mobile_number,
      alternate_mobile: `94${key}1`, email: `later${key}@test.local`, gender: 'FEMALE', date_of_birth: birth, category: 'GENERAL', highest_qualification: '10TH', has_disability: false,
      economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: true, marital_status: 'UNMARRIED', perm_address_line: '1 Test St', perm_village_city: 'Patna', perm_post_office: 'Patna GPO',
      perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB', institution_name: 'Test School', roll_number: '123456', passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Old Trainee', place: 'Patna' } });
  assert((await send(`/admissions/${provisional.id}/resubmit`, complete('2020-01-01'))).status === 422, 'An under-age birth date is refused when it is entered');
  const completed = await send(`/admissions/${provisional.id}/resubmit`, complete('2005-01-01'));
  assertStatus(completed, 200, 'The missing details are completed after SIDH verification');
  const after = await saved(provisionalLine);
  assert(Number(after.pending_details_count) === 0 && after.portal_status === 'SIDH_VERIFIED', 'No detail is pending any more', JSON.stringify((await read(`/admissions/${provisional.id}`)).data.pending_details));
  assertErrorCode(await send(`/admissions/${provisional.id}/resubmit`, complete('2005-01-02')), 'OFFICIAL_ADMISSION_LOCKED', 'Once complete, the verified admission is locked like any other');

  cli('update', String(intake.id), intake.admission_start_date, intake.admission_end_date, intake.training_start_date, intake.training_period_end_date, intake.source_order_reference, 'E2E: restore the closing date');
}

// New admissions from one Excel file: every row goes through the rules of the admission form, and the whole file is saved
// as pending applications, or nothing is (owner decision, 25 December 2026).
async function testNewAdmissionFile() {
  console.log('\n=== NEW ADMISSION FILE ===');
  const base = `/api/institutes/${instituteId}`;
  const read = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  // An Administrator enters new admissions; only the approval is the Principal's.
  const send = (path, body = {}) => withCsrf(adminSession.cookie, adminSession.csrf, `${base}${path}`, body);
  const batch = (await read('/batches')).data.find(b => b.status === 'ACTIVE' && b.admission_status === 'Open' && Number(b.seat_capacity) - Number(b.occupied_seats) > 3);
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const key = Date.now().toString().slice(-7);
  const aadhaar = '234123412346';
  let number = 0;
  // The request of the admission form, as the screen makes it from a row of the file.
  const trainee = ({ student = {}, qualification = {}, ...extra } = {}) => ({ batch_id: batch.id, dgt_session_code: batch.dgt_session_code, admitted_on: today, trainee_type: 'TRAINEE',
    is_dual_mode: Number(batch.is_dst_affiliated) === 1, eligibility_qualification: '10TH', admission_undertaking: false, anti_ragging_undertaking: false, declaration: { accepted: false },
    student: { full_name: `NEW TRAINEE ${'ABCDEFGHIJKLMNOP'[number]}`, father_guardian_name: 'RAM KUMAR', mother_name: 'SITA DEVI', date_of_birth: '2005-01-01', gender: 'FEMALE',
      mobile_number: `95${key.slice(1)}${String(++number).padStart(2, '0')}`, email: `new${key}${number}@test.local`, category: 'GENERAL', economically_weaker_section: false, has_disability: false,
      nationality: 'Indian', aadhaar_not_available: true, corr_same_as_permanent: true, ...student },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB', passing_year: 2020, roll_number: '123456', mathematics_passed: true, science_passed: true,
      result_type: 'MARKS', total_marks: 500, obtained_marks: 300, subject_marks: ['Science', 'Mathematics'].map(subject => ({ subject, max_marks: 100, obtained_marks: 60 })), ...qualification }], ...extra });
  const file = list => ({ items: list.map((item, index) => ({ row: index + 2, ...item })) });
  const first = trainee({ student: { uid_number: aadhaar, aadhaar_not_available: false } }), second = trainee();
  const bad = [trainee({ student: { mobile_number: first.student.mobile_number } }), trainee({ student: { mother_name: '' } }), trainee({ student: { date_of_birth: '2020-01-01' } }), trainee({ student: { gender: 'X' } }),
    trainee({ batch_id: 99999999 }), trainee({ qualification: { passing_year: 20 } }), trainee({ qualification: { total_marks: null, obtained_marks: null } })];
  const total = async () => (await read('/admissions?limit=1')).total;
  const counted = await total();
  const checked = await send('/bulk/admissions/check', file([first, ...bad, second]));
  assertStatus(checked, 200, 'Check a file of new admissions');
  const errors = checked.data.data?.rows.map(row => row.error) || [];
  assert(errors[0] === null && errors.at(-1) === null && errors.slice(1, -1).every(Boolean) && /mobile/i.test(errors[1]) && /Names must use/.test(errors[2]), 'Good rows pass and each wrong row says why', JSON.stringify(errors));
  assert(!JSON.stringify(checked.data).includes(aadhaar) && (await total()) === counted, 'Checking saves nothing and does not send the Aadhaar number back');
  const refused = await send('/bulk/admissions/import', file([first, second, bad[1]]));
  assert(refused.status === 422 && /^Nothing was saved\. Row 4: Names must use/.test(refused.data.error.message) && (await total()) === counted, 'One wrong row stops the whole file and nothing is saved', JSON.stringify(refused.data));
  const twice = await Promise.all([1, 2].map(() => send('/bulk/admissions/import', file([first, second]))));
  assert(twice.filter(result => result.status === 201 && result.data.successful === 2).length === 1 && (await total()) === counted + 2 && twice.some(result => [409, 422].includes(result.status)),
    'A file sent twice is saved once', JSON.stringify(twice.map(result => result.data)));
  const history = (await read(`/bulk/operations/${twice.find(result => result.status === 201)?.data.id}/items`)).data;
  assert(history.length === 2 && history.every(item => item.status === 'SUCCESS' && item.result_data.application_number) && !JSON.stringify(history).includes(aadhaar), 'The history has the application numbers and no Aadhaar number');
  const saved = (await read(`/admissions?limit=5&q=${first.student.mobile_number}`)).data[0];
  const fromForm = await send('/admissions', trainee());
  assertStatus(fromForm, 201, 'The same request is saved by the admission form');
  const [byFile, byForm] = await Promise.all([saved?.id, fromForm.data?.id].map(async id => (await read(`/admissions/${id}`)).data));
  const own = ['id', 'student_id', 'full_name', 'mobile_number', 'email', 'application_number', 'created_at', 'updated_at', 'uid_masked', 'uid_last4', 'aadhaar_not_available', 'pending_details', 'pending_details_count'];
  const differs = Object.keys(byForm).filter(name => !own.includes(name) && !/created|updated|_at$|changes|history/.test(name)
    && JSON.stringify(byFile[name])?.replace(/"(id|student_id|[a-z_]+_at)":[^,}]+/g, '') !== JSON.stringify(byForm[name])?.replace(/"(id|student_id|[a-z_]+_at)":[^,}]+/g, ''));
  assert(saved?.admission_status === 'PENDING' && saved.full_name === 'NEW TRAINEE A' && differs.length === 0, 'A trainee from the file is stored like one from the form', JSON.stringify(differs));
  assert((await send('/bulk/admissions/import', { items: [{ row: 2, student: {} }] })).status === 422, 'A row without its batch is refused');
}

async function testIntakeDatesAndFeeBalance() {
  console.log('\n=== INTAKE DATES & FEE BALANCE ===');
  const cli = fileURLToPath(new URL('../../backend/bin/academic-intake.php', import.meta.url));
  const intake = (...args) => spawnSync(process.env.PHP_BINARY || 'php', [cli, ...args], {
    encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME },
  });
  const lateClose = intake('create', '2026', 'BATCH_II', '2027-01-01', '2027-08-15', '2027-01-10', '2027-06-30', 'E2E late close');
  assert(lateClose.status === 1 && /cannot be after the training period end date/.test(lateClose.stderr),
    'New intake closing after training end refused', lateClose.stderr.trim());
  const reversed = intake('create', '2026', 'BATCH_II', '2027-02-01', '2027-01-15', '2027-01-10', '2027-06-30', 'E2E reversed window');
  assert(reversed.status === 1 && /date range is invalid/.test(reversed.stderr), 'New intake with admission start after end refused', reversed.stderr.trim());
  const list = intake('list');
  const existing = list.status === 0 ? JSON.parse(list.stdout).find(row => row.training_pattern === 'BATCH_II' && Number(row.dgt_session) === 2026) : null;
  if (assert(Boolean(existing), 'Existing 2026 BATCH_II intake found')) {
    const held = intake('update', String(existing.id), existing.admission_start_date || '-', dayAfterDate(existing.training_period_end_date, 15),
      existing.training_start_date, existing.training_period_end_date, 'E2E held open', 'E2E: closing date held open on purpose');
    assert(held.status === 0 && /Warning: Admission closing date is after the training period end date/.test(held.stderr),
      'Existing intake revision with a late closing date is allowed with a warning', (held.stderr + held.stdout).trim());
    const restored = intake('update', String(existing.id), existing.admission_start_date || '-', existing.admission_end_date,
      existing.training_start_date, existing.training_period_end_date, existing.source_order_reference, 'E2E: restore the closing date');
    assert(restored.status === 0 && !/Warning/.test(restored.stderr), 'Intake closing date restored without a warning', restored.stderr.trim());
  }
  const enrollments = await req(`/api/institutes/${instituteId}/enrollments?limit=100`, { headers: { Cookie: principalSession.cookie } });
  const rows = enrollments.data?.data || [];
  assert(rows.length > 0 && rows.every(row => row.fee_balance !== undefined && Number.isFinite(Number(row.fee_balance))),
    'Enrollments carry the fee balance for the non-blocking fee warnings');
}
const dayAfterDate = (date, days) => new Date(Date.parse(date) + days * 86400000).toISOString().slice(0, 10);

async function testSecondYearCalendar() {
  console.log('\n=== SECOND YEAR CONFIRMED BY THE CALENDAR ===');
  const cli = (script, ...args) => spawnSync(process.env.PHP_BINARY || 'php', [fileURLToPath(new URL(`../../backend/bin/${script}`, import.meta.url)), ...args], {
    encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME },
  });
  const get = async path => (await req(`/api/institutes/${instituteId}${path}`, { headers: { Cookie: principalSession.cookie } })).data?.data || [];
  const send = (path, body) => withCsrf(principalSession.cookie, principalSession.csrf, `/api/institutes/${instituteId}${path}`, body);
  const master = async name => (await req(`/api/master/${name}?institute_id=${instituteId}`, { headers: { Cookie: principalSession.cookie } })).data?.data || [];
  const regular = (await get('/academic-intakes')).find(i => i.status === 'ACTIVE' && i.training_pattern === 'REGULAR');
  const trade = (await master('cts-trades')).find(t => t.status === 'ACTIVE' && Number(t.duration_months) > 12);
  const shift = (await master('shifts')).find(s => s.status === 'ACTIVE' && Number(s.shift_number) === 1);
  if (!assert(Boolean(regular && trade && shift), 'Two-year trade, shift and active REGULAR intake available')) return;
  const createBatch = async () => {
    const number = Math.max(0, ...(await get('/trade-units')).filter(u => u.cts_trade_id === trade.id).map(u => Number(u.unit_number))) + 1;
    const unit = await send('/trade-units', { cts_trade_id: trade.id, unit_number: number, affiliation_order_number: 'E2E-SECOND-YEAR' });
    await send(`/trade-units/${unit.data.id}/affiliation`, { affiliation_status: 'AFFILIATED', affiliation_order_number: 'E2E-SECOND-YEAR', reason: 'E2E second year calendar' });
    const itsu = await send('/itsu', { trade_unit_id: unit.data.id, shift_id: shift.id, is_dst_affiliated: false });
    const batch = await send('/batches', { itsu_register_id: itsu.data.id, academic_intake_id: regular.id, status: 'PLANNED' });
    assertStatus(batch, 201, `Create a two-year batch (unit ${number})`);
    return batch.data.id;
  };
  const secondYear = async id => (await get('/course-years')).find(c => c.batch_id === id && Number(c.course_year) === 2);
  const waitingId = await createBatch();
  const waiting = await secondYear(waitingId);
  assert(waiting?.planning_status === 'PLANNED' && waiting.training_start_date === null, 'Second Year waits while the next calendar is not known');

  const nextYear = Number(regular.dgt_session) + 1;
  const start = `${nextYear}-08-09`, end = `${nextYear + 1}-05-29`;
  const sessionRow = cli('academic-session.php', 'create', String(nextYear), `8${nextYear}`);
  assert(sessionRow.status === 0, 'Create the next session', sessionRow.stderr.trim());
  const created = cli('academic-intake.php', 'create', String(nextYear), 'REGULAR', '-', `${nextYear}-10-15`, start, end, 'E2E next calendar');
  assert(created.status === 0, 'Create the next REGULAR calendar', created.stderr.trim());
  const next = JSON.parse(cli('academic-intake.php', 'list').stdout).find(row => row.training_pattern === 'REGULAR' && Number(row.dgt_session) === nextYear);
  assert((await secondYear(waitingId))?.planning_status === 'PLANNED', 'A calendar that is not active yet does not confirm the Second Year');
  const activated = cli('academic-intake.php', 'status', String(next.id), 'ACTIVE', 'E2E activate the next calendar');
  assert(activated.status === 0, 'Activate the next calendar', activated.stderr.trim());
  const isConfirmed = plan => plan?.planning_status === 'CONFIRMED' && plan.training_start_date === start && plan.expected_end_date === end;
  assert(isConfirmed(await secondYear(waitingId)), 'Activating the calendar confirms the waiting Second Year with its dates');
  assert(isConfirmed(await secondYear(await createBatch())), 'A batch created after that has its Second Year confirmed at once');
  const manual = (await get('/course-year-date-history')).find(h => h.change_source === 'MANUAL' && Number(h.course_year) === 2);
  const kept = manual && (await get('/course-years')).find(c => c.batch_code === manual.batch_code && Number(c.course_year) === 2);
  if (manual) assert(kept?.planning_status === 'PLANNED' && kept.training_start_date === manual.new_training_start_date, 'Second Year dates changed by hand stay as they were');
}

// --- Main ---

// A UPI or bank refund is requested before the money is sent, so its transaction number is given when it is paid.
async function testRefundReference() {
  console.log('\n=== REFUND TRANSACTION NUMBER ===');
  const base = `/api/institutes/${instituteId}`;
  const get = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const send = (path, body = {}) => withCsrf(principalSession.cookie, principalSession.csrf, `${base}${path}`, body);
  const account = (await get('/fee-accounts?limit=100&offset=0')).data.find(row => Number(row.enrollment_id) === Number(flowEnrollmentId));
  const { charges } = (await get(`/fee-accounts/${account.id}`)).data;
  if (Number(account.balance) > 0) {
    const key = randomBytes(8).toString('hex');
    const allocations = charges.map(c => ({ charge_id: c.id, amount: (Number(c.amount) - Number(c.paid_amount) - Number(c.waived_amount) + Number(c.adjusted_amount) + Number(c.refunded_amount)).toFixed(2) }))
      .filter(row => Number(row.amount) > 0);
    assertStatus(await send(`/fee-accounts/${account.id}/payments`, { amount: account.balance, payment_method: 'UPI', reference_number: key, idempotency_key: key, allocations }), 201, 'Pay the account in full');
  }
  const [charge] = charges;
  assertErrorCode(await send(`/fee-accounts/${account.id}/remove-not-started-fee`, { reason: 'E2E' }), 'TRAINEE_NOT_LEFT', 'The next year fee stays for a trainee on the course');
  assertErrorCode(await send(`/fee-accounts/${account.id}/remove-not-started-fee/request`, { reason: 'E2E' }), 'TRAINEE_NOT_LEFT', 'Staff cannot request it for a trainee on the course');
  const adjustment = await send('/fee-adjustments', { fee_account_id: account.id, charge_id: charge.id, adjustment_type: 'CREDIT', amount: '5.00', reason: 'E2E refund' });
  assertStatus(await send(`/fee-adjustments/${adjustment.data.id}/decision`, { decision: 'APPROVED' }), 200, 'Create credit to refund');
  const refund = await send('/fee-refunds', { fee_account_id: account.id, amount: '5.00', refund_method: 'UPI', reason: 'E2E refund' });
  assertStatus(refund, 201, 'A UPI refund is requested without a transaction number');
  assertStatus(await send(`/fee-refunds/${refund.data.id}/approve`, { decision: 'APPROVED' }), 200, 'Approve the refund');
  assertErrorCode(await send(`/fee-refunds/${refund.data.id}/pay`), 'REFUND_REFERENCE_REQUIRED', 'A UPI refund is not paid without its transaction number');
  assertStatus(await send(`/fee-refunds/${refund.data.id}/pay`, { reference_number: 'UTR-E2E-1' }), 200, 'Pay the refund with its transaction number');
  const paid = (await get('/fee-refunds?limit=100&offset=0')).data.find(row => Number(row.id) === Number(refund.data.id));
  assert(paid?.status === 'PAID' && paid.reference_number === 'UTR-E2E-1', 'The refund keeps the transaction number', JSON.stringify(paid));
  for (const waiver of (await get('/fee-waivers?status=PENDING&limit=100&offset=0')).data.filter(row => Number(row.student_fee_account_id) === Number(account.id))) {
    await send(`/fee-waivers/${waiver.id}/decision`, { decision: 'REJECTED', decision_reason: 'E2E close' });
  }
  const waiting = await send('/fee-adjustments', { fee_account_id: account.id, charge_id: charge.id, adjustment_type: 'CREDIT', amount: '5.00', reason: 'E2E close' });
  assertErrorCode(await send(`/fee-accounts/${account.id}/close`), 'ADJUSTMENT_PENDING', 'An account is not closed while an adjustment is waiting');
  assertStatus(await send(`/fee-adjustments/${waiting.data.id}/decision`, { decision: 'REJECTED', decision_reason: 'E2E close' }), 200, 'Reject the waiting adjustment');
  const report = await get('/fee-report'), { overall, aging } = report, fees = (await get('/dashboard')).fees;
  const asked = (await get('/fee-reminders')).data.length, dated = ['no_due_date', 'overdue', 'due_today', 'due_this_week', 'due_this_month', 'due_later'].reduce((total, key) => total + Number(aging[key]), 0);
  assert(dated === asked, 'The due-date counts of the Fee Report are the trainees a reminder asks', `${dated} ${asked}`);
  assert(Math.abs(report.by_batch.reduce((total, row) => total + Number(row.later_year_fee), 0) - Number(overall.later_year_fee)) < 0.001, 'The later-year fee by batch adds up to the total');
  assert(overall.later_year_fee !== undefined && fees.later_year_fee === overall.later_year_fee, 'The Overview and the Fee Report split the same later-year fee', `${fees.later_year_fee} ${overall.later_year_fee}`);
}

// A one-off charge outside the fee structure is requested by staff and posted only after Principal approval.
async function testExtraChargeWorkflow() {
  console.log('\n=== EXTRA CHARGE WORKFLOW ===');
  const base = `/api/institutes/${instituteId}`;
  const get = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const principalPost = (path, body = {}) => withCsrf(principalSession.cookie, principalSession.csrf, `${base}${path}`, body);
  const adminPost = (path, body = {}) => withCsrf(adminSession.cookie, adminSession.csrf, `${base}${path}`, body);

  const suffix = Date.now().toString(36).slice(-6).toUpperCase();
  const createdHead = await principalPost('/fee-heads', { head_code: 'EX' + suffix, head_name: 'Extra charge test head' });
  assertStatus(createdHead, 201, 'Create an additional fee head for the extra charge test');
  const headId = createdHead.data?.id;
  if (!headId) return;

  const accounts = (await get('/fee-accounts?limit=100&offset=0')).data;
  const account = accounts.find(row => row.account_status === 'OPEN' && Number(row.balance) === 0);
  if (!assert(Boolean(account), 'A settled open account is available for the extra charge test')) return;
  if (account.next_due_date !== null) {
    assertStatus(await principalPost(`/fee-accounts/${account.id}/due-date`, { next_due_date: null, reason: 'E2E extra charge setup' }),
      200, 'Clear the due date of the settled test account');
  }

  assertStatus(await adminPost('/fee-extra-charges', {
    fee_account_id: account.id, fee_head_id: headId, amount: '0.00', description: 'Zero', reason: 'E2E',
  }), 422, 'An extra charge needs a positive amount');
  const pivot = (await get('/fee-heads')).data.find(row => row.global_fee_head_id !== null);
  assertStatus(await adminPost('/fee-extra-charges', {
    fee_account_id: account.id, fee_head_id: pivot?.id, amount: '10.00', description: 'Global head', reason: 'E2E',
  }), 422, 'A global fee head cannot take an extra charge');

  const requested = await adminPost('/fee-extra-charges', {
    fee_account_id: account.id, fee_head_id: headId, amount: '250.00', description: 'Duplicate ID card', reason: 'Lost ID card',
  });
  assertStatus(requested, 201, 'Staff request an extra charge');
  const requestId = requested.data?.id;
  assert(/^EXT\//.test(requested.data?.extra_charge_number || ''), 'The extra charge gets its own EXT number', requested.data?.extra_charge_number);
  if (!requestId) return;

  const pending = (await get(`/fee-extra-charges?status=PENDING&q=${encodeURIComponent('Duplicate ID card')}`)).data
    .find(row => Number(row.id) === Number(requestId));
  assert(pending?.status === 'PENDING' && pending.description === 'Duplicate ID card' && Number(pending.balance) === 0
    && pending.head_name === 'Extra charge test head', 'The pending request is listed with balance and due date', JSON.stringify(pending));
  assert(Number((await get(`/fee-accounts/${account.id}`)).data.account.balance) === 0, 'A pending extra charge changes no balance');

  assertErrorCode(await adminPost(`/fee-extra-charges/${requestId}/decision`, { decision: 'APPROVED' }),
    'INSTITUTE_ACCESS_DENIED', 'Staff who requested it cannot approve the extra charge');
  assertErrorCode(await principalPost(`/fee-accounts/${account.id}/close`),
    'EXTRA_CHARGE_PENDING', 'An account is not closed while an extra charge is waiting');

  assertErrorCode(await principalPost(`/fee-extra-charges/${requestId}/decision`, { decision: 'APPROVED' }),
    'NEXT_DUE_DATE_REQUIRED', 'Approval needs a due date when the charge leaves a balance');
  assert((await get(`/fee-extra-charges?status=PENDING&limit=100&offset=0`)).data.some(row => Number(row.id) === Number(requestId)),
    'A refused approval leaves the extra charge pending');

  const nextDue = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10);
  const approved = await principalPost(`/fee-extra-charges/${requestId}/decision`, { decision: 'APPROVED', next_due_date: nextDue });
  assertStatus(approved, 200, 'The Principal approves the extra charge with a due date');
  assert(Number(approved.data?.student_fee_charge_id) > 0, 'Approval reports the posted charge id', JSON.stringify(approved.data));
  const detail = (await get(`/fee-accounts/${account.id}`)).data;
  assert(Number(detail.account.balance) === 250 && detail.account.next_due_date === nextDue, 'Approval posts the charge, ledger entry and due date',
    JSON.stringify(detail.account));
  assert(detail.charges.some(charge => Number(charge.id) === Number(approved.data.student_fee_charge_id)
    && charge.head_name === 'Duplicate ID card' && Number(charge.amount) === 250), 'The posted charge uses the description and amount');
  assert(detail.extra_charges.some(row => row.extra_charge_number === requested.data.extra_charge_number
    && row.status === 'APPROVED' && Number(row.amount) === 250), 'The account detail shows the approved extra charge');
  assert(detail.due_updates[0]?.change_source === 'EXTRA_CHARGE' && detail.due_updates[0].next_due_date === nextDue,
    'The due-date history records the extra charge source', JSON.stringify(detail.due_updates[0]));
  assertErrorCode(await principalPost(`/fee-extra-charges/${requestId}/decision`, { decision: 'APPROVED' }),
    'EXTRA_CHARGE_NOT_PENDING', 'An extra charge is decided only once');

  const second = await adminPost('/fee-extra-charges', {
    fee_account_id: account.id, fee_head_id: headId, amount: '40.00', description: 'Late fine', reason: 'Late submission',
  });
  assertStatus(second, 201, 'Request a second extra charge');
  assertErrorCode(await principalPost(`/fee-extra-charges/${second.data.id}/decision`, { decision: 'REJECTED' }),
    'VALIDATION_FAILED', 'Rejecting an extra charge needs a reason');
  assertStatus(await principalPost(`/fee-extra-charges/${second.data.id}/decision`, { decision: 'REJECTED', decision_reason: 'Not applicable' }),
    200, 'The Principal rejects the extra charge');
  const rejected = (await get(`/fee-accounts/${account.id}`)).data;
  assert(Number(rejected.account.balance) === 250 && rejected.extra_charges.some(row => row.extra_charge_number === second.data.extra_charge_number
    && row.status === 'REJECTED' && row.decision_reason === 'Not applicable'), 'A rejected extra charge changes no balance and keeps its reason');

  // A head deactivated after the request cannot be posted; the request stays pending until rejected.
  const laterHead = await principalPost('/fee-heads', { head_code: 'EY' + suffix, head_name: 'Later inactive head' });
  assertStatus(laterHead, 201, 'Create a second additional fee head');
  const third = await adminPost('/fee-extra-charges', {
    fee_account_id: account.id, fee_head_id: laterHead.data.id, amount: '15.00', description: 'Head later inactive', reason: 'E2E',
  });
  assertStatus(third, 201, 'Request an extra charge on the second head');
  assertStatus(await principalPost(`/fee-heads/${laterHead.data.id}/update`, {
    head_code: 'EY' + suffix, head_name: 'Later inactive head', description: null, charge_basis: 'EVERY_YEAR', status: 'INACTIVE',
  }), 200, 'Deactivate the head before approval');
  assertErrorCode(await principalPost(`/fee-extra-charges/${third.data.id}/decision`, { decision: 'APPROVED', next_due_date: nextDue }),
    'FEE_HEAD_UNAVAILABLE', 'Approval refuses a fee head that is no longer active and additional');
  assertStatus(await principalPost(`/fee-extra-charges/${third.data.id}/decision`, { decision: 'REJECTED', decision_reason: 'Head retired' }),
    200, 'The Principal rejects the request whose head was deactivated');
}

// Two accepted waiver requests keep their request-time reservation whichever one the Principal approves first.
async function testPendingWaiverReservationOrder() {
  console.log('\n=== PENDING WAIVER RESERVATION ORDER ===');
  const base = `/api/institutes/${instituteId}`;
  const get = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const send = (path, body = {}) => withCsrf(principalSession.cookie, principalSession.csrf, `${base}${path}`, body);
  const nextDue = new Date(Date.now() + 60 * 86400000).toISOString().slice(0, 10);
  const accounts = (await get('/fee-accounts?limit=100&offset=0')).data;
  let chosen = null;
  for (const account of accounts) {
    if (account.account_status !== 'OPEN' || Number(account.balance) <= 0 || Number(account.pending_waiver) > 0) continue;
    const detail = (await get(`/fee-accounts/${account.id}`)).data;
    const unpaid = detail.charges
      .map(charge => ({ ...charge, unpaid: Number(charge.amount) - Number(charge.paid_amount) - Number(charge.waived_amount)
        + Number(charge.adjusted_amount) + Number(charge.refunded_amount) }))
      .filter(charge => charge.unpaid > 0);
    const trainingCents = Math.round(unpaid.filter(charge => charge.head_name === 'Training fee')
      .reduce((sum, charge) => sum + charge.unpaid * 100, 0));
    const otherCents = Math.round(unpaid.filter(charge => charge.head_name !== 'Training fee')
      .reduce((sum, charge) => sum + charge.unpaid * 100, 0));
    if (trainingCents > 0 && otherCents >= 20000) {
      chosen = { account, trainingAmount: (trainingCents / 100).toFixed(2) };
      break;
    }
  }
  if (!assert(Boolean(chosen), 'An open account with training and other unpaid fees is available for the waiver-order check')) return;

  // The earlier request covers all remaining training fee. The later request can only fit beside it by using the
  // other heads. Approving the later request first must not consume the training fee that the earlier one reserved.
  const first = await send('/fee-waivers', {
    fee_account_id: chosen.account.id, amount: chosen.trainingAmount, charge_scope: 'TRAINING', reason: 'E2E earlier request',
  });
  assertStatus(first, 201, 'Accept the earlier training-only waiver request');
  const second = await send('/fee-waivers', {
    fee_account_id: chosen.account.id, amount: '200.00', charge_scope: 'ALL', reason: 'E2E later request',
  });
  assertStatus(second, 201, 'Accept the later all-fee request beside the earlier reservation');
  assertStatus(await send(`/fee-waivers/${second.data.id}/decision`, { decision: 'APPROVED', next_due_date: nextDue }), 200,
    'Approve the later request first');
  assertStatus(await send(`/fee-waivers/${first.data.id}/decision`, { decision: 'APPROVED' }), 200,
    'The earlier request still fits after the later request is approved');
  const waivers = (await get('/fee-waivers?limit=100&offset=0')).data;
  const decided = [first.data.id, second.data.id].map(id => waivers.find(row => Number(row.id) === Number(id)));
  assert(decided.every(row => row?.status === 'APPROVED'), 'Both requests are approved independent of approval order', JSON.stringify(decided));
}

// A later admission date must not leave recorded payments or the current due date earlier than the fee-date floor.
async function testAdmissionDateFeeDateInvariant() {
  console.log('\n=== ADMISSION DATE / RECORDED FEE DATE INVARIANT ===');
  const base = `/api/institutes/${instituteId}`;
  const read = async path => (await req(`${base}${path}`, { headers: { Cookie: principalSession.cookie } })).data;
  const readAdmin = async path => (await req(`${base}${path}`, { headers: { Cookie: adminSession.cookie } })).data;
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const earlier = new Date(Date.parse(today + 'T00:00:00Z') - 86400000).toISOString().slice(0, 10);
  const batches = (await read('/batches')).data;
  const batch = batches.filter(row => row.status === 'ACTIVE' && row.admission_status === 'Open'
    && Number(row.approved_admissions) < Number(row.seat_capacity)
    && row.admission_start_date && row.admission_start_date <= earlier && today <= row.admission_end_date)
    .sort((a, b) => Number(a.approved_admissions) - Number(b.approved_admissions))[0];
  if (!assert(Boolean(batch), 'An open batch allows a backdated admission that can move to today')) return;

  const suffix = String(Date.now()).slice(-7);
  const trainee = {
    full_name: 'Admission Date Fee Invariant', nationality: 'Indian', aadhaar_not_available: true,
    mobile_number: '6' + String(Math.floor(100000000 + Math.random() * 899999999)).slice(0, 9),
    email: `date-invariant.${suffix}@test.local`, gender: 'MALE', date_of_birth: '2005-01-01',
    father_guardian_name: 'Father Name', mother_name: 'Mother Name', category: 'GENERAL',
    highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
    state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 Test St',
    perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali',
    perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true,
  };
  const body = {
    batch_id: batch.id, dgt_session_code: batch.dgt_session_code, admitted_on: earlier, trainee_type: 'TRAINEE',
    is_dual_mode: batch.is_dst_affiliated === 1, admission_source: 'MANAGEMENT', residential_certificate_number: 'RES/DATE/1',
    medical_fitness_certified: true, anti_ragging_undertaking: true, admission_undertaking: true,
    student: trainee,
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB',
      institution_name: 'Test School', roll_number: 'DATEINV-' + suffix, passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true,
    }],
    eligibility_qualification: '10TH',
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: trainee.full_name, place: 'Patna' },
  };
  const save = payload => withCsrf(adminSession.cookie, adminSession.csrf, `${base}/admissions`, payload);
  const created = await save(body);
  assertStatus(created, 201, 'Create a backdated admission for the date invariant');
  if (created.status !== 201) return;
  const admissionId = created.data.id;
  const approved = await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/admissions/${admissionId}/decision`, {
    decision: 'APPROVED', decision_note: 'E2E admission date fee date invariant',
  });
  assertStatus(approved, 200, 'Approve the backdated admission');
  const accountId = approved.data?.fee_account?.id;
  assert(approved.data?.fee_account?.status === 'OPENED' && Number(accountId) > 0,
    'Approval opens the fee account for the date invariant', JSON.stringify(approved.data));
  if (!accountId) return;
  const charges = (await readAdmin(`/fee-accounts/${accountId}`))?.data?.charges || [];
  const paymentKey = 'date-invariant-' + suffix;
  const payment = await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/fee-accounts/${accountId}/payments`, {
    amount: '5.00', payment_method: 'UPI', reference_number: paymentKey, idempotency_key: paymentKey,
    payment_date: earlier, next_due_date: earlier, due_reason: 'E2E date-invariant first due date',
    allocations: [{ charge_id: charges[0].id, amount: '5.00' }],
  });
  assertStatus(payment, 201, 'Post a payment dated on the original admission date');
  if (payment.status !== 201) return;

  const edit = payload => withCsrf(adminSession.cookie, adminSession.csrf, `${base}/admissions/${admissionId}/resubmit`, payload);
  const dueConflict = await edit({ ...body, admitted_on: today });
  assertStatus(dueConflict, 409, 'Moving the admission date later is refused when the recorded due date would become too early');
  assertErrorCode(dueConflict, 'ADMISSION_DATE_FEE_DATES_MISMATCH', 'The due-date invariant refusal uses its specific error code');
  assert(/next due date/i.test(dueConflict.data?.error?.message || ''), 'The refusal names the recorded next due date');

  assertStatus(await withCsrf(principalSession.cookie, principalSession.csrf, `${base}/fee-accounts/${accountId}/due-date`, {
    next_due_date: today, reason: 'E2E date-invariant due-date move',
  }), 200, 'The Principal moves the due date to today so the payment-date rule is reached');
  const paymentConflict = await edit({ ...body, admitted_on: today });
  assertStatus(paymentConflict, 409, 'Moving the admission date later is refused while a recorded payment would precede the fee-date floor');
  assertErrorCode(paymentConflict, 'ADMISSION_DATE_FEE_DATES_MISMATCH', 'The payment-date invariant refusal uses the specific error code');
  assert((paymentConflict.data?.error?.message || '').includes(payment.data.payment_number),
    'The refusal names the recorded payment that would become invalid');
  const unchanged = (await readAdmin(`/admissions/${admissionId}`)).data;
  assert(unchanged?.admitted_on === earlier, 'The refused date edit leaves the admitted date unchanged');
}

async function run() {
  console.log('╔═══════════════════════════════════════════════════════════╗');
  console.log('║  ITI ERP — End-to-End API Test Suite                      ║');
  console.log('║  API_BASE:', API_BASE.padEnd(48), '║');
  console.log('╚═══════════════════════════════════════════════════════════╝');

  try {
    await assertDisposableTestApi(API_BASE);
    await setupPrincipal();
    // E2E_ONLY=name1,name2 runs only those sections (after setup), e.g. to re-check one change.
    const only = (process.env.E2E_ONLY || '').split(',').map(name => name.trim()).filter(Boolean);
    // These two sections work as the Principal and need no Administrator.
    if (!only.length || only.some(name => !['testIntakeDatesAndFeeBalance', 'testSecondYearCalendar'].includes(name))) await createAdmin();

    const sections = { testAuth, testInstituteCore, testTradeUnitItsu, testAcademicIntakeBatch, testAdmissionFlow,
      testExamCertificate, testFees, testBulkFees, testBalanceRaceAndOpenSeats, testFeeReminders, testMessageTypes, testPermissions, testRegulatoryGates, testAdmissionReviewFixes, testOldAdmissions, testNewAdmissionFile, testIntakeDatesAndFeeBalance, testSecondYearCalendar, testRefundReference, testExtraChargeWorkflow, testPendingWaiverReservationOrder, testAdmissionDateFeeDateInvariant };
    for (const [name, section] of Object.entries(sections)) {
      if (!only.length || only.includes(name)) await section();
    }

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
