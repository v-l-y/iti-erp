/** The critical tasks as a person does them with a pointer; Playwright only clicks what is visible, in view and not covered. */
import { BASE, Client, IST, PRINCIPAL, addDays, dmy, scalar, sql } from './cycle2_ux_lib.mjs';

/** Up to five ACTIVE trainees whose first course year has ended: "Exam Ready Trainee A" (enrollment 1) to E. */
export function readyForExam() {
  sql(`UPDATE batch_course_years SET training_start_date='2025-08-01', expected_end_date='2025-12-31' WHERE id=2;
    UPDATE batch_course_years SET training_start_date='2026-01-01', expected_end_date='2026-06-30' WHERE id=3;
    UPDATE admissions SET admitted_on='2025-08-01', prn=CONCAT('QAPRNUX', id), batch_id=2 WHERE id BETWEEN 10 AND 14;
    UPDATE students SET full_name=CONCAT('Exam Ready Trainee ', CHAR(55 + id)) WHERE id BETWEEN 10 AND 14;
    UPDATE enrollments SET status='ACTIVE', confirmed_at=UTC_TIMESTAMP(), ended_at=NULL WHERE id BETWEEN 1 AND 5;`);
}
export async function openDrawer() {
  const p = await new Client('Principal').login(PRINCIPAL);
  const r = await p.post('/api/institutes/1/cash-drawers/open', { opening_balance: '0.00' });
  if (r.status >= 300) throw new Error(`Drawer: ${r.status} ${r.text.slice(0, 200)}`);
  return p;
}
export const idle = async (page) => { await page.waitForLoadState('networkidle'); await page.waitForFunction(() => !document.querySelector('.p-datatable-mask')); };
export const gone = async (page) => {
  try { await page.waitForFunction(() => !document.querySelector('[role=dialog]')); }
  catch { throw new Error(`The form stayed open: ${(await page.locator('[role=dialog] .error-notice').allInnerTexts()).join(' / ').slice(0, 500)}`); }
  await idle(page);
};
export async function pick(page, box, option) {
  await box.click();
  const item = page.getByRole('option', { name: option }).first();
  await item.click();
  await page.locator('[role=listbox]').waitFor({ state: 'detached' });
}
/** PrimeVue number fields take key strokes, as from a person; a value set in one step can be lost when the form redraws. */
export async function typeNumber(box, value) { await box.click(); await box.press('Control+a'); await box.pressSequentially(String(value)); await box.press('Tab'); }
export async function signIn(page, who = PRINCIPAL) {
  await page.goto(`${BASE}/login`);
  await page.locator('#auth-identifier').fill(who.email); await page.locator('#auth-password').fill(who.password);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL('**/app'); await idle(page);
}
export async function find(page, url, text) {
  await page.goto(BASE + url); await idle(page);
  const response = page.waitForResponse((r) => r.url().includes('q=') && r.url().includes(encodeURIComponent(text)));
  await page.locator('input[name=search]').fill(text); await response; await idle(page);
}
export async function fillAdmission(page, name) {
  const f = (id) => page.locator(`#application-${id}`);
  await pick(page, f('batch_id'), /2015-U1-S1-2026-I/); await pick(page, f('admission_source'), /Management/i);
  const values = { full_name: name, father_guardian_name: 'Test Father', mother_name: 'Test Mother', mobile_number: `9${String(Math.random()).slice(2, 11)}`, email: `${name.toLowerCase().replace(/\W+/g, '.')}@test.local`,
    perm_address_line: '1 Test Road', perm_village_city: 'Patna', perm_post_office: 'Patna GPO', perm_police_station: 'Kotwali', perm_district: 'Patna', perm_state: 'Bihar', perm_pin_code: '800001', declared_by_name: name, declared_place: 'Patna' };
  for (const [id, value] of Object.entries(values)) await f(id).fill(value);
  await f('date_of_birth').fill('01/01/2004'); await f('date_of_birth').press('Tab');
  await f('admitted_on').fill(dmy(IST())); await f('admitted_on').press('Tab');
  for (const [id, option] of [['gender', /^Male/], ['category', /^General/], ['bihar_domicile', /^No/], ['state_reservation_category', /^UR/], ['previous_iti_training', /^No/], ['admission_undertaking', /^Yes/], ['aadhaar_not_available', /^No Aadhaar/], ['declaration_accepted', /^Yes/], ['anti_ragging_undertaking', /^Yes/]]) await pick(page, f(id), option);
  const dialog = page.getByRole('dialog');
  await pick(page, dialog.locator('[aria-label^="Board / University / "]').first(), /^CBSE/);
  const cell = (label) => dialog.locator(`input[aria-label^="${label} / "], [aria-label^="${label} / "] input`).first();
  for (const [label, value] of [['School / Institute Name', 'Test School'], ['Roll Number', 'R1'], ['Passing year', '2021'], ['Total marks', '500'], ['Obtained marks', '300']]) { if (/marks/.test(label)) await typeNumber(cell(label), value); else { await cell(label).fill(value); await cell(label).press('Tab'); } }
}
export async function saveAdmission(page, name) {
  await page.goto(`${BASE}/app/admissions?tab=application`); await idle(page);
  await page.getByRole('button', { name: 'New admission' }).first().click();
  await fillAdmission(page, name);
  await page.getByRole('button', { name: /^Save admission/ }).click(); await gone(page);
  return Number(scalar(`SELECT a.id FROM admissions a JOIN students s ON s.id=a.student_id WHERE s.full_name='${name}' AND a.admission_status='PENDING'`));
}
export async function approve(page, name, admissionId) {
  await find(page, '/app/admissions?tab=application', name);
  // As a person does: scroll to the button first, then press it. The list of actions closes when its table scrolls.
  const more = page.getByRole('button', { name: 'More actions' }).first();
  await more.scrollIntoViewIfNeeded(); await page.waitForTimeout(300); await more.click();
  await page.getByRole('menuitem', { name: 'Review', exact: true }).click();
  await pick(page, page.locator('#verification-admission_status'), /^Approved/i);
  await page.locator('#verification-decision_note').fill('Checked');
  await page.getByRole('dialog').getByRole('button', { name: /^Save/ }).click(); await gone(page);
  return Number(scalar(`SELECT e.id FROM enrollments e JOIN admissions a ON a.id=e.admission_id WHERE a.id=${admissionId} AND a.admission_status='APPROVED' AND e.status='PROVISIONAL'`));
}
export async function pay(page, name, enrollmentId, amount = '100') {
  await find(page, '/app/fees?tab=accounts', name);
  await page.getByRole('button', { name: 'Record payment' }).first().click();
  await typeNumber(page.locator('#payments-amount'), amount);
  await pick(page, page.locator('#payments-payment_method'), /^Cash/i);
  await page.locator('#payments-next_due_date').fill(dmy(addDays(IST(), 30))); await page.locator('#payments-next_due_date').press('Tab');
  await page.getByRole('button', { name: 'Post payment' }).click(); await gone(page);
  return sql(`SELECT p.amount, p.payment_method, p.status, r.receipt_number FROM fee_payments p JOIN fee_receipts r ON r.payment_id=p.id JOIN student_fee_accounts f ON f.id=p.student_fee_account_id WHERE f.enrollment_id=${enrollmentId}`);
}
export async function examAttempt(page, name, enrollmentId) {
  await page.goto(`${BASE}/app/examinations?tab=attempts`); await idle(page);
  await page.getByRole('button', { name: 'Record attempt' }).click();
  await pick(page, page.locator('#exam-enrollment'), new RegExp(name));
  const papers = await page.locator('[id^="max-"]').count();
  await page.locator('#exam-date').fill('15/02/2026'); await page.locator('#exam-date').press('Tab');
  await typeNumber(page.locator('#exam-attendance'), 90);
  await page.locator('#result-date').fill('01/03/2026'); await page.locator('#result-date').press('Tab');
  for (let i = 0; i < papers; i += 1) { await typeNumber(page.locator(`#max-${i}`), 100); await typeNumber(page.locator(`#marks-${i}`), 80); await pick(page, page.locator(`#result-${i}`), /^PASS/); }
  await page.getByRole('button', { name: 'Save attempt' }).click(); await gone(page);
  return { papers, row: sql(`SELECT attempt_type, result_status, exam_date, result_declared_on, (SELECT COUNT(*) FROM student_exam_subject_results s WHERE s.exam_attempt_id=t.id) FROM student_exam_attempts t WHERE enrollment_id=${enrollmentId}`).join(' | ') };
}
export async function certificateDraft(page, name, enrollmentId) {
  await page.goto(`${BASE}/app/examinations?tab=certificates`); await idle(page);
  await page.getByRole('button', { name: 'Add certificate record' }).click();
  await pick(page, page.locator('#certificate-enrollment'), new RegExp(name));
  await page.locator('#certificate-number').fill(`DRAFT-${enrollmentId}`);
  await page.getByRole('button', { name: 'Save draft' }).click(); await gone(page);
  await page.locator('input[name=search]').fill(name);
  await page.getByRole('button', { name: 'Edit draft details' }).first().click();
  const shown = await page.locator('#certificate-number').inputValue();
  return { shown, row: sql(`SELECT issue_status, draft_certificate_number FROM student_certificates WHERE enrollment_id=${enrollmentId}`).join(' | ') };
}
