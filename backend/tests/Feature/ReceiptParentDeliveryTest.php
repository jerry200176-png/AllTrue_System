<?php

namespace Tests\Feature;

use App\Models\{Campus, ClassSession, Guardian, ParentSession, Payment, PaymentReport, StudentGuardian, StudentLineBinding};
use App\Services\ParentBinding\TelegramBindCodeService;
use Illuminate\{Foundation\Testing\RefreshDatabase, Http\Client\ConnectionException, Support\Facades\DB, Support\Facades\Http};
use PHPUnit\Framework\Attributes\TestWith;
use Tests\{Support\ReceiptReassignFixtures, TestCase};

final class ReceiptParentDeliveryTest extends TestCase
{
    use ReceiptReassignFixtures, RefreshDatabase;

    private const AMOUNT = 3200;
    private PaymentReport $report;
    private string $url;
    private string $send;
    private int $response = 200;
    private ?\Closure $afterFirstPush = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Http::preventStrayRequests();
        Http::fake(['api.line.me/*' => function ($request) {
            if ($this->afterFirstPush) {
                ($this->afterFirstPush)();
                $this->afterFirstPush = null;
            }
            if ($request['to'] === 'Uother') return Http::response([], 400);
            if (!$this->response) throw new ConnectionException('timeout');
            return Http::response([], $this->response);
        }]);
        DB::table('Campus')->updateOrInsert(['id' => 1], ['name' => '測試校', 'messaging_channel_token' => 'stub-channel']);
        $this->withToken($this->token('A', 1));
        $bill = $this->bill($this->student(1), 8500, 'unpaid', self::AMOUNT);
        $this->report = $this->confirmedReport($bill);
        $this->report->update(['note' => 'staff-secret', 'account_last5' => '12345', 'backfill_note' => 'internal-only']);
        $this->url = "/api/v1/payment-reports/{$this->report->id}/receipt";
        $this->send = $this->url . '/send-to-parents';
        foreach (['attended' => '09:10', 'scheduled' => '18:30', 'cancelled' => '14:00'] as $status => $start) {
            ClassSession::create(['StudentClassID' => $this->report->StudentClassID, 'Status' => $status,
                'SessionDate' => '2026-11-10', 'StartTime' => $start, 'EndTime' => $status === 'attended' ? '10:30' : '20:00']);
        }
        $this->bindParent('Uverified');
    }

    private function bindParent(string $lineId, int $campus = 1, bool $verified = true): void
    {
        StudentLineBinding::create(['student_id' => $this->report->StudentID, 'campus_id' => $campus, 'line_user_id' => $lineId,
            'bound_at' => now()->subYear(), 'verified_at' => $verified ? now()->subYear() : null, 'verification_method' => 'contact_phone']);
    }

    private function version(): array
    {
        $preview = $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.eligible', true);
        $this->assertStringNotContainsString('Uverified', $preview->content());
        $this->assertStringNotContainsString('stub-channel', $preview->content());
        return ['snapshot' => $preview->json('parent_delivery.snapshot')];
    }

    public function test_only_a_confirmed_payment_is_sent_with_its_own_amount_and_every_lesson_time(): void
    {
        $this->bindParent('Uforeign', 2);
        $this->bindParent('Unotverified', 1, false);
        $before = $this->snapshot();
        $body = $this->version();
        Http::assertNothingSent();
        $this->postJson($this->send, $body)->assertOk()->assertJson(['total' => 1, 'sent' => 1, 'uncertain' => 0]);
        $after = $this->snapshot();
        $this->assertGreaterThan($before['audit'], $after['audit']);
        unset($before['audit'], $after['audit']);
        $this->assertSame($before, $after);
        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $this->assertSame('Uverified', $request['to']);
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer stub-channel'));
        $this->assertSame('flex', $request['messages'][0]['type']);
        $text = json_encode($request['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['電子收據', sprintf('R-%06d', $this->report->id), '測試校', '3,200', '匯款', '2026/11/10', '09:10–10:30', '18:30–20:00', '預計'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        foreach (['8,500', 'staff-secret', '12345', 'internal-only', '14:00', '應繳', '繳費通知', 'Uforeign'] as $secret) {
            $this->assertStringNotContainsString($secret, $text);
        }
        $this->postJson($this->send, $body)->assertConflict()->assertJsonPath('code', 'receipt_recently_sent');
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.eligible', false)
            ->assertJsonPath('parent_delivery.code', 'receipt_recently_sent');
        Http::assertSentCount(1);
    }

    public function test_director_switch_changes_both_previews_but_only_an_explicit_current_receipt_is_sent(): void
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        config(['feature_flags.values' => []]);
        Campus::findOrFail(1)->update(['TelegramToken' => 'fake-bot', 'TelegramWebhookSecret' => 'fake-hook']);
        $student = $this->report->StudentID;
        $line = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $binding = StudentLineBinding::where('student_id', $student)->where('line_user_id', 'Uverified')->firstOrFail();
        $binding->update(['line_user_id' => $line]);
        $parent = Guardian::create(['line_user_id' => $line]);
        StudentGuardian::create(['student_id' => $student, 'campus_id' => 1, 'guardian_id' => $parent->id, 'student_line_binding_id' => $binding->id]);
        $session = ParentSession::create(['StudentID' => $student, 'line_user_id' => $line,
            'TokenHash' => hash('sha256', 'manual-billing-test'), 'ExpiresAt' => now()->addHour()]);
        $codes = app(TelegramBindCodeService::class);
        $codes->redeemAndBind($codes->issueForSession($session)['code'], 1, '781');
        $slip = "/api/v1/invoices/{$this->report->InvoiceID}/slip-data";
        $this->getJson($slip)->assertOk()->assertJsonPath('parent_line_bound', 1);
        $old = $this->version();
        $settings = '/api/v1/line/notify-settings';
        $this->putJson($settings, ['settings' => ['billing_telegram' => true]])->assertOk();
        $this->getJson($slip)->assertOk()->assertJsonPath('delivery_channels.telegram', 1)->assertJsonPath('parent_line_bound', 0);
        $this->getJson($this->url)->assertJsonPath('parent_delivery.channels.telegram', 1)->assertJsonPath('parent_delivery.channels.line', 0);
        $this->postJson($this->send, $old)->assertConflict();
        $preview = $this->version();
        $this->putJson($settings, ['settings' => ['billing_telegram' => false]])->assertOk();
        $this->postJson($this->send, $preview)->assertConflict();
        $this->putJson($settings, ['settings' => ['billing_telegram' => true]])->assertOk();
        $current = $this->version();
        Http::assertNothingSent();
        $this->postJson($this->send, $current)->assertOk()->assertJson(['sent' => 1, 'total' => 1]);
        $this->postJson($this->send, $current)->assertConflict()->assertJsonPath('code', 'receipt_recently_sent');
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && (string) $r['chat_id'] === '781'
            && str_contains($r['text'], '3,200') && !str_contains($r['text'], 'staff-secret'));
    }

    public function test_telegram_route_rechecks_bindings_and_keeps_the_guard_after_an_uncertain_push(): void
    {
        $line = $this->version();
        $route = new class {
            public int $total = 2;
            public array $channels = ['telegram' => 1, 'line' => 1];
            public string $digest = 'first';
            public ?array $block = null;
            public array $calls = [];

            public function deliver(string $kind, array $messages, $image, \Closure $stillCurrent): array
            {
                $current = $stillCurrent();
                $this->digest = 'changed-during-push';
                $this->calls[] = [$kind, $image, $current, $stillCurrent(), json_encode($messages, JSON_UNESCAPED_UNICODE)];
                return ['sent' => 0, 'total' => 2, 'attempted' => 1, 'uncertain' => true];
            }
        };
        app()->instance('billing.telegram', fn (int $student, int $campus) =>
            $student === (int) $this->report->StudentID && $campus === 1 ? $route : null);
        $this->postJson($this->send, $line)->assertConflict();
        $this->getJson($this->url)->assertJsonPath('parent_delivery.channels', $route->channels)
            ->assertJsonPath('parent_delivery.recipient_count', 2);
        $before = $this->version();
        $route->digest = 'same-count-new-parent';
        $this->postJson($this->send, $before)->assertConflict();
        $route->block = ['code' => 'route_blocked', 'message' => '尚未設定'];
        $this->postJson($this->send, $before)->assertStatus(422)->assertJsonPath('code', 'route_blocked');
        $route->total = 0;
        $this->postJson($this->send, $before)->assertStatus(422)->assertJsonPath('code', 'route_blocked');
        $route->total = 2;
        $route->block = null;
        $body = $this->version();
        $this->postJson($this->send, $body)->assertStatus(502)->assertJsonPath('code', 'delivery_unknown');
        $this->postJson($this->send, $body)->assertConflict()->assertJsonPath('code', 'receipt_recently_sent');
        $this->assertCount(1, $route->calls);
        $this->assertSame(['payment_receipt_manual', null, true, false], array_slice($route->calls[0], 0, 4));
        $this->assertStringContainsString('18:30–20:00', $route->calls[0][4]);
        $this->assertStringNotContainsString('staff-secret', $route->calls[0][4]);
        Http::assertNothingSent();
    }

    public function test_recipient_or_schedule_change_needs_a_new_confirmation_even_when_count_is_the_same(): void
    {
        $body = $this->version();
        StudentLineBinding::where('line_user_id', 'Uverified')->update(['line_user_id' => 'Unew']);
        $this->postJson($this->send, $body)->assertConflict()->assertJsonPath('code', 'receipt_changed');
        $current = $this->version();
        ClassSession::where('StudentClassID', $this->report->StudentClassID)->where('Status', 'scheduled')->update(['StartTime' => '18:45']);
        $this->postJson($this->send, $current)->assertConflict()->assertJsonPath('code', 'receipt_changed');
        Http::assertNothingSent();
        $this->postJson($this->send, $this->version())->assertOk();
        Http::assertSent(fn ($r) => $r['to'] === 'Unew' && str_contains(json_encode($r['messages']), '18:45'));
    }

    public function test_a_snapshot_is_required_and_no_other_parameters_or_other_campus_are_accepted(): void
    {
        $body = $this->version();
        $this->postJson($this->send)->assertStatus(422);
        $this->postJson($this->send, $body + ['to' => 'Uother', 'amount' => 5, 'messages' => ['override']])->assertStatus(422);
        $this->withToken($this->token('T', 1))->postJson($this->send, $body)->assertForbidden();
        $this->withToken($this->token('A', 2))->postJson($this->send, $body)->assertForbidden();
        $this->withToken('invalid')->postJson($this->send, $body)->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_an_unverified_parent_and_a_missing_campus_channel_require_different_actions(): void
    {
        $body = $this->version();
        DB::table('Campus')->where('id', 1)->update(['messaging_channel_token' => '  ']);
        $this->postJson($this->send, $body)->assertStatus(422)->assertJsonPath('code', 'campus_line_unavailable');
        StudentLineBinding::where('line_user_id', 'Uverified')->update(['verified_at' => null]);
        $this->postJson($this->send, $body)->assertStatus(422)->assertJsonPath('code', 'no_verified_campus_parent');
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.recipient_count', 0)
            ->assertJsonPath('parent_delivery.snapshot', null)->assertJsonPath('parent_delivery.eligible', false);
        Http::assertNothingSent();
    }

    public function test_void_pending_reversed_or_ambiguous_cash_is_not_a_receipt_for_delivery(): void
    {
        $body = $this->version();
        $this->report->update(['status' => 'pending']);
        $this->postJson($this->send, $body)->assertStatus(422);
        $this->report->update(['status' => 'confirmed', 'voided_at' => now()]);
        $this->postJson($this->send, $body)->assertStatus(422);
        $this->report->update(['voided_at' => null]);
        $this->report->invoice->update(['Status' => 'void']);
        $this->postJson($this->send, $body)->assertStatus(422);
        $this->report->invoice->update(['Status' => 'paid']);
        $this->report->payment->update(['Amount' => 1]);
        $this->postJson($this->send, $body)->assertStatus(422);
        $this->report->payment->update(['Amount' => self::AMOUNT]);
        $void = $this->payment($this->report->invoice, -self::AMOUNT, 'void');
        $this->postJson($this->send, $body)->assertStatus(422);
        $void->update(['payment_report_id' => $this->report->id]);
        $this->postJson($this->send, $body)->assertStatus(422);
        Http::assertNothingSent();
    }

    #[TestWith([['PaidAt' => '2026-11-11']]), TestWith([['Method' => 'cash']])]
    #[TestWith([['Method' => 'cash'], ['confirmed_by' => null, 'payment_method' => 'cash', 'backfill_note' => 'legacy import']])]
    public function test_mismatched_or_automatically_inferred_payments_are_not_receipts(array $fields, array $report = []): void
    {
        $snapshot = $this->version();
        if ($report) $this->report->update($report);
        Payment::whereKey($this->report->payment_id)->update($fields);
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.code', 'receipt_needs_review');
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_two_active_receipts_cannot_claim_one_payment_even_with_a_legacy_pointer(): void
    {
        $snapshot = $this->version();
        $other = $this->confirmedReport(['course' => $this->report->studentClass, 'invoice' => $this->report->invoice,
            'payment' => $this->report->payment]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.eligible', false);
        $this->getJson("/api/v1/payment-reports/{$other->id}/receipt")->assertOk()->assertJsonPath('parent_delivery.eligible', false);
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_an_offset_against_a_different_report_cannot_leave_a_receipt_without_cash(): void
    {
        $snapshot = $this->version();
        $other = $this->confirmedReport($this->bill($this->report->student, 8500, 'unpaid', self::AMOUNT));
        $this->payment($this->report->invoice, -self::AMOUNT, 'void')->update(['payment_report_id' => $other->id]);
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_only_a_proven_same_owner_shared_bill_can_receive_the_second_courses_payment(): void
    {
        $package = $this->package($this->report->student);
        $this->report->studentClass->update(['PackageID' => $package->id]);
        $anchor = $this->bill($this->report->student, 8000, 'unpaid', 0, ['PackageID' => $package->id, 'SubjectID' => 2]);
        $invoice = $this->report->invoice;
        $invoice->update(['StudentClassID' => $anchor['course']->ID, 'billing_snapshot' => [
            'source' => 'package_obligation', 'package_id' => $package->id,
        ]]);
        $snapshot = $this->version();
        $anchor['course']->update(['PackageID' => null]);
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        Http::assertNothingSent();
    }

    #[TestWith(['count']), TestWith(['date'])]
    public function test_combined_payment_cannot_be_sent_as_only_the_header_course(string $mode): void
    {
        $this->report->studentClass->update(['ScheduleMode' => $mode, 'StartDate' => '2026-11-01']);
        $this->report->invoice->update(['billing_period' => $mode === 'date' ? '2026-11' : null]);
        $before = $this->version();
        $other = $this->bill($this->report->student, 5300, 'unpaid', 0, ['SubjectID' => 2, 'ScheduleMode' => $mode])['course'];
        foreach ([[$this->report->StudentClassID, 3200], [$other->ID, 5300]] as [$course, $value]) {
            $this->report->invoice->items()->create(['StudentClassID' => $course, 'Amount' => $value, 'Description' => '學費']);
        }
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.code', 'receipt_needs_review');
        $this->postJson($this->send, $before)->assertStatus(422);
        Http::assertNothingSent();
    }

    private function packageForReceipt(array $options = []): \App\Models\CoursePackage
    {
        $package = $this->package($this->report->student);
        $package->update($options + ['total_sessions' => 3]);
        DB::table('Subject')->updateOrInsert(['id' => 1], ['Subject_Name' => '英文', 'School_id' => 1, 'Grade_no' => 1]);
        DB::table('Subject')->updateOrInsert(['id' => 2], ['Subject_Name' => '國文', 'School_id' => 1, 'Grade_no' => 1]);
        $this->report->studentClass->update(['PackageID' => $package->id]);
        $this->report->invoice->update(['billing_snapshot' => [
            'source' => 'package_obligation', 'package_id' => $package->id, 'package_price' => 8500,
        ]]);
        return $package;
    }

    public function test_group_receipt_reserves_each_minute_once_across_subjects_and_keeps_the_last_lesson(): void
    {
        $package = $this->packageForReceipt(['class_type' => 'one_on_two']);
        $peer = $this->bill($this->report->student, 8500, 'unpaid', 0, ['PackageID' => $package->id, 'SubjectID' => 2])['course'];
        foreach ([['09:10:25', '10:30', 'attended'], ['18:30', '20:00', 'scheduled'], ['20:30', '22:00', 'leave_requested']] as [$start, $end, $status]) {
            ClassSession::create(['StudentClassID' => $peer->ID, 'Status' => $status, 'SessionDate' => '2026-11-10', 'StartTime' => $start, 'EndTime' => $end]);
        }
        $this->getJson($this->url)->assertOk()->assertJsonCount(1, 'attended_dates')->assertJsonCount(3, 'session_dates')
            ->assertJsonPath('session_dates.0.subject', '英文、國文')->assertJsonPath('session_dates.1.subject', '英文、國文')
            ->assertJsonPath('session_dates.2.start_time', '20:30')->assertJsonPath('parent_delivery.eligible', true);
        ClassSession::where('StudentClassID', $peer->ID)->where('Status', 'attended')->update(['EndTime' => '11:00']);
        $this->getJson($this->url)->assertJsonPath('parent_delivery.code', 'receipt_needs_review');
    }

    public function test_one_count_package_receipt_covers_both_subjects_without_doubling_the_quantity(): void
    {
        $package = $this->packageForReceipt();
        $member = ['PackageID' => $package->id, 'SubjectID' => 2];
        $other = $this->bill($this->report->student, 8500, 'unpaid', 0, $member)['course'];
        $foreign = $this->bill($this->student(2), 8500, 'unpaid', 0, $member)['course'];
        foreach ([[$other, '12:30', 'attended'], [$other, '19:45', 'scheduled'], [$foreign, '11:20', 'attended']] as [$course, $time, $status]) {
            ClassSession::create(['StudentClassID' => $course->ID, 'Status' => $status,
                'SessionDate' => '2026-11-10', 'StartTime' => $time, 'EndTime' => '20:00']);
        }
        $preview = $this->getJson($this->url)->assertOk()->assertJsonPath('session_count', 3)
            ->assertJsonPath('subject', '英文、國文')->assertJsonCount(3, 'session_dates')
            ->assertJsonPath('session_dates.1.subject', '國文')->assertJsonPath('session_dates.2.expected', true);
        $this->assertSame(['09:10', '12:30', '18:30'], array_column($preview->json('session_dates'), 'start_time'));
        $snapshot = $this->version();
        ClassSession::where('StudentClassID', $other->ID)->where('Status', 'attended')->update(['StartTime' => '13:00']);
        $this->postJson($this->send, $snapshot)->assertStatus(409);
        $this->postJson($this->send, $this->version())->assertOk();
        Http::assertSent(fn ($request) => str_contains(json_encode($request['messages'], JSON_UNESCAPED_UNICODE), '13:00–20:00 · 國文'));
    }

    public function test_a_stamped_bill_cannot_follow_its_anchor_to_another_package_or_student(): void
    {
        $package = $this->package($this->report->student);
        $this->report->studentClass->update(['PackageID' => $package->id]);
        $this->report->invoice->update(['billing_snapshot' => ['source' => 'package_obligation', 'package_id' => $package->id]]);
        $snapshot = $this->version();
        $package->update(['student_id' => $this->student(2)->id]);
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        $this->report->studentClass->update(['PackageID' => $this->package($this->report->student)->id]);
        $this->postJson($this->send, $snapshot)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_legacy_monthly_receipt_uses_issue_month_and_actual_rows_for_an_invalid_billing_period(): void
    {
        $this->report->studentClass->update(['ScheduleMode' => 'date', 'SessionCount' => 0, 'StartDate' => '2026-11-01']);
        $this->report->invoice->update(['IssueDate' => '2026-11-01', 'billing_period' => '2026-13']);
        $this->getJson($this->url)->assertOk()->assertJsonPath('period_start', '2026/11/01')
            ->assertJsonPath('period_sessions', 1)->assertJsonPath('session_dates.0.start_time', '09:10');
    }

    public function test_monthly_package_label_and_lesson_numbers_cover_the_whole_receipt(): void
    {
        $package = $this->packageForReceipt(['billing_mode' => 'date']);
        $invoice = $this->report->invoice;
        $member = ['ScheduleMode' => 'date', 'PackageID' => $package->id];
        $this->report->studentClass->update($member);
        $peer = $this->bill($this->report->student, 5300, 'unpaid', 0, $member + ['SubjectID' => 2])['course'];
        $invoice->items()->create(['StudentClassID' => $peer->ID, 'Amount' => 5300, 'Description' => '國文']);
        $stamp = ['source' => 'monthly_package_obligation', 'package_id' => $package->id];
        $sessions = [];
        foreach ([['英文', 1, '08', '10:00'], ['英文', 2, '15', '10:00'], ['國文', 1, '08', '14:00']] as [$subject, $lesson, $day, $time]) {
            $date = "2026-11-$day";
            $id = ClassSession::create(['StudentClassID' => $subject === '英文' ? $this->report->StudentClassID : $peer->ID,
                'SessionDate' => $date, 'StartTime' => $time, 'EndTime' => $time === '10:00' ? '12:00' : '16:00', 'Status' => 'completed'])->getKey();
            $sessions[] = compact('date', 'subject', 'lesson') + ['class_session_id' => $id, 'start_time' => $time, 'status' => 'completed'];
        }
        $invoice->update(['billing_snapshot' => $stamp + ['period_sessions' => 3, 'sessions' => $sessions]]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('subject', '英文、國文')
            ->assertJsonPath('session_dates.1.subject', '國文')->assertJsonPath('session_dates.2.lesson', 3);
        $snapshot = $this->version();
        foreach ([['class_session_id' => $sessions[0]['class_session_id']], ['status' => 'cancelled'], ['status' => 'scheduled']] as $change) {
            $invalid = $sessions;
            $invalid[2] = $change + $invalid[2];
            $invoice->update(['billing_snapshot' => $stamp + ['period_sessions' => 3, 'sessions' => $invalid]]);
            $this->postJson($this->send, $snapshot)->assertStatus(422);
        }
        foreach ([4 => $sessions, 2 => array_slice($sessions, 0, 2)] as $total => $rows) {
            $invoice->update(['billing_snapshot' => $stamp + ['period_sessions' => $total, 'sessions' => $rows]]);
            $this->postJson($this->send, $snapshot)->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    #[TestWith(['unbind']), TestWith(['void'])]
    public function test_changes_during_the_first_line_response_stop_further_sends(string $change): void
    {
        $this->bindParent('Usecond');
        $snapshot = $this->version();
        $this->afterFirstPush = $change === 'unbind'
            ? fn () => StudentLineBinding::where('student_id', $this->report->StudentID)->delete()
            : fn () => $this->report->update(['voided_at' => now()]);
        $this->postJson($this->send, $snapshot)->assertOk()->assertJson(['sent' => 1, 'total' => 2]);
        Http::assertSentCount(1);
        $this->getJson($this->url)->assertJsonPath('parent_delivery.eligible', false);
    }

    public function test_mismatched_student_never_exposes_another_students_schedule_or_funds(): void
    {
        $body = $this->version();
        $other = $this->bill($this->student(2), 3200, 'paid', 3200);
        foreach (['StudentClassID' => $other['course']->ID, 'InvoiceID' => $other['invoice']->id, 'payment_id' => $other['payment']->id] as $key => $id) {
            $original = $this->report->getAttribute($key);
            $this->report->update([$key => $id]);
            $this->getJson($this->url)->assertForbidden();
            $this->postJson($this->send, $body)->assertForbidden();
            $this->report->update([$key => $original]);
        }
        Http::assertNothingSent();
    }

    public function test_partial_delivery_cannot_repeat_the_successful_push(): void
    {
        $this->bindParent('Uother');
        $body = $this->version();
        $this->postJson($this->send, $body)->assertOk()->assertJson(['sent' => 1, 'total' => 2, 'uncertain' => 0]);
        $this->postJson($this->send, $body)->assertConflict();
        Http::assertSentCount(2);
    }

    public function test_older_payment_only_link_uses_the_original_invoice_without_changing_the_record(): void
    {
        $this->report->update(['InvoiceID' => null]);
        $this->postJson($this->send, $this->version())->assertOk()->assertJsonPath('sent', 1);
        $this->assertNull($this->report->fresh()->InvoiceID);
        Http::assertSentCount(1);
    }

    public function test_missing_or_invalid_snapshot_date_does_not_turn_into_a_current_lesson(): void
    {
        $this->report->studentClass->update(['ScheduleMode' => 'date']);
        $this->report->invoice->update(['billing_snapshot' => ['sessions' => [
            ['start_time' => '12:00'], ['date' => '2026-02-30'], ['date' => '2026-11-01', 'start_time' => '14:30'],
        ]]]);
        $this->getJson($this->url)->assertOk()->assertJsonPath('session_dates.0.date', '日期未記錄')
            ->assertJsonPath('session_dates.1.date', '日期未記錄')->assertJsonPath('session_dates.2.date', '2026/11/01')
            ->assertJsonPath('parent_delivery.eligible', false);
        $this->postJson($this->send, ['snapshot' => str_repeat('a', 64)])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_rejection_is_retryable_but_transport_uncertainty_keeps_the_guard(): void
    {
        $body = $this->version();
        $this->response = 400;
        $this->postJson($this->send, $body)->assertStatus(502)->assertJsonPath('code', 'delivery_unavailable');
        $this->response = 0;
        $this->postJson($this->send, $body)->assertStatus(502)->assertJsonPath('code', 'delivery_unknown');
        $this->postJson($this->send, $body)->assertConflict();
        $this->getJson($this->url)->assertOk()->assertJsonPath('parent_delivery.eligible', false);
    }
}
