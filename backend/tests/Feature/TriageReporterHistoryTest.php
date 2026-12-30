<?php

namespace Tests\Feature;

use App\Models\BugReport;
use App\Models\BugReportAttachment;
use App\Models\BugReportComment;
use App\Models\BugReportEvidence;
use App\Models\BugReportStatusLog;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\BugReportService;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class TriageReporterHistoryTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    public function test_reporter_history_pages_across_campuses_and_includes_closed_reports(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $other = $this->user('T');
        $first = $this->bug($reporter, 'new', 1);
        $this->bug($other, 'new', 1);
        $closed = $this->bug($reporter, 'closed', 2);
        $last = $this->bug($reporter, 'triaged', 1);
        BugReportComment::create(['bug_report_id' => $closed->id, 'author_user_id' => $reporter->id, 'body' => 'history fixture', 'is_internal_note' => true]);
        BugReportAttachment::create(['bug_report_id' => $closed->id, 'stored_path' => 'bug-reports/history.png', 'original_name' => 'history.png', 'mime_type' => 'image/png', 'size' => 1]);
        $url = '/api/v1/triage/bug-reports?reporter_user_id=' . $reporter->id . '&limit=2';

        $page = $this->getJson($url, $headers)->assertOk();
        $this->assertSame([$first->id, $closed->id], array_column($page->json('data'), 'id'));
        $page->assertJsonPath('data.1.status', 'closed')
            ->assertJsonPath('data.1.campus_id', 2)
            ->assertJsonPath('data.1.comments_count', 1)
            ->assertJsonPath('data.1.latest_public_comment_id', null)
            ->assertJsonPath('data.1.attachments_count', 1)
            ->assertJsonPath('next_since_id', $closed->id);

        $next = $this->getJson($url . '&since_id=' . $closed->id, $headers)->assertOk();
        $this->assertSame([$last->id], array_column($next->json('data'), 'id'));
        $this->getJson($url . '&since_id=' . $last->id, $headers)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('next_since_id', null);
    }

    public function test_reporter_reply_updates_an_older_report_on_both_lists_even_when_two_replies_share_a_second(): void
    {
        $reporter = $this->user('T');
        $campus = (int) CampusFactory::new()->create()->id;
        UserCampus::create(['CampusID' => $campus, 'UserID' => $reporter->id, 'Approved' => 1]);
        $older = $this->bug($reporter, 'triaged', $campus);
        BugReport::whereKey($older->id)->update(['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        $this->bug($reporter, 'triaged', $campus);
        $this->travelTo(now()->addMinute()->startOfSecond());
        $triage = $this->headers();
        $staff = ['X-User-Id' => (string) $reporter->id];
        foreach (['First reply', 'Second reply'] as $body) {
            $id = $this->postJson("/api/v1/bugs/{$older->id}/comments", compact('body'), $staff)->assertCreated()->json('id');
            $this->getJson('/api/v1/bugs?sort=updated_at_desc', $staff)->assertOk()
                ->assertJsonPath('data.0.id', $older->id)->assertJsonPath('data.0.latest_public_comment_id', $id);
            $this->getJson('/api/v1/triage/bug-reports', $triage)->assertOk()
                ->assertJsonPath('data.0.updated_at', now()->toIso8601String())
                ->assertJsonPath('data.0.latest_public_comment_id', $id);
        }
        $this->assertTrue($older->fresh()->updated_at->eq(now()));
        $this->assertSame('triaged', $older->fresh()->status);
        $this->assertSame(0, $older->statusLogs()->count());
    }

    public function test_internal_notes_never_advance_public_activity_or_the_reporter_comment_count(): void
    {
        $triage = $this->headers();
        $reporter = $this->user('T');
        $bug = $this->bug($reporter, 'in_progress', 1);
        $public = BugReportService::addReporterCommentAndReopen($bug->id, $reporter->id, 'Public reply');
        $last = $bug->fresh()->updated_at;
        $this->travelTo(now()->addMinute());
        BugReportService::addComment($bug->id, $this->user('S')->id, 'Private fixture', true);
        $row = BugReportService::listForUser($reporter->id, [1])['data'][0];
        $this->assertSame(1, $row['comments_count']);
        $this->assertSame($public->id, $row['latest_public_comment_id']);
        $this->getJson('/api/v1/triage/bug-reports', $triage)->assertOk()
            ->assertJsonPath('data.0.updated_at', $last->toIso8601String())
            ->assertJsonPath('data.0.latest_public_comment_id', $public->id)
            ->assertDontSee('Private fixture');
    }

    public function test_reporter_filter_combines_with_status_without_changing_unfiltered_reads(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $own = $this->bug($reporter, 'triaged', 1);
        $this->bug($reporter, 'closed', 2);
        $other = $this->bug($this->user('T'), 'triaged', 1);

        $filtered = $this->getJson('/api/v1/triage/bug-reports?status=triaged&reporter_user_id=' . $reporter->id, $headers)->assertOk();
        $this->assertSame([$own->id], array_column($filtered->json('data'), 'id'));
        $unfiltered = $this->getJson('/api/v1/triage/bug-reports?status=triaged', $headers)->assertOk();
        $this->assertSame([$own->id, $other->id], array_column($unfiltered->json('data'), 'id'));
    }

    public function test_logged_filter_follows_ship_evidence_without_changing_closed_history(): void
    {
        $headers = $this->headers();
        $admin = $this->user('S');
        $reporter = $this->user('T');
        $open = $this->bug($reporter, 'new', 1);
        $ordinary = $this->bug($reporter, 'closed', 1);
        $first = $this->logged($reporter, $admin);
        $other = $this->logged($this->user('T'), $admin);
        $declined = $this->logged($reporter, $admin, 'not_planned');
        $last = $this->logged($reporter, $admin);
        $path = '/api/v1/triage/bug-reports?status=';
        $own = 'logged&reporter_user_id=' . $reporter->id;

        $page = $this->getJson($path . $own . '&limit=1', $headers)->assertOk();
        $page->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.0.status', 'closed')->assertJsonPath('next_since_id', $first->id);
        $this->getJson($path . $own . '&since_id=' . $first->id, $headers)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $last->id);
        $mixed = $this->getJson($path . 'new,' . $own, $headers)->assertOk();
        self::assertSame([$open->id, $first->id, $last->id], array_column($mixed->json('data'), 'id'));

        $close = BugReportStatusLog::where('bug_report_id', $first->id)->where('to_status', 'closed')->max('id');
        $sha = str_repeat('a', 40);
        BugReportEvidence::create([
            'bug_report_id' => $first->id, 'source_ref' => "logged_ship:{$close}:{$sha}",
            'evidence_type' => BugReportEvidence::TYPE_RESOLUTION_PRODUCTION_VERIFICATION,
            'production_revision' => $sha, 'deploy_run_id' => '42', 'verified_by' => $admin->id,
            'verified_at' => now(), 'created_at' => now(),
        ]);
        $logged = $this->getJson($path . 'logged', $headers)->assertOk();
        self::assertSame([$other->id, $last->id], array_column($logged->json('data'), 'id'));
        foreach (['closed', 'closed,logged'] as $status) {
            $history = $this->getJson($path . $status, $headers)->assertOk();
            self::assertSame([$ordinary->id, $first->id, $other->id, $declined->id, $last->id], array_column($history->json('data'), 'id'));
        }
        $this->getJson($path . 'logged,unknown', $headers)->assertStatus(422);
        $this->getJson($path . '0', $headers)->assertStatus(422);
    }

    public function test_logged_with_no_matches_does_not_return_unrelated_reports(): void
    {
        $headers = $this->headers();
        $this->bug($this->user('T'), 'closed', 1);
        $this->getJson('/api/v1/triage/bug-reports?status=logged', $headers)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('next_since_id', null);
    }

    private function logged(User $reporter, User $admin, string $kind = 'suggestion'): BugReport
    {
        $bug = $this->bug($reporter, 'triaged', 1);
        $result = BugReportService::closeAsLogged($bug->id, $admin->id, $kind,
            'https://github.com/jerry200176-png/AllTrue_System/issues/' . $bug->id, 'History fixture');
        self::assertTrue($result['ok']);

        return $bug;
    }

    // #5118: each HTTP page observes live membership; an empty page is not an atomic snapshot.
    public function test_live_cursor_needs_a_fresh_scan_to_find_an_older_reopened_report(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $campus = (int) CampusFactory::new()->create()->id;
        UserCampus::create(['CampusID' => $campus, 'UserID' => $reporter->id, 'Approved' => 1]);
        $older = $this->bug($reporter, 'closed', $campus);
        BugReportStatusLog::create([
            'bug_report_id' => $older->id,
            'changed_by' => $this->user('S')->id,
            'from_status' => 'triaged',
            'to_status' => 'closed',
            'note' => 'closed_by_timeout',
        ]);
        $newer = $this->bug($reporter, 'new', $campus);
        $url = '/api/v1/triage/bug-reports?status=new,triaged,in_progress,resolved&limit=1';
        $page = $this->getJson($url, $headers)->assertOk();
        $this->assertSame([$newer->id], array_column($page->json('data'), 'id'));
        $page->assertJsonPath('next_since_id', $newer->id);

        $this->postJson("/api/v1/bugs/{$older->id}/comments", ['body' => 'The issue is still present.'], [
            'X-User-Id' => (string) $reporter->id,
        ])->assertCreated();
        $this->assertDatabaseHas('bug_report_status_logs', [
            'bug_report_id' => $older->id, 'to_status' => 'triaged', 'note' => 'reopened_by_reporter_reply',
        ]);
        $this->getJson($url . '&since_id=' . $newer->id, $headers)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('next_since_id', null);
        $fresh = $this->getJson($url . '&since_id=0', $headers)->assertOk();
        $this->assertSame([$older->id], array_column($fresh->json('data'), 'id'));
        $fresh->assertJsonPath('data.0.status', 'triaged')
            ->assertJsonPath('data.0.comments_count', 1)
            ->assertJsonPath('next_since_id', $older->id);
        $this->getJson($url . '&since_id=' . $older->id, $headers)->assertOk()
            ->assertJsonPath('data.0.id', $newer->id);
    }

    public function test_live_cursor_excludes_a_later_report_that_leaves_the_filter(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $campus = (int) CampusFactory::new()->create()->id;
        $first = $this->bug($reporter, 'new', $campus);
        $later = $this->bug($reporter, 'new', $campus);
        $url = '/api/v1/triage/bug-reports?status=new,triaged&limit=1';
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.0.id', $first->id);

        $later->update(['status' => 'closed']);
        $this->getJson($url . '&since_id=' . $first->id, $headers)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('next_since_id', null);
        $this->getJson('/api/v1/triage/bug-reports?status=closed', $headers)->assertOk()
            ->assertJsonPath('data.0.id', $later->id)->assertJsonPath('data.0.status', 'closed');
    }

    public function test_combined_status_cursor_keeps_a_later_report_moving_within_the_filter(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $campus = (int) CampusFactory::new()->create()->id;
        $first = $this->bug($reporter, 'new', $campus);
        $later = $this->bug($reporter, 'triaged', $campus);
        $url = '/api/v1/triage/bug-reports?status=new,triaged,in_progress,resolved&limit=1';
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.0.id', $first->id);

        $later->update(['status' => 'in_progress']);
        $page = $this->getJson($url . '&since_id=' . $first->id, $headers)->assertOk()
            ->assertJsonPath('data.0.status', 'in_progress')->assertJsonPath('next_since_id', $later->id);
        $this->assertSame([$later->id], array_column($page->json('data'), 'id'));
    }

    public function test_live_cursor_can_include_a_report_inserted_after_the_first_page(): void
    {
        $headers = $this->headers();
        $reporter = $this->user('T');
        $campus = (int) CampusFactory::new()->create()->id;
        $first = $this->bug($reporter, 'new', $campus);
        $url = '/api/v1/triage/bug-reports?status=new&limit=1';
        $this->getJson($url, $headers)->assertOk()->assertJsonPath('data.0.id', $first->id);

        $inserted = $this->bug($reporter, 'new', $campus);
        $page = $this->getJson($url . '&since_id=' . $first->id, $headers)->assertOk();
        $this->assertSame([$inserted->id], array_column($page->json('data'), 'id'));
        $page->assertJsonPath('next_since_id', $inserted->id);
        $this->getJson($url . '&since_id=' . $inserted->id, $headers)->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('next_since_id', null);
    }

    /** @dataProvider invalidReporterIds */
    public function test_invalid_reporter_filter_is_rejected($value): void
    {
        $query = $value === null ? 'reporter_user_id' : http_build_query(['reporter_user_id' => $value]);
        $this->getJson('/api/v1/triage/bug-reports?' . $query, $this->headers())
            ->assertStatus(422)->assertJsonValidationErrors('reporter_user_id');
    }

    public static function invalidReporterIds(): array
    {
        return [['0'], ['-1'], ['not-an-id'], ['1.5'], [[1]], [''], ['   '], [null]];
    }

    private function headers(): array
    {
        $admin = $this->user('S');
        $token = $this->postJson('/api/v1/admin/triage-tokens', ['name' => 'history fixture'], ['X-User-Id' => (string) $admin->id])
            ->assertCreated()->json('token');

        return ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
    }

    private function user(string $type): User
    {
        $id = ++$this->seq;

        return User::create(['LoginName' => "history{$id}@test.invalid", 'Name' => "History fixture {$id}", 'PSW' => 'fixture', 'type' => $type, 'phone' => (string) (910000000 + $id)]);
    }

    private function bug(User $reporter, string $status, int $campusId): BugReport
    {
        return BugReport::create(['CampusID' => $campusId, 'reporter_user_id' => $reporter->id, 'title' => 'History fixture', 'description' => 'Synthetic report', 'severity' => 'medium', 'status' => $status]);
    }
}
