import { describe, it, expect, vi } from 'vitest';
import { renewalAssignment, submitRenewalBatch } from '../../lib/renewalBatch';

function flow() {
  const course = { id: 10, student_id: 8, teacher_id: 3, teacher_name: '原老師', subject: '數學' };
  const body = { start_date: '2027-01-01', sessions: 2 };
  const mode = 'purchase_batch';
  const schedule = { first_session_date: '2027-01-05', last_session_date: '2027-01-12', created_sessions: 2 };
  const preview = {
    preview_id: 'preview', state_hash: 'hash', mode, severity: 'ok', schedule: { ...schedule, day_time_slots: [{ day: 2, start_time: '14:00', duration_minutes: 75 }] }, source_course: { id: 10 },
    proposed_course: { sessions: 2, charge: 2450, teacher_id: 5 }, billing: { amount_due: 2450 },
  };
  const receipt = {
    mode, receipt_id: 'receipt', preview_id: preview.preview_id,
    new_course: { ...schedule, id: 11, teacher_id: 5, paid: 0, charge: 2450, session_count: 2 },
  };
  const ask = vi.fn(async () => true);
  const owns = vi.fn(() => true);
  const request = vi.fn(async url => ({ ok: true, json: async () => url.endsWith('preview') ? preview : receipt }));
  const submit = () => submitRenewalBatch({ course, body, replacement: { id: 5, name: '新老師' }, token: 'test', request, owns, ask });
  return { ask, owns, receipt, request, preview, submit, body, course };
}

describe('standalone count renewal', () => {
  it('never mutates the original teacher or slots', () => {
    const course = { teacher_id: 3, day_time_slots: [{ day: 4, start_time: '12:45:00', duration_minutes: 45 }] };
    const draft = renewalAssignment(course);
    draft.original_slots[0].day = 5;
    expect(course.day_time_slots[0].day).toBe(4);
    expect(draft.replacement).toBeNull();
    expect(draft.day_time_slots).toBeNull();
    expect(renewalAssignment({ ...course, scheduling_policy: 'manual_occurrence' }).original_slots).toEqual([]);
  });

  it('looks up the teaching or student campus even when a room belongs to the site next door', () => {
    const room = { branch_id: 3, student: { CampusID: 1 } };
    expect(renewalAssignment(room, 3).teaching_campus_id).toBe(1);
    expect(renewalAssignment({ ...room, teaching_campus_id: 5 }, 3).teaching_campus_id).toBe(5);
    expect(renewalAssignment({ branch_id: 3, student_campus_id: 1 }, 3).teaching_campus_id).toBe(1);
    expect(renewalAssignment({ branch_id: 3 }, 1).teaching_campus_id).toBe(1);
  });

  it('uses the server price and date, confirms once, and verifies the receipt', async () => {
    const { ask, request, submit } = flow();
    expect(await submit()).toMatchObject({ id: 11, teacher_id: 5, paid: 0 });
    expect(ask).toHaveBeenCalledWith(expect.objectContaining({ message: expect.stringMatching(/新老師.*2027-01-05.*週二 14:00~15:15.*2,450/s) }));
    expect(request.mock.calls.map(call => call[0])).toEqual(['/api/v1/student-classes/10/renewal-preview', '/api/v1/student-classes/10/renewal-confirm']);
    const { mode, ...payload } = JSON.parse(request.mock.calls[0][1].body);
    expect(payload).toEqual({ teacher_id: 5, start_date: '2027-01-01', sessions: 2 });
    expect(JSON.parse(request.mock.calls[1][1].body)).toEqual({ mode, preview_id: 'preview', state_hash: 'hash', payload });
  });

  it('checks purchased and scheduled lessons separately even past the two-year horizon', async () => {
    const { body, ask, course, request, preview, receipt, submit, owns } = flow();
    body.sessions = preview.proposed_course.sessions = receipt.new_course.session_count = 120;
    preview.schedule.created_sessions = receipt.new_course.created_sessions = 105;
    expect(await submit()).toMatchObject({ session_count: 120, created_sessions: 105 });
    expect(ask.mock.calls[0][0].message).toMatch(/120 堂.*已排 105 堂.*待排 15 堂/s);
    expect(await submitRenewalBatch({ body, ask, course, request, owns })).toMatchObject({ session_count: 120, created_sessions: 105 });
    expect(ask).toHaveBeenCalledOnce();
  });

  it.each(['dismiss', 'preview', 'confirm'])('never writes after losing ownership at %s', async phase => {
    const { ask, owns, request, submit } = flow();
    if (phase === 'dismiss') ask.mockResolvedValueOnce(false);
    if (phase === 'preview') owns.mockReturnValueOnce(true).mockReturnValue(false);
    if (phase === 'confirm') ask.mockImplementationOnce(async () => { owns.mockReturnValue(false); return true; });
    expect(await submit()).toBeUndefined();
    expect(request).toHaveBeenCalledOnce();
    if (phase === 'preview') expect(ask).not.toHaveBeenCalled();
  });

  it.each(['teacher', 'course', 'hash', 'charge', 'slots', 'count', 'status'])('refuses an unverified %s in the preview', async field => {
    const { ask, request, preview, submit } = flow();
    if (field === 'teacher') preview.proposed_course.teacher_id = 3;
    if (field === 'course') preview.source_course.id = 99;
    if (field === 'hash') preview.state_hash = '';
    if (field === 'charge') preview.billing.amount_due = 0;
    if (field === 'count') preview.proposed_course.sessions = 1;
    if (field === 'slots') preview.schedule.day_time_slots = [];
    if (field === 'status') preview.severity = 'blocked';
    await expect(submit()).rejects.toThrow('無法核對新批次');
    expect(ask).not.toHaveBeenCalled();
    expect(request).toHaveBeenCalledOnce();
  });

  it.each(['teacher', 'same', 'preview', 'paid', 'charge', 'date', 'count', 'purchased', 'missing'])('does not report a bad %s receipt as success or retry a write', async field => {
    const { request, receipt, submit } = flow();
    if (field === 'teacher') receipt.new_course.teacher_id = 3;
    if (field === 'same') receipt.new_course.id = 10;
    if (field === 'preview') receipt.preview_id = 'old';
    if (field === 'paid') receipt.new_course.paid = 1;
    if (field === 'charge') receipt.new_course.charge = 0;
    if (field === 'date') receipt.new_course.first_session_date = '2027-01-01';
    if (field === 'count') receipt.new_course.created_sessions = 1;
    if (field === 'purchased') receipt.new_course.session_count = 1;
    if (field === 'missing') receipt.new_course = null;
    await expect(submit()).rejects.toThrow('未能核對新批次');
    expect(request).toHaveBeenCalledTimes(2);
  });
});
