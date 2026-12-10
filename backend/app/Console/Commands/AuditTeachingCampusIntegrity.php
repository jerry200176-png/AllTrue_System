<?php

namespace App\Console\Commands;

use App\Support\TeachingCampus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #5776 Phase 5 (Design R4): Read-only nightly integrity check for cross-campus teaching invariants:
 *   1. Active courses whose teaching_campus_id is no longer a configured partner of Student.CampusID
 *   2. Active courses whose room's campus disagrees with the effective teaching campus
 *   3. Active partner-taught courses whose contract teacher is not bound to teaching_campus_id
 *   4. ClassSession rows locked into more than one branch's PayrollRun (double-paid across campuses)
 */
class AuditTeachingCampusIntegrity extends Command
{
    protected $signature = 'teaching-campus:audit
        {--json : Output machine-readable JSON}
        {--fail-on-findings : Exit non-zero if any invariant violation is found}';

    protected $description = 'Read-only nightly integrity audit for cross-campus teaching invariants (#5776 Phase 5)';

    public function handle(): int
    {
        $unpartneredCourseIds = [];
        $partnerSet = [];
        foreach (TeachingCampus::pairs() as [$a, $b]) {
            $partnerSet["{$a}:{$b}"] = true;
            $partnerSet["{$b}:{$a}"] = true;
        }
        $partnerRows = DB::table('StudentClass as sc')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotNull('sc.teaching_campus_id')
            ->get(['sc.ID', 'st.CampusID as billing', 'sc.teaching_campus_id as teaching']);
        foreach ($partnerRows as $row) {
            $b = (int) $row->billing;
            $t = (int) $row->teaching;
            if ($b !== $t && !isset($partnerSet["{$b}:{$t}"])) {
                $unpartneredCourseIds[] = (int) $row->ID;
            }
        }

        $roomMismatchCourseIds = DB::table('StudentClass as sc')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->join('rooms as r', 'r.id', '=', 'sc.room_id')
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotNull('sc.room_id')
            ->whereRaw('r.campus_id != COALESCE(sc.teaching_campus_id, st.CampusID)')
            ->get(['sc.ID', 'r.campus_id as room_campus', DB::raw('COALESCE(sc.teaching_campus_id, st.CampusID) as location')])
            // #5855: campuses of one site share rooms, so a same-site room is no mismatch.
            ->reject(fn ($row) => in_array((int) $row->room_campus, \App\Support\TeachingCampus::sameSiteIds((int) $row->location), true))
            ->map(fn ($row) => (int) $row->ID)
            ->values()
            ->all();

        $unboundTeacherCourseIds = DB::table('StudentClass as sc')
            ->where(fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->whereNotNull('sc.teaching_campus_id')
            ->where('sc.TeacherID', '>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))
                    ->from('UserCampus as uc')
                    ->whereColumn('uc.UserID', 'sc.TeacherID')
                    ->whereColumn('uc.CampusID', 'sc.teaching_campus_id');
            })
            ->pluck('sc.ID')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $doublePayrollSessionIds = [];
        if (Schema::hasTable('payroll_run_lines') && Schema::hasTable('payroll_runs')) {
            $doublePayrollSessionIds = DB::table('payroll_run_lines as l')
                ->join('payroll_runs as pr', 'pr.id', '=', 'l.run_id')
                ->whereIn('pr.status', ['locked', 'paid'])
                ->whereNotNull('l.class_session_id')
                ->groupBy('l.class_session_id')
                ->havingRaw('COUNT(DISTINCT pr.branch_id) > 1')
                ->pluck('l.class_session_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();
        }

        $totalFindings = count($unpartneredCourseIds)
            + count($roomMismatchCourseIds)
            + count($unboundTeacherCourseIds)
            + count($doublePayrollSessionIds);

        $report = [
            'ok' => $totalFindings === 0,
            'total_findings' => $totalFindings,
            'unpartnered_courses' => ['count' => count($unpartneredCourseIds), 'ids' => $unpartneredCourseIds],
            'room_campus_mismatch' => ['count' => count($roomMismatchCourseIds), 'ids' => $roomMismatchCourseIds],
            'teacher_unbound_at_teaching_campus' => ['count' => count($unboundTeacherCourseIds), 'ids' => $unboundTeacherCourseIds],
            'double_payroll_sessions' => ['count' => count($doublePayrollSessionIds), 'ids' => $doublePayrollSessionIds],
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_UNESCAPED_UNICODE));
        } else {
            $this->info(sprintf(
                'teaching-campus:audit total=%d unpartnered=%d room_mismatch=%d teacher_unbound=%d double_payroll=%d',
                $totalFindings,
                count($unpartneredCourseIds),
                count($roomMismatchCourseIds),
                count($unboundTeacherCourseIds),
                count($doublePayrollSessionIds)
            ));
        }

        return ($this->option('fail-on-findings') && $totalFindings > 0) ? self::FAILURE : self::SUCCESS;
    }
}
