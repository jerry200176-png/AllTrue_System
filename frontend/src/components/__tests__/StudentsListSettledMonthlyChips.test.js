import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';

vi.mock('../../supabase', () => ({
  supabase: {
    auth: { getSession: async () => ({ data: { session: { access_token: 'synthetic-token' } } }) },
    from: vi.fn(),
  },
}));
vi.mock('../../lib/classSessionsApi.js', () => ({
  fetchClassSessions: async () => ({ byClass: {} }),
}));
import StudentsList from '../../pages/StudentsList.vue';

afterEach(() => vi.unstubAllGlobals());

it('In-App #345: a settled monthly course with Stop=0 is labelled history, never as a current 月結 subject', async () => {
  const courses = [
    // Shape of the report: monthly, not stopped, but the server closed it as settled.
    { id: 8001, subject: 'Biology', subject_name: '生物', payment_type: 'monthly', status: 'active',
      closed_reason: 'settled', history_reason: 'settled', payment_status: 'paid' },
    { id: 8002, subject: 'Math', subject_name: '數學', payment_type: 'monthly', status: 'active',
      payment_status: 'paid' },
  ];
  vi.stubGlobal('fetch', vi.fn(async (input) => {
    const url = String(input);
    const body = url.includes('/student-classes') ? { data: courses }
      : url.includes('/students?') ? { data: [{ id: 2001, name: '合成學生', status: 'active' }], total: 1 }
        : { data: [] };
    return { ok: true, json: async () => body };
  }));
  const wrapper = shallowMount(StudentsList, { props: { branchId: 1 } });
  try {
    await flushPromises();
    await wrapper.find('[data-testid="student-row"]').trigger('click');
    await flushPromises();
    // in-app #448: the row lists active contracts only; history folds into one 「+N 歷史」 chip.
    const chips = wrapper.findAll('[data-testid="student-row"] [data-testid="student-subject-chip"], [data-testid="student-row"] [data-testid="history-chip"]').map((c) => c.text());
    expect(chips).toHaveLength(2);
    expect(chips[0]).toContain('數學');
    expect(chips.join('')).not.toContain('生物');
    expect(chips[1]).toBe('+1 歷史');
  } finally {
    wrapper.unmount();
  }
});

it('keeps parentheses that distinguish configured subject names on actual student rows', async () => {
  const labels = ['(國中)寫作', '寫作(國中)', '寫作(高中)'];
  const courses = labels.map((name, i) => ({ id: 8010 + i, subject: 'Math', subject_name: name,
    payment_type: 'monthly', status: 'active', payment_status: 'paid' }));
  vi.stubGlobal('fetch', vi.fn(async (input) => {
    const url = String(input);
    return Response.json(url.includes('/student-classes') ? { data: courses }
      : url.includes('/students?') ? { data: [{ id: 2001, name: '合成學生', status: 'active' }], total: 1 }
        : { data: [] });
  }));
  const wrapper = shallowMount(StudentsList, { props: { branchId: 1 } });
  try {
    await flushPromises();
    const row = wrapper.get('[data-testid="student-row"]');
    await row.trigger('click');
    await flushPromises();
    const chips = row.findAll('[data-testid="student-subject-chip"]').map(c => c.text());
    expect(chips).toHaveLength(labels.length);
    for (const label of labels) expect(chips.some(text => text.includes(label))).toBe(true);
  } finally {
    wrapper.unmount();
  }
});
