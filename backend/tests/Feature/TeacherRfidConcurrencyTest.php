<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** #6830. An absent card has no UserCampus row of its own to lock. Use independent committed connections. */
class TeacherRfidConcurrencyTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    private const OTHER = 'concurrent_claim_6830';

    protected function tearDown(): void
    {
        DB::purge(self::OTHER);
        parent::tearDown();
    }

    private function account(string $type, int $campus): User
    {
        $user = User::create(['Name' => '合成帳號', 'LoginName' => uniqid('rfid6830') . '@example.com',
            'PSW' => 'unused', 'type' => $type, 'status' => 'active', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'D' ? 1 : 0, 'Approved' => 1]);

        return $user;
    }

    public function test_status_and_card_saves_wait_for_the_campus_lock_and_leave_no_partial_update(): void
    {
        $campus = (int) Campus::factory()->create()->id;
        $director = $this->account('D', $campus);
        $teacher = $this->account('T', $campus);
        $token = bin2hex(random_bytes(20));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addHour()]);
        config(['database.connections.' . self::OTHER => config('database.connections.' . config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $other->beginTransaction();
        $other->table('Campus')->where('id', $campus)->lockForUpdate()->first();
        $timeout = (int) DB::selectOne('select @@session.innodb_lock_wait_timeout as seconds')->seconds;
        try {
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach ([['rfid' => 'WAIT'], ['status' => 'suspended']] as $change) {
                $this->withToken($token)->putJson("/api/v1/profiles/{$teacher->id}", $change + ['name' => '不應儲存'])->assertConflict();
            }
        } finally {
            $other->rollBack();
            DB::statement('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
        $this->assertSame('合成帳號', $teacher->fresh()->Name);
        $this->assertSame('active', $teacher->fresh()->status);
        $this->assertDatabaseHas('UserCampus', ['UserID' => $teacher->id, 'CampusID' => $campus, 'RFID' => null]);
        $this->withToken($token)->putJson("/api/v1/profiles/{$teacher->id}", ['rfid' => 'WAIT'])->assertOk();
    }

    public function test_a_simultaneous_first_claim_wins_and_the_waiting_save_preserves_both_profiles(): void
    {
        $campus = (int) Campus::factory()->create()->id;
        $director = $this->account('D', $campus);
        $first = $this->account('T', $campus);
        $second = $this->account('T', $campus);
        $token = bin2hex(random_bytes(20));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addHour()]);
        config(['database.connections.' . self::OTHER => config('database.connections.' . config('database.default'))]);
        $other = DB::connection(self::OTHER);
        $this->assertNotSame(DB::connection()->getPdo(), $other->getPdo());

        // Finish the competing claim just as this request reaches the campus lock.
        $claimed = false;
        DB::connection()->beforeExecuting(function ($query) use (&$claimed, $other, $campus, $first): void {
            if (!$claimed && str_contains($query, '`Campus`') && str_contains($query, 'for update')) {
                $this->assertGreaterThan(0, DB::transactionLevel());
                $claimed = true;
                $other->transaction(function () use ($other, $campus, $first): void {
                    $other->table('Campus')->where('id', $campus)->lockForUpdate()->first();
                    $other->table('UserCampus')->where('UserID', $first->id)->where('CampusID', $campus)->update(['RFID' => 'FIRST']);
                });
            }
        });
        $response = $this->withToken($token)->putJson("/api/v1/profiles/{$second->id}", [
            'rfid_by_branch' => [$campus => 'FIRST'], 'name' => '不應儲存',
        ]);
        $this->assertTrue($claimed);
        $response->assertStatus(422);
        $this->assertSame('合成帳號', $second->fresh()->Name);
        $this->assertDatabaseHas('UserCampus', ['UserID' => $first->id, 'CampusID' => $campus, 'RFID' => 'FIRST']);
        $this->assertDatabaseHas('UserCampus', ['UserID' => $second->id, 'CampusID' => $campus, 'RFID' => null]);
    }
}
