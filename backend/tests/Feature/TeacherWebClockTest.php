<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\TeacherSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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

    private function clock(array $t, int $campusId, string $intent = 'in')
    {
        return $this->withHeaders($t['headers'])->postJson('/api/v1/teacher-attendance/clock', ['campus_id' => $campusId, 'intent' => $intent]);
    }

    /** @test */
    public function allow_listed_campus_signs_in_repeat_is_already_in_then_signs_out(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $t = $this->teacher(17);

        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'sign_in')->assertJsonPath('web_clock_campus_ids', [17]);
        // 手機打卡記 'manual'（Source 是 ENUM rfid/manual，不開 migration）；月表顯示「手動」
        $this->assertSame('manual', TeacherSignIn::where('TeacherID', $t['user']->id)->value('Source'));

        Carbon::setTestNow('2026-12-10 09:00:30');
        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'already_in');
        $this->assertSame(1, TeacherSignIn::where('TeacherID', $t['user']->id)->count());

        Carbon::setTestNow('2026-12-10 09:01:01');
        $this->clock($t, 17, 'out')->assertOk()->assertJsonPath('action', 'sign_out')->assertJsonStructure(['sign_in_dt', 'sign_out_dt']);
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

    /** @test */
    public function retry_with_same_intent_never_flips_the_punch(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $t = $this->teacher(17);
        $this->clock($t, 17, 'in')->assertJsonPath('action', 'sign_in');

        Carbon::setTestNow('2026-12-10 09:01:01');
        $this->clock($t, 17, 'in')->assertOk()->assertJsonPath('action', 'already_in');
        $this->assertSame(1, TeacherSignIn::count());
        $this->assertNull(TeacherSignIn::first()->SignOutDT);

        $this->clock($t, 17, 'out')->assertJsonPath('action', 'sign_out');
        $this->clock($t, 17, 'out')->assertOk()->assertJsonPath('action', 'already_out');
        $this->assertSame(1, TeacherSignIn::count());
    }

    /** @test */
    public function out_with_nothing_open_creates_nothing(): void
    {
        $t = $this->teacher(17);

        $this->clock($t, 17, 'out')->assertOk()->assertJsonPath('action', 'already_out');
        $this->assertSame(0, TeacherSignIn::count());
    }

    /** @test */
    public function missing_or_invalid_intent_is_422(): void
    {
        $t = $this->teacher(17);

        $this->withHeaders($t['headers'])->postJson('/api/v1/teacher-attendance/clock', ['campus_id' => 17])->assertStatus(422);
        $this->clock($t, 17, 'toggle')->assertStatus(422);
        $this->assertSame(0, TeacherSignIn::count());
    }

    /** @test */
    public function out_while_open_at_another_campus_writes_nothing(): void
    {
        $t = $this->teacher(17);
        $row = TeacherSignIn::create(['TeacherID' => $t['user']->id, 'CampusID' => 15, 'SignInDT' => now(), 'SignOutDT' => null,
            'MDT' => now(), 'Source' => 'rfid', 'Status' => 'normal']);

        $this->clock($t, 17, 'out')->assertStatus(409);
        $this->assertSame(1, TeacherSignIn::count());
        $this->assertNull($row->fresh()->SignOutDT);
    }

    /** @test */
    public function a_press_that_arrives_while_another_is_running_never_opens_a_second_record(): void
    {
        $t = $this->teacher(17);
        $running = Cache::lock("teacher-clock:{$t['user']->id}", 10);
        $this->assertTrue($running->get());

        $this->clock($t, 17)->assertStatus(409);
        $this->assertSame(0, TeacherSignIn::count());

        $running->release();
        $this->clock($t, 17)->assertOk()->assertJsonPath('action', 'sign_in');
        $this->assertSame(1, TeacherSignIn::count());
    }

    /** @test */
    public function allow_list_parsing_handles_star_junk_zero_and_empty(): void
    {
        $cases = [
            ['*', 5, true],
            ['', 17, false],
            ['  ', 17, false],
            ['17', 17, true],
            ['3, 17 ,9', 17, true],
            ['3,9', 17, false],
            ['abc,17x,-17', 17, false],
            ['0', 0, false],
            ['*', 0, false],
        ];
        foreach ($cases as [$raw, $campus, $expected]) {
            config(['perfflags.teacher_web_clock_campus_ids' => $raw]);
            $this->assertSame($expected, \App\Services\TeacherClock::webCampusAllowed($campus), "raw='{$raw}' campus={$campus}");
        }
    }

    /** @test */
    public function director_viewing_another_teacher_gets_no_web_clock_campuses_or_sign_in_campus(): void
    {
        $teacher = $this->teacher(17);
        $this->clock($teacher, 17)->assertOk();

        $director = User::create([
            'LoginName' => 'wc-director@test.com', 'Name' => '主任', 'PSW' => 'secret',
            'type' => 'D', 'phone' => '0911000002', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 17, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $raw, 'expires_at' => now()->addDay()]);

        $this->withHeaders(['Authorization' => "Bearer {$raw}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/teacher-attendance/today?teacher_id=' . $teacher['user']->id)
            ->assertOk()
            ->assertJsonPath('web_clock_campus_ids', [])
            ->assertJsonPath('sign_in_campus_id', null);
    }
}
