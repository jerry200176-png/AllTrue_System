import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { installSubjectUnitsMock } from './fixtures/subjectUnits.js';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const evidenceDir = process.env.UI_FOUNDATION_SHOT_DIR || path.resolve(__dirname, '../../docs/design/evidence');
const outDir = process.env.SUBJECT_UNITS_SHOT_DIR
  || path.join(evidenceDir, 'subject-units-clarity');
const reportDetails = '[data-guide="subject-units-table"]';
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '402', width: 402, height: 874 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];

async function expectNoOverflowAndReachableControls(page) {
  await page.evaluate(() => document.fonts.ready);
  await expect.poll(() => page.locator('button, input, select, summary').evaluateAll((nodes) => nodes.flatMap((node) => {
    const { width, height } = node.getBoundingClientRect();
    if (width === 0 || height === 0 || height >= 44 || getComputedStyle(node).visibility === 'hidden') return [];
    return [{ label: node.getAttribute('aria-label') || node.textContent.trim() || node.tagName, height }];
  }))).toEqual([]);
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(2);
}

test.describe('Subject Units clarity browser verification', () => {
  test('keeps the real report readable across responsive widths', async ({ page }) => {
    await installSubjectUnitsMock(page);
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/subject-units-pilot-mount.html?mode=normal');
      await expect(page.getByText('科目數統計', { exact: true })).toBeVisible();
      const detail = page.getByRole('region', { name: '日明細', exact: true });
      await expect(detail).toBeVisible();
      if (viewport.width < 1280) {
        await expect(detail.getByRole('heading', { name: '國中數學' })).toBeVisible();
      } else {
        await expect(detail.getByRole('table', { name: '科目數日明細' })).toBeVisible();
      }
      await expectNoOverflowAndReachableControls(page);
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
    }
    const contributions = page.getByRole('table', { name: '老師分校科目數貢獻', exact: true });
    const teacherRow = contributions.getByRole('row').filter({
      has: page.getByRole('rowheader', { name: '王老師', exact: true }),
    });
    await expect(teacherRow.getByRole('cell')).toHaveText(['6.00', '0.75', '66.67%']);
    const sortableHeader = contributions.getByRole('columnheader', { name: '原始科目數' });
    const rawSort = sortableHeader.getByRole('button');
    const rawCells = contributions.locator('tbody td:first-of-type');
    await rawSort.click();
    await expect(sortableHeader).toHaveAttribute('aria-sort', 'ascending');
    await expect(rawCells).toHaveText(['3.00', '6.00']);
    await rawSort.click();
    await expect(sortableHeader).toHaveAttribute('aria-sort', 'descending');
    await expect(rawCells).toHaveText(['6.00', '3.00']);
    const desktopDetails = page.getByRole('table', { name: '科目數日明細' });
    await desktopDetails.locator('summary').click();
    await expect(desktopDetails.getByText('14:00 測試學生・輔導・1.0 小時 → 0.50')).toBeVisible();
    expect(consoleErrors).toEqual([]);
    expect(failedRequests).toEqual([]);
  });

  test('uses shared state feedback and preserves report interactions', async ({ page }) => {
    let releaseLoading;
    const loadingResponse = new Promise((resolve) => { releaseLoading = resolve; });
    await installSubjectUnitsMock(page, { loadingResponse });
    await page.setViewportSize({ width: 390, height: 844 });
    try {
      await page.goto('/subject-units-pilot-mount.html?mode=loading');
      await expect(page.getByRole('status', { name: '正在載入科目數資料' })).toBeVisible();
    } finally {
      releaseLoading();
    }
    await page.goto('/subject-units-pilot-mount.html?mode=empty');
    await expect(page.getByText('這段期間沒有老師貢獻資料', { exact: true })).toBeVisible();
    await expect(page.getByText('這段期間沒有已認列的科目數', { exact: true })).toBeVisible();
    await page.goto('/subject-units-pilot-mount.html?mode=error');
    await expect(page.getByRole('alert')).toContainText('科目數資料載入失敗');
    await page.evaluate(() => { window.__subjectUnitsRetryAllowed = true; });
    await page.getByRole('button', { name: '重新載入' }).click();
    await expect(page.getByRole('heading', { name: '國中數學' })).toBeVisible();
    await expect(page.locator('[data-guide="subject-units-header"]').getByRole('status')).toBeFocused();

    const rawSort = page.getByRole('button', { name: /原始科目數/ }).first();
    await rawSort.click();
    await expect(rawSort).toHaveAttribute('aria-pressed', 'true');
    const trendDay = page.locator('[data-guide="subject-units-trend"]').getByRole('button').first();
    await trendDay.focus();
    await page.keyboard.press('Enter');
    await expect(trendDay).toHaveAttribute('aria-pressed', 'true');
    const guideToggle = page.getByRole('button', { name: '查看計算方式' });
    await expect(guideToggle).toHaveAttribute('aria-expanded', 'false');
    await guideToggle.press('Enter');
    await expect(guideToggle).toHaveAttribute('aria-expanded', 'true');
    await expect(page.getByRole('region', { name: '查看計算方式' })).toContainText('整月符合既有核薪規則的原始科目數合計 ÷ 8');
    await guideToggle.press('Space');
    await expect(page.getByRole('region', { name: '查看計算方式' })).toBeHidden();
    await expectNoOverflowAndReachableControls(page);
  });

  test('the feedback launcher leaves report retry reachable in the installed portrait app', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.clock.setFixedTime(new Date('2026-10-31T12:00:00Z'));
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_text_size', 'medium');
      Object.defineProperty(navigator, 'standalone', { value: true });
    });
    await page.route('**/api/v1/**', route => {
      const endpoint = new URL(route.request().url()).pathname;
      if (endpoint.endsWith('/me/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
      if (endpoint.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      if (endpoint.endsWith('/me')) {
        return route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], capabilities: [] } });
      }
      return route.fulfill({ json: { data: [] } });
    });
    await installSubjectUnitsMock(page);
    await page.goto('/pilot-mount.html?page=app&app_page=subject-units&mode=full-month');
    await expect(page.getByRole('heading', { name: '科目數統計', exact: true })).toBeVisible();
    const lastDay = page.locator('[data-guide="subject-units-trend"]').getByRole('button', { name: /10\/31/ });
    await lastDay.click();
    const clearDay = page.getByRole('button', { name: '清除 10/31 日期篩選' });
    await clearDay.click();

    await page.route('**/api/v1/finance/subject-units/timeline**', route =>
      route.fulfill({ status: 503, json: { message: '合成報表讀取失敗' } }), { times: 1 });
    await page.getByRole('button', { name: '上一個月份' }).click();
    const error = page.getByRole('alert').filter({ hasText: '科目數資料載入失敗' });
    await expect(error).toBeVisible();
    await expect(page.getByRole('button', { name: '提供意見與建議', exact: true })).toBeVisible();
    await error.getByRole('button', { name: '重新載入', exact: true }).click({ timeout: 8000 });
    await expect(error).toHaveCount(0);
    await expect(page.locator('[data-guide="subject-units-header"]').getByRole('status')).toBeFocused();
  });

  test('keeps long Chinese content and teacher scope usable on mobile', async ({ page }) => {
    await installSubjectUnitsMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/subject-units-pilot-mount.html?mode=long');
    const detail = page.getByRole('region', { name: '日明細', exact: true });
    await expect(detail.getByRole('heading', { name: /很長的科目名稱/ }).first()).toBeVisible();
    const campusLabel = detail.getByText(/LongCampusNameWithAnUnbrokenWord/).first();
    expect(await campusLabel.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
    await expectNoOverflowAndReachableControls(page);
    await page.goto('/subject-units-pilot-mount.html?role=teacher');
    await expect(page.getByText(/只顯示我的資料/)).toBeVisible();
    await expect(page.getByText('占目前範圍', { exact: true })).toHaveCount(0);
    await expect(page.locator('[data-sort-key]')).toHaveCount(0);
    await expect(page.getByRole('group', { name: '老師科目數排序' })).toHaveCount(0);
    await expectNoOverflowAndReachableControls(page);
  });

  test('keeps all daily subtotals when details use cards on a tablet', async ({ page }) => {
    await installSubjectUnitsMock(page);
    await page.setViewportSize({ width: 1024, height: 900 });
    await page.goto('/subject-units-pilot-mount.html?mode=normal');
    const detail = page.getByRole('region', { name: '日明細', exact: true });
    const september10 = detail.getByRole('region', { name: '09/10 日明細' });
    const totals = september10.locator('dl[aria-label="當日小計"]');
    await expect(totals).toBeVisible();
    await expect(totals.locator('dd')).toHaveText(['4.00', '1.00', '5.00', '7']);
    await detail.getByLabel('顯示').selectOption('tutoring_trial');
    await expect(september10.getByRole('heading', { name: '高中英文' })).toBeVisible();
    await expect(totals.locator('dd')).toHaveText(['4.00', '1.00', '5.00', '7']);
    await expectNoOverflowAndReachableControls(page);
  });

  for (const viewport of viewports.filter(({ width }) => width === 390 || width === 402)) {
    test(`filters daily details and opens lesson and scope explanations in portrait @${viewport.width}`, async ({ page }) => {
      await installSubjectUnitsMock(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.goto('/subject-units-pilot-mount.html?mode=normal');
      const detail = page.getByRole('region', { name: '日明細', exact: true });
      const search = detail.getByRole('searchbox');
      const category = detail.getByLabel('顯示');
      await expect(detail.getByRole('status')).toHaveText('3 筆明細');
      await expect(detail.getByRole('table')).toHaveCount(0);
      await search.fill(' 王老師 ');
      await expect(detail.getByRole('status')).toHaveText('2 筆明細');
      await category.selectOption('tutoring_trial');
      await expect(detail.getByRole('status')).toHaveText('1 筆明細');
      const lesson = detail.locator('summary:visible');
      await expect(lesson).toBeVisible();
      await lesson.click();
      await expect(detail.locator('details[open]').getByText('14:00 測試學生・輔導・1.0 小時 → 0.50')).toBeVisible();
      await page.locator('[data-guide="subject-units-trend"]').getByRole('button', { name: /09\/11/ }).click();
      await expect(detail.getByRole('status')).toHaveText('0 筆明細');
      await expect(detail.getByText('找不到符合條件的明細')).toBeVisible();
      await detail.getByRole('button', { name: '清除 09/11 日期篩選' }).click();
      await expect(category).toBeFocused();
      await expect(detail.getByRole('status')).toHaveText('1 筆明細');
      const scope = page.getByRole('button', { name: '分組與資料範圍' });
      await expect(page.getByRole('region', { name: '分組與資料範圍' })).toBeHidden();
      await scope.press('Enter');
      await expect(scope).toHaveAttribute('aria-expanded', 'true');
      await expect(page.getByRole('region', { name: '分組與資料範圍' })).toContainText('老師只會看到自己的資料');
      await page.getByRole('button', { name: '查看計算方式' }).click();
      await expectNoOverflowAndReachableControls(page);
      expect(await detail.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      const { violations } = await new AxeBuilder({ page }).include(reportDetails)
        .include('[data-guide="subject-units-formula"]').include('[data-guide="subject-units-scope"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    });

    test(`fits every day of a full month's trend in portrait @${viewport.width}`, async ({ page }) => {
      await installSubjectUnitsMock(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.clock.setFixedTime(new Date('2026-10-31T12:00:00Z'));
      await page.goto('/subject-units-pilot-mount.html?mode=full-month');

      const trend = page.locator('[data-guide="subject-units-trend"]');
      await expect(trend.getByRole('listitem')).toHaveCount(31);
      const summary = page.locator('[data-guide="subject-units-summary"]');
      const details = page.getByRole('region', { name: '日明細', exact: true });
      const visibleEntries = details.getByRole('heading', { level: 5 });
      await expect(visibleEntries).toHaveCount(2);
      await expect(summary.getByText('1.13', { exact: true })).toBeVisible();
      const last = trend.getByRole('button', { name: /10\/31/ });
      await last.scrollIntoViewIfNeeded();
      await expect(last).toBeInViewport({ ratio: 1 });
      await expect(last.getByText('10/31', { exact: true })).toHaveCSS('font-size', '17px');
      await last.press('Enter');
      await expect(last).toHaveAttribute('aria-pressed', 'true');
      await expect(visibleEntries).toHaveCount(1);
      await expect(visibleEntries.first()).toHaveText('國小自然');
      await expect(details.getByRole('region', { name: '10/31 日明細', exact: true })).toBeVisible();
      await expect(details.getByRole('region', { name: '10/01 日明細', exact: true })).toHaveCount(0);
      await expect(summary.getByText('1.13', { exact: true })).toBeVisible();
      expect(await trend.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="subject-units-trend"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    });

    test(`uses month and campus controls without horizontal overflow @${viewport.width}`, async ({ page }) => {
      await installSubjectUnitsMock(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.clock.setFixedTime(new Date('2026-12-05T12:00:00Z'));
      await page.goto('/subject-units-pilot-mount.html?mode=normal');

      const header = page.locator('[data-guide="subject-units-header"]');
      const dates = header.getByRole('group', { name: '日期與分校' });
      await expect(header.getByRole('heading', { name: '科目數統計', level: 2 })).toBeVisible();
      await expect(dates.getByLabel('起日')).toHaveValue('2026-12-01');
      await expect(dates.getByLabel('迄日')).toHaveValue('2026-12-31');

      const matchesReport = (request, start, end, branch) => {
        const { pathname, searchParams } = new URL(request.url());
        return pathname.endsWith('/finance/subject-units/timeline') && searchParams.get('start') === start
          && searchParams.get('end') === end && searchParams.get('branch_id') === branch;
      };
      await Promise.all([
        page.waitForRequest(request => matchesReport(request, '2026-11-01', '2026-11-30', '1')),
        header.getByRole('button', { name: '上一個月份' }).click(),
      ]);
      await Promise.all([
        page.waitForRequest(request => matchesReport(request, '2026-11-01', '2026-11-30', null)),
        dates.getByLabel('分校').selectOption('all'),
      ]);
      await Promise.all([
        page.waitForRequest(request => matchesReport(request, '2026-12-01', '2026-12-31', null)),
        header.getByRole('button', { name: '本月', exact: true }).click(),
      ]);
      await expect(header.getByRole('status')).toContainText('12/01 至 12/31');

      for (const [day, action] of [['2026-03-31', '上一個月份'], ['2026-01-31', '下一個月份']]) {
        await dates.getByLabel('起日').fill(day);
        await dates.getByLabel('迄日').fill(day);
        await header.getByRole('button', { name: action, exact: true }).click();
        await expect(dates.getByLabel('起日')).toHaveValue('2026-02-01', { timeout: 4_000 });
        await expect(dates.getByLabel('迄日')).toHaveValue('2026-02-28');
      }
      await dates.getByLabel('起日').fill('');
      await expect(page.getByRole('alert')).toContainText('日期範圍無效');
      await Promise.all([
        page.waitForRequest(request => matchesReport(request, '2026-03-01', '2026-03-31', null)),
        header.getByRole('button', { name: '下一個月份', exact: true }).click(),
      ]);
      await expect(header.getByRole('status')).toContainText('03/01 至 03/31');
      expect(await header.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="subject-units-header"]')
        .include('[data-guide="subject-units-summary"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    });

    test(`teacher contributions fit and can be sorted in portrait @${viewport.width}`, async ({ page }) => {
      await installSubjectUnitsMock(page);
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/subject-units-pilot-mount.html?mode=long');

      const section = page.locator('[data-guide="subject-units-contributions"]');
      const sort = section.getByRole('group', { name: '老師科目數排序' }).getByRole('button', { name: /原始科目數/ });
      const cards = section.getByRole('list', { name: '老師科目數貢獻' }).getByRole('listitem');
      await expect(cards).toHaveCount(2);
      await expect(cards.first()).toContainText('很長的老師姓名');
      await expect(section.getByRole('table')).toHaveCount(0);
      await sort.click();
      await expect(sort).toHaveAccessibleName(/升冪/);
      await expect(cards.first()).toContainText('33.33%');
      await sort.click();
      await expect(sort).toHaveAccessibleName(/降冪/);
      await expect(cards.first()).toContainText('66.67%');
      expect(await section.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      expect((await sort.boundingBox()).height).toBeGreaterThanOrEqual(44);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="subject-units-contributions"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    });
  }
});
