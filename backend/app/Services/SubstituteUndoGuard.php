<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/** Undo is a new scheduling decision. Check both the receipt and the slot under the writer locks. */
final class SubstituteUndoGuard
{
    public function __construct(private readonly ScheduleGuardService $guard) {}

    public static function context(StudentClass $course, ClassSession $lesson, int $scheduleId, int $anchorId): string
    {
        return hash('sha256', json_encode([
            $scheduleId, $anchorId, (int) $lesson->id, (string) $lesson->Status, (int) $course->ID, (int) $course->StudentID,
            (int) $course->TeacherID, (int) $course->SubjectID, (int) $course->PackageID, (int) $course->Stop,
            (int) $course->room_id, (int) $course->teaching_campus_id, $course->ClassType, $course->trial_target_class_type,
        ], JSON_THROW_ON_ERROR));
    }

    /** Match the substitute writer's order before locking the lesson and the notification. */
    public function lockCourse(StudentClass $expected, int $teacher): ?StudentClass
    {
        if (DB::transactionLevel() < 1) throw new \LogicException('Substitute undo requires a transaction.');
        if ($teacher > 0) {
            DB::table('User')->where('id', $teacher)->lockForUpdate()->get(['id']);
        }
        if ($expected->room_id) {
            DB::table('rooms')->where('id', $expected->room_id)->lockForUpdate()->get(['id']);
        }
        $course = StudentClass::query()->whereKey($expected->ID)->lockForUpdate()->first();
        if (!$course || (int) $course->room_id !== (int) $expected->room_id || (int) $course->StudentID !== (int) $expected->StudentID) {
            return null;
        }
        if ($course->PackageID) {
            DB::table('course_packages')->where('id', $course->PackageID)->lockForUpdate()->get(['id']);
        }

        return $course;
    }

    /**
     * @param array<string,mixed> $receipt
     */
    public function matches(StudentClass $course, ClassSession $lesson, array $receipt, int $campus, bool $versioned): bool
    {
        $student = (int) $course->StudentID;
        $teacher = (int) $course->TeacherID;
        $receiptTeacher = filter_var($receipt['old_teacher_id'] ?? null, FILTER_VALIDATE_INT);
        $newTeacher = (int) ($receipt['new_teacher_id'] ?? 0);
        $date = Carbon::parse($lesson->SessionDate)->toDateString();
        $start = substr((string) $lesson->StartTime, 0, 5);
        $end = substr((string) $lesson->EndTime, 0, 5);
        if ((int) DB::table('Student')->where('id', $student)->sharedLock()->value('CampusID') !== $campus
            || (int) $lesson->StudentClassID !== (int) $course->ID || $teacher < 0
            || $receiptTeacher !== $teacher || ($teacher === 0 && $newTeacher <= 0)) {
            return false;
        }

        $assigned = OccurrenceAssignmentService::lockSingleAssignment($lesson);
        $hasRevision = isset($receipt['substitution_revision']);
        if ($hasRevision && (($receipt['substitution_context'] ?? null) !== self::context($course, $lesson, (int) $assigned?->id, (int) $assigned?->original_schedule_id)
            || (int) ($receipt['student_id'] ?? 0) !== $student
            || (int) ($receipt['student_class_id'] ?? 0) !== (int) $course->ID)) {
            return false;
        }
        // Older teacher-only undo keeps the current time even after a move. A versioned undo,
        // or ANY undo capable of moving the lesson, must match the exact slot on its receipt.
        $exact = $versioned || ($receipt['operation_type'] ?? '') === 'substitute_with_reschedule';
        if ($exact && $assigned && (substr((string) $assigned->end_time, 0, 5) !== $end
            || (int) $assigned->teacher_id !== $newTeacher)) {
            return false;
        }
        if ($exact && (($receipt['session_date'] ?? null) !== $date
            || substr((string) ($receipt['start_time'] ?? ''), 0, 5) !== $start
            || substr((string) ($receipt['end_time'] ?? ''), 0, 5) !== $end)) {
            return false;
        }
        $effective = SubstituteScheduleService::teacherForOccurrence((int) $course->ID, $date, $teacher, $start, true);
        // A historical teacher-only receipt can already point back to the original assessment author.
        if ($effective !== $newTeacher && ($hasRevision || $exact || $teacher === 0 || $effective !== $teacher)) {
            return false;
        }

        return true;
    }

    /** A trial can join an existing one-on-one, but a new one-on-one cannot join a trial. */
    public function originalTrial(StudentClass $course, ClassSession $lesson): ?string
    {
        if ($course->ClassType !== 'one_on_one' || (int) $course->TeacherID <= 0) return null;
        $teacher = (int) $course->TeacherID;
        $date = Carbon::parse($lesson->SessionDate)->toDateString();
        $start = substr((string) $lesson->StartTime, 0, 5);
        $end = substr((string) $lesson->EndTime, 0, 5);
        if (Carbon::parse($date.' '.$end)->lte(now())) return null;
        $site = $course->teachingCampusId();
        $entries = $this->guard->buildTeacherDateOccupancyEntries($teacher, $site, $date,
            excludeStudentId: (int) $course->StudentID, lock: true);
        $overlaps = array_values(array_filter($entries, static fn ($row) => $row['start_time'] < $end && $row['end_time'] > $start));
        if (count($overlaps) !== 1 || $overlaps[0]['class_type'] !== 'trial' || (int) $overlaps[0]['student_id'] <= 0) {
            return null;
        }

        // Bind the exact occupants and slot without putting another student's details in the notification.
        $slot = json_encode([(int) $lesson->id, $teacher, $site, $date, $start, $end, $overlaps[0]], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $slot, (string) config('app.key'));
    }

    /** @param array{date:string,start:string,end:string}|null $restore */
    public function available(StudentClass $course, ClassSession $lesson, ?array $restore, ?string $originalTrial): bool
    {
        $student = (int) $course->StudentID;
        $teacher = (int) $course->TeacherID;
        $slot = $restore ?? [
            'date' => Carbon::parse($lesson->SessionDate)->toDateString(),
            'start' => substr((string) $lesson->StartTime, 0, 5),
            'end' => substr((string) $lesson->EndTime, 0, 5),
        ];
        if (Carbon::parse($slot['date'].' '.$slot['end'])->lte(now())) return true;
        if ($restore && $this->guard->studentOverlapConflict($course, $slot['date'], $slot['start'], $slot['end'], [(int) $lesson->id], true)) {
            return false;
        }
        $site = $course->teachingCampusId();
        if ($site <= 0) return false;

        $conflicts = $this->guard->validateScheduleOccurrence([
            'teacher_id' => $teacher, 'class_type' => (string) ($course->ClassType ?: 'one_on_one'),
            'trial_target_class_type' => $course->trial_target_class_type, 'room_id' => $course->room_id ?: null,
            'branch_id' => $site, 'schedule_date' => $slot['date'],
            'start_time' => $slot['start'], 'end_time' => $slot['end'], 'exclude_student_id' => $student,
        ], true, allowUnassignedRoom: $restore !== null);
        if (!$conflicts) return true;

        // Only an unchanged trial can explain this one conflict. Room and cross-campus checks still apply.
        return $restore === null && $originalTrial !== null && count($conflicts) === 1
            && $conflicts[0]['type'] === 'teacher_capacity'
            && $originalTrial === $this->originalTrial($course, $lesson);
    }
}
