<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\BugReportStatusLog;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BugReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BugReporterTimeoutTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** #5498: shared native service, not just a POP receipt, must preserve automation authorship. */
    public function test_5498_self_filed_native_timeout_is_support_but_identical_human_text_is_reporter(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00'));
        [$admin, $staff] = $this->seedUsers();
        $staff->forceFill(['type' => 'S'])->save();
        $bug = $this->makeTriagedBug($staff->id, $admin->id, now()->subDays(15));
        $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
        $native = BugReportComment::where('bug_report_id', $bug->id)->latest('id')->firstOrFail();
        $human = BugReportService::addComment($bug->id, $admin->id, $native->body);
        $detail = BugReportService::getDetail($bug->id, true);
        $comments = collect($detail['comments'])->keyBy('id');
        $this->assertSame('support', $comments[$native->id]['origin']);
        $this->assertSame('reporter', $comments[$human->id]['origin'], 'same actor, body and timestamp without bound proof is still human');
        $this->assertSame([], $detail['evidence'], 'native origin proof never leaks into public production evidence');
        $this->assertSame(0, $detail['product_loop']['evidence_count']);
        $this->assertFalse($detail['product_loop']['shipped']);
        $bug->forceFill(['status' => 'in_progress'])->save();
        $later = collect(BugReportService::getDetail($bug->id, true)['comments'])->keyBy('id');
        $this->assertSame('support', $later[$native->id]['origin'], 'later report state cannot rewrite historical authorship');
    }

    public function test_5498_native_timeout_origin_survives_reader_timezone_change(): void
    {
        $timezone = date_default_timezone_get();
        $configuredTimezone = config('app.timezone');
        try {
            date_default_timezone_set('UTC');
            config(['app.timezone' => 'UTC']);
            Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00', 'UTC'));
            [$admin, $staff] = $this->seedUsers();
            $bug = $this->makeTriagedBug($staff->id, $admin->id, now()->subDays(15));
            $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
            $commentId = BugReportComment::where('bug_report_id', $bug->id)->latest('id')->value('id');
            date_default_timezone_set('Asia/Taipei');
            config(['app.timezone' => 'Asia/Taipei']);
            Carbon::setTestNow(Carbon::parse('2026-11-18 20:00:00', 'Asia/Taipei'));
            $comments = collect(BugReportService::getDetail($bug->id, true)['comments'])->keyBy('id');
            $this->assertSame('support', $comments[$commentId]['origin'], 'formatting timezone cannot rewrite stored authorship');
        } finally {
            date_default_timezone_set($timezone);
            config(['app.timezone' => $configuredTimezone]);
            Carbon::setTestNow();
        }
    }

    public function test_5498_unexpected_origin_read_failure_keeps_diagnostic_without_private_payload(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00'));
        [$admin, $staff] = $this->seedUsers();
        $bug = $this->makeTriagedBug($staff->id, $admin->id, now()->subDays(15));
        $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
        $native = BugReportComment::where('bug_report_id', $bug->id)->latest('id')->firstOrFail();
        \Illuminate\Support\Facades\Log::spy();
        $event = 'eloquent.retrieved: ' . \App\Models\BugReportEvidence::class;
        \Illuminate\Support\Facades\Event::listen($event, static function ($row) {
            if ($row->evidence_type === 'native_support_comment_origin') throw new \RuntimeException('private synthetic diagnostic');
        });
        try { $origins = \App\Operations\Inapp\NativeInappCommentOrigin::ids($bug, [$native]); }
        finally { \Illuminate\Support\Facades\Event::forget($event); }
        $this->assertSame([], $origins, 'unreadable proof cannot assert automation authorship');
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->once()->with(
            'Native in-app origin proof could not be read',
            ['bug_report_id' => (int) $bug->id, 'exception_class' => \RuntimeException::class],
        );
    }

    public function test_5498_timeout_proof_failure_rolls_back_comment_status_and_log(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00'));
        [$admin, $staff] = $this->seedUsers();
        $bug = $this->makeTriagedBug($staff->id, $admin->id, now()->subDays(15));
        $counts = [BugReportComment::count(), BugReportStatusLog::count()];
        $event = 'eloquent.creating: ' . \App\Models\BugReportEvidence::class;
        \Illuminate\Support\Facades\Event::listen($event, static function ($row) {
            if ($row->evidence_type === 'native_support_comment_origin') throw new \RuntimeException('synthetic timeout proof failure');
        });
        $caught = null;
        try { BugReportService::closeByReporterTimeout($bug->id, $admin->id); }
        catch (\RuntimeException $e) { $caught = $e; }
        finally { \Illuminate\Support\Facades\Event::forget($event); }
        $this->assertInstanceOf(\RuntimeException::class, $caught);
        $this->assertSame('synthetic timeout proof failure', $caught->getMessage());
        $this->assertSame('triaged', $bug->fresh()->status);
        $this->assertSame($counts, [BugReportComment::count(), BugReportStatusLog::count()]);
        $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action'], 'retry after rollback is not poisoned');
        $n = \App\Models\BugReportEvidence::where('bug_report_id', $bug->id)->count();
        $this->assertSame('already_closed_by_timeout', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
        $this->assertSame($n, \App\Models\BugReportEvidence::where('bug_report_id', $bug->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nativeTimeoutContextCases')]
    public function test_5498_timeout_context_and_bound_close_log_cannot_be_rewritten(string $field, bool $rebind = false): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00'));
        [$admin, $staff] = $this->seedUsers();
        $bug = $this->makeTriagedBug($staff->id, $admin->id, now()->subDays(15));
        $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
        $proof = \App\Models\BugReportEvidence::where('bug_report_id', $bug->id)->firstOrFail();
        $m = $proof->metadata;
        if ($field === 'log') \Illuminate\Support\Facades\DB::table('bug_report_status_logs')->where('id', $m['context']['status_log_id'])->update(['note' => 'edited close note']);
        else {
            if ($field === 'producer') $m['producer'] = 'untrusted_producer';
            elseif ($field === 'window_days_type') $m['context']['window_days'] = '14';
            else $m['context'][$field] = match ($field) {
                'queue' => 'resolved', 'window_days' => $rebind ? 6 : 7,
                'status_log_id' => 999999, 'status_log_sha256' => str_repeat('0', 64),
            };
            $changes = ['metadata' => json_encode($m, JSON_THROW_ON_ERROR)];
            if ($rebind) $changes['source_ref'] = 'native_support_comment:' . $m['comment_id'] . ':'
                . hash('sha256', json_encode(\App\Operations\PopOperationService::canonicalParameters($m), JSON_THROW_ON_ERROR));
            \Illuminate\Support\Facades\DB::table('bug_report_evidence')->where('id', $proof->id)->update($changes);
        }
        $last = collect(BugReportService::getDetail($bug->id, true)['comments'])->last();
        $this->assertSame('reporter', $last['origin']);
    }

    /** @return array<string,array{string,bool}> */
    public static function nativeTimeoutContextCases(): array
    {
        $cases = ['queue' => ['queue', false], 'days' => ['window_days', false], 'log ID' => ['status_log_id', false],
            'log hash' => ['status_log_sha256', false], 'changed log' => ['log', false]];
        foreach (['queue', 'window_days', 'window_days_type', 'status_log_id', 'status_log_sha256', 'producer'] as $field)
            $cases['coherent reference / ' . $field] = [$field, true];
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nativeResolvedTimeoutKinds')]
    public function test_5498_resolved_and_legacy_native_producers_keep_support_origin(bool $legacy): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00'));
        [$admin, $staff] = $this->seedUsers();
        $bug = $this->makeResolvedBug($staff->id, $admin->id, now()->subDays(90), !$legacy);
        $result = $legacy ? BugReportService::closeLegacyResolved($bug->id, $admin->id)
            : BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, \App\Console\Commands\CloseStaleResolvedBugsCommand::AUTO_DAYS);
        $this->assertSame('closed', $result['action']);
        $last = collect(BugReportService::getDetail($bug->id, true)['comments'])->last();
        $this->assertSame('support', $last['origin']);
    }

    /** @return array<string,array{bool}> */
    public static function nativeResolvedTimeoutKinds(): array { return ['resolved' => [false], 'legacy' => [true]]; }

    public function test_eligible_requires_age_and_resolution_evidence(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));

        [$admin, $reporter] = $this->seedUsers();

        $fresh = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-17 12:00:00'), true);
        $oldNoEvidence = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), false);
        $oldOk = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), true);

        $eligible = BugReportService::listEligibleForReporterTimeout(7);
        $ids = array_column($eligible, 'bug_id');

        $this->assertNotContains($fresh->id, $ids);
        $this->assertNotContains($oldNoEvidence->id, $ids);
        $this->assertContains($oldOk->id, $ids);

        Carbon::setTestNow();
    }

    public function test_dry_run_does_not_close(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), true);

        $result = BugReportService::closeByReporterTimeout($bug->id, $admin->id, true, 7);
        $this->assertTrue($result['ok']);
        $this->assertSame('would_close', $result['action']);
        $this->assertSame('resolved', $bug->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_close_is_idempotent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), true);

        $r1 = BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 7);
        $this->assertSame('closed', $r1['action']);
        $this->assertSame('closed', $bug->fresh()->status);
        $this->assertDatabaseHas('bug_report_status_logs', [
            'bug_report_id' => $bug->id,
            'to_status' => 'closed',
        ]);

        $r2 = BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 7);
        $this->assertSame('already_closed_by_timeout', $r2['action']);

        Carbon::setTestNow();
    }

    public function test_artisan_dry_run(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), true);

        $this->artisan('bugs:close-stale-resolved', [
            '--dry-run' => true,
            '--actor' => $admin->id,
        ])->assertSuccessful();

        $this->assertSame('resolved', $bug->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_artisan_apply_requires_explicit_reviewed_eligible_ids(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-01 12:00:00'), true);

        $this->artisan('bugs:close-stale-resolved', ['--actor' => $admin->id])
            ->assertExitCode(1);
        $this->assertSame('resolved', $bug->fresh()->status);
        $this->artisan('bugs:close-stale-resolved', [
            '--actor' => $admin->id,
            '--reviewed-ids' => $bug->id . ',999999',
        ])->assertExitCode(1);
        $this->assertSame('resolved', $bug->fresh()->status);
        $this->artisan('bugs:close-stale-resolved', [
            '--actor' => $admin->id,
            '--reviewed-ids' => (string) $bug->id,
        ])->assertSuccessful();
        $this->assertSame('closed', $bug->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_timeout_cannot_be_shortened_below_seven_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-07-16 12:00:00'), true);

        $this->assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(1), 'bug_id'));
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 1)['code']);
        $this->artisan('bugs:close-stale-resolved', [
            '--days' => 1,
            '--actor' => $admin->id,
            '--reviewed-ids' => (string) $bug->id,
        ])->assertExitCode(1);
        $this->artisan('bugs:close-stale-resolved', [
            '--days' => 'invalid',
            '--dry-run' => true,
            '--actor' => $admin->id,
        ])->assertExitCode(1);
        $this->assertSame('resolved', $bug->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_reporter_reply_and_missing_retest_request_are_excluded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-07-01 12:00:00');
        $replied = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);
        BugReportComment::create([
            'bug_report_id' => $replied->id,
            'author_user_id' => $reporter->id,
            'body' => '仍然有問題',
            'is_internal_note' => false,
            'created_at' => $resolvedAt->copy()->addDay(),
        ]);
        $noAsk = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);
        BugReportComment::query()->where('bug_report_id', $noAsk->id)->update(['body' => '已上線']);

        $ids = array_column(BugReportService::listEligibleForReporterTimeout(7), 'bug_id');
        $this->assertNotContains($replied->id, $ids);
        $this->assertNotContains($noAsk->id, $ids);
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($replied->id, $admin->id, false, 7)['code']);
        Carbon::setTestNow();
    }

    public function test_only_replies_with_a_retest_instruction_qualify_for_resolved_timeout(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = now()->subDays(15);
        $cases = json_decode(file_get_contents(__DIR__ . '/../Fixtures/inapp_retest_replies.json'), true, flags: JSON_THROW_ON_ERROR);
        $eligibleIds = [];
        foreach ($cases as $case) {
            [$name, $body, $asksForRetest] = $case;
            self::assertSame($asksForRetest, BugReportService::asksForRetest($body), $name);
            $bug = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true, $body);
            // A fifth flag distinguishes a valid historical draft from a proven delivery.
            if ($case[4] ?? $asksForRetest) $eligibleIds[] = $bug->id;
        }

        $this->assertEqualsCanonicalizing($eligibleIds, array_column(BugReportService::listEligibleForReporterTimeout(7), 'bug_id'));
    }

    public function test_6720_a_draft_starts_its_wait_when_published_and_a_noop_does_not_reset_it(): void
    {
        Carbon::setTestNow('2026-07-18 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, now()->subDays(8), true);
        $body = '已修好並上線。請老師再試一次。正常請按確認已修好，否則按問題仍存在。';
        $draft = Carbon::withTestNow(now()->subDays(7), fn () => BugReportService::addComment($bug->id, $admin->id, $body, true));
        self::assertContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3), 'bug_id'));
        BugReportService::addComment($bug->id, $admin->id, '請先等通知。', true); // higher ID, absent from the public thread
        $url = "/api/v1/bugs/{$bug->id}/comments/{$draft->id}/visibility";
        $publishedAt = now();
        $this->withToken($this->tokenFor($admin))->patchJson($url, ['is_internal_note' => false])->assertOk();
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
        self::assertTrue($draft->fresh()->created_at->eq($draft->created_at));
        self::assertSame([], BugReportService::getDetail($bug->id)['evidence']);
        Carbon::setTestNow($publishedAt->copy()->addHours(72)->subSecond());
        BugReportService::updateCommentVisibility($bug->id, $draft->id, false, $admin->id);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
        Carbon::setTestNow(now()->addSecond());
        $eligible = collect(BugReportService::listEligibleForReporterTimeout(3))->keyBy('bug_id');
        self::assertSame($publishedAt->toIso8601String(), $eligible->get($bug->id)['retest_requested_at'] ?? null);
        $proof = $bug->evidence()->where('metadata->comment_id', $draft->id)->sole();
        self::assertSame($admin->id, (int) $proof->verified_by);
        self::assertStringNotContainsString($body, json_encode($proof->metadata, JSON_UNESCAPED_UNICODE));
        self::assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['action']);
    }

    public function test_6720_a_newly_visible_withdrawal_supersedes_a_higher_id_invitation_in_the_same_second(): void
    {
        Carbon::setTestNow('2026-07-18 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, now()->subDays(8), true);
        $hold = Carbon::withTestNow(now()->subDays(15), fn () => BugReportService::addComment($bug->id, $admin->id, '先不要再試。', true));
        BugReportService::addComment($bug->id, $admin->id, '請再試一次。');
        BugReportService::updateCommentVisibility($bug->id, $hold->id, false, $admin->id);
        Carbon::setTestNow(now()->addDays(4));
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
        BugReportService::addComment($bug->id, $admin->id, '請老師再試一次。');
        Carbon::setTestNow(now()->addDays(3));
        self::assertSame('would_close', BugReportService::closeByReporterTimeout($bug->id, $admin->id, true, 3)['action']);
        BugReportService::addComment($bug->id, $reporter->id, '還有問題');
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
    }

    public function test_6720_republishing_an_older_invitation_cannot_override_the_last_visible_hold(): void
    {
        Carbon::setTestNow('2026-07-18 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, now()->subDays(8), true);
        $original = $bug->comments()->sole();
        $hold = BugReportService::addComment($bug->id, $admin->id, '請先等通知。');
        BugReportService::updateCommentVisibility($bug->id, $original->id, true, $admin->id);
        BugReportService::markBugRead($reporter->id, $bug->id);
        Carbon::setTestNow(now()->addDay());
        BugReportService::updateCommentVisibility($bug->id, $original->id, false, $admin->id);
        self::assertSame([$original->id, $hold->id], array_column(BugReportService::getDetail($bug->id)['comments'], 'id'));
        self::assertSame(0, BugReportService::unreadBadgeCount($reporter->id, 'teacher', [1]));
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, true, 3)['code'] ?? null);
        Carbon::setTestNow(now()->addHours(72));
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
        self::assertSame('resolved', $bug->fresh()->status);
        foreach ([$original, $hold] as $protected) {
            try { BugReportService::updateCommentVisibility($bug->id, $protected->id, true, $admin->id); self::fail('reply hidden'); }
            catch (\DomainException $e) { self::assertSame('cannot_hide_reply_while_resolved', $e->getMessage()); }
        }
        BugReportService::addComment($bug->id, $admin->id, '請老師再試一次。');
        $at = now()->addHours(72);
        self::assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3, $at->copy()->subSecond()), 'bug_id'));
        self::assertContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3, $at), 'bug_id'));
        BugReportService::addComment($bug->id, $admin->id, '請先等通知。');
        self::assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3, $at), 'bug_id'));
    }

    public function test_6720_an_unproven_historical_invitation_cannot_inherit_an_older_deadline(): void
    {
        Carbon::setTestNow('2026-07-18 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, now()->subDays(8), true);
        BugReportComment::create(['bug_report_id' => $bug->id, 'author_user_id' => $admin->id,
            'body' => '請再試一次。', 'is_internal_note' => false, 'created_at' => now()->subDays(7)]);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code'] ?? null);
    }

    public function test_5498_reviewed_self_reply_without_publication_history_still_requires_confirmation_or_a_new_invitation(): void
    {
        [$admin] = $this->seedUsers();
        $at = now()->subDays(17);
        $bug = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $admin->id, 'title' => 'T', 'description' => 'D', 'status' => 'resolved']);
        $bug->comments()->create(['author_user_id' => $admin->id, 'body' => '請再試一次', 'is_internal_note' => false, 'created_at' => $at]);
        $bug->statusLogs()->create(['changed_by' => $admin->id, 'from_status' => 'in_progress', 'to_status' => 'resolved',
            'note' => '[resolution_evidence]{"production_revision":"662960e5"}', 'created_at' => $at]);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 14, true)['code'] ?? null);
        self::assertSame('resolved', $bug->fresh()->status);
        self::assertSame(1, $bug->comments()->count());
        self::assertFalse($bug->evidence()->exists());
    }

    public function test_6720_publication_proof_failure_rolls_back_creation_and_visibility_change(): void
    {
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, now()->subDays(8), true);
        $draft = BugReportService::addComment($bug->id, $admin->id, '請再試一次。', true);
        $event = 'eloquent.creating: ' . \App\Models\BugReportEvidence::class;
        \Illuminate\Support\Facades\Event::listen($event, static fn () => throw new \RuntimeException('synthetic failure'));
        try {
            foreach ([fn () => BugReportService::addComment($bug->id, $admin->id, '請再試一次。'),
                fn () => BugReportService::updateCommentVisibility($bug->id, $draft->id, false, $admin->id)] as $publish) {
                try { $publish(); self::fail('missing publication proof'); }
                catch (\RuntimeException $e) { self::assertSame('synthetic failure', $e->getMessage()); }
            }
        } finally {
            \Illuminate\Support\Facades\Event::forget($event);
        }
        self::assertTrue($draft->fresh()->is_internal_note);
        self::assertSame(2, $bug->comments()->count());
    }

    public function test_legacy_draft_does_not_backdate_delivery_or_identify_a_support_author(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $body = '已修好並上線：修正課表。請重新整理頁面後確認；若已正常，請按「確認已修好」；若仍有問題，請按「問題仍存在」並簡述，我們會再追。';
        $at = now()->subDays(15);
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, $at, true);
        $comment = $bug->comments()->sole();
        $comment->update(['body' => $body, 'is_internal_note' => true]);
        self::assertSame([], BugReportService::getDetail($bug->id)['comments']);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code']);
        BugReportService::updateCommentVisibility($bug->id, $comment->id, false);
        self::assertSame($body, BugReportService::getDetail($bug->id)['comments'][0]['body']);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code']);

        $own = $this->makeResolvedBug($admin->id, $admin->id, $at, true);
        $own->comments()->sole()->update(['body' => $body]);
        self::assertSame('not_eligible', BugReportService::closeByReporterTimeout($own->id, $admin->id, false, 7, true)['code']);
        self::assertSame('resolved', $bug->fresh()->status);
        self::assertSame('resolved', $own->fresh()->status);
    }

    /** Text and an issue link never prove a self-attributed comment came from support. */
    public function test_self_filed_linked_wording_without_a_native_receipt_never_hides_a_real_reply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-07-01 12:00:00');
        $linkedAsk = '已修好並上線，請按「確認已修好」。追蹤：https://github.com/o/r/issues/12';
        $self = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        BugReportComment::query()->where('bug_report_id', $self->id)->update(['body' => $linkedAsk]);
        $unlinked = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        $replied = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        BugReportComment::query()->where('bug_report_id', $replied->id)->update(['body' => $linkedAsk]);
        $this->comment($replied, $admin->id, $resolvedAt->copy()->addDay(), false, '還是不行');
        $linkedComplaint = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        BugReportComment::query()->where('bug_report_id', $linkedComplaint->id)->update(['body' => $linkedAsk]);
        $this->comment($linkedComplaint, $admin->id, $resolvedAt->copy()->addDay(), false, '還是不行，見 https://github.com/o/r/issues/12');

        $ids = array_column(BugReportService::listEligibleForReporterTimeout(7), 'bug_id');
        $this->assertNotContains($self->id, $ids, 'a linked ask without a native origin receipt remains human');
        $this->assertNotContains($unlinked->id, $ids, 'an unlinked comment by the reporter is the reporter talking');
        $this->assertNotContains($replied->id, $ids);
        $this->assertNotContains($linkedComplaint->id, $ids, 'a reporter reply that pastes the issue link still blocks');
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($self->id, $admin->id, false, 7)['code']);
        Carbon::setTestNow();
    }

    public function test_legacy_batch_lists_an_old_resolve_that_has_no_status_log(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $reporter->id, 'title' => 'T', 'description' => 'D', 'severity' => 'low', 'status' => 'resolved']);
        BugReport::query()->whereKey($bug->id)->update(['updated_at' => Carbon::parse('2026-05-24 08:52:00')]);
        $fresh = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $reporter->id, 'title' => 'T', 'description' => 'D', 'severity' => 'low', 'status' => 'resolved']);

        $this->assertSame([$bug->id], array_column(BugReportService::listLegacyResolvedWithoutEvidence(), 'bug_id'));
        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--actor' => $admin->id, '--reviewed-ids' => (string) $bug->id])->assertSuccessful();
        $this->assertSame('closed', $bug->fresh()->status);
        $this->assertSame('resolved', $fresh->fresh()->status);
    }

    public function test_public_activity_keeps_the_resolution_clock_and_existing_close_rules(): void
    {
        Carbon::setTestNow('2026-12-07 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $old = Carbon::now()->subDays(60);
        $resolved = $this->makeResolvedBug($admin->id, $reporter->id, $old, true);
        $legacy = BugReport::create(['CampusID' => 1, 'reporter_user_id' => $reporter->id, 'title' => 'Legacy',
            'description' => 'Synthetic report', 'severity' => 'low', 'status' => 'resolved']);
        BugReport::whereKey([$resolved->id, $legacy->id])->update(['updated_at' => $old]);
        foreach ([$resolved, $legacy] as $bug) {
            BugReportService::addReporterCommentAndReopen($bug->id, $reporter->id, 'Still reproducible');
            $this->assertSame('resolved', $bug->fresh()->status);
        }
        $this->assertTrue($resolved->fresh()->updated_at->eq(now()));
        $this->assertTrue($legacy->fresh()->updated_at->eq($old));
        $this->assertSame(now()->toIso8601String(), BugReportService::getDetail($legacy->id)['updated_at']);
        $rows = BugReportService::listForAdmin([1], ['sort' => 'updated_at_desc'])['data'];
        $this->assertSame($legacy->id, $rows[0]['id']);
        $this->assertTrue(Carbon::parse($rows[0]['updated_at'])->eq(now()));
        $this->assertSame([], BugReportService::listEligibleForReporterTimeout());
        $this->assertSame([['bug_id' => $legacy->id, 'resolved_at' => $old->toIso8601String(), 'reporter_replied' => true]],
            BugReportService::listLegacyResolvedWithoutEvidence());
    }

    public function test_legacy_batch_closes_only_reviewed_old_resolves_without_evidence_and_a_reply_reopens(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-31 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $silent = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-05-01 12:00:00'), false);
        $confirmed = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-05-01 12:00:00'), false);
        $this->comment($confirmed, $reporter->id, Carbon::parse('2026-05-02 12:00:00'), false, '可以了，謝謝');
        $recent = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-10-01 12:00:00'), false);
        $withEvidence = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::parse('2026-05-01 12:00:00'), true);

        $rows = collect(BugReportService::listLegacyResolvedWithoutEvidence())->keyBy('bug_id');
        $this->assertSame([$silent->id, $confirmed->id], $rows->keys()->all());
        $this->assertFalse($rows[$silent->id]['reporter_replied']);
        $this->assertTrue($rows[$confirmed->id]['reporter_replied']);

        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--actor' => $admin->id])->assertExitCode(1);
        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--actor' => $admin->id, '--reviewed-ids' => $recent->id . ''])->assertExitCode(1);
        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--days' => 7, '--actor' => $admin->id, '--dry-run' => true])->assertExitCode(1);
        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--actor' => $admin->id, '--dry-run' => true])->assertSuccessful();
        $this->assertSame('resolved', $silent->fresh()->status);
        $this->artisan('bugs:close-stale-resolved', ['--legacy' => true, '--actor' => $admin->id, '--reviewed-ids' => $silent->id . ',' . $confirmed->id])
            ->assertSuccessful();

        foreach ([$silent, $confirmed] as $bug) {
            $this->assertSame('closed', $bug->fresh()->status);
            $this->assertTrue(BugReportComment::where('bug_report_id', $bug->id)->where('body', 'like', '這張回報之前已處理完成%')->exists());
        }
        $this->assertSame('resolved', $recent->fresh()->status);
        $this->assertSame('resolved', $withEvidence->fresh()->status);
        $this->assertSame('skip', BugReportService::closeLegacyResolved($silent->id, $admin->id)['action'], 'a repeat is a no-op');

        BugReportService::addReporterCommentAndReopen($silent->id, $reporter->id, '還是不行');
        $this->assertSame('in_progress', $silent->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_retest_request_must_be_recent_to_resolve_and_at_least_seven_days_old(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-07-01 12:00:00');
        $oldAsk = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true, askedAt: $resolvedAt->copy()->subDays(2));
        $lateAsk = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true, askedAt: Carbon::parse('2026-07-17 12:00:00'));

        $ids = array_column(BugReportService::listEligibleForReporterTimeout(7), 'bug_id');
        $this->assertNotContains($oldAsk->id, $ids);
        $this->assertNotContains($lateAsk->id, $ids);
        Carbon::setTestNow();
    }

    public function test_newer_retest_request_restarts_the_seven_day_wait(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-07-01 12:00:00');
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);
        $this->comment($bug, $admin->id, Carbon::parse('2026-07-16 12:00:00'), false, '請再試一次');

        $ids = array_column(BugReportService::listEligibleForReporterTimeout(7), 'bug_id');
        $this->assertNotContains($bug->id, $ids);
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 7)['code']);
        $this->assertSame('resolved', $bug->fresh()->status);
        Carbon::setTestNow();
    }

    public static function withdrawnInvitations(): iterable
    {
        yield 'not deployed' => ['修正尚未上線，請勿重試。'];
        yield 'unresolved' => ['請再試一次。問題仍未解決。'];
        yield 'service unavailable' => ['已修好並上線。請再試一次。抱歉，目前仍然無法使用。'];
        yield 'wait for engineer' => ['請再試一次。請先等工程師通知。'];
        $cases = json_decode(file_get_contents(__DIR__ . '/../Fixtures/inapp_retest_replies.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            if ($case[3] ?? false) yield $case[0] => [$case[1]];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('withdrawnInvitations')]
    public function test_withdrawn_retest_cannot_close_and_a_new_invitation_restarts_the_wait(string $withdrawal): void
    {
        $now = Carbon::parse('2026-07-18 12:00:00');
        Carbon::setTestNow($now);
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, $now->copy()->subDays(20), true);
        $this->comment($bug, $admin->id, $now->copy()->subDays(15), false, $withdrawal);

        $this->assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3), 'bug_id'));
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3)['code']);
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 7)['code']);
        $this->assertSame('resolved', $bug->fresh()->status);

        $newRequestAt = $now->copy()->subDays(3)->addSecond();
        $this->comment($bug, $admin->id, $newRequestAt, false, '已經修好了，請到課表頁面再試一次。');
        $this->assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3, $now), 'bug_id'));
        $eligible = collect(BugReportService::listEligibleForReporterTimeout(3, $now->copy()->addSecond()))->keyBy('bug_id');
        $this->assertSame($newRequestAt->toIso8601String(), $eligible->get($bug->id)['retest_requested_at']);
        $this->assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(7, $now->copy()->addSecond()), 'bug_id'));
    }

    public function test_latest_public_support_comment_controls_three_day_timeout(): void
    {
        $now = Carbon::parse('2026-07-18 12:00:00');
        Carbon::setTestNow($now);
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = $now->copy()->subDays(4);
        $updated = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);
        $deferred = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);

        // Same timestamp as the invitation. The comment inserted later has the higher ID.
        $this->comment($updated, $admin->id, $resolvedAt, false, '今天的聯絡窗口是教務處。');
        $this->comment($deferred, $admin->id, $resolvedAt, false, '這件事排到下週，屆時另作安排。');

        $ids = array_column(BugReportService::listEligibleForReporterTimeout(3), 'bug_id');
        foreach ([$updated, $deferred] as $bug) {
            $this->assertNotContains($bug->id, $ids);
            $result = BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3);
            $this->assertSame('not_eligible', $result['code'] ?? null);
            $this->assertSame('resolved', $bug->fresh()->status);
            $this->assertSame(2, $bug->comments()->count());
            $this->assertFalse($bug->statusLogs()->where('to_status', 'closed')->exists());
        }

        $newRequestAt = $now->copy()->subDays(3)->addSecond();
        $this->comment($deferred, $admin->id, $newRequestAt, false, '已經修好了，請到課表頁面再試一次。');
        $this->comment($deferred, $admin->id, $now, true, '暫停驗收。');

        $this->assertNotContains($deferred->id, array_column(BugReportService::listEligibleForReporterTimeout(3), 'bug_id'));
        $this->assertSame('not_eligible', BugReportService::closeByReporterTimeout($deferred->id, $admin->id, false, 3)['code'] ?? null);

        Carbon::setTestNow($now->copy()->addSecond());
        $eligible = collect(BugReportService::listEligibleForReporterTimeout(3))->keyBy('bug_id');
        $this->assertSame($newRequestAt->toIso8601String(), $eligible->get($deferred->id)['retest_requested_at'] ?? null);
        $this->assertSame('closed', BugReportService::closeByReporterTimeout($deferred->id, $admin->id, false, 3)['action']);
        $this->assertSame('closed', $deferred->fresh()->status);
    }

    public function test_three_day_timeout_rechecks_latest_support_comment_during_apply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(4), true);
        $this->assertContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(3), 'bug_id'));

        // Insert between the apply precheck and the locked recheck, through the real close service.
        $event = \Illuminate\Database\Events\TransactionBeginning::class;
        $injected = false;
        $connection = \Illuminate\Support\Facades\DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $events = clone $dispatcher;
        $events->listen($event, function () use ($bug, $admin, &$injected): void {
            if (!$injected) {
                $injected = true;
                $this->comment($bug, $admin->id, Carbon::now(), false, '今天的聯絡窗口是教務處。');
            }
        });
        $connection->setEventDispatcher($events);
        try {
            $result = BugReportService::closeByReporterTimeout($bug->id, $admin->id, false, 3);
        } finally {
            $connection->setEventDispatcher($dispatcher);
        }

        $this->assertTrue($injected);
        $this->assertFalse($result['ok']);
        $this->assertSame('not_eligible', $result['code'] ?? null);
        $this->assertSame('resolved', $bug->fresh()->status);
        $this->assertSame(2, $bug->comments()->count());
        $this->assertFalse($bug->statusLogs()->where('to_status', 'closed')->exists());
    }

    public function test_timeout_age_keeps_whole_day_contract_and_exact_threshold(): void
    {
        $now = Carbon::parse('2026-07-18 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        foreach ([
            ['future', $now->copy()->addDay(), null],
            ['under', $now->copy()->subDays(7)->addSecond(), null],
            ['exact', $now->copy()->subDays(7), 7],
            ['fraction', $now->copy()->subDays(7)->subHours(12), 7],
            ['older', $now->copy()->subDays(17)->subHours(12), 17],
        ] as [$label, $resolvedAt, $expectedDays]) {
            $bug = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true);
            $eligible = collect(BugReportService::listEligibleForReporterTimeout(7, $now))->keyBy('bug_id');
            if ($expectedDays === null) {
                $this->assertFalse($eligible->has($bug->id), $label);
            } else {
                $this->assertTrue($eligible->has($bug->id), $label);
                $this->assertSame($expectedDays, $eligible->get($bug->id)['days_resolved'], $label);
            }
            $this->assertSame('resolved', $bug->fresh()->status, $label);
        }
    }

    public function test_awaiting_reporter_boundary_reply_and_internal_note(): void
    {
        $now = Carbon::parse('2026-10-03 12:00:00');
        [$admin, $reporter] = $this->seedUsers();
        $b13 = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(13));
        $b15 = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(15));
        $replied = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(20));
        $this->comment($replied, $reporter->id, $now->copy()->subDays(19));
        $internal = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(20));
        $this->comment($internal, $admin->id, $now->copy()->subDays(1), true);
        $this->comment($internal, $reporter->id, $now->copy()->subDays(19));
        $internalOnly = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(20), false);
        $this->comment($internalOnly, $reporter->id, $now->copy()->subDays(16));
        $this->comment($internalOnly, $admin->id, $now->copy()->subDays(15), true);

        $rows = collect(BugReportService::listEligibleForAwaitingReporterTimeout($now))->keyBy('bug_id');
        $this->assertFalse($rows->has($b13->id));
        $this->assertTrue($rows->has($b15->id));
        $this->assertSame(15, $rows->get($b15->id)['days_waiting']);
        $this->assertFalse($rows->has($replied->id));
        $this->assertFalse($rows->has($internal->id));
        $this->assertFalse($rows->has($internalOnly->id), 'internal note is not a question');

        $noted = $this->makeTriagedBug($admin->id, $reporter->id, $now->copy()->subDays(20), false);
        $this->comment($noted, $admin->id, $now->copy()->subDays(20), false, '謝謝建議，我們已記錄這個需求，評估後再決定是否排入開發。');
        $rows = collect(BugReportService::listEligibleForAwaitingReporterTimeout($now))->keyBy('bug_id');
        $this->assertFalse($rows->has($noted->id), 'acknowledgement without a question waits on staff, not the reporter');
        foreach (['請補一張截圖。' => 1, '這份申請正在確認中，有進度會通知您。' => 0, '請回覆畫面上的合約起迄日期' => 1, '方便說一下是哪一天嗎？' => 1, '謝謝建議，已記錄。' => 0, '您的請求已提供給工程團隊，後續有消息會通知您。' => 0] as $text => $expected) {
            $this->assertSame($expected, preg_match(BugReportService::AWAITING_REPORTER_QUESTION_PATTERN, $text), $text);
        }
    }

    public function test_awaiting_dry_run_writes_nothing_and_apply_closes_with_public_comment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(15));

        $dry = BugReportService::closeByReporterTimeout($bug->id, $admin->id, true);
        $this->assertSame('would_close', $dry['action']);
        $this->assertSame('triaged', $bug->fresh()->status);
        $this->assertSame(1, BugReportComment::where('bug_report_id', $bug->id)->count());

        $this->assertSame('closed', BugReportService::closeByReporterTimeout($bug->id, $admin->id)['action']);
        $this->assertSame('closed', $bug->fresh()->status);
        $this->assertDatabaseHas('bug_report_comments', [
            'bug_report_id' => $bug->id,
            'author_user_id' => $admin->id,
            'is_internal_note' => false,
            'body' => '超過 14 天沒收到回覆，先結案。直接在這裡回覆就會重開。',
        ]);
        $this->assertDatabaseHas('bug_report_status_logs', [
            'bug_report_id' => $bug->id,
            'to_status' => 'closed',
            'note' => 'closed_by_timeout — awaiting reporter reply 14 days',
        ]);

        Carbon::setTestNow();
    }

    public function test_artisan_lists_awaiting_queue_and_apply_gate_applies(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(15));

        $this->artisan('bugs:close-stale-resolved', ['--dry-run' => true, '--actor' => $admin->id])
            ->expectsOutput("bug #{$bug->id} [awaiting_reporter]: would_close")
            ->assertExitCode(0);
        $this->artisan('bugs:close-stale-resolved', ['--actor' => $admin->id, '--reviewed-ids' => (string) $bug->id])
            ->assertExitCode(0);
        $this->assertSame('closed', $bug->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_reporter_comment_reopens_only_timeout_closed_bug(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $tokenR = $this->tokenFor($reporter);
        $tokenA = $this->tokenFor($admin);
        $post = fn (string $t, int $id) => $this->withHeaders(['Authorization' => "Bearer {$t}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$id}/comments", ['body' => 'ok']);

        $timeout = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(15));
        BugReportService::closeByReporterTimeout($timeout->id, $admin->id);
        $post($tokenA, $timeout->id)->assertStatus(201);
        $this->assertSame('closed', $timeout->fresh()->status, 'staff comment never reopens');
        $post($tokenR, $timeout->id)->assertStatus(201);
        $this->assertSame('triaged', $timeout->fresh()->status);
        $this->assertDatabaseHas('bug_report_status_logs', [
            'bug_report_id' => $timeout->id, 'to_status' => 'triaged', 'note' => 'reopened_by_reporter_reply',
        ]);

        $resolved = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(10), true);
        BugReportService::closeByReporterTimeout($resolved->id, $admin->id, false, 7);
        $post($tokenR, $resolved->id)->assertStatus(201);
        $this->assertSame('in_progress', $resolved->fresh()->status, 'resolved-timeout regression goes back to in_progress');

        $verified = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(15));
        BugReportService::changeStatus($verified->id, $reporter->id, 'closed', 'closed_by_reporter');
        $post($tokenR, $verified->id)->assertStatus(201);
        $this->assertSame('closed', $verified->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_days_option_ignored_and_admin_api_cannot_reopen_closed_to_triaged(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(10));

        $this->artisan('bugs:close-stale-resolved', ['--dry-run' => true, '--days' => 7, '--actor' => $admin->id])
            ->doesntExpectOutput("bug #{$bug->id} [awaiting_reporter]: would_close")
            ->assertExitCode(0);
        $this->assertSame('triaged', $bug->fresh()->status);

        BugReportService::changeStatus($bug->id, $admin->id, 'closed', 'manual');
        $r = BugReportService::changeStatus($bug->id, $admin->id, 'triaged', 'x');
        $this->assertSame('invalid_transition', $r['code']);
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($admin), 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$bug->id}/status", ['status' => 'triaged']);
        $this->assertSame('closed', $bug->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_close_as_logged_closes_once_with_disposition_and_reporter_reply_reopens(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDay(), false);
        $issue = 'https://github.com/jerry200176-png/AllTrue_System/issues/1';

        $this->assertSame('invalid_kind', BugReportService::closeAsLogged($bug->id, $admin->id, 'bug', $issue, 'x')['code']);
        $this->assertSame('github_issue_required', BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', '', 'x')['code']);
        $this->assertSame('github_issue_required', BugReportService::closeAsLogged($bug->id, $admin->id, 'not_planned', '', 'x')['code']);
        $this->assertSame('triaged', $bug->fresh()->status);

        $r1 = BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $issue, '已收進產品清單');
        $r2 = BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $issue, '已收進產品清單');
        $this->assertSame('closed', $r1['action']);
        $this->assertSame('already_closed', $r2['action']);
        $this->assertSame('closed', $bug->fresh()->status);
        $this->assertSame(1, BugReportComment::where('bug_report_id', $bug->id)->where('body', '已收進產品清單')->count());
        $log = BugReportStatusLog::where('bug_report_id', $bug->id)->where('to_status', 'closed')->first();
        // Founder 2026-12-04: written down is not done. It lists under `logged`, not under `closed`; a not_planned close is a decision.
        $this->assertSame([$bug->id], BugReportService::loggedNotDoneIds());
        $list = fn (string $status) => $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($admin), 'Accept' => 'application/json'])
            ->getJson("/api/v1/bugs?status={$status}")->assertOk()->json('data');
        $this->assertSame([true], array_column($list('logged'), 'logged_not_done'));
        $this->assertSame([], $list('closed'));
        $log->update(['note' => str_replace('"kind":"suggestion"', '"kind":"not_planned"', (string) $log->note)]);
        $this->assertSame([], BugReportService::loggedNotDoneIds());
        $this->assertCount(1, $list('closed'));
        $log->refresh()->update(['note' => str_replace('"kind":"not_planned"', '"kind":"suggestion"', (string) $log->note)]);
        $this->assertStringContainsString(BugReportService::DISPOSITION_MARKER, (string) $log->note);
        $this->assertStringContainsString(BugReportService::CLOSED_AS_LOGGED_NOTE, (string) $log->note);

        $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($reporter), 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$bug->id}/comments", ['body' => '補充一下'])->assertStatus(201);
        $this->assertSame('triaged', $bug->fresh()->status);


        Carbon::setTestNow();
    }

    public function test_ship_notice_refuses_decisions_even_if_the_issue_matches(): void
    {
        [$admin, $reporter] = $this->seedUsers();
        $issue = 'https://github.com/jerry200176-png/AllTrue_System/issues/1';
        foreach (['not_planned', 'duplicate'] as $kind) {
            $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDay(), false);
            self::assertSame('closed', BugReportService::closeAsLogged($bug->id, $admin->id, $kind, $issue, '已回覆')['action']);
            $result = BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, str_repeat('a', 40), '1', '已上線');
            self::assertSame('not_logged', $result['code'] ?? null, $kind);
            self::assertFalse(BugReportComment::where('bug_report_id', $bug->id)->where('body', '已上線')->exists());
            self::assertDatabaseMissing('bug_report_evidence', ['bug_report_id' => $bug->id]);
        }
    }

    public function test_logged_close_rerun_and_ship_notice_are_gated_and_recorded(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-03 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $issue = 'https://github.com/jerry200176-png/AllTrue_System/issues/1';
        $sha = str_repeat('abcdef1234', 4);

        // A report closed by another path is not a logged close: rerun refuses, ship notice refuses.
        $other = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(15));
        BugReportService::closeByReporterTimeout($other->id, $admin->id);
        $this->assertSame('closed_otherwise', BugReportService::closeAsLogged($other->id, $admin->id, 'suggestion', $issue, 'x')['code']);
        $this->assertSame('not_logged', BugReportService::notifyLoggedSuggestionShipped($other->id, $admin->id, $issue, $sha, '1', '已上線')['code']);

        $bug = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDay(), false);
        BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $issue, '已收進產品清單');
        $wrongIssue = 'https://github.com/jerry200176-png/AllTrue_System/issues/2';
        $this->assertSame('not_logged', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $wrongIssue, $sha, '1', '已上線')['code']);
        $this->assertSame('invalid_evidence', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, 'abcdef1', '1', '已上線')['code'], 'short SHA refused');
        // Replay with another kind or issue is not "already closed".
        $this->assertSame('closed_otherwise', BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $wrongIssue, 'x')['code']);
        $this->assertSame('already_closed', BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $issue, 'x')['action']);

        Carbon::setTestNow(Carbon::now()->addHour());
        $this->assertSame('notified', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, $sha, '99', '已上線')['action']);
        $this->assertTrue($bug->fresh()->updated_at->equalTo(Carbon::now()), 'ship notice bumps updated_at so the list shows it unread');
        $this->assertSame('already_notified', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, $sha, '99', '已上線')['action']);
        self::assertSame('already_notified', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, str_repeat('b', 40), '100', '已上線')['action']);
        self::assertSame([], BugReportService::loggedNotDoneIds([$bug->id]));
        self::assertSame(1, \App\Models\BugReportEvidence::where('bug_report_id', $bug->id)->count());
        $this->assertSame(1, BugReportComment::where('bug_report_id', $bug->id)->where('body', '已上線')->count());
        $this->assertSame('closed', $bug->fresh()->status);

        $loop = BugReportService::getDetail($bug->id, true)['product_loop'];
        $this->assertTrue($loop['shipped']);
        $this->assertSame('SHIPPED', $loop['semantic_phase']);
        $this->assertSame($sha, $loop['production_revision']);
        $this->assertSame('already_notified', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $issue, strtoupper($sha), '99', '已上線')['action']);

        // Reporter replies -> reopened. A replayed close is refused until staff answer; then the new close cycle is not "shipped".
        $tokenR = $this->tokenFor($reporter);
        $this->withHeaders(['Authorization' => "Bearer {$tokenR}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$bug->id}/comments", ['body' => '還要另一個功能'])->assertStatus(201);
        $this->assertSame('triaged', $bug->fresh()->status);
        $this->assertSame('reporter_reply_unanswered', BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $issue, '已收進產品清單')['code']);
        Carbon::setTestNow(Carbon::now()->addMinute());
        BugReportService::addComment($bug->id, $admin->id, '了解，另開一張');
        $this->assertSame('closed', BugReportService::closeAsLogged($bug->id, $admin->id, 'suggestion', $wrongIssue, '已收進產品清單 2')['action']);
        $loop = BugReportService::getDetail($bug->id, true)['product_loop'];
        $this->assertFalse($loop['shipped'], 'old ship evidence does not carry into a new close cycle');
        $this->assertNull($loop['production_revision'], 'old cycle revision is not shown');
        $this->assertNull($loop['deploy_run_id']);
        $closeLog = BugReportStatusLog::where('bug_report_id', $bug->id)->where('to_status', 'closed')->orderByDesc('id')->first();
        $this->assertSame('已收進產品清單', BugReportService::stripMachineMarkers((string) $closeLog->note), 'reporters never see the machine marker');

        self::assertSame([$bug->id], BugReportService::loggedNotDoneIds([$bug->id]));
        self::assertSame('notified', BugReportService::notifyLoggedSuggestionShipped($bug->id, $admin->id, $wrongIssue, $sha, '101', '第二次交付')['action']);
        self::assertSame([], BugReportService::loggedNotDoneIds([$bug->id]));

        Carbon::setTestNow();
    }

    public function test_open_on_page_lists_only_own_unfinished_reports_on_that_page(): void
    {
        [$admin, $reporter] = $this->seedUsers();
        $make = fn (int $uid, string $page, string $status) => BugReport::create([
            'CampusID' => 1, 'reporter_user_id' => $uid, 'title' => "{$page}-{$status}",
            'description' => 'D', 'severity' => 'low', 'status' => $status, 'page_key' => $page,
        ]);
        $other = BugReport::create([
            'CampusID' => 2, 'reporter_user_id' => $reporter->id, 'title' => 'other campus',
            'description' => 'D', 'severity' => 'low', 'status' => 'triaged', 'page_key' => 'calendar',
        ]);
        $mine = $make($reporter->id, 'calendar', 'triaged');
        $resolved = $make($reporter->id, 'calendar', 'resolved');
        $make($reporter->id, 'calendar', 'closed');
        $make($reporter->id, 'students', 'triaged');
        $make($admin->id, 'calendar', 'triaged');

        $res = $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($reporter), 'Accept' => 'application/json'])
            ->getJson('/api/v1/bugs/open-on-page?page_key=calendar&branch_id=1')
            ->assertOk();
        $this->assertEqualsCanonicalizing([$mine->id, $resolved->id], array_column($res->json('data'), 'id'));
        $this->assertNotContains($other->id, array_column($res->json('data'), 'id'), 'other campus never hinted');
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($reporter), 'Accept' => 'application/json'])
            ->getJson('/api/v1/bugs/open-on-page?page_key=calendar&branch_id=2')
            ->assertJsonPath('data', []);
    }

    public function test_auto_closes_only_3_day_silent_resolved_once_with_the_plain_reply(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $old = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(4), true);
        $young = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(2), true);
        $replied = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(16), true);
        $this->comment($replied, $reporter->id, Carbon::now()->subDays(2), false, '還是不行');
        $awaiting = $this->makeTriagedBug($admin->id, $reporter->id, Carbon::now()->subDays(20));

        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--dry-run' => true, '--actor' => $admin->id])
            ->expectsOutput("bug #{$old->id} [resolved]: would_close")->assertExitCode(0);
        $this->assertSame('resolved', $old->fresh()->status, 'dry-run writes nothing');

        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $admin->id])->assertExitCode(0);
        $this->assertSame('closed', $old->fresh()->status);
        $this->assertSame('resolved', $young->fresh()->status);
        $this->assertSame('resolved', $replied->fresh()->status);
        $this->assertSame('triaged', $awaiting->fresh()->status, 'auto handles the resolved queue only');
        $reply = '超過 3 天沒收到回覆，先結案。直接在這裡回覆就會重開。';
        $this->assertSame(1, BugReportComment::where('bug_report_id', $old->id)->where('body', $reply)->count());

        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $admin->id])->assertExitCode(0);
        $this->assertSame(1, BugReportComment::where('bug_report_id', $old->id)->where('body', $reply)->count(), 'rerun is a no-op');
        $this->assertSame(1, BugReportStatusLog::where('bug_report_id', $old->id)->where('to_status', 'closed')->count());

        // Reporter replies after the auto close: the existing path reopens it.
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($reporter), 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$old->id}/comments", ['body' => '還是壞的'])->assertStatus(201);
        $this->assertSame('in_progress', $old->fresh()->status);

        Carbon::setTestNow();
    }

    public function test_auto_fails_closed_on_flag_misuse_and_closes_only_the_oldest_of_a_pile(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--reviewed-ids' => '1', '--actor' => $admin->id])->assertExitCode(1);
        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--days' => 7, '--actor' => $admin->id])->assertExitCode(1);

        // Founder 2026-11-17: a pile closes its oldest AUTO_MAX_PER_RUN; the newest waits for the next run.
        $ids = [];
        for ($i = 0; $i <= \App\Console\Commands\CloseStaleResolvedBugsCommand::AUTO_MAX_PER_RUN; $i++) {
            $ids[] = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(20 + $i), true)->id;
        }
        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $admin->id])->assertExitCode(0);
        $this->assertSame(\App\Console\Commands\CloseStaleResolvedBugsCommand::AUTO_MAX_PER_RUN, BugReport::whereIn('id', $ids)->where('status', 'closed')->count());
        $this->assertSame('resolved', BugReport::find($ids[0])->status, 'the most recently resolved waits');

        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $admin->id])->assertExitCode(0);
        $this->assertSame('closed', BugReport::find($ids[0])->status, 'the next run takes it');

        Carbon::setTestNow();
    }

    public function test_reporter_verify_reopened_sends_a_resolved_bug_back_to_in_progress(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, Carbon::now()->subDays(2), true);
        $verify = fn (User $u, string $verdict = 'reopened') => $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenFor($u), 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$bug->id}/reporter-verify", ['verdict' => $verdict]);

        $verify($admin)->assertStatus(403);
        $this->assertSame('resolved', $bug->fresh()->status, 'only the reporter may verify');
        $verify($reporter)->assertOk()->assertJsonPath('new_status', 'in_progress');
        $this->assertSame('in_progress', $bug->fresh()->status);
        $this->assertDatabaseHas('bug_report_status_logs', [
            'bug_report_id' => $bug->id, 'from_status' => 'resolved', 'to_status' => 'in_progress', 'note' => '回報者反映問題仍存在',
        ]);
        $verify($reporter)->assertStatus(422); // no longer resolved: a repeat cannot double-write

        // A reopened report is no longer a timeout candidate.
        $this->assertNotContains($bug->id, array_column(BugReportService::listEligibleForReporterTimeout(14, Carbon::now()->addDays(30)), 'bug_id'));

        Carbon::setTestNow();
    }

    private function tokenFor(User $user): string
    {
        UserCampus::firstOrCreate(['CampusID' => 1, 'UserID' => $user->id], ['Admin' => $user->type === 'S' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    /** #5498 (Founder GO 2026-12-05): a reviewed manual apply closes a self-filed report whose only reporter-id comment is its own resolve reply. */
    public function test_5498_self_filed_resolve_closes_only_on_reviewed_apply_and_any_reporter_reply_blocks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00'));
        [$admin, $reporter] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-07-01 12:00:00');
        $self = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        $replied = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        $this->comment($replied, $admin->id, $resolvedAt->copy()->addSeconds(3), false, '還是不行');
        $other = $this->makeResolvedBug($admin->id, $reporter->id, $resolvedAt, true); // resolved by someone else, then the reporter replies at once
        $this->comment($other, $reporter->id, $resolvedAt->copy()->addSecond(), false, '還是不行');

        $this->assertNotContains($self->id, array_column(BugReportService::listEligibleForReporterTimeout(14), 'bug_id'));
        $ids = array_column(BugReportService::listEligibleForReporterTimeout(14, null, true), 'bug_id');
        $this->assertContains($self->id, $ids);
        $this->assertNotContains($replied->id, $ids);
        $this->assertNotContains($other->id, $ids);
        // Reviewer's counter-example: a second public comment by the same account inside the 2-second window is the
        // reporter answering, at the same second as the resolve or after it.
        foreach ([0, 1, 2] as $seconds) {
            $again = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
            $this->comment($again, $admin->id, $resolvedAt->copy()->addSeconds($seconds), false, '仍然不能用');
            $this->assertNotContains($again->id, array_column(BugReportService::listEligibleForReporterTimeout(14, null, true), 'bug_id'), "+{$seconds}s");
        }
        $twice = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true); // two retest requests in the window: neither is provably the resolve's own
        $this->comment($twice, $admin->id, $resolvedAt->copy()->addSecond(), false, (string) BugReportComment::query()->where('bug_report_id', $self->id)->where('is_internal_note', false)->latest('id')->value('body'));
        $this->assertNotContains($twice->id, array_column(BugReportService::listEligibleForReporterTimeout(14, null, true), 'bug_id'));

        $noted = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true); // the fixer's own internal note is not a reporter reply
        $this->comment($noted, $admin->id, $resolvedAt->copy()->addSeconds(20), true, '更正上線版本');
        $manual = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        $this->artisan('bugs:close-stale-resolved', ['--days' => 14, '--actor' => $admin->id, '--reviewed-ids' => (string) $manual->id])->assertSuccessful();
        $this->assertSame('closed', $manual->fresh()->status);
        $this->assertSame('resolved', $self->fresh()->status);
        // Reviewer's second counter-example: no retest sentence from the fixer, and the reporter's one real reply happens to
        // read like one. Nothing proves whose sentence it is, so --auto never treats a self-filed reply as its own.
        $real = $this->makeResolvedBug($admin->id, $admin->id, $resolvedAt, true);
        BugReportComment::query()->where('bug_report_id', $real->id)->delete();
        $this->comment($real, $admin->id, $resolvedAt->copy()->addSecond(), false, '還是不行，請再確認');
        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $admin->id])->assertSuccessful();
        foreach ([$self, $noted, $real] as $bug) {
            $this->assertSame('resolved', $bug->fresh()->status); // self-filed: a person reviews each one
        }
        $this->artisan('bugs:close-stale-resolved', ['--days' => 14, '--actor' => $admin->id, '--reviewed-ids' => (string) $noted->id])->assertSuccessful();
        $this->assertSame('closed', $noted->fresh()->status); // the fixer's internal note does not block the reviewed close
        $this->assertSame('resolved', $replied->fresh()->status);
        $this->assertSame('resolved', $other->fresh()->status);
        Carbon::setTestNow();
    }

    /** The wording the feedback center sends: an invitation that names both reporter buttons. */
    private const QUALIFIED = '已修好並上線。請再試一次，沒問題請按「確認已修好」，還有問題請按「問題仍存在」。';

    /** #6886: the account that filed the report also resolved it. $resolveReply is what it posted with the resolve. */
    private function selfFiled(int $admin, Carbon $resolvedAt, string $resolveReply = '修正已上線。', bool $evidence = true): BugReport
    {
        return $this->makeResolvedBug($admin, $admin, $resolvedAt, $evidence, $resolveReply);
    }

    private function runAuto(int $actor, Carbon $at): void
    {
        Carbon::setTestNow($at);
        $this->artisan('bugs:close-stale-resolved', ['--auto' => true, '--actor' => $actor])->assertSuccessful();
    }

    /** #6886, Founder 2026-12-30. */
    public function test_6886_auto_closes_a_self_filed_report_three_days_after_its_qualified_invitation(): void
    {
        [$admin] = $this->seedUsers();
        $resolvedAt = Carbon::parse('2026-12-25 10:00:00');
        $withResolve = $this->selfFiled($admin->id, $resolvedAt, self::QUALIFIED);
        $later = $this->selfFiled($admin->id, $resolvedAt); // its resolve reply was not an invitation
        $this->comment($later, $admin->id, $resolvedAt->copy()->addDays(2), false, self::QUALIFIED);
        $this->comment($later, $admin->id, $resolvedAt->copy()->addDays(2)->addHour(), true, '內部備註不是回覆');

        $this->runAuto($admin->id, $resolvedAt->copy()->addDays(3)->subSecond());
        $this->assertSame(['resolved', 'resolved'], [$withResolve->fresh()->status, $later->fresh()->status]);
        $this->runAuto($admin->id, $resolvedAt->copy()->addDays(3));
        $this->assertSame(['closed', 'resolved'], [$withResolve->fresh()->status, $later->fresh()->status]);
        $this->runAuto($admin->id, $resolvedAt->copy()->addDays(5)->subSecond());
        $this->assertSame('resolved', $later->fresh()->status, 'the wait starts at the invitation, not at the resolve');
        $this->runAuto($admin->id, $resolvedAt->copy()->addDays(5));
        $this->assertSame('closed', $later->fresh()->status);
        $this->assertSame(1, $later->comments()->where('body', '超過 3 天沒收到回覆，先結案。直接在這裡回覆就會重開。')->count());
    }

    public static function selfFiledRefusals(): array
    {
        return array_combine($names = ['reply_same_second', 'reply_later', 'one_button', 'complaint_like_invitation', 'no_evidence',
            'no_receipt', 'two_receipts', 'edited_after_posting', 'moved_campus', 'resolved_by_another_admin'],
            array_map(fn (string $name): array => [$name], $names));
    }

    /** @dataProvider selfFiledRefusals */
    public function test_6886_auto_keeps_a_self_filed_report_open_without_a_provable_invitation_and_silence(string $case): void
    {
        [$admin] = $this->seedUsers();
        $at = Carbon::parse('2026-12-20 10:00:00');
        $body = match ($case) {
            'one_button' => '已修好。請再試一次，沒問題請按「確認已修好」。',
            'complaint_like_invitation' => '還是不行，請再確認',
            'no_receipt' => '修正已上線。',
            default => self::QUALIFIED,
        };
        $bug = $this->selfFiled($admin->id, $at, $body, $case !== 'no_evidence');
        $invitation = $bug->comments()->latest('id')->firstOrFail();
        match ($case) {
            'reply_same_second' => $this->comment($bug, $admin->id, $at, false, '還是不行'),
            'reply_later' => $this->comment($bug, $admin->id, $at->copy()->addDays(2), false, '還是不行'),
            'no_receipt' => $bug->comments()->create(['author_user_id' => $admin->id, 'body' => self::QUALIFIED,
                'is_internal_note' => false, 'created_at' => $at->copy()->addMinute()]),
            // Each copy is valid by itself, so only the count can refuse it.
            'two_receipts' => tap($bug->evidence()->where('evidence_type', 'comment_publication')->firstOrFail(),
                fn ($receipt) => $receipt->replicate()->forceFill(['created_at' => $receipt->created_at])->save()),
            'edited_after_posting' => $invitation->update(['body' => '補充。'.self::QUALIFIED]),
            'moved_campus' => $bug->forceFill(['CampusID' => 2])->save(),
            'resolved_by_another_admin' => $bug->statusLogs()->update(['changed_by' => $admin->id + 1000]),
            default => null,
        };
        $this->runAuto($admin->id, $at->copy()->addDays(10));
        $this->assertSame('resolved', $bug->fresh()->status);
        $this->assertSame(0, $bug->statusLogs()->where('to_status', 'closed')->count());
    }

    public function test_6886_an_ordinary_reporter_quoting_the_invitation_still_blocks_auto_close(): void
    {
        [$admin, $reporter] = $this->seedUsers();
        $at = Carbon::parse('2026-12-20 10:00:00');
        $bug = $this->makeResolvedBug($admin->id, $reporter->id, $at, true, self::QUALIFIED);
        $this->comment($bug, $reporter->id, $at->copy()->addHour(), false, self::QUALIFIED);
        $this->runAuto($admin->id, $at->copy()->addDays(10));
        $this->assertSame('resolved', $bug->fresh()->status);
    }

    public function test_6886_after_the_timeout_only_the_self_filing_accounts_public_reply_reopens(): void
    {
        [$admin] = $this->seedUsers();
        $other = User::create(['LoginName' => 'otherAdmin@test.com', 'Name' => 'Other', 'PSW' => 'x', 'type' => 'S', 'phone' => '0900000009']);
        $at = Carbon::parse('2026-12-20 10:00:00');
        $bug = $this->selfFiled($admin->id, $at, self::QUALIFIED);
        $confirmed = $this->selfFiled($admin->id, $at, self::QUALIFIED);
        $this->runAuto($admin->id, $at->copy()->addDays(3));
        $confirmed->statusLogs()->where('to_status', 'closed')->update(['note' => 'closed_by_reporter']);
        $post = fn (User $user, BugReport $report, array $body) => $this
            ->withHeaders(['Authorization' => 'Bearer '.$this->tokenFor($user), 'Accept' => 'application/json'])
            ->postJson("/api/v1/bugs/{$report->id}/comments", $body)->assertStatus(201);

        $post($admin, $bug, ['body' => '內部紀錄', 'is_internal_note' => true]);
        $this->assertSame('closed', $bug->fresh()->status, 'an internal note is not a reply');
        $post($other, $bug, ['body' => '補充說明']);
        $this->assertSame('closed', $bug->fresh()->status, 'another administrator is staff here');
        $post($admin, $confirmed, ['body' => '謝謝']);
        $this->assertSame('closed', $confirmed->fresh()->status, 'only a system timeout reopens');

        $post($admin, $bug, ['body' => '還是不行']);
        $this->assertSame('in_progress', $bug->fresh()->status);
        $this->assertSame(1, $bug->statusLogs()->where('note', 'reopened_by_reporter_reply')->count());
    }

    private function comment(BugReport $bug, int $authorId, Carbon $at, bool $internal = false, string $body = '訊息'): void
    {
        Carbon::withTestNow($at, fn () => BugReportService::addComment($bug->id, $authorId, $body, $internal));
    }

    private function makeTriagedBug(int $adminId, int $reporterId, Carbon $askedAt, bool $publicAsk = true): BugReport
    {
        $bug = BugReport::create([
            'CampusID' => 1,
            'reporter_user_id' => $reporterId,
            'title' => 'Awaiting reporter',
            'description' => 'D',
            'severity' => 'low',
            'status' => 'triaged',
        ]);
        if ($publicAsk) {
            $this->comment($bug, $adminId, $askedAt, false, '請回覆畫面上的合約起迄日期');
        }
        return $bug;
    }

    private function seedUsers(): array
    {
        $user = User::create([
            'LoginName' => 'timeoutAdmin@test.com',
            'Name' => 'Timeout Admin',
            'PSW' => 'secret',
            'type' => 'S',
            'phone' => rand(900000000, 999999999),
        ]);
        UserCampus::create([
            'CampusID' => 1,
            'UserID' => $user->id,
            'Admin' => 1,
            'Approved' => 1,
        ]);
        $reporter = User::create([
            'LoginName' => 'timeoutReporter@test.com',
            'Name' => 'Timeout Reporter',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => rand(900000000, 999999999),
        ]);
        return [$user, $reporter];
    }

    private function makeResolvedBug(int $adminId, int $reporterId, Carbon $resolvedAt, bool $withEvidence, string $body = '請再試一次', ?Carbon $askedAt = null): BugReport
    {
        $bug = BugReport::create([
            'CampusID' => 1,
            'reporter_user_id' => $reporterId,
            'title' => 'Timeout candidate',
            'description' => 'D',
            'severity' => 'low',
            'status' => 'resolved',
        ]);
        $this->comment($bug, $adminId, $askedAt ?? $resolvedAt, false, $body);
        $note = $withEvidence
            ? '[resolution_evidence]{"production_revision":"662960e5","resolver_user_id":'.$adminId.',"resolved_at":"'.$resolvedAt->toIso8601String().'"}'
            : 'fixed in chat';
        BugReportStatusLog::create([
            'bug_report_id' => $bug->id,
            'changed_by' => $adminId,
            'from_status' => 'in_progress',
            'to_status' => 'resolved',
            'note' => $note,
            'created_at' => $resolvedAt,
        ]);
        return $bug;
    }
}
