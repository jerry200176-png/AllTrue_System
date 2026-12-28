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
        $this->assertSame([['topic' => '打招呼、道謝', 'count' => 1]], $body['unclear']);
    }

    public function test_says_what_unclear_sentences_were_about_most_frequent_first(): void
    {
        $this->switchOn($this->campus, $this->other);
        $this->message('可以停車嗎', null, ['campus_id' => $this->other]);
        foreach (['附近好停車嗎', '可以試聽嗎', '今天天氣真好', '門口能停車嗎', '外面在下雨', '孩子在教室受傷了'] as $text) {
            $this->message($text);
        }
        $this->assertSame([
            ['topic' => '接送、停車', 'count' => 3], ['topic' => '其他', 'count' => 2], ['topic' => '試聽、報名', 'count' => 1],
        ], $this->summary()['unclear']);
    }

    /** Health, address, a name of another campus, a nickname, one message only: no rule can know them all, so no text leaves at all. */
    public function test_no_part_of_a_sentence_and_no_id_leaves(): void
    {
        StudentFactory::new()->create(['CampusID' => $this->campus, 'enable' => 1, 'name' => '王小明']);
        StudentFactory::new()->create(['CampusID' => $this->other, 'enable' => 1, 'name' => '陳大同']);
        $parent = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        $private = ['孩子有躁鬱症', '孩子在吃抗癌藥', '孩子有思覺失調症', '我家住測試路三段九號', '陳大同也在你們那邊', '小安安今天很乖', '王小明考試前躁鬱症發作'];
        foreach ($private as $text) {
            $this->message($text, null, ['line_user_id' => $parent, 'student_ids' => [987654]]);
        }

        $body = $this->summary();
        $this->assertSame(7, $body['weeks'][0]['asked']['unclear']);
        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
        foreach ([...$private, '躁鬱', '抗癌', '思覺', '測試路', '大同', '小明', '安安', $parent, '987654'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        $this->assertSame(['enabled', 'weeks', 'unclear'], array_keys($body));
        $this->assertSame([['topic' => '其他', 'count' => 6], ['topic' => '考試、成績', 'count' => 1]], $body['unclear']);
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
