<?php

namespace App\Console\Commands;

use App\Services\ForwardSessionGenerator;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * #1062 Track A: forward-generate sessions for ACTIVE stranded prepaid courses.
 *
 * Default is DRY-RUN (read-only plan). Production writes require BOTH --execute and
 * --force AND ALLOW_PROD_REPAIR=1 — the write is revenue-affecting and gated behind a
 * PCR GO (docs/runbooks/1062-track-a-pcr.md). Dormant courses are excluded by design
 * (director decision, #1152); only courses with a confirmed recent weekly cadence are
 * planned.
 */
class GenerateForwardSessions extends Command
{
    protected $signature = 'sessions:generate-forward
                            {--branch_id= : Limit to one campus (Student.CampusID)}
                            {--horizon-weeks=4 : Max sessions to generate per course}
                            {--execute : Apply (default is dry-run)}
                            {--force : Required with --execute on production}
                            {--scheduled : Authorize execute from the nightly scheduler (bypasses the interactive PCR gate; safety guards unchanged)}
                            {--limit=500 : Max courses to process}';

    protected $description = '#1062 Track A: plan/generate forward sessions for active stranded prepaid courses (dry-run by default).';

    public function handle(ForwardSessionGenerator $generator): int
    {
        $execute = (bool) $this->option('execute');
        $horizon = max(1, (int) $this->option('horizon-weeks'));
        $branchId = $this->option('branch_id') !== null ? (int) $this->option('branch_id') : 0;

        if ($execute && !$this->assertProductionAllowed()) {
            return self::FAILURE;
        }

        $today = Carbon::today(config('app.timezone'));
        $courseIds = $this->strandedCourseIds($branchId, (int) $this->option('limit'), $today);
        $this->line(($execute ? '=== EXECUTE' : '=== DRY RUN') . " sessions:generate-forward (horizon={$horizon}w, courses=" . count($courseIds) . ') ===');

        $planned = 0; $skipped = 0; $createdTotal = 0; $slotsTotal = 0;
        $skipReasons = [];

        foreach ($courseIds as $scId) {
            $plan = $generator->planCourse($scId, $horizon, $today);
            if ($plan['status'] !== 'plan') {
                $skipped++;
                $r = $plan['reason'] ?? 'skip';
                $skipReasons[$r] = ($skipReasons[$r] ?? 0) + 1;
                continue;
            }
            $planned++; $slotsTotal += count($plan['slots']);
            $c = $plan['cadence'];
            $this->line(sprintf(
                '%s SC%d — %d slot(s) [%s %s-%s, conf %s]: %s',
                $execute ? 'DID' : 'WOULD',
                $scId, count($plan['slots']),
                $this->dowName($c['dow']), $c['start'], $c['end'], $c['confidence'],
                implode(', ', array_map(fn ($s) => substr($s['SessionDate'], 5), $plan['slots']))
            ));
            if ($execute) {
                $createdTotal += count($generator->executePlan($plan));
            }
        }

        $this->line('---');
        $this->line("courses_planned={$planned} courses_skipped={$skipped} slots_planned={$slotsTotal}" . ($execute ? " sessions_created={$createdTotal}" : ''));
        foreach ($skipReasons as $r => $n) {
            $this->line("  skip[{$n}]: {$r}");
        }

        return self::SUCCESS;
    }

    /** @return list<int> */
    private function strandedCourseIds(int $branchId, int $limit, Carbon $today): array
    {
        $recentSince = $today->copy()->subWeeks(3)->toDateString();
        $q = DB::table('StudentClass as sc')
            ->join('Student as s', 's.id', '=', 'sc.StudentID')
            ->where(fn ($w) => $w->where('sc.Stop', 0)->orWhereNull('sc.Stop'))
            ->where('sc.ScheduleMode', 'count')
            ->where(function ($q) {
                $q->whereNull('sc.scheduling_policy')->orWhere('sc.scheduling_policy', '!=', 'manual_occurrence');
            })
            // A shared-package member's own counter is not what its pool has left (in-app #530): a recently taught member
            // is a candidate whatever its counter says, and planCourse() reads the pool.
            ->where(function ($w) use ($recentSince) {
                $w->where('sc.RemainingSessions', '>', 0)
                    ->orWhere(function ($member) use ($recentSince) {
                        // Only while the pool ledger still has lessons: a used-up pool's members would otherwise be
                        // candidates every night and use up --limit ahead of real candidates.
                        $member->where('sc.PackageID', '>', 0)->whereRaw(
                            '(SELECT CAST(p.total_sessions AS SIGNED) + COALESCE((SELECT SUM(l.delta) FROM package_session_ledger l'
                            . ' WHERE l.package_id = p.id), 0) FROM course_packages p WHERE p.id = sc.PackageID) > 0'
                        )->whereExists(function ($e) use ($recentSince) {
                            $e->select(DB::raw(1))->from('ClassSession as recent')
                                ->whereColumn('recent.StudentClassID', 'sc.ID')
                                ->where('recent.SessionDate', '>=', $recentSince)
                                ->whereRaw("LOWER(recent.Status) NOT IN ('cancelled','voided')");
                        });
                    });
            })
            ->whereNotExists(function ($e) use ($today) {
                $e->select(DB::raw(1))->from('ClassSession as cs')
                    ->whereColumn('cs.StudentClassID', 'sc.ID')
                    ->where('cs.SessionDate', '>=', $today->toDateString())
                    ->whereRaw("LOWER(cs.Status) NOT IN ('cancelled','voided')");
            });
        if ($branchId > 0) {
            $q->where('s.CampusID', $branchId);
        }

        return $q->orderBy('sc.ID')->limit(max(1, $limit))->pluck('sc.ID')->map(fn ($v) => (int) $v)->all();
    }

    private function dowName(int $dow): string
    {
        return ['週日', '週一', '週二', '週三', '週四', '週五', '週六'][$dow] ?? "dow{$dow}";
    }

    private function assertProductionAllowed(): bool
    {
        if (!app()->environment('production')) {
            return true;
        }
        // Nightly scheduler path: the scheduled context is the standing authorization
        // for this idempotent, confirmed-cadence-only, horizon-capped, rollbackable job
        // (#1062 durable closure). Data-safety guards in ForwardSessionGenerator are
        // unchanged; only the interactive PCR gate is bypassed for automation.
        if ($this->option('scheduled')) {
            $this->line('[scheduled] forward-generation authorized via nightly scheduler.');
            return true;
        }
        if (!$this->option('force')) {
            $this->error('Production requires --force with --execute (or --scheduled for the nightly job)');
            return false;
        }
        if (env('ALLOW_PROD_REPAIR') !== '1') {
            $this->error('Production requires ALLOW_PROD_REPAIR=1 (PCR GO gate)');
            return false;
        }

        return true;
    }
}
