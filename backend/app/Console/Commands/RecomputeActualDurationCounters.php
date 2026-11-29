<?php

namespace App\Console\Commands;

use App\Models\StudentClass;
use App\Services\Scheduling\DeductionBasis;
use App\Services\SessionDeductionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * #3984 item 1: turning the actual-duration gate off changes the deduction rule but writes nothing, so persisted
 * counters keep their minute-based values until the next attendance. After `disable_backend`, the Founder runs this
 * to recount every `deduction_basis=actual_duration` course through SessionDeductionService::recomputeCounters().
 *
 * Dry run by default: each course is recounted inside a transaction that is rolled back, and only ids and counters
 * are printed. `--apply` commits. `--campus` limits the scope to students of those campuses (none = every campus).
 */
class RecomputeActualDurationCounters extends Command
{
    protected $signature = 'sessions:recompute-actual-duration
        {--campus=* : Campus ids (student campus); omit for every campus}
        {--dry-run : Print before/after counters without writing (the default)}
        {--apply : Write the recomputed counters}';

    protected $description = 'Recount actual-duration courses after the actual-duration gate changes (dry run unless --apply)';

    public function handle(): int
    {
        $campuses = array_values(array_filter(array_map('intval', (array) $this->option('campus')), fn (int $id) => $id > 0));
        if ($this->option('campus') !== [] && $campuses === []) {
            $this->error('--campus takes positive campus ids');

            return self::INVALID;
        }
        $apply = (bool) $this->option('apply') && !$this->option('dry-run');

        $ids = StudentClass::query()
            ->where('deduction_basis', DeductionBasis::ACTUAL_DURATION)
            ->when($campuses !== [], fn ($q) => $q->whereHas('student', fn ($s) => $s->whereIn('CampusID', $campuses)))
            ->orderBy('ID')
            ->pluck('ID')
            ->map(fn ($id) => (int) $id)
            ->all();

        $changed = 0;
        foreach ($ids as $id) {
            $before = $this->counters($id);
            if ($apply) {
                SessionDeductionService::recomputeCounters($id);
                $after = $this->counters($id);
            } else {
                DB::beginTransaction();
                try {
                    SessionDeductionService::recomputeCounters($id);
                    $after = $this->counters($id);
                } finally {
                    DB::rollBack();
                }
            }
            $changed += $before === $after ? 0 : 1;
            $this->line(sprintf('course %d used %s->%s remaining %s->%s remaining_minutes %s->%s',
                $id, $before[0], $after[0], $before[1], $after[1], $before[2], $after[2]));
        }
        $this->info(sprintf('%s: %d actual-duration course(s), %d with changed counters', $apply ? 'applied' : 'dry run', count($ids), $changed));

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string, 2: string} UsedSessions, RemainingSessions, RemainingMinutes as stored */
    private function counters(int $id): array
    {
        $row = DB::table('StudentClass')->where('ID', $id)->first(['UsedSessions', 'RemainingSessions', 'RemainingMinutes']);

        return [(string) ($row->UsedSessions ?? ''), (string) ($row->RemainingSessions ?? ''), (string) ($row->RemainingMinutes ?? '')];
    }
}
