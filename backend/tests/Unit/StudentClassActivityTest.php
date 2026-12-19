<?php

namespace Tests\Unit;

use App\Models\StudentClass;
use App\Services\StudentClassActivity;
use Tests\TestCase;

/** in-app #427: the one 進行中／歷史 verdict behind the course list, the duplicate prompt and the create guard. */
class StudentClassActivityTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: int, 2: ?string, 3: ?string, 4: bool}> */
    public static function cases(): array
    {
        return [
            'open count course' => [[], 5, 'unpaid', null, true],
            'finished: used up and paid' => [[], 0, 'paid', 'completed', false],
            'finished free trial' => [['ClassType' => 'trial'], 0, 'free', 'completed', false],
            'used up but still owed' => [[], 0, 'unpaid', null, true],
            'paid, partial minutes left (rounds to 0 lessons)' => [['RemainingMinutes' => 30], 0, 'paid', null, true],
            'paid, explicit zero minutes' => [['RemainingMinutes' => 0], 0, 'paid', 'completed', false],
            'paid, stale whole-lesson minutes after self-heal' => [['RemainingMinutes' => 60, 'SessionDuration' => 60], 0, 'paid', 'completed', false],
            'used up, verdict pending review' => [[], 0, 'review_required', null, true],
            'closed: settled_pending' => [['closed_reason' => 'settled_pending'], 2, 'unpaid', 'settled_pending', false],
            'closed: waived' => [['closed_reason' => 'waived'], 3, 'paid', 'waived', false],
            'closed: converted trial, Stop never set' => [['closed_reason' => 'converted_trial'], 1, 'free', 'converted_trial', false],
            'closed: amended contract, stopped stays listed' => [['closed_reason' => 'contract_amended', 'Stop' => 1], 0, 'unpaid', null, false],
            'stopped (paused)' => [['Stop' => 1], 4, 'unpaid', null, false],
            'stopped and finished' => [['Stop' => 1], 0, 'paid', 'completed', false],
            'monthly running' => [['ScheduleMode' => 'date'], 0, 'paid', null, true],
            // #6456: a monthly stop without a reason is a pause until the contract end date passes.
            'monthly paused, no end date' => [['ScheduleMode' => 'date', 'Stop' => 1], 0, 'paid', null, false],
            'monthly paused, end date ahead' => [['ScheduleMode' => 'date', 'Stop' => 1, 'EndDate' => '2999-12-31'], 0, 'paid', null, false],
            'monthly stopped, contract over' => [['ScheduleMode' => 'date', 'Stop' => 1, 'EndDate' => '2000-01-31'], 0, 'paid', 'completed', false],
            'monthly stopped, contract over, still owed' => [['ScheduleMode' => 'date', 'Stop' => 1, 'EndDate' => '2000-01-31'], 0, 'unpaid', 'settled_pending', false],
            'monthly stopped, contract over, no verdict' => [['ScheduleMode' => 'date', 'Stop' => 1, 'EndDate' => '2000-01-31'], 0, null, 'settled_pending', false],
            'package member reads the pool' => [['PackageID' => 7], 0, 'paid', null, true],
        ];
    }

    /**
     * @dataProvider cases
     * @param array<string, mixed> $attrs
     */
    public function test_verdict(array $attrs, int $ownRemaining, ?string $settlement, ?string $reason, bool $active): void
    {
        $course = new StudentClass();
        $course->forceFill(array_merge(['Stop' => 0, 'ScheduleMode' => 'count', 'closed_reason' => null, 'PackageID' => null], $attrs));

        $this->assertSame($reason, StudentClassActivity::historyReason($course, $ownRemaining, ['status' => $settlement]));
        $this->assertSame($active, StudentClassActivity::isActive($course, $reason));
    }

    public function test_stopped_amendment_requires_confirmed_financial_and_usage_closure(): void
    {
        $course = (new StudentClass())->forceFill(['Stop' => 1, 'closed_reason' => 'contract_amended', 'SessionDuration' => 60, 'Charge' => 3300]);
        $paid = ['status' => 'paid', 'source' => 'invoice', 'outstanding' => 0, 'overpaid' => 0, 'payable_total' => 3300, 'current_invoice_id' => 7];

        $this->assertSame('contract_amended', StudentClassActivity::historyReason($course, 0, $paid, amendmentReviewClear: true));
        $this->assertFalse(StudentClassActivity::isActive($course, 'contract_amended'));

        $this->assertNull(StudentClassActivity::historyReason($course, 0, $paid), 'usage or payment review was not cleared');
        $this->assertNull(StudentClassActivity::historyReason($course, 1, $paid, amendmentReviewClear: true));
        foreach ([['source' => 'legacy_flag'], ['overpaid' => 500], ['outstanding' => 500], ['status' => 'review_required'], ['overpaid' => null]] as $pending) {
            $this->assertNull(StudentClassActivity::historyReason($course, 0, $pending + $paid, amendmentReviewClear: true));
        }
        $this->assertNull(StudentClassActivity::historyReason($course, 0, ['payable_total' => 2900] + $paid, amendmentReviewClear: true));
        $this->assertNull(StudentClassActivity::historyReason($course, 0, ['current_invoice_id' => null] + $paid, amendmentReviewClear: true));
        $this->assertNull(StudentClassActivity::historyReason($course, 0, null, amendmentReviewClear: true));
        $course->RemainingMinutes = 30;
        $this->assertNull(StudentClassActivity::historyReason($course, 0, $paid, amendmentReviewClear: true));
    }

    public function test_self_heal_matches_purchased_minus_used(): void
    {
        $course = (new StudentClass())->forceFill(['ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingMinutes' => null]);
        $this->assertSame(['used' => 1, 'remaining' => 7], StudentClassActivity::selfHealedUsage($course, 1));
        $this->assertSame(['used' => 8, 'remaining' => 0], StudentClassActivity::selfHealedUsage($course, 12));

        $partial = (new StudentClass())->forceFill(['ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingMinutes' => 90]);
        $this->assertNull(StudentClassActivity::selfHealedUsage($partial, 1), 'minutes stay authoritative (#613 A1)');
        $this->assertNull(StudentClassActivity::selfHealedUsage((new StudentClass())->forceFill(['ScheduleMode' => 'date', 'SessionCount' => 4]), 1));

        // Two 30-minute deductions on a 2×60 contract: 60 minutes left (a whole lesson) but the ledger is partial.
        $exact = (new StudentClass())->forceFill(['ScheduleMode' => 'count', 'SessionCount' => 2, 'SessionDuration' => 60, 'RemainingMinutes' => 60, 'Stop' => 0]);
        $this->assertNull(StudentClassActivity::selfHealedUsage($exact, 2, true), 'a partial ledger keeps minutes authoritative');
        $this->assertNull(StudentClassActivity::historyReason($exact, 0, ['status' => 'paid'], true), 'one hour left is still 進行中');
        $this->assertSame('completed', StudentClassActivity::historyReason($exact, 0, ['status' => 'paid']), 'without a partial ledger 60 minutes is a derived counter');
    }
}
