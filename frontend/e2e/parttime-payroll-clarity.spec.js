import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { installParttimePayrollMock, installPayrollDirectorMock, sessions, summary, teacher } from './fixtures/parttimePayroll.js';
import { isFontCdn } from './fixtures/fontCdn.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.PARTTIME_PAYROLL_SHOT_DIR
  || '/tmp/pr2679-render-synthetic';
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '402', width: 402, height: 874 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];
const iphoneViewports = viewports.filter(({ width }) => width === 390 || width === 402);

async function openPayrollFromMore(page) {
  await page.getByRole('navigation').getByRole('button', { name: /更多/ }).tap();
  const more = page.getByRole('dialog', { name: '更多功能', exact: true });
  await more.getByRole('searchbox').fill('兼職薪資');
  await more.getByRole('button', { name: /兼職薪資/ }).tap();
}

async function expectNoOverflowAndReachableControls(page) {
  // Translation during finite expand motion can round a 44px DOM rect below 44.
  // Measure the settled rendered controls; retain the exact minimum assertion.
  await page.evaluate(async () => {
    const finite = document.getAnimations().filter((animation) =>
      Number.isFinite(animation.effect?.getComputedTiming().iterations));
    await Promise.all(finite.map((animation) => animation.finished.catch(() => undefined)));
  });
  // WebKit can expose the DOM before it applies dynamically imported styles.
  await expect.poll(() => page.locator('button, input, textarea').evaluateAll((nodes) => {
    const controls = nodes.flatMap((node) => {
      const { width, height } = node.getBoundingClientRect();
      return width > 0 && height > 0 && getComputedStyle(node).visibility !== 'hidden'
        ? [{ label: node.getAttribute('aria-label') || node.textContent.trim() || node.tagName, height }]
        : [];
    });
    return controls.length ? controls.filter(({ height }) => height < 44) : 'No visible controls';
  })).toEqual([]);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
}

test.describe('Part-time payroll clarity browser verification', () => {
  test('keeps payroll review readable across responsive widths', async ({ page }) => {
    await installParttimePayrollMock(page);
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/parttime-payroll-pilot-mount.html?mode=normal');
      await expect(page.getByText('兼職老師薪資', { exact: true })).toBeVisible();
      await expect(page.locator('.teacher-row:visible')).toHaveCount(1);
      await expectNoOverflowAndReachableControls(page);
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
    }
    expect(consoleErrors).toEqual([]);
    expect(failedRequests).toEqual([]);
  });

  test('exposes loading, empty, error recovery, sort, and keyboard expansion', async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    let releaseLoading;
    const loadingHeld = new Promise(resolve => { releaseLoading = resolve; });
    await page.route('**/api/v1/finance/parttime-payroll?**', async route => {
      await loadingHeld;
      await route.fulfill({ json: { summary, teachers: [teacher] } });
    }, { times: 1 });
    await page.goto('/parttime-payroll-pilot-mount.html?mode=loading');
    try {
      await expect(page.getByRole('status', { name: '正在載入兼職薪資' })).toBeVisible();
    } finally {
      releaseLoading();
    }
    await expect(page.locator('.teacher-row:visible')).toBeVisible();
    await page.goto('/parttime-payroll-pilot-mount.html?mode=empty');
    await expect(page.getByText('本月無授課紀錄', { exact: true })).toBeVisible();
    await page.goto('/parttime-payroll-pilot-mount.html?mode=error');
    await expect(page.getByRole('alert')).toContainText('無法載入兼職薪資');
    await page.evaluate(() => { window.__parttimePayrollRetryAllowed = true; });
    await page.getByRole('button', { name: '重試' }).click();
    const row = page.locator('.teacher-row:visible');
    await row.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.session-detail:visible')).toBeVisible();
    await expect(row).toHaveAttribute('aria-expanded', 'true');
    await expectNoOverflowAndReachableControls(page);

    await page.getByRole('button', { name: '薪資計算設定' }).click();
    const rulesModal = page.getByRole('dialog', { name: '薪資計算設定' });
    await expect(rulesModal).toBeVisible();
    const modalBounds = await rulesModal.evaluate((node) => {
      const rect = node.getBoundingClientRect();
      return { right: rect.right, bottom: rect.bottom, width: rect.width, height: rect.height };
    });
    expect(modalBounds.right).toBeLessThanOrEqual(390);
    expect(modalBounds.bottom).toBeLessThanOrEqual(844);
    await expectNoOverflowAndReachableControls(page);
    await rulesModal.getByRole('button', { name: '取消' }).click();
  });

  test('keeps long Chinese labels usable on mobile', async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/parttime-payroll-pilot-mount.html?mode=long');
    await expect(page.locator('.teacher-row:visible')).toContainText('很長的兼職老師姓名');
    await expectNoOverflowAndReachableControls(page);
  });

  test.describe('installed app in iPhone portrait', () => {
    test.use({ isMobile: true, hasTouch: true, deviceScaleFactor: 3 });

    for (const { width, height } of iphoneViewports) {
      for (const textSize of ['standard', 'medium', 'large']) {
        test(`keeps the payroll retry tappable @${width} ${textSize}`, async ({ page }) => {
          await page.setViewportSize({ width, height });
          await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
          await page.addInitScript(size => {
            localStorage.setItem('alltrue_text_size', size);
            Object.defineProperty(navigator, 'standalone', { value: true });
          }, textSize);
          await installPayrollDirectorMock(page);
          const queries = [];
          await page.route('**/api/v1/finance/parttime-payroll?**', route => {
            const request = route.request();
            const params = new URL(request.url()).searchParams;
            queries.push([request.method(), params.get('branch_id'), params.get('month')]);
            if (queries.length === 1) return route.fulfill({ status: 503, json: { message: '合成薪資資料載入失敗' } });
            return route.fulfill({ json: { summary, teachers: [teacher] } });
          });
          await page.goto('/pilot-mount.html?page=app&app_page=parttime-payroll');
          const error = page.getByRole('alert').filter({ hasText: '無法載入兼職薪資' });
          await expect(error).toBeVisible();
          await expect(page.getByRole('button', { name: '提供意見與建議', exact: true })).toBeVisible();
          await error.getByRole('button', { name: '重試', exact: true }).tap();
          await expect(error).toHaveCount(0);
          await expect(page.locator('.teacher-row')).toContainText('王老師');
          expect(queries).toEqual([
            ['GET', '1', '2026-09'],
            ['GET', '1', '2026-09'],
          ]);
        });
      }

      test(`keeps monthly payroll empty and no-match states distinct in portrait @${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
        await page.addInitScript(() => {
          localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        });
        await installPayrollDirectorMock(page);
        const requests = [];
        let failed = false;
        await page.route('**/api/v1/finance/parttime-payroll?**', route => {
          const request = route.request();
          const params = new URL(request.url()).searchParams;
          const query = params.get('search');
          requests.push([request.method(), params.get('branch_id'), params.get('month'), query]);
          if (query === '暫時失敗' && !failed) {
            failed = true;
            return route.fulfill({ status: 503, json: { message: '合成查詢暫時失敗' } });
          }
          return route.fulfill({ json: { summary, teachers: [] } });
        });
        await page.goto('/pilot-mount.html?page=app&app_page=parttime-payroll');

        const search = page.getByRole('searchbox', { name: '搜尋老師', exact: true });
        const empty = page.getByRole('status').getByText('本月無授課紀錄', { exact: true });
        const noMatches = page.getByRole('status').getByText('找不到符合搜尋條件的老師', { exact: true });
        await expect(page.getByText('本月無授課紀錄', { exact: true })).toBeVisible();
        await expect(empty).toBeVisible({ timeout: 3000 });
        await search.fill('找不到的人');
        await expect(noMatches).toBeVisible();
        await expect(search).toBeFocused();
        await expect(noMatches).toHaveCSS('font-size', '19px');

        const beforeReload = await search.evaluate(async input => {
          input.value = '';
          input.dispatchEvent(new Event('input', { bubbles: true }));
          await Promise.resolve();
          return [...document.querySelectorAll('[role="status"]')].map(status => status.textContent);
        });
        expect(beforeReload.some(text => text.includes('找不到符合搜尋條件的老師'))).toBe(true);
        await expect(empty).toBeVisible();
        await Promise.all([
          page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/finance/parttime-payroll'),
          search.fill(' 　'),
        ]);
        await expect(empty).toBeVisible({ timeout: 3000 });
        await search.fill('暫時失敗');
        const error = page.getByRole('alert').filter({ hasText: '無法載入兼職薪資' });
        await expect(error).toBeVisible();
        await expect(noMatches).toHaveCount(0);
        await expect(empty).toHaveCount(0);
        await error.getByRole('button', { name: '重試', exact: true }).tap();
        await expect(noMatches).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
        expect(requests).toEqual([null, '找不到的人', null, null, '暫時失敗', '暫時失敗'].map(query => ['GET', '1', '2026-09', query]));
      });

      test(`confirms the selected payroll month and keeps lock failure in the installed app @${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
        await page.addInitScript(() => {
          localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        });
        await installPayrollDirectorMock(page, [
          { id: 1, name: '內湖分校', code: 'neihu' },
          { id: 2, name: '大安分校', code: 'daan' },
        ]);
        const writes = [];
        const lockConflict = '部分堂次已於其他分校完成薪資鎖帳，請先核對或重開原分校薪資單後再鎖帳。';
        let locked = false;
        await page.route('**/api/v1/finance/parttime-payroll?**', route => {
          const { searchParams } = new URL(route.request().url());
          const isInitialMonth = searchParams.get('month') === '2026-09';
          const anomaly = { class_session_id: 901, code: 'fixture_anomaly', message: '點名資料有重複紀錄' };
          return route.fulfill({ json: {
            teachers: [teacher], summary: {
              ...summary,
              lock_status: locked ? 'locked' : 'draft',
              anomaly_count: isInitialMonth ? 1 : 0,
              anomalies: isInitialMonth ? [anomaly] : [],
              unmarked_count: 1,
            },
          } });
        });
        await page.route('**/api/v1/finance/parttime-payroll/lock', route => {
          const request = route.request();
          writes.push({ method: request.method(), ...request.postDataJSON() });
          if (writes.length === 1) return route.fulfill({
            status: 409,
            json: { error: lockConflict, conflicting_session_ids: [901] },
          });
          if (writes.length === 2) return route.fulfill({ status: 503, json: { error: '合成鎖帳失敗' } });
          locked = true;
          return route.fulfill({ json: { message: '合成鎖帳成功' } });
        });
        await page.goto('/pilot-mount.html?page=app');
        await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('1');
        await openPayrollFromMore(page);

        const status = page.getByRole('region', { name: '薪資狀態' });
        const lock = status.getByRole('button', { name: '鎖帳', exact: true });
        await expect(lock).toBeDisabled();
        await expect(lock).toHaveAccessibleDescription('有 1 筆點名異常，處理後才能鎖帳');
        await page.getByLabel('月份', { exact: true }).fill('2026-10');
        await expect(lock).toBeEnabled();
        await expect(page.getByTestId('payroll-unmarked-notice')).toBeVisible();

        const dialog = page.getByRole('alertdialog', { name: '鎖定這個月的兼職薪資？' });
        const cancel = dialog.getByRole('button', { name: '取消', exact: true });
        const confirm = dialog.getByRole('button', { name: '鎖帳', exact: true });
        await lock.tap();
        await expect(dialog).toContainText('內湖分校・2026-10');
        await expect(cancel).toBeFocused();
        await expect(confirm).toBeInViewport({ ratio: 1 });
        await cancel.tap();
        await expect(lock).toBeFocused();

        await lock.tap();
        await page.locator('#mobile-branch-select').evaluate(select => {
          select.value = '2';
          select.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await expect(dialog).toBeHidden();
        expect(writes).toEqual([]);

        await lock.tap();
        await expect(dialog).toContainText('大安分校・2026-10');
        await confirm.tap();
        await expect(dialog.getByRole('alert')).toHaveText(lockConflict);
        await cancel.tap();
        await expect(lock).toBeFocused();

        await lock.tap();
        await confirm.tap();
        await expect(dialog.getByRole('alert')).toContainText('鎖帳未完成');
        await confirm.tap();
        await expect(status.getByText('已鎖帳', { exact: true })).toBeVisible();
        await expect(status).toBeFocused();
        await expect(status.getByRole('button', { name: '重開', exact: true })).toHaveCount(0);
        expect(writes).toEqual([
          { method: 'POST', month: '2026-10', branch_id: 2 },
          { method: 'POST', month: '2026-10', branch_id: 2 },
          { method: 'POST', month: '2026-10', branch_id: 2 },
        ]);
      });

      test(`keeps lesson details focused after pagination and retry in the installed app @${width}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
        await page.addInitScript(() => {
          localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        });
        await installPayrollDirectorMock(page);
        await page.route('**/api/v1/finance/parttime-payroll?**', route => route.fulfill({ json: { summary, teachers: [teacher] } }));
        const reads = [];
        let pageTwoFails = true;
        const secondStudent = '第二頁姓名很長也需要完整保留的合成學生';
        await page.route('**/api/v1/finance/parttime-payroll/701/sessions?**', route => {
          const request = route.request();
          const params = new URL(request.url()).searchParams;
          const number = Number(params.get('page'));
          reads.push([request.method(), params.get('branch_id'), params.get('month'), number]);
          if (number === 2 && pageTwoFails) {
            pageTwoFails = false;
            return route.fulfill({ status: 503, json: { error: '合成逐堂明細暫時失敗' } });
          }
          return route.fulfill({ json: {
            ...sessions,
            sessions: number === 2 ? [{ ...sessions.sessions[0], learning_record_id: 9002, student_name: secondStudent }] : sessions.sessions,
            meta: { current_page: number, last_page: 2 },
          } });
        });

        await page.goto('/pilot-mount.html?page=app');
        await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('1');
        await openPayrollFromMore(page);
        await page.getByRole('button', { name: /王老師/ }).tap();
        const details = page.getByRole('region', { name: '王老師逐堂薪資明細', exact: true });
        const lessons = details.getByRole('list', { name: '逐堂薪資明細', exact: true });
        await expect(page.getByRole('button', { name: '提供意見與建議', exact: true })).toBeVisible();
        await details.getByRole('button', { name: '下一頁', exact: true }).tap();
        await expect(details.getByRole('alert')).toContainText('無法載入第 2 頁的堂次明細');
        await expect(lessons.getByText('測試學生甲', { exact: true })).toBeVisible();
        await expect(details).toBeFocused();

        await details.getByRole('button', { name: '重試第 2 頁', exact: true }).tap();
        await expect(lessons.getByText(secondStudent, { exact: true })).toBeVisible();
        await expect(details.getByText('2 / 2', { exact: true })).toBeVisible();
        await expect(details).toBeFocused();
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
        await details.getByRole('button', { name: '上一頁', exact: true }).tap();
        await expect(details.getByText('1 / 2', { exact: true })).toBeVisible();
        await expect(details).toBeFocused();
        expect(reads).toEqual([1, 2, 2, 1].map(number => ['GET', '1', '2026-09', number]));
      });
    }

    test('keeps the submitted payroll lock pending when the installed page remounts', async ({ page }) => {
      await page.setViewportSize({ width: 402, height: 874 });
      await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
      await page.addInitScript(() => {
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installPayrollDirectorMock(page);
      const pending = Promise.withResolvers();
      const writes = [];
      let locked = false;
      let lockedReads = 0;
      await page.route('**/api/v1/finance/parttime-payroll?**', route => {
        if (locked) lockedReads++;
        return route.fulfill({ json: { teachers: [teacher], summary: { ...summary, lock_status: locked ? 'locked' : 'draft' } } });
      });
      await page.route('**/api/v1/finance/parttime-payroll/lock', async route => {
        writes.push(route.request().postDataJSON());
        await pending.promise;
        locked = true;
        return route.fulfill({ json: { message: '合成鎖帳成功' } });
      });

      try {
        await page.goto('/pilot-mount.html?page=app');
        await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('1');
        await openPayrollFromMore(page);
        const state = page.getByRole('region', { name: '薪資狀態', exact: true });
        await state.getByRole('button', { name: '鎖帳', exact: true }).tap();
        const dialog = page.getByRole('alertdialog', { name: '鎖定這個月的兼職薪資？', exact: true });
        await Promise.all([
          page.waitForRequest('**/api/v1/finance/parttime-payroll/lock'),
          dialog.getByRole('button', { name: '鎖帳', exact: true }).tap(),
        ]);
        await page.evaluate(() => history.back());
        await expect(page.getByRole('main', { name: '主任總覽', exact: true })).toBeVisible();
        await openPayrollFromMore(page);
        await expect(state.getByText('草稿', { exact: true })).toBeVisible();
        await expect(state.getByRole('button', { name: '處理中…', exact: true })).toBeDisabled();

        pending.resolve();
        await expect(state.getByText('已鎖帳', { exact: true })).toBeVisible();
        expect(writes).toEqual([{ month: '2026-09', branch_id: 1 }]);
        expect(lockedReads).toBe(1);
      } finally {
        pending.resolve();
      }
    });

    test('keeps a payroll reopen pending when the installed page remounts', async ({ page }) => {
      await page.setViewportSize({ width: 402, height: 874 });
      await page.clock.setFixedTime(new Date('2026-09-15T12:00:00Z'));
      await page.addInitScript(() => {
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await installPayrollDirectorMock(page);
      await page.route('**/api/v1/me', route => route.fulfill({ json: {
        id: 9001, name: 'E2E Admin', role: 'super_admin', campuses: [1], capabilities: [],
      } }));
      const pending = Promise.withResolvers();
      const writes = [];
      let reopened = false;
      let reopenedReads = 0;
      await page.route('**/api/v1/finance/parttime-payroll?**', route => {
        if (reopened) reopenedReads++;
        return route.fulfill({ json: { teachers: [teacher], summary: { ...summary, lock_status: reopened ? 'draft' : 'locked' } } });
      });
      await page.route('**/api/v1/finance/parttime-payroll/reopen', async route => {
        writes.push(route.request().postDataJSON());
        await pending.promise;
        reopened = true;
        return route.fulfill({ json: { message: '合成重開成功' } });
      });

      try {
        await page.goto('/pilot-mount.html?page=app&role=super_admin');
        await page.getByRole('combobox', { name: '分校', exact: true }).selectOption('1');
        await openPayrollFromMore(page);
        const state = page.getByRole('region', { name: '薪資狀態', exact: true });
        await state.getByRole('button', { name: '重開', exact: true }).tap();
        const dialog = page.getByRole('dialog', { name: '重開月結', exact: true });
        await expect(dialog).toContainText('內湖分校・2026-09');
        await dialog.getByLabel('原因', { exact: true }).fill('合成補登點名');
        await Promise.all([
          page.waitForRequest('**/api/v1/finance/parttime-payroll/reopen'),
          dialog.getByRole('button', { name: '確認重開', exact: true }).tap(),
        ]);
        await page.evaluate(() => history.back());
        await expect(page.getByRole('main', { name: '主任總覽', exact: true })).toBeVisible();
        await openPayrollFromMore(page);
        await expect(state.getByText('已鎖帳', { exact: true })).toBeVisible();
        await expect(state.getByRole('button', { name: '處理中…', exact: true })).toBeDisabled();

        pending.resolve();
        await expect(state.getByText('草稿', { exact: true })).toBeVisible();
        await expect(state.getByRole('button', { name: '鎖帳', exact: true })).toBeEnabled();
        expect(writes).toEqual([{ month: '2026-09', branch_id: 1, reason: '合成補登點名' }]);
        expect(reopenedReads).toBe(1);
      } finally {
        pending.resolve();
      }
    });
  });

  for (const viewport of iphoneViewports) {
    test(`shows every teacher payroll column in portrait @${viewport.width}`, async ({ page }) => {
      await installParttimePayrollMock(page);
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/parttime-payroll-pilot-mount.html?mode=long');
      const row = page.locator('#payroll-teacher-701');
      await expect(row).toContainText('很長的兼職老師姓名');
      for (const [selector, label, value] of [
        ['.col-hours', '總時數', '24h'], ['.col-count', '堂次', '12'],
        ['.col-high', '高中', '8h'], ['.col-junior', '國中', '6h'],
        ['.col-elem', '國小', '10h'], ['.col-tutor', '輔導', '0h'],
        ['.col-salary', '應付薪資', 'NT$ 18,500'],
      ]) {
        const column = row.locator(selector);
        const labelNode = column.getByText(label, { exact: true });
        await expect(labelNode).toBeVisible();
        await expect(labelNode).toHaveCSS('font-size', '17px');
        await expect(column.getByText(value, { exact: true })).toBeVisible();
      }
      await expectNoOverflowAndReachableControls(page);
      const { violations } = await new AxeBuilder({ page }).include('.teacher-table')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
      await row.focus();
      await page.keyboard.press('Space');
      await expect(row).toHaveAttribute('aria-expanded', 'true');
      await expect(page.getByRole('list', { name: '逐堂薪資明細' })).toBeVisible();
    });

    test(`filters and exports the selected campus month in portrait @${viewport.width}`, async ({ page }) => {
      await installParttimePayrollMock(page);
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/parttime-payroll-pilot-mount.html');
      const header = page.locator('[data-guide="payroll-header"]');
      const filters = page.getByRole('group', { name: '薪資篩選' });
      const totals = page.getByLabel('兼職薪資摘要');
      await expect(header.getByRole('heading', { name: '兼職老師薪資', level: 2 })).toBeVisible();
      await expect(totals.getByText('NT$ 18,500', { exact: true })).toBeVisible();
      await expect(totals.getByText('24 小時', { exact: true })).toBeVisible();
      await expect(totals.getByText('1 人', { exact: true })).toBeVisible();
      await expect(totals.getByText('NT$ 770', { exact: true })).toBeVisible();
      await expect(filters.getByLabel('月份')).toHaveCSS('font-size', '19px');
      await expect(totals.getByText('應付薪資總額')).toHaveCSS('font-size', '17px');

      const requestsForCampusMonth = (pathname, search) => request => {
        const url = new URL(request.url());
        return request.method() === 'GET' && url.pathname.endsWith(pathname)
          && url.searchParams.get('branch_id') === '1' && url.searchParams.get('month') === '2026-09'
          && url.searchParams.get('search') === search;
      };
      await Promise.all([
        page.waitForRequest(requestsForCampusMonth('/finance/parttime-payroll', null)),
        filters.getByLabel('月份').fill('2026-09'),
      ]);
      await Promise.all([
        page.waitForRequest(requestsForCampusMonth('/finance/parttime-payroll', '王老師')),
        filters.getByRole('searchbox', { name: '搜尋老師' }).fill('王老師'),
      ]);
      const [download] = await Promise.all([
        page.waitForEvent('download'),
        page.waitForRequest(requestsForCampusMonth('/finance/parttime-payroll/export', null)),
        header.getByRole('button', { name: '匯出 CSV' }).click(),
      ]);
      expect(download.suggestedFilename()).toBe('payroll-fixture.csv');
      await expectNoOverflowAndReachableControls(page);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="payroll-header"]')
        .include('[aria-label="薪資篩選"]').include('[aria-label="兼職薪資摘要"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    });

    test(`keeps the latest month when a previous payroll response arrives late @${viewport.width}`, async ({ page }) => {
      await installParttimePayrollMock(page);
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      let releaseMay;
      const mayHeld = new Promise(resolve => { releaseMay = resolve; });
      await page.route('**/api/v1/finance/parttime-payroll?**', async route => {
        const request = route.request();
        const month = new URL(request.url()).searchParams.get('month');
        expect(request.method()).toBe('GET');
        if (month === '2026-05') {
          await mayHeld;
          if (viewport.width === 402) return route.fulfill({ status: 503, json: { error: '舊月份無法載入' } });
          return route.fulfill({ json: { summary: { ...summary, total_salary: 55555 }, teachers: [] } });
        }
        const newSummary = month === '2026-06' ? { ...summary, total_salary: 66666 } : summary;
        return route.fulfill({ json: { summary: newSummary, teachers: [teacher] } });
      });
      await page.goto('/parttime-payroll-pilot-mount.html');
      const month = page.getByLabel('月份');
      const totals = page.getByLabel('兼職薪資摘要');
      await expect(totals.getByText('NT$ 18,500')).toBeVisible();
      const mayRequest = page.waitForRequest(request => new URL(request.url()).searchParams.get('month') === '2026-05');
      await month.fill('2026-05');
      await mayRequest;
      await month.fill('2026-06');
      await expect(totals.getByText('NT$ 66,666')).toBeVisible();
      const mayResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('month') === '2026-05');
      releaseMay();
      await mayResponse;
      await page.waitForLoadState('networkidle');
      await expect(month).toHaveValue('2026-06');
      await expect(totals.getByText('NT$ 66,666')).toBeVisible();
      await expect(page.locator('.teacher-row:visible')).toContainText('王老師');
      await expect(page.getByRole('alert')).toHaveCount(0);
    });

    test(`keeps session details for the selected payroll month @${viewport.width}`, async ({ page }) => {
      await installParttimePayrollMock(page);
      await page.clock.setFixedTime(new Date('2026-09-15T05:00:00Z'));
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      let releaseMay;
      const mayHeld = new Promise(resolve => { releaseMay = resolve; });
      const sessionUrl = url => url.pathname.endsWith('/701/sessions');
      await page.route('**/api/v1/finance/parttime-payroll/701/sessions?**', async route => {
        const request = route.request();
        const url = new URL(request.url());
        expect(request.method()).toBe('GET');
        expect(url.searchParams.get('branch_id')).toBe('1');
        const month = url.searchParams.get('month');
        const isMay = month === '2026-05';
        if (isMay) {
          await mayHeld;
          if (viewport.width === 402) return route.fulfill({ status: 503, json: { error: '舊月份無法載入' } });
        }
        return route.fulfill({ json: {
          sessions: [{ ...sessions.sessions[0], session_date: `${month}-10`, student_name: isMay ? '五月學生' : '六月學生' }],
          teacher: { ...sessions.teacher, total_salary: isMay ? 5500 : 6600 },
          meta: { current_page: 1, last_page: isMay ? 2 : 3 },
        } });
      });
      await page.goto('/parttime-payroll-pilot-mount.html');
      const month = page.getByLabel('月份');
      const row = page.getByRole('button', { name: /王老師/ });
      const detail = page.locator('#payroll-sessions-701');
      const isMaySession = url => sessionUrl(url) && url.searchParams.get('month') === '2026-05';
      await month.fill('2026-05');
      const mayRequest = page.waitForRequest(request => isMaySession(new URL(request.url())));
      await row.click();
      await mayRequest;
      await month.fill('2026-06');
      await row.click();
      await expect(detail.getByRole('heading', { name: '六月學生', exact: true })).toBeVisible();
      const mayResponse = page.waitForResponse(response => isMaySession(new URL(response.url())));
      releaseMay();
      await mayResponse;
      await page.waitForLoadState('networkidle');
      await expect(month).toHaveValue('2026-06');
      await expect(detail.getByRole('heading', { name: '六月學生', exact: true })).toBeVisible();
      await expect(detail.getByRole('heading', { name: '五月學生', exact: true })).toHaveCount(0);
      await expect(detail.getByText('NT$ 6,600', { exact: true })).toBeVisible();
      await expect(detail.getByText('1 / 3', { exact: true })).toBeVisible();
    });
  }
});

for (const width of [390,1440]) {
 test('#2679 actual keyboard sorting, authority values and zero mutations at '+width, async({page})=>{
  const requests=[]; let rulesAttempt=0;
  const second={...teacher,teacher_id:702,teacher_name:'林老師',total_salary:9000,total_hours:12};
  await page.route('**/api/v1/finance/parttime-payroll**',async route=>{
   const req=route.request(),url=new URL(req.url());
   requests.push({method:req.method(),sort:url.searchParams.get('sort')});expect(req.method()).toBe('GET');
   if(url.pathname.endsWith('/rules')){
    if(++rulesAttempt===1)return route.fulfill({status:503,json:{message:'合成設定暫時不可用'}});
    return route.fulfill({json:{base_rates:{high:700,junior:600,elementary:500,tutoring:400},headcount_bonus:50}});
   }
   await route.fulfill({json:url.pathname.endsWith('/sessions')?sessions:{summary:{...summary,total_salary:27500,total_hours:36,teacher_count:2},teachers:url.searchParams.get('sort')==='name_asc'?[second,teacher]:[teacher,second]}});
  });
  await page.setViewportSize({width,height:900});await page.goto('/parttime-payroll-pilot-mount.html');
  await expect(page.locator('.teacher-row').first()).toContainText('王老師');
  const totals = page.getByLabel('兼職薪資摘要');
  await expect(totals.getByText('NT$ 27,500', {exact:true})).toBeVisible();
  await expect(totals.getByText('36 小時', {exact:true})).toBeVisible();
  const sort=page.getByRole('button',{name:'老師姓名',exact:true});await sort.focus();await page.keyboard.press('Enter');
  await expect(page.locator('.teacher-row').first()).toContainText('林老師');await expect(sort).toHaveAttribute('aria-pressed','true');
  expect(requests.some(r=>r.sort==='name_asc')).toBe(true);
  const row=page.locator('.teacher-row').filter({hasText:'王老師'});
  await expect(row.locator('.col-hours')).toContainText('24');await expect(row.locator('.col-salary')).toContainText('18,500');
  await row.focus();await page.keyboard.press('Space');await expect(row).toHaveAttribute('aria-expanded','true');
  const details = page.locator('#payroll-sessions-701');
  if (width < 769) {
    const mobileSessions = details.getByRole('list', {name:'逐堂薪資明細'});
    await expect(mobileSessions.getByText('2 小時', {exact:true})).toBeVisible();
    await expect(mobileSessions.getByText('NT$ 1,400', {exact:true})).toBeVisible();
  } else {
    await expect(details.locator('.session-row .s-hours')).toHaveText('2h');
    await expect(details.locator('.session-row .s-salary')).toHaveText('1,400');
  }
  await expect(page.locator('#payroll-sessions-701 .session-subtotal')).toContainText('18,500');
  await page.getByRole('button',{name:'薪資計算設定'}).click();const dialog=page.getByRole('dialog',{name:'薪資計算設定'});
  await expect(dialog.getByRole('alert')).toBeVisible();await dialog.getByRole('button',{name:'重試',exact:true}).click();
  await expect(dialog.locator('#rate-high')).toHaveValue('700');await expect(dialog.getByRole('button',{name:'儲存',exact:true})).toBeDisabled();
  await dialog.getByRole('button',{name:'取消',exact:true}).click();await expect(dialog).toHaveCount(0);
  expect(rulesAttempt).toBe(2);expect(requests.filter(r=>r.method!=='GET')).toEqual([]);
 });
}
test('#2679 locked authority snapshot stays readonly and closing sends no mutation',async({page})=>{
 const methods=[];
 await page.route('**/api/v1/finance/parttime-payroll**',async route=>{
  methods.push(route.request().method());expect(route.request().method()).toBe('GET');
  await route.fulfill({json:new URL(route.request().url()).pathname.endsWith('/rules')?{base_rates:{high:700,junior:600,elementary:500,tutoring:400},headcount_bonus:50}:{summary:{...summary,lock_status:'locked'},teachers:[teacher]}});
 });
 await page.goto('/parttime-payroll-pilot-mount.html');
 const payrollStatus = page.getByRole('region', {name:'薪資狀態'});
 await expect(payrollStatus.getByText('已鎖帳', {exact:true})).toBeVisible();
 await expect(payrollStatus).toContainText('以下資料來自逐堂薪資快照');
 await expect(page.getByRole('button',{name:'鎖帳',exact:true})).toHaveCount(0);await expect(page.getByRole('button',{name:'重開',exact:true})).toHaveCount(0);
 await page.getByRole('button',{name:'薪資計算設定'}).click();const dialog=page.getByRole('dialog',{name:'薪資計算設定'});
 await expect(dialog.locator('#rate-high')).toHaveValue('700');await expect(dialog.locator('#rate-high')).toBeDisabled();
 await expect(dialog.getByRole('button',{name:'儲存',exact:true})).toHaveCount(0);
 await dialog.getByRole('button',{name:'關閉',exact:true}).click();await expect(dialog).toHaveCount(0);
 await expect(page.getByLabel('兼職薪資摘要').getByText('NT$ 18,500', {exact:true})).toBeVisible();expect(methods.every(m=>m==='GET')).toBe(true);
});
test('#2679 nested session loading and empty preserve readonly request contract', async ({ page }) => {
  let release;
  const held = new Promise(resolve => { release = resolve; });
  const methods = [];

  await page.route('**/api/v1/finance/parttime-payroll**', async route => {
    const request = route.request();
    methods.push(request.method());
    expect(request.method()).toBe('GET');

    if (new URL(request.url()).pathname.endsWith('/sessions')) {
      await held;
      return route.fulfill({ json: { sessions: [], teacher: {}, meta: {} } });
    }
    return route.fulfill({ json: { summary, teachers: [teacher] } });
  });

  const detail = page.locator('.session-detail');
  const loading = detail.getByRole('status', { name: '正在載入逐堂薪資明細' });
  try {
    await page.goto('/parttime-payroll-pilot-mount.html');
    await page.locator('.teacher-row').click();
    await expect(loading).toBeVisible();
    await expect(loading).toHaveAttribute('aria-busy', 'true');
  } finally {
    release();
  }

  await expect(detail.getByRole('status')).toHaveText('本月無堂次紀錄');
  await expect(detail.locator('.session-row')).toHaveCount(0);
  expect(methods.every(method => method === 'GET')).toBe(true);
});
test('#2679 samples controls after finite expansion motion completes without relaxing 44px', async ({ page }) => {
  await installParttimePayrollMock(page);
  await page.goto('/parttime-payroll-pilot-mount.html');
  await page.locator('.teacher-row').click();
  await expect(page.locator('.session-detail .session-row')).toBeVisible();
  await page.evaluate(() => {
    window.__payrollFiniteMotion = document.querySelector('.session-detail').animate(
      [{ transform: 'translateY(-0.123px)' }, { transform: 'translateY(0)' }], { duration: 250 },
    );
  });
  await expectNoOverflowAndReachableControls(page);
  expect(await page.evaluate(() => window.__payrollFiniteMotion.playState)).toBe('finished');
});

for (const { width, height } of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`requires an effective date to save or restore teacher payroll rates @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.clock.setFixedTime(new Date('2026-09-15T05:00:00Z'));
    await page.setViewportSize({ width, height });
    const writes = [];
    const confirmRequests = [];
    page.on('dialog', async dialog => {
      confirmRequests.push(dialog.type());
      await dialog.accept();
    });
    await page.route('**/api/v1/finance/parttime-payroll/teacher-rules**', async route => {
      const request = route.request();
      if (request.method() === 'GET') {
        return route.fulfill({ json: {
          has_override: true, base_rates: { high: 700, junior: 600, elementary: 500, tutoring: 400 },
          headcount_bonus: 50, history: [{ id: 5, effective_from: '2026-08-01', use_branch_default: false }],
        } });
      }
      writes.push({ method: request.method(), ...request.postDataJSON() });
      await route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const openRates = async () => {
      await page.locator('.teacher-row').click();
      await page.getByRole('button', { name: /個別費率$/ }).click();
    };
    await openRates();
    const modal = page.getByRole('dialog', { name: '個別費率設定' });
    const date = modal.getByLabel('生效日');
    const save = modal.getByRole('button', { name: /儲存個別費率/ });
    const restore = modal.getByRole('button', { name: /恢復分校預設/ });
    await expect(date).toHaveValue('2026-09-01');
    await date.fill('');
    await expect(date).toHaveAttribute('aria-invalid', 'true');
    await expect(date).toHaveAccessibleDescription(/請選擇有效的生效日/);
    await expect(save).toBeDisabled();
    await expect(restore).toBeDisabled();
    await save.dispatchEvent('click');
    await restore.dispatchEvent('click');
    await expect(page.getByRole('alertdialog')).toHaveCount(0);
    expect(confirmRequests).toEqual([]);
    expect(writes).toEqual([]);
    await expect(modal.getByText('2026-08-01', { exact: true })).toBeVisible();

    await date.fill('2026-09-02');
    await expect(date).not.toHaveAttribute('aria-invalid', 'true');
    await save.click();
    await expect(modal).toBeHidden();
    await openRates();
    await expect(date).toHaveValue('2026-09-01');
    await restore.click();
    const confirmRestore = page.getByRole('alertdialog', { name: '恢復此老師的分校預設費率？' });
    await expect(confirmRestore).toContainText('2026-09-01');
    await confirmRestore.getByRole('button', { name: '恢復分校預設', exact: true }).click();
    await expect(modal).toBeHidden();
    expect(confirmRequests).toEqual([]);
    expect(writes).toEqual([
      { method: 'PUT', branch_id: 1, teacher_id: 701, base_rates: { high: 700, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50, effective_from: '2026-09-02' },
      { method: 'DELETE', branch_id: 1, teacher_id: 701, effective_from: '2026-09-01' },
    ]);
  });
}

for (const { width, height } of viewports.filter(viewport => viewport.width === 390 || viewport.width === 402)) {
  test(`explains why payroll cannot be locked in portrait @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.setViewportSize({ width, height });
    const lesson = { class_session_id: 901, session_date: '2026-12-01', start_time: '14:00', end_time: '15:00', student_name: '歐陽子安', subject_name: '高中數學' };
    await page.route('**/api/v1/finance/parttime-payroll?**', route => {
      expect(route.request().method()).toBe('GET');
      return route.fulfill({ json: {
        teachers: [teacher],
        summary: {
          ...summary,
          anomaly_count: 1,
          anomalies: [{ ...lesson, code: 'fixture_anomaly', message: '點名資料有重複紀錄' }],
          unmarked_count: 1,
          unmarked_lessons: [{ ...lesson, message: '已結束但沒有點名，不會算進薪資' }],
        },
      } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const state = page.getByRole('region', { name: '薪資狀態' });
    await expect(state.getByText('草稿', { exact: true })).toHaveCSS('font-size', '17px');
    const lock = state.getByRole('button', { name: '鎖帳', exact: true });
    await expect(lock).toBeDisabled();
    await expect(lock).toHaveAccessibleDescription('有 1 筆點名異常，處理後才能鎖帳');
    await expect(page.getByTestId('payroll-anomaly-panel').getByRole('listitem')).toContainText('14:00–15:00　歐陽子安・高中數學');
    const unmarked = page.getByTestId('payroll-unmarked-notice');
    await expect(unmarked).toHaveAttribute('role', 'status');
    await expect(unmarked).toContainText('有 1 堂已結束但沒有點名，不會算進薪資。請補點名。');
    await expectNoOverflowAndReachableControls(page);
    const { violations } = await new AxeBuilder({ page }).include('[data-guide="payroll-status"]')
      .include('[data-testid="payroll-anomaly-panel"]').include('[data-testid="payroll-unmarked-notice"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
  });

  test(`reads and pages through all lesson payroll fields in portrait @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.setViewportSize({ width, height });
    const firstLesson = {
      ...sessions.sessions[0], subject: '高中數學進階題型與長科目名稱驗證', class_type: 'one_on_two', headcount_bonus: 50,
      effective_rate: 750, concurrency_bonus_amount: 120, session_salary: 1620,
      concurrency_segments: [{ max_base: 700, headcount: 2, minutes: 90 }],
    };
    const requestedPages = [];
    await page.route('**/api/v1/finance/parttime-payroll/701/sessions?**', route => {
      const request = route.request();
      const params = new URL(request.url()).searchParams;
      expect(request.method()).toBe('GET');
      expect(params.get('branch_id')).toBe('1');
      expect(params.get('month')).toBe('2026-09');
      const currentPage = Number(params.get('page'));
      const isFirstRequestForPage = !requestedPages.includes(currentPage);
      requestedPages.push(currentPage);
      if (isFirstRequestForPage && (currentPage === 2 || width === 402)) {
        return route.fulfill({ status: 503, json: { error: '暫時讀取失敗' } });
      }
      return route.fulfill({ json: {
        ...sessions, meta: { current_page: currentPage, last_page: 2 },
        sessions: [currentPage === 1 ? firstLesson : { ...firstLesson, learning_record_id: 9002, student_name: '第二頁學生' }],
      } });
    });
    await page.clock.setFixedTime(new Date('2026-09-15T05:00:00Z'));
    await page.goto('/parttime-payroll-pilot-mount.html');
    await page.locator('.teacher-row').click();
    const list = page.getByRole('list', { name: '逐堂薪資明細' });
    const detail = page.locator('#payroll-sessions-701');
    const error = detail.getByRole('alert');
    const retry = name => error.getByRole('button', { name });
    if (width === 402) {
      await expect(error).toContainText('無法載入第 1 頁的堂次明細');
      await expect(detail.getByText('本月無堂次紀錄')).toHaveCount(0);
      await retry('重試第 1 頁').click();
    }
    await expect(list.getByRole('heading', { name: '測試學生甲' })).toBeVisible();
    for (const field of ['高中數學進階題型與長科目名稱驗證 · 國中 · 一對二', '2 小時', '700 + 50 = 750', '+120', 'NT$ 1,620']) {
      await expect(list.getByText(field, { exact: true })).toBeVisible();
    }
    await expect(list.getByText(/本段採用 \$700 最高時薪/)).toBeVisible();
    const paging = page.getByRole('group', { name: '堂次明細分頁' });
    await expect(paging.getByRole('button', { name: '上一頁' })).toBeDisabled();
    await paging.getByRole('button', { name: '下一頁' }).click();
    await expect(error).toContainText('無法載入第 2 頁的堂次明細');
    await expect(list.getByRole('heading', { name: '測試學生甲' })).toBeVisible();
    await expect(detail.getByText('NT$ 18,500', { exact: true })).toBeVisible();
    await expect(paging.getByText('1 / 2', { exact: true })).toBeVisible();
    await retry('重試第 2 頁').focus();
    await page.keyboard.press('Enter');
    await expect(list.getByRole('heading', { name: '第二頁學生' })).toBeVisible();
    await expect(error).toHaveCount(0);
    await expect(detail).toBeFocused();
    expect(requestedPages).toEqual(width === 402 ? [1, 1, 2, 2] : [1, 2, 2]);
    await expect(paging.getByRole('button', { name: '下一頁' })).toBeDisabled();
    await expectNoOverflowAndReachableControls(page);
    const { violations } = await new AxeBuilder({ page }).include('[aria-label="逐堂薪資明細"]')
      .include('[aria-label="堂次明細分頁"]').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
  });

  test(`ignores late lesson responses after choosing another teacher @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width, height });
    let releaseFirstTeacher;
    const held = new Promise(resolve => { releaseFirstTeacher = resolve; });
    await page.route('**/api/v1/finance/parttime-payroll/*/sessions?**', async route => {
      const request = route.request();
      const firstTeacher = new URL(request.url()).pathname.endsWith('/701/sessions');
      expect(request.method()).toBe('GET');
      if (firstTeacher) await held;
      return route.fulfill({ json: {
        ...sessions,
        sessions: [{ ...sessions.sessions[0], student_name: firstTeacher ? '舊堂次學生' : '目前堂次學生' }],
      } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html?mode=layout');
    const oldRequest = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/701/sessions'));
    await page.locator('.teacher-row').filter({ hasText: '王老師' }).click();
    await oldRequest;
    await page.locator('.teacher-row').filter({ hasText: '歐陽子安' }).click();
    const list = page.locator('#payroll-sessions-702').getByRole('list', { name: '逐堂薪資明細' });
    await expect(list.getByRole('heading', { name: '目前堂次學生' })).toBeVisible();
    const oldResponse = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/701/sessions'));
    releaseFirstTeacher();
    await oldResponse;
    await page.waitForLoadState('networkidle');
    await expect(list.getByRole('heading', { name: '目前堂次學生' })).toBeVisible();
    await expect(list.getByRole('heading', { name: '舊堂次學生' })).toHaveCount(0);
  });

  test(`keeps draft, reset and retry actions reachable in payroll settings @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.setViewportSize({ width, height });
    const baseRates = { high: 700, junior: 600, elementary: 500, tutoring: 400 };
    const defaults = { base_rates: { ...baseRates, high: 810 }, headcount_bonus: 50 };
    const writes = [];
    await page.route('**/api/v1/finance/parttime-payroll/rules**', route => {
      if (route.request().method() === 'GET') {
        return route.fulfill({ json: { base_rates: baseRates, headcount_bonus: 50, defaults } });
      }
      expect(route.request().method()).toBe('PUT');
      writes.push(route.request().postDataJSON());
      return writes.length === 1
        ? route.fulfill({ status: 503, json: { error: '合成儲存暫時失敗' } })
        : route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const trigger = page.getByRole('button', { name: '薪資計算設定' });
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: '薪資計算設定' });
    const rate = dialog.getByRole('spinbutton', { name: '高中', exact: true });
    await expect(rate).toHaveValue('700');
    await expect(rate).toHaveCSS('font-size', '19px');
    await rate.fill('777');
    await rate.press('Escape');
    await page.getByRole('alertdialog', { name: '放棄未儲存的變更？' }).getByRole('button', { name: '繼續編輯' }).click();
    await expect(rate).toHaveValue('777');
    await dialog.getByRole('button', { name: '還原預設' }).click();
    await page.getByRole('alertdialog', { name: '還原系統預設？' }).getByRole('button', { name: '確認還原' }).click();
    await expect(rate).toHaveValue('810');
    expect(writes).toEqual([]);
    await page.setViewportSize({ width, height: 560 });
    const save = dialog.getByRole('button', { name: '儲存', exact: true });
    await expect(save).toBeInViewport();
    await expect(dialog.getByRole('heading', { name: '薪資計算設定' })).toBeInViewport();
    const { violations } = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    await save.click();
    await expect(dialog.getByRole('alert')).toContainText('合成儲存暫時失敗');
    await expect(rate).toHaveValue('810');
    await save.click();
    await expect(dialog).toBeHidden();
    await expect(trigger).toBeFocused();
    expect(writes).toEqual(Array(2).fill({ branch_id: 1, base_rates: defaults.base_rates, headcount_bonus: 50 }));
  });

  test(`cannot carry old payroll settings into another campus @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width, height });
    const reads = [];
    let releaseOldRules;
    const oldRulesHeld = new Promise(resolve => { releaseOldRules = resolve; });
    await page.route('**/api/v1/finance/parttime-payroll/rules**', async route => {
      const request = route.request();
      expect(request.method()).toBe('GET');
      const branch = new URL(request.url()).searchParams.get('branch_id');
      reads.push(branch);
      if (branch === '1' && reads.length === 3) await oldRulesHeld;
      return route.fulfill({ json: {
        base_rates: { high: branch === '1' ? 700 : 820, junior: 600, elementary: 500, tutoring: 400 },
        headcount_bonus: 50,
      } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const trigger = page.getByRole('button', { name: '薪資計算設定' });
    const dialog = page.getByRole('dialog', { name: '薪資計算設定' });
    const rate = dialog.getByRole('spinbutton', { name: '高中', exact: true });
    const changeCampus = branch => page.evaluate(id => window.__setParttimePayrollBranch(id), branch);

    await trigger.click();
    await expect(rate).toHaveValue('700');
    await rate.fill('811');
    await changeCampus(2);
    await expect(dialog).toBeHidden();
    await trigger.click();
    await expect(rate).toHaveValue('820');
    await expect(dialog.getByRole('button', { name: '儲存', exact: true })).toBeDisabled();
    await dialog.getByRole('button', { name: '取消' }).click();
    await expect(dialog).toBeHidden();

    await changeCampus(1);
    const oldRequest = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/rules')
      && new URL(request.url()).searchParams.get('branch_id') === '1');
    await trigger.click();
    await expect(dialog.getByRole('status', { name: '正在載入薪資計算設定' })).toBeVisible();
    await oldRequest;
    await changeCampus(2);
    await expect(dialog).toBeHidden();
    await trigger.click();
    await expect(rate).toHaveValue('820');
    const oldResponse = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/rules')
      && new URL(response.url()).searchParams.get('branch_id') === '1');
    releaseOldRules();
    await oldResponse;
    await page.waitForLoadState('networkidle');
    await expect(rate).toHaveValue('820');
    expect(reads).toEqual(['1', '2', '1', '2']);
  });

  test(`keeps a campus payroll save ordered across a campus switch @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width, height });
    let releaseFirstSave;
    const firstSaveHeld = new Promise(resolve => { releaseFirstSave = resolve; });
    const updatedSummary = Promise.withResolvers();
    const writes = [];
    let savedRate = 700;
    await page.route('**/api/v1/finance/parttime-payroll?**', async route => {
      const branch = new URL(route.request().url()).searchParams.get('branch_id');
      const hasUpdatedRate = branch === '1' && savedRate !== 700;
      if (hasUpdatedRate) await updatedSummary.promise;
      const totalSalary = hasUpdatedRate ? 19999 : summary.total_salary;
      return route.fulfill({ json: { summary: { ...summary, total_salary: totalSalary }, teachers: [{ ...teacher, total_salary: totalSalary }] } });
    });
    await page.route('**/api/v1/finance/parttime-payroll/rules**', async route => {
      const request = route.request();
      if (request.method() === 'GET') {
        const branch = new URL(request.url()).searchParams.get('branch_id');
        return route.fulfill({ json: { base_rates: { high: branch === '1' ? savedRate : 820, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50 } });
      }
      expect(request.method()).toBe('PUT');
      const payload = request.postDataJSON();
      expect(payload.branch_id).toBe(1);
      writes.push(payload.base_rates.high);
      if (writes.length === 1) await firstSaveHeld;
      savedRate = payload.base_rates.high;
      return route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const trigger = page.getByRole('button', { name: '薪資計算設定' });
    const dialog = page.getByRole('dialog', { name: '薪資計算設定' });
    const rate = dialog.getByRole('spinbutton', { name: '高中', exact: true });
    const save = dialog.getByRole('button', { name: '儲存', exact: true });
    const payrollSummary = page.getByLabel('兼職薪資摘要');
    const lock = page.getByRole('button', { name: '鎖帳', exact: true });
    const changeCampus = branch => page.evaluate(id => window.__setParttimePayrollBranch(id), branch);
    await trigger.click();
    await rate.fill('810');
    const firstRequest = page.waitForRequest(request => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/rules'));
    await save.click();
    await firstRequest;
    await changeCampus(2);
    await expect(dialog).toBeHidden();
    await trigger.click();
    await expect(rate).toHaveValue('820');
    await changeCampus(1);
    await expect(dialog).toBeHidden();
    if (width === 402) {
      await trigger.evaluate(element => { element.dataset.beforeRemount = 'true'; });
      await page.evaluate(() => window.__remountParttimePayroll());
      await expect(page.locator('[data-before-remount]')).toHaveCount(0);
    }
    try {
      await expect(payrollSummary.getByText('NT$ 18,500', { exact: true })).toBeVisible();
      await expect(trigger).toBeDisabled();
      await expect(lock).toBeDisabled();
      await trigger.dispatchEvent('click');
      await expect(dialog).toHaveCount(0);
      releaseFirstSave();
      await expect(page.getByRole('status', { name: '正在載入兼職薪資', exact: true })).toBeVisible();
      await expect(lock).toHaveCount(0);
    } finally {
      releaseFirstSave();
      updatedSummary.resolve();
    }
    await expect(payrollSummary.getByText('NT$ 19,999', { exact: true })).toBeVisible();
    await expect(page.locator('.teacher-row:visible').getByText('NT$ 19,999', { exact: true })).toBeVisible();
    await expect(lock).toBeEnabled();
    await trigger.click();
    await expect(rate).toHaveValue('810');
    await rate.fill('915');
    await save.click();
    await expect(dialog).toBeHidden();
    expect(writes).toEqual([810, 915]);
    expect(savedRate).toBe(915);
  });

  test(`requires the selected campus payroll summary before changing settings @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width, height });
    let failBranch = true;
    await page.route('**/api/v1/finance/parttime-payroll?**', route => {
      const branch = new URL(route.request().url()).searchParams.get('branch_id');
      if (branch === '2' && failBranch) return route.fulfill({ status: 503, json: { error: '分校摘要暫時無法載入' } });
      return route.fulfill({ json: { summary: { ...summary, lock_status: branch === '2' ? 'locked' : 'draft' }, teachers: [teacher] } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const trigger = page.getByRole('button', { name: '薪資計算設定' });
    const dialog = page.getByRole('dialog', { name: '薪資計算設定' });
    await expect(trigger).toBeEnabled();
    await page.evaluate(() => window.__setParttimePayrollBranch(2));
    const error = page.getByRole('alert');
    await expect(error).toContainText('無法載入兼職薪資');
    await expect(trigger).toBeDisabled();
    await trigger.dispatchEvent('click');
    await expect(dialog).toHaveCount(0);
    failBranch = false;
    await error.getByRole('button', { name: '重試', exact: true }).click();
    await trigger.click();
    await expect(dialog.getByRole('spinbutton', { name: '高中', exact: true })).toBeDisabled();
    await expect(dialog.getByRole('button', { name: '儲存', exact: true })).toHaveCount(0);
  });

  test(`reopens only the selected campus and month with a reason in portrait @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.clock.setFixedTime(new Date('2026-09-15T05:00:00Z'));
    await page.setViewportSize({ width, height });
    const writes = [];
    let reopened = false;
    await page.route('**/api/v1/finance/parttime-payroll?**', route => {
      expect(route.request().method()).toBe('GET');
      return route.fulfill({ json: { summary: { ...summary, lock_status: reopened ? 'draft' : 'locked' }, teachers: [teacher] } });
    });
    await page.route('**/api/v1/finance/parttime-payroll/reopen', route => {
      expect(route.request().method()).toBe('POST');
      writes.push(route.request().postDataJSON());
      if (writes.length === 1) return route.fulfill({ status: 503, json: { error: '合成重開暫時失敗' } });
      reopened = true;
      return route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html?role=super_admin');
    const status = page.getByRole('region', { name: '薪資狀態' });
    const trigger = status.getByRole('button', { name: '重開', exact: true });
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: '重開月結' });
    await expect(dialog).toContainText('內湖分校・2026-09');
    const reason = dialog.getByRole('textbox', { name: '原因' });
    const confirm = dialog.getByRole('button', { name: '確認重開' });
    await expect(confirm).toBeDisabled();
    await reason.fill('合成分校一草稿');
    await page.evaluate(() => window.__setParttimePayrollBranch(2));
    await expect(dialog).toBeHidden();
    await trigger.click();
    await expect(dialog).toContainText('大安分校・2026-09');
    await expect(reason).toHaveValue('');
    await expect(reason).toHaveCSS('font-size', '19px');
    expect(writes).toEqual([]);
    await reason.fill('合成分校二重開測試');
    await page.setViewportSize({ width, height: 560 });
    await expect(confirm).toBeInViewport();
    await expect(dialog).toHaveCSS('opacity', '1');
    const { violations } = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    await confirm.click();
    await expect(dialog.getByRole('alert')).toContainText('合成重開暫時失敗');
    await expect(reason).toHaveValue('合成分校二重開測試');
    await confirm.click();
    await expect(dialog).toBeHidden();
    await expect(status.getByText('草稿', { exact: true })).toBeVisible();
    await expect(status).toBeFocused();
    expect(writes).toEqual(Array(2).fill({ month: '2026-09', branch_id: 2, reason: '合成分校二重開測試' }));
  });

  test(`binds portrait teacher rate edits and restoration to their campus and effective date @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.clock.setFixedTime(new Date('2026-09-15T05:00:00Z'));
    await page.setViewportSize({ width, height });
    const reads = [];
    const writes = [];
    await page.route('**/api/v1/finance/parttime-payroll/teacher-rules**', route => {
      const request = route.request();
      const params = new URL(request.url()).searchParams;
      if (request.method() === 'GET') {
        reads.push([params.get('branch_id'), params.get('teacher_id')]);
        return route.fulfill({ json: {
          has_override: true, base_rates: { high: params.get('branch_id') === '1' ? 700 : 810, junior: 600, elementary: 500, tutoring: 400 },
          headcount_bonus: 50, history: [{ id: 5, effective_from: '2026-08-01', use_branch_default: false }],
        } });
      }
      if (request.method() === 'PUT') {
        writes.push({ method: 'PUT', ...request.postDataJSON() });
        if (writes.length === 1) return route.fulfill({ status: 503, json: { error: '合成費率暫時無法儲存' } });
      } else {
        expect(request.method()).toBe('DELETE');
        writes.push({ method: 'DELETE', ...request.postDataJSON() });
      }
      return route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const teacherRow = page.locator('#payroll-teacher-701');
    const openRates = async () => {
      await teacherRow.click();
      await page.getByRole('button', { name: '個別費率', exact: true }).click();
    };
    const dialog = page.getByRole('dialog', { name: '個別費率設定' });
    const date = dialog.getByLabel('生效日');
    const rate = dialog.getByRole('spinbutton', { name: '高中', exact: true });
    await openRates();
    await expect(date).toHaveValue('2026-09-01');
    await expect(rate).toHaveValue('700');
    await rate.fill('777');
    await page.evaluate(() => window.__setParttimePayrollBranch(2));
    await expect(dialog).toBeHidden();
    expect(writes).toEqual([]);

    await openRates();
    await expect(rate).toHaveValue('810');
    await expect(rate).toHaveCSS('font-size', '19px');
    await expect(dialog.getByText('2026-08-01', { exact: true })).toBeVisible();
    const save = dialog.getByRole('button', { name: '儲存個別費率' });
    const restoreTrigger = dialog.getByRole('button', { name: '恢復分校預設', exact: true });
    await date.fill('');
    await expect(date).toHaveAttribute('aria-invalid', 'true');
    await expect(date).toHaveAccessibleDescription(/請選擇有效的生效日/);
    await expect(save).toBeDisabled();
    await expect(restoreTrigger).toBeDisabled();
    await expect(dialog.getByText('2026-08-01', { exact: true })).toBeVisible();
    expect(writes).toEqual([]);
    await date.fill('2026-09-02');
    await expect(date).not.toHaveAttribute('aria-invalid', 'true');
    await rate.fill('820');
    await page.setViewportSize({ width, height: 560 });
    await expect(save).toBeInViewport();
    const { violations } = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    await save.click();
    await expect(dialog.getByRole('alert')).toContainText('合成費率暫時無法儲存');
    await expect(rate).toHaveValue('820');
    await save.click();
    await expect(dialog).toBeHidden();
    await expect(teacherRow).toBeFocused();

    await openRates();
    await expect(date).toHaveValue('2026-09-01');
    await restoreTrigger.click();
    const restore = page.getByRole('alertdialog', { name: '恢復此老師的分校預設費率？' });
    await expect(restore).toContainText('2026-09-01');
    expect(writes).toHaveLength(2);
    await restore.getByRole('button', { name: '恢復分校預設', exact: true }).click();
    await expect(dialog).toBeHidden();
    await expect(teacherRow).toBeFocused();
    const savePayload = { method: 'PUT', branch_id: 2, teacher_id: 701, base_rates: { high: 820, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50, effective_from: '2026-09-02' };
    expect(writes).toEqual([savePayload, savePayload, { method: 'DELETE', branch_id: 2, teacher_id: 701, effective_from: '2026-09-01' }]);
    expect(reads).toEqual([['1', '701'], ['2', '701'], ['2', '701']]);
  });

  test(`orders teacher rate saves across campus switches and remounts @${width}`, async ({ page }) => {
    await installParttimePayrollMock(page);
    await page.setViewportSize({ width, height });
    const finishFirst = Promise.withResolvers();
    const finishSummary = Promise.withResolvers();
    const fetchingSavedSummary = Promise.withResolvers();
    const writes = [];
    let savedRate = 700;
    await page.route('**/api/v1/finance/parttime-payroll?**', async route => {
      const branchId = new URL(route.request().url()).searchParams.get('branch_id');
      const total = branchId === '1' && savedRate !== 700 ? 19999 : 18500;
      if (total === 19999 && writes.length === 1) {
        fetchingSavedSummary.resolve();
        await finishSummary.promise;
      }
      return route.fulfill({ json: {
        summary: { ...summary, total_salary: total },
        teachers: [{ ...teacher, total_salary: total }],
      } });
    });
    await page.route('**/api/v1/finance/parttime-payroll/teacher-rules**', async route => {
      const request = route.request();
      const params = new URL(request.url()).searchParams;
      if (request.method() === 'GET') {
        return route.fulfill({ json: { has_override: true, base_rates: { high: params.get('branch_id') === '1' ? savedRate : 820, junior: 600, elementary: 500, tutoring: 400 }, headcount_bonus: 50 } });
      }
      expect(request.method()).toBe('PUT');
      const payload = request.postDataJSON();
      expect(payload.branch_id).toBe(1);
      expect(payload.teacher_id).toBe(701);
      writes.push(payload.base_rates.high);
      if (writes.length === 1) await finishFirst.promise;
      savedRate = payload.base_rates.high;
      return route.fulfill({ json: { ok: true } });
    });
    await page.goto('/parttime-payroll-pilot-mount.html');
    const teacherRow = page.locator('#payroll-teacher-701');
    const trigger = page.getByRole('button', { name: '個別費率', exact: true });
    const dialog = page.getByRole('dialog', { name: '個別費率設定' });
    const rate = dialog.getByRole('spinbutton', { name: '高中', exact: true });
    const save = dialog.getByRole('button', { name: '儲存個別費率' });
    const lock = page.getByRole('button', { name: '鎖帳', exact: true });
    const changeCampus = branch => page.evaluate(id => window.__setParttimePayrollBranch(id), branch);

    await teacherRow.click();
    await trigger.click();
    await rate.fill('810');
    const firstRequest = page.waitForRequest(request => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/teacher-rules'));
    await save.click();
    await firstRequest;
    try {
      await changeCampus(2);
      await expect(dialog).toBeHidden();
      await expect(lock).toBeEnabled();
      await teacherRow.click();
      await trigger.click();
      await expect(rate).toHaveValue('820');

      await changeCampus(1);
      await expect(dialog).toBeHidden();
      if (width === 402) {
        await teacherRow.evaluate(element => { element.dataset.beforeRemount = 'true'; });
        await page.evaluate(() => window.__remountParttimePayroll());
        await expect(page.locator('[data-before-remount]')).toHaveCount(0);
      }
      await teacherRow.click();
      await expect(trigger).toBeDisabled();
      await expect(lock).toBeDisabled({ timeout: 3000 });
      await lock.dispatchEvent('click');
      await expect(page.getByRole('alertdialog', { name: '鎖定這個月的兼職薪資？' })).toHaveCount(0);
      await trigger.dispatchEvent('click');
      await expect(dialog).toHaveCount(0);
      finishFirst.resolve();
      await fetchingSavedSummary.promise;
      await expect(lock).toHaveCount(0);
    } finally {
      finishFirst.resolve();
      finishSummary.resolve();
    }
    const payrollSummary = page.getByLabel('兼職薪資摘要');
    await expect(payrollSummary.getByText('NT$ 19,999', { exact: true })).toBeVisible();
    await expect(teacherRow.getByText('NT$ 19,999', { exact: true })).toBeVisible();
    await expect(lock).toBeEnabled();
    if (await teacherRow.getAttribute('aria-expanded') === 'false') await teacherRow.click();
    await trigger.click();
    await expect(rate).toHaveValue('810');
    await rate.fill('915');
    await save.click();
    await expect(dialog).toBeHidden();
    expect(writes).toEqual([810, 915]);
    expect(savedRate).toBe(915);
  });
}
