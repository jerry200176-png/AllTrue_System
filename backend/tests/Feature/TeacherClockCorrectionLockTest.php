<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\TeacherSignIn;
use App\Models\TeacherSignInAdjustment;
use App\Models\TeacherSignInCorrectionRequest;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/**
 * #6558 on two real, independently committed connections: month close, reopen and every change of a punch time in one
 * campus take turns on the Campus row, and the month is checked after the turn is taken. CI only.
 */
class TeacherClockCorrectionLockTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private const OTHER = 'other_director_6558';

    private int $campusId;
    private int $requestId;
    private TeacherSignIn $punch;
    private array $teacher; // request headers
    private array $director;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.' . self::OTHER => config('database.connections.' . config('database.default'))]);
        DB::purge(self::OTHER);

        $this->campusId = (int) Campus::factory()->create(['name' => 'lock-6558'])->id;
        [$teacherId, $this->teacher] = $this->account('T');
        [, $this->director] = $this->account('A');
        $this->punch = TeacherSignIn::create([
            'TeacherID' => $teacherId, 'CampusID' => $this->campusId, 'MDT' => now()->toDateTimeString(),
            'SignInDT' => '2026-08-05 09:30:00', 'SignOutDT' => '2026-08-05 18:00:00', 'Source' => 'manual', 'Status' => 'normal',
        ]);
        $this->requestId = (int) $this->send('ask')->assertCreated()->json('id');
    }

    protected function tearDown(): void
    {
        DB::purge(self::OTHER); // closing the connection drops its open transaction
        DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        parent::tearDown();
    }

    /** @return array{0:int,1:array<string,string>} */
    private function account(string $type): array
    {
        $user = User::create([
            'LoginName' => "lock-6558-{$type}@test.com", 'Name' => "鎖{$type}", 'PSW' => 'secret',
            'type' => $type, 'phone' => '0911000001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $this->campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);

        return [(int) $user->id, ['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json']];
    }

    private function send(string $action, array $override = []): TestResponse
    {
        $base = '/api/v1/teacher-attendance';
        $month = ['year_month' => '2026-08', 'campus_id' => $this->campusId];
        [$who, $url, $body] = match ($action) {
            'ask' => [$this->teacher, "{$base}/{$this->punch->id}/correction-request", [
                'requested_signin_dt' => '2026-08-05 09:00', 'requested_signout_dt' => '2026-08-05 18:30', 'reason' => '到了忘記按',
            ]],
            'approve' => [$this->director, "{$base}/correction-requests/{$this->requestId}/decide", ['campus_id' => $this->campusId, 'decision' => 'approve']],
            'adjust' => [$this->director, "{$base}/{$this->punch->id}/adjust", [
                'new_signin_dt' => '2026-08-05 09:10:00', 'new_signout_dt' => '2026-08-05 18:00:00', 'adjust_reason' => '忘記刷卡',
            ]],
            'close' => [$this->director, "{$base}/month-close", $month],
            'reopen' => [$this->director, "{$base}/month-reopen", $month + ['reason' => '還要補登']],
        };

        return $this->withHeaders($who)->postJson($url, $override + $body);
    }

    private function closeRow(): array
    {
        return ['campus_id' => $this->campusId, 'year_month' => '2026-08', 'closed_by_user_id' => 1, 'closed_at' => '2026-09-01 10:00:00'];
    }

    private function assertNothingChanged(): void
    {
        $punch = $this->punch->fresh();
        $this->assertSame(['2026-08-05 09:30:00', '2026-08-05 18:00:00'], [$punch->SignInDT, $punch->SignOutDT]);
        $this->assertSame(0, TeacherSignInAdjustment::where('teacher_signin_id', $punch->id)->count());
        $this->assertSame(['pending'], TeacherSignInCorrectionRequest::where('teacher_signin_id', $punch->id)->pluck('status')->all());
    }

    public function test_every_path_waits_while_another_director_holds_the_campus(): void
    {
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->table('Campus')->where('id', $this->campusId)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        foreach (['ask', 'approve', 'adjust', 'close', 'reopen'] as $action) {
            $blocked = $this->send($action);
            $this->assertSame(500, $blocked->status(), $action);
            $this->assertStringContainsString('Lock wait timeout', (string) $blocked->exception?->getMessage(), $action);
        }
        $other->rollBack();
        $this->assertNothingChanged();
        $this->assertSame(0, DB::table('teacher_attendance_month_closes')->where('campus_id', $this->campusId)->count());
    }

    /** With an offset, 00:30 on 1 August can be 22:30 on 31 July here: checked as an open month, stored in a closed one. */
    public function test_a_directors_adjust_takes_local_times_only(): void
    {
        DB::table('teacher_attendance_month_closes')->insert(['year_month' => '2026-07'] + $this->closeRow());

        $this->send('adjust', ['new_signin_dt' => '2026-08-01T00:30:00+10:00'])->assertStatus(422)->assertJsonValidationErrors('new_signin_dt');
        $this->send('adjust', ['new_signout_dt' => '2026-08-05T20:00:00+10:00'])->assertStatus(422)->assertJsonValidationErrors('new_signout_dt');
        $this->send('adjust', ['new_signin_dt' => '2026-07-31 22:30'])->assertStatus(423);
        $this->assertNothingChanged();

        // What the dialog sends: minutes only, and no sign-out when there is none.
        $this->send('adjust', ['new_signin_dt' => '2026-08-05 09:10', 'new_signout_dt' => null])->assertOk();
    }

    /** The close commits after the transaction began and before it gets the lock: a check before the lock, or on an older snapshot, would miss it. */
    public function test_a_close_committed_while_it_waits_is_seen(): void
    {
        $closed = true;
        DB::connection()->beforeExecuting(function ($query) use (&$closed): void {
            if (! $closed && str_contains($query, '`Campus`') && str_contains($query, 'for update')) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $closed = true;
                DB::connection(self::OTHER)->table('teacher_attendance_month_closes')->insert($this->closeRow());
            }
        });
        $closes = fn () => DB::table('teacher_attendance_month_closes')->where('campus_id', $this->campusId);

        foreach (['ask' => 423, 'approve' => 423, 'adjust' => 423, 'close' => 409] as $action => $status) {
            $closes()->delete();
            $closed = false;
            $this->assertSame($status, $this->send($action)->status(), $action);
            $this->assertTrue($closed, $action);
            $this->assertNothingChanged();
            $this->assertSame(1, $closes()->count(), $action);
        }
        $this->withHeaders($this->teacher)->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')
            ->assertOk()->assertJsonPath('closed_campus_ids', [$this->campusId]);
    }
}
