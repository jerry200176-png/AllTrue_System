<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** in-app #442: a count-mode shared package is one obligation, so the slip from any member is the package's one slip. */
class SharedPackageSlipOneSlipTest extends TestCase
{
    use RefreshDatabase;

    private function package(string $mode = 'count', int $sessions = 10): array
    {
        $campus = CampusFactory::new()->create();
        $student = Student::create(['name' => '學生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now()]);
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => $campus->id, 'name' => '英數方案',
            'total_sessions' => $sessions, 'remaining_sessions' => $sessions, 'used_sessions' => 0,
            'rate' => 1650, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        foreach ([1 => '國文', 2 => '英文'] as $sid => $name) {
            DB::table('Subject')->updateOrInsert(['id' => $sid], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        \Illuminate\Support\Facades\Cache::store('array')->flush();
        $members = [];
        foreach ([1, 2] as $id) {
            $members[] = StudentClass::create([
                'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $id, 'TeacherID' => 1,
                'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(3)->toDateString(),
                'TotalHours' => 0, 'SessionCount' => $sessions, 'RemainingSessions' => $sessions, 'UsedSessions' => 0,
                'Rate' => 1650, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
                'PackageID' => $pkg->id, 'ScheduleMode' => $mode, 'MDate' => now(),
            ]);
        }
        $u = User::create(['LoginName' => 'dir_' . Str::random(8), 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345678, 'password_changed_at' => now()]);
        DB::table('UserCampus')->insert(['UserID' => $u->id, 'CampusID' => $campus->id, 'Admin' => 1, 'Approved' => 1]);
        $tok = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $u->id, 'token' => $tok, 'expires_at' => now()->addDays(7)]);

        return [$members, $tok];
    }

    public function test_slip_from_either_member_is_the_one_package_slip(): void
    {
        [$members, $tok] = $this->package();
        foreach ($members as $m) {
            $res = $this->withHeaders(['Authorization' => "Bearer {$tok}", 'Accept' => 'application/json'])
                ->getJson("/api/v1/alerts/tuition-slip/{$m->ID}")->assertOk();
            $this->assertSame(16500, $res->json('charge'));
            $this->assertSame('國文、英文', $res->json('subject'));
            $this->assertNull($res->json('charged_sessions'), 'the amount covers every member, not one course');
        }
    }

    /** #6573: a package member's amount is an estimate (Rate x lessons); with the slip's real snapshot it is still never sent. */
    public function test_a_package_member_slip_with_no_bill_is_not_sent_to_parents(): void
    {
        \Illuminate\Support\Facades\Http::fake(['api.line.me/*' => \Illuminate\Support\Facades\Http::response([], 200)]);
        [[$member], $tok] = $this->package();
        $campusId = (int) $member->student->CampusID;
        DB::table('Campus')->where('id', $campusId)->update(['messaging_channel_token' => 'tok']);
        \App\Models\StudentLineBinding::create([
            'student_id' => $member->StudentID, 'line_user_id' => 'Uparent1', 'campus_id' => $campusId,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
        $url = "/api/v1/alerts/tuition-slip/{$member->ID}";
        $slip = $this->withToken($tok)->getJson($url)->assertOk()->json();
        $this->assertSame(1, $slip['parent_line_bound']);

        $this->withToken($tok)->postJson("{$url}/send-to-parents", ['snapshot' => $slip['send_snapshot']])
            ->assertStatus(422)->assertJsonPath('code', 'slip_not_confirmed');
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_monthly_package_member_slip_keeps_its_own_subject(): void
    {
        [$members, $tok] = $this->package('date');
        $res = $this->withHeaders(['Authorization' => "Bearer {$tok}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/alerts/tuition-slip/{$members[0]->ID}");
        $this->assertNotSame('國文、英文', $res->json('subject'));
    }

    private function addSlipSession(StudentClass $course, int $day, string $status = 'scheduled'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => now()->addDays($day)->toDateString(),
            'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => $status,
        ]);
    }

    public function test_either_member_shows_the_same_ordered_subjects_and_dates_without_changing_money(): void
    {
        [[$first, $second], $token] = $this->package();
        $later = $this->addSlipSession($first, 3);
        $earlier = $this->addSlipSession($second, 1);
        $this->addSlipSession($second, 2, 'cancelled');
        foreach ([$first, $second] as $member) {
            $response = $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$member->ID}")
                ->assertOk()->assertJsonPath('subject', '國文、英文')
                ->assertJsonPath('charge', 16500)->assertJsonPath('remaining_sessions', 10)
                ->assertJsonPath('charged_sessions', null)->assertJsonCount(2, 'sessions');
            $rows = $response->json('sessions');
            $this->assertSame([$earlier->id, $later->id], array_column($rows, 'class_session_id'));
            $this->assertSame(['英文', '國文'], array_column($rows, 'subject'));
        }
    }

    public function test_detail_respects_student_package_status_and_teaching_mode_boundaries(): void
    {
        [[$first, $second], $token] = $this->package();
        $only = $this->addSlipSession($second, 1);
        $other = Student::create(['name' => '其他學生', 'CampusID' => $first->student->CampusID, 'ClassID' => 1, 'enable' => 1, 'MDT' => now()]);
        foreach ([['StudentID' => $other->id], ['PackageID' => null], ['Stop' => 1],
            ['ClassType' => 'tutoring'], ['ClassType' => '  TuToRiNg  '], ['ScheduleMode' => 'date']] as $i => $overrides) {
            $excluded = $first->replicate();
            $excluded->forceFill($overrides)->save();
            $this->addSlipSession($excluded, 3 + $i);
        }
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$first->ID}")
            ->assertOk()->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.class_session_id', $only->id)
            ->assertJsonPath('sessions.0.subject', '英文');
    }

    public function test_each_subject_lists_all_eight_dates_but_only_one_package_amount(): void
    {
        [[$first, $second], $token] = $this->package('count', 8);
        $dates = [];
        $subjects = [];
        foreach (range(1, 8) as $day) {
            $dates[] = $this->addSlipSession($day % 2 ? $first : $second, $day)->id;
            $subjects[] = $day % 2 ? '國文' : '英文';
        }
        foreach ([$first, $second] as $course) {
            $slip = $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
                ->assertOk()->assertJsonPath('charge', 13200)->assertJsonPath('estimated_amount', 13200)
                ->assertJsonPath('remaining_sessions', 8)->assertJsonPath('charged_sessions', null)
                ->assertJsonCount(8, 'sessions');
            $this->assertSame($dates, array_column($slip->json('sessions'), 'class_session_id'));
            $this->assertSame($subjects, array_column($slip->json('sessions'), 'subject'));
        }
    }

    public function test_tutoring_member_still_cannot_generate_a_payment_slip(): void
    {
        [[$first, $second], $token] = $this->package();
        $first->forceFill(['ClassType' => 'tutoring'])->save();
        $this->addSlipSession($second, 2);
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$first->ID}")
            ->assertStatus(422)->assertJsonMissingPath('sessions');
    }

    public function test_excluded_course_cannot_borrow_dates_from_two_eligible_courses(): void
    {
        [[$first, $second], $token] = $this->package();
        $leaving = $first->replicate();
        $leaving->save();
        $this->addSlipSession($first, 1);
        $this->addSlipSession($second, 2);
        $own = $this->addSlipSession($leaving, 3);

        // The selected course leaves after it was read, before the current member list is fetched.
        $moved = false;
        StudentClass::retrieved(static function (StudentClass $row) use (&$moved, $leaving): void {
            if (!$moved && $row->is($leaving)) {
                $moved = true;
                DB::table('StudentClass')->where('ID', $leaving->ID)->update(['PackageID' => null]);
            }
        });
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$leaving->ID}")
            ->assertOk()->assertJsonPath('subject', '國文')->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.class_session_id', $own->id);
        $this->assertTrue($moved);
    }

    public function test_only_one_active_member_keeps_its_own_subject_and_dates(): void
    {
        [[$first, $second], $token] = $this->package();
        $this->addSlipSession($second, 1);
        $own = $this->addSlipSession($first, 2);
        $second->forceFill(['Stop' => 1])->save();
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$first->ID}")
            ->assertOk()->assertJsonPath('subject', '國文')->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.class_session_id', $own->id);
    }

    public function test_member_with_inconsistent_package_ownership_never_exposes_sibling_dates(): void
    {
        [[$first, $second], $token] = $this->package();
        $this->addSlipSession($first, 4);
        $this->addSlipSession($second, 2);
        $foreignCampus = CampusFactory::new()->create();
        $first->coursePackage()->update(['campus_id' => $foreignCampus->id]);
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$first->ID}")
            ->assertOk()->assertJsonPath('subject', '國文')
            ->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.student_class_id', $first->ID);
    }

    public function test_same_start_times_have_a_stable_order_from_either_member(): void
    {
        [[$first, $second], $token] = $this->package();
        $earlierId = $this->addSlipSession($second, 2);
        $overlap = $earlierId->replicate();
        $overlap->StudentClassID = $first->ID;
        $overlap->setAllowStudentOverlap()->save();
        foreach ([$first, $second] as $member) {
            $response = $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$member->ID}")
                ->assertOk()->assertJsonCount(2, 'sessions');
            $this->assertSame([$earlierId->id, $overlap->id], array_column($response->json('sessions'), 'class_session_id'));
        }
    }

    public function test_stopped_package_does_not_expand_dates_from_a_member_link(): void
    {
        [[$first, $second], $token] = $this->package();
        $this->addSlipSession($first, 1);
        $this->addSlipSession($second, 2);
        $first->coursePackage()->update(['stop' => true]);
        $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$first->ID}")
            ->assertOk()->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.student_class_id', $first->ID);
    }

    /** #6612: "剩 N 堂" on the slip is what the plan's ledger has left, whatever the member's column or the plan's cache says. */
    public function test_a_member_slip_shows_the_lessons_the_plan_has_left(): void
    {
        [$members, $token] = $this->package();
        [$first, $second] = $members;
        $left = fn (StudentClass $course) => $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")->assertOk()->json('remaining_sessions');
        $use = function (int $lessons) use ($first): void {
            foreach (range(1, $lessons) as $ignored) {
                PackageSessionLedger::create(['package_id' => $first->PackageID, 'student_class_id' => $first->ID, 'delta' => -1, 'reason' => 'attendance']);
            }
        };

        $use(3); // both columns and the plan's cached 10 stay behind
        DB::table('StudentClass')->where('ID', $first->ID)->update(['RemainingSessions' => 1]);
        DB::table('StudentClass')->where('ID', $second->ID)->update(['RemainingSessions' => null]);
        $this->assertSame([7, 7], [$left($first), $left($second)]);

        $use(7);
        $this->assertSame([0, 0], [$left($first), $left($second)], 'a plan that is really used up says 0');

        // A course on its own keeps its column; not known stays null (the slip prints no count), never 0.
        DB::table('StudentClass')->where('ID', $first->ID)->update(['PackageID' => null, 'Charge' => 16500, 'RemainingSessions' => 4]);
        $this->assertSame(4, $left($first));
        DB::table('StudentClass')->where('ID', $first->ID)->update(['RemainingSessions' => null]);
        $this->assertNull($left($first));
    }

    /** #6719 review: the course moves to another campus's student (with a plan of their own) after it was authorized. */
    public function test_a_course_moved_after_authorization_never_brings_the_other_students_count(): void
    {
        [[$course], $token] = $this->package();
        [[$foreign]] = $this->package('count', 25);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['RemainingSessions' => 4]);
        $moved = false;
        StudentClass::retrieved(static function (StudentClass $row) use (&$moved, $course, $foreign): void {
            if (!$moved && $row->is($course)) {
                $moved = true;
                DB::table('StudentClass')->where('ID', $course->ID)->update(['StudentID' => $foreign->StudentID, 'PackageID' => $foreign->PackageID, 'RemainingSessions' => 25]);
            }
        });
        $response = $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}");
        $this->assertTrue($moved);
        $response->assertOk()->assertJsonPath('remaining_sessions', 4);
    }

    /** #6719 review: a slip that is only about the course keeps the course's own count, as its subject and dates do. */
    public function test_a_slip_that_is_not_the_plans_never_shows_the_plans_count(): void
    {
        foreach ([[['stop' => true], []], [['enabled' => false], []], [['billing_mode' => CoursePackage::BILLING_MODE_MONTHLY], []],
            [[], ['Stop' => 1]], [[], ['ScheduleMode' => 'date', 'settlement_day' => 5]]] as [$plan, $own]) {
            [[$course], $token] = $this->package();
            DB::table('StudentClass')->where('ID', $course->ID)->update($own + ['RemainingSessions' => 4]);
            if ($plan !== []) {
                DB::table('course_packages')->where('id', $course->PackageID)->update($plan);
            }
            $this->withToken($token)->getJson("/api/v1/alerts/tuition-slip/{$course->ID}")
                ->assertOk()->assertJsonPath('remaining_sessions', 4);
        }
    }
}
