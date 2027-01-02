import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import AttendancePage from '../../pages/AttendancePage.vue';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'local-only' } } }) } } }));
vi.mock('../../lib/adoptionTelemetry', () => ({ trackAdoptionEvent: vi.fn() }));

const day = '2026-12-24';
const lesson = (id, name, start, extra = {}) => ({ id, student_id: id, student_class_id: id * 10, teacher_id: 9, session_date: day, student_name: name, subject_name: '數學', teacher_name: '測試老師', start_time: start, end_time: '20:00', status: 'scheduled', ...extra });
const answer = (json, status = 200) => ({ json: async () => json, status, ok: status < 300 });
const list = (data = []) => answer({ data, current_page: 1, last_page: 1, total: data.length });

let view;
let today; // answers the page's own read of today's lessons
let writes;
let write;
let current;
let report;
const zone = () => view.get('[data-guide="attendance-pending-list"]');
const names = () => zone().findAll('.att-card-student').map((el) => el.text());
const pressed = () => zone().get('.att-card').findAll('button[aria-pressed="true"]').map((el) => el.text());
const outcomes = () => report.mock.calls.map(([outcome]) => outcome);
const button = (text) => zone().findAll('button').find((el) => el.text().trim() === text);

async function open(action = {}) {
  view = mount(AttendancePage, {
    attachTo: document.body,
    props: { branchId: 1, userRole: 'director', userId: 8, initialAction: { branchId: 1, sessionId: 31, studentName: '王小明', startTime: '16:00', status: 'late', isCurrent: () => current, report, ...action } },
    global: { stubs: { teleport: true, TeacherMonthlyAttendance: true, TeacherAdjustModal: true } },
  });
  await flushPromises();
}

describe('roll call opened from a sentence (#6468)', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'], now: new Date(`${day}T15:00:00+08:00`) });
    today = () => list([lesson(31, '王小明', '16:00'), lesson(32, '王小明', '18:00'), lesson(33, '李華', '16:00')]);
    writes = [];
    write = () => answer({});
    current = true;
    report = vi.fn();
    vi.stubGlobal('fetch', vi.fn(async (url, options = {}) => {
      if (options.method && options.method !== 'GET') {
        writes.push(JSON.parse(options.body));
        return write();
      }
      return new URL(url, 'https://example.invalid').pathname.endsWith('/class-sessions') ? today() : list();
    }));
  });
  afterEach(() => {
    view?.unmount();
    view = null;
    vi.unstubAllGlobals();
    vi.useRealTimers();
  });

  it('shows that lesson alone with the status chosen, and saves only after the press', async () => {
    await open();
    expect(view.emitted('clear-initial-action')).toHaveLength(1);
    expect(names()).toEqual(['王小明']);
    expect(pressed()).toEqual(['遲到']);
    expect(document.activeElement).toBe(zone().element);
    expect(writes).toEqual([]);
    expect(outcomes()).toEqual([]);
    await button('確認').trigger('click');
    await flushPromises();
    expect(writes).toEqual([expect.objectContaining({ ClassSessionID: 31, Status: 'late' })]);
    view.unmount();
    expect(outcomes()).toEqual(['confirmed']);
  });

  it('records another status as changed, another lesson not at all, and leaving as cancelled', async () => {
    await open();
    await button('到班').trigger('click');
    await button('確認').trigger('click');
    await flushPromises();
    expect(writes).toEqual([expect.objectContaining({ ClassSessionID: 31, Status: 'present' })]);
    expect(outcomes()).toEqual(['changed']);
    view.unmount();

    report.mockClear();
    await open();
    await view.get('input[type="search"]').setValue('李華');
    await button('確認').trigger('click');
    await flushPromises();
    expect(writes.at(-1)).toMatchObject({ ClassSessionID: 33 });
    view.unmount();
    expect(outcomes()).toEqual(['cancelled']);
  });

  it('keeps a save that answers after the page is gone, and not one that failed', async () => {
    let release;
    write = () => new Promise((resolve) => { release = resolve; });
    await open();
    await button('確認').trigger('click');
    await flushPromises();
    view.unmount();
    expect(outcomes()).toEqual(['cancelled']);
    release(answer({}));
    await flushPromises();
    expect(outcomes()).toEqual(['cancelled', 'confirmed']);

    report.mockClear();
    write = () => answer({ message: '不行' }, 422);
    await open();
    await button('確認').trigger('click');
    await flushPromises();
    view.unmount();
    expect(outcomes()).toEqual(['cancelled']);
  });

  it('shows a lesson that was marked meanwhile as marked, and chooses nothing', async () => {
    today = () => list([lesson(31, '王小明', '16:00', { status: 'attended' }), lesson(33, '李華', '16:00')]);
    await open();
    expect(names()).toEqual([]);
    expect(zone().text()).toContain('已標記 1');
    expect(outcomes()).toEqual(['not_opened']);
  });

  it('waits for a list that could not be read, and still has the status after the reload', async () => {
    const ready = today;
    today = () => answer({}, 500);
    await open();
    expect(outcomes()).toEqual([]);
    today = ready;
    await button('重新載入待點名堂次').trigger('click');
    await flushPromises();
    expect(names()).toEqual(['王小明']);
    expect(pressed()).toEqual(['遲到']);
  });

  it.each([['the account or campus changed', {}, false], ['it is for another campus', { branchId: 2 }, true]])('is the plain page when %s', async (_name, action, still) => {
    current = still;
    await open(action);
    expect(names()).toHaveLength(3);
    expect(view.find('input[type="search"]').exists()).toBe(false);
    expect(zone().findAll('.att-card button[aria-pressed="true"]')).toHaveLength(0);
    expect(outcomes()).toEqual(['not_opened']);
  });

  it('drops the choice when the campus changes on the page', async () => {
    await open();
    await view.setProps({ branchId: 2 });
    await flushPromises();
    expect(names()).toHaveLength(3);
    expect(zone().findAll('.att-card button[aria-pressed="true"]')).toHaveLength(0);
  });

  it('finds a name that reads as a time in the search box', async () => {
    today = () => list([lesson(31, '小明 2', '16:00'), lesson(33, '李華', '18:00')]);
    await open({ studentName: '小明 2' });
    expect(names()).toEqual(['小明 2']);
  });
});
