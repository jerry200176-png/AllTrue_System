<?php

namespace App\Services;

use Carbon\Carbon;

/**
 * Pure policy engine for the 115.07 full-time teacher salary rules.
 * Database adapters normalize source records into the small input shapes used here.
 */
class TeacherEligibilityPolicy
{
    public const QUALIFIES = 'qualifies';
    public const NOT_QUALIFIES = 'not_qualifies';
    public const REVIEW = 'review';
    /** role_key of a director's rate adjustment => [the component it replaces, the setting that holds the top of its range]. */
    public const RATE_ADJUSTMENT_KEYS = [
        'holiday_16h' => ['holiday_16_hours', 'holiday_multiplier_pass'],
        'weekday_afternoon' => ['weekday_afternoon', 'weekday_rate_cap'],
    ];

    private array $settings;

    public function __construct(?array $settings = null)
    {
        if ($settings !== null) {
            $this->settings = $settings;
            return;
        }

        try {
            $this->settings = (array) config('teacher_salary', []);
        } catch (\Throwable) {
            $this->settings = [];
        }
    }

    /** Only current, public calculation inputs. Never include tables or a teacher's pay or adjustments. */
    public function ruleSummary(): array
    {
        return array_intersect_key($this->settings, array_flip([
            'policy_version', 'effective_from', 'weekly_segment_threshold', 'weekly_segment_month_bonus',
            'holiday_required_hours', 'holiday_multiplier_pass', 'weekday_cutoff',
            'weekday_extra_rate_per_segment', 'weekday_rate_cap', 'new_hire_guarantee_months',
            'new_hire_guarantee_amount', 'one_to_three_unit_bonus', 'subject_count_rate_threshold',
            'subject_count_rate_bonus',
        ]));
    }

    public function evaluate(array $input): array
    {
        $components = [
            'weekly_16_segments' => $this->weekly16($input['weekly'] ?? null),
            'holiday_16_hours' => $this->holiday16($input['holiday_weekend_hours'] ?? [], (int) ($input['holiday_waived_weeks'] ?? 0)),
            'weekday_afternoon' => $this->weekdayAfternoon($input['weekday_early_segments'] ?? []),
            'special_performance' => $this->specialPerformance($input['achievements'] ?? [], $input['period_start'] ?? null, $input['period_end'] ?? null),
            'deductions' => $this->deductions($input['deductions'] ?? [], $input['period_start'] ?? null, $input['period_end'] ?? null),
            'admin_allowance' => $this->adminAllowance($input['admin_allowances'] ?? [], $input['period_start'] ?? null, $input['period_end'] ?? null),
            'cash_adjustments' => $this->cashAdjustments($input['cash_adjustments'] ?? [], $input['period_start'] ?? null, $input['period_end'] ?? null),
            'subject_count_bonus' => $this->subjectCountBonus(
                array_key_exists('subject_count', $input) && $input['subject_count'] !== null
                    ? (float) $input['subject_count']
                    : (isset($input['subject_units']['payroll_total']) ? (float) $input['subject_units']['payroll_total'] : null),
                isset($input['subject_units']['one_to_three']) ? (float) $input['subject_units']['one_to_three'] : null,
                is_array($input['subject_units'] ?? null) ? $input['subject_units'] : []
            ),
        ];

        foreach (self::RATE_ADJUSTMENT_KEYS as $roleKey => [$componentKey]) {
            $components[$componentKey] = $this->adjustedRate($components[$componentKey], $roleKey, $input['admin_allowances'] ?? []);
        }

        $missing = [];
        foreach ($components as $component) {
            $missing = array_merge($missing, $component['missing_fields'] ?? []);
        }

        $positive = ['weekly_16_segments', 'holiday_16_hours', 'weekday_afternoon', 'special_performance', 'admin_allowance'];
        $hasReview = collect($components)->contains(fn ($component) => $component['status'] === self::REVIEW);
        $hasBenefit = collect($positive)->contains(fn ($key) => ($components[$key]['rate'] ?? 0) > 0 || ($components[$key]['amount'] ?? 0) > 0);

        return [
            'overall_status' => $hasReview ? self::REVIEW : ($hasBenefit ? self::QUALIFIES : self::NOT_QUALIFIES),
            'components' => $components,
            'missing_fields' => array_values(array_unique($missing)),
        ];
    }

    /** A week qualifies when its scheduled 段 (clock hours / 2, overlaps counted once) reach the threshold. */
    public function weekly16(?array $weekly): array
    {
        $segments = $weekly['segments'] ?? null;
        if ($segments === null) {
            return $this->review(['weekly_segments'], '缺少每週排課段數。');
        }

        $threshold = (float) $this->setting('weekly_segment_threshold', 16);
        $qualified = (float) $segments >= $threshold;

        return $this->result(
            $qualified ? self::QUALIFIES : self::NOT_QUALIFIES,
            $qualified ? "每週排課段數達到{$threshold}段。" : "每週排課段數未達{$threshold}段。",
            ['weekly_segments' => round((float) $segments, 2), 'segment_threshold' => $threshold],
            0, // the 16段課獎金 is decided per month, from all of its weeks
            0
        );
    }

    /**
     * HQ 115.07: 假日出勤達 16 小時 → up to +10%; 假日未滿 16 小時者，假日倍率調整為 0%.
     * The system's value is all or nothing: every judged week needs 16 scheduled hours across Saturday and Sunday.
     *
     * A week with a company-wide closure day is waived (Founder 2026-11-15): it counts as met and is not looked at.
     *
     * @param  list<int|float>  $weeklyWeekendHours  one value per judged week
     */
    public function holiday16(array $weeklyWeekendHours, int $waivedWeeks = 0): array
    {
        $required = (float) $this->setting('holiday_required_hours', 16);
        $qualified = $weeklyWeekendHours === [] ? $waivedWeeks > 0 : min($weeklyWeekendHours) >= $required;

        return $this->result(
            $qualified ? self::QUALIFIES : self::NOT_QUALIFIES,
            $weeklyWeekendHours === []
                ? ($qualified ? '全校停課週免計，其餘週尚無可判定資料。' : '查詢期間沒有可判定的週。')
                : ($qualified ? "每週六日排課均達{$required}小時。" : "有一週六日排課未達{$required}小時。"),
            ['required_hours' => $required, 'waived_weeks' => $waivedWeeks, 'weekly_weekend_hours' => array_map(fn ($hours) => round((float) $hours, 2), $weeklyWeekendHours)],
            0,
            $qualified ? (float) $this->setting('holiday_multiplier_pass', 10) : 0
        );
    }

    /**
     * HQ 115.07: 週一至週五 18:00 前可接 5 段課 → +0%～+5%. Each 段 scheduled before 18:00 on a weekday is 1%,
     * capped per week, then averaged over the judged weeks (the HQ sheet shows values such as 1.5 and 2.25).
     *
     * @param  list<int|float>  $weeklyEarlySegments  one value per judged week
     */
    public function weekdayAfternoon(array $weeklyEarlySegments): array
    {
        $cap = (float) $this->setting('weekday_rate_cap', 5);
        $perSegment = (float) $this->setting('weekday_extra_rate_per_segment', 1);
        $weeklyRates = array_map(fn ($segments) => min($cap, (float) $segments * $perSegment), $weeklyEarlySegments);
        $cutoff = $this->weekdayCutoff();
        $rate = $weeklyRates === [] ? 0.0 : round(array_sum($weeklyRates) / count($weeklyRates), 2);

        return $this->result(
            self::QUALIFIES,
            $weeklyEarlySegments === [] ? '查詢期間沒有可判定的週。'
                : (max($weeklyEarlySegments) > 0 ? "平日{$cutoff}前有排課，依每週段數平均。" : "平日{$cutoff}前沒有排課。"),
            ['weekly_early_segments' => array_map(fn ($segments) => round((float) $segments, 2), $weeklyEarlySegments), 'rate_cap' => $cap],
            0,
            $rate
        );
    }

    /**
     * Founder 2026-11-14: the system computes the 假日／平日下午 rate; a director may set another value inside the
     * announced range with a reason, and it applies once HQ approves. The rows live with the admin allowances
     * (same director-confirm then HQ-approve steps) under their own role_key.
     */
    private function adjustedRate(array $component, string $roleKey, array $rows): array
    {
        $rows = array_values(array_filter($rows, fn ($row) => ($row['role_key'] ?? null) === $roleKey && ($row['status'] ?? 'pending') !== 'withdrawn'));
        if ($rows === []) {
            return $component;
        }
        $metrics = $component['metrics'] + ['system_rate' => $component['rate']];
        if (array_filter($rows, fn ($row) => ($row['status'] ?? 'pending') !== 'approved') !== []) {
            return $this->review(['rate_adjustment_approval'], '倍率調整尚未完成主任確認及總部核准。', $metrics);
        }
        usort($rows, fn ($left, $right) => strcmp((string) ($left['starts_on'] ?? ''), (string) ($right['starts_on'] ?? '')));
        $rate = round(min((float) $this->rateAdjustmentCap($roleKey), max(0.0, (float) (end($rows)['rate'] ?? 0))), 2);

        return $this->result(self::QUALIFIES, '主任調整，總部已核准。', $metrics + ['adjusted' => true], 0, $rate);
    }

    /** The top of the announced range for a rate a director may adjust; null for any other role_key. */
    public function rateAdjustmentCap(string $roleKey): ?float
    {
        $settingKey = self::RATE_ADJUSTMENT_KEYS[$roleKey][1] ?? null;

        return $settingKey === null ? null : (float) $this->setting($settingKey, 0);
    }

    /**
     * HQ 115.07: 新進教師前三個月保底獎金 2000 元；任一週未滿 16 段歸零. The hire date is the teacher's first lesson
     * (Founder 2026-11-15) and its month is month 1. `amount` is the floor for the weighted bonus, 0 when it does not apply.
     * ponytail: the month is taken from the period start; a period longer than a month is judged as its first month.
     */
    public function newHireGuarantee(?string $firstLessonDate, ?string $periodStart, bool $everyWeekFull): array
    {
        $months = (int) $this->setting('new_hire_guarantee_months', 3);
        $threshold = (float) $this->setting('weekly_segment_threshold', 16);
        $metrics = ['first_lesson_date' => $firstLessonDate, 'guarantee_months' => $months];
        if ($firstLessonDate === null || $periodStart === null) {
            return $this->result(self::NOT_QUALIFIES, '找不到第一堂課日期，不適用新進保底。', $metrics);
        }
        $month = (int) round(Carbon::parse($firstLessonDate)->startOfMonth()->diffInMonths(Carbon::parse($periodStart)->startOfMonth(), false)) + 1;
        $metrics['guarantee_month'] = $month;
        if ($month < 1 || $month > $months) {
            return $this->result(self::NOT_QUALIFIES, "不在到職前{$months}個月內，不適用新進保底。", $metrics);
        }
        if (!$everyWeekFull) {
            return $this->result(self::NOT_QUALIFIES, "有一週未排滿{$threshold}段，這個月沒有新進保底。", $metrics);
        }

        return $this->result(self::QUALIFIES, "到職第{$month}個月且每週排滿{$threshold}段，倍率後獎金有保底。", $metrics, (float) $this->setting('new_hire_guarantee_amount', 2000));
    }

    /** HH:MM; weekday lesson time before it counts toward the 平日下午 rate. */
    public function weekdayCutoff(): string
    {
        return (string) $this->setting('weekday_cutoff', '18:00');
    }

    public function specialPerformance(array $achievements, ?string $periodStart, ?string $periodEnd): array
    {
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;
        $end = $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : null;
        $pending = [];
        $verified = [];

        foreach ($achievements as $achievement) {
            $status = (string) ($achievement['status'] ?? 'pending');
            if ($status === 'withdrawn') {
                continue;
            }
            if ($status !== 'verified') {
                $pending[] = $achievement['outcome_key'] ?? 'achievement';
                continue;
            }
            if (empty($achievement['evidence'])) {
                $pending[] = $achievement['outcome_key'] ?? 'achievement';
                continue;
            }
            $outcomeKey = (string) ($achievement['outcome_key'] ?? 'achievement');
            if (empty($achievement['starts_on']) || empty($achievement['ends_on'])) {
                $pending[] = $outcomeKey;
                continue;
            }
            try {
                $achievementStart = Carbon::parse($achievement['starts_on'])->startOfDay();
                $achievementEnd = Carbon::parse($achievement['ends_on'])->endOfDay();
            } catch (\Throwable) {
                $pending[] = $outcomeKey;
                continue;
            }
            if ($achievementEnd->lt($achievementStart)) {
                $pending[] = $outcomeKey;
                continue;
            }
            $activeMonths = $achievementStart->copy()->startOfMonth()->diffInMonths($achievementEnd->copy()->startOfMonth()) + 1;
            $maxMonths = $outcomeKey === 'employee_of_year'
                ? 12
                : (int) $this->setting('student_achievement_max_months', 3);
            if ($activeMonths > $maxMonths) {
                $pending[] = $outcomeKey;
                continue;
            }
            if ($outcomeKey === 'employee_of_year' && $achievementStart->year < (int) $this->setting('employee_of_year_start_year', 2027)) {
                continue;
            }
            if ($start && !empty($achievement['starts_on']) && Carbon::parse($achievement['starts_on'])->gt($end)) {
                continue;
            }
            if ($end && !empty($achievement['ends_on']) && Carbon::parse($achievement['ends_on'])->lt($start)) {
                continue;
            }
            if ($outcomeKey === 'employee_of_year') {
                $awardYear = isset($achievement['award_year']) ? (int) $achievement['award_year'] : null;
                if ($awardYear === null) {
                    $pending[] = $outcomeKey;
                    continue;
                }
                if ($awardYear < (int) $this->setting('employee_of_year_start_year', 2027)) {
                    continue;
                }
                if ($achievementStart->year !== $awardYear + 1) {
                    $pending[] = $outcomeKey;
                    continue;
                }
            }
            $verified[] = $achievement;
        }

        if ($pending !== []) {
            return $this->review(['achievement_evidence_or_approval'], '有升學或績優資料尚未完成證明／審核。', ['pending_count' => count($pending)]);
        }

        $rate = 0.0;
        foreach ($verified as $achievement) {
            $rate += (string) ($achievement['outcome_key'] ?? '') === 'employee_of_year'
                ? (float) $this->setting('employee_of_year_rate', 5)
                : (float) $this->setting('student_achievement_rate', 5);
        }
        return $this->result(
            self::QUALIFIES,
            $rate > 0 ? '已核准特殊表現，可依制度疊加。' : '目前沒有已核准的特殊表現。',
            ['verified_count' => count($verified), 'active_month_limit' => 3],
            0,
            round($rate, 2)
        );
    }

    public function deductions(array $deductions, ?string $periodStart, ?string $periodEnd): array
    {
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;
        $end = $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : null;
        $pending = [];
        $active = [];
        foreach ($deductions as $deduction) {
            if (($deduction['status'] ?? 'pending') === 'withdrawn') {
                continue;
            }
            if (($deduction['status'] ?? 'pending') !== 'approved') {
                $pending[] = $deduction['deduction_key'] ?? 'deduction';
                continue;
            }
            if ($start && !empty($deduction['starts_on']) && Carbon::parse($deduction['starts_on'])->gt($end)) continue;
            if ($end && !empty($deduction['ends_on']) && Carbon::parse($deduction['ends_on'])->lt($start)) continue;
            $active[] = $deduction;
        }
        if ($pending !== []) {
            return $this->review(['deduction_approval'], '有扣除案件尚未完成主任確認及總部審核。', ['pending_count' => count($pending)]);
        }
        $rate = count($active) * (float) $this->setting('deduction_rate', -10);
        return $this->result(
            $active === [] ? self::QUALIFIES : self::NOT_QUALIFIES,
            $active === [] ? '查詢期間沒有已核准扣除案件。' : '查詢期間有已核准扣除案件。',
            ['active_count' => count($active)],
            0,
            round($rate, 2)
        );
    }

    public function adminAllowance(array $allowances, ?string $periodStart, ?string $periodEnd): array
    {
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;
        $end = $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : null;
        $pending = [];
        $rate = 0.0;
        foreach ($allowances as $row) {
            if (($row['status'] ?? 'pending') === 'withdrawn' || isset(self::RATE_ADJUSTMENT_KEYS[$row['role_key'] ?? ''])) {
                continue;
            }
            if (($row['status'] ?? 'pending') !== 'approved') {
                $pending[] = $row['role_key'] ?? 'admin_allowance';
                continue;
            }
            if ($start && !empty($row['starts_on']) && Carbon::parse($row['starts_on'])->gt($end)) {
                continue;
            }
            if ($end && !empty($row['ends_on']) && Carbon::parse($row['ends_on'])->lt($start)) {
                continue;
            }
            $rate += (float) ($row['rate'] ?? 0);
        }
        if ($pending !== []) {
            return $this->review(['admin_allowance_approval'], '有行政加給尚未完成主任確認及總部審核。', ['pending_count' => count($pending)]);
        }
        $cap = (float) $this->setting('admin_allowance_rate_cap', 10);
        $rate = min($cap, max(0.0, $rate));

        return $this->result(
            self::QUALIFIES,
            $rate > 0 ? '已核准行政加給，可依制度疊加。' : '查詢期間沒有已核准行政加給。',
            ['rate_cap' => $cap],
            0,
            round($rate, 2)
        );
    }

    public function cashAdjustments(array $rows, ?string $periodStart, ?string $periodEnd): array
    {
        $start = $periodStart ? Carbon::parse($periodStart)->startOfDay() : null;
        $end = $periodEnd ? Carbon::parse($periodEnd)->endOfDay() : null;
        $pending = 0;
        $amount = 0.0;
        $itemAmounts = [];
        foreach ($rows as $row) {
            if (($row['status'] ?? 'pending') === 'withdrawn') {
                continue;
            }
            if (($row['status'] ?? 'pending') !== 'approved') {
                $pending++;
                continue;
            }
            if ($start && !empty($row['starts_on']) && Carbon::parse($row['starts_on'])->gt($end)) {
                continue;
            }
            if ($end && !empty($row['ends_on']) && Carbon::parse($row['ends_on'])->lt($start)) {
                continue;
            }
            $amount += (float) ($row['amount'] ?? 0);
            $label = trim((string) ($row['reason'] ?? '現金加扣款')) ?: '現金加扣款';
            $itemAmounts[$label] = ($itemAmounts[$label] ?? 0.0) + (float) ($row['amount'] ?? 0);
        }
        if ($pending > 0) {
            return $this->review(['cash_adjustment_approval'], '有現金加扣款尚未完成主任確認及總部審核。', ['pending_count' => $pending]);
        }

        $items = [];
        foreach ($itemAmounts as $label => $itemAmount) {
            $items[] = ['label' => $label, 'amount' => round($itemAmount, 2)];
        }
        return $this->result(
            self::QUALIFIES,
            $amount != 0.0 ? '已核准現金加扣款，獨立加進獎金合計。' : '查詢期間沒有已核准現金加扣款。',
            ['items' => $items],
            round($amount, 2),
            0
        );
    }

    /**
     * HQ 115.07 rule, matched against the HQ settlement sheet:
     * - 科目數獎金 = attachment row of floor(核薪總科目數); no interpolation.
     * - 一對三獎金 = 一對三總計 x a flat unit bonus. The attachment's
     *   "一對三獎金(預估)" column is only an estimate and is not used.
     * - "20科(含)以上 +5%" counts 正課 only (不含輔導), carried in
     *   metrics.subject_count_rate for the settlement composer.
     */
    public function subjectCountBonus(?float $subjectCount, ?float $oneToThreeCount = null, array $units = []): array
    {
        if ($subjectCount === null) {
            return $this->review(
                ['approved_learning_records'],
                '缺少已核准評量的科目數資料，無法套用附件表格。'
            );
        }

        $payrollCount = round($subjectCount, 4);
        $oneToThree = round(max(0.0, (float) ($oneToThreeCount ?? 0)), 4);
        $row = (int) floor($payrollCount);
        $table = $this->setting('subject_count_table', []);
        if ($row >= 1 && !isset($table[$row])) {
            return $this->review(
                ['subject_count_table'],
                '科目數超出附件表格1～50範圍。',
                ['subject_count' => $payrollCount, 'one_to_three_count' => $oneToThree]
            );
        }

        $subjectBonus = $row >= 1 ? (float) $table[$row][0] : 0.0;
        $oneToThreeBonus = round($oneToThree * (float) $this->setting('one_to_three_unit_bonus', 100), 2);
        $regularTotal = isset($units['regular_total']) ? (float) $units['regular_total'] : null;
        $thresholdRate = $regularTotal !== null && $regularTotal >= (float) $this->setting('subject_count_rate_threshold', 20)
            ? (float) $this->setting('subject_count_rate_bonus', 5)
            : 0.0;

        return $this->result(
            self::QUALIFIES,
            $subjectBonus + $oneToThreeBonus > 0
                ? '依科目數獎金表（科目數無條件捨去）及一對三每次獎金計算。'
                : '查詢期間沒有科目數獎金。',
            [
                'subject_count' => $payrollCount,
                'one_to_three_count' => $oneToThree,
                'regular_subject_count' => $units['regular'] ?? null,
                'tutoring_trial_subject_count' => $units['tutoring_trial'] ?? null,
                'regular_total' => $regularTotal,
                'subject_count_bonus' => $this->number($subjectBonus),
                'one_to_three_bonus' => $this->number($oneToThreeBonus),
                'subject_count_rate' => $this->number($thresholdRate),
            ],
            // Pre-multiplier amount. The multiplier is applied once, by the composer.
            $this->number($subjectBonus + $oneToThreeBonus),
            0
        );
    }

    private function result(string $status, string $reason, array $metrics = [], $amount = 0, $rate = 0): array
    {
        return [
            'status' => $status,
            'reason' => $reason,
            'metrics' => $metrics,
            'amount' => $amount,
            'rate' => $rate,
            'missing_fields' => [],
        ];
    }

    private function review(array $missing, string $reason, array $metrics = []): array
    {
        return [
            'status' => self::REVIEW,
            'reason' => $reason,
            'metrics' => $metrics,
            'amount' => 0,
            'rate' => 0,
            'missing_fields' => array_values(array_unique($missing)),
        ];
    }

    private function setting(string $key, $default)
    {
        return array_key_exists($key, $this->settings) ? $this->settings[$key] : $default;
    }

    private function number(float $value): int|float
    {
        $rounded = round($value, 2);
        return abs($rounded - (int) round($rounded)) < 0.0001 ? (int) round($rounded) : $rounded;
    }
}
