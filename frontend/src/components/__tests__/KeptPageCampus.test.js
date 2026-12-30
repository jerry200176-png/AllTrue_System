import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import { settleConfirm } from '../../composables/useConfirmDialog';
import { installScheduleWarnings } from '../../lib/scheduleWarnings';
import { useToast } from '../../composables/useToast';
import { readActingAs, writeActingAs } from '../../lib/staffActingContext';
import { branches } from '../../lib/useBranches';
import NotificationsCenter from '../../pages/NotificationsCenter.vue';
import App from '../../App.vue';
import { supabase } from '../../supabase';
import { getRecentMessages } from '../../lib/recentApiFailures';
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
  vi.stubGlobal('__alltrueActingAsFetchBridge', false);
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal('__APP_BUILD_TIME__', '2026-12-15T08:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
});
afterEach(() => {
  settleConfirm(false);
  app?.unmount();
  app = null;
  // /campuses replaces a module-level list that survives unmount. The next
  // independent app starts with the public fixture, never the last director's subset.
  branches.value = campuses.map(campus => ({ ...campus }));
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
    global: { stubs: { KeepAlive: false, NotificationsCenter: false, TuitionCollectionPage: false, SmartCalendar: false, StudentsList: false, CourseManagement: false }, renderStubDefaultSlot: true },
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

const laterCalls = (path, method) => fetchMock.mock.calls.filter(([url, init]) =>
  String(url).includes(path) && (!method || init?.method === method));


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


it('cancels the queued badge rerun when the login changes in another tab', async () => {
  await openPage('students', StudentsList);
  const original = fetchMock.getMockImplementation();
  let release;
  fetchMock.mockClear().mockImplementation((url, init) => String(url).includes('/notifications/unread-count?') && !release
    ? new Promise(resolve => { release = () => resolve(new Response('{}')); })
    : original(url, init));
  const first = state().refreshUnreadNotifications();
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  expect(state().refreshUnreadNotifications()).toBe(first);
  const next = JSON.stringify({ user: { ...user, id: 411 }, access_token: 'offline-other' });
  localStorage.setItem('alltrue_session', next);
  window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session', newValue: next }));
  release();
  await first;
  expect(laterCalls('/notifications/unread-count?')).toHaveLength(1);
});

const changeLogin = (kind, event) => {
  const key = 'alltrue_session';
  const newValue = kind === 'logout' ? null : JSON.stringify({
    user: { ...user, id: kind === 'account' ? 411 : user.id, role: kind === 'role' ? 'teacher' : user.role },
    access_token: 'offline-next',
  });
  if (newValue) localStorage.setItem(key, newValue);
  else localStorage.removeItem(key);
  localStorage.setItem('app_branch', '15');
  if (event) window.dispatchEvent(new StorageEvent('storage', { key, newValue }));
  return newValue;
};

it.each([
  ['session', 'account', true],
  ['session', 'logout', false],
  ['session', 'role', false],
  ['me', 'account', false],
  ['me', 'logout', true],
  ['campuses', 'account', true],
  ['campuses', 'account', false],
])('cancels startup during %s on %s (storage event %s)', async (step, kind, event) => {
  const original = fetchMock.getMockImplementation();
  const session = JSON.parse(localStorage.getItem('alltrue_session'));
  let release;
  if (step === 'session') {
    supabase.auth.getSession.mockImplementationOnce(() => new Promise(resolve => {
      release = () => resolve({ data: { session }, error: null });
    }));
  }
  fetchMock.mockImplementation((url, init) => {
    if (String(url).endsWith('/' + step)) return new Promise(resolve => {
      release = () => resolve(new Response(JSON.stringify(step === 'me' ? user : [campuses[0]])));
    });
    return original(url, init);
  });
  history.replaceState({}, '', '/?app_page=students');
  app = shallowMount(App, { global: { stubs: { StudentsList: false, KeepAlive: false } } });
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  fetchMock.mockClear();
  const next = changeLogin(kind, event);
  release();
  await flushPromises();
  await flushPromises();
  expect(laterCalls('/me')).toHaveLength(0);
  expect(laterCalls('/campuses')).toHaveLength(0);
  expect(laterCalls('/students')).toHaveLength(0);
  expect(localStorage.getItem('alltrue_session')).toBe(next);
  expect(localStorage.getItem('app_branch')).toBe('15');
  expect(app.text()).toContain('登入狀態已變更');
  expect(app.findComponent(StudentsList).exists()).toBe(false);
});

it('preserves a rotated credential when the account page reports success', async () => {
  await openPage('students', StudentsList);
  const fresh = { user, access_token: 'offline-new' };
  localStorage.setItem('alltrue_session', JSON.stringify(fresh));
  await state().onProfileUpdated({ must_change_password: false });
  await state().onPasswordChangeComplete();
  expect(state().session.access_token).toBe(fresh.access_token);
  expect(JSON.parse(localStorage.getItem('alltrue_session')).access_token).toBe(fresh.access_token);
  expect(state().active).toBe('director');
});

it('ignores a queued auth callback once another tab took over', async () => {
  await openPage('students', StudentsList);
  const next = changeLogin('account', true);
  fetchMock.mockClear();
  await authChanged('SIGNED_OUT', null);
  expect(localStorage.getItem('alltrue_session')).toBe(next);
  expect(fetchMock).not.toHaveBeenCalled();
});

function delayWrite(match) {
  let reply;
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (!reply && match(String(url), init)) return new Promise(resolve => { reply = resolve; });
    return original(url, init);
  });
  return async (body, status, headers = {}) => {
    await vi.waitFor(() => expect(reply).toBeTypeOf('function'));
    await app.get('#sidebar-branch-select').setValue('15');
    await flushPromises();
    fetchMock.mockClear();
    reply(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } }));
    await flushPromises();
  };
}

it('does not replay a PUT or clear the role on a refusal after a campus switch', async () => {
  writeActingAs('director');
  await openPage('students', StudentsList);
  const reply = delayWrite((url, init) => url.endsWith('/students/99') && init?.method === 'PUT');
  const pending = window.fetch('/api/v1/students/99', { method: 'PUT', body: '{}' });
  await reply({ code: 'acting_context_denied', message: 'Forbidden' }, 403);
  expect((await pending).status).toBe(403);
  expect(laterCalls('/students/99', 'PUT')).toHaveLength(0);
  expect(readActingAs()).toBe('director');
});

it.each([false, true])('blocks new API requests from an obsolete tab (event received %s)', async sent => {
  await openPage('students', StudentsList);
  const next = changeLogin('account', sent);
  fetchMock.mockClear();
  const result = await window.fetch('/api/v1/students/99', { method: 'PUT', body: '{}' })
    .then(response => response.status, error => error.name);
  expect(laterCalls('/students/99', 'PUT')).toHaveLength(0);
  expect(result).toBe('AbortError');
  expect(localStorage.getItem('alltrue_session')).toBe(next);
  await flushPromises();
  expect(app.text()).toContain('登入狀態已變更');
});

it('keeps a late substitution warning out of the next campus and its feedback', async () => {
  installScheduleWarnings();
  await openPage('course-mgmt', CourseManagement);
  const page = app.getComponent(CourseManagement).vm.$.setupState;
  page.substituteV2SessionId = 83;
  const reply = delayWrite((url, init) => url.endsWith('/class-sessions/83/substitute') && init?.method === 'POST');
  const pending = page.onSubstituteV2Submit({ substitute_teacher_id: 101 });
  await reply({ substitute_teacher_id: 101 }, 200, { 'X-Schedule-Warnings': encodeURIComponent('提醒：合成分校也有課。') });
  await pending;
  expect(useToast().toasts.some(t => t.title.includes('合成分校'))).toBe(false);
  expect(getRecentMessages().some(m => m.text.includes('合成分校'))).toBe(false);
});

it.each([200, 503])('ignores a delayed unread badge response from another campus (%s)', async status => {
  await openPage('students', StudentsList);
  const reply = delayWrite(url => url.includes('bugs/unread-badge?'));
  const pending = state().mergeBugUnreadBadge();
  await reply({ unread_count: 111 }, status);
  await pending;
  expect(state().badgeByType.bugs?.total).toBe(0);
});

it('never recovers a refused read in a different visit to the same campus', async () => {
  writeActingAs('director');
  await openPage('students', StudentsList);
  let release;
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => String(url) === '/api/v1/students/99' && !release
    ? new Promise(resolve => { release = () => resolve(new Response('{"code":"acting_context_denied"}', { status: 403 })); })
    : original(url, init));
  const pending = window.fetch('/api/v1/students/99');
  for (const id of ['15', '9']) {
    await app.get('#sidebar-branch-select').setValue(id);
    await flushPromises();
  }
  release();
  expect((await pending).status).toBe(403);
  expect(laterCalls('/api/v1/students/99').filter(([url]) => String(url).endsWith('/99'))).toHaveLength(1);
  expect(readActingAs()).toBe('director');
});

it.each(['role', 'account'])('reopening the retired tab uses the current role after a different %s', async kind => {
  writeActingAs('director');
  await openPage('students', StudentsList);
  const next = { ...user, role: 'teacher', id: kind === 'account' ? 411 : user.id, campuses: [15] };
  const login = { user: next, access_token: kind === 'account' ? 'offline-next' : 'offline-fixture' };
  localStorage.setItem('alltrue_acting_as', 'teacher');
  localStorage.setItem('alltrue_session', JSON.stringify(login));
  localStorage.setItem('app_branch', '15');
  window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session', newValue: JSON.stringify(login) }));
  await flushPromises();
  const href = app.get('a[href="/"]').attributes('href');
  app.unmount();
  history.replaceState({}, '', href);
  expect(localStorage.getItem('alltrue_acting_as')).toBe('teacher');
  vi.stubGlobal('fetch', fetchMock);
  vi.stubGlobal('__alltrueActingAsFetchBridge', false);
  supabase.auth.getSession.mockResolvedValue({ data: { session: login }, error: null });
  const original = fetchMock.getMockImplementation();
  fetchMock.mockClear().mockImplementation((url, init) => {
    if (!String(url).endsWith('/me')) return original(url, init);
    const mode = new Headers(init.headers).get('X-Acting-As');
    return Promise.resolve(Response.json({ ...next, role: mode, acting_as: mode, capabilities: ['director', 'teacher'] }));
  });
  branches.value = campuses;
  app = shallowMount(App);
  await vi.waitFor(() => expect(state().loading).toBe(false));
  expect([readActingAs(), state().role, state().active, state().currentBranch]).toEqual(['teacher', 'teacher', 'teacher-home', 15]);
  expect(JSON.parse(localStorage.getItem('alltrue_session')).user.role).toBe('teacher');
});

it.each([200, 401, 503, 'body', 'offline'])('loads a teacher profile under the refreshed credential at startup (%s)', async status => {
  user.role = 'teacher';
  user.campuses = [15];
  branches.value = campuses;
  localStorage.setItem('alltrue_session', JSON.stringify({ user, access_token: 'offline-fixture' }));
  const original = fetchMock.getMockImplementation();
  const rotate = () => {
    const next = JSON.stringify({ user, access_token: 'offline-next' });
    localStorage.setItem('alltrue_session', next);
    window.dispatchEvent(new StorageEvent('storage', { key: 'alltrue_session', newValue: next }));
  };
  const reads = [];
  fetchMock.mockImplementation(async (url, init) => {
    if (String(url).endsWith('/me')) {
      reads.push(new Headers(init.headers).get('Authorization'));
      if (reads.length === 1) {
        if (status === 'body') return { ok: true, status: 200, json: async () => { rotate(); return user; } };
        rotate();
        if (status === 'offline') throw new TypeError('offline');
        return Response.json(user, { status });
      }
    }
    return original(url, init);
  });
  app = shallowMount(App);
  await vi.waitFor(() => expect(state().loading).toBe(false));
  expect(reads).toEqual(['Bearer offline-fixture', 'Bearer offline-next']);
  expect(state().userProfile?.id).toBe(user.id);
  expect([state().active, state().currentBranch, state().retiredTab]).toEqual(['teacher-home', 15, false]);
});

it.each(['count', 'list', 'copy'])('ignores late notifications after switching campuses (%s)', async kind => {
  branches.value = campuses;
  vi.stubGlobal('alert', vi.fn());
  vi.stubGlobal('prompt', vi.fn());
  await openPage('notifications', NotificationsCenter);
  await flushPromises();
  const page = app.getComponent(NotificationsCenter).vm.$.setupState;
  const reply = delayWrite(url => url.includes({
    count: 'action-inbox/count?branch_id=9', list: '/notifications?', copy: '/payment-message/81',
  }[kind]));
  const pending = kind === 'count' ? page.refreshInboxCounts() : kind === 'list' ? page.loadNotifications()
    : page.copyTuitionMessage({ Payload: { student_id: 81 }, payload: { student_id: 81 } });
  await reply({ notifications_unread: 73, badge_total: 73, message: '合成繳費通知', data: [{ id: 81, Title: '合成通知' }] }, 200);
  await pending;
  await flushPromises();
  expect([state().currentBranch, state().unreadNotificationCount, state().inboxNeedsAttentionCount, page.unreadCount]).toEqual([15, 0, 0, 0]);
  expect(page.notifications).toEqual([]);
  expect(window.prompt).not.toHaveBeenCalled();
  expect(window.alert).not.toHaveBeenCalled();
});

it('releases the mobile menu scroll lock when the old page retires', async () => {
  await openPage('students', StudentsList);
  state().showMoreMenu = true;
  await flushPromises();
  expect(document.body.style.position).toBe('fixed');
  changeLogin('account', true);
  await flushPromises();
  expect(app.get('a[href="/"]').text()).toContain('重新開啟');
  expect(state().showMoreMenu).toBe(false);
  expect(document.body.style.position).toBe('');
  expect(document.body.style.top).toBe('');
});

it.each([true, false, 'repeated'])('rechecks a delayed campus list with the current login (event %s)', async event => {
  const original = fetchMock.getMockImplementation();
  const issued = [];
  let release;
  fetchMock.mockImplementation((url, init) => {
    if (!String(url).endsWith('/campuses')) return original(url, init);
    issued.push(new Headers(init.headers).get('Authorization'));
    if (issued.length === 1) {
      return new Promise(resolve => { release = () => resolve(Response.json([campuses[0]])); });
    }
    if (event === 'repeated') changeLogin('same', false);
    return Response.json([campuses[1]]);
  });
  app = shallowMount(App);
  await vi.waitFor(() => expect(release).toBeTypeOf('function'));
  const key = 'alltrue_session';
  const newValue = JSON.stringify({ user: { ...user, campuses: [15] }, access_token: 'offline-renewed' });
  localStorage.setItem(key, newValue);
  localStorage.setItem('app_branch', '15');
  if (event === true) window.dispatchEvent(new StorageEvent('storage', { key, newValue }));
  release();
  await vi.waitFor(() => expect(state().loading).toBe(false));
  expect(issued).toEqual(['Bearer offline-fixture', 'Bearer offline-renewed']);
  expect(localStorage.getItem('app_branch')).toBe('15');
  expect(state().directorBranchReady).toBe(event !== 'repeated');
  if (event !== 'repeated') {
    expect(state().currentBranch).toBe(15);
    expect(branches.value.map(b => b.id)).toEqual([15]);
  }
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

it('does not replay a student PUT or clear the role on a refusal after a campus switch', async () => {
  writeActingAs('director');
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.showStudentModal = true;
  page.editingStudentId = 99;
  page.studentForm.name = '合成學生';
  const reply = delayWrite((url, init) => url.endsWith('/students/99') && init?.method === 'PUT');
  const pending = page.submitStudent();
  await reply({ code: 'acting_context_denied', message: 'Forbidden' }, 403);
  await pending;
  expect(laterCalls('/students/99', 'PUT')).toHaveLength(0);
  expect(readActingAs()).toBe('director');
});

// The same student id may be opened again with a different draft.
function pauseOnce(matches) {
  let release;
  const normal = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (release || !matches(String(url), init?.method || 'GET')) return normal(url, init);
    return new Promise(resolve => { release = resolve; });
  });
  return async (data = {}, status = 200) => {
    await vi.waitFor(() => expect(release).toBeTypeOf('function'));
    release(new Response(JSON.stringify(data), { status }));
    await flushPromises();
  };
}

it.each([true, false])('keeps a draft only during the same continuous visit (cached %s)', async cached => {
  await openPage('students', StudentsList);
  const old = app.getComponent(StudentsList).vm.$.setupState;
  old.editStudent({ id: 99, name: '合成學生' });
  old.studentForm.notes = '未儲存的內容';
  await flushPromises();
  if (cached) {
    state().setActivePage('director');
    await flushPromises();
    state().setActivePage('students');
    await flushPromises();
    expect(app.getComponent(StudentsList).vm.$.setupState.studentForm.notes).toBe('未儲存的內容');
    state().setActivePage('director');
    await flushPromises();
  }
  await app.get('#sidebar-branch-select').setValue('15');
  await flushPromises();
  await app.get('#sidebar-branch-select').setValue('9');
  await flushPromises();
  state().setActivePage('students');
  await flushPromises();
  const fresh = app.getComponent(StudentsList).vm.$.setupState;
  expect(fresh.showStudentModal).toBe(false);
  expect(fresh.studentForm.notes).toBe('');
  expect(getPageSnapshot('students')?.studentId).toBeFalsy();
  await old.submitStudent();
  expect(laterCalls('/students/', 'PUT')).toHaveLength(0);
});

it('ignores late guardian and LINE loads after reopening the same student', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const release = pauseOnce(url => url.endsWith('/guardians'));
  const bindings = pauseOnce(url => url.endsWith('/line-bindings'));
  page.editStudent({ id: 99, name: '合成學生' });
  await flushPromises();
  page.closeStudentModal();
  page.editStudent({ id: 99, name: '合成學生' });
  await flushPromises();
  await release({ guardians: [{ id: 7, display_name: '舊資料' }] });
  await bindings({ bindings: [{ id: 7 }], can_issue_pairing_code: true });
  expect(page.guardians).toEqual([]);
  expect(page.lineBindings).toEqual([]);
  expect(page.canIssuePairingCode).toBe(false);
  expect(page.guardiansLoading).toBe(false);
});

it('does not carry the unsaved guardian draft to a different student', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ id: 99, name: '合成學生' });
  await flushPromises();
  page.guardianForm.display_name = '前一筆';
  page.closeStudentModal();
  page.editStudent({ id: 98, name: '另一位學生' });
  await flushPromises();
  expect(page.guardianForm.display_name).toBe('');
});

it('keeps the typed guardian draft when returning from the QR dialog', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ id: 99, name: '學生甲', branch_id: 9, parent_name: '已登記家長', parent_phone: '0900000000' });
  await flushPromises();
  expect(page.guardianForm.phone).toBe('0900000000');
  page.guardianForm.phone = '0900000001';
  page.openPairing({ id: 99, name: '學生甲', branch_id: 9 });
  expect(page.pairingStudent?.id).toBe(99);
  page.closePairing();
  await flushPromises();
  expect(page.guardianForm.phone).toBe('0900000001');
  expect(laterCalls('/guardians', 'POST')).toHaveLength(0);
});

it.each(['POST', 'DELETE'])('does not reload the previous guardian for a later editor after %s', async method => {
  vi.stubGlobal('confirm', () => true);
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent(page.students.find(s => s.id === 99));
  await flushPromises();
  const complete = pauseOnce((url, verb) => url.includes('/guardians') && verb === method);
  const pending = method === 'DELETE' ? page.removeGuardian(43) : page.addGuardian();
  await flushPromises();
  page.closeStudentModal();
  page.editStudent({ id: 98, name: '另一位學生' });
  page.guardianForm.display_name = '目前草稿';
  await flushPromises();
  fetchMock.mockClear();
  await complete();
  await pending;
  expect(laterCalls('/students/99/guardians')).toEqual([]);
  expect(page.guardianForm.display_name).toBe('目前草稿');
});

it('leaves the new editor alone after an earlier save succeeds', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent(page.students.find(s => s.id === 99));
  await flushPromises();
  const complete = pauseOnce((url, verb) => url.endsWith('/students/99') && verb === 'PUT');
  const pending = page.submitStudent();
  await flushPromises();
  page.closeStudentModal();
  page.editStudent({ id: 98, name: '另一位學生' });
  page.studentForm.notes = '新草稿';
  await complete();
  await pending;
  await flushPromises();
  expect(laterCalls('/students/98', 'PUT')).toEqual([]);
  expect(page.showStudentModal).toBe(true);
  expect(page.studentForm.notes).toBe('新草稿');
});

it('keeps the form open when the user cancels during a save, then shows the saved result', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent(page.students.find(s => s.id === 99));
  await flushPromises();
  const complete = pauseOnce((url, verb) => url.endsWith('/students/99') && verb === 'PUT');
  const pending = page.submitStudent();
  await flushPromises();
  page.dismissStudentModal();
  expect(page.showStudentModal).toBe(true);
  expect(page.editingStudentId).toBe(99);
  await complete();
  await pending;
  await flushPromises();
  expect(page.showStudentModal).toBe(false);
  expect(page.studentSaving).toBe(false);
});

async function switchCampus(id) {
  await app.get('#sidebar-branch-select').setValue(String(id));
  await flushPromises();
}

for (const [page, component, field, path, key] of [
  ['students', StudentsList, '#students-name-filter', '/students', 'search'],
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

it.each([422, 'offline'])('never treats a failed card change as confirmed or resends it on a normal save (%s)', async result => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ ...page.students.find(s => s.id === 99), rfid: 'fixed-original' });
  await flushPromises();
  const normal = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => {
    if (String(url).includes('/temp-rfid')) return new Response(JSON.stringify({ data: { rfid: 'pending-read' } }));
    if (String(url).endsWith('/bind-card')) return result === 422
      ? new Response(JSON.stringify({ error: 'rfid_already_bound', message: 'raw-detail' }), { status: 422 })
      : Promise.reject(new TypeError('offline'));
    return normal(url, init);
  });
  await page.bindRfidFromTemp();
  await page.submitStudent();
  expect(page.showStudentModal).toBe(true);
  expect(page.studentSaveError).toContain('學生資料已儲存');
  expect(page.studentSaveError).not.toContain('raw-detail');
  expect(page.studentForm.rfid).not.toBe('pending-read');
  expect(page.studentForm.pendingCard).toBeFalsy();
  if (result === 422) {
    expect(page.studentForm.rfid).toBe('fixed-original');
    expect(page.studentSaveError).toContain('已綁定');
  } else expect(page.studentForm.cardUnknown).toBe(true);
  await page.submitStudent();
  expect(laterCalls('/bind-card', 'POST')).toHaveLength(1);
});

it('never releases the current physical card for an unsaved replacement', async () => {
  vi.stubGlobal('confirm', () => true);
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ ...page.students.find(s => s.id === 99), rfid: 'fixed-original' });
  await flushPromises();
  const original = fetchMock.getMockImplementation();
  fetchMock.mockImplementation((url, init) => String(url).includes('/temp-rfid')
    ? new Response(JSON.stringify({ data: { rfid: 'new-card' } })) : original(url, init));
  await page.bindRfidFromTemp();
  expect(page.studentForm.pendingCard).toBe('new-card');
  await page.unbindStudentRfid();
  expect(laterCalls('/bind-card', 'DELETE')).toEqual([]);
  expect(page.studentForm.rfid).toBe('fixed-original');
});

it('uses one confirmed card removal and never sends that card on save', async () => {
  vi.stubGlobal('confirm', () => true);
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent({ ...page.students.find(s => s.id === 99), rfid: 'fixed-original' });
  await flushPromises();
  await Promise.all([page.unbindStudentRfid(), page.unbindStudentRfid()]);
  await flushPromises();
  expect(laterCalls('/students/99/bind-card', 'DELETE')).toHaveLength(1);
  expect(page.studentForm.rfid).toBe('');
  await page.submitStudent();
  expect(laterCalls('/bind-card', 'POST')).toEqual([]);
  expect(JSON.parse(laterCalls('/students/99', 'PUT')[0][1].body)).not.toHaveProperty('rfid');
});

it.each(['legacy', 'multi'])('submits the active parent fields and grade under %s mode', async mode => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const respond = pauseOnce(url => url.endsWith('/guardians'));
  page.editStudent({ ...page.students.find(s => s.id === 99), parent_name: '合成家長', parent_phone: '合成聯絡' });
  await respond({ guardians: [] }, mode === 'legacy' ? 404 : 200);
  page.studentForm.grade = 'J3';
  await page.submitStudent();
  await flushPromises();
  const body = JSON.parse(laterCalls('/students/99', 'PUT')[0][1].body);
  expect(body.grade).toBe('J3');
  expect(Object.hasOwn(body, 'parent_phone')).toBe(mode === 'legacy');
  expect(Object.hasOwn(body, 'parent_name')).toBe(mode === 'legacy');
});

it('does not send legacy guardian data before the guardian setting resolves', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const done = pauseOnce(url => url.endsWith('/guardians'));
  page.editStudent({ ...page.students.find(s => s.id === 99), parent_name: '合成家長' });
  await flushPromises();
  await page.submitStudent();
  await flushPromises();
  const puts = laterCalls('/students/99', 'PUT');
  await done({ guardians: [] });
  expect(puts.some(([, init]) => Object.hasOwn(JSON.parse(init.body), 'parent_name'))).toBe(false);
});


it('does not retry a prior partner-campus request from the next campus on a late 401', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const reply = delayWrite(url => url.endsWith('/campuses'));
  const pending = page.loadPartnerCampuses();
  await reply({}, 401);
  await pending;
  await flushPromises();
  expect(laterCalls('/campuses')).toEqual([]);
});

it('does not prevent a valid retry in the original campus', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  await flushPromises();
  const complete = pauseOnce(url => url.endsWith('/campuses'));
  fetchMock.mockClear();
  const pending = page.loadPartnerCampuses();
  await complete({}, 401);
  await pending;
  expect(laterCalls('/campuses')).toHaveLength(2);
  expect(page.currentBranchName).toBe('合成甲校');
});

it('cannot send stale legacy contacts when the guardian lookup fails', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  const done = pauseOnce(url => url.endsWith('/guardians'));
  page.editStudent({ ...page.students.find(s => s.id === 99), parent_phone: '合成聯絡' });
  await done({}, 503);
  await page.submitStudent();
  await flushPromises();
  expect(laterCalls('/students/99', 'PUT')).toHaveLength(1);
  expect(JSON.parse(laterCalls('/students/99', 'PUT')[0][1].body)).not.toHaveProperty('parent_phone');
});

it('accepts the empty course list without a second noncanonical read after saving', async () => {
  await openPage('students', StudentsList);
  const page = app.getComponent(StudentsList).vm.$.setupState;
  page.editStudent(page.students.find(s => s.id === 99));
  await flushPromises();
  fetchMock.mockClear();
  await page.submitStudent();
  await flushPromises();
  expect(laterCalls('/student-classes?branch_id=9')).toHaveLength(1);
  expect(page.campusCourseMap).toEqual({});
  expect(page.studentCourses).toEqual({});
});

const tuition = () => app.getComponent(TuitionCollectionPage).vm.$.setupState;
const showTuition = () => openPage('tuition-collect', TuitionCollectionPage);

it.each([['bookmark', 9], ['menu', 9], ['bookmark', 15], ['menu', 15]])(
  'opens the monthly roster after a teacher → director switch via %s on campus %i', async (entry, campus) => {
    const disjoint = campus !== 9;
    user.role = 'teacher';
    if (disjoint) user.campuses = [9];
    user.capabilities = ['director', 'teacher'];
    writeActingAs('teacher');
    localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'offline-fixture', user }));
    const original = fetchMock.getMockImplementation();
    fetchMock.mockImplementation((url, init) => {
      if (disjoint && String(url).endsWith('/campuses')) return Promise.resolve(Response.json([campuses[1]]));
      if (!String(url).endsWith('/me')) return original(url, init);
      const mode = new Headers(init.headers).get('X-Acting-As');
      const allowed = disjoint ? [mode === 'teacher' ? 9 : 15] : user.campuses;
      return Promise.resolve(Response.json({ ...user, campuses: allowed, role: mode, acting_as: mode }));
    });

    if (entry === 'bookmark') {
      await openPage('tuition-report', TuitionCollectionPage);
    } else {
      await openPage('calendar', SmartCalendar);
      expect(state().role).toBe('teacher');
      expect(state().currentBranch).toBe(9);
      state().tuitionInitialStudentId = 99;
      state().tuitionInitialCourseId = 4242;
      state().setActivePage('tuition-report');
      await vi.waitFor(() => expect(app.findComponent(TuitionCollectionPage).exists()).toBe(true));
      await flushPromises();
    }

    expect([readActingAs(), state().role, state().active]).toEqual(['director', 'director', 'tuition-collect']);
    expect(new URLSearchParams(location.search).get('app_page')).toBe('tuition-collect');
    expect(state().currentBranch).toBe(campus);
    expect(app.getComponent(TuitionCollectionPage).props('branchId')).toBe(campus);
    expect(tuition().activeAccountingTab).toBe('roster');
    expect([state().tuitionInitialStudentId, state().tuitionInitialCourseId]).toEqual([null, null]);
    expect(state().tuitionInitialTab).toBe('');
  },
);

it.each([false, true])('drops the old tuition drawer and report ids on A → B → A (cached=%s)', async away => {
  await showTuition();
  await openRecord('tuition-collect');
  const original = tuition();
  original.refundCourseId = 4242;
  original.slipOpen = true;
  original.slipClassId = 4242;
  if (away) {
    state().setActivePage('director');
    await flushPromises();
  }
  await switchCampus(15);
  if (away) {
    state().setActivePage('tuition-collect');
    await vi.waitFor(() => expect(app.findComponent(TuitionCollectionPage).exists()).toBe(true));
  }
  for (const branch of [15, 9]) {
    if (branch === 9) await switchCampus(9);
    expect(Number(app.getComponent(TuitionCollectionPage).props('branchId'))).toBe(branch);
    expect(tuition().ledgerOpen).toBe(false);
    expect(getPageSnapshot('tuition-collect')).toMatchObject({ ledger: null, slip: null, refundCourseId: null });
  }
});

it('keeps the tuition drawer in the same campus when changing pages or rotating a token', async () => {
  await showTuition();
  await openRecord('tuition-collect');
  const instance = app.getComponent(TuitionCollectionPage).vm.$.uid;
  state().setActivePage('director');
  await flushPromises();
  changeLogin('refresh', true);
  state().setActivePage('tuition-collect');
  await flushPromises();
  expect(app.getComponent(TuitionCollectionPage).vm.$.uid).toBe(instance);
  expect(selected('tuition-collect')?.studentClassId).toBe(4242);
});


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

it.each(['account', 'role', 'logout'])('stops a stale receipt lookup before void or reporting, without the %s storage event', async kind => {
  await showTuition();
  await openRecord('tuition-collect');
  const page = tuition();
  page.openVoidDialog({ id: 4242 });
  page.voidReason = '合成測試原因';
  const finish = pauseOnce(url => url.includes('/payment-reports?student_class_id='));
  const pending = page.confirmVoid();
  await vi.waitFor(() => expect(laterCalls('payment-reports?student_class_id=')).toHaveLength(1));
  changeLogin(kind, false);
  expect(getPageSnapshot('tuition-collect')).toBeNull();
  await finish({ data: [{ id: 88 }] });
  await pending;
  expect(laterCalls('/payment-reports/88/void')).toHaveLength(0);
});

it('will not dispatch a void after the campus changes while resolving the session', async () => {
  await showTuition();
  const page = tuition();
  page.openVoidDialog({ id: 4242, report_id: 88 });
  page.voidReason = '合成測試原因';
  let release;
  vi.mocked(supabase.auth.getSession).mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
  const pending = page.confirmVoid();
  expect(release).toBeTypeOf('function');
  await switchCampus(15);
  release({ data: { session: { access_token: 'new-fixture', user } } });
  await pending;
  expect(laterCalls('/payment-reports/88/void')).toHaveLength(0);
});

it.each([
  [{ package_id: 7, receipt_report_id: 55 }, 55],
  [{ package_id: 7, receipt_report_id: 55, report_id: 88 }, 88],
])('uses the captured package report for %o without looking up the anchor (#4011)', async (row, expected) => {
  await showTuition();
  const page = tuition();
  page.openVoidDialog({ id: 4242, ...row });
  page.voidReason = '合成原因';
  await page.confirmVoid();
  expect(laterCalls('payment-reports?student_class_id=')).toHaveLength(0);
  expect(laterCalls('/payment-reports/', 'PUT')).toHaveLength(1);
  expect(laterCalls(`/payment-reports/${expected}/void`, 'PUT')).toHaveLength(1);
});

it('one valid receipt lookup still voids once, even on a double submit', async () => {
  await showTuition();
  const page = tuition();
  page.openVoidDialog({ id: 4242 });
  page.voidReason = '合成原因';
  const finish = pauseOnce(url => url.includes('/payment-reports?student_class_id='));
  const pending = Promise.all([page.confirmVoid(), page.confirmVoid()]);
  await finish({ data: [{ id: 88 }] });
  await pending;
  expect(laterCalls('/payment-reports/88/void', 'PUT')).toHaveLength(1);
});

it.each(['bills', 'receipts'])('allows only same-visit %s downloads', async kind => {
  await showTuition();
  const page = tuition();
  const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
  vi.stubGlobal('URL', class extends URL {
    static createObjectURL() { return 'blob:offline'; }
    static revokeObjectURL() {}
  });
  const start = () => kind === 'bills' ? page.exportBills({ items: [{ id: 8 }] }) : page.exportAccountingCSV();
  const done = pauseOnce(url => url.includes('/export'));
  const valid = start();
  await done({ data: [{ student_name: '合成學生' }] });
  await valid;
  expect(click).toHaveBeenCalledOnce();
  const pending = pauseOnce(url => url.includes('/export'));
  const stale = start();
  await vi.waitFor(() => expect(laterCalls('/export')).toHaveLength(2));
  changeLogin('account', false);
  await pending({ data: [{ student_name: '合成學生' }] });
  await stale;
  expect(click).toHaveBeenCalledOnce();
});

it('closes an unfinished print preview and discards a late export after changing campuses', async () => {
  await showTuition();
  const popup = { document: { open: vi.fn(), write: vi.fn(), close: vi.fn() }, close: vi.fn(), print: vi.fn() };
  vi.spyOn(window, 'open').mockReturnValue(popup);
  const finish = delayWrite(url => url.includes('/payments/export'));
  const pending = tuition().exportAccountingPDF();
  await finish({ data: [{ student_name: '合成學生' }] }, 200);
  await pending;
  expect(popup.close).toHaveBeenCalled();
  expect(popup.document.open).not.toHaveBeenCalled();
  expect(popup.document.write).toHaveBeenCalledOnce();
  expect(popup.print).not.toHaveBeenCalled();
});

it('keeps an old export rejection out of the next campus warning and report', async () => {
  await showTuition();
  const page = tuition();
  const finish = delayWrite(url => url.includes('/payments/export'));
  const pending = page.exportAccountingCSV();
  await finish({ message: '合成舊校提示' }, 422);
  await pending;
  expect(useToast().toasts.some(t => t.title.includes('合成舊校提示'))).toBe(false);
  expect(getRecentMessages().some(t => t.text.includes('合成舊校提示'))).toBe(false);
});

it('never dispatches an export when the login changes while fetching the credential', async () => {
  await showTuition();
  let release;
  vi.mocked(supabase.auth.getSession).mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
  const pending = tuition().exportBills({ items: [{ id: 8 }] });
  expect(release).toBeTypeOf('function');
  changeLogin('role', false);
  release({ data: { session: { access_token: 'new-fixture', user } } });
  await pending;
  expect(laterCalls('/accounting/bills/export')).toHaveLength(0);
});

it('stops an old receipt check before its follow-up even after switching back', async () => {
  await showTuition();
  const page = tuition();
  const hold = pauseOnce(url => url.includes('/payment-reports?student_class_id='));
  page.openVoidDialog({ id: 4242 });
  page.voidReason = '合成原因';
  const pending = page.confirmVoid();
  await vi.waitFor(() => expect(laterCalls('payment-reports?student_class_id=')).toHaveLength(1));
  await switchCampus(15);
  await switchCampus(9);
  await hold({ data: [{ id: 88 }] });
  await pending;
  expect(laterCalls('/payment-reports/88/void')).toHaveLength(0);
  expect(tuition().voidDialogOpen).toBe(false);
});
