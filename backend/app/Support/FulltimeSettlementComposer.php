<?php

namespace App\Support;

/**
 * Combines TeacherEligibilityPolicy::evaluate()'s per-component output (rates
 * and amounts) into one bonus total. Base salary is not part of this page
 * (Founder 2026-11-15): it settles bonuses only.
 *
 * The raw (pre-multiplier) tier amounts and the 正課20科 rate come from
 * components.subject_count_bonus.metrics (see TeacherEligibilityPolicy::
 * subjectCountBonus, the single place that holds those rules); the multiplier
 * is applied to them once, here.
 */
final class FulltimeSettlementComposer
{
    public static function compose(array $components, ?array $subjectUnits = null, array $rules = []): array
    {
        $subjectUnits ??= [];
        $subjectMetrics = $components['subject_count_bonus']['metrics'] ?? [];
        $rawSubjectBonus = (float) ($subjectMetrics['subject_count_bonus'] ?? 0);
        $rawOneToThreeBonus = (float) ($subjectMetrics['one_to_three_bonus'] ?? 0);
        $subjectCount = $subjectUnits['payroll_total'] ?? $subjectMetrics['subject_count'] ?? null;
        $subjectCountRate = (float) ($subjectMetrics['subject_count_rate'] ?? 0);

        $weeklySegments = (float) ($rules['weekly_segment_threshold'] ?? 16);
        $holidayHours = (float) ($rules['holiday_required_hours'] ?? 16);
        $regularSubjects = (float) ($rules['subject_count_rate_threshold'] ?? 20);
        $rateComponents = [
            'holiday_16_hours' => "假日{$holidayHours}小時倍率",
            'weekday_afternoon' => '平日下午課倍率',
            'special_performance' => '特殊表現倍率',
            'deductions' => '扣除案件',
            'admin_allowance' => '行政加給',
        ];
        $multiplierPct = 100.0;
        $multiplierParts = [];
        $pendingItems = [];
        $multiplierComplete = true;
        foreach ($rateComponents as $key => $label) {
            $component = $components[$key] ?? null;
            if ($component !== null && $component['status'] === 'review') {
                $multiplierComplete = false;
                $pendingItems[] = self::pendingItem($key, $label, $component);
                continue;
            }
            $rate = (float) ($component['rate'] ?? 0);
            $multiplierPct += $rate;
            $multiplierParts[] = ['key' => $key, 'label' => $label, 'pct' => $rate];
        }
        if ($subjectCount !== null) $multiplierPct += $subjectCountRate;
        $multiplierParts[] = ['key' => 'subject_count_threshold', 'label' => "科目數{$regularSubjects}科倍率", 'pct' => $subjectCountRate];
        // Backer floors the weighted bonus at the parity boundary.
        $weightedBonus = floor(round(($rawSubjectBonus + $rawOneToThreeBonus) * ($multiplierPct / 100.0), 8));
        $weeklyComponent = $components['weekly_16_segments'] ?? null;
        $weeklyKnown = $weeklyComponent === null || $weeklyComponent['status'] !== 'review';
        $weeklyBonus = $weeklyKnown ? (float) ($weeklyComponent['amount'] ?? 0) : 0.0;
        if (!$weeklyKnown) $pendingItems[] = self::pendingItem('weekly_16_segments', "每週{$weeklySegments}段課獎金", $weeklyComponent);

        $subjectComponent = $components['subject_count_bonus'] ?? null;
        $subjectKnown = $subjectComponent === null || ($subjectComponent['status'] !== 'review' && $subjectCount !== null);
        if (!$subjectKnown) $pendingItems[] = self::pendingItem('subject_count_bonus', '正課／輔導試聽／一對三科目數', $subjectComponent, true);

        // 新進保底: when it applies the weighted bonus is at least the guarantee. Only once that bonus is itself final.
        $weightedBeforeGuarantee = $weightedBonus;
        $guarantee = (float) ($components['new_hire_guarantee']['amount'] ?? 0);
        $guaranteeApplied = $guarantee > 0 && $subjectKnown && $multiplierComplete && $guarantee > $weightedBonus;
        if ($guaranteeApplied) $weightedBonus = $guarantee;

        $cashComponent = $components['cash_adjustments'] ?? null;
        $cashKnown = $cashComponent === null || $cashComponent['status'] !== 'review';
        $cashAmount = $cashKnown ? (float) ($cashComponent['amount'] ?? 0) : 0.0;
        if (!$cashKnown) $pendingItems[] = self::pendingItem('cash_adjustments', '現金加扣款', $cashComponent);

        $adjustments = [];
        if ($weeklyBonus != 0.0) {
            $adjustments[] = ['label' => "{$weeklySegments}段課", 'amount' => $weeklyBonus];
        }
        $cashItems = $cashComponent['metrics']['items'] ?? [];
        if ($cashKnown && $cashAmount != 0.0) {
            foreach (is_array($cashItems) && $cashItems !== [] ? $cashItems : [['label' => '現金加扣款', 'amount' => $cashAmount]] as $item) if ((float) ($item['amount'] ?? 0) != 0.0) $adjustments[] = ['label' => (string) ($item['label'] ?? '現金加扣款'), 'amount' => (float) $item['amount']];
        }

        $coreBlocked = !$subjectKnown;
        $calculatedPayout = $coreBlocked
            ? null
            : round($weeklyBonus + $weightedBonus + $cashAmount, 2);
        $reviewRequired = $pendingItems !== [] || collect($components)->contains(fn ($c) => ($c['status'] ?? null) === 'review');

        return [
            'multiplier_pct' => $multiplierComplete ? round($multiplierPct, 2) : null,
            'known_multiplier_pct' => round($multiplierPct, 2),
            'multiplier_complete' => $multiplierComplete,
            'weighted_bonus_amount' => $weightedBonus,
            'weighted_bonus_before_guarantee' => $weightedBeforeGuarantee,
            'new_hire_guarantee_applied' => $guaranteeApplied,
            'weighted_bonus_complete' => $subjectKnown && $multiplierComplete,
            'weekly_segment_bonus_amount' => $weeklyKnown ? $weeklyBonus : null,
            'weekly_bonus_complete' => $weeklyKnown,
            'total_payout' => $calculatedPayout,
            'calculated_payout' => $calculatedPayout,
            'calculation_status' => $coreBlocked ? 'blocked' : ($reviewRequired ? 'partial' : 'calculated'),
            'review_required' => $reviewRequired,
            'pending_items' => $pendingItems,
            'payout_is_draft' => $coreBlocked || $reviewRequired,
            'regular_subject_count' => self::nullableFloat($subjectUnits['regular'] ?? $subjectMetrics['regular_subject_count'] ?? null),
            'tutoring_trial_subject_count' => self::nullableFloat($subjectUnits['tutoring_trial'] ?? $subjectMetrics['tutoring_trial_subject_count'] ?? null),
            'payroll_subject_count' => self::nullableFloat($subjectCount),
            'one_to_three_count' => self::nullableFloat($subjectUnits['one_to_three'] ?? $subjectMetrics['one_to_three_count'] ?? null),
            'subject_count_bonus' => $subjectKnown ? $rawSubjectBonus : null,
            'one_to_three_bonus' => $subjectKnown ? $rawOneToThreeBonus : null,
            'multiplier_parts' => $multiplierParts,
            'adjustments' => $adjustments,
            'total_adjustments' => ($weeklyKnown && $cashKnown) ? round($weeklyBonus + $cashAmount, 2) : null,
            'adjustments_complete' => $weeklyKnown && $cashKnown,
        ];
    }

    private static function pendingItem(string $code, string $label, ?array $component, bool $blocking = false): array
    {
        return [
            'code' => $code,
            'label' => $label,
            'missing_fields' => array_values($component['missing_fields'] ?? [$code]),
            'reason' => $component['reason'] ?? '資料尚待確認。',
            'impact' => 'unknown',
            'blocking' => $blocking,
        ];
    }

    private static function nullableFloat(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        return round((float) $value, 4);
    }
}
