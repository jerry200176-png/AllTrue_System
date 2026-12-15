import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import App from '../../App.vue';
import { supabase } from '../../supabase';
import { getRecentMessages, recordUserMessage } from '../../lib/recentApiFailures';
import { getPageSnapshot } from '../../lib/pageDiagnostics';
import TuitionCollectionPage from '../../pages/TuitionCollectionPage.vue';
import SmartCalendar from '../../pages/SmartCalendar.vue';

// Use the real app switcher, page cache and report providers. Stub the network and dialog bodies.
const campuses = [{ id: 9, name: '合成甲校' }, { id: 15, name: '合成乙校' }];
let user, app, authChanged;
beforeEach(() => {
  user = { id: 410, name: '合成主任', role: 'director', campuses: [9, 15], must_change_password: false, capabilities: [] };
  const session = { access_token: 'offline-fixture', user };
  localStorage.setItem('alltrue_session', JSON.stringify(session));
  localStorage.setItem('app_branch', '9');
  sessionStorage.setItem('alltrue_brand_intro_seen_token', session.access_token);
  vi.spyOn(supabase.auth, 'getSession').mockResolvedValue({ data: { session }, error: null });
  vi.spyOn(supabase.auth, 'onAuthStateChange').mockImplementation(fn => { authChanged = fn; });
  vi.stubGlobal('fetch', vi.fn(async input => {
    const path = new URL(String(input), 'https://fixture.invalid').pathname;
    const data = path.endsWith('/me') ? user : /\/(branches|campuses)$/.test(path) ? campuses
      : path.endsWith('/me/pin/status') ? { verified: true, pin_set: true }
      : path.endsWith('/students') ? [{ id: 99, name: '合成學生', status: 'active' }]
      : path.includes('/notifications') ? { data: [], unread_count: 0 } : [];
    return new Response(JSON.stringify(data), { headers: { 'Content-Type': 'application/json' } });
  }));
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  vi.stubGlobal('__APP_BUILD_TIME__', '2026-12-15T08:00:00Z');
  vi.stubGlobal('scrollTo', vi.fn());
});
afterEach(() => {
  app?.unmount();
  app = null;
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
    global: { stubs: { KeepAlive: false, TuitionCollectionPage: false, SmartCalendar: false }, renderStubDefaultSlot: true },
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
