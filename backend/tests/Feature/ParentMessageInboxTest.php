<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LineParentMessage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Line\ParentLinePush;
use App\Services\Line\ParentMessageLog;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6440 step 4: a parent hears back only when a director presses 送出. Every sentence and name here is made up. */
class ParentMessageInboxTest extends TestCase
{
    use RefreshDatabase;

    private const PARENT = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Campus $campus;

    private Student $child;

    private StudentClass $course;

    private int $sent = 0;

    /** @var array<string, string> */
    private array $director;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        Carbon::setTestNow(Carbon::parse('2027-01-06 18:30', 'Asia/Taipei'));
        $this->campus = $this->campus();
        $this->switchOn($this->campus);
        $this->director = $this->staff('A', $this->campus);
        $this->child = $this->child('測試甲生', self::PARENT);
        $this->course = StudentClass::create([
            'StudentID' => $this->child->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1, 'StartDate' => '2026-12-01',
            'TotalHours' => 8, 'Charge' => 4000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionDuration' => 60, 'SessionCount' => 8, 'UsedSessions' => 2, 'RemainingSessions' => 6, 'ClassType' => 'one_on_one',
        ]);
    }

    private function campus(): Campus
    {
        $campus = CampusFactory::new()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => "tok-{$campus->id}"]);

        return $campus;
    }

    private function switchOn(Campus ...$campuses): void
    {
        config(['feature_flags.values' => collect($campuses)->mapWithKeys(fn (Campus $c): array => ["FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{$c->id}" => true])->all()]);
    }

    /** @return array<string, string> */
    private function staff(string $type, Campus $campus): array
    {
        $user = User::create(['LoginName' => uniqid('inbox-') . '@example.com', 'Name' => '測試主任', 'PSW' => 'secret', 'type' => $type, 'phone' => '0900000001']);
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYear()]);

        return ['Authorization' => "Bearer {$token}"];
    }

    private function child(string $name, string $parent): Student
    {
        $student = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => $name]);
        StudentLineBinding::create(['student_id' => $student->id, 'line_user_id' => $parent, 'campus_id' => $this->campus->id, 'bound_at' => now(), 'verified_at' => now()]);

        return $student;
    }

    private function message(string $text, array $with = []): LineParentMessage
    {
        return LineParentMessage::create($with + ['campus_id' => $this->campus->id, 'message_id' => 'm' . ++$this->sent, 'line_user_id' => self::PARENT,
            'student_ids' => [$this->child->id], 'body' => $text, 'sent_at' => now()]);
    }

    private function list(?array $as = null, ?Campus $campus = null): TestResponse
    {
        return $this->getJson('/api/v1/parent-messages?branch_id=' . ($campus ?? $this->campus)->id, $as ?? $this->director);
    }

    private function reply(LineParentMessage $message, string $text, ?string $draft, ?array $as = null, ?Campus $campus = null, ?array $bound = null): TestResponse
    {
        return $this->postJson("/api/v1/parent-messages/{$message->id}/reply", ['branch_id' => ($campus ?? $this->campus)->id, 'text' => $text, 'draft' => $draft,
            'bound' => $bound ?? app(ParentMessageLog::class)->stillBound($message->fresh())], $as ?? $this->director);
    }

    public function test_the_list_shows_drafts_and_reasons_and_opening_it_sends_nothing(): void
    {
        $this->message('我要退費', ['sent_at' => now()->subHour()]);
        $this->message('請問有試聽嗎', ['line_user_id' => null, 'student_ids' => []]);
        $this->message('還剩幾堂', ['sent_at' => now()->subDay()]);
        $this->message('太舊', ['sent_at' => now()->subDays(91)]);
        $this->message('收回', ParentMessageLog::erased());

        $body = $this->list()->assertOk()->assertJson(['enabled' => true, 'total' => 3])->json('items');
        $this->assertSame(['還剩幾堂', '我要退費', '請問有試聽嗎'], array_column($body, 'body'));
        $this->assertSame([true, true, false], array_column($body, 'can_reply'));
        $this->assertStringContainsString('還有 6 堂', $body[0]['draft']);
        $this->assertSame([null, '這類事情請您親自回覆', ['測試甲生']], [$body[1]['draft'], $body[1]['reason'], $body[1]['students']]);
        $this->assertStringNotContainsString(self::PARENT, (string) json_encode($body));
        Http::assertNothingSent();
    }

    public function test_pressing_send_goes_once_to_the_account_that_asked(): void
    {
        // The other parent of the same child was bound first and must not get this answer.
        StudentLineBinding::query()->delete();
        foreach (['Uother', self::PARENT] as $parent) {
            StudentLineBinding::create(['student_id' => $this->child->id, 'line_user_id' => $parent, 'campus_id' => $this->campus->id, 'bound_at' => now(), 'verified_at' => now()]);
        }
        $sibling = $this->child('合成乙丙', self::PARENT);
        $message = $this->message('測試甲生還剩幾堂', ['student_ids' => [$this->child->id, $sibling->id]]);
        $draft = $this->list()->json('items.0.draft');

        $this->reply($message, $draft, $draft)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => $r['to'] === self::PARENT && $r['messages'] === [['type' => 'text', 'text' => $draft]]
            && $r->hasHeader('Authorization', "Bearer tok-{$this->campus->id}"));
        $row = $message->fresh();
        $this->assertSame([LineParentMessage::SENT, $draft], [$row->handled_as, $row->reply_body]);
        $this->assertNotNull($row->handled_by);
        $this->list()->assertJson(['total' => 0]);

        $this->reply($message, $draft, $draft)->assertStatus(409)->assertJson(['message' => '這則已經處理過了。']);
        Http::assertSentCount(1);
        $audit = DB::table('security_audit_events')->where('event_type', 'parent_message.manual_reply')->sole();
        $this->assertSame('success', $audit->outcome);
        $this->assertStringNotContainsString('堂', (string) $audit->metadata);
    }

    public function test_a_changed_or_typed_reply_is_kept_as_such(): void
    {
        $edited = $this->message('還剩幾堂');
        $this->reply($edited, '還有 6 堂喔', $this->list()->json('items.0.draft'))->assertOk();
        $typed = $this->message('我要退費');
        $this->reply($typed, '主任明天打電話給您', null)->assertOk();

        $this->assertSame([LineParentMessage::EDITED, LineParentMessage::TYPED], [$edited->fresh()->handled_as, $typed->fresh()->handled_as]);
    }

    public function test_a_draft_that_is_out_of_date_is_not_sent(): void
    {
        $message = $this->message('還剩幾堂');
        $draft = $this->list()->json('items.0.draft');
        DB::table('StudentClass')->where('ID', $this->course->ID)->update(['RemainingSessions' => 5, 'UsedSessions' => 3]);

        $this->reply($message, $draft, $draft)->assertStatus(409);
        Http::assertNothingSent();
        $fresh = $this->list()->json('items.0.draft');
        $this->assertStringContainsString('還有 5 堂', $fresh);
        $this->reply($message, $fresh, $fresh)->assertOk(); // the refusal does not block the retry
    }

    public function test_a_new_stopped_monthly_member_after_preview_requires_a_fresh_review(): void
    {
        $plan = CoursePackage::create(['student_id' => $this->child->id, 'campus_id' => $this->campus->id, 'name' => '合成方案', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 20, 'remaining_sessions' => 20, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true]);
        $this->course->forceFill(['PackageID' => $plan->id])->save();
        $message = $this->message('還剩幾堂');
        $text = $this->list()->assertOk()->json('items.0.draft');
        $this->assertStringContainsString('還有 20 堂', $text);
        $member = $this->course->replicate()->forceFill(['SubjectID' => 2, 'ScheduleMode' => 'date', 'Stop' => 1]);
        $member->save();

        foreach ([$text, '我再幫您查一下'] as $reply) {
            $this->reply($message, $reply, $text)->assertStatus(409);
            $this->assertNull($message->fresh()->handled_as);
            $this->assertNull($message->fresh()->reply_body);
        }
        $this->list()->assertOk()->assertJsonPath('items.0.draft', null);
        Http::assertNothingSent();
        $member->forceFill(['ScheduleMode' => 'count'])->save();
        $fresh = $this->list()->assertOk()->json('items.0.draft');
        $this->assertSame($text, $fresh);
        $this->reply($message, $fresh, $fresh)->assertOk();
        Http::assertSentCount(1);
    }

    private function line(callable $answer): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($answer);
    }

    private function close(LineParentMessage $message): TestResponse
    {
        return $this->postJson("/api/v1/parent-messages/{$message->id}/close", ['branch_id' => $this->campus->id], $this->director);
    }

    public function test_a_refused_push_can_be_retried(): void
    {
        $refused = $this->message('我要退費');
        foreach ([429, 400] as $status) {
            $this->line(fn () => Http::response([], $status));
            $this->reply($refused, '回覆', null)->assertStatus(502);
            $this->assertNull($refused->fresh()->handled_at);
        }
        $this->line(fn () => Http::response([], 200));
        $this->reply($refused, '回覆', null)->assertOk();
    }

    public function test_a_push_with_an_unknown_outcome_is_never_sent_again(): void
    {
        $calls = 0;
        foreach ([fn () => throw new ConnectionException('timeout'), fn () => throw new \RuntimeException('broken'), fn () => Http::response([], 500), fn () => Http::response([], 408)] as $i => $answer) {
            $message = $this->message('我要退費');
            $this->line(function () use ($answer, &$calls) {
                $calls++;
                return $answer();
            });
            $this->reply($message, '回覆', null)->assertStatus(502);
            $this->travel(1)->days(); // no waiting time makes it safe
            $this->reply($message, '回覆', null)->assertStatus(409);
            $this->assertSame($i + 1, $calls);
            // It stays on the list, says where to look, and can only be put away.
            $this->list()->assertJson(['total' => 1, 'items' => [['draft' => null, 'can_reply' => false,
                'reason' => '正在傳送，或不確定家長有沒有收到。這裡不會再傳，請到 LINE 官方帳號看。']]]);
            $this->close($message)->assertOk();
            $this->list()->assertJson(['total' => 0]);
        }
    }

    /** @return array<string,array{string}> */
    public static function changesBeforeDispatch(): array
    {
        $cases = ['unlink-one', 'unlink-all', 'move', 'disable', 'unsend', 'purge', 'switch', 'token', 'staff', 'close', 'expired', 'claim', 'draft'];
        return array_combine($cases, array_map(static fn ($case) => [$case], $cases));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changesBeforeDispatch')]
    public function test_a_change_after_preview_checks_but_before_dispatch_cannot_send(string $change): void
    {
        $sibling = $this->child('合成同戶', self::PARENT);
        $message = $change === 'draft' ? $this->message('還有幾堂課？')
            : $this->message('我要退費', ['student_ids' => [$this->child->id, $sibling->id]]);
        $card = $this->list()->assertOk()->json('items.0');
        if ($change === 'draft') $this->assertNotNull($card['draft']);
        // This is the last hand-off before provider dispatch, after the earlier checks have passed.
        $this->mock(ParentLinePush::class)->shouldReceive('deliver')->once()->andReturnUsing(function ($to, $student, $campus, $type, callable $send) use ($change, $message, $sibling): int {
            match ($change) {
                'unlink-one' => StudentLineBinding::where('student_id', $sibling->id)->delete(),
                'unlink-all' => StudentLineBinding::where('line_user_id', self::PARENT)->update(['verified_at' => null]),
                'move' => $sibling->update(['CampusID' => $this->campus()->id]),
                'disable' => $sibling->update(['enable' => 0]),
                'unsend' => app(ParentMessageLog::class)->forget([
                    'source' => ['type' => 'user'], 'unsend' => ['messageId' => $message->message_id],
                ], $campus),
                'purge' => LineParentMessage::query()->whereKey($message->id)->update(ParentMessageLog::erased()),
                'switch' => config(['feature_flags.values' => []]),
                'token' => DB::table('Campus')->where('id', $campus)->update(['messaging_channel_token' => '']),
                'staff' => UserCampus::where('CampusID', $campus)->update(['Approved' => 0]),
                'close' => $this->closeWhilePaused($message),
                'expired' => $message->update(['sent_at' => now()->subDays(91)]),
                'claim' => $message->update(['handled_by' => 7777]),
                'draft' => $this->course->update(['RemainingSessions' => 5, 'UsedSessions' => 3]),
            };
            return (int) $send($to->first());
        });
        $response = $this->reply($message, $card['draft'] ?? '回覆', $card['draft'], bound: $card['bound']);
        Http::assertNothingSent();
        $this->assertContains($response->status(), [403, 404, 409, 422]);
        $row = $message->fresh();
        $this->assertNull($row->reply_body);
        if ($change === 'close') $this->assertSame(LineParentMessage::CLOSED, $row->handled_as);
        elseif ($change === 'claim') $this->assertSame(7777, $row->handled_by);
        else $this->assertNull($row->handled_as);
        if (in_array($change, ['unsend', 'purge'], true)) $this->assertNull($row->body);
    }

    private function closeWhilePaused(LineParentMessage $message): void
    {
        $this->travel(6)->minutes();
        $this->close($message)->assertOk();
    }

    public function test_a_late_provider_success_cannot_overwrite_a_closed_reply_or_restore_text(): void
    {
        $message = $this->message('我要退費');
        $depth = DB::transactionLevel();
        $this->line(function () use ($message, $depth) {
            $this->assertSame($depth, DB::transactionLevel());
            $this->closeWhilePaused($message);
            return Http::response([], 200);
        });
        $this->reply($message, '回覆', null)->assertOk();
        $this->assertSame([LineParentMessage::CLOSED, null], [$message->fresh()->handled_as, $message->fresh()->reply_body]);
        $this->reply($message, '回覆', null)->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_an_error_after_line_took_it_does_not_open_it_for_a_second_send(): void
    {
        $message = $this->message('我要退費');
        $this->mock(ParentLinePush::class)->shouldReceive('deliver')->once()->andReturnUsing(function ($to, $student, $campus, $type, callable $send): int {
            $send($to->first());
            throw new \RuntimeException('broken after the send');
        });
        $this->reply($message, '回覆', null)->assertStatus(500);

        $this->reply($message, '回覆', null)->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_done_cannot_take_a_message_whose_reply_is_on_its_way(): void
    {
        $message = $this->message('我要退費');
        $this->line(function () use ($message) {
            $this->close($message)->assertStatus(409);
            $this->reply($message, '另一位主任', null)->assertStatus(409);

            return Http::response([], 200);
        });
        $this->reply($message, '回覆', null)->assertOk();
        $this->assertSame([LineParentMessage::TYPED, '回覆'], [$message->fresh()->handled_as, $message->fresh()->reply_body]);

        $closed = $this->message('我要退費');
        $this->close($closed)->assertOk();
        $this->reply($closed, '回覆', null)->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_a_message_older_than_90_days_can_no_longer_be_answered(): void
    {
        $old = $this->message('我要退費', ['sent_at' => now()->subDays(91)]);
        $this->reply($old, '回覆', null)->assertStatus(409)->assertJson(['message' => '這則訊息已經超過 90 天，不能再處理。']);
        $this->close($old)->assertStatus(409);
        $this->assertNull($old->fresh()->handled_at);
        Http::assertNothingSent();
    }

    public function test_a_sibling_unlinked_since_the_screen_was_made_stops_the_reply(): void
    {
        $sibling = $this->child('合成乙丙', self::PARENT);
        $message = $this->message('我要退費', ['student_ids' => [$this->child->id, $sibling->id]]);
        $bound = $this->list()->json('items.0.bound');
        $this->assertSame([$this->child->id, $sibling->id], $bound);
        StudentLineBinding::where('student_id', $sibling->id)->delete();

        $this->reply($message, '兩位的說明', null, null, null, $bound)->assertStatus(409);
        Http::assertNothingSent();
        $this->reply($message, '回覆', null, null, null, $this->list()->json('items.0.bound'))->assertOk();
    }

    public function test_refresh_and_send_apply_the_same_current_student_check(): void
    {
        $message = $this->message('還剩幾堂');
        $card = $this->list()->assertOk()->json('items.0');
        $this->assertStringContainsString('還有 6 堂', $card['draft']);
        $this->child->update(['enable' => 0]);

        $current = $this->list()->assertOk()->json('items.0');
        $this->assertSame([false, [], [], null], [$current['can_reply'], $current['students'], $current['bound'], $current['draft']]);
        $this->reply($message, $card['draft'], $card['draft'], bound: $card['bound'])->assertStatus(422);
        $this->assertNull($message->fresh()->handled_as);
        Http::assertNothingSent();
    }

    public function test_nothing_goes_to_a_parent_who_is_no_longer_bound_or_took_the_message_back(): void
    {
        $gone = $this->message('我要退費', ParentMessageLog::erased());
        $this->reply($gone, '回覆', null)->assertStatus(409);
        $message = $this->message('我要退費');
        $this->child('合成乙丙', self::PARENT); // still bound, but to a child this message is not about
        StudentLineBinding::where('student_id', $this->child->id)->delete();
        $this->reply($message, '回覆', null)->assertStatus(422);

        $noToken = $this->message('我要退費', ['student_ids' => StudentLineBinding::pluck('student_id')->all()]);
        DB::table('Campus')->where('id', $this->campus->id)->update(['messaging_channel_token' => '']);
        $this->reply($noToken, '回覆', null)->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_a_message_taken_back_while_the_reply_is_on_its_way_keeps_no_text(): void
    {
        $message = $this->message('我要退費');
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function () use ($message) {
            LineParentMessage::query()->whereKey($message->id)->update(ParentMessageLog::erased());

            return Http::response([], 200);
        });
        $this->reply($message, '回覆', null)->assertOk();
        $this->assertSame([null, LineParentMessage::TYPED], [$message->fresh()->reply_body, $message->fresh()->handled_as]);
    }

    public function test_an_unsend_also_empties_the_reply(): void
    {
        $message = $this->message('我要退費');
        $this->reply($message, '回覆', null)->assertOk();
        app(ParentMessageLog::class)->forget(['type' => 'unsend', 'source' => ['type' => 'user', 'userId' => self::PARENT], 'unsend' => ['messageId' => $message->message_id]], (int) $this->campus->id);

        $row = $message->fresh();
        $this->assertSame([null, null], [$row->body, $row->reply_body]);
        $this->assertNotNull($row->handled_at);
    }

    public function test_before_the_columns_are_added_the_list_is_off_and_an_unsend_still_works(): void
    {
        $message = $this->message('我要退費');
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasColumn')->with('line_parent_messages', \Mockery::any())->andReturnFalse();
        Schema::swap($schema);

        $this->list()->assertOk()->assertJson(['enabled' => false]);
        $this->assertArrayNotHasKey('reply_body', ParentMessageLog::erased());
        app(ParentMessageLog::class)->forget(['type' => 'unsend', 'source' => ['type' => 'user', 'userId' => self::PARENT], 'unsend' => ['messageId' => $message->message_id]], (int) $this->campus->id);
        $this->assertNull($message->fresh()->body);
    }

    public function test_done_takes_it_off_the_list_and_sends_nothing(): void
    {
        $message = $this->message('謝謝老師');
        $this->close($message)->assertOk();
        $this->close($message)->assertStatus(409);
        $this->assertSame(LineParentMessage::CLOSED, $message->fresh()->handled_as);
        $this->list()->assertJson(['total' => 0]);
        Http::assertNothingSent();
    }

    public function test_only_this_campus_director_reaches_it_and_only_while_the_switch_is_on(): void
    {
        $message = $this->message('我要退費');
        $other = $this->campus();
        $this->switchOn($this->campus, $other);
        $elsewhere = $this->staff('A', $other);
        $this->list($elsewhere)->assertStatus(403);
        $this->reply($message, '回覆', null, $elsewhere)->assertStatus(403);
        $this->reply($message, '回覆', null, $elsewhere, $other)->assertStatus(404); // own campus, someone else's message
        $this->list($this->staff('T', $this->campus))->assertStatus(403);

        config(['feature_flags.values' => []]);
        $this->list()->assertOk()->assertExactJson(['enabled' => false, 'total' => 0, 'items' => []]);
        $this->reply($message, '回覆', null)->assertStatus(404);
        $this->postJson("/api/v1/parent-messages/{$message->id}/close", ['branch_id' => $this->campus->id], $this->director)->assertStatus(404);
        Http::assertNothingSent();
        $this->assertNull($message->fresh()->handled_at);
    }
}
