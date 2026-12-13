<?php

namespace App\Services\Scheduling;

use App\Models\ClassSession;
use App\Models\StudentClass;
use App\Services\SessionDeductionService;
use App\Services\TeacherClassCalendar;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * #6188 / #4991 S1. Compare active, standalone, fixed-length one-on-one contracts
 * with the lessons they already owe or hold. A short contract can be completely
 * normal (manual booking or a rolling horizon). Report the split, never auto-fill.
 */
final class ContractScheduleCensus
{
    private const BATCH = 100;
    private const MAX_ROWS_PER_BATCH = 12000;

    public function __construct(
        private ScheduleCommitmentClassifier $classifier,
        private CommitmentOccurrenceExpander $expander,
    ) {}

    /** @return array<string,int|bool> */
    public function run(int $limit = 20000, int $seconds = 60): array
    {
        $today = Carbon::today('Asia/Taipei');
        $deadline = microtime(true) + max(0, $seconds);
        $counts = [
            'checked' => 0, 'over' => 0, 'balanced' => 0, 'under' => 0,
            'excess_lessons' => 0, 'unfilled_lessons' => 0,
            'under_manual' => 0, 'under_with_next' => 0, 'under_dormant' => 0,
            'under_no_next_28d' => 0, 'under_outside_window' => 0, 'under_unconfirmed' => 0,
            'actual_duration' => 0, 'fractional_minutes' => 0, 'invalid' => 0,
        ];
        $after = 0;
        $truncated = false;
        do {
            $take = max(0, min($limit, self::BATCH));
            // Read a contract, calendar and ledger together. Release the snapshot
            // after each page so a long census does not retain a full-run snapshot.
            $after = DB::transaction(function () use ($after, $take, $deadline, $today, &$counts, &$truncated) {
                return $this->page($after, $take, $deadline, $today, $counts, $truncated);
            });
            $limit -= $take;
        } while ($after !== null);

        return $counts + [
            'mismatch_count' => $counts['over'] + $counts['under'],
            'unevaluated' => $counts['actual_duration'] + $counts['fractional_minutes'] + $counts['invalid'],
            'truncated' => $truncated,
        ];
    }

    /**
     * @param array<string,int> $counts
     * @return int|null Last ID when there is another page.
     */
    private function page(int $after, int $take, float $deadline, Carbon $today, array &$counts, bool &$truncated): ?int
    {
        $page = StudentClass::query()->from('StudentClass as sc')
            ->leftJoin('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.ID', '>', $after)
            ->where('sc.ScheduleMode', 'count')->where('sc.ClassType', 'one_on_one')
            ->where('sc.SessionCount', '>', 0)
            ->where(fn ($q) => $q->whereNull('sc.Stop')->orWhere('sc.Stop', 0))
            ->where(fn ($q) => $q->whereNull('sc.PackageID')->orWhere('sc.PackageID', 0))
            ->whereNull('sc.settlement_locked_at')
            ->orderBy('sc.ID')->limit($take + 1)
            ->get([
                'sc.ID', 'sc.SubjectID', 'sc.TeacherID', 's.CampusID', 'sc.ScheduleMode',
                'sc.StartDate', 'sc.EndDate', 'sc.closed_reason', 'sc.scheduling_policy',
                'sc.SessionCount', 'sc.SessionDuration', 'sc.deduction_basis',
                'sc.week', 'sc.time', 'sc.week1', 'sc.time1', 'sc.week2', 'sc.time2',
                'sc.week3', 'sc.time3', 'sc.week4', 'sc.time4', 'sc.week5', 'sc.time5',
                'sc.week6', 'sc.time6',
            ]);
        if ($page->isEmpty()) return null;
        if (!$take || microtime(true) >= $deadline) {
            $truncated = true;
            return null;
        }
        $batch = $page->take($take);
        $courses = $batch->reject(fn (StudentClass $course) => $course->isUsageSettlementLocked());
        if (!$this->measure($courses, $today, $counts)) {
            $truncated = true;
            return null;
        }

        return $page->count() > $take ? (int) $batch->last()->ID : null;
    }

    /**
     * @param Collection<int,StudentClass> $courses
     * @param array<string,int> $counts
     */
    private function measure(Collection $courses, Carbon $today, array &$counts): bool
    {
        $units = [];
        foreach ($courses as $course) {
            if ($course->isActualDurationBasis()) {
                $counts['actual_duration']++;
                continue;
            }
            $units[(int) $course->ID] = SessionDeductionService::billingStandardMinutes($course);
        }
        $ids = array_keys($units);
        if (!$ids) return true;
        $history = ClassSession::query()->whereIn('StudentClassID', $ids)
            ->whereNotIn('Status', [SessionStatus::CANCELLED, SessionStatus::VOIDED])
            ->orderByDesc('SessionDate')->orderByDesc('id')
            ->limit(self::MAX_ROWS_PER_BATCH + 1)
            ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status']);
        if ($history->count() > self::MAX_ROWS_PER_BATCH) return false;

        $usage = ContractScheduleQuota::split($history);
        $recorded = $usage['recorded']->countBy('StudentClassID');
        $unrecorded = $usage['unrecorded']->groupBy('StudentClassID');
        $byCourse = $history->groupBy('StudentClassID');
        // Use the same minute as the calendar's repair path. Aggregate in SQL so a
        // long history cannot materialize thousands of virtual ClassSessions here.
        $pending = TeacherClassCalendar::missingDatedBookings()->whereIn('d.student_course_id', $ids)
            ->select('d.student_course_id', 'd.schedule_date')->selectRaw('LEFT(d.start_time, 5) AS minute_key')
            ->distinct();
        $bookings = DB::query()->fromSub($pending, 'pending')->groupBy('student_course_id')
            ->selectRaw('student_course_id, COUNT(*) AS slots, MAX(schedule_date) AS last_date')
            ->get()->keyBy('student_course_id');
        $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics($ids);
        $minutes = SessionDeductionService::batchUsageMinutes($units);

        foreach ($courses as $course) {
            $id = (int) $course->ID;
            if (!isset($units[$id])) continue;
            $net = $minutes[$id]['net'];
            if (!isset($diagnostics[$id]) || $net < 0) {
                $counts['invalid']++;
                continue;
            }
            if ($minutes[$id]['fractional']) {
                $counts['fractional_minutes']++;
                continue;
            }
            $used = $diagnostics[$id];
            $held = $unrecorded[$id] ?? collect();
            $reserved = $held->count() + (int) ($bookings[$id]->slots ?? 0);
            $taken = ContractScheduleQuota::occupied(
                (int) ($recorded[$id] ?? 0), $reserved, max($used['expected_used'], $used['uncapped_used']),
                $net, $units[$id]
            );
            $delta = $taken - (int) $course->SessionCount;
            $counts['checked']++;
            if ($delta > 0) {
                $counts['over']++;
                $counts['excess_lessons'] += $delta;
            } elseif ($delta < 0) {
                $counts['under']++;
                $counts['unfilled_lessons'] += -$delta;
                $recent = ($byCourse[$id] ?? collect())->take(6)->all();
                // As in ForwardSessionGenerator, any upcoming active row prevents a gap.
                // Rescheduled and pending-leave rows are not necessarily unrecorded.
                $last = max((string) ($recent[0]->SessionDate ?? ''), (string) ($bookings[$id]->last_date ?? ''));
                $counts[$this->classifyTail($course, $recent, $last, $today)]++;
            } else {
                $counts['balanced']++;
            }
        }

        return true;
    }

    /**
     * The existing forward generator only considers a contract without upcoming
     * sessions. This breakdown identifies possible gaps, never a right to book.
     *
     * @param array<int,ClassSession> $recent
     */
    private function classifyTail(StudentClass $course, array $recent, string $lastActive, Carbon $today): string
    {
        if ($course->scheduling_policy === 'manual_occurrence') return 'under_manual';
        if ($lastActive >= $today->toDateString()) return 'under_with_next';

        $rule = $this->classifier->classify($course, $recent, $today);
        if ($rule['classification'] !== CommitmentReasonCodes::CLASS_EXPLICIT) return 'under_unconfirmed';
        if ($rule['dormant_signal']) return 'under_dormant';
        $slots = $this->expander->expand(
            $rule['contract_slots'], $today, $today->copy()->addDays(28),
            $course->StartDate ? Carbon::parse($course->StartDate, 'Asia/Taipei') : null,
            $course->EndDate ? Carbon::parse($course->EndDate, 'Asia/Taipei') : null,
        );

        return $slots ? 'under_no_next_28d' : 'under_outside_window';
    }
}
