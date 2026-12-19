<?php

namespace Tests\Feature\Billing;

use App\Models\ApiClient;
use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use App\Operations\PopOperationCatalog;
use App\Operations\PopOperationService;
use App\Operations\Strategies\SettledReceiptCorrectionStrategy as Correction;
use App\Operations\Strategies\SettledReceiptEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/** The registered operation, through the real catalog and approval engine. Synthetic data and a temporary tuple file only. */
final class SettledReceiptPopTest extends TestCase
{
    use BuildsSettledReceipt;
    use RefreshDatabase;

    private function human(string $type): array
    {
        $user = User::create(['LoginName' => 'synthetic-'.Str::random(8).'@example.invalid', 'Name' => 'Synthetic', 'PSW' => bin2hex(random_bytes(8)),
            'type' => $type, 'phone' => random_int(900000000, 999999999)]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return [$user, 'user:'.$user->id, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    private function refused(callable $work, string $reason): void
    {
        try {
            $work();
            self::fail('accepted: '.$reason);
        } catch (RuntimeException $e) {
            self::assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function test_catalog_entry_is_the_exact_reviewed_shape_and_cannot_be_reached_by_another_strategy(): void
    {
        $entry = app(PopOperationCatalog::class)->operation(Correction::OPERATION);
        self::assertSame(Correction::class, $entry['strategy_class']);
        self::assertSame(Correction::KEYS, $entry['parameter_keys']);
        self::assertSame(['super_admin'], $entry['approver_roles']);
        self::assertSame('founder-exact-reviewed-financial', $entry['approval_policy']);
        self::assertSame('one_exact_settled_receipt_and_surplus_lessons', $entry['blast_radius']);
        $policy = (string) file_get_contents(base_path('../operations/policies/default.yaml'));
        self::assertStringContainsString(Correction::OPERATION, $policy);
        self::assertStringContainsString($entry['blast_radius'], $policy);
        self::assertFileExists(base_path('../'.$entry['runbook']));
    }

    public function test_native_approval_needs_the_exact_tuple_a_named_approver_and_co_commits_the_receipt(): void
    {
        ['evidence' => $evidence, 'p' => $p] = $this->settledExample();
        $this->app->instance(SettledReceiptEvidence::class, $evidence);
        [$requester, $requesterActor] = $this->human('A');
        [$founder, $founderActor] = $this->human('S');
        $key = (string) Str::uuid();
        $dir = sys_get_temp_dir().'/settled-pop-'.Str::uuid();
        mkdir($dir, 0700);
        $authorization = $dir.'/case.json';
        $sha = str_repeat('a', 40);
        file_put_contents($dir.'/deployment.json', json_encode(['backend_sha' => $sha]));
        $pop = new PopOperationService(app(PopOperationCatalog::class), null, $dir.'/deployment.json', $authorization);
        $before = $evidence->capture($p, false);
        $drafts = fn () => DB::table('pop_operation_requests')->where('operation_id', Correction::OPERATION)->count();
        $start = $drafts();
        try {
            // No mounted authorization, and no machine: nothing can even be drafted.
            $this->refused(fn () => $pop->createDraft(Correction::OPERATION, $p, $key, 'api_client:synthetic', 'pop_machine', [1], 1), 'human');
            $this->refused(fn () => $pop->createDraft(Correction::OPERATION, $p, $key, $requesterActor, 'director', [1], $requester->id), 'exact active Founder authorization');

            $hash = hash('sha256', json_encode(PopOperationService::canonicalParameters($p), JSON_THROW_ON_ERROR));
            $reference = 'founder-go-'.Correction::OPERATION.'-'.substr($hash, 0, 16);
            $tuple = fn (array $change = []) => file_put_contents($authorization, json_encode(['version' => 1, 'eligible_cases' => [array_replace([
                'operation_id' => Correction::OPERATION, 'parameters_sha256' => $hash, 'idempotency_sha256' => hash('sha256', $key),
                'requester_sha256' => hash('sha256', $requesterActor), 'approver_sha256' => hash('sha256', $founderActor),
                'approval_reference' => $reference, 'valid_until' => now()->addHour()->utc()->format('Y-m-d\\TH:i:s\\Z')], $change)]]));

            // A tuple for another operation, another person, other parameters or a past time opens nothing.
            foreach ([['operation_id' => 'reviewed-paid-invoice-charge-alignment'], ['requester_sha256' => hash('sha256', $founderActor)],
                ['parameters_sha256' => str_repeat('0', 64)], ['idempotency_sha256' => str_repeat('0', 64)],
                ['valid_until' => now()->subMinute()->utc()->format('Y-m-d\\TH:i:s\\Z')]] as $wrong) {
                $tuple($wrong);
                $this->refused(fn () => $pop->createDraft(Correction::OPERATION, $p, $key, $requesterActor, 'director', [1], $requester->id), 'Reviewed financial');
            }
            self::assertSame($start, $drafts());

            $tuple();
            // A director of another campus cannot request this case.
            $this->refused(fn () => $pop->createDraft(Correction::OPERATION, $p, $key, $requesterActor, 'director', [2], $requester->id), 'outside the actor scope');
            $r = $pop->createDraft(Correction::OPERATION, $p, $key, $requesterActor, 'director', [1], $requester->id);
            self::assertTrue($pop->runDryRun($r['id'], $requesterActor, $requester->id, 'director', [1])['ok']);

            // The requester may not approve the request unless the mounted tuple names them as approver.
            $this->refused(fn () => $pop->approve($r['id'], $reference, $requesterActor, 'super_admin', $sha, $requester->id), 'Reviewed financial');
            // A director named as both still cannot approve: the role stays headquarters only.
            $tuple(['approver_sha256' => hash('sha256', $requesterActor)]);
            $this->refused(fn () => $pop->approve($r['id'], $reference, $requesterActor, 'director', $sha, $requester->id), 'approver role is not authorized');
            $tuple();
            // A director cannot approve, even one the tuple names.
            [$other, $otherActor] = $this->human('A');
            $tuple(['approver_sha256' => hash('sha256', $otherActor)]);
            $this->refused(fn () => $pop->approve($r['id'], $reference, $otherActor, 'director', $sha, $other->id), 'POP');
            $tuple();
            // Headquarters approves only with the exact reference of this case.
            $this->refused(fn () => $pop->approve($r['id'], 'founder-go-something-else', $founderActor, 'super_admin', $sha, $founder->id), 'Reviewed financial');
            $approval = $pop->approve($r['id'], $reference, $founderActor, 'super_admin', $sha, $founder->id);
            self::assertTrue($approval['ready']);
            self::assertSame($before, $evidence->capture($p, false), 'request, dry-run and approval write no business row');

            // The outer execute receipt fails once: the whole repair leaves with it, and nothing retries by itself.
            $fault = (object) ['armed' => true];
            DB::listen(function ($query) use ($fault): void {
                if ($fault->armed && str_starts_with($query->sql, 'insert ignore into `pop_execution_records`') && in_array('execute', $query->bindings, true)) {
                    $fault->armed = false;
                    throw new RuntimeException('synthetic_outer_receipt_fault');
                }
            });
            self::assertFalse($pop->run($r['id'], 'execute', $approval['token'], $sha, 'pop-runner')['ok']);
            self::assertFalse($fault->armed);
            self::assertSame($before, $evidence->capture($p, false));
            self::assertSame(0, DB::table('pop_execution_records')->where('operation_id', $r['id'])->where('phase', 'repair-proof')->count());
            self::assertSame('idle', $pop->runApprovedLocally()['status'], 'a failed repair must not retry automatically');
            // Unmounting the tuple withdraws the approval: the explicit retry changes nothing either.
            unlink($authorization);
            $this->refused(fn () => $pop->run($r['id'], 'execute', $approval['token'], $sha, 'pop-runner'), 'exact active Founder authorization');
            self::assertSame($before, $evidence->capture($p, false));
            $tuple();

            self::assertTrue($pop->run($r['id'], 'execute', $approval['token'], $sha, 'pop-runner')['ok']);
            self::assertSame(4, DB::table('ClassSession')->where('StudentClassID', $p['course_id'])->whereIn('SessionDate', SettledReceiptEvidence::SURPLUS)->where('Status', 'cancelled')->count());
            self::assertSame(SettledReceiptEvidence::CORRECTED, (int) DB::table('Invoice')->where('id', $p['invoice_id'])->value('TotalAmount'));
            self::assertTrue($pop->run($r['id'], 'verify', $approval['token'], $sha, 'pop-runner')['ok']);
            self::assertTrue($pop->run($r['id'], 'rollback', $approval['token'], $sha, 'pop-runner')['ok']);
            self::assertSame($before, $evidence->capture($p, false));
        } finally {
            @unlink($authorization);
            unlink($dir.'/deployment.json');
            rmdir($dir);
        }
    }

    public function test_headquarters_named_as_requester_and_approver_in_the_tuple_can_do_both(): void
    {
        ['evidence' => $evidence, 'p' => $p] = $this->settledExample();
        $this->app->instance(SettledReceiptEvidence::class, $evidence);
        [$founder, $actor] = $this->human('S');
        $key = (string) Str::uuid();
        $dir = sys_get_temp_dir().'/settled-pop-'.Str::uuid();
        mkdir($dir, 0700);
        $sha = str_repeat('a', 40);
        file_put_contents($dir.'/deployment.json', json_encode(['backend_sha' => $sha]));
        $pop = new PopOperationService(app(PopOperationCatalog::class), null, $dir.'/deployment.json', $dir.'/case.json');
        $hash = hash('sha256', json_encode(PopOperationService::canonicalParameters($p), JSON_THROW_ON_ERROR));
        $reference = 'founder-go-'.Correction::OPERATION.'-'.substr($hash, 0, 16);
        $before = $evidence->capture($p, false);
        try {
            file_put_contents($dir.'/case.json', json_encode(['version' => 1, 'eligible_cases' => [[
                'operation_id' => Correction::OPERATION, 'parameters_sha256' => $hash, 'idempotency_sha256' => hash('sha256', $key),
                'requester_sha256' => hash('sha256', $actor), 'approver_sha256' => hash('sha256', $actor),
                'approval_reference' => $reference, 'valid_until' => now()->addHour()->utc()->format('Y-m-d\\TH:i:s\\Z')]]]));
            $r = $pop->createDraft(Correction::OPERATION, $p, $key, $actor, 'super_admin', [], $founder->id);
            self::assertTrue($pop->runDryRun($r['id'], $actor, $founder->id, 'super_admin', [])['ok']);
            self::assertTrue($pop->approve($r['id'], $reference, $actor, 'super_admin', $sha, $founder->id)['ready']);
            self::assertSame($before, $evidence->capture($p, false));
        } finally {
            @unlink($dir.'/case.json');
            unlink($dir.'/deployment.json');
            rmdir($dir);
        }
    }

    public function test_preview_is_read_only_scoped_to_the_campus_and_closed_to_machines(): void
    {
        ['evidence' => $evidence, 'p' => $p, 'preview' => $expected] = $this->settledExample();
        $this->app->instance(SettledReceiptEvidence::class, $evidence);
        [$director, , $headers] = $this->human('A');
        $url = '/api/v1/pop/operations/'.Correction::OPERATION.'/preview';
        $before = $evidence->capture($p, false);
        $counts = fn () => [DB::table('pop_operation_requests')->count(), DB::table('pop_execution_records')->count(), DB::table('pop_approval_events')->count()];
        $start = $counts();

        foreach (['', null, $p['expected_state_hash']] as $hash) {
            $response = $this->withHeaders($headers)->postJson($url, ['parameters' => array_replace($p, ['expected_state_hash' => $hash])])->assertOk();
            self::assertEqualsCanonicalizing(['state_hash', 'previous', 'corrected', 'cancel_count', 'lesson_count'], array_keys($response->json('data')));
            self::assertSame($expected['state_hash'], $response->json('data.state_hash'));
            self::assertSame([SettledReceiptEvidence::PREVIOUS, SettledReceiptEvidence::CORRECTED, 4, 2],
                [$response->json('data.previous'), $response->json('data.corrected'), $response->json('data.cancel_count'), $response->json('data.lesson_count')]);
        }
        // Any other identity, an extra key or a missing key is refused without naming what failed.
        foreach ([array_replace($p, ['course_id' => $p['course_id'] + 1]), $p + ['amount' => 1], array_diff_key($p, ['payment_id' => 0]),
            array_replace($p, ['decision_reference' => []])] as $bad) {
            $this->withHeaders($headers)->postJson($url, ['parameters' => $bad])->assertStatus(422)
                ->assertJsonPath('reason_code', 'preview_precondition_failed')->assertJsonMissingPath('check');
        }
        // Headquarters is told which evidence check refused (a source line), so a real-case mismatch can be found without production logs.
        [, , $hq] = $this->human('S');
        $refused = $this->withHeaders($hq)->postJson($url, ['parameters' => array_replace($p, ['course_id' => $p['course_id'] + 1])])->assertStatus(422);
        self::assertIsInt($refused->json('check'));
        self::assertGreaterThan(0, $refused->json('check'));
        // Two unrelated facts wrong at once: headquarters gets both lines in one answer; a director gets neither.
        DB::beginTransaction();
        try {
            DB::table('Invoice')->where('id', $p['invoice_id'])->update(['billing_snapshot' => '1']);
            DB::table('payment_reports')->where('id', $p['report_id'])->update(['rejection_note' => 'x']);
            $both = $this->withHeaders($hq)->postJson($url, ['parameters' => $p])->assertStatus(422);
            self::assertCount(2, $both->json('checks'));
            self::assertSame($both->json('check'), $both->json('checks.0'));
            $this->withHeaders($headers)->postJson($url, ['parameters' => $p])->assertStatus(422)
                ->assertJsonMissingPath('check')->assertJsonMissingPath('checks');
        } finally {
            DB::rollBack();
        }
        $this->withHeaders($hq)->postJson($url, ['parameters' => $p])->assertOk()->assertJsonMissingPath('data.check');
        // The read-only triage key can run the same check (GET, no draft, no approval): match or the refusing lines.
        $requests = DB::table('pop_operation_requests')->count();
        $admin = User::create(['LoginName' => 'triage-admin@test.com', 'Name' => 'Triage Admin', 'PSW' => 'secret', 'type' => 'S', 'phone' => '0910000903']);
        $key = (string) $this->flushHeaders()->postJson('/api/v1/admin/triage-tokens', ['name' => 'ci'], ['X-User-Id' => (string) $admin->id, 'Accept' => 'application/json'])->assertSuccessful()->json('token');
        $triage = ['Authorization' => "Bearer {$key}", 'Accept' => 'application/json'];
        $check = '/api/v1/triage/settled-receipt-check?'.http_build_query(array_diff_key($p, ['decision_reference' => 0, 'expected_state_hash' => 0]));
        $this->flushHeaders()->getJson($check, $triage)->assertOk()->assertJsonPath('eligible', true)->assertJsonPath('cancel_count', 4);
        $this->flushHeaders()->getJson($check, ['Accept' => 'application/json'])->assertUnauthorized();
        $this->flushHeaders()->postJson($check, [], $triage)->assertStatus(405);
        DB::beginTransaction();
        try {
            DB::table('Invoice')->where('id', $p['invoice_id'])->update(['billing_snapshot' => '1']);
            $no = $this->flushHeaders()->getJson($check, $triage)->assertOk()->assertJsonPath('eligible', false);
            self::assertCount(1, $no->json('checks'));
            self::assertArrayNotHasKey('state_hash', $no->json());
            // A bill with no stored evidence is still the reviewed case; evidence of another kind or amount is not.
            DB::table('Invoice')->where('id', $p['invoice_id'])->update(['billing_snapshot' => null]);
            $this->flushHeaders()->getJson($check, $triage)->assertOk()->assertJsonPath('eligible', true);
            foreach (['{"source":"package_obligation","billing_period":"2026-09","charge":10500}',
                '{"source":"monthly_billable_sessions","billing_period":"2026-09","charge":5000}'] as $wrong) {
                DB::table('Invoice')->where('id', $p['invoice_id'])->update(['billing_snapshot' => $wrong]);
                self::assertCount(1, $this->flushHeaders()->getJson($check, $triage)->assertOk()->assertJsonPath('eligible', false)->json('checks'));
            }
        } finally {
            DB::rollBack();
        }
        // Other ids are not the reviewed case: no line numbers, same answer as a missing route, and the ask is on record.
        $other = str_replace('course_id='.$p['course_id'], 'course_id='.($p['course_id'] + 1), $check);
        $this->flushHeaders()->getJson($other, $triage)->assertNotFound()->assertJsonMissingPath('checks');
        self::assertTrue(DB::table('security_audit_events')->where('event_type', 'triage_token.read')
            ->where('subject_ref', \App\Models\SecurityAuditEvent::ref('student_class', $p['course_id'] + 1))->exists());
        self::assertSame($requests, DB::table('pop_operation_requests')->count());
        $this->withHeaders(['Authorization' => '', 'Accept' => 'application/json'])->postJson($url, ['parameters' => $p])->assertUnauthorized();
        // A draft still needs the mounted tuple: the preview authorizes nothing.
        $this->withHeaders($headers)->postJson('/api/v1/pop/operations/'.Correction::OPERATION.'/draft', ['parameters' => $p, 'idempotency_key' => (string) Str::uuid()])->assertStatus(422);

        $key = 'synthetic-settled-preview-key';
        ApiClient::create(['Name' => 'synthetic-settled-preview', 'ApiKeyHash' => hash('sha256', $key), 'CampusID' => 1, 'Active' => 1,
            'Purpose' => 'pop_control_plane', 'Scopes' => ['pop:draft', 'pop:dry-run']]);
        $machine = $this->withHeaders(['Authorization' => '', 'X-POP-MACHINE-KEY' => $key])->postJson($url, ['parameters' => $p]);
        self::assertContains($machine->status(), [401, 403]);
        self::assertNull($machine->json('data'));
        $this->withHeaders(['Authorization' => '', 'X-POP-MACHINE-KEY' => $key])
            ->postJson('/api/v1/pop/machine/operations/'.Correction::OPERATION.'/draft', ['parameters' => $p, 'idempotency_key' => (string) Str::uuid()])
            ->assertStatus(409);

        $director->update(['type' => 'T']);
        $this->withHeaders($headers)->postJson($url, ['parameters' => $p])->assertForbidden();
        $director->update(['type' => 'A']);
        DB::table('UserCampus')->where('UserID', $director->id)->delete();
        $this->withHeaders($headers)->postJson($url, ['parameters' => $p])->assertForbidden();

        self::assertSame($before, $evidence->capture($p, false));
        self::assertSame($start, $counts());
    }
}
