// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const VIEWPORTS = [
  { name: '390_mobile', width: 390, height: 844 },
  { name: '768_tablet', width: 768, height: 1024 },
  { name: '1440_desktop', width: 1440, height: 900 },
];

const auditLog = [];

// Preserves a single-worker module-level auditLog so afterAll writes the complete
// artifacts/product-clarity-browser-evidence.json when suite-wide fullyParallel is on.
test.describe.configure({ mode: 'serial' });

test.afterAll(() => {
  const logPath = path.resolve(__dirname, '../../artifacts/product-clarity-browser-evidence.json');
  fs.mkdirSync(path.dirname(logPath), { recursive: true });
  fs.writeFileSync(logPath, JSON.stringify(auditLog, null, 2), 'utf8');
  console.log(`\n=== REAL BROWSER EVIDENCE AUDIT LOG (${auditLog.length} steps recorded) ===`);
  for (const entry of auditLog) {
    console.log(`[${entry.route} | ${entry.viewport}] ${entry.action} -> ${entry.actualResult} (errors: ${entry.errors.length})`);
  }
});

function setupErrorTracking(page) {
  const errors = [];
  page.on('console', (msg) => { if (msg.type() === 'error') errors.push(`Console: ${msg.text()}`); });
  page.on('pageerror', (err) => { errors.push(`Page: ${err.message}`); });
  page.on('requestfailed', (req) => { if (isFontCdn(req)) return; errors.push(`Network: ${req.method()} ${req.url()}`); });
  return errors;
}

async function installUnifiedMocks(page) {
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const p = url.pathname;

    if (p.endsWith('/action-inbox/count')) {
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({ notifications_unread: 2, cases_unresolved: 1, cases_open: 1, cases_overdue: 0, cases_due_soon: 1, cases_candidate_ready: 1, urgent_total: 1, badge_total: 3 }),
      });
    }
    if (p.endsWith('/action-inbox')) {
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({
          cases: {
            data: [{ id: 'c1', lane: 'case', title: '請假申請', student_name: '測試學生甲', summary: '英文進階班 · 臨時請假一次', reason_preview: '流感發燒在家休養', status_label: '待確認補課', status_code: 'pending_arrange', priority: 'due_soon', overdue: false, occurred_at: '2026-09-07T09:00:00+08:00', due_at: '2026-09-08T18:00:00+08:00' }],
            total: 1, current_page: 1, last_page: 1, has_more: false,
          },
          summary: { cases_unresolved: 1, cases_candidate_ready: 1 },
        }),
      });
    }
    if (p.endsWith('/notifications')) {
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({
          data: [
            { id: 801, Title: '合約堂數變動通知', Body: '學生合約已調整', Type: 'StudentClass', SourceType: 'StudentClass', Severity: 'normal', read_at: null, created_at: '2026-09-07T08:30:00+08:00' },
            { id: 802, Title: '學費繳款提醒', Body: '當月份學費待收繳', Type: 'Invoice', SourceType: 'Invoice', Severity: 'normal', read_at: null, created_at: '2026-09-07T08:00:00+08:00' },
          ],
          current_page: 1, last_page: 1, total: 2,
        }),
      });
    }
    if (p.includes('/schedule-discrepancies/summary')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ pending: 1, acknowledged: 0, resolved: 0, withdrawn: 0 }) });
    }
    if (p.includes('/schedule-discrepancies')) {
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({
          data: [{ id: 701, reporter_id: 301, reporter_name: null, branch_id: 101, branch_name: null, student_name: '測試學生甲', session_date: '2026-09-07', time_range: '14:00–16:00', corrected_time_range: '14:30–16:30', discrepancy_type: 'wrong_time', discrepancy_type_label: '上課時間有誤', status: 'pending', class_session_id: 8888, notes: '現場提早半小時上課。' }],
          meta: { current_page: 1, last_page: 1, total: 1 },
        }),
      });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('Product Clarity — Real Browser Verification', () => {
  for (const vp of VIEWPORTS) {
    test(`1. Notifications Center — ${vp.name}`, async ({ page }) => {
      const errors = setupErrorTracking(page);
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await installUnifiedMocks(page);

      await page.goto('/pilot-mount.html?page=inbox');
      await page.waitForSelector('.at-page-header');
      await page.waitForSelector('.leave-case-item');

      // Check redundant instruction removed
      const redundantSteps = await page.locator('.leave-case-step').count();
      expect(redundantSteps).toBe(0);
      auditLog.push({ route: 'inbox', viewport: vp.name, action: 'Inspect redundant instruction divs', expectedResult: '0', actualResult: `${redundantSteps} (PASS)`, errors: [...errors] });

      // Check header guidance preserved
      const headerGuidance = await page.locator('.leave-case-list__intro').textContent();
      expect(headerGuidance).toContain('先選補課時段，再核准請假');

      // Check translated SourceType labels
      await page.click('#notifications-tab-ops');
      await page.waitForSelector('.notification-item');
      expect(await page.locator('text=來源：課程合約').first().isVisible()).toBe(true);
      expect(await page.locator('text=來源：學費帳單').first().isVisible()).toBe(true);
      expect(await page.locator('text=來源：StudentClass').count()).toBe(0);
      expect(await page.locator('text=來源：Invoice').count()).toBe(0);
      auditLog.push({ route: 'inbox', viewport: vp.name, action: 'Verify SourceType translation', expectedResult: 'Chinese labels', actualResult: 'PASS', errors: [...errors] });
    });

    test(`2. Schedule Discrepancy — ${vp.name}`, async ({ page }) => {
      const errors = setupErrorTracking(page);
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await installUnifiedMocks(page);

      await page.goto('/pilot-mount.html?page=discrepancy');
      await page.waitForSelector('[data-testid="sdp-help"]');

      // Progressive disclosure of SOP card
      const sopCard = page.locator('[data-testid="sdp-help"]');
      expect(await sopCard.evaluate((el) => el.hasAttribute('open'))).toBe(false);
      await page.click('[data-testid="sdp-help"] > summary');
      expect(await sopCard.evaluate((el) => el.hasAttribute('open'))).toBe(true);
      await page.click('[data-testid="sdp-help"] > summary');
      expect(await sopCard.evaluate((el) => el.hasAttribute('open'))).toBe(false);
      auditLog.push({ route: 'discrepancy', viewport: vp.name, action: 'Toggle SOP details card', expectedResult: 'Expands/collapses', actualResult: 'PASS', errors: [...errors] });

      // Check fallbacks & terminology
      if (vp.width > 768) {
        await page.waitForSelector('.dsc-table');
        const teacherCell = await page.locator('.dsc-table tbody td').nth(1).textContent();
        const branchCell = await page.locator('.dsc-table tbody td').nth(2).textContent();
        expect(teacherCell?.trim()).toBe('未提供老師姓名');
        expect(branchCell?.trim()).toBe('未指定分校');

        await page.click('.dsc-table tbody button[aria-controls^="sdp-detail-"]');
        await page.waitForSelector('.dsc-detail-grid');
        expect(await page.locator('.dsc-detail-label:has-text("堂次編號")').isVisible()).toBe(true);
        expect(await page.locator('.dsc-detail-label:has-text("堂次 ID")').count()).toBe(0);
        auditLog.push({ route: 'discrepancy', viewport: vp.name, action: 'Inspect desktop fallback labels & domain term', expectedResult: '未提供老師姓名, 堂次編號', actualResult: 'PASS', errors: [...errors] });
      } else {
        await page.waitForSelector('.dsc-mobile');
        const cardText = await page.locator('.dsc-mcard').first().textContent();
        expect(cardText).toContain('未提供老師姓名');
        expect(cardText).toContain('未指定分校');
        auditLog.push({ route: 'discrepancy', viewport: vp.name, action: 'Inspect mobile card fallback labels', expectedResult: '未提供老師姓名, 未指定分校', actualResult: 'PASS', errors: [...errors] });
      }
    });

  }
});

const announcements = Array.from({ length: 12 }, (_, index) => ({
  id: index + 1,
  title: `合成公告第 ${index + 1} 則`,
  content: '合成資料，請核對上課時間。',
  campus_id: 1,
  campus_name: '內湖分校',
  student_id: 101,
  student_name: '歐陽子安',
  is_active: true,
}));

for (const [width, height] of [[375, 800], [390, 844], [402, 874], [1536, 784]]) {
  for (const size of ['standard', 'medium', 'large']) {
    test(`editing an announcement keeps the form and its original row reachable @${width} ${size}`, async ({ page, browserName }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(textSize => {
        localStorage.setItem('alltrue_text_size', textSize);
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      }, size);
      const writes = [];
      await page.route('**/api/v1/**', route => {
        const request = route.request();
        const endpoint = new URL(request.url()).pathname;
        if (request.method() !== 'GET') {
          writes.push(request.method());
          return route.fulfill({ status: 405, json: {} });
        }
        if (endpoint.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'director', name: '合成主任', campuses: [1] } });
        if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校' }] });
        if (endpoint.endsWith('/announcements')) return route.fulfill({ json: { data: announcements } });
        return route.fulfill({ json: { data: [] } });
      });
      const inShell = width === 390 || width === 402;
      await page.goto(inShell
        ? '/pilot-mount.html?page=app&app_page=announcements'
        : '/pilot-mount.html?page=announcements&role=director');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);

      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      const titleHeading = main.getByRole('heading', { name: '公告', exact: true });
      await expect(titleHeading).toBeVisible();
      if (inShell) expect((await titleHeading.boundingBox()).x).toBe(16);
      const rows = main.getByTestId('announcement-row');
      await expect(rows).toHaveCount(announcements.length);
      const evidenceDir = process.env.UI_FOUNDATION_SHOT_DIR;
      if (evidenceDir) await page.screenshot({ path: path.join(evidenceDir, 'announcements', `${browserName}-${width}-${size}.png`) });
      const row = rows.filter({ hasText: '合成公告第 12 則' });
      const edit = row.getByRole('button', { name: '編輯', exact: true });
      await edit.click();
      const editor = page.getByTestId('announcement-form');
      const title = editor.getByRole('textbox', { name: '標題', exact: true });
      await expect(title).toHaveValue('合成公告第 12 則');
      await expect(title).toBeFocused();
      await expect(title).toBeInViewport({ ratio: 1 });
      const student = editor.getByText('歐陽子安', { exact: true });
      await expect(student).toBeVisible();
      const lines = await student.evaluate(element => {
        const range = document.createRange();
        range.selectNodeContents(element);
        const style = getComputedStyle(element);
        const lineHeight = parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4;
        return range.getBoundingClientRect().height / lineHeight;
      });
      expect(lines).toBeLessThanOrEqual(1.6);
      const rowEdges = await rows.evaluateAll(elements => elements.map(row => row.getBoundingClientRect().left));
      expect(Math.max(...rowEdges) - Math.min(...rowEdges)).toBeLessThanOrEqual(1);
      const targets = await page.locator('[data-testid="announcement-row"] button, [data-testid="announcement-form"] button')
        .evaluateAll(buttons => buttons.map(button => button.getBoundingClientRect().toJSON()));
      expect(targets).toHaveLength(27);
      expect(targets.every(box => box.width >= 44 && box.height >= 44)).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);

      await editor.getByRole('button', { name: '取消', exact: true }).click();
      await expect(editor).toBeHidden();
      await expect(edit).toBeFocused();
      await expect(edit).toBeInViewport();
      expect(writes).toEqual([]);
    });
  }
}
