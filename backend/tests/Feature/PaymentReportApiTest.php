<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\PaymentReportTokenService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentReportApiTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── generate-link ──────────────────────────────────────────────

    public function test_director_can_generate_report_link(): void
    {
        $this->markTestSkipped('Deprecated: pay-report/generate-link public endpoints removed (reconciliation is now director-only via /api/v1/payment-reports/director-record)');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/generate-link', [
            'student_class_id' => $sc->ID,
        ]);

        $res->assertOk();
        $res->assertJsonStructure(['link', 'token', 'expires_at', 'student_name', 'charge']);
        $this->assertStringContains('/pay-report?token=', $res->json('link'));
        $this->assertEquals(8800, $res->json('charge'));
    }

    // ── formData (GET pay-report) ──────────────────────────────────

    public function test_parent_can_fetch_form_data_with_valid_token(): void
    {
        $this->markTestSkipped('Deprecated: pay-report public endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 9600, 'SessionCount' => 8]);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1);

        $res = $this->getJson('/api/v1/pay-report?token=' . urlencode($result['token']));

        $res->assertOk();
        $res->assertJsonFragment(['student_name' => $student->name]);
        $this->assertEquals(9600, $res->json('charge'));
        $this->assertEquals(8, $res->json('session_count'));
    }

    public function test_expired_token_returns_403(): void
    {
        $this->markTestSkipped('Deprecated: pay-report public endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1, 0); // 0 hour TTL = already expired

        Carbon::setTestNow(Carbon::now()->addHour());

        $res = $this->getJson('/api/v1/pay-report?token=' . urlencode($result['token']));
        $res->assertStatus(403);
    }

    // ── submit (POST pay-report) ──────────────────────────────────

    public function test_parent_can_submit_transfer_report(): void
    {
        $this->markTestSkipped('Deprecated: pay-report submit endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800]);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1);

        $res = $this->postJson('/api/v1/pay-report', [
            'token' => $result['token'],
            'payment_date' => Carbon::today()->toDateString(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '45688',
        ]);

        $res->assertStatus(201);
        $res->assertJsonFragment(['message' => '繳費回報已送出，分校對到帳後才會開收據']);

        $report = PaymentReport::first();
        $this->assertNotNull($report);
        $this->assertEquals('pending', $report->status);
        $this->assertEquals('transfer', $report->payment_method);
        $this->assertEquals('45688', $report->account_last5);
        $this->assertEquals(8800, (float) $report->reported_amount);
    }

    public function test_parent_can_submit_cash_report_without_last5(): void
    {
        $this->markTestSkipped('Deprecated: pay-report submit endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 5000]);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1);

        $res = $this->postJson('/api/v1/pay-report', [
            'token' => $result['token'],
            'payment_date' => Carbon::today()->toDateString(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ]);

        $res->assertStatus(201);
        $report = PaymentReport::first();
        $this->assertEquals('cash', $report->payment_method);
        $this->assertNull($report->account_last5);
    }

    public function test_transfer_without_last5_returns_422(): void
    {
        $this->markTestSkipped('Deprecated: pay-report submit endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1);

        $res = $this->postJson('/api/v1/pay-report', [
            'token' => $result['token'],
            'payment_date' => Carbon::today()->toDateString(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '',
        ]);

        $res->assertStatus(422);
    }

    public function test_duplicate_submit_returns_409(): void
    {
        $this->markTestSkipped('Deprecated: pay-report submit endpoint removed');

        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $tokenService = new PaymentReportTokenService();
        $result = $tokenService->generate($sc->ID, 1);

        $this->postJson('/api/v1/pay-report', [
            'token' => $result['token'],
            'payment_date' => Carbon::today()->toDateString(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ])->assertStatus(201);

        $res = $this->postJson('/api/v1/pay-report', [
            'token' => $result['token'],
            'payment_date' => Carbon::today()->toDateString(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ]);

        $res->assertStatus(409);
    }

    // ── index (director list reports) ──────────────────────────────

    public function test_director_can_list_payment_reports(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '12345',
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-token-1'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/payment-reports?branch_id=1');

        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertEquals('pending', $res->json('data.0.status'));
    }

    public function test_director_record_can_target_specific_invoice_period(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'Charge' => 8800,
            'Paid' => 0,
        ]);

        $april = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-04',
        ]);
        $may = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-05-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-05',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'invoice_id' => $may->id,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 8800,
        ]);

        $res->assertOk()
            ->assertJsonPath('invoice_id', (int) $may->id)
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('payment_id', null);

        $april->refresh();
        $may->refresh();
        $this->assertSame('unpaid', (string) $april->Status);
        $this->assertSame(0, (int) $april->PaidAmount);
        $this->assertSame('unpaid', (string) $may->Status);
        $this->assertSame(0, (int) $may->PaidAmount);

        $confirm = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson('/api/v1/payment-reports/' . $res->json('report_id') . '/confirm');
        $confirm->assertOk();

        $april->refresh();
        $may->refresh();
        $this->assertSame('unpaid', (string) $april->Status);
        $this->assertSame(0, (int) $april->PaidAmount);
        $this->assertSame('paid', (string) $may->Status);
        $this->assertSame(8800, (int) $may->PaidAmount);
    }

    /**
     * #1096 (in-app #190): a date-mode course with an unset monthly fee (Charge 0) must not
     * let a director record a NT$0 payment — the reported "金額顯示0應該顯示3000". A recorded
     * payment must be positive; the guard forces staff to set the fee first.
     */
    public function test_director_record_rejects_zero_amount(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'Charge' => 0,
            'Paid' => 0,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 0,
        ]);

        $res->assertStatus(422)->assertJsonPath('code', 'monthly_fee_unset');
        // Nothing was recorded.
        $this->assertSame(0, \App\Models\PaymentReport::where('StudentClassID', $sc->ID)->count());
        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
    }

    public function test_director_record_accepts_positive_amount_for_date_mode(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'Charge' => 3000,
            'Paid' => 0,
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 3000,
        ])->assertOk()->assertJsonPath('status', 'pending');

        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_director_record_rejects_second_pending_for_same_course(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'count',
            'Charge' => 3000,
            'Paid' => 0,
        ]);

        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $payload = [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'transfer',
            'amount' => 3000,
            'account_last5' => '12345',
        ];

        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $payload)
            ->assertOk()
            ->assertJsonPath('status', 'pending');

        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'pending_report_exists')
            ->assertJsonPath('message', '此課程已有待確認入帳的回報。請先「確認入帳」或「退回」，再登記。');
    }

    public function test_director_record_pending_receipt_forbidden_until_confirm(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'Charge' => 3000,
            'Paid' => 0,
        ]);

        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $record = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 3000,
            'note' => '8/23現金繳費收據號碼:016272',
        ]);
        $record->assertOk();
        $reportId = $record->json('report_id');
        $this->assertSame('8/23現金繳費收據號碼:016272', (string) PaymentReport::findOrFail($reportId)->note);

        $this->withHeaders($headers)
            ->getJson("/api/v1/payment-reports/{$reportId}/receipt")
            ->assertStatus(422);

        $this->withHeaders($headers)
            ->putJson("/api/v1/payment-reports/{$reportId}/confirm")
            ->assertOk();

        $this->assertSame(
            '8/23現金繳費收據號碼:016272',
            (string) Payment::where('payment_report_id', $reportId)->value('Note')
        );

        $this->withHeaders($headers)
            ->getJson("/api/v1/payment-reports/{$reportId}/receipt")
            ->assertOk()
            ->assertJsonPath('note', '8/23現金繳費收據號碼:016272');

        $students = $this->withHeaders($headers)
            ->getJson('/api/v1/students?branch_id=1&per_page=all')
            ->assertOk()
            ->json();
        $studentRow = collect($students)->firstWhere('id', $student->id);
        $this->assertSame('8/23現金繳費收據號碼:016272', $studentRow['latest_payment_note'] ?? null);
    }

    public function test_reject_pending_director_record_keeps_course_unpaid(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'Charge' => 3000,
            'Paid' => 0,
        ]);
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $record = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 3000,
        ]);
        $record->assertOk();

        $this->withHeaders($headers)->putJson(
            '/api/v1/payment-reports/' . $record->json('report_id') . '/reject',
            ['rejection_note' => '銀行查無此筆']
        )->assertOk();

        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
        $this->assertSame(0, \App\Models\Payment::query()->count());
    }

    /** #4142: a director records, confirms and rejects only for students in their own campuses. */
    public function test_director_of_another_campus_cannot_record_confirm_or_reject(): void
    {
        $own = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $other = ['Authorization' => 'Bearer ' . $this->createDirectorToken([2]), 'Accept' => 'application/json'];
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 3000, 'Paid' => 0]);
        $payload = ['student_class_id' => $sc->ID, 'payment_date' => '2026-04-28', 'payment_method' => 'cash', 'amount' => 3000];

        $this->withHeaders($other)->postJson('/api/v1/payment-reports/director-record', $payload)->assertForbidden();
        $this->withHeaders($other)->postJson('/api/v1/payment-reports/director-record-batch', [
            'payment_date' => '2026-04-28', 'payment_method' => 'cash',
            'entries' => [['student_class_id' => $sc->ID, 'amount' => 3000]],
        ])->assertJsonPath('accepted', 0)->assertJsonPath('results.0.http_status', 403);
        $this->assertSame(0, PaymentReport::query()->count());

        $reportId = $this->withHeaders($own)->postJson('/api/v1/payment-reports/director-record', $payload)
            ->assertOk()->json('report_id');
        $this->withHeaders($other)->putJson("/api/v1/payment-reports/{$reportId}/confirm")->assertForbidden();
        $this->withHeaders($other)->putJson("/api/v1/payment-reports/{$reportId}/reject", ['rejection_note' => 'x'])
            ->assertForbidden();
        $this->withHeaders($other)->postJson('/api/v1/payment-reports/confirm-batch', ['ids' => [$reportId]])
            ->assertJsonPath('accepted', 0)->assertJsonPath('results.0.http_status', 403);
        // void answered 422 (pending) to another campus before checking it, which revealed the report's state.
        $this->withHeaders($other)->putJson("/api/v1/payment-reports/{$reportId}/void", ['void_reason' => 'x'])->assertForbidden();
        $this->assertSame('pending', PaymentReport::query()->findOrFail($reportId)->status);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(0, (int) $sc->fresh()->Paid);

        // A director of several campuses, including the course's, still works end to end.
        $multi = ['Authorization' => 'Bearer ' . $this->createDirectorToken([2, 1]), 'Accept' => 'application/json'];
        $this->withHeaders($multi)->putJson("/api/v1/payment-reports/{$reportId}/confirm")->assertOk();
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_director_record_batch_creates_pending_only(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $a = $this->createCountModeClass($student->id, [
            'SubjectID' => 1,
            'Charge' => 1000,
            'Paid' => 0,
        ]);
        $b = $this->createCountModeClass($student->id, [
            'SubjectID' => 2,
            'Charge' => 2000,
            'Paid' => 0,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record-batch', [
            'payment_date' => '2026-04-28',
            'payment_method' => 'transfer',
            'note' => '今日 LINE',
            'entries' => [
                ['student_class_id' => $a->ID, 'amount' => 1000, 'account_last5' => '12345'],
                ['student_class_id' => $b->ID, 'amount' => 2000, 'account_last5' => '67890'],
            ],
        ]);

        $res->assertOk()
            ->assertJsonPath('accepted', 2)
            ->assertJsonPath('results.0.http_status', 200)
            ->assertJsonPath('results.1.http_status', 200);

        $a->refresh();
        $b->refresh();
        $this->assertSame(0, (int) $a->Paid);
        $this->assertSame(0, (int) $b->Paid);
        $this->assertSame(0, Payment::query()->count());
        $this->assertSame(2, PaymentReport::where('status', 'pending')->count());
    }

    /** #6124 item 2: with post, the director's record is recorded and posted in one request. */
    public function test_director_record_post_records_and_confirms_in_one_request_and_replays_by_key(): void
    {
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 3000, 'Paid' => 0]);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $payload = ['student_class_id' => $sc->ID, 'payment_date' => '2026-04-28', 'payment_method' => 'cash', 'amount' => 3000,
            'post' => true, 'idempotency_key' => (string) Str::uuid()];

        $first = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $payload)
            ->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(0, PaymentReport::where('status', 'pending')->count());
        $this->assertNotNull($first->json('payment_id'));

        // The answer was lost and the form sends the same key again: the first result, no second payment.
        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', $payload)
            ->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('report_id', $first->json('report_id'))->assertJsonPath('status', 'confirmed');
        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', ['amount' => 2000] + $payload)
            ->assertStatus(409)->assertJsonPath('code', 'post_key_reused');
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(1, PaymentReport::query()->count());

        // post without a key is refused before anything is written.
        $other = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 3000, 'Paid' => 0]);
        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record',
            ['student_class_id' => $other->ID, 'idempotency_key' => null] + $payload)->assertStatus(422);
        $this->assertSame(1, PaymentReport::query()->count());
    }

    public function test_director_record_post_refused_by_confirm_leaves_no_pending_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 3000, 'Paid' => 0]);
        // Make 確認入帳 refuse a report that director-record accepted (a fractional amount is a confirm-only refusal).
        PaymentReport::created(fn (PaymentReport $r) => DB::table('payment_reports')->where('id', $r->id)->update(['reported_amount' => 2999.5]));
        try {
            $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->postJson('/api/v1/payment-reports/director-record', ['student_class_id' => $sc->ID, 'payment_date' => '2026-04-28',
                    'payment_method' => 'cash', 'amount' => 3000, 'post' => true, 'idempotency_key' => (string) Str::uuid()]);
            // The batch catches the same rolled-back refusal per entry instead of failing the whole request.
            $batch = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->postJson('/api/v1/payment-reports/director-record-batch', ['payment_date' => '2026-04-28', 'payment_method' => 'cash', 'post' => true,
                    'idempotency_key' => (string) Str::uuid(), 'entries' => [['student_class_id' => $sc->ID, 'amount' => 3000]]]);
        } finally {
            PaymentReport::getEventDispatcher()->forget('eloquent.created: ' . PaymentReport::class);
        }
        $res->assertStatus(422)->assertJsonPath('code', 'fractional_amount');
        $batch->assertStatus(207)->assertJsonPath('accepted', 0)->assertJsonPath('results.0.http_status', 422)->assertJsonPath('results.0.code', 'fractional_amount');
        $this->assertSame(0, PaymentReport::query()->count()); // rolled back with the refusal: nothing was recorded
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_director_record_batch_post_confirms_each_entry_and_keeps_a_refused_one_out(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $a = $this->createCountModeClass($student->id, ['SubjectID' => 1, 'Charge' => 1000, 'Paid' => 0]);
        $b = $this->createCountModeClass($student->id, ['SubjectID' => 2, 'Charge' => 2000, 'Paid' => 0]);
        $body = ['payment_date' => '2026-04-28', 'payment_method' => 'cash', 'post' => true, 'idempotency_key' => (string) Str::uuid(),
            'entries' => [['student_class_id' => $a->ID, 'amount' => 1000], ['student_class_id' => $b->ID, 'amount' => 9000]]];
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record-batch', $body)
            ->assertStatus(207)->assertJsonPath('accepted', 1)
            ->assertJsonPath('results.0.status', 'confirmed')->assertJsonPath('results.1.http_status', 422);
        $this->assertSame(1, Payment::query()->count());
        $this->assertSame(0, PaymentReport::where('status', 'pending')->count());
        // The batch's inner request carries the signed-in director, so the posted record names who confirmed it.
        $this->assertSame((int) User::where('Name', 'TestDirector')->max('id'), (int) PaymentReport::where('status', 'confirmed')->value('confirmed_by'));

        // The same press sent again: the posted contract replays, no second payment.
        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record-batch', $body)
            ->assertStatus(207)->assertJsonPath('results.0.status', 'confirmed');
        $this->assertSame(1, Payment::query()->count());
    }

    public function test_director_record_batch_partial_failure_returns_207(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $pending = $this->createCountModeClass($student->id, [
            'SubjectID' => 1,
            'Charge' => 1000,
            'Paid' => 0,
        ]);
        $fresh = $this->createCountModeClass($student->id, [
            'SubjectID' => 2,
            'Charge' => 2000,
            'Paid' => 0,
        ]);
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $pending->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 1000,
        ])->assertOk();

        $res = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record-batch', [
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'entries' => [
                ['student_class_id' => $pending->ID, 'amount' => 1000],
                ['student_class_id' => $fresh->ID, 'amount' => 2000],
            ],
        ]);

        $res->assertStatus(207)
            ->assertJsonPath('accepted', 1)
            ->assertJsonPath('results.0.code', 'pending_report_exists')
            ->assertJsonPath('results.1.http_status', 200);
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_confirm_batch_marks_courses_paid(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $a = $this->createCountModeClass($student->id, [
            'SubjectID' => 1,
            'Charge' => 1000,
            'Paid' => 0,
        ]);
        $b = $this->createCountModeClass($student->id, [
            'SubjectID' => 2,
            'Charge' => 2000,
            'Paid' => 0,
        ]);
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $first = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $a->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 1000,
        ]);
        $second = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $b->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 2000,
        ]);
        $first->assertOk();
        $second->assertOk();

        $res = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/confirm-batch', [
            'ids' => [$first->json('report_id'), $second->json('report_id')],
        ]);

        $res->assertOk()->assertJsonPath('accepted', 2);
        $a->refresh();
        $b->refresh();
        $this->assertSame(1, (int) $a->Paid);
        $this->assertSame(1, (int) $b->Paid);
        $this->assertSame(2, Payment::query()->count());
        $this->assertSame(2, PaymentReport::where('status', 'confirmed')->count());
    }

    public function test_director_record_marks_count_package_and_all_members_paid(): void
    {
        Carbon::setTestNow('2026-05-16 12:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $pkg = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '數學理化12堂',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 12,
            'remaining_sessions' => 12,
            'used_sessions' => 0,
            'rate' => 1000,
            'rate_unit' => 'session',
            'class_type' => 'one_on_three',
            'paid' => false,
            'stop' => false,
            'enabled' => true,
        ]);
        $anchor = $this->createCountModeClass($student->id, [
            'SubjectID' => 1,
            'SessionCount' => 12,
            'RemainingSessions' => 12,
            'Rate' => 1000,
            'Charge' => 2000,
            'Paid' => 0,
            'PackageID' => $pkg->id,
            'PackageTotalSessions' => 12,
            'PackageName' => $pkg->name,
        ]);
        $other = $this->createCountModeClass($student->id, [
            'SubjectID' => 2,
            'SessionCount' => 12,
            'RemainingSessions' => 12,
            'Rate' => 1000,
            'Charge' => 2000,
            'Paid' => 0,
            'PackageID' => $pkg->id,
            'PackageTotalSessions' => 12,
            'PackageName' => $pkg->name,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $anchor->ID,
            'payment_date' => '2026-05-16',
            'payment_method' => 'cash',
            'amount' => 12000,
            'note' => '方案合繳',
        ]);

        $res->assertOk()->assertJsonPath('status', 'pending');
        $this->assertNull($res->json('payment_id'));

        $pkg->refresh();
        $anchor->refresh();
        $other->refresh();
        $this->assertFalse((bool) $pkg->paid);
        $this->assertSame(0, (int) $anchor->Paid);
        $this->assertSame(0, (int) $other->Paid);

        $confirm = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson('/api/v1/payment-reports/' . $res->json('report_id') . '/confirm');
        $confirm->assertOk();

        $invoice = Invoice::find($confirm->json('invoice_id'));
        $this->assertNotNull($invoice);
        $this->assertSame((int) $anchor->ID, (int) $invoice->StudentClassID);
        $this->assertSame(12000, (int) $invoice->TotalAmount);
        $this->assertSame('paid', (string) $invoice->Status);

        $pkg->refresh();
        $anchor->refresh();
        $other->refresh();
        $this->assertTrue((bool) $pkg->paid);
        $this->assertSame('2026-05-16', substr((string) $pkg->paid_at, 0, 10));
        $this->assertSame(1, (int) $anchor->Paid);
        $this->assertSame(1, (int) $other->Paid);
        $this->assertSame('2026-05-16', substr((string) $anchor->PayDate, 0, 10));
        $this->assertSame('2026-05-16', substr((string) $other->PayDate, 0, 10));
    }

    public function test_student_class_invoices_include_payment_date_separate_from_due_date(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'Charge' => 8800,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
        ]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'DueDate' => '2026-05-15',
            'TotalAmount' => 8800,
            'PaidAmount' => 8800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 8800,
            'PaidAt' => '2026-04-10',
            'Method' => 'cash',
            'Note' => '主任核帳登記',
        ]);
        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-10',
            'payment_method' => 'cash',
            'reported_amount' => 8800,
            'status' => 'confirmed',
            'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'invoice-detail-report'),
            'token_expires_at' => Carbon::now(),
        ]);
        Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => -8800,
            'PaidAt' => '2026-04-12',
            'Method' => 'void',
            'Note' => '沖銷紀錄不算有效付款',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/student-classes/{$sc->ID}/invoices");

        $res->assertOk()
            ->assertJsonPath('invoices.0.id', (int) $invoice->id)
            ->assertJsonPath('invoices.0.billing_period', '2026-04')
            ->assertJsonPath('invoices.0.due_date', '2026-05-15')
            ->assertJsonPath('invoices.0.paid_at', '2026-04-10')
            ->assertJsonPath('invoices.0.payment_count', 1)
            ->assertJsonPath('invoices.0.payments.0.amount', 8800)
            ->assertJsonPath('invoices.0.payments.0.receipt_no', 'RCPT-202604-' . str_pad((string) $report->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('invoices.0.payments.0.is_void', false)
            ->assertJsonPath('invoices.0.payments.1.amount', -8800)
            ->assertJsonPath('invoices.0.payments.1.is_void', true);
    }

    public function test_student_class_invoices_exclude_voided_invoices(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'Charge' => 8800,
        ]);

        $activeInvoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'DueDate' => '2026-04-15',
            'TotalAmount' => 8800,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-04',
        ]);
        $voidInvoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-05-01',
            'DueDate' => '2026-05-15',
            'TotalAmount' => 8800,
            'PaidAmount' => 0,
            'Status' => 'void',
            'billing_period' => '2026-05',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/student-classes/{$sc->ID}/invoices");

        $res->assertOk();
        $invoiceIds = collect($res->json('invoices'))->pluck('id')->all();
        $this->assertContains((int) $activeInvoice->id, $invoiceIds);
        $this->assertNotContains((int) $voidInvoice->id, $invoiceIds, 'Course management invoice list must not show void/stale invoices.');
    }

    public function test_director_record_rejects_duplicate_payment_when_course_already_paid(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'count',
            'Charge' => 8800,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
        ]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 8800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 8800,
            'PaidAt' => '2026-04-10',
            'Method' => 'cash',
            'Note' => '已核帳',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 8800,
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('code', 'course_already_paid');

        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
        $this->assertSame(1, Invoice::where('StudentClassID', $sc->ID)->count());
    }

    public function test_director_record_accepts_paid_flag_course_when_an_invoice_is_still_unpaid(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'Charge' => 8800,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
        ]);

        $paidInvoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 8800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        Payment::create([
            'InvoiceID' => $paidInvoice->id,
            'Amount' => 8800,
            'PaidAt' => '2026-04-10',
            'Method' => 'cash',
            'Note' => '已核帳',
        ]);
        $staleInvoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-05-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 0,
            'Status' => 'unpaid',
            'billing_period' => '2026-05',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'invoice_id' => $staleInvoice->id,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'amount' => 8800,
        ]);

        // Founder Q2 (2026-10-11): invoices + payments are the truth; Paid=1 does not hide the unpaid May bill.
        $res->assertOk();
        $this->assertSame(1, Payment::where('InvoiceID', $paidInvoice->id)->count());
        $this->assertSame(1, PaymentReport::where('InvoiceID', $staleInvoice->id)->count());
    }

    public function test_confirm_date_mode_reports_never_leave_two_live_invoices_for_one_course_period(): void
    {
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0, 'Charge' => 3000, 'StartDate' => '2026-04-01']);
        $confirm = fn (PaymentReport $r) => $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/payment-reports/{$r->id}/confirm");
        $mk = fn (string $tag, int $amt) => PaymentReport::create([
            'StudentID' => $sc->StudentID, 'StudentClassID' => $sc->ID, 'reported_by_name' => 'x', 'payment_date' => '2026-04-28',
            'payment_method' => 'cash', 'reported_amount' => $amt, 'status' => 'pending',
            'report_token_hash' => hash('sha256', $tag), 'token_expires_at' => Carbon::now()->addDay(),
        ]);

        // A voided same-period invoice never blocks a fresh one.
        $void = Invoice::create(['StudentID' => $sc->StudentID, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01',
            'TotalAmount' => 3000, 'PaidAmount' => 0, 'Status' => 'void', 'billing_period' => '2026-04']);
        $confirm($mk('a', 1000))->assertOk();
        $live = Invoice::where('StudentClassID', $sc->ID)->where('billing_period', '2026-04')->where('Status', '!=', 'void')->get();
        $this->assertCount(1, $live);
        $this->assertNotSame($void->id, $live->first()->id);

        // A second invoice-less report is stopped upstream (course already paid); no second live invoice appears.
        $confirm($mk('b', 1000))->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->assertSame(1, Invoice::where('StudentClassID', $sc->ID)->where('billing_period', '2026-04')->where('Status', '!=', 'void')->count());
        $this->assertSame(1, Payment::where('InvoiceID', $live->first()->id)->count());
    }

    private function recordDirect(string $token, int $classId, int $amount, ?int $invoiceId = null)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/payment-reports/director-record', array_filter([
                'student_class_id' => $classId, 'invoice_id' => $invoiceId,
                'payment_date' => '2026-04-28', 'payment_method' => 'cash', 'amount' => $amount,
            ]));
    }

    private function invoiceWithCash(StudentClass $sc, int $total, int $cash): Invoice
    {
        $invoice = Invoice::create([
            'StudentID' => $sc->StudentID, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01',
            'TotalAmount' => $total, 'PaidAmount' => $cash, 'Status' => $cash >= $total ? 'paid' : ($cash > 0 ? 'partial' : 'unpaid'),
            'billing_period' => '2026-04',
        ]);
        if ($cash > 0) {
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => $cash, 'PaidAt' => '2026-04-10', 'Method' => 'cash', 'Note' => 'x']);
        }

        return $invoice;
    }

    public function test_f7_s6_partial_course_takes_the_remainder_then_is_blocked_once_paid(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        // Paid=1 is what the writer leaves on a partial receipt: it must not block the remainder.
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1, 'PayDate' => '2026-04-10']);
        $invoice = $this->invoiceWithCash($sc, 8800, 4000);

        $reportId = $this->recordDirect($token, $sc->ID, 4800, $invoice->id)->assertOk()->json('report_id');
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/payment-reports/{$reportId}/confirm")->assertOk();
        $this->assertSame(2, Payment::where('InvoiceID', $invoice->id)->count());

        $this->recordDirect($token, $sc->ID, 100)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->assertSame(2, Payment::where('InvoiceID', $invoice->id)->count());
    }

    private function pendingReport(StudentClass $sc, Invoice $invoice, int $amount, string $tag): PaymentReport
    {
        return PaymentReport::create([
            'StudentID' => $sc->StudentID, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => 'x', 'payment_date' => '2026-04-28', 'payment_method' => 'cash',
            'reported_amount' => $amount, 'status' => 'pending', 'report_token_hash' => hash('sha256', $tag),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
    }

    public function test_f7_s6_confirm_rejects_amount_above_resolver_outstanding_in_count_and_date_mode(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $h = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        foreach (['count', 'date'] as $mode) {
            $student = $this->createStudent(1);
            $sc = $this->createCountModeClass($student->id, ['ScheduleMode' => $mode, 'Charge' => 6000, 'StartDate' => '2026-04-01', 'EndDate' => $mode === 'date' ? '2026-04-30' : null]);
            $invoice = $this->invoiceWithCash($sc, 6000, 3000);

            $over = $this->pendingReport($sc, $invoice, 6000, "over-$mode");
            $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$over->id}/confirm")
                ->assertStatus(422)->assertJsonPath('code', 'amount_exceeds_outstanding');
            $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
            $over->update(['status' => 'rejected']);

            $ok = $this->pendingReport($sc, $invoice, 3000, "ok-$mode");
            $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$ok->id}/confirm")->assertOk();
            $this->recordDirect($token, $sc->ID, 100)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        }
    }

    public function test_f7_s6_director_record_rejects_amount_above_outstanding(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 6000]);
        $invoice = $this->invoiceWithCash($sc, 6000, 3000);

        $this->recordDirect($token, $sc->ID, 6000, $invoice->id)->assertStatus(422)->assertJsonPath('code', 'amount_exceeds_outstanding');
        $this->recordDirect($token, $sc->ID, 3000, $invoice->id)->assertOk();
    }

    public function test_inapp_461_unbilled_count_course_refuses_an_entry_above_its_contract_charge(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 20000]);

        $this->recordDirect($token, $sc->ID, 22000, null)->assertStatus(422)
            ->assertJsonPath('code', 'amount_exceeds_outstanding')->assertJsonPath('expected_amount', 20000);
        $this->assertSame(0, Invoice::where('StudentClassID', $sc->ID)->count());
        $this->recordDirect($token, $sc->ID, 20000, null)->assertOk();
    }

    public function test_f7_s6_batch_confirm_second_report_for_the_same_balance_is_rejected(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 6000]);
        $invoice = $this->invoiceWithCash($sc, 6000, 3000);
        $a = $this->pendingReport($sc, $invoice, 3000, 'b1');
        $b = $this->pendingReport($sc, $invoice, 3000, 'b2');

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/payment-reports/confirm-batch', ['ids' => [$a->id, $b->id]]);

        $res->assertStatus(207)->assertJsonPath('accepted', 1)->assertJsonPath('results.1.http_status', 422);
        $this->assertSame(2, Payment::where('InvoiceID', $invoice->id)->count());
    }

    public function test_f7_s6_zero_charge_count_course_with_rate_uses_resolver_not_raw_charge(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        // Raw Charge is 0 but Rate x qty > 0 and the invoice is fully paid: the old guard (charge > 0) let a duplicate through.
        $sc = $this->createCountModeClass($student->id, ['Charge' => 0, 'Rate' => 1100, 'SessionCount' => 8]);
        $this->invoiceWithCash($sc, 8800, 8800);

        $this->recordDirect($token, $sc->ID, 8800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->assertSame(1, Payment::count());
    }

    public function test_f7_s6_package_member_paid_blocks_and_unpaid_allows(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $package = CoursePackage::create(['student_id' => $student->id, 'campus_id' => 1, 'name' => 'S6', 'billing_mode' => 'count', 'total_sessions' => 8, 'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 1100, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true, 'paid_at' => '2026-04-10']);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'PackageID' => $package->id]);
        $this->recordDirect($token, $sc->ID, 8800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');

        $package->update(['paid' => false, 'paid_at' => null]);
        $this->recordDirect($token, $sc->ID, 8800)->assertOk();
    }

    public function test_f7_s6_guard_fails_closed_when_the_resolver_throws(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800]);
        $this->mock(\App\Services\BillingPayableResolver::class)
            ->shouldReceive('courseStatusesByStudentClassIds')->andThrow(new \RuntimeException('boom'));

        $this->recordDirect($token, $sc->ID, 8800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->assertSame(0, Payment::count());
    }

    public function test_guard_message_says_why_the_payment_cannot_be_recorded(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);

        $paid = $this->createCountModeClass($student->id, ['Charge' => 8800]);
        $this->invoiceWithCash($paid, 8800, 8800);
        $this->recordDirect($token, $paid->ID, 8800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid')
            ->assertJsonPath('message', '這門課的款項已收齊，不需要再登記；若收錯了，請先作廢原收款再重新登記。');

        // Founder Q2: Paid=1 left on while the invoice is wholly unpaid is NOT blocked any more; the owed amount is recorded.
        $flagged = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        $this->invoiceWithCash($flagged, 8800, 0);
        $this->recordDirect($token, $flagged->ID, 8800)->assertOk();

        // R28: a refusal on a covered bill (paid period + stale status) never tells staff to clear the Paid flag.
        $covered = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        $stale = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $covered->ID, 'IssueDate' => '2026-04-01', 'TotalAmount' => 8800,
            'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-04']);
        Payment::create(['InvoiceID' => $stale->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'cash']);
        $msg = $this->recordDirect($token, $covered->ID, 100, $stale->id)->assertStatus(422)->assertJsonPath('code', 'course_already_paid')->json('message');
        $this->assertStringContainsString('作廢', $msg);
        $this->assertStringNotContainsString('改回', $msg);
        $this->assertDoesNotMatchRegularExpression('/(請|先|再)[^。]{0,6}(清除|取消|改回)[^。]{0,8}(已付|已繳|未繳)/u', $msg, 'must never tell staff to clear Paid (R28)');

        $this->assertSame(2, Payment::count());
    }

    public function test_guard_resolves_the_course_once_per_request(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 8800]);
        $this->mock(\App\Services\BillingPayableResolver::class)
            ->shouldReceive('courseStatusesByStudentClassIds')->once()
            ->andReturn([$sc->ID => ['status' => 'paid', 'outstanding' => 0, 'source' => 'invoice']]);

        $this->recordDirect($token, $sc->ID, 8800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
    }

    public function test_q2_fully_paid_invoice_is_refused_even_when_its_stored_status_is_stale(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 8800, 'Paid' => 1]);
        $stale = Invoice::create(['StudentID' => $sc->StudentID, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01', 'TotalAmount' => 8800,
            'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-04']);
        Payment::create(['InvoiceID' => $stale->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'cash']);

        $this->recordDirect($token, $sc->ID, 100, $stale->id)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->recordDirect($token, $sc->ID, 100)->assertStatus(422);
        $this->assertSame(0, PaymentReport::count());
        $this->assertSame(1, Payment::count());
    }

    public function test_q2_paid_flag_with_an_open_invoice_is_collectible_only_up_to_that_invoices_outstanding_and_only_once(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 8800, 'Paid' => 1]);
        $this->invoiceWithCash($sc, 8800, 3000); // partial: 5800 still owed

        $this->recordDirect($token, $sc->ID, 5801)->assertStatus(422)->assertJsonPath('code', 'amount_exceeds_outstanding');
        $this->assertSame(0, PaymentReport::count());

        $reportId = $this->recordDirect($token, $sc->ID, 5800)->assertOk()->json('report_id');
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->putJson("/api/v1/payment-reports/{$reportId}/confirm")->assertOk();
        $this->assertSame(2, Payment::count());

        // Retry after the successful record: the bill is covered now, no second Payment.
        $this->recordDirect($token, $sc->ID, 5800)->assertStatus(422)->assertJsonPath('code', 'course_already_paid');
        $this->assertSame(2, Payment::count());
        $this->assertSame(1, PaymentReport::count());
    }

    public function test_guard_message_when_the_resolver_has_no_answer_says_nothing_was_recorded(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');
        $token = $this->createDirectorToken([1]);
        $sc = $this->createCountModeClass($this->createStudent(1)->id, ['Charge' => 8800]);
        $this->mock(\App\Services\BillingPayableResolver::class)
            ->shouldReceive('courseStatusesByStudentClassIds')->andThrow(new \RuntimeException('boom'));

        $this->assertStringContainsString('沒有登記任何款項', $this->recordDirect($token, $sc->ID, 8800)->assertStatus(422)
            ->assertJsonPath('code', 'course_already_paid')->json('message'));
    }

    public function test_confirm_rejects_duplicate_payment_when_course_already_paid(): void
    {
        Carbon::setTestNow('2026-04-28 10:00:00');

        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'count',
            'Charge' => 8800,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
        ]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'TotalAmount' => 8800,
            'PaidAmount' => 8800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 8800,
            'PaidAt' => '2026-04-10',
            'Method' => 'cash',
            'Note' => '已核帳',
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-28',
            'payment_method' => 'cash',
            'reported_amount' => 8800,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-confirm-duplicate'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/confirm");

        $res->assertStatus(422)
            ->assertJsonPath('code', 'course_already_paid');

        $report->refresh();
        $this->assertSame('pending', (string) $report->status);
        $this->assertNull($report->payment_id);
        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->count());
        $this->assertSame(1, Invoice::where('StudentClassID', $sc->ID)->count());
    }

    // ── confirm ────────────────────────────────────────────────────

    public function test_payment_note_column_matches_payment_report_note_capacity(): void
    {
        if (\Illuminate\Support\Facades\DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('column type assertion requires MySQL');
        }

        $row = \Illuminate\Support\Facades\DB::selectOne(
            'SELECT DATA_TYPE AS data_type
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [\Illuminate\Support\Facades\DB::getDatabaseName(), 'Payment', 'Note']
        );

        $this->assertContains(strtolower((string) ($row->data_type ?? '')), ['text', 'mediumtext', 'longtext']);
    }

    public function test_director_can_confirm_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 8800]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '45688',
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-confirm-1'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/confirm");

        $res->assertOk();
        $res->assertJsonFragment(['message' => '已確認入帳']);

        $report->refresh();
        $this->assertEquals('confirmed', $report->status);
        $this->assertNotNull($report->confirmed_at);
        $this->assertNotNull($report->payment_id);

        $payment = Payment::find($report->payment_id);
        $this->assertNotNull($payment);
        $this->assertEquals(8800, $payment->Amount);
        $this->assertEquals('transfer', $payment->Method);

        $sc->refresh();
        $this->assertEquals(1, $sc->Paid);
    }

    public function test_confirm_preserves_maximum_length_payment_report_note(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 8800]);
        $note = str_repeat('付款說明', 125);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'note' => $note,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-confirm-long-note'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/confirm")
            ->assertOk();

        $this->assertSame($note, (string) Payment::where('payment_report_id', $report->id)->value('Note'));
        $this->assertSame(1, Payment::where('payment_report_id', $report->id)->count());
        $this->assertSame('confirmed', (string) $report->fresh()->status);
    }

    public function test_confirm_retry_does_not_create_a_second_payment(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 8800]);
        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'cash',
            'reported_amount' => 8800,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-confirm-retry'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];

        $this->withHeaders($headers)
            ->putJson("/api/v1/payment-reports/{$report->id}/confirm")
            ->assertOk();
        $this->withHeaders($headers)
            ->putJson("/api/v1/payment-reports/{$report->id}/confirm")
            ->assertStatus(422);

        $this->assertSame(1, Payment::where('payment_report_id', $report->id)->count());
    }

    public function test_cannot_confirm_already_confirmed(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'test-dup-confirm'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/confirm");

        $res->assertStatus(422);
    }

    // ── reject ─────────────────────────────────────────────────────

    public function test_director_can_reject_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '99999',
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-reject-1'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/reject", [
            'rejection_note' => '查無入帳記錄',
        ]);

        $res->assertOk();
        $report->refresh();
        $this->assertEquals('rejected', $report->status);
        $this->assertEquals('查無入帳記錄', $report->rejection_note);
    }

    // ── receipt ─────────────────────────────────────────────────────

    public function test_receipt_requires_confirmed_status(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'test-receipt-pend'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertStatus(422);
    }

    public function test_receipt_returns_data_for_confirmed(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'test-receipt-ok'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk();
        $res->assertJsonStructure(['receipt_no', 'student_name', 'amount', 'payment_method', 'confirmed_at']);
        $this->assertEquals(8800, $res->json('amount'));
        $this->assertStringStartsWith('R-', $res->json('receipt_no'));
        $this->assertSame('one_on_one', $res->json('class_type'));
        $this->assertSame('一對一', $res->json('class_type_label'));
    }

    public function test_legacy_monthly_receipt_excludes_attended_sessions_outside_contract_dates(): void
    {
        Carbon::setTestNow('2026-09-20 12:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'StartDate' => '2026-09-10',
            'EndDate' => '2026-09-20',
            'Charge' => 1800,
            'Rate' => 900,
            'SessionCount' => 0,
            'RemainingSessions' => 0,
        ]);

        foreach (['2026-09-05', '2026-09-15', '2026-09-25'] as $date) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => $date,
                'StartTime' => '16:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'attended',
            ]);
        }

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-09-20',
            'payment_method' => 'transfer',
            'reported_amount' => 1800,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'test-legacy-monthly-receipt-boundary'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk()
            ->assertJsonPath('session_dates.0.date', '2026/09/15')
            ->assertJsonPath('session_dates.0.start_time', '16:00')
            ->assertJsonPath('session_dates.0.end_time', '17:00')
            ->assertJsonPath('session_dates.0.expected', false)
            ->assertJsonPath('attended_dates', ['2026/09/15'])
            ->assertJsonCount(1, 'session_dates');
    }

    public function test_monthly_confirmation_snapshots_billable_details_and_receipt_is_immutable(): void
    {
        Carbon::setTestNow('2026-07-31 12:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'StartDate' => '2026-07-01',
            'EndDate' => '2026-07-31',
            'Charge' => 1800,
            'Rate' => 1650,
            'rate_unit' => 'session',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'monthly_sessions' => 4,
            'settlement_day' => 31,
        ]);

        foreach (['2026-07-03', '2026-07-10', '2026-07-17', '2026-07-24'] as $date) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }
        foreach (['leave', 'cancelled', 'scheduled'] as $status) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => '2026-07-31',
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => $status,
            ]);
        }
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-08-07',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);

        $headers = [
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ];
        $record = $this->withHeaders($headers)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-07-31',
            'payment_method' => 'cash',
            'amount' => 6600,
        ]);
        $record->assertOk();

        $confirm = $this->withHeaders($headers)
            ->putJson('/api/v1/payment-reports/' . $record->json('report_id') . '/confirm');
        $confirm->assertOk();

        $invoice = Invoice::findOrFail($confirm->json('invoice_id'));
        $this->assertSame(6600, (int) $invoice->TotalAmount);
        $this->assertSame(4, (int) $invoice->billing_snapshot['period_sessions']);
        $this->assertCount(4, $invoice->billing_snapshot['sessions']);

        $receipt = $this->withHeaders($headers)
            ->getJson('/api/v1/payment-reports/' . $record->json('report_id') . '/receipt');
        $receipt->assertOk()
            ->assertJsonPath('period_sessions', 4)
            ->assertJsonPath('session_dates.0.date', '2026/07/03')
            ->assertJsonPath('session_dates.0.start_time', '18:00')
            ->assertJsonPath('session_dates.0.end_time', '20:00')
            ->assertJsonPath('session_dates.0.lesson', 1);
        $this->assertCount(4, $receipt->json('session_dates'));

        DB::table('ClassSession')->where('id', $invoice->billing_snapshot['sessions'][0]['class_session_id'])->update([
            'SessionDate' => '2026-07-30',
            'StartTime' => '09:00',
            'EndTime' => '10:00',
        ]);

        $receiptAfterEdit = $this->withHeaders($headers)
            ->getJson('/api/v1/payment-reports/' . $record->json('report_id') . '/receipt');
        $receiptAfterEdit->assertOk()
            ->assertJsonPath('session_dates.0.date', '2026/07/03')
            ->assertJsonPath('session_dates.0.start_time', '18:00')
            ->assertJsonPath('session_dates.0.end_time', '20:00');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('monthlyRegistrationRefusals')]
    public function test_monthly_director_record_rejects_stale_amount_from_old_notification(
        string $lessonStatus, int $expectedAmount, int $expectedSessions, string $expectedMessage
    ): void
    {
        Carbon::setTestNow('2026-07-31 12:00:00');
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'StartDate' => '2026-07-01',
            'EndDate' => '2026-07-31',
            'Charge' => 1800,
            'Rate' => 1200,
            'rate_unit' => 'session',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-07-24',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => $lessonStatus,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID,
            'payment_date' => '2026-07-31',
            'payment_method' => 'cash',
            'amount' => 1800,
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('code', 'monthly_amount_stale')
            ->assertJsonPath('billing_period', '2026-07')
            ->assertJsonPath('expected_amount', $expectedAmount)
            ->assertJsonPath('period_sessions', $expectedSessions)
            ->assertJsonPath('message', $expectedMessage);
        $this->assertSame(0, PaymentReport::query()->count());
        $this->assertSame(0, Invoice::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public static function monthlyRegistrationRefusals(): array
    {
        return [
            'positive monthly balance' => ['attended', 1200, 1, '月結這次要收 2026 年 7 月，應收 NT$1200，請重新載入繳費通知後再登記。'],
            'no payable amount this month' => ['scheduled', 0, 0, '2026 年 7 月沒有應收款。請核對這筆付款的月份。'],
        ];
    }

    // (#934) 課程計費模式（堂數制/月結）在開立發票後被變更 → 收據應標示「可能已被取代」
    public function test_receipt_flags_billing_mode_changed_since_invoice_issued(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 5000]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => Carbon::today()->toDateString(),
            'TotalAmount' => 5000,
            'PaidAmount' => 5000,
            'Status' => 'paid',
            'ScheduleModeAtIssue' => $sc->ScheduleMode, // 'count'
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'test-mode-changed-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        // Director later converts the course to monthly billing.
        $sc->update(['ScheduleMode' => 'date']);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk();
        $this->assertTrue($res->json('billing_mode_changed'));
    }

    // Same-mode invoice, or no snapshot recorded (legacy row) → never flagged.
    public function test_receipt_does_not_flag_unchanged_or_unknown_billing_mode(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 5000]);

        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => Carbon::today()->toDateString(),
            'TotalAmount' => 5000,
            'PaidAmount' => 5000,
            'Status' => 'paid',
            'ScheduleModeAtIssue' => null, // legacy row, no snapshot
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'test-mode-unchanged-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk();
        $this->assertFalse($res->json('billing_mode_changed'));
    }

    // (#554) 堂數制收據：除已上課堂次外，補列「已購但尚未上課」的預期堂次，補足到已購堂數
    public function test_receipt_lists_expected_future_sessions_for_count_mode(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['SessionCount' => 8, 'Charge' => 8800]);

        for ($i = 1; $i <= 7; $i++) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => '2026-05-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }
        // 第 8 堂：已排課、尚未上課（預期）
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-05-29',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-05-01',
            'payment_method' => 'cash',
            'reported_amount' => 8800,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'receipt-expected-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk();
        // attended_dates 維持只含已上課（向後相容）
        $this->assertCount(7, $res->json('attended_dates'));
        // session_dates 補足到 8 堂，最後一堂為預期
        $sessionDates = $res->json('session_dates');
        $this->assertCount(8, $sessionDates);
        $expectedOnly = array_values(array_filter($sessionDates, fn ($s) => $s['expected'] === true));
        $attendedOnly = array_values(array_filter($sessionDates, fn ($s) => $s['expected'] === false));
        $this->assertCount(7, $attendedOnly);
        $this->assertCount(1, $expectedOnly);
        $this->assertSame('2026/05/29', $expectedOnly[0]['date']);
        $this->assertSame('18:00', $expectedOnly[0]['start_time']);
        $this->assertSame('20:00', $expectedOnly[0]['end_time']);
    }

    public function test_count_receipt_keeps_each_same_day_time_and_caps_only_planned_lessons(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['SessionCount' => 3]);
        foreach ([
            ['15:00', '16:20', 'completed'], ['00:00', '01:30', 'attended'],
            ['12:00', '13:00', 'cancelled'], ['19:00', '20:00', 'scheduled'], ['17:15', '18:30', 'rescheduled'],
        ] as [$start, $end, $status]) {
            ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => '2026-05-08',
                'StartTime' => $start, 'EndTime' => $end, 'Status' => $status]);
        }
        $report = $this->createConfirmedReport($student, $sc);
        $this->withToken($token)->getJson("/api/v1/payment-reports/{$report->id}/receipt")->assertOk()
            ->assertJsonPath('attended_dates', ['2026/05/08', '2026/05/08'])
            ->assertJsonPath('session_dates', [
                ['date' => '2026/05/08', 'expected' => false, 'start_time' => '00:00', 'end_time' => '01:30'],
                ['date' => '2026/05/08', 'expected' => false, 'start_time' => '15:00', 'end_time' => '16:20'],
                ['date' => '2026/05/08', 'expected' => true, 'start_time' => '17:15', 'end_time' => '18:30'],
            ]);
    }

    // 已上課堂數已達已購堂數時，不再補預期（即使仍有未來排課）
    public function test_receipt_does_not_add_expected_when_attended_reaches_purchased_count(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['SessionCount' => 3, 'Charge' => 3300]);

        for ($i = 1; $i <= 3; $i++) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => '2026-05-0' . $i,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-05-20',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-05-01',
            'payment_method' => 'cash',
            'reported_amount' => 3300,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'receipt-nocap-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk();
        $sessionDates = $res->json('session_dates');
        $this->assertCount(3, $sessionDates);
        $this->assertSame(0, count(array_filter($sessionDates, fn ($s) => $s['expected'] === true)));
    }

    public function test_count_receipt_period_comes_from_receipt_sessions_not_stale_course_dates(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'SessionCount' => 2,
            'StartDate' => '2026-08-17',
            'EndDate' => '2026-08-24',
        ]);

        foreach (['2026-05-08', '2026-08-10'] as $date) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00',
                'EndTime' => '20:00',
                'Status' => 'attended',
            ]);
        }

        $report = $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-05-08',
            'reported_amount' => 3300,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertOk()
            ->assertJsonPath('period_start', '2026/05/08')
            ->assertJsonPath('period_end', '2026/08/10');
    }

    public function test_receipt_rejects_cross_campus_report(): void
    {
        $token = $this->createDirectorToken([2]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'test-receipt-cross-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/payment-reports/{$report->id}/receipt");

        $res->assertStatus(403);
    }

    // ── void ────────────────────────────────────────────────────────

    private function pendingReportFor(Student $student, StudentClass $sc, int $amount, string $key, ?int $invoiceId = null): PaymentReport
    {
        return PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoiceId,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => $amount, 'status' => 'pending',
            'report_token_hash' => hash('sha256', $key),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
    }

    public function test_f7_s7_partial_confirm_keeps_course_unpaid_then_remainder_settles_and_void_reopens(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 8800, 'Stop' => 1, 'closed_reason' => 'settled_pending']);

        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);
        $first = $this->pendingReportFor($student, $sc, 4400, 's7-a', $invoice->id);
        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$first->id}/confirm")->assertOk();
        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
        $this->assertSame('settled_pending', $sc->closed_reason);
        $this->assertNull($sc->PayDate);
        $this->assertSame('partial', Invoice::where('StudentClassID', $sc->ID)->value('Status'));

        $second = $this->pendingReportFor($student, $sc, 4400, 's7-b', $invoice->id);
        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$second->id}/confirm")->assertOk();
        $sc->refresh();
        $this->assertSame(1, (int) $sc->Paid);
        $this->assertSame('settled', $sc->closed_reason);
        $this->assertNotNull($sc->PayDate);

        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$second->id}/void", ['void_reason' => 'x'])->assertOk();
        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
        $this->assertSame('settled_pending', $sc->closed_reason);
        $this->assertNull($sc->PayDate);
        $this->assertSame('partial', Invoice::where('StudentClassID', $sc->ID)->value('Status'));
    }

    private function confirmedReportOn(Student $student, StudentClass $sc, Invoice $invoice, Payment $pay, int $amount, string $key): PaymentReport
    {
        return PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id, 'reported_by_name' => $student->name,
            'payment_date' => '2026-06-26', 'payment_method' => 'transfer', 'reported_amount' => $amount, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(), 'payment_id' => $pay->id,
            'report_token_hash' => hash('sha256', $key), 'token_expires_at' => Carbon::now()->addDay(),
        ]);
    }

    /** @return array{0:array,1:StudentClass,2:Invoice,3:PaymentReport,4:PaymentReport} in-app #521 ledger: 928 receipt reversed by an unlinked row, then 929 re-recorded */
    private function receiptReversedByUnlinkedRowFixture(): array
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8000, 'Stop' => 1]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 8000, 'Status' => 'paid']);
        $first = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -8000, 'PaidAt' => '2026-06-26', 'Method' => 'void']); // legacy: no payment_report_id
        $second = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        $mk = fn (Payment $pay, string $key) => $this->confirmedReportOn($student, $sc, $invoice, $pay, 8000, $key);

        return [$h, $sc, $invoice, $mk($first, 'r521-a'), $mk($second, 'r521-b')];
    }

    public function test_inapp_521_bill_with_a_legacy_unlinked_void_row_refuses_void_of_either_receipt(): void
    {
        [$h, , $invoice, $stale, $live] = $this->receiptReversedByUnlinkedRowFixture();
        $rows = Payment::where('InvoiceID', $invoice->id)->count();

        foreach ([$stale, $live] as $report) { // the stale receipt and the live one alike: the legacy row cannot be matched
            $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => 'x'])
                ->assertStatus(409)->assertJsonFragment(['code' => 'legacy_reversal_unreconciled']);
            $this->assertSame('confirmed', $report->fresh()->status);
        }
        $this->assertSame($rows, Payment::where('InvoiceID', $invoice->id)->count(), 'nothing written');
    }

    public function test_inapp_521_partial_legacy_reversal_also_fails_closed(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 5000, 'Status' => 'partial']);
        $pay = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -3000, 'PaidAt' => '2026-06-27', 'Method' => 'void']);
        $report = $this->confirmedReportOn($student, $sc, $invoice, $pay, 8000, 'r521-partial');

        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => 'x'])
            ->assertStatus(409)->assertJsonFragment(['code' => 'legacy_reversal_unreconciled']);
    }

    public function test_inapp_521_transfer_out_is_not_a_legacy_void_but_cannot_fund_an_entire_receipt_reversal(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 8000, 'Status' => 'paid']);
        $a = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -3000, 'PaidAt' => '2026-06-27', 'Method' => 'transfer_out']);
        $report = $this->confirmedReportOn($student, $sc, $invoice, $a, 8000, 'r521-out');

        // #535: transfer_out remains non-cash, but cancelling 8000 against the retained 5000 would remove carried credit twice.
        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => 'x'])
            ->assertStatus(409)->assertJsonPath('code', 'void_transferred_credit');

        $this->assertSame(0, Payment::where('InvoiceID', $invoice->id)->where('payment_report_id', $report->id)->where('Amount', -8000)->count());
        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame(5000, (int) Payment::where('InvoiceID', $invoice->id)->sum('Amount'));
    }

    public function test_inapp_521_void_is_idempotent_when_a_reversal_is_already_linked_to_the_report(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 8000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $pay = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        $report = $this->confirmedReportOn($student, $sc, $invoice, $pay, 8000, 'r521-idem');
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -8000, 'PaidAt' => '2026-06-27', 'Method' => 'void', 'payment_report_id' => $report->id]);

        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => 'x'])->assertOk();

        $this->assertSame('voided', $report->fresh()->status);
        $this->assertSame(2, Payment::where('InvoiceID', $invoice->id)->count(), 'no second reversal row');
    }

    public function test_inapp_521_void_matches_its_own_receipts_reversal_not_any_linked_reversal(): void
    {
        $h = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 8000, 'Status' => 'paid']);
        $payA = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        $payB = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4000, 'PaidAt' => '2026-06-27', 'Method' => 'transfer']);
        $a = $this->confirmedReportOn($student, $sc, $invoice, $payA, 4000, 'r521-match-a');
        $b = $this->confirmedReportOn($student, $sc, $invoice, $payB, 4000, 'r521-match-b');

        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$a->id}/void", ['void_reason' => 'x'])->assertOk();
        $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$b->id}/void", ['void_reason' => 'x'])->assertOk();

        foreach ([$a, $b] as $report) {
            $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->where('payment_report_id', $report->id)->where('Amount', -4000)->count(), 'each receipt gets its own reversal');
        }
        $this->assertSame('unpaid', $invoice->fresh()->Status);
    }

    public function test_inapp_521_a_confirmed_transfer_is_not_collected_a_second_time(): void
    {
        [$h, $sc, $invoice] = $this->receiptReversedByUnlinkedRowFixture();

        $res = $this->withHeaders($h)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $sc->ID, 'payment_date' => Carbon::today()->toDateString(), 'payment_method' => 'cash', 'amount' => 8000,
        ]);

        $res->assertStatus(422)->assertJsonFragment(['code' => 'course_already_paid']);
        $this->assertSame(3, Payment::where('InvoiceID', $invoice->id)->count());
    }

    public function test_inapp_521_a_real_overpayment_still_reads_overpaid(): void
    {
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8000]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-06-26', 'TotalAmount' => 8000, 'PaidAmount' => 16000, 'Status' => 'paid']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-06-26', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8000, 'PaidAt' => '2026-07-28', 'Method' => 'transfer']);

        $status = app(\App\Services\BillingPayableResolver::class)->courseStatusesByStudentClassIds([$sc->ID])[$sc->ID];

        $this->assertSame('paid', $status['status']);
        $this->assertSame(8000, $status['overpaid']);
    }

    public function test_director_can_void_confirmed_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8800, 'PayDate' => '2026-04-10']);

        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 8800,
            'PaidAt' => '2026-04-10', 'Method' => 'cash',
        ]);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 8800, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'void-test-1'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '核帳金額有誤',
        ]);

        $res->assertOk();
        $res->assertJsonFragment(['message' => '已撤銷收款']);

        $report->refresh();
        $this->assertSame('voided', $report->status);
        $this->assertSame('核帳金額有誤', $report->void_reason);
        $this->assertNotNull($report->voided_at);

        $invoice->refresh();
        $this->assertSame(0, (int) $invoice->PaidAmount);
        $this->assertSame('unpaid', $invoice->Status);

        $sc->refresh();
        $this->assertSame(0, (int) $sc->Paid);
        $this->assertNull($sc->PayDate);

        $voidPayment = Payment::where('InvoiceID', $invoice->id)->where('Amount', '<', 0)->first();
        $this->assertNotNull($voidPayment);
        $this->assertSame(-8800, (int) $voidPayment->Amount);
        $this->assertSame('void', $voidPayment->Method);
    }

    public function test_void_rejects_pending_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 5000, 'status' => 'pending',
            'report_token_hash' => hash('sha256', 'void-pending-test'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '測試',
        ]);

        $res->assertStatus(422);
        $res->assertJsonFragment(['message' => '此回報尚未確認，無法撤銷']);
    }

    public function test_void_rejects_already_voided_report(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 5000, 'status' => 'voided',
            'voided_at' => Carbon::now(), 'void_reason' => '已撤銷',
            'report_token_hash' => hash('sha256', 'void-voided-test'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '再次撤銷',
        ]);

        $res->assertStatus(422);
        $res->assertJsonFragment(['message' => '此收款已撤銷過']);
    }

    public function test_void_rejects_confirmed_report_when_invoice_already_voided(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 0, 'Charge' => 500]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'void',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'cash',
        ]);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 8800, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'void-invoice-mismatch'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => 'Corrected bill already void',
        ])->assertStatus(422)->assertJsonPath('code', 'void_invoice_mismatch');

        $this->assertSame(0, Payment::where('Method', 'void')->count());
        $this->assertSame('confirmed', $report->fresh()->status);
    }

    public function test_void_undoes_a_receipt_whose_bill_was_corrected_and_voided(): void
    {
        // In-app #436: 更正並作廢 reversed the bill's money but left the receipt confirmed and impossible to undo.
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8800, 'PayDate' => '2026-04-10']);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'void',
        ]);
        $payment = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => -8800, 'PaidAt' => '2026-04-20', 'Method' => 'void', 'Note' => '帳單例外沖銷作廢：重複帳單']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'transfer',
            'reported_amount' => 8800, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'void-after-exception-void'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '帳單已更正作廢',
        ])->assertOk();

        $this->assertSame('voided', $report->fresh()->status);
        // The bill's money was already reversed once; no second reversal.
        $this->assertSame(1, Payment::where('InvoiceID', $invoice->id)->where('Method', 'void')->count());
        $this->assertSame('void', $invoice->fresh()->Status);
        $this->assertSame(0, (int) $sc->fresh()->Paid);
    }

    public function test_void_after_bill_void_keeps_a_settlement_a_live_bill_backs(): void
    {
        // #4563 review: the course was billed and paid again after the old bill was voided; undoing the old
        // receipt must not reopen the settlement the replacement bill fully backs.
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8800, 'PayDate' => '2026-04-25', 'closed_reason' => 'settled']);
        $old = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'void',
        ]);
        $payment = Payment::create(['InvoiceID' => $old->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'transfer']);
        Payment::create(['InvoiceID' => $old->id, 'Amount' => -8800, 'PaidAt' => '2026-04-20', 'Method' => 'void', 'Note' => '帳單例外沖銷作廢：重開']);
        $new = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-21', 'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid',
        ]);
        Payment::create(['InvoiceID' => $new->id, 'Amount' => 8800, 'PaidAt' => '2026-04-25', 'Method' => 'cash']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $old->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'transfer',
            'reported_amount' => 8800, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'void-after-bill-void-replacement'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '舊帳單已作廢重開',
        ])->assertOk();

        $this->assertSame('voided', $report->fresh()->status);
        $this->assertSame(1, Payment::where('InvoiceID', $old->id)->where('Method', 'void')->count());
        $fresh = $sc->fresh();
        $this->assertSame(1, (int) $fresh->Paid);
        $this->assertSame('settled', $fresh->closed_reason);
    }

    public function test_void_refuses_missing_invoice_when_invoice_id_is_set(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 8800, 'PayDate' => '2026-04-10']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => 999999001,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 8800, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'void-missing-invoice'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => 'Missing bill must not clear Paid',
        ])->assertStatus(422)->assertJsonPath('code', 'void_invoice_mismatch');

        $this->assertSame(0, Payment::where('Method', 'void')->count());
        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame(1, (int) $sc->fresh()->Paid);
        $this->assertSame('2026-04-10', $sc->fresh()->PayDate);
    }

    public function test_void_refuses_zero_invoice_id_as_non_null(): void
    {
        // Truthy checks would treat 0 as legacy null; strict !== null must refuse and keep Paid.
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 500, 'PayDate' => '2026-04-10']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => 0,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 500, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'void-zero-invoice'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => 'Zero InvoiceID is not legacy null',
        ])->assertStatus(422)->assertJsonPath('code', 'void_invoice_mismatch');

        $this->assertSame(0, Payment::where('Method', 'void')->count());
        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame(1, (int) $sc->fresh()->Paid);
        $this->assertSame('2026-04-10', $sc->fresh()->PayDate);
    }

    public function test_void_null_invoice_legacy_path_requires_course_report_ownership(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $other = $this->createStudent(1);
        $sc = $this->createCountModeClass($other->id, ['Paid' => 1, 'Charge' => 500, 'PayDate' => '2026-04-10']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => null,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 500, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'void-null-mismatch'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => 'Ownership mismatch must refuse',
        ])->assertStatus(422)->assertJsonPath('code', 'void_invoice_mismatch');

        $this->assertSame('confirmed', $report->fresh()->status);
        $this->assertSame(1, (int) $sc->fresh()->Paid);
        $this->assertSame('2026-04-10', $sc->fresh()->PayDate);
    }

    /** in-app #522: every void_invoice_mismatch refusal says which shape it is, in plain words, with a stable reason. */
    public function test_inapp_522_void_mismatch_refusals_carry_distinct_reasons_and_plain_messages(): void
    {
        $token = $this->createDirectorToken([1]);
        $h = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $other = $this->createStudent(1);
        $mine = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 500]);
        $theirs = $this->createCountModeClass($other->id, ['Paid' => 1, 'Charge' => 500]);
        $mk = fn (?int $invoiceId, StudentClass $course, string $key) => PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'InvoiceID' => $invoiceId,
            'reported_by_name' => $student->name, 'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 500, 'status' => 'confirmed', 'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', $key), 'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $otherBill = Invoice::create(['StudentID' => $other->id, 'StudentClassID' => $theirs->ID, 'IssueDate' => '2026-04-01', 'TotalAmount' => 500, 'PaidAmount' => 500, 'Status' => 'paid']);
        $voidBill = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $mine->ID, 'IssueDate' => '2026-04-01', 'TotalAmount' => 500, 'PaidAmount' => 500, 'Status' => 'void']);
        Payment::create(['InvoiceID' => $voidBill->id, 'Amount' => 500, 'PaidAt' => '2026-04-10', 'Method' => 'cash']);

        $cases = [
            'course_other_student' => $mk(null, $theirs, 'r522-a'),
            'course_not_found' => PaymentReport::create([
                'StudentID' => $student->id, 'StudentClassID' => 999999003, 'InvoiceID' => null,
                'reported_by_name' => $student->name, 'payment_date' => Carbon::today(), 'payment_method' => 'cash',
                'reported_amount' => 500, 'status' => 'confirmed', 'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
                'report_token_hash' => hash('sha256', 'r522-nocourse'), 'token_expires_at' => Carbon::now()->addDay(),
            ]),
            'invoice_not_found' => $mk(999999002, $mine, 'r522-b'),
            'invoice_other_owner' => $mk($otherBill->id, $mine, 'r522-c'),
            'invoice_void_holds_money' => $mk($voidBill->id, $mine, 'r522-d'),
        ];
        $messages = [];
        foreach ($cases as $reason => $report) {
            $res = $this->withHeaders($h)->putJson("/api/v1/payment-reports/{$report->id}/void", ['void_reason' => '測試'])
                ->assertStatus(422)->assertJsonPath('code', 'void_invoice_mismatch')->assertJsonPath('reason', $reason);
            $msg = (string) $res->json('message');
            $this->assertStringNotContainsString('歸屬不符', $msg, "{$reason}: cryptic wording must be gone");
            $this->assertStringContainsString('聯絡總部', $msg, "{$reason}: names the next step");
            $messages[] = $msg;
            $this->assertSame('confirmed', $report->fresh()->status);
        }
        $this->assertCount(5, array_unique($messages), 'each shape has its own message');
        $this->assertSame(0, Payment::where('Method', 'void')->count(), 'refusals write nothing');
    }

    public function test_inapp_522_void_without_a_reason_is_a_named_refusal(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 500]);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => null,
            'reported_by_name' => $student->name, 'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 500, 'status' => 'confirmed', 'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'r522-noreason'), 'token_expires_at' => Carbon::now()->addDay(),
        ]);
        foreach ([[], ['void_reason' => '   '], ['void_reason' => ['x']]] as $body) {
            $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->putJson("/api/v1/payment-reports/{$report->id}/void", $body)
                ->assertStatus(422)->assertJsonPath('code', 'void_reason_required')->assertJsonPath('message', '請先寫下撤銷原因');
        }
        $this->assertSame('confirmed', $report->fresh()->status);
    }

    public function test_void_null_invoice_legacy_path_clears_paid_when_ownership_matches(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1, 'Charge' => 500, 'PayDate' => '2026-04-10']);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => null,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 500, 'status' => 'confirmed',
            'confirmed_by' => 1, 'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'void-null-ok'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => 'Legacy null invoice with matching ownership',
        ])->assertOk();

        $this->assertSame('voided', $report->fresh()->status);
        $this->assertSame(0, (int) $sc->fresh()->Paid);
        $this->assertNull($sc->fresh()->PayDate);
        $this->assertSame(0, Payment::where('Method', 'void')->count());
    }

    public function test_void_requires_void_reason(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 5000, 'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'void-noreason-test'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", []);

        $res->assertStatus(422);
    }

    public function test_void_cross_campus_returns_403(): void
    {
        $token = $this->createDirectorToken([2]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Paid' => 1]);

        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-04-10', 'Method' => 'cash',
        ]);
        $report = PaymentReport::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(), 'payment_method' => 'cash',
            'reported_amount' => 5000, 'status' => 'confirmed',
            'confirmed_at' => Carbon::now(), 'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'void-cross-campus'),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}", 'Accept' => 'application/json',
        ])->putJson("/api/v1/payment-reports/{$report->id}/void", [
            'void_reason' => '跨校測試',
        ]);

        $res->assertStatus(403);
    }

    // ── FR-001: student_class_id precise filter ─────────────────────

    public function test_student_class_id_filter_finds_confirmed_report_beyond_page_1(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $targetSc = $this->createCountModeClass($student->id, ['Charge' => 9999]);

        for ($i = 0; $i < 34; $i++) {
            $sc = $this->createCountModeClass($student->id);
            PaymentReport::create([
                'StudentID' => $student->id,
                'StudentClassID' => $sc->ID,
                'reported_by_name' => $student->name,
                'payment_date' => Carbon::today(),
                'payment_method' => 'cash',
                'reported_amount' => 1000,
                'status' => 'pending',
                'report_token_hash' => hash('sha256', 'bulk-' . $i . '-' . uniqid()),
                'token_expires_at' => Carbon::now()->addDay(),
            ]);
        }

        PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $targetSc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'transfer',
            'reported_amount' => 9999,
            'account_last5' => '11111',
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'target-report-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/payment-reports?student_class_id=' . $targetSc->ID . '&status=confirmed');

        $res->assertOk();
        $data = $res->json('data');
        $this->assertCount(1, $data);
        $this->assertEquals($targetSc->ID, $data[0]['student_class_id']);
        $this->assertEquals('confirmed', $data[0]['status']);
    }

    public function test_student_class_id_cross_campus_returns_403(): void
    {
        $token = $this->createDirectorToken([2]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => Carbon::today(),
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::now(),
            'report_token_hash' => hash('sha256', 'cross-sc-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/payment-reports?student_class_id=' . $sc->ID . '&status=confirmed');

        $res->assertStatus(403);
    }

    public function test_student_class_id_filter_nonexistent_returns_404(): void
    {
        $token = $this->createDirectorToken([1]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/payment-reports?student_class_id=999999');

        $res->assertStatus(404);
    }

    // ── Accounting Center: payment ledger ───────────────────────────

    public function test_accounting_payments_lists_confirmed_payments_with_summary(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $cashClass = $this->createCountModeClass($student->id, ['Charge' => 5000]);
        $transferClass = $this->createCountModeClass($student->id, ['Charge' => 8800]);

        $this->createConfirmedReport($student, $cashClass, [
            'payment_date' => '2026-04-10',
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ]);
        $this->createConfirmedReport($student, $cashClass, [
            'payment_date' => '2026-04-12',
            'payment_method' => 'cash',
            'reported_amount' => 1000,
        ]);
        $this->createConfirmedReport($student, $transferClass, [
            'payment_date' => '2026-04-11',
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '12345',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertOk()
            ->assertJsonPath('summary.total_count', 3)
            ->assertJsonPath('summary.unique_paid_course_count', 2)
            ->assertJsonPath('summary.duplicate_payment_course_count', 1)
            ->assertJsonPath('summary.duplicate_payment_extra_count', 1)
            ->assertJsonPath('summary.cash_total', 6000)
            ->assertJsonPath('summary.transfer_total', 8800)
            ->assertJsonPath('summary.grand_total', 14800);

        $this->assertCount(3, $res->json('data'));
        $this->assertSame(6000, collect($res->json('data'))->sum('cash_amount'));
        $this->assertSame(8800, collect($res->json('data'))->sum('transfer_amount'));
    }

    public function test_accounting_payments_marks_prepaid_when_payment_before_first_session(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-05-01',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-04-20',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'cancelled',
        ]);
        $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-15',
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertOk()
            ->assertJsonPath('data.0.first_session_date', '2026-05-01')
            ->assertJsonPath('data.0.is_prepaid', true)
            ->assertJsonPath('summary.prepaid_count', 1);
    }

    public function test_accounting_payments_returns_first_session_for_monthly_course(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, [
            'ScheduleMode' => 'date',
            'SessionCount' => 0,
            'RemainingSessions' => 0,
            'monthly_sessions' => 4,
            'settlement_day' => 5,
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-04-08',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-04-01',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);
        $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10',
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertOk()
            ->assertJsonPath('data.0.schedule_mode', 'date')
            ->assertJsonPath('data.0.first_session_date', '2026-04-01')
            ->assertJsonPath('data.0.is_prepaid', false);
    }

    public function test_accounting_payments_labels_zero_tutoring_and_history_first_session(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $tutoring = $this->createCountModeClass($student->id, [
            'ClassType' => 'tutoring',
            'Charge' => 0,
            'SessionCount' => 4,
        ]);
        $history = $this->createCountModeClass($student->id, [
            'ClassType' => 'one_on_one',
            'Charge' => 8800,
            'StartDate' => '2026-03-01',
            'Stop' => 1,
            'closed_reason' => 'completed',
            'Paid' => 1,
            'RemainingSessions' => 0,
        ]);
        ClassSession::create([
            'StudentClassID' => $history->ID,
            'SessionDate' => '2026-03-08',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'cancelled',
        ]);
        $this->createConfirmedReport($student, $tutoring, [
            'payment_date' => '2026-04-10',
            'payment_method' => 'cash',
            'reported_amount' => 0,
        ]);
        $this->createConfirmedReport($student, $history, [
            'payment_date' => '2026-04-12',
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertOk();
        $rows = collect($res->json('data'));
        $tutorRow = $rows->firstWhere('class_type', 'tutoring');
        $histRow = $rows->firstWhere('class_type', 'one_on_one');
        $this->assertNotNull($tutorRow);
        $this->assertSame('輔導', $tutorRow['class_type_label']);
        $this->assertSame('tutoring', $tutorRow['zero_reason']);
        $this->assertSame(0, $tutorRow['total_amount']);
        $this->assertNotNull($histRow);
        $this->assertSame('history_completed', $histRow['course_lifecycle']);
        $this->assertNull($histRow['first_session_date']);
        $this->assertSame('2026-03-08', $histRow['first_session_display']);
        $this->assertSame('cancelled', $histRow['first_session_source']);
        $this->assertFalse($histRow['is_prepaid']);
        $this->assertStringContainsString('歷史', $histRow['first_session_note']);
    }

    /**
     * #6612: a stopped, paid course of a shared plan is 已完課 when the plan's ledger is used up, not when the course's own
     * column (or the plan's cached counter) says 0. The receipt list and the single receipt must agree.
     */
    public function test_receipts_call_a_shared_plan_course_finished_only_when_the_plan_is_used_up(): void
    {
        $auth = ['Authorization' => 'Bearer ' . $this->createDirectorToken([1]), 'Accept' => 'application/json'];
        $student = $this->createStudent(1);
        $plan = fn (int $studentId): int => (int) CoursePackage::create(['student_id' => $studentId, 'campus_id' => 1, 'name' => 'P',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => 10, 'remaining_sessions' => 0, 'used_sessions' => 10,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true])->id;
        $own = $plan($student->id);
        $stopped = ['Stop' => 1, 'Paid' => 1, 'StartDate' => '2026-03-01'];
        $courses = [
            'zero' => $this->createCountModeClass($student->id, $stopped + ['PackageID' => $own, 'RemainingSessions' => 0]),
            'unknown' => $this->createCountModeClass($student->id, $stopped + ['PackageID' => $own, 'RemainingSessions' => null, 'SubjectID' => 2]),
            'stale' => $this->createCountModeClass($student->id, $stopped + ['PackageID' => $own, 'RemainingSessions' => 4, 'SubjectID' => 3]),
            // Another student's plan is never read, and a single contract keeps its own count.
            'foreign' => $this->createCountModeClass($student->id, $stopped + ['PackageID' => $plan($this->createStudent(1)->id), 'RemainingSessions' => 0, 'SubjectID' => 4]),
            'single_zero' => $this->createCountModeClass($student->id, $stopped + ['RemainingSessions' => 0, 'SubjectID' => 5]),
            'single_left' => $this->createCountModeClass($student->id, $stopped + ['RemainingSessions' => 5, 'SubjectID' => 6]),
        ];
        $reports = array_map(fn (StudentClass $c) => $this->createConfirmedReport($student, $c), $courses);
        $use = fn (int $lessons) => \App\Models\PackageSessionLedger::create(['package_id' => $own, 'student_class_id' => $courses['zero']->ID, 'delta' => -$lessons, 'reason' => 'attendance']);
        $assertShown = function (array $expected) use ($auth, $reports): void {
            $rows = collect($this->withHeaders($auth)->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30')->assertOk()->json('data'))->keyBy('report_id');
            foreach ($expected as $key => [$code, $remaining]) {
                $row = $rows[$reports[$key]->id];
                $this->assertSame([$code, $remaining], [$row['course_lifecycle'], $row['remaining_sessions']], "list: {$key}");
                $receipt = $this->withHeaders($auth)->getJson("/api/v1/payment-reports/{$reports[$key]->id}/receipt")->assertOk()->json();
                $this->assertSame($code, $receipt['course_lifecycle'], "receipt: {$key}");
                $this->assertSame($code === 'history_completed', str_contains($row['first_session_note'], '歷史'), "list note: {$key}");
                $this->assertSame($row['first_session_note'], $receipt['first_session_note'], "receipt note: {$key}");
            }
        };
        $unchanged = ['foreign' => ['history_completed', 0], 'single_zero' => ['history_completed', 0], 'single_left' => ['paused', 5]];

        $use(3);
        $assertShown(['zero' => ['paused', 7], 'unknown' => ['paused', 7], 'stale' => ['paused', 7]] + $unchanged);

        $use(7);
        $assertShown(['zero' => ['history_completed', 0], 'unknown' => ['history_completed', 0], 'stale' => ['history_completed', 0]] + $unchanged);

        // A course since moved to another student: this student's receipt row does not show the new student's plan.
        $other = $this->createStudent(1);
        $moved = $this->createCountModeClass($other->id, $stopped + ['PackageID' => $plan($other->id), 'RemainingSessions' => 0, 'SubjectID' => 7]);
        $report = $this->createConfirmedReport($student, $moved);
        $row = collect($this->withHeaders($auth)->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30')->assertOk()->json('data'))->firstWhere('report_id', $report->id);
        $this->assertSame(['history_completed', 0], [$row['course_lifecycle'], $row['remaining_sessions']]);
    }

    /** #4847 review: a confirmed report without InvoiceID whose Payment is on this student's bill is not a mismatch. */
    public function test_ledger_receipt_linked_only_by_payment_is_on_the_bill(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01', 'DueDate' => '2026-04-10',
            'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid', 'billing_period' => '2026-04']);
        $payment = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-04-05', 'Method' => 'cash']);
        $report = PaymentReport::create(['StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name, 'payment_date' => '2026-04-05', 'payment_method' => 'cash', 'reported_amount' => 8800,
            'status' => 'confirmed', 'confirmed_at' => Carbon::parse('2026-04-05 12:00:00'), 'confirmed_by' => 1, 'payment_id' => $payment->id,
            'report_token_hash' => hash('sha256', 'ledger-link-' . uniqid()), 'token_expires_at' => Carbon::now()->addDay()]);
        $report->update(['InvoiceID' => null]);
        $payment->update(['payment_report_id' => $report->id]);

        $codes = collect($this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}")->assertOk()->json('anomalies'))->pluck('code')->all();
        $this->assertNotContains('receipt_without_invoice', $codes);
    }

    /** in-app #576 / #5511: an orphan remains traceable but must not offer a known-impossible void. */
    public function test_ledger_source_course_availability_controls_the_receipt_action_without_writes(): void
    {
        config(['feature_flags.values' => ['FEATURE_RECEIPT_REASSIGN' => true]]); // #5113: the move entry follows the same judgment
        $token = $this->createDirectorToken([1]);
        foreach ([[true, true], [true, false], [false, false]] as [$missing, $hasPayment]) {
            $student = $this->createStudent(1);
            $anchor = $this->createCountModeClass($student->id);
            $source = $this->createCountModeClass($student->id, ['Paid' => 1]);
            // A bill naming another student is not recovered merely because its old course ID matches a receipt.
            $billStudent = $missing ? $this->createStudent(1) : $student;
            $invoice = Invoice::create(['StudentID' => $billStudent->id, 'StudentClassID' => $source->ID,
                'IssueDate' => '2026-04-01', 'DueDate' => '2026-04-10', 'TotalAmount' => 8800,
                'PaidAmount' => 8800, 'Status' => 'paid']);
            $payment = $hasPayment ? Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800,
                'PaidAt' => '2026-04-05', 'Method' => 'cash']) : null;
            $report = $this->createConfirmedReport($student, $source, ['reported_amount' => 8800,
                'InvoiceID' => $missing ? $invoice->id : null, 'payment_id' => $payment?->id]);
            if ($missing) DB::table('StudentClass')->where('ID', $source->ID)->delete();
            $before = [$report->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $payment?->fresh()->getRawOriginal()];

            $json = $this->withToken($token)->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertOk()->json();
            $anomalies = collect($json['anomalies'])->where('report_id', $report->id);
            $this->assertNotEmpty($anomalies->all());
            $this->assertContains('receipt_without_invoice', $anomalies->pluck('code')->all());
            foreach ($anomalies as $anomaly) {
                $this->assertSame($missing ? 'manual_review' : 'void_report', $anomaly['action']['type']);
            }
            if ($missing) {
                $this->assertNotContains($invoice->id, array_column($json['invoices'], 'id'), 'a foreign invoice stays private');
                $this->assertStringContainsString('回報給總部', $anomalies->first()['message']);
            }
            $receipt = collect($json['receipts'])->firstWhere('report_id', $report->id);
            $this->assertSame('confirmed', $receipt['status']);
            $this->assertSame(8800, $receipt['amount']);
            $this->assertTrue($json['can_reassign_receipt']);
            $this->assertSame($missing ?: null, $receipt['history_read_only'] ?? null, 'only a receipt whose course is gone loses the move');
            $this->assertSame($before, [$report->fresh()->getRawOriginal(), $invoice->fresh()->getRawOriginal(), $payment?->fresh()->getRawOriginal()]);
            $this->withToken($this->createDirectorToken([2]))
                ->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertForbidden();
        }
    }

    /** #5511: the actual legacy shape has a valid paid bill and one-way receipt/payment link; only the course is gone. */
    public function test_ledger_retains_owned_historical_bill_payment_and_receipt_without_reassigning_them(): void
    {
        config()->set('billing.bill_correction_campus_ids', [1]);
        $student = $this->createStudent(1);
        $anchor = $this->createCountModeClass($student->id);
        $source = $this->createCountModeClass($student->id, ['Paid' => 1]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $source->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 4400, 'Status' => 'paid']);
        $payment = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4400, 'PaidAt' => '2026-04-05', 'Method' => 'transfer']);
        $report = $this->createConfirmedReport($student, $source, ['reported_amount' => 4400,
            'InvoiceID' => $invoice->id, 'payment_id' => $payment->id]);
        DB::table('StudentClass')->where('ID', $source->ID)->delete();
        $before = [$invoice->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal(), $report->fresh()->getRawOriginal()];

        $json = $this->withToken($this->createDirectorToken([1]))
            ->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertOk()->json();
        $bill = collect($json['invoices'])->firstWhere('id', $invoice->id);
        $this->assertNotNull($bill, 'a deleted course must not hide its owned original bill');
        $this->assertTrue($bill['historical_course_missing']);
        $this->assertSame([4400, 4400, 0, 'paid'], [$bill['total_amount'], $bill['calculated_applied_amount'], $bill['outstanding_amount'], $bill['status']]);
        $this->assertFalse($bill['can_direct_void']);
        $this->assertFalse($bill['can_exception_void']);
        $this->assertFalse($bill['can_correct'] ?? false);
        $this->assertSame($report->id, $bill['payments'][0]['report_id']);
        $this->assertSame($payment->id, $bill['payments'][0]['id']);
        $this->assertEmpty(collect($json['anomalies'])->where('report_id', $report->id)->all());
        $this->assertTrue(data_get(collect($json['receipts'])->firstWhere('report_id', $report->id), 'history_read_only'), 'a receipt on a historical bill is read-only (#5113 move)');
        $this->assertSame($before, [$invoice->fresh()->getRawOriginal(), $payment->fresh()->getRawOriginal(), $report->fresh()->getRawOriginal()]);
        $this->withToken($this->createDirectorToken([2]))->getJson("/api/v1/accounting/ledger?student_id={$student->id}")->assertForbidden();
        $this->withToken($this->createDirectorToken([]))->getJson("/api/v1/accounting/ledger?student_id={$student->id}")->assertForbidden();
    }

    public function test_historical_bills_do_not_offer_mutations_when_the_normal_bill_would(): void
    {
        config()->set('billing.bill_correction_campus_ids', [1]);
        $student = $this->createStudent(1);
        $anchor = $this->createCountModeClass($student->id);
        foreach ([false, true] as $paid) {
            $source = $this->createCountModeClass($student->id);
            $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $source->ID,
                'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => $paid ? 4400 : 0, 'Status' => $paid ? 'paid' : 'unpaid']);
            if ($paid) Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4400, 'PaidAt' => '2026-04-05', 'Method' => 'transfer']);
            DB::table('StudentClass')->where('ID', $source->ID)->delete();
            $before = $invoice->fresh()->getRawOriginal();
            $json = $this->withToken($this->createDirectorToken([1]))
                ->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertOk()->json();
            $row = collect($json['invoices'])->firstWhere('id', $invoice->id);
            $this->assertNotNull($row);
            $this->assertSame([false, false, false], [$row['can_direct_void'], $row['can_exception_void'], $row['can_correct']]);
            $this->assertSame($paid ? 0 : 4400, $row['outstanding_amount'], 'read the original ledger; do not fabricate or waive debt');
            $this->assertSame($before, $invoice->fresh()->getRawOriginal());
        }
    }

    public function test_historical_fallback_keeps_void_notes_and_unanchored_bills_out_of_the_live_invoice_list(): void
    {
        $student = $this->createStudent(1);
        $anchor = $this->createCountModeClass($student->id);
        $source = $this->createCountModeClass($student->id);
        $void = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $source->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 0, 'Status' => 'void', 'Note' => 'synthetic cancellation history']);
        $unanchored = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => 0,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 4400, 'Status' => 'paid']);
        DB::table('StudentClass')->where('ID', $source->ID)->delete();
        $json = $this->withToken($this->createDirectorToken([1]))
            ->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertOk()->json();
        $this->assertNotContains($void->id, array_column($json['invoices'], 'id'));
        $this->assertNotContains($unanchored->id, array_column($json['invoices'], 'id'));
        $this->assertContains($void->id, array_column($json['voided_invoice_notes'], 'invoice_id'));
    }

    public function test_historical_invoice_fallback_refuses_a_live_foreign_course_or_foreign_line(): void
    {
        $student = $this->createStudent(1);
        $anchor = $this->createCountModeClass($student->id);
        $other = $this->createStudent(2);
        $foreign = $this->createCountModeClass($other->id);
        foreach ([false, true] as $foreignLine) {
            $source = $foreignLine ? $this->createCountModeClass($student->id) : $foreign;
            $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $source->ID,
                'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 4400, 'Status' => 'paid']);
            if ($foreignLine) {
                DB::table('InvoiceItem')->insert(['InvoiceID' => $invoice->id, 'StudentClassID' => $foreign->ID,
                    'Description' => 'synthetic foreign line', 'Amount' => 4400]);
                DB::table('StudentClass')->where('ID', $source->ID)->delete();
            }
            $this->createConfirmedReport($student, $source, ['InvoiceID' => $invoice->id]);
            $json = $this->withToken($this->createDirectorToken([1]))
                ->getJson("/api/v1/accounting/ledger?student_class_id={$anchor->ID}")->assertOk()->json();
            $this->assertNotContains($invoice->id, array_column($json['invoices'], 'id'));
        }
    }

    public function test_historical_invoice_stays_read_only_when_its_receipt_names_a_different_live_course(): void
    {
        $student = $this->createStudent(1);
        $live = $this->createCountModeClass($student->id);
        $old = $this->createCountModeClass($student->id);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $old->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 4400, 'Status' => 'paid']);
        $report = $this->createConfirmedReport($student, $live, ['InvoiceID' => $invoice->id]);
        DB::table('StudentClass')->where('ID', $old->ID)->delete();
        $json = $this->withToken($this->createDirectorToken([1]))
            ->getJson("/api/v1/accounting/ledger?student_class_id={$live->ID}")->assertOk()->json();
        $anomalies = collect($json['anomalies'])->where('report_id', $report->id);
        $this->assertGreaterThanOrEqual(2, $anomalies->count());
        foreach ($anomalies as $anomaly) $this->assertSame('manual_review', $anomaly['action']['type']);
    }

    public function test_historical_payment_link_blocks_a_receipt_with_a_different_unavailable_invoice_pointer(): void
    {
        $student = $this->createStudent(1);
        $live = $this->createCountModeClass($student->id);
        $old = $this->createCountModeClass($student->id);
        $other = $this->createStudent(2);
        $foreign = $this->createCountModeClass($other->id);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $old->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 4400, 'Status' => 'paid']);
        $unavailable = Invoice::create(['StudentID' => $other->id, 'StudentClassID' => $foreign->ID,
            'IssueDate' => '2026-04-01', 'TotalAmount' => 4400, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        $payment = Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4400, 'PaidAt' => '2026-04-05', 'Method' => 'cash']);
        $report = $this->createConfirmedReport($student, $live, ['InvoiceID' => $unavailable->id, 'payment_id' => $payment->id]);
        DB::table('StudentClass')->where('ID', $old->ID)->delete();
        $json = $this->withToken($this->createDirectorToken([1]))
            ->getJson("/api/v1/accounting/ledger?student_class_id={$live->ID}")->assertOk()->json();
        $this->assertNotContains($unavailable->id, array_column($json['invoices'], 'id'));
        $anomalies = collect($json['anomalies'])->where('report_id', $report->id);
        $this->assertNotEmpty($anomalies->all());
        foreach ($anomalies as $anomaly) $this->assertSame('manual_review', $anomaly['action']['type']);
    }

    public function test_accounting_ledger_aligns_invoice_payments_and_receipts(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-05',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);
        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate' => '2026-03-01',
            'StartTime' => '18:00',
            'EndTime' => '20:00',
            'Status' => 'scheduled',
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'DueDate' => '2026-04-10',
            'TotalAmount' => 8800,
            'PaidAmount' => 8800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        $paymentA = Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 5000,
            'PaidAt' => '2026-04-05',
            'Method' => 'cash',
            'Note' => '第一筆',
        ]);
        $reportA = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-05',
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::parse('2026-04-05 12:00:00'),
            'confirmed_by' => 1,
            'payment_id' => $paymentA->id,
            'report_token_hash' => hash('sha256', 'ledger-a-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $paymentA->update(['payment_report_id' => $reportA->id]);

        $paymentB = Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 3800,
            'PaidAt' => '2026-04-06',
            'Method' => 'transfer',
            'Note' => '第二筆',
        ]);
        $reportB = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-06',
            'payment_method' => 'transfer',
            'reported_amount' => 3800,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::parse('2026-04-06 12:00:00'),
            'confirmed_by' => 1,
            'payment_id' => $paymentB->id,
            'report_token_hash' => hash('sha256', 'ledger-b-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $paymentB->update(['payment_report_id' => $reportB->id]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}");

        $res->assertOk()
            ->assertJsonPath('student.id', $student->id)
            ->assertJsonPath('summary.invoice_total', 8800)
            ->assertJsonPath('summary.applied_total', 8800)
            ->assertJsonPath('summary.outstanding_total', 0)
            ->assertJsonPath('summary.receipt_count', 2)
            ->assertJsonPath('summary.anomaly_count', 0)
            ->assertJsonPath('invoices.0.id', $invoice->id)
            ->assertJsonPath('invoices.0.invoice_no', 'INV-202604-' . str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('invoices.0.first_session_date', '2026-03-01')
            ->assertJsonPath('courses.0.first_session_date', '2026-03-01')
            ->assertJsonPath('invoices.0.calculated_applied_amount', 8800)
            ->assertJsonPath('invoices.0.overpaid_amount', 0)
            ->assertJsonPath('invoices.0.payments.0.receipt_no', 'RCPT-202604-' . str_pad((string) $reportA->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('invoices.0.payments.0.application_status', 'applied')
            ->assertJsonPath('invoices.0.payments.1.receipt_no', 'RCPT-202604-' . str_pad((string) $reportB->id, 6, '0', STR_PAD_LEFT))
            ->assertJsonPath('invoices.0.payments.1.application_status', 'applied');
    }

    public function test_accounting_ledger_does_not_show_a_reversed_receipt_as_overpaid(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 500, 'Paid' => 0]);
        // The first receipt fills the bill; before the fix the reversed duplicate was still allocated and showed as 多收.
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-10-01',
            'DueDate' => '2026-10-10',
            'TotalAmount' => 500,
            'PaidAmount' => 0,
            'Status' => 'paid',
            'billing_period' => '2026-10',
        ]);
        $receipt = Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 500,
            'PaidAt' => '2026-10-09',
            'Method' => 'cash',
            'Note' => '第一筆',
        ]);
        $extra = Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => 500,
            'PaidAt' => '2026-10-09',
            'Method' => 'cash',
            'Note' => '重複登記',
        ]);
        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'InvoiceID' => $invoice->id,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-10-09',
            'payment_method' => 'cash',
            'reported_amount' => 500,
            'status' => 'voided',
            'payment_id' => $extra->id,
            'report_token_hash' => hash('sha256', 'ledger-reversed-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $extra->update(['payment_report_id' => $report->id]);
        // 撤銷 writes this reversal row (PaymentReportController::void).
        Payment::create([
            'InvoiceID' => $invoice->id,
            'Amount' => -500,
            'PaidAt' => '2026-10-10',
            'Method' => 'void',
            'Note' => '重複收款',
            'payment_report_id' => $report->id,
        ]);

        $payments = collect($this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}")
            ->assertOk()
            ->json('invoices.0.payments'))->keyBy('id');

        $this->assertSame('applied', $payments[$receipt->id]['application_status']);
        $this->assertSame('voided', $payments[$extra->id]['application_status']);
        $this->assertSame(0, $payments[$extra->id]['unapplied_amount']);
        $this->assertSame([], $payments->where('application_status', 'overpayment_pending_review')->keys()->all());
    }

    public function test_accounting_ledger_exposes_last5_note_and_rejected_reports_director_only(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $mk = fn (string $status, string $last5, string $note) => PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-05',
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => $last5,
            'note' => $note,
            'status' => $status,
            'report_token_hash' => hash('sha256', 'led-l5-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ]);
        $pending = $mk('pending', '12345', '家長補充備註');
        $rejected = $mk('rejected', '67890', '');

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}");
        $res->assertOk();
        $rows = collect($res->json('receipts'))->keyBy('report_id');
        $this->assertSame('12345', $rows[$pending->id]['account_last5']);
        $this->assertSame('家長補充備註', $rows[$pending->id]['note']);
        $this->assertSame('rejected', $rows[$rejected->id]['status']);
        $this->assertSame('67890', $rows[$rejected->id]['account_last5']);
        $this->assertSame('', $rows[$rejected->id]['receipt_no']);
        $this->assertStringStartsWith('RCPT-', $rows[$pending->id]['receipt_no']);

        $teacher = User::create([
            'LoginName' => 'teacher_' . uniqid() . '@test.com', 'Name' => 'T', 'PSW' => 'secret',
            'type' => 'T', 'phone' => 912345679,
        ]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $teacher->id, 'token' => $raw, 'expires_at' => Carbon::now()->addDay()]);
        $this->withHeaders(['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}")
            ->assertForbidden();
    }

    public function test_accounting_payments_note_prefers_linked_payment_note_when_confirmed(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01',
            'DueDate' => '2026-05-15', 'TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-04-10', 'Method' => 'cash', 'Note' => '確認時覆寫',
        ]);
        $report = $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10', 'payment_method' => 'cash', 'reported_amount' => 5000,
            'note' => '舊備註', 'payment_id' => $payment->id,
        ]);

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');
        $res->assertOk()->assertJsonPath('data.0.note', '確認時覆寫');

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/payment-reports/{$report->id}/receipt")
            ->assertOk()->assertJsonPath('note', '確認時覆寫');

        $report->update(['status' => 'voided']);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30&status=voided')
            ->assertOk()->assertJsonPath('data.0.note', '確認時覆寫');
    }

    public function test_accounting_hides_audit_note_and_denies_directors_without_campus(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01',
            'DueDate' => '2026-05-15', 'TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-04-10', 'Method' => 'transfer', 'Note' => '繳費回報核帳確認 (report #1)',
        ]);
        $report = $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10', 'payment_method' => 'transfer', 'reported_amount' => 5000,
            'note' => null, 'account_last5' => '12345', 'payment_id' => $payment->id,
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/payment-reports/{$report->id}/receipt")->assertOk()->assertJsonPath('note', '');

        $noCampus = $this->createDirectorToken([]);
        foreach (["/api/v1/accounting/ledger?student_class_id={$sc->ID}", '/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30', '/api/v1/accounting/payments?start=2026-04-01&end=2026-04-30'] as $url) {
            $this->withHeaders(['Authorization' => "Bearer {$noCampus}", 'Accept' => 'application/json'])->getJson($url)->assertForbidden();
        }
    }

    public function test_accounting_ledger_note_uses_payment_note_and_flags_tutoring(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-04-01',
            'DueDate' => '2026-05-15', 'TotalAmount' => 5000, 'PaidAmount' => 5000, 'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        $payment = Payment::create([
            'InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-04-10', 'Method' => 'cash', 'Note' => '確認時覆寫',
        ]);
        $report = $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10', 'payment_method' => 'cash', 'reported_amount' => 5000,
            'note' => '舊備註', 'payment_id' => $payment->id,
        ]);
        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}")->assertOk();
        $this->assertSame('確認時覆寫', collect($res->json('receipts'))->firstWhere('report_id', $report->id)['note']);
        $this->assertFalse($res->json('scope.no_payment_obligation'));

        $tutoring = $this->createCountModeClass($student->id, ['ClassType' => 'tutoring', 'Charge' => 0]);
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$tutoring->ID}")
            ->assertOk()->assertJsonPath('scope.no_payment_obligation', true);
    }

    public function test_accounting_ledger_caps_applied_amount_and_marks_excess_payment(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'DueDate' => '2026-04-10',
            'TotalAmount' => 8800,
            'PaidAmount' => 12800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);

        foreach ([5000, 3800, 4000] as $idx => $amount) {
            $payment = Payment::create([
                'InvoiceID' => $invoice->id,
                'Amount' => $amount,
                'PaidAt' => '2026-04-' . str_pad((string) (5 + $idx), 2, '0', STR_PAD_LEFT),
                'Method' => $idx === 2 ? 'cash' : 'transfer',
                'Note' => '第' . ($idx + 1) . '筆',
            ]);
            $report = PaymentReport::create([
                'StudentID' => $student->id,
                'StudentClassID' => $sc->ID,
                'InvoiceID' => $invoice->id,
                'reported_by_name' => $student->name,
                'payment_date' => '2026-04-' . str_pad((string) (5 + $idx), 2, '0', STR_PAD_LEFT),
                'payment_method' => $idx === 2 ? 'cash' : 'transfer',
                'reported_amount' => $amount,
                'status' => 'confirmed',
                'confirmed_at' => Carbon::parse('2026-04-' . str_pad((string) (5 + $idx), 2, '0', STR_PAD_LEFT) . ' 12:00:00'),
                'confirmed_by' => 1,
                'payment_id' => $payment->id,
                'report_token_hash' => hash('sha256', 'ledger-overpay-' . $idx . '-' . uniqid()),
                'token_expires_at' => Carbon::now()->addDay(),
            ]);
            $payment->update(['payment_report_id' => $report->id]);
        }

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}");

        $res->assertOk()
            ->assertJsonPath('summary.invoice_total', 8800)
            ->assertJsonPath('summary.applied_total', 8800)
            ->assertJsonPath('summary.overpaid_total', 4000)
            ->assertJsonPath('summary.outstanding_total', 0)
            ->assertJsonPath('invoices.0.calculated_applied_amount', 8800)
            ->assertJsonPath('invoices.0.overpaid_amount', 4000)
            ->assertJsonPath('invoices.0.payments.0.applied_amount', 5000)
            ->assertJsonPath('invoices.0.payments.0.application_status', 'applied')
            ->assertJsonPath('invoices.0.payments.1.applied_amount', 3800)
            ->assertJsonPath('invoices.0.payments.1.application_status', 'applied')
            ->assertJsonPath('invoices.0.payments.2.applied_amount', 0)
            ->assertJsonPath('invoices.0.payments.2.unapplied_amount', 4000)
            ->assertJsonPath('invoices.0.payments.2.application_status', 'overpayment_pending_review')
            ->assertJsonPath('anomalies.0.code', 'overpayment_pending_review')
            // in-app #446: PaidAmount that equals the payment total is one overpay, not a second 金額不一致.
            ->assertJsonMissing(['code' => 'paid_amount_mismatch']);
    }

    public function test_accounting_settled_courses_includes_paid_count_course_without_low_sessions(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->update(['name' => '吳艾潼']);
        $sc = $this->createCountModeClass($student->id, [
            'Charge' => 8800,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
            'RemainingSessions' => 8,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/settled-courses?branch_id=1&student=吳艾潼');

        $res->assertOk()
            ->assertJsonPath('summary.course_count', 1)
            ->assertJsonPath('summary.legacy_count', 1)
            ->assertJsonPath('data.0.student_class_id', $sc->ID)
            ->assertJsonPath('data.0.student_name', '吳艾潼')
            ->assertJsonPath('data.0.schedule_mode', 'count')
            ->assertJsonPath('data.0.legacy_paid_without_invoice', true);
    }

    /** In-app #428 / #438: #4339 exempted trials from 需核對 in the course list and alerts, not in 已結清. */
    public function test_accounting_settled_courses_does_not_flag_a_trial_fee_recorded_by_date(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->update(['name' => '試聽生']);
        $sc = $this->createCountModeClass($student->id, [
            'ClassType' => 'trial',
            'Charge' => 500,
            'Paid' => 1,
            'PayDate' => '2026-04-10',
            'RemainingSessions' => 1,
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/settled-courses?branch_id=1&student=試聽生')
            ->assertOk()
            ->assertJsonPath('data.0.student_class_id', $sc->ID)
            ->assertJsonPath('data.0.legacy_paid_without_invoice', false)
            ->assertJsonPath('summary.legacy_count', 0);
    }

    /** In-app #428 / #438: the same evidence rule as the course list, so a label here always has an action in the ledger. */
    public function test_accounting_settled_courses_does_not_flag_a_paid_package_member_whose_payment_sits_on_its_sibling(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->update(['name' => '共用方案生']);
        $package = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => 'P', 'billing_mode' => 'count', 'total_sessions' => 16,
            'remaining_sessions' => 16, 'used_sessions' => 0, 'rate' => 550, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'paid_at' => '2026-04-10', 'stop' => false, 'enabled' => true,
        ]);
        $lead = $this->createCountModeClass($student->id, ['Paid' => 1, 'PayDate' => '2026-04-10', 'PackageID' => $package->id]);
        $follower = $this->createCountModeClass($student->id, ['Paid' => 1, 'PayDate' => '2026-04-10', 'PackageID' => $package->id, 'SubjectID' => 2]);
        $invoice = Invoice::create(['StudentID' => $student->id, 'StudentClassID' => $lead->ID, 'IssueDate' => '2026-04-10',
            'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'cash']);

        $rows = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/accounting/settled-courses?branch_id=1&student=共用方案生')
            ->assertOk()->assertJsonPath('summary.legacy_count', 0)->json('data');
        $this->assertSame([false, false], collect($rows)->whereIn('student_class_id', [$lead->ID, $follower->ID])->pluck('legacy_paid_without_invoice')->all());
    }

    public function test_accounting_settled_courses_marks_overpayment_exception(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $student->update(['name' => '吳艾潼']);
        $sc = $this->createCountModeClass($student->id, ['Charge' => 8800, 'Paid' => 1]);
        $invoice = Invoice::create([
            'StudentID' => $student->id,
            'StudentClassID' => $sc->ID,
            'IssueDate' => '2026-04-01',
            'DueDate' => '2026-04-10',
            'TotalAmount' => 8800,
            'PaidAmount' => 12800,
            'Status' => 'paid',
            'billing_period' => '2026-04',
        ]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => '2026-04-10', 'Method' => 'cash']);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 4000, 'PaidAt' => '2026-04-11', 'Method' => 'cash']);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/settled-courses?branch_id=1&student=吳艾潼');

        $res->assertOk()
            ->assertJsonPath('summary.course_count', 1)
            ->assertJsonPath('summary.exception_count', 1)
            ->assertJsonPath('summary.overpaid_total', 4000)
            ->assertJsonPath('data.0.paid_amount', 8800)
            ->assertJsonPath('data.0.overpaid_amount', 4000)
            ->assertJsonPath('data.0.has_exception', true);
    }

    public function test_accounting_ledger_rejects_cross_campus_access(): void
    {
        $token = $this->createDirectorToken([2]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/accounting/ledger?branch_id=1&student_class_id={$sc->ID}");

        $res->assertStatus(403);
    }

    public function test_accounting_payments_rejects_cross_campus_branch(): void
    {
        $token = $this->createDirectorToken([2]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10',
            'payment_method' => 'cash',
            'reported_amount' => 5000,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertStatus(403);
    }

    public function test_accounting_payments_does_not_expose_account_last5(): void
    {
        $token = $this->createDirectorToken([1]);
        $student = $this->createStudent(1);
        $sc = $this->createCountModeClass($student->id);
        $this->createConfirmedReport($student, $sc, [
            'payment_date' => '2026-04-10',
            'payment_method' => 'transfer',
            'reported_amount' => 8800,
            'account_last5' => '54321',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson('/api/v1/accounting/payments/export?branch_id=1&start=2026-04-01&end=2026-04-30');

        $res->assertOk();
        $payload = json_encode($res->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('54321', $payload);
        $this->assertArrayNotHasKey('account_last5', $res->json('data.0'));
    }

    // ── Helpers ─────────────────────────────────────────────────────

    private function assertStringContains(string $needle, string $haystack): void
    {
        $this->assertTrue(
            str_contains($haystack, $needle),
            "Failed asserting that '{$haystack}' contains '{$needle}'"
        );
    }

    private function createDirectorToken(array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'director_' . uniqid() . '@test.com',
            'Name' => 'TestDirector',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => 912345678,
        ]);

        foreach ($campusIds as $cid) {
            UserCampus::create([
                'CampusID' => $cid,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }

        $raw = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $raw,
            'expires_at' => Carbon::now()->addDay(),
        ]);

        return $raw;
    }

    private function createStudent(int $campusId): Student
    {
        return Student::create([
            'name' => '測試學生' . uniqid(),
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'Phone' => '0912345678',
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function createCountModeClass(int $studentId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now(),
            'EndDate' => null,
            'TotalHours' => 20,
            'Memo' => null,
            'Charge' => 8800,
            'Pay' => null,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => null,
            'Rate' => null,
            'LearnTimeID' => null,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 5,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ], $overrides));
    }

    private function createConfirmedReport(Student $student, StudentClass $studentClass, array $overrides = []): PaymentReport
    {
        return PaymentReport::create(array_merge([
            'StudentID' => $student->id,
            'StudentClassID' => $studentClass->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-04-10',
            'payment_method' => 'cash',
            'reported_amount' => 5000,
            'status' => 'confirmed',
            'confirmed_at' => Carbon::parse('2026-04-10 12:00:00'),
            'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'accounting-' . uniqid()),
            'token_expires_at' => Carbon::now()->addDay(),
        ], $overrides));
    }
}
