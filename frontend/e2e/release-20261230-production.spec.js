// ABOUTME: Read-only production acceptance for #6895, #6896 + #6887, #6885 and #6888 (release a8de188e9).
// ABOUTME: Opens pages and dialogs only; where a lesson or course is required, the answers are synthetic and local.
// @ts-check
import { test, expect } from '@playwright/test';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { openPageFromSidebarSearch } from './fixtures/openPageFromSidebarSearch.js';
import { installReadOnlyAppGuard, unexpectedCreateEntryRequests } from './fixtures/readOnlyAppGuard.js';
import { installDirectorCalendarMocks } from './fixtures/directorCalendarAcceptance.js';
import { TRUST_CENTER } from './fixtures/directorTrust.js';

// Run logs of this repository are public: assert on booleans and counts wherever real
// campus data can be on screen, so a failure never prints page text.
test.use({ serviceWorkers: 'block', trace: 'off', screenshot: 'off', video: 'off' });

const BASE = process.env.SMOKE_BASE_URL;
const DIRECTOR = { account: process.env.SMOKE_DIRECTOR_USER, password: process.env.SMOKE_DIRECTOR_PASS };
const TRUST_PATH = '/api/v1/director/operations-trust';
const DATE_NOTE = '調到別天請選今天或之後的日期。';

const report = (item, detail) => console.log(JSON.stringify({ acceptance: item, ...detail }));
const originOf = () => new URL(String(BASE)).origin;

async function login(page) {
  await page.goto('/');
  await page.locator('#login-account').fill(String(DIRECTOR.account));
  await page.locator('#login-password').fill(String(DIRECTOR.password));
  await page.locator('button.login-btn').click();
  await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 15_000 });
}

/** Login, then arm the write guard before anything else is touched. */
async function signInReadOnly(page) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.name));
  await login(page);
  const blocked = await installReadOnlyAppGuard(page.context(), originOf(), { allowTransactionTelemetry: true });
  await dismissOverlays(page);
  return { errors, blocked };
}

function expectNoWrites({ errors, blocked }) {
  expect(unexpectedCreateEntryRequests(originOf(), blocked).map((request) => request.method),
    'no business write may be attempted').toEqual([]);
  expect(errors, 'no page script errors').toEqual([]);
}

const trustCard = (page) => page.locator('details.director-trust-note');

test.describe('release 2026-12-30 production acceptance', () => {
  // Missing inputs fail the run: an acceptance that did not execute must not read as green.
  test.beforeEach(() => {
    if (!BASE || !DIRECTOR.account || !DIRECTOR.password) {
      throw new Error('UNVERIFIED: SMOKE_BASE_URL and SMOKE_DIRECTOR_* are required.');
    }
  });

  test('build under test', async ({ request }) => {
    const version = await (await request.get('/version.json')).json();
    report('build', { build_sha: String(version.build_sha || '').slice(0, 9) });
    expect(String(version.build_sha)).toMatch(/^[0-9a-f]{40}$/);
  });

  test('#6895 課表正確度：真實資料顯示件數，不顯示分數', async ({ page }) => {
    let center;
    page.on('response', async (response) => {
      if (new URL(response.url()).pathname !== TRUST_PATH || !response.ok()) return;
      const body = await response.json().catch(() => null);
      if (body) center = body.data === null ? null : body.data?.decision_center;
    });
    const session = await signInReadOnly(page);
    await page.reload(); // read the card again with the guard already armed
    await dismissOverlays(page);
    await expect.poll(() => center !== undefined, { timeout: 30_000 }).toBe(true);

    if (center === null) {
      await expect(trustCard(page)).toHaveCount(0);
      report('6895-real', { branch: 'campus-has-no-score', card: 'absent' });
    } else {
      const keys = center.decisions.map((item) => item.key);
      const label = keys.length ? `${keys.length} 件待處理` : '沒有待處理';
      const card = trustCard(page);
      await expect(card.locator('summary').first()).toContainText('課表正確度');
      await expect(card.locator('summary strong').first()).toHaveText(label);
      await card.locator('summary').first().click();
      const shown = await card.innerText();
      expect(/\/\s*100/.test(shown), 'the card must not print a score out of 100').toBe(false);

      // Deployed backend half of #6894.
      const stranded = center.decisions.find((item) => item.key === 'stranded_paid');
      if (stranded) {
        expect(stranded.severity).toBe('warning');
        expect((center.score_rules?.hard_caps || []).includes('stranded_paid')).toBe(false);
        expect(stranded.people.every((person) => 'subject_name' in person)).toBe(true);
      }
      const texts = [center.headline, ...center.decisions.flatMap((item) =>
        [item.title, item.why, item.next_step, item.action_label])];
      expect(texts.filter((text) => /owner|critical|score|硬門檻|封頂/i.test(String(text))).length,
        'server texts must not carry internal words').toBe(0);
      report('6895-real', { branch: stranded ? 'has-unbooked-lessons' : 'no-unbooked-lessons', keys, label });
    }
    expectNoWrites(session);
  });

  test('#6895 課表正確度：只有例行待辦時寫「1 件待處理」（合成回應）', async ({ page }) => {
    const session = await signInReadOnly(page);
    const stranded = TRUST_CENTER.decisions[0];
    const person = { ...stranded.people[0], subject_name: '數學' };
    const center = { ...TRUST_CENTER, headline: '有 1 件例行待辦：補排課或聯繫家長。不是資料出錯。',
      critical_count: 0, warning_count: 1,
      decisions: [{ ...stranded, severity: 'warning', people: [person], people_total: 1 }] };
    await page.context().route((url) => url.pathname === TRUST_PATH,
      (route) => route.fulfill({ json: { data: { decision_center: center } } }));
    await page.reload();
    await dismissOverlays(page);

    const card = trustCard(page);
    await expect(card.locator('summary strong').first()).toHaveText('1 件待處理');
    await expect(card.locator('summary strong').first()).toHaveClass(/director-trust-note__count--neutral/);
    await card.locator('summary').first().click();
    await expect(card.getByRole('heading', { name: '合成甲乙（數學）：還有堂數，沒排未來的課' })).toBeVisible();
    const jump = card.getByRole('button', { name: /到課程查找：/ });
    await expect(jump).toBeVisible();
    await expect(jump).toContainText('數學 · 剩 3 堂');
    await expect(card).not.toContainText('/100');
    report('6895-synthetic', { label: '1 件待處理', tone: 'neutral' });
    expectNoWrites(session);
  });

  test('#6896 #6887 新增課程主畫面：欄位順序、用語、沒有繳費日期', async ({ page }) => {
    const session = await signInReadOnly(page);
    await openPageFromSidebarSearch(page, { role: 'director', pageKey: 'course-mgmt',
      readySelector: '[data-testid="course-header-create"]' });
    await page.getByTestId('course-header-create').click();
    const modal = page.locator('.universal-scheduler-modal');
    await expect(modal.getByRole('heading', { name: '新增課程', exact: true })).toBeVisible();
    await expect(modal.getByRole('button', { name: '建立課程', exact: true })).toBeVisible();

    const grid = modal.locator('.scheduler-layout .scheduler-card > .scheduler-grid').first();
    const order = () => grid.evaluate((element) => [...element.children].map((child) => (
      child.classList.contains('fee-estimate') ? '[預估費用]'
        : (child.querySelector(':scope > label')?.textContent || '').trim())));
    await expect.poll(order).toEqual(['學生 *', '老師 *', '科目 *', '上課類型 *', '單堂費用 *', '購買總堂數 *',
      '[預估費用]', '開課日 *', '繳費方式 *']);
    await expect(grid.locator(':scope > .fee-estimate')).toContainText('NT$');

    const more = modal.getByTestId('scheduler-more');
    await expect(more.locator('summary')).toHaveText('進階設定');
    await more.locator('summary').click();
    const stale = async () => {
      const text = await modal.innerText();
      return ['繳費日期', '開課日：', '欄位設定', '更多設定', '寫入堂次', '通用排課', '儲存排課', 'fallback']
        .filter((word) => text.includes(word));
    };
    expect(await stale(), 'stale wording in the common course form').toEqual([]);

    await grid.locator('select:has(option[value="monthly"])').selectOption('monthly');
    await expect.poll(order).toEqual(['學生 *', '老師 *', '科目 *', '上課類型 *', '單堂費用 *', '結算日 *',
      '課程結束日 *', '[預估費用]', '開課日 *', '繳費方式 *']);
    expect(await stale(), 'stale wording in the monthly form').toEqual([]);

    await grid.locator('select:has(option[value="tutoring"])').selectOption('tutoring');
    await expect(modal).toContainText('輔導課免費，不需填金額，也不會產生應收帳款。');
    await expect(grid.locator(':scope > .fee-estimate')).toHaveCount(0);

    await modal.getByRole('button', { name: '多科共用方案' }).click();
    await modal.getByRole('tab', { name: /月結制/ }).click();
    await expect(modal).toContainText('遇到沒有這一天的月份（例如 2 月），改用當月最後一天。');
    await expect(modal).not.toContainText('fallback');

    await modal.getByRole('button', { name: '取消', exact: true }).click();
    await expect(modal).toHaveCount(0);
    report('6896-6887', { entry: '課程查找', checked: ['order', 'wording', 'monthly', 'tutoring', 'package'] });
    expectNoWrites(session);
  });

  /** Synthetic course, lesson and teachers on the deployed app. Nothing here reaches campus data. */
  async function signInWithSyntheticLesson(page) {
    const context = page.context();
    const calendar = await installDirectorCalendarMocks(context, originOf());
    const session = await signInReadOnly(page);
    await context.route((url) => /^\/api\/v1\/student-classes\/(99|100)\//.test(url.pathname),
      (route) => (route.request().method() === 'GET' ? route.fulfill({ json: { data: null } }) : route.fallback()));
    await calendar.install();
    await page.clock.setFixedTime(new Date('2026-11-09T11:00:00Z'));
    return session;
  }

  test('#6885 課程設定換老師：生效日只能選今天或更早，中文提示只出現一次', async ({ page }) => {
    const session = await signInWithSyntheticLesson(page);
    await openPageFromSidebarSearch(page, { role: 'director', pageKey: 'course-mgmt',
      readySelector: '[data-testid="course-header-create"]' });
    // The settings form opens from the course manager drawer, or from ⋯ → 編輯 when that is off.
    await expect(page.getByTestId('course-row-actions').first()).toBeVisible({ timeout: 20_000 });
    const managed = await page.getByTestId('course-manager-open').count() > 0;
    let drawer = page.getByTestId('course-edit-dialog');
    if (managed) {
      await page.getByTestId('course-manager-open').first().click();
      drawer = page.getByTestId('course-manager');
      await drawer.getByTestId('course-manager-tab-settings').click();
    } else {
      await page.getByRole('button', { name: /的更多課程操作/ }).first().click();
      await page.getByRole('menuitem', { name: '編輯', exact: true }).click();
    }
    const form = drawer.locator('.course-form-wrapper');
    const teacher = form.getByRole('combobox', { name: '老師' });
    const original = await teacher.inputValue();
    await teacher.selectOption(original === '5' ? '6' : '5');

    const effective = form.getByTestId('teacher-effective-date');
    await expect(effective).toHaveAttribute('max', '2026-11-09');
    await expect(form).toContainText('新老師生效日（留空為今天）');
    await effective.fill('2026-11-10');
    const note = drawer.getByText('新老師的生效日只能選今天或更早。');
    await expect(note).toHaveCount(1);
    await expect(note).toHaveText(/若只換未來某一堂的老師，請到該堂選「(調課或換老師|代課)」。/);
    await expect(drawer.getByRole('button', { name: managed ? '儲存課程設定' : '儲存', exact: true })).toBeDisabled();

    await effective.fill('2026-11-09');
    await expect(note).toHaveCount(0);
    await effective.fill('');
    await teacher.selectOption(original);
    await expect(effective).toHaveCount(0);
    report('6885-synthetic', { entry: managed ? 'course-manager' : 'edit-dialog', future_date: 'refused-once', today: 'accepted', saved: false });
    expectNoWrites(session);
  });

  test('#6888 調課選到過去日期：說明原因，確認鈕不能按', async ({ page }) => {
    const session = await signInWithSyntheticLesson(page);
    await openPageFromSidebarSearch(page, { role: 'director', pageKey: 'calendar',
      readySelector: 'button:text-is("週檢視")' });
    await page.getByRole('button', { name: '週檢視', exact: true }).click();
    await page.locator('.course-block').filter({ hasText: 'Synthetic Move' }).click();
    await page.getByRole('button', { name: '🔄 調課', exact: true })
      .or(page.getByRole('button', { name: '調課或換老師', exact: true })).click();

    const date = page.locator('#cal-reschedule-date');
    const dialog = page.getByRole('dialog').filter({ has: date });
    await date.fill('');
    await expect(dialog.getByRole('button', { name: '請選擇新日期' })).toBeDisabled();
    await date.fill('2026-11-08');
    const warning = dialog.locator('#cal-date-error');
    await expect(warning).toContainText(DATE_NOTE);
    await expect(warning).toContainText('請在「意見與建議」填寫原日期和實際上課日。');
    await expect(date).toHaveAttribute('aria-invalid', 'true');
    const confirm = dialog.getByRole('button', { name: /確認調課|儲存|確認/ });
    await expect(confirm).toBeDisabled();

    await date.fill('2026-11-09');
    await expect(warning).toHaveCount(0);
    await page.keyboard.press('Escape');
    await expect(date).toHaveCount(0);
    report('6888-synthetic', { entry: 'calendar', past_date: 'explained-and-disabled', submitted: false });
    expectNoWrites(session);
  });
});
