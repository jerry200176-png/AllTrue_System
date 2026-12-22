<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ScopesLearningPlanAccess;
use App\Models\ClassSession;
use App\Models\CurriculumTemplate;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentPlanUnit;
use App\Services\ClassSessionIndexReadService;
use App\Services\LearningPlanScheduler;
use App\Services\StudentExamPeriodResolver;
use App\Services\TeacherScopeService;
use App\Support\SessionStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 學生學習計畫 API (#4970 step 4a). Campus-scoped; archive, never delete. Units are copied from a template and
 * dated by LearningPlanScheduler from the exam periods inside the plan range (any term).
 * Reads: director, super_admin, a teacher for courses visible to them (StudentClass::visibleToTeacher).
 * Writes: director, super_admin, a teacher only for courses they own (TeacherID), not as substitute/makeup.
 */
class StudentLearningPlanController extends Controller
{
    use ScopesLearningPlanAccess;

    private const DATE = ['date_format:Y-m-d'];

    public function __construct(private StudentExamPeriodResolver $exams)
    {
    }

    public function index(Request $request, Student $student): JsonResponse
    {
        if (!$this->campusAllowed($request, (int) $student->CampusID)) {
            return $this->forbidden();
        }
        $q = StudentLearningPlan::query()->where('campus_id', $student->CampusID)->where('student_id', $student->id)
            ->whereExists(function ($query) use ($student): void {
                $query->selectRaw('1')->from('StudentClass as current_course')
                    ->join('Student as enrolled', 'enrolled.id', '=', 'current_course.StudentID')
                    ->whereColumn('current_course.ID', 'student_learning_plans.student_class_id')
                    ->where('current_course.StudentID', $student->id)->where('enrolled.CampusID', $student->CampusID);
            });
        if ($this->teacherId($request) !== null) {
            $visible = StudentClass::query()->where('StudentID', $student->id)->visibleToTeacher($this->teacherId($request))
                ->pluck('ID')->map(fn ($id) => (int) $id)->all();
            if ($visible === []) {
                return $this->forbidden();
            }
            $q->whereIn('student_class_id', $visible);
        }
        $request->validate(['status' => ['sometimes', Rule::in(StudentLearningPlan::STATUSES)]]);
        if ($request->filled('status')) {
            $q->where('status', (string) $request->input('status'));
        } else {
            $q->whereIn('status', ['draft', 'active']);
        }

        // Use the same course subject as the timeline, including plans with no evaluations yet.
        $q->addSelect(['course_subject' => DB::table('StudentClass as course')
            ->join('Subject as subject', 'subject.id', '=', 'course.SubjectID')
            ->where('course.StudentID', $student->id)
            ->whereColumn('course.ID', 'student_learning_plans.student_class_id')
            ->select('subject.Subject_Name')]);

        $scoresBySubject = $this->latestExamScoresBySubject($student);

        $plans = $q->with('units')->orderByDesc('id')->get()->map(function (StudentLearningPlan $plan) use ($student, $scoresBySubject) {
            $data = $this->present($plan, $student);
            $normalizedSubject = null;
            if ($data['course_subject'] ?? null) {
                $normalizedSubject = TeacherScopeService::normalizeSubjectName((string) $data['course_subject']);
                $data['course_subject'] = $normalizedSubject;
            }
            $data['latest_exam_score'] = $normalizedSubject !== null ? ($scoresBySubject[$normalizedSubject] ?? null) : null;

            return $data;
        });

        return response()->json([
            'data' => $plans->all(),
            'can_assign_study_task' => $this->studentWritable($request, $student),
        ]);
    }

    public function store(Request $request, Student $student): JsonResponse
    {
        if (!$this->campusAllowed($request, (int) $student->CampusID)) {
            return $this->forbidden();
        }
        $data = $request->validate([
            'student_class_id' => ['required', 'integer', 'min:1'], 'template_id' => ['required', 'integer', 'min:1'],
            'plan_start' => ['required', ...self::DATE], 'plan_end' => ['nullable', ...self::DATE, 'after_or_equal:plan_start'],
            'title' => ['nullable', 'string', 'max:120'],
        ]);
        // The student's own course; campus was checked on the student (StudentClass.by1 is a class-type code, not a campus).
        $course = StudentClass::query()->where('ID', $data['student_class_id'])->where('StudentID', $student->id)->first();
        if ($course === null) {
            return response()->json(['message' => '找不到這位學生的這門課'], 422);
        }
        if (!$this->courseWritable($request, (int) $course->ID)) {
            return $this->forbidden();
        }
        $start = $this->day($data['plan_start']);
        $end = isset($data['plan_end']) ? $this->day($data['plan_end']) : $start->copy()->addWeeks(18);

        $error = DB::transaction(function () use ($request, $student, $course, $data, $start, $end) {
            [$current, $locked] = $this->lockOwnership($request, (int) $student->id, (int) $student->CampusID, (int) $course->ID);
            if ((int) $locked->Stop !== 0) {
                return '這門課已停課，不能建立學習計畫';
            }
            if ($this->hasOpenPlan((int) $course->ID)) {
                return '這門課已經有學習計畫';
            }
            // Serialize against archive and unit replacement, including a legacy two-step create.
            $template = CurriculumTemplate::query()->whereKey($data['template_id'])
                ->where('campus_id', $student->CampusID)->where('status', 'active')->lockForUpdate()->first();
            if ($template === null) {
                return '找不到可用的教材範本（需為使用中）';
            }
            $units = $template->units()->lockForUpdate()->get()->values();
            if ($units->isEmpty()) {
                return '這份範本沒有單元，請重新選擇或請主任加入單元';
            }
            $plan = StudentLearningPlan::create([
                'campus_id' => (int) $student->CampusID, 'student_id' => $student->id, 'student_class_id' => (int) $course->ID,
                'source_template_id' => $template->id, 'title' => trim((string) ($data['title'] ?? '')) ?: $template->title,
                'status' => 'active', 'plan_start' => $start->toDateString(), 'plan_end' => $end->toDateString(),
                'created_by' => $request->attributes->get('auth_user')?->id,
            ]);
            foreach ($units as $i => $u) {
                StudentPlanUnit::create(['plan_id' => $plan->id, 'sort_order' => $i + 1, 'title' => $u->title, 'note' => $u->note,
                    'exam_sequence' => $u->exam_sequence, 'planned_start' => $start->toDateString(), 'planned_end' => $end->toDateString()]);
            }
            $this->applySchedule($plan);

            return response()->json(['data' => $this->present($plan->load('units'), $current)], 201);
        });

        if ($error instanceof JsonResponse) {
            return $error;
        }

        return response()->json(['message' => $error], 422);
    }

    /** Title, status, and the plan range; touching either date re-dates every non-manual unit. */
    public function update(Request $request, StudentLearningPlan $plan): JsonResponse
    {
        $data = $this->planInput($request, $plan, [
            'title' => ['sometimes', 'string', 'min:1', 'max:120'], 'status' => ['sometimes', Rule::in(StudentLearningPlan::STATUSES)],
            'plan_start' => ['sometimes', ...self::DATE], 'plan_end' => ['sometimes', ...self::DATE],
        ]);

        return $this->mutate($request, $plan, function (StudentLearningPlan $locked, StudentClass $course) use ($data) {
            if ($locked->status === 'archived' && array_diff(array_keys($data), ['status']) !== []) {
                return '已封存的計畫只能改回使用中，其他欄位請先還原再修改';
            }
            $start = $this->day($data['plan_start'] ?? $locked->plan_start->toDateString());
            $end = $this->day($data['plan_end'] ?? $locked->plan_end->toDateString());
            if ($start->gt($end)) {
                return '計畫結束日不能早於開始日';
            }
            if (($data['status'] ?? 'archived') !== 'archived' && $locked->status === 'archived' && $this->hasOpenPlan((int) $locked->student_class_id)) {
                return '這門課已經有另一份學習計畫';
            }
            if ((isset($data['plan_start']) || isset($data['plan_end'])) && (int) $course->Stop !== 0) {
                return '這門課已停課，不能重新排程';
            }
            $outside = $locked->units()->get()->filter(fn ($u) => $u->dates_manual && ($u->planned_start->lt($start) || $u->planned_end->gt($end)))->count();
            if ($outside > 0) {
                return "有 {$outside} 個手動排好日期的單元會落在新的計畫期間外，請先調整這些單元的日期";
            }
            $locked->update(array_filter(['title' => isset($data['title']) ? trim($data['title']) : null, 'status' => $data['status'] ?? null],
                fn ($v) => $v !== null) + ['plan_start' => $start->toDateString(), 'plan_end' => $end->toDateString()]);
            if (isset($data['plan_start']) || isset($data['plan_end'])) {
                $this->applySchedule($locked);
            }

            return null;
        });
    }

    /** Edit one unit. Dates make it manual; `dates_manual:false` hands it back to the scheduler; `completed` ticks it. */
    public function updateUnit(Request $request, StudentLearningPlan $plan, StudentPlanUnit $unit): JsonResponse
    {
        $data = $this->planInput($request, $plan, [
            'title' => ['sometimes', 'string', 'min:1', 'max:120'], 'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'planned_start' => ['sometimes', ...self::DATE], 'planned_end' => ['sometimes', ...self::DATE],
            'completed' => ['sometimes', 'boolean'], 'dates_manual' => ['sometimes', 'boolean'],
        ]);
        abort_if((int) $unit->plan_id !== (int) $plan->id, 404);
        $hasDates = isset($data['planned_start']) || isset($data['planned_end']);
        if ($hasDates && array_key_exists('dates_manual', $data) && !$data['dates_manual']) {
            return response()->json(['message' => '不能同時改日期又要求自動排程'], 422);
        }

        return $this->mutate($request, $plan, function (StudentLearningPlan $locked, StudentClass $course) use ($request, $unit, $data, $hasDates) {
            if ($locked->status === 'archived') {
                return '已封存的計畫不能再修改單元';
            }
            if (isset($data['dates_manual']) && !$data['dates_manual'] && (int) $course->Stop !== 0) {
                return '這門課已停課，不能重新排程';
            }
            $u = StudentPlanUnit::query()->whereKey($unit->id)->where('plan_id', $locked->id)->lockForUpdate()->firstOrFail();
            $changes = array_intersect_key($data, ['title' => 1, 'dates_manual' => 1]);
            if (array_key_exists('note', $data)) {
                $changes['note'] = trim((string) $data['note']) ?: null;
            }
            if ($hasDates) {
                $from = $this->day($data['planned_start'] ?? $u->planned_start->toDateString());
                $to = $this->day($data['planned_end'] ?? $u->planned_end->toDateString());
                if ($from->gt($to) || $from->lt($locked->plan_start) || $to->gt($locked->plan_end)) {
                    return '單元日期要在計畫期間內，且開始日不能晚於結束日';
                }
                $changes += ['planned_start' => $from->toDateString(), 'planned_end' => $to->toDateString(), 'dates_manual' => true];
            }
            if (isset($data['completed'])) {
                $changes += !$data['completed'] ? ['completed_at' => null, 'completed_by' => null, 'completed_session_id' => null, 'completed_record_id' => null]
                    : ($u->completed_at === null ? ['completed_at' => now(), 'completed_by' => $request->attributes->get('auth_user')?->id] : []);
            }
            $u->update($changes);
            if (!$hasDates && isset($data['dates_manual']) && !$data['dates_manual']) {
                $this->applySchedule($locked);
            }

            return null;
        });
    }

    /** #6469 v1: Re-date unfinished, non-manual units using current active ClassSession rows & exams. */
    public function recalculate(Request $request, StudentLearningPlan $plan): JsonResponse
    {
        $this->planInput($request, $plan, []);

        return $this->mutate($request, $plan, function (StudentLearningPlan $locked, StudentClass $course) {
            if ($locked->status === 'archived') {
                return '已封存的計畫不能重新排程，請先還原再重算';
            }
            if ((int) $course->Stop !== 0) {
                return '這門課已停課，不能重新排程';
            }
            $this->applySchedule($locked);

            return null;
        });
    }

    /** Authorise, then validate. Unauthorised callers never learn what is wrong with their input. */
    private function planInput(Request $request, StudentLearningPlan $plan, array $rules): array
    {
        abort_unless($this->campusAllowed($request, (int) $plan->campus_id) && $this->courseWritable($request, (int) $plan->student_class_id), 403, 'Forbidden');

        return $request->validate($rules);
    }

    /**
     * Same lock order as study tasks. The student, campus or teacher may have
     * changed since the form was opened or even since request validation.
     * @return array{Student, StudentClass}
     */
    private function lockOwnership(Request $request, int $studentId, int $campusId, int $courseId): array
    {
        $student = Student::whereKey($studentId)->where('CampusID', $campusId)->sharedLock()->first();
        $course = StudentClass::query()->where('ID', $courseId)->where('StudentID', $studentId)->lockForUpdate()->first();
        $teacher = $this->teacherId($request);
        abort_if(!$student || !$course || !$this->campusAllowed($request, $campusId)
            || ($teacher !== null && ($teacher <= 0 || (int) $course->TeacherID !== $teacher)), 403, 'Forbidden');

        return [$student, $course];
    }

    /** Build the response from the same ownership snapshot as the write. */
    private function mutate(Request $request, StudentLearningPlan $plan, callable $fn): JsonResponse
    {
        return DB::transaction(function () use ($request, $plan, $fn) {
            [$student, $course] = $this->lockOwnership(
                $request, (int) $plan->student_id, (int) $plan->campus_id, (int) $plan->student_class_id,
            );
            $locked = StudentLearningPlan::query()->whereKey($plan->id)
                ->where('campus_id', $plan->campus_id)->where('student_id', $student->id)
                ->where('student_class_id', $course->ID)->lockForUpdate()->first();
            abort_if($locked === null, 404);

            $error = $fn($locked, $course);
            if ($error !== null) {
                return response()->json(['message' => $error], 422);
            }

            return response()->json(['data' => $this->present($locked->load('units'), $student)]);
        });
    }

    /** Re-date every unfinished, non-manual unit from active class sessions (or calendar fallback) and exams. */
    private function applySchedule(StudentLearningPlan $plan): void
    {
        $units = $plan->units()->get()->values();
        $student = Student::query()->find($plan->student_id);
        $exams = $this->examRows($student, $plan);
        $sessionDates = $this->scheduledSessionDates($plan);
        $unitInputs = $units->map(fn ($u) => [
            'exam_sequence' => $u->exam_sequence,
            'dates_manual' => (bool) $u->dates_manual,
            'completed' => $u->completed_at !== null,
            'planned_start' => $u->planned_start->toDateString(),
            'planned_end' => $u->planned_end->toDateString(),
        ])->all();

        $dates = $sessionDates !== []
            ? LearningPlanScheduler::scheduleBySessions(
                $unitInputs,
                $plan->plan_start->toDateString(),
                $plan->plan_end->toDateString(),
                $exams,
                $sessionDates,
            )['dates']
            : LearningPlanScheduler::schedule(
                $units->map(fn ($u) => [
                    'exam_sequence' => $u->exam_sequence,
                    'dates_manual' => (bool) $u->dates_manual || $u->completed_at !== null,
                ])->all(),
                $plan->plan_start->toDateString(),
                $plan->plan_end->toDateString(),
                $exams,
            );

        foreach ($units as $i => $u) {
            if (isset($dates[$i])) {
                $u->update(['planned_start' => $dates[$i]['start'], 'planned_end' => $dates[$i]['end']]);
            }
        }
    }

    /** Stored fields plus derived (never stored) percent_done, units_behind, next_exam and schedule_summary (#6469). */
    private function present(StudentLearningPlan $plan, ?Student $student): array
    {
        $today = now()->startOfDay();
        $units = $plan->units->values();
        $done = $units->filter(fn ($u) => $u->completed_at !== null)->count();
        $exams = $this->examRows($student, $plan);
        $next = collect($exams)->first(fn ($e) => $this->day($e['start_date'])->gte($today));
        $sessionDates = $this->scheduledSessionDates($plan);
        $hasCourseSessions = $sessionDates !== [] || $this->hasAnyCourseSessionsInRange($plan);
        if ($hasCourseSessions) {
            $computed = LearningPlanScheduler::scheduleBySessions(
                $units->map(fn ($u) => [
                    'exam_sequence' => $u->exam_sequence,
                    'dates_manual' => (bool) $u->dates_manual,
                    'completed' => $u->completed_at !== null,
                    'planned_start' => $u->planned_start->toDateString(),
                    'planned_end' => $u->planned_end->toDateString(),
                ])->all(),
                $plan->plan_start->toDateString(),
                $plan->plan_end->toDateString(),
                $exams,
                $sessionDates,
            );
            $staleUnfinishedRanges = [];
            foreach ($units as $idx => $u) {
                if ($u->completed_at !== null || $u->dates_manual) {
                    continue;
                }
                $storedStart = $u->planned_start->toDateString();
                $storedEnd = $u->planned_end->toDateString();
                $computedSlot = $computed['dates'][$idx] ?? null;
                if ($computedSlot === null || $computedSlot['start'] !== $storedStart || $computedSlot['end'] !== $storedEnd) {
                    $staleUnfinishedRanges[] = [$storedStart, $storedEnd];
                }
            }
            $segments = array_map(static function (array $seg) use ($units, $staleUnfinishedRanges): array {
                $overflowTitles = array_map(
                    static fn (int $idx): string => (string) ($units[$idx]->title ?? ''),
                    $seg['overflow_unit_indexes'],
                );
                unset($seg['overflow_unit_indexes']);

                // Never advertise a review slot when a stale (un-recalculated) unfinished unit still occupies that
                // lesson date in the persisted Gantt; same-day teaching + review on distinct lessons stays valid.
                if ($seg['review_reserved'] && $seg['review_date'] !== null) {
                    $reviewDate = $seg['review_date'];
                    foreach ($staleUnfinishedRanges as [$uStart, $uEnd]) {
                        if ($reviewDate >= $uStart && $reviewDate <= $uEnd) {
                            $seg['review_reserved'] = false;
                            $seg['review_date'] = null;
                            $seg['teaching_sessions'] = $seg['sessions_available'];
                            break;
                        }
                    }
                }

                return $seg + ['overflow_units' => $overflowTitles];
            }, $computed['segments']);
            $sessionSummary = [
                'mode' => 'sessions',
                'total_shortfall_sessions' => array_sum(array_column($segments, 'shortfall_sessions')),
                'segments' => $segments,
            ];
        } else {
            $sessionSummary = [
                'mode' => 'calendar',
                'total_shortfall_sessions' => 0,
                'segments' => [],
            ];
        }

        return $plan->toArray() + [
            'percent_done' => $units->isEmpty() ? 0 : (int) round($done * 100 / $units->count()),
            'units_behind' => $units->filter(fn ($u) => $u->completed_at === null && $u->planned_end->lt($today))->count(),
            'next_exam' => $next === null ? null : $next + ['days_left' => (int) $today->diffInDays($this->day($next['start_date']))],
            'schedule_summary' => $sessionSummary,
        ];
    }

    /**
     * #6469 v1: Active teachable ClassSession dates for this course in [plan_start, plan_end].
     * Reuses ClassSessionIndexReadService's canonical effective-status semantics so ended scheduled rows with an
     * active present/late/leave sign-in are excluded alongside held/cancelled/leave rows, while voided sign-ins
     * and future sign-in residue do not consume a scheduled slot.
     *
     * @return list<string> Y-m-d dates in chronological order (duplicates preserved = multiple lessons on one day)
     */
    private function scheduledSessionDates(StudentLearningPlan $plan): array
    {
        [$effectiveSql, $effectiveBindings] = ClassSessionIndexReadService::effectiveStatusSelect();

        return DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('sc.StudentID', $plan->student_id)
            ->whereRaw(ClassSessionIndexReadService::HIDE_STOPPED_SCHEDULED_SQL)
            ->where(function ($query): void {
                $query->whereNull('cs.SubjectID')->orWhereColumn('cs.SubjectID', 'sc.SubjectID');
            })
            ->leftJoin('StudentSingIn as si', function ($join): void {
                $join->on('si.ClassSessionID', '=', 'cs.id')
                    ->whereRaw(ClassSessionIndexReadService::LATEST_SIGN_IN_SQL);
            })
            ->where('cs.StudentClassID', $plan->student_class_id)
            ->where('cs.Status', SessionStatus::SCHEDULED)
            ->whereBetween('cs.SessionDate', [$plan->plan_start->toDateString(), $plan->plan_end->toDateString()])
            ->select(['cs.SessionDate'])
            ->selectRaw($effectiveSql, $effectiveBindings)
            ->orderBy('cs.SessionDate')
            ->orderBy('cs.StartTime')
            ->get()
            ->filter(static fn (object $row): bool => strtolower((string) $row->effective_status) === SessionStatus::SCHEDULED)
            ->map(static fn (object $row): string => substr((string) $row->SessionDate, 0, 10))
            ->values()
            ->all();
    }

    private function hasAnyCourseSessionsInRange(StudentLearningPlan $plan): bool
    {
        return ClassSession::query()
            ->where('StudentClassID', $plan->student_class_id)
            ->whereBetween('SessionDate', [$plan->plan_start->toDateString(), $plan->plan_end->toDateString()])
            ->exists();
    }

    /** @return list<array{sequence: int, label: string, start_date: string, academic_year: int, semester: int}> in date order */
    private function examRows(?Student $student, StudentLearningPlan $plan): array
    {
        return $student === null ? [] : $this->exams->forRange($student, $plan->plan_start, $plan->plan_end)->map(fn ($p) => [
            'sequence' => (int) $p->seq, 'label' => (string) $p->label, 'start_date' => $p->start_date->toDateString(),
            'academic_year' => (int) $p->academic_year, 'semester' => (int) $p->semester,
        ])->all();
    }

    private function day(string $date): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', $date)->startOfDay();
    }

    private function hasOpenPlan(int $courseId): bool
    {
        return StudentLearningPlan::query()->where('student_class_id', $courseId)->where('status', '!=', 'archived')->exists();
    }

    /**
     * #6225: Latest recorded exam score (and delta vs prior non-absent exam) per normalized subject for this student.
     * Single batched campus-scoped query; excludes archived rounds and ungraded rows.
     *
     * @return array<string, array{round_title:string,exam_date:?string,score:?float,max_score:float,is_absent:bool,needs_check:bool,source:string,delta:?float}>
     */
    private function latestExamScoresBySubject(Student $student): array
    {
        $rows = DB::table('exam_scores as es')
            ->join('exam_round_subjects as ers', 'ers.id', '=', 'es.exam_round_subject_id')
            ->join('exam_rounds as er', 'er.id', '=', 'es.exam_round_id')
            ->where('es.student_id', $student->id)
            ->where('er.campus_id', $student->CampusID)
            ->where('er.status', '!=', 'archived')
            ->where(static fn ($q) => $q->whereNotNull('es.score')->orWhere('es.is_absent', true))
            ->orderByRaw('COALESCE(er.exam_date, DATE(es.recorded_at), DATE(es.updated_at)) DESC')
            ->orderByDesc('es.id')
            ->get([
                'er.title as round_title',
                'er.exam_date',
                'ers.name as subject_name',
                'ers.max_score',
                'es.score',
                'es.is_absent',
                'es.needs_check',
                'es.source',
            ]);

        $grouped = [];
        foreach ($rows as $row) {
            $key = TeacherScopeService::normalizeSubjectName((string) ($row->subject_name ?? ''));
            if ($key === '') {
                continue;
            }
            $grouped[$key][] = $row;
        }

        $result = [];
        foreach ($grouped as $subject => $subjectRows) {
            $latest = $subjectRows[0];
            $latestAbsent = (bool) $latest->is_absent;
            $latestScore = (!$latestAbsent && $latest->score !== null) ? round((float) $latest->score, 2) : null;

            $delta = null;
            if ($latestScore !== null) {
                foreach (array_slice($subjectRows, 1) as $prev) {
                    if (!(bool) $prev->is_absent && $prev->score !== null) {
                        $delta = round($latestScore - (float) $prev->score, 2);
                        break;
                    }
                }
            }

            $result[$subject] = [
                'round_title' => (string) $latest->round_title,
                'exam_date' => $latest->exam_date ? substr((string) $latest->exam_date, 0, 10) : null,
                'score' => $latestScore,
                'max_score' => $latest->max_score !== null ? round((float) $latest->max_score, 2) : 100.0,
                'is_absent' => $latestAbsent,
                'needs_check' => (bool) $latest->needs_check,
                'source' => (string) ($latest->source ?? 'teacher'),
                'delta' => $delta,
            ];
        }

        return $result;
    }
}
