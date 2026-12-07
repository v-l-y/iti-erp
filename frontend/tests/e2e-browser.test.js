const { test, expect } = require('@playwright/test');

const BASE_URL = 'http://127.0.0.1:5173';
const API_BASE = 'http://127.0.0.1:8080';

test.describe('ITI ERP - Complete Browser E2E Tests', () => {
  
  test.beforeEach(async ({ page }) => {
    // Set viewport to 1366x768
    await page.setViewportSize({ width: 1366, height: 768 });
  });

  test('1. Login as Principal', async ({ page }) => {
    await page.goto(`${BASE_URL}/login`);
    
    // Wait for login form
    await expect(page.locator('input[name="username"], input[type="text"]')).toBeVisible({ timeout: 10000 });
    
    // Fill login form
    await page.fill('input[name="username"], input[type="text"]', 'principal_test');
    await page.fill('input[name="password"], input[type="password"]', 'password123');
    
    // Submit
    await page.click('button[type="submit"], button:has-text("Login")');
    
    // Wait for redirect to /app
    await page.waitForURL('**/app/**', { timeout: 10000 });
    
    // Verify we're in the app
    await expect(page).toHaveURL(/\/app/);
  });

  test('2. Dashboard loads correctly', async ({ page }) => {
    await page.goto(`${BASE_URL}/app`);
    
    // Wait for dashboard
    await expect(page.locator('text=Dashboard, text=Overview, h1')).toBeVisible({ timeout: 10000 });
    
    // Check for no console errors
    const errors = [];
    page.on('console', msg => {
      if (msg.type() === 'error') errors.push(msg.text());
    });
    
    await page.waitForTimeout(2000);
    expect(errors.length).toBe(0);
  });

  test('3. Institute Settings accessible', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/institute`);
    
    await expect(page.locator('text=Institute, text=Profile, h1')).toBeVisible({ timeout: 10000 });
    
    // Check form fields
    await expect(page.locator('input[name="official_name"], input[placeholder*="name" i]')).toBeVisible();
  });

  test('4. Trade Units management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/trade-units`);
    
    await expect(page.locator('text=Trade Unit, text=Unit, h1')).toBeVisible({ timeout: 10000 });
    
    // Should see existing trade units
    await expect(page.locator('text=Electrician, text=Fitter')).toBeVisible({ timeout: 5000 });
  });

  test('5. ITSU management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/itsu`);
    
    await expect(page.locator('text=ITSU, h1')).toBeVisible({ timeout: 10000 });
  });

  test('6. Batch management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/batches`);
    
    await expect(page.locator('text=Batch, h1')).toBeVisible({ timeout: 10000 });
    
    // Should see batches for multiple years
    await expect(page.locator('text=2023, text=2024, text=2025, text=2026')).toBeVisible({ timeout: 5000 });
  });

  test('7. Admissions management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/admissions`);
    
    await expect(page.locator('text=Admission, h1')).toBeVisible({ timeout: 10000 });
    
    // Should see admission records
    await page.waitForTimeout(2000);
  });

  test('8. Examination management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/examinations`);
    
    await expect(page.locator('text=Examination, text=Exam, h1')).toBeVisible({ timeout: 10000 });
  });

  test('9. Fee Management', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/fees`);
    
    await expect(page.locator('text=Fee, h1')).toBeVisible({ timeout: 10000 });
  });

  test('10. Academic Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/academic-report`);
    
    await expect(page.locator('text=Academic, text=Report, h1')).toBeVisible({ timeout: 10000 });
  });

  test('11. Admission Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/admission-report`);
    
    await expect(page.locator('text=Admission, text=Report, h1')).toBeVisible({ timeout: 10000 });
  });

  test('12. Fee Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/fee-report`);
    
    await expect(page.locator('text=Fee, text=Report, h1')).toBeVisible({ timeout: 10000 });
  });

  test('13. Audit Report', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/audit-report`);
    
    await expect(page.locator('text=Audit, text=Report, h1')).toBeVisible({ timeout: 10000 });
  });

  test('14. Bulk Operations', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/bulk-operations`);
    
    await expect(page.locator('text=Bulk, text=Operation, h1')).toBeVisible({ timeout: 10000 });
  });

  test('15. Student Portal (if accessible)', async ({ page }) => {
    await page.goto(`${BASE_URL}/app/student-portal`);
    
    // Should either show student portal or redirect to login
    await page.waitForTimeout(2000);
  });

  test('16. Navigation sidebar works', async ({ page }) => {
    await page.goto(`${BASE_URL}/app`);
    
    // Check sidebar navigation items
    const navItems = [
      'Dashboard',
      'Institute',
      'Trade Unit',
      'ITSU',
      'Batch',
      'Admission',
      'Examination',
      'Fee',
      'Report'
    ];
    
    for (const item of navItems) {
      const locator = page.locator(`text=${item}`).first();
      await expect(locator).toBeVisible({ timeout: 5000 });
    }
  });

  test('17. No console errors on main pages', async ({ page }) => {
    const consoleErrors = [];
    page.on('console', msg => {
      if (msg.type() === 'error') {
        consoleErrors.push(msg.text());
      }
    });
    
    const pagesToTest = [
      '/app',
      '/app/institute',
      '/app/trade-units',
      '/app/itsu',
      '/app/batches',
      '/app/admissions',
      '/app/examinations',
      '/app/fees',
      '/app/academic-report',
      '/app/admission-report',
      '/app/fee-report',
      '/app/audit-report'
    ];
    
    for (const path of pagesToTest) {
      consoleErrors.length = 0;
      await page.goto(`${BASE_URL}${path}`);
      await page.waitForTimeout(1500);
      
      // Filter out known harmless errors
      const realErrors = consoleErrors.filter(e => 
        !e.includes('favicon') && 
        !e.includes('manifest') &&
        !e.includes('DevTools')
      );
      
      expect(realErrors.length).toBe(0);
    }
  });

  test('18. API health check', async ({ page }) => {
    const response = await page.request.get(`${API_BASE}/api/health`);
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.status).toBe('ok');
  });

  test('19. API me endpoint after login', async ({ page }) => {
    // First login
    await page.goto(`${BASE_URL}/login`);
    await page.fill('input[name="username"], input[type="text"]', 'principal_test');
    await page.fill('input[name="password"], input[type="password"]', 'password123');
    await page.click('button[type="submit"], button:has-text("Login")');
    await page.waitForURL('**/app/**');
    
    // Now call /api/me
    const response = await page.request.get(`${API_BASE}/api/me`);
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.user).toBeDefined();
    expect(data.permissions).toBeDefined();
  });

  test('20. Responsive layout at 1920x1080', async ({ page }) => {
    await page.setViewportSize({ width: 1920, height: 1080 });
    await page.goto(`${BASE_URL}/app`);
    
    await expect(page.locator('text=Dashboard, text=Overview, h1')).toBeVisible({ timeout: 10000 });
    
    // Check no horizontal scrolling
    const bodyWidth = await page.evaluate(() => document.body.scrollWidth);
    expect(bodyWidth).toBeLessThanOrEqual(1920);
  });
});

test.describe('API Tests', () => {
  test('Health endpoint', async ({ request }) => {
    const response = await request.get(`${API_BASE}/api/health`);
    expect(response.status()).toBe(200);
  });

  test('Login API', async ({ request }) => {
    const response = await request.post(`${API_BASE}/api/auth/login`, {
      data: {
        username: 'principal_test',
        password: 'password123'
      }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.session_id).toBeDefined();
  });

  test('Get institute profile', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.mis_code).toBe('TEST001');
  });

  test('Get academic sessions', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/academic-sessions`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(4);
  });

  test('Get batches', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/batches`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(70);
  });

  test('Get admissions', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/admissions`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(1000);
  });

  test('Get enrollments', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/enrollments`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(800);
  });

  test('Get fee accounts', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/fee-accounts`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(800);
  });

  test('Get exam records', async ({ request }) => {
    const loginResponse = await request.post(`${API_BASE}/api/auth/login`, {
      data: { username: 'principal_test', password: 'password123' }
    });
    const cookies = loginResponse.headers()['set-cookie'];
    
    const response = await request.get(`${API_BASE}/api/institutes/1/exam-records`, {
      headers: { Cookie: cookies }
    });
    expect(response.status()).toBe(200);
    const data = await response.json();
    expect(data.data.length).toBeGreaterThanOrEqual(1400);
  });
});