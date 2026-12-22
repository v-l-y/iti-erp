/**
 * Cycle 2 QA probe - UX-003: narrow screens and 200% zoom (halved CSS viewport at device scale factor 2).
 * Each viewport audits the registers and the forms and then completes every critical task with a pointer.
 * Run: powershell -File docs/qa/_source/cycle2_ux_run.ps1 -Case reflow
 */
import path from 'node:path';
import { BASE, SHOTS, playwright, recorder } from './cycle2_ux_lib.mjs';
import { approve, certificateDraft, examAttempt, idle, find, openDrawer, pay, readyForExam, saveAdmission, signIn } from './cycle2_ux_journey.mjs';

const CASE = 'UX-003';
const { check, facts, finish } = recorder('ux_reflow', 'cycle2_ux_reflow_run1.json');
const VIEWS = [
  { id: '320', label: '320 CSS px', width: 320, height: 640, scale: 1 },
  { id: '400', label: '400 CSS px', width: 400, height: 800, scale: 1 },
  { id: 'tablet', label: 'tablet 768 x 1024', width: 768, height: 1024, scale: 1 },
  { id: 'zoom200', label: '200% zoom of 1366 x 768', width: 683, height: 384, scale: 2 },
];
const PAGES = [['Admission register', '/app/admissions?tab=application'], ['Admission review register', '/app/admissions?tab=verification'], ['Enrollment register', '/app/admissions?tab=enrollment'], ['Fee accounts', '/app/fees?tab=accounts'], ['Receipt register', '/app/fees?tab=receipts'], ['Fee ledger', '/app/fees?tab=ledger'], ['Exam register', '/app/examinations?tab=attempts'], ['Certificate register', '/app/examinations?tab=certificates'], ['Batch register', '/app/batches?tab=batches'], ['Admission report', '/app/admission-report'], ['Fee report', '/app/fee-report'], ['Academic report', '/app/academic-report']];

/** Every control, label, heading and message can be scrolled fully into view and is neither cut off nor covered; tables scroll to every column. */
const AUDIT = async (selector) => {
  const root = [...document.querySelectorAll(selector)].at(-1), problems = [];
  const name = (e) => (e.getAttribute('aria-label') || e.innerText || e.id || e.tagName).replace(/\s+/g, ' ').trim().slice(0, 50);
  const frame = () => new Promise((r) => requestAnimationFrame(r));
  const items = [...root.querySelectorAll('button, a[href], input, textarea, [role=combobox], label, h1, h2, h3, small, legend, [role=alert], .error-notice')].filter((e) => e.offsetParent && !e.closest('.p-datatable-table-container, [aria-hidden=true]') && e.getClientRects().length && getComputedStyle(e).clipPath === 'none');
  for (const e of items) {
    e.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' }); await frame();
    const r = e.getBoundingClientRect();
    if (r.width < 2) continue;
    if (r.left < -1 || r.right > innerWidth + 1) problems.push(`outside the screen: ${name(e)} ${Math.round(r.left)}..${Math.round(r.right)}`);
    for (let p = e.parentElement; p && p !== document.body; p = p.parentElement) { const c = getComputedStyle(p), b = p.getBoundingClientRect(); if (/hidden|clip/.test(c.overflowX) && (r.left < b.left - 1 || r.right > b.right + 1)) { problems.push(`cut off: ${name(e)}`); break; } }
    if (e.matches('button, a') && /hidden/.test(getComputedStyle(e).overflowX)) { const text = document.createRange(); text.selectNodeContents(e.querySelector('.p-button-label') || e); const t = text.getBoundingClientRect(); if (t.width && (t.left < r.left - 1 || t.right > r.right + 1 || t.top < r.top - 1 || t.bottom > r.bottom + 1)) problems.push(`text cut: ${name(e)} ${Math.round(t.left)}..${Math.round(t.right)} in ${Math.round(r.left)}..${Math.round(r.right)}`); }
    if (e.matches('button:not(:disabled), a, input, textarea, [role=combobox]')) { const m = document.elementFromPoint(r.left + r.width / 2, r.top + Math.min(r.height / 2, 20)); if (!m || !(e.contains(m) || m.contains(e))) problems.push(`covered: ${name(e)} by ${m?.tagName}.${String(m?.className).slice(0, 40)}`); }
    if (e.matches('input, [role=combobox]') && r.width > 30) for (const x of [r.left + 4, r.right - 4]) { const m = document.elementFromPoint(x, r.top + r.height / 2), field = e.closest('.p-inputwrapper, .p-iconfield') || e; if (!m || !(field.contains(m) || m.contains(e))) problems.push(`field partly covered: ${name(e)} by ${m?.tagName}#${m?.id}`); }
  }
  let tables = 0;
  for (const box of root.querySelectorAll('.p-datatable-table-container')) {
    const heads = [...box.querySelectorAll('thead th')]; if (!heads.length || !box.offsetParent) continue;
    tables += 1; box.querySelector('thead').scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
    const frozen = heads.filter((h) => h.matches('.p-datatable-frozen-column')), frame0 = box.getBoundingClientRect();
    for (const h of heads.filter((x) => !frozen.includes(x))) {
      box.scrollLeft += h.getBoundingClientRect().left - frame0.left; await frame();
      const t = h.querySelector('.p-datatable-column-title') || h, a = t.getBoundingClientRect(), m = document.elementFromPoint(Math.max(frame0.left, a.left) + 6, a.top + 6);
      const end = document.elementFromPoint(Math.min(a.right, innerWidth) - 4, a.top + 6);
      if (![m, end].every((x) => x && h.contains(x))) problems.push(`column never readable: ${name(h)}`);
    }
    for (const b of box.querySelectorAll('tbody tr:first-child button')) { b.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' }); await frame(); const r = b.getBoundingClientRect(), f = box.getBoundingClientRect(), m = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); if (r.left < f.left - 1 || r.right > f.right + 1 || !m || !b.contains(m)) problems.push(`row action cut: ${name(b)} ${Math.round(r.left)}..${Math.round(r.right)} of ${Math.round(f.left)}..${Math.round(f.right)}`); }
  }
  root.scrollIntoView({ block: 'start', behavior: 'instant' });
  return { items: items.length, tables, pageScrollsSideways: document.documentElement.scrollWidth > innerWidth + 1, problems: [...new Set(problems)] };
};

readyForExam();
await openDrawer();
const browser = await playwright.chromium.launch();
const errors = [];
await Promise.all(VIEWS.map(async (view, index) => {
  const page = await (await browser.newContext({ viewport: { width: view.width, height: view.height }, deviceScaleFactor: view.scale })).newPage();
  page.setDefaultTimeout(20000);
  page.on('pageerror', (e) => errors.push(`${view.id}: ${e.message}`));
  page.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${view.id}: ${r.status()} ${r.url()}`); });
  const shot = (name) => page.screenshot({ path: path.join(SHOTS, `ux003-${view.id}-${name}.png`) });
  const letters = 'ABCD'[index], name = `Reflow Trainee ${letters}`, exam = `Exam Ready Trainee ${letters}`;
  const audit = async (what, selector = '#app') => { const a = await page.evaluate(AUDIT, selector).catch((e) => ({ problems: [e.message], items: 0 })); check(CASE, `${view.label}: ${what} - nothing cut off, covered or outside the screen, and every table column and row action can be reached`, a.items > 0 && !a.pageScrollsSideways && !a.problems.length, { items: a.items, tables: a.tables, sidewaysPageScroll: a.pageScrollsSideways, problems: a.problems.slice(0, 12) }); };
  const form = '[role=dialog]';
  /** A refused save: the message is in view, and its first link (or the field) puts the focus on a visible field. */
  const refused = async (what, submit, link) => {
    await page.getByRole('dialog').getByRole('button', { name: submit }).click(); await page.waitForTimeout(700);
    const notice = page.locator('[role=dialog] .error-notice, [role=dialog] [role=alert]').first();
    const seen = await notice.evaluate((e) => { const r = e.getBoundingClientRect(); return { top: Math.round(r.top), inView: r.top >= 0 && r.top < innerHeight - 20 && r.left >= 0 && r.right <= innerWidth + 1, insideItsBox: e.scrollWidth <= e.clientWidth + 1, text: e.innerText.slice(0, 90) }; });
    await shot(`${what.toLowerCase().replace(/\W+/g, '-')}-error`);
    let focus = { visible: true, id: 'no link: the message stands above the buttons' };
    if (link) { await page.locator('[role=dialog] .error-notice a').first().click(); await page.waitForTimeout(700); focus = await page.evaluate(() => { const e = document.activeElement, r = e.getBoundingClientRect(), d = e.closest('.p-dialog-content')?.getBoundingClientRect(); return { id: e.id, visible: Boolean(d) && r.top >= d.top - 1 && r.bottom <= d.bottom + 1 && r.left >= 0 && r.right <= innerWidth + 1 }; }); }
    check(CASE, `${view.label}: ${what} - a refused save shows its message in view and the error focus lands on a visible field`, seen.inView && seen.insideItsBox && focus.visible && (!link || focus.id), { seen, focus });
    await audit(`${what} with its errors`, form);
  };
  const step = async (what, run) => { try { await run(); } catch (e) { check(CASE, `${view.label}: ${what} - completed`, false, e.message.slice(0, 700)); await shot(`FAILED-${what.toLowerCase().replace(/\W+/g, '-')}`); } };

  await step('sign-in', async () => { await page.goto(`${BASE}/login`); await idle(page); await audit('sign-in page'); await signIn(page); check(CASE, `${view.label}: sign-in - completed`, true, page.url()); });
  if (view.width < 768) await step('menu', async () => {
    await page.getByRole('button', { name: 'Toggle menu' }).click(); await page.waitForTimeout(400); await audit('navigation drawer', '.p-drawer'); await shot('menu');
    await page.getByRole('dialog').getByRole('menuitem', { name: 'Fees', exact: true }).click(); await page.waitForURL('**/app/fees**'); check(CASE, `${view.label}: menu - opens a page and closes`, true, page.url());
  });
  for (const [what, url] of PAGES) await step(what, async () => { await page.goto(BASE + url); await idle(page); await page.waitForTimeout(150); if (/admissions\?tab=application|tab=accounts|tab=attempts/.test(url)) await shot(what.toLowerCase().replace(/\W+/g, '-')); await audit(what); });
  let admissionId, enrollmentId;
  await step('admission', async () => {
    await page.goto(`${BASE}/app/admissions?tab=application`); await idle(page); await page.getByRole('button', { name: 'New admission' }).first().click(); await page.locator('#application-batch_id').waitFor(); await page.waitForTimeout(400);
    await refused('Admission form', /^Save admission/, true);
    admissionId = await saveAdmission(page, name); check(CASE, `${view.label}: admission - completed and saved`, admissionId > 0, `admission ${admissionId}`);
  });
  await step('approval', async () => {
    await find(page, '/app/admissions?tab=application', name); await page.getByRole('button', { name: 'View application' }).first().click(); await page.locator('[role=dialog] dl').waitFor(); await page.waitForTimeout(300); await audit('application details', form); await page.keyboard.press('Escape');
    enrollmentId = await approve(page, name, admissionId); check(CASE, `${view.label}: approval - completed`, enrollmentId > 0, `enrollment ${enrollmentId}`);
  });
  await step('payment', async () => {
    const row = await pay(page, name, enrollmentId); check(CASE, `${view.label}: payment - completed with a receipt`, row.length === 1 && row[0][2] === 'POSTED', row.join(' | '));
    await page.getByRole('button', { name: 'Record payment' }).first().click(); await page.locator('#payments-amount').waitFor(); await page.waitForTimeout(400); await refused('Payment form', 'Post payment', true);
  });
  await step('exam', async () => {
    await page.goto(`${BASE}/app/examinations?tab=attempts`); await idle(page); await page.getByRole('button', { name: 'Record attempt' }).click(); await page.waitForTimeout(400); await refused('Exam form', 'Save attempt', false);
    const done = await examAttempt(page, exam, index + 1); check(CASE, `${view.label}: exam entry - completed`, done.row === `MAIN,PASS,2026-02-15,2026-03-01,${done.papers}`, done.row);
  });
  await step('certificate', async () => {
    const done = await certificateDraft(page, exam, index + 1); await page.waitForTimeout(300); await audit('certificate draft form', form); await shot('certificate-draft');
    check(CASE, `${view.label}: certificate draft - completed and shown`, done.shown === `DRAFT-${index + 1}` && done.row === `NOT_ISSUED,DRAFT-${index + 1}`, done);
  });
}));
check(CASE, 'No page error and no API 5xx in any viewport', !errors.length, errors);
Object.assign(facts, { viewports: VIEWS, browser: `Chromium ${browser.version()} (headless)`, zoomMethod: '200% zoom is a 683 x 384 CSS px viewport at device scale factor 2, the layout a 1366 x 768 window has at 200%.' });
await browser.close();
process.exitCode = finish() ? 1 : 0;
