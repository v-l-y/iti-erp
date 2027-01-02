/**
 * ITI ERP — End-to-End UI Test Suite (Playwright)
 * Run: npx playwright test tests/e2e-ui.spec.mjs
 * Requires: API_BASE=http://127.0.0.1:8080, FRONTEND_URL=http://127.0.0.1:5173
 *           TEST_PRINCIPAL_EMAIL, TEST_PRINCIPAL_PASSWORD
 *
 * Covers 20+ browser checks: login, navigation, forms, IST timestamps, no console errors, no API 5xx.
 */

import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { strFromU8, strToU8, unzipSync, zipSync } from 'fflate';

const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const FRONTEND_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;

if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) {
  console.error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD');
  process.exit(1);
}

test.describe.configure({ retries: 0 });
test.use({ baseURL: FRONTEND_URL });

let consoleErrors = [];
let apiErrors = [];

test.beforeEach(async ({ page }) => {
  consoleErrors = [];
  apiErrors = [];

  page.on('console', msg => {
    if (msg.type() === 'error') consoleErrors.push(msg.text());
  });

  page.on('response', res => {
    if (res.url().includes('/api/') && res.status() >= 500) {
      apiErrors.push(`${res.status()} ${res.url()}`);
    }
  });
});

test.afterEach(async ({ page }, testInfo) => {
  // Filter out expected 401/429 errors from failed login attempts
  const filteredConsoleErrors = consoleErrors.filter(e => !e.includes('401 (Unauthorized)') && !e.includes('429 (Too Many Requests)'));
  if (filteredConsoleErrors.length > 0) {
    console.log('  Console errors:', filteredConsoleErrors);
    throw new Error(`Console errors detected: ${filteredConsoleErrors.join('; ')}`);
  }
  if (apiErrors.length > 0) {
    console.log('  API 5xx errors:', apiErrors);
    throw new Error(`API 5xx detected: ${apiErrors.join('; ')}`);
  }
});

// Helper: login as principal and wait for /app
async function loginAsPrincipal(page) {
  await page.goto('/login');
  await expect(page.locator('h2#auth-title')).toContainText('Welcome back');
  await page.fill('input[id="auth-identifier"]', PRINCIPAL_EMAIL);
  await page.fill('input[id="auth-password"]', PRINCIPAL_PASSWORD);

  // Wait for navigation and API response
  const [loginResponse] = await Promise.all([
    page.waitForResponse(r => r.url().includes('/api/auth/login') && r.request().method() === 'POST'),
    page.click('button[type="submit"]')
  ]);

  console.log('Login API response status:', loginResponse.status());
  const loginBody = await loginResponse.json().catch(() => null);
  console.log('Login API response body:', loginBody);

  await page.waitForURL('/app**', { timeout: 15000 });

  // Wait a bit for router guard to run
  await page.waitForTimeout(2000);

  // Check for any console errors
  const errors = [];
  page.on('console', msg => {
    if (msg.type() === 'error') errors.push(msg.text());
  });
  if (errors.length > 0) {
    console.log('Console errors:', errors);
  }

  // Wait for session to load and sidebar to render
  await page.waitForLoadState('networkidle');

  // Debug: check what's on the page - look at HTML
  const html = await page.content();
  if (!html.includes('ITI ERP')) {
    console.log('Page HTML (first 5000 chars):', html.substring(0, 5000));
    console.log('URL:', page.url());
    const cookies = await page.context().cookies();
    console.log('Cookies:', cookies);

    // Take screenshot for debugging
    await page.screenshot({ path: 'test-results/debug-after-login.png', fullPage: true });
    console.log('Screenshot saved to test-results/debug-after-login.png');
  }

  await expect(page.locator('.brand-name')).toContainText('ITI ERP', { timeout: 20000 });
}

test.describe('Authentication', () => {
  test('Login page loads', async ({ page }) => {
    await page.goto('/login');
    await expect(page.locator('h2#auth-title')).toContainText('Welcome back');
    await expect(page.locator('input[id="auth-identifier"]')).toBeVisible();
    await expect(page.locator('input[id="auth-password"]')).toBeVisible();
  });

  test('Valid login redirects to /app', async ({ page }) => {
    await loginAsPrincipal(page);
    await expect(page.locator('.brand-name')).toContainText('ITI ERP');
  });

  test('Invalid login shows error', async ({ page }) => {
    await page.goto('/login');
    await page.fill('input[id="auth-identifier"]', `missing-${Date.now()}@test.local`);
    await page.fill('input[id="auth-password"]', 'wrongpassword');
    await page.click('button[type="submit"]');
    // Error message appears in .error-notice or similar
    await expect(page.locator('.error-notice, [role="alert"]')).toBeVisible({ timeout: 15000 });
  });
});

test.describe('Navigation & Session', () => {
  test('Sidebar navigation loads all workflow steps', async ({ page }) => {
    await loginAsPrincipal(page);

    const expectedSteps = [
      'Institute', 'Trade Unit', 'ITSU', 'Academic Intake', 'Batch',
      'Admission', 'Enrollment', 'Fees', 'Exam', 'Certificate'
    ];
    for (const step of expectedSteps) {
      await expect(page.getByRole('link', { name: step, exact: true })).toBeVisible({ timeout: 5000 });
    }
  });

  test('Institute picker works (if multiple)', async ({ page }) => {
    await loginAsPrincipal(page);

    const picker = page.locator('.institute-picker');
    if (await picker.isVisible({ timeout: 2000 })) {
      await expect(picker).toBeEnabled();
    } else {
      // Single institute — name shown instead
      await expect(page.locator('.institute-name')).toBeVisible();
    }
  });

  test('Role chip shows PRINCIPAL', async ({ page }) => {
    await loginAsPrincipal(page);
    await expect(page.locator('.role-chip')).toContainText('PRINCIPAL');
  });

  test('Sign out returns to login', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.click('button.logout-button');
    await page.waitForURL('/login**');
    await expect(page.locator('h2#auth-title')).toContainText('Welcome back');
  });
});

test.describe('Institute Setup & Core Masters', () => {
  test('Institute profile view/edit', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Institute', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Institute');
    await page.locator('button:has-text("Edit profile")').click();
    // MIS code field should be read-only
    await expect(page.locator('#institute-mis-code')).toHaveAttribute('readonly', '', { timeout: 5000 });
  });

  test('Trade Units list and create', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Trade Unit', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Trade Unit');
    await expect(page.locator('button:has-text("Add affiliation order")').first()).toBeVisible({ timeout: 5000 });
  });

  test('ITSU list is made from the orders', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'ITSU', exact: true }).click();
    await expect(page.locator('h1')).toContainText('ITSU');
    await expect(page.getByText('Add an affiliation order in Trade Unit.').or(page.getByRole('columnheader', { name: 'Session w.e.f.' })).first()).toBeVisible({ timeout: 5000 });
    await expect(page.locator('button:has-text("New ITSU")')).toHaveCount(0);
  });
});

test.describe('Academic Intake & Batch', () => {
  test('Academic Intake master view', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Academic Intake', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Academic Intake');
    await expect(page.locator('.p-datatable').first()).toBeVisible({ timeout: 5000 });
  });

  test('Batch register create and activate', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Batch', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Batch');
    await expect(page.locator('button:has-text("Create batch")').first()).toBeVisible({ timeout: 5000 });

    // Open create form
    await page.locator('button:has-text("Create batch")').first().click();
    await expect(page.locator('label:has-text("Trade Unit")')).toBeVisible({ timeout: 5000 });
    await expect(page.locator('label:has-text("Academic Intake")')).toBeVisible();
  });

  test('Seat Availability tab is removed', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Batch', exact: true }).click();
    // The Seat Availability tab was removed
    await expect(page.locator('button.section-button', { hasText: 'Batch Register' })).toBeVisible();
    await expect(page.locator('button.section-button', { hasText: 'Seat Availability' })).toHaveCount(0);
  });

  test('Course Year plans view', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Batch', exact: true }).click();
    await page.locator('button.section-button', { hasText: 'Course Year Plans' }).click();
    await expect(page.getByRole('heading', { name: 'Batch Course Year Plans' })).toBeVisible();
  });
});

test.describe('Admission Flow', () => {
  test('Admission list loads', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Admission');
    await expect(page.locator('button:has-text("New admission")').first()).toBeVisible({ timeout: 5000 });
  });

  test('New admission form opens with sections', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    await page.locator('button:has-text("New admission")').first().click();

    // Check for key section headings
    const sections = [
      'Institute & batch', 'Personal details', 'Category & disability',
      'Address', 'Educational qualification', 'Admission details',
      'Identity', 'Supporting documents', 'Declaration'
    ];
    for (const section of sections) {
      await expect(page.getByRole('heading', { name: new RegExp(section) })).toBeVisible({ timeout: 5000 });
    }
  });

  test('View application shows SIDH fields in order', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    const viewBtn = page.locator('button:has-text("View application")').first();
    if (await viewBtn.isVisible({ timeout: 3000 })) {
      await viewBtn.click();
      await expect(page.locator('text=SRN')).toBeVisible({ timeout: 5000 });
      await expect(page.locator('text=Mobile')).toBeVisible();
      await expect(page.locator('text=Trainee')).toBeVisible();
    }
  });

  test('Principal review actions visible', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    const viewBtn = page.locator('button:has-text("View application")').first();
    if (await viewBtn.isVisible({ timeout: 3000 })) {
      await viewBtn.click();
      await expect(page.locator('button:has-text("Approve")')).toBeVisible({ timeout: 5000 });
      await expect(page.locator('button:has-text("Return"), button:has-text("Correction")')).toBeVisible();
      await expect(page.locator('button:has-text("Reject")')).toBeVisible();
    }
  });
});

test.describe('Admission form', () => {
  async function openForm(page) {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    await page.locator('button:has-text("New admission")').first().click();
    await expect(page.locator('#application-batch_id')).toBeVisible();
    return page.getByRole('dialog');
  }
  const pick = async (page, box, option) => {
    await box.click();
    await page.getByRole('option', { name: option }).first().click();
  };

  test('Labels are English / Hindi, the Hindi name is gone and the defaults are set', async ({ page }) => {
    const dialog = await openForm(page);
    const english = await dialog.locator('label[for], legend.text-lg').evaluateAll(all => all.map(e => e.innerText.trim()).filter(t => t && !/[\u0900-\u097F]/.test(t)));
    expect(english).toEqual([]);
    await expect(page.locator('#application-full_name_hindi')).toHaveCount(0);
    for (const [name, value] of Object.entries({ marital_status: 'Unmarried', economically_weaker_section: 'No', has_disability: 'No',
      corr_same_as_permanent: 'Yes', medical_fitness_certified: 'No', hostel_required: 'No', apaar_consent: 'No' }))
      await expect(page.locator(`#application-${name}`)).toContainText(value);
    // The signed papers are never assumed.
    for (const name of ['gender', 'admission_source', 'bihar_domicile'])
      await expect(page.locator(`#application-${name}`)).toContainText('Select an option');
    await expect(page.locator('#application-admission_undertaking')).toHaveCount(0);
    const text = await dialog.innerText();
    expect(text.indexOf('Required for this trade')).toBeLessThan(text.indexOf('Qualification for trade eligibility'));
    expect(text).not.toContain('Highest Qualification');
  });

  test('Errors are listed, and closing a filled form asks first', async ({ page }) => {
    const dialog = (await openForm(page)).first();
    await dialog.locator('button[type="submit"]').click();
    await expect.poll(() => dialog.locator('.p-message li').count()).toBeGreaterThan(5);
    await page.locator('#application-full_name').pressSequentially('Abc');
    await page.keyboard.press('Escape');
    await expect(page.getByRole('button', { name: /^Keep filling/ })).toBeVisible();
    await page.getByRole('button', { name: /^Keep filling/ }).click();
    await expect(page.locator('#application-full_name')).toHaveValue('Abc');
  });

  test('Marks or CGPA, and the roll or certificate number', async ({ page }) => {
    const dialog = await openForm(page);
    const cell = label => dialog.locator(`[aria-label^="${label} / "]`).first();
    const number = label => dialog.locator(['input[aria-label^="', '[aria-label^="'].flatMap((start, i) => [`${label} / `, `${label} (`].map(text => `${start}${text}"]${i ? ' input' : ''}`)).join(', ')).first();
    const fill = async (label, value) => { await number(label).fill(value); await number(label).press('Tab'); };
    await pick(page, cell('Qualification'), /^10th/);
    await pick(page, cell('Subjects'), /^Other subjects/);
    await pick(page, cell('Board / University'), 'CBSE');
    await dialog.locator('input[aria-label^="School / Institute Name"]').fill('Test School');
    await fill('Passing year', '2021');
    await fill('Total marks', '500');
    await fill('Obtained marks', '300');
    await expect(cell('Percentage')).toHaveText('60.00%');
    await pick(page, cell('Result Type'), 'CGPA');
    await expect(number('Total marks')).toHaveCount(0);
    await fill('CGPA', '8.6');
    await expect(cell('Percentage')).toHaveText('81.70% (CGPA × 9.5)');
    await pick(page, cell('Board / University'), 'BSEB');
    await expect(cell('Percentage')).toHaveCount(0);
    await expect(dialog.locator('input[aria-label^="Roll Code"]')).toBeVisible();
    const save = dialog.locator('button[type="submit"]');
    const rule = dialog.getByText('enter the roll number or the certificate number').first();
    await save.click();
    await expect(rule).toBeVisible();
    for (const label of ['Roll Number', 'Certificate Number']) {
      await dialog.locator(`input[aria-label^="${label}"]`).fill('X1');
      await save.click();
      await expect(rule).toHaveCount(0);
      await dialog.locator(`input[aria-label^="${label}"]`).fill('');
      await save.click();
      await expect(rule).toBeVisible();
    }
  });
});

test.describe('Fees', () => {
  test('Fee heads list and create', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Fees', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Fees');
    await page.locator('button.section-button', { hasText: 'Fee heads' }).click();
    await expect(page.locator('button:has-text("New fee head")').first()).toBeVisible({ timeout: 5000 });
  });

  test('Fee structures list and create', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Fees', exact: true }).click();
    await page.locator('button.section-button', { hasText: 'Fee structures' }).click();
    await expect(page.locator('button:has-text("New fee structure")').first()).toBeVisible({ timeout: 5000 });
  });

  test('Student fee accounts list', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Fees', exact: true }).click();
    await page.locator('button.section-button', { hasText: 'Student accounts' }).click();
    await expect(page.locator('.p-datatable').first()).toBeVisible({ timeout: 5000 });
  });

  test('Payment form opens for open account', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Fees', exact: true }).click();
    await page.locator('button.section-button', { hasText: 'Student accounts' }).click();
    const payBtn = page.locator('button:has-text("Record payment")').first();
    if (await payBtn.isVisible({ timeout: 3000 })) {
      await payBtn.click();
      // Since 10 Dec 2026 the ERP issues the receipt number; the form only asks for the optional printed book number.
      await expect(page.locator('label:has-text("Receipt book no.")')).toBeVisible({ timeout: 5000 });
      await expect(page.locator('label:has-text("Receipt number")')).toHaveCount(0);
      await expect(page.locator('label:has-text("Payment amount"), label:has-text("Amount")')).toBeVisible();
    }
  });
});

test.describe('Moving around', () => {
  test('On a phone the sections of Fees are one list, and the page fits the screen', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.setViewportSize({ width: 375, height: 800 });
    await page.goto('/app/fees');
    await expect(page.locator('button.section-button').first()).toBeHidden();
    await page.getByRole('combobox', { name: 'Fees sections' }).click();
    await page.getByRole('option', { name: 'Receipts' }).click();
    await expect(page).toHaveURL(/tab=receipts/);
    await expect(page.getByRole('heading', { name: 'Receipt register' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
  });

  test('The home icon opens the Overview', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.goto('/app/fees');
    await page.getByRole('navigation').getByRole('link', { name: 'Overview' }).last().click();
    await expect(page).toHaveURL(/\/app$/);
  });
});

test.describe('Bulk Operations', () => {
  test('Batch payment asks for the trainee by name and stops incomplete rows', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.goto('/app/bulk-operations');
    await page.getByRole('tab', { name: 'Batch Payments' }).click();
    await expect(page.getByText('Type a name, application number or mobile')).toBeVisible();
    await expect(page.locator('label', { hasText: /Account ID|Charge ID/ })).toHaveCount(0);
    await page.getByRole('button', { name: 'Check and continue' }).click();
    await expect(page.getByText('Choose the trainee.')).toBeVisible();
    await expect(page.getByText('Enter the amount.')).toBeVisible();
    await expect(page.getByRole('dialog')).toHaveCount(0);
  });

  test('New and old admissions share one screen and offer only batches with open admission and a free seat', async ({ page }) => {
    await loginAsPrincipal(page);
    const open = { id: 900000, batch_code: 'OPEN-BATCH', status: 'ACTIVE', trade_name: 'Fitter', unit_number: 1, shift_name: 'Shift 1', shift_number: 1, seat_capacity: 20, occupied_seats: 6,
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I' };
    await page.route('**/api/institutes/*/batches', route => route.fulfill({ json: { data: [open, { ...open, id: 900001, batch_code: 'FULL-BATCH', occupied_seats: 20 },
      { ...open, id: 900002, batch_code: 'CLOSED-BATCH', admission_end_date: '2020-01-01' }] } }));
    await page.goto('/app/bulk-operations');
    for (const [tab, count] of [['New Admissions (Excel)', 42], ['Old Admissions (Excel)', 12]]) {
      await page.getByRole('tab', { name: tab }).click();
      await expect(page.getByText('2 batch(es) not shown')).toBeVisible();
      await expect(page.getByRole('checkbox', { name: /^Use / })).toHaveCount(1);
      await expect(page.getByRole('row', { name: 'OPEN-BATCH Fitter · Unit 1 · Shift 1 6/20' })).toBeVisible();
      await expect(page.getByText(`Columns and how to fill them (${count})`)).toBeVisible();
      await page.getByRole('button', { name: 'Upload', exact: true }).click();
      await expect(page.getByText('Choose the filled Excel file.')).toBeVisible();
    }
  });

  test('New admission file is checked and sent like the admission form', async ({ page }) => {
    await loginAsPrincipal(page);
    const batch = { id: 900000, batch_code: 'OPEN-BATCH', status: 'ACTIVE', trade_name: 'Fitter', unit_number: 1, shift_name: 'Shift 1', shift_number: 1, seat_capacity: 20, occupied_seats: 6,
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I',
      dgt_session: 2026, dgt_session_code: '82026', latest_birth_date: '2012-08-17', entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', entry_qualification: '10th class examination passed', is_dst_affiliated: 0,
      admission_start_date: '2020-01-01', admission_end_date: '2099-12-31', training_start_date: '2026-08-17' };
    await page.route('**/api/institutes/*/batches', route => route.fulfill({ json: { data: [batch] } }));
    let sent = null;
    await page.route('**/bulk/admissions/check', route => {
      sent = route.request().postDataJSON();
      return route.fulfill({ json: { data: { rows: sent.items.map(item => ({ row: item.row, error: null })) } } });
    });
    await page.goto('/app/bulk-operations');
    await page.getByLabel(/^Also add the \d+ optional columns/).check();
    await expect(page.getByText('Columns and how to fill them (111)')).toBeVisible();

    const good = { Trade: 'Fitter', Unit: 'Unit 1', Shift: 'Shift 1', 'Session Code': '82026', 'Trainee Name': 'asha  devi', 'Father Name': 'Ram', 'Mother Name': 'Sita', 'Date of Birth': '05/01/2005', Gender: 'Female',
      'Mobile Number': '98010 00001', 'Email ID': 'Asha@Test.Local', Aadhaar: 'Trainee has Aadhaar', 'UID / Aadhaar Number': '2341 2341 2346', 'Category (SIDH)': 'General', 'Economic Weaker Section (EWS)': 'No', 'Person With Disability (PwD)': 'No', Qualification: '10th / Matriculation', Subjects: 'Science & Maths',
      'Board / University': 'bseb', 'Roll Number': '0123', 'Passing year': '2020', 'Result Type': 'Marks', 'Total marks': '500', 'Obtained marks': '300.5', 'Science Marks (Obtained)': '60', 'Science Marks (Total)': '100',
      'Mathematics Marks (Obtained)': '55', 'Mathematics Marks (Total)': '100', 'Mathematics (as on the marksheet)': 'Passed', 'Science (as on the marksheet)': 'Passed', 'Admission Date': '10/08/2026', 'Trainee type': 'Regular (CTS)' };
    const rows = [good,
      { ...good, 'Mother Name': '', 'Total marks': '' }, // a required cell is blank
      { ...good, 'Total marks': '' }, // required by another answer
      { ...good, 'Email ID': '', 'UID / Aadhaar Number': '' },
      { ...good, 'UID / Aadhaar Number': '', 'Person With Disability (PwD)': 'Yes' },
      { ...good, Unit: 'Unit 9' },
      { ...good, 'EWS Certificate Number': 'E1', 'ITICAT Rank': '5' }, // fields that the form does not show
      { ...good, 'Board / University': 'Bihar Board' },
      { ...good, 'Economic Weaker Section (EWS)': 'Yes', 'Category (SIDH)': 'OBC' },
      { ...good, 'Trainee Name': '', 'Father Name': '', 'Mother Name': '', 'Date of Birth': '', Gender: '', 'Mobile Number': '', 'Email ID': '', 'UID / Aadhaar Number': '', 'Category (SIDH)': '', 'Board / University': '', 'Roll Number': '', 'Passing year': '', 'Total marks': '',
        'Obtained marks': '', 'Science Marks (Obtained)': '', 'Science Marks (Total)': '', 'Mathematics Marks (Obtained)': '', 'Mathematics Marks (Total)': '', 'Mathematics (as on the marksheet)': '', 'Science (as on the marksheet)': '', 'Admission Date': '' }]; // an unused seat
    const headings = [...Object.keys(good), 'EWS Certificate Number', 'ITICAT Rank'];
    const xml = value => value.replace(/&/g, '&amp;');
    const line = values => `<row>${values.map(value => `<c t="inlineStr"><is><t>${xml(value)}</t></is></c>`).join('')}</row>`;
    const relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    const main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    const file = zipSync(Object.fromEntries(Object.entries({
      'xl/workbook.xml': `<workbook xmlns="${main}" xmlns:r="${relations}"><sheets><sheet name="A" sheetId="1" r:id="rId1"/></sheets></workbook>`,
      'xl/_rels/workbook.xml.rels': '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
      'xl/worksheets/sheet1.xml': `<worksheet xmlns="${main}"><sheetData>${line(headings.map(name => `${name} *`))}${rows.map(row => line(headings.map(name => row[name] ?? ''))).join('')}</sheetData></worksheet>`,
    }).map(([name, text]) => [name, strToU8(text)])));
    await page.setInputFiles('#old-admission-file', { name: 'new.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from(file) });
    await page.getByRole('button', { name: 'Upload', exact: true }).click();
    await expect(page.getByText('1 correct')).toBeVisible();
    await expect(page.getByText('8 stopped')).toBeVisible();
    for (const text of ['Mother Name is blank.', 'Email ID is blank.', 'PwD Category is blank. UID / Aadhaar Number is blank.', 'Enter the total and obtained marks, or choose another result type.', 'No batch has this trade, unit, shift and session code.', 'EWS Certificate Number: clear this cell',
      'ITICAT Rank: clear this cell', 'Board / University must be one of: BSEB, BBOSE, CBSE, ICSE, NIOS, Other', 'EWS applies only to the General (unreserved) category.']) await expect(page.getByText(text)).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save 1 trainee(s)' })).toBeDisabled();
    expect(sent.items).toEqual([{ row: 2, batch_id: 900000, dgt_session_code: '82026', admitted_on: '2026-08-10', trainee_type: 'TRAINEE', is_dual_mode: false, other_quota: 'NONE', medical_fitness_certified: false, hostel_required: false,
      eligibility_qualification: '10TH',
      student: { full_name: 'ASHA DEVI', father_guardian_name: 'RAM', mother_name: 'SITA', date_of_birth: '2005-01-05', gender: 'FEMALE', mobile_number: '9801000001', email: 'asha@test.local', uid_number: '234123412346', category: 'GENERAL', economically_weaker_section: false, has_disability: false,
        aadhaar_not_available: false, highest_qualification: '10TH', nationality: 'Indian', marital_status: 'UNMARRIED', corr_same_as_permanent: true },
      qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', mathematics_passed: true, science_passed: true, board_university: 'BSEB', roll_number: '0123', passing_year: 2020, result_type: 'MARKS',
        total_marks: 500, obtained_marks: 300.5, subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 60 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 55 }] }] }]);
  });

  test('The downloaded template is accepted with its filled cells as they are', async ({ page }) => {
    await loginAsPrincipal(page);
    const batch = { id: 900000, batch_code: 'OPEN-BATCH', status: 'ACTIVE', trade_name: 'Fitter', unit_number: 1, shift_name: 'Shift 1', shift_number: 1, seat_capacity: 20, occupied_seats: 16,
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I',
      dgt_session: 2026, dgt_session_code: '82026', latest_birth_date: '2012-08-17', entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', entry_qualification: '10th class examination passed', is_dst_affiliated: 0,
      admission_start_date: '2020-01-01', admission_end_date: '2099-12-31', training_start_date: '2026-08-17' };
    await page.route('**/api/institutes/*/batches', route => route.fulfill({ json: { data: [batch] } }));
    let sent = null;
    await page.route('**/bulk/admissions/check', route => {
      sent = route.request().postDataJSON();
      return route.fulfill({ json: { data: { rows: sent.items.map(item => ({ row: item.row, error: null })) } } });
    });
    await page.goto('/app/bulk-operations');
    const trainee = { 'Trainee Name': 'ASHA DEVI', 'Father Name': 'RAM', 'Mother Name': 'SITA', 'Date of Birth': '05/01/2005', Gender: 'Female', 'Mobile Number': '9801000001', 'Email ID': 'asha@test.local', 'UID / Aadhaar Number': '234123412346',
      'Category (SIDH)': 'General', 'Board / University': 'BSEB', 'Roll Number': '0123', 'Passing year': '2020', 'Result Type': 'Marks', 'Total marks': '500', 'Obtained marks': '300', 'Science Marks (Obtained)': '60', 'Science Marks (Total)': '100',
      'Mathematics Marks (Obtained)': '55', 'Mathematics Marks (Total)': '100', 'Mathematics (as on the marksheet)': 'Passed', 'Science (as on the marksheet)': 'Passed', 'Admission Date': '10/08/2026' };
    const other = { ...trainee, Qualification: 'Other', 'Name of the qualification': 'Madhyama', Subjects: 'Equivalent qualification', 'Basis of equivalence': 'Board letter 12', 'Mathematics (as on the marksheet)': '', 'Science (as on the marksheet)': '', 'Science Marks (Obtained)': '', 'Science Marks (Total)': '', 'Mathematics Marks (Obtained)': '', 'Mathematics Marks (Total)': '' };
    for (const allColumns of [false, true]) {
      if (allColumns) await page.getByLabel(/^Also add the \d+ optional columns/).check();
      await page.getByRole('checkbox', { name: /^Use / }).check();
      const [download] = await Promise.all([page.waitForEvent('download'), page.getByRole('button', { name: 'Download template' }).click()]);
      const parts = unzipSync(new Uint8Array(readFileSync(await download.path())));
      const sheet = 'xl/worksheets/sheet1.xml';
      let xml = strFromU8(parts[sheet]);
      const columns = Object.fromEntries([...xml.matchAll(/<c r="([A-Z]+)1"[^>]*><is><t>([^<]*)</g)].map(([, letters, heading]) => [heading.replace(/ \*$/, '').trim(), letters]));
      const columnOf = name => columns[name] ?? Object.entries(columns).find(([heading]) => heading.startsWith(`${name} (`))?.[1];
      [trainee, { ...other, 'Highest Qualification': '10th' }, { ...other, 'Highest Qualification': '12th' }, other].forEach((row, index) => {
        for (const [name, value] of Object.entries(row)) {
          expect(columnOf(name), name).toBeTruthy();
          const cell = `${columnOf(name)}${index + 2}`;
          xml = xml.replace(new RegExp(`<c r="${cell}"[^>]*?(?:/>|>.*?</c>)`), value ? `<c r="${cell}" t="inlineStr"><is><t>${value}</t></is></c>` : '');
        }
      });
      parts[sheet] = strToU8(xml);
      await page.setInputFiles('#old-admission-file', { name: 'filled.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from(zipSync(parts)) });
      await page.getByRole('button', { name: 'Upload', exact: true }).click();
      await expect(page.getByText('3 correct')).toBeVisible();
      await expect(page.getByText('1 stopped')).toBeVisible();
      await expect(page.getByText('Highest Qualification is blank.')).toBeVisible();
      expect(sent.items.map(item => [item.row, item.student.highest_qualification])).toEqual([[2, '10TH'], [3, '10TH'], [4, '12TH']]);
      await page.reload();
    }
  });

  test('Old admission file is read and checked before anything is saved', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.goto('/app/bulk-operations');
    await page.getByRole('tab', { name: 'Old Admissions (Excel)' }).click();
    await expect(page.getByRole('button', { name: 'Download template' })).toBeDisabled();
    await page.getByText('Columns and how to fill them (12)').click();
    await expect(page.getByRole('row', { name: /Admission Date Yes DD\/MM\/YYYY/ })).toBeVisible();
    await page.getByRole('button', { name: 'Upload', exact: true }).click();
    await expect(page.getByText('Choose the filled Excel file.')).toBeVisible();
    await page.setInputFiles('#old-admission-file', { name: 'wrong.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from('not excel') });
    await page.getByRole('button', { name: 'Upload', exact: true }).click();
    await expect(page.getByText('This is not an Excel (.xlsx) file.')).toBeVisible();

    // As Excel saves it: shared strings, and numbers in cells that lost their Text format.
    const relations = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    const main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    const strings = ['Student Name (CAPITAL LETTERS) *', 'Father Name *', 'Mobile 1 *', 'Mobile 2', 'Email (small letters) *', 'Trade *', 'Unit *', 'Shift *', 'Session Code *', 'Admission Date *', 'PRN', 'SRN', 'ravi  kumar', 'Suresh', 'No Trade'];
    const text = (ref, index) => `<c r="${ref}" t="s"><v>${index}</v></c>`;
    const parts = {
      'xl/workbook.xml': `<workbook xmlns="${main}" xmlns:r="${relations}"><sheets><sheet name="A" sheetId="1" r:id="rId1"/></sheets></workbook>`,
      'xl/_rels/workbook.xml.rels': '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
      'xl/sharedStrings.xml': `<sst xmlns="${main}">${strings.map(value => `<si><t>${value}</t></si>`).join('')}</sst>`,
      'xl/worksheets/sheet1.xml': `<worksheet xmlns="${main}"><sheetData><row r="1">${[...'ABCDEFGHIJKL'].map((letter, index) => text(`${letter}1`, index)).join('')}</row>`
        + `<row r="2">${text('A2', 12)}${text('B2', 13)}<c r="C2"><v>9801000001</v></c>${text('F2', 14)}<c r="I2"><v>82025</v></c><c r="J2"><v>45870</v></c><c r="K2"><v>1.23456789012346E+17</v></c></row>`
        + `<row r="3">${text('F3', 14)}</row></sheetData></worksheet>`,
    };
    const file = zipSync(Object.fromEntries(Object.entries(parts).map(([name, xml]) => [name, strToU8(xml)])));
    await page.setInputFiles('#old-admission-file', { name: 'old.xlsx', mimeType: 'application/octet-stream', buffer: Buffer.from(file) });
    await page.getByRole('button', { name: 'Upload', exact: true }).click();
    const row = page.locator('tr', { hasText: 'RAVI KUMAR' });
    await expect(row).toContainText('9801000001');
    await expect(row).toContainText('01/08/2025');
    await expect(row).toContainText('Mobile 2 is blank; Email is blank; SRN is blank');
    await expect(row).toContainText('PRN may have only letters and digits');
    await expect(row).toContainText('82025');
    await expect(page.getByText('1 stopped')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Save 0 trainee(s)' })).toBeDisabled();
  });
});

test.describe('Examination & Certificate', () => {
  test('Exam records list', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Exam', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Exam');
  });

  test('Certificate records list', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Certificate', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Certificate');
  });
});

test.describe('Users & Permissions (Principal only)', () => {
  test('Users & permissions page loads', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Users & permissions', exact: true }).click();
    await expect(page.locator('h1')).toContainText('Users');
    await expect(page.locator('button:has-text("Create Administrator")').first()).toBeVisible({ timeout: 5000 });
  });
});

test.describe('Password confirmation', () => {
  test('Sensitive action asks for the password in a masked dialog', async ({ page }) => {
    const fixture = spawnSync('php', [
      fileURLToPath(new URL('../../backend/tests/permission-fixtures.php', import.meta.url)),
      'revoke-active-administrators',
    ], {
      encoding: 'utf8',
      env: {
        ...process.env,
        APP_ENV: 'testing',
        DB_NAME: process.env.TEST_DB_NAME,
      },
    });
    if (fixture.status !== 0) throw new Error(fixture.stderr.trim() || 'Could not prepare Administrator test state.');

    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Users & permissions', exact: true }).click();
    await page.getByRole('button', { name: 'Create Administrator' }).click();
    const form = page.getByRole('dialog', { name: 'Create Administrator account' });
    const runSuffix = Date.now().toString(36);
    await form.locator('#member-username').fill(`stepup_${runSuffix}`);
    await form.locator('#member-email').fill(`stepup-${runSuffix}@test.local`);
    await form.locator('#administrator-temp-password').fill('Orchid!Lantern42');
    const submit = form.getByRole('button', { name: 'Create Administrator' });
    const dialog = page.getByRole('dialog', { name: 'Confirm your password' });
    const password = dialog.locator('#step-up-password');

    // Escape cancels only the password dialog; the form behind it keeps its values.
    await submit.click();
    await expect(password).toHaveAttribute('type', 'password');
    await password.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(form.getByRole('alert')).toContainText('Password confirmation is required');
    await expect(form.locator('#member-username')).toHaveValue(`stepup_${runSuffix}`);

    await submit.click();
    await password.fill('WrongPassword123!');
    await dialog.getByRole('button', { name: 'Confirm' }).click();
    await expect(form.getByRole('alert')).toContainText('Password is incorrect');

    // The dialog opens empty again, and the right password completes the original request.
    await submit.click();
    await expect(password).toHaveValue('');
    await password.fill(PRINCIPAL_PASSWORD);
    const created = page.waitForResponse(r => r.url().endsWith('/memberships') && r.request().method() === 'POST' && r.status() === 201);
    await dialog.getByRole('button', { name: 'Confirm' }).click();
    await created;
    await expect(form).toBeHidden();
    // The refused first attempts are expected 403 responses.
    consoleErrors = consoleErrors.filter(e => !e.includes('403 (Forbidden)'));
  });
});

// The questions a row action asks (a typed value with its reason, a confirmation) and the read-only details.
// The unit and the answers are mocked, so nothing is saved and the seed data is not needed.
test.describe('Row action dialogs', () => {
  test('Prompt, confirmation and details dialogs send and show the right values', async ({ page }) => {
    const itsu = { id: 901, unit_number: 1, trade_name: 'Electrician', shift_name: 'Shift 1', shift_number: 1, unit_strength: 20, is_dst_affiliated: 0, affiliation_order_number: 'ORDER-1', affiliation_order_date: null, affiliation_session_year: null, affiliation_status: 'AFFILIATED', status: 'ACTIVE' };
    const sent = [];
    const listRead = () => page.waitForResponse(response => /\/itsu(\?|$)/.test(response.url()) && response.request().method() === 'GET');
    const json = (route, body) => route.fulfill({ status: 200, contentType: 'application/json', headers: { 'Access-Control-Allow-Origin': FRONTEND_URL, 'Access-Control-Allow-Credentials': 'true' }, body: JSON.stringify(body) });
    await page.route(/\/api\/institutes\/\d+\/itsu(\/901\/[a-z-]+)?(\?|$)/, route => {
      const request = route.request();
      if (request.method() === 'OPTIONS') return route.continue();
      if (request.method() === 'POST') { sent.push([new URL(request.url()).pathname.split('/').pop(), request.postDataJSON()]); return json(route, { message: 'Done.' }); }
      return json(route, { data: request.url().includes('affiliation-history') ? [{ id: 5, previous_status: 'PENDING', reason: 'Order checked', next_due_date: '2026-08-17' }] : [itsu] });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/itsu');
    // The row menu closes itself when the page settles after a dialog or a reload, so opening it is retried.
    const more = name => expect(async () => {
      const item = page.getByRole('menuitem', { name });
      if (!await item.isVisible()) await page.getByRole('button', { name: 'More actions' }).click({ timeout: 2000 });
      await item.click({ timeout: 2000 });
    }).toPass({ timeout: 20000 });

    await more('Suspend affiliation');
    const prompt = page.getByRole('dialog', { name: 'Suspend affiliation' });
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt.getByRole('alert')).toHaveText('Enter a value to continue.');
    await prompt.locator('#row-action-prompt').fill(' Order S-1 ');
    await Promise.all([listRead(), prompt.getByRole('button', { name: 'Continue' }).click()]);
    await expect(prompt).toBeHidden();
    await expect(page.getByText('Done.')).toBeVisible();

    await more('Deactivate');
    const confirm = page.getByRole('dialog', { name: 'Deactivate' });
    await expect(confirm).toContainText('Deactivate Electrician · Unit 1 · Shift 1?');
    await confirm.getByRole('button', { name: 'Go back' }).click();
    await expect(confirm).toBeHidden();
    expect(sent).toHaveLength(1);
    await more('Deactivate');
    await Promise.all([listRead(), confirm.getByRole('button', { name: 'Deactivate' }).click()]);
    await expect(confirm).toBeHidden();
    await expect.poll(() => sent).toEqual([
      ['affiliation', { affiliation_status: 'SUSPENDED', reason: 'Order S-1' }],
      ['status', { status: 'INACTIVE' }],
    ]);

    await page.getByRole('button', { name: 'Update order' }).click();
    const update = page.getByRole('dialog', { name: 'Update affiliation order' });
    await expect(update.getByText('Electrician · Unit 1 · Shift 1')).toBeVisible();
    await update.locator('#register-reason').fill('Renewed');
    await Promise.all([listRead(), update.getByRole('button', { name: /^Save/ }).click()]);
    expect(sent.at(-1)[1]).toMatchObject({ affiliation_status: 'AFFILIATED', affiliation_order_number: 'ORDER-1', reason: 'Renewed' });
    expect(sent.at(-1)[1]).not.toHaveProperty('itsu_name');
    await more('Affiliation history');
    const details = page.getByRole('dialog', { name: 'Affiliation history' });
    await expect(details).toContainText('Affiliation history (1)');
    await expect(details).toContainText('Order checked');
    await expect(details).toContainText('17/08/2026');
  });
});

test.describe('Affiliation order', () => {
  test('An order 4 (2+2) is entered by shift and its units are listed', async ({ page }) => {
    const trade = { id: 1, trade_name: 'Electrician', dgt_trade_code: 'DGT/1001', duration_months: 24, unit_strength: 20, status: 'ACTIVE' };
    let saved = null;
    const json = (route, body) => route.fulfill({ status: 200, contentType: 'application/json', headers: { 'Access-Control-Allow-Origin': FRONTEND_URL, 'Access-Control-Allow-Credentials': 'true' }, body: JSON.stringify(body) });
    await page.route(/\/api\/master\/cts-trades/, route => json(route, { data: [trade] }));
    await page.route(/\/api\/institutes\/\d+\/trade-units(\?|$)/, route => {
      const request = route.request();
      if (request.method() === 'OPTIONS') return route.continue();
      if (request.method() === 'POST') { saved = request.postDataJSON(); return json(route, { message: '4 ITSU added.', itsu: [] }); }
      return json(route, { data: saved ? [{ ...trade, shift_1_units: '2', shift_2_units: '2', shift_3_units: '0', total_units: '4', not_affiliated_units: '0' }] : [] });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/trade-units');
    await page.getByRole('button', { name: 'Add affiliation order' }).first().click();
    const form = page.getByRole('dialog', { name: 'Add affiliation order' });
    await form.locator('#units-cts_trade_id').click();
    await page.getByRole('option', { name: /Electrician/ }).click();
    await expect(form.getByText('Shift 3 units')).toHaveCount(0);
    await form.getByLabel('Shift 1 units').fill('2');
    await form.getByLabel('Shift 2 units').fill('2');
    await form.getByLabel('Affiliation order number').fill('ORDER-A');
    await form.getByLabel('Session w.e.f. (start year)').fill('2026');
    await expect(form.getByText('This order: Electrician 4 (2+2)')).toBeVisible();
    await form.getByRole('button', { name: /^Save/ }).click();
    await expect(form).toBeHidden();
    await expect(page.getByText('4 ITSU added.')).toBeVisible();
    await expect(page.getByRole('cell', { name: '4 (2+2)' })).toBeVisible();
    expect(saved).toMatchObject({ cts_trade_id: 1, shift_1_units: 2, shift_2_units: 2, shift_3_units: 0, is_dst_affiliated: false, affiliation_order_number: 'ORDER-A' });
  });
});

test.describe('IST Timestamp Rendering', () => {
  test('Timestamps show IST (Asia/Kolkata)', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Admission', exact: true }).click();
    const viewBtn = page.locator('button:has-text("View application")').first();
    if (await viewBtn.isVisible({ timeout: 3000 })) {
      await viewBtn.click();
      // Look for date/time formatted in IST (e.g., contains "IST" or Indian format DD/MM/YYYY)
      const timestamp = page.locator('text=/\\d{2}[\\/\\-]\\d{2}[\\/\\-]\\d{4},? \\d{2}:\\d{2}/').first();
      if (await timestamp.isVisible({ timeout: 2000 })) {
        const text = await timestamp.textContent();
        // Should not be raw UTC ISO string
        expect(text).not.toMatch(/T\d{2}:\d{2}:\d{2}\.\d{3}Z/);
      }
    }
  });
});
