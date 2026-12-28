import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';
import ProfileCenterPage from '../../pages/ProfileCenterPage.vue';
import {
  getMe, getNotificationPrefs, getSecuritySummary, logoutOtherSessions, revokeSession, uploadAvatar,
} from '../../lib/profileService';

vi.mock('../../lib/profileService', () => ({
  getMe: vi.fn(),
  getNotificationPrefs: vi.fn(),
  getSecuritySummary: vi.fn(),
  logoutOtherSessions: vi.fn(),
  revokeSession: vi.fn(),
  uploadAvatar: vi.fn(),
  updateMe: vi.fn(),
  updateNotificationPrefs: vi.fn(),
}));

const director = { role: 'director', notification_preferences: {}, security_summary: {} };
const save = (id = 42, role = 'director', token = 'fixture') =>
  localStorage.setItem('alltrue_session', JSON.stringify({ user: { id, role }, access_token: token }));
function deferred() {
  let resolve, reject;
  const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
  return { promise, resolve, reject };
}
let view;
function open() {
  view = shallowMount(ProfileCenterPage, { props: { token: 'fixture', branchId: 9 } });
  return view.vm.$.setupState;
}
function leave() {
  view?.unmount();
  view = null;
}

beforeEach(() => {
  save();
  getMe.mockResolvedValue(director);
  getNotificationPrefs.mockResolvedValue({ data: {} });
  getSecuritySummary.mockResolvedValue({ data: {} });
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => [] })));
});
afterEach(() => {
  leave();
  localStorage.removeItem('alltrue_session');
  vi.unstubAllGlobals();
  vi.resetAllMocks();
});

it.each(['leave', 'account', 'role', 'logout'])('retires a delayed profile before any secondary reads (%s)', async kind => {
  const first = deferred();
  save(42, 'teacher');
  getMe.mockReturnValueOnce(first.promise);
  const prev = open();
  if (kind === 'leave') {
    leave();
    save();
    open();
  } else if (kind === 'account') save(17, 'teacher');
  else if (kind === 'role') save();
  else localStorage.removeItem('alltrue_session');

  first.resolve({ role: 'teacher', name: '合成教師' });
  await flushPromises();
  expect(prev.profileForm.name).toBe('');
  expect(fetch).not.toHaveBeenCalled();
  expect(getNotificationPrefs).not.toHaveBeenCalled();
  expect(getSecuritySummary).not.toHaveBeenCalled();
});

it('stops between the two option bodies if the profile closes', async () => {
  const first = deferred();
  const subjects = vi.fn(async () => []);
  save(42, 'teacher');
  getMe.mockResolvedValueOnce({ role: 'teacher' });
  fetch.mockResolvedValueOnce({ json: () => first.promise }).mockResolvedValueOnce({ json: subjects });
  const prev = open();
  await flushPromises();
  expect(fetch).toHaveBeenCalledTimes(2);
  leave();
  first.resolve([{ id: 9, name: '合成校' }]);
  await flushPromises();
  expect(subjects).not.toHaveBeenCalled();
  expect(prev.branchOptions).toEqual([]);
  expect(getNotificationPrefs).not.toHaveBeenCalled();
});

it.each(['success', 'failure'])('does not follow stale preferences with a security read (%s)', async kind => {
  const prefs = deferred();
  getMe.mockResolvedValueOnce({ role: 'director' });
  getNotificationPrefs.mockReturnValueOnce(prefs.promise);
  open();
  await flushPromises();
  expect(getNotificationPrefs).toHaveBeenCalledTimes(1);
  leave();
  if (kind === 'success') prefs.resolve({ data: {} });
  else prefs.reject(new Error('offline'));
  await flushPromises();
  expect(getSecuritySummary).not.toHaveBeenCalled();
});

it('keeps the same profile across tabs, campuses and a credential refresh', async () => {
  const first = deferred();
  getMe.mockReturnValueOnce(first.promise);
  const state = open();
  state.setActiveTab('notifications');
  save(42, 'director', 'renewed');
  await view.setProps({ token: 'renewed', branchId: 15 });
  first.resolve({ role: 'director', name: '合成主任' });
  await flushPromises();
  expect(state.profileForm.name).toBe('合成主任');
  expect(getNotificationPrefs).toHaveBeenCalledWith('renewed');
  expect(getSecuritySummary).toHaveBeenCalledWith('renewed');
  expect(state.loading).toBe(false);
});

it.each(['ack', 'offline', 'readback'])('does not apply or recheck a photo in a later visit (%s)', async kind => {
  const wait = deferred();
  const state = open();
  await flushPromises();
  if (kind === 'readback') {
    uploadAvatar.mockRejectedValueOnce(new Error('offline'));
    getMe.mockReturnValueOnce(wait.promise);
  } else uploadAvatar.mockReturnValueOnce(wait.promise);
  const sending = state.submitAvatarFile(new File(['jpg'], 'fixture.jpg'));
  await flushPromises();
  expect(uploadAvatar).toHaveBeenCalledTimes(1);
  expect(getMe).toHaveBeenCalledTimes(kind === 'readback' ? 2 : 1);
  save(58);
  if (kind === 'offline') wait.reject(new Error('offline'));
  else wait.resolve({ avatar_url: '/fixture.jpg' });
  await sending;
  expect(getMe).toHaveBeenCalledTimes(kind === 'readback' ? 2 : 1);
  expect(state.avatarUrl).toBe('');
  expect(view.emitted('profile-updated')).toBeUndefined();
});

it.each(['others', 'one'])('does not read the next session list after leaving (%s)', async kind => {
  const wait = deferred();
  const action = kind === 'others' ? logoutOtherSessions : revokeSession;
  action.mockReturnValueOnce(wait.promise);
  const state = open();
  await flushPromises();
  const pending = kind === 'others' ? state.handleLogoutOtherDevices() : state.handleRevokeSession(17);
  expect(action).toHaveBeenCalledTimes(1);
  leave();
  wait.resolve({ revoked_count: 1 });
  await pending;
  expect(action).toHaveBeenCalledTimes(1);
  expect(getSecuritySummary).not.toHaveBeenCalled();
});

it('keeps a delayed session list off a page whose owner has changed', async () => {
  const wait = deferred();
  getSecuritySummary.mockReturnValueOnce(wait.promise);
  const state = open();
  await flushPromises();
  const read = state.refreshSecurity();
  save(51);
  wait.resolve({ data: { active_sessions: [{ id: 7 }] } });
  await read;
  expect(state.securitySummary.active_sessions).toEqual([]);
});
