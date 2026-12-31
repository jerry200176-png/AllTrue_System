<?php

namespace App\Console;

use App\Support\SchedulerEvidence;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Log;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        // R68: schedule:list proves only registration. Every production task keeps
        // a private per-run output file plus PII-free completion evidence that
        // Pi Health can verify after the overnight cycle.
        SchedulerEvidence::ensureDirectories();

        // POP is the sole production data-operation executor. The Pi's existing
        // host cron drives this local command; no GitHub runner or SSH hop is used.
        $schedule->command('pop:execute-approved')
            ->everyMinute()
            // Claims are serialized by PopOperationService's MySQL named lock.
            // A file-cache mutex can be owned by FPM and block the cron user.
            ->timezone(SchedulerEvidence::TIMEZONE)
            ->sendOutputTo(SchedulerEvidence::executorOutputPath())
            ->onSuccess(static function (): void {
                SchedulerEvidence::recordExecutorCompletion('succeeded');
            })
            ->onFailure(static function (): void {
                SchedulerEvidence::recordExecutorCompletion('failed');
            });

        // #6224: teacher-stage leave cases that need the director (flag off = no rows to look at).
        $schedule->command('leave:escalate')->everyFifteenMinutes()->withoutOverlapping(10)
            ->timezone(SchedulerEvidence::TIMEZONE);

        $this->scheduleObservedCommand($schedule, 'teacher-signin-close-orphans');
        // Founder 2026-12-06: monthly 預估 bills whose month has ended become the formal bill (before the 02:00 reconcile reads them).
        $this->scheduleObservedCommand($schedule, 'monthly-estimate-finalize');
        $this->scheduleObservedCommand($schedule, 'reconcile-nightly');
        $this->scheduleObservedCommand($schedule, 'student-signin-close-orphans');
        $this->scheduleObservedCommand($schedule, 'rfid-prune-pending');
        // #889 資料保存期限 (Founder 2026-11-17): login history, reset requests, binding attempts, deleted chat.
        $this->scheduleObservedCommand($schedule, 'privacy-prune-logs');
        $this->scheduleObservedCommand($schedule, 'learning-records-drift-check');
        // tuition:send-reminders 目前不自動執行，需手動呼叫或按需開啟
        // $schedule->command('tuition:send-reminders')->dailyAt('08:00');
        // #1062 revenue-integrity guard: surface prepaid courses with remaining
        // sessions but no upcoming class so stranded paid sessions never go
        // unnoticed (read-only; logs to the scheduler output).
        $this->scheduleObservedCommand($schedule, 'sessions-audit-stranded');
        // #1078 evaluation-integrity guard: create missing pending LearningRecords for
        // past attended sessions so teachers can always submit 評量 (idempotent; previously
        // only created lazily via ensure-past, leaving 1,274 sessions without a record).
        // #1080 bug-termination gate: re-run every recurring bug's reproduction query so a
        // FIXED bug that regresses is caught automatically (non-zero exit) and open
        // divergences (#1062/#957/#964) are measured nightly — "production state vs bug state".
        // #1062 Track A durable closure: forward-generate the next sessions for ACTIVE
        // prepaid (count-mode) courses with a confirmed weekly cadence, so active students'
        // prepaid sessions never strand off the calendar again. Idempotent, confirmed-cadence
        // only, 4-week capped, rollbackable (Note-tagged scheduled rows). Dormant courses are
        // excluded (director decision, #1152). Runs after the stranded audit (03:40).
        $this->scheduleObservedCommand($schedule, 'sessions-generate-forward');
        $this->scheduleObservedCommand($schedule, 'learning-records-backfill-missing');
        // #170 self-healing guard: void any live LearningRecord/StudentSignIn still sitting on a
        // leave/leave_adjusted session. voidLiveArtifactsForLeave() only guards leave-transition
        // code paths going forward; this sweep clears rows a pre-fix call (or any future code
        // path nobody has found yet) already left in a bad state, so bugs:verify-reproductions'
        // leave_session_with_live_learning_record condition self-heals instead of requiring a
        // manual data repair every time it's caught. Runs before the 04:00 verify gate.
        $this->scheduleObservedCommand($schedule, 'learning-records-void-stale-leave');
        $this->scheduleObservedCommand($schedule, 'bugs-verify-reproductions');
        // AI-native ops (docs/POLICY_AI_NATIVE_ROADMAP.md phase 0): read-only daily business
        // digest — revenue at risk, retention risk, data-quality anomalies, forward
        // coverage — logged each morning so business health is quantified, not discovered.
        $this->scheduleObservedCommand($schedule, 'ops-business-digest');
        // #5776 Phase 5: nightly read-only cross-campus teaching integrity audit (4 invariants).
        $this->scheduleObservedCommand($schedule, 'teaching-campus-audit');
        // ADR-004 Phase 1-3: nightly orphan binding cleanup — remove bindings for
        // deleted/disabled students, report students with >3 LINE user bindings.
        $this->scheduleObservedCommand($schedule, 'bindings-cleanup-orphans');
        // #6165: blank 段考 dates of the current term filled from the reference table (insert-only, campus by campus).
        $this->scheduleObservedCommand($schedule, 'exam-periods-fill-reference');
        // #6187 (Founder 2026-12-11): finished, paid count-mode courses idle 30 days close themselves.
        // Live since 2026-12-19: bill-paid only, at most 50 a night (AutoCloseFinishedCourses::MAX_PER_RUN).
        $this->scheduleObservedCommand($schedule, 'courses-auto-close-finished');
        $this->scheduleObservedCommand($schedule, 'grade-promotion-scheduled-preview');
        $this->scheduleObservedCommand($schedule, 'bugs-reporter-timeout')
            ->environments(['production'])
            ->withoutOverlapping(60);

        // Seat-fill proposals: read-only, registered only once the owner switches it on (config/seat_fill.php).
        if (config('seat_fill.enabled') === true) {
            $schedule->command('seat-fill:plan --json')->dailyAt('05:00')->timezone(SchedulerEvidence::TIMEZONE)
                ->withoutOverlapping(60)->sendOutputTo(storage_path('logs/seat-fill-plan.json'));
        }
    }

    private function scheduleObservedCommand(Schedule $schedule, string $job): Event
    {
        $definition = SchedulerEvidence::jobs()[$job];
        return $schedule->command($definition['command'])
            ->dailyAt($definition['time'])
            ->timezone(SchedulerEvidence::TIMEZONE)
            ->sendOutputTo(SchedulerEvidence::outputPath($job))
            ->onSuccess(static function () use ($job): void {
                SchedulerEvidence::recordCompletion($job, 'success');
            })
            ->onFailure(static function () use ($job): void {
                try {
                    SchedulerEvidence::recordCompletion($job, 'failure');
                } catch (\Throwable $exception) {
                    Log::critical('scheduler_evidence_write_failed', ['job' => $job, 'error' => $exception->getMessage()]);
                }
            });
    }

    protected function commands(): void
    {
        $this->load(__DIR__ . '/Commands');
    }
}
