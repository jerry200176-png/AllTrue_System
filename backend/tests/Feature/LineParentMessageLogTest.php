<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Services\Line\ParentMessageLog;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #6440 step 1: a parent's LINE sentence is kept once, per campus switch, and nothing is ever sent back. */
class LineParentMessageLogTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'message-log-secret';

    private const SENT_AT = 1798250400; // 2026-12-26 02:00:00 UTC

    private Campus $campus;

    private string $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Carbon::setTestNow(Carbon::createFromTimestamp(self::SENT_AT)->addMinute());
        $this->campus = $this->campus();
        $this->parent = 'U' . str_repeat('a', 32);
        $this->switchOn($this->campus);
    }

    private function campus(): Campus
    {
        $campus = CampusFactory::new()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_secret' => self::SECRET, 'messaging_channel_token' => 'token']);

        return $campus;
    }

    private function switchOn(Campus $campus): void
    {
        config(['feature_flags.values' => ['FEATURE_LINE_PARENT_MESSAGES_CAMPUS_' . $campus->id => true]]);
    }

    private function child(Campus $campus, bool $verified = true): Student
    {
        $student = StudentFactory::new()->create(['CampusID' => $campus->id, 'enable' => 1]);
        StudentLineBinding::create([
            'student_id' => $student->id, 'line_user_id' => $this->parent, 'campus_id' => $campus->id,
            'bound_at' => now(), 'verified_at' => $verified ? now() : null,
        ]);

        return $student;
    }

    private function event(string $text, array $override = []): array
    {
        return array_replace_recursive([
            'type' => 'message',
            'webhookEventId' => '01EVENT0000000000000000001',
            'timestamp' => self::SENT_AT * 1000 + 123,
            'source' => ['type' => 'user', 'userId' => $this->parent],
            'message' => ['id' => '1001', 'type' => 'text', 'text' => $text],
            'replyToken' => 'reply-token',
        ], $override);
    }

    private function deliver(Campus $campus, array ...$events): void
    {
        $body = json_encode(['events' => $events]);
        $sig = base64_encode(hash_hmac('sha256', $body, self::SECRET, true));
        $this->call('POST', "/api/v1/line/webhook/{$campus->id}", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_LINE_SIGNATURE' => $sig], $body)
            ->assertOk();
    }

    public function test_a_bound_parents_sentence_is_kept_and_not_answered(): void
    {
        $first = $this->child($this->campus);
        $second = $this->child($this->campus);

        $this->deliver($this->campus, $this->event(" 請問明天幾點上課？😊 \n"));

        $row = LineParentMessage::sole();
        $this->assertSame((int) $this->campus->id, $row->campus_id);
        $this->assertSame([$first->id, $second->id], $row->student_ids);
        $this->assertSame('請問明天幾點上課？😊', $row->body);
        $this->assertSame($this->parent, $row->line_user_id);
        $this->assertSame(self::SENT_AT, $row->sent_at->getTimestamp());
        Http::assertNothingSent();
    }

    public function test_the_switch_is_off_by_default_and_per_campus(): void
    {
        $other = $this->campus();
        $this->deliver($other, $this->event('還剩幾堂'));
        config(['feature_flags.values' => []]);
        $this->deliver($this->campus, $this->event('還剩幾堂'));

        $this->assertSame(0, LineParentMessage::count());
        Http::assertNothingSent();
    }

    /** #6440: a parent is told how long messages are kept, and only by a campus that keeps them. */
    public function test_the_greeting_says_how_long_messages_are_kept_only_where_they_are(): void
    {
        $follow = ['type' => 'follow', 'source' => ['type' => 'user', 'userId' => $this->parent]];
        $notice = '您在這裡傳的文字訊息，分校會保存 90 天，之後自動刪除。';
        $sent = fn (int $at): string => json_encode(Http::recorded()[$at][0]->data(), JSON_UNESCAPED_UNICODE);

        $this->deliver($this->campus, $follow);
        $this->assertStringContainsString($notice, $sent(0));
        $this->child($this->campus);
        $this->deliver($this->campus, $follow); // 歡迎回來
        $this->assertStringContainsString('歡迎回來', $sent(1));
        $this->assertStringContainsString($notice, $sent(1));

        $this->deliver($this->campus(), $follow);
        $this->assertStringContainsString('請輸入「綁定', $sent(2));
        $this->assertStringNotContainsString('保存', $sent(2));
        Http::assertSentCount(3);
        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_a_redelivered_event_is_kept_once(): void
    {
        $event = $this->event('還剩幾堂');
        $this->deliver($this->campus, $event, $event);
        $this->deliver($this->campus, $event + ['deliveryContext' => ['isRedelivery' => true]]);
        $this->deliver($this->campus, $this->event('還剩幾堂', ['message' => ['id' => '1002']]));

        $this->assertSame(2, LineParentMessage::count());
    }

    public function test_children_of_another_campus_and_unverified_bindings_are_left_out(): void
    {
        $here = $this->child($this->campus);
        $this->child($this->campus());
        $this->child($this->campus, false);

        $this->deliver($this->campus, $this->event('這期繳了嗎'));

        $this->assertSame([$here->id], LineParentMessage::sole()->student_ids);
    }

    public function test_an_unbound_sender_is_kept_with_no_children_and_not_answered(): void
    {
        $this->deliver($this->campus, $this->event('請問有試聽嗎'));

        $this->assertSame([], LineParentMessage::sole()->student_ids);
        Http::assertNothingSent();
    }

    public function test_an_unbound_senders_row_points_to_nobody_and_a_bound_one_is_masked_too(): void
    {
        StudentFactory::new()->create(['CampusID' => $this->campus->id, 'name' => '測試生甲乙']);
        $text = '我是測試生甲乙的媽媽😊 電話0912-345-678 驗證碼 4829';
        $this->deliver($this->campus, $this->event($text));

        $row = LineParentMessage::sole();
        $this->assertSame([null, []], [$row->line_user_id, $row->student_ids]);
        $this->assertSame('我是〔姓名〕的媽媽😊 電話〔號碼〕 驗證碼 〔號碼〕', $row->body);

        $this->child($this->campus);
        $this->deliver($this->campus, $this->event($text, ['message' => ['id' => '1002']]));
        $this->assertSame('我是測試生甲乙的媽媽😊 電話〔號碼〕 驗證碼 〔號碼〕', LineParentMessage::where('message_id', '1002')->sole()->body);
    }

    public function test_the_switch_does_nothing_while_the_purge_is_not_scheduled(): void
    {
        $this->app->instance(\Illuminate\Contracts\Console\Kernel::class, new class($this->app, $this->app['events']) extends \App\Console\Kernel
        {
            protected function schedule(\Illuminate\Console\Scheduling\Schedule $schedule): void
            {
                $schedule->command('rfid:prune-pending')->daily();
            }
        });
        Log::spy();
        $this->deliver($this->campus, $this->event('還剩幾堂'), $this->unsend('1002'));

        $this->assertSame('1002', LineParentMessage::sole()->message_id);
        $this->assertOnlyTheIdIsLeft();
        Log::shouldHaveReceived('error')->with('line.parent_message.switch_refused', ['campus_id' => (int) $this->campus->id]);
    }

    public function test_the_webhook_still_answers_before_the_table_is_migrated(): void
    {
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasTable')->with('line_parent_messages')->andReturnFalse();
        Schema::swap($schema);
        DB::enableQueryLog();
        $this->deliver($this->campus, $this->event('還剩幾堂'), $this->unsend());
        config(['feature_flags.values' => []]);
        $this->deliver($this->campus, $this->event('還剩幾堂'), $this->unsend());

        $this->assertStringNotContainsString('line_parent_messages', json_encode(DB::getQueryLog()));
    }

    public function test_copied_binding_commands_are_answered_and_excluded_from_chat_history(): void
    {
        $this->deliver($this->campus,
            $this->event("\u{FEFF}\u{200B}　綁定 無此學生 0912345678　", ['message' => ['id' => 'z1']]),
            $this->event("\u{2060}綁定碼 ABCD1234EFGH5678\u{00a0}", ['message' => ['id' => 'z2']])
        );

        Http::assertSentCount(2);
        $this->assertSame(0, LineParentMessage::count());
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'line.reply.binding', 'outcome' => 'accepted']);
    }

    public function test_incomplete_command_gets_one_specific_hint_but_general_chat_stays_silent(): void
    {
        $this->deliver($this->campus, $this->event('綁定'), $this->event('謝謝老師', ['message' => ['id' => 'z3']]));
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['text'] ?? '', '各欄之間留一個空格'));
    }

    public function test_missing_reply_token_has_a_distinct_outcome_without_sending_or_persisting_the_command(): void
    {
        $this->deliver($this->campus, $this->event('綁定 未登記 0912345678', ['replyToken' => null]));
        Http::assertNothingSent();
        $this->assertSame(0, LineParentMessage::count());
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'line.reply.binding', 'outcome' => 'missing_reply']);
    }

    public function test_binding_commands_are_answered_as_before_and_never_kept(): void
    {
        $this->deliver(
            $this->campus,
            $this->event('綁定 不存在的人 0912345678', ['message' => ['id' => 'e1']]),
            $this->event('綁定王小明0912345678', ['message' => ['id' => 'e2']]),
            $this->event('綁定碼 ABCDEFGH12345678', ['message' => ['id' => 'e3']]),
        );

        $this->assertSame(0, LineParentMessage::count());
        Http::assertSentCount(3); // e1 and e3 get today's guidance; e2 (no spaces) now gets the format hint (#6828)
    }

    /** #6828: a parent who clearly tried to bind is never left without an answer, and the text is never kept. */
    public function test_a_bind_attempt_in_an_unreadable_format_gets_the_format_hint_and_is_not_kept(): void
    {
        $this->child($this->campus);
        $attempts = ['綁定王小明0912345678', '綁定：王小明 0912345678', '「綁定 王小明 0912345678」', '我要綁定 王小明 0912345678', '綁定 王小明 ０９１２３４５６７８ 謝謝'];
        foreach ($attempts as $i => $text) {
            $this->deliver($this->campus, $this->event($text, ['message' => ['id' => "n{$i}"], 'webhookEventId' => "01EVENT000000000000000N{$i}"]));
        }
        Http::assertSentCount(count($attempts));
        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['text'] ?? '', '各欄之間留一個空格'));
        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_ordinary_chat_that_mentions_binding_stays_silent(): void
    {
        $this->child($this->campus);
        foreach (['😊綁定好了，謝謝！', '「綁定好了嗎？」', '請問上次綁定好了嗎', '謝謝老師，已經綁定了', '明天 18:30 可以補課嗎 0912'] as $i => $text) {
            $this->deliver($this->campus, $this->event($text, ['message' => ['id' => "c{$i}"], 'webhookEventId' => "01EVENT000000000000000C{$i}"]));
        }
        Http::assertNothingSent();
        $this->assertSame(5, LineParentMessage::count());
    }

    public function test_wrong_length_codes_are_not_mistaken_for_quoted_codes(): void
    {
        $this->child($this->campus);
        foreach ([15, 17, 20] as $size) {
            $text = '綁定碼 ' . str_repeat('A', $size);
            $this->deliver($this->campus, $this->event($text, ['message' => ['id' => "bad{$size}"], 'webhookEventId' => "01BADCODE000000000000000{$size}"]));
        }
        Http::assertNothingSent();
        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_quoted_binding_code_is_never_kept_or_echoed(): void
    {
        $this->child($this->campus);
        $this->deliver($this->campus, $this->event('「綁定碼 ABCDEFGH12345678」'));
        $this->assertSame(0, LineParentMessage::count());
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request['messages'][0]['text'] ?? '', '綁定碼')
            && !str_contains(json_encode($request->data()), 'ABCDEFGH12345678'));
    }

    public function test_groups_stickers_and_images_are_not_kept(): void
    {
        $this->deliver(
            $this->campus,
            $this->event('老師群組的話', ['message' => ['id' => 'e1'], 'source' => ['type' => 'group', 'groupId' => 'C1']]),
            $this->event('貼圖上的字', ['message' => ['id' => 'e2', 'type' => 'sticker']]),
            $this->event('', ['message' => ['id' => 'e3', 'type' => 'image']]),
        );

        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_a_failed_write_still_answers_line_and_logs_no_message_text(): void
    {
        Log::spy();
        // Longer than the column: MySQL refuses the row, and its error text would contain the sentence.
        $this->deliver($this->campus, $this->event('只有家長知道的句子', ['message' => ['id' => str_repeat('x', 65)]]));

        $this->assertSame(0, LineParentMessage::count());
        Log::shouldHaveReceived('error')->once()
            ->withArgs(fn (string $message, array $context) => $message === 'line.parent_message.store_failed'
                && $context === ['campus_id' => (int) $this->campus->id, 'error_class' => \Illuminate\Database\QueryException::class]);
    }

    private function unsend(string $messageId = '1001'): array
    {
        return [
            'type' => 'unsend', 'webhookEventId' => 'unsend-' . $messageId, 'timestamp' => self::SENT_AT * 1000 + 30000,
            'source' => ['type' => 'user', 'userId' => $this->parent], 'unsend' => ['messageId' => $messageId],
        ];
    }

    private function assertOnlyTheIdIsLeft(): void
    {
        $row = LineParentMessage::sole();
        $this->assertSame([null, null, null], [$row->line_user_id, $row->student_ids, $row->body]);
        $this->assertNotNull($row->erased_at);
    }

    public function test_an_unsent_message_loses_its_text_and_a_redelivery_does_not_restore_it(): void
    {
        $this->child($this->campus);
        $this->deliver($this->campus, $this->event('傳錯了'), $this->unsend());
        $this->assertOnlyTheIdIsLeft();
        $this->deliver($this->campus, $this->event('傳錯了'));
        $this->assertOnlyTheIdIsLeft();
        Http::assertNothingSent();
    }

    public function test_a_redelivery_does_not_restore_a_deleted_students_message(): void
    {
        $student = $this->child($this->campus);
        $this->deliver($this->campus, $this->event('孩子的事'));
        $admin = \Database\Factories\UserFactory::new()->create(['type' => 'S']);
        $this->deleteJson("/api/v1/students/{$student->id}", [], ['X-User-Id' => (string) $admin->id])
            ->assertOk()->assertJsonPath('deleted.line_parent_messages', 1);

        $this->deliver($this->campus, $this->event('孩子的事'));
        $this->assertOnlyTheIdIsLeft();
    }

    public function test_an_unsend_that_arrives_before_its_message_still_wins(): void
    {
        $this->deliver($this->campus, $this->unsend());
        $this->deliver($this->campus, $this->event('傳錯了'));
        $this->assertOnlyTheIdIsLeft();
    }

    public function test_an_unsend_empties_a_kept_message_after_the_switch_is_turned_off(): void
    {
        $this->deliver($this->campus, $this->event('傳錯了'));
        config(['feature_flags.values' => []]);
        $this->deliver($this->campus, $this->unsend());
        $this->assertOnlyTheIdIsLeft();
    }

    public function test_an_unsend_received_while_the_switch_is_off_still_wins_after_it_is_turned_on(): void
    {
        $this->child($this->campus);
        config(['feature_flags.values' => []]);
        $this->deliver($this->campus, $this->unsend());
        $this->assertOnlyTheIdIsLeft();

        $this->switchOn($this->campus);
        $this->deliver($this->campus, $this->event('傳錯了'), $this->event('傳錯了'));
        $this->assertOnlyTheIdIsLeft();
    }

    public function test_a_student_deleted_while_the_message_is_being_stored_leaves_only_the_id(): void
    {
        $student = $this->child($this->campus);
        $deleted = false;
        // Runs the real deletion right after the webhook has read who the sender's children are.
        DB::listen(function ($query) use ($student, &$deleted): void {
            if (!$deleted && str_contains($query->sql, 'from `Student` where `id` in')) {
                $deleted = true;
                // Deletion belongs to a separate, authorized director request.
                // Never let the inbound webhook inherit that identity.
                $webhook = request();
                $director = \Illuminate\Http\Request::create('/api/v1/students/'.$student->id, 'DELETE');
                $director->attributes->set('auth_role', 'director');
                $director->attributes->set('auth_campus_ids', [(int) $this->campus->id]);
                app()->instance('request', $director);
                try {
                    $response = app(\App\Http\Controllers\StudentController::class)->destroy($director, $student);
                    $this->assertSame(200, $response->getStatusCode());
                } finally {
                    app()->instance('request', $webhook);
                }
            }
        });
        $this->deliver($this->campus, $this->event('孩子的事'));

        $this->assertTrue($deleted);
        $this->assertDatabaseMissing('Student', ['id' => $student->id]);
        $this->assertOnlyTheIdIsLeft();
    }

    public function test_the_children_are_locked_before_the_message_is_written(): void
    {
        $this->child($this->campus);
        DB::enableQueryLog();
        $this->deliver($this->campus, $this->event('還剩幾堂'));

        $sql = array_column(DB::getQueryLog(), 'query');
        $lock = array_key_first(array_filter($sql, fn ($q) => str_contains($q, '`Student`') && str_ends_with($q, 'for update')));
        $write = array_key_first(array_filter($sql, fn ($q) => str_starts_with($q, 'insert into `line_parent_messages`')));
        $this->assertNotNull($lock);
        $this->assertGreaterThan($lock, $write);
    }

    public function test_an_unsend_on_another_campus_leaves_this_campus_alone(): void
    {
        $other = $this->campus();
        config(['feature_flags.values' => ['FEATURE_LINE_PARENT_MESSAGES' => true]]);
        $this->deliver($this->campus, $this->event('這裡的訊息'));
        $this->deliver($other, $this->unsend());

        $this->assertSame('這裡的訊息', LineParentMessage::where('campus_id', $this->campus->id)->sole()->body);
    }

    public function test_a_redelivery_older_than_the_retention_is_not_kept_again(): void
    {
        Carbon::setTestNow(Carbon::createFromTimestamp(self::SENT_AT)->addDays(91));
        $this->deliver($this->campus, $this->event('三個月前的話'));

        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_numbers_and_mail_addresses_are_masked_before_storing(): void
    {
        $this->deliver($this->campus, $this->event('我的手機0912-345-678，改打０９１２３４５６７８'));
        $this->assertSame('我的手機〔號碼〕，改打〔號碼〕', LineParentMessage::sole()->body);

        foreach ([
            '電話 (02) 2345-6789 找我' => '電話 〔號碼〕 找我',
            '手機/0912-345-678' => '手機/〔號碼〕',
            '+886 912 345 678' => '〔號碼〕',
            '驗證碼 482913' => '驗證碼 〔號碼〕',
            '驗證碼是：4829，謝謝' => '驗證碼是：〔號碼〕，謝謝',
            '收到 482 913' => '收到 〔號碼〕',
            '4829' => '〔號碼〕',
            '打 2345-6789 找我' => '打 〔號碼〕 找我',
            '碼是 ABCDEFGH12345678 嗎' => '碼是 〔代碼〕 嗎',
            '寄到 parent@example.com 謝謝' => '寄到 〔信箱〕 謝謝',
            // What step 2 needs to understand the sentence stays.
            '12/28 19:00-20:30 請假' => '12/28 19:00-20:30 請假',
            '1/03 0900-1030 可以嗎' => '1/03 0900-1030 可以嗎',
            '2026-12-28 下午3點可以補課嗎' => '2026-12-28 下午3點可以補課嗎',
            '這期12000元繳了嗎' => '這期12000元繳了嗎',
        ] as $text => $kept) {
            $this->assertSame($kept, ParentMessageLog::mask($text));
        }
    }
}
