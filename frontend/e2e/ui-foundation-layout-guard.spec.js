import { test, expect } from '@playwright/test';
import { CLASSMATES, DAY_LABELS, TODAY, mockStudyWeekApi } from './fixtures/ui-foundation/study-week-data.js';
import { installApiMocks } from './fixtures/ui-foundation/apiMocks.js';
import { mockLearningSchedule, scheduleStudent, scheduleSubject } from './fixtures/learningSchedule.js';
import { TRUST_CENTER, TRUST_STUDENTS } from './fixtures/directorTrust.js';
import { installParttimePayrollMock } from './fixtures/parttimePayroll.js';
import { installSubjectUnitsMock } from './fixtures/subjectUnits.js';
import { installLineIntegrationMock } from './fixtures/lineIntegration.js';
import { installTeacherWorkbenchLayoutMock, TEACHER_WORKBENCH_NAMES } from './fixtures/teacherWorkbenchLayout.js';
import { installFeedbackReportListLayoutMock } from './fixtures/feedbackReportListLayout.js';

// Fixture-only: mounts pilot-mount.html on the fake-data Vite server, which the live site lacks.
// UI Smoke (SMOKE_BASE_URL set) must skip it; the UI-foundation jobs run it.
test.skip(Boolean(process.env.SMOKE_BASE_URL), 'Fixture-only guard runs in the UI-foundation jobs.');

// Let native sharding split this large fixture file without adding CI workers.
// Every case owns its page/routes and resets its mock counters before use.
test.describe.configure({ mode: 'parallel' });

/**
 * Layout guard for pages migrated to the ui components (in-app #541 / #542 / #543, #4989).
 * Real browser, realistic CJK data, desktop + phone, every 字級 setting. A page is guarded by adding ONE entry to PAGES.
 *
 * For every page x viewport x font size it asserts:
 *   (a) a name never renders taller than 1.6 x its line height (no per-character wrapping);
 *   (b) the page body has no horizontal overflow;
 *   (c) sibling rows start at the same x (within 1px), whether or not a row shows a checkbox;
 *   (d) optional `touch` selectors: every visible match is at least 44 x 44 and the selectors match something.
 * It runs in the required ui-foundation job (see playwright.ui-foundation.config.js), not the visual-regression job.
 */

const TEXT_SIZES = ['standard', 'medium', 'large']; // useTextSize.js TEXT_SIZES (標準, 稍大, 大)
const VIEWPORTS = process.env.ALLTRUE_IPHONE_PORTRAIT === '1'
  ? [{ name: 'iphone-17', width: 402, height: 874 }, { name: 'iphone-17e', width: 390, height: 844 }]
  : [{ name: 'desktop-1536', width: 1536, height: 784 }, { name: 'phone-375', width: 375, height: 800 }];
// Tablet widths, run for the 課程查找 entries only (the course rows change layout at 768 and 1024).
const TABLET_VIEWPORTS = [{ name: 'tablet-768', width: 768, height: 1024 }, { name: 'laptop-1024', width: 1024, height: 768 }, { name: 'laptop-1099', width: 1099, height: 768 }];
const json = (route, body) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
const waitForDialogMotion = (page) => page.getByRole('dialog').evaluate(async (dialog) => {
  await Promise.allSettled(dialog.getAnimations().map((animation) => animation.finished));
});

const NAMES = ['林宥辰', '陳品妤', '王子謙', '張育豪', '李欣怡', '黃柏諺', '吳佳穎', '蔡承翰', '劉宇軒', '楊雅婷', '許家瑋', '鄭淑芬', '謝宗翰', '郭怡君', '洪瑞', '曾翊', '周小明', '蕭婉如', '賴冠廷', '歐陽子安'];
const BINDING_HEALTH_NAMES = [...NAMES.slice(0, 11), '歐陽子安'];
const SUBJECTS = ['國中數學', '高中英文', '國小自然', '高二物理（先修班）', '國中理化與生物綜合複習衝刺班', '一對一作文'];

const FEE_LEDGER_NAMES = ['歐陽子安', '林宥辰', '范姜宜蓁', '陳品妤'];
const COURSE_NAMES = ['林宥辰', '歐陽子晴', '范姜宜蓁', '司馬文傑', '陳品妤', '曾翊'];
const COURSE_MGMT = {
  // 課程查找, slices 1-4 (issue 4989): header, toolbar, 課程分布 strip, the student group cards and the course rows inside them.
  // The left-edge group mixes the header title column, the toolbar card, the strip label and the group cards on purpose:
  // they are different elements, so a gutter that differs between header and list makes it fail (a list of identical cards cannot).
  key: 'course-mgmt',
  url: '/pilot-mount.html?page=course&mode=normal',
  names: COURSE_NAMES,
  allNames: true,
  rows: ['.course-workbench__intro, .course-header-card, .course-stats-disclosure__label, .student-group-card', '.contract-item'],
  touch: ['.student-group-toggle', '.focus-btn', '.student-group-view-tab', '[data-testid="course-row-primary"]', '.course-row .action-menu-trigger', '.paused-notice__btn', '[data-testid="course-usage-review"] button'],
  // Slice 3: the five facts of a course row sit in one line under the column header at desktop (same left edges, same top),
  // and on a phone no fact or action sticks out of its row.
  extra: {
    run: () => {
      const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.display !== 'none' && cs.visibility !== 'hidden'; };
      const round = (n) => Math.round(n * 10) / 10;
      const head = [...document.querySelectorAll('.contract-list-head')].find(visible);
      const headLefts = head ? [...head.children].map((c) => round(c.getBoundingClientRect().left)) : [];
      const rows = [...document.querySelectorAll('.course-row')].filter(visible).map((row) => {
        const box = row.getBoundingClientRect();
        const cells = [...row.children].map((c) => c.getBoundingClientRect());
        const value = row.querySelector('[data-col="remaining"] .remaining-value');
        const [cr, cg, cb] = (value ? getComputedStyle(value).color : 'rgb(0, 0, 0)').match(/\d+(\.\d+)?/g).map(Number);
        const badge = row.querySelector('.payment-status-badge');
        const [br, bg, bb] = (badge ? getComputedStyle(badge).color : 'rgb(0, 0, 0)').match(/\d+(\.\d+)?/g).map(Number);
        return {
          lefts: cells.map((c) => round(c.left)), tops: cells.map((c) => round(c.top)),
          overflow: cells.filter((c) => c.right > box.right + 1 || c.left < box.left - 1).length, count: cells.length,
          low: row.querySelector('[data-col="remaining"]')?.classList.contains('low') || false, paused: row.classList.contains('course-paused'),
          valueRed: cr > cg + 80 && cb > cg + 20, badgeText: badge?.textContent.trim() || '', badgeRed: br > bg + 80 && bb > bg + 20,
        };
      });
      const rgbOf = (el) => getComputedStyle(el).color.match(/\d+(\.\d+)?/g).map(Number);
      const usageRed = [...document.querySelectorAll('.course-row [data-testid="course-usage-review"]')].filter(visible).map((notice) => { const [r, g, bl] = rgbOf(notice); return r > g + 80 && bl > g + 20; });
      return { headLefts, rows, usageRed };
    },
    assert: (r, vp) => {
      expect(r.rows.length, 'course rows must be on screen').toBeGreaterThan(0);
      expect(r.usageRed.length, 'the fixture has a course with a usage review').toBeGreaterThan(0);
      expect(r.usageRed.every(Boolean), 'the 堂數待對帳 notice of a course row is red').toBe(true);
      for (const row of r.rows) {
        expect(row.count, 'a row has five cells: subject, next, remaining, payment, actions').toBe(5);
        expect(row.overflow, 'a cell of a course row sticks out of its row').toBe(0);
        // a low 堂數 is red, but a paused course's low count is not; owed (未繳) is red, partial (繳了一部分) is not
        if (row.low) expect(row.valueRed, `a low 堂數 is red unless the course is paused (paused: ${row.paused})`).toBe(!row.paused);
        else expect(row.valueRed, 'a normal 堂數 stays ink').toBe(false);
        if (row.badgeText === '未繳') expect(row.badgeRed, '未繳 is red').toBe(true);
        if (row.badgeText.includes('一部分')) expect(row.badgeRed, '部分 is a warning tone, not red').toBe(false);
        if (vp.width >= 1024) {
          expect(r.headLefts.length, 'the column header is shown at desktop').toBe(5);
          row.lefts.slice(0, 4).forEach((x, i) => expect(Math.abs(x - r.headLefts[i]), `column ${i} of a row lines up with its header (${row.lefts.join(',')} vs ${r.headLefts.join(',')})`).toBeLessThanOrEqual(1));
          expect(Math.max(...row.tops) - Math.min(...row.tops), 'the five cells of a desktop row share one top').toBeLessThanOrEqual(1);
        } else {
          expect(r.headLefts.length, 'no column header on a phone').toBe(0);
        }
      }
    },
  },
  mock: async (page) => {
    const data = COURSE_NAMES.map((n, i) => ({ id: 100 + i, ...(i === 2 ? { usage_balance_status: 'review_required' } : {}), ...(i === 3 ? { PackageID: 5, PackageName: '雙科方案' } : {}), student_id: 9100 + i, student_name: n, teacher_name: ['王老師', '李大華老師', '陳小明老師'][i % 3], subject: 'math', subject_name: SUBJECTS[i % 6], first_class_date: '2026-09-01', status: i === 1 ? 'inactive' : 'active', ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8, sessions_used: 3, remaining_sessions: i === 1 || i === 2 ? 1 : 5, payment_status: ['unpaid', 'paid', 'partial'][i % 3], class_type: 'one_on_one' }));
    await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/student-classes' ? { data, total: data.length, current_page: 1, last_page: 1 } : { data: [] }));
  },
};
// The opened help panel (#4989 slice 1 follow-up): it takes its own full row, starts on the title's left edge and does not push the page sideways.
const COURSE_MGMT_HELP_OPEN = {
  ...COURSE_MGMT,
  key: 'course-mgmt (help panel open)',
  allNames: false,
  rows: ['.course-workbench__intro, .course-workbench__help[open], .course-workbench__help[open] > summary > svg, .course-workbench__help[open] > p'],
  touch: ['.course-workbench__help[open] > summary'],
  setup: async (page) => { await page.locator('[data-testid="course-help"] > summary').click(); await expect(page.locator('.course-workbench__help[open]')).toBeVisible(); },
};

// 課程查找 slice 4 (issue 4989): the history cards. Five closed courses of one student, one per closed state, one with a usage review.
// Checks that every card keeps its facts inside the card, that each closed state carries its tone (settled = success, owed = danger,
// completed / package = neutral) and that the 堂數待對帳 notice stays red.
const HISTORY_CARD_CASES = [
  { id: 200, reason: 'completed', over: {} },
  { id: 201, reason: 'settled', over: { class_type: 'one_on_two', usage_balance_status: 'review_required' } },
  { id: 202, reason: 'waived', over: { PackageID: 5, PackageName: '雙科方案', teacher_name: '李大華老師' } },
  { id: 203, reason: 'converted_trial', over: { class_type: 'trial', sessions_purchased: 1, sessions_used: 1 } },
  { id: 204, reason: 'contract_amended', over: { payment_status: 'unpaid', class_type: 'one_on_three' } },
];
const COURSE_MGMT_HISTORY = {
  ...COURSE_MGMT,
  key: 'course-mgmt (history cards open)',
  names: ['林宥辰'],
  allNames: false,
  rows: ['.history-course-card'],
  touch: ['.history-section__toggle', '.history-course-card .btn-toggle', '.history-course-card .action-menu-trigger', '.history-course-card [data-testid="course-usage-review"] button'],
  setup: async (page) => {
    await page.getByText('林宥辰', { exact: true }).first().waitFor({ state: 'attached' });
    for (const toggle of await page.locator('.history-section__toggle').all()) await toggle.click();
    await expect(page.locator('.history-course-card')).toHaveCount(HISTORY_CARD_CASES.length);
  },
  extra: {
    run: () => {
      const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.display !== 'none' && cs.visibility !== 'hidden'; };
      const rgb = (el) => getComputedStyle(el).color.match(/\d+(\.\d+)?/g).map(Number);
      const isRed = ([r, g, b]) => r > g + 80 && b > g + 20;
      const isGreen = ([r, g, b]) => g > r + 15 && g > b;
      return [...document.querySelectorAll('.history-course-card')].filter(visible).map((card) => {
        const box = card.getBoundingClientRect();
        const inside = [...card.querySelectorAll('*')].filter(visible).filter((el) => { const r = el.getBoundingClientRect(); return r.right > box.right + 1 || r.left < box.left - 1; }).length;
        const notice = card.querySelector('[data-testid="course-usage-review"]');
        return {
          id: Number(card.getAttribute('data-contract-id')), outside: inside, oldTags: card.querySelectorAll('.tag, .status-tag').length,
          facts: card.querySelectorAll('.history-course-card__details dt').length,
          badges: [...card.querySelectorAll('[data-slot="status-badge"]')].map((b) => ({ text: b.textContent.trim(), tone: b.getAttribute('data-tone'), red: isRed(rgb(b)), green: isGreen(rgb(b)) })),
          notice: notice ? { red: isRed(rgb(notice)), heights: [...notice.querySelectorAll('button')].map((button) => Math.round(button.getBoundingClientRect().height)) } : null,
        };
      });
    },
    assert: (cards) => {
      expect(cards.length, 'every history card is on screen').toBe(HISTORY_CARD_CASES.length);
      const byId = Object.fromEntries(cards.map((c) => [c.id, c]));
      for (const c of cards) {
        expect(c.outside, `a part of history card ${c.id} sticks out of the card`).toBe(0);
        expect(c.oldTags, `history card ${c.id} still uses the old .tag / .status-tag`).toBe(0);
        expect(c.facts, `history card ${c.id} shows 開課, 老師, 費用 and 堂數`).toBeGreaterThanOrEqual(4);
        // An owed 未收 course uses the danger tone, and the 堂數待對帳 notice is checked separately.
        // Keyed on the tone, not on the badge's words, so rewording a label cannot flip a colour check.
        for (const b of c.badges) expect(b.red, `badge 「${b.text}」 (tone ${b.tone}) on history card ${c.id} is red exactly when its tone is danger`).toBe(b.tone === 'danger');
      }
      const tone = (id, text) => byId[id].badges.find((b) => b.text.includes(text));
      expect(tone(201, '已結算')?.tone, 'a settled course is success').toBe('success');
      expect(tone(201, '已結算')?.green, 'success is green').toBe(true);
      expect(tone(202, '歷史')?.tone, 'a waived course is success').toBe('success');
      expect(tone(202, '方案')?.tone, 'the package badge is neutral').toBe('neutral');
      expect(tone(203, '已轉正式')?.tone, 'a converted trial is success').toBe('success');
      expect(tone(204, '未繳')?.tone, 'ended with money owed (未繳) is danger, like 未繳 on an active row').toBe('danger');
      expect(tone(200, '已完課')?.tone, 'a completed course is neutral').toBe('neutral');
      expect(tone(200, '已完課')?.green, 'neutral is not green').toBe(false);
      const notice = byId[201].notice;
      expect(notice?.red, 'the 堂數待對帳 notice is red').toBe(true);
      expect(notice.heights).toHaveLength(2);
      for (const height of notice.heights) expect(height, 'each review action is at least 44px tall').toBeGreaterThanOrEqual(44);
      expect(byId[200].notice, 'only the course with a usage review has the notice').toBeNull();
    },
  },
  mock: async (page) => {
    const base = (o) => ({ student_id: 9100, student_name: '林宥辰', teacher_name: '歐陽子晴老師', subject: 'math', ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8, class_type: 'one_on_one', ...o });
    const history = HISTORY_CARD_CASES.map(({ id, reason, over }) => base({ id, first_class_date: `2025-0${id - 199}-01`, status: 'inactive', history_reason: reason, closed_reason: reason, is_active_course: false, sessions_used: 8, remaining_sessions: 0, payment_status: 'paid', ...over }));
    const active = base({ id: 100, first_class_date: '2026-09-01', status: 'active', is_active_course: true, sessions_used: 3, remaining_sessions: 5, payment_status: 'paid' });
    const data = [active, ...history];
    await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/student-classes' ? { data, total: data.length, current_page: 1, last_page: 1 } : { data: [] }));
  },
};

// 課程查找 slice 5 (issue 4989): the 帳務資料 tab. Money screen: every status keeps its tone (owed / anomaly = danger, partial / needs a look = warning,
// paid = success, nothing to pay = neutral), red appears only on debt, and every amount line is tabular and on one line.
const BILLING_CASES = [
  { id: 100, status: 'unpaid', invoice: { status: 'unpaid', total_amount: 4800 }, reports: [] },
  // a bill with both a start and an end date: the period `2026-09-01 ~ 2026-12-31` must not run into its neighbour (Codex finding on PR 5290)
  { id: 101, status: 'partial', invoice: { status: 'partial', total_amount: 6400 }, reports: [{ status: 'pending', payment_date: '2026-11-03', account_last5: '12345' }], over: { end_date: '2026-12-31' } },
  { id: 102, status: 'paid', invoice: { status: 'paid', total_amount: 3200 }, reports: [{ status: 'confirmed', payment_date: '2026-10-28' }] },
  { id: 103, status: 'pending_report', invoice: null, reports: [{ status: 'pending', payment_date: '2026-11-10' }], charge: 5600 },
  { id: 104, status: 'unpaid', invoice: null, reports: [], over: { class_type: 'tutoring', tutoring_billing_anomaly: true } },
];
let BILLING_PAGED = false;
const COURSE_MGMT_BILLING = {
  ...COURSE_MGMT,
  key: 'course-mgmt (billing table)',
  names: ['林宥辰'],
  allNames: false,
  // every row starts at the table's left edge; the column header joins them from 1024px (under it the header is screen-reader only, see extra)
  rows: ['.student-billing-table td:first-child'],
  touch: ['.student-billing-table tbody button', '.student-billing-wrap [role="status"] button'],
  setup: async (page) => {
    await page.getByRole('tab', { name: '帳務資料', exact: true }).first().click();
    await expect(page.locator('.student-billing-table tbody tr')).toHaveCount(BILLING_CASES.length);
    if (page.viewportSize().width < 1024) {
      // The owed row (100) keeps both secondary actions in its 更多 menu while the primary action stays visible.
      await page.locator('.student-billing-table tbody tr').first().locator('.action-menu-trigger:visible').click();
      await expect(page.getByRole('menuitem', { name: '繳費單' })).toBeVisible();
      await expect(page.getByRole('menuitem', { name: '在這裡看帳務' })).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(page.getByRole('menuitem')).toHaveCount(0);
    }
  },
  extra: {
    run: () => {
      const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.display !== 'none' && cs.visibility !== 'hidden'; };
      const rgb = (el) => getComputedStyle(el).color.match(/\d+(\.\d+)?/g).map(Number);
      const isRed = ([r, g, b]) => r > g + 80 && b > g + 20;
      const isGreen = ([r, g, b]) => g > r + 15 && g > b;
      const wrap = document.querySelector('.student-billing-wrap');
      const table = document.querySelector('.student-billing-table');
      const lineH = (el) => parseFloat(getComputedStyle(el).lineHeight) || parseFloat(getComputedStyle(el).fontSize) * 1.4;
      const summary = [...wrap.querySelectorAll('[role="status"]')].find((el) => el.textContent.includes('學生歷史帳務'));
      const owed = summary ? [...summary.querySelectorAll('span')].filter((el) => el.textContent.includes('尚有未繳')).pop() : null; // the innermost span that holds the words
      return {
        headLeft: Math.round(table.querySelector('thead th:first-child').getBoundingClientRect().left * 10) / 10,
        rowLeft: Math.round(table.querySelector('tbody td:first-child').getBoundingClientRect().left * 10) / 10,
        wrapScroll: wrap.scrollWidth - wrap.clientWidth, wrapOverflowX: getComputedStyle(wrap).overflowX,
        oldClasses: wrap.querySelectorAll('.tag, .subject-tag, .course-table, .price-line, .hint').length,
        headers: [...table.querySelectorAll('thead th')].map((th) => ({ text: th.textContent.trim(), h: Math.round(th.getBoundingClientRect().height), upper: getComputedStyle(th).textTransform })),
        owedRed: owed ? isRed(rgb(owed)) : null, owedText: owed?.textContent.trim() || '',
        rows: [...table.querySelectorAll('tbody tr')].filter(visible).map((tr) => {
          const badge = tr.querySelector('[data-slot="status-badge"]');
          const box = tr.getBoundingClientRect();
          return {
            ref: tr.querySelector('[data-testid="billing-contract-period"]')?.textContent.trim() || '',
            badge: badge ? { text: badge.textContent.trim(), tone: badge.getAttribute('data-tone'), red: isRed(rgb(badge)), green: isGreen(rgb(badge)) } : null,
            amounts: [...tr.querySelectorAll('[data-testid="billing-amount"]')].map((a) => ({ text: a.textContent.trim(), tabular: getComputedStyle(a).fontVariantNumeric.includes('tabular-nums'), oneLine: a.getBoundingClientRect().height <= lineH(a) * 1.6, red: isRed(rgb(a)) })),
            buttons: [...tr.querySelectorAll('button')].filter(visible).map((b) => ({ h: Math.round(b.getBoundingClientRect().height), red: isRed(rgb(b)) })),
            outside: [...tr.querySelectorAll('td > *')].filter(visible).filter((el) => el.getBoundingClientRect().right > table.getBoundingClientRect().right + 1).length,
            height: Math.round(box.height),
            display: getComputedStyle(tr).display,
            // no cell's content runs past its own box, and no two cells of the row overlap
            cellOverflow: [...tr.children].filter((td) => td.scrollWidth > td.clientWidth + 1).length,
            cellOverlap: [...tr.children].filter(visible).reduce((n, a, i, all) => n + all.slice(i + 1).filter((b) => { const x = a.getBoundingClientRect(); const y = b.getBoundingClientRect(); return Math.min(x.right, y.right) - Math.max(x.left, y.left) > 1 && Math.min(x.bottom, y.bottom) - Math.max(x.top, y.top) > 1; }).length, 0),
            // slice 6: under 1024px one primary action is visible and the rest sit in the 更多 menu
            primaries: [...tr.querySelectorAll('td:last-child button')].filter(visible).filter((b) => !b.classList.contains('action-menu-trigger')).length,
            menus: [...tr.querySelectorAll('td:last-child .action-menu-trigger')].filter(visible).length,
            ledgerDirect: [...tr.querySelectorAll('.btn-invoices')].filter(visible).length,
            beyondViewport: [...tr.querySelectorAll('button')].filter(visible).filter((b) => { const x = b.getBoundingClientRect(); return x.left < 0 || x.right > innerWidth + 1; }).length,
          };
        }),
      };
    },
    assert: (r, vp) => {
      expect(r.rows.length, 'every billing row is on screen').toBe(BILLING_CASES.length);
      expect(r.oldClasses, 'the 帳務資料 table no longer uses the old .tag / .subject-tag / .course-table / .price-line / .hint classes').toBe(0);
      expect(r.wrapOverflowX, 'the billing panel scrolls inside itself, never the page').toBe('auto');
      expect(r.headers.map((h) => h.text), 'the six column headers keep their words').toEqual(['科目', '合約／期間', '繳費', '最近回報', '收據', '操作']);
      for (const h of r.headers) {
        if (vp.width >= 1024) expect(h.h, `header 「${h.text}」 is 44px tall`).toBeGreaterThanOrEqual(44);
        expect(h.upper, `header 「${h.text}」 is not upper-cased`).toBe('none');
      }
      if (vp.width >= 1024) expect(Math.abs(r.headLeft - r.rowLeft), `header starts at x ${r.headLeft}, rows at ${r.rowLeft}`).toBeLessThanOrEqual(1);
      for (const row of r.rows) {
        expect(row.beyondViewport, `a button of row ${row.ref} is outside the viewport`).toBe(0);
        expect(row.cellOverflow, `a cell of row ${row.ref} holds content wider than itself (it would run into its neighbour)`).toBe(0);
        expect(row.cellOverlap, `two cells of row ${row.ref} overlap`).toBe(0);
        if (vp.width < 1024) {
          // PAGE_TEMPLATE §5 rule 9 (slice 6 of issue 4989): a stacked card per bill, one primary action, the rest in the 更多 menu
          expect(row.display, `row ${row.ref} is a stacked card under 1024px`).toBe('grid');
          expect(row.primaries, `row ${row.ref} shows exactly one primary action`).toBe(1);
          expect(row.menus + row.ledgerDirect, `row ${row.ref} keeps the ledger reachable (button or menu)`).toBeGreaterThanOrEqual(1);
        } else {
          expect(row.display, `row ${row.ref} stays a table row from 1024px`).toBe('table-row');
        }
      }
      // colour meaning: red only for debt (owed 未繳, 帳務資料需修正, 尚有未繳 in the summary), warning for a part payment or a report to check, green for paid
      const tones = Object.fromEntries(r.rows.map((row) => [row.badge?.text, row.badge]));
      expect(tones['未繳']?.tone, '未繳 is danger').toBe('danger');
      expect(tones['繳了一部分']?.tone, '部分 is warning').toBe('warning');
      expect(tones['已收']?.tone, '已收 is success').toBe('success');
      expect(tones['已收']?.green, '已收 is green').toBe(true);
      expect(tones['帳務資料需修正']?.tone, 'a tutoring anomaly is danger').toBe('danger');
      expect(Object.values(tones).some((b) => b && b.tone === 'warning' && !['繳了一部分'].includes(b.text)), '待確認入帳 is a warning tone').toBe(true);
      for (const row of r.rows) {
        expect(row.badge, 'every row has exactly one status badge').not.toBeNull();
        expect(row.badge.red, `badge 「${row.badge.text}」 (tone ${row.badge.tone}) is red exactly when its tone is danger`).toBe(row.badge.tone === 'danger');
        expect(row.outside, `a cell of row ${row.ref} sticks out of the table`).toBe(0);
        for (const b of row.buttons) { expect(b.h, 'row buttons are at least 44px').toBeGreaterThanOrEqual(44); expect(b.red, 'a row button is never red').toBe(false); }
        expect(row.amounts.length, `row ${row.ref} shows an amount line (應繳 / 待開單 / 估算)`).toBeGreaterThan(0);
        for (const a of row.amounts) {
          expect(a.tabular, `amount 「${a.text}」 uses tabular numbers`).toBe(true);
          expect(a.oneLine, `amount 「${a.text}」 stays on one line`).toBe(true);
          expect(a.red, `amount 「${a.text}」 is not red (it is a figure, not a debt state)`).toBe(false);
        }
      }
      expect(r.owedText, 'the summary names the owed total').toContain('尚有未繳');
      expect(r.owedRed, 'the owed total in the summary is red').toBe(true);
      expect(r.wrapScroll, 'no inner sideways scroll at any width (stacked cards under 1024px)').toBeLessThanOrEqual(1);
    },
  },
  mock: async (page) => {
    const base = (o) => ({ student_id: 9100, student_name: '林宥辰', teacher_name: '歐陽子晴老師', ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8, sessions_used: 3, remaining_sessions: 5, class_type: 'one_on_one', first_class_date: '2026-09-01', status: 'active', is_active_course: true, ...o });
    const subjects = ['math', 'english', 'physics', 'chemistry', 'science'];
    const data = BILLING_CASES.map((c, i) => base({ id: c.id, subject: subjects[i], payment_status: c.status, ...(c.charge ? { Charge: c.charge } : {}), ...(c.over || {}) }));
    const byId = Object.fromEntries(BILLING_CASES.map((c) => [c.id, c]));
    const paged = BILLING_PAGED; // the page-states entry asks for a second page and two open parent leave cases
    BILLING_PAGED = false;
    const cases = paged ? [{ id: 1, status: 'open', student: { name: '林宥辰' }, payload: { reason: '身體不適', is_late: true } }, { id: 2, status: 'open', student: { name: '歐陽子安' }, payload: { reason: '家裡有事' } }] : [];
    await page.route('**/api/v1/**', (r) => {
      const pathname = new URL(r.request().url()).pathname;
      if (pathname === '/api/v1/student-classes') return json(r, { data, total: paged ? 60 : data.length, current_page: 1, last_page: paged ? 2 : 1, per_page: 30 });
      return json(r, { data: pathname === '/api/v1/exception-workflows' ? cases : [] });
    });
    await page.route('**/api/v1/student-classes/*/invoices', (r) => { const c = byId[r.request().url().match(/student-classes\/(\d+)/)[1]]; return json(r, { invoices: c?.invoice ? [{ id: c.id, ...c.invoice }] : [] }); });
    await page.route('**/api/v1/payment-reports**', (r) => { const c = byId[new URL(r.request().url()).searchParams.get('student_class_id')]; return json(r, { data: c?.reports || [] }); });
    await page.route('**/api/v1/accounting/ledger**', (r) => json(r, { summary: { outstanding_total: 11200 } }));
  },
};

// 課程查找 slice 6 (issue 4989): the page states on the shared parts: parent-leave card (title, one badge per late case, 44px actions, no card in card),
// the pager (one line, 44px buttons, disabled previous button on page 1) and the count line.
const COURSE_MGMT_STATES = {
  ...COURSE_MGMT_BILLING,
  key: 'course-mgmt (page states)',
  names: ['林宥辰', '1 / 2'],
  allNames: false,
  rows: ['.pending-leave-summary, .student-group-card'],
  touch: ['.pagination-btn', '.pending-leave-case__cta', '.pending-leave-summary__cta'],
  setup: async (page) => {
    await page.locator('.pending-leave-disclosure > summary').click();
    await expect(page.getByTestId('pending-leave-case')).toHaveCount(2);
  },
  mock: async (page) => { BILLING_PAGED = true; await COURSE_MGMT_BILLING.mock(page); },
  extra: {
    run: () => {
      const isRed = ([r, g, b]) => r > g + 80 && b > g + 20;
      const rgb = (el) => getComputedStyle(el).color.match(/\d+(\.\d+)?/g).map(Number);
      const summary = document.querySelector('.pending-leave-summary');
      const bar = document.querySelector('.pagination-bar');
      const prev = bar?.querySelector('.pagination-btn');
      return {
        summaryTag: summary?.tagName, title: summary?.querySelector('h3')?.textContent.trim(),
        nestedCards: summary?.querySelectorAll('[data-slot="section-card"]').length,
        lateBadges: [...summary.querySelectorAll('[data-slot="status-badge"]')].map((b) => ({ text: b.textContent.trim(), tone: b.getAttribute('data-tone'), red: isRed(rgb(b)) })),
        ctas: [...summary.querySelectorAll('.pending-leave-case__cta')].map((b) => ({ h: Math.round(b.getBoundingClientRect().height), red: isRed(rgb(b)) })),
        pager: bar ? { info: bar.querySelector('.pagination-info').textContent.trim(), prevDisabled: prev.disabled, scroll: document.documentElement.scrollWidth - innerWidth } : null,
        oldClasses: document.querySelectorAll('.pending-leave-summary__header, .pending-leave-case-list, .btn-soft.pagination-btn').length,
      };
    },
    assert: (r) => {
      expect(r.summaryTag, 'the parent-leave card is a shared SectionCard').toBe('SECTION');
      expect(r.title, 'the card title keeps its words').toBe('家長請假待處理');
      expect(r.nestedCards, 'no card inside the card').toBe(0);
      const late = r.lateBadges.find((b) => b.text === '臨時請假');
      expect(late?.tone, 'a late leave is a warning, not red').toBe('warning');
      for (const b of r.lateBadges) expect(b.red, `badge 「${b.text}」 is red only when its tone is danger`).toBe(b.tone === 'danger');
      for (const c of r.ctas) { expect(c.h, 'the case action is at least 44px').toBeGreaterThanOrEqual(44); expect(c.red, 'a case action is never red').toBe(false); }
      expect(r.pager?.info, 'the pager keeps its words').toContain('共 60 筆');
      expect(r.pager?.prevDisabled, 'previous is disabled on page 1').toBe(true);
      expect(r.pager?.scroll, 'the pager does not widen the page').toBeLessThanOrEqual(1);
      expect(r.oldClasses, 'the old parent-leave / pager classes are gone').toBe(0);
    },
  },
};

// Dark mode, hovered row (Codex finding on issue 4989 slice 5): styles.css has a global `tr:hover td` background rule; the shared dataTable cell classes must
// override it, or light text lands on near-white. Asserts the text/background contrast of every cell of the hovered row is at least 4.5 (WCAG AA).
const COURSE_MGMT_BILLING_DARK = {
  ...COURSE_MGMT_BILLING,
  key: 'course-mgmt (billing table, dark, row hovered)',
  setup: async (page) => {
    await page.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    await page.getByRole('tab', { name: '帳務資料', exact: true }).first().click();
    await expect(page.locator('.student-billing-table tbody tr')).toHaveCount(BILLING_CASES.length);
    await page.locator('.student-billing-table tbody tr').nth(1).hover();
  },
  extra: {
    run: () => {
      const probe = document.createElement('canvas').getContext('2d', { willReadFrequently: true });
      const rgba = (css) => { probe.clearRect(0, 0, 1, 1); probe.fillStyle = '#000'; probe.fillStyle = css; probe.fillRect(0, 0, 1, 1); const [r, g, b, a] = probe.getImageData(0, 0, 1, 1).data; return [r, g, b, a / 255]; };
      const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat([1]);
      const lum = ([r, g, b]) => { const f = (c) => { const v = c / 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b); };
      const backdrop = (el) => { const chain = []; for (let n = el; n; n = n.parentElement) chain.push(rgba(getComputedStyle(n).backgroundColor)); return chain.reduceRight((acc, c) => over(c, acc), [255, 255, 255, 1]); };
      const tr = [...document.querySelectorAll('.student-billing-table tbody tr')][1];
      return {
        dark: document.documentElement.getAttribute('data-theme') === 'dark', hovered: tr.matches(':hover'),
        cells: [...tr.querySelectorAll('td')].map((td) => {
          const bg = backdrop(td); const fg = over(rgba(getComputedStyle(td).color), bg);
          const [l1, l2] = [lum(fg), lum(bg)].sort((a, b) => b - a);
          return { text: td.textContent.trim().slice(0, 12), ratio: Math.round(((l1 + 0.05) / (l2 + 0.05)) * 100) / 100 };
        }),
      };
    },
    assert: (r) => {
      expect(r.dark, 'the page is in dark mode').toBe(true);
      expect(r.hovered, 'the second billing row is hovered').toBe(true);
      expect(r.cells.length).toBe(6);
      for (const c of r.cells) expect(c.ratio, `text 「${c.text}」 on the hovered dark row is at least 4.5:1 (got ${c.ratio})`).toBeGreaterThanOrEqual(4.5);
    },
  },
};

// 課程查找 slice 7a (issue 4989): the 編輯課程 dialog (shared Dialog). Opened from the row's 更多 menu with the protected-data panel showing.
// Asserts: the dialog sits inside the viewport at every width and 字級, nothing inside it sticks out sideways, focus is inside it,
// the 取消 / 儲存 buttons and the panel's action are at least 44px, and the footer stays on screen while the body scrolls.
const COURSE_MGMT_EDIT_DIALOG = {
  ...COURSE_MGMT,
  key: 'course-mgmt (edit dialog)',
  names: ['編輯課程'],
  allNames: false,
  rows: [],
  touch: ['[data-testid="course-edit-dialog"] > div:last-of-type button', '[data-testid="course-edit-dialog"] .editability-action-row__button', '[data-testid="course-edit-dialog"] .quick-add-session-link button'],
  mock: async (page) => {
    const data = [{ id: 100, data_source: 'laravel', branch_name: '大安校', room_name: 'A 教室', student_id: 9100, student_name: '歐陽子晴', teacher_id: 1, teacher_name: '王老師', subject: 'math', subject_name: '國中數學', first_class_date: '2026-09-01', status: 'active', ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8, sessions_used: 3, remaining_sessions: 5, payment_status: 'paid', class_type: 'one_on_one', rate_per_30min: 500, start_time: '16:00', days_of_week: [2], duration_hours: 2 }];
    const editability = { reasons: [{ code: 'paid', message: '已有付款紀錄，繳費相關欄位不能直接改', next_step: 'void_payment' }], locked_fields: ['sessions_purchased'] };
    await page.route('**/api/v1/**', (r) => { const p = new URL(r.request().url()).pathname; return json(r, p === '/api/v1/student-classes' ? { data, total: 1, current_page: 1, last_page: 1 } : p.endsWith('/editability') ? editability : { data: [] }); });
  },
  setup: async (page) => {
    await page.getByText('歐陽子晴', { exact: true }).first().waitFor({ state: 'attached' });
    await page.waitForLoadState('networkidle');
    const trigger = page.locator('.course-row .action-menu-trigger').first();
    await trigger.scrollIntoViewIfNeeded();
    await trigger.click();
    await page.getByRole('menuitem', { name: '編輯' }).first().click();
    const dialog = page.getByTestId('course-edit-dialog');
    await expect(dialog).toBeVisible();
    await expect(page.locator('[data-testid="course-editability-panel"]')).toBeVisible();
    await dialog.evaluate(async el => {
      await Promise.allSettled(el.getAnimations().map(animation => animation.finished));
    });
  },
  extra: {
    run: () => {
      const dialog = document.querySelector('[data-testid="course-edit-dialog"]');
      const box = dialog.getBoundingClientRect();
      const body = dialog.querySelector('.tw\\:overflow-y-auto');
      const footer = [...dialog.querySelectorAll('button')].find((b) => b.textContent.trim() === '儲存').getBoundingClientRect();
      const sticks = [...dialog.querySelectorAll('*')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1) && getComputedStyle(el).position !== 'absolute'; }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
      return {
        inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
        focusInside: dialog.contains(document.activeElement), sticks,
        bodyOverflowX: body.scrollWidth - body.clientWidth, footerOnScreen: footer.bottom <= window.innerHeight && footer.top >= box.top,
        modal: dialog.getAttribute('role') === 'dialog' && !!dialog.getAttribute('aria-labelledby'),
      };
    },
    assert: (r) => {
      expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
      expect(r.focusInside, 'focus is inside the dialog').toBe(true);
      expect(r.sticks, 'nothing inside the dialog sticks out sideways').toEqual([]);
      expect(r.bodyOverflowX, 'the dialog body does not scroll sideways').toBeLessThanOrEqual(1);
      expect(r.footerOnScreen, '取消 / 儲存 stay on screen').toBe(true);
      expect(r.modal, 'role=dialog with an accessible name').toBe(true);
    },
  },
};

// 課程查找 slice 7b (issue 4989): 更正未收款堂數, 轉成多科共用, the 預排日期 chip question, 暫停課程 and 刪除課程 (all shared Dialog).
// One entry each, same checks as the 編輯課程 dialog: inside the viewport at every width and 字級, nothing sticks out sideways, focus is inside,
// every button and field is at least 44px, the footer stays on screen, role=dialog with a name.
const COURSE_DIALOG_ROW = { id: 100, data_source: 'laravel', branch_name: '大安校', room_name: 'A 教室', student_id: 9100, student_name: '歐陽子晴', teacher_id: 1, teacher_name: '王老師', subject: 'math', subject_name: '國中數學', first_class_date: '2026-11-01', status: 'active', ScheduleMode: 'count', payment_type: 'session', sessions_purchased: 8, sessions_used: 0, remaining_sessions: 8, payment_status: 'unpaid', class_type: 'one_on_one', rate_per_30min: 500, start_time: '16:00', end_time: '18:00', days_of_week: [2], duration_hours: 2 };
const courseDialogCalls = { convert: [], deleted: 0, correction: [] };
async function mockCourseDialogs(page) {
  courseDialogCalls.convert = []; courseDialogCalls.deleted = 0; courseDialogCalls.correction = [];
  page.on('dialog', (d) => d.accept()); // the page still ends 轉成多科共用 with a native notice
  await page.route('**/api/v1/**', (r) => {
    const p = new URL(r.request().url()).pathname;
    const method = r.request().method();
    if (method === 'POST' && p.endsWith('/billing-correction')) {
      const body = r.request().postDataJSON();
      courseDialogCalls.correction.push(body);
      return json(r, body.preview
        ? { requires_confirmation: true, confirmation_token: 'a'.repeat(64), old_session_count: 8, new_session_count: 3, old_charge: 4000, new_charge: 1500, affected_scheduled_sessions: [{ session_id: 1, session_date: '2026-11-24', start_time: '16:00', end_time: '18:00' }] }
        : { new_session_count: 3, new_charge: 1500 });
    }
    if (method === 'POST' && p.endsWith('/convert-to-package')) { courseDialogCalls.convert.push(r.request().postDataJSON()); return json(r, { message: '已轉成多科共用方案', next_step: '' }); }
    if (method === 'POST' && p.endsWith('/session-dates')) return json(r, { 100: { materialized: [], projected: ['2026-11-24', '2026-12-01', '2026-12-08'].map((d) => ({ session_date: d, start_time: '16:00', end_time: '18:00', student_class_id: 100, kind: 'projected' })) } });
    if (method === 'DELETE' && p === '/api/v1/student-classes/100') { courseDialogCalls.deleted += 1; return json(r, { ok: true }); }
    if (p.endsWith('/package-conversion-preview')) return json(r, { can_convert: true, student_class: { remaining_sessions: 8 }, next_step: '確認後由受控流程轉換。', blocking_reasons: [] });
    if (p === '/api/v1/student-classes') return json(r, { data: [COURSE_DIALOG_ROW], total: 1, current_page: 1, last_page: 1 });
    if (p.endsWith('/editability')) return json(r, { reasons: [], locked_fields: [] });
    if (p.endsWith('/teachers')) return json(r, { data: [{ id: 1, username: '王老師', branch_id: 1, branch_ids: [1], status: 'active' }, { id: 2, username: '林老師', branch_id: 1, branch_ids: [1], status: 'active' }] });
    return json(r, { data: [] });
  });
}
const courseRowMenu = (page) => page.locator('.course-row .action-menu-trigger').first();
async function openCourseRowAction(page, name) {
  await courseRowMenu(page).scrollIntoViewIfNeeded();
  await courseRowMenu(page).click();
  await page.getByRole('menuitem', { name }).first().click();
}
const COURSE_DIALOGS = {
  billing: { key: 'billing dialog', testid: 'billing-correction-dialog', open: async (page) => { await openCourseRowAction(page, '合約／堂次調整'); await page.getByRole('button', { name: /未付款，更正堂數/ }).click(); }, ready: '更正後購買堂數' },
  package: { key: 'package dialog', testid: 'package-conversion-dialog', open: async (page) => { await openCourseRowAction(page, '轉多科方案預檢'); await page.getByRole('button', { name: '繼續轉成多科共用方案' }).click(); }, ready: '方案名稱' },
  chip: { key: 'chip dialog', testid: 'chip-action-dialog', open: async (page) => { await openCourseRowAction(page, '詳情'); const chip = page.locator('.date-chip--projected').first(); await chip.scrollIntoViewIfNeeded(); await chip.click(); }, ready: '這是未點名日期，尚未建立正式堂次', small: true },
  pause: { key: 'pause dialog', testid: 'pause-confirm-dialog', open: (page) => openCourseRowAction(page, '暫停課程'), ready: '暫停後的影響', small: true },
  del: { key: 'delete dialog', testid: 'delete-course-dialog', open: (page) => openCourseRowAction(page, '刪除課程'), ready: '刪除後無法復原，所有堂次紀錄將一併移除，未繳帳單會一併作廢。', small: true },
};
const courseDialogEntry = (d) => ({
  ...COURSE_MGMT,
  key: `course-mgmt (${d.key})`,
  names: ['歐陽子晴'],
  allNames: false,
  rows: [],
  touch: [`[data-testid="${d.testid}"] button`, `[data-testid="${d.testid}"] input:not([type="checkbox"])`, `[data-testid="${d.testid}"] select`, `[data-testid="${d.testid}"] textarea`, `[data-testid="${d.testid}"] label:has(input[type="checkbox"])`],
  mock: mockCourseDialogs,
  setup: async (page) => {
    await page.getByText('歐陽子晴', { exact: true }).first().waitFor({ state: 'attached' });
    await page.waitForLoadState('networkidle');
    await d.open(page);
    await expect(page.locator(`[data-testid="${d.testid}"]`)).toBeVisible();
    await expect(page.getByText(d.ready, { exact: true }).first()).toBeVisible();
    await page.waitForTimeout(400); // open animation
  },
  extra: {
    arg: d.testid,
    run: (testid) => {
      const dialog = document.querySelector(`[data-testid="${testid}"]`);
      const box = dialog.getBoundingClientRect();
      const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
      const sticks = [...dialog.querySelectorAll('*')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1) && getComputedStyle(el).position !== 'absolute'; }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
      const scroller = [...dialog.querySelectorAll('*')].find((el) => getComputedStyle(el).overflowY === 'auto');
      return {
        inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
        focusInside: dialog.contains(document.activeElement), sticks,
        bodyOverflowX: scroller ? scroller.scrollWidth - scroller.clientWidth : 0,
        footerOnScreen: buttons.length > 0 && buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
        modal: dialog.getAttribute('role') === 'dialog' && !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
      };
    },
    assert: (r) => {
      expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
      expect(r.focusInside, 'focus is inside the dialog').toBe(true);
      expect(r.sticks, 'nothing inside the dialog sticks out sideways').toEqual([]);
      expect(r.bodyOverflowX, 'the dialog body does not scroll sideways').toBeLessThanOrEqual(1);
      expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
      expect(r.modal, 'role=dialog with a name and a description').toBe(true);
    },
  },
});
const COURSE_MGMT_DIALOG_ENTRIES = Object.values(COURSE_DIALOGS).map(courseDialogEntry);

/** PAGES: { key, url, mock(page), names (exact texts that must stay on one line), rows (selector groups whose visible members must share a left edge), setup?(page) } */
const EXAM_SUBJECTS = ['國文', '英文', '數學', '社會', '自然'].map((name, i) => ({ id: 10 + i, name, max_score: 100 }));
const EXAM_ROUNDS = [
  { id: 1, title: '115-1 第二次段考', status: 'published', exam_date: '2026-11-27', entry_deadline: '2026-12-05', grade_ids: [7, 8, 9], subjects: EXAM_SUBJECTS },
  { id: 2, title: '115-1 第三次段考', status: 'draft', exam_date: null, entry_deadline: null, grade_ids: [7, 8, 9], subjects: EXAM_SUBJECTS },
  { id: 3, title: '115-1 第一次段考', status: 'closed', exam_date: '2026-10-14', entry_deadline: '2026-10-24', grade_ids: [7, 8, 9], subjects: EXAM_SUBJECTS },
];

const SCHOOL_PERIOD_SCHOOLS = [
  { key: '臺北市立建國高級中學', school_name: '臺北市立建國高級中學', student_count: 12, variants: ['臺北市立建國高級中學', '建國中學'] },
  { key: '新北市立板橋國民中學', school_name: '新北市立板橋國民中學', student_count: 3, variants: ['新北市立板橋國民中學'] },
];

const CURRICULUM_TEMPLATES = [
  { id: 1, title: '七年級上學期數學（康軒）', subject: 'Math', grade: 'J1', publisher: '康軒', status: 'active', units_count: 11 },
  { id: 2, title: '歐陽子安的自編英文講義暫存範本', subject: 'English', grade: 'J2', publisher: null, status: 'draft', units_count: 0 },
  { id: 3, title: '八年級下學期自然（南一）', subject: 'Science', grade: 'J2', publisher: '南一', status: 'archived', units_count: 8 },
];

const PAGES = [
  {
    // 假期加課: the long names stay on one line, every decision is a 44px target, and the page never scrolls sideways.
    key: 'season-plan',
    url: '/pilot-mount.html?page=season-plan',
    names: NAMES.slice(14),
    allNames: true,
    rows: ['[data-testid="season-row"] h3'],
    touch: ['[data-testid="season-row"] button', '[data-slot="filter-chip"]'],
    mock: (page) => page.route('**/api/v1/season-plan**', (r) => json(r, {
      enabled: true, season: { key: 'winter-2027', name: '寒假', starts_on: '2027-01-21', ends_on: '2027-02-10', closed_dates: [] }, counts: {},
      items: NAMES.slice(14).map((student_name, i) => ({
        student_id: 7000 + i, student_name, grade_label: '國三', course_id: 7100 + i, subject: SUBJECTS[i % SUBJECTS.length], teacher_name: '張老師', class_type_label: '一對三',
        reasons: [{ kind: 'stuck', text: '文字題看不出要假設哪個未知數，列式還要老師提示', on: '2026-12-19' }],
        slots: [{ date: '2027-01-22', start_time: '14:00', end_time: '16:00', shared: true, booked: false }], open_lessons: 4, book: 'open', book_via: 'manual-sessions', pulls: [], message: '您好，寒假想幫孩子加課：\n1/22（五）14:00–16:00', only_closure: false, decision: null, parent_answer: null,
      })),
    })),
    setup: (page) => page.locator('[data-testid="season-row"] button', { hasText: '核准' }).first().click(),
  },
  {
    key: 'line-setup-guide',
    url: '/pilot-mount.html?page=line-integration',
    names: ['Webhook 網址', '設定步驟', '家長綁定說明'],
    allNames: true,
    rows: ['[data-guide="line-setup-steps"] button[aria-controls]'],
    touch: ['[data-guide="line-webhook"] button', '[data-guide="line-setup-steps"] button', '[data-guide="line-parent-guide"] button'],
    mock: (page) => installLineIntegrationMock(page),
    setup: async (page) => {
      const webhook = page.getByRole('region', { name: 'Webhook 網址', exact: true });
      await expect(webhook.getByRole('button', { name: '複製 LINE 網址', exact: true })).toBeVisible();
      const steps = page.getByRole('region', { name: '設定步驟', exact: true });
      const webhookStep = steps.getByRole('button', { name: /填入 Webhook 網址/ });
      await webhookStep.click();
      await expect(webhookStep).toHaveAttribute('aria-expanded', 'true');
      await expect(steps.getByText('Use webhook', { exact: true })).toBeVisible();
    },
    extra: {
      run: () => Array.from(document.querySelectorAll('[data-guide="line-webhook"] code'), code => code.scrollWidth - code.clientWidth),
      assert: (overflow) => {
        expect(overflow).toHaveLength(2);
        for (const excess of overflow) expect(excess).toBeLessThanOrEqual(1);
      },
    },
  },
  {
    key: 'feedback-status-filters',
    url: '/bug-reports-pilot-mount.html?mode=normal',
    names: ['我的意見與建議'],
    rows: ['.bug-item'],
    touch: ['[data-guide="bugs-quick-filter"] button'],
    mock: installFeedbackReportListLayoutMock,
    setup: async page => {
      const size = await page.locator('html').getAttribute('data-text-size');
      const filters = page.getByRole('group', { name: '意見與建議狀態篩選' });
      await expect(filters.getByRole('button', { name: '處理中', exact: true }))
        .toHaveCSS('font-size', { standard: '15px', medium: '16px', large: '17px' }[size]);
    },
  },
  {
    key: 'director-trust-actions',
    url: '/pilot-mount.html?page=director&mode=dashboard',
    names: [TRUST_STUDENTS[0].student_name],
    rows: ['.director-trust-note article'],
    touch: ['.director-trust-note summary', '.director-trust-note button'],
    mock: page => installApiMocks(page, 'dashboard', 'director'),
    setup: async page => {
      const trust = page.getByRole('complementary', { name: '課表正確度' });
      await trust.locator('summary').first().click();
      const decision = TRUST_CENTER.decisions[0];
      const size = await page.locator('html').getAttribute('data-text-size');
      const body = { standard: '17px', medium: '18px', large: '19px' }[size];
      await expect(trust.getByText(decision.next_step, { exact: true })).toHaveCSS('font-size', body);
      await trust.getByText(decision.action_label, { exact: true }).click();
      expect(await trust.evaluate(element => element.scrollWidth - element.clientWidth)).toBeLessThanOrEqual(1);
    },
  },
  {
    key: 'parttime-payroll-header',
    url: '/parttime-payroll-pilot-mount.html?mode=layout',
    names: ['王老師', '歐陽子安'],
    allNames: true,
    rows: ['.teacher-row'],
    touch: ['[data-guide="payroll-header"] button', '[aria-label="薪資篩選"] input', '[data-guide="payroll-status"] button'],
    mock: installParttimePayrollMock,
    setup: async page => {
      const size = await page.locator('html').getAttribute('data-text-size');
      const body = { standard: '17px', medium: '18px', large: '19px' }[size];
      const caption = { standard: '15px', medium: '16px', large: '17px' }[size];
      await expect(page.getByLabel('月份')).toHaveCSS('font-size', body);
      await expect(page.getByRole('searchbox', { name: '搜尋老師' })).toHaveCSS('font-size', body);
      const summary = page.getByLabel('兼職薪資摘要');
      await expect(summary.getByText('應付薪資總額')).toHaveCSS('font-size', caption);
      await expect(summary.getByText('NT$ 27,500')).toBeVisible();
      expect(await summary.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
    },
  },
  {
    key: 'subject-units-contributions',
    url: '/subject-units-pilot-mount.html?mode=normal',
    names: ['王老師', '李老師'],
    allNames: true,
    rows: ['[data-guide="subject-units-contributions"] li'],
    touch: [
      '[data-guide="subject-units-contributions"] button',
      '[data-guide="subject-units-header"] :is(button, input, select)',
      '[data-guide="subject-units-table"] :is(input, select, summary)',
      '[data-guide="subject-units-formula"] button',
      '[data-guide="subject-units-scope"] button',
    ],
    mock: installSubjectUnitsMock,
    setup: async page => {
      const section = page.locator('[data-guide="subject-units-contributions"]');
      const header = page.locator('[data-guide="subject-units-header"]');
      const size = await page.locator('html').getAttribute('data-text-size');
      const body = { standard: '17px', medium: '18px', large: '19px' }[size];
      const caption = { standard: '15px', medium: '16px', large: '17px' }[size];
      await expect(header.getByLabel('起日')).toHaveCSS('font-size', body);
      const summary = page.locator('[data-guide="subject-units-summary"]');
      await expect(summary.getByText('完整區間核薪科目數', { exact: true })).toHaveCSS('font-size', caption);
      for (const figure of ['1.13', '7.50', '1.50', '3']) await expect(summary.getByText(figure, { exact: true })).toBeVisible();
      expect(await summary.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      const detail = page.locator('[data-guide="subject-units-table"]');
      await expect(detail.getByRole('searchbox')).toHaveCSS('font-size', body);
      expect(await detail.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
      if (page.viewportSize().width < 768) {
        await expect(section.getByRole('listitem')).toHaveCount(2);
        await expect(section.getByRole('table')).toHaveCount(0);
        const width = await section.getByRole('list').evaluate(list => list.scrollWidth - list.clientWidth);
        expect(width).toBeLessThanOrEqual(1);
      } else {
        await expect(section.getByRole('table')).toBeVisible();
      }
    },
  },
  {
    key: 'learning-teacher-schedule',
    url: '/pilot-mount.html?page=learning&role=teacher',
    names: [scheduleStudent],
    rows: [],
    touch: ['[data-guide="learning-teacher-schedule"] button'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'learning');
      await mockLearningSchedule(page);
    },
    setup: async page => {
      const schedule = page.locator('[data-guide="learning-teacher-schedule"]');
      const size = await page.locator('html').getAttribute('data-text-size');
      const caption = { standard: '15px', medium: '16px', large: '17px' }[size];
      await schedule.getByRole('button', { name: '今日', exact: true }).click();
      const today = schedule.getByRole('list', { name: '今日課程' });
      await expect(today.getByText(scheduleSubject, { exact: true }).first()).toHaveCSS('font-size', caption);
      expect(await today.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      await schedule.getByRole('button', { name: '本週', exact: true }).click();
      await expect(schedule.getByRole('heading', { level: 4 })).toHaveCount(7);
      const subject = schedule.getByText(scheduleSubject, { exact: true }).first();
      await expect(subject).toHaveCSS('font-size', caption);
      expect(await subject.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
      expect(await schedule.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    },
  },
  ...['director', 'teacher'].map(role => ({
    key: `learning-advanced-filters-${role}`,
    url: `/pilot-mount.html?page=learning&role=${role}`,
    names: ['搜尋學生', '起始日期', '結束日期', '科目'],
    allNames: true,
    rows: [],
    touch: ['[data-guide="learning-filters"] button', '[data-guide="learning-filters"] input', '[data-guide="learning-filters"] select'],
    mock: page => installApiMocks(page, 'normal', 'learning'),
    setup: async page => {
      const filters = page.locator('[data-guide="learning-filters"]');
      const toggle = filters.getByRole('button', { name: '篩選條件' });
      await toggle.click();
      const size = await page.locator('html').getAttribute('data-text-size');
      const body = { standard: '17px', medium: '18px', large: '19px' }[size];
      for (const label of ['搜尋學生', '科目', '起始日期', '結束日期']) {
        await expect(filters.getByLabel(label, { exact: true })).toHaveCSS('font-size', body);
      }
      const oversized = await filters.locator('input:visible, select:visible').evaluateAll(fields => fields.some(field => {
        const rect = field.getBoundingClientRect();
        return rect.left < 0 || rect.right > innerWidth + 1;
      }));
      expect(oversized).toBe(false);
    },
  })),
  {
    key: 'learning-record-export',
    url: '/pilot-mount.html?page=learning',
    names: ['匯出學習評量圖', '開始日期', '結束日期'],
    allNames: true,
    rows: [],
    touch: ['[role="dialog"] button', '[role="dialog"] input[type="date"]'],
    mock: page => installApiMocks(page, 'normal', 'learning'),
    setup: async page => {
      await page.getByRole('button', { name: '匯出評量圖' }).click();
      const dialog = page.getByRole('dialog', { name: '匯出學習評量圖' });
      const size = await page.locator('html').getAttribute('data-text-size');
      const body = { standard: '17px', medium: '18px', large: '19px' }[size];
      for (const name of ['開始日期', '結束日期']) {
        const field = dialog.getByLabel(name);
        await expect(field).toHaveCSS('font-size', body);
        await expect(field).toBeInViewport({ ratio: 1 });
      }
      for (const name of ['開始匯出', '關閉', '取消']) {
        await expect(dialog.getByRole('button', { name, exact: true })).toBeInViewport({ ratio: 1 });
      }
      expect(await dialog.evaluate(el => el.scrollWidth <= el.clientWidth + 1)).toBe(true);
    },
  },
  {
    // 學習評量 grouped list (director, desktop list view): each student is a SectionCard whose header is CollapsibleGroup. The name stays its
    // own 44px button before the toggle; the toggle exposes aria-expanded / aria-controls; subject sub-headers use StatusBadge. Phones get flat cards.
    key: 'learning-groups-director',
    url: '/pilot-mount.html?page=learning&role=director',
    names: ['歐陽子安', '林宥辰'],
    allNames: false,
    rows: [],
    touch: ['[data-guide="learning-header"] button', '.lr-group [data-slot="collapsible-group-toggle"]', '.lr-subject-show-all', '.lr-table-row [data-slot="button"]'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'learning');
      const record = (id, student_id, student_name, Subject, Status, SessionDate) => ({
        id, student_id, student_name, student_class_label: 'J2', Subject, teacher_name: '張雅婷', SessionDate, StartTime: '16:00', Status, Progress: Status === 'approved' ? '完成閱讀理解練習。' : '',
      });
      await page.route('**/api/v1/learning-records?**', route => route.fulfill({
        json: {
          data: [
            record(601, 11, '歐陽子安', '數學', 'pending', '2026-12-08'),
            record(602, 11, '歐陽子安', '英文', 'approved', '2026-12-05'),
            record(603, 11, '歐陽子安', '英文', 'changes_requested', '2026-12-02'),
            record(604, 12, '林宥辰', '自然', 'pending', '2026-12-07'),
          ],
          total: 4, current_page: 1, last_page: 1,
          status_counts: { pending: 2, changes_requested: 1, approved: 1, rejected: 0 },
        },
      }));
    },
    setup: async page => {
      if (page.viewportSize().width < 760) return; // phones always get flat cards
      await page.getByRole('button', { name: '列表', exact: true }).click();
      await page.locator('#lr-review-tab-all').click();
      const group = page.locator('.lr-group').filter({ hasText: '歐陽子安' });
      const toggle = group.locator('[data-slot="collapsible-group-toggle"]');
      const name = group.locator('.lr-group-student-btn');
      await expect(name).toHaveText('歐陽子安');
      const box = await name.boundingBox();
      expect(box.height).toBeGreaterThanOrEqual(44);
      if (await toggle.getAttribute('aria-expanded') === 'false') await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'true');
      await expect(group.locator('.lr-subject-header').first()).toBeVisible();
      await expect(group.locator('[data-slot="status-badge"]').first()).toBeVisible();
      // The records inside a subject are one shared Table: semantic parts, a name that never breaks, 44px row actions, one badge per status cell.
      const table = group.locator('[data-slot="table"]').first();
      await expect(table).toBeVisible();
      await expect(table.locator('thead th').first()).toBeAttached();
      await expect(group.locator('.lr-table-row .lr-student-name').first()).toHaveCSS('white-space', 'nowrap');
      for (const button of await group.locator('.lr-table-row [data-slot="button"]').all()) {
        expect((await button.boundingBox()).height).toBeGreaterThanOrEqual(44);
      }
      await expect(group.locator('.lr-table-row').first().locator('.status-tag[data-slot="status-badge"]')).toHaveCount(1);
      await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(group.locator('.lr-subject-header').first()).toBeHidden();
      await toggle.click();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
    },
  },
  ...['director', 'teacher'].map(role => ({
    key: `learning-review-queue-${role}`,
    url: `/pilot-mount.html?page=learning&role=${role}`,
    names: [role === 'director' ? '已退回' : '需修改'],
    rows: [],
    touch: ['.lr-review-tabs button', '[data-guide="learning-header"] button'],
    mock: page => installApiMocks(page, 'normal', 'learning'),
    setup: async page => {
      const queue = page.locator('.lr-review-tabs');
      const tabs = queue.getByRole('tab');
      await expect(tabs).toHaveCount(role === 'director' ? 5 : 4);
      const size = await page.locator('html').getAttribute('data-text-size');
      const caption = { standard: '15px', medium: '16px', large: '17px' }[size];
      const header = page.locator('[data-guide="learning-header"]');
      const heading = header.getByRole('heading', { level: 2 });
      await expect(heading).toHaveText(role === 'director' ? '學習評量表' : '評量待辦');
      await expect(heading).toHaveCSS('font-size', { standard: '28px', medium: '31px', large: '34px' }[size]);
      await expect(header.locator('[data-slot="page-context"]')).toHaveCSS('font-size', caption);
      const headerButtons = await header.getByRole('button').all();
      for (const button of headerButtons) {
        const box = await button.boundingBox();
        expect(box.width).toBeGreaterThanOrEqual(48);
        expect(box.height).toBeGreaterThanOrEqual(48);
        expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize().width + 1);
      }
      if (role === 'teacher') await expect(header.getByRole('button', { name: '從課表填寫' })).toBeInViewport({ ratio: 1 });
      for (const button of await queue.getByRole('button').all()) await expect(button).toHaveCSS('font-size', caption);
      await expect(tabs.first()).toHaveCSS('font-size', caption);
      const inaccessible = await queue.locator('button:visible').evaluateAll(items => items.filter(el => {
        const rect = el.getBoundingClientRect();
        return rect.left < 0 || rect.right > innerWidth + 1 || rect.width < 44 || rect.height < 44;
      }).map(el => el.textContent.trim()));
      expect(inaccessible, 'every queue control fits and can be tapped before scrolling sideways').toEqual([]);
      if (role === 'director') {
        await expect(queue.getByRole('note')).toHaveCSS('font-size', caption);
        const filled = queue.getByRole('button', { name: '已填', exact: true });
        await filled.click();
        await expect(filled).toHaveAttribute('aria-pressed', 'true');
        await queue.getByRole('button', { name: '批次操作' }).click();
        await expect(queue.getByRole('button', { name: '取消選取' })).toBeVisible();
      }
      await tabs.last().click();
      await expect(tabs.last()).toHaveAttribute('aria-selected', 'true');
      await expect(page.getByRole('tabpanel', { name: role === 'director' ? '全部' : /已核准/ })).toBeAttached();
      if (role === 'director') await expect(queue.getByRole('button', { name: '取消選取' })).toHaveCount(0);
    },
  })),
  {
    key: 'teacher-punch-history',
    url: '/pilot-mount.html?page=attendance',
    names: ['歐陽老師'],
    rows: [],
    touch: ['.att-secondary-summary > summary', '[data-guide="teacher-punch-history"] button', '[data-guide="teacher-punch-history"] input'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'attendance');
      await page.route('**/api/v1/teacher-attendance?**', route => route.fulfill({ json: { data: [
        { id: 91, teacher_id: 21, teacher_name: '歐陽老師', sign_in_dt: '2026-09-14 09:00:00', status: 'normal' },
      ], days: [] } }));
    },
    setup: async page => {
      await page.getByRole('tab', { name: '老師打卡' }).click();
      const summary = page.locator('[data-guide="teacher-punch-history"] summary');
      const size = await page.locator('html').getAttribute('data-text-size');
      const sizes = { standard: [17, 15], medium: [18, 16], large: [19, 17] };
      const [title, meta] = sizes[size];
      await expect(summary.getByText('查看完整打卡紀錄與匯出', { exact: true })).toHaveCSS('font-size', title + 'px');
      await expect(summary.getByText(/筆$/)).toHaveCSS('font-size', meta + 'px');
      await summary.focus();
      await summary.press('Enter');
      await expect(summary.locator('..')).toHaveAttribute('open', '');
    },
  },
  {
    key: 'attendance-pending-swipes',
    url: '/pilot-mount.html?page=attendance',
    names: ['AB****76'],
    rows: [],
    touch: ['[data-guide="attendance-pending-swipes"] button'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'attendance');
      await page.route(url => url.pathname === '/api/v1/pending-swipes', route => route.fulfill({ json: { data: [
        { id: 91, SwipeAt: '2026-09-14 09:00:00', RFID: 'ABCDEF76', Reason: 'unknown_rfid' },
      ] } }));
    },
  },
  {
    key: 'teacher-monthly-punch-report',
    url: '/pilot-mount.html?page=attendance',
    names: ['09/14（一）'],
    rows: [],
    touch: ['.tma-toolbar input[type=month]', '.tma-toolbar .tma-check', '.tma button'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'attendance');
      await page.route('**/api/v1/teacher-attendance/monthly?**', route => route.fulfill({ json: {
        month_close: null, teachers: [{
          teacher_id: 7, teacher_name: '歐陽老師',
          totals: { days_present: 1, minutes: 490, late_days: 1, missed_days: 0, anomaly_days: 0, corrected_days: 0 },
          days: [{ date: '2026-09-14', label: '09/14（一）', sign_in: '09:05', sign_out: '17:15', minutes: 490, status: 'late', late_minutes: 5 }],
        }],
      } }));
    },
    setup: async page => {
      await page.getByRole('tab', { name: '老師打卡' }).click();
      await page.locator('summary').filter({ hasText: '查看月出勤表' }).click();
    },
    extra: {
      run: () => {
        const table = document.querySelector('.tma-table');
        return { table: table.getBoundingClientRect().width, section: table.closest('section').getBoundingClientRect().width };
      },
      assert: bounds => expect(bounds.table).toBeLessThanOrEqual(bounds.section + 1),
    },
  },
  {
    key: 'teacher-daily-punch-summary',
    url: '/pilot-mount.html?page=attendance',
    names: ['歐陽美玲'],
    rows: [],
    touch: ['details:has([aria-label="行政出勤名單"]) summary'],
    mock: async page => {
      await installApiMocks(page, 'normal', 'attendance');
      await page.route('**/api/v1/teacher-attendance?**', route => route.fulfill({ json: {
        data: [], days: [
          { teacher_id: 21, teacher_name: 'AlexandraMontgomery'.repeat(4), sign_in: '09:00', status: 'admin' },
          { teacher_id: 22, teacher_name: '歐陽美玲', sign_in: '10:05', status: 'admin' },
        ],
      } }));
    },
    setup: async page => {
      await page.getByRole('tab', { name: '老師打卡' }).click();
      await page.locator('summary').filter({ hasText: '打卡摘要' }).click();
    },
    extra: {
      run: () => {
        const list = document.querySelector('[aria-label="行政出勤名單"]');
        return [...list.querySelectorAll('li span')].every(cell =>
          cell.scrollWidth <= cell.clientWidth + 1 && cell.getBoundingClientRect().right <= list.getBoundingClientRect().right + 1);
      },
      assert: fits => expect(fits, 'names and sign-in times fit inside the list').toBe(true),
    },
  },
  {
    key: 'attendance-workspace-header',
    url: '/pilot-mount.html?page=attendance',
    names: ['出缺勤管理'],
    rows: [],
    touch: ['[data-guide="attendance-header"] button', '[data-guide="attendance-makeup"] button', '#att-makeup-start', '#att-makeup-end', '[data-guide="attendance-manual"] summary'],
    mock: page => installApiMocks(page, 'normal', 'attendance'),
  },
  {
    key: 'calendar-toolbar',
    url: '/pilot-mount.html?page=calendar',
    names: ['測試老師'],
    rows: [],
    touch: [
      '[data-guide="calendar-toolbar"] button',
      '#calendar-jump-date',
      '.day-tabs-bar .day-tab',
      '.toolbar-room-select',
      '.toolbar-filters input[type="search"]',
    ],
    mock: async page => {
      await page.clock.setFixedTime(new Date('2026-12-14T10:00:00+08:00'));
      await installApiMocks(page, 'normal', 'calendar');
    },
    setup: async page => {
      await page.locator('.calendar-secondary-controls-summary').click();
      const strip = page.getByRole('group', { name: '選擇課表日期' });
      const days = strip.getByRole('button');
      await expect(days).toHaveCount(7);
      expect(await strip.evaluate(el => el.scrollWidth <= el.clientWidth + 1),
        'all seven dates must fit without scrolling the week strip').toBe(true);
      const rowPositions = await days.evaluateAll(buttons => buttons.map(button => button.offsetTop));
      expect(new Set(rowPositions).size, 'all seven dates stay on one layout row').toBe(1);
      const clippedDates = await days.evaluateAll(buttons => buttons.filter(button => {
        const text = button.querySelector('.day-tab-date').getBoundingClientRect();
        const box = button.getBoundingClientRect();
        return text.left < box.left - 1 || text.right > box.right + 1;
      }).map(button => button.textContent));
      expect(clippedDates).toEqual([]);
      await days.last().click();
      await expect(days.last()).toHaveAttribute('aria-pressed', 'true');
    },
  },
  {
    key: 'calendar-header',
    url: '/pilot-mount.html?page=calendar',
    names: ['歐陽子安', '林宥辰'],
    allNames: true,
    rows: ['.teacher-card-header .teacher-name'],
    touch: ['[data-slot="page-actions"] button'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await installApiMocks(page, 'normal', 'calendar');
      const data = ['歐陽子安', '林宥辰'].map((name, i) => ({
        id: 5101 + i, student_id: 2000 + i, student_name: ['張育豪', '李欣怡'][i],
        subject: 'Math', class_type: 'one_on_one', teacher_id: 3000 + i, teacher_name: name,
        day_of_week: 1, start_time: '10:00', end_time: '12:00', duration_hours: 2, status: 'active', stop: 0,
      }));
      await page.route('**/student-classes?*', route => json(route, { data, total: data.length }));
    },
    setup: page => page.getByRole('tab', { name: '老師清單' }).click(),
  },
  {
    // 班級行事曆 請假登記 dialog (FormDialog, issue 4989): a long student name stays readable, the dialog sits inside the viewport at every 字級,
    // focus ends inside it, 取消 and 確認請假 stay on screen and are 44px targets, and 確認請假 stays off until the impact is confirmed.
    key: 'calendar-leave-dialog',
    url: '/pilot-mount.html?page=calendar',
    names: ['測試學生超長姓名驗證行事曆卡片折行'],
    allNames: false,
    rows: [],
    touch: ['[role="dialog"] [data-slot="dialog-footer"] button'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await installApiMocks(page, 'long', 'calendar');
    },
    setup: async (page) => {
      await page.locator('.course-block').first().press('Enter');
      await page.getByRole('dialog', { name: '單堂檢視', exact: true }).getByRole('button', { name: /請假/ }).press('Enter');
      await expect(page.getByRole('dialog', { name: '請假登記' })).toBeVisible();
      await waitForDialogMotion(page);
      await expect(page.getByTestId('calendar-course-preview')).toHaveCount(0);
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-slot="dialog-content"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('[data-slot="dialog-footer"] button')];
        const submit = dialog.querySelector('button[type="submit"]');
        const sticks = [...dialog.querySelectorAll('*')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1) && getComputedStyle(el).position !== 'absolute'; }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          sticks,
          footerOnScreen: buttons.length === 2 && buttons.every((b) => { const r = b.getBoundingClientRect(); return r.bottom <= window.innerHeight && r.top >= box.top; }),
          submitOff: submit.disabled,
          named: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.sticks, 'nothing inside the dialog sticks out sideways').toEqual([]);
        expect(r.footerOnScreen, '取消 and 確認請假 stay on screen').toBe(true);
        expect(r.submitOff, '確認請假 stays off before the impact is confirmed').toBe(true);
        expect(r.named, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  {
    // 班級行事曆 調課 dialog (FormDialog, issue 4989): a long student name stays readable, the dialog sits inside the viewport at every 字級,
    // focus ends inside it, 取消 and 確認調課 stay on screen and are 44px targets, and a no-op is disabled.
    key: 'calendar-reschedule-dialog',
    url: '/pilot-mount.html?page=calendar',
    names: ['測試學生超長姓名驗證行事曆卡片折行'],
    allNames: false,
    rows: [],
    touch: ['[role="dialog"] [data-slot="dialog-footer"] button'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await installApiMocks(page, 'long', 'calendar');
    },
    setup: async (page) => {
      await page.locator('.course-block').first().press('Enter');
      await page.getByRole('dialog', { name: '單堂檢視', exact: true }).getByRole('button', { name: /調課/ }).press('Enter');
      const edit = page.getByRole('dialog', { name: '改這堂課', exact: true });
      await expect(edit).toBeVisible();
      await expect(edit.getByRole('button', { name: '選擇新時間或老師' })).toBeDisabled();
      await edit.getByLabel('新日期').fill('2026-09-23');
      await expect(edit.getByRole('button', { name: '確認調課' })).toBeEnabled();
      await waitForDialogMotion(page);
      await expect(page.getByTestId('calendar-course-preview')).toHaveCount(0);
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-slot="dialog-content"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('[data-slot="dialog-footer"] button')];
        const submit = dialog.querySelector('button[type="submit"]');
        const sticks = [...dialog.querySelectorAll('*')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1) && getComputedStyle(el).position !== 'absolute'; }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          sticks,
          footerOnScreen: buttons.length === 2 && buttons.every((b) => { const r = b.getBoundingClientRect(); return r.bottom <= window.innerHeight && r.top >= box.top; }),
          submitOn: !submit.disabled,
          named: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.sticks, 'nothing inside the dialog sticks out sideways').toEqual([]);
        expect(r.footerOnScreen, '取消 and 確認調課 stay on screen').toBe(true);
        expect(r.submitOn, '確認調課 stays on for a changed date').toBe(true);
        expect(r.named, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  {
    // 班級行事曆 列印課表 dialog (shared Dialog, issue 4989): the settings sit inside the viewport at every 字級, the dialog is named and described,
    // 取消 and 列印／另存 PDF are 44px targets, and nothing inside the dialog (apart from the paper preview, which scrolls on its own) sticks out sideways.
    key: 'calendar-print-dialog',
    url: '/pilot-mount.html?page=calendar',
    names: ['測試學生甲'],
    allNames: false,
    rows: [],
    touch: ['.calendar-print-actions button', '.calendar-print-toolbar button', '.calendar-print-toolbar input:not([type="checkbox"])', '.calendar-print-toolbar select'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-14T10:00:00+08:00'));
      await installApiMocks(page, 'normal', 'calendar');
      await page.addInitScript(() => localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'layout-guard-token', user: { role: 'director' } })));
      const sessions = ['2026-09-14', '2026-09-16', '2026-09-18'].map((date, i) => ({ id: 7100 + i, student_class_id: 5101, session_date: date, start_time: '10:00', end_time: '12:00', status: 'scheduled', teacher_id: 3000, student_name: '測試學生甲', branch_id: 1 }));
      await page.route('**/class-sessions/projection*', (r) => json(r, { api_kind: 'projection', completeness: 'full', data: sessions, by_class: { 5101: sessions } }));
    },
    setup: async (page) => {
      await page.getByRole('button', { name: '列印課表' }).click();
      const dialog = page.getByRole('dialog', { name: '列印課表' });
      await expect(dialog).toBeVisible();
      await waitForDialogMotion(page);
      await dialog.getByLabel('範圍').selectOption('month');
      await expect(dialog.getByRole('heading', { name: '月總覽' })).toBeVisible();
      const preview = dialog.getByRole('region', { name: '課表預覽' });
      await preview.focus();
      await expect(preview).toBeFocused();
      if (await preview.evaluate(el => el.scrollWidth > el.clientWidth)) {
        await preview.press('ArrowRight');
        await expect.poll(() => preview.evaluate(el => el.scrollLeft)).toBeGreaterThan(0);
      }
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-calendar-print-dialog]');
        const box = dialog.getBoundingClientRect();
        const sticks = [...dialog.querySelectorAll('.calendar-print-controls *, .calendar-print-toolbar *')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1); }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
        const actions = [...dialog.querySelectorAll('.calendar-print-actions button')].map((b) => b.getBoundingClientRect());
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          sticks,
          actionsOnScreen: actions.length === 2 && actions.every((r) => r.right <= window.innerWidth && r.left >= box.left - 1),
          named: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
          oneTitle: document.querySelectorAll('#calendar-print-title').length === 1,
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.sticks, 'no setting or action sticks out of the dialog').toEqual([]);
        expect(r.actionsOnScreen, '取消 and 列印 stay on screen').toBe(true);
        expect(r.named, 'the dialog has a name and a description').toBe(true);
        expect(r.oneTitle, 'one dialog title').toBe(true);
      },
    },
  },
  {
    // 段考成績 (issue 4989): header actions, the round list card (one row per round, status badge, row actions) and the score dialog.
    // Round titles are the "names": they stay on one line; the title column of every row starts at the same x.
    key: 'exam-grades',
    url: '/pilot-mount.html?page=exam-grades',
    names: EXAM_ROUNDS.map((r) => r.title),
    allNames: true,
    rows: ['.exam-round-card > div:first-child'],
    touch: ['[data-slot="page-actions"] button', '.exam-round-card__actions button'],
    mock: async (page) => {
      await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : { data: [] }));
    },
  },
  {
    // 段考成績 score dialog: the student name column stays on one line and in view; 儲存 is a 44px target; the page body never scrolls sideways.
    key: 'exam-grades-scores',
    url: '/pilot-mount.html?page=exam-grades',
    names: NAMES.slice(0, 8),
    allNames: true,
    rows: ['.exam-score-table tbody td:first-child'],
    touch: ['.exam-score-table tbody button[aria-label^="儲存"]'],
    mock: async (page) => {
      const students = NAMES.slice(0, 8).map((name, i) => ({ student_id: 4000 + i, student_name: name, filled_subject_count: i % 6, required_subject_count: 5, is_complete: i % 6 === 5, scores: [] }));
      await page.route('**/api/v1/**', (r) => {
        const path = new URL(r.request().url()).pathname;
        return json(r, path === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : path.endsWith('/students') ? { data: students } : { data: [] });
      });
    },
    setup: async (page) => {
      await page.locator('.exam-round-card__actions button', { hasText: '登分' }).first().click();
      await waitForDialogMotion(page);
      const expectedFont = await page.evaluate(() => {
        const probe = document.createElement('span');
        probe.style.fontSize = matchMedia('(width < 48rem)').matches ? 'var(--tpl-text-body)' : 'var(--ds-font-size-lg)';
        document.body.append(probe);
        const font = getComputedStyle(probe).fontSize;
        probe.remove();
        return font;
      });
      const firstCell = page.locator('.score-cell').first();
      await expect(firstCell.getByRole('spinbutton')).toHaveCSS('font-size', expectedFont);
      await expect(firstCell.getByRole('button', { name: '清除' })).toHaveCSS('font-size', expectedFont);
    },
  },
  {
    // 段考成績 form dialog (slice 2): the 開新段考 form on components/ui/dialog. Inside the viewport at 375 and 1536, focus in the
    // dialog, nothing sticks out sideways, the footer buttons stay on screen, every field is a 44px target.
    key: 'exam-grades-create-dialog',
    url: '/pilot-mount.html?page=exam-grades',
    names: ['標題', '適用年級'],
    allNames: false,
    rows: [],
    touch: ['[role="dialog"] input:not([type="checkbox"])', '[role="dialog"] .exam-grade-option'],
    mock: async (page) => {
      await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : { data: [] }));
    },
    setup: async (page) => {
      await page.getByRole('button', { name: '開新段考' }).click();
      await waitForDialogMotion(page);
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('[data-slot="dialog-footer"] button')].map((b) => b.getBoundingClientRect());
        const sticks = [...dialog.querySelectorAll('*')].filter((el) => { const r = el.getBoundingClientRect(); return r.width > 0 && (r.right > box.right + 1 || r.left < box.left - 1) && getComputedStyle(el).position !== 'absolute'; }).map((el) => `${el.tagName}.${String(el.className).slice(0, 40)}`);
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          focusInside: dialog.contains(document.activeElement),
          sticks,
          footerOnScreen: buttons.length === 2 && buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          named: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.focusInside, 'focus is inside the dialog').toBe(true);
        expect(r.sticks, 'nothing inside the dialog sticks out sideways').toEqual([]);
        expect(r.footerOnScreen, '取消 and 建立 stay on screen').toBe(true);
        expect(r.named, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  {
    // 段考成績 tab 各校段考日期 (slice 3a): one card per school, one row per exam slot with two date fields and 儲存 / 清除.
    // School names stay on one line; the slot labels start at the same x; date fields and row buttons are 44px targets.
    key: 'exam-grades-periods',
    url: '/pilot-mount.html?page=exam-grades',
    names: SCHOOL_PERIOD_SCHOOLS.map((x) => x.school_name),
    allNames: true,
    rows: ['.sep-row > span:first-child'],
    touch: ['.sep-row input[type="date"]', '.sep-row button'],
    mock: async (page) => {
      await page.route('**/api/v1/**', (r) => {
        const path = new URL(r.request().url()).pathname;
        if (path === '/api/v1/exam-periods/schools') return json(r, { data: SCHOOL_PERIOD_SCHOOLS });
        if (path === '/api/v1/exam-periods') return json(r, { data: [{ id: 31, school_key: SCHOOL_PERIOD_SCHOOLS[0].key, seq: 1, start_date: '2026-11-10', end_date: '2026-11-11' }] });
        return json(r, path === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : { data: [] });
      });
    },
    setup: async (page) => { await page.getByRole('tab', { name: '各校段考日期' }).click(); await expect(page.locator('.sep-card').first()).toBeVisible(); },
  },
  {
    // 段考成績 tab 教材範本庫 (slice 3b): one list card, one row per template (title, facts, one status badge, 編輯 / 封存).
    // The two short titles stay on one line (the long one is the wrap stress case); row buttons are 44px targets; the body never scrolls sideways.
    key: 'exam-grades-curriculum',
    url: '/pilot-mount.html?page=exam-grades',
    names: ['七年級上學期數學（康軒）', '八年級下學期自然（南一）'],
    allNames: true,
    rows: ['.ctp-card .ctp-title'],
    touch: ['.ctp-card button'],
    mock: async (page) => {
      await page.route('**/api/v1/**', (r) => {
        const path = new URL(r.request().url()).pathname;
        if (path === '/api/v1/curriculum-templates') return json(r, { data: CURRICULUM_TEMPLATES });
        return json(r, path === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : { data: [] });
      });
    },
    setup: async (page) => { await page.getByRole('tab', { name: '教材範本庫' }).click(); await expect(page.locator('.ctp-card').first()).toBeVisible(); },
  },
  {
    // 學生管理, slice 1 (issue 4989): header with four actions, the filter toolbar and the student list card. The header actions are the
    // phone risk (four buttons, 字級 大): none may stick out of the viewport, and the order is 匯入名單, 下載範例, 跨分校身份, then the primary.
    key: 'students',
    url: '/pilot-mount.html?page=students&mode=normal',
    names: NAMES,
    allNames: true,
    rows: ['[data-testid="student-row"] td:nth-child(3)'],
    touch: ['[data-slot="page-actions"] button', '[data-guide="students-filters"] button', '[data-slot="filter-chip"]', '[data-testid="student-course-disclosure"]', '[data-testid="student-row"] .am__trigger', '[data-testid="student-select"]', '[data-testid="student-select-all"]', '[data-testid="student-row-toggle"]'],
    mock: async (page) => {
      await installApiMocks(page, 'normal', 'students');
      const data = NAMES.map((name, i) => ({ id: 3000 + i, name, grade: ['J1', 'J2', 'J3', 'E5'][i % 4], school: ['測試國中', '測試國民中學附設高級中等學校'][i % 2], parent_name: '測試家長', rfid: i % 3 ? `TEST${2000 + i}` : null, status: 'active', notes: '', line_bound: false }));
      await page.route('**/api/v1/students?**', (r) => json(r, { data, total: data.length }));
    },
    extra: {
      run: () => [...document.querySelectorAll('[data-slot="page-actions"] button')].map((b) => { const r = b.getBoundingClientRect(); return { text: b.textContent.trim(), left: r.left, right: r.right, width: window.innerWidth }; }),
      assert: (buttons) => {
        expect(buttons.map((b) => b.text), 'header actions and their order').toEqual(['匯入名單', '下載範例', '跨分校身份', '新增學生']);
        for (const b of buttons) {
          expect(b.left, `${b.text} starts inside the viewport`).toBeGreaterThanOrEqual(0);
          expect(b.right, `${b.text} ends inside the viewport`).toBeLessThanOrEqual(b.width + 1);
        }
      },
    },
  },
  {
    // 學生管理, slice 11 (issue 4989): the opened course panel (overview strip, course picker, course cards with their date lists and the
    // 更多操作 menu). The first default fixture student has two active courses and one history course. Every card action is a 44px pill, the
    // card holds no horizontal overflow, and the card rows share one left edge.
    key: 'students-course-panel',
    url: '/pilot-mount.html?page=students&mode=normal',
    names: ['測試學生01'],
    allNames: false,
    rows: ['.student-course-card', '.student-course-card > header'],
    touch: ['.student-course-card__primary', '.student-course-card__actions > summary', '.student-course-card__actions-body button', '.student-course-detail__bulk-toggle', '[data-testid="course-picker-item"] button'],
    mock: async (page) => { await installApiMocks(page, 'normal', 'students'); },
    setup: async (page) => {
      const row = page.locator('[data-testid="student-row"]').first();
      await row.focus();
      await row.press('Enter');
      await expect(page.getByTestId('student-course-workspace')).toBeVisible({ timeout: 10_000 });
      for (const summary of await page.locator('.student-course-card__actions > summary').all()) await summary.click();
    },
    extra: {
      run: () => [...document.querySelectorAll('.student-course-card')].map((el) => ({ over: el.scrollWidth - el.clientWidth, right: el.getBoundingClientRect().right, width: window.innerWidth })),
      assert: (cards) => {
        expect(cards.length, 'the course cards are on screen').toBeGreaterThan(0);
        for (const c of cards) { expect(c.over, 'a course card scrolls sideways').toBeLessThanOrEqual(1); expect(c.right, 'a course card ends inside the viewport').toBeLessThanOrEqual(c.width + 1); }
      },
    },
  },
  {
    // issue 5269 step 2: the teacher's week view (a tab of the student profile). Day labels are the "names" (never wrap);
    // the plan lines and the day grid share the card's left edge; every control a finger meets is at least 44px.
    key: 'student-study-week',
    url: '/study-week-pilot-mount.html',
    names: [...DAY_LABELS, '歐陽子安 學習檔案'],
    allNames: false,
    rows: ['[data-testid="study-progress"], [data-testid="week-plans"], [data-testid="week-grid"]', '[data-testid="week-plans"] > div'],
    touch: ['[data-testid^="add-"]', '[data-testid="week-prev"]', '[data-testid="week-next"]', '[data-testid="week-today"]', '[data-testid="copy-week"]', '[data-testid^="done-"] ~ *, label:has([data-testid^="done-"])', 'button[data-testid^="title-"]'],
    mock: async (page) => { await page.clock.setFixedTime(TODAY); await mockStudyWeekApi(page, 'full'); },
    setup: async (page) => {
      await page.getByRole('tab', { name: '讀書計畫' }).click();
      await expect(page.getByTestId('task-8')).toBeVisible();
      // All six destinations must be visible without a horizontal swipe, even at the largest text size.
      const tabs = await page.evaluate(() => {
        const dialog = document.querySelector('[role="dialog"]').getBoundingClientRect();
        const list = document.querySelector('[data-testid="profile-tabs"]');
        const box = list.getBoundingClientRect();
        const buttons = [...list.querySelectorAll('[role="tab"]')];
        const rects = buttons.map((button) => button.getBoundingClientRect());
        return {
          listRight: box.right, dialogRight: dialog.right, firstLeft: rects[0].left - box.left,
          labels: buttons.map((button) => button.textContent.trim()),
          fits: rects.every((r) => r.left >= box.left && r.right <= box.right && r.top >= box.top && r.bottom <= box.bottom),
          clipped: buttons.some((button) => button.scrollWidth > button.clientWidth + 1),
          rows: new Set(rects.map((r) => Math.round(r.top))).size,
          tabH: Math.min(...rects.map((r) => r.height)),
          dialogOverflow: document.querySelector('[role="dialog"]').scrollWidth - document.querySelector('[role="dialog"]').clientWidth,
        };
      });
      expect(tabs.listRight, 'tab strip wider than the dialog').toBeLessThanOrEqual(tabs.dialogRight + 1);
      expect(tabs.dialogOverflow, 'the dialog scrolls sideways').toBeLessThanOrEqual(0);
      expect(tabs.labels).toEqual(['總覽', '學習計畫', '讀書計畫', '上課紀錄', '成績', '報告']);
      expect(tabs.fits, 'one or more profile tabs need a horizontal swipe').toBe(true);
      expect(tabs.clipped, 'a tab label overflows its target').toBe(false);
      expect(tabs.rows).toBe(page.viewportSize().width >= 640 ? 1 : 2);
      expect(tabs.firstLeft, 'tabs start at the left edge of the strip').toBeLessThanOrEqual(8);
      expect(tabs.tabH, 'tab targets are at least 44px').toBeGreaterThanOrEqual(44);
      // Progress strip (step 3): three figures with the numbers of the fixture, each value on one line, nothing clipped, the strip
      // inside the dialog; the decorative bar's fill is the same share of its track as the number says; desktop = one row, phone = plan on top, two below.
      await expect(page.getByTestId('week-plans')).toBeVisible();
      await expect(page.getByTestId('progress-plan')).toContainText('33%');
      const strip = await page.evaluate(() => {
        const q = (k) => document.querySelector(`[data-testid="progress-${k}"]`);
        const box = (el) => el.getBoundingClientRect();
        const read = (k) => {
          const el = q(k); const dd = el.querySelector('dd'); const bar = document.querySelector(`[data-testid="progress-${k}-bar"]`);
          return { text: dd.textContent.replace(/\s+/g, ''), oneLine: box(dd).height < parseFloat(getComputedStyle(dd).lineHeight) * 1.6, clipped: el.scrollWidth > el.clientWidth + 1,
            fill: bar ? Math.round(((box(bar.querySelector('[data-slot="progress-indicator"]')).right - box(bar).left) / box(bar).width) * 100) : null, painted: bar ? [getComputedStyle(bar.querySelector('[data-slot="progress-indicator"]')).backgroundColor, getComputedStyle(bar).backgroundColor].every((c) => c !== 'rgba(0, 0, 0, 0)') : null, top: Math.round(box(el).top), left: Math.round(box(el).left), width: Math.round(box(el).width) };
        };
        const strip = box(document.querySelector('[data-testid="study-progress"]'));
        return { plan: read('plan'), week: read('week'), attendance: read('attendance'), stripLeft: strip.left, stripRight: strip.right, dialogRight: box(document.querySelector('[role="dialog"]')).right, stripTop: strip.top, gridTop: box(document.querySelector('[data-testid="week-plans"]')).top };
      });
      expect(strip.plan.text, 'plan progress = the API percent_done').toBe('33%');
      expect(strip.week.text, 'week tasks = done / total of the shown week').toBe('2/8項');
      expect(strip.attendance.text, 'attendance = this month only (3 of 4)').toBe('75%');
      expect([strip.plan.fill, strip.week.fill, strip.attendance.fill], 'bar fill equals the number').toEqual([33, 25, 75]);
      for (const k of ['plan', 'week', 'attendance']) expect(strip[k].painted, `${k} bar and track have a colour (the component must be in the ui.css @source list)`).toBe(true);
      for (const k of ['plan', 'week', 'attendance']) { expect(strip[k].oneLine, `${k} value wraps`).toBe(true); expect(strip[k].clipped, `${k} figure is clipped`).toBe(false); }
      expect(strip.stripRight, 'the strip is wider than the dialog').toBeLessThanOrEqual(strip.dialogRight + 1);
      expect(strip.stripTop, 'the strip sits above the plan lines').toBeLessThan(strip.gridTop);
      const sameRow = new Set([strip.plan.top, strip.week.top, strip.attendance.top]).size === 1;
      expect(sameRow, 'three figures in one row on desktop, plan on its own row on a phone').toBe(page.viewportSize().width >= 1024);
      if (page.viewportSize().width < 768) {
        expect(strip.week.top, 'phone: the two small figures share a row').toBe(strip.attendance.top);
        expect(strip.plan.width, 'phone: plan figure spans the strip').toBeGreaterThan(strip.week.width + strip.attendance.width - 2);
      }
      // Phone: one vertical list of seven days; desktop: seven columns side by side.
      const columns = () => page.evaluate(() => new Set([...document.querySelectorAll('[data-testid^="day-"]')].map((d) => Math.round(d.getBoundingClientRect().top))).size === 1);
      await expect.poll(columns, { message: 'seven columns on a wide dialog, one stacked list on a phone' }).toBe(page.viewportSize().width >= 1280);
      // The first task of every column starts at the same height, so the 今天 mark must not push one column down.
      if (page.viewportSize().width >= 1280) {
        const starts = await page.evaluate(() => ['task-1', 'task-2', 'task-4', 'task-5', 'task-6', 'task-8'].map((id) => Math.round(document.querySelector(`[data-testid="${id}"]`).getBoundingClientRect().top)));
        expect(new Set(starts).size, `first tasks start at ${starts.join(', ')}`).toBe(1);
      }
    },
  },
  {
    // issue 5269 step 3: the 套用到同班其他學生 picker (opened from a task's edit dialog). Names never wrap, the
    // checkbox rows share a left edge, and every checkbox row and button is at least 44px.
    key: 'student-study-week-apply',
    url: '/study-week-pilot-mount.html',
    names: CLASSMATES.map((c) => c.name),
    allNames: true,
    rows: ['[data-testid="apply-dialog"] li label'],
    touch: ['[data-testid="apply-dialog"] li label', '[data-testid="apply-dialog"] label:has([data-testid="apply-all"])', '[data-testid="apply-go"]'],
    mock: async (page) => { await page.clock.setFixedTime(TODAY); await mockStudyWeekApi(page, 'full'); },
    setup: async (page) => {
      await page.getByRole('tab', { name: '讀書計畫' }).click();
      await expect(page.getByTestId('task-8')).toBeVisible();
      await page.getByTestId('title-8').click();
      await page.getByTestId('f-apply').click();
      await expect(page.getByTestId('mate-21')).toBeVisible();
      await page.getByTestId('mate-22').check();
      const box = await page.getByTestId('apply-dialog').boundingBox();
      expect(box.x + box.width, 'the picker is wider than the screen').toBeLessThanOrEqual(page.viewportSize().width + 1);
      expect(box.x, 'the picker starts off screen').toBeGreaterThanOrEqual(-1);
    },
  },
  ...[false, true].map((search) => ({
    key: search ? 'tuition-collect (search: students without a bill)' : 'tuition-collect (bill list, mixed selectable rows)',
    url: '/pilot-mount.html?page=tuition',
    names: search ? ['林小明', '林佳', '林宥辰'] : NAMES.filter((n) => n !== '林小明'),
    rows: ['.bl__row, .bl__plainrow'],
    mock: async (page) => {
      const kinds = ['pending_report', 'unpaid', 'partial', 'paid'];
      const rows = NAMES.map((n, i) => { const k = kinds[i % 4]; return { id: 100 + i, student_id: 9100 + i, student_name: n, subject: SUBJECTS[i % 6], schedule_mode: i % 2 ? 'date' : 'count', payment_status: k, charge: 4200, paid_amount: k === 'paid' || k === 'pending_report' ? 4200 : 0, outstanding: k === 'unpaid' ? 4200 : 0, payable_amount: 4200, payable_outstanding: k === 'unpaid' ? 4200 : 0, due_date: '2026-09-12', days_until_settlement: 2 - i, course_start_date: '2026-09-01', course_end_date: '2026-09-30', invoice_id: 500 + i, payable_status: 'invoiced', remaining_sessions: i % 5, sessions_purchased: 16, latest_payment_report_id: k === 'pending_report' ? 600 + i : null }; });
      await page.route('**/api/v1/alerts/tuition**', (r) => json(r, rows));
      await page.route('**/api/v1/accounting/**', (r) => json(r, { data: [], summary: {} }));
      await page.route('**/api/v1/students**', (r) => json(r, { data: [...rows.map((x) => ({ id: x.student_id, name: x.student_name, enable: 1 })), { id: 1, name: '林小明', enable: 1 }, { id: 2, name: '林佳', enable: 1 }] }));
      await page.route('**/api/v1/branches**', (r) => json(r, [{ id: 1, name: '內湖分校' }]));
      await page.route('**/api/v1/class-sessions**', (r) => json(r, { data: [] }));
    },
    setup: async (page) => {
      await expect(page.locator('[data-testid^="bill-row-"]').first()).toBeVisible();
      if (search) {
        await page.getByTestId('bill-search').fill('林');
        await expect(page.getByTestId('bill-student-1')).toBeVisible();
      }
    },
  })),
  {
    key: 'tuition-monthly-summary',
    url: '/pilot-mount.html?page=tuition',
    names: ['王小明'],
    rows: ['[data-testid^="roster-course-"]'],
    mock: async (page) => {
      await PAGES.find((p) => p.key === 'tuition-collect (bill list, mixed selectable rows)').mock(page);
      await page.route('**/api/v1/accounting/monthly-roster**', (r) => json(r, {
        data: [{ student_id: 701, student_name: '王小明', school: '範例國中', outstanding: 1500, courses: [{
          course_id: 701, subject: '數學', teacher_name: '張老師', class_type: 'one_on_one', schedule_mode: 'count', rate: 1500,
          lessons: [{ date: '2026-11-03', start: '10:00', kind: 'held', status: 'attended' }], held: 1,
          money: { status: 'partial', outstanding: 1500 }, paid_this_month: [], pending_reports: 0,
        }] }],
        // Synthetic wide figures stress display, not a financial reconciliation fixture.
        summary: { students: 27, tuition_total: 4567890, tuition_unpriced: 0, paid_this_month: 1234567, outstanding: 9876543, pending_reports: 17 },
      }));
    },
    setup: async (page) => {
      await page.addStyleTag({ content: '#app { max-width: calc(100vw - 20px); margin-inline: auto; } @media (min-width: 1024px) { #app { max-width: calc(100vw - 352px); } }' });
      await page.getByRole('tab', { name: '月對帳表', exact: true }).click();
      const student = page.getByTestId('monthly-roster').getByRole('button', { name: '王小明', exact: true });
      await expect(student).toBeVisible();
      const sizes = await student.evaluate((name) => {
        const size = (element) => parseFloat(getComputedStyle(element).fontSize);
        return { name: size(name), school: size(name.nextElementSibling), cell: size(name.parentElement) };
      });
      expect(sizes.name, '#585 student name follows the table body size').toBe(sizes.cell);
      expect(sizes.name, '#585 school is secondary to the student name').toBeGreaterThan(sizes.school);
      if (process.env.TEACHER_ELIGIBILITY_SHOT_DIR) await page.getByTestId('monthly-roster').locator('[data-slot="stat-strip"]').screenshot({
        path: `${process.env.TEACHER_ELIGIBILITY_SHOT_DIR}/monthly-${page.viewportSize().width}-${await page.locator('html').getAttribute('data-text-size')}.png`,
      });
    },
    extra: {
      run: () => [...document.querySelectorAll('[data-testid="monthly-roster"] [data-slot="stat-item"]')].map((item) => {
        const value = item.querySelector('dd'); const box = item.getBoundingClientRect();
        const range = document.createRange(); range.selectNodeContents(value);
        return { label: item.querySelector('dt').textContent.trim(), text: value.textContent.replace(/\s+/g, ' ').trim(),
          clipped: [...range.getClientRects()].some((r) => r.left < box.left - 1 || r.right > box.right + 1) };
      }),
      assert: (m) => {
        expect(m.map((v) => v.text)).toEqual(['27 人', 'NT$4,567,890', 'NT$1,234,567', 'NT$9,876,543', '17 筆']);
        expect(m.filter((v) => v.clipped), 'every currency digit fits its own summary cell').toEqual([]);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 退費 dialog (FormDialog). Money figures stay on one line, every control is 44px, the footer stays on screen.
    key: 'tuition-refund-dialog',
    url: '/refund-dialog-pilot-mount.html',
    names: ['建議退'],
    rows: [],
    touch: ['[data-testid="refund-dialog"] button', '[data-testid="refund-dialog"] input', '[data-testid="refund-dialog"] select', '[data-testid="refund-dialog"] textarea'],
    mock: async (page) => {
      await page.route('**/api/v1/student-classes/9/refund/preview', (r) => json(r, { paid: 12345678, used_lessons: 13, rate: 1250, refundable: 9876543 }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('refund-amount')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[data-testid="refund-dialog"]');
        const box = dialog.getBoundingClientRect();
        const facts = ['refund-paid', 'refund-suggested'].map((id) => { const dd = document.querySelector(`[data-testid="${id}"] dd`); return { id, text: dd.textContent.trim(), oneLine: dd.getBoundingClientRect().height < parseFloat(getComputedStyle(dd).lineHeight) * 1.6, clipped: dd.scrollWidth > dd.clientWidth + 1 }; });
        const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const close = dialog.querySelector('[data-slot="dialog-close"]');
        const closeBox = close.getBoundingClientRect();
        const closeEdgesReachable = [closeBox.left + 3, closeBox.right - 3].every(x =>
          [closeBox.top + 3, closeBox.bottom - 3].every(y => document.elementFromPoint(x, y) === close));
        const scroller = [...dialog.querySelectorAll('*')].find((el) => getComputedStyle(el).overflowY === 'auto');
        return {
          facts, inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          bodyOverflowX: scroller ? scroller.scrollWidth - scroller.clientWidth : 0, dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          closeEdgesReachable,
          focusInside: dialog.contains(document.activeElement),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.facts.map((f) => f.text), 'money figures come straight from the preview').toEqual(['NT$12,345,678', 'NT$9,876,543']);
        for (const f of r.facts) { expect(f.oneLine, `${f.id} wraps`).toBe(true); expect(f.clipped, `${f.id} is clipped`).toBe(false); }
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.bodyOverflowX, 'the dialog body does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.closeEdgesReachable, 'the expanded close target receives taps at its edges').toBe(true);
        expect(r.focusInside, 'focus is inside the dialog').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  ...[false, true].map((withDialog) => ({
    // 帳務中心 sub-panel: 合約卡 (ContractCard). The card reads on one column at 375, every row control is 44px; the 退回 dialog (FormDialog) fits the screen with its footer on screen.
    key: withDialog ? 'tuition-contract-card-reject-dialog' : 'tuition-contract-card',
    url: '/contract-card-pilot-mount.html',
    names: withDialog ? ['退回這筆繳費回報'] : ['確認入帳'],
    rows: [],
    touch: withDialog
      ? ['[data-testid="contract-reject-dialog"] button:not([data-slot="dialog-close"])', '[data-testid="contract-reject-dialog"] textarea']
      : ['[data-testid="contract-toggle"]', '[data-testid="contract-confirm"]'],
    mock: async (page) => {
      const sessions = ['2026-11-04', '2026-11-11', '2026-11-18', '2026-11-25', '2026-12-02', '2026-12-09'].map((date, i) => ({
        class_session_id: 100 + i, date, start_time: '18:30', status: i < 4 ? 'attended' : 'scheduled', payment: i < 4 ? 'paid' : 'unpaid',
      }));
      await page.route('**/api/v1/accounting/contracts/9/sessions', (r) => json(r, { schedule_mode: 'date', memo: '家長希望每週三固定上課，月底一次繳清兩個月', unscheduled_count: 0, sessions }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('contract-summary')).toBeVisible();
      if (withDialog) {
        await page.getByRole('button', { name: '國中數學 的更多操作' }).click();
        await page.locator('[data-action="reject"]').click();
        await expect(page.getByTestId('contract-reject-reason')).toBeVisible();
        await page.getByTestId('contract-reject-reason').fill('金額與家長回報的轉帳金額對不上，請家長重新確認後再回報');
        await page.waitForTimeout(400); // open animation
      }
    },
    extra: {
      run: () => {
        const root = document.querySelector('[data-testid="contract-card-9"]');
        const dialog = document.querySelector('[data-testid="contract-reject-dialog"]');
        const box = dialog?.getBoundingClientRect();
        const buttons = dialog ? [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect()) : [];
        return {
          withDialog: !!dialog,
          cardOverflowX: root.scrollWidth - root.clientWidth,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          pillShown: !!root.querySelector('[data-testid="contract-pill"]'),
          sessionRows: root.querySelectorAll('[data-testid="contract-session"]').length,
          inView: !dialog || (box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1),
          footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          labelled: !dialog || (!!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby')),
        };
      },
      assert: (r) => {
        expect(r.cardOverflowX, 'the card does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.pillShown, 'the state pill stays visible').toBe(true);
        expect(r.sessionRows, 'every lesson is listed').toBe(6);
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
      },
    },
  })),
  ...['center', 'right'].map((placement) => ({
    // 帳務中心 sub-panel: 登記收款 form (PaymentEntryModal), centred dialog and right sheet. Facts and money stay on one line, every control is 44px,
    // the footer stays on screen, the amount-mismatch notice and its check box sit inside the scrolling body.
    key: `tuition-payment-entry-${placement}`,
    url: `/payment-entry-pilot-mount.html?placement=${placement}`,
    names: ['司徒雅婷'],
    rows: [],
    touch: ['[data-testid="payment-entry"] button', '[data-testid="payment-entry"] input:not([type="radio"]):not([type="checkbox"])', '[data-testid="payment-entry"] textarea', '[data-testid="payment-entry"] label:has(input[type="radio"])', '[data-testid="payment-entry"] label:has(input[type="checkbox"])'],
    mock: async () => {},
    setup: async (page) => {
      await expect(page.getByLabel('繳費金額')).toBeVisible();
      await page.getByLabel('繳費金額').fill('9000000'); // differs from what is owed: the notice and its check box show
      await expect(page.getByTestId('pe-amount-mismatch')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const panel = document.querySelector('[data-testid="payment-entry"]');
        const box = panel.getBoundingClientRect();
        const footer = panel.querySelector('.pe-actions');
        const buttons = [...footer.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const facts = [...panel.querySelectorAll('.pe-info dd')].map((dd) => ({ text: dd.textContent.replace(/\s+/g, ' ').trim(), oneLine: dd.getBoundingClientRect().height < parseFloat(getComputedStyle(dd).lineHeight) * 1.6 + 2 }));
        const scroller = [...panel.querySelectorAll('*')].find((el) => getComputedStyle(el).overflowY === 'auto');
        const close = panel.querySelector('[data-slot="dialog-close"], [data-slot="sheet-content"] > button');
        const closeBox = close?.getBoundingClientRect();
        return {
          facts, inView: box.left >= -1 && box.right <= window.innerWidth + 1 && box.top >= -1 && box.bottom <= window.innerHeight + 1,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          scrollerOverflowX: scroller ? scroller.scrollWidth - scroller.clientWidth : 0,
          panelOverflowX: panel.scrollWidth - panel.clientWidth,
          footerOnScreen: buttons.length >= 2 && buttons.every((r) => r.bottom <= window.innerHeight + 1 && r.top >= box.top),
          closeTarget: closeBox ? Math.min(closeBox.width, closeBox.height) : 0,
          focusInside: panel.contains(document.activeElement),
          labelled: !!panel.getAttribute('aria-labelledby') && !!panel.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.facts.map((f) => f.text).join('|'), 'the owed figure comes straight from the row').toContain('NT$ 12,345,678');
        for (const f of r.facts.filter((fact) => fact.text.includes('NT$'))) expect(f.oneLine, `${f.text} wraps`).toBe(true); // a period may break between its facts, money never
        expect(r.inView, 'the form sits inside the viewport').toBe(true);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.scrollerOverflowX, 'the form body does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.panelOverflowX, 'the form does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.closeTarget, 'the close target is at least 44px').toBeGreaterThanOrEqual(43);
        expect(r.focusInside, 'focus is inside the form').toBe(true);
        expect(r.labelled, 'the form has a name and a description').toBe(true);
      },
    },
  })),
  {
    // 帳務中心 sub-panel: 登記收款 (PaymentAllocation). One amount box per contract on one column at 375, an 8-digit owed figure never wraps or clips, controls are 44px, the sticky footer stays on screen and shows the total.
    key: 'tuition-payment-allocation',
    url: '/payment-allocation-pilot-mount.html',
    names: ['國中數學', '高一英文閱讀', '國小作文'],
    allNames: true,
    rows: [],
    touch: ['[data-testid="alloc-back"]', '[data-testid="alloc-date"]', '[data-testid="alloc-total"]', '[data-testid="alloc-note"]', '[data-testid="alloc-submit"]', '[data-testid="alloc"] label:has(input[type="radio"])', '[data-testid="alloc"] [data-testid^="alloc-amount-"]'],
    mock: async () => {},
    setup: async (page) => {
      await expect(page.getByTestId('alloc-row-2')).toBeVisible();
      await page.getByTestId('alloc-amount-3').fill('99999999'); // above what is owed: the sentence shows under the row
      await expect(page.getByTestId('alloc-error-3')).toBeVisible();
    },
    extra: {
      run: () => {
        const root = document.querySelector('[data-testid="alloc"]');
        const footer = root.querySelector('footer');
        const fbox = footer.getBoundingClientRect();
        const owed = [...root.querySelectorAll('[data-testid^="alloc-row-"] > div:nth-child(2) > span:last-child')];
        const rowBoxes = [...root.querySelectorAll('[data-testid^="alloc-row-"]')].map((r) => r.getBoundingClientRect());
        return {
          footerInside: fbox.left >= 0 && fbox.right <= window.innerWidth,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          rows: rowBoxes.length,
          rowsInside: rowBoxes.every((b) => b.left >= 0 && b.right <= window.innerWidth),
          footerButtons: footer.querySelectorAll('button').length,
          footerOnScreen: fbox.bottom <= window.innerHeight + 1 || getComputedStyle(footer).position === 'sticky',
          sumShown: /NT\$\s*[\d,]+/.test(footer.querySelector('[data-testid="alloc-sum"]')?.textContent || ''),
          owedOneLine: owed.filter((el) => /NT\$/.test(el.textContent)).every((el) => el.getBoundingClientRect().height < parseFloat(getComputedStyle(el).lineHeight) * 1.6),
          errorShown: !!root.querySelector('[data-testid="alloc-error-3"]'),
        };
      },
      assert: (r) => {
        expect(r.footerInside, 'the footer stays inside the viewport').toBe(true);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.rows, 'every contract has its own row').toBe(3);
        expect(r.rowsInside, 'rows stay inside the viewport').toBe(true);
        expect(r.footerButtons, 'cancel and submit are both in the footer').toBe(2);
        expect(r.footerOnScreen, 'the footer is reachable').toBe(true);
        expect(r.sumShown, 'the footer shows the running total').toBe(true);
        expect(r.owedOneLine, 'owed money figures stay on one line').toBe(true);
        expect(r.errorShown, 'the over-amount sentence shows under its row').toBe(true);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 學生帳務 (AccountingLedgerModal), slice 1: the 開立這期帳單 question (FormDialog) over a real ledger, plus the ledger's own loading / error states.
    key: 'tuition-ledger-issue-dialog',
    url: '/ledger-issue-pilot-mount.html',
    names: ['你點開的這門課'],
    rows: [],
    touch: ['[data-testid="ledger-issue-submit"]', '[data-testid="ledger-sticky-pay-btn"]'],
    mock: async (page) => {
      const course = (id, subject) => ({ id, subject, schedule_mode: 'count', charge: 12345678, paid: false, stop: false, package_id: null });
      await page.route('**/api/v1/accounting/ledger*', (r) => json(r, {
        student: { id: 5, name: '歐陽子安', campus_id: 1 }, summary: {}, scope: { student_class_id: 11 }, anomalies: [],
        courses: [course(11, '國中數學'), course(12, '高一英文閱讀')],
        invoices: [{ id: 1, student_class_id: 12, status: 'unpaid', outstanding_amount: 12345678, total_amount: 12345678, due_date: '2026-10-01', payments: [] }],
        receipts: [],
      }));
      await page.route('**/api/v1/accounting/monthly-drafts*', (r) => json(r, { data: [{ student_class_id: 11, status: 'ready', subject: '國中數學', proposed_start_date: '2026-11-01', proposed_end_date: '2999-11-30', period_sessions: 4, amount: 12345678, due_date: '2026-11-05' }] }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('ledger-issue-text')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-slot="dialog-content"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const text = dialog.querySelector('[data-testid="ledger-issue-text"]');
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          footerOnScreen: buttons.length >= 2 && buttons.every((r) => r.bottom <= window.innerHeight + 1),
          money: text.textContent.includes('NT$ 12,345,678'),
          focusInside: dialog.contains(document.activeElement),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the question sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the question does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.money, 'the amount reads in full').toBe(true);
        expect(r.focusInside, 'focus is inside the dialog').toBe(true);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 學生帳務 (AccountingLedgerModal), slice 2: the ledger itself (header with step buttons, owed total, 要先處理 list, 合約 cards), nothing opened on top.
    key: 'tuition-ledger-overview',
    url: '/ledger-issue-pilot-mount.html?plain=1',
    names: ['歐陽子安的帳務'],
    rows: [],
    touch: ['[data-testid="ledger-step-prev"]', '[data-testid="ledger-step-next"]', '[data-testid="ledger-exception-report"]', '[data-testid="ledger-exceptions-more"]', '[role="dialog"] > div > button[aria-label="關閉學生帳務"]'],
    mock: async (page) => {
      const course = (id, subject) => ({ id, subject, schedule_mode: 'count', charge: 12345678, paid: false, stop: false, package_id: null });
      const anomaly = (code, message) => ({ code, invoice_id: 1, severity: 'warning', message, action: { type: 'manual_review' } });
      await page.route('**/api/v1/accounting/ledger*', (r) => json(r, {
        student: { id: 5, name: '歐陽子安', campus_id: 1 }, summary: {}, scope: { student_class_id: 11 },
        anomalies: [
          anomaly('paid_amount_mismatch', '這張帳單的已收金額和收款紀錄加總不一樣，請總部核對。'),
          anomaly('duplicate_effective_payments', '同一天收了兩筆相同金額，可能是重複登記。'),
          anomaly('payment_without_receipt', '有一筆收款沒有對應的收據。'),
        ],
        courses: [course(11, '國中理化與生物綜合複習衝刺班'), course(12, '高一英文閱讀')],
        invoices: [{ id: 1, student_class_id: 12, status: 'unpaid', outstanding_amount: 12345678, total_amount: 12345678, due_date: '2026-10-01', payments: [] }],
        receipts: [],
      }));
      await page.route('**/api/v1/accounting/monthly-drafts*', (r) => json(r, { data: [] }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('ledger-owed-now')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.getBoundingClientRect();
        const section = dialog.querySelector('[data-testid="ledger-exception-report"]')?.closest('li');
        const owed = dialog.querySelector('[data-testid="ledger-owed-now"]');
        const ps = [...dialog.querySelectorAll('button')].filter((b) => /還有 \d+ 項/.test(b.textContent));
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          money: owed.textContent.includes('12,345,678'),
          moreButton: ps.length,
          rowInsideList: !!section,
          oldChrome: !!dialog.querySelector('.ledger-header, .ledger-steps, .ledger-step:not(button), .ledger-close:not(button)'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the ledger sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the ledger does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.money, 'the owed total reads in full').toBe(true);
        expect(r.moreButton, 'three exceptions fold behind a 還有 N 項 button').toBe(1);
        expect(r.rowInsideList, 'exceptions render as hairline list rows').toBe(true);
        expect(r.oldChrome, 'the old header / close / step chrome is gone').toBe(false);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 學生帳務 (AccountingLedgerModal), slice 5: the shell is the shared right-hand Sheet (one dialog, one close control,
    // 720px max on desktop, full width on phone, the body scrolls inside it and the 登記收款 footer stays reachable).
    key: 'tuition-ledger-sheet-shell',
    url: '/ledger-issue-pilot-mount.html?plain=1',
    names: ['歐陽子安的帳務'],
    rows: [],
    touch: ['[data-testid="ledger-step-prev"]', '[data-testid="ledger-step-next"]', '[data-testid="ledger-sticky-pay-btn"]'],
    mock: async (page) => {
      const course = (id, subject) => ({ id, subject, schedule_mode: 'count', charge: 12345678, paid: false, stop: false, package_id: null });
      await page.route('**/api/v1/accounting/ledger*', (r) => json(r, {
        student: { id: 5, name: '歐陽子安', campus_id: 1 }, summary: {}, scope: { student_class_id: 11 }, anomalies: [],
        courses: [course(11, '國中理化與生物綜合複習衝刺班'), course(12, '高一英文閱讀'), course(13, '國二數學'), course(14, '國三自然')],
        invoices: [{ id: 1, student_class_id: 12, status: 'unpaid', outstanding_amount: 12345678, total_amount: 12345678, due_date: '2026-10-01', payments: [] }],
        receipts: [],
      }));
      await page.route('**/api/v1/accounting/monthly-drafts*', (r) => json(r, { data: [] }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('ledger-owed-now')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const dialogs = [...document.querySelectorAll('[role="dialog"]')];
        const dialog = dialogs[0];
        const box = dialog.getBoundingClientRect();
        const scroller = dialog.querySelector('.ledger-modal');
        const pay = dialog.querySelector('[data-testid="ledger-sticky-pay-btn"]')?.getBoundingClientRect();
        const close = dialog.querySelector('button[aria-label="關閉學生帳務"]')?.getBoundingClientRect();
        return {
          dialogCount: dialogs.length,
          right: Math.round(box.right),
          viewport: window.innerWidth,
          width: Math.round(box.width),
          bottomGap: Math.round(window.innerHeight - box.bottom),
          scrollerOverflowX: scroller.scrollWidth - scroller.clientWidth,
          scrollsInside: scroller.scrollHeight >= scroller.clientHeight,
          payInView: !!pay && pay.bottom <= window.innerHeight && pay.height >= 43.5,
          closeSize: close ? Math.round(Math.min(close.width, close.height)) : 0,
          builtInClose: [...dialog.querySelectorAll('button')].filter((b) => b.textContent.trim() === '關閉' && b.getBoundingClientRect().width > 0).length,
          oldShell: !!document.querySelector('.ledger-overlay'),
        };
      },
      assert: (r) => {
        expect(r.dialogCount, 'exactly one dialog is open').toBe(1);
        expect(r.right, 'the panel is flush with the right edge').toBe(r.viewport);
        expect(r.width, 'desktop caps at 720, phone is full width').toBeLessThanOrEqual(Math.min(720, r.viewport));
        if (r.viewport < 640) expect(r.width, 'phone: full width').toBe(r.viewport);
        expect(r.scrollerOverflowX, 'the body does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.scrollsInside, 'the content scrolls inside the panel').toBe(true);
        expect(r.payInView, 'the 登記收款 footer is visible without scrolling and 44px tall').toBe(true);
        expect(r.closeSize, 'the one close control is a 44px target').toBeGreaterThanOrEqual(43.5);
        expect(r.builtInClose, 'no second built-in close control').toBe(0);
        expect(r.oldShell, 'the old overlay shell is gone').toBe(false);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 學生帳務 (AccountingLedgerModal), slice 4: the 「為什麼？」 explanation is a plain inline disclosure (no floating ⓘ panel, no AtHelpDisclosure).
    key: 'tuition-ledger-why',
    url: '/ledger-issue-pilot-mount.html?plain=1',
    names: ['歐陽子安的帳務'],
    rows: [],
    touch: ['[data-testid="ledger-conclusion"] summary'],
    mock: async (page) => {
      await page.route('**/api/v1/accounting/ledger*', (r) => json(r, {
        student: { id: 5, name: '歐陽子安', campus_id: 1 }, summary: {}, scope: { student_class_id: 11 }, anomalies: [],
        courses: [{ id: 11, subject: '國中理化與生物綜合複習衝刺班', schedule_mode: 'count', charge: 12345678, paid: false, stop: false, package_id: null }],
        invoices: [{ id: 1, student_class_id: 11, status: 'unpaid', outstanding_amount: 12345678, total_amount: 12345678, due_date: '2026-10-01', payments: [] }],
        receipts: [],
      }));
      await page.route('**/api/v1/accounting/monthly-drafts*', (r) => json(r, { data: [] }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('ledger-owed-now')).toBeVisible();
      await page.waitForTimeout(400); // open animation
      await page.locator('[data-testid="ledger-conclusion"] summary').click();
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"]');
        const box = dialog.querySelector('[data-testid="ledger-conclusion"]');
        const summary = box.querySelector('summary');
        const note = box.querySelector('[data-testid="ledger-why-note"]');
        const label = dialog.querySelector('[data-testid="ledger-owed"] .ledger-owed__label');
        return {
          open: box.querySelector('details').open,
          summaryHeight: summary.getBoundingClientRect().height,
          noteVisible: !!note && note.getBoundingClientRect().height > 0,
          noteBelowSummary: !!note && note.getBoundingClientRect().top >= summary.getBoundingClientRect().bottom - 1,
          pushesTotal: label.getBoundingClientRect().top >= note.getBoundingClientRect().bottom - 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          oldHelp: !!dialog.querySelector('.at-help, [data-testid="at-help"]'),
        };
      },
      assert: (r) => {
        expect(r.open, 'the explanation opens in place').toBe(true);
        expect(r.summaryHeight, 'the toggle is a 44px target').toBeGreaterThanOrEqual(43.5);
        expect(r.noteVisible, 'the explanation is readable').toBe(true);
        expect(r.noteBelowSummary, 'it opens under the toggle, not floating over data').toBe(true);
        expect(r.pushesTotal, 'the owed total moves down instead of being covered').toBe(true);
        expect(r.dialogOverflowX, 'no sideways scroll').toBeLessThanOrEqual(1);
        expect(r.oldHelp, 'the old floating help is gone').toBe(false);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 學生帳務 (AccountingLedgerModal), slice 3: 帳單 (stacked rows with an opened 收款時間線), 已刪除課程的帳單備註 and 收款紀錄.
    key: 'tuition-ledger-invoices',
    url: '/ledger-issue-pilot-mount.html?plain=1',
    names: ['歐陽子安的帳務'],
    rows: ['tr[data-testid^="ledger-invoice-"]'],
    touch: ['[data-testid="ledger-invoice-toggle-1"]', '[data-testid="ledger-correct-1"]', '[data-testid="ledger-fold-receipts"]'],
    mock: async (page) => {
      const course = (id, subject) => ({ id, subject, schedule_mode: 'count', charge: 12345678, paid: true, stop: false, package_id: null });
      await page.route('**/api/v1/accounting/ledger*', (r) => json(r, {
        student: { id: 5, name: '歐陽子安', campus_id: 1 }, summary: {}, scope: { student_class_id: 11 }, anomalies: [],
        courses: [course(11, '國中數學')],
        invoices: [
          { id: 1, student_class_id: 11, status: 'partial', outstanding_amount: 12345678, total_amount: 23456789, calculated_applied_amount: 11111111, due_date: '2026-10-01', period_start: '2026-09-01', period_end: '2026-09-30',
            payments: [
              { id: 71, paid_at: '2026-09-05', method: 'transfer', amount: 11111111, applied_amount: 11111111, application_status: 'applied', report_id: 81, receipt_no: 'R-2026-0001' },
              { id: 72, paid_at: '2026-09-20', method: 'cash', amount: 2000, applied_amount: 0, unapplied_amount: 2000, application_status: 'overpayment_pending_review', note: '家長多給的一筆' },
            ] },
          { id: 2, student_class_id: 11, status: 'paid', outstanding_amount: 0, total_amount: 4000, calculated_applied_amount: 4000, due_date: '2026-08-01', billing_period: '2026-07', payments: [] },
        ],
        receipts: [{ report_id: 81, amount: 11111111, payment_date: '2026-09-05', payment_method: 'transfer', status: 'confirmed', student_class_id: 11, account_last5: '12345', note: '一筆很長很長很長很長很長很長很長很長很長很長很長很長很長很長很長很長的備註' }],
        voided_invoice_notes: [{ invoice_id: 9, invoice_no: 'INV-9', course_ref: '已刪除課程', label: '', notes: [{ id: 1, author_name: '王主任', created_at: '2026-09-01', body: '帳單已作廢前留下的備註' }] }],
      }));
      await page.route('**/api/v1/accounting/monthly-drafts*', (r) => json(r, { data: [] }));
    },
    setup: async (page) => {
      await expect(page.getByTestId('ledger-invoice-1')).toBeVisible();
      const toggle = page.getByTestId('ledger-invoice-toggle-1');
      if ((await toggle.getAttribute('aria-expanded')) !== 'true') await toggle.click(); // a bill that needs attention opens by itself
      await page.getByTestId('ledger-fold-receipts').click();
      await expect(page.getByTestId('ledger-invoice-payments-1')).toBeVisible();
      await page.waitForTimeout(400); // open animation
      if (process.env.LEDGER_INVOICES_SHOT_DIR) await page.screenshot({ path: `${process.env.LEDGER_INVOICES_SHOT_DIR}/ledger-invoices-${page.viewportSize().width}.png`, fullPage: false });
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"]');
        const row = dialog.querySelector('[data-testid="ledger-invoice-1"]');
        const cells = [...row.querySelectorAll('td[data-label]')].map((td) => ({ label: td.getAttribute('data-label'), top: Math.round(td.getBoundingClientRect().top), wraps: td.scrollWidth > td.clientWidth + 1 }));
        const nums = [...row.querySelectorAll('td[data-label]')].filter((td) => ['應收', '已收', '未繳'].includes(td.getAttribute('data-label')));
        return {
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          bodyOverflowX: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          labels: cells.map((c) => c.label),
          numbersFit: nums.every((td) => td.scrollWidth <= td.clientWidth + 1),
          moneyRead: row.textContent.includes('23,456,789') && row.textContent.includes('12,345,678'),
          timelineRows: dialog.querySelectorAll('.ledger-timeline__list > li').length,
          badges: dialog.querySelectorAll('[data-slot="status-badge"]').length,
          oldChrome: !!dialog.querySelector('.ledger-chip, .ledger-expand, .ledger-action:not(button), .ledger-timeline__item'),
          toggleBox: (() => { const b = dialog.querySelector('[data-testid="ledger-invoice-toggle-1"]').getBoundingClientRect(); return [b.width, b.height]; })(),
        };
      },
      assert: (r) => {
        expect(r.dialogOverflowX, 'the ledger does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.bodyOverflowX, 'the page does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.labels, 'the facts keep their order').toEqual(['應繳日', '應收', '已收', '未繳', '狀態']);
        expect(r.numbersFit, 'long amounts fit their cell').toBe(true);
        expect(r.moneyRead, 'the amounts read in full').toBe(true);
        expect(r.timelineRows, 'both payments are listed').toBe(2);
        expect(r.badges, 'statuses are badges').toBeGreaterThanOrEqual(4);
        expect(r.oldChrome, 'the old chips, glyph toggle and timeline cards are gone').toBe(false);
        expect(r.toggleBox[0], 'toggle is at least 44px wide').toBeGreaterThanOrEqual(43);
        expect(r.toggleBox[1], 'toggle is at least 44px tall').toBeGreaterThanOrEqual(43);
      },
    },
  },
  {
    // 課程查找 sub-window: 提前結束／調整合約總堂數 (FormDialog). Preview figures, warning and server error sit inside the dialog; every control is 44px, the footer stays on screen.
    key: 'course-contract-amendment-dialog',
    url: '/contract-amendment-pilot-mount.html',
    names: ['提前結束／調整合約總堂數'],
    rows: [],
    touch: ['[role="dialog"] button:not([data-slot="dialog-close"])', '[role="dialog"] textarea', '[role="dialog"] input'],
    mock: async () => {},
    setup: async (page) => {
      await expect(page.getByRole('dialog')).toBeVisible();
      await waitForDialogMotion(page);
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-slot="dialog-content"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('footer button, [data-slot="dialog-footer"] button')].map((b) => b.getBoundingClientRect());
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.length >= 2 && buttons.every((r) => r.bottom <= window.innerHeight + 1 && r.top >= box.top),
          money: dialog.textContent.includes('NT$88,000') && dialog.textContent.includes('NT$'),
          errorShown: !!dialog.querySelector('[data-testid="amendment-error"]'),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.money, 'the contract amounts read in full').toBe(true);
        expect(r.errorShown, 'the server sentence stays inside the dialog').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  {
    // 課程查找 sub-window: 撤銷調整 (FormDialog). Preview figures, warning and server error sit inside the dialog; every control is 44px, the footer stays on screen.
    key: 'course-contract-revert-dialog',
    url: '/contract-amendment-pilot-mount.html?dialog=revert',
    names: ['撤銷調整'],
    rows: [],
    touch: ['[role="dialog"] button:not([data-slot="dialog-close"])', '[role="dialog"] textarea', '[role="dialog"] input'],
    mock: async () => {},
    setup: async (page) => {
      await expect(page.getByRole('dialog')).toBeVisible();
      await waitForDialogMotion(page);
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[role="dialog"][data-slot="dialog-content"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('footer button, [data-slot="dialog-footer"] button')].map((b) => b.getBoundingClientRect());
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.length >= 2 && buttons.every((r) => r.bottom <= window.innerHeight + 1 && r.top >= box.top),
          money: dialog.textContent.includes('NT$88,000') && dialog.textContent.includes('NT$'),
          errorShown: !!dialog.querySelector('[data-testid="revert-error"]'),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.money, 'the contract amounts read in full').toBe(true);
        expect(r.errorShown, 'the server sentence stays inside the dialog').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 改成未繳 dialog (FormDialog) opened from the 需核對 card's two actions. Every control is 44px, the footer stays on screen.
    key: 'tuition-legacy-flag-dialog',
    url: '/legacy-flag-pilot-mount.html',
    names: ['改成未繳'],
    rows: [],
    touch: ['[data-testid="legacy-backfill-open"]', '[data-testid="legacy-clear-dialog"] button:not([data-slot="dialog-close"])', '[data-testid="legacy-clear-dialog"] textarea'],
    mock: async (page) => {
      await page.route('**/api/v1/payment-reports/legacy-flag-clear', (r) => r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ message: '這門課已有收款紀錄，不是只有舊標記；請重新整理後在學生帳務核對。沒有變更任何資料。', code: 'legacy_flag_has_payment' }) }));
    },
    setup: async (page) => {
      await page.getByTestId('legacy-clear-open').click();
      await expect(page.getByTestId('legacy-clear-reason')).toBeVisible();
      await page.getByTestId('legacy-clear-reason').fill('家長說這門課還沒繳，舊標記是系統搬資料時帶過來的');
      await page.getByTestId('legacy-clear-submit').click(); // the mocked refusal shows inside the dialog
      await expect(page.getByTestId('legacy-error')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      run: () => {
        const dialog = document.querySelector('[data-testid="legacy-clear-dialog"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const scroller = [...dialog.querySelectorAll('*')].find((el) => getComputedStyle(el).overflowY === 'auto');
        return {
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          bodyOverflowX: scroller ? scroller.scrollWidth - scroller.clientWidth : 0, dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          sharedNote: !!dialog.querySelector('[data-testid="legacy-shared-note"]'),
          errorShown: !!dialog.querySelector('[data-testid="legacy-error"]'),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.bodyOverflowX, 'the dialog body does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.sharedNote, 'a shared package says every member is cleared').toBe(true);
        expect(r.errorShown, 'the failure sentence stays inside the dialog').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
      },
    },
  },
  ...['loaded', 'failed'].map((state) => ({
    // 帳務中心 sub-window: 繳費單預覽 (shared Dialog). The paper keeps its fixed width and scrolls inside the preview; the dialog never scrolls sideways,
    // every button is 44px and the footer stays on screen. `failed` shows the refusal inside the dialog with 再試一次.
    key: `tuition-payment-slip-dialog-${state}`,
    url: '/payment-slip-pilot-mount.html',
    names: state === 'loaded' ? ['司徒雅婷'] : ['繳費單預覽'],
    rows: [],
    touch: ['[data-testid="slip-modal-panel"] button'],
    mock: async (page) => {
      await page.route('**/api/v1/alerts/tuition-slip/9', (r) => (state === 'failed'
        ? r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ message: '金額待確認，請先確認應收金額' }) })
        : r.fulfill({ json: {
          student_class_id: 9, student_name: '司徒雅婷', subject: '國中數學進階衝刺班', schedule_mode: 'count',
          sessions_purchased: 8, remaining_sessions: 4, estimated_amount: 12345,
          deduction_basis: 'fixed_session', scheduling_policy: 'auto_recurrence', package_id: null,
          sessions: Array.from({ length: 8 }, (_, i) => ({ class_session_id: i + 1, date: `2026-11-${String(i + 2).padStart(2, '0')}`,
            status: i < 4 ? 'attended' : 'scheduled', start_time: '18:00', end_time: '20:00' })),
        } })));
    },
    setup: async (page) => {
      await page.getByRole('button', { name: '預覽繳費通知' }).click();
      await expect(state === 'loaded' ? page.locator('article.slip') : page.locator('.slip-error')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      arg: state,
      run: (kind) => {
        const dialog = document.querySelector('[data-testid="slip-modal-panel"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const preview = dialog.querySelector('.slip-preview-wrap');
        return {
          kind,
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          actions: dialog.querySelectorAll('.slip-actions button').length,
          previewScrolls: preview ? preview.scrollWidth > preview.clientWidth : null,
          // The image is captured at the paper's own height: content taller than the paper is cut off the PNG.
          paperCut: preview ? preview.querySelector('.slip').scrollHeight - preview.querySelector('.slip').clientHeight : 0,
          retry: [...dialog.querySelectorAll('button')].some((b) => b.textContent.trim() === '再試一次'),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
        expect(r.paperCut, 'the exported paper keeps every lesson row').toBeLessThanOrEqual(1);
        if (r.kind === 'loaded') expect(r.actions, 'send, download and both copy buttons are shown').toBe(4);
        else {
          expect(r.retry, 'a refusal offers 再試一次 inside the dialog').toBe(true);
          expect(r.actions, 'no share actions without a slip').toBe(0);
        }
      },
    },
  })),
  ...['loaded', 'failed'].map((state) => ({
    // 帳務中心 sub-window: 電子收據 (shared Dialog). The paper keeps its fixed width and scrolls inside the preview; the dialog never scrolls sideways,
    // every button is 44px and the footer stays on screen. `failed` shows the refusal inside the dialog with 再試一次 and no share actions.
    key: `tuition-receipt-dialog-${state}`,
    url: '/receipt-pilot-mount.html',
    names: state === 'loaded' ? ['司徒雅婷'] : ['電子收據'],
    rows: [],
    touch: ['[data-testid="receipt-modal-panel"] button'],
    mock: async (page) => {
      await page.route('**/api/v1/payment-reports/31/receipt', (r) => (state === 'failed'
        ? r.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ message: '尚未核帳確認，無法產生收據' }) })
        : r.fulfill({ json: {
          receipt_no: 'R-000231', student_name: '司徒雅婷', campus_name: '大安分校', subject: '國中數學進階衝刺班',
          session_count: 12, period_start: '2026/09/01', period_end: '2026/12/31', amount: 24680,
          payment_date: '2026/11/03', payment_method: 'cash', confirmed_at: '2026/11/03', confirmed_by: '合成主任',
          schedule_mode: 'count', is_backfilled: true, billing_mode_changed: true,
          session_dates: Array.from({ length: 12 }, (_, i) => ({ date: `2026/09/${String(i + 2).padStart(2, '0')}`, expected: i >= 6 })),
          attended_dates: [], course_lifecycle_label: '進行中', first_session_display: '2026/09/02', first_session_note: '首堂已上',
        } })));
    },
    setup: async (page) => {
      await page.getByRole('button', { name: '開啟電子收據' }).click();
      await expect(state === 'loaded' ? page.locator('article.slip') : page.locator('.receipt-error')).toBeVisible();
      await page.waitForTimeout(400); // open animation
    },
    extra: {
      arg: state,
      run: (kind) => {
        const dialog = document.querySelector('[data-testid="receipt-modal-panel"]');
        const box = dialog.getBoundingClientRect();
        const buttons = [...dialog.querySelectorAll('button')].map((b) => b.getBoundingClientRect());
        const preview = dialog.querySelector('.receipt-preview-wrap');
        return {
          kind,
          inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1,
          dialogOverflowX: dialog.scrollWidth - dialog.clientWidth,
          footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight && r.top >= box.top),
          actions: dialog.querySelectorAll('.receipt-actions button').length,
          previewScrolls: preview ? preview.scrollWidth > preview.clientWidth : null,
          // The image is captured at the paper's own height: content taller than the paper is cut off the PNG.
          paperCut: preview ? preview.querySelector('.slip').scrollHeight - preview.querySelector('.slip').clientHeight : 0,
          notices: dialog.querySelectorAll('.receipt-backfill-notice').length,
          retry: [...dialog.querySelectorAll('button')].some((b) => b.textContent.trim() === '再試一次'),
          labelled: !!dialog.getAttribute('aria-labelledby') && !!dialog.getAttribute('aria-describedby'),
        };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.labelled, 'the dialog has a name and a description').toBe(true);
        expect(r.paperCut, 'the exported paper keeps every lesson row').toBeLessThanOrEqual(1);
        if (r.kind === 'loaded') {
          expect(r.actions, 'later, print, download and both copy buttons are shown').toBe(5);
          expect(r.notices, 'the backfill and billing-mode notices are both shown').toBe(2);
        } else {
          expect(r.retry, 'a refusal offers 再試一次 inside the dialog').toBe(true);
          expect(r.actions, 'no share actions without a receipt').toBe(0);
        }
      },
    },
  })),
  ...[false, true].map((withDialog) => ({
    // 帳務中心 sub-panel: 代收代付. Names stay on one line, money columns never wrap, rows and dialog controls are 44px, the dialog fits the screen.
    key: withDialog ? 'tuition-fee-ledger-dialog' : 'tuition-fee-ledger',
    url: '/pilot-mount.html?page=tuition',
    names: withDialog ? ['歐陽子安'] : FEE_LEDGER_NAMES,
    allNames: !withDialog,
    rows: withDialog ? [] : ['[data-testid="fee-charges"] tbody tr td:first-child'],
    touch: withDialog
      ? ['[data-testid="fee-dialog"] button:not([data-slot="dialog-close"]):not([data-slot="checkbox"])', '[data-testid="fee-dialog"] input:not([type="hidden"])', '[data-testid="fee-dialog"] select', '[data-testid="fee-dialog"] label:has([data-slot="checkbox"])']
      : ['[data-testid="fee-ledger"] tbody button', '[data-testid="fee-add-charge"]', '[data-testid="fee-add-payout"]', 'label:has([data-testid="fee-unpaid-only"])'],
    mock: async (page) => {
      await PAGES.find((p) => p.key === 'tuition-monthly-summary').mock(page);
      const charge = (id, name, status) => ({ id, student_name: name, category: 'books', category_label: '書籍費', title: '國中數學第三冊講義與習作', amount: 1234567, charged_on: '2026-11-03', status, ...(status === 'paid' ? { paid_on: '2026-11-04', paid_method: 'transfer' } : {}) });
      await page.route('**/api/v1/fee-ledger**', (r) => json(r, {
        charges: [charge(1, FEE_LEDGER_NAMES[0], 'unpaid'), charge(2, FEE_LEDGER_NAMES[1], 'paid'), charge(3, FEE_LEDGER_NAMES[2], 'voided'), charge(4, FEE_LEDGER_NAMES[3], 'unpaid')],
        payouts: [{ id: 5, category_label: '書籍費', title: '書商十一月書款（含運費）', amount: 9876543, paid_on: '2026-11-05', status: 'active' }],
        summary: { rows: [{ category: 'books', label: '書籍費', charged: 4938268, collected: 1234567, outstanding: 3703701, paid_out: 9876543, balance: -8641976 }], total: { charged: 4938268, collected: 1234567, outstanding: 3703701, paid_out: 9876543, balance: -8641976 } },
        categories: { books: '書籍費', materials: '教材費', sundry: '雜費', other: '其他' },
        methods: { cash: '現金', transfer: '匯款' },
      }));
    },
    setup: async (page) => {
      await page.getByRole('tab', { name: '代收代付', exact: true }).click();
      await expect(page.getByTestId('fee-charges')).toBeVisible();
      if (withDialog) {
        await page.getByTestId('fee-add-charge').click();
        await expect(page.getByTestId('fee-dialog')).toBeVisible();
        await waitForDialogMotion(page);
      }
    },
    extra: withDialog ? {
      run: () => {
        const dialog = document.querySelector('[data-testid="fee-dialog"]');
        const box = dialog.getBoundingClientRect();
        const scroller = [...dialog.querySelectorAll('*')].find((el) => getComputedStyle(el).overflowY === 'auto');
        const buttons = [...dialog.querySelectorAll('[data-slot="dialog-footer"] button')].map((b) => b.getBoundingClientRect());
        return { inView: box.left >= 0 && box.right <= window.innerWidth && box.top >= 0 && box.bottom <= window.innerHeight + 1, bodyOverflowX: scroller ? scroller.scrollWidth - scroller.clientWidth : 0, dialogOverflowX: dialog.scrollWidth - dialog.clientWidth, footerOnScreen: buttons.every((r) => r.bottom <= window.innerHeight), focusInside: dialog.contains(document.activeElement) };
      },
      assert: (r) => {
        expect(r.inView, 'the dialog sits inside the viewport').toBe(true);
        expect(r.bodyOverflowX, 'the dialog body does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.dialogOverflowX, 'the dialog does not scroll sideways').toBeLessThanOrEqual(1);
        expect(r.footerOnScreen, 'the buttons stay on screen').toBe(true);
        expect(r.focusInside, 'focus is inside the dialog').toBe(true);
      },
    } : {
      run: () => [...document.querySelectorAll('[data-testid="fee-ledger"] td')].filter((td) => /NT\$/.test(td.textContent) && td.getBoundingClientRect().width > 0).map((td) => ({ text: td.textContent.trim(), oneLine: td.getBoundingClientRect().height < parseFloat(getComputedStyle(td).lineHeight) * 1.9 || td.scrollWidth <= td.clientWidth + 1, clipped: td.scrollWidth > td.clientWidth + 1 })),
      assert: (cells) => {
        expect(cells.length, 'money cells are on screen').toBeGreaterThan(0);
        for (const c of cells) expect(c.clipped, `${c.text} is clipped`).toBe(false);
      },
    },
  })),
  {
    // 帳務中心 sub-panel: 本月待開帳單. Names stay on one line, wide money and period facts never clip, row actions and checkboxes reach 44px, no sideways scroll.
    key: 'tuition-monthly-drafts',
    url: '/pilot-mount.html?page=tuition',
    names: FEE_LEDGER_NAMES,
    allNames: true,
    rows: ['.mdp tbody tr > :nth-child(2)', '.mdp li > span:first-child'],
    touch: ['.mdp tbody button:not([role="checkbox"])', '.mdp li button', '.mdp [data-slot="filter-chip"]'],
    mock: async (page) => {
      await PAGES.find((p) => p.key === 'tuition-monthly-summary').mock(page);
      await page.clock.setFixedTime(new Date('2026-11-10T04:00:00Z'));
      const row = (id, student_name, over = {}) => ({
        student_class_id: id, student_id: id + 100, student_name, subject: '國中數學資優衝刺', current_end_date: '2026-11-30',
        proposed_start_date: '2026-12-01', proposed_end_date: '2026-12-31', period_sessions: 8, amount: 1234567,
        due_date: '2026-12-10', status: 'ready', blocker_code: null, blocker_message: null, ...over,
      });
      await page.route('**/api/v1/accounting/monthly-drafts**', (r) => json(r, { data: [
        row(1, FEE_LEDGER_NAMES[0]), row(2, FEE_LEDGER_NAMES[1]),
        row(3, FEE_LEDGER_NAMES[2], { proposed_end_date: '2026-10-31' }),
        row(4, FEE_LEDGER_NAMES[3], { status: 'blocked', blocker_message: '有 3 堂已上課沒有帳單，需要總部補開上一期' }),
        row(5, FEE_LEDGER_NAMES[0], { status: 'lapsed_no_lessons' }),
      ] }));
      await page.route('**/api/v1/student-classes?*', (r) => json(r, { data: [], total: 0, current_page: 1, last_page: 1 }));
    },
    setup: async (page) => {
      await page.getByRole('tab', { name: '月結', exact: true }).click();
      await expect(page.getByRole('table', { name: '可開立的下一期帳單' })).toBeVisible();
      await page.getByRole('checkbox', { name: '全選可開立的帳單' }).click();
      await expect(page.getByTestId('mdp-bulk')).toBeVisible();
    },
    extra: {
      run: () => [...document.querySelectorAll('.mdp td, .mdp [data-testid="mdp-bulk"] strong')].filter((td) => /NT\$/.test(td.textContent) && td.getBoundingClientRect().width > 0).map((td) => ({ text: td.textContent.trim().slice(0, 40), clipped: td.scrollWidth > td.clientWidth + 1 })),
      assert: (cells) => {
        expect(cells.length, 'money cells are on screen').toBeGreaterThan(0);
        for (const c of cells) expect(c.clipped, `${c.text} is clipped`).toBe(false);
      },
    },
  },
  {
    // 帳務中心 sub-panel: 月結待核對課程. Names stay on one line, estimate and contract facts never break inside, row actions are 44px, no sideways scroll.
    key: 'tuition-monthly-review',
    url: '/pilot-mount.html?page=tuition',
    names: FEE_LEDGER_NAMES,
    allNames: true,
    rows: ['.monthly-review tbody tr > :first-child'],
    touch: ['.monthly-review tbody button', '.monthly-review input', '.monthly-review form button', '.monthly-review footer button'],
    mock: async (page) => {
      await PAGES.find((p) => p.key === 'tuition-monthly-summary').mock(page);
      const course = (id, student_name) => ({
        ID: id, StudentID: id + 100, student_name, subject_name: '國中數學資優衝刺', teacher_name: '張老師',
        monthly_payment: {
          review_required: true, contract_start: '2026-07-27', contract_end: '2026-09-10', registered_paid_amount: 1234567,
          periods: [{ amount_discrepancy: true }],
          session_review: [
            { calendar_month: '2026-09', completed_sessions: 4, estimated_charge: 9876543, uncovered_sessions: 4, outside_contract_sessions: 2 },
            { calendar_month: '2026-10', completed_sessions: 8, estimated_charge: 1500, uncovered_sessions: 0, outside_contract_sessions: 0 },
          ],
        },
      });
      await page.route('**/api/v1/student-classes?*', (r) => json(r, { data: FEE_LEDGER_NAMES.map((n, i) => course(900 + i, n)), total: 4, current_page: 1, last_page: 2 }));
    },
    setup: async (page) => {
      await page.getByRole('tab', { name: '月結', exact: true }).click();
      await expect(page.getByTestId('monthly-review-card').getByRole('table')).toBeVisible();
    },
    extra: {
      run: () => [...document.querySelectorAll('.monthly-review td')].filter((td) => /NT\$/.test(td.textContent) && td.getBoundingClientRect().width > 0).map((td) => ({ text: td.textContent.trim().slice(0, 40), clipped: td.scrollWidth > td.clientWidth + 1 })),
      assert: (cells) => {
        expect(cells.length, 'money cells are on screen').toBeGreaterThan(0);
        for (const c of cells) expect(c.clipped, `${c.text} is clipped`).toBe(false);
      },
    },
  },
  COURSE_MGMT,
  COURSE_MGMT_HELP_OPEN,
  COURSE_MGMT_HISTORY,
  COURSE_MGMT_BILLING,
  COURSE_MGMT_BILLING_DARK,
  COURSE_MGMT_EDIT_DIALOG,
  ...COURSE_MGMT_DIALOG_ENTRIES,
  COURSE_MGMT_STATES,
  {
    key: 'teacher-eligibility',
    url: '/teacher-eligibility-pilot-mount.html',
    names: ['王老師', '李大華老師', '陳小明'],
    rows: ['.desktop-table tbody tr td:first-child', '.teacher-card'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-15T04:00:00Z'));
      const t = (id, name) => ({ teacher_id: id, teacher_name: name, overall_status: 'qualifies', review_required: false, settlement: { regular_subject_count: 4, tutoring_trial_subject_count: 2, payroll_subject_count: 6, one_to_three_count: 3, subject_count_bonus: 1200, one_to_three_bonus: 800, multiplier_pct: 105, weighted_bonus_amount: 2100, total_payout: 36000, payout_is_draft: false, adjustments: [{ label: '行政加給', amount: 500 }], multiplier_parts: [{ key: 'base', label: '基本', pct: 100 }] }, components: { weekly_16_segments: { status: 'qualifies', metrics: { regular_segments: 18, trial_segments: 2, total_segments: 20, meets_16_segments: true, course_sessions: [], weeks: [
        { metrics: { week_start: '2026-11-02', week_end: '2026-11-08', total_segments: 16.25, meets_16_segments: true, finished: true, daily_hours: { '2026-11-02': 5, '2026-11-03': 5.5 }, uncounted: { cancelled: 1 } } },
        { metrics: { week_start: '2026-11-09', week_end: '2026-11-15', total_segments: 15.25, finished: true } },
        { metrics: { week_start: '2026-11-16', week_end: '2026-11-22', total_segments: 18.25, finished: false, uncounted: { moved: 2 } } },
      ] } }, subject_count_bonus: { status: 'qualifies', amount: 1200 } } });
      await page.route('**/api/v1/finance/teacher-eligibility**', (r) => (r.request().url().includes('/inputs')
        ? json(r, { events: [], achievements: [], deductions: [], admin_allowances: [], cash_adjustments: [] })
        : json(r, { teachers: [t(701, '王老師'), t(702, '李大華老師'), t(703, '陳小明')], period: { start: '2026-09-01', end: '2026-09-30' }, policy_version: '115.07', branch_subject_total: 12, lock: { status: 'draft' } })));
    },
    setup: async (page) => {
      // In-app #545: reproduce the space left by the real app shell, then open the details.
      await page.addStyleTag({ content: '#app { max-width: calc(100vw - 20px); margin-inline: auto; } @media (min-width: 1024px) { #app { max-width: calc(100vw - 352px); } }' });
      await page.locator('.teacher-card').first().locator('summary').click();
      if (process.env.TEACHER_ELIGIBILITY_SHOT_DIR) await page.locator('.teacher-card').first().screenshot({
        path: `${process.env.TEACHER_ELIGIBILITY_SHOT_DIR}/weekly-${page.viewportSize().width}-${await page.locator('html').getAttribute('data-text-size')}.png`,
      });
    },
    extra: {
      run: () => {
        const card = document.querySelector('.teacher-card');
        const box = card.getBoundingClientRect();
        const weekly = [...card.querySelectorAll('section')].find((el) => el.querySelector('h3')?.textContent.includes('每週 16 段'));
        const expected = ['16.25 段・達標', '15.25 段・未達（差 0.75 段）', '18.25 段・還沒結束，先不判定'];
        const labels = [...weekly.querySelectorAll('span')].filter((el) => expected.includes(el.textContent));
        const clipped = [...labels, ...weekly.querySelectorAll('small')].filter((el) => {
          const range = document.createRange(); range.selectNodeContents(el);
          return [...range.getClientRects()].some((r) => r.left < box.left - 1 || r.right > box.right + 1);
        }).map((el) => el.textContent);
        return { labels: labels.map((el) => el.textContent), expected, clipped, detail: weekly.textContent, total: card.querySelector('.total-cell').textContent };
      },
      assert: (m) => {
        expect(m.labels, 'all weekly verdicts remain complete').toEqual(m.expected);
        expect(m.clipped, 'weekly words remain inside the visible teacher card').toEqual([]);
        expect(m.detail).toContain('每天排課時數：一 5、二 5.5、三 0、四 0、五 0、六 0、日 0。另有 1 堂取消，不算在內');
        expect(m.detail).toContain('另有 2 堂改期（算在改到的那一天），不算在內');
        expect(m.total).toContain('$36,000');
      },
    },
  },
  {
    key: 'binding-management',
    url: '/binding-management-pilot-mount.html',
    names: ['歐陽子安', '范姜宜蓁', '許家瑋'],
    allNames: true,
    rows: ['.bmp-table tbody tr', '.bmp-mobile-card'],
    touch: [
      '.bmp-page [role="search"] :is(button, input, select)',
      '.bmp-page details > summary', '[data-guide="binding-table"] button',
    ],
    mock: async (page) => {
      const data = ['歐陽子安', '范姜宜蓁', '許家瑋'].map((student_name, index) => ({
        id: 10 + index, student_id: 101 + index, student_name, campus_id: 1, campus_name: '內湖分校',
        line_user_id_masked: 'U1111111…aaaa', bound_at: '2026-10-01T12:00:00+08:00',
        status: index === 0 ? 'verified' : 'unverified',
      }));
      await page.route('**/api/v1/**', route => {
        const endpoint = new URL(route.request().url()).pathname;
        if (endpoint.endsWith('/bindings/stats')) return json(route, { bound_count: 3, student_total: 8, unverified_bound_count: 2 });
        if (endpoint.endsWith('/bindings')) return json(route, { data, meta: { last_page: 2, total: 23 } });
        if (endpoint.endsWith('/branches')) return json(route, [{ id: 1, name: '內湖分校' }]);
        return json(route, { data: [] });
      });
    },
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('searchbox', { name: '搜尋學生姓名' })).toBeVisible();
      await expect(main.getByRole('region', { name: /^綁定清單/ })).toBeVisible();
    },
  },
  {
    key: 'binding-conflicts',
    url: '/pilot-mount.html?page=binding-conflicts&role=super_admin',
    names: [...NAMES.slice(0, 7), NAMES.at(-1)],
    allNames: true,
    rows: ['.bcrp-table tbody tr', '.bcrp-mobile-card'],
    touch: ['.bcrp-page :is(button, select)'],
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '衝突審查', exact: true })).toBeVisible();
      await expect(main.getByRole('combobox', { name: '分校', exact: true })).toBeVisible();
    },
    mock: async (page) => {
      const side = (id, c, m, d) => ({ id, campus_id: c, campus_name: c === 1 ? '內湖分校' : '大安分校', line_user_id_masked: m, bound_at: `2026-10-0${d}T12:00:00+08:00` });
      const data = { conflicts: [...NAMES.slice(0, 7), NAMES.at(-1)].map((n, i) => ({ id: i + 7, student_id: i + 7, student_name: n, campus_count: 2, bindings: [side(i * 2 + 11, 1, 'U1111111…aaaa', 1), side(i * 2 + 12, 2, 'U2222222…bbbb', 2)] })) };
      await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/bindings/conflicts' ? data : { data: [] }));
    },
  },
  {
    key: 'binding-health',
    url: '/pilot-mount.html?page=binding-health&role=director',
    names: BINDING_HEALTH_NAMES,
    allNames: true,
    rows: ['.bhd-list > li', '.bhd-timeline > li'],
    touch: ['.bhd-page button'],
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '綁定健康度', exact: true })).toBeVisible();
      await expect(main.getByRole('button', { name: '重新整理', exact: true })).toBeVisible();
    },
    mock: async (page) => {
      const data = { overall: { bound_count: 82, student_total: 100 }, weekly_summary: { bound: 7, unbound: 2, net: 5 }, by_campus: [{ campus_id: 1, campus_name: '內湖分校', rate: 0.86, bound_count: 43, student_total: 50 }, { campus_id: 2, campus_name: '大安分校', rate: 0.78, bound_count: 39, student_total: 50 }], trend: { day: [60, 64, 63, 70, 75, 74, 82].map((b, i) => ({ date: `2026-09-0${i + 1}`, bound: b })), week: [{ week: '2026-W35', bound: 70 }, { week: '2026-W36', bound: 82 }] }, unbound_active: BINDING_HEALTH_NAMES.map((n, i) => ({ student_id: i, student_name: n, campus_id: 1, campus_name: '內湖分校' })), anomalies: [{ id: 101, type: '重複綁定', severity: 'warning', campus_id: 2, campus_name: '大安分校', student_name: NAMES[0], occurred_at: '' }] };
      await page.route('**/api/v1/**', (r) => json(r, new URL(r.request().url()).pathname === '/api/v1/bindings/metrics' ? data : { data: [] }));
    },
  },
  {
    key: 'announcements',
    url: '/pilot-mount.html?page=announcements&role=director',
    names: ['開課通知', '家長說明會'],
    allNames: true,
    rows: ['[data-testid="announcement-row"]'],
    touch: ['[data-testid="announcements-page"] button'],
    mock: async (page) => {
      await page.route('**/api/v1/**', route => {
        const endpoint = new URL(route.request().url()).pathname;
        if (endpoint.endsWith('/announcements')) {
          return json(route, { data: ['開課通知', '家長說明會'].map((title, index) => ({
            id: index + 1, title, content: '請核對本週上課時間。', campus_id: 1,
            campus_name: '內湖分校', student_id: 101, student_name: '歐陽子安', is_active: index === 0,
          })) });
        }
        return json(route, { data: [] });
      });
    },
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '公告', exact: true })).toBeVisible();
      await expect(main.getByRole('button', { name: '新增公告', exact: true })).toBeVisible();
    },
  },
  {
    key: 'classroom',
    url: '/pilot-mount.html?page=classroom',
    names: ['第二教室', '星光教室'],
    allNames: true,
    rows: ['.room-table tbody tr', '.room-mobile-card'],
    touch: ['[data-testid="classroom-page"] button'],
    mock: async (page) => {
      await page.route('**/api/v1/rooms**', (route) => json(route, [
        { id: 1, name: '第二教室', capacity: 12, memo: '靠窗，適合小組討論', is_active: true },
        { id: 2, name: '星光教室', capacity: 24, memo: '', is_active: false },
      ]));
    },
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '教室管理', exact: true })).toBeVisible();
      await expect(main.getByRole('button', { name: '新增教室', exact: true })).toBeVisible();
    },
  },
  {
    key: 'subject-settings',
    url: '/pilot-mount.html?page=subject-settings',
    names: ['英語會話', '進階物理'],
    allNames: true,
    rows: ['.subject-table tbody tr', '.subject-mobile-card'],
    touch: ['[data-testid="subject-settings-page"] button'],
    mock: async (page) => {
      await page.route('**/api/v1/subjects**', (route) => json(route, [
        { id: 1, name: '英語會話', campus_id: null },
        { id: 2, name: '進階物理', campus_id: 1 },
      ]));
    },
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '科目管理', exact: true })).toBeVisible();
      await expect(main.getByRole('button', { name: '新增科目', exact: true })).toBeVisible();
    },
  },
  {
    key: 'line-integration',
    url: '/pilot-mount.html?page=line-integration',
    names: ['LINE 官方帳號', '手機一鍵開啟', '已綁定家長'],
    allNames: true,
    rows: ['[data-guide="line-config"] fieldset > div'],
    touch: ['[data-testid="line-integration"] :is(button, input, summary)'],
    mock: (page) => installLineIntegrationMock(page),
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '家長 LINE 通知設定', exact: true })).toBeVisible();
      await expect(main.getByLabel('頻道授權碼', { exact: true })).toHaveAttribute('type', 'password');
    },
  },
  {
    key: 'teacher-home',
    layoutTest: test.extend({ timezoneId: 'Asia/Taipei' }),
    url: '/app-pilot-mount.html?app_page=teacher-home&role=teacher&branch_id=1',
    names: TEACHER_WORKBENCH_NAMES,
    allNames: true,
    rows: ['.th-event'],
    touch: ['[data-guide="teacher-home-header"] button', '.th-clockin-card', '.th-day-summary', '.th-event button'],
    mock: async (page) => {
      await page.clock.setFixedTime(new Date('2026-09-15T10:00:00+08:00'));
      await installTeacherWorkbenchLayoutMock(page);
    },
    setup: async (page) => {
      const main = page.getByRole('main');
      await expect(main).toHaveCount(1);
      await expect(main.getByRole('heading', { name: '教學工作台', exact: true })).toBeVisible();
      await expect(main.locator('.th-event')).toHaveCount(2);
    },
  },
];

test('exam grades dialog respects reduced motion in portrait @iphone-17e', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.setViewportSize({ width: 390, height: 844 });
  await page.route('**/api/v1/**', (route) => json(route,
    new URL(route.request().url()).pathname === '/api/v1/exam-rounds' ? { data: EXAM_ROUNDS } : { data: [] }));
  await page.goto('/pilot-mount.html?page=exam-grades');

  await page.getByRole('button', { name: '開新段考', exact: true }).click();
  const dialog = page.getByRole('dialog');
  await expect(dialog).toHaveCSS('animation-name', 'none');
  await expect(page.locator('[data-slot="dialog-overlay"]')).toHaveCSS('animation-name', 'none');
  await expect(dialog.getByRole('textbox', { name: '標題', exact: true })).toBeInViewport({ ratio: 1 });
  await dialog.getByRole('button', { name: '取消', exact: true }).click();
  await expect(dialog).toBeHidden();
});

test('exam grades discards the previous round response before saving @iphone-17', async ({ page }) => {
  const subject = { id: 1, name: '數學', max_score: 100 };
  const rounds = [1, 2].map(id => ({
    ...EXAM_ROUNDS[0], id, title: `合成段考 ${id}`, entry_deadline: '2030-12-05', subjects: [subject],
  }));
  const students = [1, 2].map(round => ({
    student_id: 4000 + round, student_name: `合成學生 ${round}`,
    filled_subject_count: 0, required_subject_count: 1, is_complete: false, scores: [],
  }));
  const firstRequested = Promise.withResolvers();
  const finishFirst = Promise.withResolvers();
  const finishSave = Promise.withResolvers();
  const writes = [];
  await page.setViewportSize({ width: 402, height: 874 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.route('**/api/v1/**', async route => {
    const request = route.request();
    const { pathname } = new URL(request.url());
    if (pathname === '/api/v1/exam-rounds') return json(route, { data: rounds });
    if (pathname === '/api/v1/exam-rounds/1/students') {
      firstRequested.resolve();
      await finishFirst.promise;
      return json(route, { data: [students[0]] });
    }
    if (pathname === '/api/v1/exam-rounds/2/students') return json(route, { data: [students[1]] });
    if (request.method() === 'POST' && pathname === '/api/v1/exam-rounds/2/scores') {
      const payload = request.postDataJSON();
      writes.push(payload);
      if (writes.length === 1) await finishSave.promise;
      students[1].scores = payload.scores;
      students[1].filled_subject_count = 1;
      return json(route, {});
    }
    return json(route, { data: [] });
  });

  await page.goto('/pilot-mount.html?page=exam-grades');
  const open = (round) => page.locator('.exam-round-card').filter({ hasText: round.title }).getByRole('button', { name: '登分', exact: true });
  await open(rounds[0]).click();
  await firstRequested.promise;
  const dialog = page.getByRole('dialog');
  try {
    await dialog.locator('[data-slot="dialog-footer"]').getByRole('button', { name: '關閉', exact: true }).click();
    await expect(dialog).toBeHidden();
    await open(rounds[1]).click();
    await expect(dialog.getByRole('rowheader', { name: /合成學生 2/ })).toBeVisible();
    const stale = page.waitForResponse(response => response.url().endsWith('/exam-rounds/1/students'));
    finishFirst.resolve();
    await (await stale).finished();
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  } finally {
    finishFirst.resolve();
  }
  await expect(dialog.getByRole('rowheader', { name: /合成學生 1/ })).toHaveCount(0);
  const scoreInput = dialog.getByRole('spinbutton', { name: '合成學生 2 數學 分數', exact: true });
  const save = dialog.getByRole('button', { name: '儲存 合成學生 2', exact: true });
  const close = dialog.locator('[data-slot="dialog-footer"]').getByRole('button', { name: '關閉', exact: true });
  await scoreInput.fill('85');
  await save.click();
  try {
    await expect.poll(() => writes).toEqual([{ scores: [{ student_id: 4002, exam_round_subject_id: 1, score: 85, is_absent: false }] }]);
    await expect(close).toBeDisabled();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeVisible();
    await expect(page.getByRole('alertdialog')).toHaveCount(0);
  } finally {
    finishSave.resolve();
  }
  const table = dialog.getByRole('table', { name: '段考分數' });
  await expect(table).toHaveAttribute('aria-busy', 'false');
  await scoreInput.fill('91');
  await save.click();
  await expect(table).toHaveAttribute('aria-busy', 'false');
  expect(writes.map(payload => payload.scores[0].score)).toEqual([85, 91]);
  await expect(scoreInput).toHaveValue('91');
});

for (const [name, width, height] of [['iphone-17e', 390, 844], ['iphone-17', 402, 874]]) {
  test(`exam grades keeps the latest student history in portrait @${name}`, async ({ page }) => {
    const subject = { id: 1, name: '數學', max_score: 100 };
    const round = { ...EXAM_ROUNDS[0], id: 42, entry_deadline: '2030-12-05', subjects: [subject] };
    const rows = ['合成學生甲', '合成學生乙'].map((student_name, index) => ({
      student_id: 4001 + index, student_name, filled_subject_count: 1, required_subject_count: 1, is_complete: true,
      scores: [{ exam_round_subject_id: subject.id, score: 82, edited: true }],
    }));
    const olderResponses = [Promise.withResolvers(), Promise.withResolvers()];
    let olderRequests = 0;
    await page.setViewportSize({ width, height });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.route('**/api/v1/**', async route => {
      const request = route.request();
      expect(request.method()).toBe('GET');
      const url = new URL(request.url());
      if (url.pathname === '/api/v1/exam-rounds') return json(route, { data: [round] });
      if (url.pathname === '/api/v1/exam-rounds/42/students') return json(route, { data: rows });
      if (url.pathname === '/api/v1/exam-rounds/42/history') {
        const studentId = Number(url.searchParams.get('student_id'));
        if (studentId === 4001) {
          const index = olderRequests++;
          await olderResponses[index].promise;
          if (index === 1 && width === 402) return route.fulfill({ status: 503, json: { error: '較早的修改紀錄無法載入' } });
        }
        return json(route, { data: [{
          id: studentId, action: 'score_updated', exam_round_subject_id: subject.id,
          before: { score: 81 }, after: { score: studentId === 4001 ? 83 : 84 },
        }] });
      }
      return json(route, { data: [] });
    });
    await page.goto('/pilot-mount.html?page=exam-grades');
    await page.getByRole('button', { name: '登分', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const historyButton = student => dialog.getByRole('row', { name: new RegExp(student) }).getByRole('button', { name: '改過', exact: true });
    const current = dialog.getByRole('heading', { name: '修改紀錄：合成學生乙', exact: true });
    const earlier = dialog.getByRole('heading', { name: '修改紀錄：合成學生甲', exact: true });
    const isEarlier = url => url.pathname.endsWith('/42/history') && url.searchParams.get('student_id') === '4001';
    const waitForEarlier = () => page.waitForRequest(request => isEarlier(new URL(request.url())));
    const resolveEarlier = async index => {
      const pending = page.waitForResponse(response => isEarlier(new URL(response.url())));
      olderResponses[index].resolve();
      await (await pending).finished();
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    };
    try {
      const first = waitForEarlier();
      await historyButton('合成學生甲').click();
      await first;
      await historyButton('合成學生乙').click();
      await expect(current).toBeFocused();
      await resolveEarlier(0);
      await expect(current).toBeFocused();
      await expect(earlier).toHaveCount(0);

      const second = waitForEarlier();
      await historyButton('合成學生甲').click();
      await second;
      await dialog.getByRole('button', { name: '收起', exact: true }).click();
      await resolveEarlier(1);
      await expect(current).toHaveCount(0);
      await expect(earlier).toHaveCount(0);
      await expect(dialog.getByRole('alert')).toHaveCount(0);
    } finally {
      for (const response of olderResponses) response.resolve();
    }
  });

  test(`exam grades saves the last subject in portrait @${name}`, async ({ page }) => {
    const studentName = 'Charlie Alexander International Schoolson';
    const subjects = Array.from({ length: 20 }, (_, i) => ({ id: i + 1, name: `選修科目 ${i + 1}`, max_score: 100 }));
    const round = { ...EXAM_ROUNDS[0], entry_deadline: '2030-12-05', subjects };
    const student = { student_id: 4001, student_name: studentName, filled_subject_count: 0, required_subject_count: 20, is_complete: false, scores: [] };
    const writes = [];
    await page.setViewportSize({ width, height });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.addInitScript(() => localStorage.setItem('alltrue_text_size', 'large'));
    await page.route('**/api/v1/**', (route) => {
      const request = route.request();
      const { pathname } = new URL(request.url());
      if (request.method() === 'POST' && pathname === '/api/v1/exam-rounds/1/scores') {
        const payload = request.postDataJSON();
        writes.push(payload);
        if (writes.length === 1) return route.fulfill({ status: 503, json: { message: '測試儲存失敗，請重試' } });
        student.scores = payload.scores;
        student.filled_subject_count = student.scores.length;
        return json(route, {});
      }
      return json(route, { data: pathname === '/api/v1/exam-rounds' ? [round] : pathname.endsWith('/students') ? [student] : [] });
    });

    await page.goto('/pilot-mount.html?page=exam-grades');
    await page.getByRole('button', { name: '登分', exact: true }).click();
    const dialog = page.getByRole('dialog');
    const table = dialog.getByRole('table', { name: '段考分數' });
    const lastSubject = table.getByRole('spinbutton', { name: `${studentName} 選修科目 20 分數`, exact: true });
    await expect(table.getByRole('spinbutton')).toHaveCount(20);
    await expect(table.getByRole('rowheader', { name: new RegExp(studentName) })).toBeVisible();
    const horizontalOverflow = () => table.evaluate((el) => el.parentElement.scrollWidth - el.parentElement.clientWidth);
    expect(await horizontalOverflow()).toBeLessThanOrEqual(1);
    await lastSubject.scrollIntoViewIfNeeded();
    await expect(lastSubject).toBeInViewport({ ratio: 1 });
    await lastSubject.fill('87.5');

    await table.getByRole('button', { name: `${studentName} 老師的話`, exact: true }).click();
    const comment = table.getByTestId('exam-comment-row').getByRole('textbox', { name: '選修科目 20', exact: true });
    await comment.fill('測試評語');
    const save = table.getByRole('button', { name: `儲存 ${studentName}`, exact: true });
    await save.scrollIntoViewIfNeeded();
    await expect(save).toBeInViewport({ ratio: 1 });
    await save.click();
    await expect(dialog.getByRole('alert')).toHaveText('測試儲存失敗，請重試');
    await expect(dialog.getByRole('alert')).toBeInViewport({ ratio: 1 });
    await expect(lastSubject).toHaveValue('87.5');
    await expect(comment).toHaveValue('測試評語');

    await save.click();
    await expect(table).toHaveAttribute('aria-busy', 'false');
    await expect(table.getByRole('rowheader')).toContainText('1/20');
    await expect(dialog.getByRole('alert')).toHaveCount(0);
    const expected = { scores: [{ student_id: 4001, exam_round_subject_id: 20, score: 87.5, is_absent: false, parent_comment: '測試評語' }] };
    expect(writes).toEqual([expected, expected]);
    expect(await horizontalOverflow()).toBeLessThanOrEqual(1);
    await dialog.locator('[data-slot="dialog-footer"]').getByRole('button', { name: '關閉', exact: true }).click();
    await expect(dialog).toBeHidden();
  });
}

/** Runs in the browser: wrapped names, left edges per row group, page overflow. */
function measure({ names, rows, touch = [] }) {
  const visible = (el) => { const r = el.getBoundingClientRect(); const cs = getComputedStyle(el); return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none'; };
  const wanted = new Set(names);
  const found = new Set();
  const wrapped = [];
  for (const el of document.querySelectorAll('body *')) {
    if (el.children.length) continue;
    const text = el.textContent.trim();
    if (!wanted.has(text) || !visible(el)) continue;
    found.add(text);
    const range = document.createRange();
    range.selectNodeContents(el);
    const box = range.getBoundingClientRect();
    const cs = getComputedStyle(el);
    const lineHeight = parseFloat(cs.lineHeight) || parseFloat(cs.fontSize) * 1.4;
    if (box.height > lineHeight * 1.6) wrapped.push({ text, height: Math.round(box.height), lineHeight: Math.round(lineHeight) });
  }
  const rowEdges = rows.map((selector) => ({ selector, lefts: [...document.querySelectorAll(selector)].filter(visible).map((el) => Math.round(el.getBoundingClientRect().left * 10) / 10) }));
  const small = touch.flatMap((selector) => [...document.querySelectorAll(selector)].filter(visible).map((el) => { const r = el.getBoundingClientRect(); return { selector, w: Math.round(r.width), h: Math.round(r.height) }; }).filter((t) => t.h < 44 || t.w < 44));
  const touchCount = touch.reduce((n, selector) => n + [...document.querySelectorAll(selector)].filter(visible).length, 0);
  return { found: [...found], wrapped, rowEdges, small, touchCount, scrollWidth: document.documentElement.scrollWidth, innerWidth: window.innerWidth };
}

for (const entry of PAGES) {
  const layoutTest = entry.layoutTest ?? test;
  for (const size of TEXT_SIZES) {
    for (const vp of entry.key.startsWith('course-mgmt') ? [...VIEWPORTS, ...TABLET_VIEWPORTS] : ['teacher-eligibility', 'tuition-monthly-summary', 'tuition-monthly-drafts'].includes(entry.key) ? [...VIEWPORTS, { name: 'laptop-1280', width: 1280, height: 900 }] : VIEWPORTS) {
      layoutTest(`layout guard: ${entry.key} @${vp.name} text-size ${size}`, async ({ page }) => {
        await page.setViewportSize({ width: vp.width, height: vp.height });
        await page.addInitScript((s) => {
          try { localStorage.setItem('alltrue_text_size', s); } catch { /* storage blocked */ }
          document.documentElement.setAttribute('data-text-size', s);
        }, size);
        await entry.mock(page);
        await page.goto(entry.url);
        await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
        await expect(page.locator('html')).toHaveAttribute('data-text-size', size);
        if (entry.setup) await entry.setup(page);
        await page.getByText(entry.names[0], { exact: true }).first().waitFor({ state: 'attached' });
        await page.waitForLoadState('networkidle');
        const m = await page.evaluate(measure, { names: entry.names, rows: entry.rows, touch: entry.touch || [] });

        expect(m.found.length, 'the fixture names must be on screen, otherwise this guard checks nothing').toBeGreaterThan(0);
        if (entry.allNames) expect([...m.found].sort(), 'every fixture name must be on screen').toEqual([...entry.names].sort());
        expect(m.wrapped, '(a) a name wraps inside its cell').toEqual([]);
        if (entry.touch) {
          expect(m.touchCount, 'the touch-target selectors must match something, otherwise (d) checks nothing').toBeGreaterThan(0);
          expect(m.small, '(d) a touch target is smaller than 44px').toEqual([]);
        }
        expect(m.scrollWidth, '(b) the page body scrolls sideways').toBeLessThanOrEqual(m.innerWidth + 1);
        if (entry.extra) entry.extra.assert(await page.evaluate(entry.extra.run, entry.extra.arg), vp);
        for (const group of m.rowEdges) {
          if (group.lefts.length < 2) continue;
          expect(Math.max(...group.lefts) - Math.min(...group.lefts), `(c) rows of ${group.selector} start at different x: ${group.lefts.join(', ')}`).toBeLessThanOrEqual(1);
        }
      });
    }
  }
}

// 學生管理 slice 2: the drawn checkbox box (::before, absolute) must sit UNDER the check / minus icon. The shared CheckboxIndicator has
// pointer-events:none, so elementFromPoint cannot see it; the paint order is read from the styles instead: the indicator has to be positioned with a
// z-index above the box (a static indicator paints below an absolute ::before and a checked or mixed box reads as a solid square).
for (const vp of VIEWPORTS) {
  test(`layout guard: students checkbox icon is above the box @${vp.name}`, async ({ page }) => {
    const entry = PAGES.find((p) => p.key === 'students');
    await page.setViewportSize({ width: vp.width, height: vp.height });
    await entry.mock(page);
    await page.goto(entry.url);
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
    await page.getByText(entry.names[0], { exact: true }).first().waitFor({ state: 'attached' });
    const paint = (testid) => page.evaluate((id) => {
      const box = document.querySelector(`[data-testid="${id}"]`);
      const icon = box.querySelector('[data-slot="checkbox-indicator"]');
      if (!icon) return { state: box.getAttribute('data-state'), hasIcon: false };
      const ics = getComputedStyle(icon);
      const bs = getComputedStyle(box, '::before');
      const z = (v) => (v === 'auto' ? 0 : Number(v));
      return { state: box.getAttribute('data-state'), hasIcon: true, iconPosition: ics.position, iconZ: z(ics.zIndex), boxPosition: bs.position, boxZ: z(bs.zIndex), hasSvg: Boolean(icon.querySelector('svg')) };
    }, testid);
    const above = (m, what) => {
      expect(m.hasIcon, `${what}: the indicator renders`).toBe(true);
      expect(m.hasSvg, `${what}: the indicator holds an icon`).toBe(true);
      expect(m.boxPosition, `${what}: the drawn box is absolutely positioned`).toBe('absolute');
      expect(m.iconPosition, `${what}: the icon is positioned, so z-index applies`).not.toBe('static');
      expect(m.iconZ, `${what}: the icon z-index is above the box (${m.iconZ} vs ${m.boxZ})`).toBeGreaterThan(m.boxZ);
    };
    await page.locator('[data-testid="student-select"]').first().click();
    const checked = await paint('student-select');
    expect(checked.state, 'row box is checked').toBe('checked');
    above(checked, 'checked row');
    const mixed = await paint('student-select-all');
    expect(mixed.state, 'select-all is mixed').toBe('indeterminate');
    above(mixed, 'mixed select-all');
  });
}

// 課程查找 slice 7a: keyboard behaviour of the 編輯課程 dialog. Tab stays inside, an outside click does not close it (unsaved form),
// Esc and 取消 do, and focus goes back to the row's 更多 button.
test('layout guard: course-mgmt (edit dialog) focus trap, outside click, Esc and return focus', async ({ page }) => {
  await page.setViewportSize({ width: 375, height: 800 });
  await COURSE_MGMT_EDIT_DIALOG.mock(page);
  await page.goto(COURSE_MGMT_EDIT_DIALOG.url);
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
  await COURSE_MGMT_EDIT_DIALOG.setup(page);
  const dialog = page.locator('[data-testid="course-edit-dialog"]');
  for (let i = 0; i < 40; i += 1) {
    await page.keyboard.press('Tab');
    expect(await page.evaluate(() => document.querySelector('[data-testid="course-edit-dialog"]').contains(document.activeElement)), `Tab ${i + 1} stays inside the dialog`).toBe(true);
  }
  await page.mouse.click(180, 8); // the dimmed page above the sheet
  await expect(dialog).toBeVisible();
  // unsaved edit: Esc asks first, answering 取消 keeps the dialog and the typed text; 取消 (the button) asks the same question
  const memo = dialog.locator('textarea').first();
  await memo.fill('先寫一句備註');
  await page.keyboard.press('Escape');
  const ask = page.getByRole('alertdialog');
  await expect(ask).toContainText('放棄未儲存的變更？');
  await ask.getByRole('button', { name: '取消', exact: true }).click();
  await expect(ask).toHaveCount(0);
  await expect(dialog).toBeVisible();
  await expect(memo).toHaveValue('先寫一句備註');
  await dialog.getByRole('button', { name: '取消', exact: true }).click();
  await expect(page.getByRole('alertdialog')).toContainText('放棄未儲存的變更？');
  await page.getByRole('alertdialog').getByRole('button', { name: '放棄變更' }).click(); // discard: closes
  await expect(dialog).toHaveCount(0);
  await expect(page.locator('.course-row .action-menu-trigger').first()).toBeFocused();
  // untouched form: Esc closes at once, no question
  await page.locator('.course-row .action-menu-trigger').first().click();
  await page.getByRole('menuitem', { name: '編輯' }).first().click();
  await expect(dialog).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(page.getByRole('alertdialog')).toHaveCount(0);
  await expect(page.locator('.course-row .action-menu-trigger').first()).toBeFocused();
  await page.locator('.course-row .action-menu-trigger').first().click();
  await page.getByRole('menuitem', { name: '編輯' }).first().click();
  await expect(dialog).toBeVisible();
  await page.getByRole('button', { name: '取消', exact: true }).click();
  await expect(dialog).toHaveCount(0);
});

// While 轉課 is open, the editor steps aside. It comes back with the same unsaved text.
for (const child of [
  { name: '轉課 form', open: (dialog) => dialog.getByRole('button', { name: /轉課/ }).first().click(), locate: (page) => page.locator('.modal-overlay').filter({ hasText: '轉課（改科目／老師／時段）' }), field: '#ct-start' },
]) {
  test(`layout guard: course-mgmt (edit dialog) ${child.name} opens on top and the editor comes back`, async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 });
    await COURSE_MGMT_EDIT_DIALOG.mock(page);
    const editability = { reasons: [{ code: 'x', message: '這門課的科目、老師或時段要用轉課處理', next_step: 'course_transfer' }], locked_fields: [] };
    await page.route('**/api/v1/student-classes/*/editability', (r) => json(r, editability));
    await page.goto(COURSE_MGMT_EDIT_DIALOG.url);
    await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
    await page.getByText('歐陽子晴', { exact: true }).first().waitFor({ state: 'attached' });
    await page.waitForLoadState('networkidle');
    await page.locator('.course-row .action-menu-trigger').first().click();
    await page.getByRole('menuitem', { name: '編輯' }).first().click();
    const dialog = page.locator('[data-testid="course-edit-dialog"]');
    await expect(dialog).toBeVisible();
    await dialog.locator('textarea').first().fill('先寫一句備註');
    await child.open(dialog);
    const overlay = child.locate(page);
    await expect(overlay).toBeVisible();
    await expect(dialog).toHaveCount(0); // the editor stepped aside
    const field = overlay.locator(child.field).first();
    const onTop = await field.evaluate((el) => { const r = el.getBoundingClientRect(); const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return hit === el || el.contains(hit); });
    expect(onTop, 'the form field is the topmost element, not covered by the editor').toBe(true);
    await field.focus();
    await expect(field).toBeFocused();
    await overlay.getByRole('button', { name: '取消', exact: true }).click();
    await expect(overlay).toHaveCount(0);
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('textarea').first()).toHaveValue('先寫一句備註');
  });
}

// 課程查找 slice 7b: keyboard behaviour and child-modal order of the five dialogs above.
// Each action that opens something on top (a question, a toast, a legacy form) is checked for who is topmost and who holds focus.
const topmost = (locator) => locator.evaluate((el) => { const r = el.getBoundingClientRect(); const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2); return hit === el || el.contains(hit); });
const focusIn = (locator) => locator.evaluate((el) => el.contains(document.activeElement));
async function openCourseDialog(page, d, { width = 375, height = 800 } = {}) {
  await page.setViewportSize({ width, height });
  await mockCourseDialogs(page);
  await page.goto('/pilot-mount.html?page=course&mode=normal');
  await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
  await page.getByText('歐陽子晴', { exact: true }).first().waitFor({ state: 'attached' });
  await page.waitForLoadState('networkidle');
  await d.open(page);
  const dialog = page.locator(`[data-testid="${d.testid}"]`);
  await expect(dialog).toBeVisible();
  await page.waitForTimeout(400);
  return dialog;
}
const tabStaysInside = async (page, testid, n = 40) => {
  for (let i = 0; i < n; i += 1) {
    await page.keyboard.press('Tab');
    expect(await page.evaluate((id) => document.querySelector(`[data-testid="${id}"]`).contains(document.activeElement), testid), `Tab ${i + 1} stays inside the dialog`).toBe(true);
  }
};

// The two form dialogs: Tab trap, outside click, Esc / 取消 ask first when a field changed (and keep the typed text when the answer is no),
// the question is the topmost layer and holds focus, an untouched form closes at once, focus returns to the row's 更多 button.
for (const form of [
  { d: COURSE_DIALOGS.billing, field: (dialog) => dialog.getByLabel('更正原因'), text: '主任確認本期只收三堂' },
  { d: COURSE_DIALOGS.package, field: (dialog) => dialog.getByLabel('方案名稱'), text: '歐陽子晴英數共用方案' },
]) {
  test(`layout guard: course-mgmt (${form.d.key}) focus trap, outside click, dirty Esc and 取消, return focus`, async ({ page }) => {
    const dialog = await openCourseDialog(page, form.d);
    await tabStaysInside(page, form.d.testid);
    await page.mouse.click(180, 8); // the dimmed page above the sheet
    await expect(dialog).toBeVisible();
    const field = form.field(dialog);
    await field.fill(form.text);
    await page.keyboard.press('Escape');
    const ask = page.getByRole('alertdialog');
    await expect(ask).toContainText('放棄未儲存的變更？');
    expect(await topmost(ask.getByRole('button', { name: '取消', exact: true })), 'the question is above the dialog').toBe(true);
    expect(await focusIn(ask), 'the question holds focus').toBe(true);
    await ask.getByRole('button', { name: '取消', exact: true }).click();
    await expect(ask).toHaveCount(0);
    await expect(dialog).toBeVisible();
    await expect(field).toHaveValue(form.text);
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(page.getByRole('alertdialog')).toContainText('放棄未儲存的變更？');
    await page.getByRole('alertdialog').getByRole('button', { name: '放棄變更' }).click();
    await expect(dialog).toHaveCount(0);
    await expect(courseRowMenu(page)).toBeFocused();
    // untouched: Esc closes at once, no question
    await form.d.open(page);
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(page.getByRole('alertdialog')).toHaveCount(0);
    await expect(courseRowMenu(page)).toBeFocused();
  });
}

// 更正未收款堂數: 預覽更正內容 with an empty reason shows the toast; it must sit above the dialog and the dialog keeps its text.
// With a reason the preview call goes out with exactly the typed numbers, and the dialog switches to 確認並取消超額預排.
test('layout guard: course-mgmt (billing dialog) toast sits above, preview then confirm send the typed numbers', async ({ page }) => {
  const dialog = await openCourseDialog(page, COURSE_DIALOGS.billing);
  await dialog.getByLabel('更正後購買堂數').fill('3');
  await dialog.getByLabel('更正後總費用').fill('1500');
  await dialog.getByRole('button', { name: '預覽更正內容' }).click();
  const toast = page.getByText('請填寫有效堂數、金額與更正原因。');
  await expect(toast).toBeVisible();
  const z = await toast.evaluate((el) => { for (let n = el; n; n = n.parentElement) { const cs = getComputedStyle(n); if (cs.position === 'fixed' && cs.zIndex !== 'auto') return Number(cs.zIndex); } return 0; });
  const dialogZ = await dialog.evaluate((el) => Number(getComputedStyle(el).zIndex));
  expect(z, 'the toast is stacked above the dialog').toBeGreaterThan(dialogZ);
  await expect(dialog).toBeVisible();
  expect(courseDialogCalls.correction).toEqual([]);
  await dialog.getByLabel('更正原因').fill('主任確認本期只收三堂');
  await dialog.getByRole('button', { name: '預覽更正內容' }).click();
  await expect(dialog.getByText('請確認本次更正', { exact: true })).toBeVisible();
  expect(courseDialogCalls.correction).toEqual([{ new_session_count: 3, new_charge: 1500, reason: '主任確認本期只收三堂', preview: true }]);
  await dialog.getByRole('button', { name: '確認並取消超額預排' }).click();
  await expect(dialog).toHaveCount(0);
  expect(courseDialogCalls.correction[1]).toEqual({ new_session_count: 3, new_charge: 1500, reason: '主任確認本期只收三堂', confirmation_token: 'a'.repeat(64) });
});

// 轉成多科共用: 確認建立共用方案 asks 建立共用方案？ above the dialog. Declining returns to the same filled form; accepting sends the typed values once.
test('layout guard: course-mgmt (package dialog) the 建立共用方案？ question is on top and holds focus', async ({ page }) => {
  const dialog = await openCourseDialog(page, COURSE_DIALOGS.package);
  await dialog.getByLabel('方案名稱').fill('歐陽子晴英數共用方案');
  await dialog.getByLabel('加入第二科目').selectOption({ index: 1 });
  await dialog.getByLabel('第二科目老師').selectOption({ label: '林老師' });
  await dialog.getByRole('button', { name: '確認建立共用方案' }).click();
  const ask = page.getByRole('alertdialog');
  await expect(ask).toContainText('建立共用方案？');
  expect(await topmost(ask.getByRole('button', { name: '取消', exact: true })), 'the question is above the dialog').toBe(true);
  expect(await focusIn(ask), 'the question holds focus').toBe(true);
  for (let i = 0; i < 6; i += 1) {
    await page.keyboard.press('Tab');
    expect(await focusIn(ask), `Tab ${i + 1} stays inside the question`).toBe(true);
  }
  await page.keyboard.press('Escape');
  await expect(ask).toHaveCount(0);
  await expect(dialog).toBeVisible();
  await expect(dialog.getByLabel('方案名稱')).toHaveValue('歐陽子晴英數共用方案');
  expect(courseDialogCalls.convert).toEqual([]);
  await dialog.getByRole('button', { name: '確認建立共用方案' }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: '建立共用方案' }).click();
  await expect(dialog).toHaveCount(0);
  expect(courseDialogCalls.convert).toEqual([{ name: '歐陽子晴英數共用方案', additional_subject: { subject_name: expect.any(String), teacher_id: 2 } }]);
});

// 預排日期 chip question: Esc and an outside click close it. 補排此堂 hands focus to 補課／補登.
test('layout guard: course-mgmt (chip dialog) Esc, outside click, return focus and the 補排此堂 form on top', async ({ page }) => {
  const dialog = await openCourseDialog(page, COURSE_DIALOGS.chip);
  await tabStaysInside(page, COURSE_DIALOGS.chip.testid, 8);
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);
  await expect(page.locator('.date-chip--projected').first()).toBeFocused();
  await page.locator('.date-chip--projected').first().click();
  await expect(dialog).toBeVisible();
  await page.mouse.click(180, 8);
  await expect(dialog).toHaveCount(0);
  await page.locator('.date-chip--projected').first().click();
  await dialog.getByRole('button', { name: '返回' }).click();
  await expect(dialog).toHaveCount(0);
  await expect(page.locator('.date-chip--projected').first()).toBeFocused();
  await page.locator('.date-chip--projected').first().click();
  await dialog.getByRole('button', { name: '補排此堂' }).click();
  await expect(dialog).toHaveCount(0);
  const form = page.getByRole('dialog', { name: '補課／補登（總堂數不變）' });
  await expect(form).toBeVisible();
  const date = form.getByLabel('本堂日期');
  expect(await topmost(date), 'the form field is the topmost element').toBe(true);
  await expect(form.getByRole('heading')).toBeFocused();
  await page.keyboard.press('Tab');
  expect(await focusIn(form), 'focus stays inside the 補課 form').toBe(true);
  await page.keyboard.press('Escape');
  await expect(form).toBeHidden();
});

// Initial focus of the two form dialogs: desktop lands on the first field with the caret at the end; a touch device must not get the keyboard,
// so focus sits on the dialog itself (still inside, for screen readers).
for (const form of [COURSE_DIALOGS.billing, COURSE_DIALOGS.package]) {
  test(`layout guard: course-mgmt (${form.key}) initial focus on desktop is the first field`, async ({ page }) => {
    await openCourseDialog(page, form, { width: 1536, height: 784 });
    const state = await page.evaluate(() => ({ tag: document.activeElement?.tagName, caretAtEnd: document.activeElement.selectionStart === document.activeElement.value?.length || document.activeElement.selectionStart === null }));
    expect(state.tag).toBe('INPUT');
    expect(state.caretAtEnd, 'the pre-filled text is not selected').toBe(true);
  });
}
test.describe('touch device', () => {
  test.use({ hasTouch: true, isMobile: true });
  for (const form of [COURSE_DIALOGS.billing, COURSE_DIALOGS.package]) {
    test(`layout guard: course-mgmt (${form.key}) initial focus on a touch device is the dialog, not a field`, async ({ page }) => {
      const dialog = await openCourseDialog(page, form);
      expect(await page.evaluate(() => matchMedia('(pointer: coarse)').matches), 'the context emulates a coarse pointer').toBe(true);
      await expect(dialog).toBeFocused();
      expect(await page.evaluate(() => ['INPUT', 'SELECT', 'TEXTAREA'].includes(document.activeElement?.tagName))).toBe(false);
    });
  }
});

// 暫停課程 and 刪除課程: Esc, 取消 and an outside click close them and focus returns to the row's 更多 button; the buttons act once.
for (const confirm of [
  { d: COURSE_DIALOGS.pause, ok: '暫停課程' },
  { d: COURSE_DIALOGS.del, ok: '刪除課程' },
]) {
  test(`layout guard: course-mgmt (${confirm.d.key}) Esc, 取消, outside click and return focus`, async ({ page }) => {
    const dialog = await openCourseDialog(page, confirm.d);
    await expect(dialog.getByRole('button', { name: '取消', exact: true })).toBeFocused();
    await tabStaysInside(page, confirm.d.testid, 10);
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(courseRowMenu(page)).toBeFocused();
    await confirm.d.open(page);
    await expect(dialog).toBeVisible();
    await dialog.getByRole('button', { name: '取消', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await expect(courseRowMenu(page)).toBeFocused();
    await confirm.d.open(page);
    await expect(dialog).toBeVisible();
    await page.mouse.click(180, 8);
    await expect(dialog).toHaveCount(0);
    expect(courseDialogCalls.deleted).toBe(0);
  });
}

// The row's 更多 menu (shared components/ActionMenu.vue) stays inside the viewport. At 768x1024 it used to open downwards from a trigger in the middle of the page
// and run 300+px past the bottom edge (the flip rule only looked at a fixed 280px). Two fixtures: a one-row list (the last row sits in the middle of the page)
// and the six-row list scrolled to its last row. Every 字級, and the menu must be reachable: its last item can be scrolled to and clicked with the pointer.
const MENU_VIEWPORT = { width: 768, height: 1024 };
for (const size of ['standard', 'large']) {
  for (const fixture of [
    { name: 'one-row list', entry: courseDialogEntry(COURSE_DIALOGS.pause), ready: '歐陽子晴' },
    { name: 'six-row list', entry: COURSE_MGMT, ready: '林宥辰' },
  ]) {
    test(`layout guard: course-mgmt 更多 menu on the last row stays inside the viewport @tablet-768 text-size ${size} (${fixture.name})`, async ({ page }) => {
      await page.setViewportSize(MENU_VIEWPORT);
      await page.addInitScript((s) => {
        try { localStorage.setItem('alltrue_text_size', s); } catch { /* storage blocked */ }
        document.documentElement.setAttribute('data-text-size', s);
      }, size);
      await fixture.entry.mock(page);
      await page.goto(fixture.entry.url);
      await expect(page.locator('html')).toHaveAttribute('data-pilot-ready', '1', { timeout: 15_000 });
      await page.getByText(fixture.ready, { exact: true }).first().waitFor({ state: 'attached' });
      await page.waitForLoadState('networkidle');
      const trigger = page.locator('.course-row .action-menu-trigger').last();
      await trigger.scrollIntoViewIfNeeded();
      await trigger.click();
      const menu = page.getByRole('menu').first();
      await expect(menu).toBeVisible();
      await page.waitForTimeout(300);
      const box = await menu.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return { top: r.top, bottom: r.bottom, left: r.left, right: r.right, scrolls: el.scrollHeight > el.clientHeight + 1, overflowY: getComputedStyle(el).overflowY };
      });
      expect(box.top, 'the menu starts inside the viewport').toBeGreaterThanOrEqual(0);
      expect(box.bottom, 'the menu ends inside the viewport').toBeLessThanOrEqual(MENU_VIEWPORT.height);
      expect(box.left, 'the menu is not cut on the left').toBeGreaterThanOrEqual(0);
      expect(box.right, 'the menu is not cut on the right').toBeLessThanOrEqual(MENU_VIEWPORT.width);
      // a menu taller than the room scrolls inside itself, so its last item must be reachable by the pointer
      if (box.scrolls) expect(box.overflowY, 'a menu taller than its room scrolls inside itself').toBe('auto');
      const last = menu.getByRole('menuitem').last();
      await last.scrollIntoViewIfNeeded();
      const lastBox = await last.boundingBox();
      expect(lastBox.y + lastBox.height, 'the last item can be scrolled into the viewport').toBeLessThanOrEqual(MENU_VIEWPORT.height);
      expect(lastBox.y, 'the last item is below the menu top').toBeGreaterThanOrEqual(box.top);
      expect(await page.evaluate(() => document.documentElement.scrollWidth), 'the open menu does not widen the page').toBeLessThanOrEqual(MENU_VIEWPORT.width + 1);
    });
  }
}
