<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use App\Models\UserCapabilityGrant;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #2908: a director joins their own teacher account by proving both passwords. */
class DirectorTeacherLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $director;
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('staff_capabilities.multi_role_v1_enabled', true);
        $this->director = $this->user('D', [1, 2], 'boss-pass', ['Name' => '王小美']);
        $this->teacher = $this->user('T', [1, 3], 'teach-pass', ['Name' => '王小美']);
    }

    public function test_both_passwords_give_the_teacher_account_both_roles_and_sign_out_its_old_devices(): void
    {
        $old = $this->token($this->teacher);
        $this->link()->assertOk()->assertJsonPath('linked.account', $this->teacher->LoginName);

        $this->assertDatabaseMissing('auth_tokens', ['token' => $old]);
        $auth = app(StaffCapabilityAuthorizer::class);
        $this->assertSame(['teacher', [1, 3]], [$auth->resolve($this->teacher, 'teacher')['role'], $auth->resolve($this->teacher, 'teacher')['campus_ids']]);
        $this->assertSame(['director', [1, 2]], [$auth->resolve($this->teacher, 'director')['role'], $auth->resolve($this->teacher, 'director')['campus_ids']]);
        // A campus the teacher is added to later is there at once.
        UserCampus::create(['UserID' => $this->teacher->id, 'CampusID' => 4, 'Admin' => 0, 'Approved' => 1]);
        $this->assertSame([1, 3, 4], $auth->resolve($this->teacher, 'teacher')['campus_ids']);
        // The director account still works, and shows who it is joined with.
        $this->as($this->director)->getJson('/api/v1/me/teacher-link')->assertOk()->assertJsonPath('linked.name', '王小美');
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'staff.teacher_link.created')->where('outcome', 'success')->count());
    }

    public function test_a_wrong_password_on_either_side_links_nothing_and_is_limited(): void
    {
        $this->link(['password' => 'nope'])->assertStatus(422)->assertJsonPath('message', '你的主任帳號密碼不對。');
        foreach (range(1, 4) as $i) {
            $this->link(['teacher_password' => "nope{$i}"])->assertStatus(422)->assertJsonPath('message', '老師帳號的密碼不對。');
        }
        $this->link()->assertStatus(429);
        // Another director cannot carry on guessing the same teacher.
        $this->director = $this->user('D', [1], 'boss-pass');
        $this->link()->assertStatus(429);
        $this->assertSame(0, UserCapabilityGrant::count());
    }

    public function test_other_campus_suspended_unapproved_and_temporary_password_accounts_are_refused(): void
    {
        $elsewhere = $this->user('T', [9], 'teach-pass');
        $suspended = $this->user('T', [1], 'teach-pass', ['status' => 'suspended']);
        $pending = $this->user('T', [], 'teach-pass');
        UserCampus::create(['UserID' => $pending->id, 'CampusID' => 1, 'Admin' => 0, 'Approved' => 0]);
        $otherDirector = $this->user('D', [1], 'teach-pass');
        $listed = array_column($this->as($this->director)->getJson('/api/v1/me/teacher-link')->assertOk()->json('teachers'), 'id');
        $this->assertSame([(int) $this->teacher->id], $listed);
        foreach ([$elsewhere, $suspended, $pending, $otherDirector] as $target) {
            \Illuminate\Support\Facades\RateLimiter::clear('teacher-link|by|' . $this->director->id);
            $this->link(['teacher_id' => $target->id])->assertStatus(422);
        }
        \Illuminate\Support\Facades\RateLimiter::clear('teacher-link|by|' . $this->director->id);
        $own = '這個老師帳號的密碼是別人設定的。請先用老師帳號登入改好密碼，再回來合併。';
        DB::table('User')->where('id', $this->teacher->id)->update(['MustChangePassword' => 1]);
        $this->link()->assertStatus(422)->assertJsonPath('message', $own);
        DB::table('User')->where('id', $this->teacher->id)->update(['MustChangePassword' => 0]);
        // A colleague typed a new password into the teacher's profile: not proof of ownership either.
        $this->as($this->director)->putJson("/api/v1/profiles/{$this->teacher->id}", ['password' => 'teach-pass'])->assertOk();
        $this->link()->assertStatus(422)->assertJsonPath('message', $own);
        $this->assertSame(0, UserCapabilityGrant::count());
    }

    public function test_only_a_signed_in_director_may_use_it_and_only_one_link_each(): void
    {
        $this->as($this->teacher)->getJson('/api/v1/me/teacher-link')->assertStatus(403);
        $this->as($this->teacher)->postJson('/api/v1/me/teacher-link', [])->assertStatus(403);
        $this->link()->assertOk();
        $this->link(['teacher_id' => $this->user('T', [1], 'teach-pass')->id])->assertStatus(409);
        $other = $this->user('D', [1], 'boss-pass');
        $this->assertNotContains((int) $this->teacher->id, array_column($this->as($other)->getJson('/api/v1/me/teacher-link')->json('teachers'), 'id'));
        $this->director = $other;
        $this->link()->assertStatus(409);
    }

    public function test_undo_is_final_for_every_campus_and_own_pay_stays_blocked(): void
    {
        $this->link()->assertOk();
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->set('auth_user', $this->director);
        $this->assertNotNull(\App\Support\SelfApprovalGuard::reject($request, $this->teacher->id));
        $this->assertNull(\App\Support\SelfApprovalGuard::reject($request, $this->user('T', [1], 'x')->id));

        // Undone while campus 2 is not theirs: getting campus 2 back must not bring the role back.
        UserCampus::where('UserID', $this->director->id)->where('CampusID', 2)->update(['Approved' => 0]);
        $this->as($this->director)->deleteJson('/api/v1/me/teacher-link')->assertOk();
        UserCampus::where('UserID', $this->director->id)->update(['Approved' => 1]);
        $this->assertTrue(app(StaffCapabilityAuthorizer::class)->resolve($this->teacher, 'director')['context_denied']);
        $this->assertNotNull(\App\Support\SelfApprovalGuard::reject($request, $this->teacher->id));
    }

    public function test_a_second_director_cannot_take_over_an_account_that_was_joined_before(): void
    {
        $first = $this->director;
        $this->link()->assertOk();
        $this->as($first)->deleteJson('/api/v1/me/teacher-link')->assertOk();

        $this->director = $this->user('D', [1], 'boss-pass');
        $this->assertSame([], $this->as($this->director)->getJson('/api/v1/me/teacher-link')->assertOk()->json('teachers'));
        $this->link()->assertStatus(409);
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->set('auth_user', $first);
        $this->assertNotNull(\App\Support\SelfApprovalGuard::reject($request, $this->teacher->id));

        $this->director = $first; // their own account is still theirs to join again
        $this->link()->assertOk();
    }

    public function test_the_role_ends_with_the_director_account_and_can_be_undone(): void
    {
        $this->link()->assertOk();
        $auth = app(StaffCapabilityAuthorizer::class);
        $this->assertTrue($auth->holdsDirectorGrant((int) $this->teacher->id));

        UserCampus::where('UserID', $this->director->id)->where('CampusID', 2)->delete();
        $this->assertSame([1], $auth->resolve($this->teacher, 'director')['campus_ids']);
        DB::table('User')->where('id', $this->director->id)->update(['status' => 'suspended']);
        $this->assertTrue($auth->resolve($this->teacher, 'director')['context_denied']);
        $this->assertSame([1, 3], $auth->resolve($this->teacher, null)['campus_ids']);
        $this->assertTrue($auth->holdsDirectorGrant((int) $this->teacher->id)); // still protected from other directors
        $this->assertNotContains((int) $this->teacher->id, $auth->directorUserIds(1));
        DB::table('User')->where('id', $this->director->id)->update(['status' => 'active']);

        // Undone from the teacher account, acting as director.
        $this->as($this->teacher)->withHeaders(['X-Acting-As' => 'director'])->deleteJson('/api/v1/me/teacher-link')->assertOk();
        $this->assertTrue($auth->resolve($this->teacher, 'director')['context_denied']);
        $this->assertSame('director', $auth->resolve($this->director, null)['role']);
        $this->link()->assertOk(); // and joined again later

        $admin = $this->user('S', [], 'admin-pass');
        $device = $this->token($this->teacher);
        $this->as($admin)->postJson("/api/v1/directors/{$this->director->id}/reset-password")->assertOk();
        $this->assertTrue($auth->resolve($this->teacher, 'director')['context_denied']);
        $this->assertDatabaseMissing('auth_tokens', ['token' => $device]);
        $this->director->refresh()->update(['MustChangePassword' => false, 'PSW' => password_hash('boss-pass', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->link()->assertOk();
        // The other way an admin can replace a password ends it as well.
        $this->as($admin)->putJson("/api/v1/profiles/{$this->director->id}", ['password' => 'new-pass'])->assertOk();
        $this->assertTrue($auth->resolve($this->teacher, 'director')['context_denied']);
        $this->director->refresh()->update(['PSW' => password_hash('boss-pass', PASSWORD_BCRYPT, ['cost' => 4]), 'MustChangePassword' => false]);
        $this->link()->assertOk();
        $this->as($admin)->deleteJson("/api/v1/directors/{$this->director->id}")->assertOk();
        $this->assertFalse($auth->holdsDirectorGrant((int) $this->teacher->id));
    }

    public function test_switched_off_hides_the_entry(): void
    {
        Config::set('staff_capabilities.multi_role_v1_enabled', false);
        $this->as($this->director)->getJson('/api/v1/me/teacher-link')->assertOk()->assertJsonPath('available', false);
        $this->link()->assertStatus(403);
    }

    /** @param array<string, mixed> $change */
    private function link(array $change = []): TestResponse
    {
        return $this->as($this->director)->postJson('/api/v1/me/teacher-link',
            $change + ['teacher_id' => $this->teacher->id, 'teacher_password' => 'teach-pass', 'password' => 'boss-pass']);
    }

    private function as(User $user): self
    {
        $this->flushHeaders();

        return $this->withHeaders(['Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->token($user)]);
    }

    private function token(User $user): string
    {
        $token = Str::random(40);
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    /** @param list<int> $campuses @param array<string, mixed> $attributes */
    private function user(string $type, array $campuses, string $password, array $attributes = []): User
    {
        $login = 'link-' . Str::random(8);
        $user = User::create($attributes + ['LoginName' => $login, 'Name' => $login, 'type' => $type, 'phone' => '', 'LineID' => '',
            'PSW' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), 'status' => 'active']);
        foreach ($campuses as $campus) {
            UserCampus::create(['UserID' => $user->id, 'CampusID' => $campus, 'Admin' => 0, 'Approved' => 1]);
        }

        return $user;
    }
}
