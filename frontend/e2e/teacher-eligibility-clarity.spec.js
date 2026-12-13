import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.TEACHER_ELIGIBILITY_SHOT_DIR
  || (process.env.UI_FOUNDATION_SHOT_DIR && path.join(process.env.UI_FOUNDATION_SHOT_DIR, 'teacher-eligibility'))
  || path.resolve(__dirname, '../../docs/design/evidence/teacher-eligibility-clarity');
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];

const response = {
  teachers: [{
    teacher_id: 701,
    teacher_name: '王老師',
    overall_status: 'qualifies',
    review_required: false,
    settlement: {
      regular_subject_count: 4,
      tutoring_trial_subject_count: 2,
      payroll_subject_count: 6,
      one_to_three_count: 3,
      subject_count_bonus: 1200,
      one_to_three_bonus: 800,
      multiplier_pct: 105,
      weighted_bonus_amount: 2100,
      total_payout: 36000,
      payout_is_draft: false,
      adjustments: [{ label: '行政加給', amount: 500 }],
      multiplier_parts: [{ key: 'base', label: '基本', pct: 100 }],
    },
    components: { weekly_16_segments: { status: 'qualifies', metrics: { total_segments: 20, meets_16_segments: true, week_count: 1, qualifying_weeks: 1, weeks: [{ metrics: { week_start: '2026-08-03', week_end: '2026-08-09', total_segments: 20, meets_16_segments: true } }] } }, subject_count_bonus: { status: 'qualifies', amount: 1200 } },
  }],
  period: { start: '2026-09-01', end: '2026-09-30' },
  policy_version: '115.07',
  branch_subject_total: 12,
  lock: { status: 'draft' },
};

async function installMock(page, loading) {
  await page.clock.setFixedTime(new Date('2026-09-15T04:00:00Z'));
  await page.addInitScript(() => { window.__teacherEligibilityRetryAllowed = false; });
  await page.route('**/api/v1/finance/teacher-eligibility**', async (route) => {
    const request = route.request();
    const url = request.url();
    if (request.method() !== 'GET') return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
    if (url.includes('/inputs')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ events: [], achievements: [], deductions: [], admin_allowances: [], cash_adjustments: [] }) });
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await loading;
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__teacherEligibilityRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: '薪資要件資料暫時無法載入' }) });
    }
    if (mode === 'empty') return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ...response, teachers: [] }) });
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(response) });
  });
}

async function expectNoOverflowAndReachableControls(page) {
  const controls = page.locator('button:visible, select:visible, input:visible, textarea:visible');
  await expect(controls.first()).toBeVisible();
  // The opening dialog scales from 95% to 100%. Measure the actual hit area
  // with the same 44px minimum after it has reached its final size.
  await expect.poll(() => controls.evaluateAll(nodes =>
    nodes.flatMap(node => {
      const { height } = node.getBoundingClientRect();
      return height >= 44 ? [] : [{ tag: node.tagName, height }];
    })
  )).toEqual([]);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
}

test.describe('Teacher eligibility clarity browser verification', () => {
  for (const viewport of viewports) {
    test(`keeps salary review readable at ${viewport.width}px`, async ({ page }) => {
      await installMock(page);
      const consoleErrors = [];
      const failedRequests = [];
      page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/teacher-eligibility-pilot-mount.html?mode=normal');
      await expect(page.getByText('正職薪資要件', { exact: true })).toBeVisible();
      await expect(page.locator('.teacher-card summary .teacher-name:visible').filter({ hasText: '王老師' })).toHaveCount(1);
      await expect(page.locator('.teacher-card summary .total-cell')).toContainText('36,000');
      await expectNoOverflowAndReachableControls(page);
      if (viewport.width === 390) {
        const rows = await page.locator('[data-guide="eligibility-header"] button').evaluateAll(buttons =>
          new Set(buttons.map(button => Math.round(button.getBoundingClientRect().top))).size,
        );
        expect(rows).toBe(2);
      }
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);
    });
  }

  test('exposes loading, empty, error recovery, and search feedback', async ({ page }) => {
    let release;
    const loading = new Promise(resolve => { release = resolve; });
    await installMock(page, loading);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/teacher-eligibility-pilot-mount.html?mode=loading');
    try {
      await expect(page.getByTestId('eligibility-loading')).toBeVisible();
    } finally {
      release();
    }
    await expect(page.getByTestId('eligibility-loading')).toHaveCount(0);
    await page.goto('/teacher-eligibility-pilot-mount.html?mode=empty');
    await expect(page.getByText('查詢期間沒有符合條件的正職老師', { exact: true })).toBeVisible();
    await page.goto('/teacher-eligibility-pilot-mount.html?mode=error');
    await expect(page.getByRole('alert')).toContainText('無法載入正職薪資要件');
    await page.evaluate(() => { window.__teacherEligibilityRetryAllowed = true; });
    await page.getByRole('button', { name: '重試' }).click();
    await expect(page.locator('.teacher-card summary .teacher-name:visible').filter({ hasText: '王老師' })).toHaveCount(1);
    await page.getByLabel('搜尋老師').fill('不存在');
    await expect(page.getByText('查詢期間沒有符合條件的正職老師', { exact: true })).toBeVisible();
    await expectNoOverflowAndReachableControls(page);
  });

  for (const [width, height, size] of [[390, 844, 'large'], [1280, 800, 'standard']]) {
    test(`edits one payroll entry without creating another at ${width}px`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript((value) => localStorage.setItem('alltrue_text_size', value), size);
      const writes = [];
      const cash = { id: 56, teacher_id: 701, starts_on: '2026-09-01', amount: 1200, status: 'pending', reason: '測試補登' };
      await installMock(page);
      await page.route('**/api/v1/finance/teacher-eligibility/**', async route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.pathname.endsWith('/inputs') && request.method() === 'GET') {
          return route.fulfill({ json: { events: [], achievements: [], deductions: [], admin_allowances: [], cash_adjustments: [cash] } });
        }
        if (request.method() === 'GET') return route.fallback();
        const body = request.postDataJSON();
        writes.push([request.method(), url.pathname.split('/teacher-eligibility/')[1], body]);
        Object.assign(cash, body);
        return route.fulfill({ json: {} });
      });
      await page.goto('/teacher-eligibility-pilot-mount.html?mode=normal');
      const panel = page.locator('.eligibility-input-panel');
      const add = panel.getByRole('button', { name: '新增一筆' });
      await expect(add).toBeEnabled();
      await expect(panel.locator('input,select,textarea')).toHaveCount(0);
      await page.getByLabel('搜尋老師').fill('找不到老師');
      await expect(panel.getByText('查無符合的補登資料')).toBeVisible();
      await expect(add).toBeDisabled();
      await page.getByLabel('搜尋老師').clear();
      await expect(panel.getByText('測試補登')).toBeVisible();
      await add.click();
      const editor = page.getByRole('dialog');
      const category = editor.getByRole('combobox', { name: '資料類型' });
      await expect(category).toBeFocused();
      await category.selectOption('cash');
      await editor.getByLabel('金額（正加負扣）').fill('200');
      await page.keyboard.press('Escape');
      await page.getByRole('button', { name: '繼續編輯' }).click();
      await expect(editor.getByLabel('金額（正加負扣）')).toHaveValue('200');
      await page.keyboard.press('Escape');
      await page.getByRole('button', { name: '放棄變更' }).click();
      await expect(editor).toHaveCount(0);
      await expect(add).toBeFocused();
      expect(writes).toEqual([]);

      const edit = panel.getByRole('button', { name: '修改', exact: true });
      await edit.click();
      await expect(editor).toBeVisible();
      await expect(category).toHaveCount(0);
      await expect(editor.getByLabel('金額（正加負扣）')).toHaveValue('1200');
      const reason = editor.getByRole('textbox', { name: '原因' });
      await reason.fill('修改原本那一筆');
      const save = editor.getByRole('button', { name: '儲存修改' });
      await expect(save).toBeInViewport();
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const minimum = size === 'large' ? 19 : 17;
      expect(await reason.evaluate(node => parseFloat(getComputedStyle(node).fontSize))).toBeGreaterThanOrEqual(minimum);
      expect(await editor.locator('label').first().evaluate(node => parseFloat(getComputedStyle(node).fontSize))).toBeGreaterThanOrEqual(minimum);
      expect(await editor.evaluate(node => node.scrollWidth <= node.clientWidth + 2)).toBe(true);
      await expectNoOverflowAndReachableControls(page);
      await page.screenshot({ path: path.join(outDir, `edit-${width}.png`) });
      await save.click();
      await expect(editor).toHaveCount(0);
      await expect(panel.getByText('修改原本那一筆', { exact: true })).toBeVisible();
      await expect(edit).toBeFocused();
      expect(writes).toEqual([['PUT', 'cash-adjustments/56', expect.objectContaining({
        teacher_id: 701, amount: 1200, reason: '修改原本那一筆', branch_id: 1,
      })]]);
      await expectNoOverflowAndReachableControls(page);
    });
  }

  test('keeps long Chinese labels usable on mobile', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/teacher-eligibility-pilot-mount.html?mode=normal');
    await page.getByLabel('搜尋老師').fill('王');
    await expect(page.locator('.teacher-card summary .teacher-name:visible').filter({ hasText: '王老師' })).toHaveCount(1);
    await expectNoOverflowAndReachableControls(page);
  });
});
