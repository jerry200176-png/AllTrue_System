<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Founder 2026-12-03 (replaces choice A of 2026-11-01): the last bought lesson says to renew; the next one is refused. */
class SharedPoolCheckInNoticeTest extends TestCase
{
    use RefreshDatabase;

    public function test_check_in_says_when_the_shared_pool_is_used_up_and_then_refuses(): void
    {
        $user = User::create(['LoginName' => 'dir-pool-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000000]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $teacher = User::create(['LoginName' => 't-pool-' . uniqid() . '@test.com', 'Name' => '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => 911000000]);
        $student = Student::create(['name' => '共用學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'Math', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
        ]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $pkgId = $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => '共用方案', 'total_sessions' => 2, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 1],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 1],
            ],
        ])->assertStatus(201)->json('package_id');
        [$math, $english] = StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get()->all();

        $checkIn = function (StudentClass $member, string $start, string $status = 'present') use ($api, $student, $teacher) {
            $session = ClassSession::create([
                'StudentClassID' => $member->ID, 'SessionDate' => now()->subDay()->toDateString(),
                'StartTime' => $start, 'EndTime' => substr($start, 0, 2) + 1 . ':00', 'Status' => 'scheduled',
            ]);

            return [$session, $api->postJson('/api/v1/attendance', [
                'StudentID' => $student->id, 'StudentClassID' => $member->ID, 'TeacherID' => $teacher->id,
                'ClassSessionID' => $session->id, 'Status' => $status,
            ])];
        };

        $this->assertNull($checkIn($math, '10:00')[1]->assertCreated()->json('package_notice'));
        $this->assertSame('共用方案堂數已用完，請安排續課。', $checkIn($english, '12:00')[1]->assertCreated()->json('package_notice'));

        // Used up: a third lesson is refused on the attendance page and on the calendar, and nothing is debited.
        [$third, $refused] = $checkIn($math, '14:00');
        $refused->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $api->patchJson("/api/v1/class-sessions/{$third->id}", ['status' => 'attended'])
            ->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $this->assertSame('scheduled', $third->fresh()->Status);
        $this->assertSame(-2, (int) DB::table('package_session_ledger')->where('package_id', $pkgId)->sum('delta'));
        // Approving the lesson's evaluation takes no lesson either: it stays unmarked until the renewal.
        \App\Services\ApprovalSessionSyncService::syncOnApprove(
            (new \App\Models\LearningRecord())->forceFill(['ClassSessionID' => $third->id, 'TeacherID' => $teacher->id]), $math->fresh(), (int) $user->id);
        $this->assertSame('scheduled', $third->fresh()->Status);
        $this->assertSame(-2, (int) DB::table('package_session_ledger')->where('package_id', $pkgId)->sum('delta'));
        // A status that takes no lesson (absent) still goes through.
        $checkIn($english, '16:00', 'absent')[1]->assertCreated();

        // A refused check-in sent without a lesson (quick add) leaves no lesson behind.
        $before = ClassSession::count();
        $api->postJson('/api/v1/attendance', [
            'StudentID' => $student->id, 'StudentClassID' => $math->ID, 'TeacherID' => $teacher->id, 'Status' => 'present',
            'SessionDate' => now()->subDays(2)->toDateString(), 'StartTime' => '10:00', 'EndTime' => '11:00',
        ])->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $this->assertSame($before, ClassSession::count());

        // The director's self-study conversion is refused too.
        $selfStudy = \App\Models\StudentSignIn::create(['StudentID' => $student->id, 'SignInDT' => now()->subDays(3)->toDateTimeString(),
            'Status' => 'present', 'Memo' => 'self_study', 'CampusID' => 1, 'PersonType' => 'student', 'SessionDeducted' => false, 'MDT' => now()]);
        $math->forceFill(['RemainingSessions' => 1])->save(); // the member's own counter is not what refuses
        $api->postJson("/api/v1/attendance/{$selfStudy->id}/convert-to-attended", ['student_class_id' => $math->ID])
            ->assertStatus(422)->assertJsonPath('code', 'package_used_up');

        // A pool already past its total (older data): a lesson it debited before can still be corrected.
        DB::table('package_session_ledger')->insert(['package_id' => $pkgId, 'student_class_id' => $math->ID, 'class_session_id' => null,
            'delta' => -1, 'reason' => 'older-overuse', 'created_at' => now(), 'updated_at' => now()]);
        $taught = ClassSession::where('StudentClassID', $english->ID)->where('StartTime', 'like', '12:00%')->firstOrFail();
        $api->patchJson("/api/v1/class-sessions/{$taught->id}", ['status' => 'scheduled'])->assertOk();
        $api->patchJson("/api/v1/class-sessions/{$taught->id}", ['status' => 'attended'])->assertOk();
    }

    /** Founder 2026-12-04: a single lesson-count contract that has used every lesson it bought takes no new lesson either. */
    public function test_single_count_contract_refuses_a_lesson_past_what_it_bought(): void
    {
        $user = User::create(['LoginName' => 'dir-single-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000001]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $teacher = User::create(['LoginName' => 't-single-' . uniqid() . '@test.com', 'Name' => '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => 911000001]);
        $student = Student::create(['name' => '單科學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id, 'by1' => 1,
            'StartDate' => now()->subMonth()->toDateString(), 'TotalHours' => 1, 'Charge' => 500, 'Paid' => 0, 'Rate' => 500,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 1, 'SessionDuration' => 60,
            'RemainingSessions' => 1, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'rate_unit' => 'session',
        ]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $lesson = fn (string $start) => ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => now()->subDay()->toDateString(),
            'StartTime' => $start, 'EndTime' => substr($start, 0, 2) + 1 . ':00', 'Status' => 'scheduled']);
        $checkIn = fn (ClassSession $s) => $api->postJson('/api/v1/attendance', ['StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'TeacherID' => $teacher->id, 'ClassSessionID' => $s->id, 'Status' => 'present']);

        $first = $lesson('10:00');
        $checkIn($first)->assertCreated();
        $second = $lesson('12:00');
        $checkIn($second)->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $api->patchJson("/api/v1/class-sessions/{$second->id}", ['status' => 'attended'])->assertStatus(422)->assertJsonPath('code', 'package_used_up');
        $this->assertSame('scheduled', $second->fresh()->Status);

        // Paid minutes left (a part-length lesson was debited) keep the door open even when the lesson count shows 0.
        DB::table('session_deduction_ledger')->where('student_class_id', $course->ID)->update(['minutes' => 40]);
        $this->assertNull(app(\App\Services\SharedPackagePlanningService::class)->lessonRefusal($course->fresh(), (int) $second->id));
        DB::table('session_deduction_ledger')->where('student_class_id', $course->ID)->update(['minutes' => null]);

        // More lessons bought lets the next one in.
        $course->forceFill(['SessionCount' => 2])->save();
        $checkIn($second)->assertCreated();
    }
}
