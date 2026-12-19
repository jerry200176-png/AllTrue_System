<?php

namespace App\Console\Commands;

use App\Models\PaymentReport;
use App\Models\SecurityAuditEvent;
use App\Models\StudentClass;
use App\Services\StudentClassActivity;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * #6187 (Founder 2026-12-11, option A): a count-mode course with no lessons left, fully paid, and no lesson in the
 * last 30 days (none ahead either) closes itself as 「已完課」. The 30 days keep the renewal reminder up first.
 * 「Finished」 is the course list's own verdict (StudentClassActivity): settled per the bills, and lessons recounted, not the
 * stored counters. Left open too: a payment report waiting for 確認入帳, a lesson nobody marked, a course a person reopened.
 * The preview counts every payment basis; a real run closes only the bill-paid ones (Founder 2026-12-19).
 * Trials and never-used rows are left alone. Shared plans are never closed one member at a time (same rule as the manual close). Undo: a super admin reopens; directors renew with 續課.
 */
class AutoCloseFinishedCourses extends Command
{
    protected $signature = 'courses:auto-close-finished {--dry-run : List what would close, change nothing}';

    protected $description = 'Close fully used, fully paid count-mode courses idle for 30 days';

    public const IDLE_DAYS = 30;

    /** A real run closes at most this many, lowest ID first, so a wrong rule shows up small. The preview is not capped. */
    public const MAX_PER_RUN = 50;

    public function handle(StudentClassActivity $activity): int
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
                ->where(fn ($s) => $s->whereNull('cs.Status')->orWhere('cs.Status', '!=', 'cancelled'))
                ->where(fn ($s) => $s->where('cs.SessionDate', '>', $cutoff)->orWhereNull('cs.Status')->orWhere('cs.Status', 'scheduled')))
            ->orderBy('ID')
            ->pluck('ID');

        $closed = [];
        $failed = 0;
        foreach ($ids as $id) {
            if (!$this->option('dry-run') && count($closed) >= self::MAX_PER_RUN) {
                break;
            }
            try {
                $basis = $this->closeOne((int) $id, $activity);
                if ($basis !== null) {
                    $closed[(int) $id] = $basis;
                }
            } catch (\Throwable $e) {
                $failed++;   // one bad legacy row must not stop the rest
                report($e);
            }
        }

        $preview = '';
        if ($this->option('dry-run')) {
            $counts = array_count_values($closed);
            $preview = sprintf(' dry_run=1 zero_fee=%d legacy_flag=%d invoice=%d other=%d',
                $counts['zero_fee'] ?? 0, $counts['legacy_flag'] ?? 0, $counts['invoice'] ?? 0, $counts['other'] ?? 0);
        }
        $this->line(sprintf('closed=%d checked=%d failed=%d%s ids=%s', count($closed), count($ids), $failed,
            $preview, implode(',', array_keys($closed))));

        return self::SUCCESS;
    }

    private function closeOne(int $id, StudentClassActivity $activity): ?string
    {
        return DB::transaction(function () use ($id, $activity): ?string {
            $sc = StudentClass::query()->whereKey($id)->lockForUpdate()->first();
            if (!$sc || (int) $sc->Stop !== 0 || (int) $sc->RemainingSessions > 0 || $sc->isPartOfPackage()
                || (string) ($sc->closed_reason ?? '') !== '') {
                return null;
            }
            $basis = $activity->completedPaymentBasis($sc);
            if ($basis === null
                || PaymentReport::query()->where('StudentClassID', $id)->where('status', 'pending')->exists()
                || DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')
                    ->where('subject_ref', SecurityAuditEvent::ref('student_class', $id))->exists()) {
                return null;
            }
            if ($this->option('dry-run')) {
                return $basis;
            }
            // FSD-2026-12-19-BATCH item 2: only a course whose bills are fully paid closes itself.
            // Zero price, the old 已繳 flag alone, and anything else stay open for a person.
            // A zero course fee settled by a full-discount bill also reads as bill-paid; it is still a zero-price course.
            if ($basis !== 'invoice' || (float) $sc->Charge <= 0) {
                return null;
            }
            $sc->Stop = 1;
            $sc->closed_reason = 'completed';
            $sc->save();
            SecurityAuditEvent::append('student_class.closed', 'success', [
                'actor_type' => 'system', 'actor_id' => null,
                'subject_type' => 'student_class', 'subject_id' => (int) $id,
                'campus_id' => (int) (optional($sc->student)->CampusID ?: 0) ?: null,
            ], ['reason_code' => 'completed']);
            return $basis;
        });
    }
}
