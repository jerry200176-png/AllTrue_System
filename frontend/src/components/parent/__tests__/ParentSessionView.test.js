import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import ParentPortal from '../../../pages/ParentPortal.vue';
import { reportExpiredParentLogin } from '../../../composables/useParentSession';
import {
  getParentDashboard, getParentNotificationPreferences, parentLogin, parentLoginLine,
  parentSwitchStudent, setParentNotificationPreferences,
} from '../../../api';

vi.mock('../../../api', () => ({
  getParentDashboard: vi.fn(), parentLogin: vi.fn(), parentLoginLine: vi.fn(), parentSwitchStudent: vi.fn(),
  getParentNotificationPreferences: vi.fn(), setParentNotificationPreferences: vi.fn(),
}));
vi.mock('../../../lib/adoptionTelemetry', () => ({ trackParentPortalEvent: vi.fn() }));

const key = 'parent_portal_token';
const first = { id: 31, campus_id: 9, campus_name: '新店', name: '甲同學', line_linked: true };
const second = { id: 32, campus_id: 16, campus_name: '木柵', name: '乙同學', line_linked: true };
const home = (student = first) => ({ student, students: [first, second], learning_records: [] });
let view;
const button = label => view.findAll('button').find(b => b.text().trim() === label);
const card = () => view.find('[data-guide="parent-student-card"]');
const loggedOut = () => view.find('[data-guide="parent-login-card"]').exists();
const saved = () => localStorage.getItem(key);

async function start(value = 'one') {
  if (value) localStorage.setItem(key, value);
  view = mount(ParentPortal, { global: { stubs: {
    ParentHome: true, ParentTelegramBind: true, TextSizeToggle: true,
    SlidingIndicator: { template: '<div><slot /></div>' },
  } } });
  await flushPromises();
}

async function settings() {
  await view.get('[data-guide="parent-settings-button"]').trigger('click');
  await vi.waitFor(() => expect(button('登出')).toBeDefined());
}

async function out() {
  await settings();
  await button('登出').trigger('click');
  await flushPromises();
  expect(saved()).toBeNull();
  expect(loggedOut()).toBe(true);
}

async function signIn() {
  await view.get('#parent-login-name').setValue('丙同學');
  await view.get('#parent-login-phone').setValue('0900000000');
  await view.get('form').trigger('submit');
  await flushPromises();
}

beforeEach(() => {
  vi.resetAllMocks();
  getParentDashboard.mockResolvedValue(home());
  getParentNotificationPreferences.mockResolvedValue({ learning_feedback_push: true });
  vi.spyOn(console, 'warn').mockImplementation(() => {});
  vi.spyOn(console, 'error').mockImplementation(() => {});
});
afterEach(() => {
  view?.unmount();
  view = null;
  localStorage.removeItem(key);
  window.history.replaceState({}, '', '/');
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

describe('parent portal session view (#4986)', () => {
  it.each(['success', 'failure'])('keeps the login card after leaving a pending choice (%s)', async outcome => {
    const pending = Promise.withResolvers();
    parentSwitchStudent.mockReturnValueOnce(pending.promise);
    await start();
    await button(second.name).trigger('click');
    await out();
    if (outcome === 'success') pending.resolve({ token: 'two' });
    else pending.reject(new Error('先前選擇'));
    await flushPromises();
    expect(saved()).toBeNull();
    expect(loggedOut()).toBe(true);
    expect(getParentDashboard).toHaveBeenCalledTimes(1);
    expect(view.text()).not.toContain('先前選擇');
  });

  it('never reuses the previous view while the new selection is loading, then retries as the new student', async () => {
    const pending = Promise.withResolvers();
    await start();
    parentSwitchStudent.mockResolvedValueOnce({ token: 'two' });
    getParentDashboard.mockReturnValueOnce(pending.promise).mockResolvedValueOnce(home(second));
    await button(second.name).trigger('click');
    await flushPromises();
    expect(saved()).toBe('two');
    expect(card().exists()).toBe(false);
    pending.reject(new Error('請稍後重試'));
    await flushPromises();
    expect(card().exists()).toBe(false);
    expect(button('登出')).toBeDefined();
    await button('重新載入').trigger('click');
    await flushPromises();
    expect(card().get('h2').text()).toBe(second.name);
    expect(getParentDashboard).toHaveBeenLastCalledWith('two', expect.objectContaining({ scope: 'all' }));
  });

  it('can leave a failed load and start fresh without personal details from the previous login', async () => {
    parentLogin.mockResolvedValueOnce({ token: 'one' });
    getParentDashboard.mockRejectedValueOnce(new Error('請稍後重試'));
    await start('');
    await signIn();
    expect(button('登出')).toBeDefined();
    await button('登出').trigger('click');
    expect(saved()).toBeNull();
    for (const field of view.findAll('input')) expect(field.element.value).toBe('');
  });

  it('leaves the original view in place if the selection is refused', async () => {
    parentSwitchStudent.mockRejectedValueOnce(new Error('還沒切換成功'));
    await start();
    await button(second.name).trigger('click');
    await flushPromises();
    expect(card().text()).toContain('還沒切換成功');
    expect(saved()).toBe('one');
    expect(card().get('h2').text()).toBe(first.name);
    expect(button(second.name).element.disabled).toBe(false);
  });

  it('does not change a new login when an earlier choice completes, including an identical stored value', async () => {
    const pending = Promise.withResolvers();
    parentSwitchStudent.mockReturnValueOnce(pending.promise);
    await start();
    await button(second.name).trigger('click');
    await out();
    parentLogin.mockResolvedValueOnce({ token: 'one' });
    await signIn();
    pending.resolve({ token: 'two' });
    await flushPromises();
    expect(saved()).toBe('one');
    expect(card().get('h2').text()).toBe(first.name);
    expect(button(second.name).element.disabled).toBe(false);
    expect(getParentDashboard).toHaveBeenCalledTimes(2);
  });

  it('does not finalize a choice on an unmounted parent page', async () => {
    const pending = Promise.withResolvers();
    parentSwitchStudent.mockReturnValueOnce(pending.promise);
    await start();
    await button(second.name).trigger('click');
    view.unmount();
    view = null;
    pending.resolve({ token: 'two' });
    await flushPromises();
    expect(saved()).toBe('one');
    expect(getParentDashboard).toHaveBeenCalledTimes(1);
  });

  it.each(['storage', 'pageshow', 'visibilitychange'])('ends a view after a change elsewhere (%s)', async event => {
    await start();
    localStorage.setItem(key, 'other');
    if (event === 'storage') window.dispatchEvent(new StorageEvent(event, { key, newValue: 'other' }));
    else (event === 'pageshow' ? window : document).dispatchEvent(new Event(event));
    await flushPromises();
    expect(card().exists()).toBe(false);
    expect(view.text()).not.toContain(first.name);
    expect(saved()).toBe('other');
    expect(getParentDashboard).toHaveBeenCalledTimes(1);
    expect(button('重新開啟家長入口')).toBeDefined();
  });

  it('does not remove a newer login on a delayed response', async () => {
    const pending = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(pending.promise);
    await start();
    localStorage.setItem(key, 'other');
    pending.reject(Object.assign(new Error('登入失效'), { status: 401 }));
    await flushPromises();
    expect(saved()).toBe('other');
    expect(button('重新開啟家長入口')).toBeDefined();
  });

  it('returns to sign-in when the server ends this login, and drops a read still on its way', async () => {
    const pending = Promise.withResolvers();
    await start();
    reportExpiredParentLogin('earlier');
    await flushPromises();
    expect(card().get('h2').text()).toBe(first.name);
    view.unmount();
    getParentDashboard.mockReturnValueOnce(pending.promise);
    await start();
    reportExpiredParentLogin('one');
    await flushPromises();
    expect(saved()).toBeNull();
    expect(loggedOut()).toBe(true);
    expect(view.text()).toContain('登入已逾時，請重新登入');
    pending.resolve(home());
    await flushPromises();
    expect(loggedOut()).toBe(true);
    expect(view.text()).not.toContain(first.name);
    expect(button('重新開啟家長入口')).toBeUndefined();
  });

  it('uses the current login for notification preferences', async () => {
    const pending = Promise.withResolvers();
    getParentNotificationPreferences.mockReturnValueOnce(pending.promise)
      .mockResolvedValueOnce({ learning_feedback_push: false });
    await start();
    parentSwitchStudent.mockResolvedValueOnce({ token: 'two' });
    getParentDashboard.mockResolvedValueOnce(home(second));
    await button(second.name).trigger('click');
    await flushPromises();
    await settings();
    pending.resolve({ learning_feedback_push: true });
    await flushPromises();
    expect(view.get('input[type="checkbox"]').element.checked).toBe(false);
  });

  it('does not display a previous preference error on a different student', async () => {
    const pending = Promise.withResolvers();
    setParentNotificationPreferences.mockReturnValueOnce(pending.promise);
    await start();
    await settings();
    await view.get('input[type="checkbox"]').setValue(false);
    expect(setParentNotificationPreferences).toHaveBeenCalledTimes(1);
    parentSwitchStudent.mockResolvedValueOnce({ token: 'two' });
    getParentDashboard.mockResolvedValueOnce(home(second));
    await button(second.name).trigger('click');
    await flushPromises();
    await settings();
    pending.reject(new Error('舊設定未儲存'));
    await flushPromises();
    expect(view.text()).not.toContain('舊設定未儲存');
    expect(view.get('input[type="checkbox"]').element.disabled).toBe(false);
  });
});

describe('parent portal entry on a phone', () => {
  function line() {
    window.history.replaceState({}, '', '/?parent_liff_id=local-preview');
    const sdk = {
      isLoggedIn: () => true, isInClient: () => true,
      init: vi.fn().mockResolvedValue(undefined), getAccessToken: () => 'line-local', login: vi.fn(),
    };
    vi.stubGlobal('liff', sdk);
    return sdk;
  }

  it('still signs in from LINE when a saved session has really expired', async () => {
    const sdk = line();
    getParentDashboard.mockRejectedValueOnce(Object.assign(new Error('過期'), { status: 401 }))
      .mockResolvedValueOnce(home(second));
    parentLoginLine.mockResolvedValueOnce({ token: 'two' });
    await start();
    expect(sdk.init).toHaveBeenCalledExactlyOnceWith({ liffId: 'local-preview' });
    expect(parentLoginLine).toHaveBeenCalledExactlyOnceWith('line-local', null);
    expect(saved()).toBe('two');
    expect(card().get('h2').text()).toBe(second.name);
  });

  it('uses the campus link before showing the cached student or requesting preferences', async () => {
    line();
    window.history.replaceState({}, '', '/?parent_liff_id=local-preview&campus_id=16');
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({ liff_id: 'campus-local' }) }));
    parentLoginLine.mockResolvedValueOnce({ token: 'two' });
    getParentDashboard.mockResolvedValueOnce(home()).mockResolvedValueOnce(home(second));
    await start();
    expect(parentLoginLine).toHaveBeenCalledExactlyOnceWith('line-local', '16');
    expect(getParentNotificationPreferences).toHaveBeenCalledExactlyOnceWith('two');
    expect(card().get('h2').text()).toBe(second.name);
  });

  it('does not resume automatic entry after an explicit sign-out during load', async () => {
    const sdk = line();
    const pending = Promise.withResolvers();
    getParentNotificationPreferences.mockReturnValueOnce(pending.promise);
    await start();
    await out();
    pending.resolve({ learning_feedback_push: true });
    await flushPromises();
    expect(sdk.init).not.toHaveBeenCalled();
    expect(parentLoginLine).not.toHaveBeenCalled();
    expect(loggedOut()).toBe(true);
  });

  it('discards a LINE result from a view that is no longer mounted', async () => {
    line();
    const pending = Promise.withResolvers();
    parentLoginLine.mockReturnValueOnce(pending.promise);
    await start('');
    expect(parentLoginLine).toHaveBeenCalledTimes(1);
    view.unmount();
    view = null;
    pending.resolve({ token: 'two' });
    await flushPromises();
    expect(saved()).toBeNull();
    expect(getParentDashboard).not.toHaveBeenCalled();
  });

  it('does not silently change login when the network is unavailable', async () => {
    line();
    getParentDashboard.mockRejectedValueOnce(new Error('無法連線'));
    await start();
    expect(saved()).toBe('one');
    expect(parentLoginLine).not.toHaveBeenCalled();
    expect(button('重新載入')).toBeDefined();
  });

  it('keeps a new login if a different tab replaced it before the logout click', async () => {
    await start();
    await settings();
    localStorage.setItem(key, 'other');
    await button('登出').trigger('click');
    expect(saved()).toBe('other');
    expect(card().exists()).toBe(false);
  });
});
