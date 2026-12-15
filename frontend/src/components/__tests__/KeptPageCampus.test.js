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
import SharedPoolRebalanceButton from '../course-management/SharedPoolRebalanceButton.vue';
import renewalPreview from '../../composables/__tests__/fixtures/leaveSuccessorPreview4210.json';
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

// Hold the first response at the switch. A new login can already be in storage
// before the old component resumes its async handler.
function holdRequest(match) {
  let finish;
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (finish || !match(String(url), init?.method || 'GET')) return original(url, init);
    return new Promise(resolve => {
      finish = (body, status) => resolve(new Response(JSON.stringify(body), { status }));
    });
  });
  return async (body, status = 200) => {
    await vi.waitFor(() => expect(finish).toBeTypeOf('function'));
    user = { ...user, id: 411 };
    const next = { access_token: 'other-fixture', user };
    localStorage.setItem('alltrue_session', JSON.stringify(next));
    await authChanged('SIGNED_IN', next);
    await flushPromises();
    fetchMock.mockClear();
    finish(body, status);
    await flushPromises();
  };
}
const laterCalls = (path, method) => fetchMock.mock.calls.filter(([url, init]) =>
  String(url).includes(path) && (!method || init?.method === method));

it('never voids a receipt for the previous account after the ledger lookup', async () => {
  await openPage('tuition-collect', TuitionCollectionPage);
  const page = app.getComponent(TuitionCollectionPage).vm.$.setupState;
  const finish = holdRequest(url => url.includes('/payment-reports?student_class_id='));
  page.openVoidDialog({ id: 4242 });
  page.voidReason = '合成測試原因';
  const pending = page.confirmVoid();
  await finish({ data: [{ id: 88 }] });
  await pending;
  expect(laterCalls('/payment-reports/88')).toEqual([]);
});

it('never starts the next calendar deletion under the new account', async () => {
  await openPage('calendar', SmartCalendar);
  const page = app.getComponent(SmartCalendar).vm.$.setupState;
  page.editingException = { original_id: 101, original_schedule_id: 102 };
  page.showModal = true;
  const finish = holdRequest((url, method) => method === 'DELETE' && url.endsWith('/schedules/101'));
  const pending = page.deleteException();
  expect(confirmState.value?.title).toContain('刪除');
  settleConfirm(true);
  await finish({});
  await pending;
  expect(laterCalls('/schedules/', 'DELETE')).toEqual([]);
});

it('never saves additional teacher colors for an old column on a new account', async () => {
  await openPage('calendar', SmartCalendar);
  const page = app.getComponent(SmartCalendar).vm.$.setupState;
  const finish = holdRequest((url, method) => method === 'PUT' && url.endsWith('/teacher-colors/1'));
  const pending = page.saveTeacherColor([1, 2], 'blue');
  await finish({ colors: {} });
  await pending;
  expect(laterCalls('/teacher-colors/', 'PUT')).toEqual([]);
});

it.each([200, 422])('never repeats the old student update after a late %i', async status => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const finish = holdRequest((url, method) => method === 'PUT' && url.endsWith('/students/99'));
  page.showStudentModal = true;
  page.editingStudentId = 99;
  page.studentForm.name = '合成學生';
  const pending = page.submitStudent();
  await finish({}, status);
  await pending;
  expect(laterCalls('/students/', 'PUT')).toEqual([]);
  expect(laterCalls('/bind-card')).toEqual([]);
});

it.each(['teacher_courses', 'all'])('does not reopen a %s course precheck after switching accounts', async precheck_scope => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const finish = holdRequest(url => url.endsWith('/students/99/active-courses'));
  const pending = page.openAddCourse({ id: 99 });
  await finish({ courses: [], precheck_scope });
  expect(confirmState.value).toBeNull();
  await pending;
  expect(laterCalls('/rooms?')).toEqual([]);
});

it('does not invite the next account to apply a previous renewal preview', async () => {
  await openPage('course-mgmt', CourseManagement);
  const page = app.getComponent(CourseManagement).vm.$.setupState;
  const finish = holdRequest(url => url.endsWith('/leave-successor-shift/preview'));
  const pending = page.shiftSkippedBulkLeave({ class_session_id: renewalPreview.leave_session.id });
  await finish({ ...renewalPreview, eligible: true, apply_enabled: true, blockers: [] });
  expect(confirmState.value).toBeNull();
  await pending;
  expect(laterCalls('/leave-successor-shift/apply')).toEqual([]);
});

it('closes a package preview if the button was removed before the answer', async () => {
  let finish;
  fetchMock.mockImplementationOnce(() => new Promise(resolve => { finish = resolve; }));
  const button = shallowMount(SharedPoolRebalanceButton, { props: { packageId: 17 } });
  await button.get('button').trigger('click');
  expect(laterCalls('/course-packages/17/rebalance')).toHaveLength(1);
  button.unmount();
  finish(new Response(JSON.stringify({ subjects: [], remaining_sessions: 5 })));
  await flushPromises();
  expect(confirmState.value).toBeNull();
  expect(laterCalls('/course-packages/17/rebalance')).toHaveLength(1);
});

it.each([200, 422, 'offline'])('submits a student edit once and preserves unconfirmed edits (%s)', async status => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.showStudentModal = true;
  page.editingStudentId = 99;
  page.studentForm.name = '合成學生';
  page.studentForm.notes = '';
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (init?.method !== 'PUT') return original(url, init);
    if (status === 'offline') return Promise.reject(new TypeError('offline'));
    return Promise.resolve(new Response('{}', { status }));
  });
  await Promise.all([page.submitStudent(), page.submitStudent()]);
  await flushPromises();
  const writes = laterCalls('/students/99', 'PUT');
  expect(writes).toHaveLength(1);
  expect(JSON.parse(writes[0][1].body).notes).toBe('');
  expect(page.showStudentModal).toBe(status !== 200);
  if (status !== 200) {
    expect(page.studentForm.name).toBe('合成學生');
    expect(page.studentSaveError).toBeTruthy();
  }
});

async function editCalendar() {
  await openPage('calendar', SmartCalendar);
  const page = app.getComponent(SmartCalendar).vm.$.setupState;
  const lesson = { student_id: 99, teacher_id: 101, subject: '合成', start_time: '13:00', end_time: '14:00', duration_hours: 1 };
  page.courses = [{ ...lesson, id: 8, day_of_week: 2 }, { ...lesson, id: 9, day_of_week: 3 }];
  page.editingCourseId = 8;
  page.editingActionDate = '2026-12-15';
  page.sessionDatesByCourseId = { 8: [{ id: 16, session_date: '2026-12-15', start_time: '13:00' }] };
  Object.assign(page.modalForm, lesson);
  page.showModal = true;
  vi.stubGlobal('alert', vi.fn());
  return page;
}

it('does not offer an old contract or move its lesson on the next account', async () => {
  const page = await editCalendar();
  page.moveContract = { open: true, targetId: 9, reason: '合成說明' };
  vi.stubGlobal('confirm', vi.fn(() => true));
  const finish = holdRequest(url => url.endsWith('/16/reassign-contract'));
  const pending = page.submitMoveContract();
  const counts = { old: { id: 8 }, new: { id: 9 } };
  await finish({ before: counts, after: counts, warnings: [] });
  await pending;
  expect(confirm).not.toHaveBeenCalled();
  expect(laterCalls('/reassign-contract')).toEqual([]);
  expect(alert).not.toHaveBeenCalled();
});

it('stops a sibling course edit after the account switch', async () => {
  const page = await editCalendar();
  const finish = holdRequest((url, method) => method === 'PUT' && url.endsWith('/student-classes/8'));
  const pending = page.submitModal();
  await finish({});
  await pending;
  expect(laterCalls('/student-classes/', 'PUT')).toEqual([]);
  expect(alert).not.toHaveBeenCalled();
});

it('submits both sibling courses once when the account stays the same', async () => {
  const page = await editCalendar();
  await page.submitModal();
  expect(laterCalls('/student-classes/', 'PUT').map(([url]) => String(url).split('/').at(-1))).toEqual(['8', '9']);
  expect(alert).toHaveBeenCalledWith('已儲存');
});

it('does not continue a backfill as a different account', async () => {
  await openPage('course-mgmt', CourseManagement);
  const page = app.getComponent(CourseManagement).vm.$.setupState;
  vi.stubGlobal('alert', vi.fn());
  Object.assign(page.backfillForm, { student_id: 99, teacher_id: 101, sessions_purchased: 6 });
  page.backfillSelectedDates = ['2026-12-14'];
  const finish = holdRequest((url, method) => method === 'POST' && url.endsWith('/student-classes'));
  const pending = page.submitBackfill();
  await finish({ id: 8 });
  await pending;
  expect(laterCalls('/learning-records/', 'POST')).toEqual([]);
  expect(laterCalls('/students/', 'PUT')).toEqual([]);
  expect(alert).not.toHaveBeenCalled();
});

it('stops a paired write when another tab changes the stored account before this tab remounts', async () => {
  await openPage('calendar', SmartCalendar);
  const page = app.getComponent(SmartCalendar).vm.$.setupState;
  page.editingException = { original_id: 101, original_schedule_id: 102 };
  page.showModal = true;
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (String(url).endsWith('/schedules/101')) localStorage.setItem('alltrue_session',
      JSON.stringify({ user: { ...user, id: 411 }, access_token: 'offline-other' }));
    return original(url, init);
  });
  const pending = page.deleteException();
  settleConfirm(true);
  await pending;
  expect(laterCalls('/schedules/101', 'DELETE')).toHaveLength(1);
  expect(laterCalls('/schedules/102', 'DELETE')).toEqual([]);
});

it.each(['bills', 'receipts'])('never downloads a late %s export for the next account', async kind => {
  await openPage('tuition-collect', TuitionCollectionPage);
  const page = app.getComponent(TuitionCollectionPage).vm.$.setupState;
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
  vi.stubGlobal('URL', class extends URL {
    static createObjectURL() { return 'blob:offline'; }
    static revokeObjectURL() {}
  });
  const finish = holdRequest(url => url.includes('/export'));
  const pending = kind === 'bills' ? page.exportBills({ items: [{ id: 8 }] }) : page.exportAccountingCSV();
  await finish({ data: [{ student_name: '合成學生' }] });
  await pending;
  expect(click).not.toHaveBeenCalled();
});

it.each(['account', 'role', 'logout', 'clear'])('retires the old tab on a storage %s without changing the other login', async kind => {
  await openPage('calendar', SmartCalendar);
  await openRecord('calendar');
  const next = { ...user, id: kind === 'account' ? 411 : user.id, role: kind === 'role' ? 'teacher' : user.role };
  const id = 'alltrue_session';
  const oldValue = localStorage.getItem(id);
  const newValue = ['logout', 'clear'].includes(kind) ? null : JSON.stringify({ user: next, access_token: 'other-fixture' });
  if (newValue) localStorage.setItem(id, newValue);
  else localStorage.removeItem(id);
  window.dispatchEvent(new StorageEvent('storage', kind === 'clear' ? {} : { key: id, oldValue, newValue }));
  await flushPromises();
  expect(app.findComponent(SmartCalendar).exists()).toBe(false);
  expect(app.text()).toContain('登入狀態已變更');
  expect(app.get('a[href="/"]').text()).toContain('重新開啟');
  expect(localStorage.getItem(id)).toBe(newValue);
  expect(selected('calendar')?.studentClassId).toBeFalsy();
});

it('ignores other tabs changing unrelated settings or refreshing the same account', async () => {
  await openPage('calendar', SmartCalendar);
  await openRecord('calendar');
  const newValue = JSON.stringify({ user, access_token: 'fresh-fixture' });
  localStorage.setItem('alltrue_session', newValue);
  window.dispatchEvent(new StorageEvent('storage', { key: 'app_branch', newValue: '15' }));
  window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session', newValue }));
  await flushPromises();
  expect(selected('calendar')?.studentClassId).toBe(4242);
  expect(app.text()).not.toContain('登入狀態已變更');
});

it.each(['same', 'new', 'refused'])('uses the card endpoint only for explicit re-binding (%s)', async kind => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const student = page.students.find(s => s.id === 99);
  page.editStudent({ ...student, rfid: 'fixture-original' });
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (String(url).includes('/temp-rfid')) return new Response(JSON.stringify({ data: { rfid: 'fixture-change' } }));
    if (String(url).endsWith('/bind-card')) return new Response('{}', { status: kind === 'refused' ? 422 : 200 });
    return original(url, init);
  });
  if (kind !== 'same') await page.bindRfidFromTemp();
  await page.submitStudent();
  await flushPromises();
  const writes = laterCalls('/students/99', 'PUT');
  expect(writes).toHaveLength(1);
  expect(JSON.parse(writes[0][1].body)).not.toHaveProperty('rfid');
  const binds = laterCalls('/bind-card', 'POST');
  expect(binds).toHaveLength(kind === 'same' ? 0 : 1);
  if (kind !== 'same') expect(JSON.parse(binds[0][1].body)).toEqual({ rfid: 'fixture-change' });
  expect(page.showStudentModal).toBe(kind === 'refused');
  if (kind === 'refused') expect(page.studentSaveError).toContain('卡片');
});

it.each([200, 422])('does not put a late card or its error on a different open student (%i)', async status => {
  vi.stubGlobal('alert', vi.fn());
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ id: 99, name: '甲同學' });
  const original = fetchMock.getMockImplementation();
  let release;
  fetchMock.mockImplementation((url, init) => String(url).includes('/temp-rfid')
    ? new Promise(resolve => { release = () => resolve(new Response(JSON.stringify({ data: { rfid: 'fixture-original' } }), { status })); })
    : original(url, init));
  const pending = page.bindRfidFromTemp();
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  page.closeStudentModal();
  page.editStudent({ id: 98, name: '乙同學' });
  release();
  await pending;
  expect(page.studentForm.rfid).toBe('');
  expect(alert).not.toHaveBeenCalled();
  expect(laterCalls('/bind-card', 'POST')).toEqual([]);
});

it.each(['same', 'refreshed', 'changed'])('applies badge expiry to the issuing session only (%s)', async kind => {
  await openPage('calendar', SmartCalendar);
  const original = fetchMock.getMockImplementation();
  const signOut = vi.spyOn(supabase.auth, 'signOut').mockResolvedValue({});
  let answer;
  fetchMock.mockImplementation((url, init) => String(url).includes('/notifications/unread-count?')
    ? new Promise(resolve => { answer = () => resolve(new Response('{}', { status: 401 })); })
    : original(url, init));
  const pending = state().runBadgeRefresh();
  await vi.waitFor(() => expect(answer).toBeTypeOf('function'));
  if (kind !== 'same') {
    const next = { user: { ...user, id: kind === 'changed' ? 411 : user.id }, access_token: 'offline-next' };
    localStorage.setItem('alltrue_session', JSON.stringify(next));
    window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session', newValue: JSON.stringify(next) }));
    await flushPromises();
  }
  answer();
  await pending;
  expect(signOut).toHaveBeenCalledTimes(kind === 'same' ? 1 : 0);
  if (kind !== 'same') expect(JSON.parse(localStorage.getItem('alltrue_session')).access_token).toBe('offline-next');
});

it.each([[200, 'headers'], [401, 'headers'], [200, 'body']])('does not replace a login in storage when the old profile answers %i before the storage event (%s)', async (status, phase) => {
  await openPage('students', StudentsList);
  const original = fetchMock.getMockImplementation();
  const signOut = vi.spyOn(supabase.auth, 'signOut').mockResolvedValue({});
  const next = JSON.stringify({ user: { ...user, id: 411 }, access_token: 'offline-other' });
  fetchMock.mockImplementation((url, init) => {
    if (!String(url).endsWith('/me')) return original(url, init);
    if (phase === 'body') return Promise.resolve({ ok: true, status, json: async () => {
      localStorage.setItem('alltrue_session', next);
      return user;
    } });
    localStorage.setItem('alltrue_session', next);
    return Promise.resolve(new Response(JSON.stringify(user), { status }));
  });
  await state().fetchProfile(String(user.id));
  expect(signOut).not.toHaveBeenCalled();
  expect(localStorage.getItem('alltrue_session')).toBe(next);
});

it('creates a student with a scanned card once even on double submit', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.openAddStudent();
  page.studentForm.name = '合成新增';
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => String(url).includes('/temp-rfid')
    ? new Response(JSON.stringify({ data: { rfid: 'fixture-new' } }))
    : original(url, init));
  await page.bindRfidFromTemp();
  await Promise.all([page.submitStudent(), page.submitStudent()]);
  const posts = laterCalls('/students', 'POST');
  expect(posts).toHaveLength(1);
  expect(JSON.parse(posts[0][1].body)).toMatchObject({ name: '合成新增', branch_id: 9, rfid: 'fixture-new' });
  expect(laterCalls('/bind-card')).toEqual([]);
  expect(page.showStudentModal).toBe(false);
});

it('never tries to change courses on a refused student status edit', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ id: 99, name: '合成學生', status: 'active' });
  page.studentForm.status = 'paused';
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => init?.method === 'PUT'
    ? new Response('{}', { status: 422 }) : original(url, init));
  await page.submitStudent();
  expect(laterCalls('/students/99', 'PUT')).toHaveLength(1);
  expect(laterCalls('/student-classes', 'PUT')).toEqual([]);
  expect(page.showStudentModal).toBe(true);
  expect(page.studentForm.status).toBe('paused');
});

it('stops a backfill before the compatibility write when another account appears during token lookup', async () => {
  await openPage('course-mgmt', CourseManagement);
  const page = app.getComponent(CourseManagement).vm.$.setupState;
  Object.assign(page.backfillForm, { student_id: 99, teacher_id: 101, sessions_purchased: 6 });
  page.backfillSelectedDates = ['2026-12-14'];
  supabase.auth.getSession.mockImplementationOnce(async () => {
    localStorage.setItem('alltrue_session', JSON.stringify({ user: { id: 411 }, access_token: 'offline-other' }));
    return { data: { session: null } };
  });
  await page.submitBackfill();
  expect(laterCalls('/student-classes', 'POST').filter(([url]) => String(url).endsWith('/student-classes'))).toEqual([]);
  expect(laterCalls('/students/', 'PUT')).toEqual([]);
});

it.each([true, false])('applies exactly the confirmed package when it is still current (%s)', async same => {
  fetchMock.mockImplementation(async () => new Response(JSON.stringify({ subjects: [], remaining_sessions: 5 })));
  const button = shallowMount(SharedPoolRebalanceButton, { props: { packageId: 17 } });
  try {
    await button.get('button').trigger('click');
    await flushPromises();
    expect(confirmState.value?.message).toContain('5 堂');
    if (!same) await button.setProps({ packageId: 18 });
    settleConfirm(true);
    await flushPromises();
    const writes = laterCalls('/rebalance', 'POST').map(([url, init]) => [String(url).split('/').at(-2), JSON.parse(init.body).dry_run]);
    expect(writes).toEqual(same ? [['17', true], ['17', false]] : [['17', true]]);
    expect(button.emitted('done')?.length ?? 0).toBe(same ? 1 : 0);
  } finally { button.unmount(); }
});
