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
        config(['database.connections.sheet6831' => config('database.connections.'.config('database.default'))]);
        $other = DB::connection('sheet6831');
        $this->assertNotSame(DB::connection()->getPdo(), $other->getPdo());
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
        } finally {
            DB::purge('sheet6831');
            DB::table('UserCampus')->where('CampusID', $campus)->delete();
        }
    }
}
