// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { readFile } from 'node:fs/promises';
import { mockLearningSchedule, scheduleDates, scheduleStudent, scheduleSubject } from './fixtures/learningSchedule.js';

const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '1440', width: 1440, height: 900 },
];

for (const role of ['director', 'teacher']) {
  test(`learning review queue is accessible in portrait for ${role}`, async ({ page }) => {
    await openLearningPilot(page, viewports[0], role);
    const queue = page.locator('.lr-review-tabs');
    await expect(queue.getByRole('tab', { selected: true })).toHaveCount(1);
    const modeLabel = role === 'teacher' ? '評量待辦與家長回覆' : '學習評量與家長留言';
    const scan = new AxeBuilder({ page }).include('.lr-review-tabs').include('[data-guide="learning-header"]')
      .include(`[role="tablist"][aria-label="${modeLabel}"]`);
    if (role === 'teacher') {
      const scheduleStatus = '[data-guide="learning-teacher-schedule"] [role="status"]';
      await expect(page.locator(scheduleStatus)).toHaveText('今日無排課');
      scan.include(scheduleStatus);
    }
    const { violations } = await scan.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
  });
}

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`learning header actions stay reachable in portrait @${viewport.width}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openLearningPilot(page, viewport, 'teacher');
    const header = page.locator('[data-guide="learning-header"]');
    const refresh = header.getByRole('button', { name: '重新整理' });
    await expect(refresh).toBeEnabled();
    const reloaded = page.waitForRequest(request => new URL(request.url()).pathname === '/api/v1/learning-records');
    await refresh.click();
    await reloaded;
    await expect(refresh).toBeEnabled();

    await header.getByRole('button', { name: '草稿' }).click();
    await expect(page.getByText('目前沒有未完成的草稿')).toBeVisible();
    await page.getByRole('button', { name: '關閉草稿' }).click();
    await header.getByRole('button', { name: '匯出評量圖' }).click();
    const exportDialog = page.getByRole('dialog', { name: '匯出學習評量圖' });
    await expect(exportDialog).toBeVisible();
    await exportDialog.getByRole('button', { name: '關閉' }).click();
    await expect(header.getByRole('button', { name: '匯出評量圖' })).toBeFocused();

    const requestSeen = Promise.withResolvers();
    const responseHeld = Promise.withResolvers();
    await page.route('**/api/v1/learning-records?**', async route => {
      const params = new URL(route.request().url()).searchParams;
      if (params.get('per_page') !== '200') return route.fallback();
      requestSeen.resolve();
      await responseHeld.promise;
      return route.fulfill({ json: { data: [] } }).catch(() => {});
    });
    const exportButton = header.getByRole('button', { name: '匯出評量圖' });
    await exportButton.click();
    await exportDialog.getByRole('button', { name: '開始匯出' }).click();
    await requestSeen.promise;
    await expect(exportDialog.getByRole('status')).toContainText('正在查詢');
    if (viewport.width === 390) await exportDialog.getByRole('button', { name: '取消' }).click();
    else await page.keyboard.press('Escape');
    responseHeld.resolve();
    await expect(exportDialog).toHaveCount(0);
    await expect(exportButton).toBeFocused();

    const writeFromSchedule = header.getByRole('button', { name: '從課表填寫' });
    await expect(writeFromSchedule).toBeInViewport({ ratio: 1 });
    await writeFromSchedule.focus();
    await page.keyboard.press('Enter');
    const schedule = page.locator('[data-guide="learning-teacher-schedule"]');
    await expect(schedule).toBeFocused();
    await expect(schedule.getByRole('heading', { name: '課表' })).toBeInViewport();
    await expect(schedule.getByRole('status')).toHaveText('今日無排課');

    const modeTabs = page.getByRole('tablist', { name: '評量待辦與家長回覆' });
    const assessmentsTab = modeTabs.getByRole('tab', { name: '評量待辦' });
    const repliesTab = modeTabs.getByRole('tab', { name: '家長回覆' });
    const modePanel = page.locator('#lr-mode-panel');
    for (const tab of [assessmentsTab, repliesTab]) {
      await expect(tab).toHaveAttribute('aria-controls', 'lr-mode-panel');
      expect((await tab.boundingBox())?.height).toBeGreaterThanOrEqual(44);
    }
    await repliesTab.click();
    await expect(header.getByRole('heading', { name: '家長回覆' })).toBeVisible();
    await expect(header.getByRole('button')).toHaveCount(0);
    await expect(modePanel).toHaveAttribute('aria-labelledby', 'lr-mode-parent-messages');
    await repliesTab.press('ArrowUp');
    await expect(assessmentsTab).toBeFocused();
    await expect(modePanel).toHaveAttribute('aria-labelledby', 'lr-mode-records');
  });

  test(`assessment drafts scroll and only clear the confirmed draft @${viewport.width}`, async ({ page }) => {
    let iconFontRequests = 0;
    await page.route(/\/material-symbols-outlined[^/]*\.woff2(?:\?.*)?$/, route => {
      iconFontRequests++;
      return route.fulfill({ status: 503 });
    });
    const student = 'SyntheticDraftNameWithoutSpaces'.repeat(3);
    const currentKey = 'lr_draft_v1_9001_branch_1_901';
    const otherBranchKey = 'lr_draft_v1_9001_branch_2_901';
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(({ student, currentKey, otherBranchKey }) => {
      Object.defineProperty(navigator, 'standalone', { value: true });
      localStorage.setItem('alltrue_text_size', 'large');
      const draft = {
        _version: 1, _savedAt: Date.now(), _teacherId: 9001, _classSessionId: 901,
        _studentName: student, _subject: 'MathematicsWritingPractice'.repeat(3),
        _sessionDate: '2026-12-04', _startTime: '10:00', _endTime: '11:00', Progress: '合成草稿',
      };
      localStorage.setItem(currentKey, JSON.stringify(draft));
      localStorage.setItem(otherBranchKey, JSON.stringify({ ...draft, _studentName: '其他分校草稿' }));
      for (let index = 1; index <= 9; index++) {
        const sessionId = 901 + index;
        const lesson = index === 1
          ? { _studentName: student, _subject: '英文', _startTime: '15:00', _endTime: '16:00' }
          : { _studentName: `測試學生 ${index}` };
        localStorage.setItem(`lr_draft_v1_9001_branch_1_${sessionId}`, JSON.stringify({
          ...draft, ...lesson, _classSessionId: sessionId, _savedAt: draft._savedAt - index,
        }));
      }
    }, { student, currentKey, otherBranchKey });
    const writes = [];
    page.on('request', request => {
      if (new URL(request.url()).pathname.startsWith('/api/v1/learning-records') && request.method() !== 'GET') writes.push(request.method());
    });
    await openLearningPilot(page, viewport, 'teacher');
    const trigger = page.getByRole('button', { name: /^草稿(?:\s|$)/ });
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: '未完成草稿' });
    const close = dialog.getByRole('button', { name: '關閉草稿' });
    const item = dialog.getByRole('listitem').filter({ hasText: student }).filter({ hasText: '10:00–11:00' });
    const deleteButton = item.getByRole('button', { name: /清除.*Mathematics.*10:00–11:00/ });
    const otherLesson = dialog.getByRole('button', { name: /清除.*英文.*15:00–16:00/ });
    await expect(close).toBeFocused();
    await expect(dialog.getByRole('listitem')).toHaveCount(10);
    await expect(dialog.getByText('其他分校草稿')).toHaveCount(0);
    await page.evaluate(async () => { await document.fonts.ready; });
    expect(iconFontRequests).toBeGreaterThan(0);
    const layout = await dialog.evaluate((element) => {
      const bounds = element.getBoundingClientRect();
      const body = element.querySelector('.lr-draft-panel-body');
      const name = element.querySelector('.lr-draft-item-student');
      const range = document.createRange();
      range.selectNodeContents(name);
      return {
        inside: bounds.left >= 0 && bounds.right <= innerWidth && bounds.top >= 0 && bounds.bottom <= innerHeight,
        wraps: range.getClientRects().length > 1,
        scrolls: body.scrollHeight > body.clientHeight,
        horizontal: body.scrollWidth > body.clientWidth,
      };
    });
    expect(layout).toEqual({ inside: true, wraps: true, scrolls: true, horizontal: false });
    await expect(deleteButton.locator('svg')).toBeVisible();
    for (const control of [close, deleteButton]) {
      const size = await control.evaluate(element => [element.offsetWidth, element.offsetHeight]);
      expect(size.every(dimension => dimension >= 44)).toBe(true);
    }
    const { violations } = await new AxeBuilder({ page }).include('.lr-draft-panel')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
    await dialog.getByText('測試學生 9', { exact: true }).scrollIntoViewIfNeeded();
    await expect(dialog.getByText('測試學生 9', { exact: true })).toBeInViewport();
    await deleteButton.click();
    const confirmation = page.getByRole('alertdialog', { name: '清除這份草稿？' });
    const cancel = confirmation.getByRole('button', { name: '取消' });
    await expect(confirmation).toHaveAccessibleDescription(/SyntheticDraftName.*Mathematics.*2026-12-04.*10:00–11:00/);
    await expect(cancel).toBeFocused();
    await cancel.click();
    await expect(deleteButton).toBeFocused();
    await expect(item).toBeVisible();
    expect(await page.evaluate(key => localStorage.getItem(key) !== null, currentKey)).toBe(true);

    await deleteButton.click();
    await confirmation.getByRole('button', { name: '清除草稿' }).click();
    await expect(item).toHaveCount(0);
    await expect(otherLesson).toHaveCount(1);
    await expect(dialog.getByRole('listitem')).toHaveCount(9);
    await expect(close).toBeFocused();
    expect(await page.evaluate(([current, other]) => [localStorage.getItem(current), !!localStorage.getItem(other)], [currentKey, otherBranchKey])).toEqual([null, true]);
    expect(writes).toEqual([]);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(trigger).toHaveAccessibleName(/草稿.*9/);
    await expect(trigger).toBeFocused();
  });
}

test.describe('assessment previous check result (in-app #505)', () => {
  test.use({ hasTouch: true, isMobile: true });

  for (const viewport of [{ name: 'iphone-17e', width: 390, height: 844 }, { name: 'iphone-17', width: 402, height: 874 }]) {
    test(`assessment saves the tapped previous check result @${viewport.name}`, async ({ page }) => {
      const previousCheck = { id: 400, session_date: '2026-12-03', next_check: '移項三題' };
      const approved = {
        id: 501, StudentID: 401, student_id: 401, student_name: '合成學生', TeacherID: 9001,
        StudentClassID: 201, ClassSessionID: 901, Subject: '數學', Status: 'approved',
        SessionDate: '2026-12-09', StartTime: '10:00', EndTime: '11:00', Progress: '已有課堂紀錄',
      };
      const saves = [];
      await page.clock.setFixedTime(new Date('2026-12-10T05:00:00Z'));
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await openLearningPilot(page, viewport, 'director', async () => {
        await page.route('**/api/v1/learning-records?**', route => route.fulfill({
          json: { data: [approved], total: 1, current_page: 1, last_page: 1, status_counts: { approved: 1 } },
        }));
        await page.route('**/latest-approved-summary?**', route => route.fulfill({
          json: { summary: null, previous_check: previousCheck },
        }));
        await page.route('**/api/v1/learning-records/501', route => {
          expect(route.request().method()).toBe('POST');
          const body = route.request().postDataJSON();
          saves.push(body);
          return route.fulfill({ json: { ...approved, ...body, Status: 'pending' } });
        });
      });
      await page.locator('#lr-review-tab-approved').tap();
      await page.getByRole('button', { name: '編輯評量', exact: true }).tap();
      const editor = page.getByRole('dialog', { name: '編輯評量' });
      const check = editor.getByTestId('lr-prev-check');
      await expect(check).toContainText(previousCheck.next_check);
      await check.getByText('還不會', { exact: true }).tap();
      await expect(check.getByRole('radio', { name: '還不會' })).toBeChecked({ timeout: 2500 });
      await expect(editor.getByLabel('下次要驗收什麼')).toHaveValue(previousCheck.next_check);
      await editor.getByRole('button', { name: '儲存變更' }).tap();
      await expect(editor).toHaveCount(0);
      expect(saves).toEqual([expect.objectContaining({
        CheckResult: 'not_yet', check_of_record_id: previousCheck.id, check_text: previousCheck.next_check,
        NextCheck: previousCheck.next_check,
      })]);
    });

    test(`assessment loads the selected schedule's previous check @${viewport.name}`, async ({ page }) => {
      const checkText = '用自己的話解釋移項';
      const nextCheck = '下一堂檢查分配律';
      const summaryReads = [];
      const saves = [];
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await openLearningPilot(page, viewport, 'teacher', async () => {
        await mockLearningSchedule(page);
        await page.route('**/api/v1/learning-records?**', route => route.fulfill({
          json: { data: [], total: 0, last_page: 1 },
        }));
        await page.route('**/latest-approved-summary?**', route => {
          const query = new URL(route.request().url()).searchParams;
          summaryReads.push([query.get('student_class_id'), query.get('session_date'), query.get('start_time')]);
          return route.fulfill({ json: { summary: null, previous_check: { id: 400, session_date: '2026-11-25', next_check: checkText } } });
        });
        await page.route('**/api/v1/learning-records', route => {
          expect(route.request().method()).toBe('POST');
          const body = route.request().postDataJSON();
          saves.push(body);
          return route.fulfill({ json: { ...body, id: 501, Status: 'pending' } });
        });
      });
      await page.getByRole('button', { name: '從課表填寫' }).tap();
      const lesson = page.locator('[data-guide="learning-teacher-schedule"]').getByRole('listitem').filter({ hasText: '09:00' });
      await lesson.getByRole('button', { name: /填評量/ }).tap();
      const editor = page.getByRole('dialog', { name: '新增學習評量' });
      const check = editor.getByTestId('lr-prev-check');
      await expect(check).toContainText(checkText, { timeout: 3500 });
      await editor.getByLabel('授課進度', { exact: true }).fill('已說明例題');
      await editor.getByLabel('下次要驗收什麼').fill(nextCheck);
      await check.getByText('還不會', { exact: true }).tap();
      await expect(editor.getByLabel('下次要驗收什麼')).toHaveValue(nextCheck);
      await editor.getByRole('button', { name: '提交評量' }).tap();
      await expect(editor).toHaveCount(0);
      expect(summaryReads).toEqual([['201', scheduleDates.today, '09:00']]);
      expect(saves).toEqual([expect.objectContaining({
        ClassSessionID: 901, CheckResult: 'not_yet', check_of_record_id: 400, check_text: checkText, NextCheck: nextCheck,
      })]);
    });
  }
});

test('learning export downloads a PNG after retrying in portrait', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.addInitScript(() => Object.defineProperty(navigator, 'standalone', { value: true }));
  await openLearningPilot(page, viewports[0]);
  let attempts = 0;
  await page.route('**/api/v1/learning-records?**', route => {
    const params = new URL(route.request().url()).searchParams;
    if (params.get('per_page') !== '200' || params.get('start_date') !== '2026-10-04' || params.get('end_date') !== '2026-10-06') return route.fallback();
    attempts += 1;
    if (attempts === 1) return route.fulfill({ status: 500, json: { message: 'Synthetic export failure' } });
    return route.fulfill({ json: { data: [{
      student_id: 1, student_name: '測試學生甲', teacher_name: '測試老師',
      Subject: '數學', SessionDate: '2026-10-05', StartTime: '12:00', Progress: '正確計算分數。',
    }] } });
  });

  const openExport = page.getByRole('button', { name: '匯出評量圖' });
  await openExport.click();
  const dialog = page.getByRole('dialog', { name: '匯出學習評量圖' });
  await dialog.getByLabel('開始日期').fill('2026-10-04');
  const end = dialog.getByLabel('結束日期');
  await end.fill('2026-10-06');
  await end.blur();
  const submit = dialog.getByRole('button', { name: '開始匯出' });
  await submit.click();
  await expect.poll(() => attempts).toBe(1);
  await expect(dialog.getByRole('alert')).toContainText('查詢評量資料失敗');
  await expect(dialog.getByLabel('開始日期')).toHaveValue('2026-10-04');
  await expect(dialog.getByLabel('結束日期')).toHaveValue('2026-10-06');

  const downloadReady = page.waitForEvent('download');
  await submit.click();
  const download = await downloadReady;
  expect(download.suggestedFilename()).toMatch(/^評量報告_測試學生甲_2026-10-04[~_]2026-10-06\.png$/);
  expect(await download.failure()).toBeNull();
  const png = await readFile(await download.path());
  expect(png.subarray(0, 8).toString('hex')).toBe('89504e470d0a1a0a');
  await expect(dialog.getByRole('status')).toContainText('全部匯出完成');
  expect(attempts).toBe(2);
  await dialog.getByRole('button', { name: '完成', exact: true }).click();
  await expect(openExport).toBeFocused();
});

for (const { role, width, height } of [
  { role: 'director', width: 402, height: 874 },
  { role: 'teacher', width: 390, height: 844 },
]) {
  test(`assessment filters search and clear in portrait for ${role}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openLearningPilot(page, { width, height }, role);
    const filters = page.locator('[data-guide="learning-filters"]');
    const toggle = filters.getByRole('button', { name: '篩選條件' });
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.click();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    const search = filters.getByRole('button', { name: '搜尋', exact: true });
    const student = filters.getByLabel('搜尋學生');
    const teacher = filters.getByLabel('搜尋老師');
    const subject = filters.getByLabel('科目', { exact: true });
    await expect(teacher).toHaveCount(role === 'director' ? 1 : 0);
    await expect(subject).toBeVisible();
    const start = filters.getByLabel('起始日期');
    const end = filters.getByLabel('結束日期');
    await start.fill('2026-10-05');
    await end.fill('2026-10-04');
    await expect(filters.getByRole('alert')).toHaveText('起始日期需早於或等於結束日期');
    await expect(search).toBeDisabled();
    await filters.getByRole('button', { name: '清除日期', exact: true }).click();
    await expect(start).toHaveValue('');
    await expect(start).toBeFocused();
    await expect(end).toHaveValue('');
    await expect(search).toBeEnabled();

    await student.fill('測試學生甲');
    const matchesStudent = page.waitForRequest(request => {
      const url = new URL(request.url());
      return url.pathname === '/api/v1/learning-records' && url.searchParams.get('student_name') === '測試學生甲';
    });
    await search.click();
    await matchesStudent;
    const clear = filters.getByRole('button', { name: '清除全部' });
    const cleared = page.waitForRequest(request => {
      const url = new URL(request.url());
      return url.pathname === '/api/v1/learning-records' && url.searchParams.has('sort') && !url.searchParams.has('student_name');
    });
    await clear.click();
    await cleared;
    await expect(toggle).toBeFocused();
    await expect(student).toHaveValue('');
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    const sizes = await filters.locator('button:visible, input:visible, select:visible').evaluateAll(items =>
      items.filter(el => {
        const r = el.getBoundingClientRect();
        return r.width < 44 || r.height < 44 || r.left < 0 || r.right > innerWidth + 1;
      }).map(el => el.outerHTML));
    expect(sizes).toEqual([]);
    const { violations } = await new AxeBuilder({ page }).include('[data-guide="learning-filters"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
    await toggle.click();
    await expect(student).toBeHidden();
  });
}

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`teacher opens the correct lesson from both schedule views @${viewport.width}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await openLearningPilot(page, viewport, 'teacher', mockLearningSchedule);
    const schedule = page.locator('[data-guide="learning-teacher-schedule"]');
    const entry = page.getByRole('button', { name: '從課表填寫' });
    await entry.click();
    await expect(schedule).toBeFocused();
    const lesson = schedule.getByRole('listitem').filter({ hasText: '09:00' });
    const fill = lesson.getByRole('button', { name: /填評量/ });
    await expect(lesson.getByText(scheduleStudent)).toBeVisible();
    await expect(lesson.getByText(scheduleSubject)).toHaveCSS('font-size', '17px');
    const leave = schedule.getByRole('listitem').filter({ hasText: '13:00' });
    await expect(leave.getByText('請假(待審)')).toBeVisible();
    await expect(leave.getByText('請假申請審核中，暫不需填寫評量')).toBeVisible();
    await expect(leave.getByRole('button')).toHaveCount(0);

    const editor = page.getByRole('dialog', { name: '新增學習評量' });
    for (const view of ['今日', '本週']) {
      await schedule.getByRole('button', { name: view, exact: true }).click();
      await expect(fill).toBeVisible();
      await fill.focus();
      await page.keyboard.press('Enter');
      await expect(editor).toBeVisible();
      await expect(editor.locator('.lr-readonly-field').filter({ hasText: scheduleDates.today })).toBeVisible();
      await expect(editor.locator('.lr-readonly-field').filter({ hasText: scheduleSubject })).toBeVisible();
      const close = editor.getByRole('button', { name: '關閉評量' });
      await expect(close).toBeFocused();
      await page.keyboard.press('Shift+Tab');
      expect(await editor.evaluate(el => el.contains(document.activeElement))).toBe(true);
      if (view === '本週') await page.keyboard.press('Escape');
      else await close.click();
      await expect(editor).toBeHidden();
      await expect(fill).toBeFocused();
    }

    const sunday = schedule.getByRole('heading', { name: /週日.*12\/6/ });
    await expect(sunday).toBeVisible();
    const future = schedule.getByRole('listitem').filter({ hasText: '15:00' });
    await expect(future.getByText('上課開始後開放填寫')).toBeVisible();
    await expect(future.getByRole('button')).toHaveCount(0);
    await schedule.getByRole('button', { name: '下一週' }).click();
    await expect(schedule.locator('.ts-week-label')).toHaveText('12/7 — 12/13');
    await schedule.getByRole('button', { name: '上一週' }).click();
    await expect(sunday).toBeVisible();
    expect(await schedule.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    const { violations } = await new AxeBuilder({ page }).include('[data-guide="learning-teacher-schedule"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
  });
}

test('a delayed assessment lookup cannot replace the lesson selected later', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  let finishOldLookup;
  const oldLookup = new Promise(resolve => { finishOldLookup = resolve; });
  let confirmOldLookupFinished;
  const oldLookupFinished = new Promise(resolve => { confirmOldLookupFinished = resolve; });
  let reads = 0;
  await openLearningPilot(page, { width: 402, height: 874 }, 'teacher', async page => {
    await mockLearningSchedule(page);
    await page.route('**/api/v1/class-sessions?**', route => route.fulfill({ json: { data: [
      { id: 901, student_class_id: 201, student_id: 401, session_date: scheduleDates.today, start_time: '09:00',
        end_time: '10:00', status: 'attended', learning_record_status: 'changes_requested', learning_record_id: 1201 },
      { id: 902, student_class_id: 201, student_id: 401, session_date: scheduleDates.today, start_time: '13:00',
        end_time: '14:00', status: 'attended', learning_record_status: 'missing' },
    ], last_page: 1 } }));
    await page.route('**/api/v1/learning-records?**', async route => {
      const params = new URL(route.request().url()).searchParams;
      if (params.get('for_conflict_lookup') !== '1') return route.fallback();
      expect(params.get('class_session_id')).toBe('901');
      const attempt = ++reads;
      if (attempt === 1) {
        await oldLookup;
        await route.fulfill({ status: 500, json: {} }).catch(() => {});
        confirmOldLookupFinished();
        return;
      }
      if (attempt === 2) return route.fulfill({ status: 500, json: {} });
      return route.fulfill({ json: { data: [{
        id: 1201, ClassSessionID: 901, StudentClassID: 201, StudentID: 401, TeacherID: 9001, Subject: scheduleSubject,
        SessionDate: scheduleDates.today, StartTime: '09:00', EndTime: '10:00',
        Progress: '先前已填的九點進度', Status: 'changes_requested',
      }] } });
    });
  });
  const schedule = page.locator('[data-guide="learning-teacher-schedule"]');
  const first = schedule.getByRole('listitem').filter({ hasText: '09:00' });
  const edit = first.getByRole('button', { name: /編輯評量/ });
  const later = schedule.getByRole('listitem').filter({ hasText: '13:00' }).getByRole('button', { name: /填評量/ });
  await edit.click();
  await expect.poll(() => reads).toBe(1);
  await later.click();
  const editor = page.getByRole('dialog', { name: '新增學習評量' });
  await expect(editor.locator('.lr-readonly-time[title="13:00"]')).toBeVisible();
  finishOldLookup();
  await oldLookupFinished;
  await expect(editor.locator('.lr-readonly-time[title="13:00"]')).toBeVisible();
  await editor.getByRole('button', { name: '關閉評量' }).click();
  await expect(later).toBeFocused();
  await expect(first.getByRole('alert')).toHaveCount(0);

  await edit.click();
  await expect(first.getByRole('alert')).toContainText('無法開啟這堂評量');
  await expect(edit).toBeFocused();
  await expect(editor).toHaveCount(0);
  await edit.click();
  const existing = page.getByRole('dialog', { name: '編輯評量' });
  await expect(existing.getByPlaceholder('紀錄本次上課內容...')).toHaveValue('先前已填的九點進度');
  await expect(first.getByRole('alert')).toHaveCount(0);
});

test('switching branches hides old lessons and ignores late schedule responses', async ({ page }) => {
  let releaseClasses;
  const delayedClasses = new Promise(resolve => { releaseClasses = resolve; });
  let releaseSessions;
  const delayedSessions = new Promise(resolve => { releaseSessions = resolve; });
  let branchTwoSessionReads = 0;
  const courses = {
    1: { id: 201, student_id: 401, student_name: '分校一學生', subject: '分校一數學' },
    2: { id: 202, student_id: 402, student_name: '分校二學生', subject: '分校二英文' },
  };
  await openLearningPilot(page, { width: 402, height: 874 }, 'teacher', async page => {
    await page.clock.setFixedTime(new Date(2026, 11, 2, 18));
    await page.route('**/api/v1/student-classes?**', async route => {
      const branch = new URL(route.request().url()).searchParams.get('branch_id');
      if (branch === '2') await delayedClasses;
      await route.fulfill({ json: { data: courses[branch] ? [courses[branch]] : [] } });
    });
    await page.route('**/api/v1/class-sessions?**', async route => {
      const classId = new URL(route.request().url()).searchParams.get('student_class_ids');
      if (classId !== '201' && classId !== '202') return route.fallback();
      const branch = classId === '202' ? 2 : 1;
      if (branch === 2) {
        branchTwoSessionReads += 1;
        if (branchTwoSessionReads === 1) await delayedSessions;
        if (branchTwoSessionReads === 2) return route.fulfill({ status: 503, json: {} });
      }
      await route.fulfill({ json: { data: [{
        id: 900 + branch, student_class_id: courses[branch].id, student_id: courses[branch].student_id,
        branch_id: branch, teacher_id: 9001, session_date: scheduleDates.today,
        start_time: branch === 1 ? '09:00' : '13:00', end_time: branch === 1 ? '10:00' : '14:00',
        status: 'attended', learning_record_status: 'missing',
      }], last_page: 1 } });
    });
  }, 'switch-branch');

  const schedule = page.locator('[data-guide="learning-teacher-schedule"]');
  const branchOne = page.getByRole('button', { name: '切換至分校一' });
  const branchTwo = page.getByRole('button', { name: '切換至分校二' });
  const firstLesson = schedule.getByRole('listitem').filter({ hasText: courses[1].student_name });
  const secondLesson = schedule.getByRole('listitem').filter({ hasText: courses[2].student_name });
  await expect(firstLesson).toBeVisible();
  await branchTwo.click();
  await expect(firstLesson).toHaveCount(0);
  await expect(schedule.getByRole('status')).toHaveText('正在載入課表…');
  releaseClasses();
  await expect.poll(() => branchTwoSessionReads).toBe(1);
  await expect(secondLesson).toHaveCount(0);
  await branchOne.click();
  await expect(firstLesson).toBeVisible();

  const lateResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('student_class_ids') === '202');
  releaseSessions();
  await (await lateResponse).finished();
  await firstLesson.getByRole('button', { name: /填評量/ }).click();
  const editor = page.getByRole('dialog', { name: '新增學習評量' });
  await expect(editor.locator('.lr-readonly-time[title="09:00"]')).toBeVisible();
  await editor.getByRole('button', { name: '關閉評量' }).click();
  await expect(secondLesson).toHaveCount(0);

  await branchTwo.click();
  await expect(schedule.getByRole('alert')).toContainText('課表載入失敗');
  await expect(firstLesson).toHaveCount(0);
  await schedule.getByRole('button', { name: '重新載入' }).click();
  await expect(schedule).toBeFocused();
  await secondLesson.getByRole('button', { name: /填評量/ }).click();
  await expect(editor.locator('.lr-readonly-time[title="13:00"]')).toBeVisible();
  await expect(firstLesson).toHaveCount(0);
});

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }, viewports[1]]) {
  for (const [size, bodySize, captionSize] of [['standard', '17px', '15px'], ['medium', '18px', '16px'], ['large', '19px', '17px']]) {
    test(`assessment form scales and keeps actions visible @${viewport.width} ${size}`, async ({ page }) => {
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), size);
      await openLearningPilot(page, viewport, 'teacher', mockLearningSchedule);
      const lesson = page.getByRole('listitem').filter({ hasText: '09:00' });
      await lesson.getByRole('button', { name: /填評量/ }).click();
      const editor = page.getByRole('dialog', { name: '新增學習評量' });
      const quiz = editor.getByRole('textbox', { name: '週考成績', exact: true });
      const progress = editor.getByRole('textbox', { name: '授課進度', exact: true });
      const phrase = editor.getByRole('button', { name: '複習上次範圍', exact: true });
      const homework = editor.getByRole('group', { name: '上次作業', exact: true });
      const completed = homework.getByRole('radio', { name: '已完成', exact: true });
      await expect(quiz).toHaveCSS('font-size', bodySize);
      await expect(quiz).toHaveAccessibleDescription('可填分數，也可填「缺考」或「待補考」。');
      await expect(progress).toHaveCSS('font-size', bodySize);
      await expect(phrase).toHaveCSS('font-size', captionSize);
      await completed.check();
      await completed.press('ArrowRight');
      await expect(homework.getByRole('radio', { name: '部分完成', exact: true })).toBeChecked();
      await expect(completed).not.toBeChecked();
      await phrase.click();
      await expect(progress).toHaveValue('複習上次範圍');
      await progress.fill('紀錄這堂課的進度');
      await expect(progress).toHaveValue('紀錄這堂課的進度');
      await expect(editor.getByRole('button', { name: '提交評量' })).toBeInViewport({ ratio: 1 });
      await expect(editor.getByRole('button', { name: '關閉評量' })).toBeInViewport({ ratio: 1 });
      expect(await editor.evaluate(el => {
        const content = el.querySelector('.lr-form-scroll');
        return content.scrollWidth <= content.clientWidth + 1 && document.documentElement.scrollWidth <= window.innerWidth + 1;
      })).toBe(true);
      for (const control of [quiz, phrase, homework.locator('label').first()]) {
        expect((await control.boundingBox()).height).toBeGreaterThanOrEqual(44);
      }
      if (viewport.width < 640) expect((await quiz.boundingBox()).x).toBeLessThanOrEqual(24);
    });
  }
}

test('teacher can read and copy an approved assessment in portrait', async ({ page }) => {
  const writes = [];
  page.on('request', request => {
    if (request.method() !== 'GET' && new URL(request.url()).pathname.startsWith('/api/v1/learning-records')) writes.push(request.method());
  });
  await openLearningPilot(page, { width: 402, height: 874 }, 'teacher', async page => {
    await page.route('**/api/v1/learning-records?**', route => route.fulfill({ json: { data: [{
      id: 502, ClassSessionID: 901, StudentClassID: 201, StudentID: 401, TeacherID: 9001, Subject: '英文',
      SessionDate: '2026-12-02', StartTime: '09:00', EndTime: '10:00', Status: 'approved', Progress: '完成閱讀理解練習。',
    }], total: 1, current_page: 1, last_page: 1, status_counts: { approved: 1 } } }));
  });
  await page.getByRole('tab', { name: /^已核准/ }).click();
  await page.getByRole('button', { name: '檢視評量', exact: true }).click();
  const editor = page.getByRole('dialog', { name: '檢視評量' });
  const progress = editor.getByRole('textbox', { name: '授課進度', exact: true });
  await expect(progress).toHaveValue('完成閱讀理解練習。');
  await expect(progress).toHaveJSProperty('readOnly', true);
  await expect(progress).toBeEnabled();
  await expect(progress).toHaveCSS('opacity', '1');
  await progress.selectText();
  expect(await progress.evaluate(el => el.value.slice(el.selectionStart, el.selectionEnd))).toBe('完成閱讀理解練習。');
  await expect(editor.getByRole('button', { name: '儲存變更', exact: true })).toHaveCount(0);
  await editor.locator('form').evaluate(form => form.requestSubmit());
  await expect(editor).toBeVisible();
  expect(writes).toEqual([]);
  const download = editor.getByRole('button', { name: '下載圖檔', exact: true });
  const { width, height } = await download.evaluate(el => ({ width: el.offsetWidth, height: el.offsetHeight }));
  expect(width).toBeGreaterThanOrEqual(44);
  expect(height).toBeGreaterThanOrEqual(44);
});

for (const { role, width, height, disclosure, messages } of [
  { role: 'teacher', width: 390, height: 844, disclosure: '優先與留言', messages: '家長回覆' },
  { role: 'director', width: 402, height: 874, disclosure: '留言篩選', messages: '家長留言' },
]) {
  test(`assessment and parent-message filters stay reachable in portrait for ${role}`, async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await openLearningPilot(page, { width, height }, role);
    const filters = page.locator('[data-guide="learning-quick-filters"]');
    const groupButton = filters.getByRole('button', { name: new RegExp(`^${disclosure}`) });
    await expect(groupButton).toHaveAttribute('aria-expanded', 'false');
    await expect(groupButton).toHaveAttribute('aria-controls', 'lr-secondary-filters');
    await groupButton.press('Enter');
    await expect(groupButton).toHaveAttribute('aria-expanded', 'true');
    if (role === 'teacher') {
      const tabs = page.getByRole('tablist', { name: '老師評量審核狀態' });
      await expect(tabs.getByRole('tab', { name: /^待審核/ })).toHaveAttribute('aria-selected', 'true');
      const priority = filters.getByRole('group', { name: '優先' });
      await priority.getByRole('button', { name: '需修改', exact: true }).click();
      await expect(tabs.getByRole('tab', { name: /^全部/ })).toHaveAttribute('aria-selected', 'true');
      const records = page.locator('[data-guide="learning-table"]');
      await expect(records.getByText('測試學生乙名稱較長以驗證折行', { exact: true }).first()).toBeVisible();
      await tabs.getByRole('tab', { name: /^已核准/ }).click();
      await expect(priority.getByRole('button', { name: '全部', exact: true })).toHaveAttribute('aria-pressed', 'true');
      await expect(records.getByText('測試學生乙名稱較長以驗證折行', { exact: true })).toHaveCount(0);
      await expect(records.getByText('測試學生甲', { exact: true }).first()).toBeVisible();
    }
    const feedback = filters.getByRole('group', { name: '家長留言' });
    const awaitReply = feedback.getByRole('button', { name: '尚未回覆', exact: true });
    const feedbackQuery = value => page.waitForRequest(req => {
      const url = new URL(req.url());
      return url.pathname === '/api/v1/learning-records' && url.searchParams.get('feedback') === value;
    });
    const awaiting = feedbackQuery('awaiting_reply');
    await awaitReply.click();
    await awaiting;
    await expect(awaitReply).toHaveAttribute('aria-pressed', 'true');
    await groupButton.click();
    await expect(feedback).toBeHidden();
    await expect(groupButton).toHaveAttribute('aria-expanded', 'false');
    await expect(groupButton).toContainText('1 項');

    await page.getByRole('tab', { name: messages, exact: true }).click();
    const parentFilters = filters.getByRole('group', { name: '家長留言篩選' });
    await expect(parentFilters.getByRole('button', { name: '尚未回覆', exact: true })).toHaveAttribute('aria-pressed', 'true');
    const unread = parentFilters.getByRole('button', { name: /^新留言/ });
    const unreadQuery = feedbackQuery('unread');
    await unread.click();
    await unreadQuery;
    await expect(unread).toHaveAttribute('aria-pressed', 'true');
    await expect(unread).toHaveCSS('font-size', '17px');
    for (const button of await parentFilters.getByRole('button').all()) {
      const box = await button.boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
    }
    expect(await filters.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    const { violations } = await new AxeBuilder({ page }).include('[data-guide="learning-quick-filters"]')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
  });
}

test('overdue priority keeps old assessments and respects explicit dates', async ({ page }) => {
  const record = { id: 691, student_id: 401, student_name: '七月待審學生', Subject: '數學',
    SessionDate: '2026-07-01', StartTime: '09:00', Status: 'pending', Progress: '七月的評量尚待核准。' };
  await openLearningPilot(page, { width: 390, height: 844 }, 'teacher', async page => {
    await page.clock.setFixedTime(new Date(2026, 11, 4, 12));
    await page.route('**/api/v1/learning-records?**', route => {
      const startDate = new URL(route.request().url()).searchParams.get('start_date');
      const data = !startDate || startDate <= record.SessionDate ? [record] : [];
      return route.fulfill({ json: { data, total: data.length, current_page: 1, last_page: 1 } });
    });
  });
  const records = page.locator('[data-guide="learning-table"]');
  const oldRecord = records.getByText(record.student_name, { exact: true }).first();
  await expect(oldRecord).toBeVisible();
  const quick = page.locator('[data-guide="learning-quick-filters"]');
  await quick.getByRole('button', { name: '優先與留言' }).click();
  await quick.getByRole('button', { name: '逾期', exact: true }).click();
  await expect(page.getByRole('tab', { name: /^全部/ })).toHaveAttribute('aria-selected', 'true');
  await expect(oldRecord).toBeVisible();
  const filters = page.locator('[data-guide="learning-filters"]');
  await filters.getByRole('button', { name: '篩選條件' }).click();
  await filters.getByLabel('起始日期').fill('2026-08-01');
  const explicitDate = page.waitForRequest(req => {
    const url = new URL(req.url());
    return url.pathname === '/api/v1/learning-records' && url.searchParams.get('start_date') === '2026-08-01';
  });
  await filters.getByRole('button', { name: '搜尋', exact: true }).click();
  await explicitDate;
  await expect(oldRecord).toHaveCount(0);
  await expect(quick.getByRole('button', { name: '逾期', exact: true })).toHaveAttribute('aria-pressed', 'true');
});

test('long student scope wraps and can be cleared on iPhone 17e', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
  const scopedQuery = page.waitForRequest(req => {
    const url = new URL(req.url());
    return url.pathname === '/api/v1/learning-records' && url.searchParams.get('student_class_ids') === '201';
  });
  await openLearningPilot(page, { width: 390, height: 844 }, 'director', undefined, 'student-scope');
  await scopedQuery;
  const scope = page.getByRole('button', { name: /^取消只看測試學生/ });
  await expect(scope).toBeVisible();
  await expect(scope).not.toHaveAttribute('aria-pressed');
  const box = await scope.boundingBox();
  expect(box.height).toBeGreaterThan(44);
  expect(box.x + box.width).toBeLessThanOrEqual(391);
  const unscopedQuery = page.waitForRequest(req => {
    const url = new URL(req.url());
    return url.pathname === '/api/v1/learning-records' && !url.searchParams.has('student_class_ids');
  });
  await scope.click();
  await unscopedQuery;
  await expect(scope).toHaveCount(0);
});

// in-app #523 / GitHub #5114: real page, local synthetic API only.
for (const viewport of viewports) {
  test(`approval rollback preserves editor inputs @${viewport.name}`, async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await openLearningPilot(page, viewport);
    await page.locator('#lr-review-tab-approved').click();
    if (viewport.width > 640) {
      const groupToggle = page.locator('.lr-group .at-disclosure__toggle').first();
      if (await groupToggle.getAttribute('aria-expanded') === 'false') await groupToggle.click();
    }
    await expect(page.getByRole('button', { name: '退回待審', exact: true })).toBeVisible();
    await page.getByRole('button', { name: '編輯評量', exact: true }).click();
    expect(pageErrors).toEqual([]);
    const editor = page.locator('.lr-modal--learning-form');
    await expect(editor).toBeVisible();
    const progress = editor.locator('textarea[placeholder="紀錄本次上課內容..."]');
    await progress.fill('尚未儲存的合成進度');
    await page.route('**/learning-records/502/rollback-approval', route => route.fulfill({
      status: 200, contentType: 'application/json',
      body: JSON.stringify({ id: 502, Status: 'pending', ReviewNote: null }),
    }));
    await page.route('**/learning-records?**', route => {
      const params = new URL(route.request().url()).searchParams;
      const data = params.get('status') === 'approved' ? [] : [{ id: 502, Status: 'pending', ReviewNote: null }];
      return route.fulfill({
        status: 200, contentType: 'application/json',
        body: JSON.stringify({ data, current_page: 1, last_page: 1, total: data.length,
          status_counts: { approved: 0, pending: 2, changes_requested: 1, rejected: 0 } }),
      });
    });
    page.once('dialog', dialog => dialog.accept(''));
    const rollback = editor.getByRole('button', { name: '退回待審', exact: true });
    await rollback.scrollIntoViewIfNeeded();
    await expect(rollback).toBeInViewport();
    await rollback.click();
    await expect(editor.getByRole('button', { name: '退回待審', exact: true })).toHaveCount(0);
    await expect(progress).toHaveValue('尚未儲存的合成進度');
    await expect(editor.getByRole('button', { name: '儲存變更', exact: true })).toBeEnabled();
    expect(pageErrors).toEqual([]);
  });
}

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  for (const textSize of ['standard', 'medium', 'large']) {
    test(`assessment change requests stay in the app @${viewport.width} ${textSize}`, async ({ page }) => {
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.addInitScript(size => localStorage.setItem('alltrue_text_size', size), textSize);
      const requests = [];
      await openLearningPilot(page, viewport, 'director', async () => {
        await page.route(/\/learning-records\/(?:\d+\/request-changes|batch-request-changes)$/, async route => {
          const request = route.request();
          requests.push({ path: new URL(request.url()).pathname, body: request.postDataJSON() });
          if (requests.length === 1) {
            return route.fulfill({ status: 503, json: { message: '暫時無法送出，請稍後再試。' } });
          }
          return route.fulfill({ json: { message: '已標記 1 筆需修改' } });
        });
      });

      const pending = page.getByRole('tab', { name: /^待主任核准/ });
      await pending.click();
      await expect(page.locator('html')).toHaveAttribute('data-text-size', textSize);
      const card = page.locator('.lr-record-card').filter({
        has: page.getByText('審核：待主任核准', { exact: true }),
      });
      const trigger = card.getByRole('button', { name: '需修改', exact: true });
      await expect(trigger).toBeVisible();
      const dialog = page.getByRole('dialog', { name: '評量需修改' });
      await trigger.click();
      const note = dialog.getByRole('textbox', { name: '主任評語' });
      await expect(note).toBeFocused();
      for (const name of ['關閉', '取消', '送出評語']) {
        const target = await dialog.getByRole('button', { name }).boundingBox();
        expect(target.width, name).toBeGreaterThanOrEqual(44);
        expect(target.height, name).toBeGreaterThanOrEqual(44);
      }
      await expect(dialog).toHaveAccessibleDescription(/老師看得到/);
      await dialog.getByRole('button', { name: '取消' }).click();
      await expect(dialog).toHaveCount(0);
      await expect(trigger).toBeFocused();
      expect(requests).toHaveLength(0);

      await trigger.click();
      const submit = dialog.getByRole('button', { name: '送出評語' });
      await expect(submit).toBeDisabled();
      await note.fill('改'.repeat(256));
      await expect(note).toHaveAttribute('aria-invalid', 'true');
      await expect(submit).toBeDisabled();
      await note.fill('請補上學習重點。\n請加一個練習例子。');
      await expect(submit).toBeEnabled();
      const bounds = await dialog.boundingBox();
      expect(bounds.x).toBeGreaterThanOrEqual(15);
      expect(bounds.x + bounds.width).toBeLessThanOrEqual(viewport.width - 15);
      expect(bounds.y + bounds.height).toBeLessThanOrEqual(viewport.height);
      expect((await submit.boundingBox()).height).toBeGreaterThanOrEqual(44);
      await expect(submit).toBeInViewport({ ratio: 1 });
      await submit.click();
      await expect(dialog.getByRole('alert')).toContainText('暫時無法送出');
      await expect(note).toHaveValue('請補上學習重點。\n請加一個練習例子。');
      await submit.click();
      await expect(dialog).toHaveCount(0);
      expect(requests).toEqual(Array.from({ length: 2 }, () => ({
        path: '/api/v1/learning-records/501/request-changes',
        body: { ReviewNote: '請補上學習重點。\n請加一個練習例子。' },
      })));

      const batchMode = page.getByRole('button', { name: '批次操作' });
      await batchMode.click();
      const toolbar = page.getByRole('toolbar', { name: '評量批次操作' });
      const selectAll = toolbar.getByRole('checkbox', { name: '全選本頁' });
      const batchApprove = toolbar.getByRole('button', { name: '批次核准' });
      const batchChanges = toolbar.getByRole('button', { name: '批次需修改' });
      await expect(batchApprove).toBeDisabled();
      await expect(batchChanges).toBeDisabled();
      await selectAll.press('Space');
      const cardCheckbox = card.getByRole('checkbox', { name: /^選取/ });
      await expect(cardCheckbox).toBeChecked();
      await expect(toolbar.getByRole('status')).toHaveText('已選 2 筆');
      await selectAll.press('Space');
      await expect(cardCheckbox).not.toBeChecked();
      await expect(toolbar.getByRole('status')).toHaveText('未選取');
      await cardCheckbox.check();
      await expect(selectAll).toHaveAttribute('aria-checked', 'mixed');
      await expect(toolbar.getByRole('status')).toHaveText('已選 1 筆');
      for (const action of [batchApprove, batchChanges]) {
        await expect(action).toBeEnabled();
        const target = await action.boundingBox();
        expect(target.width).toBeGreaterThanOrEqual(44);
        expect(target.height).toBeGreaterThanOrEqual(44);
      }
      await batchChanges.click();
      const batch = page.getByRole('dialog', { name: '批次需修改' });
      await expect(batch).toHaveAccessibleDescription(/套用到選取的 1 筆評量/);
      await batch.getByRole('textbox', { name: '主任評語' }).fill('請補上課堂例子。');
      await batch.getByRole('button', { name: '送出評語' }).click();
      await expect(batch).toHaveCount(0);
      await expect(batchMode).toBeVisible();
      await expect(pending).toBeFocused();
      expect(requests[2]).toEqual({
        path: '/api/v1/learning-records/batch-request-changes',
        body: { ids: [501], ReviewNote: '請補上課堂例子。' },
      });
    });
  }
}

async function openLearningPilot(page, viewport, role = 'director', setup = async () => {}, mode = 'polish') {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    if (request.method() !== 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }

    const path = new URL(request.url()).pathname;
    if (path.includes('/learning-records')) {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            { id: 501, student_id: 1, student_name: '測試學生甲', student_class_label: 'J1', Subject: '數學', teacher_name: '測試老師', SessionDate: '2026-08-01', StartTime: '10:00', Status: 'pending', Progress: '' },
            { id: 502, student_id: 1, student_name: '測試學生甲', student_class_label: 'J1', Subject: '英文', teacher_name: '測試老師', SessionDate: '2026-07-31', StartTime: '14:00', Status: 'approved', Progress: '完成閱讀理解練習。' },
            { id: 503, student_id: 2, student_name: '測試學生乙名稱較長以驗證折行', student_class_label: 'J2', Subject: '自然', teacher_name: '測試老師', SessionDate: '2026-07-30', StartTime: '16:00', Status: 'changes_requested', Progress: '' },
          ],
          total: 3,
          current_page: 1,
          last_page: 1,
          status_counts: { pending: 1, changes_requested: 1, approved: 1, rejected: 0 },
        }),
      });
    }
    if (path.includes('/notifications')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [], unread_count: 0 }) });
    }
    if (path.includes('/students') || path.includes('/teachers') || path.includes('/subjects') || path.includes('/parent-feedback')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });
  await setup(page);
  await page.goto(`/pilot-mount.html?page=learning&mode=${mode}&role=${role}`);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
}

async function assertDirectorStatusTypography(locator) {
  const statusTypography = await locator.locator('.status-tag, .fill-badge').evaluateAll((elements) => (
    elements.map((element) => ({
      fontSize: Number.parseFloat(getComputedStyle(element).fontSize),
      fontWeight: Number.parseInt(getComputedStyle(element).fontWeight, 10),
      text: (element.textContent || '').trim(),
    }))
  ));
  expect(statusTypography.length).toBeGreaterThanOrEqual(2);
  for (const typography of statusTypography) {
    expect(typography.fontSize).toBeGreaterThanOrEqual(13);
    expect(typography.fontWeight).toBeGreaterThanOrEqual(700);
    expect(['未填', '已填', '待審核']).not.toContain(typography.text);
  }
}

for (const viewport of viewports) {
  test(`learning records director polish @${viewport.name}`, async ({ page }) => {
    await openLearningPilot(page, viewport);
    await expect(page.getByText('學習評量表', { exact: true })).toBeVisible({ timeout: 15_000 });
    await expect(page.getByRole('tab', { name: '待主任核准', exact: false }).first()).toBeVisible();
    await page.getByRole('button', { name: '卡片', exact: true }).click();
    // In-app #417: phones always render cards, so the no-op 列表 choice must not be offered.
    await expect(page.getByRole('button', { name: '列表', exact: true })).toHaveCount(viewport.width <= 640 ? 0 : 1);
    await expect(page.locator('.lr-group, .lr-record-card').first()).toBeVisible({ timeout: 15_000 });
    const pendingCard = page.locator('.lr-record-card').filter({ hasText: '測試學生甲' }).first();
    await expect(pendingCard.getByText('審核：待主任核准', { exact: true })).toBeVisible();
    await expect(pendingCard.getByText('評量內容未填', { exact: true })).toBeVisible();
    await assertDirectorStatusTypography(pendingCard);
    const layout = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
      records: document.querySelectorAll('.lr-group, .lr-record-card').length,
      activePills: document.querySelectorAll('.lr-review-tabs [role="tab"][aria-selected="true"]').length,
    }));
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
    expect(layout.records).toBeGreaterThan(0);
    expect(layout.activePills).toBe(1);

    // Desktop default is list/table; lock the same fill vs review nouns there (#2715 / #2983).
    // Director "pending" queue also includes changes_requested rows client-side.
    if (viewport.width >= 760) {
      await page.getByRole('button', { name: '列表', exact: true }).click();
      await expect(page.locator('.lr-table-scroll').first()).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('.lr-table-scroll .fill-badge').filter({ hasText: '評量內容未填' }).first()).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('.lr-table-scroll .status-tag').filter({ hasText: /^審核：/ }).first()).toBeVisible();

      const pendingGroup = page.locator('.lr-group').filter({ hasText: '測試學生甲' });
      await pendingGroup.locator('.at-disclosure__toggle').click();
      await expect(pendingGroup.locator('.fill-badge').filter({ hasText: '評量內容未填' })).toBeVisible({ timeout: 15_000 });
      await expect(pendingGroup.locator('.status-tag').filter({ hasText: '審核：待主任核准' })).toBeVisible();
      await assertDirectorStatusTypography(pendingGroup);

      const tableLayout = await page.evaluate(() => ({
        scrollWidth: document.documentElement.scrollWidth,
        clientWidth: document.documentElement.clientWidth,
      }));
      expect(tableLayout.scrollWidth).toBeLessThanOrEqual(tableLayout.clientWidth);
    }

    await page.locator('.lr-page').screenshot({ path: `/tmp/learning-records-polish-${viewport.name}.png` });
  });
}

// Student groups exist only in the desktop list view; phones always get flat record cards (#417).
test('#4488 student group cards expand in place from the keyboard @1440', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await openLearningPilot(page, viewports[1]);
  await page.getByRole('button', { name: '列表', exact: true }).click();
  await page.locator('#lr-review-tab-all').click();
  const group = page.locator('.lr-group').filter({ hasText: '測試學生甲' });
  const toggle = group.locator('.at-disclosure__toggle');
  const body = group.locator('.at-disclosure__body');
  await expect(group).toBeVisible({ timeout: 15_000 });
  // The name still filters by student and is its own button beside the toggle.
  await expect(group.getByRole('button', { name: '測試學生甲', exact: true })).toBeVisible();
  await expect(toggle.locator('button')).toHaveCount(0);

  // Reach the toggle with Tab from the name button, as a keyboard user would.
  await group.getByRole('button', { name: '測試學生甲', exact: true }).focus();
  await page.keyboard.press('Tab');
  await expect(toggle).toBeFocused();
  if (await toggle.getAttribute('aria-expanded') === 'true') await page.keyboard.press('Enter');
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(body).toHaveAttribute('inert', '');
  await expect(group.locator('.lr-table-scroll')).toBeHidden();
  // Collapsed card keeps its count and status, shows stacked edges, and keeps a visible focus ring.
  await expect(group.locator('.lr-group-count')).toHaveText('2 筆');
  await expect(group.locator('.lr-group-pending')).toBeVisible();
  await expect(toggle).toBeFocused();
  expect(await toggle.evaluate((el) => getComputedStyle(el).boxShadow)).not.toBe('none');
  expect(await group.evaluate((el) => getComputedStyle(el, '::after').opacity)).toBe('1');

  await page.keyboard.press('Space');
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect(group.locator('.lr-table-scroll').first()).toBeVisible();
  expect(await group.evaluate((el) => getComputedStyle(el, '::after').opacity)).toBe('0');
  // Reduced motion: no height slide (the global rule leaves at most 0.01ms).
  expect(Number.parseFloat(await body.evaluate((el) => getComputedStyle(el).transitionDuration))).toBeLessThan(0.001);

  await page.keyboard.press('Enter');
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(toggle).toBeFocused();
});
