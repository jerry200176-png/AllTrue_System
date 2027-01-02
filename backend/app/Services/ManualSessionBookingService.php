<?php

namespace App\Services;

use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\UserCampus;
use App\Services\Scheduling\StudentScheduleLock;
use App\Services\Scheduling\CancelledLessonCapacity;
use App\Services\Scheduling\ReleasedClassSession;
use App\Support\SessionStatus;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Authoritative writer for the flexible/逐堂手動排課 flow.
 *
 * Standalone count courses still use RemainingSessions for booking capacity.
 * Shared-package count courses report future planning separately, while
 * date-mode monthly courses use their explicit StartDate/EndDate and are
 * billed from actual attendance; attendance remains the only deduction path.
 */
class ManualSessionBookingService
{
    public const POLICY = 'manual_occurrence';

    public function __construct(private ScheduleGuardService $scheduleGuardService) {}

    /**
     * @return array<string, mixed>
     */
    public function check(StudentClass $course, string $sessionDate, string $startTime, ?int $branchId = null, bool $lock = false): array
    {
        $date = Carbon::parse($sessionDate)->toDateString();
        $start = Carbon::createFromFormat('H:i', substr($startTime, 0, 5));
        $startHm = $start->format('H:i');
        $duration = self::durationForDate($course, $date);
        $end = $start->copy()->addMinutes($duration);
        $packageId = (int) $course->getAttribute('PackageID');
        $studentId = (int) $course->getAttribute('StudentID');
        $isMonthly = (string) ($course->getAttribute('ScheduleMode') ?? 'count') === 'date';

        $package = null;
        if ($packageId > 0) {
            $package = CoursePackage::query()
                ->where('id', $packageId)
                ->where('student_id', $studentId)
                ->first();
        }
        $isSharedPackage = $package !== null && app(SharedPackagePlanningService::class)->isSharedPackage($package);

        $base = [
            'can_add' => false,
            'conflict_type' => 'none',
            'error_code' => null,
            'message' => '可建立下一堂',
            'session_date' => $date,
            'start_time' => $startHm,
            'end_time' => $end->format('H:i'),
            'duration_minutes' => $duration,
            'reserved_sessions' => 0,
            'billing_mode' => $isMonthly ? 'monthly' : 'count',
            'monthly' => $isMonthly,
            'remaining_sessions' => $package
                ? max(0, (int) $package->computeRemainingFromLedger())
                : max(0, (int) ($course->RemainingSessions ?? 0)),
            'available_sessions' => 0,
            'purchased_entitlement' => $package ? (int) $package->total_sessions : max(0, (int) ($course->SessionCount ?? 0)),
            'actual_consumed' => $package
                ? max(0, (int) $package->total_sessions - (int) $package->computeRemainingFromLedger())
                : max(0, (int) ($course->UsedSessions ?? 0)),
            'future_planned_sessions' => 0,
            'projected_future_planned_sessions' => 0,
            'overage_sessions' => 0,
            'renewal_warning' => false,
            'renewal_message' => null,
            'existing_session_id' => null,
            'suggested_actions' => [],
        ];

        if ($packageId > 0 && !$package) {
            return $this->blocked($base, 'package_not_found', '找不到共用方案，請重新整理後再試');
        }
        if ($package) {
            $base = array_merge($base, app(SharedPackagePlanningService::class)->summarize($package));
        }

        // Validate the course contract before idempotency. A stale matching row
        // must not let an auto-recurrence, stopped, or package course use this API.
        if (!$isMonthly && (string) ($course->ScheduleMode ?? 'count') !== 'count') {
            return $this->blocked($base, 'not_count_course', '逐堂排課目前只適用堂數制或已設定區間的月結課程');
        }
        if (!in_array((string) ($course->scheduling_policy ?? 'auto_recurrence'), [self::POLICY, 'auto_recurrence'], true)) {
            return $this->blocked($base, 'manual_policy_required', 'Course is not configured for manual occurrence scheduling');
        }
        // #1839: a stopped count-mode course that still owes sessions must remain
        // bookable so directors can place the leave-cascade tail. Fully consumed
        // stopped courses stay blocked.
        if ((int) ($course->Stop ?? 0) === 1) {
            if ((int) $base['remaining_sessions'] <= 0) {
                return $this->blocked($base, 'course_stopped', 'Course is stopped');
            }
        }
        if (!$isMonthly && (int) ($course->SessionCount ?? 0) <= 0) {
            return $this->blocked($base, 'session_count_missing', 'Course has no purchased session count');
        }
        if ($isMonthly && (!$course->getAttribute('StartDate') || !$course->getAttribute('EndDate'))) {
            return $this->blocked($base, 'monthly_date_range_required', '月結課程請先設定開始日與結束日，再新增堂次');
        }

        // A stale occurrence outside a paid monthly contract cannot authorize
        // another period by hitting the idempotency shortcut below.
        if ($isMonthly) {
            $startDate = Carbon::parse($course->getAttribute('StartDate'))->toDateString();
            $endDate = Carbon::parse($course->getAttribute('EndDate'))->toDateString();
            if ($date < $startDate) return $this->blocked($base, 'before_course_start', '堂次日期不可早於課程開始日');
            if ($date > $endDate) {
                $result = $this->blocked($base, 'after_course_end', '此堂屬於下一期，請選用或建立下一期合約');
                if (!$packageId) {
                    $result['next_period'] = [
                        'source_end' => $endDate,
                        'start_date' => Carbon::parse($endDate)->addDay()->toDateString(),
                        'candidates' => StudentClass::query()->where('StudentID', $studentId)
                            ->where('SubjectID', $course->getAttribute('SubjectID'))->where('TeacherID', $course->getAttribute('TeacherID'))
                            ->where('ScheduleMode', 'date')->where('ID', '!=', $course->getAttribute('ID'))
                            ->where('Stop', 0)->where(function ($query) { $query->whereNull('PackageID')->orWhere('PackageID', 0); })
                            ->whereDate('StartDate', '<=', $date)->whereDate('EndDate', '>=', $date)->orderBy('ID')->limit(20)
                            ->get(['ID', 'StartDate', 'EndDate'])->map(fn ($row) => ['id' => (int) $row->ID,
                                'start_date' => substr((string) $row->StartDate, 0, 10), 'end_date' => substr((string) $row->EndDate, 0, 10)])->all(),
                    ];
                }
                return $result;
            }
        }

        $existing = ClassSession::query()
            ->where('StudentClassID', (int) $course->ID)
            ->whereDate('SessionDate', $date)
            ->whereRaw('SUBSTRING(StartTime, 1, 5) = ?', [$startHm])
            ->whereNotIn('Status', ['cancelled', 'voided'])
            ->orderBy('id')
            ->first();
        if ($existing) {
            return array_merge($base, [
                'can_add' => true,
                'message' => '已存在相同堂次，重送不會建立重複資料',
                'existing_session_id' => (int) $existing->id,
                'session' => $existing,
            ]);
        }

        if (!$isMonthly && (string) ($course->ScheduleMode ?? 'count') !== 'count') {
            return $this->blocked($base, 'not_count_course', '逐堂手動排課目前只適用堂數制課程');
        }
        if (!in_array((string) ($course->scheduling_policy ?? 'auto_recurrence'), [self::POLICY, 'auto_recurrence'], true)) {
            return $this->blocked($base, 'manual_policy_required', '請先將課程切換為逐堂手動排課');
        }
        if ((int) ($course->Stop ?? 0) === 1) {
            if ((int) $base['remaining_sessions'] <= 0) {
                return $this->blocked($base, 'course_stopped', '課程已停用，不能新增堂次');
            }
        }
        if (!$isMonthly && (int) ($course->SessionCount ?? 0) <= 0) {
            return $this->blocked($base, 'session_count_missing', '課程尚未設定購買堂數');
        }

        $now = Carbon::now();
        if ($date < $now->toDateString() || ($date === $now->toDateString() && $end->lte($now))) {
            return $this->blocked($base, 'past_session', '只能新增尚未結束的日期與時間');
        }

        $startDate = $course->StartDate ? Carbon::parse($course->StartDate)->toDateString() : null;
        $endDate = $course->EndDate ? Carbon::parse($course->EndDate)->toDateString() : null;
        if ($startDate && $date < $startDate) {
            return $this->blocked($base, 'before_course_start', '堂次日期不可早於課程開始日');
        }
        if ($endDate && $date > $endDate) {
            if ($isMonthly) {
                return $this->blocked($base, 'after_course_end', '堂次日期不可超過課程到期日');
            }
            if ((int) $base['remaining_sessions'] <= 0) {
                return $this->blocked($base, 'after_course_end', '堂次日期不可超過課程到期日');
            }
        }

        $reserved = $isMonthly || $isSharedPackage ? 0 : $this->reservedSessionCount($course, $now->toDateString());
        $remaining = (int) $base['remaining_sessions'];
        $available = $isMonthly ? null : max(0, $remaining - $reserved);
        $base['reserved_sessions'] = $reserved;
        $base['available_sessions'] = $available;
        if (!$isMonthly && !$isSharedPackage && $available <= 0) {
            return $this->blocked($base, 'reservation_limit', '剩餘堂數已被既有未來排課占用，請先完成、取消或調整既有堂次');
        }

        if ($isSharedPackage && !$isMonthly) {
            $planning = app(SharedPackagePlanningService::class);
            $base = array_merge($base, $planning->summarize($package, 1));
            $balance = $planning->manualBalance($package, $base);
            $base['available_sessions'] = max(0, $balance);
            if ($planning->overPlanIfAdded($package, $sessionDate, $startTime, $base['available_sessions'])) {
                // in-app #693: a full pool swaps out its farthest system-planned weekly lesson instead of refusing. One slot
                // for one lesson, so a pool already planned past what it has left (negative balance) is still refused.
                $givesUp = (int) $base['remaining_sessions'] > 0 && $balance === 0 ? $planning->slotToGiveUp($package, $date, $lock) : null;
                if ($givesUp === null) {
                    return $this->blocked($base, 'package_limit', $base['renewal_warning'] ? '共用方案剩餘堂數已排滿，請先續課再排課'
                        : '共用方案已排滿，請先核對已排和未點名的課堂。');
                }
                $far = $givesUp->first();
                // A group slot is one row per subject: name every one of them, they all go.
                $subjects = StudentClass::query()->whereIn('ID', $givesUp->pluck('StudentClassID'))->orderBy('ID')->get()
                    ->map(static fn (StudentClass $c): string => (string) $c->displaySubjectName())->filter()->unique()->implode('、');
                $slots = $givesUp->sortBy('id')->values()->map(static fn (ClassSession $s): array => [
                    'id' => (int) $s->id,
                    'session_date' => substr((string) $s->SessionDate, 0, 10),
                    'start_time' => substr((string) $s->StartTime, 0, 5),
                ])->all();
                $base['gives_up_slots'] = $slots;
                $base['gives_up_session_ids'] = array_column($slots, 'id');
                $base['gives_up'] = trim($subjects . ' ' . substr((string) $far->SessionDate, 0, 10)
                    . ' ' . substr((string) $far->StartTime, 0, 5));
                $base['projected_future_planned_sessions'] = $base['future_planned_sessions'];
            }
            $base['overage_sessions'] = 0;
            $base['renewal_warning'] = false;
            $base['renewal_message'] = null;
        }

        $studentConflict = $this->scheduleGuardService->studentOverlapConflict($course, $date, $startHm, $end->format('H:i'));
        if ($studentConflict !== null) {
            // Same shape as the teacher/room conflict below so the dialog can name the lesson that holds the slot.
            return array_merge($this->blocked($base, 'student_conflict', '學生在同一時間已有另一堂課，請改選其他時段'), [
                'conflicts' => [$studentConflict],
                'conflict_detail' => $studentConflict,
            ]);
        }

        if ($branchId !== null && $branchId > 0) {
            $studentBranch = (int) Student::where('id', (int) $course->StudentID)->value('CampusID');
            if ($studentBranch > 0 && $branchId !== $studentBranch) {
                return $this->blocked($base, 'cross_branch', '課程分校與預約分校不同，無法建立手動堂次');
            }
        }
        $branch = $course->teachingCampusId();
        if ((int) $course->TeacherID <= 0 || $branch <= 0) {
            return $this->blocked($base, 'course_configuration_missing', '課程缺少老師或分校設定，暫時不能排課');
        }
        if (!UserCampus::where('UserID', (int) $course->TeacherID)
            ->where('CampusID', $branch)->exists()) {
            return $this->blocked($base, 'cross_branch', '老師未被指派至課程分校，無法建立手動堂次');
        }

        $scheduleConflicts = $this->scheduleGuardService->validateCourseOccurrence($course, $branch, $date, $startHm, $end->format('H:i'));
        if (!empty($scheduleConflicts)) {
            $first = $scheduleConflicts[0];
            return array_merge($this->blocked($base, 'schedule_conflict', '老師或教室在這個時段已有安排，請改選其他時段'), [
                'conflicts' => $scheduleConflicts,
                'conflict_detail' => $first,
            ]);
        }

        $base['can_add'] = true;
        $base['message'] = '可建立下一堂';
        return $base;
    }

    /**
     * @return array<string, mixed>
     */
    public function create(
        StudentClass $course,
        string $sessionDate,
        string $startTime,
        ?int $branchId = null,
        ?int $operatorId = null,
        ?string $idempotencyKey = null,
        ?array $expectedGivesUp = null
    ): array
    {
        $expected = $expectedGivesUp === null ? null : $this->normalizeGivesUpSlots($expectedGivesUp);

        return DB::transaction(function () use ($course, $sessionDate, $startTime, $branchId, $operatorId, $idempotencyKey, $expected) {
            StudentScheduleLock::acquire((int) $course->StudentID);
            $lockedCourse = StudentClass::query()->whereKey($course->ID)->where('StudentID', $course->StudentID)->lockForUpdate()->firstOrFail();
            $packageId = (int) $lockedCourse->getAttribute('PackageID');
            if ($packageId > 0) {
                // Serialize package bookings so two operators cannot consume the
                // last pooled reservation at the same time (#228/#229).
                CoursePackage::query()
                    ->where('id', $packageId)
                    ->where('student_id', (int) $lockedCourse->getAttribute('StudentID'))
                    ->lockForUpdate()
                    ->first();
            }
            // $lock: the lesson a full pool gives up is chosen and locked here, inside the write, not taken from an earlier check.
            $check = $this->check($lockedCourse, $sessionDate, $startTime, $branchId, true);

            if (!$check['can_add']) {
                return $check;
            }

            if (!empty($check['existing_session_id'])) {
                $existing = ClassSession::find((int) $check['existing_session_id']);
                return array_merge($check, [
                    'created' => false,
                    'session' => $existing,
                ]);
            }

            $actualSlots = $check['gives_up_slots'] ?? [];
            // Both ways: a swap nobody was shown, and a shown swap that is no longer needed.
            if (($expected ?? []) !== $actualSlots) {
                return $this->blocked($check, 'gives_up_changed', '共用方案排課已變動，請重新檢查換課對象後再預約');
            }

            $session = app(ClassSessionMaterializationService::class)->upsertSlot([
                'StudentClassID' => (int) $lockedCourse->ID,
                'SubjectID' => $lockedCourse->SubjectID ?: null,
                'SessionDate' => $check['session_date'],
                'StartTime' => $check['start_time'] . ':00',
                'EndTime' => $check['end_time'] . ':00',
                'Status' => 'scheduled',
                'Note' => '逐堂手動排課',
                'IsContractException' => 0,
                '_revive_cancelled' => true,
                '_extra_occurrence' => true,
                '_student_class' => $lockedCourse,
            ])['session'];
            ReleasedClassSession::take($lockedCourse, $session); // #6686

            // The lesson given up never happened: deleted, not cancelled (a cancelled weekly date is planned again), as a
            // rebalance does. ClassSessionObserver::deleted audits each row.
            ClassSession::query()->whereIn('id', $check['gives_up_session_ids'] ?? [])->get()->each->delete();

            if (Schema::hasTable('schedule_audit_logs')) {
                ScheduleAuditLog::create([
                    'session_id' => (int) $session->id,
                    'action_type' => 'create',
                    'description' => 'manual_occurrence booking',
                    'operator_id' => $operatorId ?: null,
                    'branch_id' => $branchId ?: (int) (Student::where('id', (int) $lockedCourse->StudentID)->value('CampusID') ?? 0),
                    'new_data' => [
                        'source' => 'manual_occurrence',
                        'scheduling_policy' => self::POLICY,
                        'occurrence_key' => sprintf('%d|%s|%s', $lockedCourse->ID, $check['session_date'], $check['start_time']),
                        'idempotency_key' => $idempotencyKey,
                        'reserved_sessions' => $check['reserved_sessions'],
                        'remaining_sessions' => $check['remaining_sessions'],
                    ],
                ]);
            }

            return array_merge($check, [
                'created' => true,
                'session' => $session,
            ]);
        }, 3);
    }

    /**
     * @param  array<int, array<string, mixed>>  $slots
     * @return list<array{id: int, session_date: string, start_time: string}>
     */
    private function normalizeGivesUpSlots(array $slots): array
    {
        $normalized = array_map(static fn (array $slot): array => [
            'id' => (int) ($slot['id'] ?? 0),
            'session_date' => substr((string) ($slot['session_date'] ?? ''), 0, 10),
            'start_time' => substr((string) ($slot['start_time'] ?? ''), 0, 5),
        ], $slots);
        usort($normalized, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

        return $normalized;
    }

    /**
     * Live lessons from today this course books against (package-wide for a package member). Also the
     * duplicate prompt's future_session_count (in-app #382): the same number check() uses, so 新增下一堂 is only
     * offered when booking can succeed.
     */
    public function reservedSessionCount(StudentClass $course, string $today): int
    {
        $query = ClassSession::query()
            ->whereDate('SessionDate', '>=', $today)
            ->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses());

        $packageId = (int) $course->getAttribute('PackageID');
        if ($packageId > 0) {
            $memberIds = StudentClass::query()
                ->where('PackageID', $packageId)
                ->where('StudentID', (int) $course->getAttribute('StudentID'))
                ->pluck('ID');
            $query->whereIn('StudentClassID', $memberIds);
        } else {
            $query->where('StudentClassID', (int) $course->ID);
        }

        return (int) $query->count();
    }

    /**
     * How many more lessons each contract can book now without buying, by the limits of check(); null = no limit (monthly).
     * A shared package counts only its free balance: giving up its farthest lesson (in-app #693) adds none. One read for all.
     *
     * @param  Collection<array-key,StudentClass>  $courses
     * @return array<int,?int> by contract id
     */
    public function openLessons(Collection $courses): array
    {
        $planning = app(SharedPackagePlanningService::class);
        $packages = CoursePackage::query()->whereIn('id', $courses->pluck('PackageID')->filter()->unique())->get()->keyBy('id');
        $usage = $planning->summarizeMany($packages);
        $balances = $planning->manualBalances($packages, $usage);
        $single = app(LessonBalance::class)->forContracts($courses->filter(fn (StudentClass $c) => (int) $c->PackageID <= 0)->pluck('ID')->all());
        $members = StudentClass::query()->whereIn('PackageID', $packages->keys())->get(['ID', 'PackageID', 'StudentID', 'Stop'])->groupBy('PackageID');
        $reserved = ClassSession::query()->whereIn('StudentClassID', $courses->pluck('ID')->merge($members->flatten()->pluck('ID'))->unique())
            ->whereDate('SessionDate', '>=', Carbon::now()->toDateString())->whereNotIn('Status', SessionStatus::futureReservationExclusionStatuses())
            ->groupBy('StudentClassID')->selectRaw('StudentClassID, COUNT(*) as held')->pluck('held', 'StudentClassID');

        return $courses->mapWithKeys(function (StudentClass $course) use ($packages, $usage, $balances, $single, $members, $reserved): array {
            $id = (int) $course->ID;
            $packageId = (int) $course->getAttribute('PackageID');
            $package = $packages->get($packageId);
            $mode = (string) ($course->getAttribute('ScheduleMode') ?? 'count');
            if ($packageId > 0 && (int) $package?->student_id !== (int) $course->StudentID) {
                return [$id => 0];
            }
            if ($mode === 'date') {
                return [$id => null];
            }
            if ($mode !== 'count' || (int) $course->SessionCount <= 0) {
                return [$id => 0];
            }
            if ($package === null) {
                return [$id => max(0, (int) ($single[$id]['remaining'] ?? 0) - (int) ($reserved[$id] ?? 0))];
            }
            if ($members[$packageId]->filter(fn (StudentClass $m) => !$m->Stop)->count() > 1) {
                return [$id => $package->billing_mode === CoursePackage::BILLING_MODE_SESSION ? max(0, $balances[$packageId]) : null];
            }
            $own = $members[$packageId]->where('StudentID', $course->StudentID)->pluck('ID');

            return [$id => max(0, $usage[$packageId]['remaining_sessions'] - (int) $reserved->only($own->all())->sum())];
        })->all();
    }

    /** Minutes of a lesson booked on this day. */
    public static function durationForDate(StudentClass $course, string $date): int
    {
        $isoDow = (int) Carbon::parse($date)->dayOfWeekIso;
        $duration = (int) $course->resolveSessionDurationForWeekday($isoDow);

        return max(30, min(480, $duration ?: 120));
    }

    /** @param array<string, mixed> $base */
    private function blocked(array $base, string $code, string $message): array
    {
        return array_merge($base, [
            'can_add' => false,
            'conflict_type' => $code,
            'error_code' => strtoupper($code),
            'message' => $message,
            'suggested_actions' => ['改選其他日期或時間'],
        ]);
    }
}
