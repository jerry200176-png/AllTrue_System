<?php
namespace App\Services;

use App\Models\ClassSession;
use App\Models\ScheduleAuditLog;
use App\Models\Schedule;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ContractAmendmentService
{
    public const CLOSED_REASON = 'contract_amended';
    private const CANCEL_NOTE = '[合約提前結束取消]';
    private const STATUSES_WITH_LINKED_DEBITS = [SessionStatus::SCHEDULED, SessionStatus::RESCHEDULED, 'absent'];
    public function preview(StudentClass $course, int $newCount): array
    {
        $this->assertRequest($course, $newCount);
        $classId = (int) $course->getKey();
        // in-app #550: only lessons dated today or later are cancelled below. A lesson already past and never marked
        // would stay and leave the contract over its new count, so refuse and name the dates (the same rule as the
        // 更正堂數 flow, ContractSessionSchedule::partitionExcessScheduledRows). History is never cancelled silently.
        $pastUnmarked = \App\Services\Scheduling\ContractSessionSchedule::partitionExcessScheduledRows(
            ClassSession::query()->where('StudentClassID', $classId)->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->get(),
            $newCount
        )['past_unrecorded'];
        if ($pastUnmarked->isNotEmpty()) {
            $dates = $pastUnmarked->map(static fn (ClassSession $s): string => substr((string) $s->SessionDate, 5, 5))->implode('、');
            throw ValidationException::withMessages(['new_session_count' => "調整為 {$newCount} 堂後，有 {$pastUnmarked->count()} 堂已過日期、還沒點名的課會超出堂數（{$dates}）。"
                . '請先到行事曆替這些課補點名或取消，再重新調整。系統不會自動取消已過日期的課。']);
        }
        $diagnostic = SessionDeductionService::batchExpectedUsedSessionDiagnostics([$classId])[$classId] ?? [];
        $used = max((int) ($diagnostic['expected_used'] ?? 0), (int) ($diagnostic['uncapped_used'] ?? 0));
        $newRemaining = max(0, $newCount - $used);
        // in-app #472 (Founder 2026-11-04): the contract amount follows the new count, by the same rule as course edit.
        $newCharge = $this->chargeForCount($course, $newCount);
        $future = $this->futureScheduled($classId);
        $futureSchedules = $this->futureSchedules($classId);
        $futureScheduledCount = count($future);
        $futureSchedulesCount = count($futureSchedules);
        return [
            'student_class_id' => $classId,
            'student_id' => (int) $course->getAttribute('StudentID'),
            'subject_id' => (int) ($course->SubjectID ?? 0),
            'original_session_count' => (int) ($course->SessionCount ?? 0),
            'new_session_count' => $newCount,
            'completed_sessions' => $used,
            'original_remaining_sessions' => (int) ($course->RemainingSessions ?? 0),
            'new_remaining_sessions' => $newRemaining,
            'forfeited_sessions' => max(0, (int) ($course->RemainingSessions ?? 0) - $newRemaining),
            'affected_future_scheduled_count' => max(0, $futureScheduledCount - $newRemaining),
            'affected_future_schedules_count' => max(0, $futureSchedulesCount - $newRemaining),
            'affected_future_scheduled' => array_slice($future, $newRemaining),
            'affected_future_schedules' => array_slice($futureSchedules, $newRemaining),
            'closes_contract' => $newRemaining === 0,
            'financial' => $this->financialSummary($classId),
            'original_charge' => (int) ($course->Charge ?? 0),
            'new_charge' => $newCharge ?? (int) ($course->Charge ?? 0),
            'financial_mutation' => $newCharge === null ? 'none' : 'charge',
            'financial_note' => $newCharge === null
                ? '合約金額不變；已開的帳單、收款和收據也不會改。'
                : '合約金額會改成新堂數 × 單價；已開的帳單、收款和收據不會改，多收或少收請用原本的帳務流程處理。',
            'executable' => true,
        ];
    }
    public function execute(StudentClass $course, int $newCount, int $actorId, string $reason): array
    {
        return $this->apply($course, $newCount, $actorId, $reason);
    }

    public function previewLesson(StudentClass $course, int $lessonId, ?array $campusIds): array
    {
        return DB::transaction(function () use ($course, $lessonId, $campusIds): array {
            $fresh = $course->fresh() ?? throw new ModelNotFoundException();
            [$preview, , , $version] = $this->lessonPlan($fresh, $lessonId, $campusIds, false);

            return $preview + ['preview_token' => Crypt::encryptString($version)];
        });
    }

    public function executeLesson(StudentClass $course, int $lessonId, string $token, int $actorId, string $reason, ?array $campusIds): array
    {
        try {
            $version = Crypt::decryptString($token);
        } catch (DecryptException) {
            throw new HttpException(409, '合約或課表已變動，請重新預覽。');
        }

        return $this->apply($course, 0, $actorId, $reason, function (StudentClass $locked) use ($lessonId, $version, $campusIds): array {
            try {
                [$preview, $sessions, $scheduleIds, $current] = $this->lessonPlan($locked, $lessonId, $campusIds, true);
            } catch (ValidationException) {
                throw new HttpException(409, '合約或課表已變動，請重新預覽。');
            }
            if (!hash_equals($current, $version)) {
                throw new HttpException(409, '合約或課表已變動，請重新預覽。');
            }

            return [$preview, $sessions, $scheduleIds];
        });
    }

    private function apply(StudentClass $course, int $newCount, int $actorId, string $reason, ?\Closure $selectedLesson = null): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => '提前結束／堂數調整必須填寫原因。']);
        }
        return DB::transaction(function () use ($course, $newCount, $actorId, $reason, $selectedLesson): array {
            $locked = StudentClass::query()->where('ID', $course->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                throw (new ModelNotFoundException())->setModel(StudentClass::class, [$course->getKey()]);
            }
            if ($selectedLesson === null) {
                $preview = $this->preview($locked, $newCount);
                $sessions = $this->futureLessons((int) $locked->getKey())->lockForUpdate()->get()->slice($preview['new_remaining_sessions']);
                $scheduleIds = [];
            } else {
                [$preview, $sessions, $scheduleIds] = $selectedLesson($locked);
                $newCount = (int) $preview['new_session_count'];
            }
            $before = $this->contractSnapshot($locked);
            $newRemaining = (int) ($preview['new_remaining_sessions'] ?? 0);
            $cancelledIds = [];
            foreach ($sessions as $session) {
                $session->Status = 'cancelled';
                $session->cancelledByContractLessonReduction = $selectedLesson !== null;
                $note = trim((string) ($session->Note ?? ''));
                $session->Note = trim($note . ' ' . self::CANCEL_NOTE);
                $session->save();
                $cancelledIds[] = (int) $session->getKey();
            }
            if ($selectedLesson === null) {
                $scheduleIds = $this->scheduledCalendarRows((int) $locked->getKey())->lockForUpdate()->get()
                    ->slice($newRemaining)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            }
            if ($scheduleIds !== []) {
                Schedule::query()->whereIn('id', $scheduleIds)->update([
                    'status' => 'cancelled',
                    'updated_at' => now(),
                ]);
            }
            $locked->setAttribute('SessionCount', $newCount);
            if ($preview['financial_mutation'] === 'charge') {
                $locked->setAttribute('Charge', (int) $preview['new_charge']);
            }
            $locked->setAttribute('UsedSessions', (int) $preview['completed_sessions']);
            $locked->setAttribute('RemainingSessions', $newRemaining);
            if (array_key_exists('new_purchased_minutes', $preview)) {
                $before['purchased_minutes'] = $preview['original_purchased_minutes'];
                $before['remaining_minutes'] = $preview['original_remaining_minutes'];
                $locked->PurchasedMinutes = $preview['new_purchased_minutes'];
                $locked->RemainingMinutes = $preview['new_remaining_minutes'];
            }
            if ($newRemaining === 0) {
                $locked->setAttribute('Stop', 1);
                $locked->setAttribute('closed_reason', self::CLOSED_REASON);
                $locked->setAttribute('EndDate', Carbon::today()->toDateTimeString());
            } else {
                $locked->setAttribute('Stop', 0);
                $locked->setAttribute('closed_reason', null);
            }
            $selection = $selectedLesson === null ? [] : ['lesson_selection' => [
                'course' => $this->selectionContractState($locked, true),
                'sessions' => $this->cancelledLessonVersions(ClassSession::query()->whereIn('id', $cancelledIds)->orderBy('id')->lockForUpdate()->get()),
                'schedules' => $this->cancelledLessonVersions(Schedule::query()->whereIn('id', $scheduleIds)->orderBy('id')->lockForUpdate()->get()),
            ]];
            $locked->setAttribute('settlement_snapshot', json_encode([
                'kind' => self::CLOSED_REASON,
                'before' => $before,
                'after' => [
                    'session_count' => $newCount,
                    'used_sessions' => (int) $preview['completed_sessions'],
                    'remaining_sessions' => $newRemaining,
                    'stop' => $newRemaining === 0 ? 1 : 0,
                    'closed_reason' => $newRemaining === 0 ? self::CLOSED_REASON : null,
                ] + ($preview['financial_mutation'] === 'charge' ? ['charge' => (int) $preview['new_charge']] : []),
                'cancelled_session_ids' => $cancelledIds,
                'cancelled_schedule_ids' => $scheduleIds,
                'reason_hash' => hash('sha256', $reason),
                'actor_user_id' => $actorId ?: null,
                'at' => now()->toIso8601String(),
                'financial_mutation' => $preview['financial_mutation'],
            ] + $selection, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $locked->save();
            SecurityAuditEvent::append(
                'student_class.contract_amendment',
                'success',
                [
                    'actor_type' => 'user',
                    'actor_id' => $actorId ?: null,
                    'subject_type' => 'student_class',
                    'subject_id' => $locked->getKey(),
                    'campus_id' => (int) ($locked->student?->CampusID ?: 0) ?: null,
                ],
                [
                    'old_session_count' => $before['session_count'],
                    'new_session_count' => $newCount,
                    'old_remaining_sessions' => $before['remaining_sessions'],
                    'new_remaining_sessions' => $newRemaining,
                    'old_charge' => $before['charge'],
                    'new_charge' => (int) $locked->getAttribute('Charge'),
                    'reason_code' => self::CLOSED_REASON,
                    'reason_hash' => hash('sha256', $reason),
                    'outcome' => 'success',
                ]
            );
            $message = $selectedLesson !== null
                ? "已取消選取的課程，合約改為 {$newCount} 堂、剩餘 {$newRemaining} 堂。已開的帳單、收款與收據未變更。"
                : ($newRemaining === 0
                ? "合約已調整為 {$newCount} 堂、剩餘 0 堂；已上課紀錄保留，未來預排已取消。帳務資料未變更。"
                : "合約已調整為 {$newCount} 堂、剩餘 {$newRemaining} 堂；已上課紀錄保留，超額未來預排已取消。帳務資料未變更。");
            return [
                'message' => $message,
                'preview' => $preview,
                'cancelled_session_ids' => $cancelledIds,
                'cancelled_schedule_ids' => $scheduleIds,
                'after' => $locked->fresh()->only(['ID', 'SessionCount', 'Charge', 'UsedSessions', 'RemainingSessions', 'Stop', 'closed_reason', 'EndDate']),
                'financial_mutation' => $preview['financial_mutation'],
            ];
        }, $selectedLesson === null ? 1 : 3);
    }

    private function lessonPlan(StudentClass $course, int $lessonId, ?array $campusIds, bool $lock): array
    {
        $classId = (int) $course->getKey();
        $campus = Student::query()->whereKey($course->StudentID)->when($lock, static fn ($q) => $q->sharedLock())->value('CampusID');
        abort_if($campus === null || ($campusIds !== null && !in_array((int) $campus, $campusIds, true)), 403, 'Forbidden');
        $sessions = $this->reservationLessons($classId)->when($lock, static fn ($q) => $q->lockForUpdate())->get();
        $calendar = Schedule::query()->where('student_course_id', $classId)
            ->whereDate('schedule_date', '>=', Carbon::today()->toDateString())
            ->orderBy('schedule_date')->orderBy('start_time')->orderBy('id')
            ->when($lock, static fn ($q) => $q->lockForUpdate())->get();
        $session = $sessions->firstWhere('id', $lessonId);
        if (!$session || strtolower((string) $session->Status) !== SessionStatus::SCHEDULED || !$session->StartTime || !$session->EndTime
            || Carbon::parse(substr((string) $session->SessionDate, 0, 10) . ' ' . $session->StartTime)->lte(now())
            || (int) $session->IsContractException === 1) {
            throw ValidationException::withMessages(['class_session_id' => '只能減少這份合約尚未開始、仍在預排的例行課程。']);
        }
        if (mb_strlen(trim($session->Note . ' ' . self::CANCEL_NOTE)) > 255) {
            throw ValidationException::withMessages(['class_session_id' => '這堂課的備註太長，無法保留完整備註及取消紀錄。']);
        }
        if ($course->isUsageSettlementLocked() || $course->isActualDurationBasis()) {
            throw ValidationException::withMessages(['class_session_id' => '此合約已鎖帳或按實際分鐘扣課，無法使用單堂減堂。']);
        }
        foreach (['StudentSingIn' => 'ClassSessionID', 'LearningRecord' => 'ClassSessionID',
            'session_deduction_ledger' => 'class_session_id', 'package_session_ledger' => 'class_session_id'] as $table => $column) {
            if (DB::table($table)->where($column, $lessonId)->exists()) {
                throw ValidationException::withMessages(['class_session_id' => '這堂課已有出席、課程紀錄或扣堂，無法直接減堂。']);
            }
        }

        $slot = $this->lessonSlot($session);
        $date = substr((string) $session->SessionDate, 0, 10);
        $start = substr((string) $session->StartTime, 0, 5);
        $end = substr((string) $session->EndTime, 0, 5);
        $matchingRows = $calendar->filter(static fn (Schedule $row): bool => in_array(strtolower(trim($row->status)), ['scheduled', 'leave', 'rescheduled'], true))
            ->filter(static fn (Schedule $row): bool => (substr((string) $row->schedule_date, 0, 10) === $date
                && substr((string) $row->start_time, 0, 5) < $end && substr((string) $row->end_time, 0, 5) > $start)
                || (substr((string) $row->original_schedule_date, 0, 10) === $date
                    && substr((string) $row->original_start_time, 0, 5) === $start));
        $schedule = $matchingRows->first();
        if ($sessions->filter(fn (ClassSession $row): bool =>
            in_array(strtolower((string) $row->Status), SessionStatus::PLANNED_STATUSES, true) && $this->lessonSlot($row) === $slot)->count() !== 1
            || $matchingRows->count() > 1 || ($schedule && ($this->calendarSlot($schedule) !== $slot
                || strtolower(trim($schedule->status)) !== 'scheduled' || strtolower(trim($schedule->type)) !== 'normal'
                || (int) $schedule->student_id !== (int) $course->StudentID || $schedule->original_schedule_id !== null))) {
            throw ValidationException::withMessages(['class_session_id' => '這堂課的行事曆安排無法唯一核對，請先確認原課程。']);
        }

        $preview = $this->preview($course, (int) $course->SessionCount - 1);
        $this->assertUniformLessonPrice($course, $lock);
        $stored = LessonBalance::lockedContractCounts($classId);
        if ($preview['new_remaining_sessions'] !== $preview['original_remaining_sessions'] - 1
            || $stored === null || $preview['completed_sessions'] !== $stored['used']
            || $preview['original_remaining_sessions'] !== $stored['remaining']) {
            throw ValidationException::withMessages(['class_session_id' => '合約剩餘堂數與扣堂紀錄不一致，請先核對合約。']);
        }
        $preview += $this->reducedMinuteBalance($course, $preview['new_remaining_sessions'], $stored);
        $remainingSlots = $this->reservedSlotCount(
            $sessions->reject(static fn (ClassSession $row): bool => (int) $row->getKey() === $lessonId),
            $calendar->filter(static fn (Schedule $row): bool => strtolower(trim($row->status)) === 'scheduled')
                ->reject(static fn (Schedule $row): bool => $schedule && $row->getKey() === $schedule->getKey()),
        );
        if ($remainingSlots > $preview['new_remaining_sessions']) {
            throw ValidationException::withMessages(['class_session_id' => '只取消這一堂後，保留的堂次仍超過剩餘堂數，請先確認課表與未點名的堂次。']);
        }
        $scheduleIds = $schedule ? [(int) $schedule->getKey()] : [];
        $preview['affected_future_scheduled_count'] = 1;
        $preview['affected_future_scheduled'] = [self::lessonPreviewRow($session)];
        $preview['affected_future_schedules_count'] = count($scheduleIds);
        $preview['affected_future_schedules'] = $schedule ? [self::calendarPreviewRow($schedule)] : [];
        $version = hash('sha256', json_encode([
            'contract-amendment-lesson', (int) $campus, $course->getRawOriginal(), $preview, $remainingSlots,
            $sessions->map->getRawOriginal()->all(), $calendar->map->getRawOriginal()->all(),
        ], JSON_THROW_ON_ERROR));

        return [$preview, [$session], $scheduleIds, $version];
    }

    private function assertUniformLessonPrice(StudentClass $course, bool $lock): void
    {
        $charge = (int) $course->Charge;
        $rate = (float) $course->Rate;
        $unit = strtolower(trim((string) ($course->rate_unit ?? 'session')));
        if (!in_array($unit, ['', 'session'], true) || $rate < 0 || $charge < 0 || ($charge > 0 && $rate < 1)
            || ($charge !== 0 && $charge !== (int) round($rate * (int) $course->SessionCount))
            || $course->pricing_snapshot || $course->agreed_renewal_price !== null
            || $course->pricingAmendments()->whereNull('voided_at')->when($lock, static fn ($q) => $q->sharedLock())->first(['id']) !== null
            || ClassSession::query()->where('StudentClassID', $course->getKey())->whereNotNull('session_charge')
                ->where('session_charge', '!=', (int) round($rate))->when($lock, static fn ($q) => $q->sharedLock())->first(['id']) !== null
            || ($charge > 0 && \App\Models\Invoice::markedZeroBillLabel((int) $course->getKey()) !== null)) {
            throw ValidationException::withMessages(['class_session_id' => '此合約有特殊定價，無法安全換算選取堂次的金額。']);
        }
    }

    /** @param array{used:int,remaining:int} $stored */
    private function reducedMinuteBalance(StudentClass $course, int $newRemainingSessions, array $stored): array
    {
        $standard = SessionDeductionService::billingStandardMinutes($course);
        $usage = SessionDeductionService::batchUsageMinutes([(int) $course->getKey() => $standard])[(int) $course->getKey()];
        // A later recount fills both legacy fields. Use the same whole-lesson values on both sides
        // of the snapshot so unrelated cancellations do not look like manual edits at revert time.
        $legacyWhole = $course->PurchasedMinutes === null && $course->RemainingMinutes === null && !$usage['fractional'];
        $purchased = $legacyWhole ? (int) $course->SessionCount * $standard : (int) $course->PurchasedMinutes;
        $remaining = $legacyWhole ? $stored['remaining'] * $standard : (int) $course->RemainingMinutes;
        $newRemaining = $remaining - $standard;
        $usedMinutes = $usage['fractional'] ? $usage['net'] : $stored['used'] * $standard;
        if ($purchased !== (int) $course->SessionCount * $standard || $remaining > $purchased || $newRemaining < 0
            || $purchased - $remaining !== $usedMinutes
            || (int) round($newRemaining / $standard, 0, PHP_ROUND_HALF_UP) !== $newRemainingSessions
            || ($newRemainingSessions === 0 && $newRemaining !== 0)) {
            throw ValidationException::withMessages(['class_session_id' => '合約分鐘與剩餘堂數無法核對，請先核對合約。']);
        }

        return [
            'original_purchased_minutes' => $purchased,
            'original_remaining_minutes' => $remaining,
            'new_purchased_minutes' => $purchased - $standard,
            'new_remaining_minutes' => $newRemaining,
        ];
    }

    private function lessonSlot(ClassSession $session): string
    {
        return implode(' ', array_slice(self::lessonPreviewRow($session), 1));
    }

    private function calendarSlot(Schedule $schedule): string
    {
        return implode(' ', array_slice(self::calendarPreviewRow($schedule), 1));
    }

    /**
     * @param Collection<int, ClassSession> $lessons
     * @param Collection<int, Schedule> $scheduledCalendar
     */
    private function reservedSlotCount(Collection $lessons, Collection $scheduledCalendar): int
    {
        $today = Carbon::today()->toDateString();
        $date = static fn (ClassSession $lesson): string => substr((string) $lesson->SessionDate, 0, 10);
        $status = static fn (ClassSession $lesson): string => strtolower((string) $lesson->Status);
        [$future, $past] = $lessons->partition(static fn (ClassSession $lesson): bool => $date($lesson) >= $today);
        $futureCalendar = $scheduledCalendar->filter(static fn (Schedule $row): bool => substr((string) $row->schedule_date, 0, 10) >= $today);

        // Moving a lesson does not debit it. Check the same sign-in and ledger evidence
        // on both sides of midnight, without changing the status on the original rows.
        $forQuota = $lessons->filter(static fn (ClassSession $lesson): bool =>
            $date($lesson) <= $today && in_array($status($lesson), self::STATUSES_WITH_LINKED_DEBITS, true))
            ->map(static fn (ClassSession $lesson): ClassSession => $status($lesson) === SessionStatus::SCHEDULED
                ? $lesson : (clone $lesson)->forceFill(['Status' => SessionStatus::SCHEDULED]));
        $quota = ContractScheduleQuota::split($forQuota);
        $pastReserved = $quota['unrecorded']->filter(static fn (ClassSession $lesson): bool => $date($lesson) < $today)->count()
            + $past->filter(static fn (ClassSession $lesson): bool => SessionStatus::isPendingLeave($lesson->Status))->count();
        $released = $quota['recorded']->filter(static fn (ClassSession $lesson): bool => $date($lesson) === $today)
            ->concat($future->filter(static fn (ClassSession $lesson): bool =>
                in_array($status($lesson), SessionStatus::confirmedLeaveStatuses(), true)
                || ($date($lesson) === $today && in_array($status($lesson), ClassSession::HELD_STATUSES, true))))
            ->toBase()->map($this->lessonSlot(...))->flip();
        // Held lessons enter usage on their lesson date. Until then they still reserve a slot.
        $futureReserved = $future->filter(static fn (ClassSession $lesson): bool =>
            in_array($status($lesson), SessionStatus::PLANNED_STATUSES, true)
            || ($date($lesson) > $today && in_array($status($lesson), ClassSession::HELD_STATUSES, true)));

        return $pastReserved + $futureReserved->toBase()->map($this->lessonSlot(...))
            ->concat($futureCalendar->toBase()->map($this->calendarSlot(...)))
            ->reject(static fn (string $slot): bool => $released->has($slot))->unique()->count();
    }

    /** @return Builder<ClassSession> */
    private function reservationLessons(int $classId): Builder
    {
        $statuses = [...SessionStatus::PLANNED_STATUSES, ...SessionStatus::confirmedLeaveStatuses(), ...ClassSession::HELD_STATUSES, 'absent'];

        return $this->lessonsWithStatuses($classId, $statuses)->where(static fn ($query) =>
            $query->whereIn('Status', SessionStatus::PLANNED_STATUSES)->orWhereDate('SessionDate', '>=', Carbon::today()->toDateString()));
    }

    /**
     * @param list<string> $statuses
     * @return Builder<ClassSession>
     */
    private function lessonsWithStatuses(int $classId, array $statuses): Builder
    {
        return ClassSession::query()->where('StudentClassID', $classId)->whereIn('Status', $statuses)
            ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id');
    }

    /** @return Builder<ClassSession> */
    private function futureLessons(int $classId): Builder
    {
        return $this->lessonsWithStatuses($classId, [SessionStatus::SCHEDULED])->whereDate('SessionDate', '>=', Carbon::today()->toDateString());
    }

    /** @return Builder<Schedule> */
    private function scheduledCalendarRows(int $classId): Builder
    {
        return Schedule::query()->where('student_course_id', $classId)->where('status', 'scheduled')
            ->whereDate('schedule_date', '>=', Carbon::today()->toDateString())
            ->orderBy('schedule_date')->orderBy('start_time')->orderBy('id');
    }

    private static function lessonPreviewRow(ClassSession $session): array
    {
        return [
            'session_id' => (int) $session->getKey(),
            'date' => substr((string) $session->SessionDate, 0, 10),
            'start_time' => substr((string) $session->StartTime, 0, 5),
            'end_time' => substr((string) $session->EndTime, 0, 5),
        ];
    }

    private static function calendarPreviewRow(Schedule $schedule): array
    {
        return [
            'schedule_id' => (int) $schedule->getKey(),
            'date' => substr((string) $schedule->schedule_date, 0, 10),
            'start_time' => substr((string) $schedule->start_time, 0, 5),
            'end_time' => substr((string) $schedule->end_time, 0, 5),
        ];
    }
    private function assertRequest(StudentClass $course, int $newCount): void
    {
        \App\Services\Billing\LessonPriceChange::requireSinglePrice($course);
        if ((string) ($course->ScheduleMode ?? 'count') !== 'count') {
            throw ValidationException::withMessages(['student_class_id' => '只有按堂課程可使用合約堂數調整。']);
        }
        if ($course->isPartOfPackage()) {
            throw ValidationException::withMessages(['student_class_id' => '共用方案必須使用方案專用流程，不可單獨調整。']);
        }
        if ((int) ($course->Stop ?? 0) === 1 || (string) ($course->closed_reason ?? '') !== '') {
            throw ValidationException::withMessages(['student_class_id' => '此合約已結束或停用，不可再次調整。']);
        }
        $oldCount = (int) ($course->SessionCount ?? 0);
        if ($newCount < 1 || $newCount >= $oldCount) {
            throw ValidationException::withMessages(['new_session_count' => '新總堂數必須小於原總堂數且至少為 1 堂。']);
        }
        $diagnostic = SessionDeductionService::batchExpectedUsedSessionDiagnostics([(int) $course->getKey()])[(int) $course->getKey()] ?? [];
        $used = max((int) ($diagnostic['expected_used'] ?? 0), (int) ($diagnostic['uncapped_used'] ?? 0));
        if ($newCount < $used) {
            throw ValidationException::withMessages(['new_session_count' => "新總堂數不可低於已完成 {$used} 堂。"]);
        }
    }
    private function futureScheduled(int $classId): array
    {
        return $this->futureLessons($classId)->get(['id', 'SessionDate', 'StartTime', 'EndTime'])
            ->map(self::lessonPreviewRow(...))->values()->all();
    }
    /** Public for the #5617 exact closeout: the same rows execute() cancels must be absent there. */
    public function futureSchedules(int $classId): array
    {
        return $this->scheduledCalendarRows($classId)->get(['id', 'schedule_date', 'start_time', 'end_time'])
            ->map(self::calendarPreviewRow(...))->values()->all();
    }

    private function financialSummary(int $classId): array
    {
        return [
            'invoice_count' => (int) DB::table('Invoice')->where('StudentClassID', $classId)->count(),
            'payment_count' => (int) DB::table('Payment')->join('Invoice', 'Invoice.id', '=', 'Payment.InvoiceID')->where('Invoice.StudentClassID', $classId)->count(),
            'payment_report_count' => (int) DB::table('payment_reports')->where('StudentClassID', $classId)->count(),
        ];
    }

    /**
     * Per-lesson contracts only; an hourly contract's amount follows TotalHours, which this flow does not change.
     * A free / gift contract (Charge 0, or a marked 0-元 bill) is never priced here (same lock as chargeCorrection).
     * Paid contracts do follow (Founder 2026-11-04): issued bills and payments stay, any excess reads as 多收.
     * Public for the #5617 exact closeout, which must price the new count by this same rule.
     */
    public function chargeForCount(StudentClass $course, int $newCount): ?int
    {
        $unit = strtolower(trim((string) ($course->rate_unit ?? 'session')));
        if (($unit !== 'session' && $unit !== '') || (int) ($course->Charge ?? 0) <= 0
            || \App\Models\Invoice::markedZeroBillLabel((int) $course->getKey()) !== null) {
            return null;
        }
        $rate = (float) ($course->Rate ?? 0);
        $oldCount = (int) ($course->SessionCount ?? 0);
        $newCharge = StudentClass::chargeAfterChange((int) $course->getKey(), (int) ($course->Charge ?? 0),
            (int) round($rate * $oldCount), (int) round($rate * $newCount));

        return $newCharge === (int) ($course->Charge ?? 0) ? null : $newCharge;
    }

    private function contractSnapshot(StudentClass $course): array
    {
        return [
            'student_class_id' => (int) $course->getKey(),
            'session_count' => (int) ($course->SessionCount ?? 0),
            'remaining_sessions' => (int) ($course->RemainingSessions ?? 0),
            'used_sessions' => (int) ($course->UsedSessions ?? 0),
            'charge' => (int) ($course->Charge ?? 0),
            'paid' => (int) ($course->Paid ?? 0),
            'stop' => (int) ($course->Stop ?? 0),
            'closed_reason' => $course->getAttribute('closed_reason'),
            'end_date' => $course->getAttribute('EndDate'),
        ];
    }

    public static function hasSelectedLessonAmendment(StudentClass $course): bool
    {
        return self::selectedLessonAmendment($course) !== null;
    }

    public function ownsLessonCancellation(StudentClass $course, ClassSession $session, bool $lock = false): bool
    {
        if (strtolower(trim((string) $session->Status)) !== 'cancelled') {
            return false;
        }
        $snap = self::selectedLessonAmendment($course);
        if (in_array((int) $session->getKey(), $snap['cancelled_session_ids'] ?? [], true)) {
            return true; // Selected reductions recorded before the audit provenance was added.
        }

        // The contract's latest amendment can change. Keep the provenance of this cancellation,
        // while a later ordinary cancellation of a lesson restored by contract revert stays ordinary.
        $audit = self::lessonStatusChanges()->where('session_id', $session->getKey())
            ->when($lock, static fn ($query) => $query->sharedLock())->latest('id')->first();

        return data_get($audit?->new_data, 'source') === ScheduleAuditLog::SOURCE_CONTRACT_LESSON_REDUCTION
            && strtolower((string) data_get($audit?->new_data, 'Status')) === 'cancelled';
    }

    /** @param Builder<ClassSession> $cancellations */
    public function excludeSelectedLessonCancellations(StudentClass $course, Builder $cancellations): void
    {
        $snap = self::selectedLessonAmendment($course);
        $lastChange = self::lessonStatusChanges()->select('id')->whereColumn('session_id', 'ClassSession.id')
            ->latest('id')->limit(1);
        $selectedCancellation = ScheduleAuditLog::query()->selectRaw('1')->where('id', '=', $lastChange)
            ->where('new_data->source', ScheduleAuditLog::SOURCE_CONTRACT_LESSON_REDUCTION)
            ->where('new_data->Status', 'cancelled');
        $cancellations->whereNotIn('id', $snap['cancelled_session_ids'] ?? [])->whereNotExists($selectedCancellation);
    }

    /** @return Builder<ScheduleAuditLog> */
    private static function lessonStatusChanges(): Builder
    {
        $status = static fn (string $column): string => "COALESCE(LOWER(JSON_UNQUOTE(JSON_EXTRACT({$column}, '$.Status'))), '')";

        return ScheduleAuditLog::query()->where('action_type', 'update')
            ->whereRaw($status('old_data') . ' <> ' . $status('new_data'));
    }

    private static function selectedLessonAmendment(StudentClass $course): ?array
    {
        $snap = json_decode((string) $course->getAttribute('settlement_snapshot'), true);

        return ($snap['kind'] ?? null) === self::CLOSED_REASON && isset($snap['lesson_selection']) ? $snap : null;
    }

    /**
     * @param Collection<int, ClassSession>|null $restoringLessons
     * @param Collection<int, Schedule>|null $restoringCalendar
     */
    private function coveredLessonCountForRevert(int $courseId, array $snapshot, ?Collection $restoringLessons = null, ?Collection $restoringCalendar = null): int
    {
        if (!isset($snapshot['lesson_selection'])) {
            return $this->futureLessons($courseId)->count() + ($restoringLessons?->count() ?? 0);
        }

        $planned = $this->reservationLessons($courseId)->get();
        $plannedCalendar = $this->scheduledCalendarRows($courseId)->get();
        if ($restoringLessons !== null) {
            $planned = $planned->concat($restoringLessons->map(
                static fn (ClassSession $lesson): ClassSession => (clone $lesson)->forceFill(['Status' => SessionStatus::SCHEDULED])
            ));
        }

        return $this->reservedSlotCount($planned, $plannedCalendar->concat($restoringCalendar ?? []));
    }

    public function revertPreview(StudentClass $course): array
    {
        $snap = $this->assertRevertible($course);
        $before = $snap['before'];
        $sessions = $this->revertibleSessions($snap);
        $schedules = $this->revertibleSchedules($snap);
        $this->assertSelectedRevert($course, $snap, $sessions, $schedules, false);
        $covered = $this->coveredLessonCountForRevert((int) $course->getKey(), $snap, $sessions, $schedules);
        return [
            'student_class_id' => (int) $course->getKey(),
            'current_session_count' => (int) $course->getAttribute('SessionCount'),
            'restored_session_count' => (int) $before['session_count'],
            'current_remaining_sessions' => (int) $course->getAttribute('RemainingSessions'),
            'restored_remaining_sessions' => (int) $before['remaining_sessions'],
            'current_charge' => (int) $course->getAttribute('Charge'),
            'restored_charge' => array_key_exists('charge', $snap['after']) ? (int) $before['charge'] : (int) $course->getAttribute('Charge'),
            'restorable_sessions_count' => $sessions->count(),
            'restorable_schedules_count' => $schedules->count(),
            'unscheduled_remaining_sessions' => max(0, (int) $before['remaining_sessions'] - $covered),
            'reopens_contract' => (int) $before['stop'] === 0,
            'financial_mutation' => array_key_exists('charge', $snap['after']) ? 'charge' : 'none',
        ];
    }

    public function revert(StudentClass $course, int $actorId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => '撤銷調整必須填寫原因。']);
        }
        return DB::transaction(function () use ($course, $actorId, $reason): array {
            $locked = StudentClass::query()->where('ID', $course->getKey())->lockForUpdate()->first();
            if ($locked === null) {
                throw (new ModelNotFoundException())->setModel(StudentClass::class, [$course->getKey()]);
            }
            $snap = $this->assertRevertible($locked);
            $before = $snap['before'];
            $sessions = $this->revertibleSessions($snap, true);
            $schedules = $this->revertibleSchedules($snap, true);
            $this->assertSelectedRevert($locked, $snap, $sessions, $schedules, true);
            foreach ($schedules as $schedule) {
                $clash = Schedule::query()->where('student_id', $schedule->student_id)
                    ->whereDate('schedule_date', $schedule->schedule_date)
                    ->where('status', 'scheduled')->where('id', '!=', $schedule->id)
                    ->where('start_time', '<', $schedule->end_time)->where('end_time', '>', $schedule->start_time)->exists();
                if ($clash) {
                    throw new HttpException(409, '原時段已被其他排程占用，無法撤銷調整，請先處理衝突時段。');
                }
            }

            $locked->setAttribute('SessionCount', $before['session_count']);
            if (array_key_exists('charge', $snap['after']) && array_key_exists('charge', $before)) {
                $locked->setAttribute('Charge', $before['charge']); // #472: undo the amount change with the count
            }
            $locked->setAttribute('UsedSessions', $before['used_sessions']);
            $locked->setAttribute('RemainingSessions', $before['remaining_sessions']);
            if (isset($snap['lesson_selection']) && array_key_exists('purchased_minutes', $before)) {
                $locked->PurchasedMinutes = $before['purchased_minutes'];
                $locked->RemainingMinutes = $before['remaining_minutes'];
            }
            $locked->setAttribute('Stop', $before['stop']);
            $locked->setAttribute('closed_reason', $before['closed_reason']);
            if (array_key_exists('end_date', $before)) {
                $locked->setAttribute('EndDate', $before['end_date']);
            } elseif ((int) $before['stop'] === 0 && (int) $snap['after']['stop'] === 1) {
                // ponytail: pre-end_date snapshots lack the old EndDate; approximate with the last live session date.
                $last = ClassSession::query()->where('StudentClassID', $locked->getKey())->where('Status', '!=', 'cancelled')->max('SessionDate');
                if ($last) {
                    $locked->setAttribute('EndDate', substr((string) $last, 0, 10));
                }
            }
            $locked->setAttribute('settlement_snapshot', json_encode([
                'kind' => 'contract_amendment_reverted',
                'reverted' => $snap,
                'reason_hash' => hash('sha256', $reason),
                'actor_user_id' => $actorId ?: null,
                'at' => now()->toIso8601String(),
                'financial_mutation' => array_key_exists('charge', $snap['after']) ? 'charge' : 'none',
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $locked->save();
            ClassSession::resetSettlementLockCache();

            try {
                foreach ($sessions as $session) {
                    $session->Status = 'scheduled';
                    $session->Note = trim(str_replace(self::CANCEL_NOTE, '', (string) $session->Note));
                    $session->save();
                }
                if ($schedules->isNotEmpty()) {
                    Schedule::query()->whereIn('id', $schedules->pluck('id'))->update(['status' => 'scheduled', 'updated_at' => now()]);
                }
                if (isset($snap['lesson_selection'])) {
                    // The effective teacher can live on the restored calendar row.
                    foreach ($sessions as $session) {
                        app(ScheduleGuardService::class)->checkBookingChange($locked, $session, 'contract_revert_schedule_conflict');
                    }
                }
            } catch (\App\Exceptions\SlotOccupiedException | \Illuminate\Http\Exceptions\HttpResponseException | ValidationException $e) {
                throw new HttpException(409, '原時段已被其他堂次占用，無法撤銷調整，請先處理衝突時段。');
            }

            SecurityAuditEvent::append(
                'student_class.contract_amendment_reverted',
                'success',
                [
                    'actor_type' => 'user',
                    'actor_id' => $actorId ?: null,
                    'subject_type' => 'student_class',
                    'subject_id' => $locked->getKey(),
                    'campus_id' => (int) ($locked->student?->CampusID ?: 0) ?: null,
                ],
                [
                    'old_session_count' => $snap['after']['session_count'],
                    'new_session_count' => $before['session_count'],
                    'old_charge' => (int) ($snap['after']['charge'] ?? $locked->getAttribute('Charge')),
                    'new_charge' => (int) $locked->getAttribute('Charge'),
                    'reason_code' => 'contract_amendment_reverted',
                    'reason_hash' => hash('sha256', $reason),
                    'outcome' => 'success',
                ]
            );
            $unscheduled = max(0, (int) $before['remaining_sessions'] - $this->coveredLessonCountForRevert((int) $locked->getKey(), $snap));
            return [
                'message' => "已撤銷調整，合約恢復為 {$before['session_count']} 堂、剩餘 {$before['remaining_sessions']} 堂。帳務資料未變更。"
                    . ($unscheduled > 0 ? "尚有 {$unscheduled} 堂未排課，請自行排課。" : ''),
                'restored_session_ids' => $sessions->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'restored_schedule_ids' => $schedules->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                'unscheduled_remaining_sessions' => $unscheduled,
                'after' => $locked->fresh()->only(['ID', 'SessionCount', 'Charge', 'UsedSessions', 'RemainingSessions', 'Stop', 'closed_reason', 'EndDate']),
                'financial_mutation' => array_key_exists('charge', $snap['after']) ? 'charge' : 'none',
            ];
        });
    }

    /** Values that must stay fixed until a selected-lesson amendment can be restored. */
    private function selectionContractState(StudentClass $course, bool $lock): array
    {
        $campus = Student::query()->whereKey($course->StudentID)->when($lock, static fn ($q) => $q->sharedLock())->value('CampusID');

        $attributes = array_intersect_key($course->getAttributes(), array_flip([
                'ID', 'StudentID', 'SubjectID', 'Rate', 'rate_unit', 'Charge', 'agreed_renewal_price', 'pricing_snapshot', 'Paid',
                'EndDate', 'SessionDuration', 'PurchasedMinutes', 'RemainingMinutes', 'settlement_locked_at',
                'deduction_basis', 'standard_lesson_minutes', 'ScheduleMode', 'PackageID',
        ]));
        ksort($attributes);

        return [(int) $campus, array_map(static fn ($value): ?string => $value === null ? null : (string) $value, $attributes)];
    }

    private function cancelledLessonVersions(iterable $rows): array
    {
        $versions = [];
        foreach ($rows as $row) {
            $attributes = $row->getRawOriginal();
            ksort($attributes);
            $versions[(int) $row->getKey()] = hash('sha256', json_encode($attributes, JSON_THROW_ON_ERROR));
        }

        return $versions;
    }

    private function assertSelectedRevert(StudentClass $course, array $snap, iterable $sessions, iterable $schedules, bool $lock): void
    {
        $selection = $snap['lesson_selection'] ?? null;
        if ($selection === null) {
            return;
        }

        if ($selection['course'] !== $this->selectionContractState($course, $lock)
            || $selection['sessions'] !== $this->cancelledLessonVersions($sessions)
            || $selection['schedules'] !== $this->cancelledLessonVersions($schedules)) {
            throw new HttpException(409, '合約、堂次或行事曆已變動，無法撤銷這次減堂。');
        }
        try {
            $this->assertUniformLessonPrice($course, $lock);
        } catch (ValidationException) {
            throw new HttpException(409, '合約定價已變動，無法撤銷這次減堂。');
        }
    }

    /** Returns the amendment snapshot, or 409s when it is missing or the contract drifted since. */
    private function assertRevertible(StudentClass $course): array
    {
        $snap = json_decode((string) $course->getAttribute('settlement_snapshot'), true);
        if (!is_array($snap) || ($snap['kind'] ?? null) !== self::CLOSED_REASON) {
            throw new HttpException(409, '此合約沒有可撤銷的調整。');
        }
        $after = $snap['after'] ?? [];
        $drift = (int) $course->getAttribute('SessionCount') !== (int) ($after['session_count'] ?? -1)
            || (int) $course->getAttribute('UsedSessions') !== (int) ($after['used_sessions'] ?? -1)
            || (int) $course->getAttribute('RemainingSessions') !== (int) ($after['remaining_sessions'] ?? -1)
            || (int) $course->getAttribute('Stop') !== (int) ($after['stop'] ?? -1)
            || (string) $course->getAttribute('closed_reason') !== (string) ($after['closed_reason'] ?? '')
            || (array_key_exists('charge', $after) && (int) $course->getAttribute('Charge') !== (int) $after['charge']);
        if ($drift) {
            throw new HttpException(409, '合約在調整後已有變動，無法自動撤銷，請聯絡管理員。');
        }
        return $snap;
    }

    private function revertibleSessions(array $snap, bool $lock = false)
    {
        $q = ClassSession::query()->whereIn('id', $snap['cancelled_session_ids'] ?? [])
            ->where('Status', 'cancelled')->where('Note', 'like', '%' . self::CANCEL_NOTE . '%')->orderBy('id');
        return ($lock ? $q->lockForUpdate() : $q)->get();
    }

    private function revertibleSchedules(array $snap, bool $lock = false)
    {
        $q = Schedule::query()->whereIn('id', $snap['cancelled_schedule_ids'] ?? [])->where('status', 'cancelled')->orderBy('id');
        return ($lock ? $q->lockForUpdate() : $q)->get();
    }
}
