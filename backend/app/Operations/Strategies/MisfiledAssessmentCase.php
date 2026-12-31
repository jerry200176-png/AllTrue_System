<?php

namespace App\Operations\Strategies;

use App\Models\LearningRecord;
use App\Models\StudentClass;
use App\Services\Scheduling\ClassSessionHqCorrection;
use App\Services\SubstituteScheduleService;
use App\Support\LearningRecordMutableOwnership;
use DomainException;
use Illuminate\Support\Facades\DB;

/** The private case fixes both slots and both teachers. A preview never returns any assessment text. */
final class MisfiledAssessmentCase
{
    public const FIELDS = [...LearningRecord::BODY_FIELDS, ...LearningRecord::LOOP_FIELDS];
    private const EMPTY = ['', '（評量表）', '（系統自動核准）', '（系統補登加課）', '（系統補登/扣除堂數）', '（系統補登）', '補登／納入科目數'];

    /** @param array<string,mixed> $manifest */
    public function __construct(public readonly int $campus, private readonly array $manifest)
    {
    }

    public function course(): int
    {
        return $this->manifest['course'];
    }

    /** @return array{from: LearningRecord, to: LearningRecord, version: string, protected: string} */
    public function read(bool $before, bool $lock): array
    {
        $m = $this->manifest;
        self::check(substr($m['from']['date'], 0, 7) === substr($m['to']['date'], 0, 7), 'cross_month');
        $lessons = [$m['from']['lesson'], $m['to']['lesson']];
        $ids = [$m['from']['record'], $m['to']['record']];
        $course = StudentClass::whereKey($m['course'])->when($lock, fn ($q) => $q->lockForUpdate())->first();
        self::check($course && (int) $course->StudentID === $m['student'] && (int) $course->SubjectID === $m['subject']
            && (int) $course->TeacherID === $m['from']['teacher'] && !$course->Stop && !$course->PackageID
            && !$course->teaching_campus_id && !$course->settlement_locked_at && !$course->isTerminalMoneyClosure()
            && $course->ScheduleMode === 'count' && (int) $course->UsedSessions === $m['used']
            && (int) $course->RemainingSessions === 0 && (int) $course->SessionCount === $m['used'], 'course_changed');
        $campus = DB::table('Student')->where('id', $m['student'])->sharedLock()->value('CampusID');
        self::check((int) $campus === $this->campus, 'campus_changed');
        $sessions = DB::table('ClassSession')->whereIn('id', $lessons)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        $records = LearningRecord::whereIn('ClassSessionID', $lessons)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get()->keyBy('id');
        self::check($sessions->count() === 2 && $records->count() === 2, 'pair_changed');
        self::check(!ClassSessionHqCorrection::monthLocked($lessons, [$this->campus], $m['from']['date'])
            && !DB::table('payroll_run_lines')->whereIn('class_session_id', $lessons)->sharedLock()->exists(), 'settlement_exists');
        self::check(!DB::table('LearningRecord')->whereIn('CheckOfRecordID', $ids)->sharedLock()->exists(), 'linked_followup');
        foreach (['learning_record_teacher_comments', 'learning_record_feedbacks', 'feedback_push_log'] as $table) {
            self::check(!DB::table($table)->whereIn('learning_record_id', $ids)->sharedLock()->exists(), 'discussion_or_push_exists');
        }
        foreach (['from', 'to'] as $key) {
            $s = $m[$key];
            $lesson = $sessions->get($s['lesson']);
            $lr = $records->get($s['record']);
            self::check($lesson && $lr && (int) $lesson->StudentClassID === $m['course'] && $lesson->Status === 'attended'
                && (int) $lr->StudentClassID === $m['course'] && (int) $lr->ClassSessionID === $s['lesson']
                && (!$lr->StudentID || (int) $lr->StudentID === $m['student']) && !$lr->VoidedAt
                && !$lr->ExcludeFromSubjectCount && (bool) $lr->SessionDeducted === ($key === 'to'), 'pair_changed');
            foreach (['SessionDate' => 'date', 'StartTime' => 'start', 'EndTime' => 'end'] as $column => $value) {
                self::check($lesson->{$column} === $s[$value] && $lr->getRawOriginal($column) === $s[$value], 'slot_changed');
            }
            foreach (['ReviewNote', ...LearningRecord::CHECK_LINK_FIELDS, 'CheckResult'] as $column) {
                self::check(trim((string) $lr->getRawOriginal($column)) === '', 'linked_review');
            }
            self::check(DB::table('UserCampus')->where('CampusID', $this->campus)
                ->where('UserID', $s['teacher'])->where('Approved', 1)->sharedLock()->exists(), 'teacher_scope_changed');
            self::check(SubstituteScheduleService::teacherForOccurrence($m['course'], $s['date'],
                $m['from']['teacher'], $s['start'], $lock) === $s['teacher'], 'teacher_changed');
            $this->checkAttendance($s);
        }

        $schedule = $this->scheduleVersion();
        $from = $records->get($ids[0]);
        $to = $records->get($ids[1]);
        self::check((int) $to->TeacherID === $m['to']['teacher'] && $from->Status === 'pending'
            && !$from->ApprovedBy && !$from->ApprovedAt && !$from->CreatedByUserID, 'authorship_changed');
        if ($before) {
            self::check($from->getRawOriginal('updated_at') === $m['from']['record_changed']
                && $to->getRawOriginal('updated_at') === $m['to']['record_changed'], 'record_changed');
            self::check((int) $from->TeacherID === $m['to']['teacher'] && LearningRecordMutableOwnership::isFilledByTeacher($from)
                && substr((string) $from->getRawOriginal('created_at'), 0, 10) === $m['to']['date'], 'source_changed');
            self::check($to->Status === 'approved' && $to->ApprovedAt && (int) $to->ApprovedBy > 0
                && (int) $to->ApprovedBy === (int) $to->CreatedByUserID && $this->blank($to), 'destination_not_blank');
        } else {
            self::check($to->Status === 'pending' && !$to->ApprovedBy && !$to->ApprovedAt
                && (int) $from->TeacherID === $m['from']['teacher'] && $this->blank($from)
                && LearningRecordMutableOwnership::isFilledByTeacher($to), 'invalid_result');
        }
        $protected = hash('sha256', json_encode([$schedule, $course->getAttributes(), ...array_map(
            fn (int $id) => ClassSessionHqCorrection::chargeState($id), $lessons,
        )], JSON_THROW_ON_ERROR));
        $version = hash('sha256', $schedule.ClassSessionHqCorrection::version($lessons, [$m['course']], []));

        return compact('from', 'to', 'version', 'protected');
    }

    /** Check the whole pair, including any new descendant or extra row on either day. */
    private function scheduleVersion(): string
    {
        $m = $this->manifest;
        $from = $m['from'];
        $to = $m['to'];
        $pair = SubstituteScheduleService::livePairForCorrection($m['course'], $to['date'], $to['start'], $to['teacher']);
        self::check($pair && !$pair['moved'] && $pair['campus'] === $this->campus
            && $pair['anchor'] === $m['anchor_schedule'] && $pair['substitute'] === $m['substitute_schedule'], 'schedule_changed');
        $rows = SubstituteScheduleService::relatedRowsForCorrection([$m['course']], [$from['date'], $to['date']],
            [$pair['anchor'], $pair['substitute']], true);
        self::check(count($rows) === 2 && isset($rows[$pair['anchor']], $rows[$pair['substitute']]), 'schedule_changed');
        foreach ([$pair['anchor'] => $from['teacher'], $pair['substitute'] => $to['teacher']] as $id => $teacher) {
            $s = $rows[$id];
            self::check((int) $s['teacher_id'] === $teacher && (int) $s['student_id'] === $m['student']
                && $s['schedule_date'] === $to['date'] && (int) $s['branch_id'] === $this->campus
                && substr($s['start_time'], 0, 5) === substr($to['start'], 0, 5)
                && substr($s['end_time'], 0, 5) === substr($to['end'], 0, 5), 'schedule_changed');
        }

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    /** @param array<string,mixed> $s */
    private function checkAttendance(array $s): void
    {
        $m = $this->manifest;
        $marks = DB::table('StudentSingIn')->where('ClassSessionID', $s['lesson'])
            ->whereNull('VoidedAt')->sharedLock()->get();
        $mark = $marks->first();
        self::check($marks->count() === 1 && $mark && (int) $mark->id === $s['sign_in'] && $mark->Status === 'present'
            && (int) $mark->TeacherID === $m['from']['teacher'] && (int) $mark->CampusID === $this->campus
            && (int) $mark->StudentClassID === $m['course'] && (int) $mark->StudentID === $m['student']
            && (int) $mark->SubjectID === $m['subject'] && (int) $mark->SessionDeducted === 1
            && $mark->SignInDT === $s['date'].' '.$s['start'] && $mark->SignOutDT === $s['date'].' '.$s['end'], 'attendance_changed');
        $ledger = DB::table('session_deduction_ledger')->where('class_session_id', $s['lesson'])->sharedLock()->get();
        self::check($ledger->every(fn ($e) => (int) $e->student_class_id === $m['course']
            && in_array($e->event_type, ['deduct', 'reverse'], true))
            && $ledger->sum(fn ($e) => $e->event_type === 'deduct' ? 1 : -1) === 1, 'ledger_changed');
    }

    private function blank(LearningRecord $record): bool
    {
        // A system prefix followed by free text is not an empty placeholder. Zero is a score, not an empty value.
        foreach (self::FIELDS as $field) {
            $value = trim((string) $record->getRawOriginal($field));
            if ($field === 'Content' ? !in_array($value, self::EMPTY, true) : $value !== '') {
                return false;
            }
        }

        return true;
    }

    public static function check(bool $ok, string $error): void
    {
        if (!$ok) {
            throw new DomainException($error);
        }
    }
}
