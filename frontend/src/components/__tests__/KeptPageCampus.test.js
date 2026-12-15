import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { askConfirm, confirmState, settleConfirm } from '../../composables/useConfirmDialog';
import App from '../../App.vue';
import { supabase } from '../../supabase';
import { getRecentMessages, recordUserMessage } from '../../lib/recentApiFailures';
import { getPageSnapshot } from '../../lib/pageDiagnostics';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';
import StudentsList from '../../pages/StudentsList.vue';
import CourseManagement from '../../pages/CourseManagement.vue';
import SmartCalendar from '../../pages/SmartCalendar.vue';

// Use the real app switcher, page cache and report providers. Stub the network and dialog bodies.
const campuses = [{ id: 9, name: '合成甲校' }, { id: 15, name: '合成乙校' }];
let user, app, authChanged, fetchMock;
beforeEach(() => {
  user = { id: 410, name: '合成主任', role: 'director', campuses: [9, 15], must_change_password: false, capabilities: [] };
  const session = { access_token: 'offline-fixture', user };
  localStorage.setItem('alltrue_session', JSON.stringify(session));
  localStorage.setItem('app_branch', '9');
  sessionStorage.setItem('alltrue_brand_intro_seen_token', session.access_token);
  vi.spyOn(supabase.auth, 'getSession').mockResolvedValue({ data: { session }, error: null });
  vi.spyOn(supabase.auth, 'onAuthStateChange').mockImplementation(fn => { authChanged = fn; });
  fetchMock = vi.fn(async input => {
    const path = new URL(String(input), 'https://fixture.invalid').pathname;
    const data = path.endsWith('/me') ? user : /\/(branches|campuses)$/.test(path) ? campuses
      : path.endsWith('/me/pin/status') ? { verified: true, pin_set: true }
      : path.endsWith('/students') ? [{ id: 99, name: '合成學生', status: 'active' }]
      : path.includes('/notifications') ? { data: [], unread_count: 0 } : [];
    return new Response(JSON.stringify(data), { headers: { 'Content-Type': 'application/json' } });
  });
  vi.stubGlobal('fetch', fetchMock);
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal('__APP_BUILD_TIME__', '2026-12-15T08:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
});
afterEach(() => {
  settleConfirm(false);
  app?.unmount();
  app = null;
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  localStorage.clear();
  sessionStorage.clear();
  history.replaceState({}, '', '/');
});

const state = () => app.vm.$.setupState;
async function openPage(page, component) {
  history.replaceState({}, '', '/?app_page=' + page);
  app = shallowMount(App, {
    global: { stubs: { KeepAlive: false, TuitionCollectionPage: false, SmartCalendar: false, StudentsList: false, CourseManagement: false }, renderStubDefaultSlot: true },
  });
  await vi.waitFor(() => expect(app.findComponent(component).exists()).toBe(true), { timeout: 5000 });
  await flushPromises();
}
async function openRecord(page) {
  if (page === 'tuition-collect') {
    app.findComponent({ name: 'BillList' }).vm.$emit('documents', { class_id: 4242, student_id: 99 });
  } else {
    app.findComponent(SmartCalendar).vm.$.setupState.onCourseClick({
      id: 4242, student_id: 99, branch_id: 9, subject: '合成', day_of_week: 2,
      start_time: '13:00', end_time: '14:00', teacher_id: 101, class_type: 'one_on_one',
    }, '2026-12-15');
  }
  await flushPromises();
  expect(selected(page)?.studentClassId).toBe(4242);
}
function selected(page) {
  const snapshot = getPageSnapshot(page);
  return page === 'calendar' ? snapshot?.open : snapshot?.ledger;
}
async function switchCampus(id) {
  await app.get('#sidebar-branch-select').setValue(String(id));
  await flushPromises();
}
async function visit(page) {
  state().setActivePage(page);
  await flushPromises();
}

for (const [page, component, dialog] of [
  ['tuition-collect', TuitionCollectionPage, 'AccountingLedgerModal'],
  ['calendar', SmartCalendar, 'CalendarSessionEditModal'],
]) {
  describe(page + ' campus and session boundary', () => {
    it.each([false, true])('clears the previous detail from the page and new reports (away=%s)', async away => {
      await openPage(page, component);
      await openRecord(page);
      expect(app.getComponent({ name: dialog }).props('show')).toBe(true);
      if (away) await visit('profile');
      await switchCampus(15);
      if (away) await visit(page);
      expect(Number(app.getComponent(component).props('branchId'))).toBe(15);
      expect(selected(page)).toBeNull();
      expect(app.getComponent({ name: dialog }).props('show')).toBeFalsy();
      await switchCampus(9);
      expect(selected(page)).toBeNull();
      expect(app.getComponent({ name: dialog }).props('show')).toBeFalsy();
    });

    it('preserves the in-progress view across a same-campus visit and token refresh', async () => {
      await openPage(page, component);
      await openRecord(page);
      const instance = app.getComponent(component).vm.$.uid;
      await visit('profile');
      await visit(page);
      recordUserMessage('warning', '同一身分的提示');
      await authChanged('TOKEN_REFRESHED', { access_token: 'renewed-fixture', user: { ...user } });
      await flushPromises();
      expect(app.getComponent(component).vm.$.uid).toBe(instance);
      expect(getRecentMessages().some(item => item.text === '同一身分的提示')).toBe(true);
      expect(selected(page)?.studentClassId).toBe(4242);
      expect(app.getComponent({ name: dialog }).props('show')).toBe(true);
    });

    it.each(['account', 'role'])('discards the detail on a same-campus %s change', async kind => {
      await openPage(page, component);
      await openRecord(page);
      recordUserMessage('warning', '僅原身分可見');
      user = kind === 'account' ? { ...user, id: 411 } : { ...user, role: 'super_admin' };
      await authChanged('SIGNED_IN', { access_token: 'other-fixture', user });
      await flushPromises();
      expect(state().session.user.id).toBe(user.id);
      expect(state().role).toBe(user.role);
      expect(getRecentMessages().some(item => item.text === '僅原身分可見')).toBe(false);
      expect(selected(page)).toBeNull();
      expect(app.getComponent({ name: dialog }).props('show')).toBeFalsy();
    });
  });
}

it('clears a pending focus on switch but accepts a new target in the destination campus', async () => {
  await openPage('tuition-collect', TuitionCollectionPage);
  const focus = courseId => state().onNavigateFromNotifications({ target: 'tuition-collect', intent: 'ledger', courseId });
  focus(4242);
  state().currentBranch = 15;
  await flushPromises();
  expect(selected('tuition-collect')).toBeNull();
  state().currentBranch = 9;
  focus(7777);
  await flushPromises();
  expect(selected('tuition-collect')?.studentClassId).toBe(7777);
});

for (const [page, component, field, path, key] of [
  ['students', StudentsList, '#students-name-filter', '/students', 'search'],
  ['course-mgmt', CourseManagement, '#course-filter-student', '/student-classes', 'name'],
]) {
  const isSearch = input => {
    const u = new URL(String(input), 'https://fixture.invalid');
    return u.pathname.endsWith(path) && u.searchParams.get(key) === 'SEARCH_PENDING';
  };
  it(`does not start a pending ${page} search on the next campus`, async () => {
    await openPage(page, component);
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await app.get(field).setValue('SEARCH_PENDING');
    await switchCampus(15);
    await vi.advanceTimersByTimeAsync(350);
    expect(fetchMock.mock.calls.filter(([input]) => isSearch(input))).toEqual([]);
    expect(app.get(field).element.value).toBe('');
  });
  it.each(['refused', 'more'])('stops the ' + page + ' search before a %s follow-up on the old campus', async result => {
    await openPage(page, component);
    const original = fetchMock.getMockImplementation();
    let finish;
    fetchMock.mockImplementation(input => isSearch(input)
      ? new Promise(resolve => { finish = () => resolve(new Response(JSON.stringify({
        data: [{ id: 4242, student_id: 99 }], total: 2, current_page: 1, last_page: 2,
      }), { status: result === 'more' ? 200 : 422 })); }) : original(input));
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    await app.get(field).setValue('SEARCH_PENDING');
    await vi.advanceTimersByTimeAsync(350);
    expect(finish).toBeTypeOf('function');
    await switchCampus(15);
    fetchMock.mockClear();
    finish();
    await flushPromises();
    expect(fetchMock.mock.calls.map(([url]) => String(url)).filter(url =>
      url.includes('branch_id=9') || url.includes('SEARCH_PENDING') || url.includes('4242'))).toEqual([]);
  });
}

it('does not fall back to another student request when the previous calendar fails after switching', async () => {
  const original = fetchMock.getMockImplementation();
  let fail;
  fetchMock.mockImplementation(input => !fail && String(input).includes('/students?') && String(input).includes('branch_id=9')
    ? new Promise((resolve, reject) => { fail = () => reject(new Error('offline')); }) : original(input));
  await openPage('calendar', SmartCalendar);
  expect(fail).toBeTypeOf('function');
  await switchCampus(15);
  fetchMock.mockClear();
  fail();
  await flushPromises();
  expect(fetchMock.mock.calls.filter(([url]) => String(url).includes('branch_id=9'))).toEqual([]);
});

it.each(['report', 'confirm'])('does not show a late batch %s warning or reload the old campus', async mode => {
  await openPage('tuition-collect', TuitionCollectionPage);
  const original = fetchMock.getMockImplementation();
  let finish;
  const calls = [];
  fetchMock.mockImplementation((input, init) => {
    const url = String(input);
    if (!url.includes('/payment-reports/')) return original(input, init);
    calls.push([url, init?.method]);
    return new Promise(resolve => { finish = () => resolve(new Response(JSON.stringify({
      message: '合成舊分校訊息', results: [{ student_class_id: 4242, id: 202, http_status: 422, message: '合成舊分校訊息' }],
    }), { status: 207 })); });
  });
  const ledger = app.getComponent(TuitionCollectionPage).vm.$.setupState;
  ledger.rows = [{
    id: 4242, student_name: '合成原校學生', payable_outstanding: 8000, latest_payment_report_id: 202,
    payment_status: mode === 'report' ? 'unpaid' : 'pending_report', payable_invoice_id: 201,
  }];
  ledger.selectedIds = [4242];
  ledger.batchPreviewOpen = true;
  const pending = mode === 'report' ? ledger.submitBatchReport() : ledger.submitBatchConfirm();
  await vi.waitFor(() => expect(finish).toBeTypeOf('function'));
  await switchCampus(15);
  fetchMock.mockClear();
  finish();
  await pending;
  await flushPromises();
  expect(calls).toHaveLength(1);
  expect(calls[0][1]).toBe('POST');
  expect(getRecentMessages().map(row => row.text).join('')).not.toMatch(/合成舊分校訊息|合成原校學生/);
  expect(fetchMock.mock.calls.filter(([url]) => String(url).includes('branch_id=9'))).toEqual([]);
});

it('cancels a pending shared confirmation on campus switch, not when refreshing the same session', async () => {
  await openPage('tuition-collect', TuitionCollectionPage);
  const result = askConfirm({ title: '合成原校確認', message: '合成原校學生' });
  await authChanged('TOKEN_REFRESHED', { access_token: 'renewed-fixture', user: { ...user } });
  await flushPromises();
  expect(confirmState.value?.title).toBe('合成原校確認');
  await switchCampus(15);
  expect(confirmState.value).toBeNull();
  await expect(result).resolves.toBe(false);
});

it('does not fetch shared rooms when the previous campus room list answers late', async () => {
  const original = fetchMock.getMockImplementation();
  let finish;
  fetchMock.mockImplementation(input => String(input).includes('/rooms?branch_id=9') && !finish
    ? new Promise(resolve => { finish = () => resolve(new Response('[]')); }) : original(input));
  await openPage('calendar', SmartCalendar);
  expect(finish).toBeTypeOf('function');
  await switchCampus(15);
  expect(fetchMock.mock.calls.some(([url]) => String(url).includes('/rooms?branch_id=15&shared=1'))).toBe(true);
  fetchMock.mockClear();
  finish();
  await flushPromises();
  expect(fetchMock.mock.calls.filter(([url]) => String(url).includes('branch_id=9'))).toEqual([]);
});

it('does not retry the old partner campus list as the new account', async () => {
  await openPage('students', StudentsList);
  const original = fetchMock.getMockImplementation();
  let finish;
  fetchMock.mockImplementation(input => String(input).endsWith('/campuses') && !finish
    ? new Promise(resolve => { finish = () => resolve(new Response('{}', { status: 401 })); }) : original(input));
  const pending = app.getComponent(StudentsList).vm.$.setupState.loadPartnerCampuses();
  await vi.waitFor(() => expect(finish).toBeTypeOf('function'));
  user = { ...user, id: 411 };
  await authChanged('SIGNED_IN', { access_token: 'other-fixture', user });
  await flushPromises();
  fetchMock.mockClear();
  finish();
  await pending;
  await flushPromises();
  expect(fetchMock.mock.calls.filter(([url]) => String(url).endsWith('/campuses'))).toEqual([]);
});
