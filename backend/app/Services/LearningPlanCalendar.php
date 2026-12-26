<?php

namespace App\Services;

use App\Models\Student;
use App\Models\StudentLearningPlan;
use App\Support\SessionStatus;
use Illuminate\Support\Facades\DB;

/**
 * Scheduling inputs for one student's already-authorized plans.
 * No persistent cache. Scope every date to the plan that owns it.
 *
 * @phpstan-type Exam array{sequence: int, label: string, start_date: string, academic_year: int, semester: int}
 * @phpstan-type Calendar array{exams: list<Exam>, dates: list<string>, has_sessions: bool}
 */
final class LearningPlanCalendar
{
    public function __construct(private StudentExamPeriodResolver $exams)
    {
    }

    /**
     * Two reads at most, including archived plans with overlapping windows.
     * @param array<int, StudentLearningPlan> $plans
     * @return array<int, Calendar> keyed by plan id
     */
    public function forPlans(Student $student, array $plans): array
    {
        if (!$plans) {
            return [];
        }

        $first = $last = null;
        foreach ($plans as $plan) {
            if ((int) $plan->student_id !== (int) $student->id || (int) $plan->campus_id !== (int) $student->CampusID) {
                throw new \LogicException('Plan outside student scope');
            }
            $first = $first === null || $plan->plan_start->lt($first) ? $plan->plan_start : $first;
            $last = $last === null || $plan->plan_end->gt($last) ? $plan->plan_end : $last;
        }

        $exams = $this->exams->forRange($student, $first, $last)->map(fn ($p) => [
            'sequence' => (int) $p->seq, 'label' => (string) $p->label, 'start_date' => $p->start_date->toDateString(),
            'academic_year' => (int) $p->academic_year, 'semester' => (int) $p->semester,
        ])->all();
        $calendars = [];
        foreach ($plans as $plan) {
            $start = $plan->plan_start->toDateString();
            $end = $plan->plan_end->toDateString();
            $calendars[$plan->id] = [
                'exams' => array_values(array_filter($exams, static fn (array $exam): bool =>
                    $exam['start_date'] >= $start && $exam['start_date'] <= $end)),
                'dates' => [],
                'has_sessions' => false,
            ];
        }

        [$effectiveSql, $bindings] = ClassSessionIndexReadService::effectiveStatusSelect();
        // Keep non-teachable rows as evidence that the course has a timetable.
        // A fully cancelled timetable must still report the missing lessons.
        $rows = DB::table('student_learning_plans as p')
            ->join('StudentClass as sc', 'sc.ID', '=', 'p.student_class_id')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc.ID')
            ->leftJoin('StudentSingIn as si', function ($join): void {
                $join->on('si.ClassSessionID', '=', 'cs.id')
                    ->whereRaw(ClassSessionIndexReadService::LATEST_SIGN_IN_SQL);
            })
            ->whereIn('p.id', array_keys($calendars))
            ->where('p.campus_id', $student->CampusID)->whereColumn('st.CampusID', 'p.campus_id')
            ->where('p.student_id', $student->id)->whereColumn('sc.StudentID', 'p.student_id')
            ->whereColumn('cs.SessionDate', '>=', 'p.plan_start')
            ->whereColumn('cs.SessionDate', '<=', 'p.plan_end')
            ->select(['p.id as plan_id', 'cs.SessionDate', 'cs.EndTime'])
            ->selectRaw($effectiveSql, $bindings)
            ->selectRaw('('.ClassSessionIndexReadService::HIDE_STOPPED_SCHEDULED_SQL
                .' AND (cs.SubjectID IS NULL OR cs.SubjectID = sc.SubjectID)) AS eligible')
            ->orderBy('cs.SessionDate')->orderBy('cs.StartTime')->get();

        $now = now()->format('Y-m-d H:i:s');
        foreach ($rows as $row) {
            $id = (int) $row->plan_id;
            $calendars[$id]['has_sessions'] = true;
            $date = substr((string) $row->SessionDate, 0, 10);
            // An ended lesson nobody confirmed is still to be checked. It is never a slot for unfinished units.
            if ($row->eligible && $date.' '.$row->EndTime > $now
                && strtolower((string) $row->effective_status) === SessionStatus::SCHEDULED) {
                // Two distinct sessions on the same day are two slots.
                $calendars[$id]['dates'][] = $date;
            }
        }

        return $calendars;
    }
}
