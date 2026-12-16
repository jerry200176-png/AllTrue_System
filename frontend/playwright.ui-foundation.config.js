// @ts-check
import { defineConfig, devices } from '@playwright/test';

const productionBoundary = process.env.TRUEFIT_PRODUCTION_BOUNDARY === '1';
const trueFitFixture = process.env.TRUEFIT_FIXTURE === '1' || productionBoundary;
const bundleFixtures = Boolean(process.env.CI) && !trueFitFixture;
const uiFoundationTests = '(?:ui-foundation-pages|ui-foundation-layout-guard|ui-foundation-a11y-axe|ui-foundation-role-matrix|ui-foundation-sidebar-navigation|ui-foundation-overlay-gallery|ui-foundation-course-payment-entry|learning-records-polish|learning-records-preview|teacher-daily-workflow|teacher-calendar-ux|calendar-split-slot-317|calendar-reschedule-cache-528|product-clarity-browser|admissions-workflow-clarity|admissions-clarity|bug-reports-clarity|profile-controls-clarity|attendance-clarity|students-list-clarity|subject-units-clarity|subject-settings-clarity|director-dashboard-shell-clarity|classroom-clarity|chat-shell-clarity|line-integration-clarity|branch-management-clarity|binding-health-clarity|binding-management-clarity|binding-conflict-clarity|nightly-reconcile-clarity|director-accounts-clarity|parttime-payroll-clarity|teacher-eligibility-clarity|tuition-collection-clarity|release-notes-clarity|ui-foundation-learning-plan-gantt|subject-credit-transfer|course-planning-clarity)';

/**
 * Local / CI config for UI foundation page-level evidence.
 * Serves e2e/fixtures/ui-foundation via vite.ui-foundation.config.js (not production dist).
 */
export default defineConfig({
  testDir: './e2e',
  testMatch: new RegExp(`${trueFitFixture ? '(?:truefit-fixture-print|' : ''}${uiFoundationTests}${trueFitFixture ? ')' : ''}\\.spec\\.js$`),
  grepInvert: /@visual/,
  timeout: 60_000,
  expect: { timeout: 15_000 },
  fullyParallel: true,
  retries: process.env.CI ? 1 : 0,
  workers: process.env.CI ? 4 : 1,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: `http://127.0.0.1:${productionBoundary ? 5178 : 5177}`,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
  },
  webServer: {
    command: 'npm run sync-release-notes && ' + (productionBoundary
      ? 'npx vite build --config vite.ui-foundation.config.js --mode production --outDir /tmp/truefit-fixture-prod-boundary --emptyOutDir && npx vite preview --config vite.ui-foundation.config.js --host 127.0.0.1 --port 5178 --strictPort --outDir /tmp/truefit-fixture-prod-boundary'
      : bundleFixtures
        ? 'node e2e/fixtures/ui-foundation/ci-server.mjs'
        : 'npx vite --config vite.ui-foundation.config.js'),
    gracefulShutdown: bundleFixtures ? { signal: 'SIGTERM', timeout: 5_000 } : undefined,
    url: `http://127.0.0.1:${productionBoundary ? 5178 : 5177}/pilot-mount.html`,
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
    {
      name: 'webkit-iphone-portrait',
      testMatch: /(?:attendance-clarity|bug-reports-clarity|learning-records-polish|tuition-collection-clarity|ui-foundation-learning-plan-gantt|ui-foundation-role-matrix|ui-foundation-sidebar-navigation|ui-foundation-pages)\.spec\.js$/,
      grep: /teacher quick attendance can recover|installed App home-screen attachment flow|parent portal: portrait navigation|installed App bottom navigation survives icon font failure|course settings on iPhone|course dates on iPhone|billing renewal on iPhone|student lesson actions on iPhone|billing correction on iPhone|assessment drafts scroll and only clear the confirmed draft|teacher reviews one unit from the plan at large @375|first campus template from the plan at large @375/,
      use: { browserName: 'webkit', isMobile: true, hasTouch: true, deviceScaleFactor: 3 },
    },
  ],
});
