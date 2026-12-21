import { defineConfig, devices } from '@playwright/test'

/**
 * End-to-end runs in a real Chromium against the real API (owner, 2026-12-02): see e2e/README.md. The API is a stack whose database is
 * hrms_e2e; global-setup resets it with fake data before every run. HR and the CEO use a desktop screen, the site manager a phone.
 */
const PORT = Number(process.env.E2E_PORT ?? 5190)

export default defineConfig({
  testDir: './e2e',
  globalSetup: './e2e/global-setup.ts',
  // one shared database: the specs run one at a time, in file order
  workers: 1,
  fullyParallel: false,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never' }]],
  use: {
    baseURL: `http://localhost:${PORT}`,
    locale: 'ar-EG',
    timezoneId: 'Africa/Cairo',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: {
    command: `npm run dev -- --port ${PORT} --strictPort`,
    url: `http://localhost:${PORT}`,
    reuseExistingServer: !process.env.CI,
    env: { API_PROXY_TARGET: process.env.E2E_API_URL ?? 'http://localhost:8000' },
  },
})
