<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\BillRowText;
use App\Services\BranchHealthService;
use App\Services\BusinessDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6679: the briefing, health board and digest show 帳務中心's own 未繳 / 待確認入帳 counts, not a second rule. */
final class TuitionListCountsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([15 => '範例甲校', 16 => '範例乙校'] as $id => $name) {
            DB::table('Campus')->updateOrInsert(['id' => $id], ['name' => $name, 'active' => 1]);
        }
    }

    public function test_a_used_up_contract_nobody_closed_is_not_unpaid(): void
    {
        $this->paidBill($this->course(['Paid' => 1, 'RemainingSessions' => 0, 'UsedSessions' => 8]));

        $this->assertCounts(0, 0);
    }

    public function test_members_of_a_paid_shared_plan_are_not_unpaid(): void
    {
        $student = $this->student();
        $plan = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 15, 'name' => '共用方案', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 24, 'remaining_sessions' => 12, 'used_sessions' => 12, 'rate' => 1000, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'paid_at' => now()->toDateString(), 'stop' => false, 'enabled' => true,
        ]);
        // The members' own flag and lessons left are not the plan's: both looked "unpaid" to the old count.
        $first = $this->course(['PackageID' => $plan->id, 'RemainingSessions' => 1], $student);
        $this->course(['PackageID' => $plan->id, 'RemainingSessions' => 0, 'SubjectID' => 2], $student);
        $this->paidBill($first, 24000);

        $this->assertCounts(0, 0);
    }

    public function test_a_paid_contract_with_one_lesson_left_is_not_unpaid(): void
    {
        $this->paidBill($this->course(['Paid' => 1, 'RemainingSessions' => 1, 'UsedSessions' => 7]));

        $this->assertCounts(0, 0);
    }

    public function test_every_reader_shows_the_two_counts_of_the_screen_for_its_own_campus_only(): void
    {
        $this->bill($this->course());
        $this->bill($this->course());
        $this->bill($this->course(['Stop' => 1])); // stopped but still owing: the screen lists it as 未繳
        $this->course(); // no bill yet: the screen says 要開帳單, not 未繳
        $reported = $this->course();
        $bill = $this->bill($reported);
        PaymentReport::create([
            'StudentID' => $reported->StudentID, 'StudentClassID' => $reported->ID, 'InvoiceID' => $bill->id,
            'reported_by_name' => '範例', 'payment_date' => now()->toDateString(), 'payment_method' => 'transfer', 'reported_amount' => 8000,
            'status' => 'pending', 'report_token_hash' => hash('sha256', 'counts-6679'), 'token_expires_at' => now()->addDay(),
        ]);
        $this->bill($this->course([], $this->student(16)));

        $this->assertCounts(3, 1);
        $this->assertCounts(1, 0, 16);
        $all = app(BusinessDigestService::class)->metrics()['revenue'];
        $this->assertSame([4, 1], [$all['unpaid_bills'], $all['awaiting_confirmation_bills']]);
        $this->artisan('ops:business-digest')->expectsOutputToContain('awaiting_confirmation_bills')->assertExitCode(0);
    }

    public function test_the_director_home_does_not_build_the_tuition_list_a_second_time(): void
    {
        $revenue = $this->withToken($this->directorToken(15))->getJson('/api/v1/director/operations-trust?branch_id=15')->assertOk()->json('data.revenue');

        $this->assertSame(['stranded_sessions', 'stranded_amount'], array_keys($revenue));
    }

    private function assertCounts(int $unpaid, int $awaiting, int $campus = 15): void
    {
        $rows = $this->withToken($this->directorToken($campus))->getJson("/api/v1/alerts/tuition?branch_id={$campus}")->assertOk()->json();
        $kinds = array_column(array_map(fn (array $row) => BillRowText::describe($row, now('Asia/Taipei')->toDateString()), $rows), 'kind');
        $screen = [count(array_keys($kinds, 'owing', true)), count(array_keys($kinds, 'confirm', true))];
        $this->assertSame([$unpaid, $awaiting], $screen, 'the screen itself');

        $revenue = app(BusinessDigestService::class)->metrics($campus)['revenue'];
        $this->assertSame($screen, [$revenue['unpaid_bills'], $revenue['awaiting_confirmation_bills']], 'digest');
        $this->assertArrayNotHasKey('unpaid_active_courses', $revenue);

        $signals = array_column(app(BranchHealthService::class)->board($campus)['data'][0]['dimensions']['operations']['signals'], 'value', 'key');
        $this->assertSame($screen, [$signals['unpaid_bills'], $signals['awaiting_confirmation_bills']], 'health board');
    }

    private function student(int $campus = 15): Student
    {
        return Student::create(['CampusID' => $campus, 'name' => '範例學生', 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** @param array<string,mixed> $with */
    private function course(array $with = [], ?Student $student = null): StudentClass
    {
        return StudentClass::create($with + [
            'StudentID' => ($student ?? $this->student())->id, 'TeacherID' => 1, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => now()->subDays(30)->toDateString(), 'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 8, 'UsedSessions' => 0, 'Charge' => 8000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count', 'ClassType' => 'one_on_one',
        ]);
    }

    private function bill(StudentClass $course, int $total = 8000, string $status = 'unpaid', int $paid = 0): Invoice
    {
        return Invoice::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => now()->subDays(20)->toDateString(),
            'TotalAmount' => $total, 'PaidAmount' => $paid, 'Status' => $status, 'Note' => '',
        ]);
    }

    private function paidBill(StudentClass $course, int $total = 8000): void
    {
        $bill = $this->bill($course, $total, 'paid', $total);
        Payment::create(['InvoiceID' => $bill->id, 'Amount' => $total, 'PaidAt' => now()->subDays(10)->toDateString(), 'Method' => 'cash', 'Note' => '']);
    }

    private function directorToken(int $campus): string
    {
        $user = User::create(['LoginName' => uniqid('counts') . '@example.com', 'Name' => '範例主任', 'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['UserID' => $user->id, 'CampusID' => $campus, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
