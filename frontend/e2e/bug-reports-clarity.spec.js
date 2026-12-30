// @ts-check
import { test, expect } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { installVisualFonts } from './visual-fonts/install.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.BUG_REPORTS_SHOT_DIR
  || path.resolve(__dirname, '../../docs/design/evidence/bug-reports-clarity');
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];

const normalBug = {
  id: 101,
  title: '課程頁面在手機上顯示不完整',
  description: '在窄螢幕查看課程時，內容仍應自然折行且主要操作保持可達。',
  status: 'in_progress',
  severity: 'medium',
  reporter_name: '王老師',
  page_key: 'courses',
  created_at: '2026-09-09T09:00:00Z',
  updated_at: '2026-09-09T10:00:00Z',
  attachments_count: 0,
  comments_count: 1,
};

const longBug = {
  ...normalBug,
  title: '這是一個很長的意見與建議標題，用來確認手機寬度下內容會自然折行並且不會讓主要操作失去可達性',
  description: '這是一段較長的中文問題描述，用來驗證意見與建議列表與詳情在手機寬度下能夠自然折行、保持清楚層級、保留主要操作，並且不會造成頁面水平溢出或任何文字被裁切。',
};

const detail = {
  ...normalBug,
  comments: [{ id: 1, author_name: '處理人員', created_at: '2026-09-09T10:00:00Z', body: '已確認並安排處理。', is_internal_note: false }],
  attachments: [],
  status_logs: [],
};

async function installMock(page, replyDetail = detail) {
  await page.addInitScript(() => { window.__bugsRetryAllowed = false; });
  // Head office asks for a waiting approval on every open report (#6913); a test that needs one routes it afterwards.
  await page.route('**/pop/operations/inapp-logged-reviews/**', (route) => route.fulfill({ json: { data: null } }));
  await page.route('**/api/v1/bugs**', async (route) => {
    const requestUrl = new URL(route.request().url());
    const currentMode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (requestUrl.pathname.endsWith('/' + (replyDetail.id || normalBug.id))) {
      return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(replyDetail) });
    }
    if (currentMode === 'loading') await new Promise((resolve) => setTimeout(resolve, 700));
    if (currentMode === 'error' && !await page.evaluate(() => Boolean(window.__bugsRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: '意見與建議資料暫時無法載入' }) });
    }
    const rows = currentMode === 'empty' ? [] : [currentMode === 'long' ? longBug : {
      ...normalBug, id: replyDetail.id || normalBug.id, status: replyDetail.status, answered: replyDetail.product_loop?.answered,
    }];
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data: rows, total: rows.length, current_page: 1, last_page: 1 }),
    });
  });
}

async function expectNoOverflowAndReachableControls(page) {
  const controls = await page.locator('button, input, select, textarea').evaluateAll((nodes) => nodes.filter((node) => {
    const rect = node.getBoundingClientRect();
    const style = getComputedStyle(node);
    return rect.width > 0 && rect.height > 0 && style.visibility !== 'hidden';
  }).map((node) => {
    const target = node.matches('input[type="checkbox"]') ? node.closest('label') || node : node;
    return { height: target.getBoundingClientRect().height };
  }));
  expect(controls.filter((control) => control.height < 44)).toEqual([]);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
}

test.describe('resolve reply preview', () => {
  for (const width of [360, 1280]) {
    test(`requires explicit completion and sends once @${width}`, async ({ page }) => {
      await page.setViewportSize({ width, height: 840 });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installMock(page, { ...detail, resolve_reply_outcomes: { confirm: '結果正確', reopen: '仍需處理' } });
      const posted = [];
      let release;
      const held = new Promise((resolve) => { release = () => resolve(null); });
      await page.route('**/api/v1/bugs/101/comments', async (route) => {
        posted.push(route.request().postDataJSON());
        await held;
        await route.fulfill({ json: { ok: true } });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
      const reply = page.getByRole('textbox', { name: '留言內容' });
      const send = page.getByRole('button', { name: '送出', exact: true });
      const complete = page.getByRole('button', { name: '補上驗收說明' });
      await reply.fill('修正顯示。正常按「結果正確」。');
      await page.getByLabel('更新狀態', { exact: true }).selectOption('resolved');
      await expect(send).toBeDisabled();
      await expect(complete).toHaveCount(0);
      await expect(reply).toHaveAccessibleDescription(/現在可以重試/);
      await expect(reply).toHaveValue('修正顯示。正常按「結果正確」。');
      await reply.fill('修正顯示。請再試一次。正常按「結果正確」。');
      await expect(reply).toHaveAccessibleDescription(/仍需處理/);
      await expect(complete).toBeVisible();
      await expectNoOverflowAndReachableControls(page);
      await complete.click();
      const body = '修正顯示。請再試一次。正常按「結果正確」。\n仍有問題請按「仍需處理」。';
      await expect(reply).toHaveValue(body);
      await expect(complete).toHaveCount(0);
      await expect(send).toBeEnabled();
      const choices = '正常請按「結果正確」，仍有問題請按「仍需處理」。';
      for (const invitation of ['請老師再試一次。', '請主任有空時再試一次。', '您可以再試一次了。']) {
        const text = '修正已上線。' + invitation + choices;
        await reply.fill(text);
        await expect(send).toBeEnabled();
        await expect(complete).toHaveCount(0);
        await expect(reply).toHaveValue(text);
      }
      const nextUse = '麻煩您下次用到時再試一次：';
      const outcomes = '沒問題請按「結果正確」，還是不對請按「仍需處理」。';
      const detailLink = '\n\n詳情：https://github.com/example/team/issues/123';
      await reply.fill(nextUse + outcomes + detailLink);
      await expect(send).toBeEnabled();

      for (const text of [
        outcomes + detailLink,
        nextUse + '沒問題請按「仍需處理」，還是不對請按「結果正確」。' + detailLink,
        '功能已關閉，請重新整理頁面。' + choices,
        '請再試一次。抱歉，問題還在，我們繼續查。' + choices,
        '請再試一次。更正：剛剛發錯單，請忽略。' + choices,
        '請暫停測試，等我通知。',
        '今天的聯絡窗口是教務處。',
        '等我們處理好再試。',
        body + '請先別重試。',
        body + '原先的重試先取消。',
        '請先等我們通知再重試。',
        '暫時請不要測試這個功能。',
      ]) {
        await reply.fill(text);
        await expect(send).toBeDisabled();
        await expect(complete).toHaveCount(0);
        await expect(reply).toHaveAccessibleDescription(/現在可以重試/);
        await expect(reply).toHaveValue(text);
      }
      const resumed = '已重新開放，請再試一次。正常請按「結果正確」，仍有問題請按「仍需處理」。';
      await reply.fill(resumed);
      await expect(send).toBeEnabled();
      await expect(complete).toHaveCount(0);
      await expect(reply).not.toHaveAccessibleDescription(/現在可以重試/);
      await expect(reply).toHaveValue(resumed);
      await reply.fill(body);
      await expect(send).toBeEnabled();
      expect(posted).toEqual([]);
      try {
        await send.evaluate((button) => { button.click(); button.click(); });
        await expect.poll(() => posted.length).toBe(1);
        await expect(page.locator('.comment-form button[aria-busy="true"]')).toBeDisabled();
        await reply.fill('下一則草稿');
      } finally {
        release();
      }
      await expect(page.locator('.comment-form button[aria-busy="true"]')).toHaveCount(0);
      await expect(reply).toHaveValue('下一則草稿');
      expect(posted).toEqual([{ body, is_internal_note: false }]);
    });
  }
});

test.describe('feedback composer in portrait', () => {
  const screenshot = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=', 'base64',
  );
  test.use({ isMobile: true, hasTouch: true });

  for (const [width, height] of [[390, 844], [402, 874]]) {
    for (const size of ['standard', 'medium', 'large']) {
      test(`keeps a screenshot and draft editable @${width} ${size}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.addInitScript((textSize) => {
          localStorage.setItem('alltrue_text_size', textSize);
          Object.defineProperty(navigator, 'standalone', { value: true });
        }, size);
        await installMock(page);
        await page.goto('/bug-reports-pilot-mount.html?mode=launcher');
        const launcher = page.getByRole('button', { name: '提供意見與建議' });
        await launcher.tap();
        const composer = page.getByRole('dialog', { name: '意見與建議' });
        const description = composer.getByRole('textbox', { name: /請告訴我們發生了什麼/ });
        const send = composer.getByRole('button', { name: '送出意見' });
        const close = composer.getByRole('button', { name: '關閉回報視窗' });
        await expect(composer).toBeFocused();
        await expect(send).toBeInViewport({ ratio: 1 });
        const metrics = await composer.evaluate((panel) => {
          const body = panel.querySelector('.bug-report-form');
          const input = panel.querySelector('#bug-report-description');
          const label = panel.querySelector('label[for="bug-report-description"]');
          if (!body || !input || !label) throw new Error('feedback composer fixture is incomplete');
          return {
            fits: panel.scrollWidth <= panel.clientWidth + 1 && body.scrollWidth <= body.clientWidth + 1,
            scrolls: body.scrollHeight > body.clientHeight,
            fieldFont: parseFloat(getComputedStyle(input).fontSize),
            labelFont: parseFloat(getComputedStyle(label).fontSize),
          };
        });
        const textSize = { standard: 17, medium: 18, large: 19 }[size];
        expect(metrics).toEqual({ fits: true, scrolls: true, fieldFont: textSize, labelFont: textSize });
        await description.fill('手機直向合成草稿');
        if (size === 'large') {
          const scan = await new AxeBuilder({ page }).include('.bug-report-dialog').analyze();
          expect(scan.violations).toEqual([]);
        }
        const file = { name: `${'很長的截圖檔名'.repeat(10)}.png`, mimeType: 'image/png', buffer: screenshot };
        await composer.locator('input[type="file"]').setInputFiles(file);
        const remove = composer.getByRole('button', { name: `移除 ${file.name}` });
        await expect(remove).toBeVisible();
        expect(await remove.evaluate((button) => button.offsetHeight)).toBeGreaterThanOrEqual(44);
        await expect(send).toBeInViewport({ ratio: 1 });
        expect(await remove.evaluate((button) => {
          const row = button.parentElement;
          return row && row.scrollWidth <= row.clientWidth + 1;
        })).toBe(true);

        await description.focus();
        await page.keyboard.press('Escape');
        const discard = page.getByRole('alertdialog', { name: '放棄這筆回報草稿？' });
        await expect(discard.getByRole('button', { name: '繼續編輯' })).toBeFocused();
        await discard.getByRole('button', { name: '繼續編輯' }).tap();
        await expect(discard).toBeHidden();
        await expect(description).toBeFocused();
        await expect(description).toHaveValue('手機直向合成草稿');
        await expect(remove).toBeVisible();

        await close.tap();
        await discard.getByRole('button', { name: '放棄草稿' }).tap();
        await expect(composer).toBeHidden();
        await expect(launcher).toBeFocused();
        await launcher.tap();
        await expect(description).toBeEmpty();
        await expect(composer.getByRole('button', { name: /^移除 / })).toHaveCount(0);
        await expect(send).toBeDisabled();
      });
    }
  }

  test('a sign-in change in a second tab retires the draft before any upload', async ({ page, context, baseURL }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const tab = await context.newPage();
    await tab.route('**/switch-fixture', route => route.fulfill({ contentType: 'text/html', body: '<title>session</title>' }));
    await tab.goto(new URL('/switch-fixture', baseURL).href);
    const selectUser = id => tab.evaluate(value => {
      localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: value, campuses: [1] } }));
    }, id);
    await selectUser(101);
    await installMock(page);
    const writes = [];
    await page.route('**/api/v1/bugs', route => {
      if (route.request().method() !== 'POST') return route.fallback();
      writes.push('POST');
      return route.fulfill({ status: 201, json: { id: 101, attachment_errors: 0 } });
    });
    await page.goto('/bug-reports-pilot-mount.html?mode=launcher');
    const launcher = page.getByRole('button', { name: '提供意見與建議' });
    await launcher.tap();
    const composer = page.getByRole('dialog', { name: '意見與建議' });
    await composer.getByLabel(/請告訴我們發生了什麼/).fill('原帳號的草稿');
    await composer.locator('input[type="file"]').setInputFiles({
      name: 'before-switch.png', mimeType: 'image/png', buffer: screenshot,
    });
    await expect(composer.getByRole('button', { name: '移除 before-switch.png' })).toBeVisible();
    await selectUser(102);
    await expect(composer).toHaveCount(0);
    await expect(page.getByText('原帳號的草稿')).toHaveCount(0);
    await selectUser(101);
    await launcher.tap();
    await expect(composer.getByLabel(/請告訴我們發生了什麼/)).toHaveValue('');
    await expect(composer.getByRole('button', { name: '移除 before-switch.png' })).toHaveCount(0);
    expect(writes).toEqual([]);
    await tab.close();
  });

  test('keeps the draft and attachment when receipt is unknown and focuses the success action on retry', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await installMock(page);
    let reads = 0;
    await page.route('**/api/v1/bugs/open-on-page?**', async (route) => {
      expect(route.request().method()).toBe('GET');
      reads++;
      return route.fulfill({ json: { data: reads === 1 ? [] : [{ id: 72, title: '同頁回報', status: 'resolved' }] } });
    });
    const payloads = [];
    await page.route('**/api/v1/bugs', async (route) => {
      if (route.request().method() !== 'POST') return route.fallback();
      payloads.push(route.request().postData());
      if (payloads.length === 1) {
        return route.fulfill({ status: 503, json: { message: '暫時無法提交，請重試' } });
      }
      return route.fulfill({ status: 201, json: { id: 101, attachment_errors: 1 } });
    });
    await page.goto('/bug-reports-pilot-mount.html?mode=launcher');
    const launcher = page.getByRole('button', { name: '提供意見與建議' });
    await launcher.tap();
    const composer = page.getByRole('dialog', { name: '意見與建議' });
    const description = composer.getByRole('textbox', { name: /請告訴我們發生了什麼/ });
    const send = composer.getByRole('button', { name: '送出意見' });
    await description.fill('synthetic report draft');
    await composer.locator('input[type="file"]').setInputFiles({
      name: 'synthetic-capture.png',
      mimeType: 'image/png',
      buffer: screenshot,
    });

    await send.tap();
    const error = composer.getByRole('alert');
    await expect(error).toContainText('尚未確認是否收到');
    await expect(error).toBeInViewport({ ratio: 1 });
    await expect(description).toHaveValue('synthetic report draft');
    await expect(composer.getByRole('button', { name: '移除 synthetic-capture.png' })).toBeVisible();
    await composer.getByRole('button', { name: '核對本頁回報' }).tap();
    await expect(composer.getByRole('note')).toBeFocused();
    await expect(composer.getByRole('note')).toContainText('#72');
    const scan = await new AxeBuilder({ page }).include('.bug-report-dialog').analyze();
    expect(scan.violations).toEqual([]);
    expect(reads).toBe(2);
    expect(payloads).toHaveLength(1);
    await expect(description).toHaveValue('synthetic report draft');
    await composer.getByRole('button', { name: '重新送出' }).tap();
    await expect(composer.getByRole('status').filter({ hasText: '#101' })).toBeVisible();
    await expect(composer.getByRole('status').filter({ hasText: '#101' })).toContainText('1 張截圖未能確認');
    await expect(composer.getByRole('button', { name: '查看回報進度' })).toBeFocused();
    await composer.getByText('關閉前查看這次選取的原圖').tap();
    const original = composer.getByRole('img', { name: '本機原圖 1' });
    await expect(original).toBeVisible();
    await original.evaluate(async img => {
      if (!(img instanceof HTMLImageElement)) throw new Error('Original screenshot missing');
      await img.decode();
    });
    expect(payloads).toHaveLength(2);
    for (const payload of payloads) {
      expect(payload).toContain('synthetic report draft');
      expect(payload).toContain('name="attachments[]"; filename="synthetic-capture.png"');
    }
    await composer.getByRole('button', { name: '關閉', exact: true }).tap();
    await expect(launcher).toBeFocused();
  });
});

test.describe('installed App home-screen attachment flow', () => {
  test.use({ isMobile: true, hasTouch: true });

  for (const [model, width, height] of [['iPhone 17', 402, 874], ['iPhone 17e', 390, 844]]) {
    for (const role of ['director', 'teacher']) {
      test(`opens feedback from the App and returns from the attachment on ${model} (${role})`, async ({ page, context }) => {
        await page.setViewportSize({ width, height });
        await page.addInitScript(() => {
          localStorage.setItem('alltrue_text_size', 'large');
          sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
          Object.defineProperty(navigator, 'standalone', { value: true });
        });
        const image = { id: 1, original_name: '直向回報畫面.png', url: '/installed-report-image.svg' };
        const unavailableImage = { id: 2, original_name: '暫時無法載入的畫面.png', url: '/unavailable-report-image.png' };
        const attachments = [image, unavailableImage];
        const otherReport = { ...normalBug, id: 102, title: '另一筆測試回報' };
        const detailReads = [];
        const writes = [];
        await page.route('**/api/v1/**', route => {
          const request = route.request();
          const endpoint = new URL(request.url()).pathname;
          if (endpoint === '/api/v1/adoption/events' && request.method() === 'POST') {
            return route.fulfill({ status: 204 });
          }
          if (request.method() !== 'GET') {
            writes.push(endpoint);
            return route.fulfill({ status: 405, json: {} });
          }
          if (endpoint === '/api/v1/me') {
            return route.fulfill({ json: { id: 9001, role, name: '合成帳號', campuses: [1], must_change_password: false } });
          }
          if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) {
            return route.fulfill({ json: [{ id: 1, name: '合成測試分校', code: 'test' }] });
          }
          if (endpoint === '/api/v1/me/pin/status') {
            return route.fulfill({ json: { verified: true, pin_set: true } });
          }
          if (endpoint === '/api/v1/bugs') {
            return route.fulfill({ json: { data: [{ ...normalBug, attachments_count: attachments.length }, otherReport], total: 2, current_page: 1, last_page: 1 } });
          }
          if (endpoint === '/api/v1/bugs/101') {
            detailReads.push(endpoint);
            return route.fulfill({ json: { ...detail, attachments } });
          }
          return route.fulfill({ json: { data: [], unread_count: 0 } });
        });
        await page.route('**/installed-report-image.svg', route => route.fulfill({
          contentType: 'image/svg+xml',
          body: '<svg xmlns="http://www.w3.org/2000/svg" width="720" height="1800"><rect width="100%" height="100%" fill="steelblue"/></svg>',
        }));
        await page.route('**/unavailable-report-image.png', route => route.fulfill({ status: 503 }));

        await page.goto(`/pilot-mount.html?page=app&role=${role}`);
        await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
        if (role === 'director') {
          await page.getByRole('button', { name: '意見與建議', exact: true }).tap();
        } else {
          await page.locator('#mobile-more-trigger').tap();
          await page.getByRole('dialog', { name: '更多功能' }).getByText('意見與建議', { exact: true }).tap();
        }
        await expect.poll(() => new URL(page.url()).searchParams.get('app_page')).toBe('bugs');
        const reportUrl = page.url();
        const main = page.getByRole('main');
        await expect(main).toHaveCount(1);
        const reports = main.getByRole('region', { name: '回報列表', exact: true });
        const report = reports.getByRole('button', { name: new RegExp(normalBug.title) });
        await expect(report).toBeVisible();
        const gutter = await reports.evaluate(region => {
          const shell = region.closest('.main-content');
          return Math.round(region.getBoundingClientRect().left - shell.getBoundingClientRect().left);
        });
        expect(gutter).toBe(16);
        await report.tap();
        const reportDetail = main.locator('.detail-card');
        const draft = reportDetail.getByRole('textbox', { name: '留言內容' });
        await draft.fill('在站內查看附件時保留這段草稿');
        for (const [index, attachment] of attachments.entries()) {
          const thumbnail = reportDetail.getByRole('button', { name: `查看附件 ${index + 1}：${attachment.original_name}` });
          await thumbnail.tap();
          const preview = page.getByRole('dialog', { name: attachment.original_name });
          if (attachment === unavailableImage) {
            await expect(preview.getByText('此附件無法預覽。', { exact: true })).toBeVisible();
          } else {
            await expect.poll(() => preview.getByRole('img').evaluate(picture => picture.naturalHeight)).toBe(1800);
          }
          const back = preview.getByRole('button', { name: '返回回報', exact: true });
          await expect(back).toBeInViewport({ ratio: 1 });
          await expect.poll(async () => (await back.boundingBox())?.height).toBeGreaterThanOrEqual(44);
          await back.tap({ trial: true });
          await back.tap();
          await expect(preview).toHaveCount(0);
          await expect(thumbnail).toBeFocused();
          await expect(draft).toHaveValue('在站內查看附件時保留這段草稿');
          await expect(reportDetail.getByRole('heading', { name: normalBug.title, exact: true })).toBeVisible();
          await expect(page).toHaveURL(reportUrl);
          expect(context.pages()).toHaveLength(1);
        }
        expect(detailReads).toEqual(['/api/v1/bugs/101']);
        expect(writes).toEqual([]);
        expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
      });
    }
  }
});

test.describe('Bug reports clarity browser verification', () => {
  for (const width of [390, 1280]) {
    test(`head office reviews a waiting plan debit return on an open report at ${width}px`, async ({ page }) => {
      await page.setViewportSize({ width, height: 844 });
      await installMock(page);
      const request = { request_id: '11111111-1111-4111-8111-111111111111', commit_sha: 'a'.repeat(40) };
      await page.route('**/pop/operations/inapp-logged-reviews/**', (route) => route.fulfill({ json: { data: {
        ...request, kind: 'debit_return', state: 'ready', student: '合成學生', subject: '數學', plan: '數學與自然一對二共用方案（合成資料）',
        lesson_date: '2026-12-16', lesson_start: '19:00', lesson_end: '21:00',
        before: { used: 8, remaining: 0 }, after: { used: 7, remaining: 1 },
      } } }));
      const sent = [];
      await page.route('**/pop/operations/requests/*/approvals', async (route) => {
        sent.push([route.request().url().split('/').at(-2), route.request().postDataJSON()]);
        await route.fulfill({ json: { data: { request_id: request.request_id, status: 'approved' } } });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      await page.getByText(normalBug.title).first().click();
      const card = page.getByRole('form', { name: '核准退回扣堂' });
      await expect(card).toContainText('8 → 7');
      await expectNoOverflowAndReachableControls(page);
      expect((await new AxeBuilder({ page }).include('form[aria-label="核准退回扣堂"]').analyze()).violations).toEqual([]);
      if (process.env.CASE_SHOT_DIR) {
        await card.scrollIntoViewIfNeeded();
        await page.screenshot({ path: path.join(process.env.CASE_SHOT_DIR, `case-${width}.png`) });
      }
      await card.getByLabel('核准依據').fill('founder-go-synthetic-6913');
      await card.getByRole('button', { name: '核准退回' }).click();
      expect(sent).toEqual([]);
      await page.getByRole('button', { name: '確認核准' }).click();
      await expect(page.getByText('已核准。系統會再核對一次，資料沒變才會退回。')).toBeVisible();
      expect(sent).toEqual([[request.request_id, { commit_sha: request.commit_sha, approval_reference: 'founder-go-synthetic-6913' }]]);
    });
  }

  for (const width of [375, 1280]) {
    test('answered questions keep their original message at ' + width + 'px', async ({ page }) => {
      await page.setViewportSize({ width, height: 812 });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await page.addInitScript(() => localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 42 } })));
      const report = { ...detail, id: width === 375 ? 458 : 384, reporter_user_id: width === 375 ? 42 : 55,
        status: 'closed', product_loop: { logged_not_done: true } };
      await installMock(page, report);
      const draft = { request_id: '9250938d-a39f-42ba-b202-cdb0b1bb179c', commit_sha: 'a'.repeat(40),
        answer_review_proof: 'reviewed-' + String(report.id), existing_answer: '從日誌選學生，再按下載。https://example.test/' + 'A'.repeat(70) };
      const posts = [];
      await page.route('**/api/v1/pop/operations/inapp-logged-reviews/' + report.id + '**', route => {
        if (route.request().method() === 'GET') return route.fulfill({ json: { data: draft } });
        posts.push(route.request().postDataJSON());
        return route.fulfill({ json: { data: { request_id: draft.request_id, status: 'approved' } } });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      const row = page.getByRole('button', { name: new RegExp(normalBug.title) });
      await row.click();
      const form = page.getByRole('form', { name: '核准標記為已回答' });
      await expect(form).toContainText(draft.existing_answer);
      await expect(form).toContainText('保留原答覆');
      if (width === 375) await expect(form).toContainText('這是您提出的問題');
      await expectNoOverflowAndReachableControls(page);
      await form.getByLabel('核准依據').fill('founder-go-answered');
      await form.getByRole('button', { name: '標記為已回答' }).click();
      await expect(page.getByText(/不會再傳送訊息/)).toBeVisible();
      await page.getByRole('button', { name: '確認核准' }).click();
      await expect(page.getByText('已核准，等待系統標記為已回答。')).toBeVisible();
      expect(posts).toEqual([{ request_id: draft.request_id, commit_sha: draft.commit_sha, answer_review_proof: draft.answer_review_proof, approval_reference: 'founder-go-answered' }]);
      report.product_loop = { logged_not_done: false, disposition: 'answered', answered: true, shipped: false };
      await page.reload();
      await expect(row).toContainText('已回答');
      await row.click();
      await expect(page.getByText('還有疑問，直接在下方留言即可重開。')).toBeVisible();
      await expect(form).toHaveCount(0);
      await expect(page.getByText('已記錄，還沒做')).toHaveCount(0);
    });

    test(`a logged report displays only a pending decline and confirms once at ${width}px`, async ({ page }) => {
      await page.setViewportSize({ width, height: 812 });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installMock(page, { ...detail, status: 'closed', product_loop: { logged_not_done: true } });
      const draft = {
        request_id: '9250938d-a39f-42ba-b202-cdb0b1bb179c',
        commit_sha: 'a'.repeat(40),
        public_reply: '謝謝您的提案，經評估後決定暫不採用。\nhttps://example.test/issues/' + 'A'.repeat(72),
      };
      const submissions = [];
      await page.route('**/api/v1/pop/operations/inapp-logged-reviews/101**', route => {
        const request = route.request();
        if (request.method() === 'GET') return route.fulfill({ json: { data: submissions.length ? null : draft } });
        expect(request.method()).toBe('POST');
        expect(new URL(request.url()).pathname).toBe('/api/v1/pop/operations/inapp-logged-reviews/101/approvals');
        submissions.push(request.postDataJSON());
        return route.fulfill({ json: { data: { request_id: draft.request_id, status: 'approved' } } });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      const row = page.getByRole('button', { name: new RegExp(normalBug.title) });
      await row.click();
      const form = page.getByRole('form', { name: '核准不採用回覆' });
      await expect(form).toContainText(draft.public_reply);
      await expectNoOverflowAndReachableControls(page);
      const input = form.getByLabel('核准依據');
      await expect(input).toHaveValue('');
      const approval_reference = 'founder-go-synthetic';
      await input.fill(approval_reference);
      const submit = form.getByRole('button', { name: '核准回覆' });
      await submit.click();
      await page.getByRole('button', { name: '取消', exact: true }).click();
      expect(submissions).toHaveLength(0);
      await submit.click();
      await page.getByRole('button', { name: '確認核准' }).click();
      await expect(page.getByText('已核准，等待系統送出回覆。')).toBeVisible();
      expect(submissions).toEqual([{ request_id: draft.request_id, commit_sha: draft.commit_sha, approval_reference }]);
      await page.reload();
      const refreshed = page.waitForResponse(res => res.url().endsWith('inapp-logged-reviews/101'));
      await row.click();
      await refreshed;
      await expect(form).toHaveCount(0);
      await expect(page.getByText('無法確認草稿狀態')).toHaveCount(0);
    });
  }

  for (const [model, width, height] of [['iPhone 17', 402, 874], ['iPhone 17e', 390, 844]]) {
    test(`report heading and status filters follow large text on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await page.route('**/api/v1/**', route => {
        const request = route.request();
        const endpoint = new URL(request.url()).pathname;
        if (request.method() !== 'GET') return route.abort();
        if (endpoint.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'teacher', name: '測試老師', campuses: [1] } });
        if (endpoint.endsWith('/me/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) {
          return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
        }
        return route.fulfill({ json: { data: [] } });
      });
      await installMock(page);
      await page.goto('/pilot-mount.html?page=app&app_page=bugs&role=teacher&mode=long');
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('tablist')).toHaveCount(0);
      await expect(main.getByRole('tabpanel')).toHaveCount(0);
      const header = main.locator('[data-guide="bugs-header"]');
      const heading = header.getByRole('heading', { level: 2, name: '我的意見與建議', exact: true });
      await expect(heading).toHaveCSS('font-size', '34px');
      const shellBounds = await page.locator('.main-content').boundingBox();
      const headingBounds = await heading.boundingBox();
      expect(headingBounds.x - shellBounds.x).toBeCloseTo(16, 0);
      const filters = page.getByRole('group', { name: '意見與建議狀態篩選' });
      const filterCardBounds = await main.locator('[data-guide="bugs-quick-filter"]').boundingBox();
      expect(filterCardBounds.x).toBeCloseTo(headingBounds.x, 0);
      const buttons = filters.getByRole('button');
      await expect(buttons).toHaveCount(5);
      const pending = filters.getByRole('button', { name: '處理中', exact: true });
      await expect(pending).toHaveCSS('font-size', '17px');
      const actionBounds = await buttons.evaluateAll(nodes => nodes.map(node => {
        const { width, height, left, right } = node.getBoundingClientRect();
        return { width, height, left, right };
      }));
      expect(actionBounds.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      await pending.press('Enter');
      await expect(pending).toHaveAttribute('aria-pressed', 'true');
      await expect(pending).toBeFocused();
      await expect(page.locator('.bug-item')).toContainText('很長的意見與建議標題');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    });

    test(`administrator report filters leave room for the first report on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
        Object.defineProperty(navigator, 'standalone', { value: true });
      });
      await page.route('**/api/v1/**', route => {
        const request = route.request();
        const endpoint = new URL(request.url()).pathname;
        if (request.method() !== 'GET') return route.abort();
        if (endpoint.endsWith('/me')) return route.fulfill({ json: { id: 9001, role: 'super_admin', name: '測試超級管理員', campuses: [1] } });
        if (endpoint.endsWith('/me/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) {
          return route.fulfill({ json: [{ id: 1, name: '內湖分校', code: 'neihu' }] });
        }
        return route.fulfill({ json: { data: [] } });
      });
      await installMock(page);
      await page.goto('/pilot-mount.html?page=app&app_page=bugs&role=super_admin');
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      const filters = main.getByRole('group', { name: '意見與建議狀態篩選' });
      await expect(filters.getByRole('button')).toHaveCount(4);
      const positions = await filters.getByRole('button').evaluateAll(nodes =>
        nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(new Set(positions.map(box => box.top)).size).toBe(1);
      expect(positions.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      const firstState = page.locator('.bug-item').first().getByText('處理中', { exact: true });
      const bottomNav = page.locator('.mobile-bottom-nav').first();
      await expect(firstState).toBeVisible();
      await expect(bottomNav).toBeVisible();
      const stateBounds = await firstState.boundingBox();
      const navBounds = await bottomNav.boundingBox();
      expect(stateBounds.y + stateBounds.height).toBeLessThan(navBounds.y);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    });

    test(`supports keyboard navigation between administrative report tabs on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installMock(page);
      let feedbackLoads = 0;
      await page.route('**/api/v1/parent-feedback/unread-count*', route => route.fulfill({ json: { count: 12 } }));
      await page.route('**/api/v1/parent-feedback?**', route => {
        feedbackLoads++;
        const requestedPage = Number(new URL(route.request().url()).searchParams.get('page'));
        return route.fulfill({ json: {
          data: [{ id: requestedPage, student_name: '合成學生', category: 'schedule', is_read: true, content: `第 ${requestedPage} 頁家長回饋` }],
          total: 21, current_page: requestedPage, last_page: 2,
        } });
      });

      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      const tabs = page.getByRole('tablist', { name: '意見與建議與家長回饋' });
      const reports = tabs.getByRole('tab', { name: '意見與建議' });
      const feedback = tabs.getByRole('tab', { name: /^家長回饋/ });
      await expect(reports).toHaveAttribute('aria-selected', 'true');
      await expect(feedback).toBeVisible();
      await reports.press('ArrowRight');
      await expect(feedback).toBeFocused();
      await expect(feedback).toHaveAccessibleName('家長回饋 12 則未讀');
      await expect(reports).toHaveAttribute('aria-selected', 'true');
      expect(feedbackLoads).toBe(0);

      await feedback.press('Enter');
      const selectedTab = tabs.getByRole('tab', { name: /^家長回饋/, selected: true });
      const feedbackPanel = page.getByRole('tabpanel', { name: /^家長回饋/ });
      await expect(feedbackPanel).toContainText('第 1 頁家長回饋');
      await expect(feedbackPanel).toHaveAttribute('id', await selectedTab.getAttribute('aria-controls'));
      await expect(feedbackPanel).toHaveAttribute('aria-labelledby', await selectedTab.getAttribute('id'));
      await expect(selectedTab).toBeFocused();
      expect(feedbackLoads).toBe(1);
      const activeInk = await selectedTab.evaluate(tab => getComputedStyle(tab).color);
      await expect(selectedTab).toHaveCSS('border-bottom-color', activeInk);
      await expect(reports).not.toHaveCSS('border-bottom-color', activeInk);
      const boxes = await tabs.getByRole('tab').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(boxes.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);

      const pagination = feedbackPanel.getByRole('navigation', { name: '家長回饋分頁' });
      const previous = pagination.getByRole('button', { name: '上一頁', exact: true });
      const next = pagination.getByRole('button', { name: '下一頁', exact: true });
      await expect(previous).toBeDisabled();
      const pageButtonBoxes = await pagination.getByRole('button').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(pageButtonBoxes.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      await next.click();
      await expect(pagination.getByRole('status')).toHaveText('第 2 / 2 頁');
      await expect(next).toBeDisabled();
      await expect(previous).toBeEnabled();
      await selectedTab.click();
      await selectedTab.press('Enter');
      await expect(pagination.getByRole('status')).toHaveText('第 2 / 2 頁');
      await expect(feedbackPanel).toContainText('第 2 頁家長回饋');
      expect(feedbackLoads).toBe(2);

      await selectedTab.press('ArrowLeft');
      await expect(reports).toBeFocused();
      await reports.press('Space');
      await expect(reports).toHaveAttribute('aria-selected', 'true');
      await expect(feedbackPanel).toBeHidden();
      await expect(page.getByRole('tabpanel', { name: '意見與建議' })).toBeVisible();
      expect(feedbackLoads).toBe(2);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="bugs-page-tabs"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);
    });

    test(`keeps parent feedback and read actions on the selected campus on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        sessionStorage.setItem('alltrue_brand_intro_seen_token', 'e2e-foundation-token');
      });
      await page.route('**/api/v1/**', route => {
        const request = route.request();
        const endpoint = new URL(request.url()).pathname;
        if (request.method() !== 'GET') return route.abort();
        if (endpoint.endsWith('/me')) {
          return route.fulfill({ json: { id: 9001, role: 'super_admin', name: '測試超級管理員', campuses: [1, 2] } });
        }
        if (endpoint.endsWith('/me/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (endpoint.endsWith('/branches') || endpoint.endsWith('/campuses')) {
          return route.fulfill({ json: [{ id: 1, name: '甲分校', code: 'alpha' }, { id: 2, name: '乙分校', code: 'beta' }] });
        }
        return route.fulfill({ json: { data: [] } });
      });
      await installMock(page);
      const newCampus = Promise.withResolvers();
      const lateResponse = Promise.withResolvers();
      const lateUnread = Promise.withResolvers();
      const reads = [];
      const marks = [];
      let firstCampusUnreadRequests = 0;
      await page.route('**/api/v1/parent-feedback/unread-count*', async route => {
        const campus = new URL(route.request().url()).searchParams.get('campus_id');
        if (campus === '1' && ++firstCampusUnreadRequests > 1) await lateUnread.promise;
        return route.fulfill({ json: { count: campus === '2' ? 7 : 1 } });
      });
      await page.route('**/api/v1/parent-feedback?**', async route => {
        const params = new URL(route.request().url()).searchParams;
        const campus = params.get('campus_id');
        reads.push([campus, params.get('category')]);
        if (reads.length === 3 && campus === '2') {
          await newCampus.promise;
          return route.fulfill({ status: 503, json: { message: '合成分校暫時無法載入' } });
        }
        if (reads.length === 5 && campus === '1') await lateResponse.promise;
        const row = campus === '1'
          ? { id: 12, student_name: '甲校學生', content: '甲校回饋內容' }
          : { id: 22, student_name: '乙校學生', content: '乙校回饋內容' };
        return route.fulfill({
          json: { data: [{ ...row, category: 'schedule', is_read: false }], total: 1, current_page: 1, last_page: 1 },
        });
      });
      await page.route('**/api/v1/parent-feedback/*/mark-read', route => {
        marks.push([route.request().method(), new URL(route.request().url()).pathname]);
        return route.fulfill({ json: { ok: true } });
      });

      try {
        await page.goto('/pilot-mount.html?page=app&app_page=bugs&role=super_admin');
        const campus = page.getByRole('combobox', { name: '分校', exact: true });
        await campus.selectOption('1');
        await page.getByRole('tab', { name: '家長回饋 1 則未讀' }).click();
        const panel = page.getByRole('tabpanel', { name: /^家長回饋/ });
        const campusOne = panel.getByText('甲校回饋內容', { exact: true });
        const campusTwo = panel.getByText('乙校回饋內容', { exact: true });
        await expect(campusOne).toBeVisible();
        const category = panel.getByRole('combobox', { name: '回饋類型' });
        await category.selectOption('schedule');
        await expect.poll(() => reads).toEqual([['1', null], ['1', 'schedule']]);
        await expect(campusOne).toBeVisible();

        await campus.selectOption('2');
        await expect(campusOne).toHaveCount(0, { timeout: 3000 });
        await expect(panel.getByRole('button', { name: '標記已讀' })).toHaveCount(0);
        await expect.poll(() => reads.at(-1)).toEqual(['2', 'schedule']);
        newCampus.resolve();
        const error = panel.getByRole('alert').filter({ hasText: '無法載入家長回饋' });
        await expect(error).toBeVisible();
        await expect(panel.getByText('共 0 筆', { exact: true })).toHaveCount(0);
        await expect(panel.getByText('目前沒有家長回饋', { exact: true })).toHaveCount(0);
        await expect(category).toHaveValue('schedule');
        await error.getByRole('button', { name: '重試', exact: true }).click();
        await expect(category).toBeFocused();
        await expect(campusTwo).toBeVisible();
        await expect(error).toHaveCount(0);

        await campus.selectOption('1');
        await expect.poll(() => reads.at(-1)).toEqual(['1', 'schedule']);
        await campus.selectOption('2');
        await expect(campusTwo).toBeVisible();
        const oldResponse = page.waitForResponse(response => {
          const url = new URL(response.url());
          return url.pathname === '/api/v1/parent-feedback' && url.searchParams.get('campus_id') === '1';
        });
        lateResponse.resolve();
        await (await oldResponse).finished();
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));

        await expect(campusOne).toHaveCount(0);
        await expect(campusTwo).toBeVisible();
        await panel.getByRole('button', { name: '標記已讀' }).click();
        await expect(panel.getByText('已處理', { exact: true })).toBeVisible();
        expect(reads).toEqual([['1', null], ...['1', '2', '2', '1', '2'].map(campusId => [campusId, 'schedule'])]);
        expect(marks).toEqual([['POST', '/api/v1/parent-feedback/22/mark-read']]);

        await page.getByRole('tab', { name: '意見與建議', exact: true }).click();
        await campus.selectOption('1');
        await expect.poll(() => firstCampusUnreadRequests).toBe(2);
        await campus.selectOption('2');
        const selectedUnread = page.getByRole('tab', { name: '家長回饋 7 則未讀' });
        await expect(selectedUnread).toBeVisible();
        const oldUnread = page.waitForResponse(response => {
          const url = new URL(response.url());
          return url.pathname === '/api/v1/parent-feedback/unread-count' && url.searchParams.get('campus_id') === '1';
        });
        lateUnread.resolve();
        await (await oldUnread).finished();
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        await expect(selectedUnread).toBeVisible();
      } finally {
        newCampus.resolve();
        lateResponse.resolve();
        lateUnread.resolve();
      }
    });

    test(`long parent feedback stays readable with a named filter on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installMock(page);
      const content = '上課資訊 ' + 'feedbackreference'.repeat(20);
      const row = {
        id: 12, student_name: '合成學生', category: 'schedule', is_read: false,
        created_at: '2026-12-05T09:00:00Z', content,
      };
      await page.route('**/api/v1/parent-feedback/unread-count*', route => route.fulfill({ json: { count: 1 } }));
      await page.route('**/api/v1/parent-feedback?**', route => route.fulfill({
        json: { data: [row], total: 1, current_page: 1, last_page: 1 },
      }));
      await page.route('**/api/v1/parent-feedback/12/mark-read', route => {
        expect(route.request().method()).toBe('POST');
        return route.fulfill({ json: { ok: true } });
      });

      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      await page.getByRole('tab', { name: /^家長回饋/ }).click();
      const panel = page.getByRole('tabpanel', { name: /^家長回饋/ });
      const message = panel.getByText(content, { exact: true });
      await expect(message).toBeVisible();
      expect(await panel.evaluate(node => node.scrollWidth - node.clientWidth)).toBeLessThanOrEqual(1);
      await expect(message).toHaveCSS('font-size', '19px');
      const category = panel.getByRole('combobox', { name: '回饋類型' });
      const filtered = page.waitForRequest(request => new URL(request.url()).searchParams.get('category') === 'schedule');
      await category.selectOption('schedule');
      await filtered;
      await expect(message).toBeVisible();
      await expect(panel.getByText('未讀', { exact: true })).toBeVisible();
      const markRead = panel.getByRole('button', { name: '標記已讀' });
      for (const action of [category, markRead]) {
        const box = await action.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width);
      }
      await markRead.press('Enter');
      await expect(panel.getByText('已處理', { exact: true })).toBeVisible();
    });

    test(`advanced report filters keep their labels and focus on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      await installMock(page);
      const searches = [];
      page.on('request', request => {
        const url = new URL(request.url());
        if (url.pathname === '/api/v1/bugs') searches.push(url.searchParams);
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      await expect(page.locator('.bug-item')).toHaveCount(1);
      const filters = page.getByRole('group', { name: '搜尋與篩選意見與建議' });
      const keyword = filters.getByRole('textbox', { name: '搜尋' });
      const advanced = filters.getByRole('button', { name: /^進階篩選/ });
      const reporter = filters.getByRole('textbox', { name: '回報者姓名' });
      const start = filters.getByLabel('建立日期起');
      const end = filters.getByLabel('建立日期迄');
      await expect(keyword).toHaveCSS('font-size', '19px');
      await expect(advanced).toHaveAttribute('aria-expanded', 'false');
      await expect(filters.getByRole('combobox')).toHaveCount(0);
      await advanced.press('Enter');
      await expect(advanced).toHaveAttribute('aria-expanded', 'true');
      await expect(filters.getByRole('combobox')).toHaveCount(4);
      await filters.getByLabel('處理狀態').selectOption('in_progress');
      await filters.getByLabel('嚴重度').selectOption('medium');
      await filters.getByLabel('排序').selectOption('created_at_desc');
      await start.fill('2026-09-01');
      await end.fill('2026-09-30');
      await filters.getByLabel('每頁筆數').selectOption('50');
      await reporter.fill('王老師');
      await keyword.fill('課程');
      await expect.poll(() => Object.fromEntries(searches.at(-1) || [])).toEqual({
        branch_id: '1', per_page: '50', page: '1', status: 'in_progress', severity: 'medium',
        reporter: '王老師', keyword: '課程', date_from: '2026-09-01', date_to: '2026-09-30', sort: 'created_at_desc',
      });
      const bounds = await filters.locator('button, input, select').evaluateAll(nodes =>
        nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(bounds.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      await expect(advanced).toContainText('6 個條件');
      await advanced.press('Enter');
      await expect(advanced).toHaveAttribute('aria-expanded', 'false');
      await expect(start).toBeHidden();
      await advanced.press('Enter');
      await expect(start).toHaveValue('2026-09-01');
      await filters.getByRole('button', { name: '清除回報者姓名' }).press('Enter');
      await expect(reporter).toBeFocused();
      await expect.poll(() => searches.at(-1)?.has('reporter')).toBe(false);
      await filters.getByRole('button', { name: '清除篩選', exact: true }).press('Enter');
      await expect(advanced).toBeFocused();
      await expect.poll(() => searches.at(-1)?.has('keyword')).toBe(false);
      await expect(keyword).toHaveValue('');
      await expect(start).toHaveValue('');
      await expect(end).toHaveValue('');
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="bugs-filters"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);

      await page.clock.install();
      await keyword.fill('附件');
      const closed = page.getByRole('group', { name: '意見與建議狀態篩選' })
        .getByRole('button', { name: '已關閉', exact: true });
      const requestCount = searches.length;
      await closed.press('Enter');
      await expect.poll(() => searches.at(-1)?.get('status')).toBe('closed');
      await page.clock.runFor(450);
      await expect(closed).toHaveAttribute('aria-pressed', 'true');
      expect(searches).toHaveLength(requestCount + 1);
      expect(searches.at(-1)?.get('keyword')).toBe('附件');
    });

    test(`an older search cannot replace the active report filter on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const { promise: lateReleased, resolve: releaseLate } = Promise.withResolvers();
      const lateStatus = width === 390 ? 200 : 503;
      const newest = { ...normalBug, id: 102, title: '已關閉的報表回報', status: 'closed' };
      const old = { ...normalBug, title: '過時的關鍵字結果', status: 'new' };
      await page.route('**/api/v1/bugs?*', async route => {
        const query = new URL(route.request().url()).searchParams;
        if (query.get('status') === 'closed') {
          return route.fulfill({ json: { data: [newest], total: 1, current_page: 1, last_page: 1 } });
        }
        if (query.get('keyword') === '報表') {
          await lateReleased;
          return route.fulfill({
            status: lateStatus,
            json: lateStatus === 200
              ? { data: [old], total: 90, current_page: 4, last_page: 12 }
              : { message: '舊查詢暫時無法載入' },
          });
        }
        return route.fulfill({ json: { data: [normalBug], total: 1, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      const list = page.locator('[data-guide="bugs-list"]');
      await expect(list.getByRole('button', { name: new RegExp(normalBug.title) })).toBeVisible();
      const isLateSearch = (url) => url.pathname === '/api/v1/bugs'
        && url.searchParams.get('keyword') === '報表' && !url.searchParams.has('status');
      const oldRequest = page.waitForRequest(request => isLateSearch(new URL(request.url())));
      await page.getByRole('textbox', { name: '搜尋' }).fill('報表');
      await oldRequest;
      const closed = page.getByRole('button', { name: '已關閉', exact: true });
      await closed.press('Enter');
      await expect(list.getByRole('button', { name: new RegExp(newest.title) })).toBeVisible();
      const oldResponse = page.waitForResponse(response => isLateSearch(new URL(response.url())));
      releaseLate();
      await (await oldResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(closed).toHaveAttribute('aria-pressed', 'true');
      await expect(list.getByRole('button', { name: new RegExp(newest.title) })).toBeVisible();
      await expect(list.getByRole('alert')).toHaveCount(0);
      await expect(list).toContainText('共 1 筆，第 1/1 頁');
    });

    test(`report rows show readable titles and facts at large text on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const title = '課程回報 ' + 'AcrossCampusLessonMaterialIdentifier'.repeat(4);
      const report = { ...normalBug, title, severity: 'critical', attachments_count: 2, comments_count: 3 };
      await page.route('**/api/v1/bugs**', route => {
        const url = new URL(route.request().url());
        return route.fulfill({ json: url.pathname.endsWith('/101')
          ? { ...detail, ...report }
          : { data: [report], total: 1, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      const item = page.locator('.bug-item');
      await expect(item.locator('.bug-title')).toHaveCSS('font-size', '19px');
      await expect(item).toHaveAccessibleName(new RegExp(`^${title}.*處理中.*新動態.*嚴重.*2 個附件.*3 則留言`));
      await expect(item.getByText('嚴重', { exact: true })).toBeVisible();
      await expect(item.getByText('新動態', { exact: true })).toBeVisible();
      const titleMetrics = await item.locator('.bug-title').evaluate(node => ({
        wraps: node.getBoundingClientRect().height > parseFloat(getComputedStyle(node).lineHeight) * 2,
        overflows: node.scrollWidth > node.clientWidth + 1,
      }));
      expect(titleMetrics).toEqual({ wraps: true, overflows: false });
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const { violations } = await new AxeBuilder({ page }).include('[data-guide="bugs-list"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);
      await item.press('Enter');
      await expect(page.locator('.detail-card h3')).toHaveText(title);
      await expect(page.locator('.detail-card h3')).toBeFocused();
    });

    test(`report pagination and retry fit portrait on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const requestedPages = [];
      const firstThirteen = Promise.withResolvers();
      await page.route('**/api/v1/bugs?*', async route => {
        const requested = Number(new URL(route.request().url()).searchParams.get('page'));
        requestedPages.push(requested);
        if (requested === 13 && requestedPages.filter(value => value === 13).length === 1) {
          await firstThirteen.promise;
          return route.fulfill({ status: 503, json: { message: '第 13 頁暫時無法載入' } });
        }
        const resultPage = requested === 1 ? 12 : requested;
        return route.fulfill({ json: {
          data: [{ ...normalBug, title: `第 ${resultPage} 頁的回報` }],
          total: 500, current_page: resultPage, last_page: 25,
        } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      const list = page.locator('[data-guide="bugs-list"]');
      await expect(list.locator('.bug-item')).toContainText('第 12 頁的回報');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const pager = list.getByRole('navigation', { name: '意見與建議分頁' });
      await expect(pager.getByRole('button', { name: '第 12 頁' })).toHaveAttribute('aria-current', 'page');
      const bounds = await pager.getByRole('button').evaluateAll(nodes =>
        nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(bounds.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      const { violations } = await new AxeBuilder({ page }).include('nav[aria-label="意見與建議分頁"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);
      await pager.getByRole('button', { name: '下一頁' }).press('Enter');
      await expect(list.getByRole('status', { name: '正在載入意見與建議' })).toBeVisible();
      await expect(list).toBeFocused();
      firstThirteen.resolve();
      const error = list.getByRole('alert');
      await expect(error).toContainText('無法載入意見與建議，請稍後再試');
      await error.getByRole('button', { name: '重試' }).press('Enter');
      await expect(list.locator('.bug-item')).toContainText('第 13 頁的回報');
      await expect(pager.getByRole('button', { name: '第 13 頁' })).toHaveAttribute('aria-current', 'page');
      await expect(list).toBeFocused();
      await pager.getByRole('button', { name: '最後一頁' }).click();
      await expect(list.locator('.bug-item')).toContainText('第 25 頁的回報');
      await expect(pager.getByRole('button', { name: '下一頁' })).toBeDisabled();
      expect(requestedPages).toEqual([1, 13, 13, 25]);
    });

    for (const [status, title] of [['resolved', '已解決（待回報者確認）'], ['closed', '已關閉']]) {
      test(`${status} notes follow the large text setting on ${model}`, async ({ page }) => {
        await page.setViewportSize({ width, height });
        await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
        const note = `已核對原回報\n${'LongResolutionReference'.repeat(6)}`;
        await installMock(page, { ...detail, status, reporter_user_id: 42, status_logs: [{
          id: 1, to_status: status, note_display: note, created_at: '2026-09-09T10:00:00Z',
        }] });
        await page.goto('/bug-reports-pilot-mount.html');
        await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
        const banner = page.locator('.detail-card [data-slot="alert"]').filter({
          has: page.getByText(title, { exact: true }),
        });
        await expect(banner).toHaveRole('status');
        const resolution = banner.getByText(note.replace('\n', ' '), { exact: true });
        await expect(resolution).toHaveCSS('font-size', '19px');
        const metrics = await resolution.evaluate(node => ({
          wraps: node.getBoundingClientRect().height > parseFloat(getComputedStyle(node).lineHeight),
          overflows: node.scrollWidth > node.clientWidth + 1,
        }));
        expect(metrics).toEqual({ wraps: true, overflows: false });
        expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
        const { violations } = await new AxeBuilder({ page }).include('.detail-card [data-slot="alert"]')
          .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
        expect(violations).toEqual([]);
      });
    }

    test(`changing and closing report details keeps the selected report on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const latest = { ...normalBug, id: 102, title: '第二筆回報 ' + 'AcrossCampusLongReportIdentifier'.repeat(5) };
      const releaseFirst = Promise.withResolvers();
      await page.route('**/api/v1/bugs**', async route => {
        const url = new URL(route.request().url());
        if (url.pathname.endsWith('/101')) {
          await releaseFirst.promise;
          return width === 390
            ? route.fulfill({ json: detail })
            : route.fulfill({ status: 503, json: { message: '第一筆回報暫時無法載入' } });
        }
        if (url.pathname.endsWith('/102')) {
          return route.fulfill({ json: { ...detail, ...latest, description: '第二筆回報的詳情' } });
        }
        return route.fulfill({ json: { data: [normalBug, latest], total: 2, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      const firstRequested = page.waitForRequest(request => new URL(request.url()).pathname === '/api/v1/bugs/101');
      await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
      await firstRequested;
      const selected = page.getByRole('button', { name: /^第二筆回報/ });
      await selected.press('Enter');
      const panel = page.locator('.detail-card');
      const title = panel.getByRole('heading', { name: latest.title });
      await expect(title).toBeFocused();
      await expect(panel).toContainText('第二筆回報的詳情');
      const firstResponse = page.waitForResponse(response => new URL(response.url()).pathname === '/api/v1/bugs/101');
      releaseFirst.resolve();
      await (await firstResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(panel).toContainText('第二筆回報的詳情');
      await expect(panel.getByRole('alert')).toHaveCount(0);
      await expect(title).toHaveCSS('font-size', '24px');
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const close = panel.getByRole('button', { name: '關閉意見與建議詳情' });
      const closeBox = await close.boundingBox();
      expect(closeBox.width).toBeGreaterThanOrEqual(44);
      expect(closeBox.height).toBeGreaterThanOrEqual(44);
      expect(closeBox.x + closeBox.width).toBeLessThanOrEqual(width);
      await close.press('Enter');
      await expect(panel).toHaveCount(0);
      await expect(selected).toBeFocused();
    });

    test(`an earlier reply leaves a newly opened report draft intact on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const other = { ...normalBug, id: 102, title: '另一筆回報' };
      const releaseReply = Promise.withResolvers();
      const reads = [];
      const writes = [];
      await page.route('**/api/v1/bugs**', async route => {
        const request = route.request();
        const endpoint = new URL(request.url()).pathname;
        if (request.method() !== 'GET') {
          writes.push([endpoint, request.postDataJSON()]);
          if (writes.length === 1) {
            await releaseReply.promise;
            if (width === 402) return route.fulfill({ status: 503, json: { message: '原回報的留言送出失敗' } });
          }
          return route.fulfill({ json: { id: 19 + writes.length, ...request.postDataJSON() } });
        }
        if (endpoint.endsWith('/101') || endpoint.endsWith('/102')) {
          const selected = endpoint.endsWith('/101') ? normalBug : other;
          reads.push(selected.id);
          return route.fulfill({ json: { ...detail, ...selected } });
        }
        return route.fulfill({ json: { data: [normalBug, other], total: 2, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      const first = page.getByRole('button', { name: new RegExp(normalBug.title) });
      await first.press('Enter');
      const panel = page.locator('.detail-card');
      const draft = panel.getByPlaceholder('輸入留言...');
      await draft.fill('原回報的留言');
      const replySent = page.waitForRequest(request => request.method() === 'POST');
      await panel.getByRole('button', { name: '送出', exact: true }).click();
      await replySent;
      if (width === 390) {
        await page.getByRole('button', { name: /^另一筆回報/ }).press('Enter');
      } else {
        await panel.getByRole('button', { name: '關閉意見與建議詳情' }).press('Enter');
        await first.press('Enter');
      }
      await draft.fill('這段是重新開啟後的新草稿');
      const replyResponse = page.waitForResponse(response => response.request().method() === 'POST');
      releaseReply.resolve();
      await (await replyResponse).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(draft).toHaveValue('這段是重新開啟後的新草稿');
      await expect(panel.getByRole('alert')).toHaveCount(0);
      await expect(panel.getByRole('heading', { name: width === 390 ? other.title : normalBug.title })).toBeVisible();
      expect(reads).toEqual(width === 390 ? [101, 102] : [101, 101]);
      expect(writes).toEqual([['/api/v1/bugs/101/comments', { body: '原回報的留言', is_internal_note: false }]]);
      await panel.getByRole('button', { name: '送出', exact: true }).click();
      await expect(draft).toHaveValue('');
      expect(writes.at(-1)).toEqual([
        `/api/v1/bugs/${width === 390 ? 102 : 101}/comments`,
        { body: '這段是重新開啟後的新草稿', is_internal_note: false },
      ]);
    });

    test(`a late fix confirmation stays with its original report on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => {
        localStorage.setItem('alltrue_text_size', 'large');
        localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 42 } }));
      });
      const original = { ...normalBug, status: 'resolved', reporter_user_id: 42 };
      const other = { ...normalBug, id: 102, title: '另一筆處理中的回報', reporter_user_id: 42 };
      const releaseVerify = Promise.withResolvers();
      await page.route('**/api/v1/bugs**', async route => {
        const request = route.request();
        const { pathname, searchParams } = new URL(request.url());
        if (pathname === '/api/v1/bugs/101/reporter-verify') {
          expect(request.method()).toBe('POST');
          expect(searchParams.get('branch_id')).toBe('1');
          expect(request.postDataJSON()).toEqual({ verdict: 'confirmed' });
          await releaseVerify.promise;
          return route.fulfill({ json: { new_status: 'closed' } });
        }
        if (pathname.endsWith('/101') || pathname.endsWith('/102')) {
          return route.fulfill({ json: { ...detail, ...(pathname.endsWith('/101') ? original : other) } });
        }
        return route.fulfill({ json: { data: [original, other], total: 2, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html');
      await page.getByRole('button', { name: new RegExp(original.title) }).press('Enter');
      const panel = page.locator('.detail-card');
      const prompt = panel.getByRole('alert').filter({ hasText: '請確認問題是否已修好' });
      const reopen = prompt.getByRole('button', { name: '問題仍存在', exact: true });
      const confirm = prompt.getByRole('button', { name: '確認已修好', exact: true });
      for (const button of [reopen, confirm]) {
        await expect(button).toHaveCSS('font-size', '19px');
        const box = await button.boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x + box.width).toBeLessThanOrEqual(width);
      }
      const firstAction = await reopen.boundingBox();
      const secondAction = await confirm.boundingBox();
      expect(firstAction.y + firstAction.height).toBeLessThan(secondAction.y);
      const sent = page.waitForRequest(request => request.method() === 'POST');
      await confirm.click();
      await sent;
      await page.getByRole('button', { name: /^另一筆處理中的回報/ }).press('Enter');
      const status = panel.locator('.detail-grid').getByText('處理中', { exact: true });
      await expect(status).toBeVisible();
      const verified = page.waitForResponse(response => response.request().method() === 'POST');
      releaseVerify.resolve();
      await (await verified).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await expect(status).toBeVisible();
      await expect(panel.getByText('已確認問題修復。')).toHaveCount(0);
    });

    test(`report descriptions and the comment composer fit large text on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const longText = '很長的參考連結\n' + 'CourseScheduleSourceIdentifier'.repeat(8);
      await installMock(page, {
        ...detail, reporter_name: '測試人員', description: longText,
        comments: [{ ...detail.comments[0], body: longText }],
      });
      await page.goto(`/bug-reports-pilot-mount.html?mode=${width === 390 ? 'admin' : 'normal'}`);
      await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
      const panel = page.locator('.detail-card');
      const draft = panel.getByRole('textbox', { name: '留言內容' });
      const submit = panel.getByRole('button', { name: '送出', exact: true });
      const reporter = panel.getByText('測試人員', { exact: true });
      await expect(reporter).toHaveCSS('white-space', 'nowrap');
      expect(await reporter.evaluate(name => name.scrollWidth - name.clientWidth)).toBeLessThanOrEqual(1);
      await expect(panel.locator('.detail-description p')).toHaveCSS('font-size', '19px');
      await expect(panel.locator('.comment-body')).toHaveCSS('font-size', '19px');
      await expect(draft).toHaveCSS('font-size', '19px');
      await expect(submit).toBeDisabled();
      if (width === 390) await expect(panel.getByRole('checkbox', { name: /內部備註/ })).toBeVisible();
      await draft.fill('尚未送出的留言草稿');
      await expect(submit).toBeEnabled();
      await page.setViewportSize({ width, height: 560 });
      await submit.scrollIntoViewIfNeeded();
      await expect(submit).toBeInViewport({ ratio: 1 });
      for (const control of [draft, submit]) {
        const box = await control.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(44);
        expect(box.height).toBeGreaterThanOrEqual(44);
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(width);
      }
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const { violations } = await new AxeBuilder({ page }).include('.comment-form')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);
      await expect(draft).toHaveValue('尚未送出的留言草稿');

      await page.emulateMedia({ reducedMotion: 'reduce' });
      await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
      const backToTop = page.getByRole('button', { name: '回到頂部' });
      await expect(backToTop).toBeVisible();
      const panelBox = await panel.boundingBox();
      expect((await backToTop.boundingBox()).y).toBeGreaterThanOrEqual(panelBox.y + panelBox.height);
      await backToTop.click();
      await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
    });

    test(`the report status form can submit its evidence in portrait on ${model}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
      const writes = [];
      const sha = 'a'.repeat(40);
      const outcomes = { confirm: '已驗收此修正', reopen: '現象持續出現' };
      await page.route('**/api/v1/bugs**', route => {
        const request = route.request();
        const pathname = new URL(request.url()).pathname;
        if (request.method() !== 'GET') {
          writes.push([request.method(), pathname, request.postDataJSON()]);
          return route.fulfill({ json: { ok: true } });
        }
        if (pathname.endsWith('/101')) {
          return route.fulfill({ json: {
            ...detail,
            status: writes.length ? 'resolved' : 'in_progress',
            resolve_reply_outcomes: outcomes,
            safety_hold: true,
          } });
        }
        return route.fulfill({ json: { data: [normalBug], total: 1, current_page: 1, last_page: 1 } });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=admin');
      await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
      const report = page.locator('.detail-card');
      const release = report.getByRole('button', { name: '我看過了，解除鎖定', exact: true });
      const visibility = report.getByRole('button', { name: '設為內部', exact: true });
      const expectTouchTarget = async (button) => {
        await expect(button).toBeVisible();
        const { x, width: buttonWidth, height: buttonHeight } = await button.boundingBox();
        expect(buttonHeight).toBeGreaterThanOrEqual(44);
        expect(buttonWidth).toBeGreaterThanOrEqual(44);
        expect(x).toBeGreaterThanOrEqual(0);
        expect(x + buttonWidth).toBeLessThanOrEqual(width);
      };
      await expectTouchTarget(release);
      await expectTouchTarget(visibility);
      await expect(report.getByTestId('safety-hold')).toHaveCSS('font-size', '19px');
      await expect(release).toHaveCSS('font-size', '17px');
      await expect(visibility).toHaveCSS('font-size', '17px');
      const form = page.getByRole('region', { name: '更新回報狀態' });
      const state = form.getByLabel('更新狀態', { exact: true });
      const update = form.getByRole('button', { name: '更新', exact: true });
      await expect(update).toBeDisabled();
      await state.selectOption('resolved');
      const revision = form.getByLabel(/正式站版本 SHA/);
      await expect(revision).toHaveAttribute('aria-required', 'true');
      await expect(revision).toHaveCSS('font-size', '19px');
      await expect(revision).toHaveAccessibleDescription(/已解決必須附上正式站版本 SHA/);
      await expect(page.getByRole('textbox', { name: '留言內容' })).toHaveValue(/已驗收此修正[\s\S]*現象持續出現/);
      await expect(page.getByRole('button', { name: '送出', exact: true })).toBeDisabled();
      await form.getByLabel(/狀態備註/).fill('合成的直向驗收');
      await revision.fill(sha);
      await form.getByLabel(/部署執行 ID/).fill('12345');
      await form.getByLabel(/GitHub PR 網址/).fill('https://example.invalid/pull/22');
      await form.getByLabel('產品定性', { exact: true }).selectOption('bug');
      await form.getByLabel(/GitHub Issue 網址/).fill('https://example.invalid/issues/11');
      await page.setViewportSize({ width, height: 560 });
      await update.scrollIntoViewIfNeeded();
      await expect(update).toBeInViewport({ ratio: 1 });
      const boxes = await form.locator('button,input,select').evaluateAll(nodes =>
        nodes.map(node => node.getBoundingClientRect().toJSON()));
      expect(boxes.every(box => box.width >= 44 && box.height >= 44 && box.left >= 0 && box.right <= width)).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
      const { violations } = await new AxeBuilder({ page }).include('.admin-actions').include('[data-testid="safety-hold"]')
        .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
      expect(violations).toEqual([]);
      if (width === 390) await update.click();
      else await update.press('Enter');
      const statusUpdate = report.getByRole('status').filter({ hasText: '狀態已更新。' });
      await expect(statusUpdate).toBeVisible();
      const dismiss = report.getByRole('button', { name: '關閉', exact: true });
      await expectTouchTarget(dismiss);
      await expect(dismiss).toHaveCSS('font-size', '17px');
      await dismiss.click();
      await expect(statusUpdate).toHaveCount(0);
      expect(writes).toEqual([['POST', '/api/v1/bugs/101/status', {
        status: 'resolved', note: '合成的直向驗收', production_revision: sha, deploy_run_id: '12345',
        disposition: 'bug', github_issue_url: 'https://example.invalid/issues/11', github_pr_url: 'https://example.invalid/pull/22',
      }]]);
      await page.goto('/bug-reports-pilot-mount.html?mode=normal');
      await page.getByRole('button', { name: new RegExp(normalBug.title) }).press('Enter');
      await expect(page.locator('.detail-card .detail-grid')).toBeVisible();
      await expect(form).toHaveCount(0);
      expect(writes).toHaveLength(1);
    });

    test(`home-screen attachment preview returns to the same report on ${model}`, async ({ page, context }) => {
      await page.setViewportSize({ width, height });
      await page.addInitScript(() => Object.defineProperty(navigator, 'standalone', { value: true }));
      const attachments = [
        { id: 1, original_name: '橫向截圖.png', url: '/fixture-wide.svg' },
        { id: 2, original_name: '回報內容'.repeat(20) + '.png', url: '/fixture-tall.svg' },
      ];
      await installMock(page, { ...detail, attachments });
      await page.route('**/fixture-*.svg', route => {
        const tall = route.request().url().includes('tall');
        return route.fulfill({ contentType: 'image/svg+xml', body: `<svg xmlns="http://www.w3.org/2000/svg" width="${tall ? 700 : 1800}" height="${tall ? 1800 : 700}"><rect width="100%" height="100%" fill="steelblue"/></svg>` });
      });
      await page.goto('/bug-reports-pilot-mount.html?mode=normal');
      await page.locator('.bug-item').first().click();
      const draft = page.getByPlaceholder('輸入留言...');
      await draft.fill('尚未送出的留言');
      const url = page.url();
      for (const [index, attachment] of attachments.entries()) {
        const thumbnail = page.getByRole('button', { name: `查看附件 ${index + 1}：${attachment.original_name}` });
        if (test.info().project.use.hasTouch) await thumbnail.tap();
        else await thumbnail.click();
        const preview = page.getByRole('dialog', { name: attachment.original_name });
        const picture = preview.getByRole('img');
        await expect.poll(() => picture.evaluate(el => el.naturalWidth)).toBeGreaterThan(0);
        const back = preview.getByRole('button', { name: '返回回報' });
        for (const element of [preview, picture, back]) {
          const box = await element.boundingBox();
          expect(box).toBeTruthy();
          expect(box.x).toBeGreaterThanOrEqual(0);
          expect(box.y).toBeGreaterThanOrEqual(0);
          expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
          expect(box.y + box.height).toBeLessThanOrEqual(height + 1);
        }
        await expect.poll(async () => (await back.boundingBox()).height).toBeGreaterThanOrEqual(44);
        const a11y = await new AxeBuilder({ page }).include('[data-slot="dialog-content"]').analyze();
        expect(a11y.violations).toEqual([]);
        if (test.info().project.use.hasTouch) await back.tap();
        else await back.click();
        await expect(preview).toHaveCount(0);
        await expect(thumbnail).toBeFocused();
        await expect(draft).toHaveValue('尚未送出的留言');
        await expect(page).toHaveURL(url);
        expect(context.pages()).toHaveLength(1);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
      }
    });
  }

  test('home-screen attachment fallback downloads legacy files and returns to the report', async ({ page, context }) => {
    const attachments = [
      { id: 1, original_name: '舊附件.txt', mime_type: 'text/plain', url: '/fixture-file/1?signature=test' },
      { id: 2, original_name: '無法解碼.png', mime_type: 'image/png', url: '/fixture-file/2?signature=test' },
      { id: 3, original_name: '舊附件', url: '/fixture-file/3?signature=test' },
    ];
    await installMock(page, { ...detail, attachments });
    await page.route('**/fixture-file/**', route => route.fulfill({
      contentType: 'application/octet-stream',
      headers: { 'Content-Disposition': 'attachment', 'X-Content-Type-Options': 'nosniff' },
      body: 'synthetic attachment',
    }));
    await page.goto('/bug-reports-pilot-mount.html?mode=normal');
    await page.locator('.bug-item').first().click();
    const url = page.url();
    for (const [i, file] of attachments.entries()) {
      const thumb = page.getByRole('button', { name: `查看附件 ${i + 1}：${file.original_name}` });
      await thumb.click();
      const preview = page.getByRole('dialog');
      const downloadLink = preview.getByRole('link', { name: '下載附件' });
      await expect(downloadLink).toHaveAttribute('href', file.url);
      const downloaded = page.waitForEvent('download');
      await downloadLink.click();
      expect((await downloaded).url()).toContain(file.url);
      await preview.getByRole('button', { name: '返回回報' }).click();
      await expect(thumb).toBeFocused();
      await expect(page).toHaveURL(url);
      expect(context.pages()).toHaveLength(1);
    }
  });

  test('staff open the referenced course without following external report URLs', async ({ page, baseURL }) => {
    const mock = { ...detail, client_info: '' };
    await installMock(page, mock);
    await page.setViewportSize({ width: 390, height: 844 });
    const parameters = '?app_page=course-mgmt&branch_id=1&student_id=99&course_id=42';
    const app = new URL('/bug-reports-pilot-mount.html', String(baseURL));
    const reference = app.href + parameters;
    mock.client_info = JSON.stringify({ relatedReference: reference + '&discard=1#unused 共用方案編號 81' });
    await page.goto('/bug-reports-pilot-mount.html?mode=admin');
    await page.locator('.bug-item').first().click();
    await expect(page.getByRole('link', { name: '開啟課程' })).toHaveAttribute('href', reference);
    const contextCard = page.locator('.triage-context-card');
    await expect.poll(() => contextCard.evaluate(card => card.scrollWidth <= card.clientWidth + 1)).toBe(true);

    await page.goto('/bug-reports-pilot-mount.html?mode=normal');
    await page.locator('.bug-item').first().click();
    await expect(page.locator('.detail-description')).toBeVisible();
    await expect(page.getByRole('link', { name: '開啟課程' })).toHaveCount(0);

    mock.client_info = JSON.stringify({ relatedReference: 'https://external.invalid/' + parameters });
    await page.goto('/bug-reports-pilot-mount.html?mode=admin');
    await page.locator('.bug-item').first().click();
    await expect(page.locator('.triage-context-card')).toContainText('https://external.invalid/');
    await expect(page.getByRole('link', { name: '開啟課程' })).toHaveCount(0);
  });

  test('keeps the phone feedback dialog actions above persistent bottom navigation', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/bug-reports-pilot-mount.html?mode=launcher');
    await page.getByRole('button', { name: '提供意見與建議' }).click();

    const overlay = page.locator('[data-slot="dialog-overlay"]');
    const submit = page.getByRole('button', { name: '送出意見' });
    await expect(overlay).toBeVisible();
    await expect(submit).toBeVisible();
    await expect(submit).toBeDisabled();

    const layers = await page.evaluate(() => {
      const overlay = document.querySelector('[data-slot="dialog-overlay"]');
      const nav = document.querySelector('.mobile-bottom-nav');
      const submit = [...document.querySelectorAll('button')].find((node) => node.textContent?.trim() === '送出意見');
      if (!overlay || !nav || !submit) throw new Error('feedback dialog fixture is incomplete');
      const rect = submit.getBoundingClientRect();
      const top = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
      return {
        overlayZ: Number(getComputedStyle(overlay).zIndex),
        navZ: Number(getComputedStyle(nav).zIndex),
        submitReceivesPointer: top === submit || Boolean(top?.closest('button') === submit),
      };
    });
    expect(layers.overlayZ).toBeGreaterThan(layers.navZ);
    expect(layers.submitReceivesPointer).toBe(true);

    await page.locator('#bug-report-description').fill('點名仍在載入');
    await expect(submit).toBeEnabled();
    await submit.click({ trial: true });
  });

  test('keeps one clear reporter workflow across responsive widths', async ({ page }) => {
    await installVisualFonts({ page });
    await installMock(page);
    const consoleErrors = [];
    const failedRequests = [];
    page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('requestfailed', (request) => failedRequests.push(`${request.method()} ${request.url()}`));

    for (const viewport of viewports) {
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      await page.goto('/bug-reports-pilot-mount.html?mode=normal');
      await expect(page.locator('[data-guide="bugs-header"]').getByRole('heading', { name: '我的意見與建議', exact: true })).toBeVisible();
      await expect(page.getByRole('button', { name: /全部/ }).first()).toHaveAttribute('aria-pressed', 'true');
      await expect(page.locator('.bug-item')).toHaveCount(1);
      await expectNoOverflowAndReachableControls(page);
      await page.screenshot({ path: path.join(outDir, `populated-${viewport.name}.png`), fullPage: true });
    }
    expect(consoleErrors).toEqual([]);
    expect(failedRequests).toEqual([]);
  });

  test('provides keyboard-friendly filters and explicit loading, empty, error, and detail states', async ({ page }) => {
    await installMock(page);
    const failedDetail = Promise.withResolvers();
    let detailRequests = 0;
    await page.route('**/api/v1/bugs/101', async route => {
      if (++detailRequests === 1) {
        await failedDetail.promise;
        return route.fulfill({ status: 503, json: {} });
      }
      return route.fulfill({ json: detail });
    });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/bug-reports-pilot-mount.html?mode=normal');
    const pendingFilter = page.getByRole('button', { name: '處理中', exact: true });
    await pendingFilter.focus();
    await page.keyboard.press('Enter');
    await expect(pendingFilter).toHaveAttribute('aria-pressed', 'true');

    await page.goto('/bug-reports-pilot-mount.html?mode=loading');
    await expect(page.getByRole('status', { name: '正在載入意見與建議' })).toBeVisible();
    await expect(page.getByRole('heading', { name: '我的意見與建議', exact: true })).toBeVisible();

    await page.goto('/bug-reports-pilot-mount.html?mode=empty');
    await expect(page.getByText('目前沒有意見與建議', { exact: true })).toBeVisible();

    await page.goto('/bug-reports-pilot-mount.html?mode=error');
    await expect(page.getByRole('alert')).toContainText('無法載入意見與建議');
    await page.evaluate(() => { window.__bugsRetryAllowed = true; });
    await page.getByRole('button', { name: '重試' }).click();
    await expect(page.locator('.bug-item')).toHaveCount(1);

    await page.locator('.bug-item').click();
    const reportDetail = page.locator('.detail-card');
    const detailTitle = reportDetail.getByRole('heading', { name: normalBug.title, exact: true });
    try {
      await expect(reportDetail.getByRole('status')).toHaveText('正在載入意見與建議詳情');
    } finally {
      failedDetail.resolve();
    }
    const detailError = reportDetail.getByRole('alert');
    await expect(detailError).toContainText('無法載入意見與建議詳情');
    await detailError.getByRole('button', { name: '重試', exact: true }).press('Enter');
    await expect(detailTitle).toBeFocused();
    await expect(reportDetail.getByText(normalBug.description, { exact: true })).toBeVisible();
    await expect(detailError).toHaveCount(0);
    expect(detailRequests).toBe(2);
    await expect(page.getByRole('button', { name: '關閉意見與建議詳情' })).toBeVisible();
    await page.getByRole('button', { name: '關閉意見與建議詳情' }).click();
    await expect(page.locator('.detail-card')).toHaveCount(0);

    await page.goto('/bug-reports-pilot-mount.html?mode=no-branch');
    await expect(page.getByText('請先選擇分校', { exact: true })).toBeVisible();
  });

  test('keeps long Chinese content readable at mobile width', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/bug-reports-pilot-mount.html?mode=long');
    await expect(page.locator('.bug-item')).toContainText('很長的意見與建議標題');
    await expectNoOverflowAndReachableControls(page);
    expect(await page.locator('.bug-item').evaluate((node) => node.getBoundingClientRect().height)).toBeGreaterThan(44);
  });
  test('distinguishes receipt-backed support from a same-author human reply', async ({ page }) => {
    const replies = [detail.comments[0],
      { id: 2, author_user_id: 7, author_name: '同一位回報者', origin: 'support', created_at: '2026-11-18T01:00:00Z', body: '請補充目前看不到的日期與頁面。', is_internal_note: false },
      { id: 3, author_user_id: 7, author_name: '同一位回報者', origin: 'reporter', created_at: '2026-11-18T01:01:00Z', body: '請補充目前看不到的日期與頁面。', is_internal_note: false }];
    await installMock(page, { ...detail, comments: replies });
    for (const width of [375, 1280]) {
      await page.setViewportSize({ width, height: 1000 });
      await page.goto('/bug-reports-pilot-mount.html?mode=normal');
      await page.locator('.bug-item').click();
      const comments = page.locator('.comment-item');
      await expect(comments).toHaveCount(3);
      await expect(comments.nth(1).getByTestId('support-comment-origin')).toHaveText('支援回覆');
      await expect(comments.nth(2).getByTestId('support-comment-origin')).toHaveCount(0);
      await expect(comments.nth(0).getByTestId('support-comment-origin')).toHaveCount(0);
      await expect(comments.nth(1).locator('.comment-author')).toHaveText('同一位回報者');
      await expect(comments.nth(2).locator('.comment-author')).toHaveText('同一位回報者');
      await expectNoOverflowAndReachableControls(page);
      await page.locator('.comments-section').screenshot({ path: path.join(outDir, `support-origin-${width}.png`) });
    }
  });

});
