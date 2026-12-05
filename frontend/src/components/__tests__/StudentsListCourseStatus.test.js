import { afterEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, shallowMount } from '@vue/test-utils';

vi.mock('../../supabase', () => ({
  supabase: { auth: { getSession: async () => ({ data: { session: { access_token: 'synthetic-token' } } }) } },
}));
import StudentsList from '../../pages/StudentsList.vue';

afterEach(() => vi.unstubAllGlobals());

// Every chip in a row: a subject chip or the muted 「+N 歷史」 chip.
const CHIPS = '[data-testid="student-subject-chip"], [data-testid="history-chip"]';

const ordinary = {
  id: 7001, subject: 'Math', subject_name: '數學', status: 'active',
  payment_type: 'session', payment_status: 'unpaid', class_type: 'one_on_one',
  sessions_purchased: 8, remaining_sessions: 0,
};

async function withCourses(courses, assertions) {
  const fetchMock = vi.fn(async (input) => {
    const url = String(input);
    const body = url.includes('/student-classes') ? { data: courses }
      : url.includes('/students?') ? { data: [{ id: 2001, name: '合成學生', status: 'active' }], total: 1 }
        : url.includes('/class-sessions') ? { byClass: Object.fromEntries(courses.map(c => [c.id, []])) }
          : { data: [] };
    return { ok: true, json: async () => body };
  });
  vi.stubGlobal('fetch', fetchMock);
  const wrapper = shallowMount(StudentsList, {
    props: { branchId: 1 },
    global: { renderStubDefaultSlot: true, stubs: { CollapsibleGroup: false, StatusBadge: false } },
  });
  try {
    await flushPromises();
    await wrapper.find('[data-testid="student-row"]').trigger('click');
    await flushPromises();
    await assertions(wrapper);
    expect(fetchMock.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true);
  } finally {
    wrapper.unmount();
  }
}

describe('In-App #353: existing course history stays distinct from current balances', () => {
  it.each([
    ['completed', '已完課', 'neutral'],
    ['settled', '已結算', 'success'],
    ['settled_pending', '已結束，未收', 'danger'],
    ['waived', '不收了', 'success'],
  ])('labels an existing %s row without hiding its recorded balance or reconciliation task', async (closed_reason, label, tone) => {
    await withCourses([{ ...ordinary, closed_reason, history_reason: closed_reason }], async (wrapper) => {
      if (closed_reason === 'settled_pending' || closed_reason === 'waived') {
        expect(wrapper.find(CHIPS).exists()).toBe(false);
        wrapper.findComponent({ name: 'FilterChip' }).vm.$emit('click');
        await flushPromises();
      }
      // in-app #448: history is one muted 「+N 歷史」 chip, never a per-contract chip.
      expect(wrapper.findAll(CHIPS)).toHaveLength(1);
      expect(wrapper.find('[data-testid="history-chip"]').text()).toBe('+1 歷史');
      expect(wrapper.findAll('.student-course-card')).toHaveLength(0);
      await wrapper.find('.sl-history-toggle').trigger('click');
      const history = wrapper.find('.sl-history-card');
      expect(history.exists()).toBe(true);
      const badge = history.find('[data-slot="status-badge"]');
      expect(badge.text()).toBe(label);
      expect(badge.attributes('data-tone')).toBe(tone);
      const actions = history.find('.sl-history-card__actions').text();
      expect(actions.includes('刪除')).toBe(closed_reason !== 'waived');
    });
  });

  it('carries the monthly review reason from the API to the history tag title', async () => {
    const course = { ...ordinary, payment_type: 'monthly', closed_reason: 'settled_pending', history_reason: 'settled_pending',
      payment_status: 'review_required', monthly_payment: { review_reasons: ['item_period_outside_contract'] } };
    await withCourses([course], async (wrapper) => {
      wrapper.findComponent({ name: 'FilterChip' }).vm.$emit('click');
      await flushPromises();
      await wrapper.find('.sl-history-toggle').trigger('click');
      const tag = wrapper.findAll('.sl-history-card span').find(s => s.text() === '已結束，待核對');
      expect(tag?.attributes('title')).toBe('帳單期間超出合約日期');
      expect(tag?.attributes('data-tone')).toBe('warning');
    });
  });

  it('does not treat an active unpaid zero as completed, or allocate a shared pool to a member', async () => {
    await withCourses([
      ordinary,
      { ...ordinary, id: 7002, subject: 'English', PackageID: 9001, package_total_sessions: 8, package_remaining_sessions: 6 },
      { ...ordinary, id: 7003, subject: 'Science', payment_type: 'monthly', monthly_sessions: 4 },
    ], (wrapper) => {
      const pills = wrapper.findAll(CHIPS);
      expect(pills).toHaveLength(3);
      expect(pills.map(p => p.find('strong').text())).toEqual(['0堂', '共用方案', '每月4堂']);
      expect(pills.every(p => !p.text().includes('歷史'))).toBe(true);
      expect(wrapper.findAll('.student-course-picker__button')).toHaveLength(3);
      expect(wrapper.findAll('.student-course-card')).toHaveLength(1); // in-app 621 / 628: only the picked course
      expect(wrapper.find('.student-course-card__next-step').text()).toContain('先處理課程續報');
    });
  });
});
