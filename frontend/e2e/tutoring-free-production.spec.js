// @ts-check
import { test, expect } from '@playwright/test';
import { latestReleaseVersionForRole } from '../src/lib/releaseNotes.js';
import { dismissOverlays } from './fixtures/dismissOverlays.js';
import { assertDirectorDashboardTelemetry, openStudentsAfterDashboardOpened } from './fixtures/directorDashboardTelemetry.js';
import { assertTutoringReceivableControls, invoiceReceivableControls } from './fixtures/tutoringReceivableControls.js';
import { installReadOnlyAppGuard } from './fixtures/readOnlyAppGuard.js';
import { installLocalClassSessionReads } from './fixtures/classSessionReadResponder.js';

/** Authenticated, read-only production acceptance for In-App #325. */
test.use({ serviceWorkers: 'block', trace: 'off', screenshot: 'off', video: 'off' });
const BASE = process.env.SMOKE_BASE_URL;
const REQUESTED_BRANCH_RAW = process.env.SMOKE_BRANCH_ID || '';
const HAS_REQUESTED_BRANCH = REQUESTED_BRANCH_RAW !== '';
const REQUESTED_BRANCH_ID = /^\d+$/.test(REQUESTED_BRANCH_RAW) ? Number(REQUESTED_BRANCH_RAW) : 0;
const RELEASE = latestReleaseVersionForRole('director');

function readSession() {
  const raw = process.env.SMOKE_DIRECTOR_SESSION_B64 || '';
  if (!raw) return null;
  try { return JSON.parse(Buffer.from(raw, 'base64').toString('utf8')); } catch { return null; }
}

const SESSION = readSession();
const AUTHORIZED_CAMPUSES = Array.isArray(SESSION?.user?.campuses)
  && SESSION.user.campuses.every((campus) => Number.isInteger(campus) && campus > 0)
  ? SESSION.user.campuses
  : [];
const BRANCH_ID = HAS_REQUESTED_BRANCH ? REQUESTED_BRANCH_ID : (AUTHORIZED_CAMPUSES[0] || 0);

function sessionExpiryMs(value) {
  if (typeof value === 'number' && Number.isFinite(value) && value > 0) return value > 1e12 ? value : value * 1000;
  if (typeof value === 'string' && /^\d{10}(?:\.\d+)?$/.test(value)) return Number(value) * 1000;
  if (typeof value === 'string' && /^\d{13}$/.test(value)) return Number(value);
  if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})$/.test(value)) return Date.parse(value);
  return 0;
}

const SESSION_EXPIRY_MS = sessionExpiryMs(SESSION?.expires_at);
const SESSION_CONTRACT = Boolean(
  typeof SESSION?.access_token === 'string' && SESSION.access_token.trim() === SESSION.access_token
  && SESSION.access_token.length > 0 && !/[\r\n]/.test(SESSION.access_token)
  && SESSION?.token_type === 'Bearer'
  && Number.isInteger(SESSION?.user?.id) && SESSION.user.id > 0
  && SESSION?.user?.role === 'director'
  && SESSION?.user?.must_change_password === false
  && Array.isArray(SESSION?.user?.campuses) && SESSION.user.campuses.length > 0
  && SESSION.user.campuses.every((campus) => Number.isInteger(campus) && campus > 0)
  && Number.isInteger(BRANCH_ID) && BRANCH_ID > 0 && AUTHORIZED_CAMPUSES.includes(BRANCH_ID)
  && SESSION_EXPIRY_MS > Date.now() && SESSION_EXPIRY_MS - Date.now() <= 30 * 60 * 1000,
);

function rows(payload) {
  return Array.isArray(payload) ? payload : (Array.isArray(payload?.data) ? payload.data : []);
}

function field(row, ...keys) {
  for (const key of keys) if (row?.[key] !== undefined && row?.[key] !== null) return row[key];
  return null;
}

function isTutoring(row) {
  return String(field(row, 'class_type', 'ClassType') || '').trim().toLowerCase() === 'tutoring';
}

function amount(row, ...keys) {
  return Number(field(row, ...keys) || 0);
}

function containsForbiddenData(value) {
  const forbidden = /(phone|email|password|token|name|body|note|address|line[_-]?id|student[_-]?id|class[_-]?id|invoice|receipt|amount|charge|pay)/i;
  if (Array.isArray(value)) return value.some(containsForbiddenData);
  if (typeof value === 'string') return /@|\b\d{7,}\b|^Bearer\s|^eyJ/i.test(value);
  if (!value || typeof value !== 'object') return false;
  return Object.entries(value).some(([key, item]) => forbidden.test(key) || containsForbiddenData(item));
}

async function getJson(request, path, token) {
  const response = await request.get(`${BASE}${path}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
  });
  expect(response.ok(), `${path} returned ${response.status()}`).toBeTruthy();
  return response.json();
}

async function getPagedRows(request, path, token) {
  const result = [];
  for (let page = 1; page <= 20; page += 1) {
    const payload = await getJson(request, `${path}&per_page=1000&page=${page}`, token);
    const batch = rows(payload);
    result.push(...batch);
    if (batch.length < 1000) return result;
  }
  throw new Error('student-class pagination exceeded bounded read-only limit');
}

test.describe('production acceptance — tutoring free/non-receivable', () => {
  test('director read-only API and real UI acceptance', async ({ page, context, request }) => {
    // Bounded pagination plus a real UI journey can exceed the default 45s
    // suite timeout; individual locators retain their shorter fail-fast limits.
    test.setTimeout(120_000);
    test.skip(!BASE || !SESSION?.access_token, 'missing controlled production director session');
    expect(SESSION_CONTRACT, 'session must satisfy the exact bounded read-only contract').toBe(true);
    const appOrigin = new URL(BASE).origin;
    const blockedNetworkRequests = await installReadOnlyAppGuard(context, appOrigin, { allowTransactionTelemetry: true });
    await installLocalClassSessionReads(context, appOrigin);
    const token = SESSION.access_token;
    const unsafe = [];
    const telemetry = [];
    let schedulerCreateIntercepted = false;
    let schedulerCreatePayload = null;
    let schedulerCreateProbeArmed = false;
    let selectedStudentId = 0;
    let selectedTeacherId = 0;

    await page.addInitScript(({ session, branch, release }) => {
      localStorage.setItem('alltrue_session', JSON.stringify(session));
      localStorage.setItem('app_branch', String(branch));
      localStorage.setItem('alltrue_release_notes_seen', release);
      sessionStorage.setItem('alltrue_brand_intro_seen_token', String(session.access_token || ''));
      window.__printAttempts = 0;
      window.__printGuardSelfTest = false;
      const nativePrint = window.print.bind(window);
      let originalPrintCalls = 0;
      window.print = (...args) => { originalPrintCalls += 1; return nativePrint(...args); };
      window.print = () => { window.__printAttempts += 1; throw new Error('window.print forbidden in read-only acceptance'); };
      try { window.print(); } catch (error) { window.__printGuardSelfTest = error instanceof Error; }
      window.__printAttempts = 0;
      window.__originalPrintCalls = originalPrintCalls;

      window.__readOnlyViolations = [];
      const isTelemetry = (method, url) => String(method).toUpperCase() === 'POST'
        && new URL(url, window.location.href).origin === window.location.origin
        && new URL(url, window.location.href).pathname === '/api/v1/adoption/events';
      const rejectWrite = (method, url) => {
        const detail = { method: String(method).toUpperCase(), url: String(url || '') };
        window.__readOnlyViolations.push(detail);
        throw new Error(`production acceptance blocked ${detail.method} ${detail.url}`);
      };
      const originalFetch = window.fetch.bind(window);
      window.fetch = (input, init = {}) => {
        const method = String(init.method || input?.method || 'GET').toUpperCase();
        const url = typeof input === 'string' ? input : input?.url || '';
        const schedulerProbe = window.__schedulerSubmitProbe === true
          && method === 'POST' && new URL(url, window.location.href).pathname === '/api/v1/class-sessions/batch';
        if (!['GET', 'HEAD', 'OPTIONS'].includes(method) && !isTelemetry(method, url) && !schedulerProbe) return rejectWrite(method, url);
        return originalFetch(input, init);
      };
      const xhrOpen = XMLHttpRequest.prototype.open;
      const xhrSend = XMLHttpRequest.prototype.send;
      XMLHttpRequest.prototype.open = function guardedOpen(method, url, ...args) {
        this.__acceptanceMethod = String(method || 'GET').toUpperCase();
        this.__acceptanceUrl = String(url || '');
        return xhrOpen.call(this, method, url, ...args);
      };
      XMLHttpRequest.prototype.send = function guardedSend(...args) {
        const method = this.__acceptanceMethod || 'GET';
        if (!['GET', 'HEAD', 'OPTIONS'].includes(method) && !isTelemetry(method, this.__acceptanceUrl)) {
          return rejectWrite(method, this.__acceptanceUrl);
        }
        return xhrSend.apply(this, args);
      };
      const originalSubmit = HTMLFormElement.prototype.submit;
      const originalRequestSubmit = HTMLFormElement.prototype.requestSubmit;
      HTMLFormElement.prototype.submit = function guardedSubmit() {
        return rejectWrite('FORM.SUBMIT', this.action);
      };
      HTMLFormElement.prototype.requestSubmit = function guardedRequestSubmit(...args) {
        return rejectWrite('FORM.REQUESTSUBMIT', this.action);
      };
      document.addEventListener('submit', (event) => {
        event.preventDefault();
        if (window.__selfTestingForm) {
          window.__selfTestingFormBlocked = event.defaultPrevented;
          return;
        }
        rejectWrite('FORM.DEFAULT', event.target?.action || window.location.href);
      }, true);
      const nativeBeacon = navigator.sendBeacon?.bind(navigator);
      navigator.sendBeacon = (url, data) => {
        if (!isTelemetry('POST', url)) return rejectWrite('BEACON', url);
        return nativeBeacon ? nativeBeacon(url, data) : false;
      };
      window.__writeGuardSelfTests = { form: false, submit: false, requestSubmit: false, beacon: false };
      try {
        const probe = document.createElement('form');
        probe.action = '/write-probe';
        document.documentElement.appendChild(probe);
        window.__selfTestingForm = true;
        probe.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        window.__writeGuardSelfTests.form = window.__selfTestingFormBlocked === true;
        probe.remove();
      } catch (error) { window.__writeGuardSelfTests.form = error instanceof Error; }
      window.__selfTestingForm = false;
      try {
        const probe = document.createElement('form');
        probe.submit();
      } catch (error) { window.__writeGuardSelfTests.submit = error instanceof Error; }
      try {
        const probe = document.createElement('form');
        probe.requestSubmit();
      } catch (error) { window.__writeGuardSelfTests.requestSubmit = error instanceof Error; }
      try { navigator.sendBeacon('https://outside.invalid/api/v1/adoption/events', 'probe'); }
      catch (error) { window.__writeGuardSelfTests.beacon = error instanceof Error; }
      window.__readOnlyViolations = [];
      window.__schedulerSubmitProbe = false;
      void originalSubmit; void originalRequestSubmit;
    }, { session: SESSION, branch: BRANCH_ID, release: RELEASE });

    page.on('request', (req) => {
      const method = req.method();
      const path = new URL(req.url()).pathname;
      if (method === 'POST' && path === '/api/v1/adoption/events') return;
      if (method === 'POST' && path === '/api/v1/class-sessions/batch' && schedulerCreateProbeArmed) return;
      if (!['GET', 'HEAD', 'OPTIONS'].includes(method)) unsafe.push({ method, path });
    });
    await page.route('**/api/v1/adoption/events', async (route) => {
      const req = route.request();
      expect(new URL(req.url()).origin).toBe(new URL(BASE).origin);
      expect(req.method()).toBe('POST');
      const body = req.postDataJSON() || {};
      expect(Object.keys(body).sort()).toEqual(['branch_id', 'event', 'meta']);
      expect(body).toEqual(expect.objectContaining({ event: expect.any(String), branch_id: BRANCH_ID, meta: expect.any(Object) }));
      expect(body.event.trim()).not.toBe('');
      expect(body.event).toMatch(/^[a-z0-9_]+$/);
      expect(Array.isArray(body.meta)).toBe(false);
      assertDirectorDashboardTelemetry(body);
      expect(containsForbiddenData(body)).toBe(false);
      telemetry.push(body);
      await route.fulfill({ status: 204, body: '' });
    });
    await page.route('**/api/v1/class-sessions/batch', async (route) => {
      if (new URL(route.request().url()).origin !== appOrigin) {
        await route.fallback();
        return;
      }
      if (!schedulerCreateIntercepted && await page.evaluate(() => window.__schedulerSubmitProbe === true)) {
        expect(route.request().method()).toBe('POST');
        schedulerCreatePayload = route.request().postDataJSON() || {};
        schedulerCreateIntercepted = true;
        await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
        return;
      }
      await route.abort();
    });

    const courses = await getPagedRows(request, `/api/v1/student-classes?campus_id=${BRANCH_ID}`, token);
    const teacherRows = await getPagedRows(request, `/api/v1/teachers?branch_id=${BRANCH_ID}`, token);
    const studentCampus = (row) => field(row, 'CampusID', 'campus_id') ?? field(row?.student, 'CampusID', 'campus_id');
    const arScope = (row) => Number(studentCampus(row) || 0) === BRANCH_ID;
    const scopedCourses = courses.filter(arScope);
    expect(scopedCourses.length, 'student-class branch read must overlap AR student-campus scope').toBeGreaterThan(0);
    const tutoring = scopedCourses.filter(isTutoring);
    const active = (row) => {
      const stop = field(row, 'Stop', 'stop');
      return stop !== null && stop !== undefined && (stop === 0 || stop === '0');
    };
    const receivables = invoiceReceivableControls(courses, BRANCH_ID);
    const regularUnpaid = scopedCourses.filter((row) => receivables.regularIds.includes(String(field(row, 'id', 'ID', 'class_id') || '')));
    const activeTutoring = tutoring.filter(active);
    const tutoringOutstanding = activeTutoring.reduce((sum, row) => sum + Math.max(0, amount(row, 'Charge', 'charge') - amount(row, 'Pay', 'paid')), 0);
    const alerts = rows(await getJson(request, `/api/v1/alerts/tuition?branch_id=${BRANCH_ID}`, token));
    const alertIds = new Set(alerts.map((row) => String(field(row, 'id', 'class_id', 'student_class_id', 'StudentClassID') || '')));
    const aging = await getJson(request, `/api/v1/finance/ar-aging?branch_id=${BRANCH_ID}`, token);
    expect(aging).toHaveProperty('totals');
    const coverage = assertTutoringReceivableControls({
      branchId: BRANCH_ID,
      tutoringIds: receivables.tutoringIds,
      regularIds: receivables.regularIds,
      alertIds,
      agingTotal: Number(aging.totals.grand_total || 0),
      regularOutstanding: receivables.regularOutstanding,
      tutoringOutstanding,
    });
    await test.info().attach('live-tutoring-control-coverage.json', {
      body: Buffer.from(JSON.stringify(coverage)),
      contentType: 'application/json',
    });
    const agingByStudent = new Map((Array.isArray(aging.students) ? aging.students : []).map((row) => [String(row.student_id), Number(row.total || 0)]));
    const expectedByStudent = new Map();
    for (const row of regularUnpaid) {
      const student = String(field(row, 'StudentID', 'student_id') || '');
      expectedByStudent.set(student, (expectedByStudent.get(student) || 0) + row.billing_verdict.outstanding);
    }
    for (const [student, expected] of expectedByStudent) {
      expect(agingByStudent.get(student), `regular student ${student} paired AR control`).toBe(expected);
    }
    for (const [student, total] of agingByStudent) {
      expect(total).toBe(expectedByStudent.get(student) || 0);
    }
    console.log('tutoring acceptance: API controls passed');
    await page.goto('/');
    await expect(page.locator('#login-account')).toHaveCount(0, { timeout: 20_000 });
    await dismissOverlays(page);
    await openStudentsAfterDashboardOpened(page, telemetry, BRANCH_ID);
    await expect(page.getByRole('heading', { name: /學生管理/ }).first()).toBeVisible({ timeout: 20_000 });
    console.log('tutoring acceptance: student management opened');
    selectedStudentId = Number(field(scopedCourses.find((course) => field(course, 'StudentID', 'student_id')), 'StudentID', 'student_id'));
    expect(Number.isInteger(selectedStudentId) && selectedStudentId > 0, 'production course data must provide a numeric student key').toBe(true);
    const row = page.locator(`[data-testid="student-row"][data-student-id="${selectedStudentId}"]`);
    await expect(row).toBeVisible({ timeout: 20_000 });
    console.log('tutoring acceptance: branch student visible');
    const disclosure = row.locator('[data-testid="student-course-disclosure"]');
    await expect(disclosure).toBeVisible({ timeout: 10_000 });
    await disclosure.click({ timeout: 10_000 });
    console.log('tutoring acceptance: course details expanded');
    const detail = page.locator(`#student-course-detail-${selectedStudentId}`);
    const addCourse = detail.locator('.course-panel-header__actions').getByRole('button', { name: /新增課程/ });
    await expect(addCourse).toBeVisible({ timeout: 10_000 });
    await addCourse.click({ timeout: 10_000 });
    console.log('tutoring acceptance: create-course entry opened');
    const conflict = page.getByRole('dialog', { name: '此學生已有進行中的課程' });
    await expect(page.locator('.scheduler-layout, .enrollment-conflict-modal').first()).toBeVisible({ timeout: 10_000 });
    if (await conflict.isVisible()) {
      await conflict.getByRole('button', { name: '建立下一期續報' }).click({ timeout: 10_000 });
      console.log('tutoring acceptance: existing-course entry resolved');
    }
    const scheduler = page.locator('.scheduler-layout');
    await expect(scheduler).toBeVisible({ timeout: 15_000 });
    console.log('tutoring acceptance: scheduler opened');
    const teacherField = scheduler.locator('.form-group').filter({ hasText: '老師 *' }).first();
    await expect(teacherField.locator('.ss-input')).toBeVisible({ timeout: 10_000 });
    await teacherField.locator('.ss-input').click({ timeout: 10_000 });
    console.log('tutoring acceptance: teacher selector opened');
    const teacherOption = page.locator('.ss-option:visible').first();
    await expect(teacherOption).toBeVisible({ timeout: 10_000 });
    const selectedTeacherLabel = (await teacherOption.innerText()).split(' · ')[0].trim();
    const teacherRow = teacherRows.find((item) => String(item?.name || item?.Name || item?.T_Name || item?.username || item?.LoginName || '').trim() === selectedTeacherLabel);
    selectedTeacherId = Number(field(teacherRow, 'id', 'ID', 'TeacherID', 'teacher_id'));
    expect(Number.isInteger(selectedTeacherId) && selectedTeacherId > 0, 'selected teacher option must map to a numeric teacher').toBe(true);
    await teacherOption.click({ timeout: 10_000 });
    console.log('tutoring acceptance: teacher selected');
    const type = scheduler.locator('select:has(option[value="tutoring"])').first();
    await type.selectOption('tutoring', { timeout: 10_000 });
    console.log('tutoring acceptance: tutoring selected');
    await scheduler.locator('select:has(option[value="session"])').first().selectOption('session', { timeout: 10_000 });
    await scheduler.getByTestId('scheduler-more').locator('summary').click({ timeout: 10_000 }); // 排課方式 sits under 更多設定 since #6252
    await scheduler.locator('select:has(option[value="manual_occurrence"])').first().selectOption('manual_occurrence', { timeout: 10_000 });
    await scheduler.locator('.form-group').filter({ hasText: '購買總堂數' }).locator('input[type="number"]').fill('1', { timeout: 10_000 });
    await scheduler.locator('.form-group').filter({ hasText: '開課日 *' }).locator('input[type="date"]').fill(new Date().toISOString().slice(0, 10), { timeout: 10_000 });
    console.log('tutoring acceptance: tutoring form populated');
    await expect(scheduler).toContainText('輔導課免費，不需填金額，也不會產生應收帳款。');
    await expect(scheduler.locator('label').filter({ hasText: /單堂費用|每小時費用/ })).toHaveCount(0);
    await expect(scheduler.locator('label').filter({ hasText: '繳費日期' })).toHaveCount(0);
    await expect(scheduler.locator('input[id^="course-payment-date-"]')).toHaveCount(0);
    await expect(scheduler.locator('label').filter({ hasText: /單堂費用|每小時費用/ }).locator('..').locator('input')).toHaveCount(0);
    const relevantControls = await scheduler.locator('input, select, textarea').evaluateAll((controls) => controls
      .filter((control) => /金額|單堂費用|每小時費用|繳費日期|付款日期/.test(control.closest('.form-group')?.textContent || ''))
      .map((control) => ({ required: control.required, ariaRequired: control.getAttribute('aria-required'), valid: control.checkValidity() })));
    expect(relevantControls, 'tutoring must not render receivable controls').toEqual([]);
    const controls = scheduler.locator('input, select, textarea');
    await expect(controls).not.toHaveCount(0);
    const invalidRequired = await controls.evaluateAll((elements) => elements
      .filter((element) => element.required && !element.checkValidity())
      .map((element) => element.tagName));
    expect(invalidRequired, 'visible required scheduler controls must be valid').toEqual([]);
    const readinessButton = page.locator('.universal-scheduler-modal .modal-actions').getByRole('button', { name: '建立課程並寫入堂次', exact: true });
    await expect(readinessButton).toBeVisible();
    await expect(readinessButton).toBeEnabled();
    await expect(readinessButton).toHaveAttribute('type', 'button');
    schedulerCreateProbeArmed = true;
    await page.evaluate(() => { window.__schedulerSubmitProbe = true; });
    try {
      await readinessButton.click();
      await expect.poll(() => schedulerCreateIntercepted).toBe(true);
      expect(schedulerCreatePayload).toEqual(expect.objectContaining({
        branch_id: BRANCH_ID,
        student_id: selectedStudentId,
        teacher_id: selectedTeacherId,
        class_type: 'tutoring',
        payment_type: 'session',
        scheduling_policy: 'manual_occurrence',
        total_classes: 1,
        days_of_week: [],
        day_time_slots: [],
        confirmed_dates: [],
        future_dates: [],
      }));
      expect(schedulerCreatePayload).not.toHaveProperty('price_per_session');
      expect(schedulerCreatePayload).not.toHaveProperty('paid_at');
    } finally {
      schedulerCreateProbeArmed = false;
      await page.evaluate(() => { window.__schedulerSubmitProbe = false; });
    }
    await expect(page.locator('.universal-scheduler-modal')).toHaveCount(0);
    expect(await page.evaluate(() => window.__printGuardSelfTest)).toBe(true);
    expect(await page.evaluate(() => window.__printAttempts)).toBe(0);
    expect(await page.evaluate(() => window.__originalPrintCalls)).toBe(0);
    expect(await page.evaluate(() => window.__writeGuardSelfTests)).toEqual({ form: true, submit: true, requestSubmit: true, beacon: true });
    expect(await page.evaluate(() => window.__readOnlyViolations)).toEqual([]);

    expect(unsafe, `non-read-only requests observed: ${JSON.stringify(unsafe)}`).toEqual([]);
    expect(blockedNetworkRequests, 'tutoring acceptance must not attempt unhandled writes or stateful reads').toEqual([]);
    expect(telemetry.length, 'at least one real adoption event must be observed').toBeGreaterThan(0);
  });
});
