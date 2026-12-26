<?php

namespace App\Services;

use App\Exceptions\SlotOccupiedException;
use App\Models\ClassSession;
use App\Models\StudentClass;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * #6665: one student cannot have been in two lessons at the same time. The only definition of "two held lessons in the
 * same slot": the ClassSession save guard, GET admin/data-checks and the nightly check all read overlaps().
 *
 * Any contract of the student counts, stopped or not. Two subjects of one group plan that start together are one lesson
 * (FR-003, PackageDeductionService::groupSlot), so they are not an overlap; members of a per-lesson plan are.
 */
final class HeldClassSessionOverlap
{
    public const RULE = 'student_two_held_lessons_same_slot';

    /**
     * Refuses a lesson that is becoming held (new, newly marked, or a held lesson moved to another time) while another held
     * lesson of the student overlaps it, and a held lesson's move that makes a new overlap. Runs inside ClassSession::save()'s transaction.
     */
    public function assertFree(ClassSession $session): void
    {
        $conflict = match (true) {
            !self::isHeld($session->getAttribute('Status')) => null,
            $this->becomesHeld($session) => $this->conflict($session),
            $session->isDirty('StudentClassID') => $this->moveConflict($session, (int) $session->getRawOriginal('StudentClassID'), (int) $session->getAttribute('StudentClassID')),
            default => null,
        };
        if ($conflict !== null) {
            throw $conflict;
        }
    }

    /**
     * What saving this lesson as held would throw, or null. The student row is locked first and the lessons are read with a
     * locking read, so of two requests at once the second sees what the first committed. Call inside a transaction.
     */
    public function conflict(ClassSession $session): ?SlotOccupiedException
    {
        return $this->conflictOn($session, $session->preloadedStudentClass() ?? self::course((int) $session->getAttribute('StudentClassID')));
    }

    /**
     * What moving this held lesson to another contract would throw, or null: only an overlap it does not have on its present
     * contract. So a duplicate that exists today can still be moved to where it belongs, but one subject of a group plan's
     * shared slot cannot leave the plan and become a second lesson. For movers that write past the model. Call inside a transaction.
     */
    public function moveConflict(ClassSession $session, int $fromCourseId, int $toCourseId): ?SlotOccupiedException
    {
        if (!self::isHeld($session->getAttribute('Status'))) {
            return null;
        }
        [$from, $to] = [self::course($fromCourseId), self::course($toCourseId)];

        return $this->conflictOn($session, $to, $from);
    }

    /** The first held lesson overlapping this one on `$course`, leaving out those that overlap it on `$movedFrom` already. */
    private function conflictOn(ClassSession $session, ?StudentClass $course, ?StudentClass $movedFrom = null): ?SlotOccupiedException
    {
        $studentId = (int) $course?->getAttribute('StudentID');
        $date = self::date($session->getAttribute('SessionDate'));
        if ($course === null || $studentId <= 0 || $date === '') {
            return null;
        }
        DB::table('Student')->where('id', $studentId)->lockForUpdate()->value('id');
        $on = static fn (StudentClass $contract): Builder => self::overlaps(DB::query()->selectRaw(
            '? AS lesson_id, ? AS student_id, CAST(? AS DATE) AS lesson_date, ? AS start_hm, ? AS end_hm, ' . self::groupPlanSql('?') . ' AS group_plan_id',
            [$session->exists ? (int) $session->getKey() : 0, (int) $contract->getAttribute('StudentID'), $date, self::hm($session->getAttribute('StartTime')),
                self::hm($session->getAttribute('EndTime')), (int) $contract->getAttribute('PackageID')]
        ))->whereColumn('cs.id', '<>', 'mine.lesson_id')->orderBy('cs.id')->sharedLock();
        $already = $movedFrom === null ? [] : $on($movedFrom)->pluck('cs.id')->all();
        $other = $on($course)->whereNotIn('cs.id', $already)
            ->first(['cs.id', 'cs.StudentClassID', 'cs.Status', 'cs.StartTime', 'cs.EndTime', 'sc.TeacherID']);

        return $other === null ? null : SlotOccupiedException::fromHeldLesson((int) $course->getKey(), $date, self::hm($other->StartTime),
            self::hm($other->EndTime), (int) $other->id, (string) $other->Status, (int) $other->StudentClassID, $this->teacherName($other),
            leavesGroupSlot: $movedFrom !== null && (int) $movedFrom->getAttribute('StudentID') === $studentId);
    }

    private static function course(int $id): ?StudentClass
    {
        return StudentClass::query()->whereKey($id)->first(['ID', 'StudentID', 'PackageID']);
    }

    /** Every overlapping pair once, `mine` being the older lesson; one campus's students, one older lesson, or everyone. */
    public function pairs(?int $campusId = null, ?int $lessonId = null): Builder
    {
        $mine = DB::table('ClassSession as a')->join('StudentClass as ac', 'ac.ID', '=', 'a.StudentClassID')
            ->whereIn('a.Status', ClassSession::HELD_STATUSES)
            ->when($lessonId !== null, static fn ($q) => $q->where('a.id', $lessonId))
            ->when($campusId !== null, static fn ($q) => $q->join('Student as s', 's.id', '=', 'ac.StudentID')->where('s.CampusID', $campusId))
            ->selectRaw('a.id AS lesson_id, a.StudentClassID AS student_class_id, ac.StudentID AS student_id, a.SessionDate AS lesson_date, '
                . 'SUBSTRING(a.StartTime, 1, 5) AS start_hm, SUBSTRING(a.EndTime, 1, 5) AS end_hm, ' . self::groupPlanSql('ac.PackageID') . ' AS group_plan_id');

        return self::overlaps($mine)->whereColumn('cs.id', '>', 'mine.lesson_id');
    }

    /** @return array{count: int, rows: list<array<string, int|string>>} ids only, oldest lesson first */
    public function rows(int $campusId, int $limit): array
    {
        $rows = [];
        foreach ($this->pairs($campusId)->orderBy('mine.lesson_date')->orderBy('mine.lesson_id')->orderBy('cs.id')->limit($limit)
            ->get(['mine.lesson_id', 'cs.id as other_id', 'mine.student_class_id', 'cs.StudentClassID as other_class_id', 'mine.student_id', 'mine.lesson_date']) as $row) {
            $rows[] = [
                'class_session_id' => (int) $row->lesson_id,
                'other_class_session_id' => (int) $row->other_id,
                'student_class_id' => (int) $row->student_class_id,
                'other_student_class_id' => (int) $row->other_class_id,
                'student_id' => (int) $row->student_id,
                'lesson_date' => self::date($row->lesson_date),
            ];
        }

        return ['count' => $this->pairs($campusId)->count(), 'rows' => $rows];
    }

    /** @return array{mismatch_count: int, unevaluated: int, truncated: bool} the nightly census: a count only */
    public function run(): array
    {
        return ['mismatch_count' => $this->pairs()->count(), 'unevaluated' => 0, 'truncated' => false];
    }

    /**
     * Held lessons `cs` of the same student that overlap each row of `$mine` (lesson_id, student_id, lesson_date, start_hm,
     * end_hm, group_plan_id). HH:MM on both sides: swipe lessons store seconds.
     */
    private static function overlaps(Builder $mine): Builder
    {
        return DB::query()->fromSub($mine, 'mine')
            ->join('StudentClass as sc', 'sc.StudentID', '=', 'mine.student_id')
            ->join('ClassSession as cs', static fn ($j) => $j->on('cs.StudentClassID', '=', 'sc.ID')->on('cs.SessionDate', '=', 'mine.lesson_date'))
            ->whereIn('cs.Status', ClassSession::HELD_STATUSES)
            ->whereRaw('SUBSTRING(cs.StartTime, 1, 5) < mine.end_hm')
            ->whereRaw('SUBSTRING(cs.EndTime, 1, 5) > mine.start_hm')
            ->whereRaw('(mine.group_plan_id IS NULL OR COALESCE(sc.PackageID, 0) <> mine.group_plan_id OR SUBSTRING(cs.StartTime, 1, 5) <> mine.start_hm)');
    }

    /** The plan's id when it is a group plan, else NULL. A subquery, so the guard's locking read leaves plan rows unlocked. */
    private static function groupPlanSql(string $planId): string
    {
        return "(SELECT gp.id FROM course_packages gp WHERE gp.id = {$planId} AND gp.class_type IN ('"
            . implode("','", SharedPackagePlanningService::GROUP_CLASS_TYPES) . "'))";
    }

    /** A held lesson that only changes its held status, note or contract is not a new one; assertFree() judges a move by itself. */
    private function becomesHeld(ClassSession $session): bool
    {
        return !$session->exists || !self::isHeld($session->getRawOriginal('Status'))
            || self::date($session->getAttribute('SessionDate')) !== self::date($session->getRawOriginal('SessionDate'))
            || self::hm($session->getAttribute('StartTime')) !== self::hm($session->getRawOriginal('StartTime'))
            || self::hm($session->getAttribute('EndTime')) !== self::hm($session->getRawOriginal('EndTime'));
    }

    /** Who taught it: the live sign-in's teacher (a substitute included), else the contract's. */
    private function teacherName(object $lesson): ?string
    {
        $taught = DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->whereNull('VoidedAt')->where('TeacherID', '>', 0)
            ->orderBy('id')->value('TeacherID');
        $name = trim((string) DB::table('User')->where('id', (int) ($taught ?? $lesson->TeacherID))->value('Name'));

        return $name === '' ? null : $name;
    }

    private static function isHeld(mixed $status): bool
    {
        return in_array(strtolower(trim((string) $status)), ClassSession::HELD_STATUSES, true);
    }

    private static function date(mixed $value): string
    {
        return substr((string) $value, 0, 10);
    }

    private static function hm(mixed $value): string
    {
        return substr(trim((string) $value), 0, 5);
    }
}
