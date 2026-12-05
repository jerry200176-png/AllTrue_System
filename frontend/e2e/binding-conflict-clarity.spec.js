// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import AxeBuilder from '@axe-core/playwright';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

// #4989: 衝突審查 on the shadcn-vue template. Mounts the real Vue page on the pilot fixture with a mocked API
// (fake data only); it never runs against a deployed site.
test.skip(Boolean(process.env.SMOKE_BASE_URL), 'Pilot visual matrix runs in the UI-foundation build job.');

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.BINDING_CONFLICT_SHOT_DIR
  || path.resolve(__dirname, '../test-results/binding-conflict-clarity');
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];

const conflicts = [
  {
    id: 7, student_id: 7, student_name: '測試學生甲', campus_count: 2,
    bindings: [
      { id: 11, campus_id: 1, campus_name: '測試分校甲', line_user_id_masked: 'U1111111…aaaa', bound_at: '2026-10-01T12:00:00+08:00' },
      { id: 12, campus_id: 2, campus_name: '測試分校乙', line_user_id_masked: 'U2222222…bbbb', bound_at: '2026-10-02T12:00:00+08:00' },
    ],
  },
  {
    id: 8, student_id: 8, student_name: '測試學生乙', campus_count: 1,
    bindings: [
      { id: 21, campus_id: 1, campus_name: '測試分校甲', line_user_id_masked: 'U3333333…cccc', bound_at: '2026-10-03T12:00:00+08:00' },
      { id: 22, campus_id: 1, campus_name: '測試分校甲', line_user_id_masked: 'U4444444…dddd', bound_at: '2026-10-04T12:00:00+08:00' },
    ],
  },
];
const longConflict = {
  ...conflicts[0],
  student_name: '超長中文學生姓名驗證手機折行與操作仍可達',
  bindings: conflicts[0].bindings.map((b) => ({ ...b, campus_name: `${b.campus_name}很長的分校名稱用來確認自然折行` })),
};

/** Mocks the two endpoints of the page. `state.resolve` decides the answer of the POST. */
async function installMock(page, state = {}) {
  const calls = { reads: [], writes: [], releaseLoading: null };
  await page.addInitScript(() => { window.__bindingConflictRetryAllowed = false; });
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (!url.pathname.startsWith('/api/v1/bindings/conflicts')) return route.fulfill({ json: { data: [] } });
    if (request.method() !== 'GET') {
      calls.writes.push({ method: request.method(), path: url.pathname, body: request.postDataJSON() });
      if (state.resolve === 'refuse') return route.fulfill({ status: 422, json: { message: '測試：此衝突已由他人處理' } });
      return route.fulfill({ json: { message: 'ok', result: {} } });
    }
    calls.reads.push(`${url.pathname}${url.search}`);
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await new Promise(resolve => { calls.releaseLoading = resolve; });
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__bindingConflictRetryAllowed))) {
      return route.fulfill({ status: 503, json: { message: '測試：伺服器忙碌中' } });
    }
    const data = mode === 'empty' ? [] : mode === 'long' ? [longConflict] : conflicts;
    return route.fulfill({ json: { conflicts: data } });
  });
  return calls;
}
const open = (page, mode = 'normal', role = 'super_admin') => page.goto(`/pilot-mount.html?page=binding-conflicts&role=${role}&mode=${mode}`);

test.describe('Binding conflict review clarity browser verification', () => {
  test('uses mobile cards and desktop table with reachable controls', async ({ page }) => {
    await installMock(page);
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));

    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await open(page);
      await expect(page.getByRole('heading', { name: '衝突審查', level: 2 })).toBeVisible();
      await expect(page.getByRole('button', { name: '重新整理' })).toBeVisible();
      await expect(page.getByTestId('binding-conflicts-count')).toHaveText('待審衝突 2 筆');
      if (viewport.width <= 720) {
        await expect(page.locator('.bcrp-mobile-list')).toBeVisible();
        await expect(page.locator('.bcrp-mobile-card')).toHaveCount(2);
        await expect(page.locator('.bcrp-table-wrap')).toBeHidden();
      } else {
        await expect(page.locator('.bcrp-table')).toBeVisible();
        await expect(page.locator('.bcrp-table tbody tr')).toHaveCount(2);
        await expect(page.locator('.bcrp-mobile-list')).toBeHidden();
      }
      const controls = await page.locator('button, select').evaluateAll((nodes) => nodes.filter((node) => {
        const rect = node.getBoundingClientRect();
        const style = getComputedStyle(node);
        return rect.width > 0 && rect.height > 0 && style.visibility !== 'hidden';
      }).map((node) => ({ height: node.getBoundingClientRect().height })));
      expect(controls).toHaveLength(viewport.width <= 720 ? 6 : 8);
      expect(controls.filter((control) => control.height < 44)).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
    }
    expect(consoleErrors).toEqual([]);
    expect(failedRequests).toEqual([]);
  });

  test('loading, empty and error states remain recoverable', async ({ page }) => {
    const calls = await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'loading');
    try {
      await expect.poll(() => calls.releaseLoading !== null).toBe(true);
      await expect(page.locator('[data-testid="binding-conflicts-loading"][role="status"]')).toBeVisible();
    } finally {
      calls.releaseLoading?.();
    }
    await expect(page.locator('.bcrp-mobile-card').first()).toContainText('測試學生甲');

    await open(page, 'empty');
    await expect(page.getByRole('heading', { name: '無待審衝突', level: 3 })).toBeVisible();
    await expect(page.getByText('目前沒有同一學生綁定多個 LINE 帳號的衝突案件。')).toBeVisible();
    await expect(page.getByTestId('binding-conflicts-count')).toHaveText('待審衝突 0 筆');

    await open(page, 'error');
    const error = page.getByRole('alert');
    await expect(error).toContainText('無法載入衝突清單');
    await expect(error).toContainText('測試：伺服器忙碌中');
    await page.evaluate(() => { window.__bindingConflictRetryAllowed = true; });
    await error.getByRole('button', { name: '重試' }).click();
    await expect(page.locator('.bcrp-mobile-card').first()).toContainText('測試學生甲');
  });

  test('exactly one of the card list and the table shows on both sides of the breakpoint', async ({ page }) => {
    await installMock(page);
    for (const [width, cards] of [[719, true], [720, false], [721, false]]) {
      await page.setViewportSize({ width, height: 900 });
      await open(page);
      await expect(page.locator(cards ? '.bcrp-mobile-card' : '.bcrp-table tbody tr')).toHaveCount(2);
      await expect(page.locator(cards ? '.bcrp-mobile-list' : '.bcrp-table-wrap')).toBeVisible();
      await expect(page.locator(cards ? '.bcrp-table-wrap' : '.bcrp-mobile-list')).toBeHidden();
    }
  });

  test('long Chinese content remains usable at mobile width', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 'long');
    await expect(page.locator('.bcrp-mobile-card').first()).toContainText('超長中文學生姓名');
    await expect(page.getByRole('button', { name: /保留此側：超長中文.*U2222222/ })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
  });

  for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
    test(`shows the selected account's own campus and restores focus in portrait @${viewport.width}`, async ({ page }) => {
      const calls = await installMock(page);
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.setViewportSize(viewport);
      await open(page, 'long');
      const campus = page.getByRole('combobox', { name: '分校' });
      const fitsNativeText = await campus.evaluate(control => {
        const natural = control.cloneNode(true);
        Object.assign(natural.style, { position: 'absolute', visibility: 'hidden', height: 'auto', minHeight: '0' });
        control.after(natural);
        const fits = control.offsetHeight >= natural.offsetHeight;
        natural.remove();
        return fits;
      });
      expect(fitsNativeText).toBe(true);
      const card = page.locator('.bcrp-mobile-card');
      const accounts = card.getByRole('list', { name: '綁定的 LINE 帳號' }).getByRole('listitem');
      const secondCampus = longConflict.bindings[1].campus_name;
      await expect(accounts.nth(0)).toContainText(longConflict.bindings[0].campus_name);
      await expect(accounts.nth(1)).toContainText(secondCampus);
      await expect(accounts.nth(1)).toContainText('2026-10-02');
      const trigger = accounts.nth(1).getByRole('button', { name: /保留此側/ });
      await trigger.click();
      const confirm = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
      await expect(confirm).toContainText(secondCampus);
      await expect(confirm).toContainText('2026-10-02');
      await expect(confirm).not.toContainText(longConflict.bindings[0].campus_name);
      await expect(confirm.getByRole('button', { name: '取消' })).toBeFocused();
      for (const name of ['取消', '確認保留']) {
        expect(await confirm.getByRole('button', { name }).evaluate(button => button.offsetHeight)).toBeGreaterThanOrEqual(44);
      }
      expect(await confirm.evaluate(dialog => dialog.scrollWidth <= dialog.clientWidth + 1)).toBe(true);
      if (viewport.width === 390) await confirm.getByRole('button', { name: '取消' }).click();
      else await page.keyboard.press('Escape');
      await expect(confirm).toBeHidden();
      await expect(trigger).toBeFocused();
      expect(calls.writes).toEqual([]);
    });
  }

  test('the campus filter is locked for a director and reloads for a super admin', async ({ page }) => {
    const calls = await installMock(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await open(page, 'normal', 'director');
    const filter = page.getByRole('group', { name: '衝突篩選' }).getByLabel('分校');
    await expect(filter).toBeDisabled();
    await expect(filter.locator('option:checked')).toHaveText('內湖分校');
    await expect(page.locator('.bcrp-table tbody tr')).toHaveCount(2);
    expect(calls.reads).toEqual(['/api/v1/bindings/conflicts?campus_id=1']);
    await expect(page.getByRole('button', { name: '解除此綁定：測試學生甲 U1111111…aaaa' })).toBeVisible();

    calls.reads.length = 0;
    await open(page, 'normal', 'super_admin');
    await expect(page.locator('.bcrp-table tbody tr')).toHaveCount(2);
    await expect(filter).toBeEnabled();
    await filter.selectOption({ index: 1 });
    await expect.poll(() => calls.reads.length).toBe(2);
    expect(calls.reads[0]).toBe('/api/v1/bindings/conflicts');
    expect(calls.reads[1]).toMatch(/^\/api\/v1\/bindings\/conflicts\?campus_id=\d+$/);
  });

  test('a late campus response cannot replace the selected campus in portrait', async ({ page }) => {
    const calls = await installMock(page);
    await page.setViewportSize({ width: 402, height: 874 });
    const firstRequested = Promise.withResolvers();
    const releaseFirst = Promise.withResolvers();
    await page.route(/\/api\/v1\/bindings\/conflicts\?campus_id=\d+$/, async route => {
      const campus = new URL(route.request().url()).searchParams.get('campus_id');
      if (campus === '1') {
        firstRequested.resolve();
        await releaseFirst.promise;
      }
      return route.fulfill({ json: { conflicts: campus === '1' ? [conflicts[0]] : [conflicts[1]] } });
    });
    await open(page);
    const filter = page.getByRole('combobox', { name: '分校' });
    const cards = page.locator('.bcrp-mobile-card');
    await expect(cards).toHaveCount(2);
    try {
      await filter.selectOption('1');
      await firstRequested.promise;
      await filter.selectOption('2');
      await expect(cards).toHaveCount(1);
      await expect(cards).toContainText('測試學生乙');
      const lateResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('campus_id') === '1');
      releaseFirst.resolve();
      await lateResponse;
      await page.waitForLoadState('networkidle');
      await expect(filter).toHaveValue('2');
      await expect(cards).toContainText('測試學生乙');
      await expect(cards).not.toContainText('測試學生甲');
    } finally {
      releaseFirst.resolve();
    }
    const action = cards.getByRole('button', { name: /保留此側/ }).first();
    await action.click();
    const dialog = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
    await expect(dialog).toContainText('測試學生乙');
    // The shell can change the campus while the confirmation itself traps focus.
    await page.locator('#bcrp-campus').evaluate(select => {
      select.value = '1';
      select.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await expect(dialog).toBeHidden();
    await expect(cards).toContainText('測試學生甲');
    expect(calls.writes).toEqual([]);
  });

  test('returning to the conflict tab keeps an in-flight action locked', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.addInitScript(() => sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token'));
    const response = Promise.withResolvers();
    const writes = [];
    let resolved = false;
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      const endpoint = new URL(request.url()).pathname;
      if (endpoint.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'director', name: '合成主任', campuses: [1] } });
      if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) return route.fulfill({ json: [{ id: 1, name: '內湖分校' }] });
      if (endpoint.endsWith('/bindings/conflicts')) return route.fulfill({ json: { conflicts: resolved ? [] : [conflicts[0]] } });
      if (endpoint.endsWith('/bindings/conflicts/7/resolve')) {
        writes.push(request.postDataJSON());
        await response.promise;
        resolved = true;
        return route.fulfill({ json: { result: {} } });
      }
      return route.fulfill({ json: { data: [] } });
    });

    await page.goto('/pilot-mount.html?page=app&app_page=binding-health');
    const tabs = page.getByRole('navigation', { name: '設定分頁', exact: true });
    await tabs.getByRole('button', { name: '綁定衝突審查', exact: true }).click();
    const root = page.getByTestId('binding-conflicts-page');
    const action = root.getByRole('button', { name: /解除此綁定：測試學生甲 U1111111/ });
    await action.click();
    const dialog = page.getByRole('alertdialog', { name: '解除此綁定', exact: true });
    await dialog.getByRole('button', { name: '確認解除', exact: true }).click();
    try {
      await expect.poll(() => writes.length).toBe(1);
      await page.goBack();
      await expect(root).toHaveCount(0);
      await page.goForward();
      await expect(action).toBeDisabled();
    } finally {
      response.resolve();
    }
    await expect(root.getByRole('heading', { name: '無待審衝突', exact: true })).toBeVisible();
    expect(writes).toEqual([{ action: 'delete', binding_id: 11 }]);
  });

  test('another campus can resolve a different conflict while the original request is pending', async ({ page }) => {
    const calls = await installMock(page);
    await page.setViewportSize({ width: 402, height: 874 });
    const oldWriteStarted = Promise.withResolvers();
    const releaseOldWrite = Promise.withResolvers();
    const writes = [];
    let oldWriteCompleted = false;
    await page.route('**/api/v1/bindings/conflicts/*/resolve', async route => {
      const request = route.request();
      writes.push({ url: new URL(request.url()).pathname, body: request.postDataJSON() });
      if (writes.length === 1) {
        oldWriteStarted.resolve();
        await releaseOldWrite.promise;
        oldWriteCompleted = true;
      }
      return route.fulfill({ json: { message: 'ok', result: {} } });
    });
    await page.route('**/api/v1/bindings/conflicts?campus_id=2', route => route.fulfill({
      json: { conflicts: oldWriteCompleted ? [conflicts[1]] : conflicts },
    }));
    await open(page);
    const dialog = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
    const confirm = dialog.getByRole('button', { name: '確認保留' });
    const oldAction = page.getByRole('button', { name: /保留此側：測試學生甲 U1111111/ });
    try {
      await oldAction.click();
      await confirm.click();
      await oldWriteStarted.promise;
      await page.locator('#bcrp-campus').evaluate(select => {
        select.value = '2';
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      await expect(dialog).toBeHidden();
      await expect(page.locator('.bcrp-mobile-card').filter({ hasText: '測試學生乙' })).toBeVisible();
      await expect(oldAction).toBeDisabled();
      await page.getByRole('button', { name: /保留此側：測試學生乙 U3333333/ }).click();
      await expect(dialog).toContainText('測試學生乙', { timeout: 3000 });
      await confirm.click();
      await expect(dialog).toBeHidden();
      expect(writes).toEqual([
        { url: '/api/v1/bindings/conflicts/7/resolve', body: { action: 'keep', binding_id: 11 } },
        { url: '/api/v1/bindings/conflicts/8/resolve', body: { action: 'keep', binding_id: 21 } },
      ]);
    } finally {
      releaseOldWrite.resolve();
    }
    await expect(oldAction).toHaveCount(0);
    expect(calls.writes).toEqual([]);
  });

  test('a successful change also invalidates an in-flight read for a different campus', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 402, height: 874 });
    const postStarted = Promise.withResolvers();
    const releasePost = Promise.withResolvers();
    const firstReadStarted = Promise.withResolvers();
    const releaseFirstRead = Promise.withResolvers();
    let scopedReads = 0;
    await page.route('**/api/v1/bindings/conflicts/7/resolve', async route => {
      postStarted.resolve();
      await releasePost.promise;
      return route.fulfill({ json: { message: 'ok', result: {} } });
    });
    await page.route('**/api/v1/bindings/conflicts?campus_id=2', async route => {
      scopedReads++;
      if (scopedReads === 1) {
        firstReadStarted.resolve();
        await releaseFirstRead.promise;
        return route.fulfill({ json: { conflicts } });
      }
      return route.fulfill({ json: { conflicts: [conflicts[1]] } });
    });
    await open(page);
    const dialog = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
    try {
      await page.getByRole('button', { name: /保留此側：測試學生甲 U1111111/ }).click();
      await dialog.getByRole('button', { name: '確認保留' }).click();
      await postStarted.promise;
      await page.locator('#bcrp-campus').evaluate(select => {
        select.value = '2';
        select.dispatchEvent(new Event('change', { bubbles: true }));
      });
      await firstReadStarted.promise;
      releasePost.resolve();
      await expect.poll(() => scopedReads, { timeout: 5000 }).toBe(2);
      const staleResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('campus_id') === '2');
      releaseFirstRead.resolve();
      await staleResponse;
      await page.waitForLoadState('networkidle');
      await expect(page.locator('.bcrp-mobile-card')).toHaveCount(1);
      await expect(page.locator('.bcrp-mobile-card')).toContainText('測試學生乙');
      await expect(page.getByRole('button', { name: /保留此側：測試學生甲/ })).toHaveCount(0);
    } finally {
      releasePost.resolve();
      releaseFirstRead.resolve();
    }
  });

  test('the confirm starts on 取消, sends one request, and a refused request is announced on that student', async ({ page }) => {
    const state = { resolve: 'refuse' };
    const calls = await installMock(page, state);
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page);
    await page.getByRole('button', { name: '保留此側：測試學生甲 U2222222…bbbb' }).locator('visible=true').click();
    const confirm = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
    await expect(confirm).toBeVisible();
    await expect(confirm).toContainText('學生 測試學生甲 綁定了 2 個 LINE 帳號。確認保留 U2222222…bbbb，並解除其他綁定嗎？');
    await expect(confirm.getByRole('button', { name: '取消' })).toBeFocused();
    // 取消 and Escape send nothing.
    await confirm.getByRole('button', { name: '取消' }).click();
    await expect(confirm).toBeHidden();
    expect(calls.writes).toEqual([]);

    await page.getByRole('button', { name: '保留此側：測試學生甲 U2222222…bbbb' }).locator('visible=true').click();
    await confirm.getByRole('button', { name: '確認保留' }).click();
    // Refused: the dialog closes and the reason shows on that student's card, as an alert, in view.
    await expect(confirm).toBeHidden();
    const reason = page.getByTestId('binding-conflicts-resolve-error').locator('visible=true');
    await expect(reason).toHaveCount(1);
    await expect(reason).toHaveText('測試：此衝突已由他人處理');
    await expect(reason).toHaveAttribute('role', 'alert');
    await expect(reason).toBeInViewport();
    await expect(page.locator('.bcrp-mobile-card').first().getByRole('alert')).toHaveText('測試：此衝突已由他人處理');
    await expect(page.locator('.bcrp-mobile-card').nth(1).getByRole('alert')).toHaveCount(0);
    expect(calls.writes).toEqual([{ method: 'POST', path: '/api/v1/bindings/conflicts/7/resolve', body: { action: 'keep', binding_id: 12 } }]);

    // The retry succeeds: the reason goes away, the dialog closes and the list is read again.
    state.resolve = 'ok';
    const readsBefore = calls.reads.length;
    await page.getByRole('button', { name: '保留此側：測試學生甲 U2222222…bbbb' }).locator('visible=true').click();
    await expect(reason).toHaveCount(0);
    await confirm.getByRole('button', { name: '確認保留' }).click();
    await expect(confirm).toBeHidden();
    await expect.poll(() => calls.reads.length).toBe(readsBefore + 1);
    expect(calls.writes).toHaveLength(2);
  });
});

// #4989: WCAG A/AA scan with rows shown, with the confirm open, and with the refusal reason shown
// (the shared axe spec only sees the empty state).
for (const viewport of [viewports[0], viewports[3]]) {
  test(`binding conflict review has no axe violations with rows, the confirm and its error state @${viewport.name}`, async ({ page }) => {
    await installMock(page, { resolve: 'refuse' });
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await open(page);
    await expect(page.locator(viewport.width <= 720 ? '.bcrp-mobile-card' : '.bcrp-table tbody tr')).toHaveCount(2);
    const scan = async () => (await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze())
      .violations.map((v) => `${v.id}: ${v.nodes.map((n) => n.target.join(' ')).join(' | ')}`);
    expect(await scan()).toEqual([]);
    await page.getByRole('button', { name: '保留此側：測試學生乙 U3333333…cccc' }).locator('visible=true').click();
    const confirm = page.getByRole('alertdialog', { name: '保留綁定並解除另一側' });
    await expect(confirm).toHaveCSS('opacity', '1');
    expect(await scan()).toEqual([]);
    await confirm.getByRole('button', { name: '確認保留' }).click();
    await expect(confirm).toHaveCount(0);
    const reason = page.getByRole('alert').locator('visible=true');
    await expect(reason).toHaveText('測試：此衝突已由他人處理');
    await expect(reason).toHaveAttribute('data-testid', 'binding-conflicts-resolve-error');
    expect(await scan()).toEqual([]);

    await open(page, 'error');
    await expect(page.getByRole('alert')).toContainText('無法載入衝突清單');
    expect(await scan()).toEqual([]);
  });
}
