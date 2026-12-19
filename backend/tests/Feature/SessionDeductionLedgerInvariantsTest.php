<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\SessionDeductionLedger;
use App\Services\SessionDeductionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\HourlyCourseFixture;
use Tests\TestCase;

/**
 * #4991 (B5 ledger): seeded property test over the REAL SessionDeductionService.
 * Invariants for EVERY random sequence of deduct / reverse (whole or partial minutes) on one count-mode course:
 *  I1 a deduct followed by its reverse returns the counters (Used, Remaining, RemainingMinutes) to the exact prior values;
 *  I2 per lesson, deducts minus reverses is always 0 or 1 (a retry never double-debits);
 *  I3 after every lesson is reversed, the counters equal the starting counters.
 * Re-run one case: --filter 'seed_<n>'. Change the corpus: LEDGER_INVARIANT_SEED=<n>.
 */
class SessionDeductionLedgerInvariantsTest extends TestCase
{
    use RefreshDatabase;
    use HourlyCourseFixture;

    private const CASES = 200;

    public static function seeds(): iterable
    {
        $base = (int) (getenv('LEDGER_INVARIANT_SEED') ?: 20261218);
        for ($i = 0; $i < self::CASES; $i++) {
            yield 'seed_' . ($base + $i) => [$base + $i];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider("seeds")]
    public function test_deduct_and_reverse_keep_the_balance_exact(int $seed): void
    {
        mt_srand($seed);
        [, $course] = $this->makeDirectorAndCourse(['SessionCount' => 8, 'SessionDuration' => 120]);
        $ids = [];
        for ($i = 0; $i < 6; $i++) {
            $ids[] = ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => now()->subDays(10 - $i)->toDateString(),
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => 'scheduled',
            ])->id;
        }
        $snap = function () use ($course): array {
            SessionDeductionService::recomputeCounters($course->ID);
            $c = $course->fresh();

            return [(int) $c->UsedSessions, (int) $c->RemainingSessions, (int) $c->RemainingMinutes];
        };
        $start = $snap();
        $net = array_fill_keys($ids, 0);
        $mins = array_fill_keys($ids, 0); // minutes currently deducted per lesson, by the test's own bookkeeping
        $everPartial = false;
        $ops = [];
        $fail = function (string $why) use (&$ops, $seed): void { $this->fail("seed=$seed $why; ops=" . implode(' ', $ops)); };

        for ($step = 0; $step < 12; $step++) {
            $id = $ids[mt_rand(0, count($ids) - 1)];
            $minutes = mt_rand(0, 2) === 0 ? mt_rand(1, 180) : null; // null = whole lesson
            if (mt_rand(0, 1) === 0) {
                $before = $snap();
                $did = SessionDeductionService::deductForSession($course->ID, $id, 'attendance', null, null, $minutes);
                $ops[] = "D$id" . ($minutes ? "/$minutes" : '');
                $did === ($net[$id] === 0) || $fail("deduct on lesson $id returned " . var_export($did, true) . " with net {$net[$id]}");
                $net[$id] = 1;
                if ($did) {
                    $mins[$id] = $minutes ?? 120;
                    $everPartial = $everPartial || $mins[$id] !== 120;
                }
                if ($did && mt_rand(0, 1) === 0) { // half stay deducted, so later steps meet an already-deducted lesson
                    SessionDeductionService::reverseForSession($course->ID, $id, 'retro_leave');
                    $net[$id] = $mins[$id] = 0;
                    $ops[] = "R$id(undo)";
                    $snap() === $before || $fail('I1 undo not exact: before=' . json_encode($before) . ' after=' . json_encode($snap()));
                }
            } else {
                SessionDeductionService::reverseForSession($course->ID, $id, 'retro_leave');
                $ops[] = "R$id";
                $net[$id] = $mins[$id] = 0;
            }
            foreach ($ids as $lid) {
                $n = (int) SessionDeductionLedger::where('student_class_id', $course->ID)->where('class_session_id', $lid)
                    ->selectRaw("COALESCE(SUM(CASE WHEN event_type='deduct' THEN 1 ELSE -1 END),0) n")->value('n');
                $n === $net[$lid] || $fail("I2 lesson $lid ledger net=$n, expected {$net[$lid]}");
            }
            // I4: the counters are checked against the test's own model, not against another reading of the same code.
            // Whole lessons count one each; once a part-lesson deduction exists, minutes decide (120 a lesson, half rounds up).
            [$used, $left, $leftMinutes] = $snap();
            $wantLeftMinutes = 960 - min(960, array_sum($mins));
            $wantLeft = $everPartial ? intdiv(2 * $wantLeftMinutes + 120, 240) : 8 - array_sum($net);
            ($left === $wantLeft && $used === 8 - $wantLeft && $leftMinutes === $wantLeftMinutes)
                || $fail("I4 counters used=$used left=$left minutes=$leftMinutes, expected left=$wantLeft minutes=$wantLeftMinutes");
        }
        foreach ($ids as $id) {
            SessionDeductionService::reverseForSession($course->ID, $id, 'retro_leave');
        }
        $snap() === $start || $fail('I3 not back to start: start=' . json_encode($start) . ' end=' . json_encode($snap()));
        mt_srand(); // do not leak the fixed seed into later tests
        $this->addToAssertionCount(1);
    }
}
