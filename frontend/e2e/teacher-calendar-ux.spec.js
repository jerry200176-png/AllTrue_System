// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';

const session = {
  access_token: 'e2e-teacher-token',
  token: 'e2e-teacher-token',
  user: { id: 9001, role: 'teacher', name: 'E2E Teacher', must_change_password: false },
};

function getMondayOfCurrentWeek() {
  const d = new Date();
  const day = d.getDay();
  const monday = new Date(d.setDate(d.getDate() - day + (day === 0 ? -6 : 1)));
  return `${monday.getFullYear()}-${String(monday.getMonth() + 1).padStart(2, '0')}-${String(monday.getDate()).padStart(2, '0')}`;
}

async function installCalendarMocks(page, { mode = 'normal' } = {}) {
  await page.addInitScript((sess) => {
    localStorage.setItem('alltrue_session', JSON.stringify(sess));
    localStorage.setItem('app_branch', '1');
    localStorage.setItem('notifications_sound_enabled', '0');
  }, session);

  const mondayStr = getMondayOfCurrentWeek();
  // GET /student-classes supplies a numeric key and a separate display name (#6383).
  const courses = mode === 'empty' ? [] : [
    { id: 101, student_id: 1, student_name: '王小明', teacher_id: 9001, teacher_name: 'E2E Teacher', subject: 'math', class_type: 'one_on_one', day_of_week: 1, start_time: '14:00', end_time: '16:00', duration_hours: 2, status: 'active', room_id: 82731, room_name: 'A101', weeks: [1, 2, 3, 4, 5] },
    { id: 102, student_id: 2, student_name: '測試長姓名學生用來驗證課表卡片排版折行與彈窗資訊是否正常顯示不爆版', teacher_id: 9001, teacher_name: 'E2E Teacher', subject: '國中會考英文總複習衝刺高分保證班', class_type: 'one_on_two', day_of_week: 1, start_time: '16:30', end_time: '18:30', duration_hours: 2, status: 'active', room_id: 82732, room_name: 'B202', weeks: [1, 2, 3, 4, 5] },
  ];
  const sessions = mode === 'empty' ? [] : [
    { id: 201, class_session_id: 201, student_id: 1, student_class_id: 101, branch_id: 1, session_date: mondayStr, start_time: '14:00', end_time: '16:00', student_name: '王小明', subject_name: '數學', status: 'attended', roll_call_status: 'done' },
  ];

  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (mode === 'loading') return;
    if (path.includes('/student-classes')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: courses, meta: { total: courses.length, last_page: 1 } }) });
    if (path.includes('/class-sessions')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ api_kind: 'projection', completeness: 'full', data: sessions, by_class: {} }) });
    if (path.includes('/schedules')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    if (path.includes('/teachers')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [{ id: 9001, username: 'E2E Teacher', name: 'E2E Teacher' }] }) });
    if (path.includes('/students')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [{ id: 1, name: '王小明' }, { id: 2, name: '測試長姓名學生用來驗證課表卡片排版折行與彈窗資訊是否正常顯示不爆版' }] }) });
    if (path.includes('/branches')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [{ id: 1, name: '台北總部' }] }) });
    if (path.includes('/learning-records')) return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('evaluation records in the calendar session sheet', () => {
  test.use({ isMobile: true, hasTouch: true });
  // Field names as the learning-record list really sends them (in-app #648).
  const evaluationRecord = { id: 510, SessionDate: '2026-01-12', student_class_label: '數學', teacher_name: '合成數學教師', Status: 'approved', Progress: '合成進度' };

  for (const [width, height] of [[390, 844], [402, 874]]) {
    test(`distinguishes loading failure from empty records and retries in place @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await installCalendarMocks(page);
      let reads = 0;
      await page.route(/\/api\/v1\/learning-records\?student_class_id=101&end_date=\d{4}-\d\d-\d\d&per_page=100$/, (route) => {
        reads++;
        if (reads === 1) return route.fulfill({ status: 503, json: { message: '合成評量服務暫時無法使用' } });
        return route.fulfill({
          json: { data: reads === 2 ? [evaluationRecord] : [] },
        });
      });
      await page.goto('/pilot-mount.html?page=calendar&role=teacher');
      const card = page.locator('.course-block').filter({ hasText: '王小明' }).first();
      await card.tap();

      const sheet = page.locator('.session-edit-modal');
      const evaluation = sheet.getByRole('region', { name: '評量紀錄' });
      const empty = evaluation.getByText('（尚無評量紀錄）', { exact: true });
      await expect(evaluation.getByRole('alert')).toHaveText('評量紀錄載入失敗');
      await expect(empty).toHaveCount(0);
      const retry = evaluation.getByRole('button', { name: '重新載入評量' });
      await retry.scrollIntoViewIfNeeded();
      await expect(retry).toBeInViewport({ ratio: 1 });
      expect((await retry.boundingBox())?.height).toBeGreaterThanOrEqual(44);
      await retry.tap();
      await expect(evaluation.getByRole('row', { name: /合成數學教師.*已審核/ })).toBeVisible();
      await expect(evaluation.getByRole('alert')).toHaveCount(0);
      await expect(evaluation).toBeFocused();
      expect(reads).toBe(2);
      expect(await sheet.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);

      await sheet.getByRole('button', { name: '關閉單堂檢視', exact: true }).tap();
      await expect(sheet).toHaveCount(0);
      await card.tap();
      await expect(empty).toBeVisible();
      await expect(retry).toHaveCount(0);
      expect(reads).toBe(3);
    });
  }

  test('explains access failures without offering an ineffective retry', async ({ page }) => {
    await page.setViewportSize({ width: 402, height: 874 });
    await installCalendarMocks(page);
    let status = 401;
    await page.route(/\/api\/v1\/learning-records\?student_class_id=101&end_date=\d{4}-\d\d-\d\d&per_page=100$/, route => route.fulfill({
      status,
      json: { message: '合成評量存取失敗' },
    }));
    await page.goto('/pilot-mount.html?page=calendar&role=teacher');
    const card = page.locator('.course-block').filter({ hasText: '王小明' }).first();
    const sheet = page.locator('.session-edit-modal');
    const evaluation = sheet.getByRole('region', { name: '評量紀錄' });
    for (const responseStatus of [401, 403]) {
      status = responseStatus;
      await card.tap();
      await expect(evaluation.getByRole('alert')).toHaveText('評量紀錄無法查看，請確認登入狀態與存取權限。');
      await expect(evaluation.getByRole('button', { name: '重新載入評量' })).toHaveCount(0);
      await expect(evaluation.getByText('（尚無評量紀錄）', { exact: true })).toHaveCount(0);
      await sheet.getByRole('button', { name: '關閉單堂檢視', exact: true }).tap();
      await expect(sheet).toHaveCount(0);
    }
  });

  test('keeps the selected course records when another course finishes loading late', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await installCalendarMocks(page);
    const firstRequestStarted = Promise.withResolvers();
    const firstRequestMayFinish = Promise.withResolvers();
    await page.route(/\/api\/v1\/learning-records\?student_class_id=(101|102)&end_date=\d{4}-\d\d-\d\d&per_page=100$/, async (route) => {
      const courseId = new URL(route.request().url()).searchParams.get('student_class_id');
      if (courseId === '101') {
        firstRequestStarted.resolve();
        await firstRequestMayFinish.promise;
      }
      const teacher_name = courseId === '101' ? '合成第一堂教師' : '合成第二堂教師';
      return route.fulfill({ json: { data: [{ ...evaluationRecord, teacher_name }] } });
    });

    try {
      await page.goto('/pilot-mount.html?page=calendar&role=teacher');
      await page.locator('.course-block').filter({ hasText: '王小明' }).first().tap();
      await firstRequestStarted.promise;
      const sheet = page.locator('.session-edit-modal');
      await sheet.getByRole('button', { name: '關閉單堂檢視', exact: true }).tap();
      await expect(sheet).toHaveCount(0);
      await page.locator('.course-block').filter({ hasText: '測試長姓名學生' }).first().tap();
      const currentRecord = sheet.getByRole('row', { name: /合成第二堂教師/ });
      await expect(currentRecord).toBeVisible();

      const lateResponse = page.waitForResponse(response => response.url().includes('/learning-records?student_class_id=101'));
      firstRequestMayFinish.resolve();
      await (await lateResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(currentRecord).toBeVisible();
      await expect(sheet.getByRole('row', { name: /合成第一堂教師/ })).toHaveCount(0);
    } finally {
      firstRequestMayFinish.resolve();
    }
  });
});

test.describe('Teacher "我的課表" Desktop & Mobile UX Verification', () => {
  const viewports = [
    { name: 'desktop', width: 1280, height: 800 },
    { name: 'tablet-768', width: 768, height: 1024 },
    { name: 'mobile-412', width: 412, height: 915 },
    { name: 'mobile-390', width: 390, height: 844 },
  ];

  for (const vp of viewports) {
    test(`verifies sticky headers, today indicator, and no horizontal overflow on ${vp.name} (${vp.width}x${vp.height})`, async ({ page }) => {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await installCalendarMocks(page);

      await page.goto('/pilot-mount.html?page=calendar&role=teacher');
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
      await expect(page.getByRole('heading', { name: '我的課表', exact: true })).toBeVisible();

      // 2. Verify weekday headers exist and "Today" indicator
      const gridWrapper = page.locator('.week-overview-grid-wrapper');
      await expect(gridWrapper).toBeVisible();
      const dayHeaders = page.locator('.day-col-header');
      await expect(dayHeaders.first()).toBeVisible();

      const todayPill = page.locator('.day-col-today-pill, .day-tab-today-pill');
      if (await todayPill.count() > 0) await expect(todayPill.first()).toHaveText('今天');

      // 3. Verify sticky weekday headers while vertically scrolling
      await gridWrapper.evaluate((el) => { el.scrollTop = 350; });
      await page.waitForTimeout(100);
      const scrolledHeaderBox = await dayHeaders.first().boundingBox();
      const wrapperBox = await gridWrapper.boundingBox();
      if (wrapperBox && scrolledHeaderBox) {
        expect(scrolledHeaderBox.y).toBeLessThanOrEqual(wrapperBox.y + 10);
        expect(scrolledHeaderBox.y).toBeGreaterThanOrEqual(wrapperBox.y - 10);
      }

      // 4. Verify no horizontal overflow of the root document
      const hasHorizontalOverflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
      expect(hasHorizontalOverflow).toBe(false);

      // 5. Verify course card touch target sizing (>= 43px effective touch target)
      const courseBlocks = page.locator('.course-block');
      await expect(courseBlocks.first()).toBeVisible();
      const firstCardBox = await courseBlocks.first().boundingBox();
      if (firstCardBox) expect(firstCardBox.height).toBeGreaterThanOrEqual(43);

      // 6. Verify teacher course card click opens detail modal with correct permissions
      await courseBlocks.first().click();
      const modal = page.locator('.session-edit-modal');
      await expect(modal).toBeVisible();
      await expect(modal.getByRole('heading', { name: '單堂詳細資訊' })).toHaveText('單堂詳細資訊');

      // Details displayed & financial privacy guarded
      await expect(courseBlocks.first()).toContainText('王小明');
      await expect(modal.locator('.ss-input')).toHaveAttribute('placeholder', '王小明');
      await expect(modal).toContainText('分校#1 · 教室 A101');
      await expect(modal).not.toContainText('82731');
      await expect(modal).toContainText('點名狀態');
      await expect(modal.locator('text=本堂費用')).toHaveCount(0);
      await expect(modal.locator('text=一堂課費用')).toHaveCount(0);
      await expect(modal.locator('text=時段與費用')).toHaveCount(0);
      await expect(modal.locator('text=繳費狀態')).toHaveCount(0);

      // Forbidden actions strictly unavailable, safe actions present
      await expect(modal.locator('.action-btn.leave')).toHaveCount(0);
      await expect(modal.locator('.action-btn.reschedule')).toHaveCount(0);
      await expect(modal.locator('.action-btn.substitute')).toHaveCount(0);
      await expect(modal.locator('.action-btn.cancel-session')).toHaveCount(0);
      await expect(modal.locator('.actions button.danger')).toHaveCount(0);
      await expect(modal.locator('[data-testid="calendar-goto-attendance"]')).toBeVisible();
      await expect(modal.locator('[data-testid="calendar-goto-learning"]')).toBeVisible();

      // Modal fits viewport and closes cleanly
      const modalBox = await modal.boundingBox();
      if (modalBox) expect(modalBox.width).toBeLessThanOrEqual(vp.width + 2);
      await modal.locator('button.ghost', { hasText: '關閉' }).click();
      await expect(modal).not.toBeVisible();
    });
  }

  for (const width of [375, 1280]) {
    test(`teacher calendar session sheet supports keyboard and large text @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 800 });
      await installCalendarMocks(page);
      await page.goto('/pilot-mount.html?page=calendar&role=teacher');
      const card = page.locator('.course-block').first();
      await card.focus();
      await card.press('Enter');
      const sheet = page.getByRole('dialog', { name: '單堂詳細資訊' });
      await expect(sheet).toBeVisible();
      const label = sheet.locator('.session-info-key').first();
      const baseline = await label.evaluate(el => parseFloat(getComputedStyle(el).fontSize));
      await page.evaluate(() => { document.documentElement.dataset.textSize = 'large'; });
      expect(await label.evaluate(el => parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThan(baseline);
      await expect(sheet.getByRole('button', { name: '關閉單堂檢視' })).toBeInViewport();
      await expect(sheet.locator('[data-slot="sheet-footer"] button.ghost')).toBeInViewport();
      expect(await sheet.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      const report = await new AxeBuilder({ page }).include('.session-edit-modal').analyze();
      expect(report.violations.map(v => ({ rule: v.id, nodes: v.nodes.map(n => n.target) }))).toEqual([]);
      await page.keyboard.press('Escape');
      await expect(sheet).toHaveCount(0);
      await expect(card).toBeFocused();
    });
  }

  test('keeps a single usable feedback entry across phone, desktop and leaving the calendar', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 850 });
    await installCalendarMocks(page);
    await page.addInitScript(() => sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token'));
    await page.route('**/api/v1/me', route => route.fulfill({ json: { ...session.user, campuses: [1] } }));
    await page.route('**/api/v1/me/pin/status', route => route.fulfill({ json: { verified: true, pin_set: true } }));
    await page.route('**/api/v1/bugs**', route => route.fulfill({ json: { data: [] } }));
    await page.goto('/pilot-mount.html?page=app&role=teacher&app_page=calendar');
    const feedback = page.getByRole('button', { name: '提供意見與建議', exact: true });
    const floating = page.locator('.bug-launcher .fab');
    await expect(page.getByRole('heading', { name: '我的課表', exact: true })).toBeVisible();
    await expect(floating).toBeHidden();
    await expect(feedback).toHaveCount(1);
    await feedback.click();
    await expect(page.locator('#bug-report-description')).toHaveValue('');
    await page.keyboard.press('Escape');
    await expect(feedback).toBeFocused();

    await page.setViewportSize({ width: 1280, height: 850 });
    await expect(floating).toBeVisible();
    await expect(feedback).toHaveCount(1);
    await page.setViewportSize({ width: 375, height: 850 });
    await expect(floating).toBeHidden();
    await page.locator('.mobile-bottom-nav .mob-tab:not(.active):not(.mob-tab-more)').first().click();
    await expect(floating).toBeVisible();
    await expect(feedback).toHaveCount(1);
  });

  test('verifies long student and course names display without horizontal break', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await installCalendarMocks(page);
    await page.goto('/pilot-mount.html?page=calendar&role=teacher');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await expect(page.getByRole('heading', { name: '我的課表', exact: true })).toBeVisible();

    const longCard = page.locator('.course-block').filter({ hasText: '測試長姓名學生' });
    await expect(longCard).toBeVisible();
    await longCard.click();
    const modal = page.locator('.session-edit-modal');
    await expect(modal).toBeVisible();
    await expect(modal.locator('.ss-input')).toHaveAttribute('placeholder', '測試長姓名學生用來驗證課表卡片排版折行與彈窗資訊是否正常顯示不爆版');
    await expect(modal).toContainText('分校#1 · 教室 B202');
    await expect(modal).not.toContainText('82732');
    const modalBox = await modal.boundingBox();
    if (modalBox) expect(modalBox.width).toBeLessThanOrEqual(392);
    await modal.locator('button.ghost', { hasText: '關閉' }).click();
  });

  test('verifies empty state message and return CTA for teacher', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 800 });
    await installCalendarMocks(page, { mode: 'empty' });
    await page.goto('/pilot-mount.html?page=calendar&role=teacher');
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    await expect(page.getByRole('heading', { name: '我的課表', exact: true })).toBeVisible();

    const emptyState = page.locator('.week-overview-empty');
    await expect(emptyState).toBeVisible();
    await expect(emptyState).toContainText('本週尚無排課紀錄');
    await expect(emptyState).toContainText('若有授課安排需求，請聯繫分校行政或主任。');
    await expect(emptyState.locator('button', { hasText: '回到今天' })).toBeVisible();
  });
});
