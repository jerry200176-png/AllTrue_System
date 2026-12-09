<?php

namespace App\Console\Commands;

use App\Services\SubstituteScheduleService;
use App\Support\AttendanceStatus;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * #5776 Phase 4: Read-only before/after dry-run comparison for part-time payroll attribution
 * (billing campus Student.CampusID vs teaching campus COALESCE(StudentClass.teaching_campus_id, Student.CampusID)).
 * Mirrors FinanceController::parttimePayrollRecords() payee resolution, conflicting-payee exclusion,
 * part-time teacher eligibility, and existing locked/paid snapshot pinning.
 */
class CompareTeachingCampusPayroll extends Command
{
    protected $signature = 'payroll:compare-teaching-campus
        {--month= : Target month YYYY-MM (defaults to current Taipei month)}
        {--json : Output machine-readable JSON}';

    protected $description = 'Read-only dry-run comparing part-time payroll sessions by billing campus vs teaching campus (#5776 Phase 4)';

    public function handle(): int
    {
        $month = (string) ($this->option('month') ?: Carbon::now(config('app.timezone'))->format('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->error("Invalid --month format: {$month} (expected YYYY-MM)");

            return self::FAILURE;
        }

        $startDate = Carbon::createFromFormat('!Y-m', $month, config('app.timezone'))->startOfMonth()->toDateString();
        $endDate = Carbon::createFromFormat('!Y-m', $month, config('app.timezone'))->endOfMonth()->toDateString();

        $partTimeTeacherIds = array_flip(
            DB::table('User')
                ->where('employment_type', 'part_time')
                ->whereIn('type', ['T', 'D'])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all()
        );

        $rows = DB::table('ClassSession as cs')
            ->join('StudentSingIn as si', 'si.ClassSessionID', '=', 'cs.id')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereNull('si.VoidedAt')
            ->whereIn('si.Status', AttendanceStatus::payableCodes())
            ->where('cs.Status', '!=', 'cancelled')
            ->whereBetween('cs.SessionDate', [$startDate, $endDate])
            // Trial lessons are paid like regular lessons (Founder 2026-12-08), same as FinanceController::parttimeBaseQuery.
            ->select([
                'cs.id as class_session_id',
                'cs.StudentClassID as student_class_id',
                'cs.SessionDate as session_date',
                'cs.StartTime as start_time',
                'si.id as student_sign_in_id',
                'si.TeacherID as sign_in_teacher_id',
                'sc.TeacherID as contract_teacher_id',
                'st.CampusID as billing_campus_id',
                'sc.teaching_campus_id',
            ])
            ->orderBy('si.id')
            ->get();

        // Mirror FinanceController::parttimePayrollRecords(): resolve effective payee per sign-in,
        // drop sessions with conflicting payees, and keep only part-time teachers.
        $eligibleSessions = $rows
            ->map(function (object $row): object {
                $row->resolved_teacher_id = $this->resolvePayeeTeacherId($row);

                return $row;
            })
            ->groupBy('class_session_id')
            ->filter(fn ($lesson) => $lesson->pluck('resolved_teacher_id')->unique()->count() === 1)
            ->map(fn ($lesson) => $lesson->last())
            ->filter(fn ($row) => isset($partTimeTeacherIds[(int) $row->resolved_teacher_id]))
            ->values();

        // Preserve immutable locked/paid run attribution when comparing post-change draft ownership.
        $eligibleIds = $eligibleSessions->pluck('class_session_id')->map(fn ($id) => (int) $id)->all();
        $lockedCampusBySession = $eligibleIds === []
            ? []
            : DB::table('payroll_run_lines as prl')
                ->join('payroll_runs as pr', 'pr.id', '=', 'prl.run_id')
                ->whereIn('prl.class_session_id', $eligibleIds)
                ->whereIn('pr.status', ['locked', 'paid'])
                ->pluck('pr.branch_id', 'prl.class_session_id')
                ->map(fn ($branchId) => (int) $branchId)
                ->all();

        $beforeByCampus = [];
        $afterByCampus = [];
        $movedSessions = 0;
        $lockedPinnedSessions = 0;

        foreach ($eligibleSessions as $row) {
            $sessionId = (int) $row->class_session_id;
            $billing = (int) $row->billing_campus_id;
            $teaching = (int) ($row->teaching_campus_id ?: $billing);
            $effectiveAfter = $lockedCampusBySession[$sessionId] ?? $teaching;
            if (isset($lockedCampusBySession[$sessionId]) && $lockedCampusBySession[$sessionId] !== $teaching) {
                $lockedPinnedSessions++;
            }
            $beforeByCampus[$billing] = ($beforeByCampus[$billing] ?? 0) + 1;
            $afterByCampus[$effectiveAfter] = ($afterByCampus[$effectiveAfter] ?? 0) + 1;
            if ($effectiveAfter !== $billing) {
                $movedSessions++;
            }
        }

        $campuses = array_values(array_unique(array_merge(array_keys($beforeByCampus), array_keys($afterByCampus))));
        sort($campuses);

        $diff = [];
        foreach ($campuses as $campusId) {
            $before = $beforeByCampus[$campusId] ?? 0;
            $after = $afterByCampus[$campusId] ?? 0;
            $diff[] = [
                'campus_id' => $campusId,
                'before_billing_sessions' => $before,
                'after_teaching_sessions' => $after,
                'delta_sessions' => $after - $before,
            ];
        }

        $report = [
            'month' => $month,
            'total_sessions' => $eligibleSessions->count(),
            'moved_sessions' => $movedSessions,
            'locked_pinned_sessions' => $lockedPinnedSessions,
            'campuses' => $diff,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info("=== Dry-run payroll comparison ({$month}): total={$report['total_sessions']}, moved={$movedSessions}, locked_pinned={$lockedPinnedSessions} ===");
        foreach ($diff as $item) {
            $this->line(sprintf(
                'campus=%d before=%d after=%d delta=%+d',
                $item['campus_id'],
                $item['before_billing_sessions'],
                $item['after_teaching_sessions'],
                $item['delta_sessions']
            ));
        }

        return self::SUCCESS;
    }

    private function resolvePayeeTeacherId(object $row): int
    {
        $v2 = SubstituteScheduleService::occurrence((int) $row->student_class_id, $row->session_date, $row->start_time);
        if ($v2 !== null) {
            return $v2[0];
        }

        $sub = SubstituteScheduleService::resolveSubstituteUserId(
            (int) $row->student_class_id,
            $row->session_date,
            $row->start_time
        );
        if ($sub !== null) {
            return $sub;
        }

        $signInTeacherId = (int) ($row->sign_in_teacher_id ?? 0);
        if ($signInTeacherId > 0) {
            return $signInTeacherId;
        }

        return (int) ($row->contract_teacher_id ?? 0);
    }
}
