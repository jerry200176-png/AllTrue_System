// @ts-check
import { test, expect } from '@playwright/test';
import { isFontCdn } from './fixtures/fontCdn.js';
import AxeBuilder from '@axe-core/playwright';

test('6189 reports only the expanded same-name student on a phone', async ({ page }, info) => {
  const origin = new URL(info.project.use.baseURL).origin;
  const reports = [], writes = [], errors = [];
  const students = [701, 702].map(id => ({
    id, name: '同名合成學生', RFID: 'private-card', phone: 'private-phone', grade: 'J1', branch_id: 1, status: 'active',
  }));
  await page.setViewportSize({ width: 375, height: 812 });
  await page.addInitScript(() => {
    localStorage.setItem('alltrue_text_size', 'large');
    sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
  });
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => {
    const request = route.request(), url = new URL(request.url());
    if (url.origin !== origin) return route.abort();
    const path = url.pathname;
    if (!path.startsWith('/api/')) return route.continue();
    const json = body => route.fulfill({ json: body });
    if (request.method() === 'POST' && path === '/api/v1/bugs') {
      reports.push(request.postDataJSON());
      return route.fulfill({ status: 201, json: { id: 101 } });
    }
    if (request.method() === 'POST' && path === '/api/v1/adoption/events') return route.fulfill({ status: 204 });
    if (request.method() !== 'GET') {
      writes.push(path);
      return route.abort();
    }
    if (path === '/api/v1/me') return json({ id: 9001, role: 'director', name: '合成帳號', campuses: [1], must_change_password: false });
    if (path === '/api/v1/me/pin/status') return json({ verified: true, pin_set: true });
    if (path.endsWith('/branches') || path.endsWith('/campuses')) return json([{ id: 1, name: '合成測試分校', code: 'test' }]);
    if (path === '/api/v1/students') return json({ data: students, total: 2, last_page: 1 });
    return json({ data: [], last_page: 1, unread_count: 0 });
  });
  const loaded = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/students' && response.ok());
  await page.goto('/pilot-mount.html?page=app&app_page=students&role=director');
  await loaded;
  const expand = page.locator('[data-student-id="702"]').getByTestId('student-row-toggle');
  await expect(expand).toHaveAccessibleName('展開課程：同名合成學生');
  await expand.click();
  await expect(expand).toHaveAttribute('aria-expanded', 'true');
  await page.getByRole('button', { name: '提供意見與建議' }).click();
  await page.locator('#bug-report-description').fill('課程明細與預期不同');
  await expect(page.locator('.btn-submit')).toBeInViewport();
  await page.locator('.btn-submit').click();
  await expect(page.locator('.submission-success')).toContainText('#101');
  expect(reports).toHaveLength(1);
  expect(reports[0]).toMatchObject({ page_key: 'students', branch_id: 1 });
  expect(JSON.parse(reports[0].client_info).pageSnapshot).toEqual({ studentId: 702 });
  expect(reports[0].title).not.toMatch(/701|702/);
  expect(JSON.stringify(reports[0])).not.toMatch(/同名合成學生|private-card|private-phone/);
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

for (const viewport of [{ width: 375, height: 800 }, { width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`campus monthly renewal fits long course labels in portrait @${viewport.width}`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.clock.setFixedTime(new Date('2026-12-02T04:00:00Z'));
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    const course = {
      id: 7001, student_id: 2001, student_name: '測試學生歐陽以安',
      subject_name: '國中數學加強與考前總複習', teacher_name: '測試老師歐陽子謙',
      end_date: '2026-11-30', payment_type: 'monthly', status: 'active', class_type: 'group',
      is_active_course: true,
    };
    const courses = Array.from({ length: 20 }, (_, index) => ({
      ...course,
      id: course.id + index,
      subject_name: index === 0 ? 'AdvancedMathematicsComprehensiveExamPreparation' : course.subject_name,
    }));
    const previews = [];
    const writes = [];
    await page.route('**/api/v1/**', async (route) => {
      const request = route.request();
      const path = new URL(request.url()).pathname;
      if (request.method() === 'POST' && /^\/api\/v1\/student-classes\/\d+\/renewal-preview$/.test(path)) {
        previews.push(request.postDataJSON());
        return route.fulfill({ json: { proposed_course: { start_date: '2026-12-01' } } });
      }
      if (request.method() !== 'GET') {
        writes.push(path);
        return route.abort();
      }
      return route.fulfill({ json: { data: path === '/api/v1/student-classes' ? courses : [], last_page: 1 } });
    });
    await page.goto('/pilot-mount.html?page=students');
    await page.getByRole('button', { name: '整間月結續報' }).click();
    const dialog = page.getByRole('dialog', { name: '月結續報' });
    const courseList = dialog.getByRole('region', { name: '續報課程' });
    const courseCheckboxes = courseList.getByRole('checkbox');
    const cancel = dialog.getByRole('button', { name: '取消', exact: true });
    const renew = dialog.getByRole('button', { name: '續報 20 科', exact: true });
    await expect(courseCheckboxes).toHaveCount(20);
    await expect(courseCheckboxes.first()).toBeChecked();
    await expect(renew).toBeEnabled();
    await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
    await expect(courseList.getByText(courses[0].subject_name, { exact: true })).toHaveCSS('font-size', '19px');
    expect(await dialog.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
    expect(await courseList.evaluate(el => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
    const bounds = await dialog.boundingBox();
    expect(bounds.x).toBeGreaterThanOrEqual(0);
    expect(bounds.x + bounds.width).toBeLessThanOrEqual(viewport.width);
    await page.setViewportSize({ width: viewport.width, height: 448 });
    expect(await courseList.evaluate(el => el.scrollHeight - el.clientHeight)).toBeGreaterThan(448);
    for (const button of [cancel, renew]) {
      expect(await button.evaluate(el => el.offsetHeight)).toBeGreaterThanOrEqual(44);
      await expect(button).toHaveCSS('font-size', '17px');
      await expect(button).toBeInViewport({ ratio: 1 });
    }
    await cancel.click();
    await expect(dialog).toHaveCount(0);
    expect(previews).toEqual(Array.from({ length: 20 }, () => ({ mode: 'renew_monthly', end_date: '2026-12-31' })));
    expect(writes).toEqual([]);
  });
}

// #544 / #4989 slice 3: exercise recovery and retained rows, not only an empty-page scan.
for (const width of [375, 1536]) for (const [size, pixels, theme] of [
  ['standard', 17, 'light'], ['medium', 18, 'light'], ['large', 19, 'light'], ['standard', 17, 'dark'],
]) {
  test(`544 student-list states recover at ${size}/${theme} @${width}`, async ({ page }, info) => {
    const errors = [];
    const writes = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setViewportSize({ width, height: width === 1536 ? 784 : 800 });
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await page.addInitScript(({ size, theme }) => {
      localStorage.setItem('alltrue_text_size', size);
      const apply = () => {
        document.documentElement.classList.toggle('dark', theme === 'dark');
        document.documentElement.setAttribute('data-theme', theme);
      };
      if (document.documentElement) apply();
      else document.addEventListener('DOMContentLoaded', apply, { once: true });
    }, { size, theme });
    let mode = 'hold';
    let release;
    let gate = new Promise(resolve => { release = resolve; });
    const rows = [
      { id: 2000, name: '合成學生甲', grade: 'J1', status: 'active' },
      { id: 2001, name: '合成甲乙', grade: 'J1', status: 'active' },
    ];
    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.origin !== new URL(info.project.use.baseURL).origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      if (request.method() !== 'GET') { writes.push(request.method()); return route.abort(); }
      if (url.pathname !== '/api/v1/students') return route.fulfill({ json: { data: [], total: 0 } });
      if (url.searchParams.get('per_page') === '1') return route.fulfill({ json: { data: [], total: 2 } });
      if (mode === 'hold') await gate;
      if (mode === 'fail') return route.fulfill({ status: 503, json: { message: 'Synthetic unavailable' } });
      return route.fulfill({ json: { data: mode === 'empty' ? [] : rows, total: mode === 'empty' ? 0 : 2, last_page: 1 } });
    });
    const card = page.getByTestId('students-list-card');
    const capture = async state => {
      await info.attach(`student-states-${width}-${size}-${theme}-${state}`, { body: await card.screenshot({ animations: 'disabled' }), contentType: 'image/png' });
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      if (size === 'standard') {
        const { violations } = await new AxeBuilder({ page }).include('[data-testid="students-list-card"]').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        expect(violations.filter(v => ['serious', 'critical'].includes(v.impact)).map(v => ({ rule: v.id, targets: v.nodes.map(n => n.target) }))).toEqual([]);
      }
    };
    await page.goto('/pilot-mount.html?page=students', { waitUntil: 'domcontentloaded' });
    const loading = page.locator('.students-list-state--loading');
    await expect(loading).toHaveAttribute('role', 'status');
    await expect(loading).toHaveAttribute('aria-busy', 'true');
    await expect(loading.getByText('正在載入學生清單…', { exact: true })).toHaveCSS('font-size', `${pixels}px`);
    expect(await loading.locator('[data-slot="skeleton"]').count()).toBeGreaterThan(0);
    await expect(loading.locator('[data-slot="skeleton"]').first()).toHaveCSS('animation-name', 'none');
    await expect(page.getByTestId('student-row')).toHaveCount(0);
    await capture('loading');
    mode = 'fail'; release();
    const error = page.locator('.students-list-state--error');
    await expect(error).toHaveAttribute('role', 'alert');
    await expect(error).toContainText('學生清單暫時無法載入');
    await expect(error.getByText('請檢查網路連線後再試。', { exact: true })).toHaveCSS('font-size', `${pixels}px`);
    await capture('error');
    mode = 'rows';
    const retry = error.getByRole('button', { name: '重試', exact: true });
    expect((await retry.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await retry.focus(); await retry.press('Enter');
    await expect(page.getByTestId('student-row')).toHaveCount(2);
    mode = 'hold'; gate = new Promise(resolve => { release = resolve; });
    await page.locator('#students-name-filter').fill('合成');
    const refresh = page.locator('.students-refresh-state');
    await expect(refresh).toContainText('正在更新學生清單…');
    await expect(refresh).toHaveAttribute('role', 'status');
    await expect(page.getByTestId('student-row')).toHaveCount(2);
    mode = 'fail'; release();
    await expect(refresh).toContainText('更新失敗，仍顯示上次成功載入的學生資料。');
    await expect(refresh).toHaveAttribute('aria-live', 'polite');
    await expect(page.getByTestId('student-row')).toHaveCount(2);
    await capture('stale-error');
    mode = 'rows'; await refresh.getByRole('button', { name: '重試', exact: true }).click();
    await expect(refresh).toHaveCount(0);
    mode = 'empty'; await page.goto('/pilot-mount.html?page=students');
    await expect(card).toContainText('目前沒有進行中的學生/課程');
    await capture('empty');
    await page.locator('#students-name-filter').fill('不存在');
    await expect(card).toContainText('找不到符合條件的學生');
    const clear = card.getByRole('button', { name: '清除篩選', exact: true });
    expect((await clear.boundingBox()).height).toBeGreaterThanOrEqual(44);
    await clear.focus(); await clear.press('Enter');
    await expect(page.locator('#students-name-filter')).toHaveValue('');
    await expect(card).toContainText('目前沒有進行中的學生/課程');
    expect(errors).toEqual([]);
    expect(writes).toEqual([]);
  });
}

// #4331: use the existing enrollment prompt once, then open the existing renewal.
test.describe('one existing entry for renewal (#429)', () => {
  for (const width of [390, 1440]) {
    for (const classType of ['one_on_one', 'tutoring']) {
      test(`opens ${classType} renewal without a second chooser @${width}`, async ({ page }, testInfo) => {
        const writes = [];
        const errors = [];
        const course = {
          agreed_renewal_price: width === 1440 ? 1000 : null,
          id: 9101, student_id: 2000, subject: 'Math', subject_name: '數學',
          class_type: classType, payment_type: 'session', payment_status: 'paid',
          rate_per_30min: classType === 'tutoring' ? 0 : 1000, rate_unit: 'session',
          sessions_purchased: 8, sessions_used: 7, remaining_sessions: 1,
          status: 'active', stop: 0, branch_id: 1, teacher_id: 3000,
          teacher_name: '合成測試老師', days_of_week: [1], start_time: '14:00', end_time: '16:00',
        };
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', async route => {
          const request = route.request();
          const url = new URL(request.url());
          if (url.origin !== new URL(testInfo.project.use.baseURL).origin) return route.abort();
          if (!url.pathname.startsWith('/api/')) return route.continue();
          if (request.method() === 'POST' && url.pathname.endsWith('/session-dates')) {
            return route.fulfill({ json: { data: [] } }); // Existing read-only batch query.
          }
          if (request.method() === 'POST' && url.pathname === '/api/v1/student-classes/9101/purchase-batch') {
            writes.push(request.postDataJSON());
            return route.fulfill({ status: 201, json: { new_course: { id: 9102, session_count: 8, created_sessions: 8, paid: 0 } } });
          }
          if (request.method() !== 'GET') {
            writes.push({ method: request.method(), path: url.pathname });
            return route.abort();
          }
          if (url.pathname === '/api/v1/students') {
            return route.fulfill({ json: { data: [students[0]], total: 1 } });
          }
          if (url.pathname.endsWith('/active-courses')) {
            return route.fulfill({ json: { courses: [course] } });
          }
          if (url.pathname === '/api/v1/student-classes') {
            return route.fulfill({ json: { data: [course], total: 1 } });
          }
          return route.fulfill({ json: { data: [], total: 0 } });
        });
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/pilot-mount.html?page=students');
        await page.locator('[data-testid="student-row"]').first().focus();
        await page.locator('[data-testid="student-row"]').first().press('Enter');
        await page.getByRole('button', { name: /新增課程/ }).click();
        const prompt = page.getByRole('dialog', { name: '此學生已有進行中的課程', exact: true });
        await expect(prompt).toBeVisible();
        await expect(page.getByRole('dialog')).toHaveCount(1);
        const action = classType === 'tutoring' ? '延續輔導課（不收費）' : '續課';
        await expect(prompt.getByRole('button', { name: action, exact: true })).toBeVisible();
        await prompt.getByRole('button', { name: action, exact: true }).click();
        const renewal = page.getByRole('dialog', { name: `${action} — 數學`, exact: true });
        await expect(prompt).toHaveCount(0);
        await expect(renewal).toBeVisible();
        await expect(page.getByRole('dialog')).toHaveCount(1);
        await expect(renewal).toContainText(classType === 'tutoring' ? '費用 0 元' : '新的未繳課程批次');
        const submit = renewal.getByRole('button', {
          name: classType === 'tutoring' ? '確認建立下一期輔導課' : '確認續課', exact: true,
        });
        await expect(submit).toBeVisible();
        const price = renewal.getByRole('spinbutton', { name: '新批次單堂費用', exact: true });
        if (classType === 'one_on_one') {
          await expect(price).toHaveValue(width === 1440 ? '1000' : '1200');
          if (width === 1440) await price.fill('1500');
          await submit.click();
          await expect(renewal).toHaveCount(0);
          expect(writes).toEqual([expect.objectContaining({ sessions: 8, price_per_session: width === 1440 ? 1500 : 1200 })]);
        } else {
          await expect(price).toHaveCount(0);
          expect(writes).toEqual([]);
        }
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
        expect(errors).toEqual([]);
        await page.screenshot({ path: testInfo.outputPath(`renewal-${classType}-${width}.png`), fullPage: true, animations: 'disabled' });
      });
    }
  }
});

const students = [
  { id: 2000, name: '測試學生長名字驗證用名稱避免真實個資', grade: 'J1', school: '測試國民中學附設高級中等學校名稱很長', parent_name: '測試家長長名稱', rfid: null, status: 'active', notes: '', line_bound: false },
  { id: 2001, name: '測試學生02', grade: 'J1', school: '測試國中', parent_name: '測試家長', rfid: 'TEST1001', status: 'active', notes: '', line_bound: false },
];

// #529 / #5149: real StudentsList + its real API compatibility wrapper.
// This existing foundation collection is excluded from credentialed smoke.
test.describe('529 course deletion result feedback', () => {
  test.use({ viewport: { width: 1440, height: 754 }, serviceWorkers: 'block' });

  async function openCourse(page, info, mode = '422', legacy = false) {
    const course = { id: 990001, student_id: 2001, subject: 'Math', subject_name: '數學',
      class_type: 'one_on_one', payment_type: 'session', payment_status: 'unpaid',
      sessions_purchased: 8, remaining_sessions: 8, status: 'active', stop: 0,
      branch_id: 1, teacher_id: 3000, teacher_name: '合成老師', days_of_week: [1],
      start_time: '14:00', end_time: '16:00', duration_hours: 2 };
    const state = { deletes: 0, refusedReads: 0, removed: false };
    const origin = new URL(info.project.use.baseURL).origin;
    await page.route('**/*', async route => {
      const request = route.request();
      const url = new URL(request.url());
      if (url.origin !== origin) return route.abort();
      if (!url.pathname.startsWith('/api/')) return route.continue();
      const json = (body, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
      if (request.method() === 'DELETE' && url.pathname === '/api/v1/student-classes/990001') {
        state.deletes += 1;
        if (mode === 'network' || mode === 'network-committed') {
          if (mode === 'network-committed') state.removed = true; // Response is lost after a possible commit.
          return route.abort('failed');
        }
        if (mode === 'success' || mode === 'refresh-failure') {
          state.removed = true;
          return json({ message: 'Course deleted successfully' });
        }
        if (mode === 'malformed') return route.fulfill({ status: 422, contentType: 'text/html', body: '<html>synthetic upstream error</html>' });
        const status = Number(mode);
        return json({ message: status >= 500 ? 'SQLSTATE synthetic internal details' : '這門課已有上課紀錄，請使用結案。', code: 'course_has_history' }, status);
      }
      if (request.method() === 'POST' && url.pathname.endsWith('/session-dates')) return json({ data: [] });
      if (request.method() !== 'GET') throw new Error('Unexpected synthetic mutation.');
      if (url.pathname === '/api/v1/students') return json({ data: [students[1]], total: 1, last_page: 1 });
      if (url.pathname === '/api/v1/student-classes') {
        if ((legacy && url.searchParams.has('per_page')) || (state.removed && mode === 'refresh-failure')) {
          state.refusedReads += 1;
          return json({ message: 'Synthetic list unavailable' }, 503);
        }
        return json({ data: state.removed ? [] : [course], total: state.removed ? 0 : 1, last_page: 1 });
      }
      return json({ data: [], total: 0, last_page: 1 });
    });
    await page.goto('/pilot-mount.html?page=students');
    await page.locator('[data-testid="student-name-cell"]').click();
    const card = page.locator('.student-course-card');
    await expect(card).toHaveCount(1);
    await card.locator('summary').click();
    await expect(card.getByRole('button', { name: '刪除', exact: true })).toBeVisible();
    return { card, state };
  }

  for (const viewport of [{ width: 1536, height: 739 }, { width: 375, height: 667 }]) {
    test(`615 course editor keeps save visible while scrolling at ${viewport.width}`, async ({ page }, info) => {
      await page.setViewportSize(viewport);
      const { card } = await openCourse(page, info);
      const edit = card.getByRole('button', { name: /編輯課程|補齊課程資料/ });
      await expect(edit).toHaveCount(1);
      await edit.click();
      const panel = page.getByRole('dialog', { name: '編輯課程' });
      const body = panel.getByTestId('course-edit-body');
      const save = panel.getByRole('button', { name: '儲存', exact: true });
      await expect(save).toBeInViewport({ ratio: 1 });
      await body.evaluate(el => { el.scrollTop = el.scrollHeight; });
      expect(await body.evaluate(el => el.scrollTop)).toBeGreaterThan(0);
      const bounds = await body.boundingBox();
      const button = await save.boundingBox();
      expect(bounds.y + bounds.height).toBeLessThanOrEqual(button.y + 1);
      await expect(save).toBeInViewport({ ratio: 1 });
    });
  }

  test('615 course editor keeps a dirty student form until discard is confirmed', async ({ page }, info) => {
    const { card } = await openCourse(page, info);
    await card.getByRole('button', { name: /編輯課程|補齊課程資料/ }).click();
    const panel = page.getByRole('dialog', { name: '編輯課程' });
    await panel.locator('textarea').first().fill('尚未儲存的備註');
    await expect(panel.getByText(/修改尚未儲存/)).toBeVisible();
    page.once('dialog', prompt => prompt.dismiss());
    await page.keyboard.press('Escape');
    await expect(panel.locator('textarea').first()).toHaveValue('尚未儲存的備註');
    page.once('dialog', prompt => prompt.accept());
    await panel.getByRole('button', { name: '取消' }).click();
    await expect(panel).toHaveCount(0);
  });

  async function confirmDelete(page, card, accept = true) {
    page.once('dialog', dialog => accept ? dialog.accept() : dialog.dismiss());
    await card.getByRole('button', { name: '刪除', exact: true }).click();
  }

  for (const mode of ['403', '404', '409', '422', '500', 'malformed', 'network', 'network-committed']) {
    test(`529 shows a safe visible refusal and stops after one DELETE (${mode})`, async ({ page }, info) => {
      const { card, state } = await openCourse(page, info, mode);
      await confirmDelete(page, card);
      try {
        const toast = page.locator('.twu--error');
        await expect(toast).toBeVisible({ timeout: 2500 });
        if (['403', '404', '409', '422'].includes(mode)) await expect(toast).toContainText('請使用結案');
        else await expect(toast).toContainText(mode.startsWith('network') ? '尚未確認' : '無法刪除');
        await expect(toast).not.toContainText(/SQLSTATE|<html>|synthetic upstream/);
        expect(state.deletes).toBe(1);
        await expect(card).toHaveCount(1);
        expect(state.removed).toBe(mode === 'network-committed');
      } finally { console.log(JSON.stringify({ case: `529-${mode}`, delete_attempts: state.deletes })); }
    });
  }

  test('529 displays the actual compatibility-wrapper error without a second attempt', async ({ page }, info) => {
    const { card, state } = await openCourse(page, info, '422', true);
    expect(state.refusedReads).toBeGreaterThan(0); // Forces the existing legacy loader and real wrapper.
    await confirmDelete(page, card);
    await expect(page.locator('.twu--error')).toContainText('請使用結案', { timeout: 2500 });
    expect(state.deletes).toBe(1);
    await expect(card).toHaveCount(1);
  });

  test('529 cancellation sends no DELETE', async ({ page }, info) => {
    const { card, state } = await openCourse(page, info);
    await confirmDelete(page, card, false);
    await expect(card).toHaveCount(1);
    expect(state.deletes).toBe(0);
    await expect(page.locator('.twu')).toHaveCount(0);
  });

  for (const mode of ['success', 'refresh-failure']) {
    test(`529 confirms the successful deletion without replay (${mode})`, async ({ page }, info) => {
      const { card, state } = await openCourse(page, info, mode);
      await confirmDelete(page, card);
      await expect(page.locator('.twu--success')).toContainText('課程已刪除', { timeout: 2500 });
      expect(state.deletes).toBe(1);
      expect(state.removed).toBe(true);
      if (mode === 'refresh-failure') expect(state.refusedReads).toBeGreaterThan(0);
      else await expect(card).toHaveCount(0);
    });
  }
});

async function installStudentMocks(page, apiRequests) {
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    apiRequests.push({ method: route.request().method(), pathname: url.pathname });
    if (url.pathname === '/api/v1/students') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: students, total: students.length }) });
      return;
    }
    if (url.pathname === '/api/v1/student-classes') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
      return;
    }
    if (url.pathname === '/api/v1/teachers') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
      return;
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
  });
}

test.describe('Students List width acceptance', () => {
  for (const viewport of [
    { name: '390', width: 390, height: 844 },
    { name: '412', width: 412, height: 915 },
    { name: '768', width: 768, height: 1024 },
    { name: '1280', width: 1280, height: 900 },
    { name: '1440', width: 1440, height: 900 },
  ]) {
    test(`keeps header, filters, and actions reachable @${viewport.name}`, async ({ page }) => {
      const consoleErrors = [];
      const failedRequests = [];
      const apiRequests = [];
      page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
      page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
      await installStudentMocks(page, apiRequests);
      await page.setViewportSize(viewport);
      await page.goto('/pilot-mount.html?page=students');
      await expect(page.getByRole('heading', { name: '學生管理' })).toBeVisible();
      await expect(page.getByRole('button', { name: '匯入名單（學生）', exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: '新增學生' })).toBeVisible();
      await expect(page.getByLabel('搜尋姓名')).toBeVisible();
      await expect(page.getByText('測試學生長名字驗證用名稱避免真實個資')).toBeVisible();
      const controls = page.locator('.students-page button:visible');
      const heights = await controls.evaluateAll((elements) => elements.map((element) => element.getBoundingClientRect().height));
      expect(heights.every((height) => height >= 44)).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(await page.evaluate(() => document.documentElement.clientWidth));
      expect(consoleErrors).toEqual([]);
      expect(failedRequests).toEqual([]);
      expect(apiRequests.every((request) => request.method === 'GET')).toBe(true);
      if (viewport.name === '390' || viewport.name === '1440') {
        await page.screenshot({ path: `/tmp/alltrue-students-list-after-20260909/vue-students-list-${viewport.name}.png`, fullPage: true });
      }
    });
  }
});

test.describe('In-App #367 shared-pool ownership', () => {
  for (const { width, overused = false } of [{ width: 390 }, { width: 1440 }, { width: 390, overused: true }]) {
    test(`shows a pool once and no balance on member cards @${width}${overused ? ' overused dark' : ''}`, async ({ page }, testInfo) => {
      const requests = [];
      const courses = ['English', 'Science'].map((subject, index) => ({
        id: 7001 + index, student_id: 2001, subject, subject_name: index ? '自然' : '英文',
        payment_type: 'session', status: 'active', class_type: 'one_on_three',
        payment_status: 'unpaid', PackageID: 9000, package_total_sessions: overused ? 16 : 25,
        package_remaining_sessions: overused ? 0 : 25, package_used_sessions: overused ? 17 : 0,
        sessions_purchased: 99, remaining_sessions: 99,
      }));
      if (overused) await page.addInitScript(() => {
        const apply = () => {
          document.documentElement.classList.add('dark');
          document.documentElement.setAttribute('data-theme', 'dark');
        };
        if (document.documentElement) apply();
        else document.addEventListener('DOMContentLoaded', apply, { once: true });
      });
      const sessions = courses.flatMap((course) => Array.from({ length: 25 }, (_, i) => ({
        id: course.id * 100 + i, student_class_id: course.id, student_id: 2001,
        session_date: `2026-10-${String(i + 1).padStart(2, '0')}`,
        start_time: '15:00', end_time: '17:00', status: 'scheduled',
      })));
      await page.route('**/api/v1/**', async (route) => {
        const request = route.request();
        const path = new URL(request.url()).pathname;
        requests.push({ method: request.method(), path });
        const body = path === '/api/v1/students' ? { data: [students[1]], total: 1 }
          : path === '/api/v1/student-classes' ? { data: courses }
            : path === '/api/v1/class-sessions' ? { data: sessions }
              : { data: [] };
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
      });
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/pilot-mount.html?page=students');
      if (overused) {
        await expect(page.locator('html')).toHaveClass(/dark/);
        await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
      }
      await page.locator('[data-testid="student-name-cell"]').click();
      const cards = page.locator('.student-course-card');
      await expect(cards).toHaveCount(1); // in-app 621 / 628: only the picked course is shown
      await expect(page.locator('[data-testid="student-subject-chip"] strong')).toHaveText(['共用方案', '共用方案']);
      const pool = page.locator('.student-package-summary');
      await expect(pool).toHaveCount(1);
      const poolBounds = await pool.boundingBox();
      expect(poolBounds.x).toBeGreaterThanOrEqual(0);
      expect(poolBounds.x + poolBounds.width).toBeLessThanOrEqual(width);
      await expect(pool.getByTestId('package-remaining')).toHaveText(overused ? '0' : '25');
      await expect(pool.getByTestId('package-total')).toHaveText(overused ? '16' : '25');
      await expect(pool.getByTestId('package-used')).toHaveText(overused ? '17' : '0');
      if (overused) {
        await expect(pool.getByTestId('package-overused')).toContainText('已使用超出方案 1 堂');
        const scan = await new AxeBuilder({ page }).include('.student-package-summary').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        expect(scan.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
        await pool.screenshot({ path: testInfo.outputPath('overused-dark.png') });
      } else await expect(pool.getByTestId('package-overused')).toHaveCount(0);
      for (const card of await cards.all()) {
        await expect(card.locator('.student-course-card__progress')).toHaveCount(0);
        await expect(card.getByRole('progressbar')).toHaveCount(0);
        await expect(card).not.toContainText('堂剩餘');
        await expect(card).not.toContainText('99');
        await expect(card).toContainText('共用方案');
        await expect(card.locator('.student-course-card__primary')).toBeVisible();
        const payment = card.getByTestId('course-payment-badge');
        await expect(payment).toHaveAttribute('data-tone', 'danger');
        await expect(payment).toContainText('未繳');
        const more = card.locator('summary').filter({ hasText: '更多操作' });
        expect((await more.boundingBox()).height).toBeGreaterThanOrEqual(44);
        await more.focus();
        await page.keyboard.press('Enter');
        await expect(card.locator('details')).toHaveAttribute('open', '');
        await page.keyboard.press('Enter');
        await expect(card.locator('details')).not.toHaveAttribute('open', '');
        await card.getByRole('button', { name: '再顯示 22 堂' }).click();
        await expect(card.locator('.student-course-dates__list li')).toHaveCount(25);
        const bounds = await card.locator('.student-course-card__progress-empty').evaluate((element) => ({
          width: element.clientWidth, content: element.scrollWidth,
        }));
        expect(bounds.content).toBeLessThanOrEqual(bounds.width);
      }
      const factsScan = await new AxeBuilder({ page }).include('.student-course-card__meta').withTags(['wcag2a', 'wcag2aa']).analyze();
      expect(factsScan.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
      expect(requests.every((request) => request.method === 'GET')).toBe(true);
      await page.screenshot({ path: `/tmp/inapp367-shared-pool-${width}${overused ? '-overused-dark' : ''}.png`, fullPage: true });
    });
  }
});

// #4970 step3a: the real student entry and profile, with large text and keyboard navigation.
test.describe('4970 student learning profile', () => {
  test.use({ serviceWorkers: 'block' });
  for (const width of [375, 1280]) {
    test(`shows actual history, score and school dates with keyboard @${width}`, async ({ page }, info) => {
      const writes = [];
      const errors = [];
      let schoolUnavailable = false;
      let primaryReads = 0, schoolReads = 0;
      const origin = new URL(info.project.use.baseURL).origin;
      page.on('pageerror', error => errors.push(error.message));
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.clock.setFixedTime(new Date('2026-11-10T03:00:00Z'));
      await page.setViewportSize({ width, height: 900 });
      await page.route('**/*', async route => {
        const r = route.request(), url = new URL(r.url());
        if (url.origin !== origin) return route.abort();
        if (!url.pathname.startsWith('/api/')) return route.continue();
        if (r.method() !== 'GET') { writes.push(r.method()); return route.abort(); }
        const json = body => route.fulfill({ json: body });
        if (url.pathname === '/api/v1/students') return json({ data: [students[0]], total: 1, last_page: 1 });
        if (url.pathname.endsWith('/learning-timeline')) {
          primaryReads += 1;
          if (primaryReads === 1) return route.fulfill({ status: 503, json: {} });
          return json({ items: [
          { type: 'evaluation', id: 9, date: '2026-11-10', subject: '數學', content: '（系統自動核准）', approval_status: 'approved', has_substantive_progress: false },
          { type: 'evaluation', id: 1, date: '2026-11-09', subject: '數學', progress: '完成第二單元', content: '分數應用題與訂正', attendance: '到班', approval_status: 'approved', has_substantive_progress: true },
          { type: 'exam_score', id: 2, date: '2026-11-01', subject: '數學', title: '第一段考', score: 0, max_score: 100, is_absent: false },
          { type: 'exam_score', id: 3, date: '2026-10-01', subject: '英文', title: '英文段考', score: null, max_score: 100, is_absent: true },
          ], coverage: { limit_per_source: 300, capped_sources: [] } });
        }
        if (url.pathname.endsWith('/exam-periods')) {
          schoolReads += 1;
          return schoolUnavailable ? route.fulfill({ status: 503, json: {} }) : json({ data: [{ id: 1, label: '第二段考', start_date: '2026-11-20', end_date: '2026-11-21' }] });
        }
        return json({ data: [], total: 0, last_page: 1 });
      });
      await page.goto('/pilot-mount.html?page=students');
      // 學習檔案 now lives in the row's ⋯ menu: Enter opens it on 編輯, ArrowDown moves to 學習檔案, Enter picks it.
      const menuButton = page.getByRole('button', { name: /^更多操作：/ }).first();
      const openProfile = async () => {
        await page.keyboard.press('Enter');
        await expect(page.getByRole('menuitem', { name: '編輯' })).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await expect(page.getByRole('menuitem', { name: '學習檔案' })).toBeFocused();
        await page.keyboard.press('Enter');
      };
      await menuButton.focus(); await openProfile();
      const profile = page.getByRole('dialog', { name: /學習檔案/ });
      await expect(profile).toContainText('載入失敗，請稍後再試');
      const retry = profile.getByRole('button', { name: '重新載入', exact: true });
      await expect(profile.getByRole('button', { name: '關閉學習檔案' })).toBeFocused();
      await page.keyboard.press('Tab'); await expect(retry).toBeFocused();
      // Finish finite entrance animations before measuring the real stable touch target.
      await page.screenshot({ path: info.outputPath(`profile-retry-${width}.png`), fullPage: true, animations: 'disabled' });
      expect(await retry.evaluate(el => getComputedStyle(el).fontSize)).toBe('19px');
      expect((await retry.boundingBox()).height).toBeGreaterThanOrEqual(44);
      expect(primaryReads).toBe(1); expect(schoolReads).toBe(0);
      await page.keyboard.press('Enter');
      await expect(profile).toBeVisible(); await expect(profile).toContainText('完成第二單元');
      await expect(profile).not.toContainText('（系統自動核准）');
      await expect(profile).toContainText('第二段考'); await expect(profile).toContainText('2026-11-20');
      expect(primaryReads).toBe(2); expect(schoolReads).toBe(1);
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
      await page.screenshot({ path: info.outputPath(`profile-overview-${width}.png`), fullPage: true, animations: 'disabled' });
      const overview = profile.getByRole('tab', { name: '總覽', exact: true });
      expect(await overview.evaluate(el => getComputedStyle(el).fontSize)).toBe('19px');
      expect((await profile.boundingBox()).width).toBeLessThanOrEqual(width === 375 ? 359 : 768);
      await expect(profile).toBeFocused(); // Removed retry button returns focus to the dialog scope.
      await page.keyboard.press('Tab');
      await expect(profile.getByRole('button', { name: '關閉學習檔案' })).toBeFocused();
      await overview.focus(); await expect(overview).toBeFocused(); await page.keyboard.press('ArrowRight');
      await expect(profile.getByRole('tab', { name: '學習計畫', exact: true })).toBeFocused();
      await page.keyboard.press('ArrowRight'); // issue 5269 added 讀書計畫 between 學習計畫 and 上課紀錄
      await expect(profile.getByRole('tab', { name: '讀書計畫', exact: true })).toBeFocused();
      await page.keyboard.press('ArrowRight');
      await expect(profile.getByRole('tab', { name: '上課紀錄', exact: true })).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(profile.getByRole('tab', { name: '上課紀錄', exact: true })).toHaveAttribute('aria-selected', 'true');
      await expect(profile).toContainText('分數應用題與訂正');
      await expect(profile).toContainText('（系統自動核准）');
      await page.keyboard.press('ArrowRight');
      await expect(profile.getByRole('tab', { name: '成績', exact: true })).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(profile.getByRole('tab', { name: '成績', exact: true })).toHaveAttribute('aria-selected', 'true');
      await expect(profile.getByRole('cell', { name: '0', exact: true })).toBeVisible(); await expect(profile).toContainText('缺考');
      await page.screenshot({ path: info.outputPath(`profile-scores-${width}.png`), fullPage: true, animations: 'disabled' });
      await profile.getByLabel('科目', { exact: true }).selectOption('數學');
      await expect(profile).not.toContainText('缺考');
      expect(await profile.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await page.screenshot({ path: info.outputPath(`profile-${width}.png`), fullPage: true, animations: 'disabled' });
      await page.keyboard.press('Escape'); await expect(profile).toHaveCount(0); await expect(menuButton).toBeFocused();
      schoolUnavailable = true; await openProfile();
      await expect(profile).toContainText('校考日期暫時無法載入'); await expect(profile).toContainText('完成第二單元');
      await profile.getByRole('tab', { name: '上課紀錄', exact: true }).focus(); await page.keyboard.press('Enter');
      await expect(profile).toContainText('分數應用題與訂正');
      await page.keyboard.press('Escape'); await expect(profile).toHaveCount(0); await expect(menuButton).toBeFocused();
      expect(primaryReads).toBe(3); expect(schoolReads).toBe(2);
      expect(writes).toEqual([]); expect(errors).toEqual([]);
      console.log(JSON.stringify({ student_profile: '4970', width, large_text: true, keyboard: true, primary_reads: primaryReads, school_reads: schoolReads, writes: writes.length }));
    });
  }
});

// Local fixtures only. The synthetic LINE address cannot pair a student or contact a parent.
test.describe('LINE QR entry for one student', () => {
  for (const width of [320, 375, 768, 1280]) {
    for (const source of ['students', 'slip']) {
      test(`${source} verifies campus, no send and no extra issue @${width}`, async ({ page }, info) => {
        const errors = [], writes = [];
        const origin = new URL(info.project.use.baseURL).origin;
        const identity = { id: 702, branch_id: 1 };
        const students = [701, 702].map((id) => ({
          id, branch_id: 1, name: '測試' + (id === 701 ? '甲' : '乙'), school: '合成中學', grade: 'J1',
          status: 'active', line_bound: id === 701, can_issue_pairing_code: true,
        }));
        const path = '/api/v1/students/702/line-pairing-codes';
        const state = page.getByTestId('line-binding-state').last();
        const issue = page.getByTestId('line-binding-issue');
        const dialog = page.getByTestId('line-pairing-dialog');
        const shot = async (stage) => {
          const file = `line-${source}-${stage}-${width}.png`;
          await page.screenshot({ path: process.env.UI_FOUNDATION_SHOT_DIR ? `${process.env.UI_FOUNDATION_SHOT_DIR}/${file}` : info.outputPath(file), animations: 'disabled' });
        };
        await page.setViewportSize({ width, height: width === 320 ? 568 : width < 768 ? 812 : 900 });
        page.on('pageerror', (error) => errors.push(error.message));
        await page.addInitScript((narrow) => {
          // The isolated payment preview normally mounts without a signed-in owner.
          if (location.pathname === '/payment-slip-pilot-mount.html') {
            localStorage.setItem('alltrue_session', JSON.stringify({
              access_token: 'e2e-foundation-token', user: { id: 9001, role: 'director', campuses: [1] },
            }));
          }
          if (narrow) localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        }, width === 320);
        await page.route('**/*', (route) => {
          const request = route.request(), url = new URL(request.url()), p = url.pathname;
          if (url.origin !== origin) return route.abort();
          if (!p.startsWith('/api/')) return route.continue();
          const json = (body, status = 200) => route.fulfill({ status, json: body });
          if (request.method() === 'POST' && p === '/api/v1/adoption/events') return route.fulfill({ status: 204 });
          if (p === path && request.headers().authorization !== 'Bearer e2e-foundation-token') {
            errors.push('QR request did not use the current owner');
            return json({}, 401);
          }
          if (request.method() !== 'GET') {
            writes.push([request.method(), p, request.postData()]);
            if (p !== path || request.method() !== 'POST') return route.abort();
            return json({ id: 91, expires_at: '2099-12-31T12:00:00+08:00', url: 'https://line.me/R/oaMessage/%40TEST-INVALID/?NO-ACTIVE-CREDENTIAL' }, 201);
          }
          if (p === path) return json({ codes: [] });
          if (p === '/api/v1/me') return json({ id: 9001, role: 'director', name: '合成帳號', campuses: [1], must_change_password: false });
          if (p === '/api/v1/me/pin/status') return json({ verified: true, pin_set: true });
          if (p.endsWith('/branches') || p.endsWith('/campuses')) return json([{ id: 1, name: '測試分校', code: 'test' }]);
          if (p === '/api/v1/students') return json({ data: students, total: 2, last_page: 1 });
          if (p === '/api/v1/alerts/tuition-slip/9') return json({
            student_class_id: 9, student_name: students[1].name, campus_name: '測試分校', subject: '數學',
            schedule_mode: 'count', sessions_purchased: 8, remaining_sessions: 4, estimated_amount: 8000, sessions: [],
            parent_line_bound: students[1].line_bound ? 1 : 0, line_pairing_student: identity,
          });
          return json({ data: [], last_page: 1, unread_count: 0 });
        });
        if (source === 'students') {
          await page.goto('/pilot-mount.html?page=app&app_page=students&role=director');
          await expect(page.getByTestId('line-binding-state').first()).toHaveText('LINE 已綁定');
        } else {
          await page.goto('/payment-slip-pilot-mount.html');
          await page.getByRole('button', { name: '預覽繳費通知' }).click();
          await expect(page.getByTestId('slip-send-line')).toBeVisible();
          await expect(page.locator('.slip')).not.toContainText('綁定');
        }
        await expect(state).toHaveText('LINE 未綁定');
        await expect(issue).toHaveCount(1);
        await expect(issue).toBeEnabled();
        await expect(issue).toHaveAccessibleName('為測試乙產生 LINE 綁定 QR');
        expect(writes).toEqual([]);
        await issue.scrollIntoViewIfNeeded();
        await expect(issue).toBeInViewport({ ratio: 1 });
        if (source === 'slip') {
          const panel = page.getByTestId('slip-modal-panel');
          expect(await panel.evaluate((el) => el.scrollWidth - el.clientWidth)).toBeLessThanOrEqual(1);
          await expect(page.getByTestId('slip-download')).toBeInViewport({ ratio: 1 });
          await page.getByTestId('slip-send-line').click();
          await expect(page.getByTestId('slip-not-bound')).toContainText('產生綁定 QR');
          await expect(issue).toBeInViewport({ ratio: 1 });
        }
        await shot('open');
        await issue.click();
        await expect(dialog).toContainText('測試乙 的 LINE 綁定 QR');
        await expect(dialog.getByTestId('line-pairing-qr').locator('svg')).toBeVisible();
        expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
        await dialog.getByTestId('line-pairing-copy').scrollIntoViewIfNeeded();
        await expect(dialog.getByTestId('line-pairing-copy')).toBeInViewport();
        await shot('qr');
        students[1].line_bound = true;
        if (width === 768) await page.keyboard.press('Escape');
        else await dialog.getByTestId('line-pairing-refresh').click();
        await expect(dialog).toBeHidden();
        await expect(state).toHaveText('LINE 已綁定');
        await expect(issue).toHaveCount(0);
        if (source === 'slip') await expect(page.getByTestId('slip-send-line')).toBeVisible();
        expect(writes).toEqual([['POST', path, JSON.stringify({ expected_campus_id: 1 })]]);
        expect(errors).toEqual([]);
      });
    }
  }
});
