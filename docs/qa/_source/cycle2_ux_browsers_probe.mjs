/**
 * Cycle 2 QA probe - UX-005: the full smoke in the installed Chrome and Edge, in a tablet-size Chrome viewport, and
 * (extra) in the Playwright Chromium builds already on this computer.
 * Supported matrix: decided by Claude under the user's delegation, 23-Dec-2026 IST, before this probe was run.
 * Run: powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case browsers
 */
import fs from 'node:fs';
import path from 'node:path';
import { BASE, SHOTS, IST, addDays, playwright, recorder, scalar, sql } from './cycle2_ux_lib.mjs';
import { approve, certificateDraft, examAttempt, idle, openDrawer, pay, readyForExam, saveAdmission, signIn } from './cycle2_ux_journey.mjs';

const CASE = 'UX-005';
const { check, facts, finish } = recorder('ux_browsers', 'cycle2_ux_browsers_run1.json');
const older = `${process.env.LOCALAPPDATA}/ms-playwright/chromium-1234/chrome-win64/chrome.exe`;
const RUNS = [
  { id: 'chrome', label: 'Chrome (installed)', launch: { channel: 'chrome' }, view: { viewport: { width: 1366, height: 768 } } },
  { id: 'edge', label: 'Edge (installed)', launch: { channel: 'msedge' }, view: { viewport: { width: 1366, height: 768 } } },
  { id: 'chrome-tablet', label: 'Chrome (installed), tablet 768 x 1024 with touch', launch: { channel: 'chrome' }, view: { viewport: { width: 768, height: 1024 }, hasTouch: true } },
  ...(fs.existsSync(older) ? [{ id: 'chromium-older', label: 'Extra: older Chromium already on this computer', extra: true, launch: { executablePath: older }, view: { viewport: { width: 1366, height: 768 } } }] : []),
];
readyForExam();
await openDrawer();
facts.matrix = 'Chrome and Edge on Windows plus one tablet-size viewport. Decided by Claude under the user\'s delegation, 23-Dec-2026 IST; not a signed Product Owner approval.';
facts.notCovered = ['Previous stable major of branded Chrome and Edge: not installed on this computer and not downloaded.', 'Firefox and Safari: not supported and not tested.', 'A physical tablet: the tablet run is a Chrome viewport with touch.'];
facts.mode = 'The installed browser programs in their headless mode with a new empty profile; the user\'s own browser profiles and installations were not used or changed.';
facts.browsers = [];

const looks = {};
await Promise.all(RUNS.map(async (run, index) => {
  const say = (name, pass, detail) => check(CASE, `${run.label}: ${name}`, pass, detail);
  const browser = await playwright.chromium.launch(run.launch);
  const context = await browser.newContext({ ...run.view, acceptDownloads: true });
  await context.addInitScript(() => { window.print = () => { window.__printed = (window.__printed || 0) + 1; }; });
  const page = await context.newPage(); page.setDefaultTimeout(20000);
  const consoleErrors = [], failures = [], writes = [];
  context.on('page', (p) => p.on('pageerror', (e) => consoleErrors.push(`print tab: ${e.message}`)));
  page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(`${m.text()} ${m.location().url}`.slice(0, 200)); });
  page.on('pageerror', (e) => consoleErrors.push(e.message));
  page.on('response', (r) => {
    if (!r.url().includes('/api/')) return;
    if (r.status() >= 400) failures.push(`${r.status()} ${r.request().method()} ${r.url().replace(BASE, '')}`);
    if (r.request().method() !== 'GET') writes.push({ status: r.status(), token: Boolean(r.request().headers()['x-csrf-token']), path: r.url().replace(BASE, '') });
  });
  const shot = (name) => page.screenshot({ path: path.join(SHOTS, `ux005-${run.id}-${name}.png`) });
  const letters = 'ABCD'[index], name = `Browser Trainee ${letters}`, exam = `Exam Ready Trainee ${letters}`;
  const step = async (what, go) => { try { await go(); } catch (e) { say(`${what} - completed`, false, e.message.slice(0, 700)); await shot(`FAILED-${what.replace(/\W+/g, '-')}`).catch(() => {}); } };
  const modal = async () => { await page.waitForTimeout(350); return page.evaluate(() => { const d = [...document.querySelectorAll('[role=dialog]')].at(-1), f = document.activeElement; return { modal: d?.getAttribute('aria-modal'), focusInside: Boolean(d?.contains(f)), focus: f?.id || f?.tagName }; }); };
  let admissionId, enrollmentId;
  try {
    facts.browsers.push({ id: run.id, label: run.label, version: browser.version(), userAgent: await page.evaluate(() => navigator.userAgent), viewport: run.view.viewport });
    await step('sign-in', async () => {
      await signIn(page);
      const cookie = (await context.cookies()).filter((c) => c.httpOnly);
      say('sign-in keeps the session in an HttpOnly, SameSite cookie that page scripts cannot read', cookie.length === 1 && cookie[0].sameSite !== 'None' && !(await page.evaluate(() => document.cookie)).includes(cookie[0].name), cookie.map((c) => ({ name: c.name, httpOnly: c.httpOnly, sameSite: c.sameSite, secure: c.secure })));
      const other = await context.newPage(); await other.goto(`${BASE}/app/admissions`); await idle(other);
      say('a reload and a second tab stay signed in', /\/app\/admissions/.test(other.url()), other.url()); await other.close();
    });
    await step('list and detail', async () => {
      await page.goto(`${BASE}/app/admissions?tab=application`); await idle(page);
      const rows = await page.locator('.p-datatable-tbody > tr').count(); await page.getByRole('button', { name: 'View application' }).first().click(); await page.locator('[role=dialog] dl').waitFor();
      const m = await modal(); await page.keyboard.press('Escape'); await page.waitForFunction(() => !document.querySelector('[role=dialog]'));
      const back = await page.evaluate(() => document.activeElement?.innerText?.trim());
      say('list and record open; the dialog holds the focus and gives it back to its button', rows > 0 && m.focusInside && back === 'View application', { rows, ...m, focusAfterClose: back });
    });
    await step('admission save', async () => { admissionId = await saveAdmission(page, name); const r = sql(`SELECT s.date_of_birth, a.admitted_on, a.admission_status, s.full_name FROM admissions a JOIN students s ON s.id=a.student_id WHERE a.id=${admissionId}`)[0]; say('admission save - completed, and the typed dates are stored unchanged', r.join() === `2004-01-01,${IST()},PENDING,${name}`, r.join(' | ')); });
    await step('approval', async () => { enrollmentId = await approve(page, name, admissionId); say('approval - completed with a provisional enrollment', enrollmentId > 0, `enrollment ${enrollmentId}`); });
    await step('cash payment', async () => {
      const r = await pay(page, name, enrollmentId); const due = scalar(`SELECT next_due_date FROM student_fee_accounts WHERE enrollment_id=${enrollmentId}`);
      say('cash payment - completed with one receipt and the chosen due date', r.length === 1 && r[0].slice(0, 3).join() === '100.00,CASH,POSTED' && Boolean(r[0][3]) && due === addDays(IST(), 30), `${r.join(' | ')} | due ${due}`); await shot('payment');
    });
    await step('main exam attempt', async () => { const r = await examAttempt(page, exam, index + 1); say('main exam attempt - completed with every paper and the typed dates', r.row === `MAIN,PASS,2026-02-15,2026-03-01,${r.papers}`, r.row); });
    await step('certificate draft view', async () => { const r = await certificateDraft(page, exam, index + 1); const m = await modal(); say('certificate draft - saved and shown again in its form', r.shown === `DRAFT-${index + 1}` && r.row === `NOT_ISSUED,DRAFT-${index + 1}` && m.focusInside, { ...r, ...m }); await shot('certificate-draft'); });
    await step('receipt print', async () => {
      await page.goto(`${BASE}/app/fees?tab=receipts`); await idle(page); const cells = await page.locator('.p-datatable-tbody > tr').first().locator('td').allInnerTexts();
      const [tab] = await Promise.all([page.waitForEvent('popup'), page.getByRole('button', { name: 'Print receipt' }).first().click()]);
      await tab.waitForFunction(() => document.body?.innerText.length > 100); const text = await tab.evaluate(() => document.body.innerText); const printed = await tab.evaluate(() => window.__printed || 0);
      const pdf = await tab.pdf({ format: 'A4', printBackground: true });
      say('receipt print - opens the receipt, calls print once and gives a real printed page', /receipt/i.test(text) && /₹|Rs/.test(text) && printed === 1 && pdf.length > 5000 && pdf.subarray(0, 4).toString() === '%PDF', { printCalls: printed, pdfBytes: pdf.length, pages: (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) || []).length });
      looks[run.id] = { cells: cells.map((c) => c.replace(/\s+/g, ' ')).filter((c) => /\d{2}[/ -]/.test(c)), receiptDate: (text.match(/\d{4}-\d{2}-\d{2}[^\n]*|\d{1,2}[/-]\d{2}[/-]\d{4}[^\n]*/) || [''])[0] };
      await tab.close();
    });
    await step('download', async () => {
      await page.goto(`${BASE}/app/bulk-operations`); await idle(page); const button = page.getByRole('button', { name: 'Download template' }); if (!(await button.isVisible())) await page.getByRole('tab').filter({ hasText: /import/i }).first().click();
      const [file] = await Promise.all([page.waitForEvent('download'), button.click()]); const body = fs.readFileSync(await file.path());
      say('download - the CSV template arrives complete, as UTF-8', file.suggestedFilename() === 'admission-import-template.csv' && body.subarray(0, 3).toString('hex') === 'efbbbf' && body.toString('utf8').split(',').length > 10, { file: file.suggestedFilename(), bytes: body.length, columns: body.toString('utf8').split(',').length });
    });
    await step('CSRF', async () => {
      const refused = await page.evaluate(async () => (await fetch('/api/institutes/1/cash-drawers/open', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })).status);
      failures.splice(failures.findIndex((f) => f.startsWith(`${refused} POST /api/institutes/1/cash-drawers/open`)), 1); const forced = consoleErrors.findIndex((e) => e.includes('cash-drawers/open')); if (forced >= 0) consoleErrors.splice(forced, 1);
      const signed = writes.filter((w) => !/auth\/login|cash-drawers\/open/.test(w.path));
      say('CSRF - every save of the page carried its token and a write without it is refused', [403, 419].includes(refused) && signed.length >= 5 && signed.every((w) => w.token && w.status < 300), { refusedWith: refused, writes: signed.length, withoutToken: signed.filter((w) => !w.token).map((w) => w.path) });
    });
    // Before sign-in the page asks who is signed in; that 401 is the API's normal answer and the browser prints it by itself.
    const isSignedOutAnswer = (x) => /\/api\/(auth\/)?(me|session)\b/.test(x) && /401/.test(x);
    say('no page or console error and no failed API call', !consoleErrors.filter((e) => !isSignedOutAnswer(e)).length && !failures.filter((f) => !isSignedOutAnswer(f)).length, { console: consoleErrors, api: failures });
  } finally { await browser.close(); }
}));
const shown = Object.values(looks).map((l) => l.cells.map((c) => c.replace(/\d/g, '0')).join('|') + l.receiptDate.replace(/\d/g, '0'));
check(CASE, 'Dates and times are written the same way in every browser', shown.length === RUNS.length && new Set(shown).size === 1 && shown[0].length > 5, looks);
process.exitCode = finish() ? 1 : 0;
