<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** E-OPS-TRUST: campus isolation + Decision Center shape. */
class DirectorOperationsTrustApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_operations_trust_requires_campus_and_isolates(): void
    {
        $token = $this->directorToken([1], 'ops-trust-dir@example.com');
        $h = $this->authHeaders($token);
        $this->withHeaders($h)->getJson('/api/v1/director/operations-trust')->assertStatus(422);
        $this->withHeaders($h)->getJson('/api/v1/director/operations-trust?branch_id=2')->assertForbidden();
    }

    public function test_operations_trust_returns_decision_center_scoped_to_campus(): void
    {
        $this->seedStranded(96001, 1, 3, 500);
        $this->seedStranded(96002, 2, 7, 900); // other campus noise

        $json = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-scope@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data');

        $this->assertSame(1, (int) $json['branch_id']);
        $this->assertSame(3, (int) $json['revenue']['stranded_sessions']);
        $this->assertEqualsWithDelta(1500.0, (float) $json['revenue']['stranded_amount'], 0.5);
        $this->assertSame(1, (int) $json['retention']['dormant_prepaid_students']);
        $this->assertArrayNotHasKey('trust', $json);

        $dc = $json['decision_center'];
        $this->assertLessThan(100, (int) $dc['score']);
        $this->assertSame('red', $dc['status']);
        $this->assertLessThanOrEqual(45, (int) $dc['score'], 'stranded Critical must hard-cap score');
        $this->assertTrue((bool) ($dc['score_rules']['critical_uses_hard_cap'] ?? false));
        $this->assertGreaterThanOrEqual(1, (int) ($dc['critical_count'] ?? 0));
        $keys = collect($dc['decisions'])->pluck('key')->all();
        $this->assertContains('stranded_paid', $keys);
        $this->assertContains('dormant_hold', $keys);
        $this->assertNotContains('invoice', $keys);
        foreach ($dc['decisions'] as $d) {
            foreach (['why', 'next_step', 'action_label', 'target'] as $f) {
                $this->assertNotEmpty($d[$f]);
            }
            $this->assertSame('director', $d['owner']);
            if (in_array($d['key'], ['stranded_paid', 'dormant_hold'], true)) {
                $this->assertTrue((bool) ($d['has_drilldown'] ?? false));
                $this->assertIsArray($d['people'] ?? null);
                $this->assertNotEmpty($d['people']);
                $person = $d['people'][0];
                foreach (['student_class_id', 'student_id', 'student_name', 'why', 'next_step'] as $pf) {
                    $this->assertArrayHasKey($pf, $person);
                }
                $this->assertArrayNotHasKey('phone', $person);
                $this->assertArrayNotHasKey('email', $person);
            }
        }
    }

    /** #6894: with no lesson at all in the next 7 days the cap stays, but it is the empty week's, not the reminder's. */
    public function test_empty_week_hard_caps_and_stranded_does_not(): void
    {
        $this->seedStranded(96011, 1, 2, 400);

        $dc = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-cap@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');

        $this->assertSame('red', $dc['status']);
        $this->assertLessThanOrEqual(45, (int) $dc['score']);
        $caps = collect($dc['score_rules']['hard_caps'] ?? [])->pluck('key')->all();
        $this->assertSame(['calendar_empty_week'], $caps);
    }

    /** #6894: lessons left with nothing planned ahead is a routine to-do. One of them must not read as 45/100 in red. */
    public function test_stranded_and_dormant_alone_are_reminders_that_do_not_lower_the_score(): void
    {
        $this->seedCoverage(96040);
        $subject = DB::table('Subject')->insertGetId(['School_id' => 1, 'Grade_no' => 1, 'Subject_Name' => '數學', 'CampusID' => null]);
        $this->seedStranded(96041, 1, 3, 500, $subject);

        $dc = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-todo@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');

        $byKey = collect($dc['decisions'])->keyBy('key');
        $this->assertSame(['dormant_hold', 'stranded_paid'], $byKey->keys()->sort()->values()->all());
        $this->assertSame([], $dc['score_rules']['hard_caps']);
        $this->assertSame(0, (int) $dc['score_rules']['soft_penalty']);
        $this->assertSame(100, (int) $dc['score']);
        $this->assertSame('green', $dc['status']);
        $this->assertSame(0, (int) $dc['critical_count']);
        $this->assertSame(2, (int) $dc['warning_count']);
        $this->assertSame('warning', $byKey['stranded_paid']['severity']);
        $this->assertSame('schedule_followup', $byKey['stranded_paid']['risk_kind']);
        // The card names the course, so the director does not have to open the list to learn which one.
        $this->assertSame('數學', $byKey['stranded_paid']['people'][0]['subject_name']);
        $this->assertSame('數學', $byKey['dormant_hold']['people'][0]['subject_name']);
        $this->assertSame(3, (int) $byKey['stranded_paid']['people'][0]['remaining_sessions']);
    }

    /** #6894: directors read these strings. No internal or English jargon. */
    public function test_decision_center_text_is_plain_chinese(): void
    {
        $this->seedStranded(96051, 1, 2, 400); // also an empty week: covers the critical headline

        $withEmptyWeek = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-words@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');
        $this->seedCoverage(96052);
        $remindersOnly = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-words2@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');

        foreach ([$withEmptyWeek, $remindersOnly] as $dc) {
            $texts = array_merge([$dc['headline']], $dc['policy_notes']);
            foreach ($dc['decisions'] as $d) {
                array_push($texts, $d['title'], $d['why'], $d['next_step'], $d['action_label']);
                foreach ($d['people'] as $person) {
                    array_push($texts, $person['why'], $person['next_step']);
                }
            }
            foreach ($texts as $text) {
                $this->assertDoesNotMatchRegularExpression('/owner|critical|score|dormant|硬門檻|封頂/i', $text);
            }
        }
        $this->assertStringContainsString('2 件', $remindersOnly['headline']);
        $this->assertStringContainsString('不是資料出錯', $remindersOnly['headline']);
    }

    public function test_dormant_alone_is_soft_warning_not_hard_cap(): void
    {
        // Coverage filler so empty-week Critical hard-cap does not fire.
        DB::table('Student')->insert([
            'id' => 96020, 'name' => 'Coverage Filler', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
        ]);
        $coverSc = DB::table('StudentClass')->insertGetId([
            'StudentID' => 96020, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 300, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(10)->toDateTimeString(),
            'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 0, 'UsedSessions' => 8, 'Stop' => 0, 'ScheduleMode' => 'date',
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $coverSc,
            'SessionDate' => now()->addDay()->toDateString(),
            'StartTime' => '23:00:00',
            'EndTime' => '23:50:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        // Prepaid student with a session after 14d horizon → retention dormant without stranded Critical.
        DB::table('Student')->insert([
            'id' => 96021, 'name' => 'Dormant Soft', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
        ]);
        $scId = DB::table('StudentClass')->insertGetId([
            'StudentID' => 96021, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 500, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(40)->toDateTimeString(),
            'SessionCount' => 10, 'SessionDuration' => 60,
            'RemainingSessions' => 4, 'UsedSessions' => 6, 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $scId,
            'SessionDate' => now()->addDays(20)->toDateString(),
            'StartTime' => '23:00:00',
            'EndTime' => '23:50:00',
            'Status' => 'scheduled',
            'Note' => '',
        ]);

        $dc = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-dorm@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');

        $keys = collect($dc['decisions'])->pluck('key')->all();
        $this->assertContains('dormant_hold', $keys);
        $this->assertNotContains('stranded_paid', $keys);
        $caps = $dc['score_rules']['hard_caps'] ?? [];
        $this->assertSame([], $caps);
        $this->assertTrue((bool) ($dc['score_rules']['dormant_is_retention_hold'] ?? false));
        $this->assertTrue((bool) ($dc['score_rules']['dormant_does_not_block_green'] ?? false));
        $this->assertSame('green', $dc['status'], 'legitimate dormant retention_hold must allow green');
        $this->assertGreaterThanOrEqual(90, (int) $dc['score']);
        $this->assertGreaterThan(45, (int) $dc['score'], 'dormant must not hard-cap like Critical');
    }

    public function test_divergent_and_duplicate_cards_expose_people_and_action_targets(): void
    {
        DB::table('Student')->insert([
            'id' => 96031, 'name' => 'Divergent Student', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
        ]);
        DB::table('StudentClass')->insert([
            'StudentID' => 96031, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 500, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(20)->toDateTimeString(),
            'SessionCount' => 10, 'SessionDuration' => 60,
            'RemainingSessions' => 7, 'UsedSessions' => 2, 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);

        // Coverage + cross-contract duplicate pair (attended same slot, two StudentClass).
        DB::table('Student')->insert([
            'id' => 96032, 'name' => 'Dup Student', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
        ]);
        $scA = DB::table('StudentClass')->insertGetId([
            'StudentID' => 96032, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 400, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(30)->toDateTimeString(),
            'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 0, 'UsedSessions' => 8, 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
        $scB = DB::table('StudentClass')->insertGetId([
            'StudentID' => 96032, 'GradeID' => 1, 'SubjectID' => 2, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 400, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(10)->toDateTimeString(),
            'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 3, 'UsedSessions' => 5, 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
        $day = now()->subDays(2)->toDateString();
        DB::table('ClassSession')->insert([
            ['StudentClassID' => $scA, 'SessionDate' => $day, 'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'attended', 'Note' => ''],
            ['StudentClassID' => $scB, 'SessionDate' => $day, 'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'attended', 'Note' => ''],
            // keep next-7d coverage so empty-week hard-cap does not fire
            ['StudentClassID' => $scB, 'SessionDate' => now()->addDay()->toDateString(), 'StartTime' => '23:00:00', 'EndTime' => '23:50:00', 'Status' => 'scheduled', 'Note' => ''],
        ]);

        $dc = $this->withHeaders($this->authHeaders($this->directorToken([1], 'ops-trust-people@example.com')))
            ->getJson('/api/v1/director/operations-trust?branch_id=1')
            ->assertOk()
            ->json('data.decision_center');

        $byKey = collect($dc['decisions'])->keyBy('key');
        $this->assertTrue($byKey->has('ledger_divergent'));
        $this->assertTrue((bool) $byKey['ledger_divergent']['has_drilldown']);
        $this->assertNotEmpty($byKey['ledger_divergent']['people']);
        $this->assertSame('course-mgmt', $byKey['ledger_divergent']['target']);

        $this->assertTrue($byKey->has('calendar_duplicate'));
        $this->assertSame('duplicate-review', $byKey['calendar_duplicate']['target']);
        $this->assertTrue((bool) $byKey['calendar_duplicate']['has_drilldown']);
        $this->assertNotEmpty($byKey['calendar_duplicate']['people']);
        $this->assertArrayNotHasKey('phone', $byKey['calendar_duplicate']['people'][0]);
    }

    /** @return array<string,string> */
    private function authHeaders(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    private function directorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName, 'Name' => 'Ops Trust 主任', 'PSW' => 'secret',
            'type' => 'A', 'phone' => 923456700 + random_int(1, 99),
        ]);
        foreach ($campusIds as $campusId) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    /** A date-mode course with a lesson tomorrow, so the empty-week cap does not fire. */
    private function seedCoverage(int $studentId): void
    {
        DB::table('Student')->insert([
            'id' => $studentId, 'name' => 'Coverage Filler', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
        ]);
        $course = DB::table('StudentClass')->insertGetId([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => 300, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(10)->toDateTimeString(),
            'SessionCount' => 8, 'SessionDuration' => 60,
            'RemainingSessions' => 0, 'UsedSessions' => 8, 'Stop' => 0, 'ScheduleMode' => 'date',
        ]);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $course, 'SessionDate' => now()->addDay()->toDateString(),
            'StartTime' => '23:00:00', 'EndTime' => '23:50:00', 'Status' => 'scheduled', 'Note' => '',
        ]);
    }

    private function seedStranded(int $studentId, int $campusId, int $remaining, int $rate, int $subjectId = 1): void
    {
        DB::table('Student')->insert([
            'id' => $studentId, 'name' => "Trust {$campusId}", 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1,
        ]);
        DB::table('StudentClass')->insert([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => $subjectId, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0,
            'Paid' => 1, 'Rate' => $rate, 'ClassType' => 'one_on_one',
            'StartDate' => now()->subDays(40)->toDateTimeString(),
            'SessionCount' => $remaining + 5, 'SessionDuration' => 60,
            'RemainingSessions' => $remaining, 'UsedSessions' => 5, 'Stop' => 0, 'ScheduleMode' => 'count',
        ]);
    }
}
