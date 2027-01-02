// @ts-check
import { test, expect } from '@playwright/test';
import { whileResponsesPaused } from './fixtures/whileResponsesPaused.js';
import AxeBuilder from '@axe-core/playwright';
import { TRUST_CENTER, TRUST_STUDENTS } from './fixtures/directorTrust.js';
import { isFontCdn } from './fixtures/fontCdn.js';
import { ymdInTaipei } from '../src/lib/sessionDates.js';
import fs from 'node:fs';
import path from 'node:path';

const VIEWPORTS = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
  { name: '1440', width: 1440, height: 900 },
];
const shotDir = process.env.UI_FOUNDATION_SHOT_DIR
  ? path.join(process.env.UI_FOUNDATION_SHOT_DIR, 'director-dashboard')
  : '/tmp/alltrue-director-dashboard-shell-20260909';

const PAYMENT_NAVIGATION_ALERTS = [
  {
    id: 6101, student_id: 9101, student_class_id: 8101, student_name: '合成應收學生', subject: '數學',
    payment_status: 'unpaid', alert_type: 'unpaid', charge: 4200, paid_amount: 0, outstanding: 4200,
    schedule_mode: 'date', course_start_date: '2026-09-01', course_end_date: '2026-09-30', invoice_id: 91001,
  },
  {
    id: 6102, student_id: 9102, student_class_id: 8102, student_name: '合成部分入帳學生', subject: '英文',
    payment_status: 'partial', alert_type: 'unpaid', charge: 5600, paid_amount: 2000, outstanding: 3600,
    schedule_mode: 'count', remaining_sessions: 4, sessions_purchased: 16, invoice_id: 91002,
  },
  {
    id: 6103, student_id: 9103, student_class_id: 8103, student_name: '合成已回報學生', subject: '自然',
    payment_status: 'pending_report', alert_type: 'unpaid', charge: 3800, paid_amount: 3800, outstanding: 0,
    schedule_mode: 'date', latest_payment_report_id: 96103, invoice_id: 91003,
  },
  {
    id: 6104, student_id: 9104, student_class_id: 8104, student_name: '合成結案待查學生', subject: '國文',
    payment_status: 'pending_reconciliation', alert_type: 'pending_reconciliation', charge: 3800, paid_amount: 3800, outstanding: 0,
    schedule_mode: 'date', latest_payment_report_id: 96104, invoice_id: 91004,
  },
  {
    id: 6105, student_id: 9105, student_class_id: 8105, student_name: '合成續課學生', subject: '物理',
    payment_status: 'renew_needed', alert_type: 'low_sessions', charge: 0, paid_amount: 0, outstanding: 0,
    schedule_mode: 'count', remaining_sessions: 1, sessions_purchased: 8, invoice_id: 91005,
  },
];

const TRUST_DECISIONS = TRUST_CENTER.decisions;

async function openPilot(page, {
  mode = 'normal', viewport, pageName = 'director', paymentAlerts = [], trustCenter = null,
  pending = Promise.resolve(),
  textSize = 'standard', studentCourses = [], overlapGroups = [], unreadNotifications = 0, firstBranchWait = null,
}) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  await page.addInitScript(({ mode: initialMode, textSize: initialTextSize }) => {
    localStorage.setItem('alltrue_session', JSON.stringify({
      access_token: 'e2e-foundation-token',
      token: 'e2e-foundation-token',
      user: { id: 9001, role: 'director', name: 'E2E Director', must_change_password: false },
    }));
    localStorage.setItem('app_branch', '1');
    localStorage.setItem('alltrue_text_size', initialTextSize);
    sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
    localStorage.setItem('ui_foundation_mode', initialMode);
  }, { mode, textSize });

  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    const p = url.pathname;
    if (route.request().method() !== 'GET') {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true }) });
      return;
    }
    if (mode === 'loading') await pending;
    if (p.endsWith('/director/today-sessions')) {
      const branch = Number(url.searchParams.get('branch_id'));
      if (branch === 1 && firstBranchWait) await firstBranchWait;
      const session = { id: 901, student_class_id: 801, student_name: mode === 'long' ? '測試學生超長姓名驗證主任總覽折行內容' : '測試學生甲',
        teacher_name: '測試老師', start_time: '10:00', end_time: '11:00', status: 'scheduled', ended_unmarked: false, subject_name: '數學' };
      const preview = { ...session, id: null, student_class_id: 802, student_name: '預排學生', status: 'projected' };
      const data = mode === 'empty' || branch === 2 ? [] : mode === 'preview-only' ? [preview]
        : mode === 'unknown-status' ? [{ ...session, status: 'unknown' }]
        : mode === 'pending-change' ? [{ ...session, status: 'leave_requested' }]
        : mode === 'missing-sign-in' ? [{ ...session, status: 'completed', ended_unmarked: true }, preview]
        : mode === 'mixed' ? [session, { ...session, id: 903, student_class_id: 803, status: 'attended' }, preview] : [session];
      await route.fulfill({ json: mode === 'old-api' ? { data: [] } : {
        api_kind: 'director_today', completeness: 'full', branch_id: branch, date: ymdInTaipei(), data,
      } });
      return;
    }
    if (p.includes('/learning-records')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: mode === 'empty' ? [] : [{ id: 1001, status: 'pending', student_name: '測試學生甲' }] }) });
      return;
    }
    if (p.endsWith('/alerts/tuition')) {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(mode === 'payment-navigation' ? paymentAlerts : []),
      });
      return;
    }
    if (p.includes('/notifications')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [], unread_count: 0 }) });
      return;
    }
    if (p.endsWith('/action-inbox/count')) {
      await route.fulfill({ json: { notifications_unread: unreadNotifications } });
      return;
    }
    if (p.includes('/exception-workflows')) {
      const workflows = mode === 'empty' ? [] : [{
        id: 27,
        status: 'open',
        student: { name: mode === 'long' ? '測試學生超長姓名驗證主任工作佇列折行' : '測試學生甲' },
        class_session: { date: '2026-08-02', start_time: '10:00', end_time: '11:00' },
        payload: { reason: mode === 'long' ? '這是一段很長的請假原因，用來確認主任待辦動作不會被內容推到畫面外。' : '身體不適' },
        due_at: '2026-08-01T18:00:00+08:00',
      }];
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: workflows }) });
      return;
    }
    if (p.endsWith('/binding-requests/pending-count')) {
      await route.fulfill({ json: { pending: 0 } });
      return;
    }
    if (p.includes('/schedule-discrepancies/summary')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ pending: 0, acknowledged: 0, resolved: 0, withdrawn: 0 }) });
      return;
    }
    if (p.includes('/attendance/ended-sessions')) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ meta: { total: 0 } }) });
      return;
    }
    if (p.includes('/director/operations-trust')) {
      await route.fulfill({ json: { data: trustCenter ? { decision_center: trustCenter } : null } });
      return;
    }
    if (p.endsWith('/student-classes') && studentCourses.length) {
      const studentId = url.searchParams.get('student_id');
      const name = url.searchParams.get('name') || '';
      const data = studentCourses.filter(course => studentId ? String(course.student_id) === studentId : course.student_name.includes(name));
      await route.fulfill({ json: { data, current_page: 1, last_page: 1, total: data.length, page_by: 'student' } });
      return;
    }
    if (p.endsWith('/admin/duplicate-sessions/p2-review')) {
      await route.fulfill({ json: { data: { groups: overlapGroups, total: overlapGroups.length } } });
      return;
    }
    if (p.endsWith('/me')) {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          id: 9001,
          name: 'E2E Director',
          role: 'director',
          campuses: [1],
          must_change_password: false,
          capabilities: [],
        }),
      });
      return;
    }
    if (p.endsWith('/branches') || p.endsWith('/campuses')) {
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify([{ id: 1, name: '內湖分校', code: 'neihu' }]),
      });
      return;
    }
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: [] }) });
  });

  await page.goto(`/pilot-mount.html?page=${pageName}&mode=${mode}`);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1');
}

for (const viewport of [
  VIEWPORTS[0],
  { name: '402', width: 402, height: 874 },
  VIEWPORTS[3],
]) {
  test(`director trust actions explain the next step and open the chosen student @${viewport.name}`, async ({ page }) => {
    await openPilot(page, { viewport, pageName: 'app', trustCenter: TRUST_CENTER, textSize: 'large' });
    await expect(page.locator('.brand-idle-layer')).toBeHidden();
    const trust = page.getByRole('complementary', { name: '課表正確度' });
    await trust.locator('summary').first().press('Enter');
    const stranded = trust.locator('article').filter({ hasText: TRUST_DECISIONS[0].title });
    await expect(stranded.getByText(TRUST_DECISIONS[0].next_step, { exact: true })).toBeVisible({ timeout: 3000 });
    await expect(trust.getByText('今天有 1 件需要優先處理。', { exact: true })).toBeVisible();
    const dormant = trust.locator('article').filter({ hasText: TRUST_DECISIONS[2].title });
    await expect(dormant.getByText(TRUST_DECISIONS[2].next_step, { exact: true })).toBeVisible();
    await expect(dormant.getByRole('button', { name: '前往課程查找', exact: true })).toBeVisible();
    const openList = stranded.getByText('打開名單處理', { exact: true });
    await openList.press('Enter');
    await expect(trust).toBeVisible();
    await expect(stranded.getByRole('button', { name: TRUST_STUDENTS[0].student_name, exact: true })).toBeVisible();
    const secondStudent = stranded.getByRole('button', { name: TRUST_STUDENTS[1].student_name, exact: true });
    await expect(secondStudent).toBeVisible();
    const bounds = await secondStudent.boundingBox();
    expect(bounds.height).toBeGreaterThanOrEqual(44);
    expect(bounds.x + bounds.width).toBeLessThanOrEqual(viewport.width);
    expect(await trust.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    const { violations } = await new AxeBuilder({ page }).include('.director-workbench-v2__aside')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    fs.mkdirSync(shotDir, { recursive: true });
    await trust.screenshot({ path: path.join(shotDir, `trust-actions-${viewport.name}.png`) });
    await secondStudent.click();
    await expect(page.locator('#course-filter-student')).toHaveValue(TRUST_STUDENTS[1].student_name);
  });
}

// #6894: one lesson to book used to show as a red 45/100. Routine to-dos are counted, and the card names the course.
for (const viewport of [VIEWPORTS[0], VIEWPORTS[3]]) {
  test(`director sees a to-do count and the course to open, not a low score @${viewport.name}`, async ({ page }) => {
    const person = { student_class_id: 8130, student_id: 9130, student_name: '合成補排學生', subject_id: 2, subject_name: '數學', remaining_sessions: 3, why: '還有剩餘堂數，但沒有排未來的課' };
    const trustCenter = {
      score: 100, max: 100, status: 'green', critical_count: 0, warning_count: 2,
      headline: '有 2 件例行待辦：補排課或聯繫家長。不是資料出錯。',
      decisions: [
        { key: 'stranded_paid', severity: 'warning', target: 'course-mgmt', title: '3 堂還有剩餘，但沒有排未來的課', why: '還有堂數卻看不到下一堂課，家長可能會來問。', next_step: '補固定時段；暫時不上課就聯繫休眠。', action_label: '打開名單處理', has_drilldown: true, people_total: 1, people: [person] },
        { key: 'dormant_hold', severity: 'warning', target: 'course-mgmt', title: '1 位已付休眠要聯繫', why: '學生暫停上課但還有堂數，這是正常狀態，不是資料出錯；聯繫家長確認下一步即可。', next_step: '連絡家長：恢復上課、繼續暫停、或討論結案方向。', action_label: '打開聯繫名單', has_drilldown: true, people_total: 1, people: [{ ...person, why: '已付但近 14 天沒排課' }] },
      ],
    };
    await openPilot(page, { viewport, pageName: 'app', trustCenter, studentCourses: [{ id: 8130, student_id: 9130, student_name: person.student_name, subject: '數學' }] });
    await expect(page.locator('.brand-idle-layer')).toBeHidden();
    const trust = page.getByRole('complementary', { name: '課表正確度' });
    const count = trust.locator('summary strong').first();
    await expect(count).toHaveText('2 件待處理');
    await expect(trust).not.toContainText('/100');
    await expect(count).toHaveCSS('color', await trust.locator('summary').first().evaluate(element => getComputedStyle(element).color));
    await trust.locator('summary').first().press('Enter');
    const stranded = trust.locator('article').filter({ hasText: '合成補排學生（數學）：還有堂數，沒排未來的課' });
    const go = stranded.getByRole('button', { name: /合成補排學生/ });
    await expect(go).toContainText('數學 · 剩 3 堂');
    expect((await go.boundingBox()).height).toBeGreaterThanOrEqual(44);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    const { violations } = await new AxeBuilder({ page }).include('.director-workbench-v2__aside')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.map(({ id, nodes }) => [id, nodes.map(node => node.target)])).toEqual([]);
    fs.mkdirSync(shotDir, { recursive: true });
    await trust.screenshot({ path: path.join(shotDir, `trust-todo-count-${viewport.name}.png`) });
    await go.click();
    await expect(page.locator('#course-filter-student')).toHaveValue(person.student_name);
  });
}

test('director can open overlap review with or without choosing a student', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], pageName: 'app', trustCenter: TRUST_CENTER });
  await expect(page.locator('.brand-idle-layer')).toBeHidden();
  const trust = page.getByRole('complementary', { name: '課表正確度' });
  const overlaps = trust.locator('article').filter({ hasText: TRUST_DECISIONS[1].title });
  await trust.locator('summary').first().press('Enter');
  await overlaps.getByText('查看學生名單', { exact: true }).press('Enter');
  await overlaps.getByRole('button', { name: TRUST_STUDENTS[1].student_name, exact: true }).click();
  await expect(page.getByRole('heading', { name: '重複課程審核', exact: true })).toBeVisible();
  await expect(page.locator('.dsr-focus-banner')).toContainText(TRUST_STUDENTS[1].student_name);

  await page.getByRole('navigation').getByRole('button', { name: /儀表板/ }).click();
  await overlaps.getByRole('button', { name: '去審核重疊課', exact: true }).click();
  await expect(page.getByRole('heading', { name: '重複課程審核', exact: true })).toBeVisible();
  await expect(page.locator('.dsr-focus-banner')).toHaveCount(0);
});

test('director trust actions distinguish identical student names on both destination pages', async ({ page }) => {
  const students = TRUST_STUDENTS.map(person => ({ ...person, student_name: '合成同名' }));
  const second = students[1];
  const contacts = [...students, { student_id: 9130, student_class_id: 8130, student_name: '合成同名其他人' }];
  const studentCourses = contacts.map(person => ({
    ...person, id: person.student_class_id, subject: 'Math', subject_name: '數學', teacher_name: '合成測試老師',
    class_type: 'one_on_one', status: 'active', first_class_date: '2026-11-01', remaining_sessions: 4,
  }));
  const overlapGroups = contacts.map((person, i) => ({
    id: `synthetic-${person.student_id}`, student_id: person.student_id, student_name: person.student_name,
    session_date: `2026-11-0${i + 1}`, start_time: `1${i}:00`, sides: [],
  }));
  const trustCenter = { ...TRUST_CENTER, decisions: TRUST_DECISIONS.map(decision => (
    decision.people.length ? { ...decision, people: students } : decision
  )) };
  await openPilot(page, { viewport: VIEWPORTS[0], pageName: 'app', trustCenter, studentCourses, overlapGroups });
  const trust = page.getByRole('complementary', { name: '課表正確度' });
  await trust.locator('summary').first().press('Enter');
  const stranded = trust.locator('article').filter({ hasText: TRUST_DECISIONS[0].title });
  const dormant = trust.locator('article').filter({ hasText: TRUST_DECISIONS[2].title });
  await stranded.getByText('打開名單處理', { exact: true }).press('Enter');
  await expect(stranded.getByRole('button', { name: '合成同名（課程 008110）', exact: true })).toBeVisible();
  const secondCourse = stranded.getByRole('button', { name: '合成同名（課程 008120）', exact: true });
  const courseRequest = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/student-classes'));
  await secondCourse.click();
  const courseScope = new URL((await courseRequest).url()).searchParams;
  expect(courseScope.get('student_id')).toBe(String(second.student_id));
  expect(courseScope.get('branch_id')).toBe('1');
  const courseIds = page.locator('.course-row[data-contract-id]');
  await expect(courseIds).toHaveCount(1);
  await expect(courseIds.first()).toHaveAttribute('data-contract-id', String(second.student_class_id));

  const backToDashboard = page.getByRole('navigation').getByRole('button', { name: /儀表板/ });
  await backToDashboard.click();
  const generalRequest = page.waitForRequest(request => new URL(request.url()).pathname.endsWith('/student-classes'));
  await dormant.getByRole('button', { name: '前往課程查找', exact: true }).click();
  const generalScope = new URL((await generalRequest).url()).searchParams;
  expect(generalScope.get('student_id')).toBeNull();
  expect(generalScope.get('branch_id')).toBe('1');
  await expect(page.getByLabel('搜尋學生', { exact: true })).toHaveValue('');
  await expect(courseIds).toHaveCount(3);

  await backToDashboard.click();
  await secondCourse.click();
  await expect(courseIds).toHaveCount(1);
  await expect(courseIds.first()).toHaveAttribute('data-contract-id', String(second.student_class_id));
  await page.getByLabel('搜尋學生', { exact: true }).fill('合成同名其他人');
  await expect(courseIds.first()).toHaveAttribute('data-contract-id', '8130');

  await backToDashboard.click();
  const overlaps = trust.locator('article').filter({ hasText: TRUST_DECISIONS[1].title });
  await overlaps.getByText('查看學生名單', { exact: true }).press('Enter');
  await overlaps.getByRole('button', { name: '合成同名（課程 008120）', exact: true }).click();
  const cards = page.locator('.dsr-mcard:visible');
  await expect(cards).toHaveCount(1);
  await expect(cards.first()).toContainText('11:00');
  await page.getByRole('button', { name: '顯示全部', exact: true }).click();
  await expect(cards).toHaveCount(3);
});

for (const viewport of [VIEWPORTS[0], VIEWPORTS.at(-1)]) {
  test(`director separates operational shortcuts from on-demand analysis @${viewport.name}`, async ({ page }) => {
    const fillRateRequests = [];
    page.on('request', (request) => {
      const url = new URL(request.url());
      if (url.pathname.endsWith('/teacher-learning-fill-rates')) fillRateRequests.push(url);
    });
    await openPilot(page, { viewport });
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    const workspace = page.getByRole('tabpanel', { name: '完整營運', exact: true });
    const workflows = workspace.locator('.director-secondary-tools');
    const analysis = workspace.locator('.director-analysis');
    await workflows.locator('summary').press('Enter');
    for (const label of ['收款與核帳', '新增排課', '調課／代課']) {
      await expect(workflows.getByText(label, { exact: true })).toBeVisible();
    }
    await expect(workflows.getByRole('region', { name: '老師評量完成率' })).toHaveCount(0);
    expect(fillRateRequests).toHaveLength(0);
    await expect(workspace.getByRole('heading', { name: '今日課表', exact: true })).toBeVisible();
    await expect(workspace.getByRole('heading', { name: '繳費與續課', exact: true })).toBeVisible();

    await analysis.locator('summary').press('Enter');
    await expect(analysis.getByRole('region', { name: '老師評量完成率' })).toBeVisible();
    await expect.poll(() => fillRateRequests.length).toBe(1);
    expect(fillRateRequests[0].searchParams.get('branch_id')).toBe('1');
    expect(await workspace.evaluate((el) => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await analysis.locator('summary').press('Space');
    await expect(analysis.getByRole('region', { name: '老師評量完成率' })).toBeHidden();
    // The native details element hides immediately. Vue unmounts on the later toggle event.
    await expect(analysis.locator('.director-analysis__body')).toHaveCount(0);
    await expect(workflows.getByText('收款與核帳', { exact: true })).toBeVisible();

    await analysis.locator('summary').press('Enter');
    await expect.poll(() => fillRateRequests.length).toBe(2);
    await page.getByRole('tab', { name: '今天', exact: true }).click();
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    await expect(analysis).toHaveJSProperty('open', false);
    await expect(analysis.getByRole('region', { name: '老師評量完成率' })).toHaveCount(0);
    expect(fillRateRequests).toHaveLength(2);
  });
}

for (const viewport of VIEWPORTS) {
  test(`director dashboard shell @${viewport.name}`, async ({ page }) => {
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));
    await openPilot(page, { viewport });

    await expect(page.getByRole('heading', { name: '今天', exact: true })).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: '重新整理', exact: true })).toBeVisible();
    await expect(page.getByRole('tab', { name: '今天', exact: true })).toHaveAttribute('aria-selected', 'true');
    await expect(page.getByRole('button', { name: /家長請假/ }).first()).toBeVisible();

    const controls = await page.locator('.director-workbench-v2 button:visible').evaluateAll((buttons) => buttons.map((button) => {
      const rect = button.getBoundingClientRect();
      return { label: button.getAttribute('aria-label') || button.textContent?.trim(), width: rect.width, height: rect.height };
    }));
    expect(controls.every((control) => control.width > 0 && control.height >= 44), JSON.stringify(controls)).toBeTruthy();

    const layout = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
    }));
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);

    await page.getByRole('button', { name: /家長請假/ }).first().click();
    await expect(page.getByText('家長請假', { exact: true })).toBeVisible();
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    await expect(page.locator('.director-workbench-v2__full')).toBeVisible();
    await page.getByRole('tab', { name: '今天', exact: true }).click();
    await expect(page.locator('.director-workbench-v2__focus')).toBeVisible();

    fs.mkdirSync(shotDir, { recursive: true });
    await page.locator('.director-workbench-v2').screenshot({ path: path.join(shotDir, `after-${viewport.name}.png`) });
    expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
    expect(failedRequests, failedRequests.join('\n')).toEqual([]);
  });
}

for (const viewport of [VIEWPORTS[0], { name: '402', width: 402, height: 874 }]) {
  test(`director workbench tabs fit at large text @${viewport.width}`, async ({ page }) => {
    await openPilot(page, { pageName: 'app', viewport });
    const workbench = page.getByRole('main', { name: '主任總覽' });
    await expect(page.getByRole('main')).toHaveCount(1);
    await workbench.getByRole('radio', { name: '大', exact: true }).click();
    await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');

    const tabs = workbench.getByRole('tablist', { name: '總覽檢視模式' });
    await expect(tabs).toBeVisible();
    const gutter = await tabs.evaluate((element) => element.getBoundingClientRect().left);
    expect(gutter).toBe(16);
    for (const name of ['完整營運', '今天']) {
      const tab = tabs.getByRole('tab', { name, exact: true });
      await expect(tab).toBeInViewport();
      const target = await tab.evaluate((element) => element.getBoundingClientRect().toJSON());
      expect(target.height).toBeGreaterThanOrEqual(44);
      expect(target.width).toBeGreaterThanOrEqual(44);
      expect(target.left).toBeGreaterThanOrEqual(0);
      expect(target.right).toBeLessThanOrEqual(viewport.width);

      await tab.click();
      await expect(tab).toHaveAttribute('aria-selected', 'true');
      const panel = workbench.getByRole('tabpanel', { name, exact: true });
      await expect(panel).toBeVisible();
      expect(await panel.evaluate((element) => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
      expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width);
    }
  });
}

test('director shows queue counts once and keeps the notification action', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], pageName: 'app', unreadNotifications: 4 });
  const workbench = page.getByRole('main', { name: '主任總覽' });
  const queue = workbench.locator('.director-task-list');
  const notifications = queue.getByRole('button', { name: /新通知/ });
  await expect(notifications).toContainText('4');
  await expect(workbench.getByTestId('kpi-notifications')).toHaveCount(0);
  await expect(queue.getByRole('button', { name: /評量要審/ })).toContainText('1');
  const evaluations = workbench.getByTestId('kpi-evals');
  await expect(evaluations.getByRole('button', { name: /評量要審/ })).toBeVisible();
  await expect(evaluations.locator('.director-num')).toHaveCount(0);

  await notifications.click();
  await expect(page.getByRole('heading', { name: '主任收件匣' })).toBeVisible();
});

for (const viewport of [VIEWPORTS[0], VIEWPORTS[3]]) {
  test('today preview separates tentative lessons from attendance @' + viewport.name, async ({ page }) => {
    const reads = [];
    page.on('request', req => {
      const { pathname, search } = new URL(req.url());
      if (/\/(today-sessions|class-sessions|schedules)(\/|$)/.test(pathname)) reads.push(pathname + search);
    });
    await openPilot(page, { viewport, mode: 'mixed' });
    await expect(page.getByTestId('hero-marked')).toContainText('還有 1 堂沒點名');
    await expect(page.getByTestId('hero-marked')).toContainText('1 堂預排待核對');
    const hero = page.getByTestId('director-hero');
    await expect(hero.getByText('點名已處理 1 / 2', { exact: true })).toBeVisible();
    const progress = hero.getByRole('progressbar', { name: '正式點名進度' });
    await expect(progress).toHaveAttribute('aria-valuetext', '正式 2 堂，已處理 1 堂');
    await expect(progress).toHaveAttribute('aria-valuenow', '1');
    await expect(progress).toHaveAttribute('aria-valuemax', '2');
    await page.getByRole('tab', { name: '完整營運', exact: true }).click();
    await expect(page.getByText('預排學生', { exact: true })).toBeVisible();
    await expect(page.getByText('預排待核對', { exact: true })).toBeVisible();
    expect(reads).toEqual(['/api/v1/director/today-sessions?branch_id=1']);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
  });
}

test('a lesson marked completed without a live sign-in still needs attention after it ends', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'missing-sign-in' });
  const hero = page.getByTestId('director-hero');
  await expect(hero.getByText('點名已處理 0 / 1', { exact: true })).toBeVisible();
  await expect(hero.getByTestId('hero-marked')).toContainText('還有 1 堂沒點名，其中 1 堂已結束待補登');
  await expect(hero.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '0');
  await expect(hero.getByRole('button', { name: '去點名' })).toBeVisible();
});

test('today preview cannot turn a missing real lesson into completed attendance', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'preview-only' });
  await expect(page.getByTestId('hero-marked')).toHaveText('1 堂預排待核對');
  await expect(page.getByTestId('director-hero').getByRole('progressbar')).toHaveCount(0);
  await expect(page.getByRole('button', { name: '查看點名', exact: true })).toBeVisible();
});

test('today preview refuses to treat an unknown status as attendance', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'unknown-status' });
  await expect(page.getByTestId('hero-marked')).toHaveText('今日課表暫時無法載入');
});

test('today preview never counts a pending leave as marked attendance', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'pending-change' });
  await expect(page.getByTestId('hero-marked')).toHaveText('1 堂請假申請中');
  await expect(page.getByTestId('director-hero').getByRole('progressbar')).toHaveCount(0);
  await expect(page.getByTestId('director-hero')).not.toContainText('0 / 0');
});

test('today preview on an older server never reports a false empty day', async ({ page }) => {
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'old-api' });
  await expect(page.getByTestId('hero-marked')).toHaveText('今日課表暫時無法載入');
  await page.getByRole('tab', { name: '完整營運', exact: true }).click();
  await expect(page.getByText('今日課表暫時無法載入', { exact: true })).toBeVisible();
  await expect(page.getByText('今天沒有課程。', { exact: true })).toHaveCount(0);
});

test('today preview ignores a previous campus response arriving after a switch', async ({ page }) => {
  // Simulate a transport that delivers an already-started reply despite abort.
  // Keep the old response assertion so this exercises the scope check itself.
  await page.addInitScript(() => {
    const request = window.fetch.bind(window);
    window.fetch = (url, init) => String(url).endsWith('/director/today-sessions?branch_id=1')
      ? request(url, { ...init, signal: undefined })
      : request(url, init);
  });
  let release;
  const firstBranchWait = new Promise(resolve => { release = resolve; });
  const first = '**/director/today-sessions?branch_id=1';
  const started = page.waitForRequest(first);
  await openPilot(page, { viewport: VIEWPORTS[0], mode: 'day-switch', firstBranchWait });
  await started;
  await page.getByRole('button', { name: '切換至分校二' }).click();
  await expect(page.getByTestId('hero-marked')).toHaveText('今天沒有課');
  await expect(page.getByTestId('director-hero').getByRole('progressbar')).toHaveCount(0);
  const finished = page.waitForResponse(first);
  release();
  await (await finished).finished();
  await page.getByRole('tab', { name: '完整營運', exact: true }).click();
  await expect(page.getByText('今天沒有課程。', { exact: true })).toBeVisible();
  await expect(page.getByRole('region', { name: '今日課表', exact: true })).not.toContainText('測試學生甲');
});

test('director dashboard shell exposes loading state', async ({ page }) => {
  const loading = page.locator('.director-task-list[aria-label="正在載入今日待辦"]');
  await whileResponsesPaused(async pending => {
    await openPilot(page, { mode: 'loading', viewport: VIEWPORTS[0], pending });
    await expect(page.getByRole('button', { name: '重新整理', exact: true })).toHaveAttribute('aria-busy', 'true');
    await expect(loading).toBeVisible();
  });
  await expect(loading).toHaveCount(0);
});

test('the director task and review page agree on the same nested P2 response', async ({ page }) => {
  const overlapGroups = [1, 2].map(id => ({
    id: 'pending-overlap-' + id, student_id: 100 + id, student_name: '待核對學生' + id,
    session_date: '2026-11-02', start_time: '15:00', sides: [],
  }));
  await openPilot(page, { mode: 'empty', pageName: 'app', viewport: VIEWPORTS[0], overlapGroups });
  const task = page.getByRole('button', { name: /重疊的課要審/ });
  await expect(task).toBeVisible();
  await expect(task.locator('.director-task__count')).toHaveText('2');
  await expect(page.getByText('今天沒有需要主任處理的事', { exact: true })).toHaveCount(0);
  await task.focus();
  await task.press('Enter');
  await expect(page.getByRole('heading', { name: '重複課程審核', exact: true })).toBeVisible();
  const names = page.locator('.dsr-mobile .dsr-student-name');
  await expect(names.first()).toBeVisible();
  await expect(names).toHaveText(overlapGroups.map(group => group.student_name));
});

test('director dashboard shell exposes empty state without overflow', async ({ page }) => {
  await openPilot(page, { mode: 'empty', viewport: VIEWPORTS[1] });
  await expect(page.getByText('今天沒有需要主任處理的事', { exact: true })).toBeVisible({ timeout: 10_000 });
  await expect(page.getByTestId('kpi-notifications').getByRole('button', { name: /新通知/ })).toBeVisible();
  await expect(page.getByTestId('kpi-evals')).toContainText(/0\s*份/);
  await page.getByRole('tab', { name: '完整營運', exact: true }).click();
  await expect(page.locator('.director-workbench-v2__full')).toBeVisible();
  await expect(page.getByText('目前沒有待審核評量。', { exact: true })).toBeVisible();
  const layout = await page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
  expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
});

for (const viewport of [VIEWPORTS[0], VIEWPORTS[4]]) {
  test(`payment alert rows preserve App navigation context @${viewport.name}`, async ({ page }) => {
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => {
      if (message.type() === 'error') consoleErrors.push(`${message.text()} @ ${message.location().url}`);
    });
    page.on('requestfailed', (request) => isFontCdn(request) || failedRequests.push(`${request.method()} ${request.url()}`));

    await openPilot(page, { mode: 'payment-navigation', pageName: 'app', viewport, paymentAlerts: PAYMENT_NAVIGATION_ALERTS });

    const navigationCases = [
      // F-5-1 / v3: each link lands on the matching 帳單 chip (default 要處理, 待確認入帳, renewal = 要開帳單) with the contract's drawer open.
      { student: '合成應收學生', chip: '要處理' },
      { student: '合成部分入帳學生', chip: '要處理' },
      { student: '合成已回報學生', chip: '待確認入帳' },
      { student: '合成結案待查學生', chip: '要處理' },
      { student: '合成續課學生', chip: '要開帳單' },
    ];

    for (const [index, navigationCase] of navigationCases.entries()) {
      if (index > 0) {
        // Follow the same session back. A reload would hide stale selection and KeepAlive issues.
        await page.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
        await expect(page.locator('.ledger-modal')).toBeHidden();
        await page.getByRole('button', { name: '回到主任今日工作', exact: true }).click();
      }
      await expect(page.getByRole('heading', { name: '今天', exact: true })).toBeVisible({ timeout: 10_000 });
      await page.getByRole('tab', { name: '完整營運', exact: true }).click();
      const paymentRow = page.locator('#payments-sec .director-payment-row').filter({ hasText: navigationCase.student });
      await expect(paymentRow).toBeVisible();
      await paymentRow.getByRole('button', { name: '前往帳務中心', exact: true }).click();

      // The ledger is a modal Sheet, so the page behind it is aria-hidden: look the heading up with includeHidden.
      await expect(page.getByRole('heading', { name: '帳務中心', exact: true, includeHidden: true })).toBeVisible();
      await expect(page.locator('.bl__chip.is-on')).toContainText(navigationCase.chip);
      await expect(page.locator('.tc-focus-context')).toContainText(navigationCase.student);
      await expect(page.locator('.ledger-modal')).toBeVisible();
    }

    expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
    expect(failedRequests, failedRequests.join('\n')).toEqual([]);
    const layout = await page.evaluate(() => ({
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
    }));
    expect(layout.scrollWidth).toBeLessThanOrEqual(layout.clientWidth);
  });
}
