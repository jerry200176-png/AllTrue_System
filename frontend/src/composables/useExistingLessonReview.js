import { captureRequestScope } from '@/lib/requestScope';
import { buildCourseMgmtOpsNav } from '@/lib/authoritativeMutationRoutes';
import { normalizeNavigationId } from '@/lib/workflowNavigationContext';
import { useScopedConfirm } from '@/composables/useConfirmDialog';

// #6783. Capture the original student before submitting. The only follow-up is a read of
// that student's lesson list. Never retry the substitution or choose between duplicates.
export function useExistingLessonReview(scope, navigate) {
  const begin = useScopedConfirm(scope);
  return function start(studentId, sourceId) {
    const student = normalizeNavigationId(studentId);
    const source = normalizeNavigationId(sourceId);
    const current = captureRequestScope();
    const visit = begin();
    return async (status, reply, close) => {
      const target = reply?.existing_lesson;
      if (status !== 422 || reply?.code !== 'lesson_subject_conflict' || !target || !student || !source) return false;
      if (!current() || !visit.owns()) return true;
      const { course_id: courseId, session_id: sessionId } = target;
      if (!Number.isSafeInteger(courseId) || courseId <= 0 || (sessionId !== null
        && (!Number.isSafeInteger(sessionId) || sessionId <= 0 || sessionId === source))) return false;

      const show = await visit.ask({
        title: '同時段已排課', message: reply.message || '這次沒有換老師。請先核對原課。',
        confirmLabel: sessionId ? '查看已排的課' : '查看這門課的堂次', cancelLabel: '留在這裡',
      });
      if (show && current() && visit.owns()) {
        close();
        navigate({ ...buildCourseMgmtOpsNav({ id: courseId, student_id: student }, { intent: 'lessons' }), sessionId });
      }
      return true;
    };
  };
}
