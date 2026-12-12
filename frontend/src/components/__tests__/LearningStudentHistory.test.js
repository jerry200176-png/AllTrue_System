import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { flushPromises, mount } from '@vue/test-utils';
import LearningRecordsPage from '../../pages/LearningRecordsPage.vue';

vi.mock('../../supabase', () => ({ supabase: { auth: { getSession: vi.fn(async () => ({ data: { session: { access_token: 'synthetic' } } })) } } }));

let wrapper, lists, reads, stale, backdated, delayed;
const base = { student_name: '合成同名', TeacherID: 9001, Subject: '數學', SessionDate: '2026-09-14', StartTime: '13:00', EndTime: '14:00' };
const rows = [
  { ...base, id: 201, student_id: 11, StudentClassID: 41, Status: 'pending', Progress: '三角函數' },
  { ...base, id: 202, student_id: 12, StudentClassID: 42, Status: 'pending', Progress: '平面幾何' },
  { ...base, id: 203, student_id: 11, StudentClassID: 43, Status: 'approved', Subject: '國文', Progress: '詩詞欣賞' },
];

async function open(userRole = 'director', props = {}) {
  wrapper = mount(LearningRecordsPage, { props: { branchId: 1, userRole, userId: 9001, ...props }, attachTo: document.body });
  await flushPromises();
}
beforeEach(() => {
  localStorage.clear();
  lists = []; reads = []; stale = false; backdated = false; delayed = null;
  vi.stubGlobal('fetch', vi.fn(async (input, options) => {
    const { pathname, searchParams: q } = new URL(input, 'https://example.test');
    reads.push(options?.method || 'GET');
    let payload = { data: [], created: 0 };
    if (pathname === '/api/v1/learning-records') {
      const sid = q.get('student_id');
      if (!q.has('with_status_counts')) lists.push(q);
      if (delayed && q.get('branch_id') === '2') return delayed;
      const data = rows.filter(r => (stale || !sid || String(r.student_id) === sid) && (!q.has('status') || r.Status === q.get('status')));
      payload = { data, total: data.length, current_page: 1, last_page: 1, status_counts: { pending: 2, approved: 1 } };
      if (backdated && !q.has('with_status_counts')) {
        const history = [rows[0], { ...rows[2], id: 700, SessionDate: '2026-01-12' },
          { ...rows[2], id: 100, SessionDate: '2025-11-10', Progress: '應用文' }];
        if (q.has('before_id')) {
          const before = Number(q.get('before_id'));
          const rest = history.filter(r => !before || r.id < before).sort((a, b) => b.id - a.id);
          payload = { data: rest.slice(0, 2), pagination: 'keyset', has_more: rest.length > 2, next_before_id: rest.slice(0, 2).at(-1)?.id };
          if (stale) payload.data.push(rows[1]);
        } else payload = { data: [history[0]], current_page: 1, last_page: 3, total: 3 };
      }
    }
    return new Response(JSON.stringify(payload), { status: 200 });
  }));
});
afterEach(() => {
  wrapper?.unmount();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});

describe('single-student learning history', () => {
  it.each(['teacher', 'director'])('opens the course drawer history for one learner, across subjects and statuses (%s)', async role => {
    await open(role, { targetStudentName: '合成同名', targetStudentId: 11, feedbackFocusToken: 4 });
    expect(lists[0].get('student_id')).toBe('11');
    for (const key of ['student_name', 'status', 'start_date']) expect(lists[0].has(key)).toBe(false);
    expect(wrapper.emitted('clear-target-student')).toHaveLength(1);
    expect(wrapper.text()).toContain('三角函數');
    expect(wrapper.text()).toContain('詩詞欣賞');
    expect(wrapper.text()).not.toContain('平面幾何');
    await wrapper.get('[data-testid="lr-history-student"]').trigger('click');
    await flushPromises();
    expect(lists.at(-1).has('student_id')).toBe(false);
    expect(lists.at(-1).has('student_name')).toBe(false);
    expect(wrapper.findAll('.lr-card-student-name, .lr-group-student-btn')).toHaveLength(2);
    expect(reads.every(method => method === 'GET')).toBe(true);
  });

  it('rejects a mixed response without retaining another student under the selected history', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    await open();
    const buttons = wrapper.findAll('.lr-card-student-filter, .lr-group-student-btn');
    expect(buttons).toHaveLength(2);
    stale = true;
    await buttons[0].trigger('click');
    await flushPromises();
    expect(lists.at(-1).get('student_id')).toBe('11');
    expect(wrapper.findAll('.lr-card-student-filter, .lr-group-student-btn').length).toBeLessThanOrEqual(1);
    expect(wrapper.text()).not.toContain('平面幾何');
    expect(wrapper.get('[data-testid="lr-incomplete-records"]').text()).toContain('尚未載入完整');
    stale = false;
    await wrapper.get('[data-testid="lr-incomplete-records"] button').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="lr-incomplete-records"]').exists()).toBe(false);
    expect(wrapper.text()).toContain('三角函數');
    expect(wrapper.text()).not.toContain('平面幾何');
  });

  it.each(['載入下一頁', '載入全部記錄'])('keeps a visible retry when a later page is mixed (%s)', async action => {
    backdated = true;
    await open('director', { targetStudentName: '合成同名', targetStudentId: 11 });
    backdated = action === '載入全部記錄';
    stale = true;
    await wrapper.findAll('button').find(b => b.text().includes(action)).trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="lr-incomplete-records"]').text()).toContain('重新載入');
    expect(wrapper.text()).not.toContain('平面幾何');
    stale = false;
    await wrapper.get('[data-testid="lr-incomplete-records"] button').trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-testid="lr-incomplete-records"]').exists()).toBe(false);
    expect(lists.at(-1).get('student_id')).toBe('11');
  });

  it('drops old records, counts, pending selection and cursor even if the next branch never returns rows', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    await open();
    wrapper.vm.selectionMode = true;
    await flushPromises();
    wrapper.vm.selection.toggleAll(true);
    wrapper.vm.recordsPagination.nextBeforeId = 200;
    expect(wrapper.vm.selection.count).toBeGreaterThan(0);
    let finish;
    delayed = new Promise(resolve => { finish = resolve; });
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    expect(wrapper.vm.records).toEqual([]);
    expect(wrapper.vm.recordsPagination.total).toBe(0);
    expect(wrapper.vm.recordsPagination.nextBeforeId).toBeUndefined();
    expect(wrapper.vm.selection.count).toBe(0);
    expect(wrapper.vm.serverStatusCounts).toBeNull();
    expect(wrapper.text()).not.toContain('合成同名');
    finish(new Response('{}', { status: 503 }));
    await flushPromises();
    expect(wrapper.text()).not.toContain('合成同名');
    expect(wrapper.get('.lr-error-state').text()).toContain('重新載入');
  });

  it('includes late-entered older lessons, walks past a duplicate and stops on the final cursor page', async () => {
    backdated = true;
    await open('director', { targetStudentName: '合成同名', targetStudentId: 11 });
    await wrapper.findAll('button').find(b => b.text().includes('載入全部記錄')).trigger('click');
    await flushPromises();
    expect(lists.filter(q => q.has('before_id')).map(q => q.get('before_id'))).toEqual(['0', '201']);
    expect(lists.every(q => q.get('student_id') === '11')).toBe(true);
    expect(wrapper.vm.records.map(r => r.id).sort()).toEqual([100, 201, 700]);
    expect(wrapper.text()).toContain('詩詞欣賞');
    expect(wrapper.text()).toContain('應用文');
    expect(wrapper.find('.lr-load-more').exists()).toBe(false);
  });

  it('releases history on a branch change and keeps a manual name search usable', async () => {
    await open('director', { targetStudentId: 11, targetStudentName: '合成同名' });
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    expect(wrapper.find('[data-testid="lr-history-student"]').exists()).toBe(false);
    expect(lists.at(-1).get('branch_id')).toBe('2');
    expect(lists.at(-1).has('student_id')).toBe(false);
    await wrapper.get('#lr-student-name-filter').setValue('合成');
    await wrapper.get('#lr-advanced-filters form').trigger('submit');
    await flushPromises();
    expect(lists.at(-1).get('student_name')).toBe('合成');
  });

  it('does not carry a previous course label or export scope across campuses', async () => {
    await open('director', { targetUnfilled: { studentClassIds: [41], label: '合成甲的專班' } });
    expect(wrapper.text()).toContain('合成甲的專班');
    await wrapper.setProps({ branchId: 2 });
    await flushPromises();
    expect(wrapper.text()).not.toContain('合成甲的專班');
    expect(lists.at(-1).has('student_class_ids')).toBe(false);
    expect(wrapper.vm.targetStudentClassIds).toHaveLength(0);
  });
});
