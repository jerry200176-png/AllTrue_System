<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\StudentClass;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Contracts whose stored used-lesson counter disagrees with SessionDeductionService's recount: the one comparison behind
 * reconcile:nightly. A contract that is closed and ended more than 60 days ago is history (#6627): closed() reports it
 * and live() leaves it out. Read-only.
 */
final class SessionDeductionMismatches
{
    public const HISTORY_DAYS = 60;

    private const CHUNK = 500;

    /** @return array{checked: int, mismatches: list<array<string, mixed>>} running contracts (Stop = 0), history left out */
    public function live(int $threshold = 0): array
    {
        [$checked, $rows] = $this->compare(DB::table('StudentClass as sc')->where('sc.Stop', 0), $threshold);
        $history = array_column($this->historical($rows), 'student_class_id');

        return ['checked' => $checked, 'mismatches' => array_values(array_filter(
            $rows,
            static fn (array $row): bool => !in_array($row['student_class_id'], $history, true)
        ))];
    }

    /**
     * Closed contracts that differ: `settled` is history (each row with `ended_on`); `stopped_other` counts the stopped
     * ones that are not, because they ended within HISTORY_DAYS or have no end date. live() leaves those out as well
     * (it never read stopped contracts), so they are counted here and not lost. For one campus, a contract with another
     * student's evidence is left out: its recount moves with that student's lesson. The nightly job (null) keeps it.
     *
     * @return array{settled: list<array<string, mixed>>, stopped_other: int}
     */
    public function closed(?int $campusId = null, int $threshold = 0): array
    {
        $query = DB::table('StudentClass as sc')->where(static fn ($q) => $q->where('sc.Stop', 1)
            ->orWhereNotNull('sc.settlement_locked_at')->orWhereIn('sc.closed_reason', StudentClass::USAGE_LOCK_CLOSURES));
        if ($campusId !== null) {
            $query->join('Student as s', 's.id', '=', 'sc.StudentID')->where('s.CampusID', $campusId);
        }

        $rows = $this->compare($query, $threshold)[1];
        if ($campusId !== null) {
            $foreign = self::foreignEvidence($campusId)['contracts'];
            $rows = array_values(array_filter($rows, static fn (array $row): bool => !isset($foreign[(int) $row['student_class_id']])));
        }
        $settled = $this->historical($rows);
        $stopped = StudentClass::query()->whereIn('ID', array_diff(array_column($rows, 'student_class_id'), array_column($settled, 'student_class_id')))
            ->where('Stop', 1)->count();

        return ['settled' => $settled, 'stopped_other' => $stopped];
    }

    /**
     * Contracts and lessons touched by a sign-in, evaluation or debit whose owners are not one student. A record has up to
     * three: the student written on it, its contract's and its lesson's; any two that are known and differ make the link
     * foreign, with or without a lesson. A recount follows such a record, so a result shown to one campus would tell the
     * other student's state. Only ownership is read here, never a status, void or date, so this answer does not move with it.
     * `$lessonId` asks about that one lesson only.
     *
     * @return array{contracts: array<int, true>, lessons: array<int, true>} by id; a side is included when it is in the campus
     */
    public static function foreignEvidence(?int $campusId, ?int $lessonId = null): array
    {
        $out = ['contracts' => [], 'lessons' => []];
        foreach ([['StudentSingIn', 'StudentClassID', 'ClassSessionID', 'e.StudentID'], ['LearningRecord', 'StudentClassID', 'ClassSessionID', 'e.StudentID'],
            ['session_deduction_ledger', 'student_class_id', 'class_session_id', 'NULL']] as [$table, $contract, $lesson, $person]) {
            foreach (['record_sc', 'lesson_sc'] as $side) {
                // A missing owner is NULL and never "differs"; 0 is no student.
                $links = DB::table("{$table} as e")->leftJoin('ClassSession as cs', 'cs.id', '=', "e.{$lesson}")
                    ->leftJoin('StudentClass as record_sc', 'record_sc.ID', '=', "e.{$contract}")
                    ->leftJoin('StudentClass as lesson_sc', 'lesson_sc.ID', '=', 'cs.StudentClassID')
                    ->join('Student as s', 's.id', '=', "{$side}.StudentID")
                    ->whereRaw("(record_sc.StudentID <> lesson_sc.StudentID OR NULLIF({$person}, 0) <> record_sc.StudentID OR NULLIF({$person}, 0) <> lesson_sc.StudentID)")
                    ->when($campusId !== null && $campusId > 0, static fn ($q) => $q->where('s.CampusID', $campusId))
                    ->when($lessonId !== null, static fn ($q) => $q->where("e.{$lesson}", $lessonId))
                    ->distinct()->get(["{$side}.ID as contract_id", 'cs.id as lesson_id']);
                foreach ($links as $link) {
                    $out['contracts'][(int) $link->contract_id] = true;
                    if ($link->lesson_id !== null) {
                        $out['lessons'][(int) $link->lesson_id] = true;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The rows whose contract is closed (stopped or usage-locked) and whose end, the later of its EndDate and its last
     * held lesson, is more than HISTORY_DAYS ago. A contract with neither date is not called history.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function historical(array $rows): array
    {
        $cutoff = Carbon::today()->subDays(self::HISTORY_DAYS)->toDateString();
        $out = [];
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $ids = array_column($chunk, 'student_class_id');
            $courses = StudentClass::query()->whereIn('ID', $ids)->get(['ID', 'Stop', 'EndDate', 'closed_reason', 'settlement_locked_at'])->keyBy('ID');
            $lastLesson = ClassSession::query()->whereIn('StudentClassID', $ids)->whereIn('Status', ClassSession::HELD_STATUSES)
                ->groupBy('StudentClassID')->selectRaw('StudentClassID, MAX(SessionDate) as d')->pluck('d', 'StudentClassID');
            foreach ($chunk as $row) {
                $course = $courses->get($row['student_class_id']);
                $endedOn = max(substr((string) $course?->EndDate, 0, 10), substr((string) ($lastLesson[$row['student_class_id']] ?? ''), 0, 10));
                if ($course !== null && ((int) $course->Stop === 1 || $course->isUsageSettlementLocked()) && $endedOn !== '' && $endedOn < $cutoff) {
                    $out[] = $row + ['ended_on' => $endedOn];
                }
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: list<array<string, mixed>>} contracts compared, and the ones that differ */
    private function compare(Builder $contracts, int $threshold): array
    {
        $checked = 0;
        $mismatches = [];
        $contracts->select('sc.ID', 'sc.StudentID', 'sc.SubjectID', 'sc.UsedSessions', 'sc.SessionCount')
            ->chunkById(self::CHUNK, function ($courses) use (&$checked, &$mismatches, $threshold): void {
                $checked += $courses->count();
                $diagnostics = SessionDeductionService::batchExpectedUsedSessionDiagnostics($courses->pluck('ID')->all());
                foreach ($courses as $c) {
                    $diagnostic = $diagnostics[$c->ID] ?? [];
                    // Cancelled/voided lessons are expressed via Status, so the held list already leaves them out.
                    $actual = (int) ($diagnostic['class_session_used'] ?? 0);
                    $expected = (int) ($diagnostic['expected_used'] ?? 0);
                    $recorded = (int) ($c->UsedSessions ?? 0);
                    $sourceDiff = (int) ($diagnostic['cancelled_usage_artifacts'] ?? 0) > 0
                        ? abs($actual - (int) ($diagnostic['ledger_used'] ?? 0))
                        : 0;
                    $diff = max(abs($expected - $recorded), $sourceDiff);
                    // A source conflict with no count difference belongs to the non-attendance artifact sweep, not this
                    // numeric count report: the panel would show a misleading "差異 0" row.
                    if ($diff > $threshold) {
                        $mismatches[] = [
                            'student_class_id' => $c->ID,
                            'student_id' => $c->StudentID,
                            'subject_id' => $c->SubjectID,
                            'session_count' => $c->SessionCount,
                            'recorded_used' => $recorded,
                            'expected_used' => $expected,
                            'actual_attended' => $actual,
                            'diff' => $diff,
                            'category' => $this->classifyMismatch($recorded, $diagnostic),
                        ];
                    }
                }
            }, 'sc.ID', 'ID');

        return [$checked, $mismatches];
    }

    /** @param array<string,mixed> $diagnostic */
    private function classifyMismatch(int $recorded, array $diagnostic): string
    {
        $expected = (int) ($diagnostic['expected_used'] ?? 0);
        $sessionCount = (int) ($diagnostic['session_count'] ?? 0);

        if ((int) ($diagnostic['cancelled_usage_artifacts'] ?? 0) > 0) {
            return 'source_conflict';
        }

        // SessionDeductionService only converts minutes for count-mode courses
        // with a purchase cap, so the minute check cannot explain any other row.
        if (
            (bool) ($diagnostic['has_partial'] ?? false)
            && (bool) ($diagnostic['is_session_mode'] ?? false)
            && $sessionCount > 0
        ) {
            return 'partial_minutes';
        }

        if (
            (bool) ($diagnostic['is_session_mode'] ?? false)
            && $sessionCount > 0
            && (int) ($diagnostic['uncapped_used'] ?? 0) > $sessionCount
        ) {
            return 'contract_cap';
        }

        if ($recorded > $expected) {
            return 'counter_overstated';
        }

        if ((int) ($diagnostic['ledger_used'] ?? 0) > (int) ($diagnostic['observed_used'] ?? 0)) {
            return 'ledger_ahead';
        }

        return 'attendance_ahead';
    }
}
