import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ref } from 'vue';
import fc from 'fast-check';
import { useParentLearningPages } from '../../../composables/useParentLearningPages';
import ParentPortal from '../../../pages/ParentPortal.vue';
import { getParentDashboard, parentSwitchStudent } from '../../../api';
import { trackParentPortalEvent } from '../../../lib/adoptionTelemetry';

vi.mock('../../../api', () => ({
  getParentDashboard: vi.fn(),
  parentSwitchStudent: vi.fn(),
  getParentNotificationPreferences: async () => ({}),
}));
vi.mock('../../../lib/adoptionTelemetry', () => ({ trackParentPortalEvent: vi.fn() }));

const first = { id: 11, name: '同學甲', campus_id: 9, campus_name: '新店' };
const second = { id: 22, name: '同學乙', campus_id: 16, campus_name: '木柵' };
const page = (student = first, number = 1, campus = null) => ({
  student, students: [first, second], identity_group_id: 7, cross_campus_access: 'actions',
  active_scope: campus ? 'campus' : 'all',
  enrollments: [first, second].filter(s => !campus || s.campus_id === campus)
    .map(s => ({ student_id: s.id, campus_id: s.campus_id, campus_name: s.campus_name })),
  learning_records: Array.from({ length: number === 1 ? 10 : 1 }, (_, i) => ({
    id: 100 * student.id + 10 * (number - 1) + i,
    Subject: campus ? '本校評量' : student.name + '評量',
    SessionDate: '2026-05-01', StartTime: '12:00',
  })),
  learning_records_meta: { page: number, per_page: 10, total: 11, has_more: number === 1 },
});
// A multi-campus parent can pick a slot only when the dashboard supplies the offer.
const withMakeup = () => ({
  ...page(),
  pending_makeups: [{
    id: 98, session_id: 71, subject: '數學', campus_id: 9, campus_name: '新店',
    session_date: '2026-05-01', start_time: '12:00', end_time: '14:00',
  }],
});
let view;
const tab = async t => {
  await view.get('#parent-tab-' + t).trigger('click');
  if (t === 'learning') {
    await vi.waitFor(() => expect(view.find('[data-guide="parent-learning-card"]').exists()).toBe(true), { timeout: 3000 });
  }
  await flushPromises();
};
const start = async (data = page()) => {
  localStorage.setItem('parent_portal_token', 'one');
  getParentDashboard.mockResolvedValueOnce(data);
  view = mount(ParentPortal, { global: { stubs: {
    ParentHome: true, ParentStudyWeek: true, ParentExamResults: true, ParentLearningExtras: true,
    ParentScheduleTab: true, ParentSettingsTab: true,
    SlidingIndicator: { template: '<div><slot /></div>' },
  } } });
  await flushPromises();
  await tab('learning');
};
const button = label => view.findAll('button').find(b => b.text().startsWith(label));
const rows = () => view.findAll('article.pp-report');
const load = async response => {
  getParentDashboard.mockReturnValueOnce(response);
  await button('載入更多').trigger('click');
  await flushPromises();
};
const change = async target => {
  if (typeof target === 'string') {
    const campus = target === 'all' ? null : Number(target);
    getParentDashboard.mockResolvedValueOnce(page(first, 1, campus));
    await view.get('#parent-campus-scope').setValue(target);
  } else {
    parentSwitchStudent.mockResolvedValueOnce({ token: target === first ? 'one' : 'two' });
    getParentDashboard.mockResolvedValueOnce(page(target));
    await button(target.name).trigger('click');
  }
  await flushPromises();
  await tab('learning');
};
const late = result => {
  const request = Promise.withResolvers();
  return { promise: request.promise, finish: () => result === 'success'
    ? request.resolve(page(first, 2)) : request.reject(new Error('上次載入失敗')) };
};
afterEach(() => {
  view?.unmount();
  vi.restoreAllMocks();
  vi.resetAllMocks();
  localStorage.removeItem('parent_portal_token');
});

describe('Parent learning pages belong to the visible child and campus (#4986)', () => {
  it.each([
    ['child', 'success'], ['child', 'error'], ['campus', 'success'], ['campus', 'error'],
  ])('ignores an earlier page after switching %s (%s)', async (kind, result) => {
    await start();
    const old = late(result);
    await load(old.promise);
    const student = kind === 'child' ? second : first;
    const campus = kind === 'campus' ? 16 : null;
    await change(campus ? '16' : second);
    old.finish();
    await flushPromises();
    expect(rows()).toHaveLength(10);
    expect(view.text()).not.toContain('上次載入失敗');
    expect(button('重試載入')).toBeUndefined();
    await load(page(student, 2, campus));
    expect(rows()).toHaveLength(11);
    expect(rows().every(r => r.text().includes(campus ? '本校評量' : '同學乙評量'))).toBe(true);
    expect(getParentDashboard).toHaveBeenLastCalledWith(campus ? 'one' : 'two',
      { lrPage: 2, lrPerPage: 10, campusId: campus ? '16' : null, scope: campus ? 'campus' : 'all' });
  });

  it.each(['child', 'campus'])('does not clear a new busy indicator after a round trip by %s', async kind => {
    await start();
    const old = late('success');
    await load(old.promise);
    await change(kind === 'child' ? second : '16');
    if (kind === 'campus') await change(second);
    await change(first);
    const fresh = late('success');
    await load(fresh.promise);
    old.finish();
    await flushPromises();
    expect(rows()).toHaveLength(10);
    expect(button('載入中').element.disabled).toBe(true);
    fresh.finish();
    await flushPromises();
    expect(rows()).toHaveLength(11);
    expect(getParentDashboard).toHaveBeenCalledTimes(kind === 'child' ? 5 : 6);
  });

  it('keeps earlier pages and an unsent draft across a same-child schedule update', async () => {
    await start(withMakeup());
    await load(page(first, 2));
    await view.get('.pp-lr-engage-jump').trigger('click');
    await flushPromises();
    await view.get('#pp-fb-ta-1100').setValue('草稿只留在本頁');
    await tab('schedule');
    getParentDashboard.mockImplementationOnce((_, args) => page(first, args.lrPage));
    view.getComponent({ name: 'ParentScheduleTab' }).vm.$emit('makeup-picked',
      { leaveCaseId: 98, slot: { date: '2026-05-03', start_time: '12:00', end_time: '14:00' } });
    await flushPromises();
    await tab('learning');
    expect(getParentDashboard).toHaveBeenCalledTimes(3);
    expect(rows()).toHaveLength(11);
    expect(view.get('#pp-fb-ta-1100').element.value).toBe('草稿只留在本頁');
  });

  it('retries only the failed page, deduplicates taps, and expands the next pending feedback', async () => {
    const data = page();
    data.learning_records.forEach(r => { r.parent_feedback = { content: '已留言' }; });
    await start(data);
    const old = late('error');
    getParentDashboard.mockReturnValueOnce(old.promise);
    const jump = view.get('.pp-lr-engage-jump');
    await Promise.all([jump.trigger('click'), jump.trigger('click')]);
    expect(getParentDashboard).toHaveBeenCalledTimes(2);
    old.finish();
    await flushPromises();
    expect(rows()).toHaveLength(10);
    expect(view.find('textarea').exists()).toBe(false);
    expect(button('載入更多')).toBeUndefined();
    expect(button('重試載入').attributes('aria-describedby')).toBe('parent-records-error');
    getParentDashboard.mockResolvedValueOnce(page(first, 2));
    await button('重試載入').trigger('click');
    await flushPromises();
    await jump.trigger('click');
    await flushPromises();
    expect(view.find('#pp-fb-ta-1110').exists()).toBe(true);
    expect(getParentDashboard.mock.calls.map(([, options]) => options.lrPage)).toEqual([1, 2, 2]);
  });

  it('does not open a feedback box after a round trip to another tab', async () => {
    const data = page();
    data.learning_records.forEach(r => { r.parent_feedback = { content: '已留言' }; });
    await start(data);
    const old = late('success');
    getParentDashboard.mockReturnValueOnce(old.promise);
    await view.get('.pp-lr-engage-jump').trigger('click');
    await tab('schedule');
    await tab('learning');
    old.finish();
    await flushPromises();
    expect(rows()).toHaveLength(11);
    expect(view.find('#pp-fb-ta-1110').exists()).toBe(false);
  });

  it('restores the current pages, drafts and filters after a failed campus switch', async () => {
    await start();
    const next = page(first, 2);
    next.learning_records[0].Subject = '英文評量';
    await load(next);
    await button('同學甲評量').trigger('click');
    await view.get('.pp-lr-engage-jump').trigger('click');
    await flushPromises();
    await view.get('#pp-fb-ta-1100').setValue('未送出');
    const warning = vi.spyOn(console, 'warn').mockImplementation(() => {});
    getParentDashboard.mockRejectedValueOnce(new Error('synthetic outage'));
    await view.get('#parent-campus-scope').setValue('16');
    await flushPromises();
    expect(warning).toHaveBeenCalledTimes(1);
    expect(view.get('#parent-campus-scope').element.value).toBe('all');
    expect(rows()).toHaveLength(10);
    expect(view.get('#pp-fb-ta-1100').element.value).toBe('未送出');
    await button('全部').trigger('click');
    expect(rows()).toHaveLength(11);
  });

  it.each([
    ['owner', () => page(second, 2)],
    ['enrollments', () => ({ ...page(first, 2), enrollments: [] })],
    ['access', () => ({ ...page(first, 2), cross_campus_access: 'readonly' })],
    ['page number', () => page()],
    ['page size', () => ({ ...page(first, 2), learning_records_meta: { page: 2, per_page: 25, total: 11, has_more: false } })],
    ['rows', () => ({ ...page(first, 2), learning_records: null })],
  ])('never appends a mismatched %s response and retries the same page', async (_, reply) => {
    await start();
    await load(reply());
    expect(rows()).toHaveLength(10);
    expect(button('重試載入')).toBeDefined();
    expect(button('載入更多')).toBeUndefined();
    getParentDashboard.mockResolvedValueOnce(page(first, 2));
    await button('重試載入').trigger('click');
    await flushPromises();
    expect(rows()).toHaveLength(11);
    expect(getParentDashboard.mock.calls.map(([, options]) => options.lrPage)).toEqual([1, 2, 2]);
  });

  it('clears a draft and all previous pages when an enrollment disappears during a refresh', async () => {
    await start(withMakeup());
    await load(page(first, 2));
    await view.get('.pp-lr-engage-jump').trigger('click');
    await flushPromises();
    await view.get('#pp-fb-ta-1100').setValue('舊草稿');
    await tab('schedule');
    const current = page();
    current.enrollments.pop();
    getParentDashboard.mockResolvedValueOnce(current);
    view.getComponent({ name: 'ParentScheduleTab' }).vm.$emit('makeup-picked',
      { leaveCaseId: 98, slot: { date: '2026-05-03', start_time: '12:00', end_time: '14:00' } });
    await flushPromises();
    await tab('learning');
    expect(rows()).toHaveLength(10);
    expect(view.find('#pp-fb-ta-1100').exists()).toBe(false);
    await view.get('.pp-lr-engage-jump').trigger('click');
    await flushPromises();
    expect(view.get('#pp-fb-ta-1100').element.value).toBe('');
  });

  it('does not restore a dashboard that finishes after logout', async () => {
    await start();
    const old = Promise.withResolvers();
    getParentDashboard.mockReturnValueOnce(old.promise);
    await view.get('#parent-campus-scope').setValue('16');
    await view.get('.pp-btn-logout').trigger('click');
    view.getComponent({ name: 'ParentSettingsTab' }).vm.$emit('logout');
    await flushPromises();
    old.resolve(page(first, 1, 16));
    await flushPromises();
    expect(view.find('#parent-tab-learning').exists()).toBe(false);
    expect(trackParentPortalEvent.mock.calls.filter(([, type]) => type === 'parent.dashboard_opened')).toHaveLength(1);
  });

  it('keeps only the latest visit across delayed page successes and failures', async () => {
    const token = ref('one');
    const dashboard = ref(page());
    const appliedCampusScope = ref('all');
    const switchingCampus = ref(false);
    const switchingStudent = ref(false);
    let pages;
    view = mount({
      setup() {
        pages = useParentLearningPages({ token, dashboard, appliedCampusScope, switchingCampus, switchingStudent });
        return () => null;
      },
    });
    const steps = fc.uniqueArray(fc.record({ index: fc.integer({ min: 0, max: 30 }),
      fail: fc.boolean(), campus: fc.boolean() }), { minLength: 2, maxLength: 8, selector: step => step.index });
    await fc.assert(fc.asyncProperty(steps, async order => {
      const pending = order.map((step, i) => {
        const moving = step.campus ? switchingCampus : switchingStudent;
        moving.value = true;
        pages.applyDashboard(page(), 'all');
        moving.value = false;
        const task = Promise.withResolvers();
        getParentDashboard.mockReturnValueOnce(task.promise);
        return { ...step, i, task, done: pages.loadMoreRecords() };
      });
      const latest = pending.at(-1);
      let complete = false;
      for (const item of pending.sort((a, b) => a.index - b.index)) {
        const reply = page(first, 2);
        reply.learning_records[0].Subject = '評量' + item.i;
        if (item.fail) item.task.reject(new Error('暫時無回應'));
        else item.task.resolve(reply);
        expect(await item.done).toBe(item === latest && !item.fail);
        if (item === latest) complete = true;
        expect(pages.lrLoading.value).toBe(!complete);
        expect(Boolean(pages.lrError.value)).toBe(complete && latest.fail);
        const actual = pages.allLearningRecords.value.slice(10).map(r => r.Subject);
        expect(actual).toEqual(complete && !latest.fail ? ['評量' + latest.i] : []);
      }
    }), { seed: 498603, numRuns: 48 });
  });

  it('never opens a different child’s feedback when a pending jump resumes', async () => {
    const current = page();
    current.learning_records.forEach(r => { r.parent_feedback = { content: '已留言' }; });
    await start(current);
    const old = late('success');
    getParentDashboard.mockReturnValueOnce(old.promise);
    await view.get('.pp-lr-engage-jump').trigger('click');
    await change(second);
    old.finish();
    await flushPromises();
    expect(view.find('#pp-fb-ta-2200').exists()).toBe(false);
    expect(rows()).toHaveLength(10);
    expect(trackParentPortalEvent.mock.calls.some(([, type]) => type === 'parent.learning_feedback_opened')).toBe(false);
  });
});
