<?php

namespace Tests\Feature;

use App\Http\Middleware\ThrottleRequestsByIp;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 4 [TEST] — Security Hardening v1.0
 *
 * Throttle strategy:
 *  - Before each throttle test: clear the specific RateLimiter key.
 *  - Non-throttle tests that hit the same endpoints: bypass throttle via
 *    withoutMiddleware(ThrottleRequestsByIp::class) so they never pollute
 *    the counter for the throttle tests.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    protected function setUp(): void
    {
        parent::setUp();

        // Replace the RateLimiter singleton with a fresh in-memory instance
        // for every test. This guarantees zero throttle counts regardless of
        // which cache driver is active in CI (file cache on disk persists
        // across tests; re-binding the singleton avoids that entirely).
        $this->app->instance(RateLimiter::class, new RateLimiter(new Repository(new ArrayStore())));

        $this->campus = Campus::create([
            'name'           => 'SecTestCampus',
            'Token'          => 'sec-test-token-abc',
            'code'           => 'sec',
            'Current'        => 0,
            'LineNotifyID'   => '',
            'Client_ID'      => '',
            'Client_Secret'  => '',
            'LIFFID'         => '',
            'LIFF_URL'       => '',
            'URL'            => '',
            'TelegramToken'  => '',
            'TelegramChatID' => '',
            'TelegramURL'    => '',
            'TeachLIFFID'    => '',
            'TeachLIFF_URL'  => '',
        ]);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * Reset the RateLimiter to a brand-new empty store before a throttle test.
     * This is belt-and-suspenders on top of the setUp() re-binding; it ensures
     * that requests made within the same test method (e.g., password tests that
     * run before throttle tests in the same test method) don't accumulate counts.
     */
    private function clearThrottle(): void
    {
        $this->app->instance(RateLimiter::class, new RateLimiter(new Repository(new ArrayStore())));
    }

    private function makeDirectorToken(): array
    {
        static $n = 0;
        $n++;
        $user = User::create([
            'LoginName'          => "sec-dir-{$n}@example.com",
            'Name'               => "SecDir{$n}",
            'PSW'                => password_hash('Password1!', PASSWORD_DEFAULT),
            'type'               => 'A',
            'MustChangePassword' => false,
        ]);
        UserCampus::create([
            'CampusID' => $this->campus->id,
            'UserID'   => $user->id,
            'Admin'    => 1,
            'Approved' => 1,
        ]);
        $token = bin2hex(random_bytes(32));
        AuthToken::create([
            'user_id'    => $user->id,
            'token'      => $token,
            'expires_at' => now()->addDay(),
        ]);
        return [$token, $user];
    }

    public function test_expired_bearer_token_is_rejected_and_deleted(): void
    {
        [$token] = $this->makeDirectorToken();
        $record = AuthToken::where('token', $token)->firstOrFail();
        $record->update(['expires_at' => now()->subMinute()]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/me')
            ->assertStatus(401)
            ->assertJsonPath('message', 'Token expired');
        $this->assertDatabaseMissing('auth_tokens', ['id' => $record->id]);
    }

    public function test_suspended_or_inactive_account_token_stops_working(): void
    {
        foreach (['suspended', 'inactive'] as $status) {
            [$token, $user] = $this->makeDirectorToken();
            $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/v1/me')->assertOk();

            $user->forceFill(['status' => $status])->save();
            $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->getJson('/api/v1/me')
                ->assertStatus(401)
                ->assertJsonPath('message', 'Account disabled');
            $this->assertDatabaseMissing('auth_tokens', ['user_id' => $user->id]);
        }
    }

    public function test_future_and_legacy_null_expiry_bearer_tokens_remain_valid(): void
    {
        foreach ([now()->addDay(), null] as $expiresAt) {
            [$token] = $this->makeDirectorToken();
            $record = AuthToken::where('token', $token)->firstOrFail();
            $record->update(['expires_at' => $expiresAt]);

            $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->getJson('/api/v1/me')->assertOk();
            $this->assertDatabaseHas('auth_tokens', ['id' => $record->id]);
        }
    }

    // ─── SEC-002 / FR-001: auth/register throttle ─────────────────────────────

    /** @test */
    public function register_throttle_blocks_after_10_requests(): void
    {
        $this->clearThrottle();

        for ($i = 1; $i <= 10; $i++) {
            $res = $this->postJson('/api/v1/auth/register', [
                'account'  => "throttle-{$i}@x.com",
                'password' => 'Password1!',
                'name'     => "U{$i}",
            ]);
            $this->assertNotEquals(429, $res->status(), "Request {$i} throttled early");
        }

        $this->postJson('/api/v1/auth/register', [
            'account'  => 'throttle-11@x.com',
            'password' => 'Password1!',
            'name'     => 'U11',
        ])->assertStatus(429);
    }

    // ─── SEC-002 / FR-002: directors/register throttle ────────────────────────

    /** @test */
    public function directors_register_throttle_blocks_after_10_requests(): void
    {
        $this->clearThrottle();

        for ($i = 1; $i <= 10; $i++) {
            $res = $this->postJson('/api/v1/directors/register', [
                'account'   => "dir-{$i}@x.com",
                'password'  => 'Password1!',
                'name'      => "D{$i}",
                'campus_id' => $this->campus->id,
            ]);
            $this->assertNotEquals(429, $res->status(), "Request {$i} throttled early");
        }

        $this->postJson('/api/v1/directors/register', [
            'account'   => 'dir-11@x.com',
            'password'  => 'Password1!',
            'name'      => 'D11',
            'campus_id' => $this->campus->id,
        ])->assertStatus(429);
    }

    // ─── SEC-003 / FR-003: forgot-password throttle ───────────────────────────

    /** @test */
    public function forgot_password_throttle_blocks_after_5_requests(): void
    {
        $this->clearThrottle();

        for ($i = 1; $i <= 5; $i++) {
            $res = $this->postJson('/api/v1/auth/forgot-password', [
                'account' => "fp-{$i}@x.com",
            ]);
            $this->assertNotEquals(429, $res->status(), "Request {$i} throttled early");
        }

        $this->postJson('/api/v1/auth/forgot-password', [
            'account' => 'fp-6@x.com',
        ])->assertStatus(429);
    }

    // ─── SEC-006 / FR-004: swipe-rfid throttle ────────────────────────────────

    /** @test */
    public function swipe_rfid_throttle_blocks_after_120_requests(): void
    {
        $this->clearThrottle();

        for ($i = 1; $i <= 120; $i++) {
            $res = $this->withHeaders(['Authorization' => 'Bearer sec-test-token-abc'])
                ->postJson('/api/v1/swipe-rfid', [
                    'branch_code' => (string) $this->campus->id,
                    'rfid'        => "RFID-{$i}",
                ]);
            $this->assertNotEquals(429, $res->status(), "Request {$i} throttled early");
        }

        $this->withHeaders(['Authorization' => 'Bearer sec-test-token-abc'])
            ->postJson('/api/v1/swipe-rfid', [
                'branch_code' => (string) $this->campus->id,
                'rfid'        => 'RFID-121',
            ])->assertStatus(429);
    }

    // ─── SEC-004 / FR-007: auth/register rejects password < 8 ────────────────
    // Uses withoutMiddleware to avoid accumulating throttle counter.

    /** @test */
    public function register_rejects_password_shorter_than_8(): void
    {
        $this->withoutMiddleware(ThrottleRequestsByIp::class)
            ->postJson('/api/v1/auth/register', [
                'account'  => 'shortpwd@x.com',
                'password' => 'Abc123!',
                'name'     => 'Short',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    /** @test */
    public function register_accepts_password_of_8_chars(): void
    {
        $res = $this->withoutMiddleware(ThrottleRequestsByIp::class)
            ->postJson('/api/v1/auth/register', [
                'account'  => 'ok8pwd@x.com',
                'password' => 'Abc1234!',
                'name'     => 'OkPwd',
            ]);
        // Password validation must NOT produce a password error (other errors are fine)
        $this->assertArrayNotHasKey('password', $res->json('errors') ?? []);
    }

    // ─── SEC-004 / FR-008: directors/register rejects password < 8 ───────────

    /** @test */
    public function directors_register_rejects_password_shorter_than_8(): void
    {
        $this->withoutMiddleware(ThrottleRequestsByIp::class)
            ->postJson('/api/v1/directors/register', [
                'account'   => 'dir-short@x.com',
                'password'  => 'Ab12345',
                'name'      => 'DirShort',
                'campus_id' => $this->campus->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    // ─── SEC-004 / FR-009: PUT /me rejects new password < 8 ──────────────────

    /** @test */
    public function update_me_rejects_password_shorter_than_8(): void
    {
        [$token] = $this->makeDirectorToken();

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson('/api/v1/me', [
                'current_password'      => 'Password1!',
                'password'              => 'Short1!',
                'password_confirmation' => 'Short1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    // ─── SEC-004: ProfileController::store rejects password < 8 ──────────────

    /** @test */
    public function profile_store_rejects_password_shorter_than_8(): void
    {
        [$token] = $this->makeDirectorToken();

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/profiles', [
                'account'  => 'new-teacher@x.com',
                'password' => 'Short1!',
                'name'     => 'NewTeacher',
                'role'     => 'teacher',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    // ─── SEC-004: ProfileController::update rejects password < 8 ─────────────

    /** @test */
    public function profile_update_rejects_password_shorter_than_8(): void
    {
        [$token] = $this->makeDirectorToken();

        $teacher = User::create([
            'LoginName' => 'teacher-upd@x.com',
            'Name'      => 'TeacherUpd',
            'PSW'       => password_hash('Password1!', PASSWORD_DEFAULT),
            'type'      => 'T',
        ]);
        UserCampus::create([
            'CampusID' => $this->campus->id,
            'UserID'   => $teacher->id,
            'Admin'    => 0,
            'Approved' => 1,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/profiles/{$teacher->id}", [
                'password' => 'Short1!',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
    }

    /** @test in-app #381: clearing a teacher's per-campus card releases it (UserCampus.RFID becomes NULL). */
    public function profile_update_clears_teacher_card_for_a_campus(): void
    {
        [$token] = $this->makeDirectorToken();
        $teacher = User::create([
            'LoginName' => 'teacher-card@x.com',
            'Name'      => 'TeacherCard',
            'PSW'       => password_hash('Password1!', PASSWORD_DEFAULT),
            'type'      => 'T',
        ]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'TCARD-381']);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/profiles/{$teacher->id}", ['rfid_by_branch' => [(string) $this->campus->id => '']])
            ->assertOk();
        $this->assertNull(\Illuminate\Support\Facades\DB::table('UserCampus')->where('UserID', $teacher->id)->where('CampusID', $this->campus->id)->value('RFID'));
    }

    /** @test #3758: a card refused at one campus leaves the teacher's other campus cards as they were. */
    public function profile_update_writes_no_teacher_card_when_one_campus_is_refused(): void
    {
        [$token, $director] = $this->makeDirectorToken();
        $otherCampusId = (int) $this->campus->id + 2000;
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $teacher = User::create([
            'LoginName' => 'teacher-atomic@x.com', 'Name' => 'TeacherAtomic',
            'PSW' => password_hash('Password1!', PASSWORD_DEFAULT), 'type' => 'T',
        ]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'KEEP-1']);
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'KEEP-2']);
        // The second campus fails the uniqueness check inside applyTeacherRfidInput (a too-long value would be
        // stopped earlier by request validation and prove nothing).
        $holder = User::create([
            'LoginName' => 'teacher-holder@x.com', 'Name' => 'TeacherHolder',
            'PSW' => password_hash('Password1!', PASSWORD_DEFAULT), 'type' => 'T',
        ]);
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $holder->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'TAKEN-2']);
        $rfid = fn ($cid) => \Illuminate\Support\Facades\DB::table('UserCampus')->where('UserID', $teacher->id)->where('CampusID', $cid)->value('RFID');

        $refused = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/profiles/{$teacher->id}", ['username' => 'RenamedAtomic', 'rfid_by_branch' => [
                (string) $this->campus->id => 'NEW-1', (string) $otherCampusId => 'TAKEN-2',
            ]])->assertStatus(422);
        $this->assertStringContainsString('已被其他老師使用', (string) $refused->json('message'));
        // #3758: the whole save is one transaction, so the name sent with the refused card is not saved either.
        $this->assertSame('TeacherAtomic', $teacher->fresh()->Name);
        $this->assertSame('KEEP-1', $rfid($this->campus->id));
        $this->assertSame('KEEP-2', $rfid($otherCampusId));

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/profiles/{$teacher->id}", ['rfid_by_branch' => [
                (string) $this->campus->id => 'NEW-1', (string) $otherCampusId => '',
            ]])->assertOk();
        $this->assertSame('NEW-1', $rfid($this->campus->id));
        $this->assertNull($rfid($otherCampusId));
    }

    /** @test #3740 review: a campus-A director cannot clear (or set) a teacher's campus-B card. */
    public function profile_update_cannot_touch_teacher_card_of_another_campus(): void
    {
        [$token] = $this->makeDirectorToken();
        $teacher = User::create([
            'LoginName' => 'teacher-2campus@x.com',
            'Name'      => 'TeacherTwoCampus',
            'PSW'       => password_hash('Password1!', PASSWORD_DEFAULT),
            'type'      => 'T',
        ]);
        $otherCampusId = (int) $this->campus->id + 1000;
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'MINE-1']);
        UserCampus::create(['CampusID' => $otherCampusId, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1, 'RFID' => 'OTHER-1']);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/profiles/{$teacher->id}", ['rfid_by_branch' => [(string) $this->campus->id => '', (string) $otherCampusId => '']])
            ->assertOk();
        $rfid = fn ($cid) => \Illuminate\Support\Facades\DB::table('UserCampus')->where('UserID', $teacher->id)->where('CampusID', $cid)->value('RFID');
        $this->assertNull($rfid($this->campus->id), 'own campus card cleared');
        $this->assertSame('OTHER-1', $rfid($otherCampusId), 'other campus card untouched');
    }

    // ─── FR-011 Regression: existing short-password account can still login ───

    /** @test */
    public function existing_short_password_account_can_still_login(): void
    {
        User::create([
            'LoginName' => 'old-user@x.com',
            'Name'      => 'OldUser',
            'PSW'       => password_hash('1234', PASSWORD_DEFAULT),
            'type'      => 'A',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'account'  => 'old-user@x.com',
            'password' => '1234',
        ])
        ->assertStatus(200)
        ->assertJsonPath('data.session.token_type', 'Bearer');
    }

    // ─── SEC-F1: directors/register registration token gate ──────────────────

    /** @test */
    public function directors_register_returns_403_when_token_required_but_missing(): void
    {
        config(['app.director_registration_token' => 'secret-invite-abc']);

        $response = $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsByIp::class)
            ->postJson('/api/v1/directors/register', [
                'account'   => 'newdir@x.com',
                'password'  => 'Password1!',
                'name'      => 'NewDir',
                'campus_id' => $this->campus->id,
            ])
            ->assertStatus(403)
            ->assertJsonPath('message', '無效的邀請碼 (Invalid registration token)');
    }

    /** @test */
    public function directors_register_returns_403_when_wrong_token_provided(): void
    {
        config(['app.director_registration_token' => 'secret-invite-abc']);

        $response = $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsByIp::class)
            ->postJson('/api/v1/directors/register', [
                'account'            => 'newdir2@x.com',
                'password'           => 'Password1!',
                'name'               => 'NewDir2',
                'campus_id'          => $this->campus->id,
                'registration_token' => 'wrong-token',
            ])
            ->assertStatus(403);
    }

    /** @test */
    public function directors_register_succeeds_when_correct_token_provided(): void
    {
        config(['app.director_registration_token' => 'secret-invite-abc']);

        $response = $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsByIp::class)
            ->postJson('/api/v1/directors/register', [
                'account'            => 'newdir3@x.com',
                'password'           => 'Password1!',
                'name'               => 'NewDir3',
                'campus_id'          => $this->campus->id,
                'registration_token' => 'secret-invite-abc',
            ])
            ->assertStatus(201);
        $this->assertIsInt($response->json('pending_application_id'));
        $this->assertGreaterThan(0, $response->json('pending_application_id'));
    }

    /** @test */
    public function directors_register_open_when_no_token_configured(): void
    {
        // Without DIRECTOR_REGISTRATION_TOKEN, endpoint is open (backward compatible).
        config(['app.director_registration_token' => null]);

        $response = $this->withoutMiddleware(\App\Http\Middleware\ThrottleRequestsByIp::class)
            ->postJson('/api/v1/directors/register', [
                'account'   => 'opendir@x.com',
                'password'  => 'Password1!',
                'name'      => 'OpenDir',
                'campus_id' => $this->campus->id,
            ])
            ->assertStatus(201);
        $this->assertIsInt($response->json('pending_application_id'));
        $this->assertGreaterThan(0, $response->json('pending_application_id'));
    }

    // ─── SEC-F3: /health public endpoint strips sensitive info ───────────────

    /** @test */
    public function health_public_endpoint_returns_only_status_and_timestamp(): void
    {
        $response = $this->getJson("/api/v1/health");

        $response->assertStatus(200)
            ->assertJsonStructure(["status", "timestamp"]);

        $json = $response->json();
        $this->assertArrayNotHasKey("perf_flags", $json, "perf_flags must not be exposed publicly");
        $this->assertArrayNotHasKey("log_pipeline", $json, "log_pipeline must not be exposed publicly");
        $this->assertArrayNotHasKey("sentry", $json, "sentry details must not be exposed publicly");
        $this->assertArrayNotHasKey("security", $json, "security.debug_mode must not be exposed publicly");
    }

    /** @test */
    public function health_detailed_requires_authentication(): void
    {
        $this->getJson('/api/v1/health/detailed')
            ->assertStatus(401);
    }

    /** @test */
    public function health_detailed_returns_operational_metrics_when_authenticated(): void
    {
        [$token] = $this->makeDirectorToken();

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/health/detailed')
            ->assertStatus(200)
            ->assertJsonStructure(['status', 'timestamp', 'perf_flags', 'log_pipeline', 'sentry', 'security'])
            ->assertJsonStructure(['business_today' => ['lessons_written_today', 'bills_created_today', 'sign_ins_today']]);
    }

    private function todaySessionOnCampus(int $campusId, string $content = 'x'): void
    {
        $student = Student::create(['name' => 'iso', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => now()->toDateString(), 'EndDate' => now()->toDateString(), 'TotalHours' => 1, 'Charge' => 1, 'Paid' => 0,
            'Rate' => 1, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'date', 'SessionCount' => 1, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 0, 'monthly_sessions' => 1, 'rate_unit' => 'session',
        ]);
        $session = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->toDateString(), 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled']);
        LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'TeacherID' => 99, 'Content' => $content, 'Status' => 'pending',
            'SessionDate' => now()->toDateString(), 'StartTime' => '18:00', 'EndTime' => '20:00']);
    }

    /** @test */
    public function health_detailed_business_counts_are_campus_scoped_for_directors(): void
    {
        $campusB = Campus::create(['name' => 'SecCampusB', 'Token' => 'sec-b', 'code' => 'secb', 'Current' => 0, 'LineNotifyID' => '',
            'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '', 'URL' => '', 'TelegramToken' => '',
            'TelegramChatID' => '', 'TelegramURL' => '', 'TeachLIFFID' => '', 'TeachLIFF_URL' => '']);
        [$token] = $this->makeDirectorToken(); // director of campus A only
        $get = fn () => $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/v1/health/detailed')
            ->assertStatus(200)->json('business_today.lessons_written_today');

        $this->todaySessionOnCampus($campusB->id);
        $this->assertSame(0, $get(), 'campus A director must not see campus B counts');
        $this->todaySessionOnCampus($this->campus->id, '');
        $this->assertSame(0, $get(), 'an empty auto-generated form is not a written lesson');
        $this->todaySessionOnCampus($this->campus->id);
        $this->assertSame(1, $get());
    }

    private function loginOnCampus(int $campusId): void
    {
        static $n = 0;
        $n++;
        $u = User::create(['LoginName' => "sec-login-{$n}@example.com", 'Name' => "SecLogin{$n}", 'PSW' => 'x', 'type' => 'T', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $u->id, 'Admin' => 0, 'Approved' => 1]);
        \App\Models\UserLoginActivity::create(['user_id' => $u->id, 'login_at' => now(), 'success' => true]);
    }

    private function todayInvoiceOnCampus(int $campusId): void
    {
        $student = Student::create(['name' => 'inv', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        \App\Models\Invoice::create(['StudentID' => $student->id, 'IssueDate' => now()->toDateString(), 'TotalAmount' => 100, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '']);
    }

    /** @test */
    public function health_detailed_bills_and_sign_ins_are_campus_scoped_for_directors(): void
    {
        $campusB = Campus::create(['name' => 'SecCampusB2', 'Token' => 'sec-b2', 'code' => 'secb2', 'Current' => 0, 'LineNotifyID' => '',
            'Client_ID' => '', 'Client_Secret' => '', 'LIFFID' => '', 'LIFF_URL' => '', 'URL' => '', 'TelegramToken' => '',
            'TelegramChatID' => '', 'TelegramURL' => '', 'TeachLIFFID' => '', 'TeachLIFF_URL' => '']);
        [$token] = $this->makeDirectorToken(); // director of campus A only
        $get = fn (string $k) => $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/v1/health/detailed')
            ->assertStatus(200)->json("business_today.{$k}");
        $bills = $get('bills_created_today');
        $logins = $get('sign_ins_today');

        $this->todayInvoiceOnCampus($campusB->id);
        $this->loginOnCampus($campusB->id);
        $this->assertSame($bills, $get('bills_created_today'), 'campus B invoice must not count for campus A director');
        $this->assertSame($logins, $get('sign_ins_today'), 'campus B login must not count for campus A director');

        $this->todayInvoiceOnCampus($this->campus->id);
        $this->loginOnCampus($this->campus->id);
        $this->assertSame($bills + 1, $get('bills_created_today'));
        $this->assertSame($logins + 1, $get('sign_ins_today'));
    }

    public function test_delayed_business_probe_counts_only_the_requested_taipei_day_and_campus(): void
    {
        $friday = \Illuminate\Support\Carbon::parse('2026-11-27 23:59:59', 'Asia/Taipei');
        $this->travelTo($friday);
        [$token] = $this->makeDirectorToken();
        $campusB = Campus::factory()->create();
        foreach ([$this->campus->id, $campusB->id] as $campusId) {
            $this->todaySessionOnCampus($campusId);
            $this->todayInvoiceOnCampus($campusId);
            $this->loginOnCampus($campusId);
        }
        $this->todaySessionOnCampus($this->campus->id, '');
        $this->travelTo($friday->copy()->addSecond());
        $this->todaySessionOnCampus($this->campus->id);
        $this->todayInvoiceOnCampus($this->campus->id);
        $this->loginOnCampus($this->campus->id);

        $url = '/api/v1/health/detailed?business_date=';
        $this->withToken($token)->getJson($url.'2026-11-27')->assertOk()
            ->assertJsonPath('business_day.date', '2026-11-27')
            ->assertJsonPath('business_day.lessons_written', 1)
            ->assertJsonPath('business_day.bills_created', 1)
            ->assertJsonPath('business_day.sign_ins', 1);
        $this->withToken($token)->getJson($url.'2026-11-28')->assertOk()
            ->assertJsonPath('business_day.date', '2026-11-28')
            ->assertJsonPath('business_day.lessons_written', 1);
        // #5380: a form saved with a field other than `Content` is a written lesson too.
        $this->todaySessionOnCampus($this->campus->id, '');
        LearningRecord::query()->latest('id')->first()->forceFill(['Progress' => 'unit 3'])->save();
        $this->withToken($token)->getJson($url.'2026-11-28')->assertOk()->assertJsonPath('business_day.lessons_written', 2);
        foreach (['2026-11-26', '2026-11-29', 'bad-date', ''] as $unavailable) {
            $this->withToken($token)->getJson($url.$unavailable)->assertStatus(422);
        }
    }

    /** @test */
    public function health_detailed_omits_business_today_for_teachers(): void
    {
        $teacher = User::create(['LoginName' => 'sec-teacher@example.com', 'Name' => 'SecTeacher', 'PSW' => 'x', 'type' => 'T', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(32));
        AuthToken::create(['user_id' => $teacher->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/v1/health/detailed')
            ->assertStatus(200)->assertJsonMissingPath('business_today');
        $this->withToken($token)->getJson('/api/v1/health/detailed?business_date='.now()->toDateString())
            ->assertOk()->assertJsonMissingPath('business_day')->assertJsonMissingPath('business_today');
    }
}
