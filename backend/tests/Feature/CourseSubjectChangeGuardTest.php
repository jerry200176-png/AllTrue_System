<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Past lessons are history: subject / teacher / slot edits must not rewrite them.
 */
class CourseSubjectChangeGuardTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-09-30 10:00:00';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_subject_change_is_blocked_when_contract_has_past_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course] = $this->fixture('English');
        $this->makeSession($course, '2026-09-23', 'attended');

        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'Math'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'subject_change_requires_transfer');

        $this->assertSame($this->subjectId('English'), (int) $course->fresh()->SubjectID);
        $this->assertDatabaseHas('security_audit_events', [
            'event_type' => 'student_class.edit_blocked',
            'outcome' => 'blocked',
        ]);
    }

    public function test_same_subject_resave_and_untouched_contract_subject_change_are_allowed(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course] = $this->fixture('English');
        $this->makeSession($course, '2026-09-23', 'attended');
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'English'])->assertOk();

        [$token2, $fresh] = $this->fixture('English');
        $this->makeSession($fresh, '2026-10-07', 'scheduled'); // future only
        $this->withToken($token2)->putJson("/api/v1/student-classes/{$fresh->ID}", ['subject' => 'Math'])->assertOk();
        $this->assertSame($this->subjectId('Math'), (int) $fresh->fresh()->SubjectID);
    }

    /** in-app #637: a finished trial entered under the wrong subject can be corrected in place, with a trail. */
    public function test_taught_trial_subject_can_be_corrected_and_is_audited(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course] = $this->fixture('English');
        $lesson = $this->makeSession($course, '2026-09-23', 'attended');
        ClassSession::whereKey($lesson->getKey())->update(['SubjectID' => $this->subjectId('English')]);
        // A regular contract cannot borrow the exemption by calling itself a trial in the same save,
        // and a trial with more than one lesson is not a typo fix.
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'Math', 'class_type' => 'trial'])
            ->assertStatus(422)->assertJsonPath('code', 'subject_change_requires_transfer');
        StudentClass::whereKey($course->ID)->update(['ClassType' => 'trial']);
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'Math'])
            ->assertStatus(422)->assertJsonPath('code', 'subject_change_requires_transfer');
        StudentClass::whereKey($course->ID)->update(['SessionCount' => 1, 'RemainingSessions' => 0]);
        // A trial turned into a regular class type in the same save is not a typo fix either.
        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'Math', 'class_type' => 'one_on_one'])
            ->assertStatus(422)->assertJsonPath('code', 'subject_change_requires_transfer');

        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", ['subject' => 'Math'])->assertOk();

        $this->assertSame($this->subjectId('Math'), (int) $course->fresh()->SubjectID);
        $this->assertSame($this->subjectId('Math'), (int) $lesson->fresh()->SubjectID);
        $this->assertDatabaseHas('security_audit_events', [
            'event_type' => 'student_class.trial_subject_corrected', 'outcome' => 'success',
        ]);
    }

    public function test_teacher_date_errors_are_actionable_and_leave_the_teacher_unchanged(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course, $old, $new] = $this->fixture('English');
        $url = "/api/v1/student-classes/{$course->ID}";
        foreach ([
            '2026-10-01' => '新老師的生效日只能選今天或更早。若要更換未來某一堂的老師，請到該堂選「調課或換老師」。',
            '2026-13-01' => '請選擇有效的新老師生效日。',
        ] as $date => $message) {
            $this->withToken($token)->putJson($url, [
                'teacher_id' => $new, 'teacher_effective_date' => $date,
            ])->assertUnprocessable()->assertJsonPath('message', $message)
                ->assertJsonPath('errors.teacher_effective_date', [$message]);
            $this->assertSame($old, (int) $course->fresh()->TeacherID);
        }
        $this->withToken($token)->putJson($url, [
            'teacher_id' => $new, 'teacher_effective_date' => '2026-09-30',
        ])->assertOk();
        $this->assertSame($new, (int) $course->fresh()->TeacherID);
    }

    public function test_teacher_effective_date_splits_old_and_new_teacher(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course, $old, $new] = $this->fixture('English');
        $before = $this->makeSession($course, '2026-09-16', 'scheduled');
        $onAfter = $this->makeSession($course, '2026-09-23', 'scheduled');

        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", [
            'teacher_id' => $new,
            'teacher_effective_date' => '2026-09-20',
        ])->assertOk();

        $this->assertSame($old, $this->teacherOf($token, $course, $before->id));
        $this->assertSame($new, $this->teacherOf($token, $course, $onAfter->id));
    }

    public function test_slot_change_never_rebuilds_or_moves_past_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY, 'Asia/Taipei'));
        [$token, $course] = $this->fixture('English');
        $past = $this->makeSession($course, '2026-09-23', 'attended'); // Wed, marked but no sign-in / LR

        $this->withToken($token)->putJson("/api/v1/student-classes/{$course->ID}", [
            'StudentID' => $course->StudentID,
            'week' => 3,
            'time' => '15:00:00',
        ])->assertOk();

        $kept = ClassSession::find($past->id);
        $this->assertNotNull($kept, 'past session must survive a slot edit');
        $this->assertSame('2026-09-23', substr((string) $kept->SessionDate, 0, 10));
        $this->assertSame('16:00', substr((string) $kept->StartTime, 0, 5));
    }

    private function subjectId(string $name): int
    {
        return (int) \App\Services\FrontendSubjectIdResolver::resolve($name);
    }

    private function teacherOf(string $token, StudentClass $course, int $sessionId): int
    {
        $res = $this->withToken($token)
            ->getJson("/api/v1/class-sessions?branch_id=1&student_class_id={$course->ID}&per_page=100")
            ->assertOk();
        return (int) collect($res->json('data'))->firstWhere('id', $sessionId)['teacher_id'];
    }

    private function makeSession(StudentClass $course, string $date, string $status): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $date,
            'StartTime' => '16:00:00',
            'EndTime' => '18:00:00',
            'Status' => $status,
        ]);
    }

    /** @return array{0:string,1:StudentClass,2:int,3:int} */
    private function fixture(string $subject): array
    {
        $token = $this->directorToken();
        $old = $this->teacher('old-' . uniqid() . '@example.com', 'Ruth');
        $new = $this->teacher('new-' . uniqid() . '@example.com', '李維');
        $student = Student::create([
            'name' => '護欄測試生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $this->subjectId($subject),
            'TeacherID' => $old, 'by1' => 1, 'Period' => 8, 'StartDate' => '2026-09-01',
            'TotalHours' => 16, 'Charge' => 0, 'Rate' => 1000, 'SessionCount' => 8,
            'RemainingSessions' => 8, 'SessionDuration' => 120, 'week' => 3,
            'time' => '16:00:00', 'class_type' => 'one_on_one', 'ScheduleMode' => 'count',
            'Stop' => 0, 'Paid' => 0, 'MDT' => now(),
        ]);

        return [$token, $course, $old, $new];
    }

    private function directorToken(): string
    {
        $user = $this->user('dir-guard-' . uniqid() . '@test.com', '主任', 'A', 1);
        $tok = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user, 'token' => $tok, 'expires_at' => now()->addDay()]);

        return $tok;
    }

    private function teacher(string $login, string $name): int
    {
        return $this->user($login, $name, 'T', 0);
    }

    private function user(string $login, string $name, string $type, int $admin): int
    {
        $u = User::create(['LoginName' => $login, 'Name' => $name, 'PSW' => 'secret', 'type' => $type, 'phone' => '0912' . substr(md5($login), 0, 6)]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $u->id, 'Admin' => $admin, 'Approved' => 1]);

        return (int) $u->id;
    }
}
