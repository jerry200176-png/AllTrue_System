<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\TeacherSignIn;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #6830 / in-app #701: suspended / inactive teachers must not keep occupying RFID card IDs.
 */
class SuspendedTeacherRfidReleaseTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campusA;
    private Campus $campusB;
    private User $directorA;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-29 09:00:00', 'Asia/Taipei'));
        $this->campusA = $this->makeCampus('分校A', 'campus-a-6830', 'tok-campus-a-6830');
        $this->campusB = $this->makeCampus('分校B', 'campus-b-6830', 'tok-campus-b-6830');
        $this->directorA = $this->makeUser('D', [$this->campusA->id], ['Name' => '分校A主任']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeCampus(string $name, string $code, string $token): Campus
    {
        return Campus::create([
            'name' => $name,
            'Token' => $token,
            'code' => $code,
            'Current' => 0,
            'LineNotifyID' => '',
            'Client_ID' => '',
            'Client_Secret' => '',
            'LIFFID' => '',
            'LIFF_URL' => '',
            'URL' => '',
            'TelegramToken' => '',
            'TelegramChatID' => '',
            'TelegramURL' => '',
            'TeachLIFFID' => '',
            'TeachLIFF_URL' => '',
        ]);
    }

    private function makeUser(string $type, array $campusIds, array $attrs = [], array $rfidByCampus = []): User
    {
        static $seq = 0;
        $seq++;
        $user = User::create(array_merge([
            'LoginName' => "u6830_{$seq}@example.com",
            'Name' => "老師{$seq}",
            'PSW' => password_hash('Password123', PASSWORD_DEFAULT),
            'type' => $type,
            'status' => 'active',
        ], $attrs));
        foreach ($campusIds as $cid) {
            UserCampus::create([
                'UserID' => $user->id,
                'CampusID' => $cid,
                'Admin' => $type === 'D' ? 1 : 0,
                'Approved' => 1,
                'RFID' => $rfidByCampus[$cid] ?? null,
            ]);
        }

        return $user;
    }

    private function asUser(User $user)
    {
        $token = Str::random(40);
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addHours(2),
        ]);

        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ]);
    }

    private function card(User $user, int $campus): ?string
    {
        return DB::table('UserCampus')->where('UserID', $user->id)->where('CampusID', $campus)->value('RFID');
    }

    public function test_disabled_non_teacher_keeps_their_card_on_both_assignment_paths(): void
    {
        $a = $this->campusA->id;
        $staff = $this->makeUser('A', [$a], ['status' => 'suspended'], [$a => 'STAFF']);
        $teacher = $this->makeUser('T', [$a]);
        foreach ([['rfid_by_branch' => [$a => 'STAFF']], ['rfid' => 'STAFF']] as $payload) {
            $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$teacher->id}", $payload)->assertStatus(422);
            $this->assertSame('STAFF', $this->card($staff, $a));
            $this->assertNull($this->card($teacher, $a));
        }
    }

    public function test_status_only_reactivation_rechecks_retained_card_but_explicit_replacement_works(): void
    {
        $a = $this->campusA->id;
        $former = $this->makeUser('T', [$a], ['status' => 'suspended'], [$a => 'REUSED']);
        $owner = $this->makeUser('T', [$a], [], [$a => 'REUSED']);
        $url = "/api/v1/profiles/{$former->id}";
        $this->asUser($this->directorA)->putJson($url, ['status' => 'active'])->assertStatus(422);
        $this->assertSame('suspended', $former->fresh()->status);
        $this->assertSame('REUSED', $this->card($former, $a));
        $this->asUser($this->directorA)->putJson($url, ['status' => 'active', 'rfid' => 'REPLACEMENT'])->assertOk();
        $this->assertSame('REPLACEMENT', $this->card($former, $a));
        $this->assertSame('REUSED', $this->card($owner, $a));
    }

    public function test_foreign_card_conflict_prevents_partial_reactivation_without_exposing_or_rewriting_it(): void
    {
        $a = $this->campusA->id;
        $b = $this->campusB->id;
        $pending = $this->makeUser('T', [$a, $b], ['status' => 'pending'], [$b => 'PRIVATE-B']);
        $owner = $this->makeUser('T', [$b], [], [$b => 'PRIVATE-B']);
        DB::table('UserCampus')->where('UserID', $pending->id)->where('CampusID', $b)->update(['Approved' => 0]);
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$pending->id}", [
            'status' => 'active', 'rfid_by_branch' => [$a => 'A-NEW', $b => null],
        ])->assertStatus(422)->assertDontSee('PRIVATE-B');
        $this->assertSame('pending', $pending->fresh()->status);
        $this->assertNull($this->card($pending, $a));
        $this->assertSame('PRIVATE-B', $this->card($pending, $b));
        $this->assertSame('PRIVATE-B', $this->card($owner, $b));
    }

    public function test_editing_only_a_name_does_not_release_an_existing_card(): void
    {
        $a = $this->campusA->id;
        $teacher = $this->makeUser('T', [$a], ['status' => 'inactive'], [$a => 'OLD-A']);
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$teacher->id}", ['name' => '新姓名'])->assertOk();
        $this->assertSame('OLD-A', $this->card($teacher, $a));
    }

    public function test_changing_to_a_new_campus_does_not_transfer_an_old_card(): void
    {
        $a = $this->campusA->id;
        $b = $this->campusB->id;
        $teacher = $this->makeUser('T', [$a], [], [$a => 'LOCAL-A']);
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$teacher->id}", ['branch_id' => $b])->assertOk();
        $this->assertDatabaseHas('UserCampus', ['UserID' => $teacher->id, 'CampusID' => $b, 'RFID' => null]);
    }

    public function test_edit_form_resending_suspended_status_and_returning_one_card_preserves_the_other_card(): void
    {
        $a = $this->campusA->id;
        $b = $this->campusB->id;
        $teacher = $this->makeUser('T', [$a, $b], ['status' => 'suspended'], [$a => 'OLD-A', $b => 'OLD-B']);
        $admin = $this->makeUser('S', [$a, $b]);
        $url = "/api/v1/profiles/{$teacher->id}";
        $this->asUser($admin)->putJson($url, [
            'name' => '新姓名', 'status' => 'suspended', 'branch_id' => $a, 'multi_branches' => [$b],
        ])->assertOk();
        $this->assertSame('OLD-A', $this->card($teacher, $a));
        $this->assertSame('OLD-B', $this->card($teacher, $b));
        $this->asUser($admin)->putJson($url, ['rfid_by_branch' => [$a => '']])->assertOk();
        $this->assertNull($this->card($teacher, $a));
        $this->assertSame('OLD-B', $this->card($teacher, $b));
    }

    public function test_resending_an_unchanged_retained_card_saves_other_fields_but_a_new_card_is_refused(): void
    {
        $a = $this->campusA->id;
        $b = $this->campusB->id;
        $teacher = $this->makeUser('T', [$a, $b], ['status' => 'suspended'], [$a => 'OLD-A', $b => 'OLD-B']);
        $admin = $this->makeUser('S', [$a, $b]);
        $url = "/api/v1/profiles/{$teacher->id}";
        foreach ([['rfid_by_branch' => [$a => 'OLD-A', $b => 'OLD-B']], ['rfid' => 'OLD-A']] as $cards) {
            $this->asUser($admin)->putJson($url, ['phone' => '0900000000', 'status' => 'suspended'] + $cards)->assertOk();
            $this->assertSame('OLD-A', $this->card($teacher, $a));
            $this->assertSame('OLD-B', $this->card($teacher, $b));
        }
        $this->asUser($admin)->putJson($url, ['rfid_by_branch' => [$a => 'NEW-A', $b => '']])->assertStatus(422);
        $this->assertSame('OLD-A', $this->card($teacher, $a));
        $this->assertSame('OLD-B', $this->card($teacher, $b));
        $this->asUser($admin)->putJson($url, ['rfid_by_branch' => [$a => 'OLD-A', $b => '']])->assertOk();
        $this->assertSame('OLD-A', $this->card($teacher, $a));
        $this->assertNull($this->card($teacher, $b));
    }

    public function test_reactivation_with_a_retained_card_in_another_campus_keeps_distinct_campus_ownership(): void
    {
        $a = $this->campusA->id;
        $b = $this->campusB->id;
        $teacher = $this->makeUser('T', [$a, $b], ['status' => 'suspended'], [$b => 'MATCH']);
        $owner = $this->makeUser('T', [$a], [], [$a => 'MATCH']);
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$teacher->id}", ['status' => 'active'])->assertOk();
        $this->assertSame('active', $teacher->fresh()->status);
        $this->assertSame('MATCH', $this->card($teacher, $b));
        $this->assertSame('MATCH', $this->card($owner, $a));
    }

    public function test_suspending_teacher_automatically_clears_rfid_in_managed_campus_only_and_keeps_attendance_history(): void
    {
        $leaving = $this->makeUser(
            'T',
            [$this->campusA->id, $this->campusB->id],
            ['Name' => '離職老師'],
            [$this->campusA->id => 'CARD-RECYCLE-01', $this->campusB->id => 'CARD-CAMPUS-B']
        );
        TeacherSignIn::create([
            'TeacherID' => $leaving->id,
            'CampusID' => $this->campusA->id,
            'SignInDT' => '2026-12-20 09:00:00',
            'SignOutDT' => '2026-12-20 17:00:00',
        ]);

        // Edit dialog submits the teacher's existing rfid_by_branch alongside status=suspended.
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$leaving->id}", [
            'status' => 'suspended',
            'rfid_by_branch' => [
                (string) $this->campusA->id => 'CARD-RECYCLE-01',
                (string) $this->campusB->id => 'CARD-CAMPUS-B',
            ],
        ])->assertOk()
            ->assertJsonPath('status', 'suspended');

        $this->assertNull(
            DB::table('UserCampus')->where('UserID', $leaving->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
        // Unmanaged campus row must remain untouched (#4433 campus isolation).
        $this->assertSame(
            'CARD-CAMPUS-B',
            DB::table('UserCampus')->where('UserID', $leaving->id)->where('CampusID', $this->campusB->id)->value('RFID')
        );
        // Historical attendance rows must stay intact.
        $this->assertSame(1, TeacherSignIn::where('TeacherID', $leaving->id)->count());
    }

    public function test_assigning_card_still_held_by_suspended_or_inactive_teacher_releases_stale_card_and_allows_swipe(): void
    {
        // Pre-fix legacy state: disabled teachers still hold RFID cards in UserCampus.
        $suspended = $this->makeUser(
            'T',
            [$this->campusA->id, $this->campusB->id],
            ['Name' => '舊停用老師', 'status' => 'suspended'],
            [$this->campusA->id => 'CARD-RECYCLE-02', $this->campusB->id => 'CARD-RECYCLE-02']
        );
        $inactive = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '舊離職老師', 'status' => 'inactive'],
            [$this->campusA->id => 'CARD-RECYCLE-03']
        );
        $newTeacherA = $this->makeUser('T', [$this->campusA->id], ['Name' => '新老師甲']);
        $newTeacherB = $this->makeUser('T', [$this->campusA->id], ['Name' => '新老師乙']);

        // Path 1: rfid_by_branch reclaims card from suspended teacher at campusA only.
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$newTeacherA->id}", [
            'rfid_by_branch' => [(string) $this->campusA->id => 'CARD-RECYCLE-02'],
        ])->assertOk()
            ->assertJsonPath("rfid_by_branch.{$this->campusA->id}", 'CARD-RECYCLE-02');

        $this->assertNull(
            DB::table('UserCampus')->where('UserID', $suspended->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
        $this->assertSame(
            'CARD-RECYCLE-02',
            DB::table('UserCampus')->where('UserID', $suspended->id)->where('CampusID', $this->campusB->id)->value('RFID')
        );

        // Path 2: legacy single `rfid` payload reclaims card from legacy `inactive` teacher.
        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$newTeacherB->id}", [
            'rfid' => 'CARD-RECYCLE-03',
        ])->assertOk();

        $this->assertNull(
            DB::table('UserCampus')->where('UserID', $inactive->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
        $this->assertSame(
            'CARD-RECYCLE-03',
            DB::table('UserCampus')->where('UserID', $newTeacherB->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );

        // Newly assigned active teacher can immediately clock in via RFID reader.
        $this->withHeaders(['Authorization' => 'Bearer tok-campus-a-6830'])
            ->postJson('/api/v1/swipe-rfid', [
                'branch_code' => 'campus-a-6830',
                'rfid' => 'CARD-RECYCLE-02',
            ])->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'teacher')
            ->assertJsonPath('teacher.id', $newTeacherA->id);

        $this->assertSame(1, TeacherSignIn::where('TeacherID', $newTeacherA->id)->count());
        $this->assertSame(0, TeacherSignIn::where('TeacherID', $suspended->id)->count());
    }

    public function test_assigning_card_held_by_another_active_teacher_still_returns_422_without_partial_writes(): void
    {
        $activeHolder = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '在職老師甲'],
            [$this->campusA->id => 'CARD-ACTIVE-01']
        );
        $otherActive = $this->makeUser('T', [$this->campusA->id], ['Name' => '在職老師乙']);

        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$otherActive->id}", [
            'name' => '不應被寫入的新名字',
            'rfid_by_branch' => [(string) $this->campusA->id => 'CARD-ACTIVE-01'],
        ])->assertStatus(422);

        $this->assertSame('在職老師乙', $otherActive->fresh()->Name);
        $this->assertSame(
            'CARD-ACTIVE-01',
            DB::table('UserCampus')->where('UserID', $activeHolder->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
        $this->assertNull(
            DB::table('UserCampus')->where('UserID', $otherActive->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
    }

    public function test_swipe_rfid_ignores_leftover_suspended_teacher_row_and_clocks_in_active_teacher(): void
    {
        // Even if a pre-fix suspended row exists with a lower UserCampus ID, active teacher swipe must succeed.
        $suspended = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '殘留停用帳號', 'status' => 'suspended'],
            [$this->campusA->id => 'CARD-SHADOW-01']
        );
        $active = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '現任老師', 'status' => 'active'],
            [$this->campusA->id => 'CARD-SHADOW-01']
        );

        $this->withHeaders(['Authorization' => 'Bearer tok-campus-a-6830'])
            ->postJson('/api/v1/swipe-rfid', [
                'branch_code' => 'campus-a-6830',
                'rfid' => 'CARD-SHADOW-01',
            ])->assertCreated()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('type', 'teacher')
            ->assertJsonPath('teacher.id', $active->id);

        $this->assertSame(1, TeacherSignIn::where('TeacherID', $active->id)->count());
        $this->assertSame(0, TeacherSignIn::where('TeacherID', $suspended->id)->count());
    }

    public function test_reactivating_suspended_teacher_cannot_reclaim_card_already_assigned_to_active_teacher(): void
    {
        $returning = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '復職老師', 'status' => 'suspended']
        );
        $active = $this->makeUser(
            'T',
            [$this->campusA->id],
            ['Name' => '目前持卡老師'],
            [$this->campusA->id => 'CARD-TAKEN-01']
        );

        $this->asUser($this->directorA)->putJson("/api/v1/profiles/{$returning->id}", [
            'status' => 'active',
            'rfid_by_branch' => [(string) $this->campusA->id => 'CARD-TAKEN-01'],
        ])->assertStatus(422);

        $this->assertSame('suspended', $returning->fresh()->status);
        $this->assertSame(
            'CARD-TAKEN-01',
            DB::table('UserCampus')->where('UserID', $active->id)->where('CampusID', $this->campusA->id)->value('RFID')
        );
    }
}
