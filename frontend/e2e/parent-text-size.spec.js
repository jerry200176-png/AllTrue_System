import { test, expect } from '@playwright/test';

test.beforeEach(async ({ page }) => {
  // Force fake preview data and keep all network requests on the loopback server.
  await page.route('**/*', (route) => {
    const url = new URL(route.request().url());
    if (url.origin !== 'http://127.0.0.1:5189') return route.abort();
    if (url.pathname === '/api/preview-config') return route.fulfill({ json: {} });
    return route.continue();
  });
});

test('parent home buttons keep text changes immediate and honor reduced motion', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.clock.setFixedTime(new Date('2026-11-08T04:00:00Z'));
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await page.goto('/?demo=parent');
  const homeButtons = page.locator('[data-guide="parent-home"] button');
  await expect(homeButtons).toHaveCount(3);
  const properties = await homeButtons.evaluateAll(buttons => buttons.map(button =>
    getComputedStyle(button).transitionProperty.split(',').map(property => property.trim()),
  ));
  expect(properties.find(list => list.includes('background-color'))).toBeDefined();
  expect(properties.find(list => list.includes('scale'))).toBeDefined();
  for (const list of properties) {
    expect(list).not.toContain('all');
    expect(list).not.toContain('font-size');
  }

  await page.emulateMedia({ reducedMotion: 'reduce' });
  for (const button of await homeButtons.all()) {
    await expect(button).toHaveCSS('transition-property', 'none');
  }
});

for (const [width, height] of [[390, 844], [402, 874], [1440, 900]]) {
  for (const rootSize of [16, 20]) {
    test(`parent settings persist text size at ${width}px / ${rootSize}px root`, async ({ page }, testInfo) => {
      await page.setViewportSize({ width, height });
      await page.clock.setFixedTime(new Date('2026-11-08T04:00:00Z'));
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      const root = async () => page.addStyleTag({ content: `html { font-size: ${rootSize}px !important; }` });
      const home = () => page.getByRole('tab', { name: '首頁', exact: true });
      const settings = () => page.getByRole('button', { name: '設定', exact: true });
      const standard = () => page.getByRole('radio', { name: '標準', exact: true });
      const large = () => page.getByRole('radio', { name: '大', exact: true });
      const medium = () => page.getByRole('radio', { name: '稍大', exact: true });
      const checkHome = async (size) => {
        await page.mouse.move(0, 0); // a settings click may otherwise hover a newly mounted home CTA
        await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
        const buttons = page.locator('[data-guide="parent-home"] button');
        await expect(buttons).toHaveCount(3);
        // Wait for the real entrance transition before claiming visibility or taking evidence.
        for (const card of await page.locator('[data-guide="parent-home"] .blur-fade').all()) {
          await expect(card).toHaveCSS('filter', 'none');
          await expect(card).toHaveCSS('opacity', '1');
        }
        const metrics = await buttons.evaluateAll((nodes) => {
          const probe = document.createElement('span');
          probe.style.fontSize = 'var(--tpl-text-body)';
          document.body.append(probe);
          const body = getComputedStyle(probe).fontSize;
          const results = nodes.map((node) => {
            const pay = node.textContent.includes('繳費方式');
            probe.style.color = pay ? 'var(--ds-brand-glyph)' : 'var(--ui-secondary-foreground)';
            const color = getComputedStyle(probe).color;
            probe.style.backgroundColor = pay ? 'var(--ds-brand-sun)' : 'var(--ui-secondary)';
            const background = getComputedStyle(probe).backgroundColor;
            const actual = getComputedStyle(node);
            return { text: node.textContent, size: actual.fontSize, body, color: actual.color, expectedColor: color,
              background: actual.backgroundColor, expectedBackground: background, height: node.getBoundingClientRect().height };
          });
          probe.remove();
          return results;
        });
        for (const [index, metric] of metrics.entries()) {
          expect(metric.size).toBe(metric.body);
          expect(metric.color, metric.text).toBe(metric.expectedColor);
          await expect(buttons.nth(index)).toHaveCSS('background-color', metric.expectedBackground);
          metric.background = await buttons.nth(index).evaluate((node) => getComputedStyle(node).backgroundColor);
          expect(metric.height).toBeGreaterThanOrEqual(44);
        }
        await testInfo.attach(`${size}-metrics`, { body: JSON.stringify(metrics, null, 2), contentType: 'application/json' });
        await expect(page.getByRole('button', { name: '繳費方式', exact: true })).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
        return metrics;
      };

      await page.goto('/?demo=parent');
      await root();
      const before = await checkHome('standard');
      await settings().focus();
      await page.keyboard.press('Enter');
      await expect(page.getByRole('region', { name: '設定', exact: true })).toBeVisible();
      await page.keyboard.press('Tab');
      await expect(standard()).toBeFocused();
      await page.keyboard.press('ArrowRight');
      await expect(medium()).toBeFocused(); // in-app #544: the size between 標準 and 大
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'medium');
      await page.keyboard.press('ArrowRight');
      await expect(large()).toBeFocused();
      await expect(large()).not.toHaveCSS('box-shadow', 'none');
      await expect(large()).toHaveAttribute('aria-checked', 'true');
      await page.keyboard.press('Tab');
      await expect(standard()).not.toBeFocused();
      await expect(large()).not.toBeFocused();
      await large().focus();
      await page.keyboard.press('ArrowDown'); // wraps
      await expect(standard()).toBeFocused();
      await page.keyboard.press('ArrowLeft'); // wraps backwards
      await expect(large()).toBeFocused();
      await page.keyboard.press('ArrowUp');
      await expect(medium()).toBeFocused();
      await large().click(); // touch/click path uses the same preference
      await expect(large()).toHaveAttribute('aria-checked', 'true');
      expect(await page.evaluate(() => localStorage.getItem('alltrue_text_size'))).toBe('large');
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
      await page.screenshot({ path: testInfo.outputPath('settings-large.png'), fullPage: true });
      await home().focus();
      await page.keyboard.press('Enter');
      const after = await checkHome('large');
      expect(parseFloat(after[0].size)).toBeGreaterThan(parseFloat(before[0].size));
      await page.screenshot({ path: testInfo.outputPath('home-large.png'), fullPage: true });
      await settings().click();
      await expect(large()).toHaveAttribute('aria-checked', 'true');
      await settings().click(); // close settings via the existing toggle
      await checkHome('large');
      await page.reload();
      await root();
      await checkHome('large');
      await settings().click();
      await expect(large()).toHaveAttribute('aria-checked', 'true');
      await standard().focus();
      await page.keyboard.press('Space');
      await home().click();
      await checkHome('standard');
      expect(errors).toEqual([]);
    });
  }
}

for (const [width, height] of [[360, 780], [375, 667], [440, 956]]) {
  test(`parent mobile layout keeps opaque bottom nav and wraps schedule subjects at ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.clock.setFixedTime(new Date('2026-11-08T04:00:00Z'));
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));

    await page.goto('/?demo=parent');
    const tabBar = page.locator('.pp-tab-bar');
    await expect(tabBar).toBeVisible();

    const navStyle = await tabBar.evaluate((el) => {
      const style = getComputedStyle(el);
      return {
        backgroundColor: style.backgroundColor,
        backdropFilter: style.backdropFilter || style.webkitBackdropFilter || 'none',
      };
    });
    // Opaque rgb(...) or rgba(..., 1) prevents scrolled text from bleeding through the bottom tab bar.
    expect(navStyle.backgroundColor).toMatch(/^rgb\(\d+,\s*\d+,\s*\d+\)$|^rgba\(\d+,\s*\d+,\s*\d+,\s*1\)$/);
    expect(navStyle.backdropFilter).toBe('none');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

    await page.getByRole('tab', { name: '課表', exact: true }).click();
    const upcoming = page.getByText('近期課程', { exact: true });
    await expect(upcoming).toBeVisible();
    const subjectStyles = await page.locator('ul li p.tw\\:font-semibold').evaluateAll((nodes) =>
      nodes.map((node) => {
        const style = getComputedStyle(node);
        return { textOverflow: style.textOverflow, whiteSpace: style.whiteSpace };
      }),
    );
    expect(subjectStyles.length).toBeGreaterThan(0);
    for (const s of subjectStyles) {
      expect(s.textOverflow).not.toBe('ellipsis');
      expect(s.whiteSpace).not.toBe('nowrap');
    }
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    expect(errors).toEqual([]);
  });
}
