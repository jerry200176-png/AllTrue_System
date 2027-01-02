import { describe, it, expect } from 'vitest';
import { readFileSync } from 'node:fs';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { classificationUnknown, closedReason, canMakeupClosedCourse, isPackageMember, isSessionPayment, isMonthlyPaymentType } from '../../lib/courseMoneyState.js';

const __dirname = dirname(fileURLToPath(import.meta.url));
const pagePath = resolve(__dirname, '../../pages/CourseManagement.vue');
const studentsPagePath = resolve(__dirname, '../../pages/StudentsList.vue');
const rowActionsPath = resolve(__dirname, '../../composables/course-management/useCourseRowActions.js');
const courseActionsSource = readFileSync(resolve(__dirname, '../../lib/courseActions.js'), 'utf8');
const closeCourseActionPath = resolve(__dirname, '../../lib/closeCourseNoRenew.js');
const manualSessionModalPath = resolve(__dirname, '../course-management/ManualSessionModal.vue');
const source = readFileSync(pagePath, 'utf8');
// Execute the page's actual predicate with its shared classification helpers.
// A string check for one old terminal state missed refunded/usage_settled courses.
const canCloseCourse = new Function('classificationUnknown', 'isPackageMember', 'isSessionMode', 'isMonthlyMode', 'effectiveClosedReason',
  `${source.match(/function canCloseCourse\(c\) \{[\s\S]*?\n\}/)[0]}; return canCloseCourse;`)(
  classificationUnknown, isPackageMember, isSessionPayment, isMonthlyPaymentType, closedReason,
);
const studentsSource = readFileSync(studentsPagePath, 'utf8');
const closeCourseActionSource = readFileSync(closeCourseActionPath, 'utf8');
const manualSessionModalSource = readFileSync(manualSessionModalPath, 'utf8');
const packagePreviewModalSource = readFileSync(resolve(__dirname, '../course-management/PackageConversionPreviewModal.vue'), 'utf8');
const activeActionsStart = source.indexOf('<div class="cell-actions">');
const activeActionsEnd = source.indexOf('<div v-if="!courseManagerEnabled && expandedDates.has(c.id)"', activeActionsStart) >= 0
  ? source.indexOf('<div v-if="!courseManagerEnabled && expandedDates.has(c.id)"', activeActionsStart)
  : source.indexOf('<div v-if="expandedDates.has(c.id)"', activeActionsStart);
const activeActions = source.slice(activeActionsStart, activeActionsEnd);
const legacyActionsStart = activeActions.indexOf('<template v-else>');
const legacyActions = legacyActionsStart >= 0 ? activeActions.slice(legacyActionsStart) : activeActions;

describe('CourseManagement action hierarchy', () => {
  it('every row renders one primary + the shared ⋯ menu; the course manager (production flag) adds 管理課程 beside them', () => {
    expect(activeActions).toContain('data-testid="course-manager-open"');
    expect(activeActions).toContain('管理課程');
    expect(activeActions).toContain('courseManagerEnabled');
    expect(legacyActions).toContain('course-primary-action');
    expect(legacyActions).toContain('data-testid="course-row-primary"');
    expect(legacyActions).toContain('@click="runRowAction(c, m.primary.id)"');
    expect(legacyActions).toContain('<ActionMenu');
    expect(legacyActions).toContain('@select="(id) => runRowAction(c, id)"');
    // one primary (+ 管理課程 only when the course manager is on) + ⋯: no stray row buttons (結束課程 / 排課 / 詳情 / 更多 ▾ live in ⋯ now)
    expect(legacyActions.match(/<button/g)).toHaveLength(2);
    expect(legacyActions).toMatch(/v-if="courseManagerEnabled"[\s\S]*?data-testid="course-manager-open"/);
    // the primary + ⋯ are not behind the flag: production (flag on) keeps the payment entry on the row (in-app #396)
    expect(legacyActions).not.toContain('<template v-else>');
    expect(source).toContain('rowModelFor(c, { simple: true, details: !courseManagerEnabled })');
    expect(legacyActions).not.toContain('btn-toggle');
    expect(legacyActions).not.toContain('更多 ▾');
    expect(legacyActions).not.toContain('btn-invoices');
    expect(source).toContain('navigateToStudentCourse(hc)');
    expect(source).toContain('@edit-course="editManualSessionCourse"');
    expect(manualSessionModalSource).toContain('先設定月結結束日');
    expect(courseActionsSource).toContain('轉多科方案預檢');
    expect(source).toContain('<PackageConversionPreviewModal');
    expect(packagePreviewModalSource).toContain('繼續轉成多科共用方案');
  });

  it('routes every ⋯ item to the handler the old row buttons used', () => {
    const rowActions = readFileSync(rowActionsPath, 'utf8');
    for (const h of ['editCourse', 'toggleDatesAndMakeups', 'requestCoursePause', 'closeCourseInPlace', 'openManualSessionModal',
      'openQuickAddSessionModal', 'duplicateCourseForTeacher', 'openCommercialPurchaseEntry',
      'openContractAdjustmentModal', 'openContractRevertModal', 'openPackageConversionPreview', 'openPaymentSlip', 'openTuitionLedger']) {
      expect(rowActions).toContain(`d.${h}(c)`);
    }
    expect(rowActions).toContain("'contract-adjust'");
    expect(source).toContain('useCourseRowActions({');
    expect(source).toContain('openCourseTransfer: (c) => openCourseTransfer(c), openSiblingTransfer,');
    expect(source).toContain("'sibling-transfer': () => openSiblingTransfer(c),");
    expect(source).toContain("['director', 'super_admin'].includes(props.userRole)");
    expect(source).toContain('requestDelete: (c) => { confirmDeleteTarget.value = c; }');
    expect(source).toContain('isPaymentNoticeAvailable,');
  });

  it('drawer header shares the row model and lesson rows move in one click', () => {
    expect(source).toContain(':action-model="courseManagerActionModel(courseManagerCourse)"');
    expect(source).toContain("rowModelFor(c, { fallback: 'manage', details: false })");
    expect(source).toContain('@move-lesson="onCourseManagerMoveLesson"');
    expect(source).toContain("reschedule: () => runRowAction(c, 'reschedule')");
    expect(source).toContain("transfer: () => runRowAction(c, 'transfer')");
    expect(source).toContain('<template #meta-extra><LessonPickerSelect');
  });

  it('lesson picker selection is derived from the open lesson, never stored (P1 #3828)', () => {
    expect(source).toContain('key: lessonPickerKey(lessonPicker.value, currentLesson())');
    expect(source).toContain(':lesson-picker="lessonPickerView"');
    expect(source).toContain('<LessonPickerSelect :picker="lessonPickerView"');
    expect(source).not.toMatch(/lessonPicker\.value = \{[^}]*key:/);
    expect(source).toContain('canOpenLesson');
  });

  it('does not let an earlier manual-session check overwrite the latest selection', () => {
    expect(source).toContain('let manualSessionCheckVersion = 0;');
    expect(source).toContain('const requestVersion = ++manualSessionCheckVersion;');
    expect(source).toContain('if (requestVersion !== manualSessionCheckVersion) return;');
    expect(source).toContain("import { nextManualSessionDate } from '../lib/manualSessionDate.js';");
    expect(source).toContain('session_date: prefillDate || nextManualSessionDate(course)');
    expect(source).toContain('function openManualSessionModal(course, prefill = null)');
    expect(source).toContain('let quickAddCheckVersion = 0;');
    expect(source).toContain('const requestVersion = ++quickAddCheckVersion;');
    expect(source).toContain('Disable submit during the debounce window');
    expect(source).toContain('let quickAddCheckController = null;');
    expect(source).toContain('quickAddCheckController?.abort();');
    expect(source).toContain('signal: controller.signal');
    expect(source).toContain('start_time: form.start_time, duration_minutes: durationMinutes');
    expect(source).toContain('!Number.isInteger(durationMinutes) || durationMinutes < 30 || durationMinutes > 480');
    expect(source).toContain('expected_is_ended: checked.is_ended');
    expect(source).toContain("json?.error_code === 'SESSION_TIME_CHANGED'");
    expect(source).toContain("if (error?.name === 'AbortError') return;");
    expect(source).toContain('function closeManualSessionModal()');
    expect(source).toContain('let manualSessionCheckController = null;');
  });

  it('offers explicit settlement for unpaid courses and preserves reconciliation messaging', () => {
    expect(canCloseCourse({ payment_type: 'session', payment_status: 'unpaid', status: 'inactive', closed_reason: null })).toBe(true);
    expect(courseActionsSource).toContain('結束課程（不再續課）');
    expect(studentsSource).toContain("['session', 'monthly'].includes");
    expect(studentsSource).toContain("course?.closed_reason !== 'settled_pending'");
    expect(source.match(/closeCourseInPlace,/g)).toHaveLength(1);
    expect(source).toContain('function closeCourseInPlace(course)');
    expect(studentsSource).toContain('runCloseCourseNoRenew({');
    expect(closeCourseActionSource).toContain("reason: 'settled'");
    expect(source).toContain('settled_pending');
    expect(studentsSource).toContain('settled_pending');
    expect(closeCourseActionSource).toContain('forfeit_remaining: true');
    expect(closeCourseActionSource).toContain('放棄這 ${remaining} 堂剩餘額度');
  });

  it.each(['session', 'monthly'])('allows an active unclosed %s course to close', (payment_type) => {
    expect(canCloseCourse({ payment_type, status: 'active', closed_reason: null })).toBe(true);
  });

  it('allows a plain session pause to close, while preserving inferred monthly completion', () => {
    expect(canCloseCourse({ payment_type: 'session', status: 'inactive', Stop: 1, closed_reason: null })).toBe(true);
    expect(canCloseCourse({ payment_type: 'monthly', status: 'inactive', Stop: 1, closed_reason: null })).toBe(false);
  });

  it.each(['settled_pending', 'settled', 'completed', 'contract_amended', 'waived', 'refunded', 'usage_settled', 'converted_trial', 'future_terminal'])
  ('refuses another close when the course has closure reason %s', (closed_reason) => {
    for (const payment_type of ['session', 'monthly']) {
      expect(canCloseCourse({ payment_type, status: 'inactive', closed_reason })).toBe(false);
    }
  });

  it('keeps package and unknown-classification courses out of the standalone close action', () => {
    expect(canCloseCourse({ payment_type: 'session', PackageID: 9, closed_reason: null })).toBe(false);
    expect(canCloseCourse({ _noncanonical: true, payment_type: 'session', closed_reason: null })).toBe(false);
    expect(canCloseCourse({ payment_type: 'unrecognized', closed_reason: null })).toBe(false);
  });

  it('normalizes legacy course IDs and gives monthly scheduling failures a visible result', () => {
    expect(source).toContain('id: Number(c?.id ?? c?.ID ?? 0)');
    expect(source).toContain('const courseIdForAction = (course) => Number(course?.id ?? course?.ID ?? 0);');
    expect(source).toContain("manualSessionCheck.value = { can_add: false, message: '課程資料不完整，請重新整理後再試' }");
    expect(source).toContain('/api/v1/student-classes/${courseId}/manual-sessions/check');
  });

  // #6996 (in-app #708): completed count-mode courses with unused purchased sessions allow direct history makeup;
  // refunded, waived, early-settled, locked, monthly, and 0-remaining courses stay blocked.
  it('allows direct makeup on completed count courses with remaining sessions while blocking terminal closures (#6996)', () => {
    const completedWithRoom = {
      status: 'inactive', payment_type: 'session', closed_reason: 'completed', history_reason: 'completed',
      sessions_purchased: 4, remaining_sessions: 1, settlement_locked_at: null,
    };
    expect(canMakeupClosedCourse(completedWithRoom)).toBe(true);
    // Inferred completion without persisted closed_reason='completed' stays excluded to match backend eligibility.
    expect(canMakeupClosedCourse({ ...completedWithRoom, closed_reason: null })).toBe(false);
    expect(canMakeupClosedCourse({ ...completedWithRoom, closed_reason: null, PackageID: 9, package_remaining_sessions: 2, remaining_sessions: 0 })).toBe(false);
    expect(canMakeupClosedCourse({ ...completedWithRoom, remaining_sessions: 0 })).toBe(false);
    expect(canMakeupClosedCourse({ ...completedWithRoom, payment_type: 'monthly' })).toBe(false);
    expect(canMakeupClosedCourse({ ...completedWithRoom, settlement_locked_at: '2026-12-30T00:00:00Z' })).toBe(false);
    for (const blocked of ['refunded', 'waived', 'settled', 'settled_pending', 'usage_settled', 'contract_amended', 'converted_trial']) {
      expect(canMakeupClosedCourse({ ...completedWithRoom, closed_reason: blocked, history_reason: blocked }), `must block ${blocked}`).toBe(false);
    }
    expect(canMakeupClosedCourse({ ...completedWithRoom, PackageID: 9, package_remaining_sessions: 2, remaining_sessions: 0 })).toBe(true);
    expect(canMakeupClosedCourse({ ...completedWithRoom, PackageID: 9, package_remaining_sessions: 0, remaining_sessions: 1 })).toBe(false);
    expect(source).toContain('if (canMakeupClosedCourse(c)) return true;');
    expect(source).toContain('v-if="canMakeupClosedCourse(hc)"');
  });

});
