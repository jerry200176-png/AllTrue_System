import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AttendancePage from '../../pages/AttendancePage.vue';
import TeacherMonthlyAttendance from '../TeacherMonthlyAttendance.vue';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'local-only' } } }) } } }));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const answer = (json, status = 200) => ({ ok: status < 300, status, json: async () => json });
const buttons = (root = document) => [...root.querySelectorAll('button')];
const button = (text, root) => buttons(root).find(b => b.textContent.trim() === text);
const dialog = () => document.querySelector('[role="dialog"]');
const fill = async (selector, value) => {
  const field = document.querySelector(selector);
  field.value = value;
  field.dispatchEvent(new Event('input'));
  await flushPromises();
};
const press = async (el) => { el.click(); await flushPromises(); };
const submitDialog = async () => { dialog().querySelector('form').dispatchEvent(new Event('submit', { cancelable: true })); await flushPromises(); };

let view;
let writes;
let reads;
function serve(handler) {
  writes = [];
  reads = [];
  vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
    if (options.method === 'POST') writes.push([url, JSON.parse(options.body)]);
    else reads.push(url);
    return handler(url, options) ?? answer({ data: [], current_page: 1, last_page: 1, total: 0 });
  }));
}
afterEach(() => {
  view?.unmount();
  view = null;
  document.body.innerHTML = '';
  vi.unstubAllGlobals();
});

describe('#6558 — teacher asks for a punch correction', () => {
  const swipe = { id: 31, campus_id: 17, sign_in: '09:30', sign_out: '18:00', open: false };
  const day = { date: '2026-08-05', label: '2026-08-05(三)', sign_in: '09:30', sign_out: '18:00', minutes: 510, note: '', status: 'on_time', swipes: [swipe] };
  const month = (extra = {}, days = [day]) => ({
    month_close: null, ...extra,
    teachers: [{ teacher_id: 7, teacher_name: '測試老師', days, totals: { days_present: 1, minutes: 510, late_days: 0, missed_days: 0, anomaly_days: 0, corrected_days: 0 } }],
  });
  const own = (requests = [], closed = []) => month({ correction_requests: requests, closed_campus_ids: closed });
  async function open(body, post = () => answer({ ok: true, status: 'pending' }, 201)) {
    serve((url, options) => (options.method === 'POST' ? post() : answer(body)));
    view = mount(TeacherMonthlyAttendance, { attachTo: document.body });
    await flushPromises();
  }

  it('sends the corrected times and the reason, then shows it is waiting', async () => {
    await open(own());
    await press(button('申請更正'));
    expect(dialog().textContent).toContain('2026-08-05(三)');
    expect(document.querySelector('#tc-in').value).toBe('09:30');
    await fill('#tc-in', '09:00');
    await fill('#tc-out', '18:30');
    await submitDialog();
    expect(writes).toEqual([]); // the reason is required
    await fill('#tc-reason', ' 到了忘記按 ');
    await submitDialog();
    expect(writes).toEqual([['/api/v1/teacher-attendance/31/correction-request', {
      requested_signin_dt: '2026-08-05 09:00', requested_signout_dt: '2026-08-05 18:30', reason: '到了忘記按',
    }]]);
    expect(dialog()).toBeNull();
    expect(view.text()).toContain('更正申請中');
    expect(button('申請更正')).toBeUndefined();
  });

  it('does not send unchanged times, and keeps the dialog open with the server message', async () => {
    await open(own(), () => answer({ message: '這個月的出勤已確認，要修改請先重新開啟' }, 423));
    await press(button('申請更正'));
    await fill('#tc-reason', '時間不對');
    await submitDialog();
    expect(writes).toEqual([]);
    expect(dialog().textContent).toContain('時間和目前的紀錄一樣');
    await fill('#tc-in', '09:00');
    await submitDialog();
    expect(writes).toHaveLength(1);
    expect(dialog().textContent).toContain('這個月的出勤已確認');
    expect(view.text()).not.toContain('更正申請中');
  });

  it('may leave the sign-out empty only while still at work', async () => {
    const at = open => month({ correction_requests: [], closed_campus_ids: [] }, [{ ...day, swipes: [{ ...swipe, sign_out: null, open }] }]);
    await open(at(false));
    await press(button('申請更正'));
    await fill('#tc-in', '09:00');
    await fill('#tc-reason', '到了忘記按');
    await submitDialog();
    expect(writes).toEqual([]);
    view.unmount();

    await open(at(true));
    await press(button('申請更正'));
    await fill('#tc-in', '09:00');
    await fill('#tc-reason', '到了忘記按');
    await submitDialog();
    expect(writes[0][1].requested_signout_dt).toBeNull();
  });

  it('shows pending without a button, and a rejection with the reason and a way to ask again', async () => {
    const pending = { teacher_signin_id: 31, status: 'pending' };
    const rejected = { teacher_signin_id: 31, status: 'rejected', decision_note: '監視器看是九點半' };
    await open(own([rejected, pending]));
    expect(view.text()).toContain('更正申請中');
    expect(view.text()).not.toContain('更正被退回');
    expect(button('申請更正')).toBeUndefined();
    view.unmount();

    await open(own([rejected]));
    expect(view.text()).toContain('更正被退回：監視器看是九點半');
    expect(button('申請更正')).toBeDefined();
  });

  it('names the punch when a day has more than one', async () => {
    await open(month({ correction_requests: [], closed_campus_ids: [] }, [{ ...day, swipes: [swipe, { ...swipe, id: 32, sign_in: '19:00', sign_out: '21:00' }] }]));
    expect(button('申請更正 09:30')).toBeDefined();
    await press(button('申請更正 19:00'));
    expect(document.querySelector('#tc-in').value).toBe('19:00');
  });

  it('offers nothing in a closed month, on a day without a punch, or to a director', async () => {
    await open(own([], [17]));
    expect(button('申請更正')).toBeUndefined();
    view.unmount();
    await open(month({ correction_requests: [], closed_campus_ids: [] }, [{ ...day, swipes: [] }]));
    expect(button('申請更正')).toBeUndefined();
    view.unmount();
    await open(month()); // the server sends directors no correction_requests
    expect(button('申請更正')).toBeUndefined();
  });
});

describe('#6558 — director decides', () => {
  const request = {
    id: 5, teacher_signin_id: 31, teacher_name: '測試老師', date: '2026-08-05', reason: '到了忘記按',
    sign_in_dt: '2026-08-05 09:30:00', sign_out_dt: '2026-08-05 18:00:00',
    requested_signin_dt: '2026-08-05 09:00:00', requested_signout_dt: '2026-08-05 18:00:00',
  };
  let waiting;
  async function open(list, post) {
    waiting = list;
    serve((url, options) => {
      if (options.method === 'POST') return post?.() ?? ((waiting = []), answer({ ok: true }));
      if (url.includes('/correction-requests')) return answer({ data: waiting });
      return undefined;
    });
    view = mount(AttendancePage, {
      attachTo: document.body, props: { branchId: 1, userRole: 'director', userId: 8 },
      global: { stubs: { TeacherMonthlyAttendance: true, TeacherAdjustModal: true } },
    });
    await flushPromises();
    const tab = view.findAll('[role="tab"]').find(t => t.text() === '老師打卡');
    await tab.trigger('mousedown', { button: 0 });
    await flushPromises();
  }
  const attendanceReads = () => reads.filter(url => url.includes('/teacher-attendance?')).length;

  it('has no section when nothing is waiting', async () => {
    await open([]);
    expect(reads).toContain('/api/v1/teacher-attendance/correction-requests?campus_id=1');
    expect(view.text()).toContain('課表異常待處理');
    expect(view.text()).not.toContain('老師的更正申請');
  });

  it('approves, then reloads the list and the attendance', async () => {
    await open([request]);
    expect(view.text()).toContain('老師的更正申請');
    expect(view.text()).toContain('上班 09:30 → 09:00');
    expect(view.text()).toContain('下班 18:00');
    expect(view.text()).not.toContain('18:00 →');
    expect(view.text()).toContain('到了忘記按');
    const before = attendanceReads();
    await press(button('核准'));
    expect(writes).toEqual([['/api/v1/teacher-attendance/correction-requests/5/decide', { decision: 'approve' }]]);
    expect(view.text()).not.toContain('老師的更正申請');
    expect(attendanceReads()).toBe(before + 1);
  });

  it('rejects only with a reason', async () => {
    await open([request]);
    await press(button('退回'));
    await submitDialog();
    expect(writes).toEqual([]);
    await fill('#tcr-note', '監視器看是九點半');
    await submitDialog();
    expect(writes).toEqual([['/api/v1/teacher-attendance/correction-requests/5/decide', { decision: 'reject', note: '監視器看是九點半' }]]);
    expect(dialog()).toBeNull();
    expect(view.text()).not.toContain('老師的更正申請');
  });

  it('keeps the request on screen with the reason when it cannot be approved', async () => {
    await open([request], () => answer({ message: '這個月的出勤已確認，要修改請先重新開啟' }, 423));
    await press(button('核准'));
    expect(view.text()).toContain('這個月的出勤已確認');
    expect(button('核准')).toBeDefined();
  });
});
