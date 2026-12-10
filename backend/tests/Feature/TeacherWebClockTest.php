<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\TeacherSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 老師手機打卡（無 RFID）：只限 perfflags.teacher_web_clock_campus_ids 的分校。CI only. */
class TeacherWebClockTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['perfflags.teacher_web_clock_campus_ids' => '17']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function teacher(int $campusId): array
    {
        static $n = 0; $n++;
        $user = User::create([
            'LoginName' => "wc-teacher-{$n}@test.com", 'Name' => "老師{$n}", 'PSW' => 'secret',
            'type' => 'T', 'phone' => '0911000001', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);

        return ['user' => $user, 'headers' => ['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json']];
    }

    private function clock(array $t, int $campusId)
    {
        return $this->withHeaders($t['headers'])->postJson('/api/v1/teacher-attendance/clock', ['campus_id' => $campusId]);
    }

    /** @test */
    public function allow_listed_campus_toggles_sign_in_duplicate_then_sign_out(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $t = $this->teacher(17);

        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'sign_in')->assertJsonPath('web_clock_campus_ids', [17]);
        // 手機打卡記 'manual'（Source 是 ENUM rfid/manual，不開 migration）；月表顯示「手動」
        $this->assertSame('manual', TeacherSignIn::where('TeacherID', $t['user']->id)->value('Source'));

        Carbon::setTestNow('2026-12-10 09:00:30');
        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'duplicate_ignored');
        $this->assertSame(1, TeacherSignIn::where('TeacherID', $t['user']->id)->count());

        Carbon::setTestNow('2026-12-10 09:01:01');
        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'sign_out')->assertJsonStructure(['sign_in_dt', 'sign_out_dt']);
        $this->assertNotNull(TeacherSignIn::where('TeacherID', $t['user']->id)->value('SignOutDT'));
    }

    /** @test */
    public function campus_not_in_allow_list_is_refused_and_writes_nothing(): void
    {
        $t = $this->teacher(5);

        $this->clock($t, 5)->assertStatus(403)->assertJsonPath('message', '此分校請用刷卡機打卡');
        $this->assertSame(0, TeacherSignIn::count());
    }

    /** @test */
    public function campus_not_among_the_callers_campuses_is_refused(): void
    {
        $t = $this->teacher(5);

        $this->clock($t, 17)->assertStatus(403);
        $this->assertSame(0, TeacherSignIn::count());
    }

    /** @test */
    public function today_lists_only_allow_listed_own_campuses(): void
    {
        $in  = $this->teacher(17);
        $out = $this->teacher(5);

        $this->withHeaders($in['headers'])->getJson('/api/v1/teacher-attendance/today')->assertOk()->assertJsonPath('web_clock_campus_ids', [17]);
        $this->withHeaders($out['headers'])->getJson('/api/v1/teacher-attendance/today')->assertOk()->assertJsonPath('web_clock_campus_ids', []);
    }
}
