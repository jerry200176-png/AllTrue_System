<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\TeacherSignIn;
use App\Models\TeacherSignInAdjustment;
use App\Models\TeacherSignInCorrectionRequest;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\TeacherAttendanceMonth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6558: a teacher asks for a punch correction; only a director's approval changes the time. CI only. */
class TeacherClockCorrectionRequestTest extends TestCase
{
    use RefreshDatabase;

    private const REQUESTS = '/api/v1/teacher-attendance/correction-requests';

    /** @return array{user:User,headers:array<string,string>} */
    private function account(string $type, int $campusId): array
    {
        static $n = 0; $n++;
        $user = User::create([
            'LoginName' => "tcc-{$n}@test.com", 'Name' => "測試{$n}", 'PSW' => 'secret',
            'type' => $type, 'phone' => '0911000001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);

        return ['user' => $user, 'headers' => ['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json']];
    }

    private function punch(array $teacher, int $campusId = 1, ?string $out = '2026-08-05 18:00:00'): TeacherSignIn
    {
        return TeacherSignIn::create([
            'TeacherID' => $teacher['user']->id, 'CampusID' => $campusId, 'MDT' => now()->toDateTimeString(),
            'SignInDT' => '2026-08-05 09:30:00', 'SignOutDT' => $out, 'Source' => 'manual', 'Status' => 'normal',
        ]);
    }

    private function ask(array $teacher, TeacherSignIn $punch, array $body = []): TestResponse
    {
        return $this->withHeaders($teacher['headers'])->postJson("/api/v1/teacher-attendance/{$punch->id}/correction-request", $body + [
            'requested_signin_dt' => '2026-08-05 09:00', 'requested_signout_dt' => '2026-08-05 18:30', 'reason' => '到了忘記按',
        ]);
    }

    private function decide(array $who, int $id, array $body): TestResponse
    {
        return $this->withHeaders($who['headers'])->postJson(self::REQUESTS . "/{$id}/decide", $body);
    }

    private function closeAugust(array $director): void
    {
        $this->withHeaders($director['headers'])
            ->postJson('/api/v1/teacher-attendance/month-close', ['year_month' => '2026-08', 'campus_id' => 1])->assertOk();
    }

    private function assertPunch(TeacherSignIn $punch, string $in, ?string $out): void
    {
        $fresh = $punch->fresh();
        $this->assertSame([$in, $out], [$fresh->SignInDT, $fresh->SignOutDT]);
    }

    public function test_teacher_asks_for_own_punch_and_nothing_changes_yet(): void
    {
        $teacher = $this->account('T', 1);
        $punch = $this->punch($teacher);

        $this->ask($teacher, $punch)->assertCreated()->assertJsonPath('status', 'pending');

        $this->assertDatabaseHas('teacher_signin_correction_requests', [
            'teacher_signin_id' => $punch->id, 'teacher_id' => $teacher['user']->id, 'campus_id' => 1, 'status' => 'pending',
            'original_signin_dt' => '2026-08-05 09:30:00', 'original_signout_dt' => '2026-08-05 18:00:00',
            'requested_signin_dt' => '2026-08-05 09:00:00', 'requested_signout_dt' => '2026-08-05 18:30:00', 'reason' => '到了忘記按',
        ]);
        $this->assertPunch($punch, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        $this->assertSame(0, TeacherSignInAdjustment::count());

        // A second one waits for the first to be decided.
        $this->ask($teacher, $punch)->assertStatus(409);
        $this->assertSame(1, TeacherSignInCorrectionRequest::count());
    }

    public function test_another_teachers_punch_is_refused(): void
    {
        $punch = $this->punch($this->account('T', 1));

        $this->ask($this->account('T', 1), $punch)->assertStatus(403);
        $this->assertSame(0, TeacherSignInCorrectionRequest::count());
    }

    public function test_bad_requests_are_422_and_write_nothing(): void
    {
        $teacher = $this->account('T', 1);
        $punch = $this->punch($teacher);

        foreach ([
            'sign-in on another day'   => ['requested_signin_dt' => '2026-08-04 09:00'],
            'sign-out on another day'  => ['requested_signout_dt' => '2026-08-06 09:00'],
            'sign-out before sign-in'  => ['requested_signout_dt' => '2026-08-05 08:00'],
            'sign-out left out'        => ['requested_signout_dt' => null],
            'reason too short'         => ['reason' => '忘'],
            'no sign-in'               => ['requested_signin_dt' => null],
        ] as $case => $body) {
            $this->assertSame(422, $this->ask($teacher, $punch, $body)->status(), $case);
        }
        $this->assertSame(0, TeacherSignInCorrectionRequest::count());
    }

    public function test_closed_month_refuses_a_request_and_keeps_an_approval_pending(): void
    {
        $teacher = $this->account('T', 1);
        $director = $this->account('A', 1);
        $punch = $this->punch($teacher);
        $other = $this->punch($teacher);
        $id = $this->ask($teacher, $punch)->assertCreated()->json('id');
        $this->closeAugust($director);

        $this->ask($teacher, $other)->assertStatus(423);
        $this->decide($director, $id, ['decision' => 'approve'])->assertStatus(423);

        $this->assertDatabaseHas('teacher_signin_correction_requests', ['id' => $id, 'status' => 'pending', 'decided_at' => null]);
        $this->assertPunch($punch, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        $this->withHeaders($teacher['headers'])->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')
            ->assertOk()->assertJsonPath('closed_campus_ids', [1]);
    }

    public function test_director_lists_only_own_campus_and_cannot_decide_another(): void
    {
        $teacher = $this->account('T', 1);
        $punch = $this->punch($teacher);
        $id = $this->ask($teacher, $punch)->assertCreated()->json('id');
        $own = $this->account('A', 1);
        $foreign = $this->account('A', 2);

        $this->withHeaders($own['headers'])->getJson(self::REQUESTS . '?campus_id=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.teacher_name', $teacher['user']->Name)
            ->assertJsonPath('data.0.date', '2026-08-05')
            ->assertJsonPath('data.0.sign_in_dt', '2026-08-05 09:30:00')
            ->assertJsonPath('data.0.requested_signin_dt', '2026-08-05 09:00:00')
            ->assertJsonPath('data.0.reason', '到了忘記按');

        $this->withHeaders($foreign['headers'])->getJson(self::REQUESTS)->assertOk()->assertExactJson(['data' => []]);
        $this->withHeaders($foreign['headers'])->getJson(self::REQUESTS . '?campus_id=1')->assertStatus(403);
        $this->decide($foreign, $id, ['decision' => 'approve'])->assertStatus(403)->assertExactJson(['message' => 'Forbidden']);
        $this->decide($foreign, $id, ['decision' => 'reject', 'note' => '不是這樣'])->assertStatus(403);

        $this->assertDatabaseHas('teacher_signin_correction_requests', ['id' => $id, 'status' => 'pending']);
        $this->assertPunch($punch, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
    }

    public function test_teacher_can_neither_list_nor_decide(): void
    {
        $teacher = $this->account('T', 1);
        $id = $this->ask($teacher, $this->punch($teacher))->assertCreated()->json('id');

        $this->withHeaders($teacher['headers'])->getJson(self::REQUESTS)->assertStatus(403);
        $this->decide($teacher, $id, ['decision' => 'approve'])->assertStatus(403);
        $this->assertDatabaseHas('teacher_signin_correction_requests', ['id' => $id, 'status' => 'pending']);
    }

    public function test_approve_changes_the_punch_through_one_audit_row_and_only_once(): void
    {
        $teacher = $this->account('T', 1);
        $director = $this->account('A', 1);
        $punch = $this->punch($teacher);
        $id = $this->ask($teacher, $punch)->assertCreated()->json('id');

        $this->decide($director, $id, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');

        $this->assertPunch($punch, '2026-08-05 09:00:00', '2026-08-05 18:30:00');
        $this->assertSame(1, TeacherSignInAdjustment::count());
        $adjustment = TeacherSignInAdjustment::first();
        $this->assertDatabaseHas('teacher_signin_adjustments', [
            'id' => $adjustment->id, 'teacher_signin_id' => $punch->id, 'adjusted_by_user_id' => $director['user']->id,
            'adjust_reason' => '老師申請更正：到了忘記按',
            'original_signin_dt' => '2026-08-05 09:30:00', 'original_signout_dt' => '2026-08-05 18:00:00',
            'new_signin_dt' => '2026-08-05 09:00:00', 'new_signout_dt' => '2026-08-05 18:30:00',
        ]);
        $this->assertDatabaseHas('teacher_signin_correction_requests', [
            'id' => $id, 'status' => 'approved', 'adjustment_id' => $adjustment->id, 'decided_by_user_id' => $director['user']->id,
        ]);

        $this->decide($director, $id, ['decision' => 'approve'])->assertStatus(409);
        $this->decide($director, $id, ['decision' => 'reject', 'note' => '改變主意'])->assertStatus(409);
        $this->assertSame(1, TeacherSignInAdjustment::count());
        $this->withHeaders($director['headers'])->getJson(self::REQUESTS)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_reject_needs_a_note_leaves_the_punch_and_shows_the_teacher_why(): void
    {
        $teacher = $this->account('T', 1);
        $director = $this->account('A', 1);
        $punch = $this->punch($teacher);
        $id = $this->ask($teacher, $punch)->assertCreated()->json('id');

        $this->decide($director, $id, ['decision' => 'reject'])->assertStatus(422);
        $this->decide($director, $id, ['decision' => 'reject', 'note' => '監視器看是九點半'])->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertPunch($punch, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        $this->assertSame(0, TeacherSignInAdjustment::count());
        $this->withHeaders($teacher['headers'])->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')->assertOk()
            ->assertJsonPath('correction_requests.0.teacher_signin_id', $punch->id)
            ->assertJsonPath('correction_requests.0.status', 'rejected')
            ->assertJsonPath('correction_requests.0.decision_note', '監視器看是九點半')
            ->assertJsonPath('closed_campus_ids', [])
            ->assertJsonPath('teachers.0.days.4.swipes.0', [
                'id' => $punch->id, 'campus_id' => 1, 'sign_in' => '09:30', 'sign_out' => '18:00', 'open' => false,
            ]);
        $this->assertArrayNotHasKey('correction_requests', $this->withHeaders($director['headers'])
            ->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')->assertOk()->json());

        // Rejected is not the end: the teacher can ask again.
        $this->ask($teacher, $punch)->assertCreated();
    }

    public function test_approving_after_the_punch_was_changed_is_refused(): void
    {
        $teacher = $this->account('T', 1);
        $director = $this->account('A', 1);
        $punch = $this->punch($teacher);
        $id = $this->ask($teacher, $punch)->assertCreated()->json('id');
        $this->withHeaders($director['headers'])->postJson("/api/v1/teacher-attendance/{$punch->id}/adjust", [
            'new_signin_dt' => '2026-08-05 09:10:00', 'new_signout_dt' => '2026-08-05 18:00:00', 'adjust_reason' => '主任先改了',
        ])->assertOk();

        $this->decide($director, $id, ['decision' => 'approve'])->assertStatus(409);

        $this->assertPunch($punch, '2026-08-05 09:10:00', '2026-08-05 18:00:00');
        $this->assertDatabaseHas('teacher_signin_correction_requests', ['id' => $id, 'status' => 'pending']);
    }

    public function test_asked_while_at_work_keeps_the_real_sign_out_but_not_one_the_system_filled_in(): void
    {
        $teacher = $this->account('T', 1);
        $director = $this->account('A', 1);

        $punch = $this->punch($teacher, 1, null);
        $id = $this->ask($teacher, $punch, ['requested_signout_dt' => null])->assertCreated()->json('id');
        DB::table('TeacherSingIn')->where('id', $punch->id)->update(['SignOutDT' => '2026-08-05 18:05:00']);
        $this->decide($director, $id, ['decision' => 'approve'])->assertOk();
        $this->assertPunch($punch, '2026-08-05 09:00:00', '2026-08-05 18:05:00');

        $forgot = $this->punch($teacher, 1, null);
        $id = $this->ask($teacher, $forgot, ['requested_signout_dt' => null])->assertCreated()->json('id');
        DB::table('TeacherSingIn')->where('id', $forgot->id)
            ->update(['SignOutDT' => '2026-08-05 23:59:00', 'Memo' => TeacherAttendanceMonth::AUTO_CLOSE_MEMO]);
        $this->decide($director, $id, ['decision' => 'approve'])->assertStatus(409);
        $this->assertPunch($forgot, '2026-08-05 09:30:00', '2026-08-05 23:59:00');
    }
}
