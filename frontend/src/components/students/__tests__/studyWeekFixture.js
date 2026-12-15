import { afterEach, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';

vi.mock('../../../lib/authedFetch', () => ({ authedFetch: vi.fn() }));
vi.mock('../../../lib/sessionDates', () => ({ ymdInTaipei: () => '2026-11-13' }));
import { authedFetch } from '../../../lib/authedFetch';
import StudentStudyWeek from '../StudentStudyWeek.vue';

export const json = (body, status = 200) => ({ ok: status < 400, status, json: async () => body });
export const task = (id, due_date, extra = {}) => ({ id, student_id: 1, plan_unit_id: null, title: `任務${id}`, kind: 'homework', due_date, minutes: null, note: null, done_at: null, ...extra });
export const PLAN = {
  id: 5, title: '七年級數學', status: 'active', percent_done: 25, units_behind: 1,
  next_exam: { sequence: 2, label: '第二次段考', start_date: '2026-12-01', days_left: 18 },
  units: [
    { id: 11, sort_order: 1, title: '整數', planned_start: '2026-11-02', planned_end: '2026-11-08' },
    { id: 12, sort_order: 2, title: '分數', planned_start: '2026-11-09', planned_end: '2026-11-20' },
  ],
};
export const TASKS = [task(1, '2026-11-09', { title: '預習第三章', kind: 'preview', minutes: 30 }), task(2, '2026-11-11', { title: '寫習作', plan_unit_id: 12 }), task(3, '2026-11-13', { title: '訂正小考', kind: 'correction', done_at: '2026-11-12 18:00:00' })];

const wrappers = [];
const stubs = { DialogContent: { template: '<section><slot /></section>' } };
export const mountIt = async (props = {}) => {
  const w = mount(StudentStudyWeek, { props: { studentId: 1, ...props }, global: { stubs }, attachTo: document.body });
  wrappers.push(w);
  await flushPromises();
  return w;
};
export const byId = (w, id) => w.find(`[data-testid="${id}"]`);
export const button = (w, text) => w.findAll('button').find((b) => b.text() === text);

export function mockStudyWeek(currentTasks) {
  const calls = [];
  const routes = {};
  authedFetch.mockReset();
  authedFetch.mockImplementation(async (url, init = {}) => {
    const method = init.method || 'GET';
    calls.push({ method, url, body: init.body ? JSON.parse(init.body) : null });
    const custom = Object.entries(routes).find(([k]) => `${method} ${url}`.includes(k));
    if (custom) return custom[1](url, init);
    if (url.includes('/learning-plans')) return json({ data: [PLAN] });
    if (method === 'GET') return json({ data: currentTasks() });
    return json({ data: currentTasks()[0] });
  });
  return { calls, routes };
}

afterEach(() => { wrappers.splice(0).forEach((w) => w.unmount()); document.body.innerHTML = ''; });
