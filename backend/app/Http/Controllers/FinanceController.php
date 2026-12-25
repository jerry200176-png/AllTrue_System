<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Support\AttendanceStatus;
use App\Support\LessonHours;
use App\Models\PayrollAuditLog;
use App\Models\PayrollBranchRule;
use App\Models\PayrollMonthStatus;
use App\Models\PayrollRun;
use App\Models\PayrollRunLine;
use App\Models\PayrollTeacherBranchRule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\LessonBalance;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\SubjectUnitsTimelineService;
use App\Services\SubstituteScheduleService;
use App\Support\TeacherProfileDirectory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceController extends Controller
{
    /**
     * Start time tolerance (minutes) for concurrency/group-class detection.
     *
     * Two sessions by the same teacher on the same day are treated as a
     * simultaneous group class (and therefore enter the v1.4 tie-break)
     * only when their StartTime values are within this window.
     *
     * Without this guard, contracted-duration overlap alone (e.g. 09:30+120min
     * overlapping 10:00+120min) would be misclassified as concurrent and the
     * non-primary record would lose its base pay for the overlapping slice,
     * underpaying teachers who run back-to-back staggered sessions.
     *
     * See AI_REGRESSION_LESSONS §2026-04-18, PayrollConcurrencyTest
     * (test_staggered_* cases) and the PRD 薪資計算與調課按鈕修正.
     */
    private const CONCURRENCY_START_TOLERANCE_MINUTES = 15;

    /**
     * GET /api/v1/finance/summary
     * Revenue and expense summary for a branch.
     */
    public function summary(Request $request)
    {
        $campusIds      = $this->getCampusIds($request);
        $branchFiltered = !empty($campusIds);
        $studentIds     = $branchFiltered ? Student::whereIn('CampusID', $campusIds)->pluck('id')->all() : [];

        if ($branchFiltered && empty($studentIds)) {
            return response()->json([
                'total_courses' => 0, 'paid_courses' => 0,
                'unpaid_courses' => 0, 'approved_lessons' => 0,
            ]);
        }

        $classQuery = StudentClass::query();
        if (!empty($studentIds)) {
            $classQuery->whereIn('StudentID', $studentIds);
        }

        $totalClasses = $classQuery->count();
        // F7 S3d (B23): paid/unpaid come from the resolver status, not the Paid flag. free (tutoring / zero-fee)
        // is neither; partial/unbilled/review_required are not settled, so they count as unpaid.
        $paidClasses = 0;
        $unpaidClasses = 0;
        (clone $classQuery)->select('ID', 'ClassType', 'closed_reason')->orderBy('ID')->chunk(500, function ($chunk) use (&$paidClasses, &$unpaidClasses) {
            $statuses = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds($chunk->pluck('ID')->all());
            foreach ($chunk as $c) {
                $status = $statuses[(int) $c->ID]['status'] ?? null;
                if ($status === 'paid') {
                    $paidClasses++;
                } elseif ($status !== null && $status !== 'free' && $c->closed_reason !== 'waived') {
                    $unpaidClasses++;
                }
            }
        });

        $classIds = (clone $classQuery)->pluck('ID')->all();

        $approvedRecords = empty($classIds) ? 0 : LearningRecord::active()
            ->whereIn('StudentClassID', $classIds)
            ->where('Status', 'approved')
            ->count();

        return response()->json([
            'total_courses'   => $totalClasses,
            'paid_courses'    => $paidClasses,
            'unpaid_courses'  => $unpaidClasses,
            'approved_lessons' => $approvedRecords,
        ]);
    }

    /**
     * GET /api/v1/finance/revenue
     */
    public function revenue(Request $request)
    {
        $campusIds      = $this->getCampusIds($request);
        $branchFiltered = !empty($campusIds);
        $studentIds     = $branchFiltered ? Student::whereIn('CampusID', $campusIds)->pluck('id')->all() : [];

        if ($branchFiltered && empty($studentIds)) {
            return response()->json([
                'total_sessions_sold' => 0,
                'total_sessions_remaining' => 0,
                'total_sessions_used' => 0,
            ]);
        }

        $query = StudentClass::query();
        if (!empty($studentIds)) {
            $query->whereIn('StudentID', $studentIds);
        }

        // #6612: every member of a shared plan carries the plan's balance, so each plan counts once.
        $balances = collect(app(LessonBalance::class)->forCourses($query->pluck('ID')->all()))
            ->keyBy(static fn (array $b, int $id): string => $b['package_id'] !== null ? "plan-{$b['package_id']}" : "contract-{$id}");
        $sold = (int) $balances->sum('purchased');
        $remaining = (int) $balances->sum('remaining');

        $revenue = [
            'total_sessions_sold'     => $sold,
            'total_sessions_remaining' => $remaining,
            'total_sessions_used'     => $sold - $remaining,
        ];

        return response()->json($revenue);
    }

    /**
     * GET /api/v1/finance/outstanding
     * Students with unpaid courses or low remaining sessions.
     */
    public function outstanding(Request $request)
    {
        $campusIds      = $this->getCampusIds($request);
        $branchFiltered = !empty($campusIds);
        $studentIds     = $branchFiltered ? Student::whereIn('CampusID', $campusIds)->pluck('id')->all() : [];

        if ($branchFiltered && empty($studentIds)) {
            return response()->json([]);
        }

        // F7 S3d (B23): "unpaid" is the resolver status (open invoice / unbilled / review), not the Paid flag.
        $query = StudentClass::where('Stop', 0)
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);

        if (!empty($studentIds)) {
            $query->whereIn('StudentID', $studentIds);
        }

        $statusByClass = [];
        $rows = collect();
        $query->with('student')->orderBy('ID')->chunk(500, function ($chunk) use (&$rows, &$statusByClass) {
            $statuses = app(\App\Services\BillingPayableResolver::class)
                ->courseStatusesByStudentClassIds($chunk->pluck('ID')->all(), $chunk);
            foreach ($chunk as $c) {
                $status = $statuses[(int) $c->ID]['status'] ?? null;
                $unpaid = $status !== null && !in_array($status, ['paid', 'free', 'estimate'], true) && $c->closed_reason !== 'waived';
                if ($unpaid || ($c->RemainingSessions !== null && (int) $c->RemainingSessions <= 2)) {
                    $statusByClass[(int) $c->ID] = $status;
                    $rows->push($c);
                }
            }
        });
        $subjectIds = $rows->filter(fn ($course) => $course->getAttribute('Subject') === null || $course->getAttribute('Subject') === '')
            ->pluck('SubjectID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
        $subjectNames = empty($subjectIds) ? [] : DB::table('Subject')->whereIn('id', $subjectIds)->pluck('Subject_Name', 'id')->all();
        $missingIds = array_values(array_filter($subjectIds, fn ($id) => !isset($subjectNames[$id])));
        if (!empty($missingIds)) {
            $legacyNames = DB::table('BaseData')->where('Name', '課程')->whereIn('id', $missingIds)->pluck('Val', 'id')->all();
            foreach ($legacyNames as $id => $name) {
                $subjectNames[$id] = $name;
            }
        }
        $classes = $rows->map(function ($c) use ($subjectNames, $statusByClass) {
            return [
                'student_id'         => $c->StudentID,
                'student_name'       => $c->student->name ?? 'Unknown',
                'class_id'           => $c->ID,
                'subject'            => $c->displaySubjectName($subjectNames),
                'remaining_sessions' => (int) ($c->RemainingSessions ?? 0),
                'paid'               => in_array($statusByClass[(int) $c->ID] ?? null, ['paid', 'free'], true),
            ];
        });

        return response()->json($classes);
    }

    /**
     * GET /api/v1/finance/teacher-payroll
     * Summary of approved teaching sessions per teacher.
     */
    public function teacherPayroll(Request $request)
    {
        $campusIds      = $this->getCampusIds($request);
        $branchFiltered = !empty($campusIds);
        $classIds       = $branchFiltered ? $this->teachingCampusClassIds($campusIds) : [];

        if ($branchFiltered && empty($classIds)) {
            return response()->json([]);
        }

        $query = LearningRecord::active()->where('Status', 'approved');
        if (!empty($classIds)) {
            $query->whereIn('StudentClassID', $classIds);
        }

        $records = $query->select('TeacherID', DB::raw('COUNT(*) as session_count'))
            ->groupBy('TeacherID')
            ->get();

        $teacherNames = TeacherProfileDirectory::names();

        $payroll = $records->map(function ($r) use ($teacherNames) {
            return [
                'teacher_id'    => $r->TeacherID,
                'teacher_name'  => $teacherNames[$r->TeacherID] ?? 'Unknown',
                'session_count' => $r->session_count,
            ];
        });

        return response()->json($payroll);
    }

    /**
     * GET /api/v1/finance/subject-units
     * Weighted raw subject-unit statistics per teacher for a given range.
     *
     * Query params: start (YYYY-MM-DD), end (YYYY-MM-DD), branch_id (optional)
     *
     * Weights: one_on_one × 1.5, one_on_two × 0.75, one_on_three × 0.5, tutoring × 0.5
     * 科目數欄位回傳加權原始科目數；月底核薪總科目數才在整月 payroll
     * read model 中將符合既有規則的原始總數除以 8。
     */
    public function subjectUnits(Request $request)
    {
        $range = $request->validate([
            'start' => 'nullable|required_with:end|date_format:Y-m-d',
            'end' => 'nullable|required_with:start|date_format:Y-m-d|after_or_equal:start',
        ]);
        if (!isset($range['start'], $range['end'])) {
            $taipeiNow = \Carbon\Carbon::now('Asia/Taipei');
            $range['start'] = $taipeiNow->copy()->startOfMonth()->toDateString();
            $range['end'] = $taipeiNow->copy()->endOfMonth()->toDateString();
        }

        $campusIds  = $this->getCampusIds($request);
        $branchFiltered = !empty($campusIds); // whether a branch scope is active

        $studentIds = $branchFiltered ? Student::whereIn('CampusID', $campusIds)->pluck('id')->all() : [];
        $classIds   = !empty($studentIds)   ? StudentClass::whereIn('StudentID', $studentIds)->pluck('ID')->all() : [];

        // If a branch is specified but has no classes, return empty — never leak other branches' data
        if ($branchFiltered && empty($classIds)) {
            $role = $request->attributes->get('auth_role');
            $empty = [
                'teachers' => [],
                'total_teachers' => 0,
            ];
            if ($role !== 'teacher') {
                $empty['totals'] = [
                    'one_on_one_hours' => 0, 'one_on_two_hours' => 0,
                    'one_on_three_hours' => 0, 'tutoring_hours' => 0,
                    'total_hours' => 0,
                    'weighted_with_tutoring' => 0, 'weighted_without_tutoring' => 0,
                    'subject_count_with' => 0, 'subject_count_without' => 0,
                ];
            }
            return response()->json($empty);
        }

        $query = LearningRecord::active()->where('Status', 'approved')
            ->with(['studentClass', 'classSession']);

        // #137/#575：主任補登的空白評量（ExcludeFromSubjectCount=1）不計入科目數。
        // 以 hasColumn 防呆（部分環境可能尚未有此欄位）。
        if (\Illuminate\Support\Facades\Schema::hasColumn('LearningRecord', 'ExcludeFromSubjectCount')) {
            $query->where(function ($q) {
                $q->whereNull('ExcludeFromSubjectCount')
                  ->orWhere('ExcludeFromSubjectCount', 0);
            });
        }

        if (!empty($classIds)) {
            $query->whereIn('StudentClassID', $classIds);
        }
        $query->whereBetween('SessionDate', [$range['start'], $range['end']]);
        $records = $query->get();

        $teacherNames = TeacherProfileDirectory::names();

        $includeLevel = $request->boolean('include_level', false);
        $gradeIdLevelMap = [
            1 => 'elementary', 2 => 'elementary', 3 => 'elementary',
            4 => 'elementary', 5 => 'elementary', 6 => 'elementary',
            7 => 'junior', 8 => 'junior', 9 => 'junior',
            10 => 'high', 11 => 'high', 12 => 'high',
        ];
        $levelLabels = ['elementary' => '國小', 'junior' => '國中', 'high' => '高中'];

        $buckets = []; // tid => [ one_on_one, one_on_two, one_on_three, tutoring ]
        $levelBuckets = []; // tid => level => [one_on_one, one_on_two, one_on_three, tutoring]

        // --- Non-tutoring: from approved LearningRecords (existing logic) ---
        foreach ($records as $r) {
            $tid = $r->TeacherID;
            $classType = $r->studentClass->ClassType ?? 'one_on_one';
            if ($classType === 'trial' || $classType === 'tutoring') {
                continue;
            }
            if (!isset($buckets[$tid])) {
                $buckets[$tid] = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0];
            }
            $hours     = $this->calcHours($r->StartTime, $r->EndTime, $r->studentClass, $r->SessionDate ? substr((string) $r->SessionDate, 0, 10) : null, $r->classSession);
            $key       = in_array($classType, ['one_on_one', 'one_on_two', 'one_on_three'])
                         ? $classType : 'one_on_one';
            $buckets[$tid][$key] += $hours;

            if ($includeLevel) {
                $gradeId = (int) ($r->studentClass->GradeID ?? 0);
                $level = $gradeIdLevelMap[$gradeId] ?? 'unknown';
                if (!isset($levelBuckets[$tid])) {
                    $levelBuckets[$tid] = [];
                }
                if (!isset($levelBuckets[$tid][$level])) {
                    $levelBuckets[$tid][$level] = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0];
                }
                $levelBuckets[$tid][$level][$key] += $hours;
            }
        }

        // --- Tutoring: from ClassSession attended/completed (不依賴 approved LR) ---
        $tutoringClassIds = StudentClass::where('ClassType', 'tutoring');
        if (!empty($classIds)) {
            $tutoringClassIds->whereIn('ID', $classIds);
        }
        $tutoringClasses = $tutoringClassIds->get()->keyBy('ID');

        if ($tutoringClasses->isNotEmpty()) {
            $tutoringSessionQuery = ClassSession::whereIn('StudentClassID', $tutoringClasses->keys())
                ->whereIn('Status', ['attended', 'completed']);
            $tutoringSessionQuery->whereBetween('SessionDate', [$range['start'], $range['end']]);

            foreach ($tutoringSessionQuery->get() as $cs) {
                $sc  = $tutoringClasses->get($cs->StudentClassID);
                if (!$sc) continue;
                $tid = (int) ($sc->TeacherID ?? 0);
                if (!isset($buckets[$tid])) {
                    $buckets[$tid] = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0];
                }
                $hours = $this->calcHours($cs->StartTime, $cs->EndTime, $sc, $cs->SessionDate ? substr((string) $cs->SessionDate, 0, 10) : null, $cs);
                $buckets[$tid]['tutoring'] += $hours;

                if ($includeLevel) {
                    $gradeId = (int) ($sc->GradeID ?? 0);
                    $level = $gradeIdLevelMap[$gradeId] ?? 'unknown';
                    if (!isset($levelBuckets[$tid])) {
                        $levelBuckets[$tid] = [];
                    }
                    if (!isset($levelBuckets[$tid][$level])) {
                        $levelBuckets[$tid][$level] = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0];
                    }
                    $levelBuckets[$tid][$level]['tutoring'] += $hours;
                }
            }
        }

        $grandTotals = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0, 'total' => 0];
        $grandWeightedWith    = 0;
        $grandWeightedWithout = 0;

        $result = [];
        foreach ($buckets as $tid => $b) {
            $o1 = round($b['one_on_one'],   2);
            $o2 = round($b['one_on_two'],   2);
            $o3 = round($b['one_on_three'], 2);
            $tt = round($b['tutoring'],     2);
            $total = $o1 + $o2 + $o3 + $tt;

            $wWith    = $o1 * 1.5 + $o2 * 0.75 + $o3 * 0.5 + $tt * 0.5;
            $wWithout = $o1 * 1.5 + $o2 * 0.75 + $o3 * 0.5;

            $grandTotals['one_on_one']   += $o1;
            $grandTotals['one_on_two']   += $o2;
            $grandTotals['one_on_three'] += $o3;
            $grandTotals['tutoring']     += $tt;
            $grandTotals['total']        += $total;
            $grandWeightedWith           += $wWith;
            $grandWeightedWithout        += $wWithout;

            $result[] = [
                'teacher_id'             => $tid,
                'teacher_name'           => $teacherNames[$tid] ?? 'Unknown',
                'one_on_one_hours'       => $o1,
                'one_on_two_hours'       => $o2,
                'one_on_three_hours'     => $o3,
                'tutoring_hours'         => $tt,
                'total_hours'            => round($total, 2),
                // Preserve the legacy string contract while exposing the
                // weighted raw value (no payroll divisor in this read model).
                'subject_count_with'     => substr(sprintf('%.4f', $wWith), 0),
                'subject_count_without'  => substr(sprintf('%.4f', $wWithout), 0),
                // share_pct continues to use the same weighted raw basis.
                '_weighted_with'         => $wWith,
                'share_pct'              => 0, // filled below
            ];
        }

        // Fill share_pct = this teacher's weighted hours / month total weighted (same ratio as 科目數含輔導)
        foreach ($result as &$t) {
            $w = (float) $t['_weighted_with'];
            unset($t['_weighted_with']);
            $t['share_pct'] = $grandWeightedWith > 0
                ? round(($w / $grandWeightedWith) * 100, 1)
                : 0;
        }
        unset($t);

        usort($result, fn($a, $b) => $b['total_hours'] <=> $a['total_hours']);

        // FR-008: assign rank (1-based) after sorting.
        foreach ($result as $idx => &$row) {
            $row['rank'] = $idx + 1;
        }
        unset($row);

        $totalTeachers = count($result);

        $response = [
            'teachers' => $result,
            'total_teachers' => $totalTeachers,
            'totals'   => [
                'one_on_one_hours'           => round($grandTotals['one_on_one'],   2),
                'one_on_two_hours'           => round($grandTotals['one_on_two'],   2),
                'one_on_three_hours'         => round($grandTotals['one_on_three'], 2),
                'tutoring_hours'             => round($grandTotals['tutoring'],     2),
                'total_hours'                => round($grandTotals['total'],        2),
                'weighted_with_tutoring'     => round($grandWeightedWith,           2),
                'weighted_without_tutoring'  => round($grandWeightedWithout,        2),
                'subject_count_with'         => round($grandWeightedWith,    4),
                'subject_count_without'      => round($grandWeightedWithout, 4),
            ],
        ];

        if ($includeLevel) {
            $levelBreakdownByTeacher = [];
            $levelTotals = [];
            foreach ($levelBuckets as $tid => $levels) {
                foreach ($levels as $level => $bkt) {
                    $o1 = round($bkt['one_on_one'], 2);
                    $o2 = round($bkt['one_on_two'], 2);
                    $o3 = round($bkt['one_on_three'], 2);
                    $tt = round($bkt['tutoring'], 2);
                    $total = $o1 + $o2 + $o3 + $tt;
                    $wWith = $o1 * 1.5 + $o2 * 0.75 + $o3 * 0.5 + $tt * 0.5;
                    $wWithout = $o1 * 1.5 + $o2 * 0.75 + $o3 * 0.5;

                    $entry = [
                        'level' => $level,
                        'level_label' => $levelLabels[$level] ?? $level,
                        'one_on_one_hours' => $o1,
                        'one_on_two_hours' => $o2,
                        'one_on_three_hours' => $o3,
                        'tutoring_hours' => $tt,
                        'total_hours' => round($total, 2),
                        'subject_count_with' => round($wWith, 4),
                        'subject_count_without' => round($wWithout, 4),
                    ];
                    $levelBreakdownByTeacher[$tid][] = $entry;

                    if (!isset($levelTotals[$level])) {
                        $levelTotals[$level] = ['one_on_one' => 0, 'one_on_two' => 0, 'one_on_three' => 0, 'tutoring' => 0, 'total' => 0, 'w_with' => 0, 'w_without' => 0];
                    }
                    $levelTotals[$level]['one_on_one'] += $o1;
                    $levelTotals[$level]['one_on_two'] += $o2;
                    $levelTotals[$level]['one_on_three'] += $o3;
                    $levelTotals[$level]['tutoring'] += $tt;
                    $levelTotals[$level]['total'] += $total;
                    $levelTotals[$level]['w_with'] += $wWith;
                    $levelTotals[$level]['w_without'] += $wWithout;
                }
            }

            foreach ($response['teachers'] as &$teacher) {
                $teacher['level_breakdown'] = $levelBreakdownByTeacher[$teacher['teacher_id']] ?? [];
            }
            unset($teacher);

            $formattedLevelTotals = [];
            foreach ($levelTotals as $level => $lt) {
                $formattedLevelTotals[] = [
                    'level' => $level,
                    'level_label' => $levelLabels[$level] ?? $level,
                    'one_on_one_hours' => round($lt['one_on_one'], 2),
                    'one_on_two_hours' => round($lt['one_on_two'], 2),
                    'one_on_three_hours' => round($lt['one_on_three'], 2),
                    'tutoring_hours' => round($lt['tutoring'], 2),
                    'total_hours' => round($lt['total'], 2),
                    'subject_count_with' => round($lt['w_with'], 4),
                    'subject_count_without' => round($lt['w_without'], 4),
                ];
            }
            $response['level_breakdown_totals'] = $formattedLevelTotals;
        }

        // FR-008: for teacher role, redact other teachers' numeric columns and drop
        // branch-wide totals. Rank & name remain visible so teachers can see their
        // relative position without viewing colleagues' absolute numbers.
        $role = $request->attributes->get('auth_role');
        if ($role === 'teacher') {
            $authTeacherId = (int) ($request->attributes->get('auth_teacher_id') ?? 0);
            // Defensive: if auth_teacher_id could not be resolved, every row (including self)
            // would be redacted. Log a warning so this is detectable in production logs.
            if ($authTeacherId === 0) {
                \Illuminate\Support\Facades\Log::warning(
                    '[FinanceController::subjectUnits] role=teacher but auth_teacher_id resolved to 0; ' .
                    'all teacher rows will be redacted. Check AttachAuthUser middleware.'
                );
            }
            $redactedFields = [
                'one_on_one_hours',
                'one_on_two_hours',
                'one_on_three_hours',
                'tutoring_hours',
                'total_hours',
                'subject_count_with',
                'subject_count_without',
                'share_pct',
            ];
            $response['teachers'] = array_values(array_filter(array_map(function ($t) use ($authTeacherId, $redactedFields) {
                $isSelf = $authTeacherId > 0 && (int) $t['teacher_id'] === $authTeacherId;
                $t['is_self'] = $isSelf;
                if (!$isSelf) {
                    foreach ($redactedFields as $f) {
                        if (array_key_exists($f, $t)) {
                            $t[$f] = null;
                        }
                    }
                    if (array_key_exists('level_breakdown', $t)) {
                        $t['level_breakdown'] = [];
                    }
                }
                if ($isSelf) {
                    unset($t['rank']);
                }
                return $t;
            }, $response['teachers']), fn ($t) => (bool) $t['is_self']));
            $response['total_teachers'] = count($response['teachers']);
            unset($response['totals'], $response['level_breakdown_totals']);
        }

        return response()->json($response);
    }

    /**
     * GET /api/v1/finance/subject-units/timeline
     *
     * Daily subject-unit read model keyed by teacher/date/campus/subject.
     * This is intentionally separate from the legacy monthly aggregate so
     * existing payroll consumers keep their response contract while the page
     * gets a truthful daily comparison surface.
     */
    public function subjectUnitsTimeline(Request $request, SubjectUnitsTimelineService $timeline)
    {
        $range = $request->validate([
            'start' => 'nullable|required_with:end|date_format:Y-m-d',
            'end' => 'nullable|required_with:start|date_format:Y-m-d|after_or_equal:start',
        ]);
        if (!isset($range['start'], $range['end'])) {
            $taipeiNow = \Carbon\Carbon::now('Asia/Taipei');
            $range['start'] = $taipeiNow->copy()->startOfMonth()->toDateString();
            $range['end'] = $taipeiNow->copy()->endOfMonth()->toDateString();
        }

        $role = (string) $request->attributes->get('auth_role');
        $authorizedCampusIds = array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        $requestedBranch = $request->filled('branch_id') ? (int) $request->input('branch_id') : null;

        // An empty campus assignment is never equivalent to global scope.
        if ($role !== 'super_admin' && $authorizedCampusIds === []) {
            return response()->json($this->emptySubjectUnitsTimeline($range, $role, []));
        }
        if ($requestedBranch !== null && $role !== 'super_admin' && !in_array($requestedBranch, $authorizedCampusIds, true)) {
            return response()->json(['message' => '您沒有查看此分校資料的權限。'], 403);
        }

        $campusIds = $requestedBranch !== null ? [$requestedBranch] : $authorizedCampusIds;
        $teacherId = $role === 'teacher' ? (int) ($request->attributes->get('auth_teacher_id') ?? 0) : null;
        if ($role === 'teacher' && $teacherId <= 0) {
            \Illuminate\Support\Facades\Log::warning('[FinanceController::subjectUnitsTimeline] teacher identity missing');
            return response()->json($this->emptySubjectUnitsTimeline($range, $role, $campusIds));
        }

        $result = $timeline->build(
            \Carbon\Carbon::createFromFormat('Y-m-d', $range['start'], 'Asia/Taipei')->startOfDay(),
            \Carbon\Carbon::createFromFormat('Y-m-d', $range['end'], 'Asia/Taipei')->endOfDay(),
            $campusIds,
            $teacherId,
        );

        // Teachers are intentionally scoped to their own rows. That scope is
        // not a valid campus denominator, so never expose a self-only
        // percentage as if it were a campus contribution.
        if ($role === 'teacher') {
            $result['teacher_contributions'] = collect($result['teacher_contributions'])
                ->map(fn (array $contribution): array => [...$contribution, 'campus_proportion_pct' => null])
                ->values();
        }

        return response()->json(array_merge([
            'period' => ['start' => $range['start'], 'end' => $range['end']],
            'scope' => [
                'role' => $role,
                'branch_id' => $requestedBranch,
                'campus_ids' => $campusIds,
                'teacher_id' => $teacherId,
            ],
        ], $result));
    }

    private function emptySubjectUnitsTimeline(array $range, string $role, array $campusIds): array
    {
        return [
            'period' => ['start' => $range['start'], 'end' => $range['end']],
            'scope' => ['role' => $role, 'branch_id' => null, 'campus_ids' => $campusIds, 'teacher_id' => null],
            'entries' => [], 'days' => [], 'teacher_contributions' => [],
            'totals' => [
                'date' => null, 'regular_hours' => 0, 'tutoring_trial_hours' => 0,
                'regular_weighted' => 0, 'tutoring_trial_weighted' => 0,
                'regular_subject_count' => 0, 'tutoring_trial_subject_count' => 0,
                'payroll_subject_count' => 0, 'final_payroll_subject_count' => 0, 'session_count' => 0,
            ],
        ];
    }

    /**
     * Contracted session duration in minutes.
     * Priority: per-weekday contract > SessionDuration default > null (unknown).
     * Returns null when no contract data is available (caller should then fall back to actual times).
     */
    private function contractedDurationMinutes($studentClass, ?string $sessionDate, $session = null): ?int
    {
        // in-app #627: a one-off lesson counts its own scheduled length.
        $oneOff = LessonHours::oneOffMinutes($session?->IsContractException, $session?->StartTime, $session?->EndTime);
        if ($oneOff !== null) {
            return $oneOff;
        }
        if (!$studentClass) {
            return null;
        }
        if ($sessionDate) {
            try {
                $isoWeekday = \Carbon\Carbon::parse($sessionDate)->isoWeekday();
                $dur = (int) $studentClass->resolveSessionDurationForWeekday($isoWeekday);
                if ($dur >= 30) {
                    return $dur;
                }
            } catch (\Exception $ignored) {}
        }
        $dur = (int) ($studentClass->SessionDuration ?? 0);
        return $dur >= 30 ? $dur : null;
    }

    /**
     * Calculate teaching hours for payroll.
     * FR-005: Contracted duration takes priority over actual start/end times so that director's
     * annotation adjustments (e.g. 20:00 → 19:30) do not affect teacher pay.
     * Priority: per-weekday contracted duration > SessionDuration > actual times > 2h default.
     */
    private function calcHours(?string $startTime, ?string $endTime, $studentClass = null, ?string $sessionDate = null, $session = null): float
    {
        // FR-005: contracted duration takes precedence — see AI_REGRESSION_LESSONS §2026-04-17.
        $contracted = $this->contractedDurationMinutes($studentClass, $sessionDate, $session);
        if ($contracted !== null) {
            return $contracted / 60.0;
        }

        // Fallback: actual recorded start/end times
        if ($startTime && $endTime) {
            foreach (['H:i:s', 'H:i'] as $fmt) {
                $subLen = $fmt === 'H:i:s' ? 8 : 5;
                try {
                    $s = \Carbon\Carbon::createFromFormat($fmt, substr($startTime, 0, $subLen));
                    $e = \Carbon\Carbon::createFromFormat($fmt, substr($endTime,   0, $subLen));
                    if ($e > $s) {
                        // Preserve Carbon 2 absolute, whole-minute duration semantics.
                        return (int) $e->diffInMinutes($s, true) / 60.0;
                    }
                } catch (\Exception $ignored) {}
            }
        }
        return 2.0; // last-resort default
    }

    /**
     * GET /api/v1/me/week-hours (#6460, Founder 2026-12-19): the signed-in teacher's own taught hours this week
     * (Monday–Sunday, Taipei). Same attendance basis, payee resolution and hour length as part-time payroll; no pay.
     * Own lessons only, at every campus the teacher taught in — there is no campus filter because the row filter is the caller.
     */
    public function myWeekHours(Request $request)
    {
        $me = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $monday = \Carbon\Carbon::now('Asia/Taipei')->startOfWeek(\Carbon\Carbon::MONDAY);
        $from = $monday->toDateString();
        $to = $monday->copy()->addDays(6)->toDateString();

        $lessons = $this->ownTaughtLessons($me, $from, $to);

        return response()->json([
            'from' => $from,
            'to' => $to,
            'hours' => round($lessons->sum(fn ($r) => $this->buildSessionRow($r)['hours']), 2),
            'lessons' => $lessons->count(),
        ]);
    }

    /** Lessons the payee resolver gives to this user in a date range, at any campus. @return \Illuminate\Support\Collection<int, ClassSession> */
    private function ownTaughtLessons(int $me, string $from, string $to)
    {
        // Candidates only: every place the payee resolver can find the caller (sign-in, contract, a dated schedule row
        // such as a substitute, the lesson's learning record). The resolver below still decides whose lesson it is.
        return $me <= 0 ? collect() : $this->parttimeBaseQuery([], $from, $to)
            ->where(fn ($q) => $q->where('StudentSingIn.TeacherID', $me)
                ->orWhereHas('studentClass', fn ($c) => $c->where('TeacherID', $me))
                ->tap(fn ($c) => SubstituteScheduleService::orWhereTeacherScheduledOn($c, 'ClassSession.StudentClassID', 'ClassSession.SessionDate', $me))
                ->orWhereExists(fn ($s) => $s->from('LearningRecord')->whereColumn('LearningRecord.ClassSessionID', 'ClassSession.id')
                    ->whereNull('LearningRecord.VoidedAt')->where('LearningRecord.TeacherID', $me)))
            ->get()
            ->map(function ($record) {
                $record->TeacherID = $this->resolveParttimePayrollTeacherId($record);

                return $record;
            })
            ->toBase()
            ->groupBy('id')
            ->filter(fn ($lesson) => $lesson->pluck('TeacherID')->unique()->count() === 1)
            ->map(fn ($lesson) => $lesson->last())
            ->filter(fn ($record) => (int) $record->TeacherID === $me);
    }

    /**
     * GET /api/v1/me/month-pay?month=YYYY-MM (default: this month; past months allowed) (#6460, Founder 2026-12-19): a part-time teacher's own pay so far this month.
     * Per campus it is exactly the row the director's part-time payroll shows (locked snapshot or live calculation,
     * plus admin bonus); only the caller's row leaves this method. Behind require_pin like every payroll read.
     * Campuses = the caller's own plus wherever they taught or got a bonus this month, each computed alone as its director sees it.
     */
    public function myMonthPay(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }
        $user = $request->attributes->get('auth_user');
        $me = (int) ($user->id ?? 0);
        if ($me <= 0 || ($user->employment_type ?? 'full_time') !== 'part_time') {
            return response()->json(['code' => 'not_part_time'], 404);
        }

        $thisMonth = \Carbon\Carbon::now('Asia/Taipei')->format('Y-m');
        $month = $request->query('month', $thisMonth);
        $month = is_string($month) ? $month : '';
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) || $month > $thisMonth) {
            return response()->json(['error' => 'month must be YYYY-MM and not in the future'], 422);
        }
        $lockedCampuses = 0;
        $paidCampuses = 0;
        $levels = ['high_hours', 'junior_hours', 'elementary_hours', 'tutoring_hours'];
        $total = array_fill_keys(['salary', 'hours', 'lessons', 'admin_bonus', ...$levels], 0);
        $reasons = [];
        $sessions = [];
        $rules = [];
        $start = $month . '-01';
        $end = date('Y-m-t', strtotime($start));
        // ponytail: each campus's whole payroll is computed to read one row; fine for an on-demand tap, cache if it gets slow.
        // Payroll files a lesson under the campus where it was taught and a bonus under its own campus, so the caller's
        // bindings alone would miss a lesson taught elsewhere.
        $campusIds = collect((array) $request->attributes->get('auth_campus_ids', []))
            ->merge($this->ownTaughtLessons($me, $start, $end)
                ->map(fn ($r) => $r->studentClass->teaching_campus_id ?? $r->studentClass->student->CampusID ?? 0))
            ->merge(\App\Models\ParttimePayrollAdminBonus::where('month', $month)->where('teacher_id', $me)->pluck('campus_id'))
            ->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();
        foreach ($campusIds as $campusId) {
            $lockRow = PayrollMonthStatus::where('branch_id', $campusId)->where('month', $month)->first();
            $run = $this->lockedPayrollRun($lockRow);
            $ruleCtx = $this->resolvePayrollRule($campusId, $lockRow, $month);
            $rows = $run ? $this->buildParttimePayrollRowsFromSnapshot($run) : $this->buildParttimePayrollData($month, [$campusId], $ruleCtx);
            $row = collect($this->withAdminBonus($rows, [$campusId], $month))->first(fn ($r) => (int) $r['teacher_id'] === $me);
            if (!$row) {
                continue;
            }
            // The caller's own rates at this campus, resolved as buildSessionRow / buildConcurrencyBonusMap resolve them.
            $own = $ruleCtx['teacher_overrides'][$me] ?? $ruleCtx;
            $rates = $own['base_rates'] ?? config('payroll.base_rates', []);
            $rules[] = [
                'campus' => (string) (DB::table('Campus')->where('id', $campusId)->value('name') ?? ''),
                'base_rates' => array_map(fn ($level) => (int) ($rates[$level] ?? 300), array_combine(['high', 'junior', 'elementary', 'tutoring'], ['high', 'junior', 'elementary', 'tutoring'])),
                'concurrency_bonus' => (int) ($own['headcount_bonus'] ?? $ruleCtx['headcount_bonus'] ?? config('payroll.concurrency_bonus_per_student', 50)),
            ];
            $paidCampuses++;
            $lockedCampuses += $run ? 1 : 0;
            $total['salary'] += (int) $row['total_salary'];
            $total['hours'] += (float) $row['total_hours'];
            $total['lessons'] += (int) $row['session_count'];
            $total['admin_bonus'] += (int) $row['admin_bonus'];
            foreach ($levels as $level) {
                $total[$level] += (float) $row[$level];
            }
            if ($row['admin_bonus_reason']) {
                $reasons[] = $row['admin_bonus_reason'];
            }
            // Per-lesson lines, built the way the director's 逐堂明細 builds them (parttimePayrollSessions).
            if ($run) {
                $lines = $run->lines->where('teacher_id', $me)->map(fn ($line) => $line->payload ?: [])->all();
            } else {
                $mine = $this->parttimePayrollRecords([$campusId], $start, $end)->filter(fn ($r) => (int) $r->TeacherID === $me)->values();
                $bonusMap = $this->buildConcurrencyBonusMap($mine, $this->buildRateMap($mine, $ruleCtx), $ruleCtx);
                $lines = $mine->map(fn ($r) => $this->buildSessionRow($r, $ruleCtx, $bonusMap))->all();
            }
            foreach ($lines as $line) {
                $sessions[] = \Illuminate\Support\Arr::only($line, ['session_date', 'start_time', 'end_time', 'student_name', 'subject', 'level_label',
                    'class_type', 'hours', 'base_rate', 'effective_rate', 'concurrency_bonus_amount', 'session_salary']);
            }
        }
        usort($sessions, fn ($a, $b) => [$a['session_date'] ?? '', $a['start_time'] ?? ''] <=> [$b['session_date'] ?? '', $b['start_time'] ?? '']);

        return response()->json([
            // locked = every campus that pays the caller this month has closed it: the number is final.
            'locked' => $paidCampuses > 0 && $lockedCampuses === $paidCampuses,
            'month' => $month, 'salary' => $total['salary'], 'hours' => round($total['hours'], 2), 'lessons' => $total['lessons'],
            'level_hours' => array_map(fn ($level) => round($total[$level], 2), array_combine(['high', 'junior', 'elementary', 'tutoring'], $levels)),
            'admin_bonus' => $total['admin_bonus'], 'admin_bonus_reason' => implode('；', $reasons) ?: null,
            'sessions' => $sessions,
            // Usually one campus; several only when the caller teaches at campuses with different rates.
            'rules' => collect($rules)->unique(fn ($rule) => json_encode([$rule['base_rates'], $rule['concurrency_bonus']]))->values()->all(),
        ]);
    }

    // ── Parttime Payroll ────────────────────────────────────────────

    /**
     * GET /api/v1/finance/parttime-payroll
     * Summary + per-teacher salary for part-time teachers in a given month.
     */
    public function parttimePayroll(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $month = $request->input('month');
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            return response()->json(['error' => 'month parameter required (YYYY-MM)'], 422);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = $request->filled('branch_id') ? (int) $request->input('branch_id') : ($campusIds[0] ?? null);
        if ($branchId && !$this->branchInScope($request, $branchId)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $lockRow  = $branchId ? PayrollMonthStatus::where('branch_id', $branchId)->where('month', $month)->first() : null;
        $ruleCtx  = $this->resolvePayrollRule($branchId, $lockRow, $month);

        $lockedRun = $this->lockedPayrollRun($lockRow);
        $anomalies = $lockedRun ? ($lockedRun->anomalies ?? []) : $this->parttimePayrollAnomalies($campusIds, $month . '-01', date('Y-m-t', strtotime($month . '-01')));
        $unmarkedLessons = $lockedRun ? [] : $this->parttimeUnmarkedLessons($campusIds, $month . '-01', date('Y-m-t', strtotime($month . '-01')));
        $rows = $lockedRun
            ? $this->buildParttimePayrollRowsFromSnapshot($lockedRun)
            : $this->buildParttimePayrollData($month, $campusIds, $ruleCtx);
        $rows = $this->withAdminBonus($rows, $lockedRun ? [(int) $lockedRun->branch_id] : $campusIds, $month);

        if ($request->filled('search')) {
            $q = mb_strtolower($request->input('search'));
            $rows = array_filter($rows, fn ($r) => str_contains(mb_strtolower($r['teacher_name']), $q));
            $rows = array_values($rows);
        }

        $sort = $request->input('sort', 'salary_desc');
        usort($rows, match ($sort) {
            'salary_asc'  => fn ($a, $b) => $a['total_salary'] <=> $b['total_salary'],
            'hours_desc'  => fn ($a, $b) => $b['total_hours'] <=> $a['total_hours'],
            'name_asc'    => fn ($a, $b) => strcmp($a['teacher_name'], $b['teacher_name']),
            default       => fn ($a, $b) => $b['total_salary'] <=> $a['total_salary'],
        });

        $totalSalary = array_sum(array_column($rows, 'total_salary'));
        $totalHours  = round(array_sum(array_column($rows, 'total_hours')), 2);
        $teacherCount = count($rows);

        $branchName = $branchId ? (DB::table('Campus')->where('id', $branchId)->value('name') ?? '') : '';

        return response()->json([
            'summary' => [
                'total_salary'    => $totalSalary,
                'total_hours'     => $totalHours,
                'teacher_count'   => $teacherCount,
                'avg_hourly_rate' => $totalHours > 0 ? round($totalSalary / $totalHours) : 0,
                'month'           => $month,
                'branch_id'       => $branchId,
                'branch_name'     => $branchName,
                'lock_status'     => $lockRow->status ?? 'draft',
                'locked_at'       => $lockRow->locked_at ?? null,
                'locked_by'       => $lockRow->locked_by ?? null,
                'rule_version_id' => $ruleCtx['rule_id'] ?? null,
                'payroll_basis'   => 'attendance',
                'anomaly_count'   => count($anomalies),
                'anomalies'       => array_values($anomalies),
                'unmarked_count'  => count($unmarkedLessons),
                'unmarked_lessons' => $unmarkedLessons,
            ],
            'teachers' => $rows,
        ]);
    }

    /**
     * GET /api/v1/finance/parttime-payroll/{teacherId}/sessions
     */
    public function parttimePayrollSessions(Request $request, int $teacherId)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $month = $request->input('month');
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            return response()->json(['error' => 'month parameter required (YYYY-MM)'], 422);
        }

        $campusIds  = $this->getCampusIds($request);
        $startDate  = $month . '-01';
        $endDate    = date('Y-m-t', strtotime($startDate));
        $maxPerPage = config('payroll.max_per_page', 200);
        $perPage    = min((int) $request->input('per_page', 50), $maxPerPage);
        $page       = max((int) $request->input('page', 1), 1);

        $branchId = $request->filled('branch_id') ? (int) $request->input('branch_id') : ($campusIds[0] ?? null);
        if ($branchId && !$this->branchInScope($request, $branchId)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $lockRow  = $branchId ? PayrollMonthStatus::where('branch_id', $branchId)->where('month', $month)->first() : null;
        $ruleCtx  = $this->resolvePayrollRule($branchId, $lockRow, $month);

        $lockedRun = $this->lockedPayrollRun($lockRow);
        if ($lockedRun) {
            return $this->parttimePayrollSnapshotSessions($lockedRun, $teacherId, $perPage, $page);
        }

        $allTeacherRecords = $this->parttimePayrollRecords($campusIds, $startDate, $endDate)
            ->filter(fn ($r) => (int) $r->TeacherID === $teacherId)
            ->sortBy(fn ($r) => (string) $r->SessionDate)
            ->values();

        $total    = $allTeacherRecords->count();
        $lastPage = max(1, (int) ceil($total / $perPage));

        $rateMap  = $this->buildRateMap($allTeacherRecords, $ruleCtx);
        $segmentsMap = [];
        $bonusMap = $this->buildConcurrencyBonusMap($allTeacherRecords, $rateMap, $ruleCtx, $segmentsMap);

        $records = $allTeacherRecords->slice(($page - 1) * $perPage, $perPage)->values();

        $teacherName = TeacherProfileDirectory::nameFor((int) $teacherId, 'Unknown');

        $sessions   = [];
        $sumSalary  = 0;
        $sumHours   = 0.0;

        foreach ($records as $r) {
            $row = $this->buildSessionRow($r, $ruleCtx, $bonusMap);
            // #614：附上併堂時段明細（僅歸屬 LR 有值），供前端呈現「本段採用最高時薪」。
            $row['concurrency_segments'] = $segmentsMap[$r->id] ?? [];
            $sessions[] = $row;
            $sumSalary += $row['session_salary'];
            $sumHours  += $row['hours'];
        }

        if ($total > $perPage) {
            $fullRows = $this->buildParttimePayrollData($month, $campusIds, $ruleCtx);
            $teacherRow = collect($fullRows)->firstWhere('teacher_id', $teacherId);
            $sumSalary = $teacherRow['total_salary'] ?? $sumSalary;
            $sumHours  = $teacherRow['total_hours'] ?? $sumHours;
        }

        return response()->json([
            'teacher' => [
                'teacher_id'    => $teacherId,
                'teacher_name'  => $teacherName,
                'total_salary'  => $sumSalary,
                'total_hours'   => round($sumHours, 2),
                'session_count' => $total,
            ],
            'sessions' => $sessions,
            'meta' => [
                'current_page' => $page,
                'last_page'    => $lastPage,
                'per_page'     => $perPage,
                'total'        => $total,
            ],
        ]);
    }

    /**
     * GET /api/v1/finance/parttime-payroll/export
     */
    public function parttimePayrollExport(Request $request): StreamedResponse
    {
        if (!config('payroll.enabled', true)) {
            abort(503, 'Payroll feature is disabled');
        }

        $month = $request->input('month');
        if (!$month || !preg_match('/^\d{4}-\d{2}$/', $month)) {
            abort(422, 'month parameter required (YYYY-MM)');
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = $request->filled('branch_id') ? (int) $request->input('branch_id') : ($campusIds[0] ?? null);
        if ($branchId && !$this->branchInScope($request, $branchId)) {
            abort(403, 'Forbidden');
        }
        $branchName = $branchId ? (DB::table('Campus')->where('id', $branchId)->value('name') ?? 'all') : 'all';

        $startDate = $month . '-01';
        $endDate   = date('Y-m-t', strtotime($startDate));

        $lockRow   = $branchId ? PayrollMonthStatus::where('branch_id', $branchId)->where('month', $month)->first() : null;
        $ruleCtx   = $this->resolvePayrollRule($branchId, $lockRow, $month);

        $lockedRun = $this->lockedPayrollRun($lockRow);
        if ($lockedRun) {
            return $this->exportPayrollSnapshot($lockedRun, $branchName, $month);
        }

        $allRecords = $this->parttimePayrollRecords($campusIds, $startDate, $endDate);
        $totalRows = $allRecords->count();
        $maxExport = config('payroll.max_export_rows', 5000);
        if ($totalRows > $maxExport) {
            abort(422, "Too many rows ({$totalRows}). Max export is {$maxExport}. Please narrow your scope.");
        }

        $teacherRows = $this->withAdminBonus($this->buildParttimePayrollData($month, $campusIds, $ruleCtx), $campusIds, $month);
        $rateMap  = $this->buildRateMap($allRecords, $ruleCtx);
        $bonusMap = $this->buildConcurrencyBonusMap($allRecords, $rateMap, $ruleCtx);

        $filename = "兼職薪資_{$branchName}_{$month}.csv";

        return response()->streamDownload(function () use ($teacherRows, $allRecords, $ruleCtx, $bonusMap) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

            $this->putCsv($out, ['老師姓名', '總時數', '高中時數', '國中時數', '國小時數', '輔導時數', '應付薪資', '堂次數', '費率來源', '行政加給(已含於應付薪資)', '行政加給原因']);
            foreach ($teacherRows as $t) {
                $this->putCsv($out, [
                    $t['teacher_name'], $t['total_hours'], $t['high_hours'],
                    $t['junior_hours'], $t['elementary_hours'], $t['tutoring_hours'],
                    $t['total_salary'], $t['session_count'],
                    ($t['rule_source'] ?? 'branch_default') === 'teacher_override' ? '個別費率' : '分校預設',
                    $t['admin_bonus'] ?? 0, $t['admin_bonus_reason'] ?? '',
                ]);
            }

            $this->putCsv($out, []);
            $this->putCsv($out, ['日期', '老師', '學生', '科目', '學段', '課型', '時數', '基礎時薪', '人數加成', '併堂加給', '實際時薪', '堂次薪資', '費率來源']);

            foreach ($allRecords->sortBy('id') as $r) {
                $row = $this->buildSessionRow($r, $ruleCtx, $bonusMap);
                $this->putCsv($out, [
                    $row['session_date'], $row['teacher_name'] ?? '', $row['student_name'],
                    $row['subject'], $row['level_label'], $row['class_type'],
                    $row['hours'], $row['base_rate'], $row['headcount_bonus'],
                    $row['concurrency_bonus_amount'], $row['effective_rate'], $row['session_salary'],
                    ($row['rule_source'] ?? 'branch_default') === 'teacher_override' ? '個別費率' : '分校預設',
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * POST /api/v1/finance/parttime-payroll/lock
     */
    public function parttimePayrollLock(Request $request)
    {
        $month    = $request->input('month');
        $branchId = (int) $request->input('branch_id');
        if (!$month || !$branchId) {
            return response()->json(['error' => 'month and branch_id required'], 422);
        }
        if (!$this->branchInScope($request, $branchId)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $row = PayrollMonthStatus::firstOrCreate(
            ['branch_id' => $branchId, 'month' => $month],
            ['status' => 'draft']
        );

        $authUser = $request->attributes->get('auth_user');
        $userId   = $authUser ? (int) $authUser->id : null;
        $campusIds = $this->getCampusIds($request);

        return DB::transaction(function () use ($row, $branchId, $month, $userId, $campusIds) {
            $row = PayrollMonthStatus::whereKey($row->id)->lockForUpdate()->firstOrFail();
            if ($row->status === 'locked') {
                return response()->json(['error' => 'Already locked'], 422);
            }
            $startDate = $month . '-01';
            $endDate = date('Y-m-t', strtotime($startDate));
            $anomalies = $this->parttimePayrollAnomalies($campusIds, $startDate, $endDate);
            if ($anomalies) {
                return response()->json([
                    'error' => 'Payroll contains attendance anomalies; resolve them before locking.',
                    'anomaly_count' => count($anomalies),
                    'anomalies' => array_values($anomalies),
                ], 422);
            }
            $currentRule = PayrollBranchRule::latestForBranch($branchId);
            $teacherMap  = PayrollTeacherBranchRule::latestMapForBranch($branchId, $endDate);

            $teacherSnapshots = [];
            foreach ($teacherMap as $tid => $rule) {
                $teacherSnapshots[(string) $tid] = $rule->id;
            }

            $ruleCtx = $this->resolvePayrollRule($branchId, $row, $month);
            $records = $this->parttimePayrollRecords($campusIds, $startDate, $endDate);
            $sessionIds = $records->pluck('id')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
            sort($sessionIds);
            if ($sessionIds !== []) {
                // Serialize concurrent campus locks per ClassSession PK (ascending order avoids deadlocks)
                // and perform InnoDB current reads (bypassing REPEATABLE READ stale snapshots) on
                // ClassSession, StudentClass, Student, and other campuses' locked/paid runs via run_id index.
                $currentSessions = ClassSession::query()
                    ->whereIn('id', $sessionIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get(['id', 'StudentClassID', 'Status'])
                    ->keyBy('id');
                $classIds = $currentSessions->pluck('StudentClassID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
                sort($classIds);
                $currentClasses = $classIds === [] ? collect() : StudentClass::query()
                    ->whereIn('ID', $classIds)
                    ->orderBy('ID')
                    ->lockForUpdate()
                    ->get(['ID', 'StudentID', 'teaching_campus_id'])
                    ->keyBy('ID');
                $studentIds = $currentClasses->pluck('StudentID')->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values()->all();
                sort($studentIds);
                $studentCampuses = $studentIds === [] ? [] : DB::table('Student')
                    ->whereIn('id', $studentIds)
                    ->orderBy('id')
                    ->sharedLock()
                    ->pluck('CampusID', 'id')
                    ->map(fn ($cid) => (int) $cid)
                    ->all();

                $allowedCampusSet = array_flip(array_values(array_unique(array_filter(array_map('intval', $campusIds ?: [$branchId]), fn ($id) => $id > 0))));
                foreach ($sessionIds as $sid) {
                    $cs = $currentSessions->get($sid);
                    $sc = $cs ? $currentClasses->get((int) $cs->StudentClassID) : null;
                    $effectiveCampus = $sc
                        ? ((int) ($sc->teaching_campus_id ?? 0) ?: ($studentCampuses[(int) $sc->StudentID] ?? 0))
                        : 0;
                    if (!$cs || (string) $cs->Status === 'cancelled' || $effectiveCampus <= 0 || !isset($allowedCampusSet[$effectiveCampus])) {
                        return response()->json([
                            'error' => '部分堂次的授課分校或狀態已變更，請重新整理後再鎖帳。',
                            'conflicting_session_ids' => [$sid],
                        ], 409);
                    }
                }

                $otherLockedRunIds = PayrollRun::query()
                    ->where('month', $month)
                    ->whereIn('status', ['locked', 'paid'])
                    ->where('branch_id', '!=', $branchId)
                    ->orderBy('id')
                    ->sharedLock()
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $conflictingSessionIds = $otherLockedRunIds === [] ? [] : PayrollRunLine::query()
                    ->whereIn('run_id', $otherLockedRunIds)
                    ->whereIn('class_session_id', $sessionIds)
                    ->sharedLock()
                    ->pluck('class_session_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();
                if ($conflictingSessionIds !== []) {
                    return response()->json([
                        'error' => '部分堂次已於其他分校完成薪資鎖帳，請先核對或重開原分校薪資單後再鎖帳。',
                        'conflicting_session_ids' => $conflictingSessionIds,
                    ], 409);
                }
            }
            $rateMap = $this->buildRateMap($records, $ruleCtx);
            $segments = [];
            $bonusMap = $this->buildConcurrencyBonusMap($records, $rateMap, $ruleCtx, $segments);

            $run = PayrollRun::create([
                'branch_id' => $branchId,
                'month' => $month,
                'status' => 'locked',
                'locked_by' => $userId,
                'locked_at' => now(),
                'rule_version_id' => $currentRule?->id,
                'teacher_rule_snapshots' => !empty($teacherSnapshots) ? $teacherSnapshots : null,
                'anomalies' => [],
                'anomaly_count' => 0,
            ]);

            foreach ($records as $record) {
                $payload = $this->buildSessionRow($record, $ruleCtx, $bonusMap);
                $payload['concurrency_segments'] = $segments[$record->id] ?? [];
                PayrollRunLine::create([
                    'run_id' => $run->id,
                    'class_session_id' => (int) $record->id,
                    'student_sign_in_id' => isset($record->StudentSignInID) ? (int) $record->StudentSignInID : null,
                    'teacher_id' => (int) $record->TeacherID,
                    'session_date' => $payload['session_date'] ?: null,
                    'hours' => $payload['hours'],
                    'base_rate' => $payload['base_rate'],
                    'headcount_bonus' => $payload['headcount_bonus'],
                    'concurrency_bonus_amount' => $payload['concurrency_bonus_amount'],
                    'effective_rate' => $payload['effective_rate'],
                    'session_salary' => $payload['session_salary'],
                    'attendance_status' => $record->AttendanceStatus ?? null,
                    'rule_source' => $payload['rule_source'] ?? null,
                    'payload' => $payload,
                ]);
            }

            $row->update([
                'status'                 => 'locked',
                'locked_by'              => $userId,
                'locked_at'              => now(),
                'rule_version_id'        => $currentRule?->id,
                'teacher_rule_snapshots' => !empty($teacherSnapshots) ? $teacherSnapshots : null,
                'current_run_id'         => $run->id,
            ]);

            PayrollAuditLog::create([
                'branch_id'  => $branchId,
                'month'      => $month,
                'action'     => 'lock',
                'user_id'    => $userId,
                'created_at' => now(),
            ]);

            return response()->json(['ok' => true, 'status' => 'locked']);
        }, 3);
    }

    /**
     * POST /api/v1/finance/parttime-payroll/reopen (super_admin only)
     */
    public function parttimePayrollReopen(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin') {
            return response()->json(['error' => 'Only super_admin can reopen'], 403);
        }

        $month    = $request->input('month');
        $branchId = (int) $request->input('branch_id');
        $reason   = $request->input('reason', '');
        if (!$month || !$branchId || trim((string) $reason) === '') {
            return response()->json(['error' => 'month, branch_id and reason required'], 422);
        }

        $row = PayrollMonthStatus::where('branch_id', $branchId)->where('month', $month)->first();
        if (!$row || $row->status !== 'locked') {
            return response()->json(['error' => 'Not locked'], 422);
        }

        $authUser = $request->attributes->get('auth_user');
        $userId   = $authUser ? (int) $authUser->id : null;
        if ($row->current_run_id) {
            PayrollRun::whereKey($row->current_run_id)->update([
                'status' => 'reopened', 'reopened_by' => $userId,
                'reopened_at' => now(), 'reopen_reason' => $reason,
            ]);
        }
        $row->update(['status' => 'draft', 'locked_by' => null, 'locked_at' => null, 'rule_version_id' => null, 'teacher_rule_snapshots' => null, 'current_run_id' => null]);

        PayrollAuditLog::create([
            'branch_id'  => $branchId,
            'month'      => $month,
            'action'     => 'reopen',
            'user_id'    => $userId,
            'reason'     => $reason,
            'created_at' => now(),
        ]);

        return response()->json(['ok' => true, 'status' => 'draft']);
    }

    // ── Parttime Payroll helpers ─────────────────────────────────────

    /**
     * #5776 Phase 4: part-time / teacher payroll follows the course's effective teaching campus
     * (COALESCE(teaching_campus_id, Student.CampusID)), while billing/revenue stays at Student.CampusID.
     *
     * @param  array<int, int>  $campusIds
     * @return list<int>
     */
    private function teachingCampusClassIds(array $campusIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $campusIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return DB::table('StudentClass as sc')
            ->join('Student as st', 'st.id', '=', 'sc.StudentID')
            ->where(function ($q) use ($ids) {
                $q->whereIn('sc.teaching_campus_id', $ids)
                    ->orWhere(fn ($own) => $own->whereNull('sc.teaching_campus_id')->whereIn('st.CampusID', $ids));
            })
            ->pluck('sc.ID')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Scope a StudentClass+Student joined query (`sc` and `st`) to courses taught at $campusIds.
     *
     * @param  array<int, int>  $campusIds
     */
    private function scopeJoinedCoursesToTeachingCampuses(mixed $query, array $campusIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $campusIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            $query->whereRaw('1=0');

            return;
        }
        $query->where(function ($q) use ($ids) {
            $q->whereIn('sc.teaching_campus_id', $ids)
                ->orWhere(fn ($own) => $own->whereNull('sc.teaching_campus_id')->whereIn('st.CampusID', $ids));
        });
    }

    /**
     * #5776 Phase 4: preserve immutable attribution of sessions already locked/paid under another campus's run,
     * so switching attribution from billing campus to teaching campus can never double-pay a pre-locked month.
     *
     * @param  array<int, int>  $campusIds
     */
    private function excludeLockedInOtherCampuses(mixed $query, string $sessionIdColumn, array $campusIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $campusIds), fn ($id) => $id > 0)));
        if ($ids === []) {
            return;
        }
        $query->whereNotExists(function ($sub) use ($sessionIdColumn, $ids) {
            $sub->select(DB::raw(1))
                ->from('payroll_run_lines as prl_other')
                ->join('payroll_runs as pr_other', 'pr_other.id', '=', 'prl_other.run_id')
                ->whereColumn('prl_other.class_session_id', $sessionIdColumn)
                ->whereIn('pr_other.status', ['locked', 'paid'])
                ->whereNotIn('pr_other.branch_id', $ids);
        });
    }

    private function parttimeBaseQuery(array $campusIds, string $startDate, string $endDate)
    {
        $branchFiltered = !empty($campusIds);
        $ids = array_values(array_unique(array_filter(array_map('intval', $campusIds), fn ($id) => $id > 0)));

        // 薪資以「有效到班點名」為準，不再依賴評量表是否填寫或核准。
        // 舊版資料允許同一堂次有多筆有效點名，鎖帳前需逐筆檢查異常。
        // 兼職歸屬老師於 parttimePayrollRecords() 依代課課表解析，不在 SQL 層過濾 TeacherID。
        // #5776 Phase 4: 兼職薪資依實際授課分校（COALESCE(teaching_campus_id, Student.CampusID)）歸屬。
        $query = ClassSession::query()
            ->select('ClassSession.*', 'StudentSingIn.id as StudentSignInID', 'StudentSingIn.Status as AttendanceStatus', 'StudentSingIn.TeacherID as TeacherID')
            ->join('StudentSingIn', 'StudentSingIn.ClassSessionID', '=', 'ClassSession.id')
            ->whereNull('StudentSingIn.VoidedAt')
            ->whereIn('StudentSingIn.Status', AttendanceStatus::payableCodes())
            ->where('ClassSession.Status', '!=', 'cancelled')
            ->whereBetween('ClassSession.SessionDate', [$startDate, $endDate])
            ->with(['studentClass.student', 'subject']);

        if ($branchFiltered && empty($ids)) {
            $query->whereRaw('1=0');
        } elseif ($branchFiltered) {
            $this->excludeLockedInOtherCampuses($query, 'ClassSession.id', $ids);
        }

        // Founder 2026-12-08 (in-app #633/#646): trial lessons are paid like regular lessons (rate by grade level).
        // A trial hold is not a lesson; it is paid once it becomes a real trial lesson with attendance.
        $query->whereHas('studentClass', function ($q) use ($branchFiltered, $ids) {
            if ($branchFiltered && !empty($ids)) {
                $q->where(function ($loc) use ($ids) {
                    $loc->whereIn('teaching_campus_id', $ids)
                        ->orWhere(function ($own) use ($ids) {
                            $own->whereNull('teaching_campus_id')
                                ->whereHas('student', fn ($st) => $st->whereIn('CampusID', $ids));
                        });
                });
            }
        });

        return $query;
    }

    /** @return array<int, int> */
    private function partTimeTeacherUserIds(): array
    {
        return DB::table('User')
            ->where('employment_type', 'part_time')
            ->whereIn('type', ['T', 'D'])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function resolveParttimePayrollTeacherId(object $record): int
    {
        // TD-076 flag on: the occurrence's resolved teacher is the payee (live row / makeup LearningRecord, else contract).
        $v2 = SubstituteScheduleService::occurrence((int) $record->StudentClassID, $record->SessionDate, $record->StartTime);
        if ($v2 !== null) {
            return $v2[0];
        }

        $sub = SubstituteScheduleService::resolveSubstituteUserId(
            (int) $record->StudentClassID,
            $record->SessionDate,
            $record->StartTime
        );
        if ($sub !== null) {
            return $sub;
        }

        $signInTeacherId = (int) ($record->TeacherID ?? 0);
        if ($signInTeacherId > 0) {
            return $signInTeacherId;
        }

        return (int) ($record->studentClass->TeacherID ?? 0);
    }

    /** @return \Illuminate\Support\Collection<int, ClassSession> */
    private function parttimePayrollRecords(array $campusIds, string $startDate, string $endDate)
    {
        $partTimeTeacherIds = array_flip($this->partTimeTeacherUserIds());

        return $this->parttimeBaseQuery($campusIds, $startDate, $endDate)
            ->get()
            ->map(function ($record) {
                $record->TeacherID = $this->resolveParttimePayrollTeacherId($record);

                return $record;
            })
            ->toBase()
            ->groupBy('id')
            ->filter(fn ($lesson) => $lesson->pluck('TeacherID')->unique()->count() === 1)
            ->map(fn ($lesson) => $lesson->last())
            ->filter(fn ($record) => isset($partTimeTeacherIds[(int) $record->TeacherID]))
            ->values();
    }

    private function lockedPayrollRun(?PayrollMonthStatus $status): ?PayrollRun
    {
        if (!$status || $status->status !== 'locked' || !$status->current_run_id) {
            return null;
        }

        return PayrollRun::with('lines')
            ->whereKey($status->current_run_id)
            ->where('status', 'locked')
            ->first();
    }

    /** @return array<int, array<string, mixed>> */
    private function parttimePayrollAnomalies(array $campusIds, string $startDate, string $endDate): array
    {
        $partTimeIdSet = array_flip($this->partTimeTeacherUserIds());
        $query = DB::table('ClassSession as cs')
            ->join('StudentSingIn as si', 'si.ClassSessionID', '=', 'cs.id')
            ->leftJoin('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
            ->leftJoin('Subject as su', 'su.id', '=', 'sc.SubjectID')
            ->whereNull('si.VoidedAt')
            ->whereIn('si.Status', AttendanceStatus::payableCodes())
            ->where('cs.Status', '!=', 'cancelled')
            ->whereBetween('cs.SessionDate', [$startDate, $endDate])
            ->select([
                'cs.id as class_session_id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'cs.Status as session_status',
                'si.id as student_sign_in_id', 'si.Status as attendance_status', 'si.TeacherID', 'sc.StudentID', 'sc.ClassType', 'sc.TeacherID as ContractTeacherID',
                'st.name as student_name', 'su.Subject_Name as subject_name',
            ]);

        if (!empty($campusIds)) {
            $this->scopeJoinedCoursesToTeachingCampuses($query, $campusIds);
            $this->excludeLockedInOtherCampuses($query, 'cs.id', $campusIds);
        }

        $rows = $query->get();
        $anomalies = [];
        $seen = [];
        $teachersByLesson = [];
        $rowOf = [];

        foreach ($rows as $row) {
            $effectiveTeacherId = $this->resolveParttimePayrollTeacherId((object) [
                'StudentClassID' => (int) ($row->StudentClassID ?? 0),
                'SessionDate' => $row->SessionDate,
                'StartTime' => $row->StartTime,
                'TeacherID' => $row->TeacherID,
                'studentClass' => (object) ['TeacherID' => $row->ContractTeacherID ?? 0],
            ]);
            $key = (int) $row->class_session_id;
            $teachersByLesson[$key][$effectiveTeacherId] = true;
            if ($effectiveTeacherId <= 0 || !isset($partTimeIdSet[$effectiveTeacherId])) {
                continue;
            }

            $seen[$key][] = (int) $row->student_sign_in_id;
            $rowOf[$key] = $row;
            $add = function (string $code, string $message) use (&$anomalies, $row, $key): void {
                $anomalies[] = [
                    'code' => $code,
                    'message' => $message,
                    'class_session_id' => $key,
                    'student_sign_in_id' => (int) $row->student_sign_in_id,
                    'session_date' => $row->SessionDate ? substr((string) $row->SessionDate, 0, 10) : null,
                ] + self::payrollLessonLabel($row);
            };

            if (!$row->StartTime || !$row->EndTime) {
                $add('missing_time', '堂次缺少開始或結束時間');
            }
            if ((string) $row->session_status === 'cancelled') {
                $add('cancelled_session', '已取消堂次仍有有效點名');
            }

            $expected = AttendanceStatus::sessionStatus((string) $row->attendance_status);
            $actual = (string) ($row->session_status ?? '');
            $statusMatches = $actual === $expected || ($expected === 'attended' && $actual === 'completed');
            if ($actual !== '' && !$statusMatches) {
                $add('status_mismatch', '點名狀態與堂次狀態不一致');
            }
        }

        foreach ($seen as $sessionId => $signInIds) {
            $conflictingTeachers = count($teachersByLesson[$sessionId]) > 1;
            if ($conflictingTeachers || count($signInIds) > 1) {
                $anomalies[] = [
                    'code' => 'duplicate_attendance',
                    'message' => $conflictingTeachers
                        ? '授課老師待確認：同一堂的有效點名對應不同老師，請核對並更正點名後再計薪。'
                        : '同一堂存在多筆有效點名',
                    'class_session_id' => (int) $sessionId,
                    'student_sign_in_id' => null,
                    'session_date' => $rowOf[$sessionId]->SessionDate ? substr((string) $rowOf[$sessionId]->SessionDate, 0, 10) : null,
                ] + self::payrollLessonLabel($rowOf[$sessionId]);
            }
        }

        return $anomalies;
    }

    /**
     * 已結束卻沒有任何有效點名的堂次不會進薪資。僅提醒，不計入 anomalies，也不擋鎖帳。
     *
     * @return array<int, array<string, mixed>>
     */
    /** in-app #482: who / what / when for a payroll notice row, so staff never read a bare 堂次 id. */
    private static function payrollLessonLabel(object $row): array
    {
        $hm = static fn ($t) => $t ? substr((string) $t, 0, 5) : null;

        return [
            'student_class_id' => (int) ($row->StudentClassID ?? 0) ?: null,
            'start_time' => $hm($row->StartTime ?? null),
            'end_time' => $hm($row->EndTime ?? null),
            'student_name' => ($row->student_name ?? null) !== null ? (string) $row->student_name : null,
            'subject_name' => ($row->subject_name ?? null) !== null ? (string) $row->subject_name : null,
        ];
    }

    private function parttimeUnmarkedLessons(array $campusIds, string $startDate, string $endDate): array
    {
        $partTimeIdSet = array_flip($this->partTimeTeacherUserIds());
        $lessons = [];
        $unmarked = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->leftJoin('Student as st', 'st.id', '=', 'sc.StudentID')
            ->leftJoin('Subject as su', 'su.id', '=', 'sc.SubjectID')
            // Only lessons with no recorded outcome: leave / excused / voided keep no attendance on purpose.
            ->whereIn(DB::raw('LOWER(TRIM(cs.Status))'), ['scheduled', 'completed', 'attended'])
            ->whereBetween('cs.SessionDate', [$startDate, $endDate])
            ->where('cs.SessionDate', '<=', date('Y-m-d'))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('StudentSingIn as si')
                ->whereColumn('si.ClassSessionID', 'cs.id')->whereNull('si.VoidedAt'))
            ->select(['cs.id', 'cs.StudentClassID', 'cs.SessionDate', 'cs.StartTime', 'cs.EndTime', 'sc.TeacherID as ContractTeacherID',
                'st.name as student_name', 'su.Subject_Name as subject_name']);
        if (!empty($campusIds)) {
            $this->scopeJoinedCoursesToTeachingCampuses($unmarked, $campusIds);
        }

        // ponytail: per-row payee lookup, same cost model as the sign-in loop above; batch if month volume grows.
        foreach ($unmarked->get() as $row) {
            $date = substr((string) $row->SessionDate, 0, 10);
            if ($row->EndTime && !ContractSessionSchedule::sessionEndedByEndTime($date, (string) $row->EndTime)) {
                continue;
            }
            $teacherId = $this->resolveParttimePayrollTeacherId((object) [
                'StudentClassID' => (int) $row->StudentClassID,
                'SessionDate' => $row->SessionDate,
                'StartTime' => $row->StartTime,
                'TeacherID' => 0,
                'studentClass' => (object) ['TeacherID' => $row->ContractTeacherID ?? 0],
            ]);
            if ($teacherId > 0 && isset($partTimeIdSet[$teacherId])) {
                $lessons[] = [
                    'code' => 'unmarked_attendance',
                    'message' => '已結束但沒有點名，不會算進薪資',
                    'class_session_id' => (int) $row->id,
                    'student_sign_in_id' => null,
                    'session_date' => $date,
                ] + self::payrollLessonLabel($row);
            }
        }

        return $lessons;
    }

    private function branchInScope(Request $request, int $branchId): bool
    {
        return $request->attributes->get('auth_role') === 'super_admin'
            || in_array($branchId, array_map('intval', $request->attributes->get('auth_campus_ids', [])), true);
    }

    /** Neutralise spreadsheet formulas in free-text cells. */
    /** Every exported cell is user-entered somewhere: a text cell starting with = + - @ tab or CR gets a leading ' so spreadsheets never run it. */
    private function putCsv($out, array $row): void
    {
        fputcsv($out, array_map(fn ($v) => is_string($v) && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v, $row));
    }

    /** #4971: add the manual 行政加給 as its own field and into total_salary (bonus-only teachers get a row). */
    /** Same campus scope as the attendance rows ([] = every campus, as parttimeBaseQuery); a teacher's bonuses across campuses add up. */
    private function withAdminBonus(array $rows, array $campusIds, string $month): array
    {
        $bonuses = \App\Models\ParttimePayrollAdminBonus::where('month', $month)
            ->when(!empty($campusIds), fn ($q) => $q->whereIn('campus_id', $campusIds))
            ->orderBy('campus_id')->get()->groupBy('teacher_id')
            ->map(fn ($g) => (object) ['amount' => (int) $g->sum('amount'), 'reason' => $g->pluck('reason')->implode('；')]);
        $names = $bonuses->isEmpty() ? [] : TeacherProfileDirectory::names();
        $seen = [];
        foreach ($rows as &$r) {
            $b = $bonuses->get((int) $r['teacher_id']);
            $r['admin_bonus'] = $b ? (int) $b->amount : 0;
            $r['admin_bonus_reason'] = $b ? $b->reason : null;
            $r['total_salary'] = (int) $r['total_salary'] + $r['admin_bonus'];
            $seen[(int) $r['teacher_id']] = true;
        }
        unset($r);
        foreach ($bonuses as $tid => $b) {
            if (isset($seen[(int) $tid])) {
                continue;
            }
            $rows[] = [
                'teacher_id' => (int) $tid, 'teacher_name' => $names[(int) $tid] ?? 'Unknown',
                'high_hours' => 0, 'junior_hours' => 0, 'elementary_hours' => 0, 'tutoring_hours' => 0,
                'total_hours' => 0, 'total_salary' => (int) $b->amount, 'session_count' => 0,
                'rule_source' => 'branch_default', 'admin_bonus' => (int) $b->amount, 'admin_bonus_reason' => $b->reason,
            ];
        }

        return $rows;
    }

    private function buildParttimePayrollRowsFromSnapshot(PayrollRun $run): array
    {
        $buckets = [];
        foreach ($run->lines as $line) {
            $payload = $line->payload ?: [];
            $tid = (int) $line->teacher_id;
            if (!isset($buckets[$tid])) {
                $buckets[$tid] = [
                    'teacher_id' => $tid,
                    'teacher_name' => $payload['teacher_name'] ?? TeacherProfileDirectory::nameFor($tid, 'Unknown'),
                    'high_hours' => 0, 'junior_hours' => 0, 'elementary_hours' => 0, 'tutoring_hours' => 0,
                    'total_hours' => 0, 'total_salary' => 0, 'session_count' => 0,
                    'rule_source' => $payload['rule_source'] ?? 'branch_default',
                ];
            }
            $level = $payload['level'] ?? 'elementary';
            $levelKey = match ($level) {
                'high' => 'high_hours', 'junior' => 'junior_hours', 'tutoring' => 'tutoring_hours', default => 'elementary_hours',
            };
            $hours = (float) ($payload['hours'] ?? 0);
            $buckets[$tid][$levelKey] += $hours;
            $buckets[$tid]['total_hours'] += $hours;
            $buckets[$tid]['total_salary'] += (float) ($payload['session_salary'] ?? 0);
            $buckets[$tid]['session_count']++;
        }
        foreach ($buckets as &$bucket) {
            foreach (['high_hours', 'junior_hours', 'elementary_hours', 'tutoring_hours', 'total_hours'] as $field) {
                $bucket[$field] = round($bucket[$field], 2);
            }
            $bucket['total_salary'] = (int) round($bucket['total_salary']);
        }
        unset($bucket);
        return array_values($buckets);
    }

    private function parttimePayrollSnapshotSessions(PayrollRun $run, int $teacherId, int $perPage, int $page)
    {
        $lines = $run->lines->where('teacher_id', $teacherId)->values();
        $total = $lines->count();
        $paged = $lines->slice(($page - 1) * $perPage, $perPage)->values();
        $teacher = collect($this->buildParttimePayrollRowsFromSnapshot($run))->firstWhere('teacher_id', $teacherId);
        $teacher = $teacher ?: [
            'teacher_id' => $teacherId, 'teacher_name' => TeacherProfileDirectory::nameFor($teacherId, 'Unknown'),
            'total_salary' => 0, 'total_hours' => 0, 'session_count' => 0,
        ];

        return response()->json([
            'teacher' => [
                'teacher_id' => $teacherId, 'teacher_name' => $teacher['teacher_name'],
                'total_salary' => $teacher['total_salary'], 'total_hours' => $teacher['total_hours'], 'session_count' => $total,
            ],
            'sessions' => $paged->map(fn ($line) => $line->payload ?: [])->values()->all(),
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage)), 'per_page' => $perPage, 'total' => $total],
        ]);
    }

    private function exportPayrollSnapshot(PayrollRun $run, string $branchName, string $month): StreamedResponse
    {
        $teacherRows = $this->withAdminBonus($this->buildParttimePayrollRowsFromSnapshot($run), [(int) $run->branch_id], $month);
        $lines = $run->lines->sortBy('id');
        $filename = "兼職薪資_{$branchName}_{$month}.csv";

        return response()->streamDownload(function () use ($teacherRows, $lines) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
            $this->putCsv($out, ['老師姓名', '總時數', '高中時數', '國中時數', '國小時數', '輔導時數', '應付薪資', '堂次數', '費率來源', '行政加給(已含於應付薪資)', '行政加給原因']);
            foreach ($teacherRows as $t) {
                $this->putCsv($out, [$t['teacher_name'], $t['total_hours'], $t['high_hours'], $t['junior_hours'], $t['elementary_hours'], $t['tutoring_hours'], $t['total_salary'], $t['session_count'], ($t['rule_source'] ?? 'branch_default') === 'teacher_override' ? '個別費率' : '分校預設', $t['admin_bonus'] ?? 0, $t['admin_bonus_reason'] ?? '']);
            }
            $this->putCsv($out, []);
            $this->putCsv($out, ['日期', '老師', '學生', '科目', '學段', '課型', '時數', '基礎時薪', '人數加成', '併堂加給', '實際時薪', '堂次薪資', '費率來源']);
            foreach ($lines as $line) {
                $row = $line->payload ?: [];
                $this->putCsv($out, [$row['session_date'] ?? '', $row['teacher_name'] ?? '', $row['student_name'] ?? '', $row['subject'] ?? '', $row['level_label'] ?? '', $row['class_type'] ?? '', $row['hours'] ?? 0, $row['base_rate'] ?? 0, $row['headcount_bonus'] ?? 0, $row['concurrency_bonus_amount'] ?? 0, $row['effective_rate'] ?? 0, $row['session_salary'] ?? 0, ($row['rule_source'] ?? 'branch_default') === 'teacher_override' ? '個別費率' : '分校預設']);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function buildParttimePayrollData(string $month, array $campusIds, array $ruleCtx = []): array
    {
        $startDate = $month . '-01';
        $endDate   = date('Y-m-t', strtotime($startDate));

        $records = $this->parttimePayrollRecords($campusIds, $startDate, $endDate);
        $rateMap  = $this->buildRateMap($records, $ruleCtx);
        $bonusMap = $this->buildConcurrencyBonusMap($records, $rateMap, $ruleCtx);

        $teacherNames = TeacherProfileDirectory::names();

        $teacherOverrides = $ruleCtx['teacher_overrides'] ?? [];

        $buckets = [];
        foreach ($records as $r) {
            $tid = $r->TeacherID;
            if (!isset($buckets[$tid])) {
                $hasOverride = isset($teacherOverrides[$tid]);
                $buckets[$tid] = [
                    'teacher_id'       => $tid,
                    'teacher_name'     => $teacherNames[$tid] ?? 'Unknown',
                    'high_hours'       => 0, 'junior_hours' => 0,
                    'elementary_hours' => 0, 'tutoring_hours' => 0,
                    'total_hours'      => 0, 'total_salary' => 0,
                    'session_count'    => 0,
                    'rule_source'      => $hasOverride ? 'teacher_override' : 'branch_default',
                ];
            }

            $row = $this->buildSessionRow($r, $ruleCtx, $bonusMap);
            $level = $row['level'];
            $hours = $row['hours'];

            $levelKey = match ($level) {
                'high'       => 'high_hours',
                'junior'     => 'junior_hours',
                'elementary' => 'elementary_hours',
                default      => 'tutoring_hours',
            };
            if ($row['class_type'] === 'tutoring') {
                $levelKey = 'tutoring_hours';
            }

            $buckets[$tid][$levelKey]      += $hours;
            $buckets[$tid]['total_hours']   += $hours;
            $buckets[$tid]['total_salary']  += $row['session_salary'];
            $buckets[$tid]['session_count'] += 1;
        }

        foreach ($buckets as &$b) {
            $b['high_hours']       = round($b['high_hours'], 2);
            $b['junior_hours']     = round($b['junior_hours'], 2);
            $b['elementary_hours'] = round($b['elementary_hours'], 2);
            $b['tutoring_hours']   = round($b['tutoring_hours'], 2);
            $b['total_hours']      = round($b['total_hours'], 2);
            $b['total_salary']     = (int) round($b['total_salary']);
        }
        unset($b);

        return array_values($buckets);
    }

    private function buildSessionRow(ClassSession $r, array $ruleCtx = [], array $bonusMap = []): array
    {
        $sc        = $r->studentClass;
        $classType = $sc->ClassType ?? 'one_on_one';
        $gradeId   = (int) ($sc->GradeID ?? 0);
        $hours     = round($this->calcHours($r->StartTime, $r->EndTime, $sc, $r->SessionDate ? substr((string) $r->SessionDate, 0, 10) : null, $r), 2);

        $levelMap = config('payroll.grade_level_map', []);
        $level    = $levelMap[$gradeId] ?? 'unknown';
        if ($classType === 'tutoring') {
            $level = 'tutoring';
        }
        if ($level === 'unknown') {
            $level = 'elementary';
        }

        $teacherOverrides = $ruleCtx['teacher_overrides'] ?? [];
        $tid = (int) $r->TeacherID;
        $ruleSource = 'branch_default';
        if (isset($teacherOverrides[$tid])) {
            $effectiveCtx = $teacherOverrides[$tid];
            $ruleSource = 'teacher_override';
        } else {
            $effectiveCtx = $ruleCtx;
        }

        $levelLabels = ['elementary' => '國小', 'junior' => '國中', 'high' => '高中', 'tutoring' => '輔導'];
        $baseRates   = $effectiveCtx['base_rates'] ?? config('payroll.base_rates', []);

        $baseRate = $baseRates[$level] ?? 300;
        $headcountBonus = 0;
        $effectiveRate         = $baseRate + $headcountBonus;
        $baseSalary            = (int) round($effectiveRate * $hours);
        $concurrencyBonus      = $bonusMap[$r->id] ?? 0;
        $sessionSalary         = max(0, $baseSalary + $concurrencyBonus);

        $studentName = $sc->student->name ?? 'Unknown';

        return [
            // 保留既有 API 欄位名稱，值改為薪資來源的堂次 ID。
            'learning_record_id'       => $r->id,
            'session_date'             => $r->SessionDate ? substr((string) $r->SessionDate, 0, 10) : '',
            'student_name'             => $studentName,
            'subject'                  => $this->normalizeSubjectLabel($r->subject?->Subject_Name ?: $sc->displaySubjectName()),
            'level'                    => $level,
            'level_label'              => $levelLabels[$level] ?? $level,
            'class_type'               => $classType,
            'student_count'            => match ($classType) { 'one_on_two' => 2, 'one_on_three' => 3, 'tutoring' => 0, default => 1 },
            'start_time'               => $r->StartTime ? substr((string) $r->StartTime, 0, 5) : null,
            'end_time'                 => $r->EndTime ? substr((string) $r->EndTime, 0, 5) : null,
            'hours'                    => $hours,
            'base_rate'                => $baseRate,
            'headcount_bonus'          => $headcountBonus,
            'effective_rate'           => $effectiveRate,
            'concurrency_bonus_amount' => $concurrencyBonus,
            'session_salary'           => $sessionSalary,
            'teacher_name'             => DB::table('User')->where('id', $r->TeacherID)->value('Name'),
            'rule_source'              => $ruleSource,
        ];
    }

    private static function normalizeSubjectLabel(string $subject): string
    {
        static $map = [
            'English'   => '英文',
            'Chinese'   => '國文',
            'Math'      => '數學',
            'Physics'   => '物理',
            'Chemistry' => '化學',
            'Science'   => '自然',
            'Social'    => '社會',
        ];
        return $map[$subject] ?? $subject;
    }

    /**
     * Build rateMap for buildConcurrencyBonusMap: [lr_id => ['base_rate', 'level_weight']].
     */
    private function buildRateMap($records, array $ruleCtx = []): array
    {
        $gradeLevelMap = config('payroll.grade_level_map', []);
        $levelWeights  = config('payroll.level_weights', [
            'high' => 4, 'junior' => 3, 'elementary' => 2, 'tutoring' => 1,
        ]);
        $defaultRates      = config('payroll.base_rates', []);
        $teacherOverrides  = $ruleCtx['teacher_overrides'] ?? [];

        $map = [];
        foreach ($records as $r) {
            $sc        = $r->studentClass;
            $classType = $sc->ClassType ?? 'one_on_one';
            $gradeId   = (int) ($sc->GradeID ?? 0);
            $level     = $gradeLevelMap[$gradeId] ?? 'elementary';
            if ($classType === 'tutoring') $level = 'tutoring';

            $tid = (int) $r->TeacherID;
            $effectiveCtx = $teacherOverrides[$tid] ?? $ruleCtx;
            $baseRates = $effectiveCtx['base_rates'] ?? $defaultRates;

            $map[$r->id] = [
                'base_rate'    => $baseRates[$level] ?? 300,
                'level_weight' => $levelWeights[$level] ?? 1,
            ];
        }
        return $map;
    }

    /**
     * Build a map of LR id → net concurrency adjustment for all records.
     *
     * ── 2026-04-18 rewrite: time-slice model (PRD-F, plan-id TBA) ──
     * User-confirmed rule (取代先前 v1.5 CONCURRENCY_START_TOLERANCE_MINUTES=15):
     *   1. 依老師 × 日期分組，沿時間軸做 sweep-line 切割成連續段（breakpoints = 所有
     *      LR 的 start/end 分鐘）。
     *   2. 每一段內：n = 該段 active LR 數；max_base = 活躍 LR 中最高的 base_rate；
     *      segment_rate_per_hour = max_base + headcount_bonus × (n - 1)。
     *   3. segment_pay = segment_rate_per_hour × (segEnd - segStart) / 60（pro-rata，
     *      不足 30 分的尾巴按真實分鐘比例計）。
     *   4. Primary attribution：將 segment_pay 全額歸給「該段 base_rate 最高、lr_id 最
     *      小」的 LR；其他 LR 得到 0 歸屬 — UI 上顯示成「800 / 0」讓主任一眼看出是並堂。
     *   5. bonusMap[lr_id] = attributed_pay - baseline_base_salary（即現有 controller
     *      仍由 buildSessionRow 計算 base_rate × hours，再加本函式回傳的 delta）。
     *
     *   headcount_bonus 預設 50（每多一人、每小時），可由各分校主任於
     *   PayrollBranchRule 設定；個別老師 override 取自 teacher_overrides。
     *
     *   取消 CONCURRENCY_START_TOLERANCE_MINUTES：錯開 30 分鐘的兩堂現在會按真實重疊時
     *   段算並堂（主任 2026-04-18 晚間確認要改）。
     *
     * @param  \Illuminate\Support\Collection  $records
     * @param  array  $rateMap  [lr_id => ['base_rate' => int, 'level_weight' => int]]
     */
    /**
     * @param array|null $segmentsOut #614：可選 out-param，回填每筆「歸屬 LR」的併堂時段明細
     *        （max_base / headcount / minutes），供薪資明細呈現「本段採用最高時薪」。
     *        只在同時段 n>1 時記錄；不影響既有 $bonusMap 計算與回傳值。
     */
    private function buildConcurrencyBonusMap($records, array $rateMap = [], array $ruleCtx = [], array &$segmentsOut = null): array
    {
        $defaultBonus    = config('payroll.concurrency_bonus_per_student', 50);
        $gradeLevelMap   = config('payroll.grade_level_map', []);
        $defaultRates    = config('payroll.base_rates', []);
        $teacherOverrides = $ruleCtx['teacher_overrides'] ?? [];
        $branchBonus     = $ruleCtx['headcount_bonus'] ?? $defaultBonus;

        $bonusMap = [];
        $grouped = [];
        foreach ($records as $r) {
            $key = $r->TeacherID . '_' . substr((string) $r->SessionDate, 0, 10);
            $grouped[$key][] = $r;
        }

        foreach ($grouped as $dayRecords) {
            $intervals = [];
            foreach ($dayRecords as $r) {
                $startMin = $this->timeToMinutes($r->StartTime);
                if ($startMin === null) continue;

                $sessionDate = $r->SessionDate ? substr((string) $r->SessionDate, 0, 10) : null;
                $sc = $r->studentClass;
                $contracted = $this->contractedDurationMinutes($sc, $sessionDate, $r);
                if ($contracted !== null) {
                    $endMin = $startMin + $contracted;
                } else {
                    $endMin = $this->timeToMinutes($r->EndTime);
                    if ($endMin === null || $endMin <= $startMin) continue;
                }

                if (isset($rateMap[$r->id])) {
                    $baseRate = $rateMap[$r->id]['base_rate'];
                } else {
                    $classType = $sc->ClassType ?? 'one_on_one';
                    $gradeId   = (int) ($sc->GradeID ?? 0);
                    $level     = $gradeLevelMap[$gradeId] ?? 'elementary';
                    if ($classType === 'tutoring') $level = 'tutoring';
                    $baseRate = $defaultRates[$level] ?? 300;
                }

                $tid = (int) $r->TeacherID;
                $teacherBonus = isset($teacherOverrides[$tid]['headcount_bonus'])
                    ? (int) $teacherOverrides[$tid]['headcount_bonus']
                    : (int) $branchBonus;

                $intervals[] = [
                    'lr_id'      => $r->id,
                    'start'      => $startMin,
                    'end'        => $endMin,
                    'base_rate'  => (int) $baseRate,
                    'bonus'      => $teacherBonus,
                    'hours'      => ($endMin - $startMin) / 60.0,
                ];
            }

            if (empty($intervals)) continue;

            $points = [];
            foreach ($intervals as $iv) {
                $points[] = $iv['start'];
                $points[] = $iv['end'];
            }
            $points = array_values(array_unique($points));
            sort($points);

            $attributed = [];
            foreach ($intervals as $iv) {
                $attributed[$iv['lr_id']] = 0.0;
            }

            for ($i = 0, $cnt = count($points) - 1; $i < $cnt; $i++) {
                $a = $points[$i];
                $b = $points[$i + 1];
                if ($b <= $a) continue;

                $active = array_values(array_filter(
                    $intervals,
                    fn ($iv) => $iv['start'] <= $a && $iv['end'] >= $b
                ));
                if (empty($active)) continue;

                $n       = count($active);
                $maxBase = max(array_column($active, 'base_rate'));
                $bonus   = (int) max(array_column($active, 'bonus'));

                $topIds = array_column(
                    array_filter($active, fn ($iv) => $iv['base_rate'] >= $maxBase),
                    'lr_id'
                );
                $primaryId = min($topIds);

                $ratePerHour = $maxBase + $bonus * ($n - 1);
                $segPay      = $ratePerHour * ($b - $a) / 60.0;

                $attributed[$primaryId] = ($attributed[$primaryId] ?? 0.0) + $segPay;

                // #614：記錄併堂時段明細（僅同時段多人才算併堂），供呈現「本段採用最高時薪」。
                if ($segmentsOut !== null && $n > 1) {
                    $segmentsOut[$primaryId][] = [
                        'max_base'  => (int) $maxBase,
                        'headcount' => (int) $n,
                        'minutes'   => (int) ($b - $a),
                    ];
                }
            }

            foreach ($intervals as $iv) {
                $baseline = $iv['base_rate'] * $iv['hours'];
                $delta    = ($attributed[$iv['lr_id']] ?? 0.0) - $baseline;
                if (abs($delta) > 0.001) {
                    $bonusMap[$iv['lr_id']] = (int) round($delta);
                }
            }
        }

        return $bonusMap;
    }

    private function timeToMinutes(?string $time): ?int
    {
        if (!$time) {
            return null;
        }
        foreach (['H:i:s', 'H:i'] as $fmt) {
            $subLen = $fmt === 'H:i:s' ? 8 : 5;
            try {
                $t = \Carbon\Carbon::createFromFormat($fmt, substr($time, 0, $subLen));
                return $t->hour * 60 + $t->minute;
            } catch (\Exception $ignored) {}
        }
        return null;
    }

    // ── Payroll Rules ─────────────────────────────────────────────

    /**
     * GET /api/v1/finance/parttime-payroll/rules
     */
    public function parttimePayrollRules(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = $request->filled('branch_id') ? (int) $request->input('branch_id') : ($campusIds[0] ?? null);
        if (!$branchId) {
            return response()->json(['error' => 'branch_id required'], 422);
        }

        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $rule = PayrollBranchRule::latestForBranch($branchId);
        $defaults = config('payroll.base_rates', []);

        return response()->json([
            'branch_id'        => $branchId,
            'rule_version_id'  => $rule?->id,
            'base_rates'       => $rule ? $rule->base_rates : $defaults,
            'headcount_bonus'  => $rule ? $rule->headcount_bonus : config('payroll.headcount_bonus', 50),
            'created_by'       => $rule?->created_by,
            'created_at'       => $rule?->created_at?->toIso8601String(),
            'created_by_name'  => $rule?->created_by ? (DB::table('User')->where('id', $rule->created_by)->value('Name') ?? '') : null,
            'defaults'         => [
                'base_rates'      => $defaults,
                'headcount_bonus' => config('payroll.headcount_bonus', 50),
            ],
        ]);
    }

    /**
     * PUT /api/v1/finance/parttime-payroll/rules
     */
    public function parttimePayrollRulesUpdate(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = (int) $request->input('branch_id');
        if (!$branchId) {
            return response()->json(['error' => 'branch_id required'], 422);
        }

        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $baseRates = $request->input('base_rates');
        if (!is_array($baseRates)) {
            return response()->json(['error' => 'base_rates must be an object'], 422);
        }

        $required = ['high', 'junior', 'elementary', 'tutoring'];
        foreach ($required as $key) {
            if (!isset($baseRates[$key]) || !is_numeric($baseRates[$key])) {
                return response()->json(['error' => "base_rates.{$key} must be a number"], 422);
            }
            $val = (int) $baseRates[$key];
            if ($val < 100 || $val > 2000) {
                return response()->json(['error' => "base_rates.{$key} must be between 100 and 2000"], 422);
            }
        }

        $headcountBonus = $request->input('headcount_bonus');
        if (!is_numeric($headcountBonus)) {
            return response()->json(['error' => 'headcount_bonus must be a number'], 422);
        }
        $headcountBonus = (int) $headcountBonus;
        if ($headcountBonus < 0 || $headcountBonus > 500) {
            return response()->json(['error' => 'headcount_bonus must be between 0 and 500'], 422);
        }
        $authUser = $request->attributes->get('auth_user');
        $userId   = $authUser ? (int) $authUser->id : null;

        $cleanRates = [
            'high'       => (int) $baseRates['high'],
            'junior'     => (int) $baseRates['junior'],
            'elementary' => (int) $baseRates['elementary'],
            'tutoring'   => (int) $baseRates['tutoring'],
        ];

        $newRule = PayrollBranchRule::create([
            'branch_id'       => $branchId,
            'base_rates'      => $cleanRates,
            'headcount_bonus' => $headcountBonus,
            'created_by'      => $userId,
            'created_at'      => now(),
        ]);

        PayrollAuditLog::create([
            'branch_id'  => $branchId,
            'month'      => now()->format('Y-m'),
            'action'     => 'rule_update',
            'user_id'    => $userId,
            'reason'     => json_encode(['rule_id' => $newRule->id, 'base_rates' => $cleanRates, 'headcount_bonus' => $headcountBonus]),
            'created_at' => now(),
        ]);

        return response()->json([
            'ok'              => true,
            'rule_version_id' => $newRule->id,
            'base_rates'      => $newRule->base_rates,
            'headcount_bonus' => $newRule->headcount_bonus,
        ]);
    }

    // ── Teacher-level Payroll Rules ──────────────────────────────────

    /**
     * GET /api/v1/finance/parttime-payroll/teacher-rules
     */
    public function parttimePayrollTeacherRules(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = $request->filled('branch_id') ? (int) $request->input('branch_id') : ($campusIds[0] ?? null);
        if (!$branchId) {
            return response()->json(['error' => 'branch_id required'], 422);
        }

        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $teacherId = $request->filled('teacher_id') ? (int) $request->input('teacher_id') : null;

        if ($teacherId) {
            $asOfDate = $request->filled('as_of_date')
                ? (string) $request->input('as_of_date')
                : now()->toDateString();
            $rule = PayrollTeacherBranchRule::latestForTeacherBranch($teacherId, $branchId, $asOfDate);
            $branchRule = PayrollBranchRule::latestForBranch($branchId);
            $history = PayrollTeacherBranchRule::query()
                ->where('teacher_user_id', $teacherId)
                ->where('branch_id', $branchId)
                ->orderByDesc('effective_from')
                ->orderByDesc('id')
                ->get()
                ->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'effective_from' => optional($row->effective_from)->toDateString(),
                    'use_branch_default' => (bool) $row->use_branch_default,
                    'base_rates' => $row->base_rates,
                    'headcount_bonus' => (int) $row->headcount_bonus,
                ])
                ->values();
            return response()->json([
                'teacher_user_id'  => $teacherId,
                'branch_id'        => $branchId,
                'has_override'     => (bool) $rule,
                'rule_version_id'  => $rule?->id,
                'base_rates'       => $rule ? $rule->base_rates : ($branchRule ? $branchRule->base_rates : config('payroll.base_rates', [])),
                'headcount_bonus'  => $rule ? $rule->headcount_bonus : ($branchRule ? $branchRule->headcount_bonus : config('payroll.headcount_bonus', 50)),
                'created_by'       => $rule?->created_by,
                'created_at'       => $rule?->created_at?->toIso8601String(),
                'effective_from'   => $rule?->effective_from?->toDateString(),
                'branch_defaults'  => [
                    'base_rates'      => $branchRule ? $branchRule->base_rates : config('payroll.base_rates', []),
                    'headcount_bonus' => $branchRule ? $branchRule->headcount_bonus : config('payroll.headcount_bonus', 50),
                ],
                'history'          => $history,
            ]);
        }

        $map = PayrollTeacherBranchRule::latestMapForBranch($branchId);
        $result = [];
        foreach ($map as $tid => $rule) {
            $result[] = [
                'teacher_user_id'  => $tid,
                'branch_id'        => $branchId,
                'rule_version_id'  => $rule->id,
                'base_rates'       => $rule->base_rates,
                'headcount_bonus'  => $rule->headcount_bonus,
                'effective_from'   => $rule->effective_from?->toDateString(),
                'created_at'       => $rule->created_at?->toIso8601String(),
            ];
        }

        return response()->json(['teacher_rules' => $result]);
    }

    /**
     * PUT /api/v1/finance/parttime-payroll/teacher-rules
     */
    public function parttimePayrollTeacherRulesUpdate(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = (int) $request->input('branch_id');
        $teacherId = (int) $request->input('teacher_id');
        if (!$branchId || !$teacherId) {
            return response()->json(['error' => 'branch_id and teacher_id required'], 422);
        }
        if ($blocked = \App\Support\SelfApprovalGuard::reject($request, $teacherId)) {
            return $blocked;
        }

        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $teacher = DB::table('User')->where('id', $teacherId)->first();
        if (!$teacher || ($teacher->employment_type ?? 'full_time') !== 'part_time') {
            return response()->json(['error' => 'Teacher must be part_time employment type'], 422);
        }

        $baseRates = $request->input('base_rates');
        if (!is_array($baseRates)) {
            return response()->json(['error' => 'base_rates must be an object'], 422);
        }
        $required = ['high', 'junior', 'elementary', 'tutoring'];
        foreach ($required as $key) {
            if (!isset($baseRates[$key]) || !is_numeric($baseRates[$key])) {
                return response()->json(['error' => "base_rates.{$key} must be a number"], 422);
            }
            $val = (int) $baseRates[$key];
            if ($val < 100 || $val > 2000) {
                return response()->json(['error' => "base_rates.{$key} must be between 100 and 2000"], 422);
            }
        }

        $headcountBonus = $request->input('headcount_bonus');
        if (!is_numeric($headcountBonus)) {
            return response()->json(['error' => 'headcount_bonus must be a number'], 422);
        }
        $headcountBonus = (int) $headcountBonus;
        if ($headcountBonus < 0 || $headcountBonus > 500) {
            return response()->json(['error' => 'headcount_bonus must be between 0 and 500'], 422);
        }
        $effectiveFrom = (string) ($request->input('effective_from') ?: '1970-01-01');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) {
            return response()->json(['error' => 'effective_from must be date (YYYY-MM-DD)'], 422);
        }

        $authUser = $request->attributes->get('auth_user');
        $userId   = $authUser ? (int) $authUser->id : null;

        $cleanRates = [
            'high'       => (int) $baseRates['high'],
            'junior'     => (int) $baseRates['junior'],
            'elementary' => (int) $baseRates['elementary'],
            'tutoring'   => (int) $baseRates['tutoring'],
        ];

        $newRule = PayrollTeacherBranchRule::create([
            'teacher_user_id' => $teacherId,
            'branch_id'       => $branchId,
            'base_rates'      => $cleanRates,
            'headcount_bonus' => $headcountBonus,
            'effective_from'  => $effectiveFrom,
            'use_branch_default' => false,
            'created_by'      => $userId,
            'created_at'      => now(),
        ]);

        PayrollAuditLog::create([
            'branch_id'  => $branchId,
            'month'      => now()->format('Y-m'),
            'action'     => 'teacher_rule_update',
            'user_id'    => $userId,
            'reason'     => json_encode(['teacher_id' => $teacherId, 'rule_id' => $newRule->id, 'effective_from' => $effectiveFrom, 'base_rates' => $cleanRates, 'headcount_bonus' => $headcountBonus]),
            'created_at' => now(),
        ]);

        return response()->json([
            'ok'              => true,
            'rule_version_id' => $newRule->id,
            'effective_from'  => $newRule->effective_from?->toDateString(),
            'base_rates'      => $newRule->base_rates,
            'headcount_bonus' => $newRule->headcount_bonus,
        ]);
    }

    /**
     * DELETE /api/v1/finance/parttime-payroll/teacher-rules
     * Revert a teacher to use the branch default by soft-deleting their override.
     * Implemented as: no physical delete — we record the revert in audit log,
     * and latestForTeacherBranch will no longer find an active rule after a
     * "sentinel" row with null base_rates. Simpler: just check if latest is sentinel.
     * Even simpler for append-only: we don't actually delete. We just need a way to
     * mark "no override". We'll use a convention: delete all rows for this teacher+branch.
     */
    public function parttimePayrollTeacherRulesDelete(Request $request)
    {
        if (!config('payroll.enabled', true)) {
            return response()->json(['error' => 'Payroll feature is disabled'], 503);
        }

        $campusIds = $this->getCampusIds($request);
        $branchId  = (int) $request->input('branch_id');
        $teacherId = (int) $request->input('teacher_id');
        if (!$branchId || !$teacherId) {
            return response()->json(['error' => 'branch_id and teacher_id required'], 422);
        }
        if ($blocked = \App\Support\SelfApprovalGuard::reject($request, $teacherId)) {
            return $blocked;
        }

        $role = $request->attributes->get('auth_role');
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array($branchId, $campusIds, true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $authUser = $request->attributes->get('auth_user');
        $userId   = $authUser ? (int) $authUser->id : null;
        $effectiveFromInput = $request->input('effective_from');
        $newRule = null;
        $legacyDeleted = 0;
        $effectiveFrom = null;

        if ($effectiveFromInput === null || $effectiveFromInput === '') {
            // Backward compatibility: legacy callers expect immediate revert.
            $legacyDeleted = PayrollTeacherBranchRule::where('teacher_user_id', $teacherId)
                ->where('branch_id', $branchId)
                ->delete();
        } else {
            $effectiveFrom = (string) $effectiveFromInput;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)) {
                return response()->json(['error' => 'effective_from must be date (YYYY-MM-DD)'], 422);
            }
            $branchRule = PayrollBranchRule::latestForBranch($branchId);
            $baseRates = $branchRule ? $branchRule->base_rates : config('payroll.base_rates', []);
            $headcountBonus = $branchRule ? (int) $branchRule->headcount_bonus : (int) config('payroll.headcount_bonus', 50);

            $newRule = PayrollTeacherBranchRule::create([
                'teacher_user_id' => $teacherId,
                'branch_id' => $branchId,
                'base_rates' => $baseRates,
                'headcount_bonus' => $headcountBonus,
                'effective_from' => $effectiveFrom,
                'use_branch_default' => true,
                'created_by' => $userId,
                'created_at' => now(),
            ]);
        }

        PayrollAuditLog::create([
            'branch_id'  => $branchId,
            'month'      => now()->format('Y-m'),
            'action'     => 'teacher_rule_revert',
            'user_id'    => $userId,
            'reason'     => json_encode([
                'teacher_id' => $teacherId,
                'rule_id' => $newRule?->id,
                'effective_from' => $effectiveFrom,
                'legacy_deleted' => $legacyDeleted,
            ]),
            'created_at' => now(),
        ]);

        return response()->json([
            'ok' => true,
            'reverted' => true,
            'rule_version_id' => $newRule?->id,
            'legacy_deleted' => $legacyDeleted,
        ]);
    }

    /**
     * Resolve rule context for payroll calculation.
     * Returns ['base_rates' => ..., 'headcount_bonus' => ..., 'rule_id' => ..., 'teacher_overrides' => [tid => [...]]].
     * Locked months use snapshot rule_version_id + teacher_rule_snapshots; draft months use latest.
     */
    private function resolvePayrollRule(?int $branchId, ?PayrollMonthStatus $lockRow, ?string $month = null): array
    {
        if (!$branchId) {
            return [];
        }

        if ($lockRow && $lockRow->status === 'locked') {
            $branchCtx = $lockRow->rule_version_id
                ? PayrollBranchRule::resolveForLockedMonth($branchId, $lockRow->rule_version_id)
                : PayrollBranchRule::resolveForBranch($branchId);

            $teacherOverrides = [];
            $snapshots = $lockRow->teacher_rule_snapshots ?? [];
            foreach ($snapshots as $tid => $ruleId) {
                $rule = PayrollTeacherBranchRule::find($ruleId);
                if ($rule && !$rule->use_branch_default) {
                    $teacherOverrides[(int) $tid] = [
                        'base_rates'      => $rule->base_rates,
                        'headcount_bonus' => $rule->headcount_bonus,
                        'rule_id'         => $rule->id,
                        'effective_from'  => $rule->effective_from?->toDateString(),
                    ];
                }
            }
            $branchCtx['teacher_overrides'] = $teacherOverrides;
            return $branchCtx;
        }

        $asOfDate = $month && preg_match('/^\d{4}-\d{2}$/', $month)
            ? date('Y-m-t', strtotime($month . '-01'))
            : now()->toDateString();
        $branchCtx = PayrollBranchRule::resolveForBranch($branchId);
        $teacherMap = PayrollTeacherBranchRule::latestMapForBranch($branchId, $asOfDate);
        $teacherOverrides = [];
        foreach ($teacherMap as $tid => $rule) {
            $teacherOverrides[$tid] = [
                'base_rates'      => $rule->base_rates,
                'headcount_bonus' => $rule->headcount_bonus,
                'rule_id'         => $rule->id,
                'effective_from'  => optional($rule->effective_from)->toDateString(),
            ];
        }
        $branchCtx['teacher_overrides'] = $teacherOverrides;
        return $branchCtx;
    }

    /**
     * GET /api/v1/finance/duplicate-courses?branch_id=
     * List students with multiple active (Stop=0) courses for the same subject.
     */
    public function duplicateCourses(Request $request)
    {
        $campusIds = $this->getCampusIds($request);

        $query = StudentClass::where('Stop', 0);
        if (!empty($campusIds)) {
            $studentIds = Student::whereIn('CampusID', $campusIds)->pluck('id');
            $query->whereIn('StudentID', $studentIds);
        }

        $rows = $query->get()->groupBy(function ($sc) {
            return $sc->StudentID . '|' . $sc->SubjectID;
        })->filter(function ($group) {
            return $group->count() > 1;
        });

        // One lookup per table instead of two per duplicate group (Sentry N+1).
        $studentNames = DB::table('Student')->whereIn('id', $rows->map(fn ($g) => (int) $g->first()->StudentID)->unique()->values())->pluck('name', 'id');
        $subjectNames = DB::table('Subject')->whereIn('id', $rows->map(fn ($g) => (int) $g->first()->SubjectID)->unique()->values())->pluck('Subject_Name', 'id');

        $results = [];
        foreach ($rows as $key => $group) {
            [$studentId, $subjectId] = explode('|', $key);
                        $subjectName = $subjectNames->get((int) $subjectId) ?? '';

            $courses = $group->map(function ($sc) {
                return [
                    'course_id' => $sc->ID,
                    'remaining_sessions' => (int) ($sc->RemainingSessions ?? 0),
                    'used_sessions' => (int) ($sc->UsedSessions ?? 0),
                    'session_count' => (int) ($sc->SessionCount ?? 0),
                    'class_type' => $sc->ClassType ?? 'one_on_one',
                    'teacher_id' => (int) $sc->TeacherID,
                    'paid' => (int) ($sc->Paid ?? 0),
                    'created_at' => $sc->created_at ? $sc->created_at->toDateTimeString() : null,
                ];
            })->values();

            $results[] = [
                'student_id' => (int) $studentId,
                'student_name' => $studentNames->get((int) $studentId) ?? '',
                'subject_id' => (int) $subjectId,
                'subject_name' => $subjectName,
                'courses' => $courses,
            ];
        }

        return response()->json(['duplicates' => $results, 'count' => count($results)]);
    }

    /**
     * GET /api/v1/finance/gl-export
     * General ledger export as CSV for accountants.
     */
    public function glExport(Request $request)
    {
        $campusIds = $this->getCampusIds($request);
        $start = $request->input('start', now()->startOfMonth()->toDateString());
        $end = $request->input('end', now()->endOfMonth()->toDateString());

        $query = StudentClass::with('student')
            ->where('Stop', 0)
            ->where('Charge', '>', 0);

        if (!empty($campusIds)) {
            $query->whereHas('student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        if ($request->filled('start')) {
            $query->where('StartDate', '>=', $start);
        }
        if ($request->filled('end')) {
            $query->where('StartDate', '<=', $end);
        }

        $courses = $query->orderBy('StartDate')->get();

        $rows = [];
        foreach ($courses as $course) {
            $charge = (int) ($course->Charge ?? 0);
            $paid = (int) ($course->Pay ?? 0);
            $studentName = $course->student->name ?? '';
            $startDate = $course->StartDate ? substr($course->StartDate, 0, 10) : '';

            if ($charge > 0) {
                $rows[] = [
                    'date' => $startDate,
                    'account_code' => '1101',
                    'account_name' => '應收學費',
                    'debit' => $charge,
                    'credit' => 0,
                    'memo' => $studentName . ' 課程費用',
                    'student' => $studentName,
                ];
            }
            if ($paid > 0) {
                $rows[] = [
                    'date' => $course->PayDate ? substr($course->PayDate, 0, 10) : $startDate,
                    'account_code' => '4101',
                    'account_name' => '學費收入',
                    'debit' => 0,
                    'credit' => $paid,
                    'memo' => $studentName . ' 繳費',
                    'student' => $studentName,
                ];
            }
        }

        if ($request->input('format') === 'csv') {
            $callback = function () use ($rows) {
                $out = fopen('php://output', 'w');
                fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
                $this->putCsv($out, ['日期', '科目代碼', '科目名稱', '借方', '貸方', '摘要', '學生']);
                foreach ($rows as $row) {
                    $this->putCsv($out, [
                        $row['date'], $row['account_code'], $row['account_name'],
                        $row['debit'] ?: '', $row['credit'] ?: '',
                        $row['memo'], $row['student'],
                    ]);
                }
                fclose($out);
            };

            return new \Symfony\Component\HttpFoundation\StreamedResponse($callback, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="gl_export_' . $start . '_' . $end . '.csv"',
            ]);
        }

        return response()->json([
            'start' => $start,
            'end' => $end,
            'entries' => $rows,
            'totals' => [
                'debit' => array_sum(array_column($rows, 'debit')),
                'credit' => array_sum(array_column($rows, 'credit')),
            ],
        ]);
    }

    /**
     * GET /api/v1/finance/ar-aging
     * Accounts Receivable aging analysis (30/60/90+ day buckets).
     */
    public function arAging(Request $request)
    {
        $campusIds = $this->getCampusIds($request);
        $asOf = $request->filled('as_of')
            ? \Carbon\Carbon::parse($request->input('as_of'))
            : \Carbon\Carbon::today();

        // Receivables live on invoices (G-009 / F7): every non-waived contract, stopped or not, whose
        // invoices still have an outstanding balance per BillingPayableResolver. Aged by the oldest
        // non-void, not-fully-paid invoice IssueDate. Unbilled lessons are not AR (see monthly drafts).
        $openInvoices = DB::table('Invoice')
            ->whereNotNull('StudentClassID')
            ->whereRaw(\App\Models\Invoice::mayOweSql())
            ->groupBy('StudentClassID')
            ->selectRaw('StudentClassID, MIN(IssueDate) AS oldest_issue')
            ->pluck('oldest_issue', 'StudentClassID');
        $query = StudentClass::with('student')
            ->whereIn('ID', $openInvoices->keys()->all())
            ->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring'])
            ->where(fn ($q) => $q->whereNull('closed_reason')->orWhere('closed_reason', '<>', 'waived'));

        if (!empty($campusIds)) {
            $query->whereHas('student', fn ($q) => $q->whereIn('CampusID', $campusIds));
        }

        $courses = $query->get();
        $statuses = app(\App\Services\BillingPayableResolver::class)
            ->courseStatusesByStudentClassIds($courses->pluck('ID')->all(), $courses);

        $students = [];
        foreach ($courses as $course) {
            $courseId = (int) $course->getKey();
            $status = $statuses[$courseId] ?? null;
            $outstanding = (int) ($status['outstanding'] ?? 0);
            if ($status === null || !in_array($status['status'] ?? null, ['unpaid', 'partial'], true) || $outstanding <= 0) {
                continue;
            }
            $studentId = (int) $course->getAttribute('StudentID');
            $oldest = $openInvoices[$courseId] ?? null;
            $startDate = $oldest ? \Carbon\Carbon::parse($oldest) : $asOf;
            $daysOverdue = max(0, (int) $startDate->diffInDays($asOf, false));

            if (!isset($students[$studentId])) {
                $students[$studentId] = [
                    'student_id' => $studentId,
                    'name' => (string) ($course->student?->getAttribute('name') ?? ''),
                    'current' => 0,
                    'thirty' => 0,
                    'sixty' => 0,
                    'ninety_plus' => 0,
                    'total' => 0,
                    'oldest_unpaid_date' => null,
                ];
            }
            $date = $startDate->toDateString();
            if ($oldest && ($students[$studentId]['oldest_unpaid_date'] === null || $date < $students[$studentId]['oldest_unpaid_date'])) {
                $students[$studentId]['oldest_unpaid_date'] = $date;
            }

            if ($daysOverdue < 30) {
                $students[$studentId]['current'] += $outstanding;
            } elseif ($daysOverdue < 60) {
                $students[$studentId]['thirty'] += $outstanding;
            } elseif ($daysOverdue < 90) {
                $students[$studentId]['sixty'] += $outstanding;
            } else {
                $students[$studentId]['ninety_plus'] += $outstanding;
            }
            $students[$studentId]['total'] += $outstanding;
        }

        $rows = array_values($students);
        usort($rows, fn ($a, $b) => $b['total'] - $a['total']);

        $totals = [
            'current' => array_sum(array_column($rows, 'current')),
            'thirty' => array_sum(array_column($rows, 'thirty')),
            'sixty' => array_sum(array_column($rows, 'sixty')),
            'ninety_plus' => array_sum(array_column($rows, 'ninety_plus')),
            'grand_total' => array_sum(array_column($rows, 'total')),
        ];

        return response()->json([
            'as_of' => $asOf->toDateString(),
            'buckets' => ['current', '30', '60', '90+'],
            'students' => $rows,
            'totals' => $totals,
        ]);
    }

    /**
     * GET /api/v1/finance/consolidated-summary
     * Multi-branch revenue consolidation (super_admin only).
     */
    public function consolidatedSummary(Request $request)
    {
        $role = $request->attributes->get('auth_role');
        $year = (int) $request->input('year', now()->year);
        $month = (int) $request->input('month', now()->month);

        $startOfMonth = \Carbon\Carbon::create($year, $month, 1)->startOfMonth();
        $endOfMonth = $startOfMonth->copy()->endOfMonth();

        $campuses = \App\Models\Campus::all();
        $branches = [];

        foreach ($campuses as $campus) {
            $studentIds = Student::where('CampusID', $campus->id)->pluck('id')->all();
            if (empty($studentIds)) {
                $branches[] = [
                    'branch_id' => (int) $campus->id,
                    'name' => (string) $campus->name,
                    'receivable' => 0,
                    'collected' => 0,
                    'rate' => 0,
                    'yoy_change' => null,
                ];
                continue;
            }

            $receivable = (int) StudentClass::whereIn('StudentID', $studentIds)
                ->where('Stop', 0)
                ->sum('Charge');
            $collected = (int) StudentClass::whereIn('StudentID', $studentIds)
                ->where('Stop', 0)
                ->sum('Pay');

            $rate = $receivable > 0 ? round(($collected / $receivable) * 100, 1) : 0;

            if ($role === 'super_admin') {
                $branches[] = [
                    'branch_id' => (int) $campus->id,
                    'name' => (string) $campus->name,
                    'receivable' => $receivable,
                    'collected' => $collected,
                    'rate' => $rate,
                    'yoy_change' => null,
                ];
            }
        }

        if ($role !== 'super_admin') {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            $branches = array_values(array_filter($branches, fn ($b) => in_array($b['branch_id'], $campusIds, true)));
        }

        $totalReceivable = array_sum(array_column($branches, 'receivable'));
        $totalCollected = array_sum(array_column($branches, 'collected'));

        return response()->json([
            'year' => $year,
            'month' => $month,
            'branches' => $branches,
            'totals' => [
                'receivable' => $totalReceivable,
                'collected' => $totalCollected,
                'rate' => $totalReceivable > 0 ? round(($totalCollected / $totalReceivable) * 100, 1) : 0,
            ],
        ]);
    }

    private function getCampusIds(Request $request): array
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($bid, $campusIds, true)) {
                return $campusIds;
            }
            return [$bid];
        }

        return $campusIds;
    }
}
