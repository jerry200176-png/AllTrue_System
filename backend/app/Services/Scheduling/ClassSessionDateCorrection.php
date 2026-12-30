<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleChangeLog;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\LessonBalance;
use App\Services\RescheduleSessionService;
use App\Services\ScheduleGuardService;
use App\Services\SubstituteScheduleService;
use App\Support\SessionStatus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * #6921: one booked lesson, never marked and never debited, was entered on the wrong date. Put that same lesson on the past day
 * it was taught, and put it back. RescheduleSessionService does the move (lesson, timetable rows, evaluation dates); this decides
 * whether it may. The lesson stays 'scheduled': attendance, and the debit that comes with it, is recorded afterwards as usual.
 * Call inside a transaction. A refusal is a code from REASONS and wrote nothing; anything unexpected after the write throws.
 *
 * @phpstan-type Slot array{date: string, start: string, end: string}
 * @phpstan-type Counts array{used: ?int, remaining: ?int}
 */
final class ClassSessionDateCorrection
{
    public const CORRECTED = 'lesson_date.corrected';
    public const UNDONE = 'lesson_date.correction_undone';

    /** Every refusal in words head office can act on. */
    public const REASONS = [
        'lesson_changed' => '這堂課不在申請寫的分校、課程、日期或時間，請重新核對。',
        'lesson_not_scheduled' => '這堂課不是「已排課」，不能用這個方式更正日期。',
        'target_not_past' => '新時段必須是另一天，而且已經結束。',
        'contract_closed' => '這份合約已停用、結清或結案。',
        'outside_contract' => '新日期不在這份合約的起訖日期內。',
        'attendance_exists' => '這堂課已有點名紀錄。',
        'debit_exists' => '這堂課已有扣堂紀錄。',
        'lesson_transferred' => '這堂課已移轉或改掛過合約。',
        'other_records_exist' => '這堂課還有其他處理中的紀錄，請先處理。',
        'evaluation_mismatch' => '這堂課的評量記在別的課程，請先釐清。',
        'other_billing_month' => '月結的課只能在同一個月內更正日期。',
        'month_locked' => '原月份或新月份的薪資或帳務已結算。',
        'teacher_other_subject' => '這堂課的老師教的是同方案的另一科，請先核對科目。',
        'student_conflict' => '學生在新時段已有另一堂課。',
        'teacher_conflict' => '老師在新時段已有其他課，超過可同時上課的人數或在另一個分校。',
        'room_conflict' => '教室在新時段已滿。',
        'changed_since' => '更正之後，這堂課或課表已有變動，不能直接撤回。',
    ];

    /** Rows that name the lesson and simply stay with it. Attendance, debits and transfers are refused by name first. */
    private const STAY = ['LearningRecord', 'learning_record_feedbacks', 'learning_record_teacher_comments'];

    public function __construct(private readonly RescheduleSessionService $mover, private readonly ScheduleGuardService $guard)
    {
    }

    /**
     * @param array{campus_id: int, lesson_id: int, course_id: int, old_date: string, old_start_time: string, new_date: string, new_start_time: string} $p
     * @param bool $lock hold the new slot's occupancy while writing; a preview only reads it
     * @return array{refused: string}|array{before: array{time: Slot, lessons: Counts}, after: array{time: Slot, lessons: Counts}, evaluations: int, state: string, undo: array<string, mixed>}
     */
    public function correct(array $p, int $actorId, bool $lock): array
    {
        [$lesson, $course, $plan] = $this->lock($p['campus_id'], $p['course_id'], $p['lesson_id']);
        if ($lesson === null || $course === null) {
            return ['refused' => 'lesson_changed'];
        }
        $from = self::slot($lesson);
        if ([$from['date'], $from['start']] !== [$p['old_date'], $p['old_start_time']]) {
            return ['refused' => 'lesson_changed'];
        }
        $end = Carbon::parse($p['new_date'] . ' ' . $p['new_start_time'])->addMinutes(self::minutes($from));
        if ($p['new_date'] === $from['date'] || self::minutes($from) <= 0 || $end->toDateString() !== $p['new_date'] || $end->gt(now())) {
            return ['refused' => 'target_not_past'];
        }
        $to = ['date' => $p['new_date'], 'start' => $p['new_start_time'], 'end' => $end->format('H:i')];
        $refused = $this->untouched($lesson, $course) ?? $this->contract($course, $plan, $p['campus_id'], $from, $to)
            ?? $this->target($lesson, $course, $p['campus_id'], $from, $to, $lock);
        if ($refused !== null) {
            return ['refused' => $refused];
        }

        $original = ['lesson' => self::row('ClassSession', $p['lesson_id']), 'evaluations' => $this->evaluations($p['lesson_id'])];
        $timetable = $this->timetable($p['course_id']);
        $state = self::hash([ClassSessionHqCorrection::version([$p['lesson_id']], [$p['course_id']], $plan === null ? [] : [(int) $plan->getKey()]), $timetable]);
        $balance = $this->balance($course, $plan);
        $teacher = $this->teacher($course, $from);
        $lastLog = (int) DB::table('schedule_change_log')->max('id');
        $moved = $this->mover->execute([
            'student_class_id' => $p['course_id'], 'old_date' => $from['date'], 'old_start_time' => $from['start'], 'new_date' => $to['date'],
            'start_time' => $to['start'], 'end_time' => $to['end'], 'ensure_schedule_exception' => true, 'subject' => $course->displaySubjectName(),
        ], $actorId);

        $written = $this->timetable($p['course_id']);
        $undo = ['lesson_id' => $p['lesson_id'], 'course_id' => $p['course_id'], 'campus_id' => $p['campus_id'], 'from' => $from, 'to' => $to,
            'original' => $original, 'balance' => $balance, 'timetable' => self::hash($written),
            'timetable_before' => array_filter($timetable, static fn (array $row, int $id): bool => ($written[$id] ?? null) !== $row, ARRAY_FILTER_USE_BOTH),
            'timetable_added' => array_keys(array_diff_key($written, $timetable)),
            'log_ids' => DB::table('schedule_change_log')->where('id', '>', $lastLog)->where('student_course_id', $p['course_id'])->orderBy('id')->pluck('id')->all()];
        // The mover also serves other screens. Whatever else it might do for one of them must never pass as a date correction.
        if ($moved['session_id'] !== $p['lesson_id'] || !$this->stands($undo) || $this->teacher($course, $to) !== $teacher) {
            throw new RuntimeException("Lesson {$p['lesson_id']}: the date correction did more than move the lesson; rolling back.");
        }

        return ['before' => ['time' => $from, 'lessons' => self::counts($balance)], 'after' => ['time' => $to, 'lessons' => self::counts($this->balance($course, $plan))],
            'evaluations' => count(array_filter($original['evaluations'], static fn (array $row): bool => $row['VoidedAt'] === null)), 'state' => $state, 'undo' => $undo];
    }

    /**
     * The corrected lesson is where the correction put it, with its evaluations, still unmarked and undebited, and no count moved.
     * @param array<string, mixed> $undo
     */
    public function stands(array $undo): bool
    {
        [$lesson, $course, $plan] = $this->lock($undo['campus_id'], $undo['course_id'], $undo['lesson_id']);
        $ids = static fn (array $rows): array => array_column($rows, 'id');
        $evaluations = $this->evaluations($undo['lesson_id']);

        return $lesson !== null && $course !== null && self::slot($lesson) === $undo['to'] && $this->untouched($lesson, $course) === null
            && $ids($evaluations) === $ids($undo['original']['evaluations'])
            && array_filter($evaluations, static fn (array $row): bool => $row['SessionDate'] !== $undo['to']['date']) === []
            && $this->balance($course, $plan) == $undo['balance'];
    }

    /**
     * Back to the wrong date it had: the lesson, its evaluation dates and the timetable rows as they were. Only while nothing used it since.
     * @param array<string, mixed> $undo what correct() returned
     * @return array{refused: string}|array{time: Slot}
     */
    public function undo(array $undo, int $actorId): array
    {
        [$lesson, $course, $plan] = $this->lock($undo['campus_id'], $undo['course_id'], $undo['lesson_id']);
        if ($lesson === null || $course === null || !$this->stands($undo) || self::hash($this->timetable($undo['course_id'])) !== $undo['timetable']) {
            return ['refused' => 'changed_since'];
        }
        $refused = $this->contract($course, $plan, $undo['campus_id'], $undo['to'], $undo['from'], back: true)
            ?? $this->target($lesson, $course, $undo['campus_id'], $undo['to'], $undo['from'], lock: true);
        if ($refused !== null) {
            return ['refused' => $refused];
        }

        $original = $undo['original']['lesson'];
        $lesson->fill(array_intersect_key($original, ['SessionDate' => 1, 'StartTime' => 1, 'EndTime' => 1]))->save();
        // The save recomputes this flag; the undo restores the value the row had.
        DB::table('ClassSession')->where('id', $undo['lesson_id'])->update(['IsContractException' => $original['IsContractException']]);
        foreach ($undo['original']['evaluations'] as $row) {
            DB::table('LearningRecord')->where('id', $row['id'])->update(array_intersect_key($row, ['SessionDate' => 1, 'StartTime' => 1, 'EndTime' => 1]));
        }
        DB::table('schedules')->where('student_course_id', $undo['course_id'])->whereIn('id', $undo['timetable_added'])->delete();
        foreach ($undo['timetable_before'] as $row) {
            DB::table('schedules')->updateOrInsert(['id' => $row['id']], $row);
        }
        foreach (ScheduleChangeLog::query()->whereKey($undo['log_ids'])->orderByDesc('id')->get() as $log) {
            ScheduleChangeLog::create(['from_date' => $log->to_date, 'from_time' => $log->to_time, 'to_date' => $log->from_date, 'to_time' => $log->from_time,
                'actor_id' => $actorId, 'reason' => 'restore', 'created_at' => now()] + $log->getAttributes());
        }
        if (array_diff_key(self::row('ClassSession', $undo['lesson_id']), ['updated_at' => 1]) != array_diff_key($original, ['updated_at' => 1])
            || $this->balance($course, $plan) != $undo['balance']) {
            throw new RuntimeException("Lesson {$undo['lesson_id']}: the undo did not restore the lesson; rolling back.");
        }

        return ['time' => $undo['from']];
    }

    /** Who moved it, as an audit row that must be written. The times are in the request and its receipts. */
    public static function audit(string $event, int $lessonId, int $campusId, int $actorId, string $requestId): void
    {
        SecurityAuditEvent::append($event, 'success', ['correlation_id' => $requestId, 'campus_id' => $campusId, 'actor_type' => 'user', 'actor_id' => $actorId,
            'subject_type' => 'class_session', 'subject_id' => $lessonId], ['reason_code' => 'lesson_date_correction', 'outcome' => 'success'], required: true);
    }

    /**
     * Student, contract, plan, lesson: the order the mover takes them in. The lesson must be this contract's, and the student this campus's.
     * @return array{0: ?ClassSession, 1: ?StudentClass, 2: ?CoursePackage}
     */
    private function lock(int $campusId, int $courseId, int $lessonId): array
    {
        $student = Student::query()->whereKey(DB::table('StudentClass')->where('ID', $courseId)->value('StudentID'))->where('CampusID', $campusId)->lockForUpdate()->first();
        $course = $student === null ? null : StudentClass::query()->whereKey($courseId)->where('StudentID', $student->getKey())->lockForUpdate()->first();
        if ($course === null) {
            return [null, null, null];
        }
        $plan = (int) $course->getAttribute('PackageID') > 0 ? CoursePackage::query()->whereKey($course->getAttribute('PackageID'))->lockForUpdate()->first() : null;

        return [ClassSession::query()->whereKey($lessonId)->where('StudentClassID', $courseId)->lockForUpdate()->first(), $course, $plan];
    }

    /** Booked, and nothing ever recorded it as held, debited or moved: a voided sign-in or a returned debit counts as a record. */
    private function untouched(ClassSession $lesson, StudentClass $course): ?string
    {
        $id = (int) $lesson->getKey();
        $has = static fn (string $table, string $column): bool => DB::table($table)->where($column, $id)->sharedLock()->exists();
        $evaluation = static fn (): \Illuminate\Database\Query\Builder => DB::table('LearningRecord')->where('ClassSessionID', $id)->sharedLock();

        return match (true) {
            strtolower(trim((string) $lesson->Status)) !== SessionStatus::SCHEDULED => 'lesson_not_scheduled',
            $has('StudentSingIn', 'ClassSessionID') => 'attendance_exists',
            $has('session_deduction_ledger', 'class_session_id'), $has('package_session_ledger', 'class_session_id'),
            $evaluation()->where('SessionDeducted', true)->exists() => 'debit_exists',
            $has('session_entitlement_transfers', 'class_session_id'), $has('class_session_reassignments', 'class_session_id') => 'lesson_transferred',
            $evaluation()->where('StudentClassID', '<>', $course->getKey())->exists() => 'evaluation_mismatch',
            ClassSessionDeleteGuard::referencedSessionIds([$id], exceptTables: self::STAY) !== [] => 'other_records_exist',
            default => null,
        };
    }

    /**
     * An open contract of this student that covers the new day, and no settled month on either side.
     * @param Slot $from
     * @param Slot $to
     * @param bool $back an undo returns to a date the contract already had
     */
    private function contract(StudentClass $course, ?CoursePackage $plan, int $campusId, array $from, array $to, bool $back = false): ?string
    {
        $day = static fn (string $column): string => substr((string) $course->getAttribute($column), 0, 10);
        $monthly = strtolower((string) ($course->getAttribute('ScheduleMode') ?? 'count')) !== 'count'
            || ($plan !== null && $plan->getAttribute('billing_mode') !== CoursePackage::BILLING_MODE_SESSION);
        $planId = (int) $course->getAttribute('PackageID');
        $planClosed = $planId > 0 && ($plan === null || !$plan->isOwnedBy((int) $course->getAttribute('StudentID'), $campusId)
            || (bool) $plan->getAttribute('stop') || (string) $plan->getAttribute('closed_reason') !== '');
        $campuses = [$campusId, $course->teachingCampusId()];

        return match (true) {
            (int) $course->getAttribute('Stop') !== 0, (string) $course->getAttribute('closed_reason') !== '', $course->isUsageSettlementLocked(), $planClosed => 'contract_closed',
            !$back && ($day('StartDate') === '' || $to['date'] < $day('StartDate') || ($day('EndDate') !== '' && $to['date'] > $day('EndDate'))) => 'outside_contract',
            $monthly && substr($from['date'], 0, 7) !== substr($to['date'], 0, 7) => 'other_billing_month',
            ClassSessionHqCorrection::monthLocked([], $campuses, $from['date']), ClassSessionHqCorrection::monthLocked([], $campuses, $to['date']) => 'month_locked',
            default => null,
        };
    }

    /**
     * Nobody else holds the slot. The booking guard answers for running contracts of this campus. For a day already over it only
     * reminds about another campus and skips contracts closed since, so those are read here and refused.
     * @param Slot $from
     * @param Slot $to
     */
    private function target(ClassSession $lesson, StudentClass $course, int $campusId, array $from, array $to, bool $lock): ?string
    {
        $studentId = (int) $course->getAttribute('StudentID');
        $teacher = $this->teacher($course, $from);
        if (ClassSessionContractReassigner::ruleForTeacher($course, $teacher) !== null) {
            return 'teacher_other_subject';
        }
        $others = DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')->where('cs.SessionDate', $to['date'])
            ->where('cs.id', '<>', $lesson->getKey())->whereRaw('SUBSTRING(cs.StartTime, 1, 5) < ? AND SUBSTRING(cs.EndTime, 1, 5) > ?', [$to['end'], $to['start']])
            ->get(['cs.Status', 'cs.StudentClassID', 'cs.StartTime', 'cs.EndTime', 'sc.StudentID', 'sc.TeacherID', 'sc.ClassType', 'sc.room_id', 'sc.Stop', 'sc.trial_target_class_type',
                DB::raw(StudentClass::teachingCampusSql() . ' as site')]);
        // Any lesson of the student there, a leave included: only a cancelled one leaves the slot free.
        if ($others->contains(static fn (object $row): bool => (int) $row->StudentID === $studentId
            && !in_array(strtolower((string) $row->Status), [SessionStatus::CANCELLED, SessionStatus::VOIDED], true))) {
            return 'student_conflict';
        }
        $site = $course->teachingCampusId();
        $types = array_column($this->guard->validateCourseOccurrence($course, $campusId, $to['date'], $to['start'], $to['end'], $lock,
            sourceOccurrence: ['date' => $from['date'], 'start_time' => $from['start']]), 'type');
        $elsewhere = array_filter($this->guard->otherCampusBusyIntervals($teacher, $site, $to['date'], $studentId),
            static fn (array $busy): bool => substr($busy[0], 0, 5) < $to['end'] && substr($busy[1], 0, 5) > $to['start']);
        if ($elsewhere !== [] || array_diff($types, ['room_capacity']) !== []) {
            return 'teacher_conflict';
        }
        $closed = $others->filter(static fn (object $row): bool => (int) $row->Stop === 1 && (int) $row->StudentID !== $studentId
            && !in_array(strtolower((string) $row->Status), SessionStatus::futureReservationExclusionStatuses(), true));

        return $this->closedContractConflict($closed, $course, $teacher, $to) ?? ($types === [] ? null : 'room_conflict');
    }

    /**
     * Lessons of contracts closed since, which the booking guard no longer reads, counted with the running ones by its own class-size rule.
     * @param \Illuminate\Support\Collection<int, \stdClass> $closed
     * @param Slot $to
     */
    private function closedContractConflict(\Illuminate\Support\Collection $closed, StudentClass $course, int $teacher, array $to): ?string
    {
        $room = (int) $course->getAttribute('room_id');
        $entries = [];
        $here = TeachingCampus::sameSiteIds($course->teachingCampusId());
        foreach ($closed as $row) {
            $taughtBy = SubstituteScheduleService::teacherForOccurrence((int) $row->StudentClassID, $to['date'], (int) $row->TeacherID, (string) $row->StartTime);
            if ($taughtBy === $teacher && !in_array((int) $row->site, $here, true)) {
                return 'teacher_conflict';
            }
            if ($taughtBy === $teacher) {
                $entries[] = ['source' => 'class_session', 'source_id' => (int) $row->StudentClassID, 'student_id' => (int) $row->StudentID, 'class_type' => (string) ($row->ClassType ?: 'one_on_one'),
                    'start_time' => substr((string) $row->StartTime, 0, 5), 'end_time' => substr((string) $row->EndTime, 0, 5), 'trial_target_class_type' => $row->trial_target_class_type];
            } elseif ($room > 0 && (int) $row->room_id === $room) {
                return 'room_conflict';
            }
        }
        if ($entries === []) {
            return null;
        }
        $running = array_filter($this->guard->buildTeacherDateOccupancyEntries($teacher, $course->teachingCampusId(), $to['date'], excludeStudentId: (int) $course->getAttribute('StudentID')),
            static fn (array $entry): bool => substr((string) $entry['start_time'], 0, 5) < $to['end'] && substr((string) $entry['end_time'], 0, 5) > $to['start']);
        $slot = ['day_of_week' => Carbon::parse($to['date'])->dayOfWeekIso, 'start_time' => $to['start'], 'end_time' => $to['end'], 'schedule_date' => $to['date']];
        $decision = $this->guard->teacherCapacityDecision((string) ($course->getAttribute('ClassType') ?: 'one_on_one'), $slot,
            $this->guard->withTrialTargets([...array_values($running), ...$entries]), $course->getAttribute('trial_target_class_type'));

        return $decision['allowed'] ? null : 'teacher_conflict';
    }

    /** @param Slot $slot */
    private function teacher(StudentClass $course, array $slot): int
    {
        return SubstituteScheduleService::teacherForOccurrence((int) $course->getKey(), $slot['date'], (int) $course->getAttribute('TeacherID'), $slot['start'], lock: true);
    }

    /** @return array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} */
    private function balance(StudentClass $course, ?CoursePackage $plan): array
    {
        return LessonBalance::stored([(int) $course->getKey()], $plan === null ? [] : [(int) $plan->getKey()]);
    }

    /**
     * What a screen shows: the shared plan's counts when the contract draws on one.
     * @param array{StudentClass: array<int, array<string, mixed>>, course_packages: array<int, array<string, mixed>>} $balance
     * @return Counts
     */
    private static function counts(array $balance): array
    {
        $plan = array_values($balance['course_packages'])[0] ?? null;
        $row = $plan ?? array_values($balance['StudentClass'])[0] ?? [];
        [$used, $remaining] = $plan !== null ? ['used_sessions', 'remaining_sessions'] : ['UsedSessions', 'RemainingSessions'];

        return ['used' => isset($row[$used]) ? (int) $row[$used] : null, 'remaining' => isset($row[$remaining]) ? (int) $row[$remaining] : null];
    }

    /** @return list<array<string, mixed>> */
    private function evaluations(int $lessonId): array
    {
        return array_values(DB::table('LearningRecord')->where('ClassSessionID', $lessonId)->orderBy('id')->sharedLock()
            ->get(['id', 'SessionDate', 'StartTime', 'EndTime', 'VoidedAt'])->map(static fn (object $row): array => (array) $row)->all());
    }

    /** The contract's timetable rows. @return array<int, array<string, mixed>> keyed by id */
    private function timetable(int $courseId): array
    {
        return DB::table('schedules')->where('student_course_id', $courseId)->orderBy('id')->lockForUpdate()->get()
            ->mapWithKeys(static fn (object $row): array => [(int) $row->id => (array) $row])->all();
    }

    /** @return array<string, mixed> */
    private static function row(string $table, int $id): array
    {
        return (array) DB::table($table)->where('id', $id)->sharedLock()->first();
    }

    /** @param array<int, mixed> $rows */
    private static function hash(array $rows): string
    {
        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** @return Slot */
    private static function slot(ClassSession $lesson): array
    {
        return ['date' => substr((string) $lesson->SessionDate, 0, 10), 'start' => substr((string) $lesson->StartTime, 0, 5), 'end' => substr((string) $lesson->EndTime, 0, 5)];
    }

    /** @param Slot $slot */
    private static function minutes(array $slot): int
    {
        return (int) Carbon::parse($slot['date'] . ' ' . $slot['start'])->diffInMinutes(Carbon::parse($slot['date'] . ' ' . $slot['end']), false);
    }
}
