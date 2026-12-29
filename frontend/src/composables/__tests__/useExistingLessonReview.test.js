import { describe, it, expect, vi, afterEach } from 'vitest';
import { defineComponent, ref } from 'vue';
import { mount } from '@vue/test-utils';
import { useExistingLessonReview } from '../useExistingLessonReview';
import { confirmState, settleConfirm } from '../useConfirmDialog';
import { invalidateRequestScope } from '@/lib/requestScope';

const reply = { code: 'lesson_subject_conflict', message: '同時段已排課', existing_lesson: { course_id: 42, session_id: 89 } };
let wrapper;
function setup() {
  const scope = ref(1);
  const navigate = vi.fn();
  const close = vi.fn();
  let review;
  wrapper = mount(defineComponent({
    setup() {
      review = useExistingLessonReview(() => scope.value, navigate)(7, 31);
      return () => null;
    },
  }));
  return { scope, review, navigate, close };
}
afterEach(() => { wrapper?.unmount(); wrapper = null; settleConfirm(false); });

describe('existing lesson after a refused substitution (#6783)', () => {
  it.each([89, null])('opens only the original student and the returned course, focus %s', async id => {
    const { review, navigate, close } = setup();
    const pending = review(422, { ...reply, existing_lesson: { course_id: 42, session_id: id, student_id: 8 } }, close);
    expect(confirmState.value.confirmLabel).toBe(id ? '查看已排的課' : '查看這門課的堂次');
    expect(close).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
    settleConfirm(true);
    expect(await pending).toBe(true);
    expect(navigate.mock.calls).toEqual([[{ target: 'course-mgmt', studentId: 7, courseId: 42, sessionId: id, teacherId: null, intent: 'lessons' }]]);
    expect(close).toHaveBeenCalledTimes(1);
  });

  it.each(['stay', 'scope before', 'scope during', 'unmounted', 'owner', 'replaced'])('keeps a stale link inert after %s', async action => {
    const { review, navigate, close, scope } = setup();
    if (action === 'scope before') { scope.value = 2; scope.value = 1; }
    const pending = review(422, reply, close);
    if (action === 'scope during') { scope.value = 2; scope.value = 1; }
    if (action === 'owner') invalidateRequestScope();
    if (action === 'unmounted') { wrapper.unmount(); wrapper = null; }
    if (action === 'replaced') {
      const newer = review(422, reply, close);
      settleConfirm(false);
      await newer;
    } else {
      if (!['owner', 'stay'].includes(action)) expect(confirmState.value).toBe(null);
      settleConfirm(action !== 'stay');
    }
    expect(await pending).toBe(true);
    expect(close).not.toHaveBeenCalled();
    expect(navigate).not.toHaveBeenCalled();
  });

  it('keeps ordinary errors, invalid identities, authorization and missing receipts on the normal path', async () => {
    const { review, close } = setup();
    for (const status of [200, 403, 409, 500]) expect(await review(status, reply, close)).toBe(false);
    for (const existing_lesson of [null, {}, { course_id: '42', session_id: 89 }, { course_id: 0, session_id: 89 },
      { course_id: 42 }, { course_id: 42, session_id: 31 }, { course_id: 42, session_id: -3 }]) {
      expect(await review(422, { ...reply, existing_lesson }, close)).toBe(false);
    }
    expect(await review(422, { ...reply, code: 'not_found' }, close)).toBe(false);
    expect(confirmState.value).toBe(null);
  });
});
