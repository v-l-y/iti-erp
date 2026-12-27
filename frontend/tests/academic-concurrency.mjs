/**
 * ITI ERP — concurrent academic transition regression.
 * Run after the API suite (or any setup that has an active institute and open batch) on a disposable DB.
 * It repeatedly races SIDH confirmation against enrollment withdrawal. Both requests must complete without a
 * server error or deadlock response and the final admission/enrollment state must match whichever ran first.
 */
import { randomBytes } from 'node:crypto';
import { assertDisposableTestApi } from './test-environment.mjs';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;
const rounds = Number(process.env.CONCURRENCY_ROUNDS || 6);
const results = { passed: 0, failed: 0, errors: [] };

function log(label, ok, detail = '') {
  console.log(`  ${ok ? '✓' : '✗'} ${label}${detail ? ' — ' + detail : ''}`);
  if (ok) results.passed++;
  else { results.failed++; results.errors.push(`${label}: ${detail}`); }
  return ok;
}

async function req(path, opts = {}) {
  const headers = { Accept: 'application/json', Origin: FRONTEND_URL, ...opts.headers };
  if (opts.csrf) headers['X-CSRF-Token'] = opts.csrf;
  if (opts.cookie) headers.Cookie = opts.cookie;
  const res = await fetch(`${API_BASE}${path}`, {
    method: opts.method || 'GET',
    headers,
    body: opts.body === undefined ? undefined : JSON.stringify(opts.body),
    redirect: 'manual',
  });
  const text = await res.text();
  let data = null;
  try { data = text ? JSON.parse(text) : null; } catch { data = text; }
  return { status: res.status, data };
}

async function login(identifier, password) {
  const res = await fetch(`${API_BASE}/api/auth/login`, {
    method: 'POST',
    headers: { Accept: 'application/json', Origin: FRONTEND_URL, 'Content-Type': 'application/json' },
    body: JSON.stringify({ identifier, password }),
  });
  const data = await res.json().catch(() => null);
  if (res.status !== 200) throw new Error(`Login failed: ${res.status} ${JSON.stringify(data)}`);
  const cookie = (res.headers.get('set-cookie') || '').split(';')[0];
  const csrfRes = await req('/api/auth/csrf', { cookie });
  if (csrfRes.status !== 200) throw new Error(`CSRF failed: ${csrfRes.status}`);
  return { cookie, csrf: csrfRes.data.csrf_token };
}

function candidateBody(batch, tag) {
  const suffix= String(Date.now()).slice(-8) + String(tag);
  const mobile = '6' + String(Math.floor(100000000 + Math.random() * 899999999)).slice(0, 9);
  return {
    batch_id: batch.id, dgt_session_code: batch.dgt_session_code,
    admitted_on: new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' }),
    trainee_type: 'TRAINEE', is_dual_mode: batch.is_dst_affiliated === 1, admission_source: 'MANAGEMENT',
    residential_certificate_number: 'RC/' + suffix, residential_certificate_issue_date: '2020-01-01',
    residential_certificate_authority: 'Circle Officer, Patna', previous_iti_training: false,
    medical_fitness_certified: true, anti_ragging_undertaking: true, admission_undertaking: true,
    student: {
      full_name: 'Concurrent Trainee', nationality: 'Indian', aadhaar_not_available: true,
      mobile_number: mobile, email: `concurrent.${suffix}@test.local`, gender: 'MALE', date_of_birth: '2005-01-01',
      father_guardian_name: 'Father Name', mother_name: 'Mother Name', category: 'GENERAL',
      highest_qualification: '10TH', has_disability: false, economically_weaker_section: false,
      state_reservation_category: 'UR', bihar_domicile: true, perm_address_line: '123 Test St',
      perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali',
      perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true,
    },
    qualifications: [{
      qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', board_university: 'BSEB',
      institution_name: 'Test School', roll_number: 'CONC-' + suffix, passing_year: 2020,
      total_marks: 500, obtained_marks: 300, mathematics_passed: true, science_passed: true,
    }],
    eligibility_qualification: '10TH',
    declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: 'Concurrent Trainee', place: 'Patna' },
  };
}

async function main() {
  console.log('╔═══════════════════════════════════════════════════════════╗');
  console.log('║  ITI ERP — Concurrent SIDH Confirmation / Withdrawal      ║');
  console.log('╚═══════════════════════════════════════════════════════════╝');
  if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) throw new Error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD.');
  await assertDisposableTestApi(API_BASE);
  const session = await login(PRINCIPAL_EMAIL, PRINCIPAL_PASSWORD);
  const me = await req('/api/me', { cookie: session.cookie });
  const instituteId = me.data?.active_institute?.id;
  if (!instituteId) throw new Error('Run this after the API suite or initial institute setup.');
  const base = `/api/institutes/${instituteId}`;
  const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Kolkata' });
  const batches = (await req(`${base}/batches`, { cookie: session.cookie })).data?.data || [];
  const batch = batches.find(row => row.status === 'ACTIVE' && row.admission_status === 'Open'
    && Number(row.approved_admissions) < Number(row.seat_capacity)
    && row.admission_start_date && row.admission_start_date <= today && today <= row.admission_end_date);
  if (!batch) throw new Error('No open batch with a vacant seat is available for the concurrency check.');
  const post = (path, body) => req(path, { method: 'POST', cookie: session.cookie, csrf: session.csrf, body });
  const outcomes = { portalFirst: 0, withdrawalFirst: 0 };

  for (let round = 1; round <= rounds; round++) {
    const tag = String(round) + randomBytes(2).toString('hex');
    const created = await post(`${base}/admissions`, candidateBody(batch, tag));
    if (!log(`Round ${round}: create candidate`, created.status === 201, `status ${created.status} ${JSON.stringify(created.data)}`)) break;
    const admissionId = created.data.id;
    const approved = await post(`${base}/admissions/${admissionId}/decision`, {
      decision: 'APPROVED', decision_note: 'Concurrent SIDH/withdrawal regression candidate',
    });
    if (!log(`Round ${round}: approve candidate`, approved.status === 200, `status ${approved.status} ${JSON.stringify(approved.data)}`)) break;
    const enrollmentId = approved.data?.fee_account?.enrollment_id;
    if (!log(`Round ${round}: provisional enrollment exists`, Number(enrollmentId) > 0, JSON.stringify(approved.data))) break;
    const srn = 'SRNC' + tag.toUpperCase() + randomBytes(2).toString('hex').toUpperCase();
    const prn = 'PRNC' + tag.toUpperCase() + randomBytes(2).toString('hex').toUpperCase();
    const det = await post(`${base}/admissions/${admissionId}/portal-status`, {
      portal_status: 'DET_UPLOADED', portal_reference: 'DET-CONCURRENT-' + tag, state_registration_number: srn,
    });
    if (!log(`Round ${round}: mark DET uploaded`, det.status === 200, `status ${det.status} ${JSON.stringify(det.data)}`)) break;

    // Odd rounds are simultaneous. Even rounds delay verification briefly so the other serialization order
    // (withdrawal commits first, verification must receive ENROLLMENT_ENDED) is covered deterministically too.
    const confirmDelay = round % 2 === 0 ? 100 : 0;
    const [confirmed, withdrawn] = await Promise.all([
      (async () => {
        if (confirmDelay) await new Promise(resolve => setTimeout(resolve, confirmDelay));
        return post(`${base}/admissions/${admissionId}/portal-status`, {
          portal_status: 'SIDH_VERIFIED', portal_reference: 'SIDH-CONCURRENT-' + tag,
          prn, state_registration_number: srn,
        });
      })(),
      post(`${base}/enrollments/${enrollmentId}/status`, {
        status: 'WITHDRAWN', ended_reason: 'Concurrent SIDH verification / withdrawal regression',
      }),
    ]);
    const confirmFirstRevoked = confirmed.status === 409 && confirmed.data?.error?.code === 'ENROLLMENT_ENDED';
    log(`Round ${round}: neither request returns a server/deadlock error`,
      confirmed.status < 500 && withdrawn.status < 500
        && confirmed.data?.error?.code !== 'CONCURRENT_UPDATE' && withdrawn.data?.error?.code !== 'CONCURRENT_UPDATE',
      `confirm=${confirmed.status} ${confirmed.data?.error?.code || ''}; withdraw=${withdrawn.status} ${withdrawn.data?.error?.code || ''}`);
    log(`Round ${round}: withdrawal succeeds`, withdrawn.status === 200, `status ${withdrawn.status} ${JSON.stringify(withdrawn.data)}`);
    log(`Round ${round}: SIDH confirmation is either accepted before withdrawal or explicitly refused after it`,
      confirmed.status === 200 || confirmFirstRevoked,
      `status ${confirmed.status} ${JSON.stringify(confirmed.data)}`);
    const enrollments = (await req(`${base}/enrollments?limit=100&offset=0&batch_id=${batch.id}`, { cookie: session.cookie })).data?.data || [];
    const enrollment = enrollments.find(row => Number(row.id) === Number(enrollmentId));
    const admission = (await req(`${base}/admissions/${admissionId}`, { cookie: session.cookie })).data?.data;
    log(`Round ${round}: enrollment ends WITHDRAWN`, enrollment?.status === 'WITHDRAWN', JSON.stringify(enrollment));
    if (confirmed.status === 200) {
      outcomes.portalFirst++;
      log(`Round ${round}: accepted verification matches the admission final state`,
        admission?.portal_status === 'SIDH_VERIFIED' && admission?.prn === prn && admission?.verification_status === 'VERIFIED',
        JSON.stringify({ portal_status: admission?.portal_status, verification_status: admission?.verification_status }));
    } else {
      outcomes.withdrawalFirst++;
      log(`Round ${round}: refused verification leaves the official stage unchanged`,
        admission?.portal_status === 'DET_UPLOADED' && admission?.prn === null,
        JSON.stringify({ portal_status: admission?.portal_status, prn: admission?.prn }));
    }
  }
  log('Both concurrency orderings were exercised when at least two rounds ran',
    rounds < 2 || (outcomes.portalFirst > 0 && outcomes.withdrawalFirst > 0), JSON.stringify(outcomes));
  console.log(`\nConcurrency rounds completed: portal-first ${outcomes.portalFirst}, withdrawal-first ${outcomes.withdrawalFirst}`);
}

try {
  await main();
} catch (error) {
  console.error('\n✗ FATAL:', error.message);
  results.failed++;
  results.errors.push('FATAL: ' + error.message);
}
console.log('\n╔═══════════════════════════════════════════════════════════╗');
console.log('║  ACADEMIC CONCURRENCY SUMMARY                             ║');
console.log('╠═══════════════════════════════════════════════════════════╣');
console.log(`║  Passed: ${String(results.passed).padStart(3)}  Failed: ${String(results.failed).padStart(3)}                                  ║`);
console.log('╚═══════════════════════════════════════════════════════════╝');
results.errors.forEach(error => console.log('  - ' + error));
process.exit(results.failed ? 1 : 0);
