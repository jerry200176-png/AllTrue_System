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
    global: { stubs: { KeepAlive: false, NotificationsCenter: false, SmartCalendar: false, StudentsList: false, CourseManagement: false }, renderStubDefaultSlot: true },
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
