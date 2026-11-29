<?php

namespace Tests\Feature;

use App\Models\CoursePackage;
use App\Models\SessionDeductionLedger;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Support\HourlyCourseFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class StudentClassRateUnitUpdateTest extends TestCase
{
    use RefreshDatabase;
    use HourlyCourseFixture;

    public function test_editing_rate_unit_updates_db_put_response_index_and_hour_charge(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 750,
            'rate_unit' => 'session',
            'SessionCount' => 8,
            'TotalHours' => 16,
            'Charge' => 6000,
        ]);

        $response = $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'rate_per_30min' => 750,
            'rate_unit' => 'hour',
            'sessions_purchased' => 8,
            'payment_type' => 'session',
        ]);

        $response->assertOk()
            ->assertJsonPath('rate_unit', 'hour')
            ->assertJsonPath('Rate', 750);

        $course->refresh();
        $this->assertSame('hour', $course->rate_unit);
        $this->assertSame(12000, (int) $course->Charge);

        $index = $this->authJson('GET', '/api/v1/student-classes?branch_id=1&per_page=10', $token);
        $index->assertOk()
            ->assertJsonPath('data.0.rate_unit', 'hour')
            ->assertJsonPath('data.0.rate_per_30min', 750)
            ->assertJsonPath('data.0.total_hours', 16)
            ->assertJsonPath('data.0.charge', 12000)
            ->assertJsonPath('data.0.effective_charge', 12000);
    }

    public function test_session_rate_unit_keeps_per_session_charge_formula(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 750,
            'rate_unit' => 'hour',
            'SessionCount' => 8,
            'TotalHours' => 16,
            'Charge' => 12000,
        ]);

        $response = $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'rate_per_30min' => 750,
            'rate_unit' => 'session',
            'sessions_purchased' => 8,
            'payment_type' => 'session',
        ]);

        $response->assertOk()->assertJsonPath('rate_unit', 'session');
        $this->assertSame(6000, (int) $course->refresh()->Charge);
    }

    public function test_invalid_rate_unit_is_rejected(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse();

        $response = $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'rate_unit' => 'weekly',
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['rate_unit']);
        $this->assertSame('session', $course->refresh()->rate_unit);
    }

    /** #5379: changing an unbilled, unused hourly lesson to two hours must price two hours. */
    public function test_hourly_duration_only_edit_updates_quantity_and_fee(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1,
            'RemainingSessions' => 1, 'TotalHours' => 1, 'SessionDuration' => 60, 'Charge' => 1200,
        ]);
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'duration_hours' => 2,
        ])->assertOk()->assertJsonPath('TotalHours', 2)->assertJsonPath('Charge', 2400);
        $this->assertSame(2400, (int) $course->refresh()->Charge);
        $this->authJson('GET', "/api/v1/alerts/tuition-slip/{$course->ID}", $token)
            ->assertOk()->assertJsonPath('charge', 2400)->assertJsonPath('unit_price', 1200)->assertJsonPath('unit_price_unit', 'hour');
        $this->authJson('GET', '/api/v1/student-classes?branch_id=1&per_page=10', $token)
            ->assertOk()->assertJsonPath('data.0.total_hours', 2)->assertJsonPath('data.0.charge', 2400);
    }

    /** #5379 real data shape, with synthetic identity: the schedule duration was already saved. */
    public function test_resaving_hourly_form_reconciles_stale_unbilled_quantity(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1,
            'RemainingSessions' => 1, 'TotalHours' => 1, 'SessionDuration' => 120, 'Charge' => 1200,
        ]);
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'rate_per_30min' => 1200, 'rate_unit' => 'hour', 'sessions_purchased' => 1,
        ])->assertOk()->assertJsonPath('TotalHours', 2)->assertJsonPath('Charge', 2400);
    }

    public function test_hourly_count_edit_prices_the_new_number_of_two_hour_lessons(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1,
            'RemainingSessions' => 1, 'TotalHours' => 2, 'SessionDuration' => 120, 'Charge' => 2400,
        ]);
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'sessions_purchased' => 2,
        ])->assertOk()->assertJsonPath('TotalHours', 4)->assertJsonPath('Charge', 4800);
    }

    public function test_hourly_quantity_uses_the_actual_mixed_duration_plan(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'StartDate' => '2030-01-07',
            'SessionCount' => 3, 'RemainingSessions' => 3, 'TotalHours' => 3, 'SessionDuration' => 60, 'Charge' => 3600,
        ]);
        // Monday 1h, Wednesday 2h, Monday 1h: 4h, not 3 × the first duration.
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'day_time_slots' => [
                ['day' => 1, 'start_time' => '20:00', 'duration_minutes' => 60],
                ['day' => 3, 'start_time' => '20:00', 'duration_minutes' => 120],
            ],
        ])->assertOk()->assertJsonPath('TotalHours', 4)->assertJsonPath('Charge', 4800);
    }

    public static function protectedQuantities(): array
    {
        return array_map(fn ($state) => [$state], [
            'legacy_paid', 'stored_usage', 'attended', 'open_invoice', 'void_invoice',
            'line_item_invoice', 'pending_report', 'confirmed_report', 'manual', 'monthly', 'package', 'ledger_only',
        ]);
    }

    #[DataProvider('protectedQuantities')]
    public function test_duration_edit_does_not_reinterpret_an_existing_financial_or_usage_snapshot(string $state): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1,
            'RemainingSessions' => 1, 'TotalHours' => 1, 'SessionDuration' => 60, 'Charge' => 1200,
            'Paid' => $state === 'legacy_paid' ? 1 : 0,
            'UsedSessions' => $state === 'stored_usage' ? 1 : 0,
            'scheduling_policy' => $state === 'manual' ? 'manual_occurrence' : 'auto_recurrence',
            'ScheduleMode' => $state === 'monthly' ? 'date' : 'count',
        ]);
        if ($state === 'package') {
            $package = CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => 1,
                'name' => 'Synthetic shared package', 'billing_mode' => 'count', 'total_sessions' => 1,
                'remaining_sessions' => 1, 'used_sessions' => 0, 'rate' => 1200, 'rate_unit' => 'session',
                'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true]);
            $course->update(['PackageID' => $package->id]);
        }
        if ($state === 'ledger_only') {
            $sessionId = DB::table('ClassSession')->insertGetId(['StudentClassID' => $course->ID,
                'SessionDate' => '2030-01-07', 'StartTime' => '20:00', 'EndTime' => '21:00', 'Status' => 'scheduled']);
            SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $sessionId,
                'event_type' => 'deduct', 'source' => 'manual', 'minutes' => 60]);
        }
        if ($state === 'attended') {
            DB::table('ClassSession')->insert(['StudentClassID' => $course->ID, 'SessionDate' => '2026-01-01',
                'StartTime' => '20:00', 'EndTime' => '21:00', 'Status' => 'attended']);
        }
        if (in_array($state, ['open_invoice', 'void_invoice', 'line_item_invoice'], true)) {
            $bill = Invoice::create(['StudentID' => $course->StudentID,
                'StudentClassID' => $state === 'line_item_invoice' ? null : $course->ID,
                'IssueDate' => '2026-01-01', 'TotalAmount' => 1200, 'PaidAmount' => 0,
                'Status' => $state === 'void_invoice' ? 'void' : 'unpaid']);
            if ($state === 'line_item_invoice') {
                InvoiceItem::create(['InvoiceID' => $bill->id, 'StudentClassID' => $course->ID,
                    'Description' => 'Synthetic shared document', 'Amount' => 1200]);
            }
        }
        if (in_array($state, ['pending_report', 'confirmed_report'], true)) {
            PaymentReport::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
                'reported_by_name' => 'Synthetic payer', 'payment_date' => '2026-01-01',
                'payment_method' => 'cash', 'reported_amount' => 1200,
                'status' => $state === 'pending_report' ? 'pending' : 'confirmed',
                'report_token_hash' => hash('sha256', $state), 'token_expires_at' => now()->addDay()]);
        }
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['duration_hours' => 2])
            ->assertOk()->assertJsonPath('TotalHours', 1)->assertJsonPath('Charge', 1200);
        $this->assertSame(1, (int) $course->refresh()->TotalHours);
        if (isset($bill)) {
            $this->assertSame(1200, (int) $bill->refresh()->TotalAmount);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_combined_rate_and_duration_edit_prices_the_final_schedule(bool $partial): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 500, 'rate_unit' => 'hour', 'StartDate' => '2030-01-07',
            'SessionCount' => 1, 'RemainingSessions' => 1, 'TotalHours' => 2, 'SessionDuration' => 120,
            'week1' => 1, 'time1' => '18:00', 'Charge' => 1000,
        ]);
        $originalId = DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled', 'session_charge' => 1000,
        ]);

        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, [
            'rate_per_30min' => 600, 'duration_hours' => 1, 'force_partial_rebuild' => $partial,
        ])->assertOk()->assertJsonPath('TotalHours', 1)->assertJsonPath('Charge', 600);
        $lessons = DB::table('ClassSession')->where('StudentClassID', $course->ID)->where('Status', 'scheduled')->get();
        $this->assertCount(1, $lessons);
        $this->assertSame('19:00:00', $lessons->first()->EndTime);
        if ($partial) {
            $this->assertSame($originalId, (int) $lessons->first()->id);
            $this->assertSame(600, (int) $lessons->first()->session_charge);
        } else {
            $this->assertNotEquals($originalId, $lessons->first()->id);
            $this->assertNull($lessons->first()->session_charge);
        }
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_successive_rate_edits_keep_the_weekday_standard_for_a_shortened_exception(bool $changeCount): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 500, 'rate_unit' => 'hour', 'StartDate' => '2030-01-07',
            'SessionCount' => 4, 'RemainingSessions' => 4, 'TotalHours' => 8, 'Charge' => 3750,
            'week' => 1, 'time' => '18:00', 'SessionDuration' => 150,
            'week1' => 3, 'time1' => '18:00', 'duration1' => 90,
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
            'StartTime' => '18:00', 'EndTime' => '20:30', 'Status' => 'scheduled',
        ]);
        $exception = DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-09',
            'StartTime' => '18:00', 'EndTime' => '19:00', 'Status' => 'scheduled',
            'IsContractException' => 1, 'session_charge' => 500,
        ]);

        $hours = $changeCount ? 4 : 8;
        $countEdit = $changeCount ? ['sessions_purchased' => 2, 'remaining_sessions' => 2] : [];
        foreach ([600, 600, 800] as $rate) {
            $charge = (int) (($hours - 0.5) * $rate);
            $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['rate_per_30min' => $rate] + $countEdit)
                ->assertOk()->assertJsonPath('TotalHours', $hours)->assertJsonPath('Charge', $charge);
            $this->assertSame(90, $course->refresh()->resolveSessionDurationForWeekday(3));
            $this->assertSame($rate, (int) DB::table('ClassSession')->where('id', $exception)->value('session_charge'));
        }
    }

    public function test_hourly_rate_edit_reprices_shortened_sessions_and_the_contract_together(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 750, 'rate_unit' => 'hour', 'SessionCount' => 9,
            'RemainingSessions' => 9, 'TotalHours' => 18, 'SessionDuration' => 120,
            'Charge' => 12000,
        ]);
        $ids = [];
        foreach (['2030-01-07', '2030-01-14'] as $date) {
            $ids[] = DB::table('ClassSession')->insertGetId([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '19:00',
                'Status' => 'scheduled', 'session_charge' => 750,
            ]);
        }

        $edit = $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['rate_per_30min' => 825])
            ->assertOk();
        $audit = \App\Models\ScheduleAuditLog::where('session_id', $ids[0])->where('action_type', 'update')->latest('id')->firstOrFail();
        $this->assertSame(750, (int) $audit->old_data['session_charge']);
        $this->assertSame(825, (int) $audit->new_data['session_charge']);
        $this->assertSame(1, (int) $audit->branch_id);
        $this->assertSame((int) \App\Models\AuthToken::where('token', $token)->value('user_id'), (int) $audit->operator_id);
        foreach ($ids as $id) {
            $this->authJson('PATCH', "/api/v1/class-sessions/{$id}", $token, [
                'status' => 'scheduled', 'end_time' => '19:00',
            ])->assertOk();
        }
        $this->assertSame(13200, (int) $course->refresh()->Charge);
        $edit->assertJsonPath('Charge', 13200);
        $this->assertSame([825, 825], DB::table('ClassSession')->where('StudentClassID', $course->ID)
            ->orderBy('SessionDate')->pluck('session_charge')->map(fn ($charge) => (int) $charge)->all());
    }

    public function test_rate_change_keeps_fixed_overrides_and_completed_lesson_prices(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 750, 'rate_unit' => 'hour', 'SessionCount' => 4, 'TotalHours' => 8,
            'Charge' => 4500, 'SessionDuration' => 120,
        ]);
        foreach ([['scheduled', 900], ['completed', 750]] as $index => [$status, $fee]) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $course->ID, 'SessionDate' => '2030-01-' . (14 + $index),
                'StartTime' => '18:00', 'EndTime' => '19:00', 'Status' => $status, 'session_charge' => $fee,
            ]);
        }

        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['rate_per_30min' => 825])
            ->assertOk()->assertJsonPath('Charge', 5100);
        $this->assertSame([900, 750], DB::table('ClassSession')->where('StudentClassID', $course->ID)
            ->orderBy('SessionDate')->pluck('session_charge')->map(fn ($charge) => (int) $charge)->all());
    }

    public function test_hourly_quantity_edit_keeps_a_real_per_lesson_adjustment(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1, 'StartDate' => '2030-01-07',
            'RemainingSessions' => 1, 'TotalHours' => 1, 'SessionDuration' => 60, 'Charge' => 1000,
        ]);
        DB::table('ClassSession')->insert(['StudentClassID' => $course->ID, 'SessionDate' => '2030-01-07',
            'StartTime' => '20:00', 'EndTime' => '21:00', 'Status' => 'scheduled', 'session_charge' => 1000]);
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['duration_hours' => 2])
            ->assertOk()->assertJsonPath('TotalHours', 2)->assertJsonPath('Charge', 2200);
    }

    public function test_other_campus_cannot_change_the_hour_quantity(): void
    {
        [$token, $course] = $this->makeDirectorAndCourse([
            'Rate' => 1200, 'rate_unit' => 'hour', 'SessionCount' => 1,
            'RemainingSessions' => 1, 'TotalHours' => 1, 'SessionDuration' => 60, 'Charge' => 1200,
        ]);
        $course->student->update(['CampusID' => 2]);
        $this->authJson('PUT', "/api/v1/student-classes/{$course->ID}", $token, ['duration_hours' => 2])->assertForbidden();
        $this->assertSame(1, (int) $course->refresh()->TotalHours);
        $this->assertSame(1200, (int) $course->Charge);
    }

    private function authJson(string $method, string $url, string $token, array $payload = [])
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->json($method, $url, $payload);
    }
}
