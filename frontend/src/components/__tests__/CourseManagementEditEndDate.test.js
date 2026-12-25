import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { shallowMount, flushPromises } from '@vue/test-utils';
import CourseManagement from '../../pages/CourseManagement.vue';
import { authedFetch } from '../../lib/authedFetch';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'test-token' } } })) } } }));
vi.mock('../../lib/subjectsApi', () => ({ fetchSubjectOptions: vi.fn(async () => []) }));
vi.mock('../../lib/authedFetch', () => ({ getAccessToken: vi.fn(async () => 'test-token'), authedFetch: vi.fn(async () => ({ ok: true, json: async () => ({ data: [] }) })) }));

const course = (over) => ({
  id: 9001, data_source: 'laravel', student_id: 7, student_name: '測試學生', status: 'active', subject: 'math', teacher_id: 3,
  class_type: 'one_on_one', sessions_purchased: 8, remaining_sessions: 8, days_of_week: [2], start_time: '16:00', duration_hours: 2,
  first_class_date: '2030-01-01', end_date: '2030-03-31', ...over,
});
const count = course({ payment_type: 'session' });
const monthly = course({ payment_type: 'monthly', settlement_day: 5, monthly_sessions: 4 });

let wrapper;
beforeEach(() => {
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 503, json: async () => ({}) })));
  authedFetch.mockClear();
});
afterEach(() => { wrapper?.unmount(); vi.unstubAllGlobals(); });

// Opens the real edit flow, applies the edit, saves, and returns the PUT body that left the page.
// The form component is stubbed, so its own "end date is required" check does not stop the emptied case.
async function savedBody(row, edit) {
  wrapper = shallowMount(CourseManagement, { props: { branchId: 7, userRole: 'director' } });
  await flushPromises();
  const state = wrapper.vm.$.setupState;
  state.editCourse(row);
  await flushPromises();
  Object.assign(state.editForm, edit);
  await state.submitEdit();
  await flushPromises();
  const puts = authedFetch.mock.calls.filter(([, init]) => init?.method === 'PUT');
  expect(puts).toHaveLength(1);
  expect(puts[0][0]).toBe('/api/v1/student-classes/9001');
  return JSON.parse(puts[0][1].body);
}

describe('course settings save: end_date in the PUT request (#6627)', () => {
  it('a count-mode course sends no end_date key when the start date changes', async () => {
    const body = await savedBody(count, { first_class_date: '2030-01-08' });
    expect(body.first_class_date).toBe('2030-01-08'); // the schedule part was sent
    expect(body).not.toHaveProperty('end_date');
  });

  it('a monthly course keeps its end date', async () => {
    const body = await savedBody(monthly, { first_class_date: '2030-01-08' });
    expect(body.end_date).toBe('2030-03-31');
  });

  it('a monthly course with the end date emptied sends an explicit null', async () => {
    const body = await savedBody(monthly, { end_date: '' });
    expect(body).toHaveProperty('end_date', null);
  });
});
