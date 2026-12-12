// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { isFontCdn } from './fixtures/fontCdn.js';

const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
  { name: '1440', width: 1440, height: 900 },
];

function recordsPayload() {
  return {
    data: [
      {
        id: 501,
        student_id: 1,
        student_name: '測試學生甲',
        student_class_label: 'J1',
        Subject: '數學',
        teacher_name: '測試老師',
        SessionDate: '2026-08-01',
        StartTime: '10:00',
        Status: 'approved',
        HomeworkStatus: 'partial',
        QuizScore: '92',
        Progress: '完成分數與比例的應用題',
        NextHomework: '課本第 12 頁',
        NextWeekTestScope: '第 3 單元',
        Performance: 'good',
        Comment: '今天能主動說明解題步驟。',
      },
      {
        id: 502,
        student_id: 1,
        student_name: '測試學生甲',
        student_class_label: 'J1',
        Subject: '英文',
        teacher_name: '測試老師',
        SessionDate: '2026-07-31',
        StartTime: '14:00',
        Status: 'pending',
        HomeworkStatus: 'completed',
        QuizScore: '待補考',
        Progress: '完成閱讀理解練習。',
        NextHomework: '複習單字 1–20',
        Performance: 'average',
        Comment: '需要再加強段落主旨判讀。',
      },
    ],
    total: 2,
    current_page: 1,
    last_page: 1,
  };
}

async function openLearning(page, viewport, role = 'teacher', mode = 'normal', records = recordsPayload(), setup = async () => {}) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    if (request.method() !== 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }

    const path = new URL(request.url()).pathname;
    if (path.includes('/learning-records') && !path.includes('/feedbacks')) {
      if (mode === 'error') {
        return route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: '評量資料暫時無法載入' }) });
      }
      if (mode === 'empty') {
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [], total: 0, current_page: 1, last_page: 1 }) });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(records) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await setup();
  await page.goto(`/pilot-mount.html?page=learning&role=${role}&mode=preview`);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
  if (mode === 'normal') {
    await expect(page.locator('.lr-record-card, .lr-table-row').first()).toBeVisible({ timeout: 15_000 });
  } else {
    await expect(page.locator('.lr-table-card')).toBeVisible({ timeout: 15_000 });
  }
}

for (const { role, width } of [{ role: 'teacher', width: 375 }, { role: 'director', width: 1280 }]) {
  test(`student history keeps namesakes separate and restores the queue with one action @${width}`, async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const pending = recordsPayload().data[1];
    const records = { ...recordsPayload(), total: 2, data: [pending,
      { ...pending, id: 503, student_id: 2, Subject: '國文', Progress: '詞義辨析' }] };
    const historyReads = [];
    const writes = [];
    let mixed = role === 'director';
    await openLearning(page, { width, height: 860 }, role, 'normal', records, async () => {
      await page.route('**/api/v1/learning-records?**', route => {
        const query = new URL(route.request().url()).searchParams;
        if (!query.has('student_id')) return route.fallback();
        const id = query.get('student_id');
        historyReads.push({ id, byName: query.has('student_name') });
        if (mixed) {
          mixed = false;
          return route.fulfill({ json: records });
        }
        return route.fulfill({ json: { ...records, total: 1, data: records.data.filter(r => String(r.student_id) === id) } });
      });
    });
    page.on('request', request => {
      if (request.method() !== 'GET' && new URL(request.url()).pathname.startsWith('/api/v1/')) writes.push(request.method());
    });
    const learners = page.locator('.lr-card-student-filter, .lr-group-student-btn');
    await expect(learners).toHaveCount(2);
    await learners.last().press('Enter');
    const clear = page.getByTestId('lr-history-student');
    await expect(clear).toBeVisible();
    await expect(learners).toHaveCount(1);
    await expect(page.getByText('詞義辨析', { exact: true })).toBeVisible();
    await expect(page.getByText(pending.Progress, { exact: true })).toHaveCount(0);
    await expect.poll(() => historyReads.length).toBeGreaterThan(0);
    if (role === 'director') {
      const retry = page.getByTestId('lr-incomplete-records');
      await expect(retry).toContainText('尚未載入完整');
      await retry.getByRole('button').press('Enter');
      await expect(retry).toHaveCount(0);
      await expect.poll(() => historyReads.length).toBe(2);
      await expect(page.getByText(pending.Progress, { exact: true })).toHaveCount(0);
    }
    expect(historyReads).toEqual(Array(role === 'director' ? 2 : 1).fill({ id: '2', byName: false }));
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    const scan = await new AxeBuilder({ page }).include('[data-testid="lr-history-student"]').analyze();
    expect(scan.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    await clear.press('Enter');
    await expect(clear).toHaveCount(0);
    await expect(learners).toHaveCount(2);
    expect(writes).toEqual([]);
  });
}

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`director can select the scope of a teacher change in portrait @${viewport.width}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const records = recordsPayload();
    const student = 'SyntheticStudent'.repeat(6);
    records.data[1].student_name = student;
    records.data[1].TeacherID = 701;
    const writes = [];
    const updatedRecord = { ...records.data[1], TeacherID: 702, teacher_name: '合成新老師' };
    let listAttempts = 0;
    await openLearning(page, viewport, 'director', 'normal', records, async () => {
      await page.route('**/api/v1/teachers?**', route => {
        listAttempts++;
        if (viewport.width === 390 && listAttempts === 1) return route.fulfill({ status: 503, json: {} });
        return route.fulfill({ json: { data: [
          { id: 701, branch_id: 1, username: '原授課老師' },
          { id: 702, branch_id: 1, username: '合成新老師' },
          { id: 703, branch_id: 2, username: '其他分校老師' },
        ] } });
      });
      await page.route('**/api/v1/learning-records/502/teacher', route => {
        expect(route.request().method()).toBe('PATCH');
        writes.push(route.request().postDataJSON());
        if (writes.length === 1) return route.fulfill({ status: 422, json: { message: '合成錯誤，請重試' } });
        return route.fulfill({ json: updatedRecord });
      });
    });
    const trigger = page.getByRole('button', { name: '換老師', exact: true });
    expect(await trigger.evaluate(element => element.offsetHeight)).toBeGreaterThanOrEqual(44);
    await trigger.click();
    const dialog = page.getByRole('dialog', { name: '更換授課老師' });
    const close = dialog.getByRole('button', { name: '關閉更換授課老師' });
    const teacher = dialog.getByRole('textbox', { name: '新老師' });
    const reason = dialog.getByRole('textbox', { name: '調整原因' });
    const allLessons = dialog.getByRole('checkbox', { name: /影響後續所有堂次/ });
    const save = dialog.getByRole('button', { name: '確認更換老師' });
    await expect(close).toBeFocused();
    await expect(allLessons).not.toBeChecked();
    await expect(teacher).toHaveAttribute('placeholder', '搜尋並選擇老師…');
    await expect(dialog.getByText(student, { exact: true })).toBeVisible();
    for (const control of [close, teacher, reason, save]) {
      expect(await control.evaluate(element => element.offsetHeight)).toBeGreaterThanOrEqual(44);
    }
    if (viewport.width === 390) {
      await expect(save).toBeDisabled();
      await dialog.getByRole('button', { name: '重新載入老師清單' }).click();
    }
    await teacher.click();
    await expect(dialog.getByText('合成新老師', { exact: true })).toBeVisible();
    await expect(dialog.getByText('其他分校老師', { exact: true })).toHaveCount(0);
    await teacher.fill('新老師');
    const option = dialog.getByText('合成新老師', { exact: true });
    await expect(option).toBeVisible();
    if (viewport.width === 390) await teacher.press('Enter');
    else await option.click();
    await expect(teacher).toHaveAttribute('placeholder', '合成新老師');
    await reason.fill('合成原因');
    await expect(dialog).toHaveCSS('overflow-y', 'auto');
    expect(await dialog.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
    expect(writes).toEqual([]);
    await save.click();
    await expect(dialog.getByRole('alert')).toContainText('合成錯誤，請重試');
    await expect(reason).toHaveValue('合成原因');
    await allLessons.check();
    const refreshRoute = '**/api/v1/learning-records?**';
    const releaseRefresh = Promise.withResolvers();
    let refreshAttempts = 0;
    await page.route(refreshRoute, async route => {
      const params = new URL(route.request().url()).searchParams;
      if (params.has('with_status_counts')) return route.fallback();
      refreshAttempts++;
      await releaseRefresh.promise;
      if (viewport.width === 390 && refreshAttempts === 1) return route.fulfill({ status: 503, json: {} });
      return route.fulfill({ json: { ...records, data: [records.data[0], updatedRecord] } });
    });
    const refreshed = page.waitForRequest(request => {
      const url = new URL(request.url());
      return request.method() === 'GET' && url.pathname === '/api/v1/learning-records'
        && !url.searchParams.has('with_status_counts');
    });
    try {
      await save.click();
      await refreshed;
      await expect(dialog).toHaveCount(0, { timeout: 3000 });
      await expect(trigger).toBeFocused();
      await expect(trigger).toBeDisabled();
      await trigger.evaluate(element => element.click());
      await expect(dialog).toHaveCount(0);
    } finally {
      releaseRefresh.resolve();
    }
    if (viewport.width === 390) {
      await expect(page.getByText('更換已儲存，評量清單尚未更新', { exact: true })).toBeVisible();
      await expect(page.getByText('合成新老師', { exact: true })).toBeVisible();
      await expect(trigger).toBeDisabled();
      await page.getByRole('button', { name: '重新載入評量清單' }).click();
    }
    await expect(trigger).toBeEnabled();
    await expect(page.getByText('合成新老師', { exact: true })).toBeVisible();
    await expect(page.getByText('更換已儲存，評量清單尚未更新', { exact: true })).toBeHidden();
    expect(writes).toEqual([
      { TeacherID: 702, reason: '合成原因', update_class: false },
      { TeacherID: 702, reason: '合成原因', update_class: true },
    ]);
  });
}

for (const viewport of viewports) {
  test(`teacher can preview learning records without opening each form @${viewport.name}`, async ({ page }) => {
    await openLearning(page, viewport, 'teacher');

    await expect(page.locator('#lr-teacher-tab-pending')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByText('完成分數與比例的應用題', { exact: true })).toHaveCount(0);
    await page.locator('#lr-teacher-tab-all').click();
    await expect(page.locator('#lr-teacher-tab-all')).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByText('完成分數與比例的應用題', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('button', { name: '顯示完整評量', exact: true })).toHaveAttribute('aria-pressed', 'false');
    await page.getByRole('button', { name: '顯示完整評量', exact: true }).click();
    await expect(page.getByText('內容預覽', { exact: true }).first()).toBeVisible();
    await expect(page.getByText('完成分數與比例的應用題', { exact: true }).first()).toBeVisible();
    await expect(page.getByText('第 3 單元', { exact: true }).first()).toBeVisible();

    const layout = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
      tableOverflow: [...document.querySelectorAll('.lr-table-scroll')].map((node) => ({
        scrollWidth: node.scrollWidth,
        clientWidth: node.clientWidth,
      })),
    }));
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
    if (viewport.width <= 640) {
      expect(await page.locator('.lr-card-view').count()).toBe(1);
      expect(await page.locator('.lr-table-scroll').count()).toBe(0);
      await expect(page.locator('.lr-view-toggle')).toHaveCount(0);
    } else {
      await expect(page.locator('.lr-view-toggle')).toBeVisible();
    }
    if (viewport.name === '390' || viewport.name === '1440') {
      await page.locator('.lr-page').screenshot({ path: `/tmp/learning-record-preview-${viewport.name}.png` });
    }
  });
}

test('director can turn the read-only preview on and off', async ({ page }) => {
  await openLearning(page, { width: 1280, height: 900 }, 'director');

  await expect(page.getByText('內容預覽', { exact: true })).toHaveCount(0);
  const toggle = page.locator('.lr-preview-toggle');
  await toggle.click();
  await expect(page.getByText('內容預覽', { exact: true }).first()).toBeVisible();
  await expect(page.getByRole('button', { name: '收合完整評量', exact: true })).toBeVisible();
  await toggle.click();
  await expect(page.getByText('內容預覽', { exact: true })).toHaveCount(0);
});

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`learning preview follows the large text size in portrait @${viewport.width}`, async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await openLearning(page, viewport, 'teacher');
    const toggle = page.getByRole('button', { name: '顯示完整評量', exact: true });
    const height = await toggle.evaluate(el => el.offsetHeight);
    expect(height).toBeGreaterThanOrEqual(44);
    await toggle.press('Enter');
    const preview = page.getByRole('article', { name: '評量內容預覽' }).first();
    const value = preview.getByText('完成閱讀理解練習。');
    await expect(preview.getByText('授課進度', { exact: true })).toHaveCSS('font-size', '17px');
    await expect(value).toHaveCSS('font-size', '19px');
    expect(await preview.evaluate(el => {
      const bounds = el.getBoundingClientRect();
      return el.scrollWidth <= el.clientWidth + 1 && bounds.left >= 0 && bounds.right <= window.innerWidth + 1;
    })).toBe(true);
    await expect(page.getByRole('button', { name: '收合完整評量', exact: true })).toHaveAttribute('aria-pressed', 'true');
  });
}

for (const viewport of [{ role: 'teacher', width: 390, height: 844 }, { role: 'director', width: 402, height: 874 }]) {
  test(`assessment card controls stay reachable for ${viewport.role} on a phone`, async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const name = 'SyntheticStudentNameWithoutSpaces'.repeat(3);
    const records = recordsPayload();
    records.data = records.data.map(record => ({ ...record, student_name: name }));
    await openLearning(page, viewport, viewport.role, 'normal', records);
    const group = page.locator('.lr-card-student-group').first();
    const student = group.getByRole('button', { name, exact: true });
    const heading = group.locator('.lr-card-student-head');
    expect(await heading.evaluate(el => {
      const button = el.querySelector('button');
      const range = document.createRange();
      range.selectNodeContents(button);
      const bounds = button.getBoundingClientRect();
      const lines = Array.from(range.getClientRects());
      return lines.length > 1
        && lines.every(line => line.left >= bounds.left - 1 && line.right <= bounds.right + 1)
        && el.querySelector('.lr-group-count').getBoundingClientRect().right <= window.innerWidth + 1
        && document.documentElement.scrollWidth <= window.innerWidth + 1;
    })).toBe(true);
    const card = group.locator('.lr-record-card').first();
    const cardActions = card.locator('.lr-record-card__actions').getByRole('button');
    await expect(card.locator('.lr-record-card__student')).toHaveCSS('font-size', '19px');
    expect(await cardActions.count()).toBeGreaterThan(0);
    for (const button of [student, ...await cardActions.all()]) {
      const box = await button.evaluate(el => ({
        width: el.offsetWidth,
        height: el.offsetHeight,
        right: el.getBoundingClientRect().right,
      }));
      expect(box.width).toBeGreaterThanOrEqual(44);
      expect(box.height).toBeGreaterThanOrEqual(44);
      expect(box.right).toBeLessThanOrEqual(viewport.width + 1);
      await expect(button).toHaveCSS('font-size', '17px');
    }
    if (viewport.role === 'director') {
      await page.getByRole('button', { name: '批次操作', exact: true }).click();
      const selection = card.locator('.lr-record-card__selection');
      const size = await selection.evaluate(el => ({ width: el.offsetWidth, height: el.offsetHeight }));
      expect(size.width).toBeGreaterThanOrEqual(44);
      expect(size.height).toBeGreaterThanOrEqual(44);
      await selection.click({ position: { x: 2, y: 2 } });
      await expect(selection.getByRole('checkbox')).toBeChecked();
      await expect(page.getByRole('dialog', { name: /評量/ })).toHaveCount(0);
    }
  });
}

test('long parent messages wrap and keep the reply action reachable on iPhone 17e', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
  const records = recordsPayload();
  const english = 'FollowUp'.repeat(9);
  records.data[1].parent_feedback = { content: `請老師回覆\n${english}`, updated_at: '2026-12-02T04:00:00Z' };
  await openLearning(page, { width: 390, height: 844 }, 'teacher', 'normal', records);
  await page.getByRole('button', { name: /預覽.*家長留言/ }).click();
  const inline = page.locator('.lr-feedback-inline-preview');
  await expect(inline.getByText(english, { exact: false })).toHaveCSS('font-size', '19px');
  expect(await inline.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
  const reply = inline.getByRole('button', { name: '回覆家長', exact: true });
  expect(await reply.evaluate(el => el.offsetHeight)).toBeGreaterThanOrEqual(44);
  await reply.click();
  await expect(page.getByPlaceholder('例如：謝謝家長的留言，我們這週會加強單字默寫，下次小考再觀察。')).toBeVisible();
  await page.getByRole('button', { name: '關閉評量', exact: true }).click();
  await expect(reply).toBeFocused();
});

test('learning records distinguish API error from empty data', async ({ page }) => {
  await openLearning(page, { width: 390, height: 844 }, 'teacher', 'error');
  await expect(page.getByRole('alert')).toContainText('評量資料載入失敗');
  await expect(page.getByRole('button', { name: '重新載入', exact: true })).toBeVisible();

  await page.close();
  const emptyPage = await page.context().newPage();
  await openLearning(emptyPage, { width: 390, height: 844 }, 'teacher', 'empty');
  await expect(emptyPage.locator('.lr-empty-state')).toBeVisible();
  await expect(emptyPage.locator('.lr-empty-title')).toContainText(/無評量記錄|尚無評量資料/);
  await emptyPage.close();
});

test('learning records expose a loading state before the queue resolves', async ({ page }) => {
  let resolveRecords;
  const recordsPending = new Promise((resolve) => { resolveRecords = resolve; });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.route('**/api/v1/**', async (route) => {
    const request = route.request();
    if (request.method() !== 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
    }
    const path = new URL(request.url()).pathname;
    if (path.includes('/learning-records') && !path.includes('/feedbacks')) {
      await recordsPending;
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(recordsPayload()) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto('/pilot-mount.html?page=learning&role=director&mode=preview&loading=1');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
  await expect(page.locator('.lr-record-skeleton-grid')).toBeVisible();
  resolveRecords();
  await expect(page.locator('.lr-record-card, .lr-table-row').first()).toBeVisible({ timeout: 15_000 });
});

test('director note dialog keeps one clear action and usable bounds', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
  const viewports = [
    { name: '390', width: 390, height: 844 },
    { name: '402', width: 402, height: 874 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ];
  const consoleErrors = [];
  const failedRequests = [];
  const noteWrites = [];
  page.on('console', (message) => {
    if (message.type() === 'error' && !message.location().url.includes('/teacher-comment')) consoleErrors.push(message.text());
  });
  page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));

  for (const viewport of viewports) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    let rejectNextNote = viewport.name === '402';
    await page.route('**/api/v1/**', async (route) => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (request.method() === 'PUT' && path.endsWith('/teacher-comment')) {
        noteWrites.push({ path, method: request.method(), body: request.postDataJSON() });
        if (rejectNextNote) {
          rejectNextNote = false;
          return route.fulfill({ status: 422, json: { message: '合成錯誤，請重試' } });
        }
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, comment: { content: '已儲存' } }) });
      }
      if (path.includes('/learning-records') && !path.includes('/feedbacks')) {
        return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(recordsPayload()) });
      }
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
    });

    await page.goto(`/pilot-mount.html?page=learning&role=director&mode=preview&dialog=${viewport.name}`);
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
    const noteButton = page.locator('.lr-record-card, .lr-table-row').filter({ hasText: '2026-07-31' })
      .getByRole('button', { name: '主任評語' }).first();
    await expect(noteButton).toBeVisible({ timeout: 15_000 });
    await noteButton.click();

    const dialog = page.getByRole('dialog', { name: '主任給老師評語' });
    await expect(dialog).toBeVisible();
    await expect(dialog.getByRole('button', { name: '儲存', exact: true })).toBeVisible();
    await expect(dialog.getByRole('button', { name: '取消', exact: true })).toBeVisible();
    const close = dialog.getByRole('button', { name: '關閉主任評語', exact: true });
    const cancel = dialog.getByRole('button', { name: '取消', exact: true });
    const save = dialog.getByRole('button', { name: '儲存', exact: true });
    const note = dialog.getByRole('textbox', { name: '評語內容' });
    await expect(close).toBeFocused();
    if (viewport.name === '390' || viewport.name === '402') {
      for (const control of [close, cancel, save]) {
        const [width, height] = await control.evaluate(element => [element.offsetWidth, element.offsetHeight]);
        expect(width).toBeGreaterThanOrEqual(44);
        expect(height).toBeGreaterThanOrEqual(44);
      }
      await expect(note).toHaveCSS('font-size', '19px');
      const { violations } = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations.map(({ id, nodes }) => ({ id, targets: nodes.map(node => node.target) }))).toEqual([]);
      await page.keyboard.press('Shift+Tab');
      await expect(save).toBeFocused();
      await page.keyboard.press('Tab');
      await expect(close).toBeFocused();
    }

    const content = '請確認孩子今天的閱讀理解與錯題訂正，並在下堂課延續這項練習。這段長內容用來確認繁體中文在窄螢幕不會被截斷。';
    await note.fill(content);
    const bounds = await dialog.boundingBox();
    const layout = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
    }));
    expect(bounds).not.toBeNull();
    expect(bounds.x).toBeGreaterThanOrEqual(0);
    expect(bounds.y).toBeGreaterThanOrEqual(0);
    expect(bounds.x + bounds.width).toBeLessThanOrEqual(viewport.width);
    expect(bounds.y + bounds.height).toBeLessThanOrEqual(viewport.height);
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);

    if (viewport.name === '390' || viewport.name === '1440') {
      await dialog.screenshot({ path: `/tmp/learning-record-dialog-after-${viewport.name}.png` });
    }

    if (viewport.name === '390') {
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
      await expect(noteButton).toBeFocused();
      await noteButton.click();
      await expect(dialog).toBeVisible();
      await note.fill(content);
    }
    await save.click();
    if (viewport.name === '402') {
      await expect(dialog.getByRole('alert')).toContainText('合成錯誤，請重試');
      await expect(note).toHaveValue(content);
      await save.click();
    }
    await expect(dialog).toBeHidden();
    await expect(noteButton).toBeFocused();
    expect(noteWrites.at(-1)).toEqual({ path: '/api/v1/learning-records/502/teacher-comment', method: 'PUT', body: { content } });
  }

  expect(noteWrites).toHaveLength(viewports.length + 1);
  expect(consoleErrors).toEqual([]);
  expect(failedRequests).toEqual([]);
});

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`director can retry and read the original assessment in portrait @${viewport.width}`, async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const records = recordsPayload();
    records.data[1].author_snapshot_count = 1;
    await openLearning(page, viewport, 'director', 'normal', records);
    const text = 'OriginalAssessmentWithoutSpaces'.repeat(12);
    const snapshot = {
      id: 701, author_teacher_name: '合成原作者', created_at: '2026-12-04 10:00',
      payload: { Content: text, Progress: '已完成合成測試內容', AttachmentUrl: 'https://example.test/snapshot.png' },
    };
    let attempts = 0;
    const firstRequest = Promise.withResolvers();
    await page.route('**/api/v1/learning-records/502/author-snapshots', async route => {
      attempts++;
      expect(route.request().method()).toBe('GET');
      if (attempts === 1) {
        await firstRequest.promise;
        return route.fulfill({ status: 503, json: { message: 'Synthetic temporary error' } });
      }
      return route.fulfill({ json: [snapshot] });
    });
    await page.getByRole('button', { name: '編輯評量', exact: true }).click();
    const editor = page.getByRole('dialog', { name: '編輯評量' });
    const trigger = editor.getByRole('button', { name: '查看原作者內容（唯讀）' });
    await expect(trigger).toBeVisible();
    expect(await trigger.evaluate(element => element.offsetHeight)).toBeGreaterThanOrEqual(44);
    await trigger.click();

    const dialog = page.getByRole('dialog', { name: '原作者內容（唯讀）' });
    const close = dialog.getByRole('button', { name: '關閉原作者內容' });
    await expect(close).toBeFocused();
    await expect(dialog.getByRole('status')).toHaveText('載入中…');
    firstRequest.resolve();
    await expect(dialog.getByRole('alert')).toContainText('原作者內容載入失敗');
    await dialog.getByRole('button', { name: '重新載入' }).click();
    await expect(dialog.getByText(text)).toBeVisible();
    await expect(dialog.getByText('進度：已完成合成測試內容')).toBeVisible();
    await expect(dialog.getByRole('link', { name: '開啟附件' })).toHaveAttribute('href', snapshot.payload.AttachmentUrl);
    const layout = await dialog.evaluate(element => {
      const body = element.querySelector('.lr-author-snapshots-body');
      const bounds = element.getBoundingClientRect();
      return {
        withinViewport: bounds.left >= 0 && bounds.top >= 0 && bounds.right <= innerWidth && bounds.bottom <= innerHeight,
        noHorizontalScroll: body.scrollWidth === body.clientWidth,
      };
    });
    expect(layout).toEqual({ withinViewport: true, noHorizontalScroll: true });
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(editor).toBeVisible();
    await expect(trigger).toBeFocused();
    expect(attempts).toBe(2);
  });
}
