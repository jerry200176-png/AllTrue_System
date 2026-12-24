import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import TeacherHomePage from '../../pages/TeacherHomePage.vue';
import { fetchClassSessions, fetchClassSessionsProjection } from '../../lib/classSessionsApi';

vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'synthetic-token' } } }) } },
}));
vi.mock('../../lib/classSessionsApi', () => ({
  fetchClassSessions: vi.fn(),
  fetchClassSessionsProjection: vi.fn(),
}));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const ok = (body) => ({ ok: true, json: async () => body });
const deferred = () => {
  let resolve;
  let reject;
  const promise = new Promise((a, b) => { resolve = a; reject = b; });
  return { promise, resolve, reject };
};
const wrappers = [];
let today;

function render() {
  const w = mount(TeacherHomePage, {
    props: { branchId: 9, teacherBranchIds: [9], userRole: 'teacher' },
    global: { stubs: { ReportDiscrepancyModal: true, TeacherMonthlyAttendance: true } },
  });
  wrappers.push(w);
  return w;
}

function badge(w) { return w.get('#teacher-clockin-status').text(); }

let clock;

beforeEach(() => {
  clock = vi.fn();
  fetchClassSessions.mockResolvedValue({ items: [] });
  fetchClassSessionsProjection.mockResolvedValue({ items: [] });
  today = vi.fn();
  vi.stubGlobal('fetch', vi.fn((url, init) => String(url).includes('/teacher-attendance/clock')
    ? clock(url, init)
    : String(url).includes('/teacher-attendance/today')
    ? today()
    : Promise.resolve(ok(String(url).includes('awaiting-reply-count') ? { awaiting_reply_count: 0 } : []))));
});

afterEach(() => {
  for (const w of wrappers.splice(0)) w.unmount();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('teacher clock-in status reflects verified data', () => {
  it('shows loading and unavailable rather than claiming no record when the request fails', async () => {
    const waiting = deferred();
    today.mockReturnValue(waiting.promise);
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe('確認中');
    waiting.reject(new Error('offline'));
    await flushPromises();
    expect(badge(w)).toBe('無法確認');
    expect(w.get('.th-clockin-card').text()).toContain('打卡狀態無法載入');
    expect(w.get('.th-clockin-card').text()).not.toContain('尚未打卡');
    await w.get('.th-clockin-card').trigger('click');
    expect(w.emitted('navigate')?.at(-1)).toEqual(['attendance']);
  });

  it.each([
    ['HTTP failure', () => Promise.resolve({ ok: false })],
    ['malformed response', () => Promise.resolve(ok({}))],
  ])('treats %s as unavailable', async (_name, response) => {
    today.mockImplementation(response);
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe('無法確認');
    expect(w.get('.th-clockin-card').text()).not.toContain('尚未打卡');
  });

  it.each([
    [{ status: 'no_record', sign_in_dt: null }, '尚未打卡'],
    [{ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }, '上班中'],
    [{ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', sign_out_dt: '2026-10-27 18:00:00' }, '已完成'],
    [{ status: 'late', sign_in_dt: '2026-10-27 09:15:00' }, '遲到'],
    [{ status: 'source_only', sign_in_dt: '2026-10-27 09:01:00' }, '待確認'],
    [{ status: 'no_record', sign_in_dt: '2026-10-27 09:01:00' }, '待確認'],
    [{ sign_in_dt: '2026-10-27 09:01:00' }, '待確認'],
    [{ status: 'normal', sign_in_dt: null }, '待確認'],
  ])('preserves the confirmed result for %o', async (record, expected) => {
    today.mockResolvedValue(ok(record));
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe(expected);
  });

  it('refreshes when the page becomes visible and clears stale times after a failed refresh', async () => {
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    today.mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }))
      .mockResolvedValueOnce({ ok: false });
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe('上班中');
    expect(w.get('.th-clockin-card').text()).toContain('09:01');
    document.dispatchEvent(new Event('visibilitychange'));
    await flushPromises();
    expect(today).toHaveBeenCalledTimes(2);
    expect(badge(w)).toBe('無法確認');
    expect(w.get('.th-clockin-card').text()).not.toContain('09:01');
  });

  it('refreshes the card during the existing visible-page poll', async () => {
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    const interval = vi.spyOn(globalThis, 'setInterval');
    today.mockResolvedValueOnce(ok({ status: 'no_record', sign_in_dt: null }))
      .mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }));
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe('尚未打卡');
    const poll = interval.mock.calls.find(([, delay]) => delay === 60000)?.[0];
    expect(poll).toBeTypeOf('function');
    poll();
    await flushPromises();
    expect(today).toHaveBeenCalledTimes(2);
    expect(badge(w)).toBe('上班中');
  });

  it.each(['success', 'failure'])('does not let an older %s overwrite a later refresh', async (olderResult) => {
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    const older = deferred();
    const newer = deferred();
    today.mockResolvedValueOnce(ok({ status: 'no_record', sign_in_dt: null }))
      .mockReturnValueOnce(older.promise).mockReturnValueOnce(newer.promise);
    const w = render();
    await flushPromises();
    document.dispatchEvent(new Event('visibilitychange'));
    document.dispatchEvent(new Event('visibilitychange'));
    await flushPromises();
    expect(today).toHaveBeenCalledTimes(3);
    newer.resolve(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }));
    await flushPromises();
    expect(badge(w)).toBe('上班中');
    if (olderResult === 'failure') older.reject(new Error('late failure'));
    else older.resolve(ok({ status: 'no_record', sign_in_dt: null }));
    await flushPromises();
    expect(badge(w)).toBe('上班中');
  });

  it('recovers on manual refresh and does not poll while hidden', async () => {
    const visible = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    const interval = vi.spyOn(globalThis, 'setInterval');
    today.mockResolvedValueOnce({ ok: false }).mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }));
    const w = render();
    await flushPromises();
    expect(badge(w)).toBe('無法確認');
    const refresh = w.get('[data-guide="teacher-home-header"]').find('button[aria-label="重新整理"]');
    expect(refresh.exists()).toBe(true);
    await refresh.trigger('click');
    await flushPromises();
    expect(badge(w)).toBe('上班中');
    visible.mockReturnValue('hidden');
    const poll = interval.mock.calls.find(([, delay]) => delay === 60000)?.[0];
    poll();
    await flushPromises();
    expect(today).toHaveBeenCalledTimes(2);
  });

  it('removes refresh listeners and ignores an in-flight response after unmount', async () => {
    vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('visible');
    const pending = deferred();
    today.mockReturnValue(pending.promise);
    const w = render();
    await flushPromises();
    w.unmount();
    document.dispatchEvent(new Event('visibilitychange'));
    pending.resolve(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00' }));
    await flushPromises();
    expect(today).toHaveBeenCalledTimes(1);
  });
});

describe('teacher phone clock button', () => {
  const clockBtn = (w) => w.findAll('button').find((b) => /上班打卡|下班打卡/.test(b.text()));
  // #6558：按鈕只開確認視窗；按「確認」才送出。
  const punch = async (w) => {
    await clockBtn(w).trigger('click');
    await flushPromises();
    document.body.querySelector('[data-testid="clock-confirm"]').click();
  };

  it('asks first: nothing is sent until confirmed, and cancel sends nothing', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await clockBtn(w).trigger('click');
    await flushPromises();
    expect(document.body.textContent).toContain('確認上班打卡？');
    expect(clock).not.toHaveBeenCalled();
    [...document.body.querySelectorAll('button')].find((b) => b.textContent.trim() === '取消').click();
    await flushPromises();
    expect(clock).not.toHaveBeenCalled();
    expect(document.body.querySelector('[data-testid="clock-confirm"]')).toBeNull();
  });

  const confirmBtn = () => document.body.querySelector('[data-testid="clock-confirm"]');

  it('closes the confirmation without sending when the campus changes while it is open', async () => {
    today.mockResolvedValue(ok({ status: 'no_record', web_clock_campus_ids: [9, 15] }));
    const w = render();
    await flushPromises();
    await clockBtn(w).trigger('click');
    await flushPromises();
    expect(confirmBtn()).not.toBeNull();
    await w.setProps({ branchId: 15 });
    await flushPromises();
    expect(confirmBtn()).toBeNull();
    expect(clock).not.toHaveBeenCalled();
  });

  it('closes the confirmation when the open sign-in changes under it (stale 上班 is not sent)', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    today.mockResolvedValue(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await clockBtn(w).trigger('click');
    await flushPromises();
    expect(document.body.textContent).toContain('確認上班打卡？');
    document.dispatchEvent(new Event('visibilitychange'));
    await flushPromises();
    expect(confirmBtn()).toBeNull();
    expect(clock).not.toHaveBeenCalled();
    expect(clockBtn(w).text()).toBe('下班打卡');
  });

  it('sends once even when confirm is pressed twice', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    clock.mockResolvedValue(ok({ action: 'sign_in', status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await clockBtn(w).trigger('click');
    await flushPromises();
    const btn = confirmBtn();
    btn.click();
    btn.click();
    await flushPromises();
    expect(clock).toHaveBeenCalledTimes(1);
    expect(JSON.parse(clock.mock.calls[0][1].body)).toEqual({ campus_id: 9, intent: 'in' });
  });

  it('Escape closes the confirmation without sending', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await clockBtn(w).trigger('click');
    await flushPromises();
    document.body.querySelector('[role="alertdialog"]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    await flushPromises();
    expect(confirmBtn()).toBeNull();
    expect(clock).not.toHaveBeenCalled();
  });

  it('shows only when the branch is allow-listed, and flips with the open sign-in', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [3] }));
    let w = render();
    await flushPromises();
    expect(clockBtn(w)).toBeUndefined();
    w.unmount();

    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    w = render();
    await flushPromises();
    expect(clockBtn(w).text()).toBe('上班打卡');
    expect(w.get('.th-clockin-card').find('button').exists()).toBe(false);
    w.unmount();

    today.mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    w = render();
    await flushPromises();
    expect(clockBtn(w).text()).toBe('下班打卡');
  });

  it('shows the server reason on 409 and re-reads the card instead of asking to press again', async () => {
    today.mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    today.mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', sign_in_campus_id: 15, web_clock_campus_ids: [9] }));
    clock.mockResolvedValue({ ok: false, status: 409, json: async () => ({ message: '你在其他分校上班中，請在那邊下班' }) });
    const w = render();
    await flushPromises();
    await punch(w);
    await flushPromises();
    expect(w.text()).toContain('你在其他分校上班中');
    expect(w.text()).not.toContain('請再按一次');
    expect(today).toHaveBeenCalledTimes(2);
    expect(clockBtn(w).text()).toBe('上班打卡');
  });

  it('offers 上班 (not 下班) when the open record is at another campus', async () => {
    today.mockResolvedValueOnce(ok({ status: 'normal', sign_in_dt: '2026-10-27 09:01:00', sign_in_campus_id: 15, web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    expect(clockBtn(w).text()).toBe('上班打卡');
  });

  it('posts campus id + intent and updates the card from the response', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    clock.mockResolvedValue(ok({ action: 'sign_in', status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await punch(w);
    await flushPromises();
    const [url, init] = clock.mock.calls[0];
    expect(url).toBe('/api/v1/teacher-attendance/clock');
    expect(init.method).toBe('POST');
    expect(JSON.parse(init.body)).toEqual({ campus_id: 9, intent: 'in' });
    expect(today).toHaveBeenCalledTimes(1);
    expect(badge(w)).toBe('上班中');
    expect(clockBtn(w).text()).toBe('下班打卡');
    expect(w.text()).not.toContain('打卡沒有成功');
  });

  it('treats already_in as success and shows the returned state', async () => {
    today.mockResolvedValueOnce(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    clock.mockResolvedValue(ok({ action: 'already_in', status: 'normal', sign_in_dt: '2026-10-27 09:01:00', web_clock_campus_ids: [9] }));
    const w = render();
    await flushPromises();
    await punch(w);
    await flushPromises();
    expect(w.text()).not.toContain('打卡沒有成功');
    expect(badge(w)).toBe('上班中');
    expect(clockBtn(w).attributes('disabled')).toBeUndefined();
  });

  it('shows the failure, keeps the same button and re-enables it', async () => {
    today.mockResolvedValue(ok({ status: 'no_record', web_clock_campus_ids: [9] }));
    const pending = deferred();
    clock.mockReturnValue(pending.promise);
    const w = render();
    await flushPromises();
    await punch(w);
    expect(clockBtn(w).attributes('disabled')).toBeDefined();
    pending.reject(new Error('offline'));
    await flushPromises();
    expect(w.text()).toContain('打卡沒有成功');
    expect(clockBtn(w).text()).toBe('上班打卡');
    expect(clockBtn(w).attributes('disabled')).toBeUndefined();
  });
});
