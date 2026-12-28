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

  test('Role chip shows the readable role label', async ({ page }) => {
    await loginAsPrincipal(page);
    await expect(page.locator('.role-chip')).toContainText('Principal');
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
    await expect(page.locator('button:has-text("New trade unit")').first()).toBeVisible({ timeout: 5000 });
  });

  test('ITSU list and create', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'ITSU', exact: true }).click();
    await expect(page.locator('h1')).toContainText('ITSU');
    await expect(page.locator('button:has-text("New ITSU")').first()).toBeVisible({ timeout: 5000 });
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
      corr_same_as_permanent: 'Yes', medical_fitness_certified: 'No', hostel_required: 'No', apaar_consent: 'No', declared_by: 'Applicant',
      admission_undertaking: 'No', anti_ragging_undertaking: 'No' }))
      await expect(page.locator(`#application-${name}`)).toContainText(value);
    // The signed papers are never assumed.
    for (const name of ['gender', 'declaration_accepted', 'admission_source', 'bihar_domicile'])
      await expect(page.locator(`#application-${name}`)).toContainText('Select an option');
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

  // Extra charges: staff request, Principal decision with a due date, and the account-close guard. Every API answer is mocked.
  const heads = [
    { id: 501, head_code: 'LATE', head_name: 'Late admission fee', charge_basis: 'EVERY_YEAR', description: null, status: 'ACTIVE' },
    { id: 502, head_code: 'OLD', head_name: 'Old library charge', charge_basis: 'EVERY_YEAR', description: null, status: 'INACTIVE' },
  ];
  const pendingExtraCharge = (overrides = {}) => ({
    id: 41, extra_charge_number: 'EXT/TEST/000041', full_name: 'Asha Devi', application_number: 'APP-001',
    head_name: 'Late admission fee', description: 'Duplicate ID card charge', amount: '250.00', balance: '100.00',
    next_due_date: null, status: 'PENDING', reason: 'ID card reprinted', requested_by_name: 'Staff User',
    decided_by_name: null, decision_reason: null, created_at: '2026-12-28 10:00:00', account_status: 'OPEN', ...overrides,
  });
  const mockHeads = page => page.route(/\/api\/institutes\/\d+\/fee-heads\?scope=additional$/, route => route.fulfill({ json: { data: heads } }));

  test('Dashboard shows pending extra charges and opens the register', async ({ page }) => {
    await mockHeads(page);
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\?/, route => route.fulfill({ json: { data: [], total: 0 } }));
    await page.route(/\/api\/institutes\/\d+\/dashboard$/, route => route.fulfill({
      json: { pending_workflows: { waivers: 1, refunds: 0, reversals: 0, adjustments: 2, extra_charges: 3 } },
    }));
    await loginAsPrincipal(page);
    const link = page.getByRole('link', { name: /Pending Extra Charges: 3/ });
    await expect(link).toBeVisible();
    await link.click();
    await expect(page).toHaveURL(/tab=extraCharges/);
    await expect(page.getByRole('heading', { level: 2, name: 'Extra charge requests' })).toBeVisible();
    await expect(page.getByText('No extra charge has been requested yet.')).toBeVisible();
  });

  test('Extra charges tab requests a one-off charge and lists it', async ({ page }) => {
    const accounts = [
      { id: 9001, full_name: 'Asha Devi', application_number: 'APP-001', balance: '100.00', next_due_date: '2027-01-01', account_status: 'OPEN' },
      { id: 9002, full_name: 'Closed Trainee', application_number: 'APP-002', balance: '0.00', next_due_date: null, account_status: 'CLOSED' },
    ];
    const savedPayloads = [];
    const rows = [];
    await mockHeads(page);
    await page.route(/\/api\/institutes\/\d+\/fee-accounts\?/, route => route.fulfill({ json: { data: accounts, total: accounts.length } }));
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges(\?|$)/, route => {
      const request = route.request();
      if (request.method() === 'POST') {
        savedPayloads.push(request.postDataJSON());
        const created = {
          id: 71, extra_charge_number: 'EXT/TEST/000071', full_name: 'Asha Devi', head_name: 'Late admission fee',
          description: 'Duplicate ID card charge', amount: '250.00', status: 'PENDING', reason: 'ID card reprinted',
          requested_by_name: 'Principal User', decided_by_name: null, decision_reason: null, created_at: '2026-12-28 10:00:00',
        };
        rows.unshift(created);
        return route.fulfill({ status: 201, json: created });
      }
      return route.fulfill({ json: { data: rows, total: rows.length } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/fees?tab=extraCharges');
    await expect(page.getByRole('heading', { level: 2, name: 'Extra charge requests' })).toBeVisible();
    await page.getByRole('button', { name: 'Add extra charge' }).first().click();
    const dialog = page.getByRole('dialog', { name: 'Add extra charge' });
    await expect(dialog).toBeVisible();

    await dialog.locator('#extraCharges-fee_account_id').click();
    await expect(page.getByRole('option', { name: /Asha Devi/ })).toBeVisible();
    await expect(page.getByRole('option', { name: /Closed Trainee/ })).toHaveCount(0);
    await page.getByRole('option', { name: /Asha Devi/ }).click();
    await dialog.locator('#extraCharges-fee_head_id').click();
    await expect(page.getByRole('option', { name: 'Late admission fee' })).toBeVisible();
    await expect(page.getByRole('option', { name: 'Old library charge' })).toHaveCount(0);
    await page.getByRole('option', { name: 'Late admission fee' }).click();
    await dialog.locator('#extraCharges-amount').fill('250');
    await dialog.locator('#extraCharges-amount').press('Tab');
    await dialog.locator('#extraCharges-description').fill('Duplicate ID card charge');
    await dialog.locator('#extraCharges-reason').fill('ID card reprinted');
    await dialog.getByRole('button', { name: 'Save record' }).click();

    await expect(dialog).toBeHidden();
    await expect(page.getByText('Extra charge EXT/TEST/000071 sent to the Principal for approval.')).toBeVisible();
    const row = page.locator('tr', { hasText: 'EXT/TEST/000071' });
    await expect(row).toContainText('Asha Devi');
    await expect(row).toContainText('Late admission fee');
    await expect(row).toContainText('Pending');
    expect(savedPayloads).toEqual([{
      fee_account_id: 9001, fee_head_id: 501, amount: '250.00', description: 'Duplicate ID card charge', reason: 'ID card reprinted',
    }]);
  });

  test('Principal approves an extra charge with a due date after password confirmation', async ({ page }) => {
    let row = pendingExtraCharge();
    const decided = [];
    let stepUps = 0;
    await mockHeads(page);
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\/\d+\/decision$/, route => {
      const request = route.request();
      const token = request.headers()['x-step-up-token'] || null;
      decided.push({ token, payload: request.postDataJSON() });
      if (!token) return route.fulfill({ status: 403, json: { error: { code: 'STEP_UP_REQUIRED', message: 'Confirm your password to continue.' } } });
      row = { ...row, status: 'APPROVED', decided_by_name: 'Principal User' };
      return route.fulfill({ json: { message: 'Extra charge EXT/TEST/000041 approved.' } });
    });
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\?/, route => route.fulfill({ json: { data: [row], total: 1 } }));
    await page.route('**/api/auth/step-up', route => { stepUps += 1; return route.fulfill({ json: { step_up_token: 'ux-step-up' } }); });
    await loginAsPrincipal(page);
    await page.goto('/app/fees?tab=extraCharges');
    const rowLocator = page.locator('tr', { hasText: 'EXT/TEST/000041' });
    await expect(rowLocator).toBeVisible();
    await rowLocator.getByRole('button', { name: 'Approve' }).click();
    const confirm = page.getByRole('dialog', { name: 'Approve' });
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('Approve extra charge EXT/TEST/000041');
    await confirm.getByRole('button', { name: 'Approve' }).click();
    const dueDialog = page.getByRole('dialog', { name: 'Set next due date' });
    await expect(dueDialog).toBeVisible();
    await dueDialog.locator('#row-action-due-date').fill('15/01/2027');
    await dueDialog.locator('#row-action-due-date').press('Enter');
    await dueDialog.getByRole('button', { name: 'Approve' }).click();
    const stepUp = page.getByRole('dialog', { name: 'Confirm your password' });
    await expect(stepUp).toBeVisible();
    await stepUp.locator('#step-up-password').fill('not-checked-here');
    await stepUp.getByRole('button', { name: 'Confirm' }).click();
    await expect(stepUp).toBeHidden();
    await expect(page.getByText('Extra charge EXT/TEST/000041 approved.')).toBeVisible();
    expect(stepUps).toBe(1);
    expect(decided).toEqual([
      { token: null, payload: { decision: 'APPROVED', next_due_date: '2027-01-15' } },
      { token: 'ux-step-up', payload: { decision: 'APPROVED', next_due_date: '2027-01-15' } },
    ]);
    await expect(page.locator('tr', { hasText: 'EXT/TEST/000041' })).toContainText('Approved');
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
  });

  test('Rejecting an extra charge requires a reason', async ({ page }) => {
    let row = pendingExtraCharge({ id: 42, extra_charge_number: 'EXT/TEST/000042', next_due_date: '2027-01-01' });
    const decided = [];
    await mockHeads(page);
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\/\d+\/decision$/, route => {
      const payload = route.request().postDataJSON();
      decided.push(payload);
      row = { ...row, status: 'REJECTED', decision_reason: payload.decision_reason, decided_by_name: 'Principal User' };
      return route.fulfill({ json: { message: 'Extra charge EXT/TEST/000042 rejected.' } });
    });
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\?/, route => route.fulfill({ json: { data: [row], total: 1 } }));
    await loginAsPrincipal(page);
    await page.goto('/app/fees?tab=extraCharges');
    const rowLocator = page.locator('tr', { hasText: 'EXT/TEST/000042' });
    await expect(rowLocator).toBeVisible();
    await rowLocator.getByRole('button', { name: 'Reject' }).click();
    const prompt = page.getByRole('dialog', { name: 'Reject extra charge' });
    await expect(prompt).toBeVisible();
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt.locator('#row-action-prompt-error')).toHaveText('Enter a value to continue.');
    expect(decided).toEqual([]);
    await prompt.locator('#row-action-prompt').fill('Not applicable');
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt).toBeHidden();
    await expect(page.getByText('Extra charge EXT/TEST/000042 rejected.')).toBeVisible();
    expect(decided).toEqual([{ decision: 'REJECTED', decision_reason: 'Not applicable' }]);
    const decidedRow = page.locator('tr', { hasText: 'EXT/TEST/000042' });
    await expect(decidedRow).toContainText('Rejected');
    await expect(decidedRow).toContainText('Not applicable');
  });

  test('A settled account offers Add extra charge and refuses to close while a charge is pending', async ({ page }) => {
    const settled = { id: 9001, full_name: 'Asha Devi', application_number: 'APP-001', batch_code: 'FIT-01', account_status: 'OPEN', balance: '0.00', next_due_date: null, not_started_fee: 0, removal_requested: 0 };
    const closed = { ...settled, id: 9002, full_name: 'Closed Trainee', application_number: 'APP-002', account_status: 'CLOSED' };
    await mockHeads(page);
    await page.route(/\/api\/institutes\/\d+\/fee-accounts\?/, route => route.fulfill({ json: { data: [settled, closed], total: 2 } }));
    await page.route(/\/api\/institutes\/\d+\/fee-accounts\/9001\/close$/, route => route.fulfill({
      status: 409,
      json: { error: { code: 'EXTRA_CHARGE_PENDING', message: 'Extra charge EXT/TEST/000051 of this account is waiting. The Principal approves or rejects it before the account is closed.' } },
    }));
    await page.route(/\/api\/institutes\/\d+\/fee-extra-charges\?/, route => route.fulfill({ json: { data: [], total: 0 } }));
    await loginAsPrincipal(page);
    await page.goto('/app/fees?tab=accounts');
    const openRow = page.locator('tr', { hasText: 'Asha Devi' });
    await expect(openRow).toBeVisible();
    await expect(openRow.getByRole('button', { name: 'Add extra charge' })).toBeVisible();
    await expect(page.locator('tr', { hasText: 'Closed Trainee' }).getByRole('button', { name: 'Add extra charge' })).toHaveCount(0);

    await openRow.getByRole('button', { name: 'Add extra charge' }).click();
    const dialog = page.getByRole('dialog', { name: 'Add extra charge' });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#extraCharges-fee_account_id')).toContainText('Asha Devi');
    await dialog.getByRole('button', { name: 'Cancel' }).click();
    await expect(dialog).toBeHidden();
    await expect(page).toHaveURL(/tab=accounts/);

    const accountsRow = page.locator('tr', { hasText: 'Asha Devi' });
    await expect(accountsRow).toBeVisible();
    await accountsRow.getByRole('button', { name: 'More actions' }).click();
    await page.getByRole('menuitem', { name: 'Close account' }).click();
    const confirm = page.getByRole('dialog', { name: 'Close account' });
    await expect(confirm).toContainText('Close the settled fee account for Asha Devi?');
    await confirm.getByRole('button', { name: 'Close account' }).click();
    await expect(confirm).toBeVisible();
    await expect(confirm.getByRole('alert')).toContainText('Extra charge EXT/TEST/000051 of this account is waiting.');
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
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
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', unit_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I' };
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
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', unit_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I',
      dgt_session: 2026, dgt_session_code: '82026', entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', entry_qualification: '10th class examination passed', is_dst_affiliated: 0,
      admission_start_date: '2020-01-01', admission_end_date: '2099-12-31', training_start_date: '2026-08-17' };
    await page.route('**/api/institutes/*/batches', route => route.fulfill({ json: { data: [batch] } }));
    let sent = null;
    await page.route('**/bulk/admissions/check', route => {
      sent = route.request().postDataJSON();
      return route.fulfill({ json: { data: { rows: sent.items.map(item => ({ row: item.row, error: null })) } } });
    });
    await page.goto('/app/bulk-operations');
    await page.getByLabel(/^Also add the \d+ optional columns/).check();
    await expect(page.getByText('Columns and how to fill them (117)')).toBeVisible();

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
      anti_ragging_undertaking: false, admission_undertaking: false, declaration: { accepted: false, declared_by: 'APPLICANT' }, eligibility_qualification: '10TH',
      student: { full_name: 'ASHA DEVI', father_guardian_name: 'RAM', mother_name: 'SITA', date_of_birth: '2005-01-05', gender: 'FEMALE', mobile_number: '9801000001', email: 'asha@test.local', uid_number: '234123412346', category: 'GENERAL', economically_weaker_section: false, has_disability: false,
        aadhaar_not_available: false, highest_qualification: '10TH', nationality: 'Indian', marital_status: 'UNMARRIED', corr_same_as_permanent: true },
      qualifications: [{ qualification_level: '10TH', subject_basis: 'SCIENCE_MATHEMATICS', mathematics_passed: true, science_passed: true, board_university: 'BSEB', roll_number: '0123', passing_year: 2020, result_type: 'MARKS',
        total_marks: 500, obtained_marks: 300.5, subject_marks: [{ subject: 'Science', max_marks: 100, obtained_marks: 60 }, { subject: 'Mathematics', max_marks: 100, obtained_marks: 55 }] }] }]);
  });

  test('The downloaded template is accepted with its filled cells as they are', async ({ page }) => {
    await loginAsPrincipal(page);
    const batch = { id: 900000, batch_code: 'OPEN-BATCH', status: 'ACTIVE', trade_name: 'Fitter', unit_number: 1, shift_name: 'Shift 1', shift_number: 1, seat_capacity: 20, occupied_seats: 16,
      affiliation_status: 'AFFILIATED', affiliation_order_number: 'A1', intake_status: 'ACTIVE', itsu_status: 'ACTIVE', unit_status: 'ACTIVE', trade_status: 'ACTIVE', shift_status: 'ACTIVE', training_pattern: 'BATCH_I',
      dgt_session: 2026, dgt_session_code: '82026', entry_qualification_level: '10TH', entry_subject_rule: 'SCIENCE_MATHEMATICS', entry_qualification: '10th class examination passed', is_dst_affiliated: 0,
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
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Users & permissions', exact: true }).click();
    await page.getByRole('button', { name: 'Create Administrator' }).click();
    const form = page.getByRole('dialog', { name: 'Create Administrator account' });
    await form.locator('#member-username').fill('stepup_admin');
    await form.locator('#member-email').fill('stepup-admin@test.local');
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
    await expect(form.locator('#member-username')).toHaveValue('stepup_admin');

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
    const unit = { id: 901, unit_number: 1, trade_name: 'Electrician', dgt_trade_code: 'T901', unit_strength: 20, affiliation_order_number: null, affiliation_status: 'PENDING', status: 'ACTIVE' };
    const sent = [];
    const listRead = () => page.waitForResponse(response => /\/trade-units(\?|$)/.test(response.url()) && response.request().method() === 'GET');
    const json = (route, body) => route.fulfill({ status: 200, contentType: 'application/json', headers: { 'Access-Control-Allow-Origin': FRONTEND_URL, 'Access-Control-Allow-Credentials': 'true' }, body: JSON.stringify(body) });
    await page.route(/\/api\/institutes\/\d+\/trade-units(\/901\/[a-z-]+)?(\?|$)/, route => {
      const request = route.request();
      if (request.method() === 'OPTIONS') return route.continue();
      if (request.method() === 'POST') { sent.push([new URL(request.url()).pathname.split('/').pop(), request.postDataJSON()]); return json(route, { message: 'Done.' }); }
      return json(route, { data: request.url().includes('affiliation-history') ? [{ id: 5, from_status: 'PENDING', reason: 'Order checked', next_due_date: '2026-08-17' }] : [unit] });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/trade-units');
    // The row menu closes itself when the page settles after a dialog or a reload, so opening it is retried.
    const more = name => expect(async () => {
      const item = page.getByRole('menuitem', { name });
      if (!await item.isVisible()) await page.getByRole('button', { name: 'More actions' }).click({ timeout: 2000 });
      await item.click({ timeout: 2000 });
    }).toPass({ timeout: 20000 });

    await page.getByRole('button', { name: 'Confirm affiliation' }).click();
    const prompt = page.getByRole('dialog', { name: 'Confirm affiliation' });
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt.locator('#row-action-prompt-error')).toHaveText('Enter a value to continue.');
    await expect(prompt.locator('#row-action-reason-error')).toHaveText('Enter the reason to continue.');
    await prompt.locator('#row-action-prompt').fill(' ORDER-1 ');
    await expect(prompt.locator('#row-action-prompt-error')).toHaveCount(0);
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt.locator('#row-action-reason-error')).toHaveText('Enter the reason to continue.');
    await prompt.locator('#row-action-reason').fill('Checked');
    await Promise.all([listRead(), prompt.getByRole('button', { name: 'Continue' }).click()]);
    await expect(prompt).toBeHidden();
    await expect(page.getByText('Done.')).toBeVisible();

    await more('Deactivate');
    const confirm = page.getByRole('dialog', { name: 'Deactivate' });
    await expect(confirm).toContainText('Deactivate Unit 1 for Electrician?');
    await confirm.getByRole('button', { name: 'Go back' }).click();
    await expect(confirm).toBeHidden();
    expect(sent).toHaveLength(1);
    await more('Deactivate');
    await Promise.all([listRead(), confirm.getByRole('button', { name: 'Deactivate' }).click()]);
    await expect(confirm).toBeHidden();
    await expect.poll(() => sent).toEqual([
      ['affiliation', { affiliation_status: 'AFFILIATED', affiliation_order_number: 'ORDER-1', reason: 'Checked' }],
      ['status', { status: 'INACTIVE' }],
    ]);

    await more('Affiliation history');
    const details = page.getByRole('dialog', { name: 'Affiliation history' });
    await expect(details).toContainText('Affiliation history (1)');
    await expect(details).toContainText('Order checked');
    await expect(details).toContainText('17/08/2026');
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

// The accessibility/UX review findings UX-03..UX-15. API answers are mocked wherever the database is not the subject.
test.describe('UX review regressions', () => {
  test('Login mode switch keeps focus in the new form and announces the live heading', async ({ page }) => {
    await page.goto('/login');
    await expect(page.locator('h2#auth-title')).toHaveText('Welcome back');
    await expect(page.getByRole('heading', { level: 1 })).toBeAttached();
    await page.getByRole('button', { name: 'Forgot password?' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('h2#auth-title')).toHaveText('Reset your password');
    await expect(page.locator('#forgot-identifier')).toBeFocused();
    await page.getByRole('button', { name: 'Back to sign in' }).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('h2#auth-title')).toHaveText('Welcome back');
    await expect(page.locator('#auth-identifier')).toBeFocused();
    await expect(page.locator('#auth-title').locator('..')).toHaveAttribute('aria-live', 'polite');
  });

  test('Home cards are headings, funnel bars are named and the activity tablist is labelled', async ({ page }) => {
    await page.route(/\/api\/institutes\/\d+\/dashboard$/, route => route.fulfill({
      json: {
        admissions: {
          total_admissions: 10, pending_admissions: 2, correction_admissions: 1, approved_admissions: 5, rejected_admissions: 1,
          with_prn: 3, portal_not_tracked: 4, portal_sent_back: 1, portal_det_uploaded: 2, portal_verified: 3,
        },
        fees: { open_accounts: 1, collected_amount: '0.00', total_outstanding: '0.00', later_year_fee: '0.00' },
        exams: { pending_attempts: 0, passed_attempts: 0, total_attempts: 0 },
      },
    }));
    await loginAsPrincipal(page);
    await expect(page.getByRole('heading', { level: 2, name: 'Admission Pipeline' })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'Recent Activity' })).toBeVisible();
    await expect(page.getByRole('progressbar', { name: /^Pending Review: 2 applications \(20\.0%\)$/ })).toBeVisible();
    await expect(page.getByRole('tablist', { name: 'Recent activity' })).toBeVisible();
  });

  test('Student portal headings do not skip levels and its tablist has a page-specific name', async ({ page }) => {
    const studentPermissions = [
      'student.profile.view', 'student.admission.view', 'student.fee_account.view',
      'student.exam_results.view', 'student.certificate.view', 'student.payment_history.view',
    ];
    const institute = { id: 991, official_name: 'Test Institute', mis_code: '991', role: 'STUDENT' };
    await page.route(/\/api\/me(\?|$)/, route => route.fulfill({
      json: {
        user: { id: 7, username: 'student_ux', email: 'student-ux@test.local' },
        institutes: [institute], active_institute: institute, role: 'STUDENT',
        permissions: studentPermissions, principal_only: [], first_institute_setup_available: false,
      },
    }));
    await page.route('**/api/student/profile', route => route.fulfill({
      json: {
        data: {
          id: 7, full_name: 'Asha Student', institute_name: 'Test Institute', mis_code: '991',
          enrollment_status: 'ACTIVE', batch_code: 'UX-B1', trade_name: 'Fitter',
        },
      },
    }));
    await page.route('**/api/student/admission', route => route.fulfill({ json: { data: { admission_status: 'APPROVED', portal_status: 'NOT_TRACKED' } } }));
    await page.route('**/api/student/fee-account', route => route.fulfill({ json: { data: [] } }));
    await page.route('**/api/student/exam-results', route => route.fulfill({ json: { data: [] } }));
    await page.route('**/api/student/certificates', route => route.fulfill({ json: { data: [] } }));
    await page.route('**/api/student/payment-history', route => route.fulfill({ json: { data: [] } }));
    await loginAsPrincipal(page);
    await page.goto('/app/student-portal');
    await expect(page.getByRole('heading', { level: 1, name: 'My Dashboard' })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'Asha Student' })).toBeVisible();
    await expect(page.getByRole('heading', { level: 2, name: 'Recent Activity' })).toBeVisible();
    await expect(page.getByRole('tablist', { name: 'Student portal sections' })).toBeVisible();
    await expect(page.locator('h5')).toHaveCount(0);
    const levels = await page.locator('h1, h2, h3, h4, h5, h6').evaluateAll(elements => elements.map(element => Number(element.tagName[1])));
    for (let index = 1; index < levels.length; index++) expect(levels[index] - levels[index - 1]).toBeLessThanOrEqual(1);
  });

  test('The not-found page offers one interactive element, not a button inside a link', async ({ page }) => {
    await page.goto('/this-page-does-not-exist');
    await expect(page.getByRole('heading', { level: 1, name: 'Page not found' })).toBeVisible();
    const link = page.getByRole('link', { name: 'Return to workspace' });
    await expect(link).toBeVisible();
    await expect(link.locator('button')).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Return to workspace' })).toHaveCount(0);
  });

  test('At 320px the sticky header height is published as scroll padding and the mobile drawer exposes its state', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.route(/\/api\/me(\?|$)/, async route => {
      const response = await route.fetch();
      const body = await response.json();
      body.institutes = [...body.institutes, { id: 992001, official_name: 'Second Institute With A Long Name', mis_code: '992001', role: body.role }];
      return route.fulfill({ json: body });
    });
    await page.setViewportSize({ width: 320, height: 800 });
    await page.reload();
    await expect(page.locator('.institute-picker')).toBeVisible();
    await expect.poll(async () => page.evaluate(() => {
      const header = document.querySelector('header').getBoundingClientRect().height;
      return parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop) >= Math.floor(header);
    })).toBe(true);
    const metrics = await page.evaluate(() => ({
      header: document.querySelector('header').getBoundingClientRect().height,
      variable: document.documentElement.style.getPropertyValue('--app-header-height'),
      padding: parseFloat(getComputedStyle(document.documentElement).scrollPaddingTop),
    }));
    expect(metrics.variable).toBe(`${Math.ceil(metrics.header)}px`);
    expect(metrics.padding).toBeGreaterThanOrEqual(metrics.header - 0.5);
    const position = await page.evaluate(() => {
      const header = document.querySelector('header');
      const target = document.querySelector('#main-content h1');
      target.scrollIntoView({ block: 'start' });
      return { top: target.getBoundingClientRect().top, bottom: header.getBoundingClientRect().bottom };
    });
    expect(position.top).toBeGreaterThanOrEqual(position.bottom - 1);
    const toggle = page.getByRole('button', { name: 'Toggle menu' });
    await expect(toggle).toHaveAttribute('aria-controls', 'mobile-nav-drawer');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#mobile-nav-drawer')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  });

  test('An institute switch failure is announced and a role without access lands on the denied notice', async ({ page }) => {
    const restricted = { id: 993001, official_name: 'Restricted Institute', mis_code: '993001', role: 'PRINCIPAL' };
    const limited = { id: 993002, official_name: 'Limited Institute', mis_code: '993002', role: 'ADMINISTRATOR' };
    let base = null;
    await page.route(/\/api\/me(\?|$)/, async route => {
      const chosen = new URL(route.request().url()).searchParams.get('institute_id');
      if (chosen === String(restricted.id)) return route.fulfill({ status: 403, json: { error: { message: 'Institute access denied.' } } });
      if (chosen === String(limited.id)) {
        return route.fulfill({
          json: {
            ...base, role: 'ADMINISTRATOR', permissions: ['institute.view'], active_institute: limited,
            institutes: [...base.institutes, restricted, limited],
          },
        });
      }
      const response = await route.fetch();
      const body = await response.json();
      base = body;
      return route.fulfill({ json: { ...body, institutes: [...body.institutes, restricted, limited] } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/admissions?tab=application');
    await expect(page.locator('.institute-picker')).toBeVisible();
    await page.locator('.institute-picker').getByRole('combobox').click();
    await page.getByRole('option', { name: 'Restricted Institute' }).click();
    const alert = page.locator('#institute-switch-error');
    await expect(alert).toBeVisible();
    await expect(alert).toContainText('could not be switched');
    await expect(alert).toBeFocused();
    await page.locator('.institute-picker').getByRole('combobox').click();
    await page.getByRole('option', { name: 'Limited Institute' }).click();
    await page.waitForURL('**/app?denied=1');
    await expect(page.getByText('You do not have permission for that page.')).toBeVisible();
    consoleErrors = consoleErrors.filter(e => !e.includes('403 (Forbidden)'));
  });

  test('A refused row action keeps its dialog and answer, and a failed detail load can be retried', async ({ page }) => {
    const unit = { id: 901, unit_number: 1, trade_name: 'Electrician', dgt_trade_code: 'T901', unit_strength: 20, affiliation_order_number: null, affiliation_status: 'PENDING', status: 'ACTIVE' };
    const posts = [];
    let affiliationAttempts = 0;
    let statusAttempts = 0;
    let historyAttempts = 0;
    await page.route(/\/api\/institutes\/\d+\/trade-units(\/901\/[a-z-]+)?(\?|$)/, route => {
      const request = route.request();
      const url = new URL(request.url());
      if (request.method() === 'POST') {
        const action = url.pathname.split('/').pop();
        posts.push([action, request.postDataJSON()]);
        if (action === 'affiliation') {
          affiliationAttempts += 1;
          if (affiliationAttempts === 1) return route.fulfill({ status: 422, json: { error: { message: 'The order was refused.' } } });
        }
        if (action === 'status') {
          statusAttempts += 1;
          if (statusAttempts === 1) return route.fulfill({ status: 500, json: { error: { message: 'The server failed.' } } });
        }
        return route.fulfill({ json: { message: 'Done.' } });
      }
      if (url.pathname.includes('affiliation-history')) {
        historyAttempts += 1;
        if (historyAttempts === 1) return route.fulfill({ status: 500, json: { error: { message: 'History could not be loaded.' } } });
        return route.fulfill({ json: { data: [{ id: 5, from_status: 'PENDING', reason: 'Order checked', next_due_date: '2026-08-17' }] } });
      }
      return route.fulfill({ json: { data: [unit] } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/trade-units');
    const more = name => expect(async () => {
      const item = page.getByRole('menuitem', { name });
      if (!await item.isVisible()) await page.getByRole('button', { name: 'More actions' }).click({ timeout: 2000 });
      await item.click({ timeout: 2000 });
    }).toPass({ timeout: 20000 });

    const moreButton = page.getByRole('button', { name: 'More actions' });
    await expect(moreButton).toHaveAttribute('aria-controls', 'row-actions-menu');
    await expect(moreButton).toHaveAttribute('aria-expanded', 'false');
    await moreButton.click();
    await expect(moreButton).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#row-actions-menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(moreButton).toHaveAttribute('aria-expanded', 'false');

    await page.getByRole('button', { name: 'Confirm affiliation' }).click();
    const prompt = page.getByRole('dialog', { name: 'Confirm affiliation' });
    await prompt.locator('#row-action-prompt').fill(' ORDER-1 ');
    await prompt.locator('#row-action-reason').fill('Checked');
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt).toBeVisible();
    await expect(prompt.getByRole('alert')).toContainText('The order was refused.');
    await expect(prompt.locator('#row-action-prompt')).toHaveValue(' ORDER-1 ');
    await expect(prompt.locator('#row-action-reason')).toHaveValue('Checked');
    await prompt.getByRole('button', { name: 'Continue' }).click();
    await expect(prompt).toBeHidden();
    await expect(page.getByText('Done.', { exact: true })).toBeVisible();
    expect(posts).toHaveLength(2);
    expect(posts[0][1]).toEqual(posts[1][1]);

    await more('Deactivate');
    const confirm = page.getByRole('dialog', { name: 'Deactivate' });
    await confirm.getByRole('button', { name: 'Deactivate' }).click();
    await expect(confirm).toBeVisible();
    await expect(confirm.getByRole('alert')).toContainText('The server failed.');
    await confirm.getByRole('button', { name: 'Deactivate' }).click();
    await expect(confirm).toBeHidden();

    await more('Affiliation history');
    const details = page.getByRole('dialog', { name: 'Affiliation history' });
    await expect(details).toBeVisible();
    await expect(details.getByRole('alert')).toContainText('History could not be loaded.');
    await details.getByRole('button', { name: 'Retry' }).click();
    await expect(details).toContainText('Order checked');
    apiErrors = [];
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
  });

  test('A refused bulk payment keeps the review dialog open with the rows and the error inside it', async ({ page }) => {
    const account = { id: 9001, full_name: 'Batch Trainee', application_number: 'APP-9001', batch_code: 'B-01', balance: '100.00', next_due_date: '2027-01-01', account_status: 'OPEN' };
    await page.route(/\/api\/institutes\/\d+\/fee-accounts\?/, route => route.fulfill({ json: { data: [account] } }));
    await page.route(/\/api\/institutes\/\d+\/bulk\/payments$/, route => route.fulfill({ status: 422, json: { error: { message: 'The batch payment was refused.' } } }));
    await loginAsPrincipal(page);
    await page.goto('/app/bulk-operations?tab=payments');
    await page.locator('[id^="bulk-trainee-"]').first().click();
    await page.getByRole('option', { name: /Batch Trainee/ }).click();
    const amount = page.locator('input[id^="bulk-amount-"]').first();
    await amount.fill('50');
    await amount.press('Tab');
    await page.getByRole('button', { name: 'Check and continue' }).click();
    const review = page.getByRole('dialog', { name: 'Check 1 payment' });
    await expect(review).toBeVisible();
    await expect(review).toContainText('Batch Trainee');
    await review.getByRole('button', { name: 'Post 1 payment' }).click();
    await expect(review).toBeVisible();
    await expect(review.getByRole('alert')).toContainText('The batch payment was refused.');
    await expect(review).toContainText('Batch Trainee');
    await review.getByRole('button', { name: 'Back' }).click();
    await expect(review).toBeHidden();
    await expect(amount).not.toHaveValue('');
    apiErrors = [];
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
  });

  test('Bulk fee row errors are linked to their fields and the error summary takes focus', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.goto('/app/bulk-operations?tab=payments');
    await page.getByRole('button', { name: 'Check and continue' }).click();
    const summary = page.locator('#bulk-rows-error');
    await expect(summary).toBeVisible();
    await expect(summary).toBeFocused();
    const trainee = page.locator('[id^="bulk-trainee-"]').first();
    await expect(trainee).toHaveAttribute('aria-invalid', 'true');
    await expect(trainee).toHaveAccessibleDescription('Choose the trainee.');
    const amount = page.locator('input[id^="bulk-amount-"]').first();
    await expect(amount).toHaveAttribute('aria-invalid', 'true');
    await expect(amount).toHaveAccessibleDescription('Enter the amount.');
  });

  test('A RecordFormDialog number field is described by its error and the error summary takes focus', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.getByRole('link', { name: 'Fees', exact: true }).click();
    await page.locator('button.section-button', { hasText: 'Concessions' }).click();
    await page.getByRole('button', { name: 'New concession' }).first().click();
    const dialog = page.getByRole('dialog', { name: 'New concession' });
    await dialog.getByRole('button', { name: 'Save record' }).click();
    await expect(dialog.locator('.error-notice').first()).toContainText('fields to fix');
    await expect(dialog.locator('.error-notice').first()).toBeFocused();
    const percent = dialog.locator('#concessions-percent');
    await expect(percent).toHaveAttribute('aria-describedby', 'concessions-percent-error');
    await expect(percent).toHaveAttribute('aria-invalid', 'true');
    await expect(dialog.locator('#concessions-percent-error')).toHaveText('This field is required');
  });

  test('The Correct result trigger is busy while its details load and ignores repeat clicks', async ({ page }) => {
    const row = {
      id: 7001, enrollment_id: 8001, subject_result_id: 9001, application_number: 'UX-APP-7', full_name: 'Exam Trainee',
      course_year: 1, attempt_number: 1, attempt_type: 'REGULAR', subject_name: 'Trade Theory', subject_result: 'FAIL',
      result_status: 'FAIL', result_declared_on: '2026-01-01', enrollment_status: 'ACTIVE', certificate_issued: 0, is_latest_attempt: 1,
    };
    let detailRequests = 0;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    await page.route(/\/api\/institutes\/\d+\/exam-records\?/, route => route.fulfill({ json: { data: [row], total: 1 } }));
    await page.route(/\/api\/institutes\/\d+\/enrollments\/8001\/exams$/, async route => {
      detailRequests += 1;
      await gate;
      return route.fulfill({
        json: {
          attempts: [{ id: 7001, result_declared_on: '2026-01-01' }],
          subjects: [{ id: 9001, exam_attempt_id: 7001, subject_name: 'Trade Theory', result_status: 'FAIL', maximum_marks: 100, marks_obtained: 40 }],
          corrections: [],
        },
      });
    });
    await page.route(/\/api\/institutes\/\d+\/enrollments\/8001\/exams\/7001\/subjects\/9001\/correction$/, route => route.fulfill({
      status: 422,
      json: { error: { message: 'Marks are below the pass threshold.', details: { fields: { marks_obtained: 'Marks are below the pass threshold.' } } } },
    }));
    await loginAsPrincipal(page);
    await page.goto('/app/examinations?tab=attempts');
    const correct = page.getByRole('button', { name: 'Correct result' });
    await expect(correct).toBeVisible();
    await correct.click();
    await expect(correct).toBeDisabled();
    await expect(correct).toHaveAttribute('aria-busy', 'true');
    await expect(page.getByText('Opening result correction…')).toBeAttached();
    release();
    const dialog = page.getByRole('dialog', { name: 'Correct exam result' });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#correction-subject')).toHaveValue('Trade Theory');
    await dialog.locator('#correction-reason').fill('Recheck the marksheet');
    await dialog.getByRole('button', { name: 'Save correction' }).click();
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#exam-correction-error')).toContainText('Marks are below the pass threshold.');
    await expect(dialog.locator('#correction-marks')).toHaveAttribute('aria-describedby', 'exam-correction-error');
    await expect(dialog.locator('#correction-marks')).toHaveAttribute('aria-invalid', 'true');
    expect(detailRequests).toBe(1);
    apiErrors = [];
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
  });

  test('An invalid exam dialog error is focused and linked to the field it names', async ({ page }) => {
    await loginAsPrincipal(page);
    await page.goto('/app/examinations?tab=attempts');
    await page.getByRole('button', { name: 'Record attempt' }).click();
    const dialog = page.getByRole('dialog', { name: 'Record exam attempt' });
    await dialog.getByRole('button', { name: 'Save attempt' }).click();
    const alert = dialog.locator('#exam-dialog-error');
    await expect(alert).toHaveText('Choose an enrollment.');
    await expect(alert).toBeFocused();
    const enrollment = dialog.locator('#exam-enrollment');
    await expect(enrollment).toHaveAttribute('aria-describedby', 'exam-dialog-error');
    await expect(enrollment).toHaveAttribute('aria-invalid', 'true');
  });

  test('The Permissions row trigger is busy while its request runs and cannot be repeated', async ({ page }) => {
    const membership = { id: 4242, user_id: 55, username: 'limited_admin', email: 'limited-admin@test.local', role: 'ADMINISTRATOR', granted_at: '2026-01-01' };
    let permissionRequests = 0;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    await page.route(/\/api\/institutes\/\d+\/memberships$/, route => route.request().method() === 'GET'
      ? route.fulfill({ json: { data: [membership] } }) : route.continue());
    await page.route(/\/api\/institutes\/\d+\/memberships\/4242\/permissions$/, async route => {
      permissionRequests += 1;
      await gate;
      return route.fulfill({ json: { permissions: ['institute.view'] } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/authentication');
    const membershipRow = page.locator('tr', { hasText: 'limited_admin' });
    await expect(membershipRow).toContainText('Administrator');
    await expect(membershipRow).not.toContainText('ADMINISTRATOR');
    await expect(page.getByRole('cell', { name: 'PRINCIPAL', exact: true })).toHaveCount(0);
    const button = page.getByRole('button', { name: 'Permissions' });
    await expect(button).toBeVisible();
    await button.click();
    await expect(button).toBeDisabled();
    await expect(button).toHaveAttribute('aria-busy', 'true');
    await expect(page.getByText('Loading permissions for limited_admin…')).toBeAttached();
    release();
    await expect(page.getByRole('dialog', { name: 'Administrator permissions' })).toBeVisible();
    expect(permissionRequests).toBe(1);
  });

  test('The credential dialog keeps open and shows a clipboard failure inside it', async ({ page }) => {
    await page.route(/\/api\/institutes\/\d+\/memberships$/, route => {
      const request = route.request();
      if (request.method() !== 'POST') return route.continue();
      if (!request.headers()['x-step-up-token']) {
        return route.fulfill({ status: 403, json: { error: { code: 'STEP_UP_REQUIRED', message: 'Confirm your password.' } } });
      }
      return route.fulfill({ status: 201, json: { email_sent: false } });
    });
    await page.route('**/api/auth/step-up', route => route.fulfill({ json: { step_up_token: 'ux-step-up' } }));
    await loginAsPrincipal(page);
    await page.goto('/app/authentication');
    await page.getByRole('button', { name: 'Create Administrator' }).click();
    const form = page.getByRole('dialog', { name: 'Create Administrator account' });
    await form.locator('#member-username').fill('ux_admin_copy');
    await form.locator('#member-email').fill('ux-admin-copy@test.local');
    await form.locator('#administrator-temp-password').fill('Orchid!Lantern42');
    await form.getByRole('button', { name: 'Create Administrator' }).click();
    const stepUp = page.getByRole('dialog', { name: 'Confirm your password' });
    await expect(stepUp).toBeVisible();
    await stepUp.locator('#step-up-password').fill('not-checked-here');
    await stepUp.getByRole('button', { name: 'Confirm' }).click();
    const credentials = page.getByRole('dialog', { name: 'Sign-in details not emailed' });
    await expect(credentials).toBeVisible();
    await page.evaluate(() => {
      Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: () => Promise.reject(new Error('Clipboard unavailable')) } });
    });
    await credentials.getByRole('button', { name: 'Copy password' }).click();
    await expect(credentials).toBeVisible();
    const alert = credentials.getByRole('alert');
    await expect(alert).toContainText('Copy failed; select the password and copy it manually.');
    await expect(alert).toBeFocused();
    await expect(credentials.locator('code')).toHaveText('Orchid!Lantern42');
    consoleErrors = consoleErrors.filter(e => !e.includes('403 (Forbidden)'));
  });

  test('Create student login keeps its row trigger busy while the trainee email loads', async ({ page }) => {
    const row = {
      id: 9101, application_number: 'UX-APP-1', full_name: 'Pending Login Trainee', pending_details_count: 0, batch_code: 'UX-BATCH',
      admission_status: 'APPROVED', portal_status: 'NOT_TRACKED', admitted_on: '2026-01-01', prn: 'PRN-1',
      state_registration_number: '', email: '', has_user_login: 0, has_email: 1, login_pending: 0, enrollment_status: 'ACTIVE',
    };
    let detailRequests = 0;
    let release;
    const gate = new Promise(resolve => { release = resolve; });
    await page.route(/\/api\/institutes\/\d+\/admissions\?limit=25&offset=0/, route => route.fulfill({ json: { data: [row], total: 1 } }));
    await page.route(/\/api\/institutes\/\d+\/admissions\/9101$/, async route => {
      detailRequests += 1;
      await gate;
      return route.fulfill({ json: { data: { ...row, email: 'trainee-ux@test.local' } } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/admissions?tab=application');
    const more = page.getByRole('button', { name: 'More actions' });
    await expect(more).toBeVisible();
    // The list can settle after the row appears and close the popup menu; retry opening it until the click lands.
    await expect(async () => {
      const item = page.getByRole('menuitem', { name: 'Create student login' });
      if (!await item.isVisible()) await more.click({ timeout: 2000 });
      await item.click({ timeout: 2000 });
    }).toPass({ timeout: 20000 });
    await expect(page.locator('[data-row-actions="9101"]')).toHaveAttribute('aria-busy', 'true');
    await expect(more).toBeDisabled();
    await expect(page.getByText('Create student login is in progress…')).toBeAttached();
    release();
    const dialog = page.getByRole('dialog', { name: 'Create student login' });
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('#student-login-email')).toHaveValue('trainee-ux@test.local');
    expect(detailRequests).toBe(1);
  });

  test('A blocked fee-report pop-up is reported inline instead of with a browser alert', async ({ page }) => {
    const nativeDialogs = [];
    page.on('dialog', async dialog => { nativeDialogs.push(dialog.message()); await dialog.dismiss(); });
    await loginAsPrincipal(page);
    await page.goto('/app/fees');
    await page.evaluate(() => { window.open = () => null; });
    await page.getByRole('button', { name: 'Print fee report' }).click();
    await expect(page.getByRole('alert').filter({ hasText: 'Allow pop-ups for this site to print the report.' })).toBeVisible();
    expect(nativeDialogs).toHaveLength(0);
  });

  test('Cancelling a bulk operation uses a branded dialog and Go back sends nothing', async ({ page }) => {
    const operation = {
      id: 501, operation_type: 'PAYMENT_POSTING', status: 'PENDING', total_records: 2, processed_records: 0,
      successful_records: 0, failed_records: 0, created_at: '2026-12-20 10:00:00',
    };
    const cancelled = [];
    const nativeDialogs = [];
    page.on('dialog', async dialog => { nativeDialogs.push(dialog.message()); await dialog.dismiss(); });
    await page.route(/\/api\/institutes\/\d+\/bulk\/operations\?/, route => route.fulfill({ json: { data: [operation] } }));
    await page.route(/\/api\/institutes\/\d+\/bulk\/operations\/501\/cancel$/, route => {
      cancelled.push(route.request().postDataJSON());
      return route.fulfill({ json: { message: 'Cancelled.' } });
    });
    await loginAsPrincipal(page);
    await page.goto('/app/bulk-operations?tab=history');
    await expect(page.getByRole('tablist', { name: 'Bulk operations sections' })).toBeVisible();
    await expect(page.locator('tr', { hasText: 'Payment posting' })).toBeVisible();
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: 'Cancel Payment posting?' });
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('None of its 2 row(s) will be processed.');
    await dialog.getByRole('button', { name: 'Go back' }).click();
    await expect(dialog).toBeHidden();
    expect(cancelled).toHaveLength(0);
    await page.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.getByRole('dialog', { name: 'Cancel Payment posting?' }).getByRole('button', { name: 'Cancel operation' }).click();
    await expect.poll(() => cancelled.length).toBe(1);
    await expect(page.getByText(/cancelled\. Nothing was posted\./)).toBeVisible();
    expect(nativeDialogs).toHaveLength(0);
  });

  test('The fee reminder Send trigger exposes its popup state', async ({ page }) => {
    const row = {
      id: 77, full_name: 'Asha Trainee', batch_code: 'UX-B1', enrollment_status: 'ACTIVE', balance: 500, total_balance: 500,
      next_due_date: '2027-01-01', last_payment_on: null, email: 'asha-ux@test.local', mobile_number: '9800000000',
      states: { EMAIL: 'READY', WHATSAPP: 'READY', SMS: 'READY' },
    };
    await page.route(/\/api\/institutes\/\d+\/fee-reminders$/, route => route.fulfill({
      json: { data: [row], channels: { EMAIL: true, WHATSAPP: false, SMS: false }, message: 'Dear {name}, please pay.' },
    }));
    await loginAsPrincipal(page);
    await page.goto('/app/fees');
    await page.getByRole('button', { name: 'Fee reminder' }).click();
    await expect(page.getByRole('dialog', { name: 'Fee reminder' })).toBeVisible();
    const send = page.getByRole('button', { name: 'Send to Asha Trainee' });
    await expect(send).toBeVisible();
    await expect(send).toHaveAttribute('aria-controls', 'fee-reminder-menu');
    await expect(send).toHaveAttribute('aria-expanded', 'false');
    await send.click();
    await expect(send).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#fee-reminder-menu')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.locator('#fee-reminder-menu')).toBeHidden();
    await expect(send).toHaveAttribute('aria-expanded', 'false');
  });

  test('The admission report tab survives deep link, reload and browser Back, and its funnel bars are named', async ({ page }) => {
    const report = {
      funnel: {
        total_applications: 10, pending: 2, correction_required: 1, approved: 5, provisional: 1, enrolled: 3,
        fee_account_opened: 2, rejected: 1, withdrawn: 0, cancelled: 0,
        portal_not_tracked: 4, portal_sent_back: 1, portal_det_uploaded: 2, portal_verified: 3,
      },
      by_batch: [], monthly: [], applications: [], pagination: { total: 0 },
    };
    await page.route(/\/api\/institutes\/\d+\/admission-report\?/, route => route.fulfill({ json: report }));
    await loginAsPrincipal(page);
    await page.goto('/app/admission-report?tab=funnel');
    await expect(page.getByRole('tablist', { name: 'Admission report sections' })).toBeVisible();
    await expect(page.getByRole('tab', { name: 'Overall Funnel' })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('progressbar', { name: /^Total Applications: 10 applications \(100%\)$/ })).toBeVisible();
    await page.getByRole('tab', { name: 'By Batch' }).click();
    await expect(page).toHaveURL(/\/app\/admission-report\?tab=batch$/);
    await expect(page.getByRole('tab', { name: 'By Batch' })).toHaveAttribute('aria-selected', 'true');
    await page.reload();
    await expect(page.getByRole('tab', { name: 'By Batch' })).toHaveAttribute('aria-selected', 'true');
    await page.getByRole('link', { name: 'Overview', exact: true }).click();
    await page.waitForURL(/\/app$/);
    await page.goBack();
    await expect(page).toHaveURL(/\/app\/admission-report\?tab=batch$/);
    await expect(page.getByRole('tab', { name: 'By Batch' })).toHaveAttribute('aria-selected', 'true');
  });

  test('Fee, academic and bulk report tabs are kept in the URL query string', async ({ page }) => {
    await page.route(/\/api\/institutes\/\d+\/fee-report$/, route => route.fulfill({
      json: { monthly_collections: [], fee_heads: [], by_batch: [], aging: {}, recent_receipts: [] },
    }));
    await page.route(/\/api\/institutes\/\d+\/academic-report$/, route => route.fulfill({ json: {} }));
    await page.route(/\/api\/institutes\/\d+\/bulk\/operations\?/, route => route.fulfill({ json: { data: [] } }));
    await page.route(/\/api\/institutes\/\d+\/batches(\?.*)?$/, route => route.fulfill({ json: { data: [] } }));
    await loginAsPrincipal(page);
    await page.goto('/app/fee-report?tab=monthly');
    await expect(page.getByRole('tab', { name: 'Monthly Trends' })).toHaveAttribute('aria-selected', 'true');
    await page.getByRole('tab', { name: 'Fee Heads' }).click();
    await expect(page).toHaveURL(/\/app\/fee-report\?tab=heads$/);
    await page.reload();
    await expect(page.getByRole('tab', { name: 'Fee Heads' })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('heading', { level: 2, name: 'Fee Head Breakdown' })).toBeVisible();
    await page.goto('/app/academic-report?tab=course-years');
    await expect(page.getByRole('tab', { name: 'Course Years' })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('heading', { level: 2, name: 'Course Year Progress' })).toBeVisible();
    await page.getByRole('tab', { name: 'Batches' }).click();
    await expect(page).toHaveURL(/\/app\/academic-report\?tab=batches$/);
    await page.reload();
    await expect(page.getByRole('tab', { name: 'Batches' })).toHaveAttribute('aria-selected', 'true');
    await page.goto('/app/bulk-operations?tab=history');
    await expect(page.getByRole('tab', { name: 'Operation History' })).toHaveAttribute('aria-selected', 'true');
    await page.getByRole('tab', { name: 'Batch Waivers' }).click();
    await expect(page).toHaveURL(/\/app\/bulk-operations\?tab=waivers$/);
    await page.reload();
    await expect(page.getByRole('tab', { name: 'Batch Waivers' })).toHaveAttribute('aria-selected', 'true');
  });

  test('An endpoint-only row action failure is shown on the page when no dialog is open', async ({ page }) => {
    const unit = { id: 901, unit_number: 1, trade_name: 'Electrician', dgt_trade_code: 'T901', unit_strength: 20, affiliation_order_number: null, affiliation_status: 'PENDING', status: 'INACTIVE' };
    await page.route(/\/api\/institutes\/\d+\/trade-units(\?|$)/, route => route.fulfill({ json: { data: [unit] } }));
    await page.route(/\/api\/institutes\/\d+\/trade-units\/901\/status$/, route => route.fulfill({
      status: 409,
      json: { error: { message: 'This unit cannot be activated until its affiliation is confirmed.' } },
    }));
    await loginAsPrincipal(page);
    await page.goto('/app/trade-units');
    await page.getByRole('button', { name: 'More actions' }).click();
    await page.getByRole('menuitem', { name: 'Activate' }).click();
    const alert = page.getByRole('alert').filter({ hasText: 'cannot be activated until its affiliation is confirmed.' });
    await expect(alert).toBeVisible();
    await expect(alert).toBeFocused();
    await expect(page.getByRole('dialog')).toBeHidden();
    consoleErrors = consoleErrors.filter(e => !/Failed to load resource/.test(e));
  });
});
