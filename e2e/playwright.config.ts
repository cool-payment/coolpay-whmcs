import { defineConfig, devices } from '@playwright/test';

/**
 * Live end-to-end test of the module in the WHMCS test harness (NOT WHMCS; see README, "Pengujian"), against a
 * CoolPay dev or sandbox stack. The harness must already run at HARNESS_URL (default http://localhost:8086).
 */
export default defineConfig({
  testDir: './tests',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 240_000,
  expect: { timeout: 30_000 },
  reporter: [['list']],
  outputDir: 'test-results/output',
  use: {
    ...devices['Desktop Chrome'],
    baseURL: process.env.HARNESS_URL ?? 'http://localhost:8086',
    viewport: { width: 1280, height: 800 },
    locale: 'id-ID',
    timezoneId: 'Asia/Jakarta',
    headless: true,
    actionTimeout: 30_000,
    navigationTimeout: 60_000,
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
