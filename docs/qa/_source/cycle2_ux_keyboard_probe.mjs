/**
 * Cycle 2 QA probe - UX-001: the critical journeys by keyboard only, with a visible focus at every stop.
 * Every action is a key press (cycle2_ux_keys.mjs); scripts only read the page. The saved records are checked in the clone.
 * Four journeys run side by side, each with its own signed-in browser context and its own trainee.
 * Run: powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case keyboard
 */
import path from 'node:path';
import { Keys } from './cycle2_ux_keys.mjs';
import { BASE, SHOTS, IST, PRINCIPAL, dmy, examFixture, playwright, recorder, scalar, sql } from './cycle2_ux_lib.mjs';

const CASE = 'UX-001';
const { check, facts, finish } = recorder('ux_keyboard', 'cycle2_ux_keyboard_run1.json');
const RUN = Date.now().toString(36).slice(-5);
const NAME = `Keyboard Trainee ${RUN.replace(/[0-9]/g, (d) => 'abcdefghij'[d])}`;
const today = IST();
examFixture();
// Trainees of the approval and payment journeys, so that neither waits for another journey.
sql("UPDATE students SET full_name='Approval Ready Trainee' WHERE id=2; UPDATE students SET full_name='Payment Ready Trainee' WHERE id=13;");

const browser = await playwright.chromium.launch();
const serverErrors = [], consoleErrors = [], drivers = [];

const brief = (s) => (s.body ? 'BODY (focus lost)' : `${s.region}:${s.id || s.name}`.slice(0, 90));
/** One journey: its own page, keyboard driver and helpers. */
async function track(run) {
  const page = await (await browser.newContext({ viewport: { width: 1366, height: 768 } })).newPage();
  page.setDefaultTimeout(15000);
  page.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 500) serverErrors.push(`${r.status()} ${r.url()}`); });
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 200)); });
  page.on('pageerror', (e) => consoleErrors.push(e.message));
  const k = new Keys(page);
  drivers.push(k);
  const shot = (name) => page.screenshot({ path: path.join(SHOTS, `ux001-${name}.png`) });
  const settled = async () => { await page.waitForLoadState('networkidle'); await page.waitForFunction(() => !document.querySelector('.p-datatable-mask')); await k.settle(); await page.waitForTimeout(150); };
  const dialogs = () => page.locator('[role=dialog]').count();
  const closed = async (n = 0) => { await page.waitForFunction((want) => document.querySelectorAll('[role=dialog]').length <= want, n); await settled(); };

  /** The side menu is one Tab stop per group; the arrow keys move inside it. */
  async function navigate(label) {
    for (let i = 0; i < 60; i += 1) {
      const menu = await page.evaluate(() => {
        const m = document.activeElement;
        if (m?.getAttribute('role') !== 'menu') return null;
        const all = [...m.querySelectorAll('[role=menuitem]')], now = m.querySelector('.p-focus');
        return { now: now?.innerText.trim() || '', last: all.at(-1) === now };
      });
      if (menu?.now === label) { await k.press('Enter'); await settled(); return; }
      if (menu && !menu.last) { await k.press('ArrowDown'); await k.settle(); } else await k.step();
    }
    throw new Error(`Menu entry not reached: ${label}`);
  }
  /** A full Tab cycle and a full Shift+Tab cycle inside the open dialog. */
  async function cycle(label) {
    const ring = async (key) => {
      const start = await k.step(key), seen = [start];
      for (let i = 0; i < 160; i += 1) { const s = await k.step(key); if (s.id === start.id && s.name === start.name && s.y === start.y) return { seen, back: true }; seen.push(s); }
      return { seen, back: false };
    };
    const forward = await ring('Tab');
    const reverse = await ring('Shift+Tab');
    const all = [...forward.seen, ...reverse.seen];
    const key = (s) => s.id || s.name;
    const inForm = forward.seen.filter((s) => s.form);
    const jumps = inForm.filter((s, i) => i && inForm[i - 1].form === s.form && s.formY < inForm[i - 1].formY - 60 && key(s) !== key(inForm[0])).map((s) => `${key(s)}@${s.formY}`);
    check(CASE, `${label}: Tab and Shift+Tab each cycle through the whole dialog and come back, never leaving it`,
      forward.back && reverse.back && all.every((s) => !s.body && s.region === 'dialog') && new Set(forward.seen.map(key)).size === new Set(reverse.seen.map(key)).size,
      `forward ${forward.seen.length} stops, reverse ${reverse.seen.length} stops; outside=${all.filter((s) => s.body || s.region !== 'dialog').map(brief).join(', ') || 'none'}`);
    // One backward jump is the wrap from the last control to the first.
    check(CASE, `${label}: focus order follows the visual order of the form`, jumps.length === 0, `order: ${inForm.map(key).join(' > ').slice(0, 1500)}; jumps back: ${jumps.join(', ') || 'none'}`);
    return forward.seen;
  }
  /** After a dialog closes the focus must be on the control that opened it (or a named equivalent), not lost. */
  async function returned(label, expected) {
    // A row's button comes back with its reloaded list, so the focus is awaited for the time a person would notice.
    const started = Date.now();
    await page.waitForFunction(() => document.activeElement && document.activeElement !== document.body, null, { timeout: 4000 }).catch(() => {});
    const waited = Date.now() - started;
    const s = await k.at();
    check(CASE, `${label}: focus returns to the trigger when the dialog closes`, !s.body && expected.test(s.name) && s.inView && s.focusVisible, `${brief(s)}; waited ${waited} ms`);
  }
  async function stage(name, run) {
    try { await run(); } catch (error) { check(CASE, `${name}: completed by keyboard`, false, error.message.slice(0, 600)); await shot(`FAILED-${name.replace(/\W+/g, '-')}`); await page.keyboard.press('Escape'); }
  }
  const search = async (text) => { await k.enter(/^Search /, text); await page.waitForTimeout(450); await settled(); };
  const signIn = async () => {
    // Sign-ins from one address are checked one by one; the other journeys wait for the sign-in journey.
    await loginChecked;
    await page.goto(`${BASE}/login`); await page.waitForSelector('#auth-identifier'); await settled();
    await k.enter('auth-identifier', PRINCIPAL.email); await k.enter('auth-password', PRINCIPAL.password); await k.press('Enter');
    await page.waitForURL('**/app'); await settled();
  };
  await run({ page, k, shot, settled, dialogs, closed, navigate, cycle, returned, stage, search, signIn });
}

let loginDone; const loginChecked = new Promise((r) => { loginDone = r; });
await Promise.all([
  track(async ({ page, k, shot, settled, dialogs, closed, navigate, cycle, returned, stage, search, signIn }) => {
    await stage('Login', async () => {
      await page.goto(`${BASE}/login`); await page.waitForSelector('#auth-identifier'); await settled();
      const order = []; for (let i = 0; i < 6; i += 1) order.push(await k.step());
      check(CASE, 'Login: Tab order is identifier, password, forgot password, sign in', order[0].id === 'auth-identifier' && order[1].id === 'auth-password' && order.some((s) => /Forgot/.test(s.name)) && order.some((s) => /^Sign in/.test(s.name)), order.map(brief).join(' > '));
      await k.enter('auth-identifier', PRINCIPAL.email, { key: 'Shift+Tab' });
      await k.enter('auth-password', 'not-the-password'); await shot('login-focus');
      await k.press('Enter'); await page.locator('.error-notice').waitFor(); await settled();
      const after = await k.at();
      check(CASE, 'Login: a refused sign-in keeps the focus in the form with the message shown', after.id === 'auth-password' && after.inView, `${brief(after)}; ${await page.locator('.error-notice').innerText()}`);
      await k.press('Control+a'); await k.type(PRINCIPAL.password);
      await k.activate(/^Sign in/); await page.waitForURL('**/app'); await settled();
      check(CASE, 'Login: completed by keyboard', (await page.locator('.brand-name').innerText()) === 'ITI ERP', page.url());
    });

    loginDone();
    await stage('Navigation', async () => {
      await page.goto(`${BASE}/app/admissions?tab=application`); await settled();
      const first = await k.step();
      const isSkip = /skip to/i.test(first.name) && first.inView && first.uncovered;
      let target = null, next = null;
      if (isSkip) { await shot('skip-link'); await k.press('Enter'); await k.settle(); target = await page.evaluate(() => document.activeElement?.id); next = await k.step(); }
      check(CASE, 'Skip link: the first Tab stop is a visible "Skip to main content" link that moves the focus past the menu into the page', isSkip && target === 'main-content' && next?.region === 'main', `first stop=${brief(first)}; focus after Enter=${target}; next stop=${next ? brief(next) : '-'}`);
      const marks = await page.evaluate(() => ({ main: document.querySelectorAll('main').length, header: document.querySelectorAll('header').length, nav: document.querySelectorAll('nav').length, footer: document.querySelectorAll('footer').length, h1: document.querySelectorAll('h1').length, positiveTabindex: document.querySelectorAll('[tabindex]:not([tabindex="0"]):not([tabindex="-1"])').length }));
      check(CASE, 'Landmarks: one main, a header, navigation, footer and one page heading; no positive tabindex', marks.main === 1 && marks.header === 1 && marks.nav >= 1 && marks.footer === 1 && marks.h1 === 1 && marks.positiveTabindex === 0, marks);
    });

    await stage('Admission', async () => {
      await page.goto(`${BASE}/app`); await settled();
      await navigate('Admission');
      await k.activate(/^New admission/); await page.locator('#application-batch_id').waitFor(); await settled();
      await cycle('Admission form');
      // Leaving a filled form asks first; both answers work by keyboard.
      await k.enter('application-full_name', 'Discard Me'); await k.press('Escape');
      await page.getByRole('button', { name: /^Keep filling/ }).waitFor(); await settled();
      const question = await k.at();
      check(CASE, 'Admission form: Escape on a filled form asks before closing and focuses "Keep filling"', /^Keep filling/.test(question.name), brief(question));
      await k.press('Enter'); await closed(1);
      const back = await k.at();
      check(CASE, 'Admission form: "Keep filling" returns the focus to the field that was being filled', back.id === 'application-full_name' && back.text === 'Discard Me', brief(back));
      await k.press('Escape'); await page.getByRole('button', { name: /^Keep filling/ }).waitFor(); await settled();
      await k.activate(/^Close without saving/); await closed();
      await returned('Admission form closed without saving', /^New admission/);

      await k.press('Enter'); await page.locator('#application-batch_id').waitFor(); await settled();
      await k.activate(/^Save admission/); await settled();
      const afterError = await k.at();
      const summary = await page.locator('[role=dialog] .error-notice').first().innerText();
      check(CASE, 'Admission errors: a refused save keeps the focus in the dialog and shows the error summary', !afterError.body && afterError.region === 'dialog' && /fields to fix/.test(summary), `${brief(afterError)}; ${summary.slice(0, 200)}`);
      let hops = 0; let link; do { link = await k.step(); hops += 1; } while (link.tag !== 'A' && hops < 8);
      await shot('admission-error-summary');
      await k.press('Enter'); await page.waitForTimeout(700); await settled();
      const jumped = await k.at();
      check(CASE, 'Admission errors: the first error link is a few Tabs away and moves the focus to its visible field', link.tag === 'A' && hops <= 3 && /^application-/.test(jumped.id) && jumped.inView && jumped.uncovered, `hops=${hops} link=${link.name.slice(0, 90)} -> ${brief(jumped)}`);

      await k.choose('application-batch_id', /2015-U1-S1-2026-I/, { key: 'Shift+Tab' }); await settled();
      await k.choose('application-admission_source', /Management/i);
      await k.enter('application-full_name', NAME); await k.enter('application-father_guardian_name', 'Test Father'); await k.enter('application-mother_name', 'Test Mother');
      await k.enter('application-date_of_birth', '01/01/2004');
      await k.choose('application-gender', /^Male/);
      await k.enter('application-mobile_number', scalar('SELECT mobile_number FROM students WHERE id=5'));
      await k.enter('application-email', `kb.${RUN}@test.local`);
      await k.choose('application-category', /^General/); await k.choose('application-state_reservation_category', /UR|Unreserved|General/i);
      await k.choose('application-bihar_domicile', /^No/);
      await k.enter('application-perm_address_line', '1 Test Road'); await k.enter('application-perm_village_city', 'Patna'); await k.enter('application-perm_post_office', 'Patna GPO');
      await k.enter('application-perm_police_station', 'Kotwali'); await k.enter('application-perm_district', 'Patna'); await k.enter('application-perm_state', 'Bihar'); await k.enter('application-perm_pin_code', '800001');
      await k.choose(/^Board \/ University/, /^CBSE/);
      await k.enter(/^School \/ Institute Name/, 'Test School'); await k.enter(/^Roll Number/, `KB${RUN}`); await k.enter(/^Passing year/, '2021');
      await k.enter(/^Total marks/, '500'); await k.enter(/^Obtained marks/, '300');
      await k.enter('application-admitted_on', dmy(today));
      await k.choose('application-previous_iti_training', /^No/); await k.choose('application-admission_undertaking', /^Yes/);
      await k.choose('application-aadhaar_not_available', /^No Aadhaar/);
      await k.choose('application-declaration_accepted', /^Yes/); await k.choose('application-anti_ragging_undertaking', /^Yes/);
      await k.enter('application-declared_by_name', NAME); await k.enter('application-declared_place', 'Patna');
      await shot('admission-filled');
      // The mobile number of another trainee: the server refuses it, which the form cannot know beforehand.
      await k.activate(/^Save admission/); await page.locator('[role=dialog] .error-notice').first().waitFor(); await settled(); await page.waitForTimeout(700);
      const conflict = await k.at();
      check(CASE, 'Admission: a refusal by the server keeps the focus in the dialog with the message in view', conflict.region === 'dialog' && await page.locator('[role=dialog] .error-notice').first().evaluate((e) => { const r = e.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }), `${brief(conflict)}; ${(await page.locator('[role=dialog] .error-notice').first().innerText()).slice(0, 200)}`);
      await k.enter('application-mobile_number', `9${String(Date.now()).slice(-9)}`, { key: 'Shift+Tab' });
      await k.activate(/^Save admission/); await closed().catch(async (e) => { throw new Error(`${e.message.slice(0, 80)} :: ${await page.locator('[role=dialog] .error-notice').allInnerTexts()}`); });
      const saved = sql(`SELECT a.id, a.admission_status, s.date_of_birth, a.admitted_on FROM admissions a JOIN students s ON s.id=a.student_id WHERE s.full_name='${NAME}'`);
      check(CASE, 'Admission: completed and saved by keyboard', saved.length === 1 && saved[0][1] === 'PENDING' && saved[0][2] === '2004-01-01' && saved[0][3] === today, `row=${saved.join()}; ${await page.locator('[role=status]').first().innerText()}`);
      facts.admissionId = Number(saved[0]?.[0]);
      await returned('Admission saved', /^New admission/);
    });
  }),
  track(async ({ page, k, shot, settled, dialogs, closed, navigate, cycle, returned, stage, search, signIn }) => {
    await signIn();
    await stage('Approval', async () => {
      await navigate('Admission');
      await search('Approval Ready Trainee');
      await k.activate(/^View application/); await page.locator('[role=dialog] dl').first().waitFor(); await settled();
      await cycle('View application');
      await k.press('Escape'); await closed(); await returned('View application', /^View application/);
      await k.activate(/^More actions/); await page.locator('[role=menu][id*=overlay], .p-menu-overlay').first().waitFor(); await settled();
      const inMenu = await k.at(); await k.press('Escape'); await settled(); const outMenu = await k.at();
      check(CASE, 'Row menu: opens with Enter, takes the focus, and Escape returns it to "More actions"', inMenu.role === 'menu' && /^More actions/.test(outMenu.name), `${brief(inMenu)} -> ${brief(outMenu)}`);
      const review = async () => {
        await k.activate(/^More actions/); await page.locator('.p-menu-overlay').waitFor(); await settled();
        for (let i = 0; i < 8; i += 1) { if (await page.evaluate(() => document.querySelector('.p-menu-overlay .p-focus')?.innerText.trim() === 'Review')) break; await k.press('ArrowDown'); await k.settle(); }
        await k.press('Enter'); await page.locator('#verification-admission_status').waitFor(); await settled();
      };
      await review(); await cycle('Review form');
      await k.press('Escape'); await closed(); await returned('Review cancelled', /^(More actions|Review)/);
      await review();
      await k.activate(/^Save|^Review admission/); await settled();
      const refused = await k.at();
      check(CASE, 'Review errors: a missing decision keeps the focus in the dialog with the error shown', refused.region === 'dialog' && await page.locator('#verification-admission_status-error').isVisible(), brief(refused));
      await k.choose('verification-admission_status', /^Approved/i);
      await k.enter('verification-decision_note', 'Checked by keyboard');
      await shot('approval');
      await k.activate(/^Save/); await closed();
      const row = sql(`SELECT a.admission_status, e.id, e.status FROM admissions a LEFT JOIN enrollments e ON e.admission_id=a.id WHERE a.id=2`)[0];
      check(CASE, 'Approval: completed by keyboard', row?.[0] === 'APPROVED' && row?.[2] === 'PROVISIONAL', row?.join());
      await returned('Approval saved (the reviewed row stays in the list)', /^(More actions|View application|New admission|Search)/);
    });
  }),
  track(async ({ page, k, shot, settled, dialogs, closed, navigate, cycle, returned, stage, search, signIn }) => {
    await signIn();
    await stage('Payment', async () => {
      await navigate('Fees');
      await k.activate(/^Cash drawer/); await settled(); await k.activate(/^Drawer action/); await page.locator('#cash-action').waitFor(); await settled();
      await k.choose('cash-action', /^Open/i); await k.enter('cash-opening_balance', '0'); await k.activate(/^Save/); await closed();
      await returned('Drawer opened', /^Drawer action/);
      await k.activate(/^Student accounts/, { key: 'Shift+Tab' }); await settled();
      await k.activate(/^Open fee account/); await page.locator('#accounts-enrollment_id').waitFor(); await settled();
      await k.to('accounts-enrollment_id'); await k.press('ArrowDown'); await page.locator('[role=listbox]').waitFor(); await settled();
      await k.type('Payment Ready Trainee'); await page.waitForTimeout(700); await settled(); await k.press('ArrowDown');
      const picked = await page.evaluate(() => document.querySelector('[role=option].p-focus')?.innerText || '');
      await k.press('Enter'); await settled();
      check(CASE, 'Searched picker: typing filters it and Enter chooses the trainee', picked.includes('Payment Ready Trainee'), picked);
      await k.activate(/^Save/); await closed();
      const accountId = Number(scalar(`SELECT id FROM student_fee_accounts WHERE enrollment_id=4`));
      await search('Payment Ready Trainee');
      await k.activate(/^Record payment/); await page.locator('#payments-amount').waitFor(); await settled();
      await cycle('Payment form');
      await k.press('Escape'); await closed(); await returned('Payment form cancelled', /^Record payment/);
      // The list reloads and the search runs again when the form closes; their answers may arrive in either order.
      for (const [order, slow] of [['whole list answers last', (q) => q === ''], ['search answers last', (q) => q !== '']]) {
        const accounts = (url) => /\/fee-accounts$/.test(url.pathname) && url.searchParams.has('q');
        await page.route(accounts, async (route) => { if (slow(new URL(route.request().url()).searchParams.get('q'))) await new Promise((r) => { setTimeout(r, 1500); }); await route.continue().catch(() => {}); });
        await k.activate(/^Record payment/); await page.locator('#payments-amount').waitFor(); await settled();
        await k.press('Escape'); await page.waitForTimeout(2300); await closed();
        await returned(`Payment form cancelled, ${order}`, /^Record payment/);
        const names = await page.locator('[data-row-actions]').evaluateAll((all) => all.map((e) => e.closest('tr').innerText)).catch(() => []);
        const rows = names.length ? names : await page.locator('.p-datatable-tbody > tr').allInnerTexts();
        check(CASE, `Payment form cancelled, ${order}: the list still shows only the searched trainee`, rows.length === 1 && rows[0].includes('Payment Ready Trainee'), `${rows.length} rows; search box: ${await page.locator('input[name=search]').inputValue()}`);
        await page.unroute(accounts);
      }
      await k.activate(/^Record payment/);
      await page.locator('#payments-amount').waitFor(); await settled();
      await k.activate(/^Post payment/); await settled();
      const refused = await k.at();
      check(CASE, 'Payment errors: missing amount and method keep the focus in the dialog with field errors shown', refused.region === 'dialog' && await page.locator('#payments-amount-error, #payments-payment_method-error').count() >= 1, brief(refused));
      await k.enter('payments-amount', '100'); await k.choose('payments-payment_method', /^Cash/i);
      await k.enter('payments-next_due_date', dmy(`${Number(today.slice(0, 4)) + 1}-01-20`));
      await shot('payment');
      await k.activate(/^Post payment/); await closed();
      const pay = sql(`SELECT p.amount, p.payment_method, p.status, r.receipt_number FROM fee_payments p JOIN fee_receipts r ON r.payment_id=p.id WHERE p.student_fee_account_id=${accountId}`);
      check(CASE, 'Payment: one cash payment posted by keyboard', pay.length === 1 && pay[0][0] === '100.00' && pay[0][1] === 'CASH' && pay[0][2] === 'POSTED', pay.join(' | '));
      await returned('Payment posted', /^(Record payment|Open fee account|Search|More actions)/);
      // The charges of the account arrive only after "Post payment" was pressed.
      let release; const held = new Promise((r) => { release = r; });
      const account = (url) => /\/fee-accounts\/\d+$/.test(url.pathname);
      await page.route(account, async (route) => { await held; await route.continue().catch(() => {}); });
      await k.activate(/^Record payment/); await page.locator('#payments-amount').waitFor(); await k.settle();
      await k.enter('payments-amount', '50'); await k.choose('payments-payment_method', /^Cash/i);
      await k.activate(/^Post payment/); await page.waitForTimeout(600);
      const early = await page.locator('[role=dialog] .error-notice').allInnerTexts(); release();
      await closed().catch(() => {});
      const second = Number(scalar(`SELECT COUNT(*) FROM fee_payments WHERE student_fee_account_id=${accountId} AND amount=50 AND status='POSTED'`));
      check(CASE, 'Payment: posting before the charges have loaded waits for them and shows no false error', !early.length && second === 1, `message=${early.join(' ') || 'none'}; posted=${second}`);
      if (second !== 1) { await page.keyboard.press('Escape'); await page.unroute(account); }
    });
  }),
  track(async ({ page, k, shot, settled, dialogs, closed, navigate, cycle, returned, stage, search, signIn }) => {
    await signIn();
    await stage('Exam', async () => {
      await navigate('Exam');
      await k.activate(/^Record attempt/); await page.locator('#exam-enrollment').waitFor(); await settled();
      await cycle('Exam form');
      await k.press('Escape'); await closed(); await returned('Exam form cancelled', /^Record attempt/);
      await k.press('Enter'); await page.locator('#exam-enrollment').waitFor(); await settled();
      await k.activate(/^Save attempt/); await settled();
      const refused = await k.at();
      check(CASE, 'Exam errors: a refused save keeps the focus in the dialog with the message shown', refused.region === 'dialog' && await page.locator('[role=dialog] [role=alert]').first().isVisible(), `${brief(refused)}; ${await page.locator('[role=dialog] [role=alert]').first().innerText()}`);
      await k.choose('exam-enrollment', /Exam Ready Trainee/); await settled();
      await k.enter('exam-date', '15/02/2026'); await k.enter('exam-attendance', '90'); await k.enter('result-date', '01/03/2026');
      const papers = await page.locator('[id^="max-"]').count();
      for (let i = 0; i < papers; i += 1) { await k.enter(`max-${i}`, '100'); await k.enter(`marks-${i}`, '80'); await k.choose(`result-${i}`, /^PASS/); }
      await shot('exam');
      await k.activate(/^Save attempt/); await closed().catch(async (e) => { throw new Error(`${e.message.slice(0, 60)} :: ${await page.locator('[role=dialog] [role=alert]').allInnerTexts()}`); });
      const row = sql('SELECT attempt_type, result_status, exam_date, result_declared_on, (SELECT COUNT(*) FROM student_exam_subject_results s WHERE s.exam_attempt_id=t.id) FROM student_exam_attempts t WHERE enrollment_id=1');
      check(CASE, 'Exam entry: main attempt saved by keyboard', row.length === 1 && row[0].join() === `MAIN,PASS,2026-02-15,2026-03-01,${papers}`, row.join(' | '));
      await returned('Exam attempt saved', /^Record attempt/);
    });
  }),
]);

const sum = (pick) => drivers.reduce((n, d) => n + pick(d), 0);
const noIndicator = [...new Set(drivers.flatMap((d) => [...d.noIndicator]))], hidden = [...new Set(drivers.flatMap((d) => d.hidden))];
const stops = sum((d) => d.stops.length), compared = sum((d) => d.indicatorChecked);
check(CASE, 'Visible focus: every control reached with Tab changed its look when focused', compared > 300 && noIndicator.length === 0, `${compared} stops compared (outline, border, shadow, fill); without an indicator: ${noIndicator.join(', ') || 'none'}`);
check(CASE, 'Visible focus: every focused control was in view and not covered', hidden.length === 0, `${stops} stops; hidden or covered: ${hidden.slice(0, 20).join('; ') || 'none'}`);
check(CASE, 'No API 5xx and no console error besides the two deliberate refusals (401 sign-in, 409 duplicate mobile)', !serverErrors.length && consoleErrors.every((t) => /status of (401|409)/.test(t)), JSON.stringify({ serverErrors, consoleErrors }));
Object.assign(facts, { keyPresses: sum((d) => d.presses), tabStops: stops, browser: `Chromium ${browser.version()} (headless)`, viewport: '1366x768', zoom: '100%' });
await browser.close();
process.exitCode = finish() ? 1 : 0;
