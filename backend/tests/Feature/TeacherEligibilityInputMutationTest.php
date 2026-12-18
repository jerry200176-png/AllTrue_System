<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeacherEligibilityInputMutationTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_holiday_leave_event_writes_are_gone_and_old_rows_stay_read_only(): void
    {
        $token = $this->createDirectorToken([1], 'elig-director@test.com');
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $id = (int) DB::table('teacher_payroll_events')->insertGetId([
            'branch_id' => 1, 'event_date' => '2026-06-30', 'event_type' => 'holiday', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $body = ['branch_id' => 1, 'event_date' => '2026-08-31', 'event_type' => 'holiday'];
        $this->withHeaders($headers)->postJson('/api/v1/finance/teacher-eligibility/events', $body)->assertStatus(404);
        $this->withHeaders($headers)->putJson("/api/v1/finance/teacher-eligibility/events/{$id}", $body)->assertStatus(404);
        $this->withHeaders($headers)->postJson("/api/v1/finance/teacher-eligibility/events/{$id}/approve")->assertStatus(404);
        $this->withHeaders($headers)->postJson("/api/v1/finance/teacher-eligibility/events/{$id}/withdraw")->assertStatus(404);

        $this->assertDatabaseHas('teacher_payroll_events', ['id' => $id, 'event_date' => '2026-06-30', 'status' => 'pending', 'approved_by' => null]);
        $this->withHeaders($headers)->getJson('/api/v1/finance/teacher-eligibility/inputs?start=2026-06-01&end=2026-06-30')
            ->assertOk()->assertJsonPath('events.0.id', $id);
    }

    /** @param  array<int>  $campusIds */
    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName, 'Name' => '主任測試', 'PSW' => 'secret', 'type' => 'A',
            'phone' => '0912345678', 'MustChangePassword' => false,
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['CampusID' => $cid, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
