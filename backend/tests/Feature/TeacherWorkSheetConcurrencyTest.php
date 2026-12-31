<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

class TeacherWorkSheetConcurrencyTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    protected $connectionsToTransact = [];

    public function test_two_directors_saving_a_first_version_cannot_replace_each_other(): void
    {
        $campus = (int) Campus::factory()->create()->id;
        $make = function (string $type) use ($campus) {
            $user = User::create(['Name' => '合成人員', 'LoginName' => uniqid('sheet6831'), 'PSW' => 'unused',
                'type' => $type, 'MustChangePassword' => false]);
            UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Approved' => 1, 'Admin' => (int) ($type === 'D')]);
            return $user->id;
        };
        $first = $make('D');
        $second = $make('D');
        $scope = ['campus_id' => $campus, 'teacher_id' => $make('T'), 'year_month' => '2028-02'];
        $row = ['date' => '2028-02-11', 'start' => '08:00', 'end' => '12:30', 'reason' => '缺卡', 'note' => ''];
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $second, 'token' => $token, 'expires_at' => now()->addHour()]);
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        config(['database.connections.sheet6831' => alltrue_race_database_config(config('database.connections.mysql'))]);
        $other = DB::connection('sheet6831');
        $this->assertNotSame(DB::connection()->getPdo(), $other->getPdo());
        $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $saved = false;
        try {
            // Commit on the other connection after validation, just as our request tries to lock the employee.
            DB::connection()->beforeExecuting(function ($query) use (&$saved, $other, $scope, $first, $row): void {
                if ($saved || !str_contains($query, 'from '.DB::getQueryGrammar()->wrapTable('User').' as ') || !str_contains($query, 'for update')) {
                    return;
                }
                $saved = true;
                $this->assertGreaterThan(0, DB::transactionLevel());
                $other->transaction(function () use ($other, $scope, $first, $row) {
                    $other->table('User')->where('id', $scope['teacher_id'])->lockForUpdate()->first();
                    $other->table('teacher_work_sheets')->insert($scope + [
                        'version' => 1, 'saved_by' => $first, 'saved_at' => now(), 'entries' => json_encode([$row], JSON_THROW_ON_ERROR),
                    ]);
                });
            });
            $response = $this->withToken($token)->postJson('/api/v1/teacher-attendance/work-sheets',
                $scope + ['base_version' => 0, 'entries' => [['end' => '12:00'] + $row]]);
            $this->assertTrue($saved);
            $response->assertConflict()->assertJsonPath('latest_version', 1);
            $this->assertSame(1, $other->table('teacher_work_sheets')->where($scope)->count());
            $this->assertDatabaseHas('teacher_work_sheets', $scope + ['version' => 1, 'saved_by' => $first]);

            // In the other order, the second writer must not acquire the lock until the insert commits.
            $blocked = null;
            $compete = fn () => $other->transaction(fn () => (int) $other->table('User')
                ->where('id', $scope['teacher_id'])->lockForUpdate()->value('id'));
            DB::connection()->beforeExecuting(function ($sql) use (&$blocked, $compete): void {
                if ($blocked !== null || !str_starts_with(strtolower($sql), 'insert into '.DB::getQueryGrammar()->wrapTable('teacher_work_sheets'))) {
                    return;
                }
                try {
                    $compete();
                    $blocked = false;
                } catch (QueryException $e) {
                    $blocked = (int) ($e->errorInfo[1] ?? 0) === 1205;
                }
            });
            $this->withToken($token)->postJson('/api/v1/teacher-attendance/work-sheets',
                $scope + ['base_version' => 1, 'entries' => [['end' => '12:00'] + $row]])
                ->assertCreated()->assertJsonPath('sheet.version', 2);
            $this->assertTrue($blocked, 'A conflicting writer must wait until this revision is committed');
            $this->assertSame((int) $scope['teacher_id'], $compete(), 'Lock released after save');
            $this->assertSame(2, $other->table('teacher_work_sheets')->where($scope)->count());
        } finally {
            DB::purge('sheet6831');
            DB::table('UserCampus')->where('CampusID', $campus)->delete();
        }
    }
}
