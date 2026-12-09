import { test, expect } from '@playwright/test';

const BASE_URL = process.env.FRONTEND_URL || 'http://127.0.0.1:5173';
const API_BASE = process.env.API_BASE || 'http://127.0.0.1:8080';
const PRINCIPAL_EMAIL = process.env.TEST_PRINCIPAL_EMAIL;
const PRINCIPAL_PASSWORD = process.env.TEST_PRINCIPAL_PASSWORD;

if (!PRINCIPAL_EMAIL || !PRINCIPAL_PASSWORD) {
  throw new Error('Set TEST_PRINCIPAL_EMAIL and TEST_PRINCIPAL_PASSWORD before running this suite.');
}

let authCookies = [];
let consoleErrors = [];

// Expected noise from the browser (401/403/429 are exercised elsewhere, favicon is not an app asset).
const IGNORED_CONSOLE = [
  'favicon',
  'manifest',
  'DevTools',
  'Failed to load resource: the server responded with a status of 401',
  'Failed to load resource: the server responded with a status of 403',
  'Failed to load resource: the server responded with a status of 429',
];

function realConsoleErrors() {
  return consoleErrors.filter(text => !IGNORED_CONSOLE.some(fragment => text.includes(fragment)));
}

async function loginAsPrincipal(page) {
  await page.goto(`${BASE_URL}/login`);
  await expect(page.locator('h2#auth-title')).toContainText('Welcome back');
  await page.fill('input[id="auth-identifier"]', PRINCIPAL_EMAIL);
  await page.fill('input[id="auth-password"]', PRINCIPAL_PASSWORD);
  await page.click('button[type="submit"]');
  await page.waitForURL(/\/app(\/|$)/, { timeout: 15000 });
  await expect(page.locator('.brand-name')).toContainText('ITI ERP');
}

async function apiLogin(request) {
  const response = await request.post('/api/auth/login', {
    headers: { Origin: BASE_URL },
    data: { identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD },
  });
  expect(response.status(), `login failed: ${await response.text()}`).toBe(200);
  return response;
}

test.beforeAll(async ({ playwright }) => {
  const api = await playwright.request.newContext({
    baseURL: API_BASE,
    extraHTTPHeaders: { Origin: BASE_URL },
  });
  try {
    const response = await apiLogin(api);
    expect(response.status()).toBe(200);
    const state = await api.storageState();
    authCookies = state.cookies;
  } finally {
    await api.dispose();
  }
});

test.describe('ITI ERP - Browser Workflow', () => {
  test.beforeEach(async ({ context, page }) => {
    await context.addCookies(authCookies);
    consoleErrors = [];
    page.on('console', msg => {
      if (msg.type() === 'error') consoleErrors.push(msg.text());
    });
    await page.setViewportSize({ width: 1366, height: 768 });
  });

  test('1. Login as Principal', async ({ browser }) => {
    // Login must be exercised without a pre-seeded session.
    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      await loginAsPrincipal(page);
      await expect(page).toHaveURL(/\/app(\/|$)/);
    } finally {
      await context.close();
    }
  });

  test('2. Dashboard loads correctly', async ({ page }) => {
    await page.goto(`${BASE_URL}/app`);
    await expect(page.locator('h1').first()).toContainText('Dashboard', { timeout: 10000 });
    await page.waitForLoadState('networkidle');
    expect(realConsoleErrors()).toEqual([]);
  });

  test('3. Institute Settings accessible', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/institute`);
    await expect(page.locator('h1').first()).toContainText('Institute profile', { timeout: 10000 });
    await expect(page.locator('.erp-list-toolbar h2')).toContainText('Test ITI', { timeout: 10000 });
    await expect(page.getByText('Official institute name', { exact: true })).toBeVisible();
  });

  test('4. Trade Units management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/trade-units`);
    await expect(page.locator('h1').first()).toContainText('Trade unit', { timeout: 10000 });
    await expect(page.getByText('Electrician', { exact: true }).first()).toBeVisible({ timeout: 10000 });
  });

  test('5. ITSU management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/itsu`);
    await expect(page.locator('h1').first()).toContainText('ITSU', { timeout: 10000 });
    await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });
  });

  test('6. Batch management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/batches?tab=batches`);
    await expect(page.locator('h1').first()).toContainText('Batch', { timeout: 10000 });
    await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });
    // The seeded four-year calendar contains batches for 2023-2026.
    await expect(page.getByText(/\d{4}-U\d+-S\d+-\d{4}/).first()).toBeVisible({ timeout: 10000 });
  });

  test('7. Admissions management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/admissions`);
    await expect(page.locator('h1').first()).toContainText('Admission', { timeout: 10000 });
    await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });
  });

  test('8. Examination management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/examinations`);
    await expect(page.locator('h1').first()).toContainText('Exam', { timeout: 10000 });
    await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });
  });

  test('9. Fee Management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/fees`);
    await expect(page.locator('h1').first()).toContainText('Fee management', { timeout: 10000 });
    await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 });
  });

  test('10. Academic Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/academic-report`);
    await expect(page.locator('h1').first()).toContainText('Academic Progress Report', { timeout: 10000 });
  });

  test('11. Admission Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/admission-report`);
    await expect(page.locator('h1').first()).toContainText('Admission Pipeline Report', { timeout: 10000 });
  });

  test('12. Fee Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/fee-report`);
    await expect(page.locator('h1').first()).toContainText('Fee Collection Report', { timeout: 10000 });
  });

  test('13. Audit Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/audit-report`);
    await expect(page.locator('h1').first()).toContainText('Audit & Compliance Report', { timeout: 10000 });
  });

  test('14. Bulk Operations', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/bulk-operations`);
    await expect(page.locator('h1').first()).toContainText('Bulk Operations', { timeout: 10000 });
  });

  test('15. Student Portal route is protected', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/student-portal`);
    // Staff do not hold student.* permissions; the guard must not render a broken page.
    await page.waitForLoadState('networkidle');
    await expect(page.locator('h1').first()).toBeVisible({ timeout: 10000 });
  });

  test('16. Navigation sidebar works', async ({ page }) => {
    await page.goto(`${BASE_URL}/app`);
    const navItems = [
      'Overview',
      'Institute',
      'Trade Unit',
      'ITSU',
      'Academic Intake',
      'Batch',
      'Admission',
      'Enrollment',
      'Fees',
      'Fee Report',
      'Academic Report',
      'Admission Report',
      'Audit Report',
      'Bulk Operations',
      'Exam',
      'Certificate',
    ];
    for (const item of navItems) {
      await expect(page.getByRole('link', { name: item, exact: true }).first()).toBeVisible({ timeout: 5000 });
    }
  });

  test('17. No console errors on main pages', async ({ page }) => {
    const pagesToTest = [
      '/app',
      '/app/institute',
      '/app/trade-units',
      '/app/itsu',
      '/app/batches?tab=batches',
      '/app/admissions',
      '/app/examinations',
      '/app/fees',
      '/app/academic-report',
      '/app/admission-report',
      '/app/fee-report',
      '/app/audit-report',
      '/app/bulk-operations',
    ];
    for (const path of pagesToTest) {
      consoleErrors = [];
      await page.goto(`${BASE_URL}${path}`);
      await page.waitForLoadState('networkidle').catch(() => {});
      expect(realConsoleErrors(), `console errors on ${path}`).toEqual([]);
    }
  });

  test('18. API health check', async ({ page }) => {
    const response = await page.request.get(`${API_BASE}/api/health`);
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.status).toBe('ok');
  });

  test('19. API me endpoint after login', async ({ page }) => {
    const response = await page.request.get(`${API_BASE}/api/me`);
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.user).toBeDefined();
    expect(Array.isArray(data.permissions)).toBe(true);
  });

  test('20. Responsive layout at 1920x1080', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto(`${BASE_URL}/app`);
    await expect(page.locator('h1').first()).toContainText('Dashboard', { timeout: 10000 });
    const bodyWidth = await page.evaluate(() => document.body.scrollWidth);
    expect(bodyWidth).toBeLessThanOrEqual(1920);
  });
});

test.describe('ITI ERP - API Surface', () => {
  test('Health endpoint', async ({ request }) => {
    const response = await request.get(`${API_BASE}/api/health`);
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('ok');
  });

  test('Login API', async ({ request }) => {
    const response = await request.post(`${API_BASE}/api/auth/login`, {
      headers: { Origin: BASE_URL },
      data: { identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD },
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.user).toBeDefined();
    expect(data.user.email).toBe(PRINCIPAL_EMAIL);
  });

  test('Get institute profile', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.mis_code).toBe('TEST001');
  });

  test('Get academic sessions', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/academic-sessions');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(4);
  });

  test('Get batches', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/batches');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(70);
  });

  test('Get admissions', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/admissions');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(1000);
  });

  test('Get enrollments', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/enrollments');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(800);
  });

  test('Get fee accounts', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/fee-accounts');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(800);
  });

  test('Get exam records', async ({ request }) => {
    const api = await playwrightRequest(request);
    const response = await api.get('/institutes/1/exam-records');
    expect(response.status()).toBe(200);
    expect((await response.json()).data.length).toBeGreaterThanOrEqual(1400);
  });
});

// The `request` fixture stores cookies per test, so a successful login in the same
// context is enough; the small wrapper keeps the intent explicit.
async function playwrightRequest(request) {
  const login = await request.post(`${API_BASE}/api/auth/login`, {
    headers: { Origin: BASE_URL },
    data: { identifier: PRINCIPAL_EMAIL, password: PRINCIPAL_PASSWORD },
  });
  expect(login.status()).toBe(200);
  return {
    get: (path) => request.get(`${API_BASE}/api${path}`),
  };
}
