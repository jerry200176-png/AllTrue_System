<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** ARCH2 PR2: ContractSessionCoverageController answers through ContractMoneyVerdict::lessons (output unchanged). */
class ContractSessionCoverageVerdictTest extends TestCase
{
    use RefreshDatabase;
    use BuildsMoneyFixtures;

    private function token(): string
    {
        $user = User::create(['LoginName' => 'cov-' . uniqid() . '@example.com', 'Name' => 'cov', 'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    public function test_coverage_endpoint_tags_lessons_and_counts_unscheduled(): void
    {
        $course = $this->course([['2026-08', 10000, 'partial', 4000, [[4000, 'cash']]]], ['SessionCount' => 10], ['2026-08-03', '2026-08-10']);

        $res = $this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions", ['Authorization' => 'Bearer ' . $this->token()])->assertOk();

        $res->assertJsonPath('student_class_id', (int) $course->ID)->assertJsonPath('unscheduled_count', 8);
        $this->assertSame(['partial', 'partial'], array_column($res->json('sessions'), 'payment'));
    }

    /** in-app #686: a shared-plan member reports the plan's remaining lessons and no per-course unscheduled count. */
    public function test_shared_plan_member_reports_the_plan_remaining_count(): void
    {
        $course = $this->course([], ['SessionCount' => 0], ['2026-08-03']);
        $sibling = $this->course([], ['SessionCount' => 0, 'SubjectID' => 2], [], \App\Models\Student::findOrFail($course->StudentID));
        $package = \App\Models\CoursePackage::create([
            'student_id' => $course->StudentID, 'campus_id' => 1, 'name' => 'Shared', 'billing_mode' => 'session',
            'total_sessions' => 20, 'remaining_sessions' => 20, 'used_sessions' => 0, 'rate' => 1500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'paid_at' => '2026-08-01', 'stop' => false, 'enabled' => true,
        ]);
        foreach ([$course, $sibling] as $member) {
            $member->update(['PackageID' => $package->id]);
        }
        // One lesson used by this course, five by the other subject of the same plan: 20 - 6 = 14 for both.
        foreach ([[$course, 1], [$sibling, 5]] as [$member, $used]) {
            for ($i = 0; $i < $used; $i++) {
                \App\Models\PackageSessionLedger::create(['package_id' => $package->id, 'student_class_id' => $member->ID, 'delta' => -1, 'reason' => "attendance_{$member->ID}_{$i}"]);
            }
        }
        $token = $this->token();

        foreach ([$course, $sibling] as $member) {
            $this->getJson("/api/v1/accounting/contracts/{$member->ID}/sessions", ['Authorization' => 'Bearer ' . $token])->assertOk()
                ->assertJsonPath('unscheduled_count', 0)->assertJsonPath('package_remaining_sessions', 14);
        }
    }

    public function test_ordinary_course_reports_no_plan_remaining_count(): void
    {
        $course = $this->course([], ['SessionCount' => 10], ['2026-08-03']);

        $this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions", ['Authorization' => 'Bearer ' . $this->token()])->assertOk()
            ->assertJsonPath('package_remaining_sessions', null)->assertJsonPath('unscheduled_count', 9);
    }

    public function test_monthly_coverage_reads_sessions_and_payments_in_bulk(): void
    {
        $course = $this->course([
            ['2026-06', 1500, 'paid', 1500, [[1500, 'cash']]],
            ['2026-07', 1500, 'partial', 500, [[500, 'cash']]],
            ['2026-08', 1500, 'unpaid', 0, []],
        ], ['ScheduleMode' => 'date', 'StartDate' => '2026-06-01'], ['2026-06-08', '2026-07-08', '2026-08-08']);
        $token = $this->token();
        $db = \Illuminate\Support\Facades\DB::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $response = $this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions",
                ['Authorization' => 'Bearer '.$token])->assertOk();
            $queries = array_column($db->getQueryLog(), 'query');
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
        $this->assertSame(['paid', 'partial', 'unpaid'], array_column($response->json('sessions'), 'payment'));
        $reads = fn ($table) => array_filter($queries, fn ($sql) => str_contains(strtolower($sql), 'from `'.$table.'`'));
        $this->assertCount(2, $reads('classsession')); // invoice coverage batch and the displayed course's lessons
        $this->assertCount(1, $reads('payment'));
    }

    /** #5382: paid for all four lessons, but the bill's line still starts after the first one. */
    public function test_month_paid_in_full_covers_a_lesson_before_the_line_dates(): void
    {
        $read = function (int $total, array $planned = [], array $later = []): array {
            $course = $this->course([['2026-07', $total, 'paid', $total, [[$total, 'cash']]]], ['ScheduleMode' => 'date'],
                ['2026-07-03', '2026-07-10', '2026-07-17', '2026-07-24', ...$later]);
            foreach ($planned as $day) {
                \App\Models\ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled']);
            }
            \App\Models\InvoiceItem::create(['InvoiceID' => \App\Models\Invoice::where('StudentClassID', $course->ID)->value('id'), 'StudentClassID' => $course->ID,
                'Description' => '7月', 'Amount' => 4500, 'PeriodStart' => '2026-07-07', 'PeriodEnd' => '2026-07-31']);
            $states = array_column($this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions",
                ['Authorization' => 'Bearer ' . $this->token()])->assertOk()->json('sessions'), 'payment');
            $billing = app(\App\Services\MonthlyBillingService::class);

            $july = collect(app(\App\Services\MonthlyPeriodPaymentService::class)->batch(collect([$course->fresh()]))[(int) $course->ID]['session_review'])
                ->firstWhere('calendar_month', '2026-07');

            return [array_slice($states, 0, 4), $billing->partlyBilledMonth($course)['lesson_dates'] ?? null, $billing->unbilledPeriodFor($course), $july['uncovered_sessions']];
        };

        // Covered, and the card no longer asks for 7/3 to be added to the bill.
        $this->assertSame([['paid', 'paid', 'paid', 'paid'], null, null, 0], $read(6000));
        // July is settled, so the taught August lesson is the month to collect next.
        $this->assertSame([['paid', 'paid', 'paid', 'paid'], null, '2026-08', 0], $read(6000, [], ['2026-08-07']));
        // Three lessons paid: the first one really is on no bill and must keep saying so.
        $this->assertSame([['no_invoice', 'paid', 'paid', 'paid'], ['2026-07-03'], null, 1], $read(4500));
        // A lesson of the month is not marked yet: the total may be paying for that one, so nothing widens.
        $this->assertSame([['no_invoice', 'paid', 'paid', 'paid'], ['2026-07-03'], null, 1], $read(6000, ['2026-07-31']));
    }

    /** #4842 review: a leave row uses no lesson, so 10 bought with 2 held and 1 leave leaves 8 to schedule (card reads 共 10 堂). */
    public function test_leave_row_does_not_shrink_unscheduled(): void
    {
        $course = $this->course([], ['SessionCount' => 10], ['2026-08-03', '2026-08-10']);
        \App\Models\ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-08-17', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'leave']);

        $res = $this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions", ['Authorization' => 'Bearer ' . $this->token()])->assertOk();

        $this->assertCount(3, $res->json('sessions'));
        $res->assertJsonPath('unscheduled_count', 8);
    }

    public function test_lesson_without_any_invoice_reads_no_invoice(): void
    {
        $course = $this->course([], [], ['2026-08-03']);

        $res = $this->getJson("/api/v1/accounting/contracts/{$course->ID}/sessions", ['Authorization' => 'Bearer ' . $this->token()])->assertOk();

        $this->assertSame(['no_invoice'], array_column($res->json('sessions'), 'payment'));
    }
}
