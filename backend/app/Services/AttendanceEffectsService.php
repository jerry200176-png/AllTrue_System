<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Services\Scheduling\StudentScheduleLock;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\LearningRecordBackfillService;
use App\Support\AttendanceStatus;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Shared logic for updating ClassSession.Status after an attendance event.
 *
 * Extracted from AttendanceController private methods so that both manual
 * attendance (AttendanceController) and RFID swipe (SwipeRfidController) go
 * through the same status-resolution rules.
 */
class AttendanceEffectsService
{
    private const LATE_GRACE_MINUTES = 15;

    /**
     * Resolve the ClassSession status string from a StudentSingIn status code.
     *
     * Used by manual attendance path.
     */
    public static function sessionStatusFromAttendanceStatus(string $attendanceStatus): string
    {
        // 相容別名：excused 早期併入 leave。
        if ($attendanceStatus === 'excused') {
            return 'leave';
        }
        // #765：其餘一律由 AttendanceStatus registry 決定（單一真相）。
        if (AttendanceStatus::exists($attendanceStatus)) {
            return AttendanceStatus::sessionStatus($attendanceStatus);
        }
        return 'attended';
    }

    /**
     * Resolve whether a swipe at $swipeAt on $session counts as on-time or late.
     *
     * Returns 'present' or 'late' (StudentSingIn.Status vocabulary).
     */
    public static function resolveSwipeStatus(ClassSession $session, Carbon $swipeAt): string
    {
        $startTime = Carbon::parse($session->SessionDate . ' ' . $session->StartTime);

        return $swipeAt->greaterThan($startTime->copy()->addMinutes(self::LATE_GRACE_MINUTES))
            ? 'late'
            : 'present';
    }

    /**
     * Update ClassSession.Status after an attendance event (swipe or manual).
     *
     * Guard: only updates when current status is 'scheduled'.
     * Rationale: never overwrite a human decision (attended/absent/leave/late).
     *
     * @param  ClassSession  $session
     * @param  string        $attendanceStatus  StudentSingIn.Status vocabulary ('present'|'late'|'absent'|…)
     */
    public static function applySessionStatus(ClassSession $session, string $attendanceStatus): void
    {
        // A leave/cancelled occurrence is not an attendance candidate.  This
        // guard must run before any caller creates a StudentSignIn so manual
        // attendance, RFID and presence-window paths cannot create a live
        // attendance row that hides/poisons the evaluation projection.
        self::assertCanRecordAttendance($session, $attendanceStatus);

        if ($session->Status !== 'scheduled') {
            return;
        }

        $newStatus = self::sessionStatusFromAttendanceStatus($attendanceStatus);
        $oldStatus = $session->Status;

        $session->Status = $newStatus;
        $session->save();

        LearningRecordResurrectionPolicy::restoreEligibleForSession($session);
        if (AttendanceStatus::requiresLog($attendanceStatus)) {
            app(LearningRecordBackfillService::class)->ensureRequiredForAttendanceSession($session);
        }

        Log::info('[attendance_effects] classsession_status_updated', [
            'class_session_id' => $session->id,
            'old_status'       => $oldStatus,
            'new_status'       => $newStatus,
            'attendance_status' => $attendanceStatus,
        ]);
    }

    /**
     * Fail closed when an attendance event tries to revive a non-attendance
     * occurrence. Leave recovery belongs to the dedicated leave-cascade undo
     * flow; it must never be achieved by writing a new attendance row.
     *
     * @throws \InvalidArgumentException
     */
    public static function assertCanRecordAttendance(ClassSession $session, string $attendanceStatus): void
    {
        $currentStatus = strtolower(trim((string) ($session->Status ?? '')));
        if (SessionStatus::isLeaveLike($currentStatus) || $currentStatus === SessionStatus::CANCELLED) {
            throw new \InvalidArgumentException(
                '此堂目前是請假或已取消，請先用「取消請假／復原堂次」恢復為未上，再登記出席。'
            );
        }
    }

    /** A status edit cannot follow its old self-study record into a lesson another request just posted. */
    public static function lockForStatusUpdate(StudentSignIn $observed, string $newStatus): StudentSignIn
    {
        $signin = StudentSignIn::whereNull('VoidedAt')->lockForUpdate()->find($observed->id);
        if (!$signin) abort(response()->json(['message' => '記錄不存在或已刪除'], 404));
        $fields = ['StudentID', 'CampusID', 'StudentClassID', 'ClassSessionID', 'Memo', 'Status', 'SessionDeducted'];
        if ($signin->only($fields) !== $observed->only($fields)) {
            abort(response()->json(['message' => '出缺勤記錄已變更，請重新整理後再操作。'], 409));
        }

        // A stale page can also submit after the conversion has committed. Corrections then belong to the lesson.
        if ($signin->SessionDeducted && $newStatus !== $signin->Status && $newStatus !== 'leave'
            && SessionDeductionLedger::where('student_class_id', $signin->StudentClassID)
                ->where('class_session_id', $signin->ClassSessionID)->where('source', 'convert_self_study')
                ->where('event_type', 'deduct')->exists()) {
            abort(response()->json(['message' => '這筆自修已轉為到班，請重新整理後從堂次更正出缺勤。'], 409));
        }

        return $signin;
    }

    /**
     * @param list<int> $campusIds
     * @return array{StudentSignIn, StudentClass, ClassSession|null, string, string}
     */
    public static function lockStudyConversion(StudentSignIn $signin, StudentClass $course, ?string $role, array $campusIds): array
    {
        $owner = (int) $course->StudentID;
        // A conversion may materialize a lesson. Enter the calendar's student mutex first.
        StudentScheduleLock::acquire($owner);
        $campus = Student::whereKey($owner)->sharedLock()->value('CampusID');
        if (!$campus || ($role !== 'super_admin' && !in_array((int) $campus, $campusIds, true))) {
            abort(response()->json(['message' => 'Forbidden'], 403));
        }
        $signin = StudentSignIn::whereKey($signin->id)->where('StudentID', $owner)->whereNull('VoidedAt')
            ->where('Memo', 'self_study')->lockForUpdate()->first();
        if (!$signin || ($signin->CampusID !== null && (int) $signin->CampusID !== (int) $campus)) {
            abort(response()->json(['message' => '此記錄不存在或非自修記錄'], 422));
        }

        if (!in_array($signin->Status, ['present', 'late'], true) || $signin->SessionDeducted
            || (int) $signin->StudentClassID > 0 || (int) $signin->ClassSessionID > 0) {
            abort(response()->json(['message' => '只能轉換到班或遲到、尚未綁定課程及扣堂的自修記錄。'], 422));
        }

        $at = Carbon::parse($signin->SignInDT);
        $planned = ClassSession::where('StudentClassID', $course->getKey())
            ->whereDate('SessionDate', $at->toDateString())->where('Status', 'scheduled')
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        if ($planned->count() > 1) {
            abort(response()->json(['message' => '當天有多堂課，請到點名頁選擇實際上課的時段。'], 409));
        }
        $locked = StudentClass::whereKey($course->getKey())->where('StudentID', $owner)->lockForUpdate()->first();
        if (!$locked || (int) $locked->RemainingSessions <= 0) {
            abort(response()->json(['message' => '此課程剩餘堂數不足或歸屬已變更'], 422));
        }

        return [$signin, $locked, $planned->first(), $at->toDateString(), $at->format('H:i:s')];
    }
}
