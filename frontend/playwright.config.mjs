import { defineConfig } from '@playwright/test';

// Use PLAYWRIGHT_CHROMIUM_PATH only when a custom Chromium install is needed.
// Otherwise leave it unset so Playwright uses its own installed browser.
const executablePath = process.env.PLAYWRIGHT_CHROMIUM_PATH || undefined;

export default defineConfig({
  testDir: './tests',
  testMatch: ['**/*.spec.mjs', '**/*.test.mjs', '**/*.test.js'],
  timeout: 60000,
  expect: { timeout: 10000 },
  fullyParallel: true,
  retries: 0,
  reporter: 'line',
  use: {
    baseURL: process.env.FRONTEND_URL || 'http://127.0.0.1:5173',
    trace: 'on-first-retry',
    launchOptions: executablePath ? { executablePath } : {},
  },
});
