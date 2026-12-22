/**
 * Cycle 2 QA probe - UX-006: critical-path performance and stability on a representative dataset.
 *
 * Limits and load profile were fixed before the first measurement: decided by Claude under the user's delegation,
 * 23-Dec-2026 IST; not a signed Product Owner approval.
 *   API P95 under 1 s for normal reads and writes; critical page ready under 3 s (P95);
 *   20 virtual users for 15 minutes without API 5xx, deadlock, lock timeout, request timeout or data corruption.
 *   Profile: every user has a session, waits 1-3 s between calls; 80% reads, 20% writes.
 *
 * Run: powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case performance
 *   QA_LOAD_MINUTES shortens the load only for a trial run; the evidence is a pass only with 15 minutes or more.
 */
import os from 'node:os';
import { execFileSync } from 'node:child_process';
import { ADMIN, BASE, Client, INST, IST, PRINCIPAL, playwright, recorder, scalar, sleep, sql } from './cycle2_ux_lib.mjs';
import { INTEGRITY, buildDataset } from './cycle2_ux_dataset.mjs';
import { signIn } from './cycle2_ux_journey.mjs';

const CASE = 'UX-006';
const MINUTES = Number(process.env.QA_LOAD_MINUTES || 15), USERS = 20, ROUNDS = 40, API_P95 = 1000, PAGE_P95 = 3000, TIMEOUT = 30000;
const { check, facts, finish } = recorder('ux_performance', 'cycle2_ux_performance_run1.json');
const stats = (all) => { const s = [...all].sort((a, b) => a - b), at = (p) => Math.round(s[Math.max(0, Math.ceil(s.length * p) - 1)]); return { n: s.length, p50: at(0.5), p95: at(0.95), p99: at(0.99), max: at(1) }; };
const table = (samples) => Object.fromEntries(Object.entries(samples).map(([k, v]) => [k, stats(v)]));
const rnd = (n) => Math.floor(Math.random() * n);
const code = (r) => r.data?.error?.code || r.data?.error || '';

facts.dataset = buildDataset();
facts.limits = { apiP95Ms: API_P95, pageReadyP95Ms: PAGE_P95, users: USERS, minutes: 15, decidedBy: 'Claude under the user\'s delegation, 23-Dec-2026 IST, before any UX-006 measurement; not a signed Product Owner approval' };
facts.setup = {
  computer: `${os.cpus()[0].model.trim()}, ${os.cpus().length} threads, ${Math.round(os.totalmem() / 2 ** 30)} GB RAM, ${os.version()}`,
  server: 'Separate Apache 2.4.58 (64 threads) with PHP 8.3.33 as a module and no opcache, production frontend build, one origin; XAMPP configuration not changed',
  database: `MariaDB ${scalar('SELECT VERSION()')} of the local XAMPP with its default settings (innodb_buffer_pool_size ${Number(scalar('SELECT @@innodb_buffer_pool_size')) / 2 ** 20} MB)`,
  client: 'Load generator, browser, web server and database share this one computer; no network delay', freeMemoryMbAtStart: Math.round(os.freemem() / 2 ** 20),
};
facts.profile = { users: USERS, minutes: MINUTES, thinkTimeMs: [1000, 3000], sessions: '5 sessions of the Principal and 15 Administrator accounts', mix: 'reads 80%: admission list 20, admission detail 10, fee-account list 12, fee-account detail 8, receipts 8, enrollments 6, exam records 6, batches 5, dashboard 5; writes 20%: admission 6, payment 7 (half cash), result 4, approval 3 (Principal; an Administrator saves an admission instead)' };

// Free work for the writes: every id is handed out once.
const applications = Array.from({ length: 900 }, (_, i) => 20001 + i), accounts = Array.from({ length: 912 }, (_, i) => 10001 + i), noResult = accounts.filter((id) => id % 2), openBatches = [];
for (let i = 1; i <= 38; i += 1) openBatches.push(3000 + i);
let serial = 0;
const applicant = () => {
  const n = String(serial += 1).padStart(5, '0'), name = `Load Trainee ${n.replace(/\d/g, (d) => 'ABCDEFGHIJ'[d])}`;
  return { batch_id: openBatches[serial % openBatches.length], dgt_session_code: '82026', admitted_on: IST(), trainee_type: 'TRAINEE', is_dual_mode: false, admission_source: 'MANAGEMENT', previous_iti_training: false, anti_ragging_undertaking: true, admission_undertaking: true,
    student: { full_name: name, nationality: 'Indian', aadhaar_not_available: true, mobile_number: `61000${n}`, gender: 'FEMALE', date_of_birth: '2005-01-01', father_guardian_name: 'Load Father', mother_name: 'Load Mother', category: 'GENERAL', highest_qualification: '10TH', has_disability: false, economically_weaker_section: false, state_reservation_category: 'UR', bihar_domicile: false, perm_address_line: '1 Test Road', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', corr_same_as_permanent: true, email: `load${n}@test.local` },
    qualifications: [{ qualification_level: '10TH', subject_basis: 'OTHER', board_university: 'BSEB', institution_name: 'Load School', roll_number: `L${n}`, passing_year: 2020, total_marks: 500, obtained_marks: 300 }],
    eligibility_qualification: '10TH', declaration: { accepted: true, declared_by: 'APPLICANT', declared_by_name: name, place: 'Patna' } };
};
const PAPERS = sql('SELECT subject_name FROM student_exam_subject_results WHERE exam_attempt_id=1 ORDER BY id').map((r) => r[0]);
const page25 = 'limit=25&offset=0&q=';
const READS = {
  'admission list': (c) => c.get(`${INST}/admissions?limit=25&offset=${25 * rnd(60)}&q=`), 'admission search': (c) => c.get(`${INST}/admissions?${page25}Perf%20Trainee%20${20001 + rnd(900)}`), 'admission detail': (c) => c.get(`${INST}/admissions/${20001 + rnd(900)}`),
  'fee-account list': (c) => c.get(`${INST}/fee-accounts?limit=25&offset=${25 * rnd(30)}&q=`), 'fee-account detail': (c) => c.get(`${INST}/fee-accounts/${10001 + rnd(900)}`), 'receipt list': (c) => c.get(`${INST}/fee-receipts?${page25}`),
  'enrollment list': (c) => c.get(`${INST}/enrollments`), 'exam records': (c) => c.get(`${INST}/exam-records`), 'batch list': (c) => c.get(`${INST}/batches`), dashboard: (c) => c.get(`${INST}/dashboard`),
};
const pay = async (c, cash) => {
  const id = accounts[rnd(accounts.length)], n = (serial += 1);
  return c.post(`${INST}/fee-accounts/${id}/payments`, { idempotency_key: `load-${n}`, amount: '1.00', payment_method: cash ? 'CASH' : 'UPI', reference_number: cash ? null : `LOADUPI${n}`, allocations: [{ charge_id: id + 20000, amount: '1.00' }] });
};
const WRITES = {
  'admission save': (c) => c.post(`${INST}/admissions`, applicant()), 'approval': (c) => c.post(`${INST}/admissions/${applications.shift()}/decision`, { decision: 'APPROVED' }),
  'payment UPI': (c) => pay(c, false), 'payment cash': (c) => pay(c, true),
  'result entry': (c) => c.post(`${INST}/enrollments/${noResult.shift()}/exams`, { course_year: 1, exam_date: '2026-02-15', result_declared_on: '2026-03-01', attendance_percentage: 90, result_status: 'PASS', subjects: PAPERS.map((subject_name) => ({ subject_name, maximum_marks: 100, marks_obtained: 80, result_status: 'PASS' })) }),
};

const principal = await new Client('Principal').login(PRINCIPAL), admin = await new Client('Administrator').login(ADMIN);
for (const c of [principal, admin]) await c.post(`${INST}/cash-drawers/open`, { opening_balance: '0.00' });

// 1. One user: every critical API path, 40 times after 3 warm-up calls.
const single = {}, refused = [];
for (const [name, call] of Object.entries({ ...READS, ...WRITES })) {
  const who = name === 'approval' ? principal : admin; single[name] = [];
  for (let i = -3; i < ROUNDS; i += 1) { const r = await call(who); if (r.status >= 300) refused.push(`${name}: ${r.status} ${code(r)}`); if (i >= 0) single[name].push(r.ms); }
}
facts.singleUserApi = table(single);
check(CASE, `One user: ${ROUNDS} calls of each critical API path all succeed`, !refused.length, refused.slice(0, 5));
check(CASE, `One user: API P95 under ${API_P95} ms on every critical path`, Object.values(facts.singleUserApi).every((s) => s.p95 < API_P95), Object.fromEntries(Object.entries(facts.singleUserApi).map(([k, s]) => [k, `P50 ${s.p50} / P95 ${s.p95} / P99 ${s.p99}`])));

// 2. One user: page ready = from the navigation until the data of the page is shown and its controls answer.
const browser = await playwright.chromium.launch();
const context = await browser.newContext({ viewport: { width: 1366, height: 768 } }), page = await context.newPage();
page.setDefaultTimeout(TIMEOUT); await signIn(page);
const PAGES = { Overview: '/app', 'Admission register': '/app/admissions?tab=application', 'Admission review': '/app/admissions?tab=verification', 'Enrollment register': '/app/admissions?tab=enrollment', 'Fee accounts': '/app/fees?tab=accounts', 'Receipt register': '/app/fees?tab=receipts', 'Exam register': '/app/examinations?tab=attempts' };
facts.hangingPages = [];
const ready = async (url) => {
  const started = performance.now(); await page.goto(BASE + url, { waitUntil: 'commit' });
  // An opening that never gets ready counts with its full waiting time and fails the case; what stood on the screen is kept.
  await page.waitForFunction((overview) => (overview ? /Total Trainees/.test(document.body.innerText) && /1,?[89]\d\d|2,?\d\d\d/.test(document.body.innerText) : document.querySelector('.p-datatable-tbody > tr td:nth-child(2)') && !document.querySelector('.p-datatable-mask')), url === '/app', { polling: 'raf' }).catch(async (e) => {
    facts.hangingPages.push({ url, at: new Date().toISOString(), error: e.message.split('\n')[0], screen: await page.evaluate(() => `${document.visibilityState}: ${document.body.innerText.slice(0, 600)}`).catch((x) => x.message) });
    await page.screenshot({ path: '.qa_work/perf-hanging-page.png' }).catch(() => {});
  });
  return performance.now() - started;
};
const pages = {};
for (const [name, url] of Object.entries(PAGES)) { pages[name] = []; for (let i = -2; i < 30; i += 1) { const ms = await ready(url); if (i >= 0) pages[name].push(ms); } }
const opening = [];
await ready(PAGES['Admission register']);
for (let i = 0; i < 30; i += 1) {
  const started = performance.now(); await page.getByRole('button', { name: 'View application' }).nth(i % 5).click(); await page.locator('[role=dialog] dl').waitFor(); opening.push(performance.now() - started);
  await page.keyboard.press('Escape'); await page.waitForFunction(() => !document.querySelector('[role=dialog]'));
}
pages['Admission details dialog'] = opening;
facts.singleUserPages = table(pages);
check(CASE, `One user: critical page ready under ${PAGE_P95} ms (P95 of 30 openings)`, Object.values(facts.singleUserPages).every((s) => s.p95 < PAGE_P95), Object.fromEntries(Object.entries(facts.singleUserPages).map(([k, s]) => [k, `P50 ${s.p50} / P95 ${s.p95} / P99 ${s.p99}`])));

// 3. Twenty users at the same time.
const clients = [];
for (let i = 0; i < USERS; i += 1) { const c = await new Client(`user ${i + 1}`).login(i < 5 ? PRINCIPAL : { ...ADMIN, email: `perfadmin${i - 4}@test.local` }); c.principal = i < 5; if (i >= 5) { const d = await c.post(`${INST}/cash-drawers/open`, { opening_balance: '0.00' }); if (d.status !== 201) throw new Error(`Drawer: ${d.text}`); } clients.push(c); }
const status = () => Object.fromEntries([...sql("SELECT name, `count` FROM information_schema.INNODB_METRICS WHERE name IN ('lock_deadlocks','lock_timeouts')"), ...sql("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits','Innodb_row_lock_time_max','Innodb_row_lock_time','Aborted_clients','Slow_queries','Threads_connected','Max_used_connections')")]);
const before = status(), counts = () => Object.fromEntries(['admissions', 'enrollments', 'fee_payments', 'fee_receipts', 'student_exam_attempts'].map((t) => [t, Number(scalar(`SELECT COUNT(*) FROM ${t}`))]));
const rowsBefore = counts();
const load = {}, loadPages = {}, problems = [], minutes = {}; let total = 0, saved = { admission: 0, approval: 0, payment: 0, result: 0 };
const MIX = [['admission list', 14], ['admission search', 6], ['admission detail', 10], ['fee-account list', 12], ['fee-account detail', 8], ['receipt list', 8], ['enrollment list', 6], ['exam records', 6], ['batch list', 5], ['dashboard', 5], ['admission save', 6], ['payment UPI', 4], ['payment cash', 3], ['result entry', 4], ['approval', 3]];
const choose = (c) => { let n = rnd(100); const name = MIX.find(([, w]) => (n -= w) < 0)[0]; return name === 'approval' && !c.principal ? 'admission save' : name; };
const began = Date.now(), end = began + MINUTES * 60000, calls = { ...READS, ...WRITES };
facts.loadStarted = new Date(began).toISOString();
await Promise.all([...clients.map(async (c) => {
  await sleep(rnd(3000));
  while (Date.now() < end) {
    const name = choose(c), started = performance.now(); let r;
    try { r = await calls[name](c); if (r.status === 403 && /STEP_UP/.test(r.text)) { c.stepUp = (await c.post('/api/auth/step-up', { password: c.principal ? PRINCIPAL.password : ADMIN.password })).data?.step_up_token || ''; r = await calls[name](c); } }
    catch (e) { r = { status: 0, ms: performance.now() - started, text: e.message }; }
    total += 1; (load[name] ||= []).push(r.ms); (minutes[Math.floor((Date.now() - began) / 60000)] ||= []).push(r.ms);
    if (r.status < 200 || r.status >= 300) problems.push(`${name}: ${r.status} ${r.text.slice(0, 160)}`);
    else if (WRITES[name]) saved[{ 'admission save': 'admission', 'payment UPI': 'payment', 'payment cash': 'payment', 'result entry': 'result', approval: 'approval' }[name]] += 1;
    await sleep(1000 + rnd(2000));
  }
}), (async () => { // The same browser user keeps opening the critical pages during the load.
  while (Date.now() < end - 5000) for (const [name, url] of Object.entries(PAGES)) { if (Date.now() >= end - 5000) break; try { (loadPages[name] ||= []).push(await ready(url)); } catch (e) { problems.push(`page ${name}: ${e.message.slice(0, 160)}`); } await sleep(1500); }
})()]);
check(CASE, 'Every page opening got ready, alone and during the load', !facts.hangingPages.length, facts.hangingPages);
const lasted = (Date.now() - began) / 60000, after = status(), rowsAfter = counts();
await browser.close();
facts.load = { minutes: Math.round(lasted * 100) / 100, requests: total, requestsPerSecond: Math.round(total / lasted / 6) / 10, savedWrites: saved, all: stats(Object.values(load).flat()), byPath: table(load), pages: table(loadPages), p95ByMinute: Object.values(minutes).map((m) => stats(m).p95), errors: problems.length, errorRatePercent: Math.round(problems.length / total * 10000) / 100, freeMemoryMbAtEnd: Math.round(os.freemem() / 2 ** 20) };
const delta = (k) => Number(after[k]) - Number(before[k]);
facts.database = { deadlocks: delta('lock_deadlocks'), lockTimeouts: delta('lock_timeouts'), rowLockWaits: delta('Innodb_row_lock_waits'), rowLockWaitMsTotal: delta('Innodb_row_lock_time'), longestRowLockMs: Number(after.Innodb_row_lock_time_max), slowQueries: delta('Slow_queries'), abortedClients: delta('Aborted_clients'), mostConnections: Number(after.Max_used_connections), note: 'Counters of the whole local MariaDB server during the load' };
check(CASE, `${USERS} users worked for at least 15 minutes with reads and writes`, lasted >= 15 && clients.length === USERS && Object.values(saved).every((n) => n > 50), { minutes: facts.load.minutes, requests: total, perSecond: facts.load.requestsPerSecond, savedWrites: saved });
check(CASE, `${USERS} users: no API 5xx, no timeout and no refused call`, !problems.length, { errors: problems.length, first: problems.slice(0, 8) });
check(CASE, `${USERS} users: API P95 under ${API_P95} ms on every path`, Object.values(facts.load.byPath).every((s) => s.p95 < API_P95), Object.fromEntries(Object.entries(facts.load.byPath).map(([k, s]) => [k, `n ${s.n} P50 ${s.p50} / P95 ${s.p95} / P99 ${s.p99}`])));
check(CASE, `${USERS} users: critical page ready under ${PAGE_P95} ms (P95)`, Object.values(facts.load.pages).every((s) => s.p95 < PAGE_P95), Object.fromEntries(Object.entries(facts.load.pages).map(([k, s]) => [k, `n ${s.n} P50 ${s.p50} / P95 ${s.p95}`])));
check(CASE, 'No deadlock and no lock timeout in the database during the load', facts.database.deadlocks === 0 && facts.database.lockTimeouts === 0, facts.database);
const recovered = []; for (let i = 0; i < 30; i += 1) recovered.push((await READS['admission list'](admin)).ms);
facts.afterLoad = stats(recovered);
check(CASE, 'Recovery: right after the load one user gets the list within the limit again', facts.afterLoad.p95 < API_P95, facts.afterLoad);
const grown = Object.fromEntries(Object.keys(rowsAfter).map((t) => [t, rowsAfter[t] - rowsBefore[t]]));
check(CASE, 'Every confirmed write is in the database exactly once', grown.admissions === saved.admission && grown.enrollments === saved.approval && grown.fee_payments === saved.payment && grown.fee_receipts === saved.payment && grown.student_exam_attempts === saved.result, { confirmed: saved, newRows: grown });
const wrong = Object.fromEntries(Object.entries(INTEGRITY).map(([k, q]) => [k, Number(scalar(q))]));
check(CASE, 'Money, numbers and seats agree after the load (every count is 0)', Object.values(wrong).every((n) => n === 0), wrong);
const log = execFileSync('powershell', ['-NoProfile', '-Command', `(Select-String -Path '.qa_work/ux-httpd-${new URL(BASE).port}.error.log' -Pattern 'PHP (Fatal|Warning)|\\[error\\]|:error\\]|:crit\\]' | Measure-Object).Count`], { encoding: 'utf8' }).trim();
check(CASE, 'The web server log has no PHP error', log === '0', `${log} lines`);

// Bottleneck, reported and not a limit of this case: sign-ins from one address (an ITI shares one) are checked one by one,
// each waiting at most 5 s for its turn; after that the answer is 429 although nobody mistyped a password.
const signInOnce = async () => { const r = await new Client('sign-in').req('/api/auth/login', { method: 'POST', body: { identifier: PRINCIPAL.email, password: PRINCIPAL.password } }); return { status: r.status, ms: r.ms }; };
const alone = []; for (let i = 0; i < 30; i += 1) alone.push((await signInOnce()).ms);
const together = async (n) => { const all = await Promise.all(Array.from({ length: n }, signInOnce)); return { signedIn: all.filter((r) => r.status === 200).length, refused429: all.filter((r) => r.status === 429).length, longestMs: Math.round(Math.max(...all.map((r) => r.ms))) }; };
facts.bottlenecks = { signInOneByOne: stats(alone), signIn8AtTheSameMoment: await together(8), signIn20AtTheSameMoment: await together(20), unpagedLists: 'The enrollment and exam-record lists answer with every record of the institute in one response' };
console.log(`INFO | bottlenecks | ${JSON.stringify(facts.bottlenecks)}`);
process.exitCode = finish() ? 1 : 0;
