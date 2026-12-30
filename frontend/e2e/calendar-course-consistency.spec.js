// @ts-check
import { test, expect } from '@playwright/test';
import { latestReleaseVersionForRole } from '../src/lib/releaseNotes.js';
import { coursePaymentBadge, REPORT_STATUS_LABELS, sharedMonthlyBillForRow, shortPaymentLabel } from '../src/lib/courseMoneyState.js';
import { getNavigationGroups, sidebarMoreTrigger } from '../src/lib/navigationRegistry.js';
import { formatCourseRef, formatCoursePeriod } from '../src/lib/studentBillingRows.js';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { expectAmendedCoursePlanning, installCoursePlanningRead, readCoursePlanningWindow } from './fixtures/coursePlanningDetails.js';
import {
  BILLING_ACTION,
  expectedCoursePaymentActionLabel,
  expectCoursePaymentEntryOpensLedgerInPlace,
  recordCourseLists,
} from './fixtures/coursePaymentEntry.js';
import { recordLatestGetJson } from './fixtures/latestGetJson.js';
import { openPageFromSidebarSearch } from './fixtures/openPageFromSidebarSearch.js';
import {
  appOriginOf,
  installReadOnlyAppGuard,
  isKnownBlockedStatefulRead,
  isKnownPostRead,
  isKnownStatefulRead,
} from './fixtures/readOnlyAppGuard.js';
import {
  boundedSessionQuery, installLocalClassSessionReads, readBoundedMaterialized, readBoundedProjection, strictYmd,
} from './fixtures/classSessionReadResponder.js';
import { formatCalendarRange } from '../src/lib/calendarViewDisplay.js';
import { ymdInTaipei } from '../src/lib/sessionDates.js';
import {
  compareDrawnCards, describeDrawnCards, drawsServedSessions, orphanReschedules,
  countOrphanCards, orphanCardIdentity, readCalendarCourses,
} from './fixtures/calendarDrawnCards.js';

/**
 * Authenticated, read-only acceptance for the calendar/course-management parity
 * contract behind in-app #225/#226/#227.
 *
 * The workflow supplies a short-lived production director session obtained from
 * the existing Pi smoke-token path. No password is stored in this repository.
 */

const BASE = process.env.SMOKE_BASE_URL;
const REQUESTED_BRANCH_ID = Number(process.env.SMOKE_BRANCH_ID || 0);
const START = process.env.SMOKE_START_DATE || '2026-08-05';
const END = process.env.SMOKE_END_DATE || '2026-08-07';
const CALENDAR_NAV_LABEL = '班級行事曆';
const COURSE_NAV_LABEL = '課程查找';
const CALENDAR_PAGE_TITLE = '班級行事曆 / 課表';
const COURSE_PAGE_TITLE = '課程查找';
const LEARNING_NAV_LABEL = '學習評量';
const LEARNING_PAGE_TITLE = '學習評量表';
// #4102 (in-app 395/403/404) retired these billing labels; no billing view may show them again.
// The current source has no 等你確認 at all, so the short form cannot match today's wording.
const RETIRED_BILLING_LABELS = ['付款期間待確認', '等你確認收款', '家長說繳了，等你確認', '等你確認'];
// Opening 學習評量表 as a director backfills past records (LearningRecordsPage ensurePastRecords).
const LEARNING_ENSURE_PAST_PATH = '/api/v1/learning-records/ensure-past';
const DESKTOP = { name: 'desktop', width: 1440, height: 900 };
const MOBILE = { name: 'mobile', width: 390, height: 844 };
// Keep the returning-user fixture aligned with the same STAFF_UPDATES source
// that drives the production release nudge. A hard-coded version makes this
// read-only acceptance fail as soon as a newer staff update is published.
const CURRENT_STAFF_RELEASE = latestReleaseVersionForRole('director');

function readSession() {
  const encoded = process.env.SMOKE_DIRECTOR_SESSION_B64 || '';
  if (!encoded) return null;
  try {
    return JSON.parse(Buffer.from(encoded, 'base64').toString('utf8'));
  } catch {
    return null;
  }
}

const SESSION = readSession();
const AUTHORIZED_CAMPUSES = Array.isArray(SESSION?.user?.campuses)
  ? SESSION.user.campuses.map(Number).filter(Number.isInteger)
  : [];
const BRANCH_ID = REQUESTED_BRANCH_ID || AUTHORIZED_CAMPUSES[0] || 0;

function listFromPayload(payload) {
  if (Array.isArray(payload)) return payload;
  if (Array.isArray(payload?.data)) return payload.data;
  return [];
}

function ymd(value) {
  return String(value || '').slice(0, 10);
}

function valueOf(row, ...keys) {
  for (const key of keys) {
    if (row?.[key] !== undefined && row?.[key] !== null) return row[key];
  }
  return null;
}

// behindSheet: the billing panel is a modal sheet, which marks the page behind it aria-hidden. A heading checked while
// that panel is open is matched by role with hidden nodes included; toBeVisible still requires it to be drawn.
function pageHeading(page, label, { behindSheet = false } = {}) {
  const name = label.includes('行事曆') ? CALENDAR_PAGE_TITLE
    : label === LEARNING_NAV_LABEL ? LEARNING_PAGE_TITLE : COURSE_PAGE_TITLE;
  return page.getByRole('heading', { name, exact: true, includeHidden: behindSheet }).first();
}

async function getJson(request, path, token) {
  const response = await request.get(`${BASE}${path}`, {
    maxRedirects: 0,
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });
  expect(response.ok(), `${path} should return 2xx, got ${response.status()}`).toBeTruthy();
  return response.json();
}

async function navigate(page, label) {
  await dismissOverlays(page);
  const isMobile = (page.viewportSize()?.width || 0) <= 640;
  if (isMobile && label === CALENDAR_NAV_LABEL) {
    const bottomNav = page.locator('.mobile-bottom-nav');
    await expect(bottomNav).toBeVisible({ timeout: 15_000 });
    const bottomTab = bottomNav.locator('.mob-tab').filter({ hasText: '行事曆' }).first();
    await bottomTab.waitFor({ state: 'attached', timeout: 5_000 }).catch(() => {});
    if (await bottomTab.count()) {
      await expect(bottomTab).toBeVisible({ timeout: 15_000 });
      await bottomTab.click();
      await expect(bottomTab).toHaveClass(/active/, { timeout: 15_000 });
      return;
    }
    const more = bottomNav.getByRole('button', { name: /更多/ }).first();
    await expect(more).toBeVisible({ timeout: 15_000 });
    await more.click();
    const button = page.locator('.more-sheet.open').getByRole('button', { name: new RegExp(label) }).first();
    await expect(button).toBeVisible({ timeout: 15_000 });
    await button.click();
    await expect(page.locator('.more-sheet.open')).toHaveCount(0, { timeout: 15_000 });
    await expect(pageHeading(page, label)).toBeVisible({ timeout: 15_000 });
    return;
  }
  if (isMobile) {
    const more = page.locator('.mobile-bottom-nav').getByRole('button', { name: /更多/ }).first();
    await expect(more).toBeVisible({ timeout: 15_000 });
    await more.click();
    const button = page.locator('.more-sheet.open').getByRole('button', { name: new RegExp(label) }).first();
    await expect(button).toBeVisible({ timeout: 15_000 });
    await button.click();
    await expect(page.locator('.more-sheet.open')).toHaveCount(0, { timeout: 15_000 });
    await expect(pageHeading(page, label)).toBeVisible({ timeout: 15_000 });
    return;
  }
  const button = page.getByRole('button', { name: label, exact: false }).first();
  await expect(button).toBeVisible({ timeout: 15_000 });
  await button.click();
  await expect(button).toHaveClass(/active/, { timeout: 15_000 });
}

async function navigateSubjectUnits(page) {
  // 科目數統計 is a 報表與薪資 hub tab since #3866; search reaches it without the
  // hub's PIN-gated default tab (#4130).
  await openPageFromSidebarSearch(page, {
    role: SESSION?.user?.role || 'director',
    pageKey: 'subject-units',
    readySelector: '[data-guide="subject-units-header"]',
  });
}

function subjectUnitsPath(start, end, branchId) {
  const params = new URLSearchParams({ start, end, branch_id: String(branchId) });
  return `/api/v1/finance/subject-units/timeline?${params}`;
}

// #4130: each UI switch must be paired with the timeline response for exactly
// the range/campus it asked for. Matching "any 200 timeline response" let a
// wait resolve on a stale response from an earlier edit, and silently ignored a
// 403/5xx for the requested campus, so the wait hung until the 45s test limit
// without naming the step. The listener is attached before the action
// (Promise.all), the wait is bounded, and a non-200 answer fails at once.
const SUBJECT_UNITS_RESPONSE_TIMEOUT_MS = 15_000;

function isSubjectUnitsTimelineFor(url, { start, end, branchId }) {
  const parsed = new URL(url);
  return parsed.pathname.endsWith('/v1/finance/subject-units/timeline')
    && parsed.searchParams.get('start') === start
    && parsed.searchParams.get('end') === end
    && parsed.searchParams.get('branch_id') === String(branchId);
}

async function switchAndAwaitSubjectUnits(page, step, expected, action) {
  const label = `${step} (${expected.start}—${expected.end}, branch ${expected.branchId})`;
  const [response] = await Promise.all([
    page.waitForResponse(
      (candidate) => isSubjectUnitsTimelineFor(candidate.url(), expected),
      { timeout: SUBJECT_UNITS_RESPONSE_TIMEOUT_MS },
    ).catch((error) => {
      throw new Error(`${label}: the page sent no subject-units timeline request for this range/campus `
        + `within ${SUBJECT_UNITS_RESPONSE_TIMEOUT_MS}ms (${error?.name || 'Error'})`);
    }),
    action(),
  ]);
  expect(response.status(), `${label}: subject-units timeline returned HTTP ${response.status()}`).toBe(200);
  return response;
}

function displayedNumber(text) {
  return Number(String(text).replace('%', '').trim());
}

function displayedNumberAtTwoDecimals(value) {
  return Number(Number(value).toFixed(2));
}

function monthEndFor(value) {
  const [year, month] = String(value).slice(0, 7).split('-').map(Number);
  return new Date(Date.UTC(year, month, 0)).toISOString().slice(0, 10);
}

function subjectUnitsContributionTable(page) {
  return page.getByRole('table', { name: '老師分校科目數貢獻', exact: true });
}

async function assertSubjectUnitsRenderedAgainstApi(page, request, token, start, end, branchId) {
  const payload = await getJson(request, subjectUnitsPath(start, end, branchId), token);
  expect(payload.scope?.role).toBe('director');
  expect(payload.scope?.campus_ids).toContain(Number(branchId));
  expect(payload.teacher_contributions.length, `no teacher row for ${branchId} ${start}—${end}`).toBeGreaterThan(0);

  const rawDenominator = payload.teacher_contributions.reduce(
    (total, teacher) => total + Number(teacher.raw_subject_count || 0),
    0,
  );
  expect(rawDenominator).toBeGreaterThan(0);
  for (const teacher of payload.teacher_contributions) {
    expect(Number(teacher.campus_proportion_pct)).toBeCloseTo(
      (Number(teacher.raw_subject_count) / rawDenominator) * 100,
      4,
    );
  }

  const firstApiTeacher = payload.teacher_contributions[0];
  const row = subjectUnitsContributionTable(page).getByRole('row').filter({
    has: page.getByRole('rowheader', { name: firstApiTeacher.teacher_name, exact: true }),
  }).first();
  await expect(row).toBeVisible({ timeout: 15_000 });
  const cells = row.getByRole('cell');
  await expect(cells).toHaveCount(3);
  expect(displayedNumber(await cells.nth(0).innerText())).toBe(displayedNumberAtTwoDecimals(firstApiTeacher.raw_subject_count));
  expect(displayedNumber(await cells.nth(1).innerText())).toBe(displayedNumberAtTwoDecimals(firstApiTeacher.payroll_subject_count));
  expect(displayedNumber(await cells.nth(2).innerText())).toBe(displayedNumberAtTwoDecimals(firstApiTeacher.campus_proportion_pct));

  return { payload, rawDenominator };
}

async function assertResponsive(page, label) {
  const title = pageHeading(page, label);
  await expect(title).toBeVisible({ timeout: 15_000 });
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
  expect(overflow, `${label} has horizontal overflow`).toBeFalsy();
  if ((page.viewportSize()?.width || 0) <= 640) {
    const overlaps = await page.evaluate(() => {
      const guide = document.querySelector('.global-guide-btn')?.getBoundingClientRect();
      const nav = document.querySelector('.mobile-bottom-nav')?.getBoundingClientRect();
      if (!guide || !nav) return false;
      return guide.left < nav.right && guide.right > nav.left && guide.top < nav.bottom && guide.bottom > nav.top;
    });
    expect(overlaps, `${label} guide control overlaps mobile bottom nav`).toBeFalsy();
  }
}

// The controlled account is a returning director: it has acknowledged the
// current staff release and seen the intro, so neither an unrelated release
// prompt nor the first-login animation races the acceptance target, while
// production auth, routing, data loading and responsive layout still run.
async function primeDirectorSession(page) {
  await page.addInitScript(({ session, branch, releaseVersion }) => {
    localStorage.setItem('alltrue_session', JSON.stringify(session));
    localStorage.setItem('app_branch', String(branch));
    localStorage.setItem('alltrue_release_notes_seen', releaseVersion);
    sessionStorage.setItem('alltrue_brand_intro_seen_token', String(session.access_token || ''));
  }, { session: SESSION, branch: BRANCH_ID, releaseVersion: CURRENT_STAFF_RELEASE });
}

async function openDirectorApp(page, viewport) {
  await page.setViewportSize({ width: viewport.width, height: viewport.height });
  await primeDirectorSession(page);
  await page.goto('/');
  await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });
}

// Production may lack the case a check needs (no deactivated teacher, no
// binding, ...). The check is then skipped and recorded, so the run reads
// "precondition absent" for it (acceptance-report-gate prints the note)
// instead of reporting it as verified.
function notePreconditionAbsent(name) {
  const info = test.info();
  if (info.project.metadata.calendarCourseFixture) throw new Error(`synthetic case is missing: ${name}`);
  info.annotations.push({ type: 'precondition-absent', description: name });
}

// How many live cases a check compared; a name and a number, never page text.
function noteCoverage(name, count) {
  test.info().annotations.push({ type: 'coverage', description: `${name}=${count}` });
}

// A failed course-list load must fail the test, never read as missing production data.
async function expectCourseListLoaded(page, courses) {
  await expect(page.locator('.course-list-skeleton')).toHaveCount(0, { timeout: 20_000 });
  await expect(page.getByTestId('course-list-refresh-failed'), '課程查找 course list loads').toHaveCount(0);
  await expect.poll(() => courses().length, { message: '課程查找 loaded a non-empty course list' }).toBeGreaterThan(0);
}

// User-entered free text on the checked views: a payment note (收款紀錄 備註) may quote any
// wording, so it is left out. Everything else on the view is app wording and stays checked:
// the #4102 labels render in tabs, reminders, page descriptions, status chips and badges,
// card labels, hints and headers, which share no hook a positive selector could rely on.
const FREE_TEXT_SELECTORS = '.acct-sub--note';

async function expectNoRetiredBillingLabels(locator, where) {
  const text = await locator.evaluate((root, freeText) => {
    let visible = root.innerText;
    for (const node of root.querySelectorAll(freeText)) visible = visible.replace(node.innerText, '\n');
    return visible;
  }, FREE_TEXT_SELECTORS);
  for (const label of RETIRED_BILLING_LABELS) {
    expect(text.includes(label), `${where} shows the retired label ${label}`).toBe(false);
  }
}

// Enforce the read-only contract in the browser, like the other production
// acceptance specs: no unsafe HTTP method from any page may reach any origin.
// See fixtures/readOnlyAppGuard.js: app adoption POST telemetry and this spec's
// well-formed transaction-only Sentry envelopes are answered locally with 204.
// Every other HTTP write is aborted before its first hop and fails afterEach. Reads on
// every origin pass through. The route is installed on the
// browser context so popup pages are guarded too.
const APP_ORIGIN = appOriginOf(BASE);
let blockedHttpWrites = [];
// Requests a test expects its pages to send on their own. The guard still aborts them before the
// first hop; they are counted instead of failing the test. Every other blocked request still fails.
// Opt in only where no assertion needs the response: 課程查找 and 學習評量表 load session dates with a
// known POST read (readOnlyAppGuard KNOWN_POST_READ_PATHS), so a blocked one leaves that data unloaded.
let countKnownPostReads = false;
let expectedAbortedPosts = new Set();

function countBlockedKnownPostReads() {
  countKnownPostReads = true;
}

function expectAbortedPost(path) {
  expectedAbortedPosts.add(path);
}

const isExpectedAbort = (write) => (countKnownPostReads && isKnownPostRead(APP_ORIGIN, write))
  || (write.method === 'POST' && write.origin === APP_ORIGIN && expectedAbortedPosts.has(write.path));

// #5175: the guard also aborts GET /class-sessions and /class-sessions/projection, because a one-day
// window makes the server create class sessions, and the director dashboard sends that read after
// every login. fixtures/classSessionReadResponder.js answers these reads in the browser instead:
// the list with an empty list, the projection with the rows a test loaded (serveProjection) or with
// an empty projection. No test here may rely on class-session data it did not supply that way.
// afterEach requires every observed read to be answered locally or blocked; none reaches the app.
let classSessionReads = { answered: [], serveProjection() {} };
let attemptedClassSessionReads = 0;

// Live sessions per day of the loaded projection: what the calendar must draw.
function liveSessionCountsByDate(sessions) {
  const counts = new Map();
  for (const row of sessions) {
    if (['cancelled', 'voided'].includes(String(valueOf(row, 'status', 'Status') || '').toLowerCase())) continue;
    const date = ymd(valueOf(row, 'session_date', 'SessionDate'));
    if (date >= START && date <= END) counts.set(date, (counts.get(date) || 0) + 1);
  }
  return counts;
}

async function showCalendarDate(page, dateInput, date) {
  await dateInput.fill(date);
  await dateInput.dispatchEvent('change');
  await expect(dateInput).toHaveValue(date);
  // Positive signal that the view itself moved to the target day: its header states the displayed range
  // (headerRangeLabel, SmartCalendar.vue). The load a jump starts raises .calendar-loading-overlay in the same
  // render, so the overlay check below cannot pass before that load began. An in-window jump starts no load.
  // (The class awaited here before, .calendar-loading-bar, exists only in a stylesheet and passed at once, #5178.)
  await expect(page.locator('[aria-live="polite"]').filter({ hasText: ` · ${formatCalendarRange(date, date)} · ` }))
    .toBeVisible({ timeout: 20_000 });
  await expect(page.locator('.calendar-loading-overlay')).toHaveCount(0, { timeout: 20_000 });
}

test.describe('production acceptance — calendar/course parity', () => {
  test.skip(!BASE || !SESSION?.access_token || !SESSION?.user?.id,
    'missing controlled production director session');

  // Service workers could send requests that bypass context.route.
  test.use({ serviceWorkers: 'block' });

  test.beforeEach(async ({ context }) => {
    blockedHttpWrites = await installReadOnlyAppGuard(context, APP_ORIGIN, { allowTransactionTelemetry: true });
    // After the guard, so it runs first; what it does not answer falls back to the guard.
    classSessionReads = await installLocalClassSessionReads(context, APP_ORIGIN);
    attemptedClassSessionReads = 0;
    context.on('request', (request) => {
      if (isKnownStatefulRead(APP_ORIGIN, request.method(), request.url())) attemptedClassSessionReads += 1;
    });
    countKnownPostReads = false;
    expectedAbortedPosts = new Set();
  });

  test.afterEach(async () => {
    for (const [type, count] of Object.entries(blockedHttpWrites.telemetryCounts || {})) {
      if (count > 0) noteCoverage(`sentry_${type}`, count);
    }
    const expected = blockedHttpWrites.filter(isExpectedAbort);
    if (expected.length > 0) noteCoverage('expected_aborted_posts', expected.length);
    if (classSessionReads.answered.length > 0) noteCoverage('local_class_session_reads', classSessionReads.answered.length);
    expect(blockedHttpWrites.filter((write) => !expected.includes(write)),
      'read-only acceptance must not send HTTP writes to any origin').toEqual([]);
    // A read counted here but neither answered locally nor blocked went to the app.
    await expect.poll(() => classSessionReads.answered.length
      + blockedHttpWrites.filter((write) => isKnownBlockedStatefulRead(APP_ORIGIN, write)).length, {
      timeout: 5_000, message: 'every class-session read the browser sent was answered locally or blocked',
    }).toBe(attemptedClassSessionReads);
  });

  for (const viewport of [
    { name: 'desktop', width: 1440, height: 900 },
    { name: 'mobile', width: 390, height: 844 },
  ]) {
    test(`director ${viewport.name}: calendar and course management agree`, async ({ page, request }) => {
      // Ends on 課程查找, whose session-dates read would otherwise fail the run only when it fires in time.
      countBlockedKnownPostReads();
      await page.setViewportSize({ width: viewport.width, height: viewport.height });

      const token = SESSION.access_token;
      const scope = { branchId: BRANCH_ID, start: START, end: END };
      const params = boundedSessionQuery(scope);
      params.set('per_page', '2000');
      const readCoursePage = page => getJson(request, '/api/v1/student-classes?' + params + '&page=' + page, token);
      const [coursesPayload, schedulesPayload, projectionPayload, stored] = await Promise.all([
        readCoursePage(1),
        getJson(request, `/api/v1/schedules?${params}`, token),
        readBoundedProjection(request, APP_ORIGIN, scope, token),
        readBoundedMaterialized(request, APP_ORIGIN, scope, token),
      ]);

      const schedules = listFromPayload(schedulesPayload);
      if (Array.isArray(schedulesPayload) ? schedules.length >= 5000
        : !Array.isArray(schedulesPayload?.data) || schedulesPayload.last_page !== 1 || schedulesPayload.total !== schedules.length) {
        throw new Error('Schedule list is incomplete for the checked window');
      }
      const sessions = listFromPayload(projectionPayload);
      expect(projectionPayload.api_kind).toBe('projection');
      expect(projectionPayload.completeness).toBe('full');
      // The calendar below is drawn from these rows: its own projection reads are answered with them.
      classSessionReads.serveProjection({ branchId: BRANCH_ID, start: START, end: END, payload: projectionPayload });

      const projectedIds = new Set(sessions.map(row => row.id));
      const courses = await readCalendarCourses(coursesPayload, readCoursePage, [
        ...schedules.filter(row => row.original_schedule_id && row.student_course_id && row.status === 'scheduled')
          .map(row => row.student_course_id),
        ...stored.filter(row => !projectedIds.has(row.id)).map(row => row.student_class_id),
      ]);
      const orphanTargets = orphanReschedules(schedules, stored, sessions, ymdInTaipei(), courses);
      for (const target of orphanTargets) {
        const date = strictYmd(target.schedule_date);
        if (!date || date < START || date > END) throw new Error('Invalid reschedule target date');
      }

      await primeDirectorSession(page);

      const pageErrors = [];
      page.on('pageerror', (error) => pageErrors.push(String(error)));
      await page.goto('/');
      await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });

      await navigate(page, CALENDAR_NAV_LABEL);
      await assertResponsive(page, CALENDAR_NAV_LABEL);

      // Force the reported 2026-08-05—08-07 window instead of relying on the
      // runner's current week. The input's change handler triggers the real SPA
      // reload path used by an operator.
      const dateInput = page.locator('input.jump-date-input');
      await expect(dateInput).toBeVisible({ timeout: 15_000 });

      // The orphan rows may remain in the read-only schedules API as historical
      // evidence; they must not become visible cards. Match by student/subject
      // on the exact reported date, while the API invariant above proves the
      // stronger course-id + date + time identity.
      const orphanDates = [...new Set(orphanTargets.map(row => row.schedule_date))];
      const calendarCards = page.locator('.course-block');
      if (test.info().project.metadata.calendarCourseFixture) {
        expect(orphanDates, 'synthetic data must exercise the orphan schedule assertion').toHaveLength(1);
      }

      // The calendar must show the checked window with its sessions. Without this, the orphan check
      // below passes on a calendar that received nothing (the state of this test after #5147).
      const liveByDate = liveSessionCountsByDate(sessions);
      const [busiestDate, busiestCount] = [...liveByDate.entries()].sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]))[0] || [];
      if (!busiestDate) {
        notePreconditionAbsent('materialized_sessions_in_window');
      } else {
        await showCalendarDate(page, dateInput, busiestDate);
        const servedForDate = () => classSessionReads.answered.filter((read) => read.kind === 'projection'
          && read.rows > 0 && read.start <= busiestDate && read.end >= busiestDate).length;
        await expect.poll(servedForDate, {
          timeout: 20_000, message: 'the calendar loaded the projection for the checked day',
        }).toBeGreaterThan(0);
        // Courses and schedules still come from production after the local projection answer, so wait for
        // the state an operator sees: cards that name this date, time and student.
        const drawnLabels = () => calendarCards.evaluateAll((cards) => cards
          .map((card) => card.getAttribute('aria-label') || ''));
        let lastDrawn = null;
        await expect.poll(async () => {
          lastDrawn = compareDrawnCards(await drawnLabels(), sessions, busiestDate);
          return drawsServedSessions(lastDrawn) ? 'drawn' : describeDrawnCards(lastDrawn);
        }, {
          timeout: 20_000, message: `the calendar draws the sessions served for ${busiestDate} and nothing else`,
        }).toBe('drawn');
        if (test.info().project.metadata.calendarCourseFixture) {
          // Positive control: this matcher must find the same student's real lesson on the other day.
          const target = orphanTargets[0];
          const live = sessions.find(row => row.student_class_id === target.student_course_id && row.session_date === busiestDate);
          const probe = orphanCardIdentity({ ...target, schedule_date: busiestDate, start_time: live.start_time }, courses);
          expect(await calendarCards.evaluateAll(countOrphanCards, probe)).toBeGreaterThan(0);
        }
        // Recurrence/schedule-only cards are legitimate; the number shows in the run's coverage annotations.
        noteCoverage('calendar_cards_without_served_session', lastDrawn.phantom.length);
        noteCoverage('calendar_day_sessions', busiestCount);
      }

      for (const targetDate of orphanDates) {
        await showCalendarDate(page, dateInput, targetDate);

        for (const row of orphanTargets.filter(candidate => candidate.schedule_date === targetDate)) {
          const count = await calendarCards.evaluateAll(countOrphanCards, orphanCardIdentity(row, courses));
          expect(count, 'an orphan reschedule was drawn on ' + targetDate).toBe(0);
        }
      }

      await navigate(page, COURSE_NAV_LABEL);
      await assertResponsive(page, COURSE_NAV_LABEL);
      expect(pageErrors, `production page errors (${viewport.name}):\n${pageErrors.join('\n')}`).toEqual([]);

      await test.info().attach(`consistency-${viewport.name}.json`, {
        body: JSON.stringify({
          branch_id: BRANCH_ID,
          start: START,
          end: END,
          course_count: courses.size,
          schedule_count: schedules.length,
          materialized_session_count: stored.length,
          served_session_count: sessions.length,
          orphan_target_count: orphanTargets.length,
          orphan_target_ids: orphanTargets.map((row) => valueOf(row, 'id')).filter(Boolean),
        }, null, 2),
        contentType: 'application/json',
      });
    });
  }

  test('director: 科目數統計的分校占比與 API、分校及期間切換一致', async ({ page, request }) => {
    test.skip(!BASE || !SESSION?.access_token || !SESSION?.user?.id,
      'missing controlled production director session');
    await page.setViewportSize({ width: 1440, height: 900 });
    const token = SESSION.access_token;

    await primeDirectorSession(page);
    await page.goto('/');
    await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });
    await navigateSubjectUnits(page);

    const branchSelect = page.locator('[data-guide="subject-units-header"] select').first();
    await expect(branchSelect).toBeVisible({ timeout: 15_000 });
    const branchIds = await branchSelect.locator('option').evaluateAll((options) => options
      .map((option) => option.value)
      .filter((value) => value !== 'all'));
    expect(branchIds.length, 'director session must expose at least two campuses for the campus-switch check').toBeGreaterThan(1);

    const initialBranch = branchIds.includes(String(BRANCH_ID)) ? String(BRANCH_ID) : branchIds[0];
    // Only switch when the value differs: re-selecting the current campus is
    // not a switch, and its response would be indistinguishable from the next one.
    if (await branchSelect.inputValue() !== initialBranch) {
      await branchSelect.selectOption(initialBranch);
    }
    const periodStart = START;
    const periodEnd = END;
    const dateInputs = page.locator('[data-guide="subject-units-header"] input[type="date"]');
    await expect(dateInputs).toHaveCount(2);
    // fill() on a date input already dispatches input + change, and every change
    // refetches; an extra dispatchEvent('change') only queued a duplicate request.
    await dateInputs.nth(0).fill(periodStart);
    await switchAndAwaitSubjectUnits(page, 'initial period',
      { start: periodStart, end: periodEnd, branchId: initialBranch },
      () => dateInputs.nth(1).fill(periodEnd));
    const initial = await assertSubjectUnitsRenderedAgainstApi(page, request, token, periodStart, periodEnd, initialBranch);

    const contributionTable = subjectUnitsContributionTable(page);
    const rawSort = contributionTable.getByRole('button', { name: /原始科目數/ });
    const rawCells = contributionTable.locator('tbody td:first-of-type');
    const expectedRaw = initial.payload.teacher_contributions
      .map(({ raw_subject_count }) => displayedNumberAtTwoDecimals(raw_subject_count))
      .sort((a, b) => a - b);
    await expect(rawSort).toBeVisible();
    await rawSort.click();
    expect((await rawCells.allTextContents()).map(displayedNumber)).toEqual(expectedRaw);
    await rawSort.click();
    expect((await rawCells.allTextContents()).map(displayedNumber)).toEqual([...expectedRaw].reverse());

    const switchedBranch = branchIds.find((branchId) => branchId !== initialBranch);
    await switchAndAwaitSubjectUnits(page, 'campus switch',
      { start: periodStart, end: periodEnd, branchId: switchedBranch },
      () => branchSelect.selectOption(switchedBranch));
    const switchedCampus = await assertSubjectUnitsRenderedAgainstApi(page, request, token, periodStart, periodEnd, switchedBranch);

    const widerStart = `${periodStart.slice(0, 7)}-01`;
    const widerEnd = monthEndFor(periodStart);
    expect(`${widerStart}..${widerEnd}`, 'period switch must change the range (SMOKE_START_DATE..SMOKE_END_DATE already spans the whole month)')
      .not.toBe(`${periodStart}..${periodEnd}`);
    await dateInputs.nth(0).fill(widerStart);
    await switchAndAwaitSubjectUnits(page, 'period switch',
      { start: widerStart, end: widerEnd, branchId: switchedBranch },
      () => dateInputs.nth(1).fill(widerEnd));
    const switchedPeriod = await assertSubjectUnitsRenderedAgainstApi(page, request, token, widerStart, widerEnd, switchedBranch);

    expect(switchedCampus.rawDenominator).not.toBe(initial.rawDenominator);
    expect(switchedPeriod.rawDenominator).not.toBe(switchedCampus.rawDenominator);
  });

  for (const viewport of [
    { name: 'desktop', width: 1440, height: 900 },
    { name: 'mobile', width: 390, height: 844 },
  ]) {
    test(`director ${viewport.name}: 課程付款狀態與帳務入口分開且可操作`, async ({ page }) => {
    test.skip(!BASE || !SESSION?.access_token || !SESSION?.user?.id,
      'missing controlled production director session');
    countBlockedKnownPostReads();
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await primeDirectorSession(page);
    await page.goto('/');
    await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });
    const courses = recordCourseLists(page);
    await navigate(page, COURSE_NAV_LABEL);
    await expect(pageHeading(page, COURSE_NAV_LABEL)).toBeVisible({ timeout: 15_000 });

    // The row's state is unknown here: any action is accepted to find a row, then the
    // helper checks the clicked label against the clicked course's payment state.
    await expectCoursePaymentEntryOpensLedgerInPlace(page, { pageHeading: pageHeading(page, COURSE_NAV_LABEL, { behindSheet: true }), courses });
  });
  }

  for (const viewport of [
    { name: 'desktop', width: 1440, height: 900 },
    { name: 'mobile', width: 390, height: 844 },
  ]) {
    test(`director ${viewport.name}: contracted four-session detail explains two unarranged sessions`, async ({ page, request }) => {
      test.skip(!BASE || !SESSION?.access_token || !SESSION?.user?.id,
        'missing controlled production director session');
      test.skip(BRANCH_ID !== 9, 'the reported unarranged-session course is scoped to campus 9');
      expect(AUTHORIZED_CAMPUSES).toContain(BRANCH_ID);
      // Before the student search, the initial page may contain only other courses.
      countBlockedKnownPostReads();
      await page.setViewportSize({ width: viewport.width, height: viewport.height });
      const token = SESSION.access_token;
      const coursesPayload = await getJson(
        request,
        `/api/v1/student-classes?branch_id=${BRANCH_ID}&per_page=2000`,
        token,
      );
      const matches = listFromPayload(coursesPayload).filter((course) => (
        Number(valueOf(course, 'SessionCount', 'session_count', 'sessions_purchased')) === 4
        && Number(valueOf(course, 'UsedSessions', 'used_sessions')) === 2
        && Number(valueOf(course, 'RemainingSessions', 'remaining_sessions')) === 2
        && String(valueOf(course, 'subject_name', 'subject') || '') === '數學'
        && String(valueOf(course, 'class_type', 'ClassType') || '') === 'one_on_two'
        && String(valueOf(course, 'start_time', 'StartTime') || '').slice(0, 5) === '17:00'
        && String(valueOf(course, 'end_time', 'EndTime') || '').slice(0, 5) === '19:00'
        && String(valueOf(course, 'closed_reason') || '') === 'contract_amended'
      ));
      expect(matches, 'the reported 4 purchased / 2 attended / 2 unarranged course must be unique').toHaveLength(1);
      const target = matches[0];
      const studentName = String(valueOf(target, 'student_name') || target?.student?.name || '').trim();
      const subjectName = String(valueOf(target, 'subject_name', 'subject') || '').trim();
      expect(studentName).not.toBe('');
      expect(subjectName).not.toBe('');

      const courseId = Number(valueOf(target, 'id', 'ID'));
      expect(Number.isSafeInteger(courseId) && courseId > 0).toBe(true);
      const { served, limits } = await installCoursePlanningRead(page, APP_ORIGIN, {
        branchId: BRANCH_ID,
        courseId,
        readWindow: (window) => readCoursePlanningWindow(request, APP_ORIGIN, window, token),
      });

      await primeDirectorSession(page);
      await page.goto('/');
      await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });
      await navigate(page, COURSE_NAV_LABEL);

      const studentFilter = page.locator('#course-filter-student');
      await studentFilter.fill(studentName);
      await expect(page.locator('.course-list-skeleton')).toHaveCount(0, { timeout: 20_000 });
      const group = page.locator('.student-group-card').filter({ hasText: studentName }).first();
      await expect(group).toBeVisible({ timeout: 20_000 });
      const toggle = group.locator('.student-group-toggle');
      if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
      const row = group.locator(`.course-row[data-contract-id="${courseId}"]`);
      await expect(row).toBeVisible({ timeout: 15_000 });
      await expect(row).toContainText(subjectName);
      await expectAmendedCoursePlanning(page, group, row, { mobile: viewport.name === 'mobile' });
      expect(served.some((count) => count >= 2), 'selected course must receive its real dated rows').toBe(true);
      expect(limits, 'course planning acceptance stayed within the read budget').toEqual([]);
      if (test.info().project.metadata.calendarCourseFixture) {
        expect(blockedHttpWrites.some((request) => isKnownPostRead(APP_ORIGIN, request)),
          'the initial list omits the target and its POST read must be blocked locally').toBe(true);
      }
    });
  }

  // ── Affected-path evidence for in-app reports whose fix is in production ──
  // Each test asserts what its fix changed. Missing production data is recorded
  // with notePreconditionAbsent and only that assertion is skipped.

  test('director desktop: in-app 390 側欄入口與面板標題都叫「搜尋」', async ({ page }) => {
    await openDirectorApp(page, DESKTOP);
    // #4090: every director group is primary, so the panel holds only global search and is named 搜尋.
    const role = SESSION?.user?.role || 'director';
    expect(sidebarMoreTrigger(getNavigationGroups(role)).label, `${role} sidebar trigger in the shipped registry`).toBe('搜尋');
    await dismissOverlays(page);
    const trigger = page.locator('nav.sidebar-nav .sidebar-more-trigger').first();
    await expect(trigger, 'sidebar search trigger').toBeVisible({ timeout: 15_000 });
    await expect(trigger.locator('.nav-label')).toHaveText('搜尋');
    await expect(trigger).toHaveAttribute('aria-label', '搜尋');
    await expect(trigger).not.toContainText('更多功能');
    await trigger.click();
    const panel = page.locator('.sidebar-more-panel');
    await expect(panel, 'sidebar search panel').toBeVisible({ timeout: 15_000 });
    await expect(panel.locator('#sidebar-more-title')).toHaveText('搜尋');
    await expect(panel.getByRole('button', { name: '關閉搜尋', exact: true })).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(panel, 'search panel closes').toHaveCount(0);
  });

  // Keep the title stable for the production acceptance report manifest.
  test('director desktop: in-app 395/403 帳務中心應收分頁用新標籤，不再出現舊字樣', async ({ page }) => {
    test.setTimeout(90_000);
    await openDirectorApp(page, DESKTOP);
    await openPageFromSidebarSearch(page, {
      role: SESSION?.user?.role || 'director',
      pageKey: 'tuition-collect',
      readySelector: '[data-guide="tuition-header"]',
    });
    const center = page.locator('.tc-page');
    const bills = center.locator('#tuition-accounting-panel-students');
    await expect(bills.getByTestId('bill-search')).toBeVisible({ timeout: 20_000 });
    await expect(bills.getByTestId('bill-error')).toHaveCount(0);
    // #5464 folded the separate receivables queue into the canonical bill list.
    await expect(center.getByTestId('tc-reminder-receivables')).toHaveCount(0);
    for (const [key, label] of [
      ['todo', '要處理'], ['confirm', REPORT_STATUS_LABELS.pending], ['owing', '未繳'],
      ['issue', '要開帳單'], ['review', '需核對'],
    ]) {
      await expect(bills.getByTestId(`bill-filter-${key}`)).toContainText(label);
    }
    const confirm = bills.getByTestId('bill-filter-confirm');
    await confirm.click();
    await expect(confirm).toHaveAttribute('aria-pressed', 'true');
    await expectNoRetiredBillingLabels(center, '帳務中心 帳單與收款');

    await page.locator('#tuition-accounting-tab-monthly').click();
    const monthly = page.locator('#tuition-accounting-panel-monthly .monthly-review');
    await expect(monthly, '月結要核對').toBeVisible({ timeout: 15_000 });
    await expect(monthly.getByTestId('monthly-review-loading')).toHaveCount(0, { timeout: 20_000 });
    await expect(monthly.getByText('無法載入月結待核對課程', { exact: true }), '月結要核對 loads').toHaveCount(0);
    await expectNoRetiredBillingLabels(center, '帳務中心 月結要核對');

    // 已結清 first: in-app #480 hides the reminder bar (and its 已結清 button) on 收款紀錄 / 代收代付.
    for (const view of [
      { open: () => page.getByTestId('tc-reminder-settled').click(), path: '/api/v1/accounting/settled-courses', panel: page.locator('#tuition-accounting-panel-settled'), where: '已結清', failed: '已結清課程載入失敗' },
      {
        open: async () => {
          await center.getByRole('tab', { name: '帳單與收款', exact: true }).click();
          await center.getByRole('tab', { name: '收款紀錄', exact: true }).click();
        },
        path: '/api/v1/accounting/payments', panel: center.getByRole('tabpanel', { name: '收款紀錄', exact: true }), where: '收款紀錄', failed: '收據紀錄載入失敗',
      },
    ]) {
      const loaded = page.waitForResponse((response) => new URL(response.url()).pathname === view.path
        && response.request().method() === 'GET', { timeout: 20_000 });
      await view.open();
      expect((await loaded).status(), `帳務中心 ${view.where} loads`).toBe(200);
      const panel = view.panel;
      await expect(panel).toBeVisible({ timeout: 15_000 });
      await expect(panel.getByTestId('at-skeleton')).toHaveCount(0, { timeout: 15_000 });
      await expect(panel.getByText(view.failed, { exact: true }), `帳務中心 ${view.where} shows no load error`).toHaveCount(0);
      await expectNoRetiredBillingLabels(center, `帳務中心 ${view.where}`);
    }
  });

  for (const viewport of [DESKTOP, MOBILE]) {
    test(`director ${viewport.name}: in-app 396 帳務入口開啟的合約卡被標示、捲到眼前並顯示課程編號`, async ({ page }) => {
      countBlockedKnownPostReads();
      await openDirectorApp(page, viewport);
      const courses = recordCourseLists(page);
      await navigate(page, COURSE_NAV_LABEL);
      const heading = pageHeading(page, COURSE_NAV_LABEL);
      await expect(heading).toBeVisible({ timeout: 15_000 });
      await expectCourseListLoaded(page, courses);
      const actionCells = page.locator('.payment-status-and-action');
      const paymentActionRows = (await actionCells.evaluateAll((cells) => cells.map((cell) => Number(cell.getAttribute('data-course-id')))))
        .map((id) => courses().find((candidate) => Number(candidate?.id ?? candidate?.ID) === id))
        .filter((course) => course && expectedCoursePaymentActionLabel(course));
      if (paymentActionRows.length === 0) {
        notePreconditionAbsent('course_row_payment_action');
        return;
      }
      // Prefer a row whose next action is 在這裡看帳務 and check the row offers it once. (The duplicate on
      // 帳務資料 rows, fixed by #4125, is checked in the in-app 404 test.)
      const actionLabel = paymentActionRows.some((course) => expectedCoursePaymentActionLabel(course) === BILLING_ACTION)
        ? BILLING_ACTION : undefined;
      if (!actionLabel) notePreconditionAbsent('course_row_billing_action');
      const { ledger, studentClassId, sheet } = await expectCoursePaymentEntryOpensLedgerInPlace(page, {
        pageHeading: pageHeading(page, COURSE_NAV_LABEL, { behindSheet: true }), courses, actionLabel,
      });
      if (sheet) { // 登記收款 / 補登收款 open the side sheet, not the ledger (#4659 step 3)
        await page.keyboard.press('Escape');
        await expect(sheet, 'payment sheet closes on Esc').toHaveCount(0);
        return;
      }

      const card = ledger.getByTestId(`contract-card-${studentClassId}`);
      await expect(card, 'the opened course has a contract card').toHaveCount(1);
      await expect(card).toHaveClass(/(^|\s)contract--focused(\s|$)/);
      await expect(ledger.locator('.contract--focused'), 'only the opened course is marked').toHaveCount(1);
      await expect(card.getByTestId('contract-ref')).toHaveText(formatCourseRef(studentClassId));
      await expect(card, 'the opened contract is scrolled into view').toBeInViewport();
      const order = await ledger.locator('[data-testid^="contract-card-"]')
        .evaluateAll((cards) => cards.map((element) => element.getAttribute('data-testid')));
      noteCoverage('contract_cards', order.length);
      // #4120 scrolls only when the opened card is not already first; otherwise "in view" proves less.
      if (order.indexOf(`contract-card-${studentClassId}`) < 1) notePreconditionAbsent('opened_contract_below_first');
      await ledger.getByRole('button', { name: '關閉學生帳務', exact: true }).click();
      await expect(ledger, 'billing panel closes').toHaveCount(0);
    });
  }

  test('director desktop: in-app 404 課程查找帳務資料每份合約顯示期間與付款狀態', async ({ page }) => {
    test.setTimeout(90_000);
    countBlockedKnownPostReads();
    // Observe reads already made by the page. This acceptance must not issue extra billing requests.
    const billingResponses = new Map();
    page.on('response', (response) => {
      const url = new URL(response.url());
      if (url.origin !== APP_ORIGIN || response.request().method() !== 'GET') return;
      const invoiceId = /^\/api\/v1\/student-classes\/(\d+)\/invoices$/.exec(url.pathname)?.[1];
      const courseId = url.searchParams.get('student_class_id');
      const key = invoiceId ? `invoices:${invoiceId}`
        : url.pathname === '/api/v1/payment-reports' ? `reports:${courseId}`
        : url.pathname === '/api/v1/accounting/ledger' ? `ledger:${courseId}` : null;
      if (key) billingResponses.set(key, response.json().catch(() => ({})).then(body => ({ body, ok: response.ok() })));
    });
    async function readBilling(kind, id) {
      const read = billingResponses.get(`${kind}:${id}`);
      expect(read, `course ${id} ${kind} request was observed`).toBeDefined();
      return await read;
    }
    await openDirectorApp(page, DESKTOP);
    const courses = recordCourseLists(page);
    await navigate(page, COURSE_NAV_LABEL);
    await expect(pageHeading(page, COURSE_NAV_LABEL)).toBeVisible({ timeout: 15_000 });
    await expectCourseListLoaded(page, courses);
    const groups = page.locator('.student-group-card');
    const groupCount = Math.min(await groups.count(), 3);
    let checkedRows = 0;
    let sharedRows = 0;
    let estimateRows = 0;
    for (let index = 0; index < groupCount; index += 1) {
      const group = groups.nth(index);
      await group.getByTestId('student-tab-billing').click();
      const billing = group.locator('.student-billing-wrap');
      await expect(billing, '帳務資料').toBeVisible({ timeout: 15_000 });
      await expect(billing.getByText('載入帳務中…')).toHaveCount(0, { timeout: 20_000 });
      await expect(billing.locator('.student-billing-error'), '帳務資料 loads').toHaveCount(0);
      // #4102 relabelled this view as well.
      await expectNoRetiredBillingLabels(billing, '課程查找 帳務資料');
      // Every course row, found without the #4101 cell so a revert fails instead of reading as no rows.
      // The empty-state row is one colspan cell.
      const rows = billing.locator('table.student-billing-table > tbody > tr').filter({ hasNot: page.locator('td[colspan]') });
      const displayed = [];
      for (const row of await rows.all()) {
        const period = row.getByTestId('billing-contract-period');
        await expect(period, 'each course row shows its contract and period').toHaveCount(1);
        const ref = (await period.locator('div').first().innerText()).trim();
        const id = Number(/^課程 (\d{6,})$/.exec(ref)?.[1] || 0);
        expect(id, 'contract reference 課程 000123').toBeGreaterThan(0);
        expect(ref).toBe(formatCourseRef(id));
        const course = courses().find((candidate) => Number(candidate?.id ?? candidate?.ID) === id);
        expect(course, `course ${id} is in the list 課程查找 loaded`).toBeTruthy();
        await expect(period.getByTestId('billing-contract-period-range'), `course ${id} period`)
          .toHaveText(formatCoursePeriod(course?.first_class_date || course?.StartDate, course?.end_date || course?.EndDate));
        const [invoiceRead, reportRead] = await Promise.all([readBilling('invoices', id), readBilling('reports', id)]);
        const invoices = Array.isArray(invoiceRead.body?.invoices) ? invoiceRead.body.invoices : [];
        const reports = Array.isArray(reportRead.body?.data) ? reportRead.body.data : [];
        displayed.push({ row, id, course, invoices, reports,
          invoicesKnown: invoiceRead.ok && Array.isArray(invoiceRead.body?.invoices),
          reportsKnown: reportRead.ok && Array.isArray(reportRead.body?.data) });
      }
      if (!displayed.length) continue;
      const ledger = await readBilling('ledger', displayed[0].id);
      const ledgerInvoices = ledger.ok && Array.isArray(ledger.body?.invoices) ? ledger.body.invoices : [];
      for (const entry of displayed) {
        const { row, id, course } = entry;
        const shared = sharedMonthlyBillForRow(entry, displayed, ledgerInvoices);
        const visibleInvoices = entry.invoices.filter((invoice) => invoice?.status !== 'void');
        const invoice = visibleInvoices.find((item) => ['unpaid', 'partial'].includes(item?.status)) || visibleInvoices[0];
        const paymentChip = row.locator('td:nth-child(3) [data-slot="status-badge"]');
        if (shared?.isEstimate || invoice?.status === 'estimate' || (!invoice && course?.monthly_payment?.payment_status === 'estimate')) {
          await expect(paymentChip, `course ${id} estimate`).toHaveText('預估學費');
          if (shared) await expect(row.getByTestId('billing-amount')).toHaveText('已併入共用預估學費');
          estimateRows += 1;
        } else if (shared) {
          await expect(paymentChip, `course ${id} shared bill`).toHaveText('依共用帳單');
          await expect(row.getByTestId('billing-amount')).toHaveText('已併入共用帳單');
          sharedRows += 1;
        } else {
          // Long billing sentences retain their full accessible name (#5230).
          const paymentLabel = coursePaymentBadge(course, { monthlyPeriod: true }).label;
          await expect(paymentChip, `course ${id} payment state`).toHaveText(shortPaymentLabel(paymentLabel));
          await expect(paymentChip).toHaveAttribute('role', 'status');
          await expect(paymentChip).toHaveAttribute('aria-label', paymentLabel);
        }
        await expect(row.getByRole('button', { name: BILLING_ACTION, exact: true }), `course ${id} offers 在這裡看帳務 once`).toHaveCount(1);
        checkedRows += 1;
      }
    }
    noteCoverage('billing_rows', checkedRows);
    if (checkedRows === 0) notePreconditionAbsent('billing_rows');
    if (sharedRows > 0) noteCoverage('billing_shared_rows', sharedRows);
    else notePreconditionAbsent('billing_shared_rows');
    if (estimateRows > 0) noteCoverage('billing_estimate_rows', estimateRows);
    else notePreconditionAbsent('billing_estimate_rows');
  });

  test('director desktop: in-app 400 家長 LINE 綁定清單與統計卡和 API 一致', async ({ page }) => {
    await openDirectorApp(page, DESKTOP);
    const bindings = recordLatestGetJson(page, '/api/v1/bindings');
    const stats = recordLatestGetJson(page, '/api/v1/bindings/stats');
    // 設定's default tab (老師管理) is PIN-gated; search reaches the 家長 LINE 綁定 tab directly.
    await openPageFromSidebarSearch(page, {
      role: SESSION?.user?.role || 'director',
      pageKey: 'binding-management',
      readySelector: '[data-guide="binding-stats"]',
    });
    await expect.poll(() => Boolean(bindings() && stats()), { timeout: 20_000, message: 'GET /bindings and /bindings/stats' }).toBe(true);
    const statsArea = page.locator('[data-guide="binding-stats"]');
    const disclosure = statsArea.locator('summary');
    // The same acceptance test can run against a deployment that still serves the previous screen.
    const hasDisclosure = await disclosure.count() === 1;
    if (hasDisclosure) {
      await disclosure.click();
      await expect(statsArea).toHaveJSProperty('open', true);
    }
    const metric = (label) => statsArea.locator(hasDisclosure ? '[data-slot="stat-item"]' : '.at-metric')
      .filter({ has: page.getByText(label, { exact: true }) });
    const value = (label) => metric(label).locator(hasDisclosure ? 'dd:first-of-type' : '.at-metric__value');
    const rateTotal = metric('綁定率').locator(hasDisclosure ? 'dd:nth-of-type(2)' : '.at-metric__delta');
    const desktopRows = page.locator('.bmp-desktop-table tbody tr');
    let rowCount = 0;
    // Compare with the latest responses the page received (a campus watch may reload once).
    await expect(async () => {
      const list = bindings()?.body;
      const totals = stats()?.body;
      expect(bindings()?.url.searchParams.get('page'), 'the page asks for the paged list').not.toBeNull();
      expect(Array.isArray(list?.data), 'GET /bindings returns data').toBe(true);
      for (const key of ['bound_count', 'unverified_bound_count', 'student_total']) {
        expect(Number.isFinite(totals?.[key]), `GET /bindings/stats ${key}`).toBe(true);
      }
      const rate = totals.student_total ? `${((totals.bound_count / totals.student_total) * 100).toFixed(1)}%` : '—';
      await expect(value('已綁定 LINE')).toHaveText(String(totals.bound_count), { timeout: 1_000 });
      await expect(value('綁定率')).toHaveText(rate, { timeout: 1_000 });
      await expect(rateTotal).toHaveText(`${totals.bound_count}/${totals.student_total}`, { timeout: 1_000 });
      await expect(value('未驗證綁定')).toHaveText(String(totals.unverified_bound_count), { timeout: 1_000 });
      await expect(value('總活躍學生')).toHaveText(String(totals.student_total), { timeout: 1_000 });
      rowCount = list.data.length;
      if (hasDisclosure && rowCount > 0) {
        await expect(page.getByRole('heading', { name: `綁定清單 ${rowCount} 筆`, exact: true })).toBeVisible({ timeout: 1_000 });
      } else if (!hasDisclosure) {
        await expect(page.getByText(`列表 ${rowCount} 筆`, { exact: true })).toBeVisible({ timeout: 1_000 });
      }
      await expect(desktopRows).toHaveCount(rowCount, { timeout: 1_000 });
      if (rowCount > 0) {
        const verified = list.data.filter((row) => Boolean(row?.verified_at || row?.status === 'verified')).length;
        await expect(desktopRows.filter({ hasText: '已驗證' }), 'verified rows').toHaveCount(verified, { timeout: 1_000 });
      } else {
        await expect(page.getByText('沒有符合條件的綁定', { exact: true })).toBeVisible({ timeout: 1_000 });
      }
    }).toPass({ timeout: 20_000 });
    noteCoverage('binding_rows', rowCount);
    if (rowCount === 0) notePreconditionAbsent('binding_rows');
  });

  test('director desktop: in-app 411 快速排課老師選單排除停用老師', async ({ page }) => {
    await openDirectorApp(page, DESKTOP);
    const teachersResponse = recordLatestGetJson(page, '/api/v1/teachers');
    await navigate(page, CALENDAR_NAV_LABEL);
    await expect(pageHeading(page, CALENDAR_NAV_LABEL)).toBeVisible({ timeout: 15_000 });
    // The calendar's own campus list (useCalendarDataLoad: per_page=all, branch_id, strict_branch=1).
    await expect.poll(() => teachersResponse()?.url.searchParams.get('strict_branch'), {
      timeout: 20_000, message: 'the calendar loaded GET /teachers for its campus',
    }).toBe('1');
    const { url, body } = teachersResponse();
    const branchId = Number(url.searchParams.get('branch_id'));
    const campusTeachers = (Array.isArray(body) ? body : (body?.data || []))
      .filter((teacher) => Number(teacher?.id) > 0)
      .filter((teacher) => (Array.isArray(teacher?.branch_ids) && teacher.branch_ids.map(Number).includes(branchId))
        || Number(teacher?.branch_id || 0) === branchId);
    // Active per the API: status 'active', or no status (legacy rows).
    const isActive = (teacher) => String(teacher?.status ?? 'active') === 'active';
    const assignable = campusTeachers.filter(isActive);
    const deactivated = campusTeachers.filter((teacher) => !isActive(teacher));
    noteCoverage('campus_teachers', campusTeachers.length);
    noteCoverage('deactivated_teachers', deactivated.length);

    const quickAdd = page.locator('[data-guide="calendar-quick-add"]');
    // 快速排課 sits in the 篩選與更多操作 disclosure, collapsed by default.
    if (!(await quickAdd.isVisible())) await page.locator('.calendar-secondary-controls-summary').click();
    await expect(quickAdd, '快速排課').toBeVisible({ timeout: 15_000 });
    await quickAdd.click();
    const scheduler = page.locator('.universal-scheduler-modal');
    await expect(scheduler, '快速排課').toBeVisible({ timeout: 15_000 });
    const picker = scheduler.locator('.form-group')
      .filter({ has: page.locator('label', { hasText: /^老師 \*$/ }) }).locator('.searchable-select');
    await picker.locator('.ss-input').click();
    const options = picker.locator('.ss-dropdown .ss-option');
    await expect(options, 'create picker offers exactly the active teachers').toHaveCount(assignable.length, { timeout: 15_000 });
    if (deactivated.length === 0) {
      notePreconditionAbsent('deactivated_teacher');
    } else {
      // Option text is 「name · campuses」 (UniversalClassScheduler); the name is what buildCreateTeacherOptions shows.
      const shownName = (teacher) => String(teacher.username || teacher.name || teacher.Name || teacher.T_Name
        || teacher.LoginName || `老師#${Number(teacher.id)}`).trim();
      const activeNames = new Set(assignable.map(shownName));
      const deactivatedOnly = new Set(deactivated.map(shownName).filter((name) => !activeNames.has(name)));
      const offered = (await options.allInnerTexts()).map((text) => text.split(' · ')[0].trim());
      expect(offered.filter((name) => deactivatedOnly.has(name)).length, 'deactivated teachers in the create picker').toBe(0);
    }
    // Close the picker, then cancel the scheduler without creating anything.
    await scheduler.locator('.scheduler-header h3').click();
    await expect(picker.locator('.ss-dropdown')).toHaveCount(0);
    await scheduler.locator('.modal-actions').getByRole('button', { name: '取消', exact: true }).click();
    await expect(scheduler, '快速排課 closes').toHaveCount(0);
  });

  for (const viewport of [DESKTOP, MOBILE]) {
    test(`director ${viewport.name}: in-app 417 學習評量表只在桌面提供「列表」切換`, async ({ page }) => {
      // The director page backfills past records on open (a write) and reads session dates by POST.
      // The guard aborts both before they leave the browser; nothing reaches production.
      expectAbortedPost(LEARNING_ENSURE_PAST_PATH);
      countBlockedKnownPostReads();
      await openDirectorApp(page, viewport);
      await navigate(page, LEARNING_NAV_LABEL);
      await expect(pageHeading(page, LEARNING_NAV_LABEL)).toBeVisible({ timeout: 15_000 });
      const toggle = page.locator('.lr-view-toggle');
      await expect(toggle, '顯示模式').toBeVisible({ timeout: 15_000 });
      const phone = viewport.width <= 640;
      await expect(toggle.getByRole('button', { name: '卡片', exact: true })).toHaveCount(1);
      await expect(toggle.getByRole('button', { name: '列表', exact: true }), phone ? 'phones offer no no-op 列表' : 'desktop keeps 列表')
        .toHaveCount(phone ? 0 : 1);
      await expect(toggle).toHaveAttribute('aria-label', phone ? '卡片檢視' : '切換列表或卡片');
    });
  }
});
