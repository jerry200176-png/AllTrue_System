// @ts-check
import { readFile } from 'node:fs/promises';
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { openPageFromSidebarSearch } from './fixtures/openPageFromSidebarSearch.js';

/** @param {import('@playwright/test').Page} page */
async function mockDirectorNavigation(page) {
  const timelineRequests = [];
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const p = url.pathname;
    if (route.request().method() !== 'GET') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
      return;
    }
    if (p.endsWith('/me')) {
      await route.fulfill({ json: { id: 9001, name: 'E2E Director', role: 'director', campuses: [1], must_change_password: false, capabilities: [] } });
      return;
    }
    if (p.endsWith('/me/pin/status')) {
      await route.fulfill({ json: { verified: true, pin_set: true } });
      return;
    }
    if (p.endsWith('/branches') || p.endsWith('/campuses')) {
      await route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
      return;
    }
    if (p.includes('/notifications')) {
      await route.fulfill({ json: { data: [], unread_count: 0 } });
      return;
    }
    if (p.endsWith('/finance/subject-units/timeline')) {
      timelineRequests.push(url.search);
      await route.fulfill({ json: { scope: { role: 'director', campus_ids: [1] }, teacher_contributions: [], days: [] } });
      return;
    }
    await route.fulfill({ json: { data: [] } });
  });
  return timelineRequests;
}

test.describe('installed App bottom navigation', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`survives icon font failure @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await page.route(/\/material-symbols-outlined[^/]*\.woff2(?:\?.*)?$/, route => route.fulfill({ status: 503 }));
      await mockDirectorNavigation(page);
      await page.goto('/pilot-mount.html?page=app');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
      const nav = page.locator('.mobile-bottom-nav');
      const buttons = nav.getByRole('button');
      await expect(buttons).toHaveCount(5);
      await page.evaluate(async () => { await document.fonts.ready; });
      await expect(nav).toHaveCSS('position', 'fixed');
      const header = page.locator('.main-topbar');
      const headerIcons = header.locator('.topbar-icon-btn');
      const music = header.getByRole('button', { name: '工作音樂', exact: true });
      const account = header.locator('.account-menu-trigger');
      await expect(headerIcons).toHaveCount(3);
      await expect(headerIcons.locator('svg[aria-hidden="true"]')).toHaveCount(3);
      await expect(music.locator('svg[aria-hidden="true"]')).toHaveCount(1);
      await expect(account.locator('svg[aria-hidden="true"]')).toHaveCount(1);
      const headerBounds = await header.locator('.topbar-icon-btn, .ambient-trigger, .account-menu-trigger')
        .evaluateAll(elements => elements.map(button => {
          const { left, right, height } = button.getBoundingClientRect();
          const icon = button.querySelector('svg').getBoundingClientRect();
          return { left, right, height, iconLeft: icon.left, iconRight: icon.right };
        }));
      for (const button of headerBounds) {
        expect(button.left).toBeGreaterThanOrEqual(0);
        expect(button.right).toBeLessThanOrEqual(width + 1);
        expect(button.height).toBeGreaterThanOrEqual(44);
        expect(button.iconLeft).toBeGreaterThanOrEqual(button.left);
        expect(button.iconRight).toBeLessThanOrEqual(button.right);
      }
      const bounds = await buttons.evaluateAll(elements => elements.map(element => {
        const { x, right, height } = element.getBoundingClientRect();
        return { x, right, height };
      }));
      for (const button of bounds) {
        expect(button.x).toBeGreaterThanOrEqual(0);
        expect(button.right).toBeLessThanOrEqual(width + 1);
        expect(button.height).toBeGreaterThanOrEqual(44);
      }
      const more = nav.getByRole('button', { name: '更多', exact: true });
      await more.tap();
      const sheet = page.getByRole('dialog', { name: '更多功能', exact: true });
      await expect(sheet.getByRole('searchbox')).toBeFocused();
      await page.keyboard.press('Escape');
      await expect(sheet).toBeHidden();
      await expect(more).toBeFocused();
      await music.tap();
      const player = page.getByRole('dialog', { name: '工作音樂', exact: true });
      const play = player.getByRole('button', { name: '播放工作音樂' });
      await expect(play.locator('svg[aria-hidden="true"]')).toHaveCount(1);
      await expect(player.locator('.ambient-track-icon > svg')).toHaveCount(3);
      expect(await play.evaluate(button => button.offsetHeight)).toBeGreaterThanOrEqual(44);
      await page.setViewportSize({ width, height: 448 });
      await expect(player).toBeInViewport({ ratio: 0.99 });
      await expect(play).toBeInViewport({ ratio: 1 });
      await expect(player.locator('.ambient-panel')).toHaveCSS('padding', '14px');
      const playerBounds = await player.boundingBox();
      const navBounds = await nav.boundingBox();
      expect(playerBounds.y + playerBounds.height).toBeLessThanOrEqual(navBounds.y + 1);
      const canTapCenter = button => button.evaluate(el => {
        const { x, y, width, height } = el.getBoundingClientRect();
        return el.contains(document.elementFromPoint(x + width / 2, y + height / 2));
      });
      expect(await canTapCenter(play)).toBe(true);
      const track = player.getByRole('button', { name: /^Paper Window/ });
      await track.tap();
      await expect(track).toHaveClass(/active/);
      await expect(player).toBeVisible();
      const volume = player.getByRole('slider', { name: '工作音樂音量' });
      await volume.scrollIntoViewIfNeeded();
      const previousVolume = await volume.inputValue();
      await volume.press('ArrowRight');
      await expect(volume).not.toHaveValue(previousVolume);
      await expect(player).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(player).toBeHidden();
      await expect(music).toBeFocused();
      await account.tap();
      const accountPanel = header.locator('.account-menu-panel');
      await expect(accountPanel).toBeInViewport({ ratio: 0.99 });
      const accountBounds = await accountPanel.boundingBox();
      expect(accountBounds.y + accountBounds.height).toBeLessThanOrEqual(navBounds.y + 1);
      expect(await accountPanel.locator('.account-menu-btn').evaluateAll(buttons =>
        buttons.every(button => button.offsetHeight >= 44 && button.scrollWidth <= button.clientWidth + 1))).toBe(true);
      const signOut = accountPanel.getByRole('button', { name: '登出系統' });
      await signOut.scrollIntoViewIfNeeded();
      expect(await canTapCenter(signOut)).toBe(true);
      await account.tap();
      await header.getByRole('button', { name: /^意見與建議/ }).tap();
      await expect(page).toHaveURL(/app_page=bugs/);
    });

    test(`course search header leaves music controls tappable @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await mockDirectorNavigation(page);
      await page.goto('/pilot-mount.html?page=app&app_page=course-mgmt');
      const courseHeader = page.locator('.course-workbench__header');
      await expect(courseHeader).toBeVisible();

      const music = page.getByRole('button', { name: '工作音樂', exact: true });
      await music.tap();
      const player = page.getByRole('dialog', { name: '工作音樂', exact: true });
      const track = player.getByRole('button', { name: /^Paper Window/ });
      await expect(track).toBeInViewport({ ratio: 1 });
      const [headerBounds, trackBounds] = await Promise.all([courseHeader.boundingBox(), track.boundingBox()]);
      const x = trackBounds.x + trackBounds.width / 2;
      const y = trackBounds.y + trackBounds.height / 2;
      expect(x).toBeGreaterThan(headerBounds.x);
      expect(x).toBeLessThan(headerBounds.x + headerBounds.width);
      expect(y).toBeGreaterThan(headerBounds.y);
      expect(y).toBeLessThan(headerBounds.y + headerBounds.height);
      await track.tap({ timeout: 3000 });
      await expect(track).toHaveClass(/active/);
    });
  }
});

test.describe('loading feedback inside the staff app', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`shows loading without opening the guide and clears it on completion @${width}`, async ({ page }, info) => {
      await page.setViewportSize({ width, height });
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.addInitScript(() => {
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await mockDirectorNavigation(page);
      const request = Promise.withResolvers();
      await page.route('**/api/v1/rooms?**', async route => {
        await request.promise;
        return route.fulfill({ json: [{ id: 101, name: '合成第二教室', capacity: 12, memo: '', is_active: true }] });
      });

      try {
        await page.goto('/pilot-mount.html?page=app&app_page=classroom');
        const loading = page.getByRole('progressbar', { name: '載入中', exact: true });
        await expect(page.getByRole('heading', { name: '教室管理', exact: true })).toBeVisible();
        await expect(page.locator('.guide-tour-popover-layer')).toHaveCount(0);
        await expect(loading).toBeVisible();
        await expect(loading).toHaveAttribute('aria-busy', 'true');
        await expect(loading).not.toHaveAttribute('aria-valuenow');
        await expect(loading).toHaveText('載入中');
        expect(await loading.evaluate((chip) => {
          const bounds = chip.getBoundingClientRect();
          const styles = getComputedStyle(chip);
          // in-app #664: a centred chip people can see, clear of the top edge and never blocking taps.
          return Math.abs(bounds.left + bounds.width / 2 - document.documentElement.clientWidth / 2) <= 1
            && bounds.top >= 12 && bounds.height >= 24 && styles.position === 'fixed' && styles.pointerEvents === 'none';
        })).toBe(true);
        await page.screenshot({ path: info.outputPath(`app-loading-${width}.png`) });
        request.resolve();
        await expect(page.getByRole('list', { name: '教室清單' })).toContainText('合成第二教室');
        await expect(loading).toBeHidden();
      } finally {
        request.resolve();
      }
    });
  }
});

test.describe('app notifications above phone navigation', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`keeps the real campus switch notification reachable @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await mockDirectorNavigation(page);
      const secondCampus = '合成青少年課後學習服務中心第二分校';
      await page.route(/\/api\/v1\/me(?:\?|$)/, route => route.fulfill({
        json: { id: 9001, name: '合成主任', role: 'director', campuses: [1, 2], must_change_password: false, capabilities: [] },
      }));
      await page.route(/\/api\/v1\/(branches|campuses)(?:\?|$)/, route => route.fulfill({
        json: [{ id: 1, name: '合成第一分校', code: 'test-1' }, { id: 2, name: secondCampus, code: 'test-2' }],
      }));
      await page.goto('/pilot-mount.html?page=app&app_page=subject-settings');
      const campuses = page.getByRole('combobox', { name: '分校', exact: true });
      await expect(campuses).toHaveValue('1');
      await campuses.selectOption('2');
      const toast = page.locator('[data-slot="app-toast"]');
      await expect(toast.getByText(`已切換分校：${secondCampus}`, { exact: true })).toHaveCSS('font-size', '19px');
      await expect(toast).toBeInViewport({ ratio: 1 });
      const close = toast.getByRole('button', { name: '關閉通知', exact: true });
      expect(await close.evaluate((button) => button.offsetWidth)).toBeGreaterThanOrEqual(44);
      const fitsAboveNavigation = await toast.evaluate((node) => {
        const nav = document.querySelector('.mobile-bottom-nav')?.getBoundingClientRect();
        const box = node.getBoundingClientRect();
        return nav && box.bottom < nav.top && box.left >= 16
          && box.right <= document.documentElement.clientWidth - 16 && node.scrollWidth <= node.clientWidth + 1;
      });
      expect(fitsAboveNavigation).toBe(true);
      await campuses.selectOption('1');
      await expect(toast).toHaveCount(1);
      await expect(toast).toContainText('已切換分校：合成第一分校');
      await toast.getByRole('button', { name: '關閉通知', exact: true }).tap();
      await expect(toast).toHaveCount(0);
      await expect(campuses).toHaveValue('1');
    });
  }
});

/**
 * #4130 regression: the production acceptance reaches 科目數統計 through the shared
 * openPageFromSidebarSearch fixture. Run that same fixture against the real App
 * shell (mocked API) so a menu change that hides the page from it fails here in
 * seconds instead of timing out the production gate.
 */
test('director reaches 科目數統計 (報表與薪資 hub tab) through the acceptance navigation path', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const timelineRequests = await mockDirectorNavigation(page);

  await page.goto('/pilot-mount.html?page=app');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');

  await openPageFromSidebarSearch(page, {
    role: 'director',
    pageKey: 'subject-units',
    readySelector: '[data-guide="subject-units-header"]',
  });

  await expect(page.locator('nav.hub-tabs').getByRole('button', { name: '科目數統計' })).toHaveAttribute('aria-current', 'page');
  await expect(page.locator('.pin-gate-placeholder')).toHaveCount(0);
  await expect.poll(() => timelineRequests.length).toBeGreaterThan(0);
});

for (const { width, height } of [
  { width: 375, height: 800 }, { width: 390, height: 844 },
  { width: 402, height: 874 }, { width: 1536, height: 784 },
]) {
  for (const [size, font] of Object.entries({ standard: '17px', medium: '18px', large: '19px' })) {
    test(`teacher management stays aligned in the app shell @${width} ${size}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(textSize => {
        localStorage.setItem('alltrue_text_size', textSize);
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      }, size);
      await mockDirectorNavigation(page);
      const account = 'synthetic.teacher.with.an.unbroken.long.account.for.portrait';
      const subjectName = '國中數學及進階應用演練';
      const cardId = 'SYNTHETIC-CARD';
      await page.route('**/api/v1/teachers?**', route => route.fulfill({ json: [
        { id: 501, username: '歐陽子晴', account, status: 'active', branch_id: 1, subject_ids: [2], rfid_by_branch: { 1: cardId } },
        { id: 502, username: '王育軒', account: 'synthetic.teacher-b', status: 'active', branch_id: 1, employment_type: 'part_time' },
      ] }));
      await page.route(/\/api\/v1\/subjects(?:\?|$)/, route => route.fulfill({ json: [{ id: 2, name: subjectName }] }));
      await page.goto('/pilot-mount.html?page=app');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
      if (width < 640) {
        await page.locator('#mobile-more-trigger').click();
        const more = page.getByRole('dialog', { name: '更多功能', exact: true });
        await more.getByRole('searchbox').fill('老師管理');
        await more.getByRole('button', { name: /老師管理/ }).click();
      } else {
        await openPageFromSidebarSearch(page, {
          role: 'director', pageKey: 'teachers', readySelector: '[data-guide="teachers-header"]',
        });
      }

      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      const header = main.locator('[data-guide="teachers-header"]');
      await expect(header.getByRole('heading', { level: 2, name: '老師管理' })).toBeVisible();
      const cards = main.locator('.teacher-profile-card');
      await expect(cards).toHaveCount(2);
      const names = cards.locator('.tpc-name-text');
      await expect(names).toHaveText(['歐陽子晴', '王育軒']);
      for (const name of await names.all()) await expect(name).toBeVisible();
      const lines = await names.evaluateAll(elements => elements.map(element => {
        const range = document.createRange();
        range.selectNodeContents(element);
        const style = getComputedStyle(element);
        const lineHeight = parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.4;
        return range.getBoundingClientRect().height / lineHeight;
      }));
      expect(lines.every(nameLines => nameLines <= 1.6)).toBe(true);
      const longAccount = cards.first().getByText(account, { exact: true });
      await expect(longAccount).toHaveCSS('white-space', 'normal');
      expect(await longAccount.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
      await expect(cards.first().getByText(subjectName, { exact: true })).toBeVisible();
      await expect(cards.first().getByText(cardId, { exact: true })).toBeVisible();
      const facts = await cards.first().locator('.tpc-row').evaluateAll(rows =>
        rows.map(row => row.getBoundingClientRect().left));
      expect(facts.length).toBeGreaterThan(1);
      expect(Math.max(...facts) - Math.min(...facts)).toBeLessThanOrEqual(1);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const search = main.getByRole('searchbox', { name: '搜尋（姓名／電話）' });
      const subject = main.getByRole('combobox', { name: '依科目篩選' });
      await expect(search).toHaveCSS('font-size', font);
      await expect(subject).toHaveCSS('font-size', font);
      const actions = header.getByRole('button');
      await expect(actions).toHaveCount(2);
      const statuses = main.getByRole('tablist', { name: '老師狀態' }).getByRole('tab');
      await expect(statuses).toHaveCount(3);
      const cardActions = cards.getByRole('button');
      await expect(cardActions).toHaveCount(12);
      const insights = main.locator('.teachers-insights-disclosure');
      const disclosure = insights.locator('summary');
      await disclosure.click();
      const quickFilters = insights.getByRole('group', { name: '快速篩選老師（可多選）' });
      const chips = quickFilters.getByRole('button');
      await expect(chips).toHaveText(['歐陽子晴', '王育軒']);
      const stats = insights.locator('[data-slot="stat-item"]');
      await expect(stats).toHaveCount(3);
      expect(await insights.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
      const controls = [search, subject, disclosure, ...await actions.all(), ...await statuses.all(), ...await chips.all(), ...await cardActions.all()];
      for (const control of controls) {
        const bounds = await control.boundingBox();
        expect(bounds?.width).toBeGreaterThanOrEqual(44);
        expect(bounds?.height).toBeGreaterThanOrEqual(44);
      }
      const headerX = await header.evaluate(element => element.getBoundingClientRect().left);
      const cardX = await main.locator('.teachers-card').evaluate(element => element.getBoundingClientRect().left);
      expect(Math.abs(headerX - cardX)).toBeLessThanOrEqual(1);
      if (width < 640) {
        const shellX = await page.locator('.main-content').evaluate(element => element.getBoundingClientRect().left);
        expect(Math.round(headerX - shellX)).toBe(16);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
    });
  }
}

for (const { width, height } of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`keeps a delayed RFID read in the original teacher editor @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    const teachers = [
      { id: 501, username: '歐陽子晴', account: 'synthetic.teacher-a', status: 'active', branch_id: 1 },
      { id: 502, username: '王育軒', account: 'synthetic.teacher-b', status: 'active', branch_id: 1 },
    ];
    const updates = [];
    const unexpectedWrites = [];
    let releaseOldRead;
    const oldReadHeld = new Promise(resolve => { releaseOldRead = resolve; });
    let releaseReadAfterUnbind;
    const readBeforeUnbind = new Promise(resolve => { releaseReadAfterUnbind = resolve; });
    let reads = 0;
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.pathname.endsWith('/temp-rfid')) {
        expect(request.method()).toBe('GET');
        expect(url.searchParams.get('campus_id')).toBe('1');
        const read = ++reads;
        if (read === 1) {
          await oldReadHeld;
          if (width === 402) return route.fulfill({ status: 503, json: { message: '合成讀卡暫時失敗' } });
        }
        if (read === 3) await readBeforeUnbind;
        const cards = ['SYNTHETIC-CARD-A', 'SYNTHETIC-CARD-B', 'SYNTHETIC-CARD-LATE'];
        return route.fulfill({ json: { data: { rfid: cards[read - 1] } } });
      }
      if (request.method() === 'PUT' && url.pathname.endsWith('/profiles/502')) {
        const update = request.postDataJSON();
        updates.push(update);
        teachers[1].rfid_by_branch = update.rfid_by_branch;
        return route.fulfill({ json: { id: 502 } });
      }
      if (request.method() !== 'GET') {
        unexpectedWrites.push(url.pathname);
        return route.fulfill({ status: 405, json: {} });
      }
      if (url.pathname.endsWith('/teachers')) return route.fulfill({ json: teachers });
      if (url.pathname.endsWith('/branches')) return route.fulfill({ json: [{ id: 1, name: '內湖分校' }] });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=teachers');
    const teacherCard = person => page.locator('.teacher-profile-card').filter({ has: page.getByRole('heading', { name: person }) });
    const editor = page.getByRole('dialog', { name: '編輯老師', exact: true });
    const rfid = editor.locator('.rfid-bind-row input');
    await teacherCard('歐陽子晴').getByRole('button', { name: '編輯', exact: true }).click();
    await Promise.all([
      page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/temp-rfid')),
      editor.getByRole('button', { name: '讀取暫存' }).click(),
    ]);
    await editor.getByRole('button', { name: '取消', exact: true }).click();
    await teacherCard('王育軒').getByRole('button', { name: '編輯', exact: true }).click();
    const oldResponse = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/temp-rfid'));
    releaseOldRead();
    await oldResponse;
    await page.waitForLoadState('networkidle');
    await expect(rfid).toHaveValue('');
    await expect(editor.getByText(/取得暫存 RFID 失敗/)).toHaveCount(0);

    await editor.getByRole('button', { name: '讀取暫存' }).click();
    await expect(rfid).toHaveValue('SYNTHETIC-CARD-B');
    await editor.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(editor).toHaveCount(0);
    expect(updates).toHaveLength(1);
    expect(updates[0]).toMatchObject({ username: '王育軒', branch_id: 1, rfid_by_branch: { 1: 'SYNTHETIC-CARD-B' } });

    await teacherCard('王育軒').getByRole('button', { name: '編輯', exact: true }).click();
    await expect(rfid).toHaveValue('SYNTHETIC-CARD-B');
    await Promise.all([
      page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/temp-rfid')),
      editor.getByRole('button', { name: '重新讀取' }).click(),
    ]);
    await editor.getByRole('button', { name: '解除綁定' }).click();
    const delayedResponse = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/temp-rfid'));
    releaseReadAfterUnbind();
    await delayedResponse;
    await page.waitForLoadState('networkidle');
    await expect(rfid).toHaveValue('');
    await editor.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(editor).toHaveCount(0);
    expect(updates).toHaveLength(2);
    expect(updates[1]).toMatchObject({ username: '王育軒', branch_id: 1, rfid_by_branch: { 1: '' } });
    expect(unexpectedWrites).toEqual([]);
  });

  test.describe('portrait Settings navigation', () => {
    test.use({ isMobile: true, hasTouch: true });

    for (const [size, captionSize] of Object.entries({ standard: '15px', medium: '16px', large: '17px' })) {
      test(`keeps all eight Settings pages reachable in portrait @${width} ${size}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.addInitScript(textSize => {
          localStorage.setItem('alltrue_text_size', textSize);
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        }, size);
        await mockDirectorNavigation(page);
        await page.goto('/pilot-mount.html?page=app&app_page=subject-settings');
        await expect(page.getByRole('heading', { name: '科目管理', exact: true })).toBeVisible();

        const pages = [
          ['教室', 'classroom', '教室管理', '新增教室'],
          ['老師管理', 'teachers', '老師管理', '新增老師'],
          ['科目', 'subject-settings', '科目管理', '新增科目'],
          ['家長 LINE 通知', 'line-integration', '家長 LINE 通知設定', '重新整理'],
          ['家長 LINE 綁定', 'binding-management', '家長 LINE 綁定', '重新整理'],
          ['綁定衝突審查', 'binding-conflicts', '衝突審查', '重新整理'],
          ['綁定健康度', 'binding-health', '綁定健康度', '重新整理'],
          ['公告', 'announcements', '公告', '新增公告'],
        ];
        const tabs = page.getByRole('navigation', { name: '設定分頁' });
        const buttons = tabs.getByRole('button');
        await expect(buttons).toHaveText(pages.map(([name]) => name));
        await expect(tabs.getByRole('button', { name: '科目', exact: true })).toHaveAttribute('aria-current', 'page');
        await expect(buttons.first()).toHaveCSS('font-size', captionSize);
        const layout = await tabs.evaluate(nav => {
          const width = document.documentElement.clientWidth;
          return {
            tabOverflow: nav.scrollWidth > nav.clientWidth + 1,
            usableButtons: [...nav.querySelectorAll('button')].every(button => {
              const bounds = button.getBoundingClientRect();
              return bounds.height >= 44 && bounds.width >= 44 && bounds.left >= 0 && bounds.right <= width + 1;
            }),
          };
        });
        expect(layout).toEqual({ tabOverflow: false, usableButtons: true });

        await tabs.getByRole('button', { name: '科目', exact: true }).focus();
        await page.keyboard.press('End');
        const announcements = tabs.getByRole('button', { name: '公告', exact: true });
        await expect(announcements).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(announcements).toHaveAttribute('aria-current', 'page');
        await expect(page).toHaveURL(/app_page=announcements/);

        const content = page.locator('.main-content');
        for (const [name, route, heading, action] of pages) {
          const button = tabs.getByRole('button', { name, exact: true });
          await button.tap();
          await expect(button).toHaveAttribute('aria-current', 'page');
          await expect.poll(() => new URL(page.url()).searchParams.get('app_page')).toBe(route);
          await expect(content.getByRole('heading', { name: heading, level: 2, exact: true })).toBeVisible();
          const primaryAction = content.getByRole('button', { name: action, exact: true }).first();
          await primaryAction.tap({ trial: true });
          const targets = await primaryAction.evaluate(el => {
            const { width, height } = el.getBoundingClientRect();
            return Math.min(width, height);
          });
          expect(targets, `${name} 主要操作大小`).toBeGreaterThanOrEqual(44);
          const overflow = await content.evaluate(el => Math.max(
            document.documentElement.scrollWidth - document.documentElement.clientWidth,
            el.scrollWidth - el.clientWidth,
          ));
          expect(overflow, `${name} 直向版面`).toBeLessThanOrEqual(1);
        }
      });
    }
  });

  test(`uses teacher management search and both create entry points in portrait @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const teachers = [
      { id: 501, username: '歐陽子晴', account: 'synthetic.teacher-a', status: 'active', branch_id: 1, subject_ids: [1] },
      { id: 502, username: '王育軒', account: 'synthetic.teacher-b', status: 'active', branch_id: 1, subject_ids: [2] },
    ];
    const requests = [];
    const mutations = [];
    const profileUpdates = [];
    await page.route('**/api/v1/**', route => {
      const request = route.request();
      const url = new URL(request.url());
      if (request.method() === 'PUT' && url.pathname.endsWith('/profiles/501')) {
        const update = request.postDataJSON();
        profileUpdates.push(update);
        if (profileUpdates.length === 1) return route.fulfill({ status: 503, json: { message: '合成老師資料暫時無法儲存' } });
        teachers[0].username = update.username;
        return route.fulfill({ json: { id: 501 } });
      }
      if (request.method() !== 'GET') {
        mutations.push([request.method(), url.pathname]);
        return route.fulfill({ status: 405, json: {} });
      }
      if (url.pathname.endsWith('/teachers')) {
        const query = url.searchParams.get('q');
        requests.push([url.searchParams.get('branch_id'), query]);
        return route.fulfill({ json: teachers.filter(teacher => !query || teacher.username.includes(query)) });
      }
      if (url.pathname.endsWith('/subjects')) return route.fulfill({ json: [{ id: 1, name: '數學' }, { id: 2, name: '英文' }] });
      if (url.pathname.endsWith('/branches')) return route.fulfill({ json: [{ id: 1, name: '內湖分校' }] });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=teachers');
    const header = page.locator('[data-guide="teachers-header"]');
    await expect(header.getByRole('heading', { name: '老師管理' })).toBeVisible();
    await expect(header.getByText('共 2 位 · 目前列表 2 位')).toBeVisible();
    const filters = page.getByRole('group', { name: '老師篩選' });
    const search = filters.getByRole('searchbox', { name: '搜尋（姓名／電話）' });
    const subject = filters.getByRole('combobox', { name: '依科目篩選' });
    await expect(search).toHaveCSS('font-size', '19px');
    await expect(subject).toHaveCSS('font-size', '19px');
    const { violations } = await new AxeBuilder({ page })
      .include('[data-guide="teachers-header"]')
      .include('[data-guide="teachers-filters"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
      .analyze();
    expect(violations).toEqual([]);

    const insights = page.locator('.teachers-insights-disclosure > summary');
    await insights.click();
    const chips = page.getByRole('group', { name: '快速篩選老師（可多選）' });
    const teacherChip = chips.getByRole('button', { name: '歐陽子晴', exact: true });
    await expect(teacherChip).toHaveAttribute('aria-pressed', 'false');
    expect((await teacherChip.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await teacherChip.click();
    await expect(teacherChip).toHaveAttribute('aria-pressed', 'true');
    const otherTeacher = page.getByRole('heading', { name: '王育軒' });
    await expect(otherTeacher).toHaveCount(0);
    await expect(header.getByText('共 2 位 · 目前列表 1 位')).toBeVisible();
    const summary = page.locator('[aria-label="老師狀態摘要"]');
    await expect(summary.getByText('正式老師')).toBeVisible();
    await expect(summary.locator('[data-slot="stat-item"]')).toHaveCount(3);
    await chips.getByRole('button', { name: '全清除', exact: true }).click();
    await expect(teacherChip).toHaveAttribute('aria-pressed', 'false');
    await expect(otherTeacher).toBeVisible();
    await insights.click();

    await subject.selectOption({ label: '英文' });
    await expect(header.getByText('共 2 位 · 目前列表 1 位')).toBeVisible();
    await expect(page.getByRole('heading', { name: '王育軒' })).toBeVisible();
    await subject.selectOption({ label: '全部' });
    await search.fill('歐陽');
    await expect(header.getByText('共 1 位 · 目前列表 1 位')).toBeVisible();
    await expect(page.getByRole('heading', { name: '歐陽子晴' })).toBeVisible();
    expect(requests).toEqual([['1', null], ['1', '歐陽']]);

    const buttonBounds = await header.getByRole('button').evaluateAll(buttons => buttons.map(button => button.getBoundingClientRect().height));
    expect(buttonBounds).toHaveLength(2);
    expect(buttonBounds.every(height => height >= 44)).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollWidth === document.documentElement.clientWidth)).toBe(true);
    await header.getByRole('button', { name: '新增老師', exact: true }).click();
    const addDialog = page.getByRole('dialog', { name: '新增老師', exact: true });
    await expect(addDialog).toBeVisible();
    await addDialog.getByRole('button', { name: '取消' }).click();
    await expect(addDialog).toHaveCount(0);
    await header.getByRole('button', { name: '批次新增老師' }).click();
    const bulkDialog = page.getByRole('dialog', { name: '批次新增老師' });
    await expect(bulkDialog).toBeVisible();
    await bulkDialog.getByRole('button', { name: '關閉' }).click();
    await expect(bulkDialog).toHaveCount(0);
    expect(mutations).toEqual([]);
    expect(profileUpdates).toEqual([]);

    const edit = page.getByRole('button', { name: '編輯', exact: true });
    await edit.click();
    const editor = page.getByRole('dialog', { name: '編輯老師', exact: true });
    const account = editor.getByLabel('登入帳號');
    await expect(account).toBeFocused();
    await expect(account).toHaveCSS('font-size', '19px');
    await expect(editor.getByText('登入帳號', { exact: true })).toHaveCSS('font-size', '17px');
    await expect(editor.getByLabel('內湖分校 RFID 卡片')).toHaveCSS('font-size', '19px');
    await page.setViewportSize({ width, height: 560 });
    const name = editor.getByRole('textbox', { name: '姓名', exact: true });
    await name.fill('歐陽子安');
    const save = editor.getByRole('button', { name: '儲存', exact: true });
    await expect(save).toBeInViewport();
    await expect(editor.getByRole('button', { name: '取消', exact: true })).toBeInViewport();
    await expect(editor.getByRole('checkbox', { name: '數學 國中' })).toBeVisible();
    await save.click();
    await expect(editor.getByRole('alert')).toContainText('合成老師資料暫時無法儲存');
    await expect(name).toHaveValue('歐陽子安');
    await expect(save).toBeInViewport();
    expect(await editor.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await save.click();
    await expect(editor).toHaveCount(0);
    await expect(edit).toBeFocused();
    await expect(page.getByRole('heading', { name: '歐陽子安' })).toBeVisible();
    expect(profileUpdates).toHaveLength(2);
    expect(profileUpdates[0]).toMatchObject({ username: '歐陽子安', account: 'synthetic.teacher-a', branch_id: 1 });
    expect(profileUpdates[0]).not.toHaveProperty('subject_ids');
    expect(profileUpdates[1]).toEqual(profileUpdates[0]);
    expect(mutations).toEqual([]);
  });

  test(`keeps teacher bulk preview, results and actions readable in portrait @${width}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await page.addInitScript(() => {
      localStorage.setItem('alltrue_text_size', 'large');
      Object.defineProperty(navigator, 'clipboard', {
        configurable: true,
        value: { writeText: async (text) => { document.documentElement.dataset.clipboardTest = text; } },
      });
    });
    const goodAccount = '@synthetic.teacher.with.long.account';
    const exportedName = '=1+1 "文字"';
    const failedAccount = 'synthetic.teacher.second.long.account';
    const failedMessage = '合成錯誤訊息用來檢查手機直向版面與較長的多行說明';
    const submitted = [];
    const unexpectedWrites = [];
    await page.route('**/api/v1/**', route => {
      const request = route.request();
      const endpoint = new URL(request.url()).pathname;
      if (request.method() === 'POST' && endpoint.endsWith('/profiles/bulk-teachers')) {
        submitted.push(request.postDataJSON());
        return route.fulfill({ json: {
          summary: { created: 1, failed: 1 },
          created: [{ row: 1, user_id: 501, account: goodAccount, name: exportedName, initial_password: 'SYNTHETIC-ONLY', branch_id: 1 }],
          failed: [{ row: 2, account: failedAccount, name: '王育軒', error: failedMessage }],
        } });
      }
      if (request.method() !== 'GET') {
        unexpectedWrites.push(endpoint);
        return route.fulfill({ status: 405, json: {} });
      }
      if (endpoint.endsWith('/branches')) {
        return route.fulfill({ json: [{ id: 1, name: '內湖分校' }, { id: 2, name: '大安分校' }] });
      }
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=teachers&mode=switch-branch');
    const trigger = page.getByRole('button', { name: '批次新增老師' });
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: '批次新增老師' });
    const input = dialog.getByRole('textbox', { name: '批次資料' });
    await input.fill(`帳號,姓名\n${goodAccount},歐陽子晴\n${failedAccount},王育軒`);
    const preview = dialog.getByRole('list', { name: '批次新增預覽' });
    await expect(preview.getByText(goodAccount)).toBeVisible();
    await expect(preview.getByText(failedAccount)).toBeVisible();
    const defaultCampus = dialog.getByLabel('預設主分校');
    await expect(defaultCampus).toHaveValue('1');
    const switched = page.waitForRequest(request => {
      const url = new URL(request.url());
      return url.pathname.endsWith('/teachers') && url.searchParams.get('branch_id') === '2';
    });
    await page.evaluate(() => window.__setTeacherDirectoryBranch(2));
    await switched;
    await expect(defaultCampus).toHaveValue('1');
    await expect(preview.getByText('內湖分校', { exact: true })).toHaveCount(2);

    await page.setViewportSize({ width, height: 560 });
    const submit = dialog.getByRole('button', { name: '送出批次建立' });
    const close = dialog.getByRole('button', { name: '關閉', exact: true });
    await expect(submit).toBeInViewport();
    await expect(close).toBeInViewport();
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await submit.click();
    const created = dialog.getByRole('list', { name: '成功建立的老師' });
    const failed = dialog.getByRole('list', { name: '建立失敗的老師' });
    await expect(created.getByText(goodAccount)).toBeVisible();
    await expect(created.getByText('初始密碼')).toBeVisible();
    await expect(failed.getByText(failedMessage)).toBeVisible();
    expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await expect(close).toBeInViewport();
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      dialog.getByRole('button', { name: '下載 CSV' }).click(),
    ]);
    expect(download.suggestedFilename()).toMatch(/\.csv$/);
    const csv = `帳號,姓名,初始密碼,主分校編號\n"'${goodAccount}","'=1+1 ""文字""","SYNTHETIC-ONLY","1"`;
    expect(await readFile(await download.path(), 'utf8')).toBe(`\uFEFF${csv}`);
    await dialog.getByRole('button', { name: '複製帳密' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-clipboard-test', csv);
    await dialog.getByRole('button', { name: '僅保留失敗筆' }).click();
    await expect(input).toHaveValue(new RegExp(failedAccount));
    expect(await input.inputValue()).not.toContain(goodAccount);
    await close.click();
    await expect(dialog).toHaveCount(0);
    await expect(trigger).toBeFocused();
    expect(submitted).toHaveLength(1);
    expect(submitted[0]).toMatchObject({
      default_branch_id: 1,
      teachers: [{ account: goodAccount, branch_id: 1 }, { account: failedAccount, branch_id: 1 }],
    });
    expect(unexpectedWrites).toEqual([]);

    await page.setViewportSize({ width: 1536, height: 784 });
    await trigger.click();
    await expect(dialog).toHaveCSS('max-width', '920px');
    await expect(defaultCampus).toHaveValue('2');
    await close.click();
  });

  test(`keeps teacher campus review and retry in the same portrait dialog @${width}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: width === 390 ? 'reduce' : 'no-preference' });
    await page.setViewportSize({ width, height: 560 });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const teacher = {
      id: 501, username: '歐陽子晴', account: 'synthetic.teacher-a', status: 'active', branch_id: 2,
      branch_ids: [2, 1], pending_branch_ids: [1], approvable_branch_ids: [1], subject_ids: [],
    };
    const campus = '內湖青少年課後學習服務分校';
    const writes = [];
    let releaseRefresh;
    const refreshHeld = new Promise(resolve => { releaseRefresh = resolve; });
    let reviewAccepted = false;
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (request.method() !== 'GET') {
        writes.push([request.method(), path]);
        if (path !== '/api/v1/profiles/501/campus-links/1/reject') return route.fulfill({ status: 405, json: {} });
        if (writes.length === 1) return route.fulfill({ status: 503, json: { message: '合成錯誤，這次未完成分校審核' } });
        reviewAccepted = true;
        teacher.pending_branch_ids = [];
        teacher.approvable_branch_ids = [];
        return route.fulfill({ json: { message: '已拒絕加入分校' } });
      }
      if (path.endsWith('/teachers')) {
        if (reviewAccepted) await refreshHeld;
        return route.fulfill({ json: [teacher] });
      }
      if (path.endsWith('/branches')) return route.fulfill({ json: [{ id: 1, name: campus }, { id: 2, name: '其他分校' }] });
      return route.fulfill({ json: { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=teachers');
    const pending = page.getByRole('tab', { name: /待審核/ });
    await pending.click();
    const approve = page.getByRole('button', { name: `核准加入${campus}`, exact: true });
    await approve.click();
    const approveDialog = page.getByRole('alertdialog', { name: '核准加入分校' });
    const cancel = approveDialog.getByRole('button', { name: '取消' });
    const overlay = page.locator('[data-slot="alert-dialog-overlay"]');
    await expect(approveDialog).toHaveCSS('animation-name', width === 390 ? 'none' : /enter/);
    await expect(overlay).toHaveCSS('animation-name', width === 390 ? 'none' : /enter/);
    await expect(cancel).toBeFocused();
    await expect(approveDialog).toContainText(`核准「歐陽子晴」加入${campus}`);
    await cancel.click();
    await expect(approveDialog).toHaveCount(0);
    await expect(approve).toBeFocused();
    expect(writes).toEqual([]);

    await page.getByRole('button', { name: `拒絕加入${campus}`, exact: true }).click();
    const rejectDialog = page.getByRole('alertdialog', { name: '拒絕加入分校' });
    const reject = rejectDialog.getByRole('button', { name: '拒絕', exact: true });
    await expect(reject).toBeInViewport();
    await expect(rejectDialog).toContainText(`拒絕「歐陽子晴」加入${campus}`);
    expect(await rejectDialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await reject.click();
    await expect(rejectDialog.getByRole('alert')).toContainText('合成錯誤，這次未完成分校審核');
    await expect(reject).toBeInViewport();
    try {
      await reject.click();
      await expect(rejectDialog).toHaveCount(0);
      await expect(pending).toHaveAttribute('aria-selected', 'true');
      await expect(pending).toBeFocused();
      await expect(approve).toHaveCount(0);
    } finally {
      releaseRefresh();
    }
    expect(writes).toEqual([
      ['POST', '/api/v1/profiles/501/campus-links/1/reject'],
      ['POST', '/api/v1/profiles/501/campus-links/1/reject'],
    ]);
  });
}

test('invalidates campus review on a directory switch and keeps a pending result in its original campus', async ({ page }) => {
  await page.setViewportSize({ width: 402, height: 874 });
  const writes = [];
  const reads = [];
  const release = Promise.withResolvers();
  let decided = false;
  let failSecondCampus = true;
  const teacher = {
    id: 501, username: '測試老師', account: 'synthetic.teacher', status: 'active', branch_id: 2, branch_ids: [1, 2],
  };
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() !== 'GET') {
      writes.push([request.method(), url.pathname]);
      await release.promise;
      decided = true;
      return route.fulfill({ json: { message: '已處理原分校申請' } });
    }
    if (url.pathname.endsWith('/branches')) {
      return route.fulfill({ json: [{ id: 1, name: '內湖分校' }, { id: 2, name: '大安分校' }] });
    }
    if (url.pathname.endsWith('/teachers')) {
      const branch = Number(url.searchParams.get('branch_id'));
      reads.push(branch);
      if (branch === 2 && failSecondCampus) {
        return route.fulfill({ status: 503, json: { message: '合成分校名單載入失敗' } });
      }
      const pending = branch === 1 && decided ? [] : [branch];
      return route.fulfill({ json: [{ ...teacher, pending_branch_ids: pending, approvable_branch_ids: pending }] });
    }
    return route.fulfill({ json: { data: [] } });
  });
  await page.goto('/pilot-mount.html?page=teachers&mode=switch-branch');
  await page.getByRole('tab', { name: /待審核/ }).click();
  const oldCampusAction = page.getByRole('button', { name: '拒絕加入內湖分校' });
  const newCampusAction = page.getByRole('button', { name: '拒絕加入大安分校' });
  const dialog = page.getByRole('alertdialog', { name: '拒絕加入分校' });
  const changeCampus = id => page.evaluate(id => window.__setTeacherDirectoryBranch(id), id);
  await oldCampusAction.click();
  await expect(dialog).toBeVisible();
  await changeCampus(2);
  await expect(dialog).toHaveCount(0);
  await expect(page.getByText('合成分校名單載入失敗', { exact: true })).toBeVisible();
  await expect(oldCampusAction).toHaveCount(0);
  expect(writes).toEqual([]);
  failSecondCampus = false;
  await page.getByRole('button', { name: '重試', exact: true }).click();
  await expect(newCampusAction).toBeEnabled();
  expect(writes).toEqual([]);

  await changeCampus(1);
  await oldCampusAction.click();
  const submitted = page.waitForRequest(request => request.method() === 'POST' && request.url().endsWith('/profiles/501/campus-links/1/reject'));
  try {
    await dialog.getByRole('button', { name: '拒絕', exact: true }).click();
    await submitted;
    await changeCampus(2);
    await expect(dialog).toHaveCount(0);
    await expect(newCampusAction).toBeDisabled();
  } finally {
    release.resolve();
  }
  await expect(newCampusAction).toBeEnabled();
  expect(writes).toEqual([['POST', '/api/v1/profiles/501/campus-links/1/reject']]);
  expect(reads).toEqual([1, 2, 2, 1, 2]);
});

test('keeps an in-flight campus review locked after leaving and returning to teacher management', async ({ page }) => {
  await page.setViewportSize({ width: 402, height: 874 });
  await page.addInitScript(() => sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token'));
  await mockDirectorNavigation(page);
  const release = Promise.withResolvers();
  const submissions = [];
  let rejected = false;
  const teacher = { id: 501, username: '合成老師甲', account: 'synthetic.teacher-a', status: 'active', branch_id: 2 };
  const other = { ...teacher, id: 502, username: '合成老師乙', account: 'synthetic.teacher-b' };
  const withPendingLink = (profile, pending) => ({ ...profile, pending_branch_ids: pending, approvable_branch_ids: pending });
  await page.route('**/api/v1/teachers?**', route => route.fulfill({
    json: [withPendingLink(teacher, rejected ? [] : [1]), withPendingLink(other, [1])],
  }));
  await page.route('**/api/v1/profiles/501/campus-links/1/**', async route => {
    submissions.push([route.request().method(), new URL(route.request().url()).pathname]);
    await release.promise;
    rejected = true;
    await route.fulfill({ json: { message: '已拒絕合成申請' } });
  });
  await page.goto('/pilot-mount.html?page=app');
  await page.locator('#mobile-more-trigger').click();
  const more = page.getByRole('dialog', { name: '更多功能', exact: true });
  await more.getByRole('searchbox').fill('老師管理');
  await more.getByRole('button', { name: /老師管理/ }).press('Enter');

  const reviewTab = page.getByRole('tab', { name: /待審核/ });
  const card = name => page.locator('.teacher-profile-card').filter({ has: page.getByRole('heading', { name }) });
  const original = card('合成老師甲');
  const decline = original.getByRole('button', { name: '拒絕加入內湖分校', exact: true });
  const approve = original.getByRole('button', { name: '核准加入內湖分校', exact: true });
  await reviewTab.click();
  await decline.click();
  const dialog = page.getByRole('alertdialog', { name: '拒絕加入分校' });
  try {
    await dialog.getByRole('button', { name: '拒絕', exact: true }).click();
    await expect.poll(() => submissions.length).toBe(1);
    await page.goBack();
    await expect(page.getByRole('main', { name: '主任總覽' })).toBeVisible();
    await page.goForward();
    await reviewTab.click();
    await expect(decline).toBeDisabled();
    await expect(approve).toBeDisabled();
    await expect(card('合成老師乙').getByRole('button', { name: '拒絕加入內湖分校', exact: true })).toBeEnabled();
  } finally {
    release.resolve();
  }
  await expect(original).toHaveCount(0);
  await expect(card('合成老師乙')).toBeVisible();
  expect(submissions).toEqual([['POST', '/api/v1/profiles/501/campus-links/1/reject']]);
});

test('refreshes an approved teacher account while an older campus directory search is pending', async ({ page }) => {
  await page.setViewportSize({ width: 402, height: 874 });
  const approval = Promise.withResolvers();
  const oldSearch = Promise.withResolvers();
  let approved = false;
  const listReads = [];
  const teacher = { id: 501, username: '合成老師', account: 'synthetic.teacher', branch_id: 1 };
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'PUT' && url.pathname.endsWith('/profiles/501')) {
      await approval.promise;
      approved = true;
      return route.fulfill({ json: { ...teacher, status: 'active' } });
    }
    if (url.pathname.endsWith('/teachers')) {
      const query = url.searchParams.get('q');
      listReads.push(query);
      const status = approved ? 'active' : 'pending';
      if (query && !approved) await oldSearch.promise;
      return route.fulfill({ json: [{ ...teacher, status }], headers: { 'x-synthetic-teacher-status': status } });
    }
    return route.fulfill({ json: [] });
  });
  await page.goto('/pilot-mount.html?page=teachers');
  const name = page.getByRole('heading', { name: '合成老師' });
  const pending = page.getByRole('tab', { name: /待審核/ });
  await pending.click();
  page.once('dialog', dialog => dialog.accept());
  const put = page.waitForRequest(request => request.method() === 'PUT' && request.url().endsWith('/profiles/501'));
  const staleSearch = page.waitForResponse(response => response.url().includes('&q=')
    && response.headers()['x-synthetic-teacher-status'] === 'pending');
  try {
    await page.getByRole('button', { name: '核准', exact: true }).click();
    await put;
    await page.getByRole('searchbox', { name: '搜尋（姓名／電話）' }).fill('合成老師');
    await expect.poll(() => listReads).toEqual([null, '合成老師']);
    approval.resolve();
    await expect.poll(() => listReads).toEqual([null, '合成老師', '合成老師']);
    await expect(name).toBeVisible();
  } finally {
    approval.resolve();
    oldSearch.resolve();
  }
  await staleSearch;
  await pending.click();
  await expect(name).toHaveCount(0);
});

test('keeps existing subject and level assignments through a directory outage', async ({ page }) => {
  await page.setViewportSize({ width: 402, height: 874 });
  let catalogAvailable = false;
  const profile = {
    id: 501, username: '合成老師', account: 'synthetic.teacher', status: 'active', branch_id: 1,
    subject_ids: [11], subject_level_scopes: [{ subject_id: 11, level: 'high' }],
  };
  const updates = [];
  await page.route('**/api/v1/**', (route) => {
    const request = route.request();
    const pathname = new URL(request.url()).pathname;
    if (request.method() === 'PUT' && pathname.endsWith('/profiles/501')) {
      const update = request.postDataJSON();
      updates.push(update);
      Object.assign(profile, update);
      return route.fulfill({ json: profile });
    }
    if (request.method() !== 'GET') return route.fulfill({ status: 405, json: {} });
    if (pathname.endsWith('/teachers')) return route.fulfill({ json: [profile] });
    if (pathname.endsWith('/branches')) return route.fulfill({ json: [{ id: 1, name: '內湖分校' }] });
    if (pathname.endsWith('/subjects')) {
      return catalogAvailable
        ? route.fulfill({ json: [{ id: 11, name: '數學' }] })
        : route.fulfill({ status: 503, json: { message: '合成科目清單載入失敗' } });
    }
    return route.fulfill({ json: [] });
  });
  await page.goto('/pilot-mount.html?page=teachers');
  const editor = page.getByRole('dialog', { name: '編輯老師', exact: true });
  const open = page.getByRole('button', { name: '編輯', exact: true });
  const save = editor.getByRole('button', { name: '儲存', exact: true });
  await open.click();
  await editor.getByRole('textbox', { name: '姓名', exact: true }).fill('合成修改姓名');
  await save.click();
  await expect(editor).toBeHidden();
  expect(updates[0]).not.toHaveProperty('subject_ids');
  expect(updates[0]).not.toHaveProperty('subject_level_scopes');
  expect(profile.subject_ids).toEqual([11]);
  expect(profile.subject_level_scopes).toEqual([{ subject_id: 11, level: 'high' }]);

  catalogAvailable = true;
  await page.reload();
  await open.click();
  await expect(editor.getByRole('checkbox', { name: '數學 高中', exact: true })).toBeChecked();
  const selectedSubject = editor.getByRole('checkbox', { name: '數學', exact: true });
  await selectedSubject.focus();
  await page.keyboard.press('Space');
  await expect(selectedSubject).not.toBeChecked();
  await save.click();
  await expect(editor).toBeHidden();
  expect(updates[1]).toMatchObject({ subject_ids: [], subject_level_scopes: [] });
});

// Reverse acceptance for in-app 701 (issue #6830, fix #6842 in TeachersList.vue).
// What the director sees: under 停用, a suspended teacher who still holds a card offers 退卡; after 解除綁定 and
// 儲存 the card is gone from that teacher, and the same card can then be scanned and saved under a new teacher.
// The local responder keeps the one rule that matters from the real API: a card held by another teacher at the
// same campus is refused with 422. Every assertion is on drawn text. With #6842 removed the refused save shows no
// pointer to 停用／退卡 (first failure), and 停用 has no 退卡 button either (the old one reads 重新綁定).
// Not covered here: the real API's own checks (campus permission, the 422 itself); those stay in backend tests.
for (const { name, width, height } of [
  { name: 'desktop', width: 1280, height: 900 },
  { name: 'mobile', width: 390, height: 844 },
]) {
  test(`director ${name}: in-app 701 停用老師可退卡，退卡後新老師可配同一張卡`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    const CARD = 'SYN-CARD-701';
    const teachers = [
      { id: 7011, username: '合成停用老師', account: 'synthetic.former', status: 'suspended', branch_id: 1, branch_ids: [1],
        subject_ids: [], subject_level_scopes: [], rfid: CARD, rfid_by_branch: { 1: CARD } },
      { id: 7012, username: '合成新老師', account: 'synthetic.next', status: 'active', branch_id: 1, branch_ids: [1],
        subject_ids: [], subject_level_scopes: [], rfid: '', rfid_by_branch: {} },
    ];
    await page.route('**/api/v1/**', (route) => {
      const request = route.request();
      const { pathname } = new URL(request.url());
      const id = Number(/\/profiles\/(\d+)$/.exec(pathname)?.[1]);
      if (request.method() === 'PUT' && id) {
        const teacher = teachers.find((item) => item.id === id);
        for (const [campus, card] of Object.entries(request.postDataJSON().rfid_by_branch || {})) {
          if (card && teachers.some((other) => other !== teacher && other.rfid_by_branch[campus] === card)) {
            return route.fulfill({ status: 422, json: { message: `RFID「${card}」在合成分校已被其他老師使用` } });
          }
          if (card) teacher.rfid_by_branch[campus] = card;
          else delete teacher.rfid_by_branch[campus];
        }
        teacher.rfid = teacher.rfid_by_branch[teacher.branch_id] || '';
        return route.fulfill({ json: teacher });
      }
      if (request.method() !== 'GET') return route.fulfill({ status: 405, json: {} });
      if (pathname.endsWith('/teachers')) return route.fulfill({ json: teachers });
      if (pathname.endsWith('/branches')) return route.fulfill({ json: [{ id: 1, name: '合成分校' }] });
      if (pathname.endsWith('/temp-rfid')) return route.fulfill({ json: { data: { rfid: CARD } } });
      return route.fulfill({ json: [] });
    });
    await page.goto('/pilot-mount.html?page=teachers');
    const card = (teacherName) => page.locator('.teacher-profile-card').filter({ hasText: teacherName });
    const editor = page.getByRole('dialog', { name: '編輯老師', exact: true });

    // The new teacher cannot take the card while the suspended teacher still holds it.
    await card('合成新老師').getByRole('button', { name: '綁定', exact: true }).click();
    await editor.getByRole('button', { name: '讀取暫存', exact: true }).click();
    await expect(editor.getByRole('textbox', { name: '合成分校 RFID 卡片' })).toHaveValue(CARD);
    await editor.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(editor.getByText(/到「停用」選「退卡」/)).toBeVisible();
    await editor.getByRole('button', { name: '取消', exact: true }).click();
    await expect(editor).toBeHidden();

    // 停用: release the card from the suspended teacher.
    await page.getByRole('tab', { name: /停用/ }).click();
    await expect(card('合成停用老師')).toContainText(CARD);
    await card('合成停用老師').getByRole('button', { name: '退卡', exact: true }).click();
    await expect(editor.getByRole('textbox', { name: '合成分校 RFID 卡片' })).toHaveValue(CARD);
    await editor.getByRole('button', { name: '解除綁定', exact: true }).click();
    await editor.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(editor).toBeHidden();
    await expect(card('合成停用老師')).toBeVisible();
    await expect(card('合成停用老師')).not.toContainText(CARD);
    await expect(card('合成停用老師').getByRole('button', { name: '退卡', exact: true })).toHaveCount(0);

    // 正式老師: the same card now saves under the new teacher and shows on that teacher's row.
    await page.getByRole('tab', { name: '正式老師', exact: true }).click();
    await card('合成新老師').getByRole('button', { name: '綁定', exact: true }).click();
    await editor.getByRole('button', { name: '讀取暫存', exact: true }).click();
    await expect(editor.getByRole('textbox', { name: '合成分校 RFID 卡片' })).toHaveValue(CARD);
    await editor.getByRole('button', { name: '儲存', exact: true }).click();
    await expect(editor).toBeHidden();
    await expect(card('合成新老師')).toContainText(CARD);
    await expect(card('合成新老師').getByRole('button', { name: '重新綁定', exact: true })).toBeVisible();
  });
}

test('keeps a single teacher draft at its selected campus when the directory switches campuses', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const writes = [];
  const reads = [];
  await page.route('**/api/v1/**', route => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() === 'POST' && url.pathname.endsWith('/profiles')) {
      writes.push(request.postDataJSON());
      return route.fulfill({ json: { id: 501 } });
    }
    if (request.method() !== 'GET') return route.fulfill({ status: 405, json: {} });
    if (url.pathname.endsWith('/branches')) {
      return route.fulfill({ json: [{ id: 1, name: '內湖分校' }, { id: 2, name: '大安分校' }] });
    }
    if (url.pathname.endsWith('/teachers')) reads.push(url.searchParams.get('branch_id'));
    return route.fulfill({ json: [] });
  });
  await page.goto('/pilot-mount.html?page=teachers&mode=switch-branch');
  const open = page.getByRole('button', { name: '新增老師', exact: true });
  const editor = page.getByRole('dialog', { name: '新增老師', exact: true });
  const campus = editor.getByLabel('主分校', { exact: true });
  await open.click();
  await expect(campus).toHaveValue('1');
  await editor.getByLabel('登入帳號', { exact: true }).fill('synthetic.campus-one');
  await editor.getByLabel('姓名', { exact: true }).fill('合成原校老師');
  await editor.getByLabel('密碼', { exact: true }).fill('synthetic draft');
  await page.evaluate(() => window.__setTeacherDirectoryBranch(2));
  await expect.poll(() => reads).toContain('2');
  await expect(campus).toHaveValue('1');
  await editor.getByRole('button', { name: '儲存', exact: true }).click();
  await expect(editor).toBeHidden();
  expect(writes).toHaveLength(1);
  expect(writes[0]).toMatchObject({ account: 'synthetic.campus-one', branch_id: 1, campus_id: 1 });
  await open.click();
  await expect(campus).toHaveValue('2');
  await expect(editor.getByLabel('登入帳號', { exact: true })).toHaveValue('');
});

test.describe('catalog retries in the installed app', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`keeps classroom and subject errors with the action in portrait @${width}`, async ({ page }, info) => {
      await page.setViewportSize({ width, height });
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await mockDirectorNavigation(page);
      let room = { id: 101, name: '合成第二教室', capacity: 12, memo: '靠窗', is_active: true };
      let subjectDeleted = false;
      const attempts = { save: 0, toggle: 0, roomDelete: 0, subjectDelete: 0 };
      const saveError = '教室名稱已存在。請確認使用相同名稱的教室是否已經在目前分校建立，修改名稱後可再次儲存。';
      const subjectError = '這個科目仍有課程使用。請先核對使用這個科目的課程，再回來確認刪除。';
      await page.route('**/api/v1/rooms**', async route => {
        const request = route.request();
        if (request.method() === 'GET') return route.fulfill({ json: room ? [room] : [] });
        if (request.method() === 'DELETE') {
          if (++attempts.roomDelete === 1) return route.fulfill({ status: 503, json: {} });
          room = null;
          return route.fulfill({ status: 204 });
        }
        const change = request.postDataJSON();
        if (Object.hasOwn(change, 'name')) {
          if (++attempts.save === 1) return route.fulfill({ status: 422, json: { message: saveError } });
        } else if (++attempts.toggle === 1) {
          return route.fulfill({ status: 503, json: {} });
        }
        room = { ...room, ...change };
        return route.fulfill({ json: room });
      });
      await page.route('**/api/v1/subjects**', route => {
        if (route.request().method() === 'GET') {
          return route.fulfill({ json: subjectDeleted ? [] : [{ id: 41, name: '合成科目', campus_id: 1 }] });
        }
        if (++attempts.subjectDelete === 1) return route.fulfill({ status: 409, json: { message: subjectError } });
        subjectDeleted = true;
        return route.fulfill({ status: 204 });
      });
      const noHorizontalOverflow = (locator) => locator.evaluate(node => node.scrollWidth <= node.clientWidth + 1);
      await page.goto('/pilot-mount.html?page=app&app_page=classroom');
      const roomList = page.getByRole('list', { name: '教室清單' });
      const roomName = '合成第二教室';
      await roomList.getByRole('button', { name: `編輯教室：${roomName}` }).tap();
      const edit = page.getByRole('dialog', { name: '編輯教室' });
      const roomMemo = edit.getByLabel('備註');
      await roomMemo.fill('合成保留輸入');
      const save = edit.getByRole('button', { name: '儲存', exact: true });
      await save.tap();
      await expect(edit.getByRole('alert')).toContainText(saveError);
      await expect(edit.getByRole('alert')).toBeInViewport({ ratio: 1 });
      await expect(save).toBeEnabled();
      await expect(save).toBeInViewport({ ratio: 1 });
      await expect(save).toHaveCSS('font-size', '19px');
      await expect(roomMemo).toHaveValue('合成保留輸入');
      expect(await noHorizontalOverflow(edit)).toBe(true);
      expect((await new AxeBuilder({ page }).include('[role="dialog"]').analyze()).violations).toEqual([]);
      await page.screenshot({ path: info.outputPath(`classroom-save-error-${width}.png`) });
      await save.tap();
      await expect(edit).toBeHidden();
      await expect(roomList).toContainText('合成保留輸入');

      const disable = roomList.getByRole('button', { name: `停用教室：${roomName}` });
      await disable.tap();
      await expect(roomList.getByRole('alert')).toContainText('更新失敗');
      await expect(disable).toBeEnabled();
      await disable.tap();
      await expect(roomList.getByRole('alert')).toHaveCount(0);
      await expect(roomList.getByRole('button', { name: `啟用教室：${roomName}` })).toBeVisible();

      await roomList.getByRole('button', { name: `刪除教室：${roomName}` }).tap();
      const confirm = page.getByRole('alertdialog', { name: '確認刪除' });
      const remove = confirm.getByRole('button', { name: '刪除', exact: true });
      await remove.tap();
      await expect(confirm.getByRole('alert')).toContainText('刪除失敗');
      await expect(confirm).toContainText(roomName);
      await expect(remove).toBeInViewport({ ratio: 1 });
      await remove.tap();
      await expect(confirm).toBeHidden();
      await expect(page.getByText('目前此分校尚無教室')).toBeVisible();

      await page.getByRole('navigation', { name: '設定分頁' }).getByRole('button', { name: '科目', exact: true }).tap();
      const subjectList = page.getByRole('list', { name: '科目清單' });
      await subjectList.getByRole('button', { name: '刪除', exact: true }).tap();
      await remove.tap();
      await expect(confirm.getByRole('alert')).toContainText(subjectError);
      await expect(confirm).toContainText('合成科目');
      await expect(remove).toBeInViewport({ ratio: 1 });
      expect(await noHorizontalOverflow(confirm)).toBe(true);
      expect((await new AxeBuilder({ page }).include('[role="alertdialog"]').analyze()).violations).toEqual([]);
      await page.screenshot({ path: info.outputPath(`subject-delete-error-${width}.png`) });
      await remove.tap();
      await expect(confirm).toBeHidden();
      await expect(page.getByText('目前沒有科目資料')).toBeVisible();
      expect(attempts).toEqual({ save: 2, toggle: 2, roomDelete: 2, subjectDelete: 2 });
    });
  }
});
