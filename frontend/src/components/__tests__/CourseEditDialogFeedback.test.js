import { readFileSync } from 'node:fs';
import { mount, flushPromises } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CourseEditStatus from '../CourseEditStatus.vue';
import CourseEditForm from '../CourseEditForm.vue';
import { courseSaveResultTitle, billBehindFeeToast } from '../../lib/coursePricing.js';

vi.mock('../../lib/substituteApi.js', () => ({ fetchTeacherAvailability: vi.fn(async () => []) }));

const read = (rel) => readFileSync(new URL(rel, import.meta.url), 'utf8');
const hourCourse = { Charge: 18000, TotalHours: 12, Rate: 1500, rate_unit: 'hour' };

describe('edit-course dialog feedback', () => {
  it('limits a teacher change to Taipei today, including typed dates, without blocking a reverted change (#6882)', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-09-30T16:10:00Z'));
    try {
      const w = mount(CourseEditForm, {
        props: {
          modelValue: { subject: 'Math', teacher_id: 3, original_teacher_id: 3, payment_type: 'session' },
          teachers: [{ id: 3, username: '原老師' }, { id: 5, username: '新老師' }],
        },
        global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
      });
      await flushPromises();
      const select = w.get('select[aria-label="老師"]');
      await select.setValue('5');
      const date = w.get('[data-testid="teacher-effective-date"]');
      expect(date.attributes('max')).toBe('2026-10-01');
      expect(w.text()).not.toMatch(/調課或換老師|代課/);
      for (const valid of ['2026-09-30', '2026-10-01', '']) {
        await date.setValue(valid);
        expect(w.vm.hasErrors).toBe(false);
      }
      await date.setValue('2026-10-02');
      expect(w.vm.hasErrors).toBe(true);
      expect(date.attributes('aria-invalid')).toBe('true');
      expect(w.get('.field-error').text()).toContain('今天或更早');
      expect(w.get('.field-error').text()).toContain(import.meta.env.VITE_FEATURE_SUBSTITUTE_V2 === '0' ? '代課' : '調課或換老師');
      await select.setValue('3');
      expect(w.find('[data-testid="teacher-effective-date"]').exists()).toBe(false);
      expect(w.vm.hasErrors).toBe(false);
      w.unmount();
    } finally {
      vi.useRealTimers();
    }
  });

  it('(a) shows the stored breakdown for an hour-priced course, and only the total otherwise', () => {
    expect(mount(CourseEditStatus, { props: { course: hourCourse } }).get('[data-testid="course-edit-breakdown"]').text())
      .toBe('目前金額 NT$18,000（12 小時 × NT$1,500）');
    const adjusted = mount(CourseEditStatus, { props: { course: { ...hourCourse, Charge: 13500 } } });
    expect(adjusted.get('[data-testid="course-edit-breakdown"]').text()).toBe('目前金額 NT$13,500');
    const session = mount(CourseEditStatus, { props: { course: { Charge: 9600, rate_unit: 'session' } } });
    expect(session.get('[data-testid="course-edit-breakdown"]').text()).toBe('目前金額 NT$9,600');
    expect(mount(CourseEditStatus, { props: { course: { Charge: 0 } } }).find('[data-testid="course-edit-breakdown"]').exists()).toBe(false);
  });

  it('(b) save result comes from the server amount; unchanged says only 已儲存', () => {
    expect(courseSaveResultTitle(18000, { Charge: 21000 })).toBe('已儲存：金額 NT$18,000 → NT$21,000');
    expect(courseSaveResultTitle(18000, { Charge: 18000 })).toBe('已儲存');
    expect(courseSaveResultTitle(null, {})).toBe('已儲存');
  });

  it('#5930 (b) the server\'s bill-behind-fee sentence becomes a warning toast; none without it', () => {
    const msg = '學費改成 NT$9600 了，但這門課已經開的帳單還是 NT$8800';
    expect(billBehindFeeToast({ bill_behind_fee: { invoice_id: 7, message: msg } })).toMatchObject({ title: '帳單沒有跟著改', description: msg, variant: 'warning' });
    expect(billBehindFeeToast({ Charge: 9600 })).toBeNull();
    for (const page of ['../../pages/CourseManagement.vue', '../../pages/StudentsList.vue']) expect(read(page)).toContain('billBehindFeeToast(payload)');
  });

  it('(c) a server error is shown as an alert; a blocked save explains why', () => {
    const failed = mount(CourseEditStatus, { props: { course: hourCourse, error: '這個時段已被占用' } });
    expect(failed.get('[role="alert"]').text()).toBe('這個時段已被占用');
    const blocked = mount(CourseEditStatus, { props: { blockedReason: '還不能儲存：老師為必填' } });
    expect(blocked.get('[data-testid="course-edit-blocked"]').text()).toContain('老師為必填');
  });

  it('chips: the chosen billing unit is marked at once (aria-pressed + check mark)', async () => {
    const w = mount(CourseEditForm, {
      props: { modelValue: { subject: 'Math', teacher_id: 1, payment_type: 'session', rate_unit: 'session' } },
      global: { stubs: { TeacherAvailabilityPlanner: true, CoursePaymentDateField: true } },
    });
    await flushPromises();
    const [session, hour] = w.findAll('.rate-unit-btn');
    expect(session.attributes('aria-pressed')).toBe('true');
    expect(hour.attributes('aria-pressed')).toBe('false');
    await hour.trigger('click');
    expect(hour.attributes('aria-pressed')).toBe('true');
    expect(hour.find('.rate-unit-check').exists()).toBe(true);
    expect(session.find('.rate-unit-check').exists()).toBe(false);
  });

  it('layout: the body is the scroll container (a div, not a fieldset) and the footer cannot be overlapped', () => {
    const src = read('../../pages/StudentsList.vue');
    expect(src).toMatch(/STUDENT_TOOL_BODY = '[^']*tw:min-h-0[^']*tw:overflow-y-auto/);
    expect(src).toMatch(/STUDENT_TOOL_FOOTER = '[^']*tw:shrink-0/);
    expect(src).toContain('<div :class="STUDENT_TOOL_BODY" data-testid="course-edit-body">');
    expect(src).not.toMatch(/<fieldset :class="\[STUDENT_TOOL_BODY/);
  });

  it('save button: disabled with a spinner while saving, and double clicks are ignored', () => {
    const src = read('../../pages/StudentsList.vue');
    expect(src).toContain(':disabled="courseEditSaving || editFormRef?.hasErrors"');
    expect(src).toMatch(/<Loader2 v-if="courseEditSaving"[^>]*tw:motion-reduce:animate-none/);
    expect(src).toContain("courseEditSaving ? '儲存中…' : '儲存'");
    expect(src).toMatch(/if \(!courseEditorOpen\.value \|\| courseEditSaving\.value/);
  });

  it('shared buttons have a pressed state that respects reduced motion', () => {
    const btn = read('../ui/button/index.js');
    expect(btn).toContain('tw:active:scale-[0.97]');
    expect(btn).toContain('tw:motion-reduce:active:scale-100');
    expect(btn).toContain('tw:active:bg-primary/75');
  });
});
