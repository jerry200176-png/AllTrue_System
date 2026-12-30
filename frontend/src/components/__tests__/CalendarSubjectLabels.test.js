import { afterEach, expect, it, vi } from 'vitest';
import { flushPromises, mount, shallowMount } from '@vue/test-utils';
import fc from 'fast-check';
import { supabase } from '../../supabase.js';
import SmartCalendar from '../../pages/SmartCalendar.vue';
import CourseBlockContent from '../calendar/CourseBlockContent.vue';
import CalendarCoursePreview from '../calendar/CalendarCoursePreview.vue';
import CalendarSessionEditModal from '../calendar/modals/CalendarSessionEditModal.vue';
import { mapCalendarCourse } from '../../lib/calendarCourseLoad.js';
import { mergeWeekCalendarOccurrences } from '../../lib/calendarOccurrenceMerge.js';
import { getStudentCourseSubjectDisplayLabel as display } from '../../lib/studentCourseSubjectDisplay.js';
import { projectPrintRows } from '../../lib/calendarPrint.js';
import { addCalendarDays } from '../../lib/calendarLoadPerformance.js';
import { clearUiBreadcrumbs, getRecentClicks, installUiRecorder } from '../../lib/recentApiFailures.js';

const date = '2026-12-14';
const sample = (id, name, subject = 'Science') => mapCalendarCourse({
  id, student_id: 33, student_name: '合成學生', teacher_id: 45, subject, subject_name: name,
  day_of_week: 1, start_time: '15:00', end_time: '17:00', status: 'active', class_type: 'one_on_one',
});
let app;
async function openCalendar(list, options = {}) {
  vi.stubGlobal('fetch', vi.fn(async () => Response.json([])));
  vi.stubGlobal('matchMedia', () => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  app = shallowMount(SmartCalendar, { ...options, props: { userRole: 'director', userId: 1, branchId: 9 } });
  await flushPromises();
  const calendar = app.vm.$.setupState;
  calendar.courses = list;
  return calendar;
}
afterEach(() => {
  app?.unmount();
  app = null;
  localStorage.removeItem('alltrue_session');
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it.each([
  ['自然', 'Science', '自然'], [' 理化 ', 'Science', '理化'], ['地科', 'Science', '地科'],
  ['國語', 'Chinese', '國語'], ['創意寫作', 'Math', '創意寫作'], ['Math', 'Math', '數學'],
  ['   ', 'Science', '理化'], [null, 'Science', '理化'],
  ['constructor', 'Math', 'constructor'], ['toString', 'Math', 'toString'], ['__proto__', 'Math', '__proto__'],
  [null, 'constructor', 'constructor'],
])('shows the course name %s for %s without changing the key', (name, code, expected) => {
  const course = sample(10, name, code);
  const card = mount(CourseBlockContent, { props: { course } });
  const preview = shallowMount(CalendarCoursePreview, { props: { course, date } });
  expect(course.subject).toBe(code);
  expect(display(course)).toBe(expected);
  expect(card.get('.cb-detail').text()).toBe(expected);
  expect(preview.vm.$.setupState.courseDetails.split(' · ')[0]).toBe(expected);
  card.unmount();
  preview.unmount();
});

it('keeps each course name on printouts, even for the same student and teacher', () => {
  fc.assert(fc.property(fc.shuffledSubarray(['自然', '地科', '理化'], { minLength: 3 }), names => {
    const courses = names.map((name, i) => sample(i + 1, name));
    const sessions = courses.map((c, i) => ({
      id: i + 88, student_class_id: String(c.id), session_date: date, student_id: c.student_id,
      teacher_id: c.teacher_id, start_time: (i + 12) + ':00', end_time: (i + 13) + ':00', status: 'scheduled',
    }));
    const rows = projectPrintRows({ courses: courses.reverse(), sessions, range: { start: date, end: date } });
    expect(rows.map(row => row.subjectName)).toEqual(names);
    expect(courses.map(c => c.subject)).toEqual(['Science', 'Science', 'Science']);
  }), { seed: 6385, numRuns: 18 });
});

it('keeps the session name when there is no matching course to print', () => {
  const sessions = [{ id: 81, student_class_id: 10, session_date: date, subjectName: '自然', start_time: '14:00' }];
  const [row] = projectPrintRows({ courses: [sample(11, '理化')], sessions, range: { start: date, end: date } });
  expect(row.subjectName).toBe('自然');
});

it.each([
  [sample(10, null), { studentId: 33, subjectName: '自然' }, '自然'],
  [sample(10, '地科'), { studentId: 33, subjectName: '理化' }, '地科'],
  [sample(10, '地科'), { studentId: 34, subject_name: '國語' }, '國語'],
  [sample(null, '地科'), { studentId: 33, subjectName: '自然' }, '自然'],
])('prints only the available name for the same course and student', (course, detail, expected) => {
  const sessions = [{ id: 81, studentClassId: course.id, date, startTime: '14:00', ...detail }];
  const [row] = projectPrintRows({ courses: [course], sessions, range: { start: date, end: date } });
  expect(row.subjectName).toBe(expected);
});

it('keeps the configured subject on a scheduled exception without adding a second lesson', () => {
  const rows = mergeWeekCalendarOccurrences({
    courses: [sample(10, '理化'), sample(11, '自然')], weekDatesByDow: { 1: date },
    resolveAllCourseGridTimesForDate: () => [],
    exceptions: [{ id: 44, student_course_id: '11', teacher_id: 45, student_id: 33, status: 'scheduled',
      schedule_date: date, start_time: '18:00', end_time: '19:00', subject: 'Science' }],
  });
  expect(rows).toHaveLength(1);
  expect(rows[0]).toMatchObject({ original_id: 44, source: 'schedule_exception', subject: 'Science' });
  expect(display(rows[0])).toBe('自然');
});

it('uses the same label on focus, speech, detail, and read-only options without changing the picker', async () => {
  const list = [sample(10, '自然'), sample(11, '理化')];
  const s = await openCalendar(list);
  await app.setProps({ initialCourseId: 10, initialStudentId: 33 });
  await flushPromises();
  expect(s.calendarFocusMessage).toContain('自然');
  for (const course of list) {
    const expected = course.id === 10 ? '自然' : '理化';
    s.onCourseClick(course, date);
    await flushPromises();
    expect(s.getCourseAriaLabel(course, date, false)).toContain(expected);
    expect(s.sessionEditSession.subjectLabel).toBe(expected);
    expect(s.sessionEditOptions.subjectOptions.find(o => o.value === 'Science')?.label).toBe(expected);
    expect(s.modalForm.subject).toBe('Science');
    expect(s.subjectOptions.find(o => o.value === 'Science')?.label).toBe('理化');
  }
});

it.each(['leave', 'reschedule', 'substitute'])('labels the exact %s target without borrowing a name', async kind => {
  const s = await openCalendar([sample(10, '理化'), sample(11, '自然')]);
  const form = s[kind + 'Form'];
  Object.assign(form, { course_id: '11', student_id: 33, subject: 'Science' });
  const label = () => s[kind + 'Display'].subjectLabel;
  expect(label()).toBe('自然');
  expect(form.subject).toBe('Science');
  form.course_id = 10;
  expect(label()).toBe('理化');
  form.course_id = 11;
  form.student_id = 34;
  expect(label()).toBe('理化');
  form.student_id = 33;
  form.subject = 'Math';
  expect(label()).toBe('數學');
  form.subject = 'Science';
  s.courses = [];
  expect(label()).toBe('理化');
});

async function openLesson() {
  const session = { access_token: 'fixture', user: { id: 1, role: 'director' } };
  vi.spyOn(supabase.auth, 'getSession').mockResolvedValue({ data: { session }, error: null });
  localStorage.setItem('alltrue_session', JSON.stringify(session));
  vi.stubGlobal('alert', vi.fn());
  const s = await openCalendar([sample(10, '理化'), sample(11, '自然')]);
  const row = { id: 155, student_class_id: 11, session_date: date, start_time: '15:00', end_time: '17:00', status: 'scheduled' };
  fetch.mockImplementation(async url => {
    if (url.includes('class-sessions?')) return Response.json({ data: [row] });
    if (url.endsWith('/leave-successor-shift/preview')) return Response.json({ applicable: false });
    if (url.endsWith('/leave-cascade-preview')) return Response.json({
      policy: 'KEEP_FUTURE_DATES_APPEND_TAIL', leave_session_date: date, future_dates_unchanged: true,
      moves: [], vacated: [], append: null, extended_end_date: null, next_billable_session: null,
    });
    if (url.endsWith('/reschedule-session')) return Response.json({ committed: true });
    return Response.json([]);
  });
  s.sessionDatesByCourseId = { 11: [row] };
  s.onCourseClick(s.courses[1], date);
  await flushPromises();
  return s;
}

function posted(path) {
  const calls = fetch.mock.calls.filter(([url, opts]) => url === path && opts.method === 'POST');
  expect(calls).toHaveLength(1);
  return JSON.parse(calls[0][1].body);
}

function rescheduleEvents() {
  return fetch.mock.calls.filter(([url]) => url === '/api/v1/adoption/events')
    .map(([, init]) => JSON.parse(init.body)).filter(e => e.meta?.step === 'reschedule')
    .map(e => [e.branch_id, e.meta.phase]);
}

it.each(['token', 'conflict', 'ack', 'same-conflict'])('attributes only confirmed outcomes when waiting for %s', async wait => {
  const s = await openLesson();
  s.openRescheduleModal();
  let finish;
  const delayed = new Promise(resolve => { finish = resolve; });
  if (wait === 'token') supabase.auth.getSession.mockReturnValueOnce(delayed);
  else fetch.mockImplementation(url => url.endsWith('/reschedule-session') ? delayed : Promise.resolve(Response.json([])));
  const pending = s.submitReschedule();
  await flushPromises();
  if (wait !== 'same-conflict') await app.setProps({ branchId: 22 });
  finish(wait === 'token' ? { data: { session: { access_token: 'fixture' } } }
    : Response.json({ committed: wait === 'ack' }, { status: wait === 'ack' ? 200 : 409 }));
  await pending;
  expect(fetch.mock.calls.filter(([url]) => url.endsWith('/reschedule-session'))).toHaveLength(wait === 'token' ? 0 : 1);
  expect(rescheduleEvents()).toEqual(wait === 'same-conflict' ? [[9, 'started'], [9, 'error']] : [[9, 'started']]);
  expect(alert).not.toHaveBeenCalled();
});

it('shows the original name on the leave impact preview but posts the course key', async () => {
  const s = await openLesson();
  s.openLeaveModal();
  await flushPromises();
  expect(s.leavePreviewError).toBe('');
  expect(s.leaveImpactPreview.summary).toContain('自然');
  await s.submitLeave();
  expect(posted('/api/v1/schedules')).toMatchObject({ student_course_id: 11, subject: 'Science' });
});

it('shows the reviewed name after rescheduling even if the refreshed course list is empty', async () => {
  const s = await openLesson();
  s.openRescheduleModal();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-12-14T09:00:00+08:00'));
  s.rescheduleForm.new_date = '2026-12-18';
  await s.submitReschedule();
  expect(s.rescheduleError).toBe('');
  expect(posted('/api/v1/learning-records/reschedule-session')).toMatchObject({ student_class_id: 11, subject: 'Science' });
  expect(alert).toHaveBeenCalledWith(expect.stringContaining('自然'));
  expect(rescheduleEvents()).toEqual([[9, 'started'], [9, 'completed'], [9, 'returned']]);
});

it('shows the name for the substitute but submits only the teacher and reason to the right session', async () => {
  const s = await openLesson();
  s.openSubstituteV2Modal();
  expect(s.substituteV2Context.subject_label).toBe('自然');
  await s.onSubstituteV2Submit({ substitute_teacher_id: 88, reason: '合成測試' });
  expect(posted('/api/v1/class-sessions/155/substitute')).toEqual({ substitute_teacher_id: 88, reason: '合成測試' });
});

it('uses the source contract of a materialized lesson taught by a substitute, without re-enabling it', async () => {
  const base = { ...sample(11, '自然'), teacher_status: 'inactive' };
  const visible = [sample(10, '地科')];
  const s = await openCalendar(visible);
  s.allCoursesUnfiltered = [...visible, base];
  const rows = mergeWeekCalendarOccurrences({
    courses: s.courses, allCourses: s.allCoursesUnfiltered, weekDatesByDow: { 1: date },
    sessionDatesByCourseId: { 11: [{ id: 155, student_id: 33, teacher_id: 66,
      session_date: date, start_time: '15:00', end_time: '17:00', status: 'scheduled' }] },
    filterTeacherId: 66, resolveAllCourseGridTimesForDate: () => [],
  });
  expect(rows).toHaveLength(1);
  expect(rows[0].teacher_id).toBe(66);
  expect(display(rows[0])).toBe('自然');
  s.onCourseClick(rows[0], date);
  await flushPromises();
  expect(s.sessionEditSession.subjectLabel).toBe('自然');
  s.openRescheduleModal();
  expect(s.rescheduleDisplay.subjectLabel).toBe('自然');
  s.rescheduleForm.student_id = 34;
  expect(s.rescheduleDisplay.subjectLabel).toBe('理化');
  expect(s.courses.map(c => c.id)).toEqual([10]);
});

it.each([undefined, 'Science'])('renders a session-only name in the detail and follow-up with key %s', async subject => {
  const s = await openCalendar([sample(10, '地科')]);
  const stub = { id: 11, student_id: 33, student_name: '合成學生', teacher_id: 66,
    status: 'inactive', stop: 1, subject_name: '自然' };
  s.allCoursesUnfiltered = [...s.courses, stub];
  const session = { id: 155, student_id: 33, teacher_id: 66, session_date: date,
    start_time: '15:00', end_time: '17:00', status: 'scheduled' };
  const [lesson] = mergeWeekCalendarOccurrences({
    courses: s.courses, allCourses: s.allCoursesUnfiltered, weekDatesByDow: { 1: date },
    sessionDatesByCourseId: { 11: [session] }, resolveAllCourseGridTimesForDate: () => [],
    exceptions: subject ? [{ ...session, id: 44, schedule_date: date, student_course_id: 11, class_session_id: 155, subject }] : [],
  });
  expect(display(lesson)).toBe('自然');
  expect(lesson.subject).toBe(subject);
  s.onCourseClick(lesson, date);
  await flushPromises();
  const detail = mount(CalendarSessionEditModal, {
    props: { show: true, form: s.modalForm, session: s.sessionEditSession, options: s.sessionEditOptions, ratePer2h: 0 },
    global: { stubs: { SearchableSelect: true, DetailSheet: { template: '<div><slot /></div>' } } },
  });
  try {
    expect(detail.get('.session-info-card').text()).toContain('合成學生自然');
    expect(detail.get('#lesson-detail-subject').element.selectedOptions[0]?.textContent).toBe('自然');
    expect(s.modalForm.subject).toBe(subject);
    s.openRescheduleModal();
    expect(s.rescheduleDisplay.studentName).toBe('合成學生');
    expect(s.rescheduleDisplay.subjectLabel).toBe('自然');
    s.rescheduleForm.student_id = 34;
    expect(s.rescheduleDisplay.subjectLabel).not.toBe('自然');
  } finally { detail.unmount(); }
});

it('does not claim another subject when a notification misses a course or only identifies a student', async () => {
  const s = await openCalendar([sample(10, '地科')]);
  await app.setProps({ initialCourseId: 11, initialStudentId: 33 });
  expect(s.calendarFocusMessage).toContain('不在這份課表');
  expect(s.focusedCalendarCourseId).toBeNull();
  await app.setProps({ initialCourseId: 'bad' });
  expect(s.calendarFocusMessage).toContain('不在這份課表');
  await app.setProps({ initialCourseId: 10, initialStudentId: 34 });
  expect(s.calendarFocusMessage).toContain('不在這份課表');
  await app.setProps({ initialCourseId: null, initialStudentId: 33 });
  expect(s.calendarFocusMessage).toBe('已定位：合成學生');
  expect(s.focusedCalendarCourseId).toBeNull();
});

it('drops campus A focus and preserves the next navigation while campus B loads', async () => {
  const s = await openCalendar([sample(10, '地科')]);
  await app.setProps({ initialCourseId: 10, initialStudentId: 33 });
  expect(s.calendarFocusMessage).toContain('地科');
  await app.setProps({ initialCourseId: null, initialStudentId: null });
  await app.setProps({ branchId: 88, initialCourseId: 11, initialStudentId: 33 });
  await flushPromises();
  expect([s.calendarFocusMessage, s.studentSearch, s.focusedCalendarCourseId]).toEqual(['', '', null]);
  expect(app.emitted('clear-initial-context')).toHaveLength(1);
  s.courses = [sample(11, '自然')];
  await flushPromises();
  expect(s.calendarFocusMessage).toContain('自然');
  expect(s.focusedCalendarCourseId).toBe(11);
});

it('does not move the lesson to a different past day on a weekly calendar drop', async () => {
  const s = await openLesson();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date('2026-12-14T09:00:00+08:00'));
  s.draggingCourse = { course: s.courses[1], originalDate: date };
  s.onSlotDrop(6, 12, '2026-12-12', 45);
  expect(s.showRescheduleModal).toBe(true);
  await s.submitReschedule();
  expect(s.rescheduleError).toContain('意見與建議');
  expect(fetch.mock.calls.some(([url]) => url.endsWith('/reschedule-session'))).toBe(false);
  expect(s.showRescheduleModal).toBe(true);
});

it.each(['dialog', 'drag'])('retires a %s reschedule when changing campus or role', async source => {
  const s = await openLesson();
  if (source === 'dialog') s.openRescheduleModal();
  else {
    s.draggingCourse = { course: s.courses[1], originalDate: date };
    s.onSlotDrop(1, 12, date, 45);
  }
  expect(s.showRescheduleModal).toBe(true);
  expect(s.rescheduleDisplay.subjectLabel).toBe('自然');
  await app.setProps(source === 'dialog' ? { branchId: 22 } : { userRole: 'teacher' });
  await s.submitReschedule();
  expect(fetch.mock.calls.some(([url]) => url.endsWith('/reschedule-session'))).toBe(false);
  expect(s.showRescheduleModal).toBe(false);
});

it.each([false, true])('focuses a visible session with no active contract and keeps its label out of click history (week=%s)', async week => {
  const s = await openCalendar([], { attachTo: document.body, global: { renderStubDefaultSlot: true } });
  const day = s.getDisplayDateFull(1);
  s.isWeekOverview = week;
  s.selectedDayIdx = 0;
  s.teachers = [{ id: 45, username: '合成老師' }];
  s.allCoursesUnfiltered = [{ ...sample(11, '合成專屬課'), stop: 1, status: 'inactive' }];
  s.sessionDatesByCourseId = { 11: [{ id: 155, student_id: 33, teacher_id: 45, session_date: day,
    start_time: '15:00', end_time: '17:00', status: 'scheduled' }] };
  await app.setProps({ initialCourseId: 11, initialStudentId: 33, initialDate: day });
  await flushPromises();
  const block = app.get('.course-block');
  expect(block.classes()).toContain('course-block--focused');
  expect(block.attributes('aria-label')).toContain('合成專屬課');
  clearUiBreadcrumbs();
  installUiRecorder();
  await block.trigger('click');
  expect(getRecentClicks()).toEqual([]);
  expect(s.calendarFocusMessage).toContain('合成專屬課');
  expect(s.focusedCalendarCourseId).toBe(11);
});

it.each([11, '11'])('refuses a scheduled exception paired with another student on course %s', async id => {
  const s = await openCalendar([sample(11, '自然')]);
  const [row] = mergeWeekCalendarOccurrences({
    courses: s.courses, weekDatesByDow: { 1: date }, resolveAllCourseGridTimesForDate: () => [],
    exceptions: [{ id: 44, student_course_id: id, student_id: 34, teacher_id: 45, status: 'scheduled',
      schedule_date: date, start_time: '15:00', end_time: '17:00', subject: 'Science' }],
  });
  expect(display(row)).toBe('理化');
  s.onCourseClick(row, date);
  const event = { dataTransfer: {}, preventDefault: vi.fn(), stopPropagation: vi.fn() };
  s.onCourseRightClick(row, date, event);
  s.onCourseDragStart(row, date, event);
  expect([s.showModal, s.contextMenu.show, s.draggingCourse]).toEqual([false, false, null]);
  expect(s.sessionEditSession.subjectLabel).not.toBe('自然');
  expect(event.preventDefault).toHaveBeenCalledTimes(2);
});

it('checks the current session again before completing a drag', async () => {
  const lesson = sample(11, '自然');
  const s = await openCalendar([lesson]);
  s.onCourseDragStart(lesson, date, { dataTransfer: {} });
  expect(s.draggingCourse.course.id).toBe(11);
  s.sessionDatesByCourseId = { 11: [{ id: 155, student_id: 34, session_date: date, start_time: lesson.start_time }] };
  s.onSlotDrop(1, 12, date, 45);
  expect(s.showRescheduleModal).toBe(false);
  expect(s.showSubstituteModal).toBe(false);
});

it.each(['found', 'missing', 'replaced'])('waits for the notification week after a campus change (%s)', async outcome => {
  const s = await openCalendar([sample(11, '舊校')]);
  const target = addCalendarDays(s.getDisplayDateFull(1), 77);
  localStorage.setItem('alltrue_session', JSON.stringify({ access_token: 'fixture', user: { id: 1, role: 'director' } }));
  const windows = [];
  let answer;
  fetch.mockImplementation(async url => {
    const u = new URL(url, 'https://example.invalid');
    if (!u.pathname.endsWith('/student-classes')) return Response.json([]);
    const p = u.searchParams;
    windows.push([p.get('branch_id'), p.get('start'), p.get('end')]);
    if (p.get('branch_id') === '22' && p.get('start') <= target && target <= p.get('end')) {
      await new Promise(resolve => { answer = resolve; });
      return Response.json({ data: outcome === 'missing' ? [] : [sample(11, '新校自然')], last_page: 1 });
    }
    return Response.json({ data: p.get('branch_id') === '23' ? [sample(12, '另一校地科')] : [], last_page: 1 });
  });
  await app.setProps({ branchId: 22, initialCourseId: 11, initialStudentId: 33, initialDate: target });
  await vi.waitFor(() => expect(answer).toBeTypeOf('function'));
  expect(app.emitted('clear-initial-context')).toBeUndefined();
  expect(s.calendarFocusMessage).toBe('');
  if (outcome === 'replaced') await app.setProps({ branchId: 23, initialCourseId: 12 });
  answer();
  await vi.waitFor(() => expect(app.emitted('clear-initial-context')).toHaveLength(1));
  await flushPromises();
  const expected = outcome === 'found' ? 11 : outcome === 'replaced' ? 12 : null;
  expect(s.focusedCalendarCourseId).toBe(expected);
  expect(s.calendarFocusMessage).toContain(({ found: '新校自然', missing: '不在這份課表', replaced: '另一校地科' })[outcome]);
  expect(windows.filter(([id, lo, hi]) => id === '22' && lo <= target && target <= hi)).toHaveLength(1);
  expect(app.emitted('clear-initial-context')).toHaveLength(1);
});
