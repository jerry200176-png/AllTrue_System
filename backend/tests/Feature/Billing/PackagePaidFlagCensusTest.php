<?php

namespace Tests\Feature\Billing;

use App\Models\Campus;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6590. A discrepancy is a review signal, never a request for payment or a flag repair. */
class PackagePaidFlagCensusTest extends TestCase
{
    use RefreshDatabase;

    private function course(int $student, int $plan): int
    {
        return DB::table('StudentClass')->insertGetId([
            'StudentID' => $student, 'GradeID' => 1, 'SubjectID' => 9, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now(), 'TotalHours' => 8,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'PackageID' => $plan,
        ]);
    }

    private function plan(bool $paid, array $extra = []): array
    {
        $campus = Campus::factory()->create()->id;
        $owner = (int) Student::create(['name' => '合成學生', 'CampusID' => $campus, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => ''])->id;
        $plan = DB::table('course_packages')->insertGetId($extra + [
            'student_id' => $owner, 'campus_id' => $campus, 'name' => '合成方案', 'total_sessions' => 10,
            'class_type' => 'one_on_one', 'enabled' => 1, 'stop' => 0, 'billing_mode' => 'count', 'paid' => $paid,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return [$owner, $plan, $this->course($owner, $plan), $this->course($owner, $plan)];
    }

    private function invoice(int $owner, ?int $course, string $status = 'unpaid', int $amount = 100): int
    {
        return DB::table('Invoice')->insertGetId([
            'StudentID' => $owner, 'StudentClassID' => $course, 'IssueDate' => today(),
            'TotalAmount' => $amount, 'PaidAmount' => $status === 'paid' ? $amount : 0, 'Status' => $status,
            'ScheduleModeAtIssue' => 'count', 'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function line(int $bill, int $course, int $amount = 100): void
    {
        DB::table('InvoiceItem')->insert(['InvoiceID' => $bill, 'StudentClassID' => $course,
            'Description' => 'item', 'Amount' => $amount, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function receipt(int $bill, int $amount, string $method = 'cash'): void
    {
        DB::table('Payment')->insert(['InvoiceID' => $bill, 'Amount' => $amount, 'Method' => $method,
            'PaidAt' => now(), 'Note' => '', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function observation(): array
    {
        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        $entry = collect(json_decode(Artisan::output(), true)['conditions'])->firstWhere('key', 'package_paid_flag_vs_invoice');
        $this->assertNotNull($entry);
        $this->assertFalse($entry['enforced']);
        $this->assertSame(0, $entry['census_error']);
        return $entry;
    }

    public function test_each_package_counts_once_on_either_side_using_net_receipts_and_header_or_line(): void
    {
        [$owner, $plan, $course, $other] = $this->plan(true);
        $old = $this->invoice($owner, $course, 'paid');
        $this->line($old, $course, 50);
        $this->line($old, $other, 50);
        $this->receipt($old, 100);
        $this->receipt($old, 20, 'void');
        $next = $this->invoice($owner, $other);
        $this->receipt($next, 120); // a surplus on one bill does not cover the other
        $this->receipt($next, -30);
        [$owner2, , $member] = $this->plan(false);
        $onlyLine = $this->invoice($owner2, null);
        $this->line($onlyLine, $member);
        $this->receipt($onlyLine, 100);
        $row = $this->observation();
        $this->assertSame([2, 0, 'OPEN'], [$row['count'], $row['unevaluated'], $row['state']]);
        $this->assertSame([1, 1], [$row['detail']['paid_with_open_bill'], $row['detail']['unpaid_with_all_covered']]);
        $this->assertDatabaseHas('course_packages', ['id' => $plan, 'paid' => 1]);
        $this->assertDatabaseHas('Invoice', ['id' => $onlyLine, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $this->assertDatabaseCount('Payment', 5);
        $this->receipt($old, 20);
        $this->receipt($next, 10);
        $this->invoice($owner2, $member); // one bill remains open on this unpaid package
        $this->assertSame(0, $this->observation()['count']);
    }

    public function test_no_live_positive_bill_is_not_proof_of_payment_and_out_of_scope_rows_do_not_count(): void
    {
        [$owner, , $member] = $this->plan(true);
        foreach (['void', 'estimate', 'cancelled'] as $status) {
            $this->invoice($owner, $member, $status);
        }
        $this->invoice($owner, $member, 'paid', 0);
        $this->plan(false);
        foreach ([['enabled' => 0], ['stop' => 1], ['billing_mode' => 'date'], ['class_type' => 'trial']] as $outside) {
            [$student, , $class] = $this->plan(true, $outside);
            $this->invoice($student, $class);
        }
        $row = $this->observation();
        $this->assertSame([0, 0, 'OPEN-CLEARED'], [$row['count'], $row['unevaluated'], $row['state']]);
    }

    public function test_ambiguous_bills_or_owners_hold_the_whole_plan_without_hiding_the_gap(): void
    {
        [$owner, , $course] = $this->plan(true);
        [$foreign, , $other] = $this->plan(false);
        $mixed = $this->invoice($owner, $course);
        $this->line($mixed, $other);
        $this->invoice($owner, $course); // even the clean bill cannot decide a mixed package
        [$owner3, , $member] = $this->plan(true);
        $this->invoice($foreign, $member);
        [$owner4, $fourth, $clean] = $this->plan(true);
        $this->course($owner3, $fourth);
        $this->invoice($owner4, $clean);
        [$owner5, , $a, $b] = $this->plan(true);
        DB::table('StudentClass')->where('ID', $b)->update(['ScheduleMode' => 'date']);
        $this->invoice($owner5, $a);
        $row = $this->observation();
        $this->assertSame([0, 5, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);
    }

    public function test_a_historical_month_or_another_package_in_the_frozen_bill_cannot_decide_a_current_plan(): void
    {
        [$person, $plan, $course] = $this->plan(true);
        [$other, , $class] = $this->plan(true);
        DB::table('Invoice')->where('id', $this->invoice($person, $course))->update([
            'billing_snapshot' => json_encode(['source' => 'monthly_package_obligation', 'package_id' => $plan]),
        ]);
        DB::table('Invoice')->where('id', $this->invoice($other, $class))->update([
            'billing_snapshot' => json_encode(['package_id' => $plan]),
        ]);
        $row = $this->observation();
        $this->assertSame([0, 2, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);
    }

    public function test_a_course_moved_to_another_plan_keeps_both_owners_out_of_the_paid_verdict(): void
    {
        [$student, $plan, $steady, $moving] = $this->plan(false);
        $this->receipt($this->invoice($student, $steady), 100);
        $second = DB::table('course_packages')->insertGetId([
            'student_id' => $student, 'campus_id' => DB::table('Student')->where('id', $student)->value('CampusID'),
            'name' => '合成續約', 'total_sessions' => 10, 'billing_mode' => 'count', 'paid' => 1,
            'class_type' => 'one_on_one', 'enabled' => 1, 'stop' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $open = $this->invoice($student, $moving);
        $this->line($open, $moving);
        DB::table('Invoice')->where('id', $open)->update([
            'billing_snapshot' => json_encode(['source' => 'package_obligation', 'version' => 1, 'package_id' => $plan]),
        ]);
        DB::table('StudentClass')->where('ID', $moving)->update(['PackageID' => $second]);
        $row = $this->observation();
        $this->assertSame([0, 2, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);
        $this->assertDatabaseHas('course_packages', ['id' => $plan, 'paid' => 0]);
        $this->assertDatabaseHas('course_packages', ['id' => $second, 'paid' => 1]);
    }

    public function test_an_issued_plan_with_a_line_now_standalone_cannot_be_reported_fully_covered(): void
    {
        [$student, $plan, $steady, $moving] = $this->plan(false);
        $this->receipt($this->invoice($student, $steady), 100);
        $open = $this->invoice($student, null);
        $this->line($open, $moving);
        DB::table('Invoice')->where('id', $open)->update([
            'billing_snapshot' => json_encode(['source' => 'package_obligation', 'version' => 1, 'package_id' => (string) $plan]),
        ]);
        DB::table('StudentClass')->where('ID', $moving)->update(['PackageID' => null]);
        $row = $this->observation();
        $this->assertSame([0, 1, 'INCOMPLETE'], [$row['count'], $row['unevaluated'], $row['state']]);
        DB::table('Invoice')->where('id', $open)->update(['Status' => 'void']);
        $row = $this->observation();
        $this->assertSame([1, 0], [$row['detail']['unpaid_with_all_covered'], $row['unevaluated']]);
    }

    public function test_a_snapshot_alone_is_not_current_course_evidence_and_malformed_ids_cannot_claim_a_plan(): void
    {
        [$student, $plan] = $this->plan(true);
        $open = $this->invoice($student, null);
        foreach ([$plan.'x', 0, -$plan, '0'.$plan, [$plan], true, str_repeat('9', 32), $plan] as $id) {
            DB::table('Invoice')->where('id', $open)->update([
                'billing_snapshot' => json_encode(['source' => 'package_obligation', 'package_id' => $id]),
            ]);
            $row = $this->observation();
            $this->assertSame([0, (int) ($id === $plan)], [$row['count'], $row['unevaluated']], json_encode($id));
        }
    }

    public function test_zero_or_negative_adjustments_never_claim_a_bill_for_another_package(): void
    {
        [$person, , $course] = $this->plan(true);
        [, , $other] = $this->plan(true);
        $id = $this->invoice($person, $course, 'paid');
        $this->line($id, $other, 0);
        $this->line($id, $other, -20);
        $row = $this->observation();
        $this->assertSame([1, 0, 1], [$row['count'], $row['unevaluated'], $row['detail']['scanned_packages']]);
        $this->assertSame(['census_error', 'mismatch_count', 'unevaluated', 'paid_with_open_bill',
            'unpaid_with_all_covered', 'scanned_packages', 'truncated'], array_keys($row['detail']));
    }

    public function test_a_limit_never_turns_unread_packages_into_a_clean_night(): void
    {
        foreach ([true, false] as $paid) {
            [$owner, , $member] = $this->plan($paid);
            $this->invoice($owner, $member);
        }
        config(['amount_parity.row_cap' => 1]);
        $row = $this->observation();
        $this->assertSame([0, true, 'INCOMPLETE'], [$row['count'], $row['truncated'], $row['state']]);
        config(['amount_parity.time_limit_seconds' => 0]);
        $this->assertTrue($this->observation()['truncated']);
    }
}
