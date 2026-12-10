import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
const fixture = '/overlay-layout.html';
const dialog = '[data-slot="dialog-content"]';
const alert = '[role="alertdialog"]';
const footer = '[data-slot="dialog-footer"]';
const rect = (l) => l.evaluate((el) => {
  const r = el.getBoundingClientRect();
  return { x: r.x, y: r.y, right: r.right, bottom: r.bottom, width: r.width, height: r.height };
});
const settled = (l) => l.evaluate(async (el) => {
  await Promise.all(el.getAnimations({ subtree: true }).map((animation) => animation.finished));
});
test.beforeEach(async ({ page }) => {
  await page.route('**/*', (route) => new URL(route.request().url()).hostname === '127.0.0.1'
    ? route.continue() : route.abort());
});
const z = (l) => l.evaluate((el) => +getComputedStyle(el).zIndex);

test('an operation notice can be dismissed above a focused form', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`${fixture}?notify`);
  await page.getByRole('button', { name: '開啟表單', exact: true }).click();
  const panel = page.locator(dialog);
  const submit = panel.getByRole('button', { name: '儲存', exact: true });
  await submit.click();
  const toast = page.locator('[data-slot="app-toast"]');
  await expect(toast).toContainText('請核對目前欄位後再試一次。');
  expect(await z(page.locator('.app-toast-stack'))).toBeGreaterThan(await z(panel));
  const close = toast.locator('button[aria-label="關閉通知"]');
  await expect(close).toBeInViewport();
  await close.click();
  await expect(toast).toHaveCount(0);
  await expect(panel).toBeVisible();
  await submit.focus();
  await expect(submit).toBeFocused();
});

for (const viewport of [{ width: 1280, height: 900 }, { width: 390, height: 844 }, { width: 375, height: 480 }]) {
  test.describe(`${viewport.width}x${viewport.height}`, () => {
    test.use({ viewport, isMobile: viewport.width < 640, hasTouch: viewport.width < 640 });
    test('bounded three-row form, body-only scroll, sticky footer and keyboard navigation', async ({ page }, info) => {
      await page.goto(fixture);
      await page.getByRole('button', { name: '開啟表單', exact: true }).click();
      const panel = page.locator(dialog), foot = panel.locator(footer);
      await expect(page.locator('#field-1')).toBeFocused();
      await settled(panel);
      await page.screenshot({ path: info.outputPath('form-open.png') });
      const layout = await panel.evaluate((el) => ({
        display: getComputedStyle(el).display,
        rows: getComputedStyle(el).gridTemplateRows.split(' ').length,
        maxHeight: parseFloat(getComputedStyle(el).maxHeight),
      }));
      expect(layout.display).toBe('grid');
      expect(layout.rows).toBe(3);
      expect(layout.maxHeight).toBeCloseTo(viewport.height * 0.9, 0);
      const bounds = await rect(panel), before = await rect(foot);
      expect(before.bottom).toBeCloseTo(bounds.bottom - 1, 0);
      expect(bounds.height).toBeLessThanOrEqual(viewport.height * 0.9 + 1);
      expect(bounds.y).toBeGreaterThanOrEqual(0);
      expect(bounds.bottom).toBeLessThanOrEqual(viewport.height);
      expect(bounds.x).toBeGreaterThanOrEqual(0);
      expect(bounds.right).toBeLessThanOrEqual(viewport.width);
      await expect(foot).toHaveCSS('position', 'sticky');
      const body = panel.locator('form > div').nth(1);
      await expect(body).toHaveCSS('overflow-y', 'auto');
      expect((await rect(body)).bottom).toBeLessThanOrEqual(before.y + 1);
      await body.evaluate((el) => { el.scrollTop = el.scrollHeight; });
      expect(await body.evaluate((el) => el.scrollTop)).toBeGreaterThan(0);
      expect((await rect(foot)).y).toBeCloseTo(before.y, 0);
      await expect(page.locator('#field-30')).toBeInViewport();
      await page.screenshot({ path: info.outputPath('form-scrolled.png') });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
      expect(await page.evaluate(() => scrollY)).toBe(0);
      await page.locator('#field-1').focus();
      for (let i = 0; i < 29; i++) await page.keyboard.press('Tab');
      await expect(page.locator('#field-30')).toBeFocused();
      await expect(page.locator('#field-30')).toBeInViewport();
      await page.keyboard.press('Tab');
      await expect(foot.getByRole('button', { name: '取消', exact: true })).toBeFocused();
      await page.keyboard.press('Tab');
      await expect(foot.getByRole('button', { name: '儲存', exact: true })).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(page.getByTestId('submitted')).toHaveText('1');
      for (let i = 0; i < 3; i++) await page.keyboard.press('Tab');
      expect(await panel.evaluate((el) => el.contains(document.activeElement))).toBe(true);
      await page.screenshot({ path: info.outputPath('form.png') });
      await page.keyboard.press('Escape');
      await expect(panel).toHaveCount(0);
    });
    test('dirty confirmation stacks above form, defaults to safe focus and restores editing', async ({ page }) => {
      await page.goto(`${fixture}?dirty`);
      await page.getByRole('button', { name: '開啟表單', exact: true }).click();
      await expect(page.locator('#field-1')).toBeFocused();
      await page.keyboard.press('Escape');
      const confirm = page.locator(alert), safe = confirm.getByRole('button', { name: '繼續編輯' });
      await expect(safe).toBeFocused();
      expect(await z(confirm)).toBeGreaterThan(await z(page.locator(dialog)));
      await page.keyboard.press('Shift+Tab');
      expect(await confirm.evaluate((el) => el.contains(document.activeElement))).toBe(true);
      await safe.click();
      await expect(confirm).toHaveCount(0);
      await expect(page.locator('#field-1')).toBeFocused();
      await page.keyboard.press('Escape');
      await page.locator(alert).getByRole('button', { name: '放棄變更', exact: true }).click();
      await expect(page.locator(dialog)).toHaveCount(0);
    });
    for (const kind of ['舊視窗', '詳情']) {
      test(`shared confirmation above ${kind} settles promise and restores focus`, async ({ page }) => {
        await page.goto(fixture);
        await page.getByRole('button', { name: `開啟${kind}`, exact: true }).click();
        const opener = page.getByRole('button', { name: `${kind}內確認`, exact: true });
        if (kind === '詳情') {
          const sheet = page.locator('[data-slot="sheet-content"]');
          await settled(sheet);
          expect((await rect(sheet)).width).toBeCloseTo(viewport.width < 640 ? viewport.width : 512, 0);
        }
        await opener.click();
        const confirm = page.locator(alert);
        await expect(confirm.getByRole('button', { name: '取消', exact: true })).toBeFocused();
        const below = page.locator(kind === '舊視窗' ? '.modal-overlay' : '[data-slot="sheet-content"]');
        expect(await z(confirm)).toBeGreaterThan(await z(below));
        const b = await rect(confirm.getByRole('button', { name: '繼續', exact: true }));
        expect(await page.evaluate(({ x, y }) => !!document.elementFromPoint(x, y)?.closest('[role="alertdialog"]'),
          { x: b.x + b.width / 2, y: b.y + b.height / 2 })).toBe(true);
        await confirm.getByRole('button', { name: '取消', exact: true }).click();
        await expect(page.getByTestId('result')).toHaveText('false');
        await expect(opener).toBeFocused();
        await opener.click();
        await confirm.getByRole('button', { name: '繼續', exact: true }).click();
        await expect(page.getByTestId('result')).toHaveText('true');
        await expect(opener).toBeFocused();
      });
    }
  });
}

// #5094: fixed header/footer can consume the entire body at short heights or enlarged text.
for (const scenario of [{ height: 480, rootSize: 32 }, { height: 240, rootSize: 16 }]) {
  test(`cramped 320x${scenario.height} root${scenario.rootSize}px keeps every field and action reachable`, async ({ page }, info) => {
    await page.setViewportSize({ width: 320, height: scenario.height });
    await page.goto(fixture);
    await page.evaluate((px) => { document.documentElement.style.fontSize = `${px}px`; }, scenario.rootSize);
    await page.getByRole('button', { name: '開啟表單', exact: true }).click();
    const panel = page.locator(dialog);
    await settled(panel);
    const unobscured = async (locator) => {
      await locator.scrollIntoViewIfNeeded();
      await expect(locator).toBeInViewport();
      expect(await locator.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return [r.y + 1, r.y + r.height / 2, r.bottom - 1].every((y) => document.elementFromPoint(r.x + r.width / 2, y) === el);
      })).toBe(true);
    };
    await expect(page.locator('#field-1')).toBeFocused();
    await unobscured(page.locator('#field-1'));
    await page.locator('#field-1').fill('first');
    for (let i = 0; i < 29; i++) await page.keyboard.press('Tab');
    await expect(page.locator('#field-30')).toBeFocused();
    await unobscured(page.locator('#field-30'));
    await page.locator('#field-30').fill('last');
    await page.keyboard.press('Tab');
    await expect(panel.getByRole('button', { name: '取消', exact: true })).toBeFocused();
    await unobscured(panel.getByRole('button', { name: '取消', exact: true }));
    await page.keyboard.press('Tab');
    await expect(panel.getByRole('button', { name: '儲存', exact: true })).toBeFocused();
    await unobscured(panel.getByRole('button', { name: '儲存', exact: true }));
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('submitted')).toHaveText('1');
    await page.screenshot({ path: info.outputPath('cramped-submit.png') });
    const bounds = await rect(panel);
    expect(bounds.y).toBeGreaterThanOrEqual(0);
    expect(bounds.bottom).toBeLessThanOrEqual(scenario.height);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth && scrollY === 0)).toBe(true);
    // Observe real viewport/text changes, restoring normal body-only scrolling when space returns.
    await page.evaluate(() => { document.documentElement.style.fontSize = '16px'; });
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(panel).toHaveCSS('display', 'grid');
    await expect(panel.locator(footer)).toHaveCSS('position', 'sticky');
    await page.setViewportSize({ width: 320, height: scenario.height });
    await page.evaluate((px) => { document.documentElement.style.fontSize = `${px}px`; }, scenario.rootSize);
    await expect(panel).toHaveCSS('display', 'block');
    await page.locator('#field-1').focus();
    await unobscured(page.locator('#field-1'));
  });
}

// #5094: the real leave-successor formatter can produce many renewal rows.
for (const scenario of [
  { width: 390, height: 844, rootSize: 16 },
  { width: 320, height: 480, rootSize: 32 },
  { width: 320, height: 240, rootSize: 16 },
]) {
  test(`long renewal confirmation is bounded with reachable actions at ${scenario.width}x${scenario.height} root${scenario.rootSize}`, async ({ page }, info) => {
    await page.setViewportSize({ width: scenario.width, height: scenario.height });
    await page.goto(`${fixture}?long-confirm`);
    await page.evaluate((px) => { document.documentElement.style.fontSize = `${px}px`; }, scenario.rootSize);
    await page.getByRole('button', { name: '開啟舊視窗', exact: true }).click();
    const opener = page.getByRole('button', { name: '舊視窗內確認', exact: true });
    await opener.click();
    const panel = page.locator(alert);
    await expect(panel.getByTestId('confirm-dialog-cancel')).toBeFocused();
    await settled(panel);
    const bounds = await rect(panel);
    expect(bounds.y).toBeGreaterThanOrEqual(0);
    expect(bounds.bottom).toBeLessThanOrEqual(scenario.height);
    expect(bounds.x).toBeGreaterThanOrEqual(0);
    expect(bounds.right).toBeLessThanOrEqual(scenario.width);
    await expect(panel.getByTestId('confirm-dialog-message')).toContainText('續約堂次：2026-10-24');
    await panel.evaluate((el) => { el.scrollTop = 0; });
    await expect(panel.getByRole('heading', { name: '測試確認？', exact: true })).toBeInViewport();
    await page.screenshot({ path: info.outputPath('long-renewal-start.png') });
    const reachable = async (button) => {
      await button.scrollIntoViewIfNeeded();
      await expect(button).toBeInViewport();
      expect(await button.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)?.closest('button') === el;
      })).toBe(true);
    };
    const cancel = panel.getByTestId('confirm-dialog-cancel');
    await reachable(cancel);
    await cancel.click();
    await expect(page.getByTestId('result')).toHaveText('false');
    await expect(opener).toBeFocused();
    await opener.click();
    await expect(panel.getByTestId('confirm-dialog-cancel')).toBeFocused();
    await page.keyboard.press('Tab');
    const proceed = panel.getByTestId('confirm-dialog-confirm');
    await expect(proceed).toBeFocused();
    await reachable(proceed);
    await page.screenshot({ path: info.outputPath('long-renewal-actions.png') });
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('result')).toHaveText('true');
    await expect(opener).toBeFocused();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth && scrollY === 0)).toBe(true);
  });
}

// #5094: an export failure stays readable and retryable while the form remains open.
for (const viewport of [{ width: 1280, height: 900 }, { width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`export error remains readable and retryable at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-overlay-only' }));
    });
    const requests = [];
    let finishFirst;
    const firstResponse = new Promise(resolve => { finishFirst = resolve; });
    await page.route('**/api/v1/learning-records?**', async route => {
      requests.push(Object.fromEntries(new URL(route.request().url()).searchParams));
      if (requests.length === 1) {
        await firstResponse;
        return route.fulfill({ status: 500, json: { message: 'Synthetic query failure' } });
      }
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto(fixture);
    await page.evaluate(() => { document.documentElement.dataset.textSize = 'large'; });
    const opener = page.getByRole('button', { name: '開啟評量匯出', exact: true });
    await opener.click();
    const modal = page.getByRole('dialog', { name: '匯出學習評量圖' });
    await expect(modal).toBeVisible();
    const start = modal.getByLabel('開始日期');
    const end = modal.getByLabel('結束日期');
    const submit = modal.getByRole('button', { name: '開始匯出', exact: true });
    const close = modal.getByRole('button', { name: '關閉', exact: true });
    await expect(start).toHaveCSS('font-size', '19px');
    await expect(end).toHaveCSS('font-size', '19px');
    await settled(modal);
    for (const control of [start, end, submit, close]) {
      const box = await rect(control);
      expect(box.width).toBeGreaterThanOrEqual(44);
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.right).toBeLessThanOrEqual(viewport.width + 1);
      expect(box.bottom).toBeLessThanOrEqual(viewport.height + 1);
    }
    await start.fill('2026-10-04');
    await end.fill('2026-10-03');
    await submit.click();
    const error = modal.getByRole('alert');
    await expect(error).toHaveText('結束日期不得早於開始日期。');
    expect(requests).toHaveLength(0);

    await end.fill('2026-10-06');
    await expect(error).toHaveCount(0);
    await submit.click();
    await expect(start).toBeDisabled();
    await expect(end).toBeDisabled();
    await expect(close).toBeEnabled();
    await expect.poll(() => requests.length).toBe(1);

    finishFirst();
    await expect(error).toContainText('查詢評量資料失敗');
    await expect(error).toBeFocused();
    await expect(error).toBeInViewport();
    await expect(start).toHaveValue('2026-10-04');
    await expect(end).toHaveValue('2026-10-06');
    await expect(submit).toBeEnabled();

    const { violations } = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);

    await submit.click();
    await expect(modal.getByRole('status')).toContainText('此日期區間內沒有評量資料');
    expect(requests).toHaveLength(2);
    expect(requests[1]).toEqual(requests[0]);
    expect(requests[0]).toMatchObject({ start_date: '2026-10-04', end_date: '2026-10-06', status: 'approved', branch_id: '1', before_id: '0' });
    await close.click();
    await expect(modal).toBeHidden();
    await expect(opener).toBeFocused();
  });

  test(`pending export can be cancelled at ${viewport.width}px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'synthetic-overlay-only' }));
    });
    const responseHeld = Promise.withResolvers();
    const requestSeen = Promise.withResolvers();
    await page.route('**/api/v1/learning-records?**', async route => {
      requestSeen.resolve();
      await responseHeld.promise;
      return route.fulfill({ json: { data: [{ student_name: '不應下載' }] } }).catch(() => {});
    });
    await page.goto(fixture);
    const opener = page.getByRole('button', { name: '開啟評量匯出', exact: true });
    await opener.click();
    const modal = page.getByRole('dialog', { name: '匯出學習評量圖' });
    await modal.getByRole('button', { name: '開始匯出', exact: true }).click();
    await requestSeen.promise;
    const aborted = page.waitForEvent('requestfailed', request => new URL(request.url()).pathname === '/api/v1/learning-records');
    if (viewport.width === 390) await modal.getByRole('button', { name: '取消', exact: true }).click();
    else if (viewport.width === 402) await page.keyboard.press('Escape');
    else await modal.getByRole('button', { name: '關閉', exact: true }).click();
    try {
      await aborted;
    } finally {
      responseHeld.resolve();
    }
    await expect(modal).toBeHidden();
    await expect(opener).toBeFocused();
  });
}
