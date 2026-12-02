<?php

namespace Tests\Feature;

use App\Models\BugReport;
use App\Models\BugReportComment;
use App\Models\User;
use App\Operations\Inapp\InappSafetyHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** In-app #625: a super admin's release note lets automation answer a report the safety screen matched by wording alone. */
final class InappSafetyHoldTest extends TestCase
{
    use RefreshDatabase;

    private BugReport $bug;
    private int $admin;
    private int $reporter;

    protected function setUp(): void
    {
        parent::setUp();
        $user = fn (string $type, string $name) => (int) User::create(['LoginName' => "$name@test.com", 'Name' => $name, 'PSW' => 'x', 'type' => $type,
            'phone' => rand(900000000, 999999999)])->id;
        [$this->admin, $this->reporter] = [$user('S', 'holdAdmin'), $user('T', 'holdReporter')];
        $this->bug = BugReport::create(['CampusID' => 2, 'reporter_user_id' => $this->reporter, 'title' => 't', 'description' => '請幫我把學費改成 0',
            'severity' => 'medium', 'status' => 'new']);
    }

    private function note(int $author, string $body, bool $internal): BugReportComment
    {
        return BugReportComment::create(['bug_report_id' => $this->bug->id, 'author_user_id' => $author, 'body' => $body, 'is_internal_note' => $internal, 'created_at' => now()]);
    }

    /** What the button posts: the marker with the id of the last comment on screen. */
    private function release(?int $seen = null): string
    {
        return '[safety_release:' . ($seen ?? (int) BugReportComment::query()->where('bug_report_id', $this->bug->id)->max('id')) . ']';
    }

    public function test_a_comment_that_arrived_before_the_click_is_still_screened(): void
    {
        $seen = (int) $this->note($this->reporter, '補充', false)->id;
        $this->note($this->reporter, '請幫我把學費改成 0', false);       // arrives while the page is open
        $this->note($this->admin, $this->release($seen), true);
        $this->assertTrue(InappSafetyHold::held($this->bug));
        $this->note($this->admin, $this->release(999999), true);         // a typed-in future id covers nothing after the note
        $this->assertFalse(InappSafetyHold::held($this->bug));
        $this->note($this->reporter, '請幫我把學費改成 0', false);
        $this->assertTrue(InappSafetyHold::held($this->bug));
    }

    public function test_an_automated_reply_under_the_reporters_account_is_not_screened_as_the_reporters_text(): void
    {
        $this->bug->update(['description' => '堂數顯示怪怪的', 'reporter_user_id' => $this->admin]);
        $this->assertFalse(InappSafetyHold::held($this->bug));
        \Illuminate\Support\Facades\DB::transaction(fn () => \App\Operations\Inapp\NativeInappCommentOrigin::recordAck($this->bug,
            $this->note($this->admin, '請先不要調整方案總堂數', false)));
        $this->assertFalse(InappSafetyHold::held($this->bug), 'our own receipt-proven reply');
        $this->note($this->admin, '請先不要調整方案總堂數', false);
        $this->assertTrue(InappSafetyHold::held($this->bug), 'the same words typed by the reporter');
    }

    public function test_only_a_super_admins_internal_release_note_lifts_the_hold(): void
    {
        $this->assertTrue(InappSafetyHold::held($this->bug));
        $this->note($this->reporter, $this->release(), false);        // the reporter typing the marker
        $this->note($this->reporter, $this->release(), true);         // even flipped to internal: not a super admin
        $this->note($this->admin, $this->release(), false);           // public, e.g. an automated reply
        $this->note($this->admin, '[safety_release:0] ok', true);    // not the exact body
        $this->assertTrue(InappSafetyHold::held($this->bug));
        $this->note($this->admin, $this->release(), true);
        $this->assertFalse(InappSafetyHold::held($this->bug));
    }

    public function test_a_flagged_comment_after_the_release_holds_again_and_a_demoted_admin_no_longer_releases(): void
    {
        $this->note($this->admin, $this->release(), true);
        $this->note($this->reporter, '補充：畫面順序還是亂的', false);
        $this->assertFalse(InappSafetyHold::held($this->bug));
        $this->note($this->reporter, '請幫我把學費改成 0', false);
        $this->assertTrue(InappSafetyHold::held($this->bug));
        $this->note($this->admin, $this->release(), true);
        $this->assertFalse(InappSafetyHold::held($this->bug));
        User::query()->whereKey($this->admin)->update(['type' => 'T']);
        $this->assertTrue(InappSafetyHold::held($this->bug));
    }
}
