import { existsSync } from 'node:fs';
import { defineConfig } from '@playwright/test';

// Local Windows convenience: use a pre-installed Chromium when one is available
// or explicitly requested. In CI (Linux) this stays undefined so Playwright uses
// the browser installed by `npx playwright install chromium`.
const LOCAL_CHROMIUM = 'C:/Users/varun/AppData/Local/ms-playwright/chromium-1255/chrome-win64/chrome.exe';
const executablePath = process.env.PLAYWRIGHT_CHROMIUM_PATH
  || (existsSync(LOCAL_CHROMIUM) ? LOCAL_CHROMIUM : undefined);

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
