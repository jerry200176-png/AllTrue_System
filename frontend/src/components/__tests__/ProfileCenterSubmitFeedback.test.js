import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import ProfileCenterPage from '../../pages/ProfileCenterPage.vue';
import AvatarCropModal from '../AvatarCropModal.vue';
import { getMe, updateMe, uploadAvatar } from '../../lib/profileService';

// #4488: the save button says 已儲存 only after the server call resolved.
vi.mock('../../lib/profileService', () => ({
  getMe: vi.fn(),
  getNotificationPrefs: vi.fn(() => Promise.resolve({ data: {} })),
  getSecuritySummary: vi.fn(() => Promise.resolve({ recent_logins: [], active_sessions: [] })),
  logoutOtherSessions: vi.fn(),
  updateMe: vi.fn(),
  updateNotificationPrefs: vi.fn(),
  uploadAvatar: vi.fn(),
}));

async function mountPage() {
  getMe.mockResolvedValue({ role: 'director', name: '主任', email: 'd@example.test', notification_preferences: {} });
  vi.stubGlobal('fetch', vi.fn(() => Promise.resolve({ ok: true, json: () => Promise.resolve([]) })));
  const wrapper = mount(ProfileCenterPage, { props: { token: 'session' } });
  await flushPromises();
  return wrapper;
}

const saveButton = (w) => w.findAll('button').find((b) => b.text().includes('儲存基本資料'));
const face = (b) => b.find('.at-submit__face.is-on').text();

describe('ProfileCenterPage save feedback', () => {
  afterEach(() => {
    localStorage.removeItem('alltrue_session');
    vi.unstubAllGlobals();
    vi.clearAllMocks();
  });

  it.each(['same', 'refresh', 'account', 'logout'])('only rotates the credential for the password change that started it (%s)', async kind => {
    let release;
    updateMe.mockImplementationOnce(() => new Promise(resolve => { release = resolve; }));
    const original = { user: { id: 1, role: 'director' }, access_token: 'session' };
    localStorage.setItem('alltrue_session', JSON.stringify(original));
    const w = await mountPage();
    const state = w.vm.$.setupState;
    state.passwordForm = { currentPassword: 'synthetic', newPassword: 'synthetic-new', confirmPassword: 'synthetic-new' };
    const pending = state.submitPassword();
    const next = { user: { ...original.user, id: kind === 'account' ? 2 : 1 }, access_token: 'fixture-replacement' };
    if (kind === 'logout') localStorage.removeItem('alltrue_session');
    else if (kind !== 'same') localStorage.setItem('alltrue_session', JSON.stringify(next));
    release({ new_token: 'fixture-renewed', must_change_password: false });
    await pending;
    const saved = JSON.parse(localStorage.getItem('alltrue_session'));
    expect(saved).toEqual(kind === 'logout' ? null : kind === 'same' ? { ...original, access_token: 'fixture-renewed' } : next);
    expect(Boolean(w.emitted('profile-updated'))).toBe(kind === 'same');
    expect(Boolean(w.emitted('password-change-complete'))).toBe(kind === 'same');
    w.unmount();
  });

  it('shows pending while saving and 已儲存 after the server confirms', async () => {
    let resolve;
    updateMe.mockReturnValue(new Promise((r) => { resolve = r; }));
    const w = await mountPage();
    const button = saveButton(w);

    await button.trigger('click');
    expect(button.attributes('aria-busy')).toBe('true');
    expect(face(button)).not.toContain('已儲存');

    resolve({ name: '主任', email: 'd@example.test' });
    await flushPromises();
    expect(face(button)).toContain('已儲存');
    expect(w.find('.section-msg.success').text()).toBe('基本資料已更新。');
  });

  it('keeps one save in flight across a tab switch (no second updateMe)', async () => {
    let resolve;
    updateMe.mockReturnValue(new Promise((r) => { resolve = r; }));
    const w = await mountPage();
    await saveButton(w).trigger('click');
    await flushPromises();

    await w.find('#profile-tab-security').trigger('click');
    await w.find('#profile-tab-profile').trigger('click');
    await flushPromises();
    const again = saveButton(w);
    expect(again.attributes('aria-busy')).toBe('true');
    await again.trigger('click');
    await flushPromises();
    expect(updateMe).toHaveBeenCalledTimes(1);

    resolve({ name: '主任', email: 'd@example.test' });
    await flushPromises();
    expect(face(saveButton(w))).toContain('已儲存');
  });

  it('shows 未儲存 and keeps the error message when the server rejects', async () => {
    updateMe.mockRejectedValue(new Error('伺服器忙碌'));
    const w = await mountPage();
    const button = saveButton(w);

    await button.trigger('click');
    await flushPromises();
    expect(face(button)).toContain('未儲存');
    expect(w.text()).toContain('伺服器忙碌');
  });

  it('keeps an explicit upload conflict visible even if a different device changed the photo', async () => {
    const w = await mountPage();
    const status = w.get('.form-panel [role="status"]').element;
    expect(status.textContent).toBe('');
    const before = getMe.mock.calls.length;
    getMe.mockResolvedValue({ avatar_url: '/storage/avatars/7/other.jpg' });
    uploadAvatar.mockRejectedValueOnce(Object.assign(new Error('頭像已變更，請重新整理後再試。'), { status: 409 }));
    w.getComponent(AvatarCropModal).vm.$emit('confirm', new File(['jpg'], 'avatar.jpg'));
    await flushPromises();
    expect(w.get('.form-panel [role="status"]').element).toBe(status);
    expect(status.textContent).toContain('頭像已變更');
    expect(w.get('.section-msg.error').text()).toContain('頭像已變更');
    expect(w.find('.section-msg.success').exists()).toBe(false);
    expect(getMe).toHaveBeenCalledTimes(before);
    expect(w.emitted('profile-updated')).toBeUndefined();
  });

  it('only reports success for an acknowledged upload, including after retry', async () => {
    const w = await mountPage();
    const file = new File(['jpg'], 'avatar.jpg');
    const crop = w.getComponent(AvatarCropModal);
    const status = w.get('.form-panel [role="status"]').element;
    getMe.mockResolvedValue({ avatar_url: '/storage/avatars/7/unknown.jpg' });
    uploadAvatar.mockRejectedValueOnce(new TypeError('network error'));
    crop.vm.$emit('confirm', file);
    await flushPromises();
    expect(w.get('.avatar-box img').attributes('src')).toBe('/storage/avatars/7/unknown.jpg');
    expect(w.get('.section-msg.error').text()).toContain('無法確認');
    expect(w.find('.section-msg.success').exists()).toBe(false);

    uploadAvatar.mockResolvedValueOnce({ avatar_url: '/storage/avatars/7/mine.jpg' });
    crop.vm.$emit('confirm', file);
    await flushPromises();
    expect(w.get('.form-panel [role="status"]').element).toBe(status);
    expect(status.textContent).toContain('頭像更新成功。');
    expect(w.get('.section-msg.success').text()).toBe('頭像更新成功。');
    expect(w.get('.avatar-box img').attributes('src')).toBe('/storage/avatars/7/mine.jpg');
  });

  it('rejects a success response without an avatar URL and prevents an overlapping upload', async () => {
    const w = await mountPage();
    let settle;
    uploadAvatar.mockReturnValueOnce(new Promise((resolve) => { settle = resolve; }));
    const crop = w.getComponent(AvatarCropModal);
    const file = new File(['jpg'], 'avatar.jpg');
    crop.vm.$emit('confirm', file);
    crop.vm.$emit('confirm', file);
    await w.vm.$nextTick();
    expect(w.get('input[type="file"]').element.disabled).toBe(true);
    expect(uploadAvatar).toHaveBeenCalledTimes(1);
    settle({});
    await flushPromises();
    expect(w.get('.section-msg.error').text()).toContain('無法確認');
    expect(w.get('input[type="file"]').element.disabled).toBe(false);
    expect(w.emitted('profile-updated')).toBeUndefined();
  });
});
