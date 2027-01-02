// @ts-check
// #4970 step 4b: layout contract of the learning-plan Gantt in a real browser (synthetic data, fixed "today").
import { test, expect } from '@playwright/test';
import { TODAY as STUDY_TODAY, mockStudyWeekApi } from './fixtures/ui-foundation/study-week-data.js';
import { mockLearningPlanApi, PLAN, TODAY } from './fixtures/ui-foundation/learning-plan-gantt-data.js';

const fitsLine = el => {
  const style = getComputedStyle(el);
  const space = el.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom);
  return space >= Math.ceil(parseFloat(style.lineHeight) || parseFloat(style.fontSize) * 1.3);
};

async function open(page, { mode = 'plan', size = 'standard' } = {}) {
  await page.clock.setFixedTime(TODAY);
  await mockLearningPlanApi(page, mode);
  await page.goto(`/learning-plan-gantt-pilot-mount.html?size=${size}`);
  await page.getByRole('tab', { name: '學習計畫' }).click();
}

for (const viewport of [{ width: 375, height: 800 }, { width: 1536, height: 784 }]) {
  for (const size of ['standard', 'large']) {
    test(`teacher reviews one unit from the plan at ${size} @${viewport.width}`, async ({ page }, testInfo) => {
      await page.setViewportSize(viewport);
      const writes = [];
      const tasks = [];
      page.on('request', req => {
        if (req.url().includes('/api/v1/') && req.method() !== 'GET') writes.push([req.method(), new URL(req.url()).pathname]);
      });
      await open(page, { size });
      await page.route('**/api/v1/students/1/study-tasks**', route => {
        if (route.request().method() === 'GET') return route.fulfill({ json: { data: tasks, has_more: false } });
        const task = { ...route.request().postDataJSON(), id: 123, student_id: 1, campus_id: 1, done_at: null };
        tasks.push(task);
        return route.fulfill({ status: 201, json: { data: task } });
      });
      const button = page.getByRole('button', { name: '安排第 5 單元 一元一次方程式的解法與應用 的複習' });
      const plan = page.getByRole('tab', { name: '學習計畫' });
      const study = page.getByRole('tab', { name: '讀書計畫' });
      await button.scrollIntoViewIfNeeded();
      await page.screenshot({ path: testInfo.outputPath('review-source.png'), animations: 'disabled' });
      await button.click();
      const title = page.getByTestId('f-title');
      await expect(title).toHaveValue('複習一元一次方程式的解法與應用');
      await expect(title).toBeFocused();
      await expect(page.getByTestId('f-unit')).toHaveValue('5');
      await expect(page.getByTestId('f-kind')).toHaveValue('review');
      for (const id of ['f-kind', 'f-unit']) {
        expect.soft(await page.getByTestId(id).evaluate(fitsLine), id + ' shows the complete selected line').toBe(true);
      }
      await expect(page.getByTestId('f-date')).toHaveValue('2026-11-13');
      const dialog = page.getByRole('dialog').filter({ has: title }).last();
      await expect(dialog).toHaveAccessibleName('安排複習');
      await expect(dialog).toHaveAccessibleDescription(/林小明.*七年級上學期數學.*第 5 單元 一元一次方程式的解法與應用/);
      expect(await dialog.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      await page.screenshot({ path: testInfo.outputPath('review-draft.png'), animations: 'disabled' });
      await dialog.getByRole('button', { name: '取消' }).click();
      await plan.click();
      await study.click();
      await expect(page.getByTestId('empty-add')).toBeVisible();
      await expect(title).toBeHidden();
      await plan.click();
      await button.click();
      await title.fill('複習一元一次方程式第 3 題');
      await page.getByTestId('f-date').fill('2026-11-14');
      expect(writes).toEqual([]);
      await page.getByTestId('f-save').click();
      await expect(page.getByTestId('day-2026-11-14')).toContainText('複習一元一次方程式第 3 題');
      expect(tasks).toMatchObject([{ kind: 'review', plan_unit_id: 5, due_date: '2026-11-14' }]);
      await plan.click();
      await button.click();
      await expect(page.getByTestId('notice')).toContainText('11/14');
      await expect(title).toBeHidden();
      expect(writes).toEqual([['POST', '/api/v1/students/1/study-tasks']]);
    });
  }

  test(`jump from progress to the first late unit without changing it @${viewport.width}`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.clock.setFixedTime(TODAY);
    await mockLearningPlanApi(page);
    const writes = /** @type {string[]} */ ([]);
    page.on('request', req => {
      if (req.url().includes('/api/v1/') && req.method() !== 'GET') writes.push(req.method());
    });
    await page.goto('/learning-plan-gantt-pilot-mount.html?size=large');
    const jump = page.getByTestId('overview-progress').getByRole('button', { name: /落後 2 個單元/ });
    await expect(jump).toBeVisible();
    await expect.poll(() => jump.evaluate(el => el.getBoundingClientRect().height)).toBeGreaterThanOrEqual(44);
    if (viewport.width < 600) await jump.click();
    else await jump.press('Enter');
    const target = page.getByTestId('unit-item').nth(4);
    await expect(target).toBeFocused();
    await expect(target).toBeInViewport({ ratio: 0.99 });
    await expect(target).toContainText('一元一次方程式');
    await expect(target).toContainText('落後');
    await page.keyboard.press('Tab');
    await expect(target.getByRole('checkbox')).toBeFocused();
    await expect(target.getByRole('checkbox')).not.toBeChecked();
    await page.getByTestId('plan-summary').getByRole('button', { name: /落後 2 個單元/ }).click();
    await expect(target).toBeFocused();
    await expect(page.getByRole('checkbox', { checked: true })).toHaveCount(4);
    expect(writes).toEqual([]);
  });

  for (const size of ['standard', 'medium', 'large']) {
    test(`profile filters taught units and checks @${viewport.width} ${size}`, async ({ page }, testInfo) => {
      await page.setViewportSize(viewport);
      await page.clock.setFixedTime(TODAY);
      const check = { type: 'evaluation', course_id: 7, subject: '數學', check_of_record_id: 5, checked_text: '約分' };
      const items = [
        { ...check, id: 6, date: '2026-11-01', check_result: 'hinted', attended: true },
        { ...check, id: 7, date: '2026-11-09', check_result: 'independent', attended: true },
        { type: 'attendance', id: 8, subject: '英文', date: '2026-11-05', attended: false },
      ];
      const unit = { completed_at: '2026-10-31T16:10:00Z', completed_on: '2026-11-01' };
      const plans = [
        { id: 1, title: '第一冊', student_class_id: 7, course_subject: '數學', status: 'active', percent_done: 50, units_behind: 1,
          units: [{ ...unit, title: '因數' }, { title: '分數', completed_at: null }] },
        { id: 2, title: '第一冊', student_class_id: 8, course_subject: '英文', status: 'active', percent_done: 100, units_behind: 0,
          units: [{ ...unit, title: '時態' }] },
      ];
      await page.route('**/api/v1/**', route => {
        const url = route.request().url();
        return route.fulfill({ json: url.endsWith('/learning-timeline') ? { items } : { data: url.endsWith('/learning-plans') ? plans : [] } });
      });
      await page.goto(`/learning-plan-gantt-pilot-mount.html?size=${size}`);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
      const subject = page.getByTestId('timeline-subject');
      const mastery = page.getByTestId('mastery');
      await expect(mastery).toContainText('時態');
      const progress = page.getByTestId('overview-progress');
      await expect(progress).toContainText('計畫完成 67%');
      await expect(progress).toContainText('本月出席 2/3 堂');
      await subject.selectOption('數學');
      await expect(progress).toContainText('計畫完成 50%');
      await expect(progress).toContainText('落後 1 個單元');
      await expect(progress).toContainText('本月出席 2/2 堂');
      expect(await progress.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      await page.screenshot({ path: testInfo.outputPath('overview-progress.png') });
      await page.getByLabel('起始日期').fill('2026-11-01');
      await expect(progress).toHaveCount(0);
      const start = await page.getByLabel('起始日期').boundingBox();
      const end = await page.getByLabel('結束日期').boundingBox();
      expect(start.y).toBeCloseTo(end.y, 0);
      expect(start.x + start.width).toBeLessThanOrEqual(end.x);
      expect(end.x + end.width).toBeLessThanOrEqual(viewport.width);
      expect(start.height).toBeGreaterThanOrEqual(44);
      await page.getByLabel('結束日期').fill('2026-11-01');
      await expect(mastery).toContainText('因數');
      await expect(mastery).toContainText('11/01 · 約分（需要提示）');
      await expect(mastery).not.toContainText('時態');
      await expect(mastery).not.toContainText('11/09');
      expect(await mastery.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
      await page.screenshot({ path: testInfo.outputPath('profile-period.png') });
      await subject.selectOption('英文');
      await expect(mastery).toContainText('時態');
      await expect(mastery).not.toContainText('因數');
      await expect(mastery).not.toContainText('約分');
    });
  }
  for (const size of ['standard', 'large']) {
    test(`gantt layout @${viewport.width} ${size}`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await open(page, { size });
      const scroll = page.getByTestId('gantt-scroll');
      await expect(scroll).toBeVisible();
      await expect(page.getByTestId('gantt-row')).toHaveCount(12);

      // On load the today line is inside the visible track; a wide dialog fits the whole 18-week plan without scrolling.
      const visible = () => page.evaluate(() => {
        const box = document.querySelector('[data-testid="gantt-scroll"]').getBoundingClientRect();
        const left = box.left + document.querySelector('[data-testid="gantt-title"]').parentElement.getBoundingClientRect().width;
        const line = document.querySelector('[data-testid="today-line"]').getBoundingClientRect().left;
        const el = document.querySelector('[data-testid="gantt-scroll"]');
        const bars = [...document.querySelectorAll('[data-testid="gantt-bar"]')].map((b) => b.getBoundingClientRect());
        return { todayInside: line >= left && line <= box.right, overflowX: el.scrollWidth - el.clientWidth, barsVisible: bars.filter((r) => r.right > left && r.left < box.right).length };
      });
      await expect.poll(async () => (await visible()).todayInside).toBe(true);
      if (viewport.width >= 1280) {
        const v = await visible();
        expect(v.overflowX).toBeLessThanOrEqual(1);
        expect(v.barsVisible).toBe(12);
      }

      // Nothing outside the chart container scrolls sideways (page and profile dialog).
      const overflow = await page.evaluate(() => {
        const dialog = document.querySelector('[role="dialog"]');
        return { page: document.documentElement.scrollWidth - innerWidth, dialog: dialog.scrollWidth - dialog.clientWidth };
      });
      expect(overflow.page).toBeLessThanOrEqual(0);
      expect(overflow.dialog).toBeLessThanOrEqual(0);

      // Unit titles: at most two lines, and every title carries its full text as a tooltip.
      const titles = await page.getByTestId('gantt-title').evaluateAll((els) => els.map((el) => ({
        tip: el.getAttribute('title'), text: el.textContent.replace(/^\d+\.\s*/, '').trim(),
        lines: Math.round(el.getBoundingClientRect().height / parseFloat(getComputedStyle(el).lineHeight)),
      })));
      expect(titles).toHaveLength(12);
      for (const t of titles) {
        expect(t.tip).toBe(t.text);
        expect(t.lines).toBeLessThanOrEqual(2);
      }

      // Rows share one height and every bar sits inside its own row.
      const rows = await page.getByTestId('gantt-row').evaluateAll((els) => els.map((row) => {
        const r = row.getBoundingClientRect();
        const bar = row.querySelector('[data-testid="gantt-bar"]').getBoundingClientRect();
        return { h: Math.round(r.height), inside: bar.top >= r.top && bar.bottom <= r.bottom && bar.left >= r.left && bar.right <= r.right + 1 };
      }));
      expect(new Set(rows.map((r) => r.h)).size).toBe(1);
      expect(rows.every((r) => r.inside)).toBe(true);

      // The title column is sticky: after scrolling the chart sideways it stays at the container's left edge.
      await scroll.evaluate((el) => { el.scrollLeft = 300; });
      const pos = await page.evaluate(() => {
        const box = document.querySelector('[data-testid="gantt-scroll"]');
        const cell = document.querySelector('[data-testid="gantt-title"]').parentElement;
        return { sticky: getComputedStyle(cell).position, scrolled: box.scrollLeft, delta: Math.abs(cell.getBoundingClientRect().left - box.getBoundingClientRect().left) };
      });
      expect(pos.sticky).toBe('sticky');
      if (viewport.width < 1280) expect(pos.scrolled).toBeGreaterThan(0);
      expect(pos.delta).toBeLessThanOrEqual(2);
    });
  }
}

test('gantt states, markers and the read-only and empty variants', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 800 });
  await open(page);
  const states = await page.getByTestId('gantt-bar').evaluateAll((els) => els.map((e) => e.dataset.state));
  expect(states.filter((s) => s === 'done')).toHaveLength(4);
  expect(states.filter((s) => s === 'behind')).toHaveLength(2);
  expect(states.filter((s) => s === 'in_progress')).toHaveLength(1);
  expect(states.filter((s) => s === 'upcoming')).toHaveLength(5);
  // Today and the next exam are labelled and do not overlap each other.
  const chips = await page.getByTestId('gantt-scroll').locator('span.tw\\:rounded-full').evaluateAll((els) => els.map((e) => e.getBoundingClientRect()));
  expect(chips).toHaveLength(2);
  expect(chips[0].right).toBeLessThanOrEqual(chips[1].left);
});

test('a delayed write keeps the confirmed state, and a lost reply is checked without resubmission', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 800 });
  const methods = [];
  page.on('request', req => {
    const url = new URL(req.url());
    if (url.pathname.includes('/learning-plans') && !url.searchParams.has('status')) methods.push(req.method());
  });
  await open(page);
  const section = page.getByRole('region', { name: '學習計畫', exact: true });
  const row = section.getByTestId('unit-item').nth(4);
  const box = row.getByRole('checkbox');
  let release;
  const held = new Promise(resolve => { release = () => resolve(null); });
  await page.route('**/api/v1/learning-plans/*/units/*', async route => {
    await held;
    await route.abort('failed');
  });
  try {
    await box.click();
    await expect(row.getByRole('status')).toContainText('核對中');
    await expect(section).toHaveAttribute('aria-busy', 'true');
    await expect(box).toBeDisabled();
    await expect(box).not.toBeChecked();
  } finally { release(); }
  await expect(row.getByRole('alert')).toContainText('未能確認');
  await expect(box).toBeEnabled();
  await expect(box).not.toBeChecked();
  await expect(section.getByTestId('plan-summary')).toContainText('落後 2 個單元');
  expect(methods).toEqual(['GET', 'GET', 'PATCH', 'GET']);
});

test('read-only (403) hides the write controls; empty state offers the template dialog', async ({ browser }) => {
  const ro = await browser.newPage({ viewport: { width: 375, height: 800 } });
  await open(ro, { mode: 'readonly' });
  await ro.getByRole('checkbox').nth(5).click(); // units 1-4 are already done
  await expect(ro.getByText('你不是這門課的授課老師')).toBeVisible();
  await expect(ro.getByRole('checkbox')).toHaveCount(0);
  await expect(ro.getByTestId('gantt-bar')).toHaveCount(12);
  await ro.close();

  const empty = await browser.newPage({ viewport: { width: 375, height: 800 } });
  await open(empty, { mode: 'empty' });
  await empty.getByRole('button', { name: '套用教材範本' }).click();
  await expect(empty.getByRole('dialog', { name: '套用教材範本' })).toBeVisible();
  await expect(empty.getByRole('combobox', { name: '教材範本' })).toBeVisible();
  await empty.close();
});

for (const width of [375, 1280]) {
  test(`first campus template from the plan at large @${width}`, async ({ page }, testInfo) => {
    await page.setViewportSize({ width, height: 800 });
    await open(page, { mode: 'empty', size: 'large' });
    const writes = [];
    let template;
    let plan;
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      const read = request.method() === 'GET';
      if (!read) writes.push([request.method(), path]);
      if (path === '/api/v1/curriculum-templates' && read) {
        return route.fulfill({ json: { data: [], can_create_with_units: true } });
      }
      if (path === '/api/v1/curriculum-templates/outline' && request.method() === 'POST') {
        template = { ...request.postDataJSON(), id: 33 };
        return route.fulfill({ status: 201, json: { data: template } });
      }
      if (path === '/api/v1/students/1/learning-plans' && !read) {
        expect(request.postDataJSON()).toMatchObject({ template_id: 33, student_class_id: 7 });
        plan = { ...PLAN, title: template.title, units: PLAN.units.slice(0, 11).map((u, i) => ({ ...u, title: template.units[i].title })) };
        return route.fulfill({ status: 201, json: { data: plan } });
      }
      if (path.endsWith('/learning-plans') && plan && read) return route.fulfill({ json: { data: [plan] } });
      return route.fallback();
    });
    await page.getByRole('button', { name: '套用教材範本', exact: true }).click();
    const apply = page.getByRole('dialog', { name: '套用教材範本', exact: true });
    const start = apply.getByRole('button', { name: '建立教材範本' });
    await expect(start).toBeVisible();
    await expect(apply.getByLabel('計畫開始日')).toHaveCount(0);
    await start.click();
    const editor = page.getByRole('dialog', { name: '建立教材範本', exact: true });
    await expect(editor.getByText(/本分校老師/)).toBeVisible();
    const list = editor.getByLabel('從出版社目錄帶入');
    await list.selectOption({ label: '翰林 · 上學期' });
    await editor.getByRole('button', { name: '帶入', exact: true }).click();
    const field = editor.getByLabel('單元 1 名稱', { exact: true });
    await expect(field).toHaveValue('1-1 正數與負數');
    await field.fill('複習正負數');
    expect(writes).toEqual([]);
    await editor.evaluate(el => Promise.allSettled(el.getAnimations().map(a => a.finished)));
    expect(await editor.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
    await editor.evaluate(el => el.scrollTo(0, 0));
    const save = editor.getByRole('button', { name: '儲存並啟用範本' });
    await expect(save).toBeInViewport({ ratio: 0.99 });
    await expect(editor.getByText(/共 11 個單元/)).toBeVisible();
    const details = editor.getByRole('button', { name: '編輯備註、段考與順序' });
    await details.click();
    const exam = editor.getByLabel('單元 1 對應段考', { exact: true });
    await exam.selectOption('2');
    expect.soft(await exam.evaluate(fitsLine)).toBe(true);
    await editor.getByRole('button', { name: '收合詳細設定' }).click();
    await expect(editor.getByText(/段考二/).first()).toBeVisible();
    if (process.env.UI_FOUNDATION_SHOT_DIR) {
      await editor.evaluate(el => el.scrollTo(0, 0));
      await page.screenshot({ scale: 'css', path: process.env.UI_FOUNDATION_SHOT_DIR + '/template-' + testInfo.project.name + '-' + width + '.png' });
    }
    expect.soft(await list.evaluate(fitsLine)).toBe(true);
    await save.click();
    await expect(apply.getByRole('combobox', { name: '教材範本' })).toHaveValue('33');
    expect(writes).toEqual([['POST', '/api/v1/curriculum-templates/outline']]);
    expect(template).toMatchObject({ campus_id: 1, grade: 'J1', subject: 'Math', status: 'active' });
    expect(await apply.getByRole('combobox', { name: '教材範本' }).evaluate(fitsLine)).toBe(true);
    expect(template.units).toHaveLength(11);
    expect(template.units[0]).toMatchObject({ title: '複習正負數', exam_sequence: 2 });
    await apply.getByRole('button', { name: '套用', exact: true }).click();
    await expect(page.getByTestId('gantt-bar')).toHaveCount(11);
    expect(writes).toEqual([['POST', '/api/v1/curriculum-templates/outline'], ['POST', '/api/v1/students/1/learning-plans']]);
  });
}

test('teacher checks an uncertain task in the chosen week without a second write @375', async ({ page }, testInfo) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await open(page, { size: 'large' });
  let saved;
  let rechecks = 0;
  const writes = [];
  await page.route('**/api/v1/students/1/study-tasks**', route => {
    const req = route.request();
    if (req.method() !== 'GET') {
      writes.push(req.method());
      saved = { ...req.postDataJSON(), id: 74, student_id: 1, campus_id: 1, done_at: null };
      return route.fulfill({ status: 201, json: {} });
    }
    if (!saved) return route.fulfill({ json: { data: [] } });
    expect(new URL(req.url()).searchParams.get('from')).toBe('2026-11-16');
    rechecks++;
    if (rechecks === 1) return route.fulfill({ status: 503, json: {} });
    return route.fulfill({ json: { data: [saved] } });
  });
  await page.getByRole('tab', { name: '讀書計畫' }).click();
  await page.getByTestId('empty-add').click();
  const title = page.getByTestId('f-title');
  await title.fill('下週補做分數習題');
  await page.getByTestId('f-date').fill('2026-11-20');
  await page.getByTestId('f-save').click();
  await expect(page.getByTestId('form-error')).toContainText('無法核對');
  await expect(title).toHaveValue('下週補做分數習題');
  await expect(page.getByTestId('f-save')).toHaveCount(0);
  const check = page.getByRole('button', { name: '重新核對' });
  await expect(check).toBeEnabled();
  await expect(check).toBeFocused({ timeout: 3000 });
  await expect(check).toBeInViewport();
  for (const id of ['f-kind', 'f-unit']) expect.soft(await page.getByTestId(id).evaluate(fitsLine), id).toBe(true);
  const dialog = page.getByRole('dialog').filter({ has: title }).last();
  expect(await dialog.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
  await expect(dialog.getByRole('button', { name: '取消' })).toBeInViewport({ ratio: 0.99, timeout: 3000 });
  await page.screenshot({ path: testInfo.outputPath('verify-week.png'), animations: 'disabled' });
  await check.click();
  await expect(title).toBeHidden();
  await expect(page.getByTestId('day-2026-11-20')).toContainText('下週補做分數習題');
  await expect(page.getByTestId('notice')).toContainText('清單已有相同內容');
  expect(writes).toEqual(['POST']);
  expect(rechecks).toBe(2);
});

for (const width of [375, 1536]) {
  test(`student-study-week: verify the selected classmates with a missing result @${width}`, async ({ page }, testInfo) => {
    await page.setViewportSize({ width, height: 764 });
    await page.clock.setFixedTime(STUDY_TODAY);
    await mockStudyWeekApi(page);
    const writes = [];
    await page.route('**/study-tasks/8/apply-to-students', async (route) => {
      writes.push(route.request().postDataJSON());
      const results = [{ student_id: 21, status: 'created' }];
      if (writes.length > 1) results.push({ student_id: 22, status: 'created' });
      await route.fulfill({ json: { data: { results, created: 2, skipped: 0, refused: 0 } } });
    });
    const id = value => page.getByTestId(value);
    await page.goto('/study-week-pilot-mount.html?size=large');
    await page.getByRole('tab', { name: '讀書計畫' }).click();
    await id('title-8').click();
    await id('f-apply').click();
    await id('mate-21').check();
    await id('mate-22').check();
    const send = id('apply-go');
    await send.focus();
    await page.keyboard.press('Enter');
    await expect(id('apply-error')).toContainText('無法確認套用結果');
    await expect(id('mate-21')).toBeChecked();
    await expect(id('mate-22')).toBeChecked();
    await expect(id('notice')).toHaveCount(0);
    await expect(id('apply-error')).toBeInViewport({ ratio: 0.98 });
    await expect(send).toBeInViewport({ ratio: 0.98 });
    await page.screenshot({ path: testInfo.outputPath('confirm-classmates.png') });
    await expect(id('apply-error')).toBeFocused();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    await expect(send).toBeFocused();
    expect(writes).toEqual([{ student_ids: [21, 22] }]);
    await page.keyboard.press('Enter');
    await expect(id('apply-dialog')).not.toBeVisible();
    await expect(id('notice')).toHaveText('已套用到 2 位');
    expect(writes).toHaveLength(2);
  });
}
