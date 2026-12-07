// @ts-check
import { expect, test } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { installApiMocks } from './fixtures/ui-foundation/apiMocks.js';

test.use({ isMobile: true, hasTouch: true, timezoneId: 'Asia/Taipei', serviceWorkers: 'block' });

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`installed App calendar print settings work in portrait @${viewport.width}`, async ({ page, context }) => {
    await page.setViewportSize(viewport);
    await context.route(url => url.hostname !== '127.0.0.1', route => route.abort());
    await page.clock.setFixedTime(new Date('2026-09-15T02:00:00Z'));
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_text_size', 'large');
      sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      Object.defineProperty(navigator, 'standalone', { value: true });
      window.print = () => { document.documentElement.dataset.printRequested = 'true'; };
    });
    await installApiMocks(page, 'normal', 'calendar');
    await page.route('**/api/v1/me', route => route.fulfill({ json: {
      id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false,
    } }));
    await page.route('**/api/v1/{branches,campuses}', route => route.fulfill({ json: [{ id: 1, name: '合成分校' }] }));
    await page.route('**/api/v1/me/pin/status', route => route.fulfill({ json: { verified: true, pin_set: true } }));
    const lesson = {
      id: 101, student_id: 201, student_name: '合成列印測試長姓名',
      branch_id: 1, teacher_id: 901, teacher_name: '合成老師',
      subject: '數學', class_type: 'one_on_one', status: 'active',
      start_time: '15:00', end_time: '16:00',
    };
    await page.route('**/api/v1/student-classes?**', route => route.fulfill({ json: {
      data: [lesson], last_page: 1, total: 1,
    } }));
    await page.route('**/api/v1/class-sessions/projection?**', route => route.fulfill({ json: {
      api_kind: 'projection', completeness: 'full',
      data: [{ ...lesson, id: 301, student_class_id: lesson.id, session_date: '2026-09-15', status: 'scheduled' }],
    } }));

    await page.goto('/app-pilot-mount.html?role=director');
    await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
    await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible();
    const calendarTab = page.locator('.mobile-bottom-nav').getByRole('button', { name: /行事曆$/ });
    await calendarTab.tap();
    await expect(calendarTab).toHaveAttribute('aria-current', 'page');
    const opener = page.getByRole('button', { name: '列印課表', exact: true });
    await expect(opener).toBeVisible();
    await opener.tap();
    const dialog = page.getByRole('dialog', { name: '列印課表' });
    const scope = dialog.getByLabel('範圍', { exact: true });
    const date = dialog.getByLabel('日期', { exact: true });
    const orientation = dialog.getByLabel('方向', { exact: true });
    const cancel = dialog.getByRole('button', { name: '取消', exact: true });
    const print = dialog.getByRole('button', { name: '列印／另存 PDF', exact: true });

    await expect(print).toBeEnabled();
    await expect(dialog.getByText(lesson.student_name, { exact: true })).toBeVisible();
    for (const control of [scope, date, orientation, cancel, print]) {
      await expect(control).toBeInViewport({ ratio: 1 });
      await expect.poll(async () => (await control.boundingBox())?.height).toBeGreaterThanOrEqual(44);
    }
    expect(await dialog.evaluate(node => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(1);
    const { violations } = await new AxeBuilder({ page })
      .include('[data-calendar-print-dialog]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);

    await cancel.tap();
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
    await opener.tap();
    await expect(print).toBeEnabled();

    await scope.focus();
    await page.keyboard.press('Shift+Tab');
    expect(await dialog.evaluate(node => node.contains(document.activeElement))).toBe(true);

    await orientation.selectOption('portrait');
    const pageStyle = page.locator('style[data-calendar-print-page]');

    // Browser Print may enter print media before dispatching a beforeprint event.
    await page.emulateMedia({ media: 'print' });
    await expect(dialog.locator('.calendar-print-sheet').first()).toBeVisible();
    expect(await dialog.evaluate(node => Array.from(document.body.children)
      .filter(child => child !== node && getComputedStyle(child).display !== 'none').length)).toBe(0);
    await page.evaluate(() => window.dispatchEvent(new Event('beforeprint')));
    await expect.poll(() => pageStyle.textContent()).toContain('A4 portrait');
    await expect(page.locator('html[data-print-requested]')).toHaveCount(0);
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await expect(pageStyle).toHaveCount(0);
    await page.emulateMedia({ media: 'screen' });

    await print.tap();
    await expect(page.locator('html')).toHaveAttribute('data-print-requested', 'true');
    await expect.poll(() => pageStyle.textContent()).toContain('A4 portrait');

    await page.emulateMedia({ media: 'print' });
    await expect(dialog.locator('.calendar-print-sheet').first()).toBeVisible();
    await expect(print).toBeHidden();
    await expect(dialog).toHaveCSS('position', 'static');
    expect(await dialog.evaluate(node => Array.from(document.body.children)
      .filter(child => child !== node && getComputedStyle(child).display !== 'none').length)).toBe(0);
    await page.emulateMedia({ media: 'screen' });

    // A dialog may still be open after the platform printer is closed.
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(opener).toBeFocused();
    await expect(pageStyle).toHaveCount(0);
  });
}
