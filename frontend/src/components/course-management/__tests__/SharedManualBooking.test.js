import { describe, expect, it } from 'vitest';
import { mount } from '@vue/test-utils';
import ManualSessionModal from '../ManualSessionModal.vue';

import { bookingReviewLinks } from '../../../lib/sharedBookingReview.js';

const source = { id: 61, student_id: 9, PackageID: 83, branch_id: 2, subject: '歷史', is_active_course: true };
const other = { ...source, id: 62, subject: '地理' };
const full = { can_add: false, error_code: 'PACKAGE_LIMIT', renewal_warning: true, available_sessions: 0,
  message: '共用方案剩餘堂數已排滿，請先續課再排課', renewal_message: '未來預排 5 堂，請先續課再排課。',
  remaining_sessions: 4, future_planned_sessions: 4, projected_future_planned_sessions: 5,
  start_time: '15:00', end_time: '17:00', duration_minutes: 120 };
function render(result = full, options = {}) {
  return mount(ManualSessionModal, { props: {
    show: true, form: { session_date: '2026-09-05', start_time: '15:00' }, course: source,
    today: '2026-09-05', result, sharedLessons: [{ courseId: other.id, subject: '地理', date: '2026-09-06', time: '17:00' }],
    ...options,
  } });
}

describe('#6781 shared package manual booking', () => {
  it('separates scheduled slots from spent lessons and only navigates to an existing course', async () => {
    const w = render();
    expect(w.text()).toContain('還有 4 堂，已排 4 堂');
    expect(w.text()).not.toContain('先續課');
    expect(w.text()).not.toContain('預排 5');
    expect(w.text()).not.toContain('請先找到原本那堂課');
    const btn = w.get('[data-testid="review-shared-lesson"]');
    expect(btn.text()).toContain('地理');
    expect(btn.text()).toContain('2026-09-06');
    await btn.trigger('click');
    expect(w.emitted('review-shared')).toEqual([[62]]);
    expect(w.emitted('submit')).toBeUndefined();
    expect(w.emitted('check')).toBeUndefined();
    await w.setProps({ submitting: true });
    expect(btn.attributes('disabled')).toBeDefined();
    await w.setProps({ checking: true });
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    w.unmount();
  });
  it('#6782 replaces the review links with the exact weekly swap preview only when booking is allowed', async () => {
    const w = render();
    const submit = w.get('.actions button:last-child');
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(true);
    await submit.trigger('click');
    expect(w.emitted('submit')).toBeUndefined();

    const swap = { ...full, can_add: true, error_code: null, renewal_warning: false,
      gives_up: '歷史、地理 2026-09-26 17:00', projected_future_planned_sessions: 4 };
    await w.setProps({ result: swap });
    expect(w.text()).toContain('可以預約');
    expect(w.text()).toContain('這堂會換掉最遠的一堂：歷史、地理 2026-09-26 17:00');
    expect(w.text()).not.toContain('可預約額度 0 堂');
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    expect(w.emitted('submit')).toBeUndefined();
    await submit.trigger('click');
    expect(w.emitted('submit')).toHaveLength(1);

    // A 409 can include the new candidate but cannot be treated as a successful preview.
    await w.setProps({ result: { ...swap, can_add: false, error_code: 'GIVES_UP_CHANGED', message: '請重新檢查換課對象後再預約' } });
    expect(w.text()).toContain('請重新檢查換課對象後再預約');
    expect(w.text()).not.toContain('這堂會換掉');
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    await submit.trigger('click');
    expect(w.emitted('submit')).toHaveLength(1);

    await w.setProps({ result: { ...full, future_planned_sessions: 5 } });
    expect(w.text()).toContain('還有 4 堂，已排 5 堂');
    expect(w.text()).not.toContain('這堂會換掉');
    await w.get('[data-testid="review-shared-lesson"]').trigger('click');
    expect(w.emitted('review-shared')).toEqual([[62]]);
    await submit.trigger('click');
    expect(w.emitted('submit')).toHaveLength(1);
    w.unmount();
  });
  it('never recommends releasing a slot from an exhausted or unconfirmed package', async () => {
    const w = render({ ...full, remaining_sessions: 0, future_planned_sessions: 0 });
    expect(w.text()).toContain('堂數已用完');
    expect(w.text()).toContain('續課');
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    for (const v of [null, '', false, -1, 1.5, undefined]) {
      await w.setProps({ result: { ...full, remaining_sessions: v, message: '請確認共用方案' } });
      expect(w.text()).toContain('請確認共用方案');
      expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    }
    w.unmount();
  });
  it('handles incomplete planning and unrelated refusals without implying every lesson was booked', async () => {
    const w = render({ ...full, future_planned_sessions: 2, renewal_warning: false }, { sharedLessons: [] });
    expect(w.text()).toContain('未點名');
    expect(w.text()).not.toContain('請先核對');
    expect(w.text()).toContain('請重新整理');
    expect(w.text()).not.toContain('已排滿');
    expect(w.find('[data-testid="review-shared-lesson"]').exists()).toBe(false);
    await w.setProps({ result: { ...full, error_code: 'STUDENT_CONFLICT', message: '學生衝堂' } });
    expect(w.text()).toContain('學生衝堂');
    expect(w.text()).not.toContain('還有 4 堂');
    await w.setProps({ result: full, isMonthly: true });
    expect(w.text()).not.toContain('還有 4 堂');
    w.unmount();
  });
});

describe('#6781 scoped review links', () => {
  const args = {
    source, branchId: 2, today: '2026-09-05', courses: [source, other],
    rows: { 62: [{ status: 'scheduled', date: '2026-09-06', startTime: '17:00:00' }] },
  };
  it('restricts courses to the current campus, same student and same package', () => {
    const extras = [{ branch_id: 3 }, { student_id: 6 }, { PackageID: 30 }, { is_active_course: false },
      { student_id: null }, { PackageID: null }, { Stop: 1 }, { branch_id: null, campus_id: 3 }];
    const courses = args.courses.concat(extras.map((patch, i) => ({ ...other, ...patch, id: 70 + i })));
    expect(bookingReviewLinks({ ...args, courses }).map(x => x.courseId)).toEqual([62, 61]);
    expect(bookingReviewLinks({ ...args, branchId: 3 })).toEqual([]);
    expect(bookingReviewLinks({ ...args, source: { ...source, student_id: null } })).toEqual([]);
    expect(bookingReviewLinks({ ...args, courses: [other] })).toEqual([]);
  });
  it('uses the student campus when a same-site room belongs to a different campus', () => {
    const borrowed = { ...source, branch_id: 3, student: { id: 9, CampusID: 2 } };
    const sister = { ...other, branch_id: 4, student: { id: 9, CampusID: '2' } };
    const scope = { ...args, source: borrowed, courses: [borrowed, sister] };
    expect(bookingReviewLinks(scope).map(x => x.courseId)).toEqual([62, 61]);
    for (const patch of [{ student: { id: 9, CampusID: 8 } }, { student: { id: 7, CampusID: 2 } },
      { student: { id: 9, CampusID: 0 } }, { student_campus_id: 4 }, { campus_id: 4 }]) {
      const alien = { ...borrowed, branch_id: 2, ...patch };
      expect(bookingReviewLinks({ ...scope, source: alien, courses: [alien, sister] })).toEqual([]);
      expect(bookingReviewLinks({ ...scope, courses: [borrowed, { ...alien, id: 62 }] }).map(x => x.courseId)).toEqual([61]);
    }
  });
  it('rejects ambiguous IDs and stale or mismatched course scopes', () => {
    for (const value of [true, [9], '9e0', 0, -1, null, {}]) {
      const bad = { ...source, student_id: value };
      expect(bookingReviewLinks({ ...args, source: bad, courses: [bad, other] })).toEqual([]);
    }
    for (const patch of [{ _noncanonical: true }, { branch_id: 3 }, { Stop: 1 }, { closed_reason: 'waived' }]) {
      expect(bookingReviewLinks({ ...args, source: { ...source, ...patch } })).toEqual([]);
    }
    for (const patch of [{ studentId: 19 }, { studentClassId: 61 }, { branchId: 3 }, { date: 'bad' }, { kind: 'projected' }]) {
      const rows = { 62: [{ ...args.rows[62][0], ...patch }] };
      expect(bookingReviewLinks({ ...args, rows }).every(c => !c.date)).toBe(true);
    }
  });
  it('only names the nearest real, pending lesson in the current date window', () => {
    const rows = { 62: [
      { date: '2026-09-05', status: 'cancelled' }, { date: '2026-09-05', status: 'attended' },
      { date: '2026-09-05', status: 'scheduled', isProjected: true }, { date: '2026-09-04', status: 'scheduled' },
      { date: '2026-09-13', status: 'leave_requested' }, { date: '2026-09-06', status: 'rescheduled', startTime: '19:00:00' },
    ] };
    const links = bookingReviewLinks({ ...args, rows });
    expect(links[0]).toMatchObject({ subject: '地理', date: '2026-09-06', time: '19:00' });
    expect(links[1].date).toBe('');
  });
});
