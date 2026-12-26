<?php

namespace App\Http\Controllers;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Subject;
use App\Services\ClassSessionMaterializationService;
use App\Services\CoursePackageCloseService;
use App\Services\EnrollmentService;
use App\Services\FrontendSubjectIdResolver;
use App\Services\ManualSessionBookingService;
use App\Services\PackageDeductionService;
use App\Services\PackagePlannedDates;
use App\Services\PackageSessionBatchService;
use App\Services\SessionDeductionService;
use App\Services\SharedPackagePlanningService;
use App\Models\UserCampus;
use App\Support\DeadlockRetry;
use App\Support\TeachingCampus;
use App\Services\ScheduleGuardService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CoursePackageController extends Controller
{
    /**
     * GET /api/v1/course-packages
     * List packages for a branch (optionally filtered by student).
     */
    public function index(Request $request): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);

        $query = CoursePackage::query()->with(['student', 'campus']);

        if ($request->filled('branch_id')) {
            $bid = (int) $request->input('branch_id');
            if ($role !== 'super_admin' && !empty($campusIds) && !in_array($bid, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
            $query->where('campus_id', $bid);
        } elseif (!empty($campusIds)) {
            $query->whereIn('campus_id', $campusIds);
        }

        if ($request->filled('student_id')) {
            $query->where('student_id', (int) $request->input('student_id'));
        }

        if ($request->filled('active_only')) {
            $query->where('stop', false)->where('enabled', true);
        }

        $packages = $query->orderByDesc('id')->get();

        // ── RISK-003：批次預載所有 members + scheduled_count + next_sessions + has_schedule，避免 N+1 ──
        $packageIds = $packages->pluck('id')->all();
        $allMembers = empty($packageIds)
            ? collect()
            : StudentClass::whereIn('PackageID', $packageIds)
                ->select(['ID', 'PackageID', 'SubjectID', 'TeacherID', 'ClassType', 'Stop', 'week', 'time', 'time1', 'SessionDuration', 'scheduling_policy'])
                ->get();

        $memberIds = $allMembers->pluck('ID')->map(fn ($v) => (int) $v)->all();
        $membersByPackage = $allMembers->groupBy('PackageID');

        // scheduled_count（排除 cancelled/leave/leave_adjusted）
        $scheduledCountMap = [];
        if (!empty($memberIds)) {
            $rows = ClassSession::whereIn('StudentClassID', $memberIds)
                ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                ->select('StudentClassID', DB::raw('COUNT(*) as cnt'))
                ->groupBy('StudentClassID')
                ->get();
            foreach ($rows as $r) {
                $scheduledCountMap[(int) $r->StudentClassID] = (int) $r->cnt;
            }
        }

        // next_sessions（未來最多 3 堂 scheduled 日期）
        $nextSessionsMap = [];
        if (!empty($memberIds)) {
            $today = Carbon::now()->toDateString();
            $futureRows = ClassSession::whereIn('StudentClassID', $memberIds)
                ->where('Status', 'scheduled')
                ->where('SessionDate', '>=', $today)
                ->orderBy('SessionDate')
                ->orderBy('StartTime')
                ->get(['StudentClassID', 'SessionDate']);
            $grouped = $futureRows->groupBy('StudentClassID');
            foreach ($grouped as $scid => $items) {
                $nextSessionsMap[(int) $scid] = $items
                    ->take(3)
                    ->map(fn ($r) => substr((string) $r->SessionDate, 0, 10))
                    ->values()
                    ->all();
            }
        }

        // 科目/老師名稱批次預載
        $teacherIds = $allMembers->pluck('TeacherID')->map(fn ($v) => (int) $v)->unique()->filter()->all();
        $teacherNameMap = empty($teacherIds)
            ? []
            : DB::table('User')->whereIn('id', $teacherIds)->pluck('Name', 'id')->all();

        $subjectNameByMember = [];
        foreach ($allMembers as $m) {
            $subjectNameByMember[(int) $m->ID] = $m->displaySubjectName();
        }

        $planningByPackageId = app(SharedPackagePlanningService::class)->summarizeMany($packages);

        $result = $packages->map(function (CoursePackage $pkg) use (
            $membersByPackage,
            $scheduledCountMap,
            $nextSessionsMap,
            $teacherNameMap,
            $subjectNameByMember,
            $planningByPackageId
        ) {
            $members = $membersByPackage[$pkg->id] ?? collect();
            $planning = $planningByPackageId[(int) $pkg->getKey()] ?? [];

            return [
                'id'                 => $pkg->id,
                'student_id'         => $pkg->student_id,
                'student_name'       => $pkg->student?->name ?? '',
                'campus_id'          => $pkg->campus_id,
                'campus_name'        => $pkg->campus?->name ?? '',
                'name'               => $pkg->name,
                'billing_mode'       => $pkg->billing_mode,
                'total_sessions'     => $pkg->total_sessions,
                'remaining_sessions' => $planning['remaining_sessions'] ?? $pkg->remaining_sessions,
                'used_sessions'      => $planning['actual_consumed'] ?? $pkg->used_sessions,
                'purchased_entitlement' => $planning['purchased_entitlement'] ?? (int) $pkg->getAttribute('total_sessions'),
                'actual_consumed'    => $planning['actual_consumed'] ?? (int) $pkg->getAttribute('used_sessions'),
                'future_planned_sessions' => $planning['future_planned_sessions'] ?? 0,
                'overage_sessions'   => $planning['overage_sessions'] ?? 0,
                'renewal_warning'    => $planning['renewal_warning'] ?? false,
                'renewal_message'    => $planning['renewal_message'] ?? null,
                'rate'               => $pkg->rate,
                'rate_unit'          => $pkg->rate_unit,
                'class_type'         => $pkg->class_type,
                'paid'               => $pkg->paid,
                'paid_at'            => $pkg->paid_at,
                'stop'               => $pkg->stop,
                'closed_reason'      => $pkg->closed_reason,
                'enabled'            => $pkg->enabled,
                'members'            => $members->map(function ($m) use (
                    $scheduledCountMap,
                    $nextSessionsMap,
                    $teacherNameMap,
                    $subjectNameByMember
                ) {
                    $id = (int) $m->ID;
                    $week = (int) ($m->week ?? 0);
                    return [
                        'student_class_id' => $id,
                        'subject'          => $subjectNameByMember[$id] ?? '',
                        'teacher_id'       => (int) $m->TeacherID,
                        'teacher_name'     => $teacherNameMap[(int) $m->TeacherID] ?? '',
                        'class_type'       => $m->ClassType,
                        'stop'             => (bool) $m->Stop,
                        'scheduling_policy' => (string) ($m->scheduling_policy ?? 'auto_recurrence'),
                        'duration_minutes' => (int) ($m->SessionDuration ?: 120),
                        'start_time'       => substr((string) ($m->time ?: $m->time1 ?: '16:00'), 0, 5),
                        'scheduled_count'  => $scheduledCountMap[$id] ?? 0,
                        'has_schedule'     => $week >= 1 && $week <= 7,
                        'next_sessions'    => $nextSessionsMap[$id] ?? [],
                    ];
                })->values(),
                'created_at' => $pkg->created_at?->toIso8601String(),
            ];
        });

        return response()->json($result);
    }

    /**
     * GET /api/v1/course-packages/{id}
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => '找不到方案'], 404);
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $members = StudentClass::where('PackageID', $pkg->id)->get();
        // Net per member (debits minus credits): a reverted and re-attended lesson writes −1, +1, −1 (#4275).
        $perSubjectUsed = PackageSessionLedger::where('package_id', $pkg->id)
            ->groupBy('student_class_id')
            ->selectRaw('student_class_id, -SUM(delta) as used')
            ->pluck('used', 'student_class_id');
        $planning = app(SharedPackagePlanningService::class)->summarize($pkg);
        $memberDetails = $members->map(function ($m) use ($perSubjectUsed) {
            return [
                'student_class_id'   => $m->ID,
                'subject'            => $m->displaySubjectName(),
                'start_date'         => substr((string) $m->StartDate, 0, 10),
                'teacher_id'         => (int) $m->TeacherID,
                'teacher_name'       => DB::table('User')->where('id', (int) $m->TeacherID)->value('Name') ?? '',
                'class_type'         => $m->ClassType,
                'stop'               => (bool) $m->Stop,
                'scheduling_policy'  => (string) ($m->scheduling_policy ?? 'auto_recurrence'),
                'duration_minutes'   => (int) ($m->SessionDuration ?: 120),
                'start_time'         => substr((string) ($m->time ?: $m->time1 ?: '16:00'), 0, 5),
                'subject_used'       => max(0, (int) ($perSubjectUsed[$m->ID] ?? 0)),
            ];
        });

        $active = $members->reject(fn ($m) => (bool) $m->Stop);
        $batch = $pkg->billing_mode === CoursePackage::BILLING_MODE_SESSION && $pkg->enabled && !$pkg->stop
            && $active->count() > 1 && $active->contains('scheduling_policy', ManualSessionBookingService::POLICY)
            && in_array($role, ['director', 'admin', 'super_admin'], true);
        return response()->json([
            'id'                 => $pkg->id,
            'manual_batch_limit' => $batch ? PackageSessionBatchService::MAX_SLOTS : 0,
            'manual_available_sessions' => $batch ? app(SharedPackagePlanningService::class)->manualAvailable($pkg, $planning) : null,
            'manual_group_slots' => $batch ? PackageSessionBatchService::groupSlots($pkg, $active) : [],
            'student_id'         => $pkg->student_id,
            'campus_id'          => $pkg->campus_id,
            'name'               => $pkg->name,
            'total_sessions'     => $pkg->total_sessions,
            'remaining_sessions' => $planning['remaining_sessions'],
            'used_sessions'      => $planning['actual_consumed'],
            'purchased_entitlement' => $planning['purchased_entitlement'],
            'actual_consumed'    => $planning['actual_consumed'],
            'future_planned_sessions' => $planning['future_planned_sessions'],
            'overage_sessions'   => $planning['overage_sessions'],
            'renewal_warning'    => $planning['renewal_warning'],
            'renewal_message'    => $planning['renewal_message'],
            'paid'               => $pkg->paid,
            'paid_at'            => $pkg->paid_at,
            'stop'               => $pkg->stop,
            'closed_reason'      => $pkg->closed_reason,
            'rate'               => $pkg->rate,
            'rate_unit'          => $pkg->rate_unit,
            'class_type'         => $pkg->class_type,
            'members'            => $memberDetails,
            'ledger_net'         => PackageSessionLedger::netDelta($pkg->id),
        ]);
    }

    /**
     * POST /api/v1/course-packages/create-multi-subject
     * Create a package and its member StudentClass rows in one transaction.
     */
    public function createMultiSubject(Request $request): JsonResponse
    {
        $data = $request->validate([
            'student_id'       => 'required|integer|exists:Student,id',
            'branch_id'        => 'required|integer',
            'name'             => 'required|string|max:128',
            'payment_type'     => 'nullable|in:session,monthly',
            'total_sessions'   => 'nullable|integer|min:1|max:999',
            'settlement_day'   => 'nullable|integer|min:1|max:31',
            'rate'             => 'required|numeric|min:0',
            'rate_unit'        => 'nullable|in:session,hour',
            'class_type'       => 'nullable|in:one_on_one,one_on_two,one_on_three,tutoring,trial',
            'paid_at'          => 'nullable|date',
            'subjects'         => 'required|array|min:1|max:10',
            'subjects.*.subject_id'      => 'nullable|integer',
            'subjects.*.subject_name'    => 'nullable|string|max:64',
            'subjects.*.teacher_id'      => 'required|integer',
            'subjects.*.teaching_campus_id' => 'nullable|integer|min:1',
            'subjects.*.room_id' => 'nullable|integer|exists:rooms,id',
            'subjects.*.start_date'      => 'nullable|date',
            'subjects.*.confirmed_dates'   => 'nullable|array',
            'subjects.*.confirmed_dates.*' => 'date',
            'subjects.*.planned_dates'     => 'nullable|array|max:999',
            'subjects.*.scheduling_policy' => 'nullable|in:auto_recurrence,manual_occurrence',
            'subjects.*.days_of_week'    => 'nullable|array|max:6',
            'subjects.*.days_of_week.*'  => 'integer|min:1|max:7',
            'subjects.*.day_time_slots'  => 'nullable|array|max:6',
            'subjects.*.day_time_slots.*.weekday'   => 'nullable|integer|min:1|max:7',
            'subjects.*.day_time_slots.*.start_time' => 'nullable|date_format:H:i',
            'subjects.*.start_time'      => 'nullable|date_format:H:i',
            'subjects.*.duration_hours'  => 'nullable|numeric|min:0.5|max:8',
            'end_date'                   => 'nullable|date',
        ]);

        $isMonthly = ($data['payment_type'] ?? 'session') === 'monthly';
        if (!$isMonthly && empty($data['total_sessions'])) {
            return response()->json(['message' => '堂數制方案必須填寫總堂數（total_sessions）'], 422);
        }
        if ($isMonthly) {
            if (count($data['subjects']) < 2) {
                return response()->json(['message' => '多科月結方案至少需要 2 個科目'], 422);
            }
            if (empty($data['rate']) || (float) $data['rate'] <= 0) {
                return response()->json(['message' => '月結方案必須設定每堂費率（rate > 0）'], 422);
            }
            if (empty($data['settlement_day'])) {
                return response()->json(['message' => '月結方案必須填寫結算日（settlement_day）'], 422);
            }
        }
        $pkgEndDate = $data['end_date'] ?? null;
        if ($pkgEndDate) {
            $maxEnd = Carbon::today()->addDays(730)->toDateString();
            if ($pkgEndDate > $maxEnd) {
                return response()->json([
                    'message' => '結束日不可超過 2 年（730 天）',
                    'errors' => ['end_date' => ['結束日距今不可超過 730 天。']],
                ], 422);
            }
        }

        $totalSessions = $isMonthly ? 0 : (int) $data['total_sessions'];

        foreach ($data['subjects'] as $i => $spec) {
            if (empty($spec['subject_id']) && empty($spec['subject_name'])) {
                return response()->json([
                    'message' => "科目 #{$i} 須提供 subject_id 或 subject_name",
                ], 422);
            }
            if (empty($spec['subject_id']) && !empty($spec['subject_name'])) {
                $resolved = FrontendSubjectIdResolver::resolve($spec['subject_name']);
                if ($resolved === null) {
                    return response()->json([
                        'message' => "無法解析科目「{$spec['subject_name']}」",
                    ], 422);
                }
                $data['subjects'][$i]['subject_id'] = $resolved;
            }
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        $branchId = (int) $data['branch_id'];

        if ($role !== 'super_admin' && !in_array($branchId, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $studentCampusId = (int) (Student::where('id', (int) $data['student_id'])->value('CampusID') ?? 0);
        if ($studentCampusId > 0 && $studentCampusId !== $branchId) {
            return response()->json(['message' => '學生不屬於該分校'], 422);
        }

        $teacherAssignments = [];
        foreach ($data['subjects'] as $index => $subject) {
            $teacherAssignments["subjects.{$index}.teacher_id"] = (int) $subject['teacher_id'];
        }
        if ($teacherErrors = EnrollmentService::teacherAssignmentErrors($teacherAssignments)) {
            return response()->json([
                'message' => '請選擇在職老師。',
                'errors' => $teacherErrors,
            ], 422);
        }

        return DB::transaction(function () use ($data, $branchId, $isMonthly, $totalSessions, $pkgEndDate, $role) {
            $subjects = collect($data['subjects']);
            DB::table('User')->whereIn('id', $subjects->pluck('teacher_id')->unique())
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $rooms = $subjects->pluck('room_id')->filter()->unique();
            if ($rooms->isNotEmpty()) {
                DB::table('rooms')->whereIn('id', $rooms)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $owner = Student::whereKey($data['student_id'])->lockForUpdate()->value('CampusID');
            if ((int) $owner !== $branchId || !$owner) {
                return response()->json(['message' => '學生不屬於該分校'], 422);
            }
            $pkg = CoursePackage::create([
                'student_id'         => (int) $data['student_id'],
                'campus_id'          => $branchId,
                'name'               => $data['name'],
                'billing_mode'       => $isMonthly ? 'date' : 'count',
                'settlement_day'     => $isMonthly ? ($data['settlement_day'] ?? null) : null,
                'total_sessions'     => $totalSessions,
                'remaining_sessions' => $totalSessions,
                'used_sessions'      => 0,
                'rate'               => (float) $data['rate'],
                'rate_unit'          => $data['rate_unit'] ?? 'session',
                'class_type'         => $data['class_type'] ?? 'one_on_one',
                'paid'               => !empty($data['paid_at']),
                'paid_at'            => $data['paid_at'] ?? null,
                'stop'               => false,
                'enabled'            => true,
            ]);

            $createdMembers = [];
            $membersScheduled = [];
            $poolMembers = [];
            $usesPartnerCampus = collect($data['subjects'])->contains(fn ($subject) =>
                !empty($subject['teaching_campus_id']) && (int) $subject['teaching_campus_id'] !== $branchId);
            $locationMembers = [];
            $memberCampuses = [];
            $packageSlots = [];
            $packageOpenings = [];
            $plannedToMaterialize = [];
            $isGroupPackage = in_array((string) ($data['class_type'] ?? 'one_on_one'), SharedPackagePlanningService::GROUP_CLASS_TYPES, true);
            $rejectCrossCampus = static function (string $date, int $campusId): never {
                $message = '同一位學生的方案科目不能在同一時段排在兩個分校。';
                throw new HttpResponseException(response()->json(['message' => $message,
                    'conflicts' => [['type' => 'cross_campus', 'message' => $message,
                        'schedule_date' => $date, 'campus_id' => $campusId]]], 409));
            };
            $scController = app(\App\Services\Scheduling\ContractSessionSchedule::class);
            $materializer = app(ClassSessionMaterializationService::class);

            foreach ($data['subjects'] as $subjectSpec) {
                $subjectId = (int) $subjectSpec['subject_id'];
                $teacherId = (int) $subjectSpec['teacher_id'];
                [$teachingCampus, $refusal] = TeachingCampus::requested($subjectSpec['teaching_campus_id'] ?? null, $branchId, $role);
                $roomId = isset($subjectSpec['room_id']) ? (int) $subjectSpec['room_id'] : null;
                $location = $teachingCampus ?? $branchId;
                $rawPlannedDates = $subjectSpec['planned_dates'] ?? [];
                $manual = $rawPlannedDates !== [] || ($subjectSpec['scheduling_policy'] ?? null) === ManualSessionBookingService::POLICY;
                // Dates picked by hand follow ManualSessionBookingService: the teacher must belong to the campus of the lesson.
                $refusal ??= $teachingCampus || $manual ? TeachingCampus::teacherRefusal($teacherId, $location) : null;
                $refusal ??= TeachingCampus::roomRefusal($roomId, $location);
                if ($refusal) {
                    throw new HttpResponseException(response()->json(['message' => $refusal], 422));
                }
                $durationHours = (float) ($subjectSpec['duration_hours'] ?? 2);
                $durationMinutes = (int) round($durationHours * 60);

                $startDate = !empty($subjectSpec['start_date'])
                    ? $subjectSpec['start_date']
                    : Carbon::today()->toDateString();
                $startTimeStr = $subjectSpec['start_time'] ?? '16:00';

                $scheduleFields = [];
                $hasSchedule = false;
                $scheduleSlots = [];

                $dayTimeSlots = $subjectSpec['day_time_slots'] ?? [];
                $daysOfWeek = $subjectSpec['days_of_week'] ?? [];
                if ($isMonthly && $manual) {
                    throw new HttpResponseException(response()->json(['message' => '逐堂自訂日期僅支援堂數制多科方案'], 422));
                }
                if ($manual && (!empty($dayTimeSlots) || !empty($daysOfWeek))) {
                    throw new HttpResponseException(response()->json(['message' => '同一科目不可同時使用固定每週排課與逐堂自訂日期'], 422));
                }

                if (!empty($dayTimeSlots)) {
                    foreach ($dayTimeSlots as $slot) {
                        $wd = (int) ($slot['weekday'] ?? 0);
                        if ($wd < 1 || $wd > 7) {
                            continue;
                        }
                        $t = (string) ($slot['start_time'] ?? $slot['time'] ?? $startTimeStr);
                        $scheduleSlots[] = ['weekday' => $wd, 'time' => $t];
                    }
                } elseif (!empty($daysOfWeek)) {
                    foreach ($daysOfWeek as $dow) {
                        $wd = (int) $dow;
                        if ($wd < 1 || $wd > 7) {
                            continue;
                        }
                        $scheduleSlots[] = ['weekday' => $wd, 'time' => $startTimeStr];
                    }
                }

                if (count($scheduleSlots) > 6) {
                    Log::warning('CoursePackage createMultiSubject schedule slots truncated to 6', [
                        'subject_id' => $subjectId,
                        'original'   => count($scheduleSlots),
                    ]);
                    $scheduleSlots = array_slice($scheduleSlots, 0, 6);
                }

                if (!empty($scheduleSlots)) {
                    $hasSchedule = true;
                    // Count contracts materialize their start date as the first lesson, even off-pattern.
                    // Default a multi-campus subject to its first selected weekday to avoid inventing a clash.
                    if ($usesPartnerCampus && !$isMonthly && empty($subjectSpec['start_date'])) {
                        $today = Carbon::today();
                        $offsets = array_map(fn ($slot) => ($slot['weekday'] - $today->dayOfWeekIso + 7) % 7, $scheduleSlots);
                        $startDate = $today->addDays(min($offsets))->toDateString();
                    }
                    $slots = array_map(fn ($slot) => ['day_of_week' => $slot['weekday'], 'start_time' => $slot['time'],
                        'end_time' => Carbon::parse($slot['time'])->addMinutes(max(30, $durationMinutes))->format('H:i')], $scheduleSlots);
                    // Different subjects can share a group slot, provided the student can attend both at one campus.
                    foreach ($slots as $slot) {
                        foreach ($packageSlots[$slot['day_of_week']] ?? [] as $prior) {
                            if ($location === $prior['campus'] || $slot['start_time'] >= $prior['end_time']
                                || $slot['end_time'] <= $prior['start_time']) {
                                continue;
                            }
                            $today = Carbon::today();
                            $first = Carbon::parse(max($today->toDateString(), $startDate, $prior['start_date']))->startOfDay();
                            $first->addDays(($slot['day_of_week'] - $first->dayOfWeekIso + 7) % 7);
                            if ($first->isToday() && min($slot['end_time'], $prior['end_time']) <= Carbon::now()->format('H:i')) {
                                $first->addWeek();
                            }
                            if (!$isMonthly || !$pkgEndDate || $first->toDateString() <= $pkgEndDate) {
                                $rejectCrossCampus($first->toDateString(), $prior['campus']);
                            }
                        }
                        foreach ($packageOpenings as $openDate => $priors) {
                            if ($openDate < $startDate || Carbon::parse($openDate)->dayOfWeekIso !== $slot['day_of_week']
                                || ($isMonthly && $pkgEndDate && $openDate > $pkgEndDate)) {
                                continue;
                            }
                            foreach ($priors as $prior) {
                                if ($location !== $prior['campus'] && $slot['start_time'] < $prior['end_time']
                                    && $slot['end_time'] > $prior['start_time']) {
                                    $rejectCrossCampus($openDate, $prior['campus']);
                                }
                            }
                        }
                        $packageSlots[$slot['day_of_week']][] = $slot + ['campus' => $location, 'start_date' => $startDate];
                    }
                    if (!$isMonthly && $startDate >= Carbon::today()->toDateString()) {
                        $openDow = Carbon::parse($startDate)->dayOfWeekIso;
                        $openSlots = array_values(array_filter($slots, fn ($s) => $s['day_of_week'] === $openDow)) ?: [$slots[0]];
                        foreach ($openSlots as $open) {
                            if ($startDate === Carbon::today()->toDateString() && $open['end_time'] <= Carbon::now()->format('H:i')) {
                                continue;
                            }
                            foreach ($packageOpenings[$startDate] ?? [] as $prior) {
                                if ($location !== $prior['campus'] && $open['start_time'] < $prior['end_time']
                                    && $open['end_time'] > $prior['start_time']) {
                                    $rejectCrossCampus($startDate, $prior['campus']);
                                }
                            }
                            foreach ($packageSlots[$openDow] ?? [] as $prior) {
                                if ($location !== $prior['campus'] && $prior['start_date'] <= $startDate
                                    && $open['start_time'] < $prior['end_time'] && $open['end_time'] > $prior['start_time']) {
                                    $rejectCrossCampus($startDate, $prior['campus']);
                                }
                            }
                            $packageOpenings[$startDate][] = $open + ['campus' => $location];
                        }
                    }
                    $guard = app(ScheduleGuardService::class);
                    // #5874 (Founder 2026-12-03): every package runs the full capacity guard, with or without a room.
                    $conflicts = $guard->validateRecurringCourse([
                        'teacher_id' => $teacherId, 'branch_id' => $location, 'room_id' => $roomId,
                        'class_type' => $data['class_type'] ?? 'one_on_one', 'slots' => $slots,
                        'exclude_student_id' => (int) $data['student_id'], 'start_date' => $startDate,
                        'end_date' => $isMonthly ? $pkgEndDate : null,
                    ]);
                    if ($conflicts) {
                        if (!$teachingCampus && !$roomId && $conflicts[0]['type'] === 'cross_campus') {
                            throw new HttpResponseException(ScheduleGuardService::crossCampusResponse($conflicts[0]));
                        }
                        throw new HttpResponseException(response()->json(['message' => $conflicts[0]['message'], 'conflicts' => $conflicts], 409));
                    }
                    if (count($scheduleSlots) === 1) {
                        $scheduleFields['week'] = $scheduleSlots[0]['weekday'];
                        $scheduleFields['time'] = $scheduleSlots[0]['time'];
                    } else {
                        foreach ($scheduleSlots as $idx => $slot) {
                            $n = $idx + 1;
                            $scheduleFields["week{$n}"] = $slot['weekday'];
                            $scheduleFields["time{$n}"] = $slot['time'];
                        }
                    }
                }

                $createPayload = [
                    'StudentID'         => (int) $data['student_id'],
                    'GradeID'           => 1,
                    'SubjectID'         => $subjectId,
                    'TeacherID'         => $teacherId,
                    'by1'               => 1,
                    'Period'            => 4,
                    'StartDate'         => $startDate,
                    'TotalHours'        => 0,
                    'room_id'           => $roomId,
                    'ScheduleMode'      => $isMonthly ? 'date' : 'count',
                    'scheduling_policy' => $manual ? ManualSessionBookingService::POLICY : 'auto_recurrence',
                    'SessionCount'      => $totalSessions,
                    'RemainingSessions' => $totalSessions,
                    'UsedSessions'      => 0,
                    'SessionDuration'   => $durationMinutes,
                    'ClassType'         => $data['class_type'] ?? 'one_on_one',
                    'Rate'              => (float) $data['rate'],
                    'rate_unit'         => $data['rate_unit'] ?? 'session',
                    'settlement_day'    => $isMonthly ? ($data['settlement_day'] ?? null) : null,
                    'Charge'            => 0,
                    'Pay'               => 0,
                    'Paid'              => !empty($data['paid_at']) ? 1 : 0,
                    'PayDate'           => $data['paid_at'] ?? null,
                    'Stop'              => 0,
                    'PackageID'            => $pkg->id,
                    'PackageTotalSessions' => $totalSessions,
                    'PackageName'          => $data['name'],
                ];
                if ($isMonthly && $pkgEndDate) {
                    $createPayload['EndDate'] = $pkgEndDate;
                }
                $createPayload = array_merge($createPayload, $scheduleFields);
                if ($manual) {
                    $createPayload['time'] = $startTimeStr;
                }

                $sc = new StudentClass($createPayload);
                $sc->forceFill(['teaching_campus_id' => $teachingCampus])->save();
                $memberCampuses[(int) $sc->ID] = $location;

                $locationMembers[] = $sc;

                $confirmedDates = $subjectSpec['confirmed_dates'] ?? [];
                foreach ($confirmedDates as $cDate) {
                    $endTime = Carbon::createFromFormat('H:i', $startTimeStr)
                        ->addMinutes($durationMinutes)
                        ->format('H:i');

                    $endsAt = Carbon::parse($cDate)->setTimeFromTimeString($startTimeStr)->addMinutes($durationMinutes);
                    if ($endsAt->isFuture()) {
                        throw new HttpResponseException(response()->json(['message' => '只能補登已結束的堂次。'], 422));
                    }

                    $session = app(ClassSessionMaterializationService::class)->upsertSlot([
                        'StudentClassID' => $sc->ID,
                        'SessionDate'    => $cDate,
                        'StartTime'      => $startTimeStr,
                        'EndTime'        => $endTime,
                        'Status'         => 'attended',
                    ])['session'];

                    // FR-003: two member subjects sharing a past date and time debit a group package once (#4455).
                    PackageDeductionService::deductUnderSlotRule(
                        $pkg->id,
                        $sc->ID,
                        $session->id,
                        'attended',
                        null
                    );
                }

                if (!$isMonthly && !empty($rawPlannedDates)) {
                    array_push($plannedToMaterialize, ...app(PackagePlannedDates::class)
                        ->slots($sc, $subjectId, $rawPlannedDates, $startDate, $startTimeStr, $durationMinutes));
                }

                $subjectName = DB::table('Subject')->where('id', $subjectId)->value('Subject_Name')
                    ?? DB::table('BaseData')->where('Name', '課程')->where('id', $subjectId)->value('Val')
                    ?? '課程';

                if ($isMonthly && $hasSchedule && $pkgEndDate) {
                    $sessions = \App\Services\Scheduling\ContractSessionSchedule::buildSessionsFromWeeklySchedule(
                        (int) $sc->ID,
                        $startDate,
                        $pkgEndDate,
                        $scheduleSlots,
                        $durationMinutes,
                        true
                    );
                    if (!empty($sessions)) {
                        foreach ($sessions as $sessionSlot) {
                            $materializer->upsertSlot($sessionSlot);
                        }
                        Log::info('monthly_recurring_package: auto-generated sessions', [
                            'package_id'  => $pkg->id,
                            'subject_id'  => $subjectId,
                            'start_date'  => $startDate,
                            'end_date'    => $pkgEndDate,
                            'count'       => count($sessions),
                        ]);
                    }
                } elseif (!$isMonthly && $hasSchedule && $totalSessions > 0) {
                    $poolMembers[] = $sc->fresh(); // filled together below so subjects share the pool by date
                }

                $createdMembers[] = [
                    'student_class_id'  => $sc->ID,
                    'subject_id'        => $subjectId,
                    'subject_name'      => $subjectName,
                    'teacher_id'        => $teacherId,
                    'scheduling_policy' => (string) ($sc->scheduling_policy ?? 'auto_recurrence'),
                    'confirmed_count'   => count($confirmedDates),
                ];

                $membersScheduled[] = [
                    'student_class_id'   => (int) $sc->ID,
                    'subject'            => $subjectName,
                    'has_schedule'       => $hasSchedule,
                ];
            }

            foreach ($plannedToMaterialize as $plannedSlot) {
                $materializer->upsertSlot($plannedSlot);
            }
            if ($poolMembers !== []) {
                // Hand-picked members gain no lessons here, but a weekly sibling joins their group slots for free.
                $handPicked = array_filter($locationMembers, fn ($m) => $m->scheduling_policy === ManualSessionBookingService::POLICY);
                $scController->fillSharedPool($pkg->fresh(), [...$poolMembers, ...$handPicked], $totalSessions);
            }
            if (count(array_unique($memberCampuses)) > 1 || $plannedToMaterialize !== []) {
                $now = Carbon::now();
                $byDate = [];
                $materialized = ClassSession::whereIn('StudentClassID', array_keys($memberCampuses))
                    ->where('Status', 'scheduled')
                    ->where(fn ($q) => $q->where('SessionDate', '>', $now->toDateString())
                        ->orWhere(fn ($q) => $q->where('SessionDate', $now->toDateString())->where('EndTime', '>', $now->toTimeString())))
                    ->toBase()->get(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime']);
                foreach ($materialized as $session) {
                    $d = substr((string) $session->SessionDate, 0, 10);
                    $st = substr((string) $session->StartTime, 0, 5);
                    $et = substr((string) $session->EndTime, 0, 5);
                    $campus = $memberCampuses[(int) $session->StudentClassID];
                    foreach ($byDate[$d] ?? [] as $prior) {
                        if ($st >= $prior['end'] || $et <= $prior['start']) {
                            continue;
                        }
                        if ($prior['campus'] !== $campus) {
                            $rejectCrossCampus($d, $prior['campus']);
                        }
                        if ($plannedToMaterialize !== [] && (!$isGroupPackage || $prior['start'] !== $st || $prior['end'] !== $et)) {
                            throw new HttpResponseException(response()->json([
                                'message' => "方案內科目於 {$d} {$st}–{$et} 時段重疊，請調整日期或時間。",
                                'conflicts' => [['type' => 'student_conflict', 'schedule_date' => $d, 'message' => "方案內科目於 {$d} {$st}–{$et} 時段重疊"]],
                            ], 409));
                        }
                    }
                    $byDate[$d][] = ['campus' => $campus, 'start' => $st, 'end' => $et];
                }
            }
            $now = Carbon::now();
            $slots = ClassSession::whereIn('StudentClassID', array_keys($memberCampuses))->where('Status', 'scheduled')
                ->where(fn ($q) => $q->where('SessionDate', '>', $now->toDateString())
                    ->orWhere(fn ($q) => $q->where('SessionDate', $now->toDateString())->where('EndTime', '>', $now->toTimeString())))
                ->toBase()->get(['StudentClassID', 'SessionDate', 'StartTime', 'EndTime'])->map(fn ($s) => (array) $s)->all();
            $meta = [];
            foreach ($locationMembers as $course) {
                $meta[$course->ID] = [
                    'teacher_id' => $course->TeacherID, 'branch_id' => $memberCampuses[$course->ID], 'room_id' => $course->room_id,
                    'class_type' => $course->ClassType, 'exclude_course_id' => $course->ID,
                    'exclude_student_id' => $course->StudentID,
                ];
            }
            foreach (PackagePlannedDates::conflicts($meta, $slots, true) as $conflicts) {
                throw new HttpResponseException(response()->json(['message' => $conflicts[0]['message'], 'conflicts' => $conflicts], 409));
            }
            // 統計補排後實際 ClassSession 數量與首堂日期
            foreach ($membersScheduled as &$ms) {
                $first = ClassSession::where('StudentClassID', $ms['student_class_id'])
                    ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted']);
                $ms['scheduled_count'] = (clone $first)->count();
                $ms['first_session_date'] = ($d = $first->orderBy('SessionDate')->orderBy('StartTime')->value('SessionDate')) ? substr((string) $d, 0, 10) : null;
            }
            unset($ms);

            $pkg->recomputeCounters();
            $planning = app(SharedPackagePlanningService::class)->summarize($pkg->fresh());
            // Counted from the rows: a weekly subject's lessons that already ended are backfilled without a ledger debit (#4757).
            if ($plannedToMaterialize !== [] && ClassSession::whereIn('StudentClassID', array_keys($memberCampuses))
                ->toBase()->get(['StudentClassID', 'SessionDate', 'StartTime'])
                ->unique(fn ($s) => ($isGroupPackage ? '' : $s->StudentClassID . '|') . substr((string) $s->SessionDate, 0, 10) . '|' . substr((string) $s->StartTime, 0, 5))
                ->count() > $totalSessions) {
                throw new HttpResponseException(response()->json([
                    'message' => "已補登與逐堂預排合計超過方案總堂數（{$totalSessions} 堂）",
                ], 422));
            }

            Log::info('CoursePackage createMultiSubject', [
                'package_id'       => $pkg->id,
                'campus_id'        => $pkg->campus_id,
                'total_sessions'   => $pkg->total_sessions,
                'billing_mode'     => $pkg->billing_mode,
                'member_count'     => count($createdMembers),
                'members_scheduled' => array_map(fn ($m) => [
                    'student_class_id' => $m['student_class_id'],
                    'scheduled_count'  => $m['scheduled_count'],
                    'has_schedule'     => $m['has_schedule'],
                ], $membersScheduled),
            ]);

            return response()->json([
                'message'    => '方案已建立',
                'package_id' => $pkg->id,
                'package'    => [
                    'id'                 => $pkg->id,
                    'name'               => $pkg->name,
                    'total_sessions'     => $pkg->total_sessions,
                    'remaining_sessions' => $planning['remaining_sessions'],
                    'used_sessions'      => $planning['actual_consumed'],
                    'purchased_entitlement' => $planning['purchased_entitlement'],
                    'actual_consumed'    => $planning['actual_consumed'],
                    'future_planned_sessions' => $planning['future_planned_sessions'],
                    'overage_sessions'   => $planning['overage_sessions'],
                    'renewal_warning'    => $planning['renewal_warning'],
                    'renewal_message'    => $planning['renewal_message'],
                ],
                'members'           => $createdMembers,
                'members_scheduled' => $membersScheduled,
                'planning'          => $planning,
            ], 201);
        }, DeadlockRetry::ATTEMPTS); // a new package's first debits are the empty-ledger gap-lock case (#4470)
    }

    /**
     * POST /api/v1/course-packages/{id}/recompute
     * Recompute package counters from ledger (admin repair tool).
     */
    public function recompute(Request $request, int $id): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        if ($role !== 'super_admin') {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            if (!empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $result = PackageDeductionService::fullRecompute($id);
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 404);
        }

        Log::info('CoursePackage recompute', [
            'package_id' => $id,
            'by_user'    => $request->attributes->get('auth_user')?->id ?? 0,
            'result'     => $result,
        ]);

        return response()->json(array_merge(['message' => '重算完成'], $result));
    }

    /**
     * POST /api/v1/course-packages/{id}/rebalance   { "dry_run": bool }
     *
     * Founder 2026-12-11: subjects of a shared count pool planned one after another let the first ones take every lesson left
     * (one subject planned to next June, another with nothing). This re-plans the pool's lessons that can still move so the
     * subjects alternate by date (ContractSessionSchedule::fillSharedPool, the rule a total change uses), up to what the pool
     * has left. A lesson that cannot move keeps its place: today's, marked, a contract exception, or one anything points at
     * (SharedPackagePlanningService::plannedSlots, the #4734 rule). Moved rows never happened, so they are deleted, not
     * cancelled (a cancelled date stays taken; SharedPoolTrimStrategy). A dry run does the same work and rolls it back, so
     * the preview is exactly what the confirm writes. No bill, payment, ledger or price is touched.
     */
    public function rebalance(Request $request, int $id): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => '找不到方案'], 404);
        }
        if ($role !== 'super_admin') {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            if (!empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }
        $planning = app(SharedPackagePlanningService::class);
        if ($pkg->billing_mode !== CoursePackage::BILLING_MODE_SESSION || !$planning->isSharedPackage($pkg)) {
            return response()->json(['message' => '只有多科共用的堂數方案可以平均排課。', 'code' => 'not_shared_count_pool'], 422);
        }
        $dryRun = $request->boolean('dry_run');
        $members = StudentClass::where('PackageID', $pkg->id)->where(static fn ($q) => $q->where('Stop', 0)->orWhereNull('Stop'))
            ->where(static fn ($q) => $q->where('ScheduleMode', 'count')->orWhereNull('ScheduleMode'))->orderBy('ID')->get();
        $names = Subject::whereIn('id', $members->pluck('SubjectID')->filter()->all())->pluck('Subject_Name', 'id');
        $today = Carbon::today()->toDateString();
        $planned = static fn (): array => ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->whereDate('SessionDate', '>=', $today)
            ->whereIn('Status', ['scheduled', 'rescheduled', 'leave_requested'])->selectRaw('StudentClassID, COUNT(*) as n')
            ->groupBy('StudentClassID')->pluck('n', 'StudentClassID')->map(fn ($n) => (int) $n)->all();
        $before = $planned();

        DB::beginTransaction();
        try {
            $pkg = CoursePackage::whereKey($pkg->id)->lockForUpdate()->first();
            // Only lessons fillSharedPool plans again may go: a date-mode, manually booked or slot-less member is never refilled.
            $refillable = $members->filter(fn (StudentClass $m) => (string) ($m->scheduling_policy ?? '') !== \App\Services\ManualSessionBookingService::POLICY
                && \App\Services\Scheduling\ContractSessionSchedule::resolveScheduleSlotsForRebuild($m) !== [])->keyBy('ID');
            [$free] = $planning->plannedSlots($pkg, true);
            $ids = $free->filter(fn ($slot) => $slot->every(fn (ClassSession $s) => $refillable->has((int) $s->StudentClassID)))
                ->flatten(1)->pluck('id')->all();
            ClassSession::query()->whereIn('id', $ids)->get()->each->delete(); // ClassSessionObserver::deleted audits each row
            // fillSharedPool backfills a member with no lessons at all from its start date as already-taught lessons (package
            // creation). A started subject left with no rows here would be debited for lessons that never happened: refuse.
            $bare = $members->first(fn (StudentClass $m) => substr((string) $m->StartDate, 0, 10) <= $today
                && !ClassSession::where('StudentClassID', $m->ID)->exists());
            if ($bare !== null) {
                DB::rollBack();

                return response()->json(['message' => '有科目已經開始但還沒有任何一堂課，請先在該科排好第一堂再平均排課。', 'code' => 'member_without_lessons'], 422);
            }
            app(\App\Services\Scheduling\ContractSessionSchedule::class)->fillSharedPool($pkg->fresh(), $members->all(), (int) $pkg->total_sessions);
            $after = $planned();
            $summary = $planning->summarize($pkg->fresh());
            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        if (!$dryRun) {
            Log::info('CoursePackage rebalance', ['package_id' => $pkg->id, 'by_user' => $request->attributes->get('auth_user')->id ?? 0,
                'moved' => count($ids), 'before' => $before, 'after' => $after]);
        }

        return response()->json([
            'message' => $dryRun ? '預覽，尚未變更。' : '已改成各科輪流排課。',
            'dry_run' => $dryRun,
            'remaining_sessions' => (int) $summary['remaining_sessions'],
            'planned_after' => (int) $summary['future_planned_sessions'],
            'subjects' => $members->map(fn (StudentClass $m) => [
                'student_class_id' => (int) $m->ID,
                'subject' => (string) ($names[$m->SubjectID] ?? '科目'),
                'before' => $before[$m->ID] ?? 0,
                'after' => $after[$m->ID] ?? 0,
            ])->values(),
        ]);
    }

    /**
     * POST /api/v1/course-packages/{id}/month-bill   { "billing_period": "YYYY-MM" }
     *
     * Founder 2026-12-03 (#5866): issue the ONE bill of a finished month of a monthly shared package (PackageMonthBill).
     * Idempotent; takes no money. Director of the package's campus, admin or super_admin.
     */
    public function monthBill(Request $request, int $id): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }
        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => 'Package not found'], 404);
        }
        if ($role !== 'super_admin') {
            $campusIds = array_map('intval', (array) $request->attributes->get('auth_campus_ids', []));
            // Y10: the package's campus and the student's current campus (collection itself checks the student's).
            $studentCampus = (int) \App\Models\Student::query()->whereKey($pkg->student_id)->value('CampusID');
            if (!in_array((int) $pkg->campus_id, $campusIds, true) || !in_array($studentCampus, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }
        $data = $request->validate(['billing_period' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);

        $result = app(\App\Services\Billing\PackageMonthBill::class)->issue($pkg, $data['billing_period']);
        if (!isset($result['invoice'])) {
            return response()->json(['message' => $result['message'], 'code' => $result['code']], 422);
        }
        Log::info('CoursePackage month bill', ['package_id' => $id, 'invoice_id' => (int) $result['invoice']->id,
            'created' => $result['created'], 'by_user' => (int) data_get($request->attributes->get('auth_user'), 'id')]);

        return response()->json([
            'invoice_id' => (int) $result['invoice']->id,
            'student_class_id' => (int) $result['invoice']->StudentClassID,
            'billing_period' => (string) $result['invoice']->billing_period,
            'total_amount' => (int) $result['invoice']->TotalAmount,
            'created' => (bool) $result['created'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * POST /api/v1/course-packages/{id}/rebuild-ledger
     *
     * FR-005 — Rebuild package_session_ledger from attended ClassSession records.
     * Use when a package's remaining_sessions is visibly wrong (e.g. group-class
     * over-deduction before the FR-003 dedup was shipped) and cannot be fixed by
     * /recompute alone (which only re-reads existing ledger rows).
     *
     * Body:
     *   { "dry_run": true|false }   optional; default false
     *
     * Auth: director / admin / super_admin only, and the package must belong to a
     * campus the caller has access to.
     */
    public function rebuildLedger(Request $request, int $id): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => 'Package not found'], 404);
        }

        if ($role !== 'super_admin') {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            if (!empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $data = $request->validate([
            'dry_run' => 'nullable|boolean',
        ]);
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $result = PackageDeductionService::rebuildLedgerFromSessions($id, $dryRun);
        if (isset($result['error'])) {
            return response()->json(['message' => $result['error']], 404);
        }

        Log::info('CoursePackage rebuildLedger', [
            'package_id' => $id,
            'campus_id'  => $pkg->campus_id,
            'dry_run'    => $dryRun,
            'by_user'    => $request->attributes->get('auth_user')?->id ?? 0,
            'result'     => $result,
        ]);

        $message = $dryRun ? 'Dry-run 完成（未寫入）' : 'Ledger 已重建';
        return response()->json(array_merge(['message' => $message], $result));
    }

    /**
     * POST /api/v1/student-classes/{studentClass}/convert-to-package
     *
     * The source course remains the historical contract. Its authoritative
     * used count is seeded into the package ledger, so only the unused balance
     * becomes shared entitlement. No invoice, payment, attendance or session
     * row is moved or deleted.
     */
    public function convertToPackage(Request $request, StudentClass $studentClass): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'name' => 'required|string|max:128',
            'additional_subject' => 'required|array',
            'additional_subject.subject_id' => 'nullable|integer',
            'additional_subject.subject_name' => 'nullable|string|max:64',
            'additional_subject.teacher_id' => 'required|integer|exists:User,id',
        ]);

        $campusId = (int) Student::where('id', (int) $studentClass->getAttribute('StudentID'))->value('CampusID');
        $campusIds = $role === 'super_admin' ? [] : (array) $request->attributes->get('auth_campus_ids', []);
        if ($campusId <= 0 || (!empty($campusIds) && !in_array($campusId, array_map('intval', $campusIds), true))) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $additional = $data['additional_subject'];
        $subjectId = (int) ($additional['subject_id'] ?? 0);
        if ($subjectId <= 0 && !empty($additional['subject_name'])) {
            $subjectId = (int) (FrontendSubjectIdResolver::resolve($additional['subject_name']) ?? 0);
        }
        if ($subjectId <= 0) {
            return response()->json(['message' => '請選擇要加入的第二科目'], 422);
        }
        if ($subjectId === (int) $studentClass->getAttribute('SubjectID')) {
            return response()->json(['message' => '第二科目不可與原課程相同'], 422);
        }
        if (!UserCampus::where('UserID', (int) $additional['teacher_id'])
            ->where('CampusID', $campusId)->where('Approved', 1)->exists()) {
            return response()->json(['message' => '第二科目老師尚未指派至學生所在分校'], 422);
        }

        try {
            $result = DB::transaction(function () use ($request, $studentClass, $data, $additional, $subjectId, $campusId) {
                $source = StudentClass::where('ID', (int) $studentClass->getAttribute('ID'))->lockForUpdate()->firstOrFail();
                if ((int) ($source->PackageID ?? 0) > 0) {
                    $package = CoursePackage::find((int) $source->getAttribute('PackageID'));
                    if ($package) return ['package' => $package, 'member' => $source, 'idempotent' => true];
                    throw new \RuntimeException('來源課程的共用方案不存在，請聯絡管理員檢查。');
                }
                if ((string) ($source->ScheduleMode ?? 'count') !== 'count') {
                    throw new \InvalidArgumentException('只有堂數制課程可以轉成堂數共用方案');
                }
                if ((int) ($source->Stop ?? 0) !== 0) {
                    throw new \InvalidArgumentException('課程已停用，不能轉換');
                }

                $total = max(0, (int) ($source->SessionCount ?? 0));
                $sourceId = (int) $source->getAttribute('ID');
                $diagnostic = SessionDeductionService::batchExpectedUsedSessionDiagnostics([$sourceId])[$sourceId] ?? [];
                $used = max(0, (int) ($diagnostic['expected_used'] ?? 0));
                $remaining = max(0, $total - $used);
                if ($total <= 0 || $remaining <= 0) {
                    throw new \InvalidArgumentException('此合約沒有可轉入共用池的剩餘堂數');
                }

                $package = CoursePackage::create([
                    'student_id' => (int) $source->getAttribute('StudentID'),
                    'campus_id' => $campusId,
                    'name' => trim($data['name']),
                    'billing_mode' => 'count',
                    'total_sessions' => $total,
                    'remaining_sessions' => $remaining,
                    'used_sessions' => $used,
                    'rate' => (float) ($source->Rate ?? 0),
                    'rate_unit' => (string) ($source->rate_unit ?: 'session'),
                    'class_type' => (string) ($source->ClassType ?: 'one_on_one'),
                    'paid' => (int) ($source->Paid ?? 0) === 1,
                    'paid_at' => $source->PayDate ?: null,
                    'stop' => false,
                    'enabled' => true,
                ]);

                $operator = $request->attributes->get('auth_user');
                $operatorId = is_object($operator) ? (int) ($operator->id ?? 0) : null;
                $requestId = (string) ($request->header('Idempotency-Key') ?: ('course-conversion-' . $sourceId . '-' . $package->id));
                $note = '單科轉多科共用；保留原合約及帳務；方案 #' . $package->id;
                $sessions = ClassSession::where('StudentClassID', $sourceId)
                    ->whereIn('Status', ClassSession::HELD_STATUSES)
                    ->orderBy('SessionDate')->orderBy('StartTime')->orderBy('id')->get(['id']);
                foreach ($sessions as $session) {
                    PackageDeductionService::deductForSession(
                        (int) $package->id, $sourceId, (int) $session->id,
                        'conversion_seed', $operatorId ?: null, $note, $requestId
                    );
                }
                for ($i = 0; $i < max(0, $used - $sessions->count()); $i++) {
                    PackageDeductionService::deductForSession(
                        (int) $package->id, $sourceId, null,
                        'conversion_seed_orphan', $operatorId ?: null,
                        $note . '；歷史無綁定堂次', $requestId . '-' . $i
                    );
                }

                $source->PackageID = (int) $package->id;
                $source->PackageTotalSessions = $total;
                $source->PackageName = $package->name;
                $source->save();
                $package->recomputeCounters();

                $member = StudentClass::create([
                    'StudentID' => (int) $source->getAttribute('StudentID'),
                    'GradeID' => (int) ($source->GradeID ?: 1),
                    'SubjectID' => $subjectId,
                    'TeacherID' => (int) $additional['teacher_id'],
                    'by1' => (int) ($source->by1 ?: 1),
                    'Period' => (int) ($source->Period ?: 4),
                    'StartDate' => $source->StartDate ?: Carbon::today()->toDateString(),
                    'EndDate' => $source->EndDate,
                    'TotalHours' => 0,
                    'SessionDuration' => (int) ($source->SessionDuration ?: 120),
                    'ScheduleMode' => 'count', 'scheduling_policy' => 'auto_recurrence',
                    'SessionCount' => $total, 'RemainingSessions' => $remaining, 'UsedSessions' => 0,
                    'ClassType' => (string) ($source->ClassType ?: 'one_on_one'),
                    'Rate' => (float) ($source->Rate ?? 0), 'rate_unit' => (string) ($source->rate_unit ?: 'session'),
                    'Charge' => 0, 'Pay' => 0, 'Paid' => 1, 'PayDate' => $source->PayDate ?: null, 'Stop' => 0,
                    'PackageID' => (int) $package->id, 'PackageTotalSessions' => $total, 'PackageName' => $package->name,
                ]);

                Log::info('CoursePackage convert-to-package', [
                    'source_student_class_id' => $sourceId,
                    'package_id' => (int) $package->id,
                    'additional_student_class_id' => (int) $member->getAttribute('ID'),
                    'used_sessions_seeded' => $used,
                    'by_user' => $operatorId,
                ]);
                return ['package' => $package->fresh(), 'member' => $member, 'idempotent' => false];
            }, DeadlockRetry::ATTEMPTS);
        } catch (\Throwable $e) {
            if ($e instanceof \InvalidArgumentException) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
            if ($e instanceof \RuntimeException) {
                return response()->json(['message' => $e->getMessage()], 409);
            }
            throw $e;
        }

        return response()->json([
            'message' => $result['idempotent'] ? '此課程已完成轉換，未重複建立' : '已轉成多科共用方案',
            'idempotent' => $result['idempotent'],
            'package' => [
                'id' => (int) $result['package']->id,
                'name' => $result['package']->name,
                'total_sessions' => (int) $result['package']->total_sessions,
                'used_sessions' => (int) $result['package']->used_sessions,
                'remaining_sessions' => (int) $result['package']->remaining_sessions,
            ],
            'next_step' => '原科目與第二科目共用剩餘堂數；請到新科目課程卡按「排課」加入時間。',
        ], $result['idempotent'] ? 200 : 201);
    }

    /**
     * POST /api/v1/course-packages/{id}/bind-courses
     * Bind existing StudentClass rows into a package (migration tool).
     */
    public function bindCourses(Request $request, int $id): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'student_class_ids'   => 'required|array|min:1|max:10',
            'student_class_ids.*' => 'integer',
            'dry_run'             => 'nullable|boolean',
        ]);

        $dryRun = (bool) ($data['dry_run'] ?? false);
        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => '找不到方案'], 404);
        }

        if ($role !== 'super_admin') {
            $campusIds = $request->attributes->get('auth_campus_ids', []);
            if (!empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
                return response()->json(['message' => 'Forbidden'], 403);
            }
        }

        $ids = array_map('intval', $data['student_class_ids']);
        $ids = array_values(array_unique(array_filter($ids, fn ($value) => $value > 0)));
        $courses = StudentClass::whereIn('ID', $ids)->get();
        $report = [];
        $blocked = [];

        $foundIds = $courses->pluck('ID')->map(fn ($value) => (int) $value)->all();
        $missingIds = array_values(array_diff($ids, $foundIds));
        foreach ($missingIds as $missingId) {
            $blocked[] = [
                'student_class_id' => $missingId,
                'reason' => 'course_not_found',
                'message' => '找不到課程',
            ];
        }

        foreach ($courses as $sc) {
            $currentPackage = $sc->PackageID;
            $reasons = $this->bindBlockReasons($sc, $pkg);

            $report[] = [
                'student_class_id'    => $sc->ID,
                'subject'             => $sc->displaySubjectName(),
                'current_package_id'  => $currentPackage,
                'will_bind'           => empty($reasons) && (int) $currentPackage === 0,
                'current_remaining'   => (int) ($sc->RemainingSessions ?? 0),
                'reasons'             => $reasons,
            ];

            if (!empty($reasons)) {
                $blocked[] = [
                    'student_class_id' => (int) $sc->ID,
                    'subject' => $sc->displaySubjectName(),
                    'reasons' => $reasons,
                ];
            }
        }

        if (!empty($blocked)) {
            return response()->json([
                'message' => '部分課程不可綁定到此方案',
                'dry_run' => $dryRun,
                'package' => [
                    'id' => $pkg->id,
                    'name' => $pkg->name,
                    'remaining' => $pkg->remaining_sessions,
                ],
                'report' => $report,
                'blocked' => $blocked,
            ], 422);
        }

        if ($dryRun) {
            return response()->json([
                'dry_run' => true,
                'package' => ['id' => $pkg->id, 'name' => $pkg->name, 'remaining' => $pkg->remaining_sessions],
                'report'  => $report,
                'blocked' => [],
            ]);
        }

        // #3908: the checks above ran without locks. Lock in the same order as PaymentReportController::directorRecord
        // (courses, then package) and re-run the same gate on the locked rows, so a payment report recorded in between
        // is seen here instead of being bound into the package.
        // Rows already bound to this package are a no-op and are not locked: package writers (confirm, deduction
        // recompute) lock the package and then its members, so holding a member before the package could deadlock.
        $toBind = $courses->filter(fn ($sc) => (int) ($sc->PackageID ?? 0) !== (int) $pkg->id)
            ->pluck('ID')->map(fn ($v) => (int) $v)->values()->all();
        $changed = $toBind === [] ? [] : DB::transaction(function () use ($toBind, $pkg) {
            $locked = StudentClass::query()->whereIn('ID', $toBind)->orderBy('ID')->lockForUpdate()->get();
            $lockedPkg = CoursePackage::query()->whereKey($pkg->id)->lockForUpdate()->first();
            $changed = [];
            foreach (array_diff($toBind, $locked->pluck('ID')->map(fn ($v) => (int) $v)->all()) as $goneId) {
                $changed[] = ['student_class_id' => (int) $goneId, 'reasons' => ['course_not_found']];
            }
            foreach ($locked as $sc) {
                $reasons = $lockedPkg ? $this->bindBlockReasons($sc, $lockedPkg) : ['package_not_found'];
                if ($reasons !== []) {
                    $changed[] = ['student_class_id' => (int) $sc->ID, 'subject' => $sc->displaySubjectName(), 'reasons' => $reasons];
                }
            }
            if ($changed !== []) {
                return $changed;
            }
            foreach ($locked as $sc) {
                $sc->PackageID = $lockedPkg->id;
                $sc->PackageTotalSessions = $lockedPkg->total_sessions;
                $sc->PackageName = $lockedPkg->name;
                $sc->save();
            }

            return [];
        }, DeadlockRetry::ATTEMPTS); // #3989: a member bound concurrently can invert the lock order; the deadlock victim re-runs
        if ($changed !== []) {
            return response()->json([
                'message' => '課程狀態剛剛有變動（例如已有繳費回報），沒有綁定任何課程，請重新檢查。',
                'code' => 'bind_state_changed',
                'dry_run' => false,
                'blocked' => $changed,
            ], 422);
        }

        Log::info('CoursePackage bind-courses', [
            'package_id'        => $id,
            'student_class_ids' => $ids,
            'by_user'           => $request->attributes->get('auth_user')?->id ?? 0,
        ]);

        return response()->json([
            'message' => '已綁定',
            'report'  => $report,
        ]);
    }

    /** The bind gate for one course: identity, mode and the shared conversion safety check (empty = may bind). */
    private function bindBlockReasons(StudentClass $sc, CoursePackage $pkg): array
    {
        $currentPackage = $sc->PackageID;
        $studentCampusId = (int) (Student::where('id', (int) $sc->StudentID)->value('CampusID') ?? 0);
        $reasons = [];

        if ((int) $sc->StudentID !== (int) $pkg->student_id) {
            $reasons[] = 'different_student';
        }
        if ($studentCampusId !== (int) $pkg->campus_id) {
            $reasons[] = 'different_campus';
        }
        if ((string) ($sc->ScheduleMode ?? 'count') !== 'count') {
            $reasons[] = 'not_count_mode';
        }
        if ((int) ($sc->Stop ?? 0) !== 0) {
            $reasons[] = 'course_inactive';
        }
        if (!empty($currentPackage) && (int) $currentPackage > 0 && (int) $currentPackage !== (int) $pkg->id) {
            $reasons[] = 'different_package';
        }

        // The legacy migration endpoint must share the conversion safety
        // gate.  It may only bind a genuinely unused, unbilled course;
        // existing history is never made safe by calling dry_run=false.
        // Do not inspect another student's/campus's history after the
        // identity gate has already failed.
        if (empty($reasons)) {
            $conversionInspection = $this->inspectPackageConversion($sc, false);
            foreach ($conversionInspection['blocking_reasons'] as $reason) {
                $reasons[] = $reason['code'];
            }
        }

        return array_values(array_unique($reasons));
    }

    /** Build the shared safety evidence used by both preview and legacy binding. */
    private function inspectPackageConversion(StudentClass $studentClass, bool $includePackageMembership = true): array
    {
        $classId = (int) $studentClass->getAttribute('ID');
        $attendanceCount = DB::table('StudentSingIn')->where('StudentClassID', $classId)->count();
        $learningRecordCount = DB::table('LearningRecord')->where('StudentClassID', $classId)->count();
        $deductionLedgerCount = DB::table('session_deduction_ledger')->where('student_class_id', $classId)->count();
        $classSessionCount = DB::table('ClassSession')->where('StudentClassID', $classId)
            ->where(function ($query) {
                $query->whereNull('Status')
                    ->orWhereRaw("LOWER(Status) NOT IN ('cancelled', 'voided')");
            })
            ->count();
        $classSessionTotal = DB::table('ClassSession')->where('StudentClassID', $classId)->count();
        $directInvoiceIds = DB::table('Invoice')->where('StudentClassID', $classId)->pluck('id');
        $itemInvoiceIds = DB::table('InvoiceItem')->where('StudentClassID', $classId)->pluck('InvoiceID');
        $invoiceIds = $directInvoiceIds->merge($itemInvoiceIds)->unique()->values();
        $invoiceCount = $invoiceIds->count();
        $invoicePaymentCount = $invoiceIds->isEmpty()
            ? 0
            : DB::table('Payment')->whereIn('InvoiceID', $invoiceIds)->count();
        $invoiceItemCount = DB::table('InvoiceItem')->where('StudentClassID', $classId)->count();
        $paymentReportCount = DB::table('payment_reports')->where('StudentClassID', $classId)->count();
        $packageLedgerCount = DB::table('package_session_ledger')->where('student_class_id', $classId)->count();
        $studentCampusId = (int) (DB::table('Student')->where('id', (int) $studentClass->getAttribute('StudentID'))->value('CampusID') ?? 0);

        $reasons = [];
        $addReason = static function (array &$target, string $code, string $message): void {
            $target[] = ['code' => $code, 'message' => $message];
        };

        if ($includePackageMembership && (int) ($studentClass->getAttribute('PackageID') ?? 0) > 0) {
            $addReason($reasons, 'already_in_package', '這門課已屬於其他共用方案。');
        }
        if ((string) ($studentClass->getAttribute('ScheduleMode') ?? 'count') !== 'count') {
            $addReason($reasons, 'not_count_mode', '只有單科堂數制可以進入此預檢。');
        }
        if ((int) ($studentClass->getAttribute('Stop') ?? 0) !== 0) {
            $addReason($reasons, 'course_inactive', '課程目前已停用，不能轉換。');
        }
        if ($studentClass->isUsageSettlementLocked()) {
            $addReason($reasons, 'usage_settled', '課程已結算鎖定，必須保留原合約。');
        }
        if ((int) ($studentClass->getAttribute('UsedSessions') ?? 0) > 0
            || $attendanceCount > 0
            || $deductionLedgerCount > 0
            || $packageLedgerCount > 0) {
            $addReason($reasons, 'usage_history_exists', '已有上課、點名或扣堂歷史，不能直接改寫合約歸屬。');
        }
        if ($classSessionCount > 0) {
            $addReason($reasons, 'class_sessions_exist', '已有排課堂次，請保留原課程並建立新的多科方案。');
        }
        if ($learningRecordCount > 0) {
            $addReason($reasons, 'learning_records_exist', '已有學習紀錄，必須保留原合約。');
        }
        if ($invoiceCount > 0) {
            $addReason($reasons, 'invoice_exists', '已有帳單資料，不能直接轉換。');
        }
        if ($paymentReportCount > 0) {
            $addReason($reasons, 'payment_report_exists', '已有繳費回報，必須先完成帳務處理。');
        }
        if ((int) ($studentClass->getAttribute('Paid') ?? 0) !== 0
            || !empty($studentClass->getAttribute('PayDate'))
            || (float) ($studentClass->getAttribute('Pay') ?? 0) > 0) {
            $addReason($reasons, 'payment_state_exists', '課程已有付款狀態，不能直接轉換。');
        }
        if ((int) ($studentClass->getAttribute('SessionCount') ?? 0) <= 0
            || (int) ($studentClass->getAttribute('RemainingSessions') ?? 0) <= 0) {
            $addReason($reasons, 'no_remaining_entitlement', '沒有可轉入方案池的剩餘堂數。');
        }

        return [
            'student_campus_id' => $studentCampusId,
            'blocking_reasons' => $reasons,
            'evidence' => [
                'attendance_records' => $attendanceCount,
                'class_session_history' => $classSessionCount,
                'class_sessions_total' => $classSessionTotal,
                'learning_records' => $learningRecordCount,
                'deduction_ledger_entries' => $deductionLedgerCount,
                'package_ledger_entries' => $packageLedgerCount,
                'invoices' => $invoiceCount,
                'invoice_items' => $invoiceItemCount,
                'invoice_payments' => $invoicePaymentCount,
                'payment_reports' => $paymentReportCount,
                'legacy_payment_state' => (int) ($studentClass->getAttribute('Paid') ?? 0) !== 0
                    || !empty($studentClass->getAttribute('PayDate'))
                    || (float) ($studentClass->getAttribute('Pay') ?? 0) > 0,
            ],
        ];
    }

    /**
     * GET /api/v1/student-classes/{studentClass}/package-conversion-preview
     *
     * Read-only safety gate for the proposed single-course → shared-package
     * workflow.  This endpoint deliberately does not bind, copy, or mutate any
     * contract/ledger row.  A clean result means the future conversion command
     * may be considered; it is not itself an authorization to perform it.
     */
    public function conversionPreview(Request $request, StudentClass $studentClass): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $studentCampusId = (int) (DB::table('Student')->where('id', (int) $studentClass->getAttribute('StudentID'))->value('CampusID') ?? 0);
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if (!empty($campusIds)
            && !in_array($studentCampusId, array_map('intval', (array) $campusIds), true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $inspection = $this->inspectPackageConversion($studentClass);
        $studentCampusId = $inspection['student_campus_id'];
        $classId = (int) $studentClass->getAttribute('ID');
        $reasons = $inspection['blocking_reasons'];
        $evidence = $inspection['evidence'];
        $canConvert = empty($reasons);
        return response()->json([
            'read_only' => true,
            'mode' => 'single_course_to_shared_package_preview',
            'can_convert' => $canConvert,
            'recommendation' => $canConvert ? 'conversion_ready_for_review' : 'create_new_package',
            'student_class' => [
                'id' => $classId,
                'student_id' => (int) $studentClass->getAttribute('StudentID'),
                'campus_id' => $studentCampusId,
                'schedule_mode' => (string) ($studentClass->getAttribute('ScheduleMode') ?? 'count'),
                'session_count' => (int) ($studentClass->getAttribute('SessionCount') ?? 0),
                'remaining_sessions' => (int) ($studentClass->getAttribute('RemainingSessions') ?? 0),
                'used_sessions' => (int) ($studentClass->getAttribute('UsedSessions') ?? 0),
            ],
            'evidence' => $evidence,
            'blocking_reasons' => $reasons,
            'next_step' => $canConvert
                ? '由受控轉換流程建立多科方案，並保留原始課程識別與稽核紀錄。'
                : '請保留原單科合約，另建立多科合併方案；不要使用 bind-courses 直接改綁。',
        ]);
    }

    /**
     * POST /api/v1/course-packages/{id}/close
     * #6627: preview (default) or close an exhausted count-mode shared package together with its members.
     */
    public function close(Request $request, int $id, CoursePackageCloseService $closer): JsonResponse
    {
        $role = $request->attributes->get('auth_role');
        if (!in_array($role, ['director', 'admin', 'super_admin'], true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $input = $request->validate([
            'dry_run' => ['sometimes', 'required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        // Only an explicit false writes.
        $dryRun = !in_array($input['dry_run'] ?? true, [false, 0, '0'], true);
        $campusIds = $role === 'super_admin'
            ? null
            : array_values(array_map('intval', (array) $request->attributes->get('auth_campus_ids', [])));
        $actorId = (int) ($request->attributes->get('auth_user')->id ?? 0);
        $reason = trim((string) ($input['reason'] ?? ''));

        $result = $closer->run($id, $campusIds, $actorId, $reason, $dryRun);

        return response()->json($result['body'], $result['status']);
    }

    /**
     * PUT /api/v1/course-packages/{id}
     * Update package metadata (name, paid status, stop).
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $pkg = CoursePackage::find($id);
        if (!$pkg) {
            return response()->json(['message' => '找不到方案'], 404);
        }

        $role = $request->attributes->get('auth_role');
        $campusIds = $role === 'super_admin' ? [] : $request->attributes->get('auth_campus_ids', []);
        if ($role !== 'super_admin' && !empty($campusIds) && !in_array((int) $pkg->campus_id, $campusIds, true)) {
            return response()->json(['message' => 'Forbidden'], 403);
        }

        $data = $request->validate([
            'name'           => 'nullable|string|max:128',
            'paid'           => 'nullable|boolean',
            'paid_at'        => 'nullable|date',
            'stop'           => 'nullable|boolean',
            'closed_reason'  => 'nullable|string|max:32',
            'settlement_day' => 'nullable|integer|min:1|max:31',
            'rate'           => 'nullable|numeric|min:0',
            'total_sessions' => 'nullable|integer|min:1|max:999',
        ]);

        // ── total_sessions guard：月結方案不支援修改總堂數 (RISK-005) ──
        $wantTotalChange = array_key_exists('total_sessions', $data)
            && $data['total_sessions'] !== null
            && (int) $data['total_sessions'] !== (int) $pkg->total_sessions;
        $planning = null;

        if ($wantTotalChange && (string) ($pkg->billing_mode ?? 'count') !== 'count') {
            return response()->json(['message' => '月結方案不支援修改總堂數'], 422);
        }

        if ($wantTotalChange) {
            $newTotal = (int) $data['total_sessions'];
            $usedSessions = (int) ($pkg->used_sessions ?? 0);
            if ($newTotal < $usedSessions) {
                return response()->json([
                    'message' => "新總堂數不可小於已使用堂數（{$usedSessions} 堂）",
                ], 422);
            }
        }

        if (array_key_exists('name', $data) && $data['name'] !== null) {
            $pkg->name = $data['name'];
        }
        if (array_key_exists('paid', $data) && $data['paid'] !== null) {
            $pkg->paid = $data['paid'];
        }
        if (array_key_exists('paid_at', $data) && $data['paid_at'] !== null) {
            $pkg->paid_at = $data['paid_at'];
        }
        if (array_key_exists('stop', $data) && $data['stop'] !== null) {
            $pkg->stop = $data['stop'];
            if ($data['stop'] === false && (!array_key_exists('closed_reason', $data) || $data['closed_reason'] === null)) {
                $pkg->closed_reason = null;
            }
        }
        if (array_key_exists('closed_reason', $data) && $data['closed_reason'] !== null) {
            $pkg->closed_reason = $data['closed_reason'];
        }

        $cascadeToMembers = [];
        if (array_key_exists('settlement_day', $data) && $data['settlement_day'] !== null) {
            $pkg->settlement_day = (int) $data['settlement_day'];
            $cascadeToMembers['settlement_day'] = (int) $data['settlement_day'];
        }
        if (array_key_exists('rate', $data) && $data['rate'] !== null) {
            $pkg->rate = (float) $data['rate'];
            $cascadeToMembers['Rate'] = (float) $data['rate'];
        }

        $pkg->save();

        if (!empty($cascadeToMembers)) {
            StudentClass::where('PackageID', $pkg->id)->update($cascadeToMembers);
        }

        // ── total_sessions 同步：僅當值有變動時執行 ──
        $cancelledSessions = [];
        $extendedCount = 0;
        if ($wantTotalChange) {
            $newTotal = (int) $data['total_sessions'];
            $oldTotal = (int) $pkg->total_sessions;

            DB::transaction(function () use ($pkg, $newTotal, $oldTotal, &$cancelledSessions, &$extendedCount) {
                // RISK-002 守護：bulk update 僅更新 SessionCount 與 PackageTotalSessions，
                // 絕不碰 Charge / Rate / RemainingSessions（這些由 preserved_delta 與 ledger 保護）
                StudentClass::where('PackageID', $pkg->id)
                    ->update([
                        'SessionCount'         => $newTotal,
                        'PackageTotalSessions' => $newTotal,
                    ]);

                $members = StudentClass::where('PackageID', $pkg->id)->get();
                $countMembers = [];
                $beforeActive = [];

                foreach ($members as $member) {
                    if ((string) ($member->ScheduleMode ?? 'count') !== 'count') {
                        continue;
                    }

                    // 先快照「被取消的 scheduled 排課 id list」：在呼叫 cancelExcessScheduledSessions
                    // 之前找出所有 non-terminal sessions 超過 newTotal 的 scheduled 列。
                    $beforeAll = ClassSession::where('StudentClassID', $member->ID)
                        ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                        ->orderBy('SessionDate')
                        ->orderBy('StartTime')
                        ->orderBy('id')
                        ->get();
                    $candidateCancelIds = [];
                    if ($beforeAll->count() > $newTotal) {
                        foreach ($beforeAll->slice($newTotal) as $excess) {
                            if ($excess->Status === 'scheduled') {
                                $candidateCancelIds[] = (int) $excess->id;
                            }
                        }
                    }

                    $beforeActive[(int) $member->ID] = $beforeAll->count();
                    if (empty($member->Stop)) {
                        $countMembers[] = $member;
                    }

                    app(\App\Services\Scheduling\ContractSessionSchedule::class)->cancelExcessScheduledSessions((int) $member->ID, $newTotal);

                    foreach ($candidateCancelIds as $sid) {
                        $cancelledSessions[] = [
                            'student_class_id' => (int) $member->ID,
                            'session_id'       => $sid,
                        ];
                    }
                }

                // remaining_sessions 冪等公式（NFR-003）：任何時候重算結果都一致
                $pkg->total_sessions     = $newTotal;
                $pkg->remaining_sessions = max(0, $newTotal - (int) $pkg->used_sessions);
                $pkg->save();

                // Pool-wide, after the new total is saved, so the added lessons alternate subjects by date.
                app(\App\Services\Scheduling\ContractSessionSchedule::class)->fillSharedPool($pkg, $countMembers, $newTotal);
                // A cut trims the pool, not each subject: cancel the latest planned lessons past what is left (#4734).
                // Only a cut: a raise never cancels (old over-planned pools are cleaned by a POP operation, #4734).
                foreach ($newTotal < $oldTotal ? app(SharedPackagePlanningService::class)->sharedPoolExcess($pkg, true)['rows'] : [] as $excess) {
                    $excess->Status = 'cancelled';
                    $excess->save();
                    $cancelledSessions[] = ['student_class_id' => (int) $excess->StudentClassID, 'session_id' => (int) $excess->id];
                }
                foreach ($countMembers as $member) {
                    $afterActive = ClassSession::where('StudentClassID', $member->ID)
                        ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                        ->count();
                    $extendedCount += max(0, $afterActive - $beforeActive[(int) $member->ID]);
                }
            });

            // in-app #208: the bulk update above only cascades SessionCount /
            // PackageTotalSessions to members (RISK-002 guard — never blind-write
            // RemainingSessions there). Without this, each member's RemainingSessions
            // silently keeps its pre-edit value until someone separately calls
            // /recompute. Reuse the existing ledger-based reconciliation instead of
            // writing new remaining-session logic.
            PackageDeductionService::fullRecompute($pkg->id);
            $pkg->refresh();
            $planning = app(SharedPackagePlanningService::class)->summarize($pkg);

            Log::info('CoursePackage totalSessions changed', [
                'package_id'       => $pkg->id,
                'campus_id'        => $pkg->campus_id,
                'before'           => $oldTotal,
                'after'            => $newTotal,
                'member_count'     => StudentClass::where('PackageID', $pkg->id)->count(),
                'extended_count'   => $extendedCount,
                'cancelled_count'  => count($cancelledSessions),
                'by_user'          => $request->attributes->get('auth_user')?->id ?? 0,
            ]);
        }

        return response()->json([
            'message'            => '已更新',
            'package'            => $pkg,
            'cancelled_sessions' => $cancelledSessions,
            'extended_count'     => $extendedCount,
            'planning'           => $planning ?? app(SharedPackagePlanningService::class)->summarize($pkg),
        ]);
    }
}
