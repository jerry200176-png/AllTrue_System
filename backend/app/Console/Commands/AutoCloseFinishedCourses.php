<?php

namespace App\Console\Commands;

use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\Billing\ContractRenewal;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #6187 (Founder 2026-12-11, option A): a count-mode course with no lessons left, fully paid, and no lesson in the
 * last 30 days (none ahead either) closes itself as 「已完課」. The 30 days keep the renewal reminder up first.
 * Trials and never-used rows are left alone. Shared plans are never closed one member at a time (same rule as the manual close). Undo: a super admin reopens; directors renew with 續課.
 */
class AutoCloseFinishedCourses extends Command
{
    protected $signature = 'courses:auto-close-finished {--dry-run : List what would close, change nothing}';

    protected $description = 'Close fully used, fully paid count-mode courses idle for 30 days';

    public const IDLE_DAYS = 30;

    public function handle(ContractRenewal $renewal): int
    {
        $cutoff = Carbon::today()->subDays(self::IDLE_DAYS)->toDateString();
        $ids = StudentClass::query()
            ->where('Stop', 0)
            ->where('ScheduleMode', 'count')
            ->where('RemainingSessions', '<=', 0)
            // RemainingSessions alone can read 0 while lessons remain (tutoring SessionCount=0, stale or rounded counters).
            ->where('SessionCount', '>', 0)
            ->whereColumn('UsedSessions', '>=', 'SessionCount')
            ->whereRaw('COALESCE(RemainingMinutes, 0) <= 0')
            ->where(fn ($q) => $q->whereNull('closed_reason')->orWhere('closed_reason', ''))
            ->where(fn ($q) => $q->whereNull('ClassType')->orWhere('ClassType', '!=', 'trial'))
            ->where(fn ($q) => $q->whereNull('PackageID')->orWhere('PackageID', 0))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('ClassSession as cs')
                ->whereColumn('cs.StudentClassID', 'StudentClass.ID')
                ->where('cs.SessionDate', '>', $cutoff)
                ->where(fn ($s) => $s->whereNull('cs.Status')->orWhere('cs.Status', '!=', 'cancelled')))
            ->orderBy('ID')
            ->pluck('ID');

        $closed = [];
        $failed = 0;
        foreach ($ids as $id) {
            try {
                $this->closeOne((int) $id, $renewal, $closed);
            } catch (\Throwable $e) {
                $failed++;   // one bad legacy row must not stop the rest
                report($e);
            }
        }

        $this->line(sprintf('closed=%d checked=%d failed=%d%s ids=%s', count($closed), count($ids), $failed,
            $this->option('dry-run') ? ' dry_run=1' : '', implode(',', $closed)));

        return self::SUCCESS;
    }

    /** @param list<int> $closed */
    private function closeOne(int $id, ContractRenewal $renewal, array &$closed): void
    {
        DB::transaction(function () use ($id, $renewal, &$closed) {
            $sc = StudentClass::query()->whereKey($id)->lockForUpdate()->first();
            if (!$sc || (int) $sc->Stop !== 0 || (int) $sc->RemainingSessions > 0 || $sc->isPartOfPackage()
                || (string) ($sc->closed_reason ?? '') !== ''
                || $renewal->courseNeedsPaymentReconciliation($sc)) {
                return;
            }
            if ($this->option('dry-run')) {
                $closed[] = $id;
                return;
            }
            $sc->Stop = 1;
            $sc->closed_reason = 'completed';
            $sc->save();
            SecurityAuditEvent::append('student_class.closed', 'success', [
                'actor_type' => 'system', 'actor_id' => null,
                'subject_type' => 'student_class', 'subject_id' => (int) $id,
                'campus_id' => (int) (optional($sc->student)->CampusID ?: 0) ?: null,
            ], ['reason_code' => 'completed']);
            $closed[] = $id;
        });
    }
}
