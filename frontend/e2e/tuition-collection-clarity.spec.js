import { test, expect } from '@playwright/test';
import { whileResponsesPaused } from './fixtures/whileResponsesPaused.js';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import AxeBuilder from '@axe-core/playwright';
import { dismissOverlays } from './fixtures/dismissOverlays.js';

test.describe('billing renewal on iPhone', () => {
  test.use({ hasTouch: true, isMobile: true });

  for (const [width, height, schedule, fromList = false] of [
    [390, 844, 'fixed'], [402, 874, 'fixed'], [390, 844, 'manual'], [402, 874, 'legacy'], [390, 844, 'change'], [1024, 900, 'partner'],
    [412, 915, 'change', true],
  ]) {
    const scenario = fromList ? 'returns to just the remaining count renewal after confirming #6752'
      : `shows the existing teacher and ${schedule} lesson schedule`;
    test(`${scenario} @${width}`, async ({ page, baseURL }) => {
      const director = { id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false };
      const student = { id: 99, name: '合成續課學生', status: 'active', enable: 1 };
      const teacher = '測試固定課程教師姓名換行驗證';
      const course = {
        id: 42, student_id: student.id, student_name: student.name, subject: 'Math', subject_name: '數學',
        class_type: 'one_on_one', schedule_mode: 'count', payment_type: 'session',
        payment_status: 'renew_needed', payable_outstanding: 0, sessions_purchased: 8,
        sessions_used: 7, remaining_sessions: 1, rate_per_30min: 1000, rate_unit: 'session',
        status: 'active', branch_id: schedule === 'change' ? 2 : 1, student: { CampusID: 1 }, teacher_id: 3000, teacher_name: teacher,
        teaching_campus_id: schedule === 'partner' ? 3 : null,
        scheduling_policy: schedule === 'manual' ? 'manual_occurrence' : 'auto_recurrence',
        ...(schedule === 'legacy'
          ? { day_of_week: 3, start_time: '15:00', duration_hours: 1 }
          : { day_time_slots: [{ day: 2, start_time: '16:15', duration_hours: 0.8, duration_minutes: 50 }, { day: 4, start_time: '18:00', duration_hours: 1 }] }),
      };
      const renewals = [];
      const otherRows = [
        { ...course, id: 43, student_id: 100, student_name: '合成月結', schedule_mode: 'date', payment_status: 'monthly_due_soon' },
        { ...course, id: 44, student_id: 101, student_name: '合成下一筆', remaining_sessions: 3 },
        { ...course, id: 45, student_id: 102, student_name: '合成未繳', payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 2000 },
      ];
      const previews = [];
      await page.setViewportSize({ width, height });
      await page.addInitScript((user) => {
        localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
        localStorage.setItem('alltrue_text_size', 'large');
        localStorage.setItem('app_branch', '1');
        Object.defineProperty(navigator, 'standalone', { value: true });
      }, director);
      await page.route('**/*', (route) => new URL(route.request().url()).origin === new URL(baseURL).origin
        ? route.fallback() : route.abort('blockedbyclient'));
      await page.route('**/api/v1/**', (route) => {
        const request = route.request();
        const { pathname } = new URL(request.url());
        if (pathname === '/api/v1/me') return route.fulfill({ json: director });
        if (pathname === '/api/v1/branches' || pathname === '/api/v1/campuses') {
          return route.fulfill({ json: [{ id: 1, name: '合成分校', code: 'local' }] });
        }
        if (pathname.endsWith('/pin/status')) return route.fulfill({ json: { verified: true, pin_set: true } });
        if (pathname === '/api/v1/alerts/tuition') {
          const rows = fromList ? [...otherRows, ...(renewals.length ? [] : [course])] : [course];
          return route.fulfill({ json: rows });
        }
        if (pathname === '/api/v1/students') return route.fulfill({ json: { data: [student], total: 1 } });
        if (pathname.endsWith('/active-courses')) return route.fulfill({ json: { courses: [{
          id: course.id, subject_name: course.subject_name, teacher_id: course.teacher_id,
          class_type: course.class_type, payment_type: course.payment_type, scheduling_policy: course.scheduling_policy,
          teaching_campus_id: course.teaching_campus_id,
        }] } });
        if (pathname === '/api/v1/student-classes') return route.fulfill({ json: { data: [course], total: 1 } });
        if (request.method() !== 'GET' && pathname.endsWith('/purchase-batch')) renewals.push(pathname);
        if (pathname === '/api/v1/teachers') {
          const params = new URL(request.url()).searchParams;
          if (!params.has('teaching_campus_id')) return route.fulfill({ json: [{ id: 52, name: '待審老師', branch_ids: [1] }] });
          expect(params.get('student_id')).toBe('99');
          const partner = schedule === 'partner';
          expect(params.get('teaching_campus_id')).toBe(partner ? '3' : '1');
          return route.fulfill({ json: partner ? [{ id: 51, name: '合作分校老師' }] : [{ id: 50, name: '新老師' }] });
        }
        if (pathname.endsWith('/42/renewal-preview')) {
          const payload = request.postDataJSON();
          previews.push(payload);
          return route.fulfill({ json: { preview_id: 'preview-42', state_hash: 'snapshot-42', mode: 'purchase_batch',
            severity: 'ok', source_course: { id: 42 }, proposed_course: { teacher_id: payload.teacher_id, sessions: 8,
              start_date: '2027-01-05', end_date: '2027-01-28', charge: 8000 }, billing: { amount_due: 8000 },
            schedule: { day_time_slots: payload.day_time_slots, created_sessions: 8, first_session_date: '2027-01-05', last_session_date: '2027-01-28' } } });
        }
        if (pathname.endsWith('/42/renewal-confirm')) {
          const body = request.postDataJSON();
          renewals.push(body);
          return route.fulfill({ status: 201, json: { preview_id: body.preview_id, mode: 'purchase_batch', receipt_id: 'receipt-62',
            new_course: { id: 62, session_count: 8, teacher_id: body.payload.teacher_id, charge: 8000, paid: 0, created_sessions: 8,
              first_session_date: '2027-01-05', last_session_date: '2027-01-28' } } });
        }
        return route.fulfill({ json: { data: [], total: 0 } });
      });

      await page.goto('/app-pilot-mount.html?app_page=tuition-collect&branch_id=1');
      await expect(page.locator('html')).toHaveAttribute('data-text-size', 'large');
      await dismissOverlays(page);
      const chip = page.getByTestId('bill-filter-renew');
      const billRows = page.locator('[data-testid^="bill-row-"]');
      if (fromList) {
        await expect(chip).toHaveText('堂數制續課 2');
        const search = page.getByTestId('bill-search');
        await search.fill('合成未繳');
        await page.getByTestId('bill-pick-c45').tap();
        await expect(page.getByTestId('bill-bulk')).toBeVisible();
        await chip.tap();
        await expect(page.getByTestId('bill-bulk')).toHaveCount(0);
        await search.clear();
        await expect(chip).toHaveAttribute('aria-pressed', 'true');
        await expect(billRows).toHaveCount(2);
        await expect(billRows.first()).toContainText('合成續課學生');
        await billRows.first().getByRole('button', { name: /^續課：/ }).tap();
      } else {
        await page.getByTestId('billing-guide-start').tap();
        await page.getByRole('button', { name: '去續課', exact: true }).tap();
      }
      const renewal = page.getByRole('dialog', { name: '續課 — 數學', exact: true });
      await expect(renewal).toBeVisible();
      // Read target dimensions after the dialog's opening scale animation settles.
      await renewal.evaluate(el => Promise.allSettled(el.getAnimations().map(animation => animation.finished)));
      await expect(renewal.getByText('原課程老師', { exact: true })).toBeVisible();
      const teacherValue = renewal.getByText(teacher, { exact: true });
      const scheduleValue = renewal.getByText('原課程上課時段', { exact: true }).locator('..').locator('dd');
      if (schedule === 'manual') {
        await expect(scheduleValue).toHaveText('逐堂安排');
      } else if (schedule === 'legacy') {
        await expect(scheduleValue).toHaveText('週三 15:00~16:00');
      } else {
        await expect(scheduleValue).toContainText('週二 16:15~17:05 50 分鐘');
        await expect(scheduleValue).toContainText('週四 18:00~19:00');
      }
      expect(await renewal.evaluate((dialog) => dialog.scrollWidth - dialog.clientWidth)).toBeLessThanOrEqual(1);
      const dialogBounds = await renewal.boundingBox();
      for (const control of [teacherValue, scheduleValue, renewal.getByLabel('新批次開始日期'), renewal.getByLabel('新批次單堂費用')]) {
        await expect(control).toBeVisible();
        const bounds = await control.boundingBox();
        expect(bounds.x).toBeGreaterThanOrEqual(dialogBounds.x - 1);
        expect(bounds.x + bounds.width).toBeLessThanOrEqual(dialogBounds.x + dialogBounds.width + 1);
      }
      const confirm = renewal.getByRole('button', { name: '確認續課', exact: true });
      await expect(confirm).toBeEnabled();
      const cancel = renewal.getByRole('button', { name: '取消', exact: true });
      expect((await confirm.boundingBox()).height).toBeGreaterThanOrEqual(44);
      expect((await cancel.boundingBox()).height).toBeGreaterThanOrEqual(44);
      if (schedule === 'change' || schedule === 'partner') {
        const picker = renewal.getByLabel('新批次老師', { exact: true });
        const teacherId = schedule === 'partner' ? 51 : 50;
        await expect(picker.locator('option')).toHaveCount(2);
        await picker.selectOption(String(teacherId));
        await expect(picker.getByText('待審老師')).toHaveCount(0);
        const start = renewal.getByLabel('開始時間', { exact: true }).first();
        await expect(start).toHaveValue('16:15');
        await start.fill('15:30');
        await expect(renewal.getByLabel('課長（分鐘）').first()).toHaveValue('50');
        await renewal.getByLabel('新批次開始日期', { exact: true }).fill('2027-01-05');
        await renewal.getByLabel('新批次單堂費用', { exact: true }).fill('1000');
        await expect(teacherValue).toHaveText(teacher);
        const out = process.env.UI_FOUNDATION_SHOT_DIR;
        if (out) await page.screenshot({ path: path.join(out, 'new-batch-' + width + '.png') });
        await expect(scheduleValue).toContainText('16:15');
        await expect(confirm).toBeEnabled();
        await confirm.tap();
        const review = page.getByRole('alertdialog', { name: '核對新批次' });
        await expect(review).toContainText(schedule === 'partner' ? '合作分校老師' : '新老師');
        await expect(review).toContainText('2027-01-05');
        await expect(review).toContainText('週二 15:30~16:20 50 分鐘');
        await expect(review).toContainText('8,000');
        await review.evaluate(el => Promise.allSettled(el.getAnimations().map(animation => animation.finished)));
        if (out) await page.screenshot({ path: path.join(out, 'new-batch-review-' + width + '.png'), animations: 'disabled' });
        await review.getByTestId('confirm-dialog-cancel').tap();
        await expect(review).toHaveCount(0);
        expect(renewals).toEqual([]);
        await expect(start).toHaveValue('15:30');
        await confirm.tap();
        await review.getByTestId('confirm-dialog-confirm').tap();
        await expect(renewal).toHaveCount(0);
        expect(previews).toHaveLength(2);
        expect(renewals).toHaveLength(1);
        const { mode, ...payload } = previews[1];
        expect(mode).toBe('purchase_batch');
        expect(payload.teacher_id).toBe(teacherId);
        expect(payload.price_per_session).toBe(1000);
        expect(payload.day_time_slots[0]).toEqual({ day: 2, start_time: '15:30', duration_minutes: 50 });
        expect(renewals[0]).toEqual({ preview_id: 'preview-42', state_hash: 'snapshot-42', mode, payload });
        if (fromList) {
          await page.goBack();
          await expect(chip).toHaveAttribute('aria-pressed', 'true');
          await expect(chip).toHaveText('堂數制續課 1');
          await expect(billRows).toHaveCount(1);
          await expect(billRows.first()).toContainText('合成下一筆');
        }
      } else {
        await cancel.tap();
        await expect(renewal).toHaveCount(0);
        expect(renewals).toEqual([]);
      }
    });
  }
});

for (const viewport of [{ width: 390, height: 844 }, { width: 402, height: 874 }]) {
  test(`in-app #643 blocked partial refund points to the original receipt @${viewport.width}`, async ({ page }) => {
    const course = { id: 701, student_id: 99, student_name: '合成部分付款學生', subject: '數學',
      schedule_mode: 'count', payment_status: 'partial', charge: 8000, paid_amount: 2000,
      payable_status: 'invoiced', payable_outstanding: 6000, payable_invoice_id: 702, stop: false };
    const receipt = { report_id: 703, student_class_id: 701, student_id: 99, student_name: course.student_name,
      subject: course.subject, receipt_no: 'R20261204001', payment_date: '2026-12-04',
      status: 'confirmed', amount: 2000, cash_amount: 2000, total_amount: 2000 };
    const writes = [];
    page.on('request', request => {
      if (request.method() !== 'GET' && new URL(request.url()).pathname.startsWith('/api/v1/')) writes.push(request.method());
    });
    await page.setViewportSize(viewport);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
    await page.route('**/api/v1/students**', route => route.fulfill({ json: [{ id: 99, name: course.student_name, status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: [course] }));
    await page.route('**/api/v1/accounting/ledger?**', route => route.fulfill({ json: {
      student: { id: 99, name: course.student_name }, scope: { student_class_id: 701 },
      summary: {}, courses: [course], receipts: [receipt], anomalies: [],
      invoices: [{ id: 702, student_class_id: 701, status: 'partial', total_amount: 8000,
        outstanding_amount: 6000, calculated_applied_amount: 2000, payments: [] }],
    } }));
    await page.route('**/api/v1/accounting/payments?**', route => route.fulfill({ json: { data: [receipt], summary: { total_count: 1 } } }));
    await page.route('**/api/v1/student-classes/701/refund/preview', route => route.fulfill({
      status: 422, json: { errors: { course: ['這門課還有未繳金額，請先在帳務處理完再退費。'] } },
    }));
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-documents-c701').click();
    const ledger = page.getByRole('dialog', { name: '合成部分付款學生的帳務', exact: true });
    await ledger.getByTestId('contract-card-701').locator('button[aria-haspopup="menu"]').press('ArrowDown');
    await page.getByRole('menuitem', { name: '退費', exact: true }).click();

    const refund = page.getByRole('dialog', { name: '退費', exact: true });
    await expect(refund.getByRole('alert')).toContainText('這門課還有未繳金額');
    const guidance = refund.getByTestId('refund-correction-guidance');
    await expect(guidance).toContainText('核對原收據');
    await expect(guidance).toHaveCSS('font-size', '15px');
    await expect(refund.getByRole('button', { name: '確認退費', exact: true })).toBeDisabled();
    expect(await refund.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await refund.getByRole('button', { name: '取消', exact: true }).click();
    await ledger.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
    await page.getByRole('tab', { name: '收款紀錄', exact: true }).click();
    const originalReceipt = page.getByRole('row').filter({ hasText: receipt.receipt_no });
    await originalReceipt.getByRole('button', { name: /^撤銷/ }).click();
    await expect(page.getByTestId('tc-void-dialog')).toBeVisible();
    expect(writes).toEqual([]);
  });
}

for (const width of [390, 1440]) for (const theme of ['light', 'dark']) {
  test(`In-App564: grouped contract periods keep owed priority and every record ${theme} @${width}`, async ({ page }, info) => {
    const errors = []; const writes = [];
    let openedOldFirst = false;
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('request', (r) => { if (new URL(r.url()).pathname.startsWith('/api/v1/') && r.method() !== 'GET') writes.push(r.url()); });
    await page.setViewportSize({ width, height: 950 });
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await page.addInitScript((theme) => {
      document.addEventListener('DOMContentLoaded', () => { document.documentElement.classList.toggle('dark', theme === 'dark'); document.documentElement.dataset.theme = theme; }, { once: true });
    }, theme);
    await page.route('**/*', (r) => ['127.0.0.1', 'localhost'].includes(new URL(r.request().url()).hostname) ? r.fallback() : r.abort());
    await page.route('**/api/v1/**', (r) => r.fulfill({ json: { data: [] } }));
    await installMock(page);
    const c = (id, subject, start_date, paid = true) => ({ id, subject, start_date, schedule_mode: 'count', paid, charge: 1000, stop: false });
    const courses = [c(1, '數學', '2026-08-08'), c(2, '英文', '2026-09-23'), c(3, '數學', '2026-10-08', false),
      c(4, '化學', '2026-10-02', false), c(5, '英文', '2026-10-07', false), c(6, '數學', '2026-10-09'),
      c(7, '英文', '2026-01-01', false), { ...c(8, '生物', '2026-10-01'), schedule_mode: 'date' },
      c(9, '歷史', '2026-10-01', false)];
    await page.route('**/api/v1/students**', (r) => r.fulfill({ json: [{ id: 99, name: '合成排序學生', status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', (r) => r.fulfill({ json: [{ id: openedOldFirst ? 1 : 6, student_id: 99, student_name: '合成排序學生', subject: '數學',
      schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000 }] }));
    await page.route('**/api/v1/accounting/ledger?**', (r) => r.fulfill({ json: {
      student: { id: 99, name: '合成排序學生' }, scope: { student_class_id: openedOldFirst ? 1 : 6 }, summary: {}, courses, anomalies: [],
      receipts: [{ report_id: 15, student_class_id: 9, status: 'pending', amount: 1000 }],
      invoices: openedOldFirst ? [] : [
        { id: 17, student_class_id: 7, status: 'unpaid', total_amount: 1000, outstanding_amount: 1000, calculated_applied_amount: 0, payments: [] },
        { id: 18, student_class_id: 8, status: 'paid', total_amount: 1000, outstanding_amount: 0, calculated_applied_amount: 1000, payments: [] },
      ],
    } }));
    await page.route('**/api/v1/accounting/monthly-drafts?**', (r) => r.fulfill({ json: { data: [
      { student_class_id: 8, status: 'ready', proposed_end_date: '2099-12-31' },
    ] } }));
    await page.route('**/api/v1/accounting/contracts/*/sessions', (r) => {
      const id = Number(new URL(r.request().url()).pathname.split('/').at(-2));
      return r.fulfill({ json: { ...courses.find((x) => x.id === id), sessions: [] } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-search').fill('合成排序學生');
    await page.getByTestId('bill-documents-c6').click();
    const ledger = page.getByRole('dialog', { name: '合成排序學生的帳務', exact: true });
    const cards = ledger.locator('.ledger-contracts > [data-testid^="contract-card-"]');
    await expect(cards).toHaveCount(9);
    const ids = await cards.evaluateAll((els) => els.map((el) => Number(el.dataset.testid.replace('contract-card-', ''))));
    expect(ids.slice(0, 3)).toEqual([9, 7, 8]);
    await expect(ledger.getByTestId('contract-card-8').getByTestId('contract-issue')).toBeVisible();
    await expect(ledger.getByTestId('ledger-contracts')).toBeVisible();
    expect(await ledger.getByTestId('ledger-contracts').evaluate((section) =>
      ['invoices', 'receipts'].every((name) => Boolean(section.compareDocumentPosition(
        section.parentElement.querySelector(`[data-testid="ledger-fold-${name}"]`),
      ) & Node.DOCUMENT_POSITION_FOLLOWING)))).toBe(true);
    expect(ids.filter((id) => [1, 3, 6].includes(id))).toEqual([6, 3, 1]);
    expect(ids.filter((id) => [2, 5].includes(id))).toEqual([5, 2]);
    expect(ids.indexOf(1) - ids.indexOf(6)).toBe(2);
    await expect(ledger.getByTestId('contract-focused')).toBeVisible();
    await expect(ledger.getByTestId('contract-card-3').getByTestId('contract-record')).toBeVisible();
    const scan = await new AxeBuilder({ page }).include('.ledger-contracts').analyze();
    expect(scan.violations.filter((v) => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    await ledger.getByTestId('contract-card-6').getByTestId('contract-toggle').click();
    await ledger.evaluate((el) => { el.scrollTop = 0; });
    const shot = info.outputPath(`contract-order-${width}.png`);
    await ledger.screenshot({ path: shot }); await info.attach('contract-order', { path: shot, contentType: 'image/png' });
    await ledger.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
    openedOldFirst = true;
    await page.reload();
    await page.getByTestId('bill-search').fill('合成排序學生');
    await page.getByTestId('bill-documents-c1').click();
    await expect(ledger.getByTestId('contract-card-1').getByTestId('contract-focused')).toBeInViewport();
    expect(writes).toEqual([]); expect(errors).toEqual([]);
  });
}

for (const width of [390, 1440]) for (const nav of ['initial target', 'followed invoice']) {
  test(`in-app #593 delayed drafts preserve the ${nav} @${width}`, async ({ page }) => {
    const target = { id: 42, student_id: 99, student_name: '合成定位學生', subject: '合成數學',
      schedule_mode: 'date', start_date: '2026-06-01', charge: 1000, paid: false };
    const other = Array.from({ length: 22 }, (_, i) => ({ ...target, id: i + 60, paid: true, start_date: '2026-10-01' }));
    const invoice = { id: 501, student_class_id: 65, status: 'paid', total_amount: 1000, outstanding_amount: 0, calculated_applied_amount: 1000, payments: [] };
    let releaseDrafts;
    const draftsReady = new Promise((resolve) => { releaseDrafts = resolve; });
    await page.setViewportSize({ width, height: 850 });
    await page.route('**/*', (r) => ['127.0.0.1', 'localhost'].includes(new URL(r.request().url()).hostname) ? r.fallback() : r.abort());
    await page.route('**/api/v1/**', (r) => r.fulfill({ json: { data: [] } }));
    await installMock(page);
    await page.route('**/api/v1/students**', (r) => r.fulfill({ json: [{ id: 99, name: target.student_name, status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', (r) => r.fulfill({ json: [
      { ...target, payment_status: 'unpaid', payable_status: 'unbilled' },
    ] }));
    await page.route('**/api/v1/accounting/ledger?**', (r) => r.fulfill({ json: {
      student: { id: 99, name: target.student_name }, scope: { student_class_id: target.id }, summary: {},
      courses: [...other, target], invoices: [invoice], receipts: [], anomalies: [],
    } }));
    await page.route('**/api/v1/accounting/monthly-drafts?**', async (r) => {
      await draftsReady;
      await r.fulfill({ json: { data: [{ student_class_id: target.id, status: 'ready', proposed_end_date: '2099-12-31' }] } });
    });

    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-documents-c42').click();
    const ledger = page.getByRole('dialog', { name: '合成定位學生的帳務', exact: true });
    const cards = ledger.locator('.ledger-contracts > [data-testid^="contract-card-"]');
    const linkedBill = ledger.getByTestId('ledger-invoice-toggle-501');
    try {
      await expect(cards.last()).toHaveAttribute('data-testid', 'contract-card-42');
      await expect(cards.last().getByTestId('contract-focused')).toBeInViewport();
      if (nav === 'followed invoice') {
        const menu = ledger.getByTestId('contract-card-65').locator('button[aria-haspopup="menu"]');
        await menu.press('ArrowDown');
        const documents = page.getByRole('menuitem', { name: '查看帳單與收據' });
        await expect(documents).toBeVisible();
        await documents.press('Enter');
        await expect(linkedBill).toBeFocused();
        await expect(linkedBill).toBeInViewport();
      }
    } finally {
      releaseDrafts();
    }
    await expect(cards.first()).toHaveAttribute('data-testid', 'contract-card-42');
    if (nav === 'followed invoice') {
      await expect(linkedBill).toBeFocused();
      await expect(linkedBill).toBeInViewport();
    } else {
      await expect(cards.first().getByTestId('contract-focused')).toBeInViewport();
    }
  });
}

// #4148: real page -> scoped ledger -> existing receipt modal, synthetic data only.
for (const width of [375, 1280]) for (const [size, theme] of [['standard', 'light'], ['large', 'light'], ['standard', 'dark']]) {
  test(`4148 linked and historic receipt lookup ${size}/${theme} @${width}`, async ({ page }, info) => {
    const errors = []; const writes = []; const receiptIds = []; const ledgerQueries = []; const coverage = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('request', r => {
      const u = new URL(r.url());
      if (u.pathname.startsWith('/api/v1/') && r.method() !== 'GET') writes.push(u.pathname);
      if (/^\/api\/v1\/invoices\/.*\/slip-data$/.test(u.pathname)) coverage.push(u.pathname);
    });
    await page.setViewportSize({ width, height: 900 });
    await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
    await page.addInitScript(({ size, theme }) => {
      localStorage.setItem('alltrue_text_size', size);
      const apply = () => { document.documentElement.dataset.textSize = size; document.documentElement.classList.toggle('dark', theme === 'dark'); document.documentElement.dataset.theme = theme; };
      document.addEventListener('DOMContentLoaded', apply, { once: true });
    }, { size, theme });
    await page.route('**/*', r => ['127.0.0.1', 'localhost'].includes(new URL(r.request().url()).hostname) ? r.fallback() : r.abort());
    await page.route('**/api/v1/**', r => {
      return r.fulfill({ json: { data: [] } });
    });
    await installMock(page);
    await page.route('**/api/v1/students**', r => r.fulfill({ json: [{ id: 5, name: '合成學生', status: 'active', enable: 1 }, { id: 99, name: '合成暫停學生', status: 'paused', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', r => r.fulfill({ json: [{ id: 42, student_id: 5, student_name: '合成學生', subject: '合成數學', schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000, remaining_sessions: 4 }] }));
    await page.route('**/api/v1/accounting/ledger?**', r => {
      const q = new URL(r.request().url()).searchParams; ledgerQueries.push(Object.fromEntries(q));
      const historic = q.get('student_id') === '99';
      const receipts = [
        [801, 501, 71, 500, '2026-11-01', 'cash'],
        [802, 501, 72, 900, '2026-11-03', 'transfer'],
        [803, 503, 73, 700, '2026-11-04', 'cash'],
      ].map(([report_id, invoice_id, payment_id, amount, payment_date, payment_method]) => ({
        report_id, invoice_id, payment_id, amount, payment_date, payment_method,
        student_class_id: 42, status: 'confirmed', subject: '合成數學',
      }));
      const invoices = [[501, 2400, 1400], [502, 800, 0], [503, 700, 700]].map(([id, total_amount, applied]) => ({
        id, invoice_no: `合成帳單${id}`, subject_name: '合成數學', first_session_date: '2026-11-01', billing_period: '2026-11',
        student_class_id: 42, status: total_amount === applied ? 'paid' : applied ? 'partial' : 'unpaid', total_amount,
        calculated_applied_amount: applied, outstanding_amount: total_amount - applied,
        payments: receipts.filter(receipt => receipt.invoice_id === id).map(receipt => ({
          id: receipt.payment_id, report_id: receipt.report_id, report_status: 'confirmed', receipt_no: `合成收據${receipt.report_id}`,
          amount: receipt.amount, applied_amount: receipt.amount, application_status: 'applied', method: receipt.payment_method, paid_at: receipt.payment_date,
        })),
        // server: the latest receipt still standing, capped by what the bill has applied
        standing_payment: { 501: { paid_at: '2026-11-03', amount: 900 }, 503: { paid_at: '2026-11-04', amount: 700 } }[id],
      }));
      return r.fulfill({ json: {
        student: { id: historic ? 99 : 5, name: historic ? '合成暫停學生' : '合成學生' },
        scope: { student_class_id: historic ? null : 42 }, summary: {}, courses: [], anomalies: [],
        invoices: historic ? [] : invoices,
        receipts: historic ? [{ report_id: 900, invoice_id: null, amount: 200, status: 'confirmed', payment_method: 'cash' }] : receipts,
      } });
    });
    await page.route('**/api/v1/payment-reports/*/receipt', r => {
      const id = Number(new URL(r.request().url()).pathname.split('/').at(-2)); receiptIds.push(id);
      const transfer = id === 802;
      return r.fulfill({ json: {
        receipt_no: `合成收據${id}`, amount: transfer ? 900 : 500, payment_date: transfer ? '2026-11-03' : '2026-11-01',
        payment_method: transfer ? 'transfer' : 'cash', status: 'confirmed', student_name: '合成學生', subject: '合成數學',
      } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await page.getByTestId('bill-search').fill('合成學生');
    await page.getByTestId('bill-documents-c42').focus();
    await page.keyboard.press('Enter');
    const ledger = page.getByRole('dialog', { name: '合成學生的帳務', exact: true });
    const linked = page.getByTestId('ledger-invoice-payments-501');
    await expect(linked.getByRole('button', { name: /查看收據/ })).toHaveCount(2);
    await expect(ledger.getByTestId('ledger-invoice-toggle-502')).toBeVisible();
    await expect(ledger.getByTestId('ledger-invoice-payments-502')).toHaveCount(0);
    const repeated = ledger.getByTestId('ledger-receipt-repeated-803');
    const matchingReceiptRow = ledger.getByTestId('ledger-receipt-view-803').locator('..');
    const firstReceiptRow = ledger.getByTestId('ledger-receipt-view-801').locator('..');
    const secondReceiptRow = ledger.getByTestId('ledger-receipt-view-802').locator('..');
    await expect(repeated).toBeVisible();
    await expect(repeated).toContainText('合成收據803');
    await expect(repeated).toHaveAccessibleName('查看對應帳單 · 合成收據803');
    await repeated.press('Enter');
    await expect(ledger.getByTestId('ledger-invoice-toggle-503')).toBeFocused();
    await expect(matchingReceiptRow).not.toContainText('NT$ 700');
    await expect(firstReceiptRow).toContainText(/NT\$ 500.*2026\/11\/01.*現金/);
    await expect(secondReceiptRow).toContainText(/NT\$ 900.*2026\/11\/03.*匯款/);
    const invoiceFold = ledger.getByTestId('ledger-fold-invoices');
    await invoiceFold.click();
    await expect(repeated).toHaveCount(0);
    await expect(matchingReceiptRow).toContainText('NT$ 700');
    await invoiceFold.click();
    await expect(repeated).toBeVisible();
    await page.getByTestId('ledger-payment-receipt-72').focus(); await page.keyboard.press('Enter');
    const receipt = page.getByTestId('receipt-modal-panel');
    await expect(receipt).toContainText('合成收據802');
    await receipt.getByRole('button', { name: '關閉', exact: true }).click();
    await expect(page.getByTestId('ledger-payment-receipt-72')).toBeFocused();
    await firstReceiptRow.getByRole('button', { name: '查看收據', exact: true }).press('Enter');
    await expect(receipt).toContainText('合成收據801');
    await receipt.getByRole('button', { name: '關閉', exact: true }).click();
    await expect(ledger.getByTestId('ledger-receipt-view-801')).toBeFocused();
    await page.getByTestId('ledger-invoice-501').hover();
    const scan = await new AxeBuilder({ page }).include('#ledger-sec-invoices, #ledger-sec-receipts').analyze();
    expect(scan.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    const linkedShot = info.outputPath(`linked-${width}-${size}-${theme}.png`);
    await ledger.screenshot({ path: linkedShot });
    await info.attach(`linked-${width}-${size}-${theme}`, { path: linkedShot, contentType: 'image/png' });
    const receiptRowsShot = info.outputPath(`receipt-rows-${width}-${size}-${theme}.png`);
    await ledger.locator('#ledger-sec-receipts').screenshot({ path: receiptRowsShot });
    await info.attach(`receipt-rows-${width}-${size}-${theme}`, { path: receiptRowsShot, contentType: 'image/png' });
    await ledger.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
    await expect(page.getByTestId('bill-search')).toHaveValue('合成學生');
    await expect(page.getByTestId('bill-documents-c42')).toBeFocused();
    await page.getByTestId('bill-search').fill('合成暫停學生');
    await expect(page.getByTestId('bill-student-99')).toHaveCount(0);
    await page.getByTestId('bill-find-receipts').click();
    await page.getByTestId('bill-document-student-99').click();
    const historic = page.getByRole('dialog', { name: '合成暫停學生的帳務', exact: true });
    await expect(historic.getByTestId('ledger-fold-receipts')).toBeFocused();
    await expect(historic.getByTestId('ledger-fold-invoices')).toHaveCount(0);
    await page.getByTestId('ledger-receipt-view-900').click();
    await expect(receipt).toContainText('合成收據900');
    await receipt.getByRole('button', { name: '關閉', exact: true }).click();
    await historic.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
    await expect(page.getByTestId('bill-search')).toHaveValue('合成暫停學生');
    await expect(page.getByTestId('bill-document-student-99')).toBeFocused();
    const searchScan = await new AxeBuilder({ page }).include('[data-testid="bill-receipt-search"]').analyze();
    expect(searchScan.violations.filter(v => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth)).toBe(false);
    const historicShot = info.outputPath(`historic-${width}-${size}-${theme}.png`);
    await page.getByTestId('bill-receipt-search').screenshot({ path: historicShot });
    await info.attach(`historic-${width}-${size}-${theme}`, { path: historicShot, contentType: 'image/png' });
    expect(ledgerQueries).toEqual([{ student_class_id: '42', branch_id: '1' }, { student_id: '99', branch_id: '1' }]);
    expect(receiptIds).toEqual([802, 801, 900]);
    expect(coverage).toEqual([]); expect(writes).toEqual([]); expect(errors).toEqual([]);
  });
}

for (const width of [390, 1280]) {
  test(`In-App572 opens a uniquely linked invoice from a contract @${width}`, async ({ page }) => {
    const unsafeMethods = [];
    const receiptIds = [];
    const course = { id: 42, subject: '合成數學', schedule_mode: 'count', paid: true };
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort());
    page.on('request', (request) => {
      if (new URL(request.url()).pathname.startsWith('/api/v1/') && request.method() !== 'GET') {
        unsafeMethods.push(request.method());
      }
    });
    await page.route('**/api/v1/**', (route) => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    await page.route('**/api/v1/students**', (route) => route.fulfill({
      json: [{ id: 5, name: '合成學生', status: 'active', enable: 1 }],
    }));
    await page.route('**/api/v1/alerts/tuition**', (route) => route.fulfill({
      json: [{ id: 42, student_id: 5, student_name: '合成學生', subject: course.subject,
        schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'invoiced', payable_outstanding: 1000 }],
    }));
    await page.route('**/api/v1/accounting/contracts/42/sessions', (route) => route.fulfill({ json: { ...course, sessions: [] } }));
    await page.route('**/api/v1/accounting/ledger?**', (route) => route.fulfill({ json: {
      student: { id: 5, name: '合成學生' }, scope: { student_class_id: 42 }, summary: {}, courses: [course], receipts: [], anomalies: [],
      invoices: [{ id: 501, invoice_no: '合成帳單501', student_class_id: 11, covered_student_class_ids: [11, 42],
        status: 'paid', total_amount: 1000, paid_amount: 1000, calculated_applied_amount: 1000, outstanding_amount: 0,
        payments: [71, 72].map((id, index) => ({ id, amount: 500, report_id: 801 + index, report_status: 'confirmed',
          receipt_no: `合成收據${801 + index}`, method: 'cash', paid_at: '2026-11-01' })),
        standing_payment: { paid_at: '2026-11-01', amount: 500 } }],
    } }));
    await page.route('**/api/v1/payment-reports/*/receipt', (route) => {
      const id = Number(new URL(route.request().url()).pathname.split('/').at(-2));
      receiptIds.push(id);
      return route.fulfill({ json: { receipt_no: `合成收據${id}`, amount: 500, payment_date: '2026-11-01',
        payment_method: 'cash', status: 'confirmed', student_name: '合成學生' } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    const openLedger = width < 768 ? 'bill-documents-c42' : 'bill-name-c42';
    await page.getByTestId(openLedger).click();
    const ledger = page.getByRole('dialog', { name: '合成學生的帳務', exact: true });
    await ledger.getByTestId('ledger-fold-invoices').click();
    const menuTrigger = ledger.getByRole('button', { name: '合成數學 的更多操作' });
    await menuTrigger.press('ArrowDown');
    const action = page.getByRole('menuitem', { name: '查看帳單與收據', exact: true });
    await expect(action).toBeFocused();
    await action.press('Enter');
    const toggle = ledger.getByTestId('ledger-invoice-toggle-501');
    await expect(toggle).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(toggle).toBeInViewport();
    expect(receiptIds).toEqual([]);
    const exactReceipt = ledger.getByTestId('ledger-payment-receipt-72');
    await exactReceipt.press('Enter');
    const receipt = page.getByTestId('receipt-modal-panel');
    await expect(receipt).toContainText('合成收據802');
    await receipt.getByRole('button', { name: '關閉', exact: true }).click();
    await expect(exactReceipt).toBeFocused();
    expect(receiptIds).toEqual([802]);
    expect(unsafeMethods).toEqual([]);
  });
}

for (const width of [375, 1280]) {
  test(`In-App549: paused empty lookup disappears after refresh, real bills remain @${width}`, async ({ page }, info) => {
    let paused = false; let studentReads = 0;
    const apiMethods = [];
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort());
    page.on('request', request => { if (new URL(request.url()).pathname.startsWith('/api/v1/')) apiMethods.push(request.method()); });
    await installMock(page);
    await page.route('**/api/v1/students**', route => {
      studentReads += 1;
      expect(new URL(route.request().url()).searchParams.get('branch_id')).toBe('1');
      return route.fulfill({ json: [
        { id: 99, name: '合成學生暫停', status: paused ? 'paused' : 'active' },
        { id: 100, name: '合成學生在學', status: 'active' },
        { id: 101, name: '合成學生有欠款', status: 'paused' },
      ] });
    });
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: [{
      id: 9301, student_id: 101, student_name: '合成學生有欠款', subject: '數學',
      schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'invoiced',
      payable_outstanding: 1000, remaining_sessions: 4,
    }] }));
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-search').fill('合成學生');
    await expect(page.getByTestId('bill-student-99')).toBeVisible();
    await expect(page.getByTestId('bill-row-c9301')).toContainText('1,000');
    paused = true;
    await page.getByRole('button', { name: '重新整理', exact: true }).click();
    await expect.poll(() => studentReads).toBe(2);
    await expect(page.getByTestId('bill-student-100')).toBeVisible();
    await expect(page.getByTestId('bill-student-99')).toHaveCount(0);
    await expect(page.getByTestId('bill-row-c9301')).toContainText('1,000');
    expect(apiMethods.every(method => method === 'GET')).toBe(true);
    await expectNoOverflowAndReachableControls(page);
    await page.screenshot({ path: info.outputPath(`paused-empty-${width}.png`), fullPage: true });
  });
}
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.TUITION_COLLECTION_SHOT_DIR
  || path.resolve(__dirname, '../../docs/design/evidence/tuition-collection-clarity');
const viewports = [
  { name: '390', width: 390, height: 844 },
  { name: '412', width: 412, height: 915 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 800 },
  { name: '1440', width: 1440, height: 900 },
];
const rows = [
  {
    id: 101, student_id: 9101, student_name: '林宥辰', subject: '國中數學', schedule_mode: 'date', payment_status: 'unpaid',
    charge: 4200, paid_amount: 0, outstanding: 4200, payable_amount: 4200, payable_outstanding: 4200, due_date: '2026-09-12', days_until_settlement: 2,
    course_start_date: '2026-09-01', course_end_date: '2026-09-30', invoice_id: 501, payable_status: 'invoiced',
  },
  {
    id: 102, student_id: 9102, student_name: '陳品妤', subject: '高中英文', schedule_mode: 'count', payment_status: 'pending_report',
    charge: 5600, paid_amount: 5600, outstanding: 0, payable_amount: 5600, payable_outstanding: 0, last_paid_at: '2026-09-08',
    remaining_sessions: 4, sessions_purchased: 16, latest_payment_report_id: 601, invoice_id: 502, payable_status: 'invoiced',
  },
  {
    id: 103, student_id: 9103, student_name: '王子謙', subject: '國小自然', schedule_mode: 'date', payment_status: 'renew_needed',
    charge: 3800, paid_amount: 3800, outstanding: 0, payable_amount: 3800, payable_outstanding: 0, last_paid_at: '2026-09-02', due_date: '2026-09-01',
    days_until_settlement: -9, course_start_date: '2026-09-01', course_end_date: '2026-09-30', invoice_id: 503, payable_status: 'invoiced',
  },
];

test('In-App348: settled labels explain existing meaning without adding payment mutations', async ({ page }) => {
  await installMock(page);
  await page.route('**/api/v1/accounting/settled-courses**', route => route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify({
      data: [
        { ...settledRows[0], legacy_paid_without_invoice: true },
        { ...settledRows[1], has_exception: true, overpaid_amount: 200 },
      ],
      summary: { course_count: 2, legacy_count: 1, exception_count: 1, paid_total: 9800, overpaid_total: 200, pending_reconciliation_count: 1 },
    }),
  }));
  const writes = [];
  page.on('request', request => { if (!['GET', 'HEAD'].includes(request.method())) writes.push(request.method() + ' ' + request.url()); });
  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/tuition-collection-pilot-mount.html?mode=normal');
    await page.locator('[data-testid="tc-reminder-settled"]').click();
    await expect(page.locator('.acct-table--settled:visible tbody tr')).toHaveCount(2);
    await expect(page.locator('[data-slot="stat-item"]').filter({ has: page.getByText('舊制無帳單', { exact: true }) }).locator('dd')).toHaveText('1');
    await expect(page.locator('[data-slot="stat-item"]').filter({ has: page.getByText('例外待處理', { exact: true }) }).locator('dd')).toHaveText('1');
    await expect(page.locator('.acct-table--settled:visible tbody tr').first()).toContainText('舊制無帳單');
    await expect(page.locator('.acct-table--settled:visible tbody tr').last()).toContainText('例外待處理');
    await expect(page.locator('.acct-table--settled:visible tbody tr').first()).toContainText('4,200');
    await expect(page.locator('.acct-table--settled:visible tbody tr').last()).toContainText('5,600');
    await expect(page.locator('.acct-table--settled:visible button')).toHaveText(['繳費明細', '繳費明細']);
    await page.screenshot({ path: path.join(outDir, `inapp348-label-help-${width}.png`), fullPage: true });
  }
  expect(writes).toEqual([]);
});

const accountingRows = [
  { report_id: 701, payment_date: '2026-09-08', receipt_no: 'AT-260908-0001', student_name: '林宥辰', subject: '國中數學', cash_amount: 0, transfer_amount: 4200, total_amount: 4200, confirmed_by_name: 'E2E 主任' },
  { report_id: 702, payment_date: '2026-09-07', receipt_no: 'AT-260907-0002', student_name: '陳品妤', subject: '高中英文', cash_amount: 5600, transfer_amount: 0, total_amount: 5600, confirmed_by_name: 'E2E 主任', is_prepaid: true },
];

const settledRows = [
  { student_class_id: 101, course_ref: '000101', student_name: '林宥辰', subject: '國中數學', schedule_mode: 'date', paid_amount: 4200, last_paid_at: '2026-09-08' },
  { student_class_id: 102, course_ref: '000102', student_name: '陳品妤', subject: '高中英文', schedule_mode: 'count', paid_amount: 5600, last_paid_at: '2026-09-07', pending_reconciliation: true },
];
function payload(mode) {
  if (mode === 'empty') return [];
  if (mode === 'long') {
    return rows.map((row) => ({
      ...row,
      student_name: '這是一個很長的學生姓名用來驗證帳務佇列在手機上仍然可讀且操作可達',
      subject: '這是一個很長的科目名稱用來驗證帳務資料在手機上不會被裁切',
    }));
  }
  return rows;
}
async function installMock(page, pending = Promise.resolve()) {
  await page.addInitScript(() => { window.__tuitionCollectionRetryAllowed = false; });
  await page.route('**/api/v1/alerts/tuition**', async (route) => {
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await pending;
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__tuitionCollectionRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'tuition alerts unavailable' }) });
    }
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(payload(mode)) });
  });
  await page.route('**/api/v1/accounting/payments**', async (route) => {
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await pending;
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__tuitionCollectionRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'accounting payments unavailable' }) });
    }
    const data = mode === 'empty' ? [] : mode === 'long' ? accountingRows.map((row) => ({
      ...row,
      student_name: '這是一個很長的學生姓名用來驗證收據卡片折行與操作仍然可達',
      subject: '這是一個很長的科目名稱用來驗證收據資料在手機上不會被裁切',
    })) : accountingRows;
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data, summary: { total_count: data.length, unique_paid_course_count: data.length, duplicate_payment_course_count: 0, cash_total: data.length ? 5600 : 0, transfer_total: data.length ? 4200 : 0, grand_total: data.length ? 9800 : 0, prepaid_count: data.length ? 1 : 0 } }),
    });
  });
  await page.route('**/api/v1/accounting/settled-courses**', async (route) => {
    const mode = new URL(page.url()).searchParams.get('mode') || 'normal';
    if (mode === 'loading') await pending;
    if (mode === 'error' && !await page.evaluate(() => Boolean(window.__tuitionCollectionRetryAllowed))) {
      return route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'settled courses unavailable' }) });
    }
    const data = mode === 'empty' ? [] : mode === 'long' ? settledRows.map((row) => ({
      ...row,
      student_name: '這是一個很長的學生姓名用來驗證結清卡片折行與操作仍然可達',
      subject: '這是一個很長的科目名稱用來驗證結清資料在手機上不會被裁切',
    })) : settledRows;
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ data, summary: { course_count: data.length, legacy_count: 0, exception_count: 0, paid_total: data.length ? 9800 : 0, overpaid_total: 0, pending_reconciliation_count: data.length ? 1 : 0 } }),
    });
  });
  await page.route('**/api/v1/students**', (route) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: new URL(page.url()).searchParams.get('mode') === 'empty' ? [] : rows.map((row) => ({ id: row.student_id, name: row.student_name, enable: 1 })) }) })); // 預設「學生」清單讀本校區學生名單
  await page.route('**/api/v1/branches**', (route) => route.fulfill({
    status: 200, contentType: 'application/json', body: JSON.stringify([{ id: 1, name: '內湖分校', code: 'neihu' }]),
  }));
  await page.route('**/api/v1/class-sessions**', (route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ data: [
      { id: 801, session_date: '2026-09-08', start_time: '18:00', end_time: '19:30', teacher_name: '李老師', status: 'attended' },
      { id: 802, session_date: '2026-09-10', start_time: '18:00', end_time: '19:30', teacher_name: '李老師', status: 'scheduled' },
    ] }),
  }));
}

for (const [width, scenario] of [[390, 'opens the exact form'], [1440, 'opens the exact form'], [390, 'blocks fresh shared terms'], [390, 'save and next never wraps']]) {
  test(`in-app #592 unbilled shortcut ${scenario} @${width}`, async ({ page }, info) => {
    const writes = [];
    const opened = [];
    const recorded = [];
    const regrouped = scenario === 'blocks fresh shared terms';
    const saveNext = scenario === 'save and next never wraps';
    const course = { id: 42, student_id: 99, student_name: '合成收款學生', subject: '合成數學',
      schedule_mode: 'count', payment_status: 'unpaid', payable_status: 'unbilled', remaining_sessions: 6, can_record_unbilled_count: true };
    const unrelated = { ...course, id: 43, subject: '合成英文', latest_payment_report_id: 55, payment_status: 'pending_report' };
    const estimated = { ...course, id: 44, subject: '合成待確認', charge: 6000, can_record_unbilled_count: false };
    const earlier = { ...course, id: 52, student_id: 100, student_name: '合成先前學生',
      payable_status: 'invoiced', payable_outstanding: 1000, can_record_unbilled_count: false };
    page.on('request', (request) => {
      if (new URL(request.url()).pathname.startsWith('/api/v1/') && request.method() !== 'GET') writes.push(request.method());
    });
    await page.setViewportSize({ width, height: 900 });
    await page.route('**/*', (route) => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname) ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', (route) => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    await page.route('**/api/v1/students**', (route) => route.fulfill({ json: [{ id: 99, name: course.student_name, status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', (route) => route.fulfill({ json: [
      ...(saveNext ? [earlier] : []), recorded.length ? { ...course, payment_status: 'pending_report', latest_payment_report_id: 56 } : course,
      unrelated, estimated,
    ] }));
    if (saveNext) await page.route('**/api/v1/payment-reports/director-record', (route) => {
      recorded.push(route.request().postDataJSON().student_class_id);
      return route.fulfill({ json: { status: 'pending', report_id: 56 } });
    });
    await page.route('**/api/v1/accounting/ledger?**', (route) => {
      const selected = Number(new URL(route.request().url()).searchParams.get('student_class_id'));
      opened.push(selected);
      if (selected === earlier.id) return route.fulfill({ json: {
        student: { id: 100, name: earlier.student_name }, summary: {}, scope: { student_class_id: selected },
        courses: [{ ...earlier, paid: false, charge: 1000 }], invoices: [], receipts: [], anomalies: [],
      } });
      return route.fulfill({ json: {
        student: { id: 99, name: course.student_name }, summary: {}, scope: { student_class_id: selected },
        courses: [
          { ...course, paid: false, charge: 6000, ...(regrouped ? { package_id: 8, in_package: true } : {}) },
          { ...unrelated, paid: false, charge: 4000 },
        ], invoices: [], anomalies: [],
        receipts: [
          { report_id: 55, student_class_id: 43, status: 'pending', amount: 4000 },
          ...(recorded.length ? [{ report_id: 56, student_class_id: 42, status: 'pending', amount: 6000 }] : []),
        ],
      } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    const row = page.getByTestId('bill-row-c42');
    await expect(row.getByTestId('bill-action-c42')).toHaveText('繳費單');
    const button = row.getByTestId('bill-record-unbilled-c42');
    await expect(button).toBeVisible();
    await expect(row.getByTestId('bill-action-c42')).toBeVisible();
    await expect(page.getByTestId('bill-record-unbilled-c43')).toHaveCount(0);
    await expect(page.getByTestId('bill-row-c44')).toBeVisible();
    await expect(page.getByTestId('bill-record-unbilled-c44')).toHaveCount(0);
    const box = await row.boundingBox();
    expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
    const screenshot = info.outputPath(`unbilled-record-row-${width}.png`);
    await row.screenshot({ path: screenshot });
    await info.attach('unbilled-record-row', { path: screenshot, contentType: 'image/png' });
    await button.press('Enter');
    const form = page.getByRole('dialog', { name: '登記收款', exact: true });
    if (regrouped) {
      await expect(page.getByTestId('ledger-initial-action-note')).toContainText('請先核對');
      await expect(form).toHaveCount(0);
    } else {
      await expect(form).toBeVisible();
      await expect(form).toContainText(course.student_name);
      await expect(form).toContainText(course.subject);
      await expect(form).toContainText('還沒開帳單');
    }
    if (saveNext) {
      await expect(page.getByTestId('bill-row-c52')).toBeVisible();
      expect(await row.evaluate((target) => Boolean(target.compareDocumentPosition(
        target.closest('table').querySelector('[data-testid="bill-row-c52"]'),
      ) & Node.DOCUMENT_POSITION_PRECEDING))).toBe(true);
      await form.locator('input[type="number"]').fill('6000');
      await form.getByTestId('pe-save-next').click();
      await expect(row).toContainText('待確認入帳');
      await expect(form).toHaveCount(0);
      await expect(page.getByTestId('ledger-sheet-loading')).toHaveCount(0);
      expect(recorded).toEqual([42]);
      expect(opened).not.toContain(52);
      expect(writes).toEqual(['POST']);
      return;
    }
    expect(opened).toEqual([42]);
    expect(writes).toEqual([]);
  });
}
async function expectNoOverflowAndReachableControls(page) {
  // Every control is 44px, with two narrow, explicit exceptions that are asserted below instead:
  //  - a role=checkbox button is a 20px box whose real hit area (its ::after) must be at least 44px;
  //  - the name and subject links INSIDE a bill row (the whole row is the target there, so each bill row must be at least 44px tall).
  // A student without a bill (bill-student-*) is not in a bill row and is measured like any other control.
  const measured = await page.locator('button, input:not([type="checkbox"]), select, textarea').evaluateAll((nodes) => {
    const visible = (node) => { const rect = node.getBoundingClientRect(); return rect.width > 0 && rect.height > 0 && getComputedStyle(node).visibility !== 'hidden'; };
    const inBillRow = (node) => Boolean(node.closest('tr[data-testid^="bill-row-"]'));
    const shown = nodes.filter(visible);
    const checkboxes = shown.filter((n) => n.getAttribute('role') === 'checkbox').map((n) => { const after = getComputedStyle(n, '::after'); return { w: parseFloat(after.width), h: parseFloat(after.height) }; });
    const rowLinks = shown.filter((n) => inBillRow(n) && n.matches('.bl__name, .bl__open'));
    const rows = [...document.querySelectorAll('tr[data-testid^="bill-row-"]')].filter(visible).map((n) => n.getBoundingClientRect().height);
    const controls = shown.filter((n) => n.getAttribute('role') !== 'checkbox' && !rowLinks.includes(n)).map((n) => ({ height: n.getBoundingClientRect().height, label: n.getAttribute('data-testid') || n.textContent.slice(0, 12) }));
    return { controls, checkboxes, rows };
  });
  if (!process.env.TUITION_COLLECTION_BASELINE) {
    expect(measured.controls.filter((control) => control.height < 44)).toEqual([]);
    expect(measured.checkboxes.filter((box) => !(box.w >= 44 && box.h >= 44)), 'checkbox hit area').toEqual([]);
    expect(measured.rows.filter((height) => height < 44), 'bill row height').toEqual([]);
  }
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 2)).toBe(true);
}
test.describe('Tuition Collection clarity browser verification', () => {
  test('monthly roster separates selected-month invoices from balances in other months', async ({ page }) => {
    await page.setViewportSize({ width: 393, height: 852 });
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    const now = new Date();
    await page.route('**/api/v1/accounting/monthly-roster**', route => {
      const isCurrentMonth = Number(new URL(route.request().url()).searchParams.get('month')) === now.getMonth() + 1;
      const balances = { selected_billed: isCurrentMonth ? 0 : 3400, other_billed: isCurrentMonth ? 3400 : 0,
        undated_billed: 0, unbilled: 5700 };
      return route.fulfill({ json: {
        summary: { students: 1, outstanding: 9100, outstanding_by_scope: balances, paid_this_month: 0, pending_reports: 0 },
        data: [{ student_id: 4, student_name: '合成學生', school: '', outstanding: 9100,
          courses: [{ course_id: 42, subject: '合成數學', teacher_name: '', lessons: [], held: 0, pending_reports: 0,
            paid_this_month: [], money: { outstanding: 9100, outstanding_by_scope: balances, status: 'unpaid' } }] }],
      } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByRole('tab', { name: '月對帳表', exact: true }).click();
    const roster = page.getByTestId('monthly-roster');
    const current = roster.locator('[data-slot="stat-item"]').filter({ hasText: '本月帳單未收' });
    await expect(current).toContainText('NT$0');
    await expect(roster.getByText('其他月份帳單未收 NT$3,400・未開單合約未繳 NT$5,700')).toHaveCount(2);
    await page.getByRole('button', { name: '上一月' }).click();
    await expect(current).toContainText('NT$3,400');
    await expect(roster.getByTestId('roster-record-42')).toBeVisible();
  });

  test('uses clear loading, empty, error, and retry feedback', async ({ page }) => {
    await whileResponsesPaused(async pending => {
      await installMock(page, pending);
      await page.setViewportSize({ width: 390, height: 844 });
      // 預設「帳單」清單的載入／錯誤／重試；
      await page.goto('/tuition-collection-pilot-mount.html?mode=loading');
      await expect(page.getByTestId('bill-loading')).toBeVisible();
    });
    await expect(page.getByTestId('bill-loading')).toHaveCount(0);
    await page.goto('/tuition-collection-pilot-mount.html?mode=empty');
    await expect(page.getByTestId('bill-empty')).toBeVisible();
    await page.goto('/tuition-collection-pilot-mount.html?mode=error');
    await expect(page.getByTestId('bill-error')).toContainText('帳務資料載入失敗');
    await page.evaluate(() => { window.__tuitionCollectionRetryAllowed = true; });
    await page.getByTestId('bill-retry').click();
    await expect(page.getByText('林宥辰', { exact: true })).toBeVisible();
    await expectNoOverflowAndReachableControls(page);
  });
  test('In-App471: bill list columns line up with the header on every row', async ({ page }) => {
    await installMock(page);
    for (const width of [1280, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      await page.goto('/tuition-collection-pilot-mount.html?mode=normal');
      await expect(page.locator('[data-testid^="bill-row-"]').first()).toBeVisible();
      const geo = await page.evaluate(() => {
        const box = (el) => el.getBoundingClientRect();
        const rows = [...document.querySelectorAll('.bl__row')];
        return {
          head: Math.round(box(document.querySelector('.bl__cols .bl__num')).right),
          rowLefts: rows.map((r) => Math.round(box(r).left)),
          nowRights: rows.map((r) => Math.round(box(r.querySelector('.bl__num')).right)),
          lastLefts: rows.map((r) => Math.round(box(r.querySelector('.bl__due')).left)),
        };
      });
      expect(geo.rowLefts.length).toBeGreaterThan(1);
      expect(new Set(geo.rowLefts).size).toBe(1);
      expect(new Set(geo.lastLefts).size).toBe(1);
      for (const right of geo.nowRights) expect(Math.abs(right - geo.head)).toBeLessThanOrEqual(1);
      await page.screenshot({ path: path.join(outDir, `inapp471-columns-${width}.png`), fullPage: true });
    }
  });

  test('v3: 未收 and 逾期 stay visible on a phone row', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/tuition-collection-pilot-mount.html?mode=normal');
    const row = page.locator('[data-testid^="bill-row-"]').first();
    await expect(row).toBeVisible();
    await expect(row.locator('.bl__num')).toBeVisible();
    await expect(row.locator('.bl__due:visible')).toBeVisible(); // the due column hides on a phone, the same words sit under 未收
  });

  test('In-App480: 已結清課程 sits only on the bill list, never above 收款紀錄 / 代收代付', async ({ page }) => {
    await installMock(page);
    await page.goto('/tuition-collection-pilot-mount.html?mode=normal');
    await expect(page.locator('[data-testid="tc-reminder-settled"]')).toHaveText('已結清課程');
    await page.getByRole('tab', { name: '收款紀錄' }).click();
    await expect(page.locator('[data-testid="tc-reminders"]')).toHaveCount(0);
    await page.getByRole('tab', { name: '帳單', exact: true }).click();
    await expect(page.locator('[data-testid="tc-reminder-settled"]')).toBeVisible();
  });

  for (const width of [390, 1440]) {
    test(`In-App581: open receipts inside billing and preserve the bill search @${width}`, async ({ page }) => {
      await installMock(page);
      await page.setViewportSize({ width, height: 900 });
      let historyReads = 0;
      const writes = [];
      page.on('request', (request) => {
        if (new URL(request.url()).pathname.startsWith('/api/v1/') && request.method() !== 'GET') {
          writes.push(request.method());
        }
      });
      await page.route('**/api/v1/accounting/payments?**', (route) => {
        historyReads++;
        return route.fulfill({ json: { data: [{ ...accountingRows[0], status: 'confirmed' }] } });
      });
      await page.route('**/api/v1/payment-reports/701/receipt', (route) =>
        route.fulfill({ json: { receipt_no: accountingRows[0].receipt_no, amount: 4200, status: 'confirmed' } }));
      await page.goto('/tuition-collection-pilot-mount.html');
      const top = page.getByRole('tablist', { name: '帳務中心分頁' });
      const billing = top.getByRole('tab', { name: '帳單與收款' });
      const views = page.getByRole('tablist', { name: '帳單與收款檢視' });
      const bills = views.getByRole('tab', { name: '帳單', exact: true });
      const receipts = views.getByRole('tab', { name: '收款紀錄' });
      await expect(receipts).toHaveAttribute('aria-controls', /.+/);
      const receiptPanelId = await receipts.getAttribute('aria-controls');
      await expect(page.locator(`[id="${receiptPanelId}"]`)).toBeAttached();
      await expect(page.locator(`[id="${receiptPanelId}"]`)).toBeHidden();
      const search = page.getByTestId('bill-search');
      const pick = page.getByTestId('bill-pick-c101');
      await search.fill('林宥辰');
      await pick.click();
      await expect(pick).toBeChecked();
      expect(historyReads).toBe(0);
      await expect(top.getByRole('tab', { name: '收款紀錄' })).toHaveCount(0);

      await bills.focus();
      await page.keyboard.press('ArrowRight');
      await expect(receipts).toBeFocused();
      await expect(bills).toHaveAttribute('aria-selected', 'true');
      const opened = page.waitForRequest('**/api/v1/accounting/payments?**');
      await page.keyboard.press('Enter');
      const request = await opened;
      expect(request.method()).toBe('GET');
      expect(new URL(request.url()).searchParams.get('branch_id')).toBe('1');
      await expect(billing).toHaveAttribute('aria-selected', 'true');
      await expect(receipts).toHaveAttribute('aria-selected', 'true');
      const history = page.getByRole('tabpanel', { name: '收款紀錄' });
      await expect(history).toBeVisible();
      await expect(search).toBeHidden();
      await history.getByRole('button', { name: `查看 ${accountingRows[0].receipt_no}`, exact: true }).click();
      const receipt = page.getByRole('dialog', { name: '電子收據' });
      await expect(receipt).toContainText(accountingRows[0].receipt_no);
      await receipt.press('Escape');
      await expect(receipt).toBeHidden();

      await bills.click();
      await expect(search).toHaveValue('林宥辰');
      await expect(pick).not.toBeChecked();
      expect(historyReads).toBe(1);
      expect(writes).toEqual([]);
    });
  }

  test('In-App581: existing receipt links select the nested receipt history', async ({ page }) => {
    const director = { id: 9001, name: '合成主任', role: 'director', campuses: [1], must_change_password: false };
    await page.addInitScript((user) => {
      localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'local-e2e-only', user }));
      localStorage.setItem('app_branch', '1');
    }, director);
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname)
      ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => {
      const path = new URL(route.request().url()).pathname;
      if (path === '/api/v1/me') return route.fulfill({ json: director });
      if (path === '/api/v1/branches' || path === '/api/v1/campuses') {
        return route.fulfill({ json: [{ id: 1, name: '合成分校', code: 'local' }] });
      }
      return route.fulfill({ json: { data: [] } });
    });
    await installMock(page);
    for (const alias of ['payments', 'receipts']) {
      await page.goto(`/app-pilot-mount.html?app_page=tuition-collect&tab=${alias}`);
      await expect(page.getByRole('tab', { name: '帳單與收款' })).toHaveAttribute('aria-selected', 'true');
      await expect(page.getByRole('tab', { name: '收款紀錄' })).toHaveAttribute('aria-selected', 'true');
      await expect(page.getByRole('tabpanel', { name: '收款紀錄' }).locator('.acct-table')).toBeVisible();
    }
    await page.goto('/app-pilot-mount.html?app_page=tuition-collect&tab=unknown');
    await expect(page.getByRole('tab', { name: '帳單', exact: true })).toHaveAttribute('aria-selected', 'true');
  });

  test('captures the accounting tabs without page overflow', async ({ page }) => {
    await installMock(page);
    for (const tab of ['payments', 'settled']) {
      for (const viewport of viewports) {
        await page.setViewportSize({ width: viewport.width, height: viewport.height });
        await page.goto('/tuition-collection-pilot-mount.html?mode=normal');
        await expect(page.getByText('帳務中心', { exact: true })).toBeVisible();
        if (tab === 'payments') await page.getByRole('tab', { name: '收款紀錄' }).click();
        else await page.locator('[data-testid="tc-reminder-settled"]').click();
        await expect(page.locator('.acct-table:visible')).toBeVisible();
        await expectNoOverflowAndReachableControls(page);
        await page.screenshot({ path: path.join(outDir, `${tab}-${viewport.name}.png`), fullPage: true });
      }
    }
  });

  test('uses shared accounting error, retry, and empty feedback', async ({ page }) => {
    await installMock(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/tuition-collection-pilot-mount.html?mode=error');
    await page.getByRole('tab', { name: '收款紀錄' }).click();
    await expect(page.getByText('收據紀錄載入失敗', { exact: true })).toBeVisible();
    await page.evaluate(() => { window.__tuitionCollectionRetryAllowed = true; });
    await page.getByRole('button', { name: '重新載入' }).click();
    await expect(page.locator('.acct-table:visible')).toBeVisible();
    await page.goto('/tuition-collection-pilot-mount.html?mode=empty');
    await page.locator('[data-testid="tc-reminder-settled"]').click();
    await expect(page.getByText('目前查無已結清課程', { exact: true })).toBeVisible();
    await expectNoOverflowAndReachableControls(page);
  });

  test('keeps accounting loading and long Chinese content usable', async ({ page }) => {
    const history = page.getByRole('tabpanel', { name: '收款紀錄', exact: true });
    await whileResponsesPaused(async pending => {
      await installMock(page, pending);
      await page.setViewportSize({ width: 390, height: 844 });
      await page.goto('/tuition-collection-pilot-mount.html?mode=loading');
      await page.getByRole('tab', { name: '收款紀錄' }).click();
      await expect(history.getByTestId('at-skeleton')).toBeVisible();
    });
    await expect(history.getByTestId('at-skeleton')).toHaveCount(0);
    await page.goto('/tuition-collection-pilot-mount.html?mode=long');
    await page.getByRole('tab', { name: '收款紀錄' }).click();
    await expect(history.getByText(/很長的學生姓名/).first()).toBeVisible();
    await expectNoOverflowAndReachableControls(page);
    await page.goto('/tuition-collection-pilot-mount.html?mode=long');
    await page.locator('[data-testid="tc-reminder-settled"]').click();
    await expect(page.getByText(/很長的學生姓名/).first()).toBeVisible();
    await expectNoOverflowAndReachableControls(page);
  });
});

for (const width of [375, 1536]) for (const size of ['standard', 'large']) for (const theme of ['light', 'dark']) {
  test(`In-App558: whole invoice scope is readable beneath a month ${size}/${theme} @${width}`, async ({ page }, info) => {
    const writes = []; const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    page.on('request', (r) => { if (new URL(r.url()).pathname.startsWith('/api/v1/') && r.method() !== 'GET') writes.push(r.url()); });
    await page.setViewportSize({ width, height: 1100 });
    await page.addInitScript(({ size, theme }) => {
      localStorage.setItem('alltrue_text_size', size);
      document.addEventListener('DOMContentLoaded', () => {
        document.documentElement.dataset.textSize = size;
        document.documentElement.dataset.theme = theme;
        document.documentElement.classList.toggle('dark', theme === 'dark');
      }, { once: true });
    }, { size, theme });
    await page.route('**/*', (r) => ['127.0.0.1', 'localhost'].includes(new URL(r.request().url()).hostname) ? r.fallback() : r.abort());
    await page.route('**/api/v1/**', (r) => r.fulfill({ json: { data: [] } }));
    await installMock(page);
    const course = { id: 9, subject: '合成數學', schedule_mode: 'date', start_date: '2024-01-01', end_date: '2024-02-28', charge: 1200, paid: false };
    await page.route('**/api/v1/students**', (r) => r.fulfill({ json: [{ id: 99, name: '合成跨期學生', status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', (r) => r.fulfill({ json: [{ id: 9, student_id: 99, student_name: '合成跨期學生', subject: '合成數學',
      schedule_mode: 'date', payment_status: 'partial', payable_status: 'invoiced', payable_outstanding: 900, billing_period: '2024-01' }] }));
    await page.route('**/api/v1/accounting/ledger?**', (r) => r.fulfill({ json: {
      student: { id: 99, name: '合成跨期學生' }, scope: { student_class_id: 9 }, summary: {}, courses: [course], receipts: [], anomalies: [],
      invoices: [{ id: 31, student_class_id: 9, billing_period: '2024-01', period_start: '2024-01-01', period_end: '2024-02-28',
        status: 'partial', total_amount: 1200, calculated_applied_amount: 300, outstanding_amount: 900,
        payments: [{ id: 41, amount: 300, applied_amount: 300, application_status: 'applied', paid_at: '2024-02-20', method: 'cash' }],
        standing_payment: { paid_at: '2024-02-20', amount: 300 } }],
    } }));
    await page.route('**/api/v1/accounting/contracts/9/sessions', (r) => r.fulfill({ json: { ...course, unscheduled_count: 0,
      sessions: ['2024-01-06', '2024-01-13', '2024-02-03', '2024-02-10'].map((date, i) => ({ class_session_id: i + 1, date, status: 'attended', payment: i ? 'unpaid' : 'paid' })),
    } }));
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('bill-search').fill('合成跨期學生');
    await page.getByTestId('bill-documents-c9').click();
    const card = page.getByTestId('contract-card-9');
    const line = card.getByTestId('contract-month-pay');
    await expect(line).toContainText('帳單期間 2024/01/01–2024/02/28，整張帳單合計 NT$ 1,200');
    await expect(line).toContainText('已收 2/20 NT$ 300');
    await expect(card.getByTestId('contract-month-summary')).toHaveCount(2);
    for (const summary of await card.getByTestId('contract-month-summary').allTextContents()) expect(summary).toMatch(/2\s*堂/);
    expect(await line.evaluate((el) => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    await line.evaluate(async (el) => { await Promise.all(el.closest('.ledger-modal').getAnimations({ subtree: true }).map((a) => a.finished)); });
    const scan = await new AxeBuilder({ page }).include('[data-testid="contract-month-pay"]').analyze();
    expect(scan.violations.filter((v) => ['serious', 'critical'].includes(v.impact))).toEqual([]);
    const shot = info.outputPath('invoice-period-scope.png');
    await card.screenshot({ path: shot }); await info.attach('invoice-period-scope', { path: shot, contentType: 'image/png' });
    expect(writes).toEqual([]); expect(errors).toEqual([]);
  });
}

// #5494 and in-app #578: actual ledger and report form, synthetic package only.
for (const width of [375, 1280]) {
  test(`5494 package close ends the whole plan or says why, and preserves single close @${width}`, async ({ page }, info) => {
    const writes = []; const errors = [];
    let packageRetired = false;
    let planReply = { eligible: false, refusals: [{ code: 'remaining_sessions_nonzero', message: '方案尚餘 2 堂，須為 0 才能整包結束' }] };
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => {
      if (new URL(request.url()).pathname.startsWith('/api/v1/') && request.method() !== 'GET') writes.push(request.method() + ' ' + new URL(request.url()).pathname);
    });
    await page.setViewportSize({ width, height: 950 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname) ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    const courses = [
      { id: 42, subject: '合成共用數學', package_id: 81 }, { id: 43, subject: '合成共用英文', package_id: 81 },
      { id: 44, subject: '合成單科' },
      { id: 45, subject: '合成月結方案成員', in_package: true, schedule_mode: 'date' },
    ].map(c => ({ schedule_mode: 'count', paid: true, charge: 8000, stop: false, start_date: '2026-09-01', ...c }));
    await page.route('**/api/v1/students**', route => route.fulfill({ json: [{ id: 99, name: '合成結案學生', status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: [...(packageRetired ? [44] : [42, 44]).map(id => ({
      id, student_id: 99, student_name: '合成結案學生', subject: courses.find(c => c.id === id).subject,
      ...(id === 42 ? { package_id: 81, member_class_ids: [42, 43] } : {}),
      schedule_mode: 'count', payment_status: 'renew_needed', payable_outstanding: 0, remaining_sessions: 0,
    })), { id: null, package_id: 82, student_id: 99, student_name: '合成結案學生', subject: '合成月結方案',
      schedule_mode: 'date', payment_status: 'monthly_due_soon', payable_outstanding: 0 }] }));
    await page.route('**/api/v1/accounting/ledger?**', route => route.fulfill({ json: {
      student: { id: 99, name: '合成結案學生', campus_id: 1 }, scope: { student_class_id: 42 }, summary: {}, courses,
      invoices: [], receipts: [], payments: [], reports: [], anomalies: [],
    } }));
    await page.route('**/api/v1/accounting/contracts/*/sessions', route => route.fulfill({ json: { sessions: [] } }));
    const planPosts = [];
    await page.route('**/api/v1/course-packages/81/close', route => {
      planPosts.push(route.request().postDataJSON());
      return route.fulfill({ json: planReply });
    });
    await page.goto('/tuition-collection-pilot-mount.html?with-report-form');
    await page.getByTestId('bill-search').fill('合成結案學生');
    const report = page.getByRole('dialog', { name: '意見與建議' });
    async function discardReportDraft() {
      await report.getByRole('button', { name: '關閉回報視窗' }).click();
      await page.getByRole('alertdialog', { name: '放棄這筆回報草稿？' }).getByRole('button', { name: '放棄草稿' }).click();
    }
    for (const id of [42, 44]) {
      const bill = page.getByTestId(`bill-row-c${id}`);
      await bill.getByRole('button', { name: /更多操作/ }).click();
      await page.getByRole('menuitem', { name: '回報這筆帳務' }).click();
      const reference = await report.getByLabel('相關資料').inputValue();
      const [url, ...context] = reference.split(' ');
      expect(Object.fromEntries(new URL(url).searchParams)).toEqual({
        app_page: 'course-mgmt', branch_id: '1', student_id: '99', course_id: String(id),
      });
      expect(context.join(' ')).toBe(id === 42 ? '共用方案編號 81' : '');
      await expect(report.getByRole('button', { name: '送出意見' })).toBeDisabled();
      await discardReportDraft();
      await expect(report).toBeHidden();
    }
    await page.getByTestId('bill-documents-c42').click();
    const card = page.getByTestId('contract-card-42');
    const reason = page.getByTestId('ledger-shared-package-close');
    const support = card.getByRole('button', { name: '結束整個方案' });
    const refused = page.getByRole('alertdialog', { name: '還不能結束整個方案' });
    await expect(reason).toHaveCount(1);
    await expect(reason).toHaveText('共用方案須整包核對，目前不能只結束其中一門課。');
    await expect(page.getByTestId('contract-package-close')).toHaveCount(0);
    const reasonId = await reason.getAttribute('id');
    expect(reasonId).toBeTruthy();
    await expect(support).toBeVisible();
    await expect(support).toHaveAttribute('aria-describedby', reasonId);
    await reason.scrollIntoViewIfNeeded();
    await expect(reason).toBeInViewport();
    const box = await reason.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0); expect(box.x + box.width).toBeLessThanOrEqual(width + 1);
    await card.getByRole('button', { name: '合成共用數學 的更多操作', exact: true }).click();
    await expect(page.getByRole('menuitem', { name: '結案（不續報）', exact: true })).toHaveCount(0);
    await page.keyboard.press('Escape');
    await card.getByTestId('contract-toggle').click();
    await expect(reason).toBeVisible();
    // The 44px touch rows make the card taller, so the button can sit just below the fold at 375: reach it, then it must be fully visible.
    await support.scrollIntoViewIfNeeded();
    await expect(support).toBeInViewport({ ratio: 1 });
    const shot = info.outputPath(`package-close-${width}.png`);
    await reason.screenshot({ path: shot }); await info.attach('package-close-explanation', { path: shot, contentType: 'image/png' });
    await support.click();
    await expect(refused).toContainText('方案尚餘 2 堂');
    await refused.getByRole('button', { name: '回報給總部' }).click();
    await expect(report.getByLabel('相關資料')).toHaveValue(/app_page=course-mgmt&branch_id=1&student_id=99&course_id=42 共用方案編號 81$/);
    await expect(report.getByLabel('請告訴我們發生了什麼')).toHaveValue(/請總部核對/);
    const formShot = info.outputPath(`package-close-form-${width}.png`);
    await report.screenshot({ path: formShot });
    await info.attach('package-close-report-form', { path: formShot, contentType: 'image/png' });
    expect(planPosts).toEqual([{ dry_run: true }]);
    await discardReportDraft();
    await expect(report).toBeHidden();
    for (const id of [43, 45]) {
      const member = page.getByTestId(`contract-card-${id}`);
      // A monthly member has no plan id in the ledger, so it still goes straight to HQ.
      const memberSupport = member.getByRole('button', { name: id === 43 ? '結束整個方案' : '回報給總部' });
      await expect(memberSupport).toHaveAttribute('aria-describedby', reasonId);
      await memberSupport.click();
      if (id === 43) await refused.getByRole('button', { name: '回報給總部' }).click();
      const [url, ...context] = (await report.getByLabel('相關資料').inputValue()).split(' ');
      expect(Object.fromEntries(new URL(url).searchParams)).toEqual({
        app_page: 'course-mgmt', branch_id: '1', student_id: '99', course_id: String(id),
      });
      expect(context.join(' ')).toBe(id === 43 ? '共用方案編號 81' : '');
      await discardReportDraft();
      await expect(report).toBeHidden();
    }
    // #6779: when the server allows it, one confirm ends the plan with the preview token.
    planReply = { eligible: true, refusals: [], preview_token: 'a'.repeat(64), correlation_id: 'c1', package: { before: { purchased_sessions: 6 } },
      members: [42, 43].map(id => ({ student_class_id: id, will_change: true, after: { closed_reason: 'completed' } })) };
    planPosts.length = 0;
    await support.click();
    const ending = page.getByRole('alertdialog', { name: '結束整個方案？' });
    await expect(ending).toContainText('2 門課會一起結束');
    const endShot = info.outputPath(`package-end-confirm-${width}.png`);
    await page.screenshot({ path: endShot }); await info.attach('package-end-confirm', { path: endShot, contentType: 'image/png' });
    await ending.getByRole('button', { name: '結束整個方案' }).click();
    await page.getByRole('alertdialog', { name: '方案已結束' }).getByRole('button', { name: '完成' }).click();
    expect(planPosts).toEqual([{ dry_run: true }, { dry_run: false, preview_token: 'a'.repeat(64) }]);
    expect(new Set(writes)).toEqual(new Set(['POST /api/v1/course-packages/81/close']));
    writes.length = 0;
    const single = page.getByTestId('contract-card-44');
    await expect(single.getByRole('button', { name: /回報給總部|結束整個方案/ })).toHaveCount(0);
    await single.getByRole('button', { name: '合成單科 的更多操作', exact: true }).click();
    await page.getByRole('menuitem', { name: '結案（不續報）', exact: true }).click();
    await expect(page.getByRole('dialog')).toContainText('合成單科');

    // #573: reflect the next backend read after retiring a settled package.
    packageRetired = true;
    await page.reload();
    await page.getByTestId('bill-search').fill('合成結案學生');
    await expect(page.getByTestId('bill-row-c44')).toBeVisible();
    await expect(page.getByTestId('bill-row-c42')).toHaveCount(0);
    expect(writes).toEqual([]); expect(errors).toEqual([]);
  });
}

test('In-App588: the bill summary follows its tabs and the guide stays with bill controls', async ({ page }, info) => {
  await installMock(page);
  for (const width of [390, 655, 1024, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('/tuition-collection-pilot-mount.html');
    const tabs = page.getByRole('tablist', { name: '帳單與收款檢視' });
    const bills = page.getByRole('tabpanel', { name: '帳單', exact: true });
    const summary = bills.getByTestId('bill-summary');
    const guide = bills.getByTestId('billing-guide-start');
    await expect(guide).toBeVisible();
    const tabBounds = await tabs.boundingBox();
    const summaryBounds = await summary.boundingBox();
    const guideBounds = await guide.boundingBox();
    const summaryGap = summaryBounds.y - (tabBounds.y + tabBounds.height);
    expect(summaryGap, `summary gap at ${width}px`).toBeLessThanOrEqual(32);
    expect(guideBounds.y).toBeGreaterThanOrEqual(summaryBounds.y + summaryBounds.height);
    expect(guideBounds.height).toBeGreaterThanOrEqual(44);
    await info.attach(`accounting-layout-${width}`, { body: JSON.stringify({ summaryGap, guideHeight: guideBounds.height }), contentType: 'application/json' });
    if (width === 1024) {
      const filters = await bills.getByRole('group', { name: '篩選', exact: true }).boundingBox();
      expect(filters.width).toBeGreaterThanOrEqual(360);
      expect(filters.height).toBeLessThanOrEqual(112);
      await info.attach('accounting-filters-1024', { body: JSON.stringify({ width: filters.width, height: filters.height }), contentType: 'application/json' });
    }
    await tabs.getByRole('tab', { name: '收款紀錄' }).click();
    await expect(page.getByRole('tabpanel', { name: '收款紀錄' })).toBeVisible();
    await expect(guide).toBeHidden();
    await tabs.getByRole('tab', { name: '帳單', exact: true }).click();
    await guide.focus();
    await guide.press('Enter');
    await expect(bills.getByTestId('bg-step')).toBeVisible();
  }
});

for (const width of [375, 1280]) {
  test(`In-App584: billing guide can close a paid single course @${width}`, async ({ page }, info) => {
    const writes = [];
    let closed = false;
    await page.setViewportSize({ width, height: 950 });
    await page.route('**/*', route => new URL(route.request().url()).hostname === '127.0.0.1' ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    const common = { student_id: 99, student_name: '合成續課學生', schedule_mode: 'count',
      payment_status: 'renew_needed', payable_outstanding: 0, remaining_sessions: 1 };
    const single = { ...common, id: 42, subject: '合成單科' };
    const shared = { ...common, id: null, package_id: 81, subject: '合成共用方案' };
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: closed ? [shared] : [single, shared] }));
    await page.route('**/api/v1/accounting/ledger?**', route => route.fulfill({ json: { courses: [{ id: 42 }], invoices: [], receipts: [] } }));
    await page.route('**/api/v1/student-classes/42/pause', route => {
      writes.push({ method: route.request().method(), body: route.request().postDataJSON() });
      closed = true;
      return route.fulfill({ json: { message: '已結案' } });
    });
    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('billing-guide-start').click();
    const step = page.getByTestId('bg-step');
    await expect(step.getByRole('button', { name: '去續課', exact: true })).toBeVisible();
    const settle = step.getByRole('button', { name: '結案（不續報）', exact: true });
    await expect(settle).toBeVisible();
    await step.screenshot({ path: info.outputPath('renewal-actions.png') });
    const dialog = page.getByRole('dialog').filter({ hasText: '確認結案此課程' });
    await settle.click();
    await expect(dialog).toContainText('合成單科');
    await expect(dialog).toContainText('還有 1 堂未上');
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    expect(writes).toEqual([]);
    await settle.click();
    await dialog.getByRole('button', { name: '確認結案', exact: true }).click();
    await expect(step.getByTestId('bg-gone')).toBeVisible();
    expect(writes).toEqual([{ method: 'POST', body: { action: 'pause', reason: 'settled', forfeit_remaining: true } }]);
    await page.getByTestId('bg-next').click();
    await expect(step.getByRole('button', { name: '到學生帳務', exact: true })).toBeVisible();
    await expect(settle).toHaveCount(0);
  });
}

// 智慧登帳引導: one bill at a time — the slip for an unpaid bill, then 登記 → 現在確認入帳 → that payment's receipt.
for (const width of [375, 1280]) {
  test(`billing guide walks unpaid → slip → 登記 → 確認入帳 → receipt → next @${width}`, async ({ page, context }, info) => {
    const writes = []; const errors = []; const receiptReads = [];
    let state = 'unpaid';
    page.on('pageerror', error => errors.push(error.message));
    page.on('request', request => {
      const p = new URL(request.url()).pathname;
      if (p.startsWith('/api/v1/') && request.method() !== 'GET') writes.push(request.method() + ' ' + p);
      if (p.endsWith('/receipt')) receiptReads.push(p);
    });
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.setViewportSize({ width, height: 950 });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.route('**/*', route => ['127.0.0.1', 'localhost'].includes(new URL(route.request().url()).hostname) ? route.fallback() : route.abort());
    await page.route('**/api/v1/**', route => route.fulfill({ json: { data: [] } }));
    await installMock(page);
    const base = { student_id: 99, schedule_mode: 'date', payable_status: 'invoiced', settlement_day: 10,
      course_start_date: '2026-09-01', course_end_date: '2027-01-31', billing_period: '2026-11', billing_period_start: '2026-11-01', billing_period_end: '2026-11-30', due_date: '2026-11-10' };
    const first = () => ({ ...base, id: 6, student_name: '合成引導學生甲', subject: '合成數學', payable_invoice_id: 17, payable_amount: 6000,
      ...(state === 'unpaid' ? { payment_status: 'unpaid', payable_outstanding: 6000, paid_amount: 0 }
        : state === 'pending' ? { payment_status: 'pending_report', latest_payment_report_id: 55, payable_outstanding: 6000, paid_amount: 0 }
        : { payment_status: 'partial', payable_outstanding: 3000, paid_amount: 3000, has_confirmed_receipt: true, receipt_report_id: 55 }) });
    const second = { ...base, id: 8, student_name: '合成引導學生乙', subject: '合成英文', payable_invoice_id: 18, payable_amount: 1000, payable_outstanding: 1000, paid_amount: 0, payment_status: 'unpaid' };
    await page.route('**/api/v1/students**', route => route.fulfill({ json: [{ id: 99, name: '合成引導學生', status: 'active', enable: 1 }] }));
    await page.route('**/api/v1/alerts/tuition**', route => route.fulfill({ json: [first(), second] }));
    await page.route('**/api/v1/accounting/ledger?**', route => route.fulfill({ json: {
      student: { id: 99, name: '合成引導學生' }, summary: {}, courses: [{ id: 6 }, { id: 8 }], anomalies: [],
      invoices: [
        { id: 17, student_class_id: 6, status: state === 'confirmed' ? 'partial' : 'unpaid', total_amount: 6000, calculated_applied_amount: state === 'confirmed' ? 3000 : 0, outstanding_amount: state === 'confirmed' ? 3000 : 6000, period_start: '2026-11-01', period_end: '2026-11-30', payments: [] },
        { id: 18, student_class_id: 8, status: 'unpaid', total_amount: 1000, calculated_applied_amount: 0, outstanding_amount: 1000, period_start: '2026-11-01', period_end: '2026-11-30', payments: [] },
      ],
      receipts: state === 'unpaid' ? [] : [{ report_id: 55, student_class_id: 6, status: state, amount: 3000, payment_date: '2026-11-18', payment_method: 'transfer', account_last5: '12345' }],
    } }));
    await page.route('**/api/v1/accounting/contracts/*/sessions', route => route.fulfill({ json: { sessions: [{ class_session_id: 1, date: '2026-11-04', start_time: '18:00', status: 'attended' }] } }));
    await page.route('**/api/v1/invoices/*/slip-data', route => route.fulfill({ json: { invoice_id: 17, student_name: '合成引導學生甲', campus_name: '合成分校', status: 'unpaid', remaining: 6000, total_amount: 6000, paid_amount: 0,
      due_date: '2026-11-10', issue_date: '2026-11-01', items: [{ description: '合成數學 2026-11', period_start: '2026-11-01', period_end: '2026-11-30', amount: 6000 }], sessions: [] } }));
    await page.route('**/api/v1/payment-reports/director-record', route => { state = 'pending'; return route.fulfill({ json: { message: '已送出，待確認入帳', report_id: 55, payment_id: null, invoice_id: 17, status: 'pending' } }); });
    await page.route('**/api/v1/payment-reports/55/confirm', route => { state = 'confirmed'; return route.fulfill({ json: { message: '已確認入帳', report_id: 55, payment_id: 501, invoice_id: 17 } }); });
    await page.route('**/api/v1/payment-reports/55/receipt', route => route.fulfill({ json: { receipt_no: 'R-000055', student_name: '合成引導學生甲', campus_name: '合成分校', subject: '合成數學', schedule_mode: 'date',
      amount: 3000, payment_date: '2026-11-18', payment_method: 'transfer', period_start: '2026-11-01', period_end: '2026-11-30', confirmed_at: '2026-11-18 21:00' } }));

    await page.goto('/tuition-collection-pilot-mount.html');
    await page.getByTestId('billing-guide-start').click();
    const guide = page.getByTestId('billing-guide');
    await expect(guide.getByTestId('bg-progress')).toHaveText('第 1 筆／共 2 筆');
    await expect(guide.getByTestId('bg-title')).toContainText('合成引導學生甲');
    await expect(guide.getByTestId('bg-facts')).toContainText('課程期間2026-09-01 ~ 2027-01-31');
    await expect(guide.getByTestId('bg-facts')).toContainText('本次帳單計費期間2026-11-01 ~ 2026-11-30');
    await expect(guide.getByTestId('bg-money')).toContainText('未繳NT$ 6,000');
    const box = await guide.boundingBox();
    expect(box.x).toBeGreaterThanOrEqual(0); expect(box.x + box.width).toBeLessThanOrEqual(width + 1);

    // 未繳: the slip of this bill, without leaving the screen.
    await guide.getByTestId('bg-doc-copy').click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toContain('帳單編號 #17');
    const slipDownload = page.waitForEvent('download');
    await guide.getByTestId('bg-doc-download').click();
    expect((await slipDownload).suggestedFilename()).toBe('繳費單_合成引導學生甲_17.png');
    await expect(guide.getByTestId('bg-doc')).toBeVisible();
    const shot = async (name) => { const p = info.outputPath(`billing-guide-${name}-${width}.png`); await page.screenshot({ path: p, fullPage: true }); await info.attach(`billing-guide-${name}`, { path: p, contentType: 'image/png' }); };
    await expect(guide.getByTestId('bg-doc-download')).toBeEnabled();
    await expect(page.getByTestId('bill-search')).toBeHidden(); // one bill at a time: the list is out of the way
    await shot('unpaid-slip');
    expect(writes).toEqual([]);

    // 繳了: the existing 登記 form, a part payment, then 現在確認入帳 on the same screen.
    await guide.getByTestId('bg-record').click();
    const form = page.getByRole('dialog', { name: '登記收款' });
    await form.locator('input[type="number"]').fill('3000');
    await form.getByTestId('pe-amount-ack').check(); // a part payment differs from the bill: the form asks for a check first (#5514)
    await form.getByRole('button', { name: '登記收款' }).click();
    await expect(guide.getByTestId('bg-notice')).toContainText('還沒確認入帳');
    await expect(guide.getByTestId('bg-report')).toContainText('NT$ 3,000');
    await guide.getByTestId('bg-confirm').click();
    await page.getByRole('button', { name: '確認入帳', exact: true }).last().click();
    await expect(guide.getByTestId('bg-step')).toContainText('本次實收 NT$ 3,000');
    await expect(guide.getByTestId('bg-remaining')).toContainText('未繳 NT$ 3,000');

    // 收據: of that confirmed payment; copying and downloading twice creates nothing.
    await guide.getByTestId('bg-doc-copy').click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toContain('R-000055');
    for (let i = 0; i < 2; i += 1) {
      const receiptDownload = page.waitForEvent('download');
      await guide.getByTestId('bg-doc-download').click();
      expect((await receiptDownload).suggestedFilename()).toBe('電子收據-R-000055.png');
    }
    await expect(guide.getByTestId('bg-doc-download')).toBeEnabled();
    await shot('receipt');
    expect(writes).toEqual(['POST /api/v1/payment-reports/director-record', 'PUT /api/v1/payment-reports/55/confirm']);
    expect(receiptReads).toHaveLength(1);

    await guide.getByTestId('bg-next').click();
    await expect(guide.getByTestId('bg-title')).toContainText('合成引導學生乙');
    await expect(guide.getByTestId('bg-progress')).toHaveText('第 2 筆／共 2 筆');
    expect(errors).toEqual([]);
  });
}
