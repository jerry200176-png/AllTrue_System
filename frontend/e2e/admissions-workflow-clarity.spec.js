// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.ADMISSIONS_SHOT_DIR || path.resolve(__dirname, '../../docs/design/evidence/admissions-clarity');
const viewports = [
  { name: 'mobile-390', width: 390, height: 844 },
  { name: 'tablet-768', width: 768, height: 1024 },
  { name: 'desktop-1280', width: 1280, height: 800 },
];

const makeInq = (id, status, student_name, subject, owner_name, follow_up_at, next_action, extra = {}) => ({
  id, campus_id: 1, status, student_name, parent_phone: '******5678', subject, owner_id: owner_name ? 9001 : null, owner_name: owner_name || null,
  follow_up_at, next_action, last_action_at: '2026-09-07T08:00:00Z', created_at: '2026-09-07T08:00:00Z', ...extra,
});
const MOCK_INQUIRIES = [
  makeInq(101, 'new', '王***', 'Math', null, null, 'claim'),
  makeInq(102, 'contacted', '林***', 'English', 'E2E Director', '2026-09-07', 'schedule_trial'),
  makeInq(103, 'contacted', '陳***', 'Physics', 'E2E Director', '2026-09-01', 'schedule_trial'),
  makeInq(104, 'trial_scheduled', '張***', 'Science', 'E2E Director', null, 'record_result', { trial_student_class_id: 501 }),
  makeInq(105, 'trial_completed', '李***', 'Chinese', 'E2E Director', null, 'enroll', { trial_student_class_id: 502, trial_result: 'attended' }),
  makeInq(106, 'trial_completed', '黃***', 'Social', 'E2E Director', null, 'mark_lost', { trial_student_class_id: 503, trial_result: 'no_show' }),
  makeInq(107, 'enrolled', '周***', 'Math', 'E2E Director', null, 'done', { trial_student_class_id: 504, enrolled_student_class_id: 601 }),
  makeInq(108, 'lost', '孫***', 'Biology', 'E2E Director', null, 'done'),
  makeInq(109, 'new', '歐陽長名測試學員超長名稱驗證不爆版', 'Chemistry', null, null, 'claim'),
];

function getMockDetail(id) {
  const item = MOCK_INQUIRIES.find(i => i.id === Number(id)) || MOCK_INQUIRIES[0];
  return {
    ...item, student_name: item.student_name.replace(/\*/g, '明'), parent_name: '家長家長', parent_phone: '0912-345-678', grade: 'J1', school_name: '大安國中',
    preferred_slots: ['平日晚上', '週六下午'], public_notes: item.id === 109 ? '長備註說明文字測試手機排版。'.repeat(20) : '希望加強數學',
    staff_notes: item.status === 'contacted' ? '已與家長電訪確認時段' : '',
    history: [{ event_type: 'admission_inquiry.submit', outcome: 'success', reason_code: 'submit', occurred_at: '2026-09-07T08:00:00Z' }],
  };
}

async function installAdmissionsMock(page, { empty = false } = {}) {
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url()), p = url.pathname, method = route.request().method();
    if (p.includes('/branches') || p.includes('/branch')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 1, name: '大安分校' }, { id: 2, name: '木柵分校' }]) });
    }
    if (p.includes('/teachers')) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 10, name: '林立文 老師' }, { id: 11, name: '張雅婷 老師' }]) });
    }
    if (p.endsWith('/admission-inquiries') && method === 'GET') {
      const sf = url.searchParams.get('status');
      let data = empty ? [] : MOCK_INQUIRIES;
      if (sf) data = data.filter(i => i.status === sf);
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data, current_page: 1, last_page: 1, per_page: 50, total: data.length }) });
    }
    const detailMatch = p.match(/\/admission-inquiries\/(\d+)$/);
    if (detailMatch && method === 'GET') {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(getMockDetail(detailMatch[1])) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'ok' }) });
  });
}

test.describe('Admissions Workflow Clarity Browser Verification', () => {
  test('an upright iPad beside the open menu shows the whole trial form (#6951)', async ({ page }) => {
    await page.setViewportSize({ width: 834, height: 1194 });
    await installAdmissionsMock(page);
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    await page.addStyleTag({ content: 'body { padding-left: 250px; box-sizing: border-box; }' }); // the open menu
    await page.locator('.admission-queue-item').nth(1).click();
    const end = page.getByLabel('結束時間');
    await expect(end).toBeVisible();
    const cut = await page.locator('.admission-detail').evaluate(card => {
      const edge = Math.min(card.getBoundingClientRect().right, innerWidth);
      return [...card.querySelectorAll('input, select, button, textarea')].filter(el => el.getBoundingClientRect().right > edge).length;
    });
    expect(cut).toBe(0);
    if (process.env.ADMISSIONS_SHOT_DIR) await page.screenshot({ path: path.join(outDir, 'trial-form-ipad-834.png') });
  });

  test('jump directly to an overdue inquiry without opening unrelated details or writing', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.clock.setFixedTime(new Date('2026-12-14T00:00:00+08:00'));
    const requests = [];
    const writes = [];
    function lead(id) {
      return { id, campus_id: 1, status: 'new', student_name: id === 1 ? '到期案例' : '後續案例' + id,
        parent_phone: '******1234', subject: 'Math', owner_id: null, next_action: 'claim',
        follow_up_at: id === 1 ? '2026-12-13T16:00:00Z' : '2026-12-15', history: [], preferred_slots: [] };
    }
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      if (request.method() !== 'GET') {
        writes.push(request.method());
        return route.fulfill({ status: 409, json: {} });
      }
      const url = new URL(request.url());
      const p = url.pathname;
      if (p.endsWith('/admission-inquiries')) {
        const work = url.searchParams.get('work') || '';
        requests.push([work, url.searchParams.get('page') || '1']);
        const data = work === 'due' ? [lead(1)] : Array.from({ length: 50 }, (_, i) => lead(151 - i));
        return route.fulfill({ json: {
          data, current_page: 1, last_page: work === 'due' ? 1 : 4, per_page: 50, total: work === 'due' ? 1 : 151,
          summary: { due: 1, unclaimed: 151, this_week: 8 }, work_filter: work, follow_up_through: '2026-12-14',
        } });
      }
      if (p.includes('/admission-inquiries/')) {
        const id = Number(p.split('/').at(-1));
        requests.push(id);
        return route.fulfill({ json: lead(id) });
      }
      return route.fulfill({ json: p.endsWith('/teachers') ? [] : { data: [] } });
    });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    const title = page.locator('.admission-detail h2');
    await expect(title).toContainText('後續案例151');
    const today = page.getByRole('button', { name: '1 筆需盡速聯絡' });
    await today.click();
    await expect(title).toContainText('到期案例');
    await expect(today).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('.admission-rows button')).toBeFocused();
    await expect(page.locator('.admission-rows .today')).toHaveText('今日需追蹤');
    expect(requests).toEqual([['', '1'], 151, ['due', '1'], 1]);
    expect(writes).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  });


  test.beforeAll(async () => {
    if (!fs.existsSync(outDir)) fs.mkdirSync(outDir, { recursive: true });
  });

  test('Zero inquiries state renders clear workflow guide and actions across all 3 viewports', async ({ page }) => {
    await installAdmissionsMock(page, { empty: true });
    for (const vp of viewports) {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.goto('http://127.0.0.1:5177/pilot-mount.html?page=admissions&mode=empty&branch=1');
      await page.waitForSelector('.admission-empty');

      await expect(page.getByRole('heading', { name: '新生問班', exact: true })).toBeVisible();
      await expect(page.locator('.admission-empty h2')).toHaveText('目前沒有新詢問');
      await expect(page.locator('.admission-empty-flow')).toBeVisible();
      await expect(page.locator('.admission-flow-step').nth(0)).toContainText('家長送出需求');
      await expect(page.locator('.admission-flow-step').nth(1)).toContainText('主任電訪確認');
      await expect(page.locator('.admission-flow-step').nth(2)).toContainText('安排體驗試聽');
      await expect(page.locator('.admission-flow-step').nth(3)).toContainText('試聽轉正報名');
      await expect(page.locator('.admission-empty-actions').getByRole('button', { name: '複製大安分校問班連結' })).toBeVisible();
      await expect(page.locator('.admission-empty-actions').getByRole('button', { name: '查看公開問班表單' })).toBeVisible();
      await expect(page.locator('.admission-empty-hint-card')).toContainText('家長若透過 LINE、電話或現場來訪？');

      const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2);
      expect(overflow).toBe(true);
      await page.screenshot({ path: path.join(outDir, `empty-state-${vp.name}.png`), fullPage: true });
    }
  });

  test('Populated queue renders urgency badges, pipeline stepper, and stage CTAs across viewports', async ({ page }) => {
    await installAdmissionsMock(page, { empty: false });
    for (const vp of viewports) {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      await page.goto('http://127.0.0.1:5177/pilot-mount.html?page=admissions');
      await page.waitForSelector('.admission-staff-grid');

      await expect(page.locator('.admission-queue-item')).toHaveCount(9);
      await expect(page.locator('.admission-queue-item').nth(0)).toContainText('王***');
      await expect(page.locator('.admission-queue-item').nth(0)).toContainText('******5678');
      await expect(page.locator('.admission-stat-chip.urgent')).toContainText('需盡速聯絡');
      await expect(page.locator('.admission-stat-chip.unassigned')).toContainText('待認領');

      await expect(page.locator('.admission-pipeline-wrapper')).toBeVisible();
      await expect(page.locator('.admission-pipeline-node').nth(0)).toHaveClass(/current/);
      await expect(page.locator('.admission-direct-trial-toggle')).toBeVisible();

      await page.locator('.admission-queue-item').nth(1).click();
      await expect(page.locator('.admission-pipeline-wrapper')).toBeVisible();
      await expect(page.locator('.admission-pipeline-node').nth(1)).toHaveClass(/current/);
      const progress = page.getByRole('list', { name: '招生進度' });
      await expect(progress.getByRole('listitem')).toHaveCount(5);
      await expect(progress.locator('[aria-current="step"]')).toContainText('已聯絡');
      expect(await progress.evaluate(node => node.scrollWidth <= node.clientWidth)).toBe(true);
      await expect(page.getByRole('combobox', { name: '試聽老師' })).toBeVisible();
      await expect(page.locator('.admission-action-buttons').getByRole('button', { name: '建立試聽（帶入學生資料）' })).toBeVisible();

      await page.locator('.admission-queue-item').nth(3).click();
      await expect(page.locator('.admission-pipeline-node').nth(2)).toHaveClass(/current/);
      await expect(page.locator('.admission-action-buttons').getByRole('button', { name: '儲存結果' })).toBeVisible();

      await expect(page.getByRole('combobox', { name: '試聽結果' })).toBeVisible();
      await expect(page.locator('.admission-queue-item').nth(5)).toContainText('下一步：標為暫不繼續');
      await expect(page.getByRole('button', { name: '標為暫不繼續', exact: true })).toHaveCount(0);
      await page.locator('.admission-queue-item').nth(4).click();
      await expect(page.locator('.admission-pipeline-node').nth(3)).toHaveClass(/current/);
      await expect(page.locator('.admission-action-buttons').getByRole('button', { name: '轉正式報名' })).toBeVisible();

      await page.locator('.admission-queue-item').nth(5).click();
      await expect(page.locator('.admission-action-content')).toContainText('未到');
      await expect(page.getByRole('button', { name: '轉正式報名', exact: true })).toHaveCount(0);
      await expect(page.locator('.admission-action-buttons').getByRole('button', { name: '標為暫不繼續' })).toBeVisible();

      await page.locator('.admission-queue-item').nth(6).click();
      await expect(page.locator('.admission-pipeline-node').nth(4)).toHaveClass(/current/);
      await expect(page.locator('.admission-detail').getByText('已連結正式課程')).toBeVisible();
      await expect(page.locator('.admission-action-box')).toHaveCount(0);

      await page.locator('.admission-queue-item').nth(7).click();
      await expect(page.locator('.admission-detail').getByText('此詢問已結案（暫不繼續）')).toBeVisible();
      await expect(page.locator('.admission-action-box')).toHaveCount(0);

      await page.locator('.admission-queue-item').nth(8).click();
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2);
      expect(overflow).toBe(true);
      await page.screenshot({ path: path.join(outDir, `populated-queue-${vp.name}.png`), fullPage: true });
    }
  });

  test('populated trial booking keeps overdue labels and all five steps accessible', async ({ page }) => {
    await installAdmissionsMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/pilot-mount.html?page=admissions&branch=1');
    await page.locator('.admission-queue-item').nth(2).click();
    await expect(page.getByRole('combobox', { name: '試聽老師' })).toBeVisible();
    await expect(page.locator('.admission-detail .admission-badge.overdue')).toBeVisible();
    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
    expect(violations.filter(v => ['serious', 'critical'].includes(v.impact ?? '')).map(v => v.id)).toEqual([]);
  });

  for (const dropped of [false, true]) {
    test('enrolls with one write ' + (dropped ? 'after a lost response on mobile' : 'on desktop'), async ({ page }) => {
      const writes = [];
      const saved = { ...getMockDetail(105), status: 'enrolled', enrolled_student_class_id: 711, next_action: 'done' };
      await installAdmissionsMock(page);
      await page.route('**/api/v1/**', async route => {
        const req = route.request();
        const path = new URL(req.url()).pathname.split('/api/v1/')[1];
        if (req.method() === 'POST') {
          writes.push([path, req.postDataJSON()]);
          if (path !== 'student-classes/502/convert-trial') return route.fulfill({ status: 422, json: {} });
          if (dropped) return route.abort('failed');
          return route.fulfill({ status: 201, json: {
            new_course: { id: 711 }, admission_inquiry: { id: 105, status: 'enrolled', student_class_id: 711 },
          } });
        }
        if (writes.length && path === 'admission-inquiries/105') return route.fulfill({ json: saved });
        if (writes.length && path === 'admission-inquiries') {
          return route.fulfill({ json: { current_page: 1, last_page: 1, total: 1, data: [saved] } });
        }
        return route.fallback();
      });
      await page.setViewportSize({ width: dropped ? 390 : 1280, height: 844 });
      await page.goto('/pilot-mount.html?page=admissions&branch=1');
      await page.locator('.admission-queue-item').nth(4).click();
      await page.getByLabel('正式開課日').fill('2026-12-19');
      await page.getByRole('button', { name: '轉正式報名', exact: true }).click();
      await expect(page.locator('.admission-detail')).toContainText('已連結正式課程');
      await expect(page.getByRole('alert')).toHaveCount(0);
      expect(writes).toEqual([['student-classes/502/convert-trial', {
        sessions: 8, start_date: '2026-12-19', class_type: 'one_on_one', admission_inquiry_id: 105,
      }]]);
    });
  }

  test('Public link copy feedback works and copies expected campus-specific route', async ({ page, context }) => {
    await installAdmissionsMock(page, { empty: true });
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.goto('http://127.0.0.1:5177/pilot-mount.html?page=admissions&mode=empty&branch=1');
    await page.waitForSelector('.admission-empty');

    const copyBtn = page.locator('.admission-empty-actions').getByRole('button', { name: '複製大安分校問班連結' });
    await copyBtn.click();
    await expect(page.locator('.admission-empty-actions').getByRole('button', { name: '已複製大安分校問班連結' })).toBeVisible();

    const clipboardText = await page.evaluate(() => navigator.clipboard.readText());
    expect(clipboardText).toContain('#/admissions?branch=1');
    expect(clipboardText).not.toContain('token');
    expect(clipboardText).not.toContain('jwt');
    expect(clipboardText).not.toContain('director');
  });

  test('Standalone public page consumes branch context and preselects campus', async ({ page }) => {
    await installAdmissionsMock(page, { empty: true });

    await page.goto('http://127.0.0.1:5177/pilot-mount.html?page=admissions&mode=public&branch=2#/admissions?branch=2');
    await page.waitForSelector('#admission-campus');
    await expect(page.locator('#admission-campus')).toHaveValue('2');
    await expect(page.locator('.admission-branch-preset-hint')).toContainText('已為您預選「木柵分校」');

    await page.goto('http://127.0.0.1:5177/pilot-mount.html?page=admissions&mode=public&branch=1#/admissions?branch=1');
    await page.waitForSelector('#admission-campus');
    await expect(page.locator('#admission-campus')).toHaveValue('1');
    await expect(page.locator('.admission-branch-preset-hint')).toContainText('已為您預選「大安分校」');
  });
});
