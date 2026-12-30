// Exercise the actual page handlers with deferred auth, without production APIs.
import { readFileSync } from 'node:fs';
import vm from 'node:vm';
import { renewalAssignment, renewalTimeError, submitRenewalBatch } from '../../lib/renewalBatch';
import { renewalSessionPrice } from '../../lib/coursePricing';
import { getStudentCourseSubjectDisplayLabel } from '../../lib/studentCourseSubjectDisplay.js';
import { describe, expect, it, vi } from 'vitest';

const source = readFileSync(`${process.cwd()}/src/pages/StudentsList.vue`, 'utf8');
// Isolate only the single-course handler. The selection queue registers Vue watchers at setup.
const open = source.slice(source.indexOf('const openAddSessionsForCourse ='), source.indexOf('const renewals = useRenewalSelection('));
const submit = source.slice(source.indexOf('const submitAddSessions ='), source.indexOf('const submitRenewMonthly ='));
function setup() {
  let resolveAuth;
  const auth = new Promise(resolve => { resolveAuth = resolve; });
  const context = {
    renewals: { scope: null, uncertain: false, loading: false, problem: '' }, pageLifetime: { active: true },
    newBatch: { value: {} }, studentsPageActive: { value: true }, showSessionsModal: { value: true },
    renewalAssignment, renewalTimeError, submitRenewalBatch, beginRenewalReview: () => ({ owns: () => true, ask: vi.fn() }),
    addSessionsSubmitting: { value: false }, selectedCourse: { value: { id: 7, class_type: 'tutoring' } },
    selectedStudent: { value: { id: 8 } }, props: { branchId: 16 },
    addSessionCount: { value: 4 }, addSessionStartDate: { value: '2026-10-01' }, tutoringEndDate: { value: '' },
    addSessionsError: { value: '' }, addSessionPrice: { value: null }, renewalSessionPrice,
    isTutoringCourse: c => c?.class_type === 'tutoring', isTrialCourse: c => c?.class_type === 'trial', isPackageMember: c => Boolean(c?.PackageID),
    getStudentCourseSubjectDisplayLabel,
    supabase: { auth: { getSession: () => auth } },
    fetch: vi.fn(async () => ({ ok: false, json: async () => ({ message: 'conflict' }) })),
    alert: vi.fn(), goToTrialConversion: vi.fn(),
  };
  // authedFetch/getAccessToken are real-module shapes over the same deferred auth + fetch mocks.
  context.getAccessToken = async () => (await auth).data.session.access_token;
  context.authedFetch = (url, init, token) => context.fetch(url, { ...init, headers: { ...init?.headers, Authorization: `Bearer ${token}` } });
  vm.createContext(context);
  vm.runInContext(`${open}\n${submit}\nglobalThis.handlers = { openAddSessionsForCourse, submitAddSessions };`, context);
  return { context, resolveAuth: () => resolveAuth({ data: { session: { access_token: 'fixture-only' } } }) };
}

describe('tutoring continuation async identity', () => {
  it.each([
    ['2026-10-26', 4, '2026-10-01 ～ 2026-10-26；已排 4 堂。'],
    [null, 0, '2026-10-01 起；尚未排課，請至行事曆逐堂安排。'],
  ])('uses human-readable completion for end=%s', async (endDate, sessions, expected) => {
    const { context: c, resolveAuth } = setup();
    c.showSessionsModal = { value: true };
    c.loadAllStudentCourses = vi.fn(async () => {});
    c.loadStudentCourses = vi.fn(async () => {});
    c.fetch.mockResolvedValue({ ok: true, json: async () => ({
      message: '已建立下一期輔導課，費用為零元。',
      source_course_id: 7,
      new_course: { id: 99, start_date: '2026-10-01', end_date: endDate, created_sessions: sessions },
    }) });
    const pending = c.handlers.submitAddSessions();
    resolveAuth();
    await pending;
    expect(c.alert).toHaveBeenCalledTimes(1);
    expect(c.alert.mock.calls[0][0]).toContain(expected);
    expect(c.alert.mock.calls[0][0]).not.toMatch(/#7|#99|null|undefined/);
    expect(c.showSessionsModal.value).toBe(false);
  });

  it.each([
    ['session', {}],
    ['package-member', { PackageID: 5 }],
    ['monthly', { payment_type: 'monthly' }],
  ])('sends %s trial to Course Management conversion instead of a purchase modal', (_, extra) => {
    const { context: c } = setup();
    c.showSessionsModal = { value: false };
    const course = { id: 31, class_type: 'trial', ...extra };
    c.handlers.openAddSessionsForCourse(course);
    expect(c.goToTrialConversion).toHaveBeenCalledWith(course);
    expect(c.showSessionsModal.value).toBe(false);
    expect(c.fetch).not.toHaveBeenCalled();
  });

  it('deep-links trial conversion to the Course Management convert-trial modal', async () => {
    const { buildCourseMgmtOpsNav } = await import('../../lib/authoritativeMutationRoutes.js');
    expect(buildCourseMgmtOpsNav({ id: 31, student_id: 8 }, { intent: 'convert-trial' })).toMatchObject({ target: 'course-mgmt', courseId: 31, intent: 'convert-trial' });
    const cm = readFileSync(`${process.cwd()}/src/pages/CourseManagement.vue`, 'utf8');
    expect(cm).toMatch(/initialCourseIntent === 'convert-trial'[\s\S]*pendingConvertTrialId\.value = Number/);
    expect(cm).toMatch(/\(pendingConvertTrialId\.value \|\| pendingManualSessionId\.value \|\| pendingLessonsCourseId\.value\) && convertTrialStudentId\.value\) params\.set\('student_id'/);
    expect(cm).toMatch(/class_type === 'trial' && !isSessionMode\(course\)\) \{\s+alert\(/);
    expect(cm).toMatch(/watch\(coursesLoading[\s\S]*openPurchaseModal\(trial\)/);
    expect(submit).not.toContain('convert-trial');
  });

  it('freezes payload before auth and prevents opening paid B while A submits', async () => {
    const { context: c, resolveAuth } = setup();
    const pending = c.handlers.submitAddSessions();
    expect(c.addSessionsSubmitting.value).toBe(true);
    c.handlers.openAddSessionsForCourse({ id: 99, class_type: 'one_on_one' });
    expect(c.selectedCourse.value.id).toBe(7);
    c.addSessionCount.value = 30;
    c.addSessionStartDate.value = '2026-11-01';
    resolveAuth();
    await pending;
    expect(c.fetch).toHaveBeenCalledTimes(1);
    const [url, options] = c.fetch.mock.calls[0];
    expect(url).toBe('/api/v1/student-classes/7/continue-tutoring');
    expect(JSON.parse(options.body)).toEqual({ sessions: 4, start_date: '2026-10-01' });
    expect(c.addSessionsSubmitting.value).toBe(false);
  });

  it.each(['course', 'campus'])('does not submit after a %s context change during auth', async kind => {
    const { context: c, resolveAuth } = setup();
    const pending = c.handlers.submitAddSessions();
    if (kind === 'course') c.selectedCourse.value = { id: 99, class_type: 'one_on_one' };
    else c.props.branchId = 9;
    resolveAuth();
    await pending;
    expect(c.fetch).not.toHaveBeenCalled();
    expect(c.addSessionsSubmitting.value).toBe(false);
  });

  it('discards the old paid-course request when the student page unmounts during auth', async () => {
    const { context: c, resolveAuth } = setup();
    c.selectedCourse.value = { id: 7, class_type: 'one_on_one', subject: 'Science' };
    const pending = c.handlers.submitAddSessions();
    expect(c.addSessionsSubmitting.value).toBe(true);
    c.pageLifetime.active = false;
    resolveAuth();
    await pending;
    expect(c.fetch).not.toHaveBeenCalled();
    expect(c.addSessionsSubmitting.value).toBe(false);
    expect(c.addSessionsError.value).toBe('');
  });

  it('keeps duplicate paid-course renewal guidance visible in the modal without exposing an internal course id', async () => {
    await checkDuplicateGuidance('自然科學', '自然科學');
  });

  it.each([
    ['自然', '自然'],
    [undefined, '理化'],
  ])('keeps the displayed subject %s in duplicate guidance', checkDuplicateGuidance);

  async function checkDuplicateGuidance(name, expected) {
    const { context: c, resolveAuth } = setup();
    c.selectedCourse.value = { id: 7, class_type: 'one_on_one', subject: 'Science', subject_name: name };
    c.fetch.mockResolvedValue({ ok: false, json: async () => ({
      message: '偵測到相同學生、科目、開課日與堂數的既有批次，請先確認是否已續報過。',
      duplicate_course: { id: 99 },
    }) });

    const pending = c.handlers.submitAddSessions();
    resolveAuth();
    await pending;

    expect(c.fetch).toHaveBeenCalledWith('/api/v1/student-classes/7/purchase-batch', expect.objectContaining({
      body: JSON.stringify({ sessions: 4, start_date: '2026-10-01', mode: 'new_purchase' }),
    }));
    expect(c.addSessionsError.value).toContain(`已有相同「${expected}」續課批次`);
    expect(c.addSessionsError.value).not.toContain('#99');
    expect(c.alert).not.toHaveBeenCalled();
    expect(c.addSessionsSubmitting.value).toBe(false);
  }
});
