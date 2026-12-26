<?php

namespace Tests\Feature;

use App\Models\Guardian;
use App\Models\LineParentMessage;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Line\ParentLinePush;
use App\Services\Line\ParentMessageInbox;
use App\Services\Line\ParentMessageLog;
use App\Services\ParentBinding\LineSubjectAccessLock;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** MySQL commit order at the final transport boundary. No real LINE requests. */
class ParentReplyRaceTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;

    protected array $connectionsToTransact = [];
    private const PEER = 'reply_other';
    private const PARENT = 'Ueeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
    private LineParentMessage $message;
    private int $actor = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        config(['database.connections.'.self::PEER => alltrue_race_database_config(config('database.connections.mysql'))]);
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection(self::PEER)->getPdo());
        DB::connection(self::PEER)->statement('SET SESSION innodb_lock_wait_timeout = 1');
        Http::preventStrayRequests();
        $campus = CampusFactory::new()->create();
        config(['feature_flags.values' => ["FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{$campus->id}" => true],
            'perfflags.multi_guardian_enabled' => true]);
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'synthetic']);
        $this->actor = (int) User::create(['LoginName' => uniqid('send-').'@example.test', 'Name' => '合成主任',
            'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000'])->id;
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $this->actor, 'Admin' => 1, 'Approved' => 1]);
        $guardian = Guardian::create(['line_user_id' => self::PARENT]);
        $ids = [];
        foreach (['合成甲', '合成乙'] as $name) {
            $student = StudentFactory::new()->create(['name' => $name, 'CampusID' => $campus->id, 'enable' => 1]);
            $ids[] = $student->id;
            $base = ['student_id' => $student->id, 'campus_id' => $campus->id];
            StudentLineBinding::create($base + ['line_user_id' => self::PARENT, 'bound_at' => now(), 'verified_at' => now()]);
            StudentGuardian::create($base + ['guardian_id' => $guardian->id, 'role' => 'guardian', 'source' => 'staff', 'status' => 'active']);
        }
        $this->message = LineParentMessage::create(['campus_id' => $campus->id, 'message_id' => uniqid('q-'),
            'line_user_id' => self::PARENT, 'student_ids' => $ids, 'body' => '我要退費', 'sent_at' => now()]);
        $this->assertSame($ids, app(ParentMessageLog::class)->stillBound($this->message));
    }

    protected function tearDown(): void
    {
        try {
            DB::purge(self::PEER);
            if ($this->actor) DB::table('UserCampus')->where('UserID', $this->actor)->delete();
        } finally {
            parent::tearDown();
        }
    }

    private function send(): void
    {
        app(ParentMessageInbox::class)->reply($this->message, '合成說明', null, $this->message->student_ids, $this->actor);
    }

    public static function decisions(): array
    {
        return [['guardian'], ['unsend'], ['close'], ['student'], ['campus']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('decisions')]
    public function test_a_peer_decision_before_dispatch_wins(string $kind): void
    {
        Http::fake();
        $peer = DB::connection(self::PEER);
        $id = $this->message->id;
        $child = $this->message->student_ids[1];
        $this->mock(ParentLinePush::class)->shouldReceive('deliver')->once()->andReturnUsing(function ($to, $student, $campus, $type, callable $send) use ($peer, $kind, $id, $child): int {
            $this->assertSame(LineParentMessage::PREPARING, $peer->table('line_parent_messages')->where('id', $id)->value('handled_as'));
            $this->assertSame(1, match ($kind) {
                'guardian' => $peer->table('student_guardians')->where('student_id', $child)->update(['status' => 'revoked', 'revoked_at' => now()]),
                'unsend' => $peer->table('line_parent_messages')->where('id', $id)->update(ParentMessageLog::erased()),
                'close' => $peer->table('line_parent_messages')->where('id', $id)->update(['handled_as' => 'closed']),
                'student' => $peer->table('Student')->where('id', $child)->update(['enable' => 0]),
                'campus' => $peer->table('Campus')->where('id', $campus)->update(['messaging_channel_token' => '']),
            });
            return (int) $send($to->first());
        });
        try {
            $this->send();
            $this->fail('No provider call was authorized');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        Http::assertNothingSent();
        $row = $this->message->fresh();
        $this->assertNull($row->reply_body);
        $this->assertSame($kind === 'close' ? 'closed' : null, $row->handled_as);
    }

    public function test_a_rollbackable_outer_transaction_cannot_start_a_send(): void
    {
        Http::fake();
        try {
            DB::transaction(fn () => $this->send());
            $this->fail('An outer transaction cannot own a synchronous dispatch');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('outside a transaction', $e->getMessage());
        }
        Http::assertNothingSent();
        $this->assertNull($this->message->fresh()->handled_at);
    }

    public function test_the_dispatch_is_already_committed_and_unlocked_when_line_receives_it(): void
    {
        $seen = [];
        Http::fake(function () use (&$seen) {
            $peer = DB::connection(self::PEER);
            $query = fn () => $peer->table('line_parent_messages')->where('id', $this->message->id);
            $seen = [$query()->value('handled_as'), DB::transactionLevel(),
                (int) $peer->selectOne('SELECT IS_FREE_LOCK(?) AS free', [LineSubjectAccessLock::lockName(self::PARENT)])->free,
                $query()->update(ParentMessageLog::erased())];
            return Http::response([], 200);
        });
        $this->send();
        Http::assertSentCount(1);
        $this->assertSame([LineParentMessage::SENDING, 0, 1, 1], $seen);
        $row = $this->message->fresh();
        $this->assertSame([null, null, LineParentMessage::TYPED], [$row->reply_body, $row->body, $row->handled_as]);
    }
}
