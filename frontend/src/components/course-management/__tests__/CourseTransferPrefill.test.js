import { describe, it, expect, vi } from 'vitest';
import { mount } from '@vue/test-utils';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

vi.mock('../../../supabase', () => ({ supabase: { auth: { getSession: async () => ({ data: { session: null } }) } } }));

import CourseTransferModal from '../CourseTransferModal.vue';
import CourseSaveErrorAlert from '../CourseSaveErrorAlert.vue';
import { editabilityNextStepForError } from '../../../lib/courseEditability.js';
import { transferPrefillFromBlockedEdit, formatTransferStartDate } from '../../../lib/courseTransferPrefill.js';

// in-app #409: a blocked 課程設定 save hands off to 轉課, prefilled.
const form = {
  subject: 'math', teacher_id: 7, start_time: '16:00', duration_hours: 2,
  days_of_week: [3], day_time_slots: [{ day: 5, start_time: '15:00', duration_hours: 1.5 }],
};
const blocked = (changes, extra = {}) => ({
  code: 'billing_contract_locked', next_step: 'course_transfer',
  transfer_hint: { start_date: '2026-10-07', changes }, ...extra,
});

describe('transferPrefillFromBlockedEdit', () => {
  it('maps the course_transfer next step to a prefill with only the changed fields', () => {
    expect(transferPrefillFromBlockedEdit(blocked(['subject']), form)).toEqual({ start_date: '2026-10-07', subject: 'math' });
    expect(transferPrefillFromBlockedEdit(blocked(['teacher', 'slots']), form)).toEqual({
      start_date: '2026-10-07', teacher_id: 7, weekday: 5, time: '15:00', duration_minutes: 90,
      slots: [{ weekday: 5, time: '15:00', duration_minutes: 90 }],
    });
  });

  it('falls back to days_of_week + start_time when there are no per-day slots', () => {
    const p = transferPrefillFromBlockedEdit(blocked(['slots']), { ...form, day_time_slots: [] });
    expect(p).toEqual({ start_date: '2026-10-07', weekday: 3, time: '16:00', duration_minutes: 120,
      slots: [{ weekday: 3, time: '16:00', duration_minutes: 120 }] });
  });

  it('carries every edited weekly slot, not just the first', () => {
    const multi = { ...form, day_time_slots: [{ day: 1, start_time: '15:00', duration_hours: 1 }, { day: 4, start_time: '18:30', duration_hours: 2 }] };
    expect(transferPrefillFromBlockedEdit(blocked(['slots']), multi).slots).toEqual([
      { weekday: 1, time: '15:00', duration_minutes: 60 }, { weekday: 4, time: '18:30', duration_minutes: 120 },
    ]);
  });

  it('withholds a seven-slot shortcut the existing endpoint cannot accept', () => {
    const seven = { ...form, day_time_slots: Array.from({ length: 7 }, (_, i) => ({ day: i + 1, start_time: '15:00', duration_hours: 1 })) };
    const prefill = transferPrefillFromBlockedEdit(blocked(['slots']), seven);
    expect(prefill.blocked_reason).toContain('最多支援每週 6 個時段');
    expect(prefill.slots).toBeUndefined();
    const wrapper = mount(CourseSaveErrorAlert, { props: {
      error: { message: '未儲存', nextStep: 'course_transfer', transferPrefill: prefill }, canOpen: () => true,
    } });
    expect(wrapper.find('[data-testid="save-error-action"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="save-error-transfer-blocked"]').text()).toContain('修改尚未儲存');
    expect(transferPrefillFromBlockedEdit(blocked(['slots']), { ...seven, day_time_slots: seven.day_time_slots.slice(0, 6) }).slots).toHaveLength(6);
    wrapper.unmount();
  });

  it('labels locked billing edits that 轉課 will not carry', () => {
    const err = blocked(['teacher'], { transfer_hint: { start_date: '2026-10-07', changes: ['teacher'], not_carried: ['SessionCount'] } });
    expect(transferPrefillFromBlockedEdit(err, form).not_carried).toEqual(['購買堂數']);
  });

  it('withholds empty-schedule edits even when the server hint mentions only subject', () => {
    const edited = { ...form, subject: 'english', day_time_slots: [], days_of_week: [] };
    const prefill = transferPrefillFromBlockedEdit(blocked(['subject']), edited, form);
    expect(prefill.blocked_reason).toContain('轉課無法套用空排課');
    const wrapper = mount(CourseSaveErrorAlert, { props: {
      error: { message: '未儲存', nextStep: 'course_transfer', transferPrefill: prefill }, canOpen: () => true,
    } });
    expect(wrapper.find('[data-testid="save-error-action"]').exists()).toBe(false);
    expect(wrapper.find('[data-testid="save-error-transfer-blocked"]').text()).toContain('尚未儲存');
    wrapper.unmount();
  });

  it('lists mixed edited fields even when the subject guard omitted locked_fields', () => {
    const original = { ...form, sessions_purchased: 8, memo: '原備註', room_id: 1, class_type: 'one_on_one', rate_per_30min: 500 };
    const edited = { ...original, subject: 'english', sessions_purchased: 12, memo: '新備註', room_id: 2, class_type: 'one_on_two', rate_per_30min: 600 };
    const prefill = transferPrefillFromBlockedEdit(blocked(['subject']), edited, original);
    expect(prefill.subject).toBe('english');
    expect(prefill.not_carried).toEqual(['購買堂數', '備註', '教室', '班型', '單價']);
    expect(transferPrefillFromBlockedEdit(blocked(['subject']), original, original).not_carried).toBeUndefined();
    const wrapper = mount(CourseSaveErrorAlert, { props: {
      error: { message: '未儲存', nextStep: 'course_transfer', transferPrefill: prefill }, canOpen: () => true,
    } });
    expect(wrapper.find('[data-testid="save-error-not-carried"]').text()).toContain('購買堂數、備註、教室、班型、單價');
    wrapper.unmount();
  });

  it('returns null without the course_transfer next step + hint (monthly / settled courses keep today\'s message)', () => {
    expect(transferPrefillFromBlockedEdit({ code: 'subject_change_requires_transfer', suggested_actions: ['split_contract'] }, form)).toBeNull();
    expect(transferPrefillFromBlockedEdit({ ...blocked(['subject']), next_step: undefined }, form)).toBeNull();
    expect(transferPrefillFromBlockedEdit({ code: 'billing_contract_locked' }, form)).toBeNull();
    expect(transferPrefillFromBlockedEdit(null, form)).toBeNull();
  });

  it('formats the cutover date for the button label', () => {
    expect(formatTransferStartDate('2026-10-07')).toBe('10/7');
    expect(formatTransferStartDate('')).toBe('');
  });
});

describe('CourseTransferModal prefill', () => {
  const props = { show: false, courseId: 1, subjects: [{ value: 'math', label: '數學' }], teachers: [{ id: 7, username: '老師' }] };

  it('opens with the carried-over values and a note', async () => {
    const wrapper = mount(CourseTransferModal, { props: { ...props, prefill: transferPrefillFromBlockedEdit(blocked(['subject', 'teacher', 'slots']), form) } });
    await wrapper.setProps({ show: true });
    expect(wrapper.find('#ct-start').element.value).toBe('2026-10-07');
    expect(wrapper.find('#ct-subject').element.value).toBe('math');
    expect(wrapper.find('#ct-teacher').element.value).toBe('7');
    expect(wrapper.find('#ct-weekday').element.value).toBe('5');
    expect(wrapper.find('#ct-time').element.value).toBe('15:00');
    expect(wrapper.find('[data-testid="transfer-prefill-note"]').text()).toContain('備註、教室、班型、單價與其他帳務設定不會儲存');
    wrapper.unmount();
  });

  it('submits every carried slot and warns about non-carried billing edits', async () => {
    const calls = [];
    globalThis.fetch = vi.fn(async (url, init) => { calls.push(JSON.parse(init.body)); return { ok: true, json: async () => ({ source_correction: {}, new_course: {} }) }; });
    const prefill = { start_date: '2026-10-07', not_carried: ['購買堂數'],
      slots: [{ weekday: 1, time: '15:00', duration_minutes: 60 }, { weekday: 4, time: '18:30', duration_minutes: 120 }],
      weekday: 1, time: '15:00', duration_minutes: 60 };
    const wrapper = mount(CourseTransferModal, { props: { ...props, prefill } });
    await wrapper.setProps({ show: true });
    expect(wrapper.find('[data-testid="transfer-multi-slots"]').text()).toContain('週四 18:30');
    expect(wrapper.find('[data-testid="transfer-not-carried"]').text()).toContain('購買堂數');
    await wrapper.findAll('.actions button')[1].trigger('click');
    await new Promise((r) => setTimeout(r, 0));
    expect(calls[0].slots).toHaveLength(2);
    wrapper.unmount();
  });

  it('opens blank from the ⋯ menu (no prefill)', async () => {
    const wrapper = mount(CourseTransferModal, { props });
    await wrapper.setProps({ show: true });
    expect(wrapper.find('#ct-start').element.value).toBe('');
    expect(wrapper.find('[data-testid="transfer-prefill-note"]').exists()).toBe(false);
    wrapper.unmount();
  });
});

describe('CourseSaveErrorAlert (one next step per refusal)', () => {
  const canOpen = (a) => ['course_transfer', 'contract_adjustment'].includes(a);

  it('does not recreate an action explicitly withheld by the server', () => {
    const refusal = { code: 'subject_change_requires_transfer', message: '請先處理課程狀態' };
    const nextStep = editabilityNextStepForError(refusal);
    expect(nextStep).toBe('');
    const wrapper = mount(CourseSaveErrorAlert, { props: { error: { ...refusal, nextStep }, canOpen } });
    expect(wrapper.find('[data-testid="save-error-action"]').exists()).toBe(false);
    expect(wrapper.text()).toContain(refusal.message);
    expect(editabilityNextStepForError({ ...refusal, next_step: 'course_transfer' })).toBe('course_transfer');
    wrapper.unmount();
  });

  it('shows only the 轉課 next step, dated, with what it will not carry', async () => {
    const error = { message: '已鎖定', nextStep: 'course_transfer',
      transferPrefill: { start_date: '2026-10-07', not_carried: ['購買堂數'] } };
    const wrapper = mount(CourseSaveErrorAlert, { props: { error, canOpen } });
    expect(wrapper.find('[data-testid="save-error-action"]').text()).toBe('改用轉課（10/7 起生效）');
    expect(wrapper.find('[data-testid="save-error-next-step"]').text()).toContain('轉課');
    expect(wrapper.text()).not.toContain('合約／堂次調整');
    expect(wrapper.find('[data-testid="save-error-not-carried"]').text()).toContain('購買堂數');
    expect(wrapper.find('[data-testid="save-error-transfer-scope"]').text()).toContain('備註、教室、班型、單價與其他帳務設定不會儲存');
    await wrapper.find('[data-testid="save-error-action"]').trigger('click');
    expect(wrapper.emitted('action')).toEqual([['course_transfer']]);
  });

  it('keeps the existing next step when no transfer applies', () => {
    const wrapper = mount(CourseSaveErrorAlert, { props: { error: { message: 'x', nextStep: 'contract_adjustment' }, canOpen } });
    expect(wrapper.find('[data-testid="save-error-action"]').text()).toBe('合約／堂次調整');
    expect(wrapper.find('[data-testid="save-error-not-carried"]').exists()).toBe(false);
  });
});

describe('課程設定 save error wiring', () => {
  const page = readFileSync(resolve(dirname(fileURLToPath(import.meta.url)), '../../../pages/CourseManagement.vue'), 'utf8');

  it('stores the prefill on the save error and offers the CTA in both edit surfaces', () => {
    expect(page).toContain('const originalSnapshot = editFormSnapshot.value;');
    expect(page).toContain("transferPrefill: transferPrefillFromBlockedEdit(err, form, JSON.parse(originalSnapshot || '{}'))");
    expect(page.match(/<CourseSaveErrorAlert /g)).toHaveLength(2);
    expect(page).toContain(':prefill="courseTransferPrefill"');
    expect(page).toContain("openCourseTransfer(course, editSaveError.value?.transferPrefill || null)");
    // Only the single opener flips the modal on.
    expect(page.match(/showCourseTransfer\.value = true/g)).toHaveLength(1);
  });
});
