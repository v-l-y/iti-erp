/**
 * ITI ERP — Authentication Security Negative Tests
 * Run: node tests/auth-security.mjs (or npm run test:security)
 * Requires: a disposable test API and database (see tests/README.md).
 *
 * Covers origin checks, CSRF token guards, expired and logged-out sessions,
 * invitation/reset token replay, expired tokens, session revocation on password reset, the login and password
 * confirmation limits, and the cleanup of old sign-in records.
 */

import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { assertDisposableTestApi, runPermissionFixture } from './test-environment.mjs';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;

const invitePrincipalScript = fileURLToPath(new URL('../../backend/bin/invite-principal.php', import.meta.url));
const cleanSignInScript = fileURLToPath(new URL('../../backend/bin/clean-sign-in-records.php', import.meta.url));
const issueResetScript = fileURLToPath(new URL('../../backend/bin/issue-password-reset.php', import.meta.url));

const results = { passed: 0, failed: 0, errors: [] };

function log(label, ok, detail = '') {
  const mark = ok ? '✓' : '✗';
  console.log(`  ${mark} ${label}${detail ? ' — ' + detail : ''}`);
  if (ok) results.passed++;
  else {
    results.failed++;
    results.errors.push(`${label}: ${detail}`);
  }
}

function assert(condition, label, detail = '') {
  log(label, condition, detail);
  return condition;
}

function assertStatus(res, expected, label) {
  return assert(res.status === expected, label, `got ${res.status} ${JSON.stringify(res.data)}`);
}

function assertErrorCode(res, code, label) {
  return assert(res.data?.error?.code === code, label, `expected ${code}, got ${res.data?.error?.code}`);
}

async function req(path, opts = {}) {
  const headers = { Accept: 'application/json', Origin: FRONTEND_URL, ...opts.headers };
  if (opts.csrf) headers['X-CSRF-Token'] = opts.csrf;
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

function sessionCookie(res) {
  return res.headers.get('set-cookie')?.split(';')[0] || '';
}

function sessionToken(cookie) {
  return cookie.replace(/^[^=]+=/, '');
}

async function getCsrf(cookie) {
  const res = await req('/api/auth/csrf', { headers: { Cookie: cookie } });
  return res.data?.csrf_token;
}

async function login(email, password) {
  const res = await req('/api/auth/login', {
    method: 'POST',
    body: JSON.stringify({ identifier: email, password }),
  });
  if (res.status !== 200) throw new Error(`Login failed for ${email}: ${res.status} ${JSON.stringify(res.data)}`);
  const cookie = sessionCookie(res);
  const csrf = await getCsrf(cookie);
  return { cookie, csrf, user: res.data.user };
}

function runPhpScript(script, args) {
  const result = spawnSync(process.env.PHP_BINARY || 'php', [script, ...args], {
    encoding: 'utf8',
    env: {
      ...process.env,
      APP_ENV: 'testing',
      DB_NAME: process.env.TEST_DB_NAME,
    },
  });
  if (result.error) throw result.error;
  if (result.status !== 0) {
    throw new Error((result.stderr || result.stdout || '').trim() || `${script} failed.`);
  }
  return result.stdout.trim();
}

function lastLine(output) {
  const lines = output.split(/\r?\n/).map(line => line.trim()).filter(Boolean);
  return lines[lines.length - 1] || '';
}

function inviteToken(email, username) {
  return lastLine(runPhpScript(invitePrincipalScript, [email, username]));
}

function passwordResetToken(email) {
  return lastLine(runPhpScript(issueResetScript, [email]));
}

async function ensureInstitute(session) {
  const meRes = await req('/api/me', { headers: { Cookie: session.cookie } });
  if (meRes.status !== 200) throw new Error(`Could not load Principal profile: ${meRes.status}`);
  let instituteId = meRes.data.active_institute?.id;
  if (!instituteId && meRes.data.first_institute_setup_available) {
    const created = await req('/api/institutes/initial', {
      method: 'POST',
      headers: { Cookie: session.cookie, 'X-CSRF-Token': session.csrf },
      body: JSON.stringify({
        official_name: 'Test ITI', mis_code: 'TEST001',
        address_line: '123 Test Road', village_city: 'Patna', district: 'Patna', pin_code: '800001',
      }),
    });
    if (created.status !== 201) {
      throw new Error(`Could not create test institute: ${created.status} ${JSON.stringify(created.data)}`);
    }
    instituteId = created.data.institute.id;
  }
  if (!instituteId) throw new Error('The test Principal has no active institute and cannot create one.');
  return instituteId;
}

function randomSuffix() {
  return randomBytes(4).toString('hex');
}

async function testOriginChecks(principal, instituteId) {
  console.log('\n--- Origin Checks ---');
  const evil = 'https://evil.example';

  const wrongLogin = await req('/api/auth/login', {
    method: 'POST', headers: { Origin: evil },
    body: JSON.stringify({ identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD }),
  });
  assertStatus(wrongLogin, 403, 'Login with wrong Origin denied');
  assertErrorCode(wrongLogin, 'ORIGIN_DENIED', 'Wrong Origin login returns ORIGIN_DENIED');

  const missingLogin = await req('/api/auth/login', {
    method: 'POST', headers: { Origin: '' },
    body: JSON.stringify({ identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD }),
  });
  assertStatus(missingLogin, 403, 'Login without Origin denied');
  assertErrorCode(missingLogin, 'ORIGIN_DENIED', 'Missing Origin login returns ORIGIN_DENIED');

  const wrongCsrfOrigin = await req('/api/auth/csrf', {
    headers: { Cookie: principal.cookie, Origin: evil },
  });
  assertStatus(wrongCsrfOrigin, 403, 'CSRF token read with wrong Origin denied');
  assertErrorCode(wrongCsrfOrigin, 'ORIGIN_DENIED', 'Wrong Origin CSRF read returns ORIGIN_DENIED');

  const probe = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const wrongMutationOrigin = await req(`/api/institutes/${instituteId}/fee-heads`, {
    method: 'POST',
    headers: { Cookie: principal.cookie, 'X-CSRF-Token': principal.csrf, Origin: evil },
    body: JSON.stringify({ head_code: 'CSRF', head_name: 'CSRF test' }),
  });
  assertStatus(wrongMutationOrigin, 403, 'Mutation with valid CSRF token but wrong Origin denied');
  assertErrorCode(wrongMutationOrigin, 'ORIGIN_DENIED', 'Wrong Origin mutation returns ORIGIN_DENIED');

  const wrongLogoutOrigin = await req('/api/auth/logout', {
    method: 'POST',
    headers: { Cookie: probe.cookie, 'X-CSRF-Token': probe.csrf, Origin: evil },
  });
  assertStatus(wrongLogoutOrigin, 403, 'Logout with wrong Origin denied');
  assertErrorCode(wrongLogoutOrigin, 'ORIGIN_DENIED', 'Wrong Origin logout returns ORIGIN_DENIED');
  return probe;
}

async function testCsrfChecks(principal, instituteId, probe) {
  console.log('\n--- CSRF Token Checks ---');
  const path = `/api/institutes/${instituteId}/fee-heads`;
  const body = JSON.stringify({ head_code: 'CSRF', head_name: 'CSRF test' });

  const missing = await req(path, {
    method: 'POST', headers: { Cookie: principal.cookie }, body,
  });
  assertStatus(missing, 403, 'Mutation without CSRF token denied');
  assertErrorCode(missing, 'CSRF_FAILED', 'Missing CSRF token returns CSRF_FAILED');

  const malformed = await req(path, {
    method: 'POST', headers: { Cookie: principal.cookie, 'X-CSRF-Token': 'not-a-valid-token' }, body,
  });
  assertStatus(malformed, 403, 'Mutation with malformed CSRF token denied');
  assertErrorCode(malformed, 'CSRF_FAILED', 'Malformed CSRF token returns CSRF_FAILED');

  const crossSession = await req(path, {
    method: 'POST', headers: { Cookie: principal.cookie, 'X-CSRF-Token': probe.csrf }, body,
  });
  assertStatus(crossSession, 403, 'CSRF token from another session denied');
  assertErrorCode(crossSession, 'CSRF_FAILED', 'Cross-session CSRF token returns CSRF_FAILED');

  const stillValid = await req('/api/me', { headers: { Cookie: probe.cookie } });
  assertStatus(stillValid, 200, 'Denied requests did not end the probe session');

  const logout = await req('/api/auth/logout', {
    method: 'POST', headers: { Cookie: probe.cookie, 'X-CSRF-Token': probe.csrf },
  });
  assertStatus(logout, 200, 'Probe session logs out with valid CSRF token');

  const afterLogout = await req('/api/me', { headers: { Cookie: probe.cookie } });
  assertStatus(afterLogout, 401, 'Logged-out session is rejected');
  assertErrorCode(afterLogout, 'UNAUTHENTICATED', 'Logged-out session returns UNAUTHENTICATED');
}

async function testExpiredSession(principal) {
  console.log('\n--- Expired Session ---');
  const expired = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const token = sessionToken(expired.cookie);
  assert(token.length >= 40, 'Expired-session probe has a session token');
  runPermissionFixture('expire-session', token);

  const meRes = await req('/api/me', { headers: { Cookie: expired.cookie } });
  assertStatus(meRes, 401, 'Expired session is rejected');
  assertErrorCode(meRes, 'UNAUTHENTICATED', 'Expired session returns UNAUTHENTICATED');

  const csrfRes = await req('/api/auth/csrf', { headers: { Cookie: expired.cookie } });
  assertStatus(csrfRes, 401, 'Expired session cannot read a CSRF token');

  const principalMe = await req('/api/me', { headers: { Cookie: principal.cookie } });
  assertStatus(principalMe, 200, 'Expiring one session leaves the main session valid');
}

async function testInvitationTokens() {
  console.log('\n--- Invitation Token Replay and Expiry ---');
  const suffix = randomSuffix();
  const email = `security.invite.${suffix}@test.local`;
  const username = `secinv${suffix}`;
  const token = inviteToken(email, username);
  assert(token.length >= 40, 'Invitation token is issued');
  const firstPassword = 'InvitationPass123!';

  const first = await req('/api/auth/activate', {
    method: 'POST', body: JSON.stringify({ token, password: firstPassword }),
  });
  assertStatus(first, 200, 'Invitation activates once');

  const replay = await req('/api/auth/activate', {
    method: 'POST', body: JSON.stringify({ token, password: 'ReplayPass12345!' }),
  });
  assertStatus(replay, 400, 'Used invitation token cannot be replayed');
  assertErrorCode(replay, 'INVALID_INVITATION', 'Invitation replay returns INVALID_INVITATION');

  const expiredEmail = `security.expired.${suffix}@test.local`;
  const expiredToken = inviteToken(expiredEmail, `secold${suffix}`);
  runPermissionFixture('expire-reset-token', expiredToken, 'INVITATION');
  const expired = await req('/api/auth/activate', {
    method: 'POST', body: JSON.stringify({ token: expiredToken, password: 'ExpiredPass12345!' }),
  });
  assertStatus(expired, 400, 'Expired invitation token is rejected');
  assertErrorCode(expired, 'INVALID_INVITATION', 'Expired invitation returns INVALID_INVITATION');

  return { email, firstPassword };
}

async function testPasswordResetTokens(account) {
  console.log('\n--- Password Reset Token Replay, Expiry, and Session Revocation ---');
  const oldSession = await login(account.email, account.firstPassword);
  const resetToken = passwordResetToken(account.email);
  assert(resetToken.length >= 40, 'Password reset token is issued');
  const newPassword = 'ResetPassword456!';

  const reset = await req('/api/auth/password-reset', {
    method: 'POST', body: JSON.stringify({ token: resetToken, password: newPassword }),
  });
  assertStatus(reset, 200, 'Password reset succeeds once');

  const oldSessionAfterReset = await req('/api/me', { headers: { Cookie: oldSession.cookie } });
  assertStatus(oldSessionAfterReset, 401, 'Password reset revokes existing sessions');
  assertErrorCode(oldSessionAfterReset, 'UNAUTHENTICATED', 'Old session returns UNAUTHENTICATED after reset');

  const replay = await req('/api/auth/password-reset', {
    method: 'POST', body: JSON.stringify({ token: resetToken, password: 'ReplayPassword789!' }),
  });
  assertStatus(replay, 400, 'Used password reset token cannot be replayed');
  assertErrorCode(replay, 'INVALID_RESET_TOKEN', 'Reset token replay returns INVALID_RESET_TOKEN');

  const oldPasswordLogin = await req('/api/auth/login', {
    method: 'POST', body: JSON.stringify({ identifier: account.email, password: account.firstPassword }),
  });
  assertStatus(oldPasswordLogin, 401, 'Old password no longer works');
  assertErrorCode(oldPasswordLogin, 'INVALID_CREDENTIALS', 'Old password returns INVALID_CREDENTIALS');

  const newPasswordLogin = await login(account.email, newPassword);
  assert(!!newPasswordLogin.cookie, 'New password logs in successfully');

  const expiredToken = passwordResetToken(account.email);
  runPermissionFixture('expire-reset-token', expiredToken, 'PASSWORD_RESET');
  const expired = await req('/api/auth/password-reset', {
    method: 'POST', body: JSON.stringify({ token: expiredToken, password: 'ExpiredReset456!' }),
  });
  assertStatus(expired, 400, 'Expired password reset token is rejected');
  assertErrorCode(expired, 'INVALID_RESET_TOKEN', 'Expired reset token returns INVALID_RESET_TOKEN');
}

async function testTemporaryPasswordChangeInvalidatesResetTokens() {
  console.log('\n--- Temporary Password Change Invalidates Outstanding Reset Tokens ---');
  const suffix = randomSuffix();
  const email = `security.temp.${suffix}@test.local`;
  const temporaryPassword = 'TempAccountPass123!';
  const replacementPassword = 'ChangedAccountPass456!';
  const created = runPermissionFixture('create-temporary-password-user', email, temporaryPassword);
  assert(Number(created.id) > 0, 'A temporary-password account is created');

  const signedIn = await login(email, temporaryPassword);
  const resetToken = passwordResetToken(email);
  assert(resetToken.length >= 40, 'A reset token exists before the temporary password is replaced');
  const changed = await req('/api/auth/change-temporary-password', {
    method: 'POST',
    headers: { Cookie: signedIn.cookie, 'X-CSRF-Token': signedIn.csrf },
    body: JSON.stringify({ new_password: replacementPassword }),
  });
  assertStatus(changed, 200, 'The temporary password is replaced');
  const leaked = await req('/api/auth/password-reset', {
    method: 'POST', body: JSON.stringify({ token: resetToken, password: 'LeakedTokenPass789!' }),
  });
  assertStatus(leaked, 400, 'A reset token issued before the temporary password change is dead');
  assertErrorCode(leaked, 'INVALID_RESET_TOKEN', 'Invalidated temporary-password reset token returns INVALID_RESET_TOKEN');
  const replaced = await login(email, replacementPassword);
  assert(!!replaced.cookie, 'The replacement password signs in');
}

async function tryLogin(identifier, password) {
  return req('/api/auth/login', { method: 'POST', body: JSON.stringify({ identifier, password }) });
}

async function activatedAccount(label) {
  const suffix = randomSuffix();
  const account = { email: `security.${label}.${suffix}@test.local`, password: 'LimitAccount123!' };
  const activated = await req('/api/auth/activate', {
    method: 'POST',
    body: JSON.stringify({ token: inviteToken(account.email, `sec${label}${suffix}`), password: account.password }),
  });
  assertStatus(activated, 200, `Account "${label}" is activated`);
  return account;
}

async function testLoginLimits() {
  console.log('\n--- Login Limits Refuse Even a Correct Password ---');
  const used = [];
  try {
    const guessed = await activatedAccount('guessed');
    const known = await activatedAccount('known');
    const newcomer = await activatedAccount('newcomer');
    used.push(guessed.email, known.email, newcomer.email);
    assertStatus(await tryLogin(known.email, known.password), 200, 'Account signs in from this address once');

    for (let i = 1; i <= 5; i++) await tryLogin(guessed.email, `WrongGuess${i}xyz!`);
    const correct = await tryLogin(guessed.email, guessed.password);
    assertStatus(correct, 429, 'Correct password is refused after 5 wrong attempts');
    assertErrorCode(correct, 'LOGIN_RATE_LIMITED', 'Refusal returns LOGIN_RATE_LIMITED');

    const newPassword = 'LimitAccountReset456!';
    const reset = await req('/api/auth/password-reset', {
      method: 'POST', body: JSON.stringify({ token: passwordResetToken(guessed.email), password: newPassword }),
    });
    assertStatus(reset, 200, 'Blocked account can reset its password');
    assertStatus(await tryLogin(guessed.email, newPassword), 200, 'Password reset ends the block');

    // 30 failures from this address, at most 5 for one identifier.
    for (let i = 0; i < 6; i++) {
      const identifier = `limit-${randomSuffix()}@test.local`;
      used.push(identifier);
      for (let n = 0; n < 5; n++) await tryLogin(identifier, 'WrongPassword123!');
    }
    assertStatus(await tryLogin(newcomer.email, newcomer.password), 429, 'Address over its limit refuses an account it has never signed in');
    assertStatus(await tryLogin(known.email, known.password), 200, 'Account already used at that address still signs in');
  } finally {
    for (const identifier of used) runPermissionFixture('clear-login-attempts', identifier);
  }
}

async function testStepUpLimit() {
  console.log('\n--- Password Confirmation Limit Holds for Parallel Requests ---');
  const account = await activatedAccount('stepup');
  const signedIn = await tryLogin(account.email, account.password);
  const cookie = sessionCookie(signedIn);
  const csrf = await getCsrf(cookie);
  const confirm = password => req('/api/auth/step-up', { method: 'POST', headers: { Cookie: cookie }, csrf, body: JSON.stringify({ password }) });
  assertStatus(await confirm(account.password), 200, 'Correct password confirms');
  const answers = await Promise.all(Array.from({ length: 20 }, (_, i) => confirm(`WrongConfirm${i}xyz!`)));
  const checked = answers.filter(answer => answer.status === 401).length;
  assert(checked === 5 && answers.length - checked === answers.filter(answer => answer.status === 429).length,
    'Only 5 of 20 parallel wrong passwords are checked', `checked ${checked}`);
  runPermissionFixture('clear-login-attempts', account.email);
}

function testSignInCleanup() {
  console.log('\n--- Old Sign-in Records Can Be Deleted ---');
  const clean = (...args) => {
    const result = spawnSync(process.env.PHP_BINARY || 'php', [cleanSignInScript, ...args], {
      encoding: 'utf8', env: { ...process.env, APP_ENV: 'testing', DB_NAME: process.env.TEST_DB_NAME },
    });
    if (result.status !== 0) throw new Error((result.stderr || '').trim() || 'The cleanup tool failed.');
    return JSON.parse(result.stdout);
  };
  runPermissionFixture('add-old-login-attempt', 'recent', '100');
  runPermissionFixture('add-old-login-attempt', 'old', '200');
  assert(clean().auth_login_attempts === 1, 'Preview counts only attempts older than 180 days');
  assert(clean().auth_login_attempts === 1, 'Preview deletes nothing');
  assert(clean('--apply').auth_login_attempts === 1 && clean().auth_login_attempts === 0, 'Old attempts are deleted');
  assert(runPermissionFixture('clear-login-attempts', 'recent').deleted === 1, 'An attempt within the 90-day look-back is kept');
}

async function run() {
  console.log('╔═══════════════════════════════════════════════════════════╗');
  console.log('║  ITI ERP — Authentication Security Negative Tests         ║');
  console.log('╚═══════════════════════════════════════════════════════════╝');

  try {
    if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) {
      throw new Error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD env vars.');
    }
    await assertDisposableTestApi(API_BASE);
    const principal = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
    const instituteId = await ensureInstitute(principal);
    const probe = await testOriginChecks(principal, instituteId);
    await testCsrfChecks(principal, instituteId, probe);
    await testExpiredSession(principal);
    const account = await testInvitationTokens();
    await testPasswordResetTokens(account);
    await testTemporaryPasswordChangeInvalidatesResetTokens();
    await testLoginLimits();
    await testStepUpLimit();
    testSignInCleanup();
  } catch (error) {
    console.error('\n✗ FATAL:', error.message);
    results.failed++;
    results.errors.push('FATAL: ' + error.message);
  }

  console.log('\n╔═══════════════════════════════════════════════════════════╗');
  console.log('║  AUTH SECURITY TEST SUMMARY                               ║');
  console.log('╠═══════════════════════════════════════════════════════════╣');
  console.log(`║  Passed: ${String(results.passed).padStart(3)}  Failed: ${String(results.failed).padStart(3)}                                  ║`);
  console.log('╚═══════════════════════════════════════════════════════════╝');
  if (results.errors.length) results.errors.forEach(error => console.log('  - ' + error));
  process.exit(results.failed > 0 ? 1 : 0);
}

run();
