<?php

namespace App\Services;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Support\DeadlockRetry;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * RFID 學生刷卡：一個 transaction 內完成簽到／簽退（含 debounce、重複簽到防呆）與到班扣堂。
 * 扣堂規則在 SessionDeductionService，這裡只決定「何時呼叫」。Controller 只負責驗證分校與組 JSON。
 */
class RecordStudentSwipe
{
    private const DEBOUNCE_SECONDS = 60;

    /**
     * $respond builds the caller's response from the result and runs INSIDE the transaction, so a
     * failure while building it still rolls the swipe back (same as before this was extracted).
     *
     * @param  callable(array{status:int, action:string, record:StudentSignIn, class:?array{id:mixed, teacher_id:mixed}}): mixed  $respond
     */
    public function handle(Student $student, Campus $campus, Carbon $swipeAt, callable $respond): mixed
    {
        $campusId = $campus->id;

        return DB::transaction(function () use ($student, $campusId, $swipeAt, $respond) {
            return $respond($this->record($student, $campusId, $swipeAt));
        }, DeadlockRetry::ATTEMPTS); // record() re-reads everything it writes, so a deadlocked swipe re-runs whole (#4470)
    }

    /** #5776 Phase 3: a partner-campus student may swipe here only for an open sign-in or an in-window lesson at $campusId. */
    public function hasEligibleTeachingCampusSwipe(Student $student, int $campusId, Carbon $swipeAt): bool
    {
        $hasOpen = StudentSignIn::where('StudentID', $student->id)
            ->where('CampusID', $campusId)
            ->whereDate('SignInDT', $swipeAt->toDateString())
            ->whereNull('SignOutDT')
            ->whereNull('VoidedAt')
            ->exists();
        if ($hasOpen) {
            return true;
        }

        [, , $classSessionId] = $this->findMatchingClass($student, $swipeAt, $campusId);

        return $classSessionId !== null;
    }

    /**
     * @return array{status:int, action:string, record:StudentSignIn, class:?array{id:mixed, teacher_id:mixed}}
     */
    private function record(Student $student, int $campusId, Carbon $swipeAt): array
    {
        $today = $swipeAt->toDateString();
        $isPartnerSwipe = (int) $student->CampusID !== $campusId;

        $openRecord = StudentSignIn::where('StudentID', $student->id)
            ->where('CampusID', $campusId)
            ->whereDate('SignInDT', $today)
            ->whereNull('SignOutDT')
            ->whereNull('VoidedAt')
            ->orderBy('id', 'desc')
            ->first();

        if ($openRecord) {
            // TD-006: debounce — RF bounce 在 60 秒內的重複訊號直接忽略，不自動簽退
            $ageSeconds = (int) Carbon::parse($openRecord->SignInDT)->diffInSeconds($swipeAt, true);
            if ($ageSeconds <= self::DEBOUNCE_SECONDS) {
                return ['status' => 200, 'action' => 'duplicate_ignored', 'record' => $openRecord, 'class' => null];
            }

            $openRecord->SignOutDT = $swipeAt;
            $openRecord->MDT = $swipeAt;
            $openRecord->save();

            StudentPresenceBackfillService::backfill(
                $student,
                Carbon::parse($openRecord->SignInDT),
                $swipeAt,
                $campusId
            );

            return ['status' => 200, 'action' => 'sign_out', 'record' => $openRecord, 'class' => null];
        }

        [$studentClass, $hours, $classSessionId] = $this->findMatchingClass($student, $swipeAt, $campusId);
        $classSession = null;
        if ($studentClass && $classSessionId !== null) {
            // #4192: match selection is only a snapshot. Serialize with cancellation
            // and deduction writers, then use a current (locking) session read.
            $studentClass = StudentClass::query()->where('ID', $studentClass->ID)->lockForUpdate()->first();
            if (!$studentClass) {
                throw new \InvalidArgumentException('找不到原本的課程，請重新確認堂次。');
            }
            if (TeachingCampus::effectiveCampusId($studentClass, (int) $student->CampusID) !== $campusId) {
                if ($isPartnerSwipe) {
                    throw new \InvalidArgumentException('課程上課分校已變更，本次不予扣堂。');
                }
                $studentClass = null;
                $classSessionId = null;
                $hours = null;
            }
        }
        // Founder 2026-12-03: a used-up shared lesson plan takes no new lesson. The arrival is still recorded (as
        // self-study, like a swipe with no lesson); the director renews, then converts it. Course lock, then package.
        if ($studentClass && $classSessionId !== null
            && ($refusal = app(\App\Services\SharedPackagePlanningService::class)->lessonRefusal($studentClass, (int) $classSessionId))) {
            if ($isPartnerSwipe) {
                throw new \InvalidArgumentException($refusal);
            }
            $studentClass = null;
            $classSessionId = null;
            $hours = null;
        }
        if ($studentClass && $classSessionId !== null) {
            $classSession = ClassSession::query()->where('StudentClassID', $studentClass->ID)
                ->where('id', $classSessionId)->lockForUpdate()->first();
            if (!$classSession) {
                throw new \InvalidArgumentException('找不到原本的堂次，請重新確認課程。');
            }
            $classSession->setRelation('studentClass', $studentClass);
            AttendanceEffectsService::assertCanRecordAttendance($classSession, 'present');
            $hours = $studentClass->TotalHours ? (int) $studentClass->TotalHours : null;
        }
        if ($isPartnerSwipe && $classSessionId === null) {
            throw new \InvalidArgumentException('今日在本分校沒有可簽到的跨校課程。');
        }

        // TD-007: duplicate sign-in guard — 若同一個 ClassSession 當天已有未作廢的記錄則不重複建立
        // Locking (current) read under the course lock above: a plain read would use the
        // transaction snapshot and miss a sign-in another swipe committed meanwhile.
        if ($classSessionId !== null) {
            $existingSignIn = StudentSignIn::where('StudentID', $student->id)
                ->where('ClassSessionID', $classSessionId)
                ->whereNull('VoidedAt')
                ->lockForUpdate()
                ->first();

            if ($existingSignIn) {
                return ['status' => 200, 'action' => 'duplicate_ignored', 'record' => $existingSignIn, 'class' => null];
            }
        }

        // #6665: the student already has a held lesson at this time, so marking this one would be refused. Same as a used-up
        // plan above: the arrival is kept as self-study, never lost.
        if ($classSession && strtolower((string) $classSession->Status) === \App\Support\SessionStatus::SCHEDULED
            && ($held = app(HeldClassSessionOverlap::class)->conflict($classSession))) {
            if ($isPartnerSwipe) {
                throw new \InvalidArgumentException($held->getMessage());
            }
            $studentClass = $classSession = $classSessionId = $hours = null;
        }

        // FR-005: TeacherID fallback — if StudentClass.TeacherID is null but we have
        // a ClassSession, try to get TeacherID from the ClassSession's StudentClass.
        $resolvedTeacherId = $studentClass?->TeacherID;
        if ($resolvedTeacherId === null && $classSessionId !== null) {
            $fallbackSc = $classSession?->studentClass;
            $resolvedTeacherId = $fallbackSc?->TeacherID ?? null;
            if ($resolvedTeacherId === null) {
                Log::warning('[swipe] TeacherID resolved to null', [
                    'student_id'       => $student->id,
                    'class_session_id' => $classSessionId,
                    'student_class_id' => $studentClass?->ID,
                ]);
            }
        }

        // #5776 Phase 3: student is confirmed physically present at $campusId; close any open sign-in
        // left at another campus earlier today at $swipeAt (without backfilling unverified presence) so
        // CloseOrphanStudentSignIns cannot extend that prior campus past the campus switch.
        $otherCampusOpens = StudentSignIn::where('StudentID', $student->id)
            ->where('CampusID', '!=', $campusId)
            ->whereDate('SignInDT', $today)
            ->whereNull('SignOutDT')
            ->whereNull('VoidedAt')
            ->lockForUpdate()
            ->get();
        foreach ($otherCampusOpens as $priorOpen) {
            $priorSignInDT = Carbon::parse($priorOpen->SignInDT);
            $priorOpen->SignOutDT = $swipeAt->gt($priorSignInDT) ? $swipeAt : $priorSignInDT;
            $priorOpen->MDT = $swipeAt;
            $priorOpen->save();
        }

        $signIn = StudentSignIn::create([
            'StudentClassID'   => $studentClass?->ID,
            'StudentID'        => $student->id,
            'TeacherID'        => $resolvedTeacherId,
            'RecordedByUserID' => null,
            'GradeID'          => $studentClass?->GradeID,
            'SubjectID'        => $studentClass?->SubjectID,
            'Get1byID'         => $studentClass?->by1,
            'Hours'            => $hours,
            'Memo'             => $studentClass ? 'swipe-rfid' : 'self_study',
            'SignInDT'         => $swipeAt,
            'SignOutDT'        => null,
            'MDT'              => $swipeAt,
            'ClassSessionID'   => $classSessionId,
            'Status'           => 'present',
            'CampusID'         => $campusId,
            'PersonType'       => 'student',
            'SessionDeducted'  => false,
        ]);

        // FR-001/FR-002: Sync ClassSession.Status after successful swipe.
        // Only updates when Status = 'scheduled' (guard prevents overwriting human decisions).
        if ($classSession) {
            $swipeStatus = AttendanceEffectsService::resolveSwipeStatus($classSession, $swipeAt);
            AttendanceEffectsService::applySessionStatus($classSession, $swipeStatus);
        }

        // Deduct session on sign-in (點名成功才扣堂)
        if ($studentClass && !$signIn->SessionDeducted) {
            SessionDeductionService::deductOnAttendance($studentClass, $signIn);
            StudentPresenceBackfillService::alertIfNotDeducted($signIn, $campusId);
        }

        return [
            'status' => 201,
            'action' => 'sign_in',
            'record' => $signIn,
            'class'  => $studentClass ? [
                'id'         => $studentClass->ID,
                'teacher_id' => $studentClass->TeacherID,
            ] : null,
        ];
    }

    /**
     * 依當日 ClassSession 找出最接近刷卡時間的課堂。
     * 無符合的 ClassSession → self_study（不扣堂）。不再依 StudentClass week/time 回退：
     * 沒有真實 ClassSession 就不得標記出席或扣堂（#2809 Founder 2026-09-29）。
     */
    private function findMatchingClass(Student $student, Carbon $swipeAt, int $campusId): array
    {
        $sessions = ClassSession::with('studentClass')
            ->whereDate('SessionDate', $swipeAt->toDateString())
            ->whereNotIn(DB::raw('LOWER(Status)'), array_merge(
                [\App\Support\SessionStatus::CANCELLED],
                \App\Support\SessionStatus::leaveFamily()
            ))
            ->whereHas('studentClass', function ($q) use ($student, $campusId) {
                $q->where('StudentID', $student->id)->where('Stop', 0);
                TeachingCampus::scopeStudentCourseToCampus($q, (int) $student->CampusID, $campusId);
            })
            ->get();

        if (!$sessions->isEmpty()) {
            // TD-011: 窗口從「距 StartTime ≤ 30 min」擴展為「StartTime-30min ≤ swipeAt ≤ EndTime」
            // 優先選 ongoing sessions（startTime ≤ swipeAt ≤ endTime），再選最近的 upcoming session。
            $ongoingSessions  = [];
            $upcomingSessions = [];

            foreach ($sessions as $session) {
                if (!$session->EndTime) {
                    continue;
                }
                $startTime   = Carbon::parse($session->SessionDate . ' ' . $session->StartTime);
                $endTime     = Carbon::parse($session->SessionDate . ' ' . $session->EndTime);
                $windowStart = $startTime->copy()->subMinutes(30);

                if (!$swipeAt->between($windowStart, $endTime)) {
                    continue;
                }

                if ($swipeAt->greaterThanOrEqualTo($startTime)) {
                    // Ongoing: startTime ≤ swipeAt ≤ endTime
                    $ongoingSessions[] = ['session' => $session, 'start_ts' => $startTime->timestamp];
                } else {
                    // Upcoming: windowStart ≤ swipeAt < startTime
                    $upcomingSessions[] = ['session' => $session, 'start_ts' => $startTime->timestamp];
                }
            }

            // Ongoing 優先：取最近啟動的（最大 startTime = 遲到最少）
            if (!empty($ongoingSessions)) {
                usort($ongoingSessions, fn ($a, $b) => $b['start_ts'] <=> $a['start_ts']);
                $best = $ongoingSessions[0]['session'];
            } elseif (!empty($upcomingSessions)) {
                // 無 ongoing：取最近即將開始的（最小 startTime）
                usort($upcomingSessions, fn ($a, $b) => $a['start_ts'] <=> $b['start_ts']);
                $best = $upcomingSessions[0]['session'];
            } else {
                $best = null;
            }

            if ($best) {
                $sc    = $best->studentClass;
                $hours = $sc->TotalHours ? (int) $sc->TotalHours : null;
                return [$sc, $hours, $best->id];
            }
        }

        return [null, null, null];
    }
}
