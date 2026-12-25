<?php

namespace App\Services;

use App\Models\DunningEvent;
use App\Models\StudentClass;
use App\Services\Billing\PaidStatusShadow;
use Illuminate\Support\Facades\Schema;

class DunningService
{
    /**
     * Rules aligned with DIRECTOR_PAYMENT_ALERT_RULES.md.
     * DO NOT change conditions without user approval.
     */
    public const RULES = [
        'unpaid_reminder' => [
            'description' => '未繳費提醒（堂數制 Paid!=1）',
            'min_days_overdue' => 0,
            'cooldown_days' => 7,
        ],
        'low_sessions' => [
            'description' => '剩餘堂數不足提醒（≤2堂）',
            'min_days_overdue' => 0,
            'cooldown_days' => 14,
        ],
        'monthly_overdue' => [
            'description' => '月結逾期提醒（過繳費日未繳）',
            'min_days_overdue' => 1,
            'cooldown_days' => 7,
        ],
        'monthly_due_soon' => [
            'description' => '月結繳費日即將到來（0~4天）',
            'min_days_overdue' => 0,
            'cooldown_days' => 30,
        ],
    ];

    private const WEEKLY_CAP_PER_STUDENT = 3;

    /** @var array<int, int> Events planned during a non-persisting evaluation. */
    private array $plannedWeeklyCounts = [];

    /** @var array<string, bool> Rule keys planned during a non-persisting evaluation. */
    private array $plannedEventKeys = [];

    public function evaluateAll(?int $campusId = null, bool $persist = true): array
    {
        $this->plannedWeeklyCounts = [];
        $this->plannedEventKeys = [];

        if (!Schema::hasTable('dunning_events')) {
            return [];
        }

        $results = [];
        $results = array_merge($results, $this->evaluateCountMode($campusId, $persist));
        $results = array_merge($results, $this->evaluateDateMode($campusId, $persist));

        return $results;
    }

    private function evaluateCountMode(?int $campusId, bool $persist): array
    {
        $query = StudentClass::with(['student', 'coursePackage'])
            ->where('Stop', 0)
            ->where('ScheduleMode', 'count')
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);
            });

        if ($campusId) {
            $query->whereHas('student', fn ($q) => $q->where('CampusID', $campusId));
        }

        $events = [];
        /** @var \Illuminate\Database\Eloquent\Collection<int, StudentClass> $seen */
        $seen = $query->get();
        $settled = app(BillingPayableResolver::class)->settledCourseIds($seen, 'dunning_count');
        $balances = app(LessonBalance::class)->forCourses($seen->modelKeys());
        $isLow = static fn (StudentClass $c): bool => ($left = $balances[(int) $c->ID]['remaining'] ?? null) !== null && $left <= 2; // null = not known, never "none left"
        $renewed = $this->renewedCourseIds($seen->filter($isLow), $balances);
        $plansHandled = [];
        foreach ($seen as $course) {
            if (!isset($settled[(int) $course->ID]) && !$course->isEffectivelyPaid()) {
                $event = $this->tryCreateEvent(
                    (int) $course->StudentID,
                    (int) $course->ID,
                    (int) ($course->student->CampusID ?? 0),
                    'unpaid_reminder',
                    $persist
                );
                if ($event) {
                    $events[] = $event;
                }
            }

            $planId = $balances[(int) $course->ID]['package_id'] ?? null;
            // A closed plan is not chased for a renewal, as in the director's list, even when its members were left open.
            if ($isLow($course) && ($planId === null || (!isset($plansHandled[$planId]) && (int) $course->PackageID === $planId && !$course->coursePackage?->stop))) {
                if (!isset($renewed[(int) $course->ID])) {
                    if ($planId !== null) {
                        $plansHandled[$planId] = true; // one plan, one reminder: the first member without a renewal carries it
                    }
                    $event = $this->tryCreateEvent(
                        (int) $course->StudentID,
                        (int) $course->ID,
                        (int) ($course->student->CampusID ?? 0),
                        'low_sessions',
                        $persist,
                        $planId === null ? [] : StudentClass::where('PackageID', $planId)->where('StudentID', $course->StudentID)->pluck('ID')->all()
                    );
                    if ($event) {
                        $events[] = $event;
                    }
                }
            }
        }

        if (!config('billing.paid_status_outbound_notifications', true)) {
            app(PaidStatusShadow::class)->compare($seen, 'dunning_count');
        }

        return $events;
    }

    private function evaluateDateMode(?int $campusId, bool $persist): array
    {
        $query = StudentClass::with(['student', 'coursePackage'])
            ->where('Stop', 0)
            ->where('ScheduleMode', 'date')
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(COALESCE(ClassType, ''))) <> ?", ['tutoring']);
            })
            ->whereNotNull('settlement_day')
            ->where('settlement_day', '>', 0);

        if ($campusId) {
            $query->whereHas('student', fn ($q) => $q->where('CampusID', $campusId));
        }

        $today = now()->startOfDay();
        $events = [];
        /** @var \Illuminate\Database\Eloquent\Collection<int, StudentClass> $seen */
        $seen = $query->get();
        $settled = app(BillingPayableResolver::class)->settledCourseIds($seen, 'dunning_date');

        foreach ($seen as $course) {
            $settlementDay = (int) $course->settlement_day;
            $maxDay = $today->copy()->endOfMonth()->day;
            $effectiveDay = min($settlementDay, $maxDay);
            $dueDate = $today->copy()->setDay($effectiveDay)->startOfDay();

            if ($dueDate->isAfter($today)) {
                $dueDate = $today->copy()->subMonth()->setDay(min($settlementDay, $today->copy()->subMonth()->endOfMonth()->day))->startOfDay();
            }

            $isPaid = isset($settled[(int) $course->ID]) || $course->isEffectivelyPaid();
            $daysFromDue = $today->diffInDays($dueDate, false);

            // Paid date-mode courses may still show monthly_due_soon in director alerts,
            // but dunning events are customer-facing reminders and must not fire once paid.
            if ($isPaid) {
                continue;
            }

            if ($daysFromDue > 0) {
                $event = $this->tryCreateEvent(
                    (int) $course->StudentID,
                    (int) $course->ID,
                    (int) ($course->student->CampusID ?? 0),
                    'monthly_overdue',
                    $persist
                );
                if ($event) {
                    $events[] = $event;
                }
            } elseif (abs($daysFromDue) < 5) {
                $event = $this->tryCreateEvent(
                    (int) $course->StudentID,
                    (int) $course->ID,
                    (int) ($course->student->CampusID ?? 0),
                    'monthly_due_soon',
                    $persist
                );
                if ($event) {
                    $events[] = $event;
                }
            }
        }

        if (!config('billing.paid_status_outbound_notifications', true)) {
            app(PaidStatusShadow::class)->compare($seen, 'dunning_date');
        }

        return $events;
    }

    /** @param array<int> $planMemberIds a shared plan's members: a recent event on any of them is this plan's event */
    private function tryCreateEvent(
        int $studentId,
        int $studentClassId,
        int $campusId,
        string $ruleKey,
        bool $persist,
        array $planMemberIds = []
    ): ?array
    {
        $rule = self::RULES[$ruleKey] ?? null;
        if (!$rule) {
            return null;
        }

        $cooldown = $rule['cooldown_days'];
        $recentEvent = DunningEvent::query()
            ->whereIn('student_class_id', $planMemberIds ?: [$studentClassId])
            ->when($planMemberIds !== [], fn ($q) => $q->where('student_id', $studentId)) // a member may have been another student's when it was reminded
            ->where('rule_key', $ruleKey)
            ->where('sent_at', '>=', now()->subDays($cooldown))
            ->exists();

        if ($recentEvent) {
            return null;
        }

        $eventKey = $studentClassId . ':' . $ruleKey;
        if (isset($this->plannedEventKeys[$eventKey])) {
            return null;
        }

        $weeklyCount = DunningEvent::query()
            ->where('student_id', $studentId)
            ->where('sent_at', '>=', now()->subDays(7))
            ->count();

        if (!$persist) {
            $weeklyCount += $this->plannedWeeklyCounts[$studentId] ?? 0;
        }

        if ($weeklyCount >= self::WEEKLY_CAP_PER_STUDENT) {
            return null;
        }

        if (!$persist) {
            $this->plannedWeeklyCounts[$studentId] = ($this->plannedWeeklyCounts[$studentId] ?? 0) + 1;
            $this->plannedEventKeys[$eventKey] = true;

            return [
                'id' => null,
                'student_id' => $studentId,
                'student_class_id' => $studentClassId,
                'rule_key' => $ruleKey,
            ];
        }

        $event = DunningEvent::create([
            'student_id' => $studentId,
            'student_class_id' => $studentClassId,
            'campus_id' => $campusId,
            'rule_key' => $ruleKey,
            'channel' => 'in_app',
            'sent_at' => now(),
        ]);

        return [
            'id' => (int) $event->id,
            'student_id' => $studentId,
            'student_class_id' => $studentClassId,
            'rule_key' => $ruleKey,
        ];
    }

    /**
     * Of these courses, the ones with another open contract of the same subject that has more than 2 lessons left. For a
     * single contract every candidate keeps its stored number, plan members included, so no ordinary course is reminded
     * differently; reading the plan there too is an open decision on #6612.
     *
     * @param \Illuminate\Support\Collection<int, StudentClass> $lowCourses
     * @param array<int, array{package_id: ?int, ...}> $balances
     * @return array<int, true>
     */
    private function renewedCourseIds(\Illuminate\Support\Collection $lowCourses, array $balances): array
    {
        $open = StudentClass::whereIn('StudentID', $lowCourses->pluck('StudentID')->unique()->all())
            ->where('Stop', 0)->get(['ID', 'StudentID', 'SubjectID']);
        $subjectOf = static fn (StudentClass $c): string => $c->StudentID . '|' . $c->SubjectID;
        $openBySubject = $open->groupBy($subjectOf);
        $stored = app(LessonBalance::class)->forContracts($open->modelKeys());
        $shown = app(LessonBalance::class)->forCourses($open->modelKeys());

        $renewed = [];
        foreach ($lowCourses as $course) {
            $id = (int) $course->ID;
            $source = ($balances[$id]['package_id'] ?? null) !== null ? $shown : $stored;
            foreach ($openBySubject->get($subjectOf($course), []) as $other) {
                $left = $source[(int) $other->ID]['remaining'] ?? null;
                if ((int) $other->ID !== $id && $left !== null && $left > 2) {
                    $renewed[$id] = true;
                }
            }
        }

        return $renewed;
    }
}
