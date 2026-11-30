<?php

namespace App\Console\Commands;

use App\Support\AttendanceStatus;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * #5776 Phase 4: Read-only before/after dry-run comparison for part-time payroll attribution
 * (billing campus Student.CampusID vs teaching campus COALESCE(StudentClass.teaching_campus_id, Student.CampusID)).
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

        $rows = DB::table('ClassSession as cs')
            ->join('StudentSingIn as si', 'si.ClassSessionID', '=', 'cs.id')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->whereNull('si.VoidedAt')
            ->whereIn('si.Status', AttendanceStatus::payableCodes())
            ->where('cs.Status', '!=', 'cancelled')
            ->whereBetween('cs.SessionDate', [$startDate, $endDate])
            ->where(fn ($q) => $q->where('sc.ClassType', '!=', 'trial')->orWhereNull('sc.ClassType'))
            ->select([
                'cs.id as class_session_id',
                'sc.ID as student_class_id',
                'st.CampusID as billing_campus_id',
                'sc.teaching_campus_id',
            ])
            ->distinct()
            ->get();

        $beforeByCampus = [];
        $afterByCampus = [];
        $movedSessions = 0;

        foreach ($rows as $row) {
            $billing = (int) $row->billing_campus_id;
            $teaching = (int) ($row->teaching_campus_id ?: $billing);
            $beforeByCampus[$billing] = ($beforeByCampus[$billing] ?? 0) + 1;
            $afterByCampus[$teaching] = ($afterByCampus[$teaching] ?? 0) + 1;
            if ($teaching !== $billing) {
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
            'total_sessions' => $rows->count(),
            'moved_sessions' => $movedSessions,
            'campuses' => $diff,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->info("=== Dry-run payroll comparison ({$month}): total={$report['total_sessions']}, moved={$movedSessions} ===");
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
}
