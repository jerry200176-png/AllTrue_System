<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentClassPricingAmendment;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\PackageMonthBill;
use App\Services\BillingPayableResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Founder 2026-12-03 (#5866, in-app #635): a finished month of a monthly shared package is collected as ONE bill. */
class MonthlyPackageMonthBillTest extends TestCase
{
    use RefreshDatabase;

    private function token(array $campusIds): string
    {
        $user = User::create(['LoginName' => 'pmb-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 900000000]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['CampusID' => $cid, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    /** A monthly package of two member contracts that ran in October 2026 and were closed with no bill. @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass} */
    private function octoberPackage(): array
    {
        $student = Student::create(['name' => 'pmb' . uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $package = CoursePackage::create(['student_id' => $student->id, 'campus_id' => 1, 'name' => '月結方案', 'total_sessions' => 0,
            'remaining_sessions' => 0, 'used_sessions' => 0, 'rate' => 1650, 'rate_unit' => 'session', 'settlement_day' => 31,
            'paid' => 0, 'stop' => 0, 'enabled' => 1, 'class_type' => 'one_on_two', 'billing_mode' => CoursePackage::BILLING_MODE_MONTHLY]);
        $members = [];
        foreach ([1, 2] as $subject) {
            $members[] = StudentClass::create(['StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $subject, 'TeacherID' => 99, 'by1' => 1,
                'Period' => 4, 'StartDate' => '2026-10-01', 'EndDate' => '2026-10-31', 'TotalHours' => 8, 'Charge' => 0, 'Paid' => 0, 'Rate' => 1650,
                'rate_unit' => 'session', 'MDate' => now(), 'Stop' => 1, 'closed_reason' => 'settled', 'ScheduleMode' => 'date', 'SessionCount' => 0,
                'ClassType' => 'one_on_two', 'PackageID' => $package->id, 'settlement_day' => 31]);
        }
        foreach ([[$members[0], '2026-10-06', 'attended'], [$members[0], '2026-10-13', 'attended'], [$members[0], '2026-10-20', 'leave'],
            [$members[1], '2026-10-08', 'attended']] as [$member, $date, $status]) {
            ClassSession::create(['StudentClassID' => $member->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }

        return [$package, $members[0], $members[1]];
    }

    private function verdict(StudentClass $course): array
    {
        $row = app(BillingPayableResolver::class)->courseStatusesByStudentClassIds([$course->ID], [$course->fresh()])[$course->ID];

        return [$row['status'], $row['outstanding']];
    }

    public function test_one_bill_for_the_whole_package_month_and_members_follow_it(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$package, $a, $b] = $this->octoberPackage();
        $headers = ['Authorization' => 'Bearer ' . $this->token([1]), 'Accept' => 'application/json'];

        // The running month is refused; so is a director of another campus.
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-12'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'month_not_finished');
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'],
            ['Authorization' => 'Bearer ' . $this->token([2]), 'Accept' => 'application/json'])->assertStatus(403);
        $this->assertSame(0, Invoice::count());

        // One bill: 2 held lessons + 1 held lesson at 1650; leave is not billed. Headed by the first member, one line per member.
        $res = $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(201)->assertJsonPath('total_amount', 4950)->assertJsonPath('student_class_id', $a->ID);
        $invoice = Invoice::findOrFail($res->json('invoice_id'));
        $this->assertSame(['unpaid', '2026-10', 'date', 4950], [$invoice->Status, $invoice->billing_period, $invoice->ScheduleModeAtIssue, (int) $invoice->TotalAmount]);
        $this->assertSame([[$a->ID, 3300, '2026-10-01', '2026-10-31'], [$b->ID, 1650, '2026-10-01', '2026-10-31']],
            InvoiceItem::where('InvoiceID', $invoice->id)->orderBy('StudentClassID')->get()
                ->map(fn ($i) => [(int) $i->StudentClassID, (int) $i->Amount, substr((string) $i->PeriodStart, 0, 10), substr((string) $i->PeriodEnd, 0, 10)])->all());

        // The bill carries its billed lessons, so a receipt can list the dates and the lesson count.
        $this->assertSame([3, '2026-10-01', '2026-10-31', ['2026-10-06', '2026-10-13', '2026-10-08']], [$invoice->billing_snapshot['period_sessions'],
            $invoice->billing_snapshot['period_start'], $invoice->billing_snapshot['period_end'], array_column($invoice->billing_snapshot['sessions'], 'date')]);

        // Asking again returns the same bill.
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(200)->assertJsonPath('invoice_id', $invoice->id)->assertJsonPath('created', false);
        $this->assertSame(1, Invoice::count());

        // While unpaid: the header member owes the whole bill once; the other member is not owed a second time.
        $this->assertSame(['unpaid', 4950], $this->verdict($a));
        $this->assertSame(['review_required', 0], $this->verdict($b));

        // Paid by Payment rows: both members are settled.
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4950, 'PaidAt' => '2026-12-03', 'Method' => 'cash']);
        $invoice->update(['Status' => 'paid', 'PaidAmount' => 4950]);
        $this->assertSame(['paid', 0], $this->verdict($a));
        $this->assertSame(['paid', 0], $this->verdict($b));

        // Collecting marks the header member paid; that mark has a bill behind it, so the package's next month still bills.
        $a->update(['Paid' => 1]);
        $c = StudentClass::create(array_merge($b->fresh()->only(['StudentID', 'GradeID', 'SubjectID', 'TeacherID', 'by1', 'Period', 'TotalHours', 'Charge',
            'Paid', 'Rate', 'rate_unit', 'Stop', 'closed_reason', 'ScheduleMode', 'SessionCount', 'ClassType', 'PackageID', 'settlement_day']),
            ['StartDate' => '2026-11-01', 'EndDate' => '2026-11-30', 'MDate' => now()]));
        ClassSession::create(['StudentClassID' => $c->ID, 'SessionDate' => '2026-11-05', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-11'], $headers)
            ->assertStatus(201)->assertJsonPath('total_amount', 1650)->assertJsonPath('student_class_id', (int) $c->ID);
    }

    public function test_nightly_check_reports_changed_member_lines_without_repricing_the_issued_bill(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$package, $first, $second] = $this->octoberPackage();
        $sessions = ClassSession::whereIn('StudentClassID', [$first->ID, $second->ID])->get();
        foreach ($sessions as $session) {
            DB::table('LearningRecord')->insert([
                'StudentClassID' => $session->StudentClassID, 'ClassSessionID' => $session->id, 'TeacherID' => 99,
                'Content' => '', 'Subject' => '測試課程', 'SessionDate' => $session->SessionDate,
                'StartTime' => $session->StartTime, 'EndTime' => $session->EndTime, 'Status' => 'approved',
            ]);
        }
        $invoice = app(PackageMonthBill::class)->issue($package, '2026-10')['invoice'];
        $condition = function (): array {
            $exitCode = Artisan::call('bugs:verify-reproductions', ['--json' => true]);
            $output = Artisan::output();
            $this->assertSame(0, $exitCode, $output);

            return collect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['conditions'])
                ->firstWhere('key', 'package_month_bill_line_vs_held_lessons');
        };

        $this->assertSame('OPEN-CLEARED', $condition()['state']);
        // One member loses all held lessons; the other member gains a held lesson.
        ClassSession::where('StudentClassID', $second->ID)->update(['Status' => 'leave']);
        ClassSession::where('StudentClassID', $first->ID)->whereDate('SessionDate', '2026-10-20')->update(['Status' => 'attended']);
        $observed = $condition();
        $this->assertSame([2, 0, 'OPEN', false], [$observed['count'], $observed['unevaluated'], $observed['state'], $observed['enforced']]);
        $this->assertSame(4950, (int) $invoice->fresh()->TotalAmount);
        $this->assertEqualsCanonicalizing([3300, 1650], $invoice->items()->pluck('Amount')->map(fn ($amount) => (int) $amount)->all());
        $this->assertSame(0, Payment::count());

        // One priced lesson does not certify a line when other held lessons have no effective rate.
        $first->update(['Rate' => 0]);
        StudentClassPricingAmendment::create([
            'student_class_id' => $first->ID, 'effective_from' => '2026-10-15', 'rate' => 1650,
            'rate_unit' => 'session', 'source_reference' => 'census-fixture', 'reason' => 'test', 'created_at' => now(),
        ]);
        $observed = $condition();
        $this->assertSame([1, 1], [$observed['count'], $observed['unevaluated']]);

        ClassSession::where('StudentClassID', $second->ID)->update(['SessionDate' => '2026-09-08']);
        $observed = $condition();
        $this->assertSame([0, 2, 'INCOMPLETE'], [$observed['count'], $observed['unevaluated'], $observed['state']]);

        // A foreign student's line would quote zero from an explicit leave if ownership were ignored.
        $otherStudent = Student::create([
            'name' => 'census-foreign', 'CampusID' => 2, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $foreign = $second->replicate()->fill(['StudentID' => $otherStudent->id]);
        $foreign->save();
        ClassSession::create(['StudentClassID' => $foreign->ID, 'SessionDate' => '2026-10-08',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'leave']);
        $invoice->items()->where('StudentClassID', $second->ID)->update(['StudentClassID' => $foreign->ID]);
        $observed = $condition();
        $this->assertSame([0, 2, 'INCOMPLETE'], [$observed['count'], $observed['unevaluated'], $observed['state']]);
        config(['amount_parity.row_cap' => 0]);
        $observed = $condition();
        $this->assertSame([true, 'INCOMPLETE'], [$observed['truncated'], $observed['state']]);
        $invoice->update(['Status' => 'void']);
        $this->assertSame('OPEN-CLEARED', $condition()['state']);
    }

    public function test_the_collection_list_offers_the_month_until_its_bill_exists_then_lists_the_bill(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$package, $a] = $this->octoberPackage();
        $headers = ['Authorization' => 'Bearer ' . $this->token([1]), 'Accept' => 'application/json'];
        $rows = fn () => collect($this->getJson('/api/v1/alerts/tuition?branch_id=1', $headers)->assertOk()->json());

        $offer = $rows()->where('package_id', $package->id)->values();
        $this->assertSame([[null, '2026-10', 3, 4950, 'unbilled', 'unpaid']], $offer->map(fn ($r) => [$r['id'], $r['package_month_period'],
            $r['monthly_sessions'], $r['estimated_amount'], $r['payable_status'], $r['payment_status']])->all());

        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)->assertStatus(201);

        $after = $rows();
        $this->assertSame([], $after->whereNotNull('package_month_period')->values()->all());
        $this->assertSame(4950, (int) $after->firstWhere('id', $a->ID)['outstanding']);

        // A header member whose contract is still running is listed too (package members are otherwise left to the package row).
        $a->update(['Stop' => 0, 'closed_reason' => null, 'EndDate' => '2026-12-31']);
        $this->assertSame(4950, (int) $rows()->firstWhere('id', $a->ID)['outstanding']);

        // Still listed when the member also has an open bill of its own that sorts first (no due date).
        Invoice::create(['StudentID' => $a->StudentID, 'StudentClassID' => $a->ID, 'IssueDate' => '2026-12-01', 'billing_period' => '2026-11',
            'TotalAmount' => 1650, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $this->assertSame('2026-12-03', $rows()->firstWhere('id', $a->ID)['due_date'] ?? null);
    }

    public function test_a_one_member_bill_repriced_before_payment_keeps_its_lessons_in_step(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$package, $a, $b] = $this->octoberPackage();
        ClassSession::where('StudentClassID', $b->ID)->delete();
        $invoice = app(\App\Services\Billing\PackageMonthBill::class)->issue($package, '2026-10')['invoice'];
        $this->assertSame([3300, 2], [(int) $invoice->TotalAmount, $invoice->billing_snapshot['period_sessions']]);

        // Attendance corrected after the bill was issued: the single-course repricing step moves the lessons with the price.
        ClassSession::create(['StudentClassID' => $a->ID, 'SessionDate' => '2026-10-27', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        app(\App\Services\Billing\MonthlyBillFreeze::class)->priceBeforeFirstPayment($invoice, $a->fresh(), null, '2026-12-03');

        $this->assertSame([4950, 4950, 3, ['2026-10-06', '2026-10-13', '2026-10-27']], [(int) $invoice->TotalAmount, $invoice->billing_snapshot['charge'],
            $invoice->billing_snapshot['period_sessions'], array_column($invoice->billing_snapshot['sessions'], 'date')]);
        $this->assertTrue(\App\Services\Billing\PackageMonthBill::isOf($invoice, (int) $package->id));
    }

    public function test_a_month_a_member_already_billed_or_with_no_held_lesson_is_refused(): void
    {
        Carbon::setTestNow('2026-12-03 10:00:00');
        [$package, $a, $b] = $this->octoberPackage();
        $headers = ['Authorization' => 'Bearer ' . $this->token([1]), 'Accept' => 'application/json'];

        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-09'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'nothing_to_bill');

        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-07'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'month_too_old');

        // A member marked paid with no bill keeps that settlement: no fresh debt on it.
        $a->update(['Paid' => 1]);
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'package_marked_paid');
        $a->update(['Paid' => 0]);

        // A taught lesson before the member's contract start is on no bill line: fix the dates first.
        $early = ClassSession::create(['StudentClassID' => $b->ID, 'SessionDate' => '2026-10-02', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $b->update(['StartDate' => '2026-10-05']);
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'lessons_outside_contract');
        $early->delete();

        // A bill labelled with the NEXT month whose dated line covers late-October lessons of a member also blocks it.
        $next = Invoice::create(['StudentID' => $a->StudentID, 'StudentClassID' => $a->ID, 'IssueDate' => '2026-11-01', 'billing_period' => '2026-11',
            'TotalAmount' => 1650, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $line = InvoiceItem::create(['InvoiceID' => $next->id, 'StudentClassID' => $a->ID, 'Description' => 'x', 'Amount' => 1650,
            'PeriodStart' => '2026-10-25', 'PeriodEnd' => '2026-11-24']);
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'package_month_partly_billed');
        $line->delete();
        $next->delete();

        // A member that already has its own live bill for the month (as a line on another bill) blocks the package bill.
        $other = Invoice::create(['StudentID' => $a->StudentID, 'StudentClassID' => null, 'IssueDate' => '2026-11-01', 'billing_period' => '2026-10',
            'TotalAmount' => 1650, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        InvoiceItem::create(['InvoiceID' => $other->id, 'StudentClassID' => $b->ID, 'Description' => 'x', 'Amount' => 1650]);
        $this->postJson("/api/v1/course-packages/{$package->id}/month-bill", ['billing_period' => '2026-10'], $headers)
            ->assertStatus(422)->assertJsonPath('code', 'package_month_partly_billed');
        $this->assertSame(1, Invoice::count());
    }
}
