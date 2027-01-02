// @ts-check
// ABOUTME: Playwright config for the full-stack browser acceptance job (#6866): browser -> real Vue app -> real Laravel -> MySQL.
// ABOUTME: Starts `php artisan serve` and Vite itself; the database must already be migrated and seeded (see e2e-fullstack/README.md).
//
// For the next reviewer:
// - The specs live in e2e-fullstack/, NOT in e2e/. playwright.config.js (the production smoke) scans e2e/ and
//   these specs write data (edit a course, remove a binding). They must never be reachable from that config.
// - Everything below is loopback only. The database values are the throwaway ones the PHPUnit job already
//   commits (backend/phpunit.xml); nothing here is a secret and nothing reads a .env file.
// - PERF_MULTI_GUARDIAN=true matches production, where unbinding goes through the guardian revoke path.
// - retries is 0 and workers is 1: each case changes the seeded data once, so a retry would start from a
//   changed database and could pass or fail for the wrong reason.
import { randomBytes } from 'node:crypto';
import { defineConfig, devices } from '@playwright/test';
import { FULLSTACK_API_ORIGIN, FULLSTACK_ORIGIN } from './e2e-fullstack/origins.js';

const backendEnv = {
  APP_ENV: 'testing',
  APP_DEBUG: 'false',
  // Laravel needs some key to boot. A fresh random one per run; nothing in the seed is encrypted with it.
  APP_KEY: process.env.APP_KEY || `base64:${randomBytes(32).toString('base64')}`,
  DB_CONNECTION: 'mysql',
  DB_HOST: '127.0.0.1',
  DB_PORT: process.env.DB_PORT || '3306',
  DB_DATABASE: 'AllTrue_e2e',
  DB_USERNAME: process.env.DB_USERNAME || 'admin',
  DB_PASSWORD: process.env.DB_PASSWORD || 'ci-ephemeral',
  PERF_MULTI_GUARDIAN: 'true',
};

export default defineConfig({
  testDir: './e2e-fullstack',
  testMatch: /\.fullstack\.js$/,
  timeout: 90_000,
  expect: { timeout: 20_000 },
  fullyParallel: false,
  workers: 1,
  retries: 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never', outputFolder: 'playwright-report/fullstack' }]] : 'list',
  outputDir: 'test-results/fullstack',
  use: {
    baseURL: FULLSTACK_ORIGIN,
    locale: 'zh-TW',
    timezoneId: 'Asia/Taipei',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    // Any host other than this machine fails to resolve, so a stray external call cannot succeed quietly.
    launchOptions: { args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost'] },
  },
  webServer: [
    {
      command: 'php artisan serve --host=127.0.0.1 --port=8000',
      cwd: '../backend',
      url: `${FULLSTACK_API_ORIGIN}/api/v1/health`,
      env: backendEnv,
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: 'node node_modules/vite/bin/vite.js --config vite.fullstack-acceptance.config.js',
      url: FULLSTACK_ORIGIN,
      // Production builds with the course manager and its month calendar on; without them the course screen used
      // below is a different one (the calendar tab only says it is not enabled).
      env: { VITE_SENTRY_DSN: '', VITE_COURSE_MANAGER_V1: 'true', VITE_COURSE_SESSION_CALENDAR_V1: 'true' },
      reuseExistingServer: false,
      timeout: 120_000,
    },
  ],
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
