<?php

namespace App\Services\StaffReads;

use App\Models\Student;
use App\Models\StudentLearningPlan;
use App\Services\ClassSessionIndexReadService;
use App\Services\LearningPlanCalendar;
use App\Services\LearningPlanScheduler;
use App\Services\SchoolNameGrouper;
use App\Services\StudentExamPeriodResolver;
use App\Support\SessionStatus;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * #6469 x #6223: Director read-only school-based exam study planner preview.
 * Resolves a student's registered school exam dates, counts actual teachable sessions before the next exam,
 * and computes session-based study plan segments via the existing LearningPlanCalendar + LearningPlanScheduler.
 * Strictly read-only, campus-scoped, masked names, zero contact/note PII, and only catalogued school names.
 */
final class ExamStudyPlanPreview implements ReadOperation
{
    private const MAX_STUDENTS = 5;
    private const MAX_UPCOMING_EXAMS = 6;
    private const MAX_UNITS_PER_PLAN = 40;
    private const EXAM_HORIZON_DAYS = 180;

    /** Standard Taiwan exam labels safe to echo as-is; any custom free-text label falls back to "第 N 次段考". */
    private const STANDARD_EXAM_LABELS = [
        '一次段考', '二次段考', '三次段考',
        '第一次段考', '第二次段考', '第三次段考',
        '期中考', '期末考', '模擬考',
    ];

    /** Standard subject names safe to echo; any custom free-text subject falls back to "科目（#ID）". */
    private const STANDARD_SUBJECTS = [
        'chinese' => '國文', '國文' => '國文',
        'english' => '英文', '英文' => '英文',
        'math' => '數學', 'mathematics' => '數學', '數學' => '數學',
        'social' => '社會', '社會' => '社會',
        'science' => '理化', '理化' => '理化', '自然' => '自然',
        'physics' => '物理', '物理' => '物理',
        'chemistry' => '化學', '化學' => '化學',
        'biology' => '生物', '生物' => '生物',
        'history' => '歷史', '歷史' => '歷史',
        'geography' => '地理', '地理' => '地理',
        'civics' => '公民', '公民' => '公民',
        '地球科學' => '地球科學', '地科' => '地科',
        '資訊' => '資訊', '作文' => '作文',
    ];

    public function __construct(
        private SchoolNameGrouper $grouper,
        private StudentExamPeriodResolver $examResolver,
        private LearningPlanCalendar $calendar,
    ) {
    }

    public function read(Request $actor, array $input): array
    {
        $branch = StaffCampusScope::assertBranchAccess($actor, $input['branch_id'] ?? null);
        $studentId = isset($input['student_id']) ? (int) $input['student_id'] : null;
        $keyword = isset($input['student_name']) ? trim((string) $input['student_name']) : '';
        if (($studentId === null || $studentId < 1) && $keyword === '') {
            throw new UnexpectedValueException('student_name or student_id is required');
        }

        $now = Carbon::now('Asia/Taipei');
        $today = $now->copy()->startOfDay();
        $todayStr = $today->toDateString();
        $horizonEnd = $today->copy()->addDays(self::EXAM_HORIZON_DAYS);

        $rows = Student::query()
            ->where('CampusID', $branch)
            ->when($studentId !== null && $studentId > 0, static fn ($q) => $q->where('id', $studentId))
            ->when($keyword !== '', static function ($q) use ($keyword): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
                $q->where('name', 'like', '%' . $escaped . '%');
            })
            ->select(['id', 'CampusID', 'ClassID', 'name', 'SchoolName', 'enable'])
            ->orderByDesc('enable')
            ->orderBy('id')
            ->limit(self::MAX_STUDENTS + 1)
            ->get();

        $truncated = $rows->count() > self::MAX_STUDENTS;
        $matched = $rows->take(self::MAX_STUDENTS);
        $studentIds = $matched->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        if ($studentIds === []) {
            return [
                'branch_id' => $branch,
                'as_of_date' => $todayStr,
                'truncated' => false,
                'students' => [],
                'links' => self::links(),
            ];
        }

        $coursesByStudent = DB::table('StudentClass as sc')
            ->leftJoin('Subject as sub', 'sub.id', '=', 'sc.SubjectID')
            ->leftJoin('User as u', 'u.id', '=', 'sc.TeacherID')
            ->whereIn('sc.StudentID', $studentIds)
            ->where(static fn ($q) => $q->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->orderBy('sc.ID')
            ->get([
                'sc.ID as course_id',
                'sc.StudentID as student_id',
                'sc.SubjectID as subject_id',
                'sub.Subject_Name as subject_name',
                'u.id as teacher_id',
                'u.Name as teacher_name',
            ])
            ->groupBy('student_id');

        $activeCourseIds = $coursesByStudent->flatten(1)
            ->pluck('course_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $plansByCourse = [];
        if ($activeCourseIds !== []) {
            $plans = StudentLearningPlan::query()
                ->where('campus_id', $branch)
                ->whereIn('student_id', $studentIds)
                ->whereIn('student_class_id', $activeCourseIds)
                ->whereIn('status', ['draft', 'active'])
                ->with('units')
                ->orderByDesc('id')
                ->get();
            foreach ($plans as $plan) {
                $cid = (int) $plan->student_class_id;
                if (!isset($plansByCourse[$cid])) {
                    $plansByCourse[$cid] = $plan;
                }
            }
        }

        $sessionDatesByCourse = $this->upcomingTeachableSessionDates($branch, $activeCourseIds, $now, $horizonEnd->toDateString());

        $students = [];
        foreach ($matched as $student) {
            $sid = (int) $student->id;
            $rawSchool = trim((string) ($student->SchoolName ?? ''));
            $schoolRegistered = $rawSchool !== '';
            $schoolCatalogued = $schoolRegistered && $this->grouper->isCatalogued($rawSchool);
            $schoolName = $schoolCatalogued ? $this->grouper->display($rawSchool) : null;

            $examRows = $this->examResolver
                ->forRange($student, $today, $horizonEnd)
                ->take(self::MAX_UPCOMING_EXAMS)
                ->values();

            $upcomingExams = [];
            foreach ($examRows as $exam) {
                $startDate = $exam->start_date->toDateString();
                $endDate = ($exam->end_date ?? $exam->start_date)->toDateString();
                $upcomingExams[] = [
                    'academic_year' => (int) $exam->academic_year,
                    'semester' => (int) $exam->semester,
                    'sequence' => (int) $exam->seq,
                    'label' => self::safeExamLabel((string) $exam->label, (int) $exam->seq),
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'days_left' => max(0, (int) $today->diffInDays(Carbon::createFromFormat('Y-m-d', $startDate, 'Asia/Taipei')->startOfDay(), false)),
                ];
            }

            $nextExam = $upcomingExams[0] ?? null;
            $nextExamDate = $nextExam['start_date'] ?? null;

            $studentCourses = $coursesByStudent->get($sid, collect());
            $studentPlans = [];
            foreach ($studentCourses as $course) {
                $cid = (int) $course->course_id;
                if (isset($plansByCourse[$cid]) && (int) $plansByCourse[$cid]->student_id === $sid) {
                    $studentPlans[$cid] = $plansByCourse[$cid];
                }
            }

            $calendars = $studentPlans !== []
                ? $this->calendar->forPlans($student, array_values($studentPlans))
                : [];

            $activeCoursesOut = [];
            $studyPlansOut = [];
            $anySessionsBeforeNextExam = false;

            foreach ($studentCourses as $course) {
                $cid = (int) $course->course_id;
                $subjectName = self::safeSubjectName($course->subject_name, $course->subject_id);
                $teacherName = PersonNameMasker::teacher($course->teacher_name, $course->teacher_id, '未指定老師');

                $sessionsBeforeNext = null;
                if ($nextExamDate !== null) {
                    $courseDates = $sessionDatesByCourse[$cid] ?? [];
                    $sessionsBeforeNext = count(array_filter(
                        $courseDates,
                        static fn (string $date): bool => $date < $nextExamDate,
                    ));
                    if ($sessionsBeforeNext > 0) {
                        $anySessionsBeforeNextExam = true;
                    }
                }

                $plan = $studentPlans[$cid] ?? null;
                $activeCoursesOut[] = [
                    'course_id' => $cid,
                    'subject_name' => $subjectName,
                    'teacher_name' => $teacherName,
                    'sessions_before_next_exam' => $sessionsBeforeNext,
                    'has_learning_plan' => $plan !== null,
                ];

                if ($plan !== null) {
                    $studyPlansOut[] = $this->formatPlan($plan, $calendars[$plan->id], $subjectName, $teacherName, $today);
                }
            }

            $missing = [];
            if (!$schoolRegistered) {
                $missing[] = 'missing_school_name';
            } elseif (!$schoolCatalogued) {
                $missing[] = 'school_not_catalogued';
            }
            if ($upcomingExams === []) {
                $missing[] = 'no_exam_period_registered';
            }
            if ($activeCoursesOut === []) {
                $missing[] = 'no_active_courses';
            } else {
                if ($studyPlansOut === []) {
                    $missing[] = 'no_learning_plan';
                } elseif (count($studyPlansOut) < count($activeCoursesOut)) {
                    $missing[] = 'missing_learning_plan_for_some_courses';
                }
                if ($nextExamDate !== null && !$anySessionsBeforeNextExam) {
                    $missing[] = 'no_upcoming_sessions_before_next_exam';
                }
            }

            $students[] = [
                'student_id' => $sid,
                'masked_name' => StudentNameMasker::mask($student->name, $sid),
                'grade_id' => (int) ($student->ClassID ?? 0) > 0 ? (int) $student->ClassID : null,
                'school_registered' => $schoolRegistered,
                'school_catalogued' => $schoolCatalogued,
                'school_name' => $schoolName,
                'missing_requirements' => $missing,
                'next_exam_date' => $nextExam['start_date'] ?? null,
                'next_exam_label' => $nextExam['label'] ?? null,
                'next_exam_days_left' => $nextExam['days_left'] ?? null,
                'upcoming_exams' => $upcomingExams,
                'active_courses' => $activeCoursesOut,
                'study_plans' => $studyPlansOut,
            ];
        }

        return [
            'branch_id' => $branch,
            'as_of_date' => $todayStr,
            'truncated' => $truncated,
            'students' => $students,
            'links' => self::links(),
        ];
    }

    /**
     * Eligible future scheduled ClassSession dates per active course within [today, horizonEnd].
     * Mirrors LearningPlanCalendar's teachable-session predicate so counts match segment availability.
     *
     * @param  list<int>  $courseIds
     * @return array<int, list<string>>
     */
    private function upcomingTeachableSessionDates(int $branch, array $courseIds, Carbon $now, string $horizonEnd): array
    {
        if ($courseIds === []) {
            return [];
        }

        [$effectiveSql, $bindings] = ClassSessionIndexReadService::effectiveStatusSelect();
        $rows = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->leftJoin('StudentSingIn as si', function ($join): void {
                $join->on('si.ClassSessionID', '=', 'cs.id')
                    ->whereRaw(ClassSessionIndexReadService::LATEST_SIGN_IN_SQL);
            })
            ->whereIn('cs.StudentClassID', $courseIds)
            ->where('st.CampusID', $branch)
            ->whereDate('cs.SessionDate', '>=', $now->toDateString())
            ->whereDate('cs.SessionDate', '<=', $horizonEnd)
            ->select(['cs.StudentClassID as course_id', 'cs.SessionDate', 'cs.EndTime'])
            ->selectRaw($effectiveSql, $bindings)
            ->selectRaw('(' . ClassSessionIndexReadService::HIDE_STOPPED_SCHEDULED_SQL
                . ' AND (cs.SubjectID IS NULL OR cs.SubjectID = sc.SubjectID)) AS eligible')
            ->orderBy('cs.SessionDate')
            ->orderBy('cs.StartTime')
            ->get();

        $nowSql = $now->format('Y-m-d H:i:s');
        $byCourse = [];
        foreach ($rows as $row) {
            $date = substr((string) $row->SessionDate, 0, 10);
            if ($row->eligible
                && $date . ' ' . $row->EndTime > $nowSql
                && strtolower((string) $row->effective_status) === SessionStatus::SCHEDULED) {
                $byCourse[(int) $row->course_id][] = $date;
            }
        }

        return $byCourse;
    }

    /**
     * @param  array{exams: list<array{sequence: int, label: string, start_date: string, academic_year: int, semester: int}>, dates: list<string>, has_sessions: bool}  $calendar
     * @return array<string, mixed>
     */
    private function formatPlan(
        StudentLearningPlan $plan,
        array $calendar,
        string $subjectName,
        string $teacherName,
        Carbon $today,
    ): array {
        $units = $plan->units->values();
        $totalUnits = $units->count();
        $completedUnits = $units->filter(static fn ($u): bool => $u->completed_at !== null)->count();
        $remainingUnits = max(0, $totalUnits - $completedUnits);
        $percentDone = $totalUnits === 0 ? 0 : (int) round($completedUnits * 100 / $totalUnits);
        $unitsBehind = $units->filter(static fn ($u): bool => $u->completed_at === null && $u->planned_end->lt($today))->count();

        $computed = null;
        $segments = [];
        $scheduleMode = 'calendar';
        $totalShortfall = 0;

        if ($calendar['has_sessions']) {
            $scheduleMode = 'sessions';
            $safeExams = array_map(
                static fn (array $exam): array => [
                    'sequence' => (int) $exam['sequence'],
                    'label' => self::safeExamLabel((string) ($exam['label'] ?? ''), (int) $exam['sequence']),
                    'start_date' => (string) $exam['start_date'],
                    'academic_year' => (int) ($exam['academic_year'] ?? 0),
                    'semester' => (int) ($exam['semester'] ?? 0),
                ],
                $calendar['exams'],
            );
            $computed = LearningPlanScheduler::scheduleBySessions(
                $units->map(static fn ($u): array => [
                    'exam_sequence' => $u->exam_sequence,
                    'dates_manual' => (bool) $u->dates_manual,
                    'completed' => $u->completed_at !== null,
                    'planned_start' => $u->planned_start->toDateString(),
                    'planned_end' => $u->planned_end->toDateString(),
                ])->all(),
                $plan->plan_start->toDateString(),
                $plan->plan_end->toDateString(),
                $safeExams,
                $calendar['dates'],
                $today->toDateString(),
            );

            foreach ($computed['segments'] as $seg) {
                $overflowTitles = array_map(
                    static fn (int $idx): string => self::safeUnitLabel($units[$idx]->sort_order ?? ($idx + 1), (int) ($units[$idx]->id ?? 0)),
                    $seg['overflow_unit_indexes'],
                );
                $totalShortfall += (int) $seg['shortfall_sessions'];
                $segments[] = [
                    'exam_sequence' => $seg['exam_sequence'],
                    'exam_label' => $seg['exam_label'],
                    'exam_date' => $seg['exam_date'],
                    'window_start' => $seg['window_start'],
                    'window_end' => $seg['window_end'],
                    'units_count' => (int) $seg['units_count'],
                    'sessions_available' => (int) $seg['sessions_available'],
                    'teaching_sessions' => (int) $seg['teaching_sessions'],
                    'review_reserved' => (bool) $seg['review_reserved'],
                    'review_date' => $seg['review_date'],
                    'shortfall_sessions' => (int) $seg['shortfall_sessions'],
                    'overflow_units' => $overflowTitles,
                    'used_calendar_fallback' => (bool) $seg['used_calendar_fallback'],
                ];
            }
        }

        $upcomingUnits = [];
        foreach ($units as $idx => $unit) {
            if ($unit->completed_at !== null) {
                continue;
            }
            if (count($upcomingUnits) >= self::MAX_UNITS_PER_PLAN) {
                break;
            }
            $slot = (!$unit->dates_manual && $computed !== null) ? ($computed['dates'][$idx] ?? null) : null;
            $upcomingUnits[] = [
                'unit_id' => (int) $unit->id,
                'title' => self::safeUnitLabel($unit->sort_order ?? ($idx + 1), (int) $unit->id),
                'exam_sequence' => $unit->exam_sequence !== null ? (int) $unit->exam_sequence : null,
                'planned_start' => $slot !== null ? $slot['start'] : $unit->planned_start->toDateString(),
                'planned_end' => $slot !== null ? $slot['end'] : $unit->planned_end->toDateString(),
                'dates_manual' => (bool) $unit->dates_manual,
            ];
        }

        return [
            'plan_id' => (int) $plan->id,
            'course_id' => (int) $plan->student_class_id,
            'subject_name' => $subjectName,
            'teacher_name' => $teacherName,
            'title' => "{$subjectName}學習計畫（#{$plan->id}）",
            'status' => (string) $plan->status,
            'plan_start' => $plan->plan_start->toDateString(),
            'plan_end' => $plan->plan_end->toDateString(),
            'total_units' => $totalUnits,
            'completed_units' => $completedUnits,
            'remaining_units' => $remainingUnits,
            'percent_done' => $percentDone,
            'units_behind' => $unitsBehind,
            'schedule_mode' => $scheduleMode,
            'total_shortfall_sessions' => $totalShortfall,
            'segments' => $segments,
            'upcoming_units' => $upcomingUnits,
        ];
    }

    private static function safeUnitLabel(mixed $sortOrder, int $unitId): string
    {
        $order = max(1, (int) $sortOrder);

        return $unitId > 0 ? "第 {$order} 單元（#{$unitId}）" : "第 {$order} 單元";
    }

    private static function safeExamLabel(string $raw, int $seq): string
    {
        $trimmed = trim($raw);
        if (in_array($trimmed, self::STANDARD_EXAM_LABELS, true)) {
            return $trimmed;
        }

        return "第 {$seq} 次段考";
    }

    private static function safeSubjectName(mixed $raw, mixed $subjectId): string
    {
        $key = mb_strtolower(trim((string) ($raw ?? '')), 'UTF-8');
        if ($key !== '' && isset(self::STANDARD_SUBJECTS[$key])) {
            return self::STANDARD_SUBJECTS[$key];
        }
        $id = (int) ($subjectId ?? 0);

        return $id > 0 ? "科目（#{$id}）" : '未指定科目';
    }

    /** @return array{students:string,calendar:string,courses:string} */
    private static function links(): array
    {
        return [
            'students' => StaffCampusScope::appUrl('/students'),
            'calendar' => StaffCampusScope::appUrl('/calendar'),
            'courses' => StaffCampusScope::appUrl('/courses'),
        ];
    }

    public function input(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->description('從 whoami 核對的單一分校編號')->required(),
            'student_name' => $schema->string()->min(1)->max(40)->description('學生姓名關鍵字（與 student_id 至少擇一）'),
            'student_id' => $schema->integer()->min(1)->description('學生編號（與 student_name 至少擇一）'),
        ];
    }

    public function output(JsonSchema $schema): array
    {
        return [
            'branch_id' => $schema->integer()->min(1)->required(),
            'as_of_date' => $schema->string()->required(),
            'truncated' => $schema->boolean()->required(),
            'students' => $schema->array()->items($schema->object([
                'student_id' => $schema->integer()->required(),
                'masked_name' => $schema->string()->required(),
                'grade_id' => $schema->integer()->nullable()->required(),
                'school_registered' => $schema->boolean()->required(),
                'school_catalogued' => $schema->boolean()->required(),
                'school_name' => $schema->string()->nullable()->description('僅在學校名稱屬於對照表內公認校名時回傳，避免自由文字外洩')->required(),
                'missing_requirements' => $schema->array()->items($schema->string())->required(),
                'next_exam_date' => $schema->string()->nullable()->required(),
                'next_exam_label' => $schema->string()->nullable()->required(),
                'next_exam_days_left' => $schema->integer()->nullable()->required(),
                'upcoming_exams' => $schema->array()->items($schema->object([
                    'academic_year' => $schema->integer()->required(),
                    'semester' => $schema->integer()->required(),
                    'sequence' => $schema->integer()->required(),
                    'label' => $schema->string()->required(),
                    'start_date' => $schema->string()->required(),
                    'end_date' => $schema->string()->required(),
                    'days_left' => $schema->integer()->min(0)->required(),
                ])->withoutAdditionalProperties())->required(),
                'active_courses' => $schema->array()->items($schema->object([
                    'course_id' => $schema->integer()->required(),
                    'subject_name' => $schema->string()->required(),
                    'teacher_name' => $schema->string()->required(),
                    'sessions_before_next_exam' => $schema->integer()->nullable()->required(),
                    'has_learning_plan' => $schema->boolean()->required(),
                ])->withoutAdditionalProperties())->required(),
                'study_plans' => $schema->array()->items($schema->object([
                    'plan_id' => $schema->integer()->required(),
                    'course_id' => $schema->integer()->required(),
                    'subject_name' => $schema->string()->required(),
                    'teacher_name' => $schema->string()->required(),
                    'title' => $schema->string()->required(),
                    'status' => $schema->string()->required(),
                    'plan_start' => $schema->string()->required(),
                    'plan_end' => $schema->string()->required(),
                    'total_units' => $schema->integer()->min(0)->required(),
                    'completed_units' => $schema->integer()->min(0)->required(),
                    'remaining_units' => $schema->integer()->min(0)->required(),
                    'percent_done' => $schema->integer()->min(0)->max(100)->required(),
                    'units_behind' => $schema->integer()->min(0)->required(),
                    'schedule_mode' => $schema->string()->required(),
                    'total_shortfall_sessions' => $schema->integer()->min(0)->required(),
                    'segments' => $schema->array()->items($schema->object([
                        'exam_sequence' => $schema->integer()->nullable()->required(),
                        'exam_label' => $schema->string()->nullable()->required(),
                        'exam_date' => $schema->string()->nullable()->required(),
                        'window_start' => $schema->string()->required(),
                        'window_end' => $schema->string()->required(),
                        'units_count' => $schema->integer()->min(0)->required(),
                        'sessions_available' => $schema->integer()->min(0)->required(),
                        'teaching_sessions' => $schema->integer()->min(0)->required(),
                        'review_reserved' => $schema->boolean()->required(),
                        'review_date' => $schema->string()->nullable()->required(),
                        'shortfall_sessions' => $schema->integer()->min(0)->required(),
                        'overflow_units' => $schema->array()->items($schema->string())->required(),
                        'used_calendar_fallback' => $schema->boolean()->required(),
                    ])->withoutAdditionalProperties())->required(),
                    'upcoming_units' => $schema->array()->items($schema->object([
                        'unit_id' => $schema->integer()->required(),
                        'title' => $schema->string()->required(),
                        'exam_sequence' => $schema->integer()->nullable()->required(),
                        'planned_start' => $schema->string()->required(),
                        'planned_end' => $schema->string()->required(),
                        'dates_manual' => $schema->boolean()->required(),
                    ])->withoutAdditionalProperties())->required(),
                ])->withoutAdditionalProperties())->required(),
            ])->withoutAdditionalProperties())->required(),
            'links' => $schema->object([
                'students' => $schema->string()->required(),
                'calendar' => $schema->string()->required(),
                'courses' => $schema->string()->required(),
            ])->withoutAdditionalProperties()->required(),
        ];
    }
}
