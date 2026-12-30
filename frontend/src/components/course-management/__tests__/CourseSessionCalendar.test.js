import { describe, expect, it, beforeEach, afterEach } from 'vitest';
import { mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import CourseSessionCalendar from '../CourseSessionCalendar.vue';
import perfFlags from '../../../lib/perfFlags.js';
import { isCourseSessionCalendarEnabled } from '../../../composables/course-management/useCourseSessionCalendar.js';

function mountCalendar(overrides = {}) {
  return mount(CourseSessionCalendar, {
    props: {
      course: {
        id: 101, payment_type: 'session', status: 'active',
        scheduling_policy: 'auto_recurrence', start_time: '16:00', ...(overrides.course || {}),
      },
      sessions: overrides.sessions || [
        { date: '2026-09-10', isProjected: false, id: 1, status: 'attended' },
        { date: '2026-09-24', isProjected: true, id: null, status: 'projected' },
      ],
      createEnabled: overrides.createEnabled ?? true,
      todayYmd: overrides.todayYmd || '2026-09-17',
      initialYear: overrides.initialYear ?? 2026,
      initialMonth: overrides.initialMonth ?? 9,
    },
  });
}

describe('CourseSessionCalendar', () => {
  it('renders materialized/projected labels and has no cancel control', () => {
    const wrapper = mountCalendar();
    expect(wrapper.find('[data-testid="csc-day-2026-09-10"]').text()).toContain('已排');
    expect(wrapper.find('[data-testid="csc-day-2026-09-24"]').text()).toContain('預排');
    expect(wrapper.text()).toMatch(/點空白的未來日期可新增堂次/);
    expect(wrapper.findAll('button').every((b) => !/取消堂次|取消排課/.test(b.text()))).toBe(true);
  });

  it('labels a passed projected day 未點名 and keeps it clickable (#6582)', async () => {
    const day = (date) => ({ date, isProjected: true, id: null, status: 'projected' });
    const wrapper = mountCalendar({ sessions: [day('2026-09-16'), day('2026-09-17'), day('2026-09-24')] });
    const cell = (date) => wrapper.get(`[data-testid="csc-day-${date}"]`);
    expect(cell('2026-09-16').text()).toContain('未點名');
    expect(cell('2026-09-16').text()).not.toContain('預排');
    expect(cell('2026-09-16').attributes('aria-label')).toBe('2026-09-16 未點名堂次');
    expect(cell('2026-09-17').text()).toContain('預排'); // today
    expect(cell('2026-09-24').text()).toContain('預排');
    expect(wrapper.get('.csc-legend').text()).toMatch(/預排.*未點名/);
    await cell('2026-09-16').trigger('click');
    expect(wrapper.emitted('select-day')[0][0]).toEqual({ date: '2026-09-16' });
  });

  it('opens January from the December 1/2 cell without selecting or creating a lesson', async () => {
    const wrapper = mountCalendar({
      initialMonth: 12, todayYmd: '2026-12-29',
      sessions: [{ date: '2027-01-02', id: 58, status: 'scheduled', startTime: '17:00', endTime: '19:00' }],
    });
    const jump = wrapper.get('[aria-label="切換至 2027 年 1 月查看 1/2"]');
    expect(jump.text()).toContain('1/2');
    expect(jump.attributes('data-date')).toBeUndefined();
    await jump.trigger('click');
    expect(wrapper.get('.csc-month').text()).toBe('2027年1月');
    expect(wrapper.get('[data-testid="csc-time-2027-01-02"]').text()).toBe('17:00');
    expect(wrapper.emitted('select-day')).toBeFalsy();
    expect(wrapper.emitted('create-day')).toBeFalsy();
    await wrapper.get('[data-testid="csc-day-2027-01-02"]').trigger('click');
    expect(wrapper.emitted('select-day')).toEqual([[{ date: '2027-01-02' }]]);
  });

  it('keeps a previous-month jump read-only and outside drag targets', async () => {
    const wrapper = mountCalendar({
      initialYear: 2027, initialMonth: 1, todayYmd: '2026-12-29', createEnabled: false,
      sessions: [{ date: '2027-01-02', id: 58, status: 'scheduled', startTime: '17:00' }],
    });
    await wrapper.setProps({ canMoveSession: () => true });
    const jump = wrapper.get('[aria-label="切換至 2026 年 12 月查看 12/31"]');
    expect(jump.text()).toContain('12/31');
    await wrapper.get('[data-testid="csc-day-2027-01-02"]').trigger('dragstart');
    await jump.trigger('drop');
    await jump.trigger('click');
    expect(wrapper.get('.csc-month').text()).toBe('2026年12月');
    expect(wrapper.get('[data-testid="csc-day-2026-12-31"]').attributes('disabled')).toBeDefined();
    for (const event of ['select-day', 'create-day', 'move-session']) expect(wrapper.emitted(event)).toBeFalsy();
  });

  it('emits create-day only for empty future dates', async () => {
    const wrapper = mountCalendar();
    await wrapper.find('[data-testid="csc-day-2026-09-25"]').trigger('click');
    expect(wrapper.emitted('create-day')[0][0]).toEqual({ date: '2026-09-25' });
    await wrapper.find('[data-testid="csc-day-2026-09-11"]').trigger('click');
    await wrapper.find('[data-testid="csc-day-2026-09-10"]').trigger('click');
    expect(wrapper.emitted('create-day')).toHaveLength(1);
  });

  it('hides create when createEnabled is false', async () => {
    const wrapper = mountCalendar({ createEnabled: false });
    expect(wrapper.find('[data-testid="csc-day-2026-09-25"]').attributes('disabled')).toBeDefined();
    await wrapper.find('[data-testid="csc-day-2026-09-25"]').trigger('click');
    expect(wrapper.emitted('create-day')).toBeFalsy();
  });

  it('emits select-day for occupied dates without mutations', async () => {
    const wrapper = mountCalendar();
    await wrapper.find('[data-testid="csc-day-2026-09-10"]').trigger('click');
    expect(wrapper.emitted('select-day')[0][0]).toEqual({ date: '2026-09-10' });
    expect(wrapper.emitted('create-day')).toBeFalsy();
  });
});

describe('CourseSessionCalendar times and drag', () => {
  const sessions = [
    { date: '2026-09-24', id: 7, startTime: '19:00:00', status: 'scheduled' },
    { date: '2026-09-10', id: 1, startTime: '16:00', status: 'attended' },
    { date: '2026-09-29', id: 8, startTime: '18:00' },
    { date: '2026-09-29', id: 9, startTime: '10:00' },
    { date: '2026-09-30', id: 10, startTime: '17:00' },
  ];
  const mountWith = (extra = {}) => {
    const w = mountCalendar({ sessions });
    return { w, set: (p) => w.setProps(p) , ...extra };
  };

  it('shows the start time, and first time plus count on a multi-lesson day', () => {
    const { w } = mountWith();
    expect(w.find('[data-testid="csc-time-2026-09-24"]').text()).toBe('19:00');
    expect(w.find('[data-testid="csc-time-2026-09-29"]').text()).toBe('10:00 +1');
  });

  it('shows a non-normal state word from stateLabel', async () => {
    const { w } = mountWith();
    await w.setProps({ stateLabel: (s) => (s.id === 7 ? '請假' : '已上') });
    expect(w.find('[data-testid="csc-day-2026-09-24"]').text()).toContain('請假');
    expect(w.find('[data-testid="csc-day-2026-09-10"]').text()).not.toContain('已上');
  });

  it('drag emits move-session; past dates and locked lessons are not draggable or droppable', async () => {
    const { w } = mountWith();
    await w.setProps({ canMoveSession: (s) => s.id !== 10 });
    const src = w.find('[data-testid="csc-day-2026-09-24"]');
    expect(src.attributes('draggable')).toBe('true');
    expect(w.find('[data-testid="csc-day-2026-09-30"]').attributes('draggable')).toBeUndefined(); // locked
    expect(w.find('[data-testid="csc-day-2026-09-10"]').attributes('draggable')).toBeUndefined(); // past
    expect(w.find('[data-testid="csc-day-2026-09-29"]').attributes('draggable')).toBeUndefined(); // 2 lessons
    await src.trigger('dragstart');
    await w.find('[data-testid="csc-day-2026-09-11"]').trigger('drop'); // past
    expect(w.emitted('move-session')).toBeFalsy();
    await w.find('[data-testid="csc-day-2026-09-25"]').trigger('drop');
    expect(w.emitted('move-session')[0][0]).toEqual({ sessionId: 7, fromDate: '2026-09-24', toDate: '2026-09-25' });
  });

  it('a cancelled drag is forgotten: a later unrelated drop moves nothing', async () => {
    const { w } = mountWith();
    await w.setProps({ canMoveSession: () => true });
    const src = w.find('[data-testid="csc-day-2026-09-24"]');
    await src.trigger('dragstart');
    await src.trigger('dragend');
    await w.find('[data-testid="csc-day-2026-09-25"]').trigger('drop');
    expect(w.emitted('move-session')).toBeFalsy();
  });

  it('has no drag at all unless the parent passes canMoveSession', () => {
    const { w } = mountWith();
    expect(w.find('[data-testid="csc-day-2026-09-24"]').attributes('draggable')).toBeUndefined();
  });
});

describe('CourseSessionCalendar flag gate + CourseManagement host', () => {
  let original;
  beforeEach(() => { original = perfFlags.COURSE_SESSION_CALENDAR_V1; });
  afterEach(() => { perfFlags.COURSE_SESSION_CALENDAR_V1 = original; });

  it('defaults OFF', () => {
    expect(perfFlags.COURSE_SESSION_CALENDAR_V1).toBe(false);
    expect(isCourseSessionCalendarEnabled(perfFlags)).toBe(false);
  });

  it('gates CM entry and reuses existing writers (no cancel calendar path)', () => {
    const source = readFileSync(resolve(__dirname, '../../../pages/CourseManagement.vue'), 'utf8');
    expect(source).toContain('isCourseSessionCalendarEnabled');
    expect(source).toContain('v-if="courseSessionCalendarEnabled"');
    expect(source).toContain('openManualSessionModal(course, date ? { date } : null)');
    expect(source).not.toMatch(/calendar-sessions|openCourseSessionCalendarCancel/);
  });
});
