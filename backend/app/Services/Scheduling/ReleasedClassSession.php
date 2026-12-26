<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\ScheduleAuditLog;
use App\Models\StudentClass;
use App\Services\ManualSessionBookingService;
use App\Support\SessionStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * #6686: a lesson a person cancelled is released: it goes back to the contract unplanned, and only a person books it again.
 * The cancellation's audit row carries the mark (`source`), next to LessonNotHeld's own; LessonNotHeld::flag() answers
 * "do not refill" for both, so every automatic planner reads one flag. Cancellations without a mark (all older ones, and
 * those the system makes) keep being refilled.
 */
final class ReleasedClassSession
{
    public const SOURCE = 'released';
    /** What StudentClassController::addSession() writes in the note of a lesson a person adds. */
    private const ADDED_BY_HAND = ['系統加課', '系統補登加課'];

    /**
     * Marks the cancellation that was just saved. A cancelled leave is not marked: its make-up lesson already took its place.
     * Nor is one that leaves nothing to refill (a duplicate, or one lesson too many): holding a lesson back for it would
     * plan one too few after a renewal.
     */
    public static function mark(StudentClass $course, ClassSession $session): void
    {
        $audit = ScheduleAuditLog::query()->where('session_id', $session->getKey())->where('action_type', 'update')->latest('id')->first();
        if ($audit === null || !$audit->recordsRestorableCancellation() || !self::wouldRefill($course)) {
            return;
        }
        $audit->update(['new_data' => ['source' => self::SOURCE] + (array) $audit->getAttribute('new_data')]);
    }

    private static function wouldRefill(StudentClass $course): bool
    {
        $pool = ContractSessionSchedule::sharedPoolUnplanned($course);
        if ($pool !== null) {
            return $pool > 0;
        }
        $rows = ClassSession::query()->where('StudentClassID', $course->getKey())->get();
        $room = ContractScheduleQuota::roomForNewLessons([$course], $rows)[(int) $course->getKey()] ?? null;

        return ($room ?? (int) $course->SessionCount - ContractScheduleQuota::purchasedRows($rows)->count()) > 0;
    }

    /**
     * The marked lessons a person has already booked again: each lesson added by hand after a cancellation, on the same
     * contract or shared plan and still on the calendar, takes the place of one.
     *
     * @param array<int, int> $marks lesson id => id of the audit row that carries its mark
     * @return list<int> lesson ids that hold nothing back any more
     */
    public static function rebooked(array $marks): array
    {
        if ($marks === []) {
            return [];
        }
        $lessons = static fn (): Builder => DB::table('ClassSession as cs')->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID');
        // One contract, or one student's courses in the same plan.
        $owner = static fn (object $row): string => (int) $row->PackageID > 0 ? "plan {$row->PackageID} {$row->StudentID}" : "course {$row->ID}";
        $released = $lessons()->whereIn('cs.id', array_keys($marks))->get(['cs.id', 'sc.ID', 'sc.PackageID', 'sc.StudentID']);
        $courses = $released->pluck('ID')->unique()->all();
        $plans = $released->pluck('PackageID')->filter(static fn ($id): bool => (int) $id > 0)->unique()->all();
        $added = $lessons()->join('schedule_audit_logs as log', 'log.session_id', '=', 'cs.id')
            ->where(static fn (Builder $q) => $q->whereIn('sc.ID', $courses)
                ->when($plans !== [], static fn (Builder $or) => $or->orWhereIn('sc.PackageID', $plans)))
            ->where('cs.Status', '<>', SessionStatus::CANCELLED)
            ->where('log.action_type', 'create')->where('log.id', '>', min($marks))
            ->where(static function (Builder $q): void {
                foreach (self::ADDED_BY_HAND as $note) {
                    $q->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(log.new_data, '$.Note')) LIKE ?", ["%{$note}%"]);
                }
                // Booked lesson by lesson, one at a time or as a plan's batch.
                $q->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(log.new_data, '$.source')) = ?", [ManualSessionBookingService::POLICY]);
            })->orderBy('log.id')->get(['log.id as log', 'cs.id as lesson', 'sc.ID', 'sc.PackageID', 'sc.StudentID'])->unique('lesson');

        $open = $released->sortBy(static fn (object $row): int => $marks[(int) $row->id])->values()->all();
        $rebooked = [];
        foreach ($added as $lesson) {
            foreach ($open as $i => $row) {
                if ($marks[(int) $row->id] < (int) $lesson->log && $owner($row) === $owner($lesson)) {
                    $rebooked[] = (int) $row->id;
                    unset($open[$i]);
                    break;
                }
            }
        }

        return $rebooked;
    }

    /** Whether a person still has a released lesson of this contract, or of its plan, to book. */
    public static function awaitsBooking(StudentClass $course): bool
    {
        $courses = (int) $course->PackageID > 0
            ? StudentClass::query()->where('PackageID', $course->PackageID)->where('StudentID', $course->StudentID)->pluck('ID')->all()
            : [$course->getKey()];

        return LessonNotHeld::rowsOf(array_values(array_map('intval', $courses)))
            ->contains(static fn (ClassSession $row): bool => $row->released);
    }
}
