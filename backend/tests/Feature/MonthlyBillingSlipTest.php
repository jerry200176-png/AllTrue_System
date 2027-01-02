<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\FeeCharge;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentClassPricingAmendment;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlyBillingSlipTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_monthly_slip_uses_five_billable_sessions_when_stored_charge_is_four(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-31 09:00:00', 'Asia/Taipei'));

        $token = $this->createDirectorToken();
        $student = Student::create([
            'name' => '月結回歸測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-07-01',
            'EndDate' => '2026-07-31',
            'TotalHours' => 10,
            'Charge' => 6000,
            'Paid' => 0,
            'Rate' => 1500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'SessionDuration' => 120,
            'RemainingSessions' => 0,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
            'settlement_day' => 17,
            'monthly_sessions' => 4,
            'rate_unit' => 'session',
        ]);

        foreach (['2026-07-01', '2026-07-09', '2026-07-15', '2026-07-22', '2026-07-29'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }
        foreach (['leave', 'cancelled', 'scheduled'] as $status) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-07-30',
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => $status,
            ]);
        }

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-07-17',
            'DueDate' => '2026-07-17',
            'TotalAmount' => 6000,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-07',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '月結費用 2026年7月',
            'Amount' => 6000,
            'PeriodStart' => '2026-07-08',
            'PeriodEnd' => '2026-08-06',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/alerts/tuition-slip/{$course->ID}");

        $response->assertOk();
        $response->assertJsonPath('charge', 7500);
        $response->assertJsonPath('period_sessions', 5);
        $response->assertJsonCount(5, 'sessions');
        $response->assertJsonPath('billing_period', '2026-07');
        $response->assertJsonPath('sessions.0.date', '2026-07-01');
        $response->assertJsonPath('sessions.0.start_time', '18:00');
        $this->assertSame($response->json('subject'), $response->json('sessions.0.subject'));

        $alerts = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/alerts/tuition?branch_id=1');

        $alerts->assertOk();
        $row = collect($alerts->json())->firstWhere('id', (int) $course->ID);
        $this->assertNotNull($row);
        $this->assertSame(7500, (int) $row['charge']);
        $this->assertTrue((bool) $row['invoice_amount_discrepancy']);
        $this->assertSame(6000, (int) $row['invoice_stored_amount']);
        $this->assertSame(7500, (int) $row['invoice_computed_amount']);
        $this->assertSame(5, (int) $row['invoice_period_sessions']);

        $invoiceSlip = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/invoices/{$invoice->id}/slip-data");

        // 單價: the billed course's rate rides along for display (1500 a lesson here).
        $this->assertEquals(1500, $invoiceSlip->json('items.0.unit_price'));
        $this->assertSame('session', $invoiceSlip->json('items.0.unit_price_unit'));
        $invoiceSlip->assertOk()
            ->assertJsonPath('total_amount', 7500)
            ->assertJsonPath('stored_total_amount', 6000)
            ->assertJsonPath('computed_total_amount', 7500)
            ->assertJsonPath('amount_discrepancy', true)
            ->assertJsonPath('period_sessions', 5)
            ->assertJsonPath('items.0.amount', 7500)
            ->assertJsonPath('items.0.period_start', '2026-07-01')
            ->assertJsonPath('items.0.period_end', '2026-07-31')
            ->assertJsonCount(5, 'sessions');

        $this->assertSame($response->json('sessions'), $invoiceSlip->json('sessions'));

        $item = $invoiceSlip->json('items.0');
        $this->assertStringContainsString('月結費用 2026年7月（5堂）', (string) $item['description']);

        $invoiceList = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/invoices?branch_id=1&student_id=' . $student->id);

        $invoiceList->assertOk()
            ->assertJsonPath('data.0.TotalAmount', 7500)
            ->assertJsonPath('data.0.stored_total_amount', 6000)
            ->assertJsonPath('data.0.amount_discrepancy', true);

        // A previously corrected header can already match the lessons while its line is stale.
        $invoice->update(['TotalAmount' => 7500]);
        $invoice->items()->update([
            'Amount' => 9000,
            'Description' => '合成月結服務明細',
            'PeriodStart' => '2026-07-01',
            'PeriodEnd' => '2026-07-29',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 7500)
            ->assertJsonPath('amount_discrepancy', false)
            ->assertJsonPath('items.0.amount', 7500)
            ->assertJsonPath('items.0.stored_amount', 9000)
            ->assertJsonPath('items.0.description', '合成月結服務明細')
            ->assertJsonPath('items.0.period_start', '2026-07-01')
            ->assertJsonPath('items.0.period_end', '2026-07-29')
            ->assertJsonCount(5, 'sessions');
        $this->assertDatabaseHas('InvoiceItem', ['InvoiceID' => $invoice->id, 'Amount' => 9000]);

        // The monthly total cannot replace a line for a service window that excludes a billed lesson.
        $invoice->items()->update(['Amount' => 6000, 'PeriodEnd' => '2026-07-22']);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 7500)
            ->assertJsonPath('items.0.amount', 6000)
            ->assertJsonPath('items.0.period_end', '2026-07-22');

        // The sole line still belongs to a different course if it has a different course ID.
        $otherCourse = $course->replicate();
        $otherCourse->save();
        $invoice->items()->update(['StudentClassID' => $otherCourse->ID, 'Amount' => 9000, 'PeriodEnd' => '2026-07-29']);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 7500)
            ->assertJsonPath('items.0.amount', 9000)
            ->assertJsonPath('items.0.description', '合成月結服務明細')
            ->assertJsonPath('items.0.period_end', '2026-07-29');

        $this->seed = (int) (getenv('ERIS_SEED') ?: 5541);
        $lineCourseIds = [null, $course->ID, $otherCourse->ID];
        $this->limitTo(32)
            ->forAll(Generators::choose(0, 20000), Generators::choose(0, 2), Generators::choose(27, 31))
            ->then(function (int $storedAmount, int $link, int $lastDay) use ($invoice, $lineCourseIds): void {
                $serviceEnd = '2026-07-' . $lastDay;
                $invoice->items()->update([
                    'StudentClassID' => $lineCourseIds[$link],
                    'Amount' => $storedAmount,
                    'PeriodEnd' => $serviceEnd,
                ]);
                // Five held lessons cost 1,500 each. The last falls on July 29.
                $expected = $link !== 2 && $lastDay >= 29 ? 7500 : $storedAmount;
                $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
                    ->assertOk()
                    ->assertJsonPath('total_amount', 7500)
                    ->assertJsonPath('items.0.amount', $expected)
                    ->assertJsonPath('items.0.stored_amount', $storedAmount)
                    ->assertJsonPath('items.0.period_end', $serviceEnd);
                $this->assertDatabaseHas('InvoiceItem', [
                    'InvoiceID' => $invoice->id,
                    'StudentClassID' => $lineCourseIds[$link],
                    'Amount' => $storedAmount,
                    'PeriodEnd' => $serviceEnd,
                ]);
            });
    }

    public function test_monthly_slip_keeps_stored_charge_when_period_has_no_billable_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-31 09:00:00', 'Asia/Taipei'));

        $token = $this->createDirectorToken('director-monthly-fallback@example.com');
        $student = Student::create([
            'name' => '月結無堂次回歸測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-07-01',
            'EndDate' => '2026-07-31',
            'TotalHours' => 8,
            'Charge' => 6000,
            'Paid' => 0,
            'Rate' => 1500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'SessionDuration' => 120,
            'RemainingSessions' => 0,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
            'settlement_day' => 17,
            'monthly_sessions' => 4,
            'rate_unit' => 'session',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/alerts/tuition-slip/{$course->ID}");

        $response->assertOk();
        $response->assertJsonPath('charge', 6000);
        $response->assertJsonPath('period_sessions', 0);
        $response->assertJsonCount(0, 'sessions');
    }

    public function test_monthly_slip_lists_planned_dates_when_period_has_no_attended_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-02 09:00:00', 'Asia/Taipei'));

        $token = $this->createDirectorToken('director-monthly-planned@example.com');
        $student = Student::create([
            'name' => '月結預排日期測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-08-01',
            'EndDate' => '2026-08-31',
            'TotalHours' => 8,
            'Charge' => 6000,
            'Paid' => 1,
            'Rate' => 1500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'date',
            'SessionCount' => 4,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
            'settlement_day' => 17,
            'monthly_sessions' => 4,
            'rate_unit' => 'session',
        ]);
        foreach ([['2026-08-03', 'scheduled'], ['2026-08-10', 'scheduled'], ['2026-08-17', 'cancelled'], ['2026-08-24', 'leave']] as [$date, $status]) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => $status,
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-08-01',
            'DueDate' => '2026-08-17',
            'TotalAmount' => 6000,
            'PaidAmount' => 6000,
            'Status' => 'paid',
            'billing_period' => '2026-08',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '月結費用 2026年8月',
            'Amount' => 6000,
            'PeriodStart' => '2026-08-01',
            'PeriodEnd' => '2026-08-31',
        ]);

        \Illuminate\Support\Facades\DB::table('Subject')->updateOrInsert(['id' => 1], ['Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 1]);
        \Illuminate\Support\Facades\Cache::store('array')->flush();
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonCount(2, 'sessions')
            ->assertJsonPath('sessions.0.date', '2026-08-03')
            ->assertJsonPath('sessions.1.date', '2026-08-10')
            ->assertJsonPath('total_amount', 6000)
            ->assertJsonPath('items.0.description', '數學月結費用 2026年8月'); // in-app #445

        // No billed lessons in August cannot justify zeroing an explicit September line.
        $course->update(['EndDate' => '2026-09-30']);
        ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-09-07',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'attended',
        ]);
        $invoice->update(['Status' => 'unpaid', 'TotalAmount' => 0, 'PaidAmount' => 0]);
        $invoice->items()->update(['Amount' => 1500, 'PeriodStart' => '2026-09-01', 'PeriodEnd' => '2026-09-30']);
        $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('computed_total_amount', 0)
            ->assertJsonPath('amount_discrepancy', false)
            ->assertJsonPath('items.0.amount', 1500)
            ->assertJsonPath('items.0.period_start', '2026-09-01');
    }

    public function test_prepaid_next_period_slip_lists_dates_in_item_service_range(): void
    {
        // #3445: billing_period is the month the service starts in (8/30 → 2026-08)
        // while the course starts 9/1; the slip must use the item's service range.
        Carbon::setTestNow(Carbon::parse('2026-08-25 09:00:00', 'Asia/Taipei'));

        $token = $this->createDirectorToken('director-monthly-prepaid@example.com');
        $student = Student::create([
            'name' => '月結預繳下期測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-09-01',
            'EndDate' => '2026-09-30',
            'TotalHours' => 8,
            'Charge' => 6600,
            'Paid' => 0,
            'Rate' => 1650,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'date',
            'SessionCount' => 4,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
            'settlement_day' => 30,
            'monthly_sessions' => 4,
            'rate_unit' => 'session',
        ]);
        foreach ([['2026-09-01', 'attended'], ['2026-09-08', 'scheduled'], ['2026-09-15', 'cancelled'], ['2026-09-22', 'rescheduled'], ['2026-09-29', 'scheduled']] as [$date, $status]) {
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => $status,
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $course->ID,
            'IssueDate' => '2026-08-20',
            'DueDate' => '2026-08-30',
            'TotalAmount' => 6600,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-08',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '月結費用 2026年8月',
            'Amount' => 6600,
            'PeriodStart' => '2026-08-30',
            'PeriodEnd' => '2026-09-14',
        ]);
        // MonthlySplit shape: a second bounded item for the same course.
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'StudentClassID' => $course->ID,
            'Description' => '月結費用 2026年9月',
            'Amount' => 0,
            'PeriodStart' => '2026-09-15',
            'PeriodEnd' => '2026-09-28',
        ]);
        // A second, non-course line (material fee) must not hide the course item's range.
        InvoiceItem::create([
            'InvoiceID' => $invoice->id,
            'Description' => '教材費',
            'Amount' => 300,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonCount(3, 'sessions')
            ->assertJsonPath('sessions.0.date', '2026-09-01')
            ->assertJsonPath('sessions.0.status', 'attended')
            ->assertJsonPath('sessions.2.date', '2026-09-22')
            ->assertJsonPath('items.0.period_start', '2026-08-30');

        // Course Management opens the same notice by course id (tuition slip).
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonCount(3, 'sessions')
            ->assertJsonPath('sessions.0.date', '2026-09-01');
    }

    public function test_paid_monthly_slip_lists_held_and_upcoming_lessons(): void
    {
        // #3525: a paid (fixed-amount) invoice covers the whole period, so the
        // slip lists held lessons plus the ones still to come — not a stale past 排定.
        Carbon::setTestNow(Carbon::parse('2026-08-10 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-paid-upcoming@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結已繳預排測試', '2026-08-01', '2026-08-31');
        foreach ([['2026-08-03', 'attended'], ['2026-08-05', 'scheduled'], ['2026-08-10', 'scheduled'], ['2026-08-17', 'scheduled'], ['2026-08-24', 'leave']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-01', 'DueDate' => '2026-08-17',
            'TotalAmount' => 6000, 'PaidAmount' => 6000, 'Status' => 'paid', 'billing_period' => '2026-08',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用 2026年8月', 'Amount' => 6000, 'PeriodStart' => '2026-08-01', 'PeriodEnd' => '2026-08-31']);

        $dates = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->json('sessions.*.date');
        $this->assertSame(['2026-08-03', '2026-08-10', '2026-08-17'], $dates);
    }

    public function test_preloaded_slips_do_not_query_each_course_again(): void
    {
        $this->travelTo(Carbon::parse('2026-08-10'));
        $billing = app(\App\Services\MonthlyBillingService::class);
        $courses = [];
        foreach (['A', 'B', 'C'] as $name) {
            [, $course] = $this->makeMonthlyCourse($name, '2026-07-30', '2026-08-28');
            $courses[] = $course;
            foreach ([['07-29', 'completed'], ['07-31', 'completed'], ['08-05', 'scheduled'],
                      ['08-10', 'scheduled'], ['08-28', 'attended'], ['08-30', 'scheduled']] as [$day, $status]) {
                ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-'.$day, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
            }
        }
        $params = ['2026-08', '2026-07-28', '2026-08-12', true];
        $uncached = $billing->slipSessionDetailsForPeriod($courses[0], ...$params);
        $this->assertSame(['2026-07-31', '2026-08-10'], array_column($uncached, 'date'));
        $db = \Illuminate\Support\Facades\DB::connection();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $billing->preloadSessions(array_map(fn ($course) => $course->ID, $courses));
            foreach ($courses as $index => $course) {
                $slip = $billing->slipSessionDetailsForPeriod($course, ...$params);
                $this->assertSame(array_column($uncached, 'date'), array_column($slip, 'date'));
                if ($index === 0) {
                    $this->assertSame($uncached, $slip);
                }
            }
            $queries = array_filter($db->getQueryLog(), fn ($q) => str_contains(strtolower($q['query']), 'from `classsession`'));
            $this->assertCount(1, $queries);
        } finally {
            $billing->forgetPreloadedSessions();
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
    }

    public function test_slip_batches_pricing_amendments_and_preserves_each_lines_unit_price(): void
    {
        $token = $this->createDirectorToken('director-slip-pricing@example.com');
        [$student, $math] = $this->makeMonthlyCourse('付款單單價測試', '2026-11-01', '2026-11-30');
        $math->forceFill(['ScheduleMode' => 'count', 'Rate' => 1100])->save();
        $science = $math->replicate();
        $science->forceFill(['Rate' => 800, 'rate_unit' => 'hour'])->save();

        foreach ([
            [$math, '2026-11-01', 1200, null],
            [$math, '2026-11-08', 1600, '2026-11-09 09:00:00'],
            [$science, '2026-11-15', 950, null],
        ] as [$course, $from, $rate, $voidedAt]) {
            StudentClassPricingAmendment::create([
                'student_class_id' => $course->ID, 'effective_from' => $from, 'rate' => $rate,
                'rate_unit' => $course->rate_unit, 'source_reference' => 'test', 'reason' => '單價回歸',
                'voided_at' => $voidedAt,
            ]);
        }

        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => null, 'IssueDate' => '2026-11-01', 'DueDate' => '2026-11-30',
            'TotalAmount' => 5000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        foreach ([
            [$math, '2026-11-03', '2026-11-06'],
            [$math, '2026-11-12', '2026-11-20'],
            [$science, '2026-11-02', '2026-11-10'],
            [$science, '2026-11-12', '2026-11-22'],
            [null, '2026-11-01', '2026-11-30'],
        ] as [$course, $from, $to]) {
            InvoiceItem::create([
                'InvoiceID' => $invoice->id, 'StudentClassID' => $course?->ID, 'Description' => '付款項目',
                'Amount' => 1000, 'PeriodStart' => $from, 'PeriodEnd' => $to,
            ]);
        }

        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        try {
            $this->withToken($token)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
                ->assertOk()
                ->assertJsonPath('total_amount', 5000)
                ->assertJsonPath('items.*.unit_price', [1200, 1200, 800, null, null])
                ->assertJsonPath('items.*.unit_price_unit', ['session', 'session', 'hour', 'hour', 'session']);

            $amendmentQueries = array_filter($connection->getQueryLog(), static fn (array $query): bool =>
                str_contains($query['query'], 'student_class_pricing_amendments'));
            $this->assertCount(1, $amendmentQueries);
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }

    public function test_monthly_split_items_keep_the_requested_endpoints(): void
    {
        // #3525: SplitStart/SplitEnd off a month boundary must not widen to whole months.
        $token = $this->createDirectorToken('director-monthly-split@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結拆月測試', '2026-08-30', '2026-09-28');

        $id = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/invoices', [
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-20', 'TotalAmount' => 6600,
                'MonthlySplit' => true, 'SplitStart' => '2026-08-30', 'SplitEnd' => '2026-09-28',
            ])
            ->assertSuccessful()
            ->json('id') ?? Invoice::query()->latest('id')->value('id');

        $bounds = InvoiceItem::where('InvoiceID', $id)->orderBy('PeriodStart')->get()
            ->map(fn ($i) => [Carbon::parse($i->PeriodStart)->toDateString(), Carbon::parse($i->PeriodEnd)->toDateString(), (int) $i->Amount])
            ->all();
        $this->assertSame([['2026-08-30', '2026-08-31', 3300], ['2026-09-01', '2026-09-28', 3300]], $bounds);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/invoices', [
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-20', 'TotalAmount' => 6600,
                'MonthlySplit' => true, 'SplitStart' => '2026-08-20', 'SplitEnd' => '2026-08-10',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('SplitEnd');
    }

    public function test_partly_paid_slip_uses_item_range_and_unpaid_equal_total_stays_billed_only(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-12 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-range-upcoming@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結期間預排測試', '2026-08-01', '2026-08-31');
        foreach ([['2026-08-05', 'attended'], ['2026-08-11', 'attended'], ['2026-08-15', 'scheduled'], ['2026-08-25', 'scheduled']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $slipDates = function (string $status, int $paid) use ($student, $course, $token): array {
            $invoice = Invoice::create([
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-01', 'DueDate' => '2026-08-17',
                'TotalAmount' => 3000, 'PaidAmount' => $paid, 'Status' => $status, 'billing_period' => '2026-08',
            ]);
            InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 3000, 'PeriodStart' => '2026-08-10', 'PeriodEnd' => '2026-08-20']);

            return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")->assertOk()->json('sessions.*.date');
        };

        // Partly paid: fixed amount → held + upcoming inside the 8/10–8/20 item range only.
        $this->assertSame(['2026-08-11', '2026-08-15'], $slipDates('partial', 1000));
        // Unpaid with total equal to the held lessons, and void: still billed-only.
        $this->assertSame(['2026-08-05', '2026-08-11'], $slipDates('unpaid', 0));
        $this->assertSame(['2026-08-05', '2026-08-11'], $slipDates('void', 0));

        // Paid but nothing inside the item range: stays empty, never widens to 8/25.
        ClassSession::where('StudentClassID', $course->ID)->whereIn('SessionDate', ['2026-08-11', '2026-08-15'])->delete();
        $this->assertSame([], $slipDates('paid', 3000));
    }

    public function test_unpaid_cross_month_slip_lists_held_and_upcoming_lessons(): void
    {
        // A cross-month service cycle keeps its agreed amount even while unpaid,
        // so the slip covers the cycle's upcoming lessons as well.
        Carbon::setTestNow(Carbon::parse('2026-09-01 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-cross-upcoming@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結跨月未繳測試', '2026-08-30', '2026-09-28');
        foreach ([['2026-08-30', 'attended'], ['2026-09-07', 'scheduled'], ['2026-09-14', 'scheduled']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-25', 'DueDate' => '2026-08-30',
            'TotalAmount' => 6600, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-08',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 6600, 'PeriodStart' => '2026-08-30', 'PeriodEnd' => '2026-09-28']);

        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $dates = ['2026-08-30', '2026-09-07', '2026-09-14'];

        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 6600)
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('items.0.unit_price', null)
            ->assertJsonPath('sessions.*.date', $dates);

        $this->withHeaders($headers)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('payable_outstanding', 6600)
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('billing_period_start', '2026-08-30')
            ->assertJsonPath('billing_period_end', '2026-09-28')
            ->assertJsonPath('period_sessions', null)
            ->assertJsonPath('unit_price', null)
            ->assertJsonPath('sessions.*.date', $dates);
    }

    public function test_fixed_monthly_slips_keep_the_same_amount_and_dates_across_entry_points(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-fixed-slip-property@example.com');
        [$student, $course] = $this->makeMonthlyCourse('固定金額跨月繳費單', '2026-10-29', '2026-11-30');
        $dates = ['2026-10-30', '2026-11-10', '2026-11-13', '2026-11-20'];
        foreach ($dates as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-30', 'TotalAmount' => 10000, 'PaidAmount' => 0,
            'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        $item = InvoiceItem::create([
            'InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用',
            'Amount' => 10000, 'PeriodStart' => '2026-10-31', 'PeriodEnd' => '2026-11-30',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $this->seed = (int) (getenv('ERIS_SEED') ?: 5866);
        $this->limitTo(24)
            ->forAll(Generators::choose(2500, 25000), Generators::choose(29, 30), Generators::choose(9, 30)) // the 10-30 lesson keeps the cycle cross-month
            ->then(function (int $amount, int $startDay, int $endDay) use ($course, $invoice, $item, $dates): void {
                $start = sprintf('2026-10-%02d', $startDay);
                $end = sprintf('2026-11-%02d', $endDay);
                $covered = array_values(array_filter($dates, fn (string $date) => $date >= $start && $date <= $end));
                $invoice->update(['TotalAmount' => $amount]);
                $item->update(['Amount' => $amount, 'PeriodStart' => $start, 'PeriodEnd' => $end]);

                $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
                    ->assertOk()
                    ->assertJsonPath('remaining', $amount)
                    ->assertJsonPath('whole_invoice_total', true)
                    ->assertJsonPath('items.0.unit_price', null)
                    ->assertJsonPath('sessions.*.date', $covered);

                $this->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
                    ->assertOk()
                    ->assertJsonPath('payable_outstanding', $amount)
                    ->assertJsonPath('whole_invoice_total', true)
                    ->assertJsonPath('billing_period_start', $start)
                    ->assertJsonPath('billing_period_end', $end)
                    ->assertJsonPath('period_sessions', null)
                    ->assertJsonPath('unit_price', null)
                    ->assertJsonPath('sessions.*.date', $covered);

                $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'TotalAmount' => $amount, 'Status' => 'unpaid']);
                $this->assertDatabaseHas('InvoiceItem', ['id' => $item->id, 'Amount' => $amount, 'PeriodStart' => $start, 'PeriodEnd' => $end]);
            });
    }

    public function test_bill_starting_days_before_its_month_with_no_lesson_there_is_priced_by_held_lessons(): void
    {
        // A renewal dated the day after the last lesson (10-31) for November: every lesson is in November, so the bill
        // is November's. Three held lessons and one leave owe three lessons, with the unit price on the slip.
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-early-start@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結提早幾天起算測試', '2026-10-31', '2026-11-30');
        foreach ([['2026-11-10', 'attended'], ['2026-11-13', 'attended'], ['2026-11-20', 'attended'], ['2026-11-27', 'leave']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01', 'DueDate' => '2026-11-30',
            'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 6000, 'PeriodStart' => '2026-10-31', 'PeriodEnd' => '2026-11-30']);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $dates = ['2026-11-10', '2026-11-13', '2026-11-20'];

        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 4500)
            ->assertJsonPath('remaining', 4500)
            ->assertJsonPath('whole_invoice_total', false)
            ->assertJsonPath('period_sessions', 3)
            ->assertJsonPath('items.0.unit_price', 1500)
            ->assertJsonPath('sessions.*.date', $dates);
        $this->withHeaders($headers)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('payable_outstanding', 4500)
            ->assertJsonPath('whole_invoice_total', false)
            ->assertJsonPath('unit_price', 1500)
            ->assertJsonPath('sessions.*.date', $dates);

        // A lesson held in those early days makes it a real two-month cycle: the agreed total stays.
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-10-31', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 6000)
            ->assertJsonPath('whole_invoice_total', true);

        // A range that stops before the month (and the contract) ends leaves later lessons to another bill: fixed too.
        ClassSession::where('StudentClassID', $course->ID)->where('SessionDate', '2026-10-31')->delete();
        InvoiceItem::where('InvoiceID', $invoice->id)->update(['PeriodEnd' => '2026-11-15']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 6000)
            ->assertJsonPath('whole_invoice_total', true);

        // A second line (a split bill) keeps the agreed total as well.
        InvoiceItem::where('InvoiceID', $invoice->id)->update(['PeriodEnd' => '2026-11-30']);
        $second = InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 0, 'PeriodStart' => '2026-10-31', 'PeriodEnd' => '2026-10-31']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()->assertJsonPath('total_amount', 6000)->assertJsonPath('whole_invoice_total', true);
        $second->delete();

        // Paid after one lesson: the two lessons held later are flagged, as on any month bill.
        \App\Models\Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 1500, 'PaidAt' => '2026-11-11', 'Method' => 'cash']);
        $invoice->update(['TotalAmount' => 1500, 'PaidAmount' => 1500, 'Status' => 'paid']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()->assertJsonPath('amount_discrepancy', true)->assertJsonPath('computed_total_amount', 4500)
            ->assertJsonPath('total_amount', 1500);
    }

    public function test_bill_running_days_past_its_month_to_the_contract_end_is_priced_by_held_lessons(): void
    {
        // #6999: a November bill whose contract ends 12-05, registered 12-02 with no lesson in December: owed is the held
        // lessons (three), never the issue-time total.
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-late-end@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結合約迄日跨月測試', '2026-11-01', '2026-12-05');
        foreach ([['2026-11-10', 'attended'], ['2026-11-13', 'attended'], ['2026-11-20', 'attended'], ['2026-11-27', 'cancelled']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01', 'DueDate' => '2026-11-30',
            'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 6000, 'PeriodStart' => '2026-11-01', 'PeriodEnd' => '2026-12-05']);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()->assertJsonPath('total_amount', 4500)->assertJsonPath('whole_invoice_total', false);

        // A lesson held in those last days makes it a real two-month cycle: the agreed total stays.
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-12-03', 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()->assertJsonPath('total_amount', 6000)->assertJsonPath('whole_invoice_total', true);
    }

    public function test_tuition_slip_with_two_owing_periods_uses_the_payable_period(): void
    {
        // #3888 review (Codex P1 r4254441859): the slip asks for the payable bill's amount, so its period
        // and deadline are that bill's (the oldest owing period), never the newest open invoice's. The deadline is the
        // bill's stored DueDate (08-30, not settlement_day 17), Codex P1 r4254523790.
        Carbon::setTestNow(Carbon::parse('2026-09-20 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-two-periods@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月結兩期未繳測試', '2026-08-01', '2026-09-30');
        $ids = [];
        $due = ['2026-08' => '2026-08-30', '2026-09' => '2026-09-17'];
        foreach ($due as $period => $dueDate) {
            $ids[$period] = Invoice::create([
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => $period . '-01', 'DueDate' => $dueDate,
                'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => $period,
            ])->id;
        }

        $slip = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")->assertOk()->json();
        $period = $slip['payable_billing_period'];
        $this->assertSame('2026-08', $period, 'with #3888 the payable bill is the oldest owing period');
        $this->assertSame($ids[$period] ?? null, $slip['payable_invoice_id']);
        $this->assertSame([$period, $due[$period] ?? null], [$slip['billing_period'], $slip['due_date']]);
    }

    public function test_fixed_legacy_monthly_slips_keep_the_billing_period_without_item_dates(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-fixed-without-item@example.com');
        [$student, $course] = $this->makeMonthlyCourse('固定月結舊帳單', '2026-11-01', '2026-11-30');
        $course->forceFill(['Rate' => 0])->save();
        ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-11-07',
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-30', 'TotalAmount' => 2500, 'PaidAmount' => 0,
            'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $this->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('billing_period_start', '2026-11-01')
            ->assertJsonPath('billing_period_end', '2026-11-30')
            ->assertJsonPath('payable_outstanding', 2500)
            ->assertJsonPath('sessions.*.date', ['2026-11-07']);
        $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('billing_period', '2026-11')
            ->assertJsonPath('remaining', 2500)
            ->assertJsonPath('sessions.*.date', ['2026-11-07']);
    }

    public function test_fixed_monthly_invoice_can_take_its_service_range_from_its_only_course_line(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-fixed-with-line-course@example.com');
        [$student, $course] = $this->makeMonthlyCourse('明細綁定課程的月結帳單', '2026-10-28', '2026-11-30');
        foreach (['2026-10-29', '2026-11-08'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-30', 'TotalAmount' => 2500, 'PaidAmount' => 0,
            'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        InvoiceItem::create([
            'InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用',
            'Amount' => 2500, 'PeriodStart' => '2026-10-31', 'PeriodEnd' => '2026-11-30',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('remaining', 2500)
            ->assertJsonPath('items.0.unit_price', null)
            ->assertJsonPath('sessions.*.date', ['2026-11-08']);
    }

    public function test_course_slip_with_an_invalid_legacy_bill_month_only_shows_its_own_course_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-fixed-invalid-month@example.com');
        [$student, $course] = $this->makeMonthlyCourse('帳單月份無效的月結課', '2026-10-01', '2026-11-30');
        [, $otherCourse] = $this->makeMonthlyCourse('不同學籍的月結課', '2026-11-01', '2026-11-30');
        foreach ([[$course, '2026-10-31'], [$course, '2026-11-08'], [$otherCourse, '2026-11-09']] as [$lessonCourse, $date]) {
            ClassSession::create([
                'StudentClassID' => $lessonCourse->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-30', 'TotalAmount' => 2500, 'PaidAmount' => 0,
            'Status' => 'unpaid', 'billing_period' => 'legacy',
        ]);
        $item = InvoiceItem::create([
            'InvoiceID' => $invoice->id, 'StudentClassID' => $otherCourse->ID, 'Description' => '舊帳單明細',
            'Amount' => 2500,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('sessions.*.date', ['2026-11-08']);

        // A bounded item identifies the cycle even when the invoice's month is malformed.
        $item->update(['StudentClassID' => $course->ID, 'PeriodStart' => '2026-10-30', 'PeriodEnd' => '2026-11-02']);
        $this->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('billing_period_start', '2026-10-30')
            ->assertJsonPath('billing_period_end', '2026-11-02')
            ->assertJsonPath('sessions.*.date', ['2026-10-31']);
        $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('sessions.*.date', ['2026-10-31']);
    }

    public function test_numeric_invalid_legacy_month_cannot_reprice_an_invoice_from_another_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-02 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-fixed-malformed-period@example.com');
        [$student, $course] = $this->makeMonthlyCourse('月份超過十二的舊帳單', '2026-11-01', '2027-01-31');
        foreach (['2026-11-08', '2027-01-09', '2027-01-16'] as $date) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended',
            ]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-11-01',
            'DueDate' => '2026-11-30', 'TotalAmount' => 2500, 'PaidAmount' => 0,
            'Status' => 'unpaid', 'billing_period' => '2026-13',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);

        $this->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('billing_period', '2026-11')
            ->assertJsonPath('payable_outstanding', 2500)
            ->assertJsonPath('period_sessions', null)
            ->assertJsonPath('sessions.*.date', ['2026-11-08']);
        $this->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('whole_invoice_total', true)
            ->assertJsonPath('billing_period', '2026-11')
            ->assertJsonPath('computed_total_amount', null)
            ->assertJsonPath('remaining', 2500)
            ->assertJsonPath('sessions.*.date', ['2026-11-08']);

        $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'billing_period' => '2026-13', 'TotalAmount' => 2500]);

        $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => 2501, 'Method' => 'cash'])
            ->assertUnprocessable()
            ->assertJsonPath('expected_amount', 2500);

        // A corrupt month cannot turn an unpriced legacy bill into a new liability or accept a payment.
        $invoice->update(['TotalAmount' => 0]);
        $this->postJson("/api/v1/invoices/{$invoice->id}/payments", ['Amount' => 100, 'Method' => 'cash'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'billing_period_invalid');
        $this->assertDatabaseMissing('Payment', ['InvoiceID' => $invoice->id]);
        $this->assertDatabaseHas('Invoice', ['id' => $invoice->id, 'billing_period' => '2026-13', 'TotalAmount' => 0, 'PaidAmount' => 0]);
    }

    public function test_monthly_split_cross_month_and_missing_rate_invoices_keep_their_amount(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-monthly-split-fixed@example.com');
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        // MonthlySplit 8/30–9/28 (one item per month) is one cross-month cycle: no repricing
        // from August's held lessons, and the slip lists the cycle's upcoming lessons.
        [$student, $course] = $this->makeMonthlyCourse('月結拆月固定測試', '2026-08-30', '2026-09-28');
        foreach ([['2026-08-30', 'attended'], ['2026-09-07', 'scheduled']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $this->withHeaders($headers)->postJson('/api/v1/invoices', [
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-08-25', 'TotalAmount' => 6600,
            'billing_period' => '2026-08', 'MonthlySplit' => true, 'SplitStart' => '2026-08-30', 'SplitEnd' => '2026-09-28',
        ])->assertSuccessful();
        $splitId = Invoice::where('StudentClassID', $course->ID)->value('id');
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$splitId}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 6600)
            ->assertJsonPath('sessions.*.date', ['2026-08-30', '2026-09-07']);

        // No lesson price (legacy zero rate): the stored amount is fixed, so upcoming lessons show.
        [$student2, $course2] = $this->makeMonthlyCourse('月結無單價測試', '2026-09-01', '2026-09-30');
        $course2->forceFill(['Rate' => 0, 'Charge' => 0])->save();
        foreach ([['2026-09-01', 'attended'], ['2026-09-08', 'scheduled']] as [$date, $status]) {
            ClassSession::create(['StudentClassID' => $course2->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $invoice = Invoice::create([
            'StudentID' => $student2->id, 'StudentClassID' => $course2->ID, 'IssueDate' => '2026-09-01', 'DueDate' => '2026-09-10',
            'TotalAmount' => 5000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-09',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course2->ID, 'Description' => '月結費用', 'Amount' => 5000, 'PeriodStart' => '2026-09-01', 'PeriodEnd' => '2026-09-30']);
        $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('total_amount', 5000)
            ->assertJsonPath('sessions.*.date', ['2026-09-01', '2026-09-08']);
    }

    /**
     * In-app #377/#378: an ended monthly contract with no invoice is priced by its own
     * month (3 attended September lessons), not by the month the director opens it in;
     * and director-record accepts that amount instead of a month it never covered.
     */
    public function test_ended_monthly_contract_without_invoice_is_priced_by_its_own_month(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-ended-monthly@example.com');
        [, $course] = $this->makeMonthlyCourse('月結結束測試', '2026-09-01', '2026-09-30');
        $course->update(['Rate' => 1300, 'Charge' => 5200, 'Stop' => 1, 'closed_reason' => 'settled_pending']);
        foreach (['2026-09-05' => 'leave', '2026-09-12' => 'attended', '2026-09-19' => 'attended', '2026-09-26' => 'attended', '2026-10-03' => 'attended'] as $date => $status) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status]);
        }
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
            ->assertOk()
            ->assertJsonPath('charge', 3900)
            ->assertJsonPath('period_sessions', 3);

        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $course->ID,
            'payment_date' => '2026-10-07',
            'payment_method' => 'cash',
            'amount' => 3900,
        ])->assertSuccessful();

        // Confirming that report bills the contract's own month, not October.
        $reportId = \App\Models\PaymentReport::where('StudentClassID', $course->ID)->value('id');
        $this->withHeaders($headers)->putJson("/api/v1/payment-reports/{$reportId}/confirm", [])->assertSuccessful();
        $this->assertSame(['2026-09'], Invoice::where('StudentClassID', $course->ID)->pluck('billing_period')->all());
    }

    /** @return array{0: Student, 1: StudentClass} */
    /** In-app #638: a bill for two monthly courses lists both courses' lessons, in date order, with each one's subject. */
    public function test_slip_of_a_two_course_monthly_bill_lists_every_course_lesson(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken('director-two-course-slip@example.com');
        [$student, $math] = $this->makeMonthlyCourse('月結兩科繳費單測試', '2026-11-01', '2026-11-30');
        $english = $math->replicate();
        $english->save();
        [, $stranger] = $this->makeMonthlyCourse('月結兩科別的學生', '2026-11-01', '2026-11-30');
        foreach ([[$math, '2026-11-03'], [$english, '2026-11-05'], [$math, '2026-11-10'], [$english, '2026-11-12'], [$stranger, '2026-11-04']] as [$course, $date]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'attended']);
        }
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $math->ID, 'IssueDate' => '2026-11-01', 'DueDate' => '2026-11-30',
            'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-11',
        ]);
        foreach ([$math, $english, $stranger] as $course) { // a line naming another student's course adds nothing
            InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用', 'Amount' => 3000, 'PeriodStart' => '2026-11-01', 'PeriodEnd' => '2026-11-30']);
        }

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/invoices/{$invoice->id}/slip-data")
            ->assertOk()
            ->assertJsonPath('sessions.*.date', ['2026-11-03', '2026-11-05', '2026-11-10', '2026-11-12'])
            ->assertJsonPath('sessions.*.class_session_id', ClassSession::whereIn('StudentClassID', [$math->ID, $english->ID])->orderBy('SessionDate')->pluck('id')->all());
    }

    private function makeMonthlyCourse(string $name, string $start, string $end): array
    {
        $student = Student::create(['name' => $name, 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => $start, 'EndDate' => $end, 'TotalHours' => 8, 'Charge' => 6000, 'Paid' => 0, 'Rate' => 1500,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 4, 'SessionDuration' => 120,
            'RemainingSessions' => 4, 'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'settlement_day' => 17,
            'monthly_sessions' => 4, 'rate_unit' => 'session',
        ]);

        return [$student, $course];
    }

    public function test_count_mode_slip_uses_stored_charge_even_when_rate_times_count_differs(): void
    {
        $token = $this->createDirectorToken('director-count-stale-charge@example.com');
        $student = Student::create([
            'name' => '堂數制舊金額回歸測試',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-06-29',
            'EndDate' => '2026-09-08',
            'TotalHours' => 8,
            'Charge' => 8000,
            'Paid' => 0,
            'Rate' => 1000,
            'MDate' => now(),
            'Stop' => 1,
            'closed_reason' => 'contract_amended',
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'SessionDuration' => 120,
            'RemainingSessions' => 0,
            'UsedSessions' => 4,
            'ClassType' => 'one_on_one',
            'rate_unit' => 'session',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/alerts/tuition-slip/{$course->ID}");

        $response->assertOk()
            ->assertJsonPath('schedule_mode', 'count')
            ->assertJsonPath('remaining_sessions', 0)
            ->assertJsonPath('charge', 8000); // Founder Q3 (2026-10-11): Charge is the amount; Rate x count is only a list for directors to confirm
    }

    /** #6573: two months of one course at the same amount are two debts; each is sent once, neither blocks the other. */
    public function test_two_monthly_bills_of_one_course_at_the_same_amount_are_each_sent_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-05 09:00:00', 'Asia/Taipei'));
        \Illuminate\Support\Facades\Http::fake(['api.line.me/*' => \Illuminate\Support\Facades\Http::response([], 200)]);
        $headers = ['Authorization' => 'Bearer ' . $this->createDirectorToken('director-two-months@example.com'), 'Accept' => 'application/json'];
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'tok']);
        [$student, $course] = $this->makeMonthlyCourse('兩個月同額', '2026-06-01', '2026-07-31');
        \App\Models\StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => 'Uparent1', 'campus_id' => 1,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        foreach (['2026-06' => ['2026-06-01', '2026-06-30'], '2026-07' => ['2026-07-01', '2026-07-31']] as $period => [$from, $to]) {
            $invoice = Invoice::create([
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => $to, 'DueDate' => $to,
                'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => $period,
            ]);
            InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => "月結費用 {$period}", 'Amount' => 6000, 'PeriodStart' => $from, 'PeriodEnd' => $to]);
            $bills[] = $invoice;
        }

        foreach ($bills as $bill) {
            $this->withHeaders($headers)->postJson("/api/v1/invoices/{$bill->id}/send-to-parents")->assertOk();
        }
        foreach ($bills as $bill) {
            $this->withHeaders($headers)->postJson("/api/v1/invoices/{$bill->id}/send-to-parents")->assertStatus(409);
        }
        \Illuminate\Support\Facades\Http::assertSentCount(2);
    }

    /** In-app #439: both slips carry a separate 代收款 block that never touches the tuition fields. */
    public function test_slips_show_pass_through_block_without_changing_tuition(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-31 09:00:00', 'Asia/Taipei'));
        $headers = ['Authorization' => 'Bearer ' . $this->createDirectorToken('director-pass-through@example.com'), 'Accept' => 'application/json'];
        [$student, $course] = $this->makeMonthlyCourse('代收款繳費單測試', '2026-07-01', '2026-07-31');
        $other = Student::create(['name' => '另一位學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-07-17', 'DueDate' => '2026-07-17',
            'TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-07',
        ]);
        InvoiceItem::create(['InvoiceID' => $invoice->id, 'StudentClassID' => $course->ID, 'Description' => '月結費用 2026年7月', 'Amount' => 6000, 'PeriodStart' => '2026-07-01', 'PeriodEnd' => '2026-07-31']);
        $slips = fn () => [
            $this->withHeaders($headers)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")->assertOk()->json(),
            $this->withHeaders($headers)->getJson("/api/v1/invoices/{$invoice->id}/slip-data")->assertOk()->json(),
        ];
        $tuitionOnly = fn (array $slip) => array_diff_key($slip, array_flip(['pass_through', 'pass_through_unpaid_total', 'send_snapshot']));
        // send_snapshot covers the unpaid 代收款 on purpose (#6573): a slip drawn before a fee was added must not be sent.

        [$tuitionBefore, $invoiceBefore] = $slips();
        $this->assertSame([], $tuitionBefore['pass_through']);
        $this->assertSame(0, $invoiceBefore['pass_through_unpaid_total']);

        $make = fn (array $a) => FeeCharge::create($a + ['campus_id' => 1, 'student_id' => $student->id, 'category' => 'books', 'amount' => 100, 'charged_on' => '2026-07-01', 'created_by' => 1]);
        $make(['title' => '舊的未繳', 'amount' => 300, 'charged_on' => '2026-06-20']);
        $make(['title' => '本月已繳', 'category' => 'materials', 'amount' => 200, 'charged_on' => '2026-07-02', 'paid_on' => '2026-07-10', 'paid_method' => 'cash']);
        $make(['title' => '上月已繳', 'charged_on' => '2026-06-01', 'paid_on' => '2026-06-05', 'paid_method' => 'cash']);
        $make(['title' => '已作廢', 'amount' => 999, 'voided_at' => now()]);
        $make(['title' => '別的分校', 'amount' => 888, 'campus_id' => 2]);
        $make(['title' => '別的學生', 'amount' => 777, 'student_id' => $other->id]);
        $make(['title' => '本月未繳', 'category' => 'sundry', 'charged_on' => '2026-07-05']);

        [$tuitionAfter, $invoiceAfter] = $slips();
        foreach ([$tuitionAfter, $invoiceAfter] as $slip) {
            $this->assertSame(['舊的未繳', '本月已繳', '本月未繳'], array_column($slip['pass_through'], 'title'));
            $this->assertSame(400, $slip['pass_through_unpaid_total']);
            $this->assertSame(
                ['title' => '本月已繳', 'category' => '教材費', 'amount' => 200, 'status' => 'paid', 'paid_on' => '2026-07-10'],
                $slip['pass_through'][1],
            );
            $this->assertSame(['unpaid', 'paid', 'unpaid'], array_column($slip['pass_through'], 'status'));
        }
        // Tuition fields, totals and the invoice row are exactly what they were without the charges.
        $this->assertSame($tuitionOnly($tuitionBefore), $tuitionOnly($tuitionAfter));
        $this->assertSame($tuitionOnly($invoiceBefore), $tuitionOnly($invoiceAfter));
        $this->assertSame(6000, (int) Invoice::find($invoice->id)->TotalAmount);
        $this->assertSame(0, (int) Invoice::find($invoice->id)->PaidAmount);
    }

    private function createDirectorToken(string $loginName = 'director-monthly@example.com'): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => 912345678,
        ]);
        UserCampus::create([
            'CampusID' => 1,
            'UserID' => $user->id,
            'Admin' => 1,
            'Approved' => 1,
        ]);

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }
}
