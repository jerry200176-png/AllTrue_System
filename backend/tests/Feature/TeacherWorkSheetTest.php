<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\TeacherSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\StaffCapabilityAuthorizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TeacherWorkSheetTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/teacher-attendance/work-sheets';
    private const ROW = ['date' => '2028-02-29', 'start' => '08:00', 'end' => '12:30', 'reason' => '整日忘記帶卡', 'note' => '已核對'];
    private User $director;
    private User $teacher;
    private array $scope;
    private array $draft;

    protected function setUp(): void
    {
        parent::setUp();
        Campus::factory()->create(['id' => 757011, 'name' => '東校']);
        Campus::factory()->create(['id' => 757022, 'name' => '西校']);
        $this->director = $this->member('D', 757011);
        $this->teacher = $this->member('T', 757011);
        $this->scope = ['campus_id' => 757011, 'teacher_id' => $this->teacher->id, 'year_month' => '2028-02'];
        $this->draft = $this->scope + ['base_version' => 0, 'entries' => [self::ROW]];
    }

    private function member(string $type, int $campus, int $approved = 1): User
    {
        $name = uniqid('員工');
        $u = User::create(['type' => $type, 'LoginName' => $name, 'Name' => $name, 'PSW' => 'unused', 'MustChangePassword' => false]);
        UserCampus::create(['UserID' => $u->id, 'CampusID' => $campus, 'Admin' => (int) ($type === 'D'), 'Approved' => $approved]);
        return $u;
    }

    private function auth(User $user): array
    {
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);
        return ['Authorization' => "Bearer {$raw}"];
    }

    private function read(array $scope, array $headers)
    {
        return $this->getJson(self::URL.'?'.http_build_query($scope), $headers);
    }

    public function test_an_employee_without_punches_is_available_and_only_review_versions_are_written(): void
    {
        $h = $this->auth($this->director);
        $peer = $this->member('T', 757011);
        $punch = TeacherSignIn::create(['TeacherID' => $peer->id, 'CampusID' => 757011, 'SignInDT' => '2028-02-29 08:00:00',
            'MDT' => '2028-02-29 08:00:00', 'Source' => 'rfid', 'Status' => 'normal']);
        $before = $punch->fresh()->getAttributes();
        $url = self::URL.'/staff?campus_id=757011&year_month=2028-02';
        $this->getJson($url, $h)->assertOk()->assertJsonPath('campus_name', '東校')->assertJsonCount(3, 'staff')
            ->assertJsonFragment(['teacher_id' => $this->teacher->id, 'name' => $this->teacher->Name, 'version' => 0])
            ->assertJsonMissingPath('staff.0.phone')->assertJsonMissingPath('staff.0.LoginName');
        $this->read($this->scope, $h)->assertOk()->assertJsonPath('sheet', null)->assertJsonPath('latest_version', 0);
        $this->postJson(self::URL, $this->draft, $h)->assertCreated()->assertJsonPath('sheet.version', 1)
            ->assertJsonPath('sheet.saved_by', $this->director->Name)->assertJsonPath('sheet.entries.0.reason', self::ROW['reason']);
        $this->getJson($url, $h)->assertOk()->assertJsonFragment(['teacher_id' => $this->teacher->id, 'version' => 1]);
        $this->assertDatabaseHas('teacher_work_sheets', $this->scope + ['version' => 1, 'saved_by' => $this->director->id]);
        $this->assertSame($before, $punch->fresh()->getAttributes());
        $this->assertDatabaseCount('TeacherSingIn', 1);
        foreach (['StudentSingIn', 'teacher_signin_adjustments', 'teacher_signin_correction_requests',
            'teacher_attendance_month_closes', 'payroll_runs', 'payroll_run_lines', 'payroll_month_status'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_no_silent_overwrite_on_concurrent_submit_or_retry_and_old_versions_remain_readable(): void
    {
        $a = $this->auth($this->director);
        $b = $this->auth($this->member('D', 757011));
        $this->postJson(self::URL, $this->draft, $a)->assertCreated();
        $this->postJson(self::URL, $this->draft, $a)->assertOk()->assertJsonPath('latest_version', 1);
        $edit = $this->draft;
        $edit['entries'][0]['end'] = '11:30';
        $this->postJson(self::URL, $edit, $b)->assertConflict()->assertJsonPath('latest_version', 1);
        $edit['base_version'] = 1;
        $this->postJson(self::URL, $edit, $b)->assertCreated()->assertJsonPath('latest_version', 2);
        $this->postJson(self::URL, $this->draft, $a)->assertConflict();
        $this->read($this->scope, $a)->assertJsonPath('sheet.entries.0.end', '11:30');
        $this->read($this->scope + ['version' => 1], $a)->assertOk()
            ->assertJsonPath('latest_version', 2)->assertJsonPath('sheet.entries.0.end', '12:30');
        $this->read($this->scope + ['version' => 3], $a)->assertNotFound();
        $this->assertDatabaseCount('teacher_work_sheets', 2);
    }

    public function test_reads_writes_and_roster_require_director_or_headquarters_with_explicit_campus(): void
    {
        $url = self::URL.'/staff?campus_id=757011&year_month=2028-02';
        $this->getJson($url)->assertUnauthorized();
        foreach ([$this->teacher, $this->member('D', 757022), $this->member('D', 757011, 0)] as $other) {
            $headers = $this->auth($other);
            $this->getJson($url, $headers)->assertForbidden();
            $this->read($this->scope, $headers)->assertForbidden();
            $this->postJson(self::URL, $this->draft, $headers)->assertForbidden();
        }
        $hq = $this->auth($this->member('S', 757022));
        $this->getJson(self::URL.'/staff?year_month=2028-02', $hq)->assertUnprocessable();
        $this->getJson($url, $hq)->assertOk();
        $this->postJson(self::URL, $this->draft, $hq)->assertCreated();
        $this->read($this->scope, $hq)->assertOk();
    }

    public function test_campus_membership_is_required_for_the_subject_even_for_a_multi_campus_director(): void
    {
        $h = $this->auth($this->director);
        UserCampus::create(['CampusID' => 757022, 'UserID' => $this->director->id, 'Admin' => 1, 'Approved' => 1]);
        foreach ([$this->member('T', 757022), $this->member('T', 757011, 0), $this->member('S', 757011), $this->member('U', 757011)] as $other) {
            $change = ['teacher_id' => $other->id];
            $this->read($change + $this->scope, $h)->assertNotFound();
            $this->postJson(self::URL, $change + $this->draft, $h)->assertNotFound();
            $this->getJson(self::URL.'/staff?campus_id=757011&year_month=2028-02', $h)->assertOk()->assertJsonMissing(['name' => $other->Name]);
        }
        $this->postJson(self::URL, $this->draft, $h)->assertCreated();
        UserCampus::create(['CampusID' => 757022, 'UserID' => $this->teacher->id, 'Approved' => 1]);
        foreach ([['campus_id' => 757022], ['teacher_id' => $this->director->id], ['year_month' => '2028-03']] as $change) {
            $this->read($change + $this->scope, $h)->assertOk()->assertJsonPath('latest_version', 0);
        }
        DB::table('UserCampus')->where('UserID', $this->teacher->id)->where('CampusID', 757011)->update(['Approved' => 0]);
        $this->read($this->scope, $h)->assertNotFound();
        $this->postJson(self::URL, $this->draft, $h)->assertNotFound();
    }

    public function test_revisions_preserve_numeric_text_and_do_not_admit_a_non_operational_campus(): void
    {
        $headers = $this->auth($this->director);
        $first = $this->draft;
        $first['entries'][0]['note'] = '012';
        $this->postJson(self::URL, $first, $headers)->assertCreated();
        $first['base_version'] = 1;
        $first['entries'][0]['note'] = '12';
        $this->postJson(self::URL, $first, $headers)->assertCreated()->assertJsonPath('sheet.entries.0.note', '12');
        DB::table('Campus')->where('id', 757011)->update(['is_test' => true]);
        $this->getJson(self::URL.'/staff?campus_id=757011&year_month=2028-02', $headers)->assertNotFound();
        $this->read($this->scope, $headers)->assertNotFound();
        $this->postJson(self::URL, $this->draft, $headers)->assertNotFound();
    }

    private function link(int $campus): void
    {
        DB::table('user_capability_grants')->insert([
            'user_id' => $this->teacher->id, 'capability' => StaffCapabilityAuthorizer::CAP_DIRECTOR,
            'campus_id' => $campus, 'granted_by' => $this->director->id, 'granted_at' => now(),
        ]);
    }

    public function test_linked_teacher_and_director_cannot_start_two_histories_for_one_month(): void
    {
        $headers = $this->auth($this->member('D', 757011));
        $director = ['teacher_id' => $this->director->id];
        $url = self::URL.'/staff?campus_id=757011&year_month=2028-02';
        $this->link(757011);
        $this->getJson($url, $headers)->assertOk()->assertJsonMissing($director)
            ->assertJsonFragment(['teacher_id' => $this->teacher->id]);
        $this->read($director + $this->scope, $headers)->assertNotFound();
        $this->postJson(self::URL, $director + $this->draft, $headers)->assertNotFound();
        $this->postJson(self::URL, $this->draft, $headers)->assertCreated();
        $this->postJson(self::URL, $director + $this->draft, $headers)->assertNotFound();
        $this->assertDatabaseCount('teacher_work_sheets', 1);
        DB::table('user_capability_grants')->where('user_id', $this->teacher->id)->update(['revoked_at' => now()]);
        $this->getJson($url, $headers)->assertOk()->assertJsonFragment($director);
    }

    public function test_an_existing_director_revision_survives_linking_and_a_grant_alone_never_adds_campus_access(): void
    {
        $headers = $this->auth($this->member('D', 757011));
        $director = ['teacher_id' => $this->director->id];
        $this->postJson(self::URL, $director + $this->draft, $headers)->assertCreated();
        $this->link(757011);
        $this->read($director + $this->scope, $headers)->assertOk()->assertJsonPath('latest_version', 1);
        $this->postJson(self::URL, $this->draft, $headers)->assertNotFound();
        $this->read(['year_month' => '2028-03'] + $this->scope, $headers)->assertOk()->assertJsonPath('latest_version', 0);

        $west = $this->auth($this->member('D', 757022));
        UserCampus::create(['CampusID' => 757022, 'UserID' => $this->director->id, 'Approved' => 1]);
        $this->link(757022);
        $this->getJson(self::URL.'/staff?campus_id=757022&year_month=2028-02', $west)
            ->assertOk()->assertJsonFragment($director)->assertJsonMissing(['teacher_id' => $this->teacher->id]);
        $this->postJson(self::URL, ['campus_id' => 757022] + $this->draft, $west)->assertNotFound();
    }

    public function test_two_sheets_from_before_linking_leave_only_the_teacher_sheet_writable_and_director_history_readable(): void
    {
        $headers = $this->auth($this->member('D', 757011));
        $director = ['teacher_id' => $this->director->id];
        $initial = ['entries' => [['note' => '連結前的主任表'] + self::ROW]];
        $this->postJson(self::URL, $director + $initial + $this->draft, $headers)->assertCreated();
        $this->postJson(self::URL, $this->draft, $headers)->assertCreated();
        $this->link(757011);
        $this->getJson(self::URL.'/staff?campus_id=757011&year_month=2028-02', $headers)
            ->assertOk()->assertJsonMissing($director)
            ->assertJsonFragment(['teacher_id' => $this->teacher->id, 'has_director_history' => true]);
        $second = ['base_version' => 1, 'entries' => [['note' => '修訂'] + self::ROW]] + $this->draft;
        $this->postJson(self::URL, $director + $second, $headers)->assertNotFound();
        $this->postJson(self::URL, ['director_history' => 1] + $second, $headers)->assertUnprocessable();
        $this->postJson(self::URL, $second, $headers)->assertCreated()->assertJsonPath('sheet.version', 2);
        $preview = ['director_history' => 1] + $this->scope;
        $this->read($preview, $headers)->assertOk()->assertJsonPath('director_history', true)
            ->assertJsonPath('sheet.entries.0.note', '連結前的主任表')->assertJsonPath('latest_version', 1);
        $this->read(['version' => 2] + $preview, $headers)->assertNotFound();
        $this->read(['year_month' => '2028-03'] + $preview, $headers)->assertNotFound();
        $this->read($this->scope, $headers)->assertOk()->assertJsonPath('sheet.entries.0.note', '修訂');
        DB::table('user_capability_grants')->where('user_id', $this->teacher->id)->update(['revoked_at' => now()]);
        $this->read($preview, $headers)->assertNotFound();
        $this->read($director + $this->scope, $headers)->assertOk()->assertJsonPath('sheet.entries.0.note', '連結前的主任表');
        $this->assertDatabaseCount('teacher_work_sheets', 3);
    }

    public function test_withdrawal_is_an_explicit_revision_not_a_deletion_or_an_implicit_blank(): void
    {
        $headers = $this->auth($this->director);
        $blank = ['withdraw' => true, 'entries' => []];
        $this->postJson(self::URL, $blank + $this->draft, $headers)->assertUnprocessable();
        $this->postJson(self::URL, ['withdraw' => true] + $this->draft, $headers)->assertUnprocessable();
        $this->postJson(self::URL, $this->draft, $headers)->assertCreated();
        $draft = ['base_version' => 1] + $this->draft;
        $this->postJson(self::URL, ['entries' => []] + $draft, $headers)->assertUnprocessable();
        $this->postJson(self::URL, $blank + $draft, $headers)->assertCreated()
            ->assertJsonPath('sheet.version', 2)->assertJsonPath('sheet.entries', [])->assertJsonPath('sheet.withdrawn', true);
        $this->postJson(self::URL, $blank + $draft, $headers)->assertOk()->assertJsonPath('latest_version', 2);
        $this->read(['version' => 1] + $this->scope, $headers)->assertOk()
            ->assertJsonPath('sheet.entries.0.reason', self::ROW['reason'])->assertJsonPath('sheet.withdrawn', false);
        $this->postJson(self::URL, ['base_version' => 2] + $this->draft, $headers)->assertCreated()
            ->assertJsonPath('sheet.withdrawn', false)->assertJsonPath('latest_version', 3);
        $this->postJson(self::URL, $blank + $draft, $headers)->assertConflict()->assertJsonPath('latest_version', 3);
        $this->assertDatabaseCount('teacher_work_sheets', 3);
        $this->assertDatabaseCount('TeacherSingIn', 0);
        $this->assertDatabaseCount('payroll_runs', 0);
    }

    public function test_an_overfull_month_is_rejected_without_truncating_or_replacing_the_saved_version(): void
    {
        $headers = $this->auth($this->director);
        $entries = [];
        for ($i = 0; $i < 125; ++$i) {
            $entries[] = [
                'date' => sprintf('2028-02-%02d', 1 + intdiv($i, 5)),
                'start' => sprintf('%02d:00', 8 + $i % 5),
                'end' => sprintf('%02d:00', 9 + $i % 5),
            ] + self::ROW;
        }
        $this->postJson(self::URL, ['entries' => array_slice($entries, 0, 124)] + $this->draft, $headers)
            ->assertCreated()->assertJsonCount(124, 'sheet.entries');
        $this->postJson(self::URL, ['entries' => $entries, 'base_version' => 1] + $this->draft, $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('entries');
        $this->read($this->scope, $headers)->assertOk()->assertJsonCount(124, 'sheet.entries')->assertJsonPath('latest_version', 1);
        $this->assertDatabaseCount('teacher_work_sheets', 1);
    }

    public function test_invalid_rows_never_create_a_partial_sheet(): void
    {
        $h = $this->auth($this->director);
        $row = self::ROW;
        foreach ([['date' => '2028-02-30'], ['date' => '2028-01-31'], ['end' => '08:00'], ['end' => '06:15'],
            ['reason' => '   '], ['note' => str_repeat('x', 501)], ['start' => '24:00'], ['teacher_id' => 757022]] as $bad) {
            $this->postJson(self::URL, ['entries' => [$bad + $row]] + $this->draft, $h)->assertUnprocessable();
        }
        foreach ([['entries' => []], ['entries' => [$row, ['start' => '10:00'] + $row]], ['base_version' => null],
            ['year_month' => '2028-13'], ['teacher_id' => 0], ['campus_id' => null]] as $bad) {
            $this->postJson(self::URL, $bad + $this->draft, $h)->assertUnprocessable();
        }
        $this->assertDatabaseCount('teacher_work_sheets', 0);
        $this->postJson(self::URL, ['entries' => [['start' => '12:30', 'end' => '17:00', 'note' => null] + $row, $row]] + $this->draft, $h)
            ->assertCreated()->assertJsonPath('sheet.entries.0.start', '08:00')->assertJsonPath('sheet.entries.1.end', '17:00');
    }
}
