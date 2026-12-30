import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import SessionEditModal from '../SessionEditModal.vue';
import CalendarSessionEditModal from '../../calendar/modals/CalendarSessionEditModal.vue';
import { authedFetch, getAccessToken } from '../../../lib/authedFetch';
import { invalidateRequestScope } from '../../../lib/requestScope';

vi.mock('../../../lib/authedFetch', () => ({ getAccessToken: vi.fn(), authedFetch: vi.fn() }));
enableAutoUnmount(afterEach);
const date = '2098-08-08';
const lesson = { id: 73, student_class_id: 14, session_date: date, start_time: '13:00', end_time: '15:00', status: 'scheduled' };
const preview = {
  student_class_id: 14, executable: true, preview_token: 'synthetic', affected_future_scheduled_count: 1,
  affected_future_scheduled: [{ session_id: 73, date, start_time: '13:00', end_time: '15:00' }],
  original_charge: 4500, new_charge: 3000, original_session_count: 3, new_session_count: 2,
};
const result = { cancelled_session_ids: [73], after: { ID: 14, SessionCount: 2, Charge: 3000 } };
const response = (data, status = 200) => ({ ok: status === 200, status, json: async () => data });
const button = (w, name) => w.findAll('button').find(b => b.text() === name);
const tap = async (w, name) => {
  const b = button(w, name);
  expect(b, name).toBeDefined();
  await b.trigger('click');
  await flushPromises();
};
const url = '/api/v1/student-classes/14/contract-amendment/lesson';
function form(overrides = {}) {
  return { student_name: '合成', session_id: 73, student_class_id: 14, session_date: date, current_status: 'scheduled',
    start_time: '13:00', end_time: '15:00', ...overrides };
}
async function openCourse(changes = {}, canReduce = true) {
  const w = mount(SessionEditModal, { props: { show: true, mode: 'menu', form: form(changes), canReduce } });
  await w.get('.se-btn-cancelled').trigger('click');
  return w;
}
async function openCalendar(overrides = {}) {
  const w = mount(CalendarSessionEditModal, { props: { show: true, form: form(), options: {}, session: {
    actionDate: date, isTeacher: false, featureSubstituteV2: true, canCancelSession: true, canReduce: true,
    cancelState: { show: true, loading: false }, cancelLesson: { ...lesson }, cancelTargetLabel: '08/08 13:00–15:00',
    evalRecords: [], evalStatus: 'ready', ...overrides,
  } }, global: { stubs: { SearchableSelect: true, DetailSheet: { template: '<div><slot /><slot name="footer" /></div>' } } } });
  await flushPromises();
  return w;
}
beforeEach(() => { vi.resetAllMocks(); getAccessToken.mockResolvedValue('synthetic'); });
for (const source of ['行事曆', '課程查找']) {
  const open = () => source === '行事曆' ? openCalendar() : openCourse();
  describe(source, () => {
    it('後端尚未整合不自動補排前，擋住「之後再排」並維持原取消文案，不能同時減堂', async () => {
      const w = await open();
      expect(button(w, '之後再排')).toBeUndefined();
      expect(w.get('[data-testid="cancel-defer-note"]').text()).toContain('不自動補排');
      await tap(w, '確定取消本堂');
      expect(w.emitted(source === '行事曆' ? 'confirm-cancel' : 'confirm-cancellation')).toHaveLength(1);
      expect(authedFetch).not.toHaveBeenCalled();
    });
    it('只預覽所點堂次，再獨立確認一次，保留已開帳單', async () => {
      const w = await open();
      authedFetch.mockResolvedValueOnce(response(preview)).mockResolvedValueOnce(response(result));
      await tap(w, '不上了，少算一堂');
      expect(authedFetch).toHaveBeenCalledTimes(1);
      expect(authedFetch.mock.calls[0][0]).toBe(url + '/preview');
      expect(JSON.parse(authedFetch.mock.calls[0][1].body)).toEqual({ class_session_id: 73 });
      const summary = w.get('[data-testid="lesson-reduction-preview"]').text();
      for (const part of ['3 堂', '2 堂', '4,500', '3,000']) expect(summary).toContain(part);
      expect(w.text()).toContain('收據');
      const submit = button(w, '確認少算一堂');
      await Promise.all([submit.trigger('click'), submit.trigger('click')]);
      await flushPromises();
      expect(authedFetch).toHaveBeenCalledTimes(2);
      expect(authedFetch.mock.calls[1][0]).toBe(url);
      expect(JSON.parse(authedFetch.mock.calls[1][1].body)).toEqual({ class_session_id: 73, preview_token: 'synthetic', reason: expect.any(String) });
      expect(w.emitted('lesson-reduced')).toHaveLength(1);
      expect(w.emitted('status-change')).toBeUndefined();
      expect(w.emitted('confirm-cancel')).toBeUndefined();
    });
  });
}
it('拒絕原因照原文，沒有送出，仍能返回', async () => {
  const w = await openCourse();
  const message = '共用方案必須使用方案專用流程，不可單獨調整。';
  authedFetch.mockResolvedValueOnce(response({ message }, 422));
  await tap(w, '不上了，少算一堂');
  expect(w.text()).toContain(message);
  expect(button(w, '確認少算一堂')).toBeUndefined();
  await tap(w, '不取消');
  expect(w.find('.se-btn-cancelled').exists()).toBe(true);
  expect(authedFetch).toHaveBeenCalledTimes(1);
});
it.each([
  { student_class_id: 13 }, { new_session_count: 1 }, { preview_token: '' }, { executable: false },
  { affected_future_scheduled: [] }, { affected_future_scheduled: [{ ...preview.affected_future_scheduled[0], session_id: 75 }] },
  { affected_future_scheduled: [{ ...preview.affected_future_scheduled[0], start_time: '13:30' }] },
  { affected_future_scheduled_count: 2 }, { original_charge: null },
])('預覽缺欄、時間或受影響堂次不符則不送出 %#', async change => {
  const w = await openCourse();
  authedFetch.mockResolvedValueOnce(response({ ...preview, ...change }));
  await tap(w, '不上了，少算一堂');
  expect(button(w, '確認少算一堂')).toBeUndefined();
  expect(w.get('[role=alert]').text()).toBeTruthy();
});
it.each([{ current_status: 'attended' }, { attendance_time: '13:00' }, { session_date: '2020-01-01' }])('已點名或已開始不顯示減堂 %#', async change => {
  const w = await openCourse(change);
  expect(button(w, '不上了，少算一堂')).toBeUndefined();
  expect(authedFetch).not.toHaveBeenCalled();
});
it('老師看不到合約動作', async () => {
  const w = await openCalendar({ isTeacher: true });
  expect(button(w, '不上了，少算一堂')).toBeUndefined();
  expect(button(w, '之後再排')).toBeUndefined();
  const menu = await openCourse({}, false);
  expect(button(menu, '不上了，少算一堂')).toBeUndefined();
});
it('切換分校再確認時不會送出', async () => {
  const w = await openCourse();
  authedFetch.mockResolvedValueOnce(response(preview));
  await tap(w, '不上了，少算一堂');
  invalidateRequestScope();
  await tap(w, '確認少算一堂');
  expect(authedFetch).toHaveBeenCalledTimes(1);
  expect(button(w, '確認少算一堂')).toBeUndefined();
});
it('換堂後舊的預覽不得顯示或執行', async () => {
  let resolve;
  const w = await openCourse();
  authedFetch.mockReturnValueOnce(new Promise(r => { resolve = r; }));
  await tap(w, '不上了，少算一堂');
  await w.setProps({ form: form({ session_id: 74 }) });
  resolve(response(preview));
  await flushPromises();
  expect(button(w, '確認少算一堂')).toBeUndefined();
  expect(w.find('[data-testid="lesson-reduction-preview"]').exists()).toBe(false);
});
it('執行中失聯時先核對課表，不能改走取消或再次減堂', async () => {
  const w = await openCourse();
  authedFetch.mockResolvedValueOnce(response(preview)).mockRejectedValueOnce(new Error('offline'));
  await tap(w, '不上了，少算一堂');
  await tap(w, '確認少算一堂');
  expect(w.text()).toContain('核對');
  for (const label of ['確認少算一堂', '確定取消本堂', '之後再排', '不上了，少算一堂']) expect(button(w, label)).toBeUndefined();
  expect(w.emitted('lesson-reduced')).toBeUndefined();
  expect(authedFetch).toHaveBeenCalledTimes(2);
});
it('明確啟用 allowDefer 時才顯示「之後再排」並只觸發 keep', async () => {
  const LessonCancellation = (await import('../../calendar/LessonCancellation.vue')).default;
  const w = mount(LessonCancellation, {
    props: { lesson: { ...lesson }, label: '08/08 13:00–15:00', canReduce: true, saving: false, allowDefer: true },
  });
  expect(button(w, '之後再排')).toBeDefined();
  expect(w.find('[data-testid="cancel-defer-note"]').exists()).toBe(false);
  await tap(w, '之後再排');
  expect(w.emitted('keep')).toHaveLength(1);
  expect(authedFetch).not.toHaveBeenCalled();
});
