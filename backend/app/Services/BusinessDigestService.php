<?php

namespace App\Services;

use App\Models\CoursePackage;
use App\Services\Billing\TuitionListCounts;
use App\Support\AppClockSql;
use App\Support\AttendanceStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * BusinessDigestService — read-only business-intelligence & anomaly metrics.
 *
 * Pure query surface (SELECT only) consumed by the ops:business-digest command
 * and director Operations Trust API. Separated from the command (presentation)
 * per ADR-003. Optional campus scope joins Student.CampusID — never returns other campuses.
 */
class BusinessDigestService
{
    /** @var array<string,list<array<string,mixed>>> */
    private array $strandedByCampus = [];

    /** @var array<string,list<array{student_id:int,student_name:string,date:string,hm:string,rows:list<\stdClass>}>> */
    private array $duplicateGroupsByCampus = [];

    /**
     * @param bool $withBillCounts false for the director home, which loads the tuition list itself and shows no count from here
     * @return array<string,mixed>
     */
    public function metrics(?int $campusId = null, bool $withBillCounts = true): array
    {
        $this->strandedByCampus = [];
        $this->duplicateGroupsByCampus = []; // fresh per call; reused by count + chips below
        $remainingDivergence = $this->remainingDivergence($campusId);
        $stranded = $this->strandedSummary($campusId);
        [$retention, $dormantPeople] = $this->retentionSnapshot($campusId, 20);

        $m = [
            'generated_at' => now()->toIso8601String(),
            'campus_id' => $campusId,
            'revenue' => [
                'stranded_sessions' => $stranded['sessions'],
                'stranded_amount' => round($stranded['amount'], 0),
            ] + ($withBillCounts ? $this->billCounts($campusId) : []),
            'retention' => $retention,
            'data_quality' => [
                'attended_without_lr' => $this->attendedWithoutLr($campusId),
                // Attended/completed lessons on 2+ contracts: the long-standing meaning read by Branch Health
                // (已發生重疊課程) and the nightly ops:business-digest series.
                'cross_sc_duplicate' => $this->crossScDuplicateAttended($campusId),
                // Every group the 重疊課程審核 page lists (in-app 657), incl. cancelled rows that still carry
                // usage; the director card counts this so it always equals the page.
                'cross_sc_duplicate_review_groups' => $this->crossScDuplicate($campusId),
                'scheduled_cross_sc' => $this->scheduledCrossSc($campusId),
                'orphan_stop_scheduled' => $this->orphanStopScheduled($campusId),
                // Preserve the total for existing consumers, but distinguish
                // reviewable billing drift from legacy rows with no baseline.
                'remaining_divergent' => $remainingDivergence['total'],
                'remaining_divergent_reviewable' => $remainingDivergence['reviewable'],
                'remaining_divergent_reviewable_sessions' => $remainingDivergence['reviewable_sessions'],
                'remaining_divergent_active_legacy_baseline' => $remainingDivergence['active_legacy_baseline'],
                'remaining_divergent_inactive_history' => $remainingDivergence['inactive_history'],
            ],
            'coverage' => ['sessions_next_7d' => $this->sessionsNext7d($campusId)],
        ];
        $m['decision_center'] = $this->buildDecisionCenter($m, $dormantPeople);

        return $m;
    }

    /**
     * Decision Center: one Trust Score + only today's actionable decisions.
     *
     * Scoring rules (Measure Phase):
     * - Campus-scoped only — not cross-campus comparable.
     * - Critical risks use HARD CAPS (cannot be diluted by other greens).
     * - The score counts faults in the records only: duplicate lessons, balances that disagree, a week with no lessons.
     * - Routine to-dos never lower it (#6894): lessons left with nothing planned ahead (schedule_followup)
     *   and paused prepaid students (retention_hold). One of them once read as a red 45/100.
     *
     * @param array<string,mixed> $m
     * @return array<string,mixed>
     */
    public function decisionCenter(array $m): array
    {
        return $this->buildDecisionCenter($m, null);
    }

    /**
     * @param array<string,mixed> $m
     * @param list<array<string,mixed>>|null $dormantPeople
     * @return array<string,mixed>
     */
    private function buildDecisionCenter(array $m, ?array $dormantPeople): array
    {
        $campusId = isset($m['campus_id']) ? (int) $m['campus_id'] : null;
        $decisions = [];
        $hardCaps = [];
        $softPenalty = 0;

        $stranded = (int) ($m['revenue']['stranded_sessions'] ?? 0);
        $strandedAmt = (float) ($m['revenue']['stranded_amount'] ?? 0);
        $next7 = (int) ($m['coverage']['sessions_next_7d'] ?? 0);
        $dup = (int) ($m['data_quality']['cross_sc_duplicate_review_groups'] ?? $m['data_quality']['cross_sc_duplicate'] ?? 0);
        $divergent = (int) ($m['data_quality']['remaining_divergent_reviewable']
            ?? $m['data_quality']['remaining_divergent']
            ?? 0);
        $dormant = (int) ($m['retention']['dormant_prepaid_students'] ?? 0);
        $dormantNtd = (int) ($m['retention']['dormant_prepaid_recoverable_ntd'] ?? 0);

        if ($stranded > 0) {
            $people = $this->strandedPeople($campusId, 20);
            $decisions[] = [
                'key' => 'stranded_paid',
                'severity' => 'warning',
                'risk_kind' => 'schedule_followup',
                'title' => "{$stranded} 堂還有剩餘，但沒有排未來的課",
                'why' => '還有堂數卻看不到下一堂課，家長可能會來問。',
                'next_step' => '從下方名單選人：補固定時段；暫時不上課就聯繫休眠（勿自動排課）。',
                'action_label' => '打開名單處理',
                'target' => 'course-mgmt',
                'owner' => 'director',
                'one_click_resolve' => false,
                'has_drilldown' => true,
                'detail' => $strandedAmt > 0 ? ('約 NT$' . number_format((int) round($strandedAmt))) : null,
                'people' => $people,
                'people_total' => count($people),
            ];
        }

        if ($next7 === 0) {
            $hardCaps[] = ['key' => 'calendar_empty_week', 'max_score' => 40, 'reason' => 'critical_not_dilutable'];
            $decisions[] = [
                'key' => 'calendar_empty_week',
                'severity' => 'critical',
                'risk_kind' => 'system_fault',
                'title' => '未來 7 天完全沒有課表',
                'why' => '師長會以為本週沒課，也可能是向前產生停擺。',
                'next_step' => '看行事曆確認後，回課程管理檢查缺固定上課日的合約。',
                'action_label' => '去看行事曆',
                'target' => 'calendar',
                'owner' => 'director',
                'one_click_resolve' => false,
                'has_drilldown' => false,
                'detail' => null,
                'people' => [],
                'people_total' => 0,
            ];
        } elseif ($dup > 0) {
            $softPenalty += min(15, 5 + $dup);
            $people = $this->duplicatePeople($campusId, 20);
            $decisions[] = [
                'key' => 'calendar_duplicate',
                'severity' => 'warning',
                'risk_kind' => 'data_quality',
                'title' => "偵測到 {$dup} 組跨約重複堂",
                'why' => '同學生同時段可能兩張卡，點名/評量會亂。',
                'next_step' => '打開「重疊課程審核」逐組確認要保留哪一側；標「需人工處理」的組請聯絡系統管理員。',
                'action_label' => '去審核重疊課',
                'target' => 'duplicate-review',
                'owner' => 'director',
                'one_click_resolve' => false,
                'has_drilldown' => true,
                'detail' => null,
                'people' => $people,
                'people_total' => $dup, // full group count (the page lists all), not the capped preview
            ];
        }

        if ($divergent > 0) {
            $softPenalty += min(20, 8 + $divergent);
            $people = $this->divergentPeople($campusId, 20);
            $decisions[] = [
                'key' => 'ledger_divergent',
                'severity' => 'warning',
                'risk_kind' => 'data_quality',
                'title' => "{$divergent} 筆課程剩餘堂數對不起來",
                'why' => '家長問剩幾堂時系統可能講錯。',
                'next_step' => '從下方名單點學生進課程管理核對；改帳走核准（不作廢自助）。',
                'action_label' => '打開堂數名單',
                'target' => 'course-mgmt',
                'owner' => 'director',
                'one_click_resolve' => false,
                'has_drilldown' => true,
                'detail' => null,
                'people' => $people,
                'people_total' => count($people),
            ];
        }

        if ($dormant > 0) {
            // Soft informational card only — legitimate retention_hold must NOT permanently block green.
            // Overdue-untreated dormant penalty is deferred until disposition tracking exists (Hypothesis).
            $people = $dormantPeople ?? $this->dormantPeople($campusId, 20);
            $decisions[] = [
                'key' => 'dormant_hold',
                'severity' => 'warning',
                'risk_kind' => 'retention_hold',
                'title' => "{$dormant} 位已付休眠要聯繫",
                'why' => '學生暫停上課但還有堂數，這是正常狀態，不是資料出錯；聯繫家長確認下一步即可。',
                'next_step' => '從下方名單逐一連絡：恢復上課、繼續暫停、或討論結案方向（勿自動排課）。',
                'action_label' => '打開聯繫名單',
                'target' => 'course-mgmt',
                'owner' => 'director',
                'one_click_resolve' => false,
                'has_drilldown' => true,
                'detail' => $dormantNtd > 0 ? ('約可回收 NT$' . number_format($dormantNtd)) : null,
                'people' => $people,
                'people_total' => count($people),
            ];
        }

        $score = 100 - $softPenalty;
        foreach ($hardCaps as $cap) {
            $score = min($score, (int) $cap['max_score']);
        }
        $score = max(0, min(100, $score));
        $hasCritical = count($hardCaps) > 0;
        if ($hasCritical) {
            $status = 'red';
        } else {
            // Score-based: legitimate dormant alone must be allowed to stay green.
            $status = $score >= 90 ? 'green' : ($score >= 70 ? 'yellow' : 'red');
        }
        $criticalCount = count(array_filter($decisions, fn ($d) => $d['severity'] === 'critical'));
        $warningCount = count($decisions) - $criticalCount;
        $onlyRoutine = count(array_filter($decisions, fn ($d) => !in_array($d['risk_kind'], ['schedule_followup', 'retention_hold'], true))) === 0;
        $headline = count($decisions) === 0
            ? '今天課表與剩課看起來可信，先處理下方每日待辦即可。'
            : ($hasCritical
                ? ('今天有 ' . $criticalCount . ' 件要先處理。')
                : ($onlyRoutine
                    ? ('有 ' . count($decisions) . ' 件例行待辦：補排課或聯繫家長。不是資料出錯。')
                    : ('今天有 ' . count($decisions) . ' 件待處理，請核對課表與堂數。')));

        return [
            'score' => $score,
            'max' => 100,
            'status' => $status,
            'headline' => $headline,
            'critical_count' => $criticalCount,
            'warning_count' => $warningCount,
            'decisions' => $decisions,
            'score_rules' => [
                'campus_scoped' => true,
                'cross_campus_comparable' => false,
                'critical_uses_hard_cap' => true,
                'hard_caps' => $hardCaps,
                'soft_penalty' => $softPenalty,
                'routine_todos_do_not_lower_score' => true,
                'dormant_is_retention_hold' => true,
                'dormant_does_not_block_green' => true,
                'dormant_count_not_success_metric' => true,
                'overdue_untreated_dormant_penalty' => 'deferred_hypothesis',
            ],
            'policy_notes' => [
                '歷史帳單數字不改；只保證往後續期正確（完整稽核保留）。',
                '催繳仍由主任人工處理，系統不自動傳訊息給家長。',
                '還有堂數沒排課、休眠保留都是例行待辦，不算資料錯誤，不影響課表正確度。',
                '本分校分數不可與其他分校直接比較（規模不同）。',
            ],
        ];
    }

    /**
     * Lessons left but none planned ahead, for drill-down (no phone / email).
     *
     * @return list<array<string,mixed>>
     */
    public function strandedPeople(?int $campusId, int $limit = 20): array
    {
        $rows = $this->strandedRows($campusId);
        usort($rows, static fn (array $a, array $b): int => $b['remaining'] <=> $a['remaining']);

        $rows = array_slice($rows, 0, max(1, min(50, $limit)));
        // One row is one shared plan: its balance belongs to every member course, not to the first subject.
        $memberSubjects = DB::table('StudentClass')
            ->whereIn('ID', array_merge([], ...array_column($rows, 'student_class_ids')))
            ->pluck('SubjectID', 'ID')->all();

        return $this->withSubjectNames(array_map(static fn (array $row): array => [
            'student_class_id' => $row['student_class_id'],
            'student_id' => $row['student_id'],
            'student_name' => $row['student_name'],
            'subject_id' => $row['subject_id'],
            'subject_ids' => array_map(static fn (int $id): int => (int) ($memberSubjects[$id] ?? 0), $row['student_class_ids']),
            'remaining_sessions' => $row['remaining'],
            'approx_amount' => (int) round($row['remaining'] * $row['rate']),
            'why' => '還有剩餘堂數，但沒有排未來的課',
            'next_step' => '補固定上課時段，或改做休眠聯繫',
        ], $rows), $campusId);
    }

    /**
     * #6894 The card names the course. `subject_ids` holds every subject that draws on the row's balance
     * and is replaced by `subject_name` (all of them) and `shared_plan`. Names come only from the shared
     * subject list or the campus's own, as SubjectController::buildList does.
     *
     * @param list<array<string,mixed>> $people
     * @return list<array<string,mixed>>
     */
    private function withSubjectNames(array $people, ?int $campusId): array
    {
        $ids = array_values(array_unique(array_filter(array_merge([], ...array_column($people, 'subject_ids')))));
        $query = DB::table('Subject')->whereIn('id', $ids);
        if ($campusId !== null && $campusId > 0) {
            $query->where(static fn ($q) => $q->whereNull('CampusID')->orWhere('CampusID', $campusId));
        }
        $names = $ids === [] ? [] : $query->pluck('Subject_Name', 'id')->all();

        return array_map(static function (array $person) use ($names): array {
            $subjects = array_values(array_unique($person['subject_ids']));
            unset($person['subject_ids']);
            $labels = array_filter(array_map(static fn (int $id): string => trim((string) ($names[$id] ?? '')), $subjects));

            return $person + ['subject_name' => implode('、', $labels), 'shared_plan' => count($subjects) > 1];
        }, $people);
    }

    /** @return list<array<string,mixed>> StrandedBalances' problem rows with a known balance above 0: one per shared plan (#6627) */
    private function strandedRows(?int $campusId): array
    {
        return $this->strandedByCampus[(string) $campusId] ??= array_values(array_filter(
            app(StrandedBalances::class)->rows($campusId)['no_future'],
            static fn (array $row): bool => (int) $row['remaining'] > 0
        ));
    }

    /**
     * Dormant prepaid students for drill-down (no phone / email).
     *
     * @return list<array<string,mixed>>
     */
    public function dormantPeople(?int $campusId, int $limit = 20): array
    {
        return $this->retentionSnapshot($campusId, $limit)[1];
    }

    /**
     * @param array<string,mixed> $m
     * @return list<string>
     */
    public function anomalies(array $m): array
    {
        $out = [];
        if ($m['data_quality']['attended_without_lr'] > 0) {
            $out[] = 'attended sessions without a learning record > 0 — evaluation integrity regressed (should be 0).';
        }
        if ($m['revenue']['stranded_sessions'] > 0) {
            $out[] = "revenue at risk: {$m['revenue']['stranded_sessions']} sessions left (~NT\${$m['revenue']['stranded_amount']}) with no lesson planned ahead (#1062).";
        }
        if ($m['coverage']['sessions_next_7d'] === 0) {
            $out[] = 'ZERO sessions materialized in the next 7 days — forward generation may be stalled.';
        }
        if (($m['retention']['dormant_prepaid_students'] ?? 0) > 0) {
            $amount = $m['retention']['dormant_prepaid_recoverable_ntd'] ?? null;
            $balance = $amount === null ? 'paid-but-unscheduled balance (amount unknown)' : '~NT$' . $amount . ' of paid-but-unscheduled balance';
            $out[] = "dormant prepaid: {$m['retention']['dormant_prepaid_students']} students hold {$balance} — retain/refund/write-off decision (#1152).";
        }
        if (($m['retention']['reenroll_candidates'] ?? 0) > 0) {
            $out[] = "re-enrollment: {$m['retention']['reenroll_candidates']} active students have exhausted balance and no upcoming class — outreach opportunity (#1149).";
        }
        if (($m['data_quality']['scheduled_cross_sc'] ?? 0) > 0) {
            $out[] = "scheduled cross-SC overlaps: {$m['data_quality']['scheduled_cross_sc']} groups — teachers may see duplicate pending attendance rows (2026-07-18 / R20).";
        }
        if (($m['data_quality']['orphan_stop_scheduled'] ?? 0) > 0) {
            $out[] = "orphan Stop=1 scheduled: {$m['data_quality']['orphan_stop_scheduled']} future/today rows — run fix:orphan-scheduled-sessions (TD-016 / R20).";
        }
        return $out;
    }

    /** @return array{sessions:int, amount:float} */
    private function strandedSummary(?int $campusId): array
    {
        $rows = $this->strandedRows($campusId);

        return [
            'sessions' => (int) array_sum(array_column($rows, 'remaining')),
            'amount' => (float) array_sum(array_map(static fn (array $row): float => $row['remaining'] * $row['rate'], $rows)),
        ];
    }

    /** @return array{unpaid_bills:int, awaiting_confirmation_bills:int} the counts 帳務中心 shows (#6679) */
    private function billCounts(?int $campusId): array
    {
        $counts = app(TuitionListCounts::class)->forCampus($campusId !== null && $campusId > 0 ? $campusId : null);

        return ['unpaid_bills' => $counts['unpaid'], 'awaiting_confirmation_bills' => $counts['awaiting_confirmation']];
    }

    /**
     * #6612 One 14-day cohort for the counts and the drill-down. The ranking and limit apply
     * after grouping entitlements. Only the count of students is distinct across different plans.
     *
     * @return array{0: array{no_upcoming_students:int,dormant_prepaid_students:int,dormant_prepaid_recoverable_ntd:?int,reenroll_candidates:int}, 1: list<array<string,mixed>>}
     */
    private function retentionSnapshot(?int $campusId, int $limit): array
    {
        $q = DB::table('Student as s')
            ->join('StudentClass as sc', 'sc.StudentID', '=', 's.id')
            ->where(fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->where('s.enable', 1)
            ->whereNotExists(function ($e) {
                $e->select(DB::raw(1))->from('StudentClass as sc2')
                    ->join('ClassSession as cs', 'cs.StudentClassID', '=', 'sc2.ID')
                    ->whereColumn('sc2.StudentID', 's.id')
                    ->whereRaw(...AppClockSql::bind('cs.SessionDate BETWEEN :app_today AND DATE_ADD(:app_today, INTERVAL 14 DAY)'))
                    ->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')");
            });
        if ($campusId !== null && $campusId > 0) {
            $q->where('s.CampusID', $campusId);
        }

        $owners = (clone $q)->where('sc.ScheduleMode', 'count')->pluck('sc.StudentID', 'sc.ID')->all();
        $balances = app(LessonBalance::class)->forCourses(array_keys($owners));

        // Reapply student, campus and upcoming-lesson scope after the batch read, before returning any names.
        $courses = $q->leftJoin('course_packages as cp', function ($join) {
            $join->on('cp.id', '=', 'sc.PackageID')->on('cp.student_id', '=', 's.id')
                ->on('cp.campus_id', '=', 's.CampusID')->where('cp.billing_mode', CoursePackage::BILLING_MODE_SESSION);
        })->orderBy('sc.ID')->get([
            's.id as student_id', 's.name as student_name', 'sc.ID as id', 'sc.SubjectID as subject_id',
            'sc.ScheduleMode as mode', 'sc.Rate as rate', 'cp.id as plan_id', 'cp.enabled', 'cp.stop',
            'cp.rate as plan_rate', 'cp.rate_unit as plan_unit',
        ]);

        $students = $dormant = $excludeRenewal = $rows = [];
        $amount = 0.0;
        foreach ($courses as $course) {
            $id = (int) $course->id;
            $student = (int) $course->student_id;
            $students[$student] = true;
            $balance = $balances[$id] ?? null;
            $plan = $course->plan_id === null ? null : (int) $course->plan_id;
            // Missing is not zero. A closed plan, changed link or monthly contract cannot establish exhaustion.
            if ($course->mode !== 'count' || (int) ($owners[$id] ?? 0) !== $student
                || !isset($balance['remaining']) || $balance['package_id'] !== $plan
                || ($plan !== null && (!$course->enabled || $course->stop))) {
                $excludeRenewal[$student] = true;
                continue;
            }
            $remaining = $balance['remaining'];
            $key = $plan === null ? "course:$id" : "plan:$plan";
            if ($remaining > 0 && isset($rows[$key])) {
                $rows[$key]['subject_ids'][] = (int) $course->subject_id; // another subject on the same shared plan
            }
            if ($remaining <= 0 || isset($rows[$key])) {
                continue;
            }

            $dormant[$student] = true;
            // The plan owns the price. An hourly or missing price cannot value a lesson count.
            $rate = $plan === null ? (float) ($course->rate ?? 0)
                : ($course->plan_unit === 'session' && $course->plan_rate > 0 ? (float) $course->plan_rate : null);
            $value = $rate === null ? null : $remaining * $rate;
            $amount = $amount === null || $value === null ? null : $amount + $value;
            $rows[$key] = [
                'student_class_id' => $id,
                'student_id' => $student,
                'student_name' => (string) $course->student_name,
                'subject_id' => (int) $course->subject_id,
                'subject_ids' => [(int) $course->subject_id],
                'remaining_sessions' => $remaining,
                'approx_amount' => $value === null ? null : (int) round($value),
                'why' => '已付但近 14 天沒排課（休眠保留，不是資料出錯）',
                'next_step' => '連絡家長：恢復／續暫停／結案方向',
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['remaining_sessions'] <=> $a['remaining_sessions']
            ?: $a['student_class_id'] <=> $b['student_class_id']);

        return [[
            'no_upcoming_students' => count($students),
            'dormant_prepaid_students' => count($dormant),
            'dormant_prepaid_recoverable_ntd' => $amount === null ? null : (int) round($amount),
            'reenroll_candidates' => count(array_diff_key($students, $dormant, $excludeRenewal)),
        ], $this->withSubjectNames(array_slice($rows, 0, max(1, min(50, $limit))), $campusId)];
    }

    private function attendedWithoutLr(?int $campusId): int
    {
        $q = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->whereIn(DB::raw('LOWER(cs.Status)'), AttendanceStatus::requiresLogSessionStatuses())
            ->whereRaw(...AppClockSql::bind("CONCAT(cs.SessionDate, ' ', COALESCE(cs.StartTime, '00:00:00')) <= :app_now"))
            ->whereNotExists(function ($e) {
                $e->select(DB::raw(1))->from('LearningRecord as lr')
                    ->whereColumn('lr.ClassSessionID', 'cs.id')->whereNull('lr.VoidedAt');
            });
        if ($campusId !== null && $campusId > 0) {
            $q->join('Student as s', 's.id', '=', 'sc.StudentID')->where('s.CampusID', $campusId);
        }

        return (int) $q->count('cs.id');
    }

    /**
     * Remaining-session ledger mismatches for drill-down (no phone / email).
     *
     * @return list<array<string,mixed>>
     */
    public function divergentPeople(?int $campusId, int $limit = 20): array
    {
        $q = $this->divergentCourses($campusId)
            ->whereNotNull('s.id')
            ->where(fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->where('sc.SessionCount', '>', 0)
            ->orderByDesc('sc.RemainingSessions')
            ->limit(max(1, min(50, $limit)))
            ->select([
                'sc.ID as student_class_id',
                's.id as student_id',
                's.name as student_name',
                'sc.SubjectID as subject_id',
                'sc.RemainingSessions as remaining_sessions',
                'sc.SessionCount as session_count',
                'sc.UsedSessions as used_sessions',
                'sc.Rate as rate',
            ]);

        return $q->get()->map(function ($r) {
            $remaining = (int) $r->remaining_sessions;
            $expected = (int) $r->session_count - (int) $r->used_sessions;
            $rate = (float) ($r->rate ?? 0);

            return [
                'student_class_id' => (int) $r->student_class_id,
                'student_id' => (int) $r->student_id,
                'student_name' => (string) $r->student_name,
                'subject_id' => (int) $r->subject_id,
                'remaining_sessions' => $remaining,
                'approx_amount' => (int) round(abs($remaining - $expected) * $rate),
                'why' => "剩餘堂數 {$remaining}，與購買−已用（{$expected}）不一致",
                'next_step' => '到課程管理核對堂數；改帳需核准',
            ];
        })->all();
    }

    /**
     * Cross-contract duplicate session groups for drill-down (no phone / email).
     * Same groups the 重疊課程審核 page lists (in-app 657); `why` names the slot (in-app 658).
     *
     * @return list<array<string,mixed>>
     */
    public function duplicatePeople(?int $campusId, int $limit = 20): array
    {
        $groups = $this->duplicateGroups($campusId);
        usort($groups, fn ($a, $b) => [$b['date'], $b['hm']] <=> [$a['date'], $a['hm']]);
        // Per-student slot total before the payload cap, so a chip can say how many dates it hides.
        $slotTotals = array_count_values(array_map(fn ($g) => $g['student_id'], $groups));

        return array_map(function (array $g) use ($slotTotals) {
            $scIds = array_map(fn ($r) => (int) $r->StudentClassID, $g['rows']);

            return [
                'student_class_id' => min($scIds),
                'student_id' => $g['student_id'],
                'student_name' => $g['student_name'],
                'subject_id' => 0,
                'remaining_sessions' => (int) max(array_map(fn ($r) => (int) ($r->RemainingSessions ?? 0), $g['rows'])),
                'approx_amount' => 0,
                'why' => sprintf(
                    '%s %s 有 %d 門課重疊',
                    str_replace('-', '/', substr($g['date'], 0, 10)),
                    $g['hm'],
                    count(array_unique($scIds))
                ),
                'next_step' => '到重疊課程審核確認保留哪一側',
                'student_slot_total' => $slotTotals[$g['student_id']],
            ];
        }, array_slice($groups, 0, max(1, min(50, $limit))));
    }

    private function crossScDuplicate(?int $campusId): int
    {
        return count($this->duplicateGroups($campusId));
    }

    private function crossScDuplicateAttended(?int $campusId): int
    {
        return count(array_filter($this->duplicateGroups($campusId), fn (array $g) => count(array_unique(array_map(
            fn ($r) => (int) $r->StudentClassID,
            array_filter($g['rows'], fn ($r) => in_array(strtolower((string) $r->session_status), ['attended', 'completed'], true))
        ))) > 1));
    }

    /**
     * Count and chips share one grouped query per service call (cached per campus like
     * StrandedBalances).
     *
     * @return list<array{student_id:int,student_name:string,date:string,hm:string,rows:list<\stdClass>}>
     */
    private function duplicateGroups(?int $campusId): array
    {
        $key = ($campusId !== null && $campusId > 0) ? (string) $campusId : 'all';

        return $this->duplicateGroupsByCampus[$key]
            ??= app(DuplicateSessionGroups::class)->groups($key === 'all' ? [] : [(int) $campusId]);
    }

    /** Future/today scheduled rows on the same student+date+start across 2+ StudentClass. */
    private function scheduledCrossSc(?int $campusId): int
    {
        $campusFilter = ($campusId !== null && $campusId > 0)
            ? ' AND s.CampusID = ' . (int) $campusId
            : '';

        [$sql, $bindings] = AppClockSql::bind('(
            SELECT 1 FROM ClassSession cs
            JOIN StudentClass sc ON sc.ID = cs.StudentClassID
            JOIN Student s ON s.id = sc.StudentID
            WHERE LOWER(cs.Status) = \'scheduled\'
              AND cs.SessionDate >= :app_today
            ' . $campusFilter . '
            GROUP BY sc.StudentID, cs.SessionDate, SUBSTRING(cs.StartTime,1,5)
            HAVING COUNT(DISTINCT cs.StudentClassID) > 1
        ) d');

        return (int) DB::query()->fromRaw($sql, $bindings)->count();
    }

    /** Stop=1 courses that still have today/future scheduled sessions (TD-016 orphans). */
    private function orphanStopScheduled(?int $campusId): int
    {
        $q = DB::table('ClassSession as cs')
            ->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
            ->where('sc.Stop', 1)
            ->whereRaw("LOWER(cs.Status) = 'scheduled'")
            ->where('cs.SessionDate', '>=', now()->toDateString())
            ->whereRaw('NOT ' . \App\Models\StudentClass::isClosedMakeupSessionSql('sc', 'cs'));
        if ($campusId !== null && $campusId > 0) {
            $q->join('Student as s', 's.id', '=', 'sc.StudentID')->where('s.CampusID', $campusId);
        }

        return (int) $q->count('cs.id');
    }

    /**
     * Lesson-count courses whose stored remaining is not bought minus used: one rule for the count and the list.
     * #6612: a course whose balance LessonBalance takes from its shared plan is left out. Its own column holds the plan's
     * remaining, which differs from its own bought minus used as soon as another subject uses a lesson.
     */
    private function divergentCourses(?int $campusId): Builder
    {
        $q = DB::table('StudentClass as sc')
            ->leftJoin('Student as s', 's.id', '=', 'sc.StudentID')
            ->where('sc.ScheduleMode', 'count')
            ->whereNotNull('sc.SessionCount')->whereNotNull('sc.RemainingSessions')->whereNotNull('sc.UsedSessions')
            ->whereRaw('sc.RemainingSessions <> (sc.SessionCount - sc.UsedSessions)');
        if ($campusId !== null && $campusId > 0) {
            $q->where('s.CampusID', $campusId);
        }
        $linked = (clone $q)->where('sc.PackageID', '>', 0)->pluck('sc.ID')->all();
        $onPlan = array_filter(app(LessonBalance::class)->forCourses($linked), static fn (array $balance): bool => $balance['package_id'] !== null);

        return $q->whereNotIn('sc.ID', array_keys($onPlan));
    }

    /**
     * @return array{total:int, reviewable:int, reviewable_sessions:int, active_legacy_baseline:int, inactive_history:int}
     */
    private function remainingDivergence(?int $campusId): array
    {
        $row = $this->divergentCourses($campusId)
            ->selectRaw('COUNT(sc.ID) AS total')
            ->selectRaw('COALESCE(SUM(CASE WHEN (sc.Stop = 0 OR sc.Stop IS NULL) AND sc.SessionCount > 0 THEN 1 ELSE 0 END), 0) AS reviewable')
            ->selectRaw('COALESCE(SUM(CASE WHEN (sc.Stop = 0 OR sc.Stop IS NULL) AND sc.SessionCount > 0 THEN ABS((sc.SessionCount - sc.UsedSessions) - sc.RemainingSessions) ELSE 0 END), 0) AS reviewable_sessions')
            ->selectRaw('COALESCE(SUM(CASE WHEN (sc.Stop = 0 OR sc.Stop IS NULL) AND sc.SessionCount <= 0 THEN 1 ELSE 0 END), 0) AS active_legacy_baseline')
            ->selectRaw('COALESCE(SUM(CASE WHEN sc.Stop <> 0 THEN 1 ELSE 0 END), 0) AS inactive_history')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'reviewable' => (int) ($row->reviewable ?? 0),
            'reviewable_sessions' => (int) round((float) ($row->reviewable_sessions ?? 0)),
            'active_legacy_baseline' => (int) ($row->active_legacy_baseline ?? 0),
            'inactive_history' => (int) ($row->inactive_history ?? 0),
        ];
    }

    private function sessionsNext7d(?int $campusId): int
    {
        $q = DB::table('ClassSession as cs')
            ->whereRaw(...AppClockSql::bind('cs.SessionDate BETWEEN :app_today AND DATE_ADD(:app_today, INTERVAL 7 DAY)'))
            ->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')");
        if ($campusId !== null && $campusId > 0) {
            $q->join('StudentClass as sc', 'sc.ID', '=', 'cs.StudentClassID')
                ->join('Student as s', 's.id', '=', 'sc.StudentID')
                ->where('s.CampusID', $campusId);
        }

        return (int) $q->count('cs.id');
    }
}
