// @ts-check
import { test, expect } from '@playwright/test';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { openPageFromSidebarSearch } from './fixtures/openPageFromSidebarSearch.js';
import { installReadOnlyAppGuard, isKnownStatefulRead, isKnownBlockedStatefulRead, unexpectedCreateEntryRequests } from './fixtures/readOnlyAppGuard.js';

/**
 * 前端 UI smoke / 關鍵業務路徑（#547 起，#730 擴充）。
 *
 * 覆蓋 API smoke 沒涵蓋的關鍵前端導航，不提交課程等業務表單；不是全 DB 零寫入證明：
 *  - director：課程查找頁載入（含待補課面板區塊渲染，issue #527）。
 *  - teacher：教學工作台 + 出缺勤 / 課表與評量 / 我的課表 / 科目數統計逐頁載入，
 *             每頁斷言「無 JS 例外」（pageerror）——抓真正會讓老師白畫面的 crash。
 *
 * ⛔ Secrets 策略（granular skip）：
 *    - 無 SMOKE_BASE_URL → 整檔 skip。
 *    - 有 BASE 但無 director 帳密 → 只 skip director 區塊。
 *    - 有 BASE 但無 teacher 帳密 → 只 skip teacher 區塊。
 *    讓「只有 teacher secrets」也能跑 teacher 路徑（目前 repo 即此狀態）。
 *
 * 由 .github/workflows/ui-smoke.yml 手動 / 排程觸發，刻意不掛每個 PR（Actions
 * minutes 節流，見 OPERATIONS_RUNBOOK §B2）。
 *
 * 選擇器策略：優先用使用者可見文字 + 既有 class（resilient）。日後要更穩可補 data-testid。
 */

const BASE = process.env.SMOKE_BASE_URL;
const DIRECTOR = { account: process.env.SMOKE_DIRECTOR_USER, password: process.env.SMOKE_DIRECTOR_PASS };
const TEACHER = { account: process.env.SMOKE_TEACHER_USER, password: process.env.SMOKE_TEACHER_PASS };
const PARENT = { name: process.env.SMOKE_PARENT_STUDENT_NAME, phone: process.env.SMOKE_PARENT_PHONE };

/** 以登入頁完成登入；role: 'teacher' | 'director'。 */
async function login(page, role, creds) {
  await page.goto('/');
  await page.locator('#login-account').fill(creds.account);
  await page.locator('#login-password').fill(creds.password);
  await page.locator('button.login-btn').click({ force: true });
  if (await page.locator('#login-account').count()) {
    await page.locator('button.login-btn').click({ force: true });
  }
  await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 15_000 });
}

/**
 * 點側欄導航切頁（SPA 用 active ref，無 Vue Router）。點 <button>（label span 為 pointer 容器），
 * 先清覆蓋層；點完斷言該 nav 按鈕進入 active，確保確實切頁而非空點。
 *
 * 登入後 /me 可能仍在飛行中；舊版會把 active 拉回角色首頁。這裡對主側欄短重試，
 * 避免把「點了卻被 profile refresh 蓋掉」誤判成按鈕壞掉。
 * 「更多功能」面板在 aside 外層，低頻項目必須從 panel 點，不可只在 nav.sidebar-nav 找。
 */
async function navTo(page, navLabel) {
  await dismissOverlays(page);
  const sidebar = page.locator('nav.sidebar-nav');
  // 側欄低頻項目收在可展開群組／更多功能面板內。
  const navGroupByLabel = {
    '科目數統計': '教學工具',
  };
  const navGroup = navGroupByLabel[navLabel];
  let navBtn;
  let activeTarget;
  if (navGroup) {
    const summary = sidebar.locator('summary.nav-group-summary').filter({ hasText: navGroup }).first();
    if (await summary.count()) {
      const group = summary.locator('..');
      if ((await group.getAttribute('open')) === null) await summary.click();
      navBtn = sidebar.getByRole('button', { name: navLabel, exact: false }).first();
      activeTarget = navBtn;
    } else {
      await sidebar.locator('.sidebar-more-trigger').first().click();
      const morePanel = page.locator('.sidebar-more-panel');
      await expect(morePanel).toBeVisible();
      navBtn = morePanel.getByRole('button', { name: navLabel, exact: false }).first();
      // More items close the panel after click; active feedback stays on the trigger.
      activeTarget = sidebar.locator('.sidebar-more-trigger');
    }
  } else {
    navBtn = sidebar.getByRole('button', { name: navLabel, exact: false }).first();
    activeTarget = navBtn;
  }

  for (let attempt = 0; attempt < 3; attempt += 1) {
    if (navGroup && !(await sidebar.locator('summary.nav-group-summary').filter({ hasText: navGroup }).count())) {
      const morePanel = page.locator('.sidebar-more-panel');
      if (!(await morePanel.isVisible().catch(() => false))) {
        await sidebar.locator('.sidebar-more-trigger').first().click();
        await expect(morePanel).toBeVisible();
      }
    }
    await navBtn.click({ force: true });
    // Production keeps background requests open; networkidle can consume the
    // entire test timeout even after the destination has rendered.
    // The destination heading is the user-visible outcome. In production the
    // course page can render before the sidebar's active class settles.
    if (await page.getByRole('heading', { name: navLabel, exact: true }).isVisible().catch(() => false)) {
      return;
    }
    const activeClass = await activeTarget.getAttribute('class').catch(() => '');
    const ariaCurrent = await activeTarget.getAttribute('aria-current').catch(() => null);
    if ((activeClass && /(?:^|\s)active(?:\s|$)/.test(activeClass)) || ariaCurrent === 'page') {
      return;
    }
    await page.waitForTimeout(400);
  }
  await expect(activeTarget).toHaveClass(/active/, { timeout: 10_000 });
}

test.describe('UI smoke — director', () => {
  test.skip(!BASE || !DIRECTOR.account, '未設定 SMOKE_BASE_URL / SMOKE_DIRECTOR_*（缺 director secrets）— 略過');

  test('director: 課程查找頁與待補課面板載入', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'director', DIRECTOR);
    const appOrigin = new URL(BASE).origin;
    let attemptedStatefulReads = 0;
    page.context().on('request', request => {
      if (isKnownStatefulRead(appOrigin, request.method(), request.url())) attemptedStatefulReads += 1;
    });
    const blocked = await installReadOnlyAppGuard(page.context(), appOrigin, { allowTransactionTelemetry: true });
    await dismissOverlays(page);
    await navTo(page, '課程查找');

    // 課程查找頁的標題保持與側欄導航一致；不要依賴舊的內部元件名稱。
    await expect(page.getByRole('heading', { name: '課程查找', exact: true })).toBeVisible();
    // 「帳務資料」tab 只在有學生分組時渲染；smoke 帳號可能無學生，不能硬性要求。
    const billingTab = page.getByRole('tab', { name: '帳務資料' });
    if (await billingTab.count()) {
      await expect(billingTab.first()).toBeVisible({ timeout: 10_000 });
    }
    // in-app #519: observe the deployed shared entry without creating a course.
    await page.getByTestId('course-header-create').click();
    const scheduler = page.locator('.universal-scheduler-modal');
    await expect(scheduler).toBeVisible();
    await expect(scheduler.getByRole('heading', { name: '新增課程', exact: true })).toBeVisible();
    await expect(scheduler.getByRole('button', { name: /一般課程/ })).toBeVisible();
    await expect(scheduler.getByRole('button', { name: /多科共用方案/ })).toBeVisible();
    await scheduler.getByRole('button', { name: '取消', exact: true }).click();
    await expect(scheduler).toHaveCount(0);
    const blockedStatefulReads = blocked.filter(request => isKnownBlockedStatefulRead(appOrigin, request));
    const unexpected = unexpectedCreateEntryRequests(appOrigin, blocked);
    console.log(JSON.stringify({ acceptance: 'director-create-entry', attempted_stateful_reads: attemptedStatefulReads,
      blocked_stateful_reads: blockedStatefulReads.length, unexpected_requests: unexpected.length }));
    expect(unexpected, 'no unexpected business write-method attempt during create-entry acceptance').toEqual([]);
    expect(blockedStatefulReads.length, 'every observed known stateful read must have been blocked').toBe(attemptedStatefulReads);
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });
});

test.describe('UI smoke — parent portal（#983）', () => {
  test.skip(!BASE || !PARENT.name || !PARENT.phone, '未設定 SMOKE_BASE_URL / SMOKE_PARENT_*（缺 parent secrets）— 略過');

  test('parent: ?parent=1 standalone 入口登入後首頁載入', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await page.goto('/?parent=1');
    await page.locator('input[type="text"]').first().fill(PARENT.name);
    await page.locator('input[type="tel"]').first().fill(PARENT.phone);
    await page.getByRole('button', { name: /登入|login/i }).first().click();

    // 登入成功後學生 hub（進度/課表/帳務）應該渲染，登入表單消失。
    await expect(page.locator('input[type="tel"]')).toHaveCount(0, { timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });
});

test.describe('UI smoke — teacher 關鍵業務路徑', () => {
  test.skip(!BASE || !TEACHER.account, '未設定 SMOKE_BASE_URL / SMOKE_TEACHER_*（缺 teacher secrets）— 略過');

  test('teacher: 教學工作台（TeacherHome）載入', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'teacher', TEACHER);

    // 老師預設首頁為教學工作台；今日打卡狀態卡為穩定錨點。
    await expect(page.getByText('今日打卡狀態', { exact: false }).first()).toBeVisible({ timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });

  test('teacher: 出缺勤頁載入無 JS 例外', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'teacher', TEACHER);
    await navTo(page, '出缺勤');

    await expect(page.getByText('出缺勤', { exact: false }).first()).toBeVisible({ timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });

  test('teacher: 課表與評量頁載入無 JS 例外', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'teacher', TEACHER);
    await navTo(page, '課表與評量');

    // 學習評量表頁面錨點（避免硬綁特定列資料）。
    await expect(page.getByText('評量', { exact: false }).first()).toBeVisible({ timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });

  test('teacher: 我的課表載入無 JS 例外（G-007 守護的合併路徑）', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'teacher', TEACHER);
    await navTo(page, '我的課表');

    // 老師入口顯示「我的課表」；週/日檢視仍是 G-007 高風險區。
    await expect(page.getByText('我的課表', { exact: false }).first()).toBeVisible({ timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });

  test('teacher: 科目數統計頁載入無 JS 例外', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(String(e)));

    await login(page, 'teacher', TEACHER);
    await openPageFromSidebarSearch(page, {
      role: 'teacher',
      pageKey: 'subject-units',
      readySelector: '[data-guide="subject-units-header"]',
    });

    await expect(page.locator('[data-guide="subject-units-header"]')).toBeVisible({ timeout: 15_000 });
    expect(errors, `頁面 JS 錯誤：\n${errors.join('\n')}`).toEqual([]);
  });
});
