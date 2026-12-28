<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\LineParentMessage;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Line\ParentMessageLog;
use App\Services\Line\ParentMessageWeeks;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #6440 step 5: headquarters sees how many and what kind, never who. Every sentence and name here is made up. */
class ParentMessageWeeksTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/admin/parent-message-weeks';

    private int $campus;

    private int $other;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2027-01-07 18:30', 'Asia/Taipei')); // Thursday
        $this->campus = (int) CampusFactory::new()->create()->id;
        $this->other = (int) CampusFactory::new()->create()->id;
        $this->switchOn($this->campus);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function switchOn(int ...$campuses): void
    {
        config(['feature_flags.values' => collect($campuses)->mapWithKeys(fn (int $id): array => ["FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{$id}" => true])->all()]);
    }

    private function staff(string $type, string $name): string
    {
        $user = User::create(['LoginName' => uniqid('weeks-') . '@example.com', 'Name' => $name, 'PSW' => 'secret', 'type' => $type, 'phone' => '0900000001']);
        UserCampus::create(['CampusID' => $this->campus, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addYear()]);

        return $token;
    }

    /** @param array<string, mixed> $with */
    private function message(string $text, ?string $as = null, array $with = []): void
    {
        LineParentMessage::create($with + ['campus_id' => $this->campus, 'message_id' => 'm' . ++$this->sent, 'line_user_id' => null, 'student_ids' => [],
            'body' => $text, 'sent_at' => now(), 'handled_as' => $as, 'handled_at' => $as === null ? null : now()]);
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return $this->getJson(self::PATH, ['Authorization' => 'Bearer ' . $this->staff('S', '總部測試')])->assertOk()->json();
    }

    public function test_counts_each_week_by_what_was_asked_and_how_it_was_answered(): void
    {
        $this->message('請問課表', LineParentMessage::SENT);
        $this->message('還剩幾堂', LineParentMessage::EDITED);
        $this->message('我要退費', LineParentMessage::TYPED);
        $this->message('謝謝', LineParentMessage::CLOSED);
        $this->message('明天要請假');
        $this->message('想補課', LineParentMessage::SENDING); // LINE never said: not answered yet
        // The week turns at Monday 00:00 in Taipei.
        $this->message('請問課表', LineParentMessage::SENT, ['sent_at' => Carbon::parse('2027-01-04 00:00', 'Asia/Taipei')]);
        $this->message('請問課表', LineParentMessage::SENT, ['sent_at' => Carbon::parse('2027-01-03 23:59', 'Asia/Taipei')]);
        // Not counted: too old, taken back, a campus whose switch is off.
        $this->message('請問課表', null, ['sent_at' => Carbon::parse('2026-12-27 23:59', 'Asia/Taipei')]);
        $this->message('', null, ParentMessageLog::erased());
        $this->message('看不懂的別校句子', null, ['campus_id' => $this->other]);

        $body = $this->summary();
        $this->assertTrue($body['enabled']);
        [$now, $before] = $body['weeks'];
        $this->assertSame(['2027-01-04', 7], [$now['week_start'], $now['total']]);
        $this->assertSame(['schedule' => 2, 'attendance' => 0, 'balance' => 1, 'unpaid' => 0, 'leave' => 1, 'makeup' => 1, 'handoff' => 1, 'unclear' => 1], $now['asked']);
        $this->assertSame(['sent' => 2, 'edited' => 1, 'typed' => 1, 'closed' => 1, 'waiting' => 2], $now['answered']);
        $this->assertSame(['2026-12-28', 1, 1], [$before['week_start'], $before['total'], $before['asked']['schedule']]);
        $this->assertSame([['text' => '謝謝', 'count' => 1]], $body['unclear']);
    }

    public function test_lists_the_most_repeated_unclear_sentences_and_never_a_serious_one(): void
    {
        $this->switchOn($this->campus, $this->other);
        foreach (['冷氣會開嗎', '冷氣會開嗎？', ' 冷氣 會開嗎!! '] as $i => $text) {
            $this->message($text, null, ['campus_id' => $i === 0 ? $this->other : $this->campus]);
        }
        $this->message(str_repeat('停車場在哪裡', 30));
        foreach (range('a', 'k') as $letter) {
            $this->message("{$letter}{$letter} 停車");
        }
        $this->message('孩子在教室受傷了');
        $this->message('我要投訴');

        $unclear = $this->summary()['unclear'];
        $this->assertCount(10, $unclear);
        $this->assertSame(3, $unclear[0]['count']);
        $this->assertStringStartsWith('冷氣', $unclear[0]['text']);
        $this->assertLessThanOrEqual(60, max(array_map(fn (array $row): int => mb_strlen($row['text']), $unclear)));
        $this->assertDoesNotMatchRegularExpression('/受傷|投訴/u', (string) json_encode($unclear, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_long_sentence_is_cut_to_sixty_characters_in_any_script(): void
    {
        $exact = str_repeat('x', 60);
        foreach ([str_repeat('a', 75), str_repeat('停車ab', 20), $exact, str_repeat('停', 60) . '一', str_repeat('停', 60) . '二'] as $text) {
            $this->message($text);
        }
        $cut = str_repeat('停', 59) . '…'; // two different sentences stay two rows
        $this->assertSame([str_repeat('a', 59) . '…', mb_substr(str_repeat('停車ab', 20), 0, 59) . '…', $exact, $cut, $cut], array_column($this->summary()['unclear'], 'text'));
    }

    public function test_no_name_and_no_id_leaves_with_a_sentence(): void
    {
        StudentFactory::new()->create(['CampusID' => $this->campus, 'enable' => 1, 'name' => '王小明']);
        StudentFactory::new()->create(['CampusID' => $this->campus, 'enable' => 0, 'name' => 'Zoe Wu']);
        $this->staff('T', '林阿測');
        $parent = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        foreach (['王小明冷氣會冷嗎', '小明冷氣會冷嗎', 'zoe 冷氣會冷嗎', '阿測冷氣會冷嗎', '林老師冷氣會冷嗎', '你好我是陳大同的媽媽'] as $text) {
            $this->message($text, null, ['line_user_id' => $parent, 'student_ids' => [987654]]);
        }

        $body = $this->summary();
        $this->assertSame([
            ['text' => '〔姓名〕冷氣會冷嗎', 'count' => 4],
            ['text' => '〔姓名〕老師冷氣會冷嗎', 'count' => 1],
            ['text' => '你好我是〔姓名〕的媽媽', 'count' => 1],
        ], $body['unclear']);
        $this->assertStringNotContainsString($parent, (string) json_encode($body));
        $this->assertStringNotContainsString('987654', (string) json_encode($body));
        $this->assertSame(['enabled', 'weeks', 'unclear'], array_keys($body));
    }

    public function test_only_headquarters_and_nothing_while_every_campus_is_off_or_the_table_is_not_ready(): void
    {
        $this->message('冷氣會開嗎');
        foreach (['A' => '測試主任', 'T' => '測試老師'] as $type => $name) {
            $this->getJson(self::PATH, ['Authorization' => 'Bearer ' . $this->staff($type, $name)])->assertForbidden();
        }
        $this->flushHeaders()->getJson(self::PATH)->assertUnauthorized();

        $off = ['enabled' => false, 'weeks' => [], 'unclear' => []];
        $this->switchOn();
        $this->assertSame($off, $this->summary());

        $this->switchOn($this->campus);
        Schema::shouldReceive('hasColumn')->with('line_parent_messages', 'handled_as')->andReturnFalse();
        $this->assertSame($off, app(ParentMessageWeeks::class)->summary());
    }
}
