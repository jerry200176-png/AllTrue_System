<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\LineParentMessage;
use App\Models\Student;
use App\Models\StudentLineBinding;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** #6440 step 1: a parent's LINE sentence is kept once, per campus switch, and nothing is ever sent back. */
class LineParentMessageLogTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'message-log-secret';

    private Campus $campus;

    private string $parent;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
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
            'timestamp' => 1798250400123, // 2026-12-26 02:00:00.123 UTC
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
        $this->assertSame(1798250400, $row->sent_at->getTimestamp());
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

    public function test_a_redelivered_event_is_kept_once(): void
    {
        $event = $this->event('還剩幾堂');
        $this->deliver($this->campus, $event, $event);
        $this->deliver($this->campus, $event + ['deliveryContext' => ['isRedelivery' => true]]);
        $this->deliver($this->campus, $this->event('還剩幾堂', ['webhookEventId' => '01EVENT0000000000000000002']));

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

    public function test_binding_commands_are_answered_as_before_and_never_kept(): void
    {
        $this->deliver(
            $this->campus,
            $this->event('綁定 不存在的人 0912345678', ['webhookEventId' => 'e1']),
            $this->event('綁定王小明0912345678', ['webhookEventId' => 'e2']),
            $this->event('綁定碼 ABCDEFGH12345678', ['webhookEventId' => 'e3']),
        );

        $this->assertSame(0, LineParentMessage::count());
        Http::assertSentCount(2); // e1 and e3 get today's guidance; e2 never matched a command
    }

    public function test_groups_stickers_and_images_are_not_kept(): void
    {
        $this->deliver(
            $this->campus,
            $this->event('老師群組的話', ['webhookEventId' => 'e1', 'source' => ['type' => 'group', 'groupId' => 'C1']]),
            $this->event('貼圖上的字', ['webhookEventId' => 'e2', 'message' => ['type' => 'sticker']]),
            $this->event('', ['webhookEventId' => 'e3', 'message' => ['type' => 'image']]),
        );

        $this->assertSame(0, LineParentMessage::count());
    }

    public function test_a_failed_write_still_answers_line_and_logs_no_message_text(): void
    {
        Log::spy();
        // Longer than the column: MySQL refuses the row, and its error text would contain the sentence.
        $this->deliver($this->campus, $this->event('只有家長知道的句子', ['webhookEventId' => str_repeat('x', 65)]));

        $this->assertSame(0, LineParentMessage::count());
        Log::shouldHaveReceived('error')->once()
            ->withArgs(fn (string $message, array $context) => $message === 'line.parent_message.store_failed'
                && $context === ['campus_id' => (int) $this->campus->id, 'error_class' => \Illuminate\Database\QueryException::class]);
    }
}
