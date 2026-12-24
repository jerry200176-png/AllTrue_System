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

    private array $teacher, $director;
    private TeacherSignIn $punch;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->teacher, $this->director] = [$this->account('T', 1), $this->account('A', 1)];
        $this->punch = TeacherSignIn::create([
            'TeacherID' => $this->teacher['user']->id, 'CampusID' => 1, 'MDT' => now()->toDateTimeString(),
            'SignInDT' => '2026-08-05 09:30:00', 'SignOutDT' => '2026-08-05 18:00:00', 'Source' => 'manual', 'Status' => 'normal',
        ]);
    }

    /** @return array{user:User,headers:array<string,string>} */
    private function account(string $type, int $campusId): array
    {
        static $n = 0; $n++;
        $user = User::create(['LoginName' => "tcc-{$n}@test.com", 'Name' => "測試{$n}", 'PSW' => 'secret',
            'type' => $type, 'phone' => '0911000001', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);

        return ['user' => $user, 'headers' => ['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json']];
    }

    private function ask(array $teacher, TeacherSignIn $punch, array $body = []): TestResponse
    {
        return $this->withHeaders($teacher['headers'])->postJson("/api/v1/teacher-attendance/{$punch->id}/correction-request", $body + [
            'requested_signin_dt' => '2026-08-05 09:00', 'requested_signout_dt' => '2026-08-05 18:30', 'reason' => '到了忘記按',
        ]);
    }

    private function decide(array $who, int $id, array $body): TestResponse
    {
        return $this->withHeaders($who['headers'])->postJson(self::REQUESTS . "/{$id}/decide", $body + ['campus_id' => 1]);
    }

    private function assertUntouched(TeacherSignIn $punch, int $requestId, string $in, ?string $out): void
    {
        $this->assertPunch($punch, $in, $out);
        $this->assertSame(0, TeacherSignInAdjustment::where('teacher_signin_id', $punch->id)->count());
        $this->assertDatabaseHas('teacher_signin_correction_requests', ['id' => $requestId, 'status' => 'pending', 'decided_at' => null]);
    }

    private function assertPunch(TeacherSignIn $punch, string $in, ?string $out): void
    {
        $this->assertSame([$in, $out], array_values($punch->fresh()->only(['SignInDT', 'SignOutDT'])));
    }

    public function test_teacher_asks_for_own_punch_only_and_nothing_changes_yet(): void
    {
        $this->ask($this->account('T', 1), $this->punch)->assertStatus(403);
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->assertJsonPath('status', 'pending')->json('id');

        $this->assertDatabaseHas('teacher_signin_correction_requests', [
            'teacher_signin_id' => $this->punch->id, 'teacher_id' => $this->teacher['user']->id, 'campus_id' => 1, 'status' => 'pending',
            'original_signin_dt' => '2026-08-05 09:30:00', 'original_signout_dt' => '2026-08-05 18:00:00',
            'requested_signin_dt' => '2026-08-05 09:00:00', 'requested_signout_dt' => '2026-08-05 18:30:00', 'reason' => '到了忘記按',
        ]);
        $this->assertUntouched($this->punch, $id, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        $this->ask($this->teacher, $this->punch)->assertStatus(409); // one waiting request per punch
        $this->assertSame(1, TeacherSignInCorrectionRequest::count());
    }

    public function test_bad_requests_are_422_and_write_nothing(): void
    {
        foreach ([
            'sign-in on another day'   => ['requested_signin_dt' => '2026-08-04 09:00'],
            'sign-out on another day'  => ['requested_signout_dt' => '2026-08-06 09:00'],
            'sign-out left out'        => ['requested_signout_dt' => null],
            'sign-out equals sign-in'  => ['requested_signout_dt' => '2026-08-05 09:00'],
            'time with an offset'      => ['requested_signin_dt' => '2026-08-05T09:00:00+08:00', 'requested_signout_dt' => '2026-08-05T18:30:00-05:00'],
            'reason too short'         => ['reason' => '忘'],
            'no sign-in'               => ['requested_signin_dt' => null],
        ] as $case => $body) {
            $this->assertSame(422, $this->ask($this->teacher, $this->punch, $body)->status(), $case);
        }
        $this->assertSame(0, TeacherSignInCorrectionRequest::count());
    }

    public function test_only_a_director_of_that_campus_can_list_and_decide(): void
    {
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        $foreign = $this->account('A', 2);

        $this->withHeaders($this->director['headers'])->getJson(self::REQUESTS . '?campus_id=1')->assertOk()
            ->assertJsonCount(1, 'data')->assertJson(['data' => [[
                'id' => $id, 'teacher_name' => $this->teacher['user']->Name, 'date' => '2026-08-05', 'reason' => '到了忘記按',
                'sign_in_dt' => '2026-08-05 09:30:00', 'requested_signin_dt' => '2026-08-05 09:00:00',
            ]]]);

        $this->withHeaders($foreign['headers'])->getJson(self::REQUESTS)->assertOk()->assertExactJson(['data' => []]);
        $this->withHeaders($foreign['headers'])->getJson(self::REQUESTS . '?campus_id=1')->assertStatus(403);
        $this->decide($foreign, $id, ['decision' => 'approve'])->assertStatus(403)->assertExactJson(['message' => 'Forbidden']);
        // Claiming their own campus for this request does not help, and neither does a list left over from another campus.
        $this->decide($foreign, $id, ['decision' => 'approve', 'campus_id' => 2])->assertStatus(403);
        $this->decide($foreign, $id, ['decision' => 'reject', 'note' => '不是這樣'])->assertStatus(403);
        $this->withHeaders($this->teacher['headers'])->getJson(self::REQUESTS)->assertStatus(403);
        $this->decide($this->teacher, $id, ['decision' => 'approve'])->assertStatus(403);

        $this->assertUntouched($this->punch, $id, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
    }

    public function test_approve_changes_the_punch_through_one_audit_row_and_only_once(): void
    {
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        $this->decide($this->director, $id, ['decision' => 'approve'])->assertOk()->assertJsonPath('status', 'approved');

        $this->assertPunch($this->punch, '2026-08-05 09:00:00', '2026-08-05 18:30:00');
        $adjustment = TeacherSignInAdjustment::sole();
        $this->assertDatabaseHas('teacher_signin_adjustments', [
            'id' => $adjustment->id, 'teacher_signin_id' => $this->punch->id, 'adjusted_by_user_id' => $this->director['user']->id,
            'adjust_reason' => '老師申請更正：到了忘記按', 'original_signin_dt' => '2026-08-05 09:30:00', 'original_signout_dt' => '2026-08-05 18:00:00',
            'new_signin_dt' => '2026-08-05 09:00:00', 'new_signout_dt' => '2026-08-05 18:30:00',
        ]);
        $this->assertDatabaseHas('teacher_signin_correction_requests', [
            'id' => $id, 'status' => 'approved', 'adjustment_id' => $adjustment->id, 'decided_by_user_id' => $this->director['user']->id,
        ]);

        $this->decide($this->director, $id, ['decision' => 'approve'])->assertStatus(409);
        $this->decide($this->director, $id, ['decision' => 'reject', 'note' => '改變主意'])->assertStatus(409);
        $this->assertSame(1, TeacherSignInAdjustment::count());
        $this->withHeaders($this->director['headers'])->getJson(self::REQUESTS)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_reject_needs_a_note_leaves_the_punch_and_shows_the_teacher_why(): void
    {
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        $this->decide($this->director, $id, ['decision' => 'reject'])->assertStatus(422);
        $this->decide($this->director, $id, ['decision' => 'reject', 'note' => '監視器看是九點半'])->assertOk()->assertJsonPath('status', 'rejected');

        $this->assertPunch($this->punch, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        $this->assertSame(0, TeacherSignInAdjustment::count());
        $this->withHeaders($this->teacher['headers'])->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')->assertOk()
            ->assertJson(['correction_requests' => [['teacher_signin_id' => $this->punch->id, 'status' => 'rejected', 'decision_note' => '監視器看是九點半']]])
            ->assertJsonPath('closed_campus_ids', [])
            ->assertJsonPath('teachers.0.days.4.swipes.0', ['id' => $this->punch->id, 'campus_id' => 1, 'sign_in' => '09:30', 'sign_out' => '18:00']);
        $this->assertArrayNotHasKey('correction_requests', $this->withHeaders($this->director['headers'])
            ->getJson('/api/v1/teacher-attendance/monthly?year_month=2026-08')->assertOk()->json());
        $this->ask($this->teacher, $this->punch)->assertCreated(); // rejected is not the end
    }

    /** The two-minute retry shortcut of applyAdjustment() must not swallow a second, separate request. */
    public function test_a_second_approval_within_two_minutes_changes_the_punch_again(): void
    {
        $approve = fn (): int => $this->decide($this->director, $this->ask($this->teacher, $this->punch)->assertCreated()->json('id'), ['decision' => 'approve'])
            ->assertOk()->json('adjustment_id');

        $first = $approve();
        DB::table('TeacherSingIn')->where('id', $this->punch->id)->update(['SignOutDT' => '2026-08-05 19:00:00']);
        $second = $approve();

        $this->assertPunch($this->punch, '2026-08-05 09:00:00', '2026-08-05 18:30:00');
        $this->assertSame([$first, $second], TeacherSignInCorrectionRequest::orderBy('id')->pluck('adjustment_id')->all());
        $this->assertSame(['2026-08-05 18:00:00', '2026-08-05 19:00:00'], TeacherSignInAdjustment::orderBy('id')->pluck('original_signout_dt')->all());
    }

    public function test_an_open_punch_can_be_neither_asked_about_nor_approved_until_it_is_closed(): void
    {
        $this->punch->update(['SignOutDT' => null]);
        $this->ask($this->teacher, $this->punch)->assertStatus(409)->assertJsonPath('message', '這筆打卡還沒有下班時間，請先打下班卡，或明天再申請更正');
        $this->assertSame(0, TeacherSignInCorrectionRequest::count());

        $this->artisan('teacher-signin:close-orphans')->assertSuccessful(); // the nightly job
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        // Open now and open when asked: the snapshot matches, so only the open check refuses it.
        DB::table('TeacherSingIn')->where('id', $this->punch->id)->update(['SignOutDT' => null]);
        DB::table('teacher_signin_correction_requests')->where('id', $id)->update(['original_signout_dt' => null]);
        $this->decide($this->director, $id, ['decision' => 'approve'])->assertStatus(409)
            ->assertJsonPath('message', '這筆打卡還沒有下班時間，或在申請之後改過了，請退回並請老師重新申請');
        $this->assertUntouched($this->punch, $id, '2026-08-05 09:30:00', null);
        $this->decide($this->director, $id, ['decision' => 'reject', 'note' => '請重新申請'])->assertOk();
    }

    /** @return array<string,array{0:array<string,mixed>}> what happened to the closed punch after the teacher asked */
    public static function laterChanges(): array
    {
        return [
            'another sign-out saved'   => [['SignOutDT' => '2026-08-05 19:00:00']],
            'system filled in 23:59'   => [['SignOutDT' => '2026-08-05 23:59:00', 'Memo' => TeacherAttendanceMonth::AUTO_CLOSE_MEMO]],
            'sign-in changed'          => [['SignInDT' => '2026-08-05 09:10:00']],
            'moved to another teacher' => [['TeacherID' => 999999]],
            'moved to another campus'  => [['CampusID' => 2]],
        ];
    }

    /** @dataProvider laterChanges */
    public function test_a_punch_that_changed_after_asking_cannot_be_approved_only_rejected(array $change): void
    {
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        DB::table('TeacherSingIn')->where('id', $this->punch->id)->update($change);
        $now = $this->punch->fresh();

        $this->decide($this->director, $id, ['decision' => 'approve'])->assertStatus(409)
            ->assertJsonPath('message', '這筆打卡還沒有下班時間，或在申請之後改過了，請退回並請老師重新申請');
        $this->assertUntouched($this->punch, $id, $now->SignInDT, $now->SignOutDT);

        $this->decide($this->director, $id, ['decision' => 'reject', 'note' => '請重新申請'])->assertOk();
        $this->assertPunch($this->punch, $now->SignInDT, $now->SignOutDT);
        $this->assertSame(0, TeacherSignInAdjustment::where('teacher_signin_id', $this->punch->id)->count());
    }

    public function test_stored_times_are_checked_again_on_approval(): void
    {
        $id = $this->ask($this->teacher, $this->punch)->assertCreated()->json('id');
        foreach (['2026-08-05 09:00:00', '2026-08-06 18:30:00'] as $badOut) {
            DB::table('teacher_signin_correction_requests')->where('id', $id)->update(['requested_signout_dt' => $badOut]);
            $this->decide($this->director, $id, ['decision' => 'approve'])->assertStatus(422);
            $this->assertUntouched($this->punch, $id, '2026-08-05 09:30:00', '2026-08-05 18:00:00');
        }
    }
}
