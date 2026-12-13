<?php

namespace Tests\Feature;

use App\Models\AdmissionInquiry;
use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Carbon\Carbon;
use Tests\TestCase;

class TrialConversionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-08-28 10:00:00', 'Asia/Taipei'));
    }
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{string, StudentClass, ClassSession, ClassSession} */
    private function attendedTrial(): array
    {
        $token = $this->directorToken();
        $teacher = User::create([
            'LoginName' => 'trial-conversion-teacher-' . uniqid() . '@example.com',
            'Name' => '試聽轉正式老師',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0921234567',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $student = Student::create([
            'name' => '試聽轉正式測試生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $trial = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => $teacher->id,
            'ClassType' => 'trial',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-08-25',
            'TotalHours' => 2,
            'SessionCount' => 1,
            'SessionDuration' => 120,
            'RemainingSessions' => 0,
            'UsedSessions' => 1,
            'Charge' => 0,
            'Pay' => 0,
            'Paid' => 0,
            'Rate' => 800,
            'Stop' => 0,
            'MDate' => now(),
            'ScheduleMode' => 'count',
            'week' => 2,
            'time' => '16:00:00',
            'Memo' => '家長試聽',
        ]);
        $attended = ClassSession::create([
            'StudentClassID' => $trial->ID,
            'SessionDate' => '2026-08-25',
            'StartTime' => '16:00:00',
            'EndTime' => '18:00:00',
            'Status' => 'attended',
        ]);
        $futureTrial = ClassSession::create([
            'StudentClassID' => $trial->ID,
            'SessionDate' => '2026-08-29',
            'StartTime' => '16:00:00',
            'EndTime' => '18:00:00',
            'Status' => 'scheduled',
        ]);
        return [$token, $trial, $attended, $futureTrial];
    }

    public function test_conversion_preserves_trial_history_and_creates_clean_paid_schedule(): void
    {
        [$token, $trial, $attended, $futureTrial] = $this->attendedTrial();
        $response = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
                'sessions' => 8,
                'start_date' => '2026-09-01',
                'class_type' => 'one_on_one',
            ]);

        $response->assertCreated()
            ->assertJsonPath('source_course.id', $trial->ID)
            ->assertJsonPath('source_course.preserved_attended_sessions', 1)
            ->assertJsonPath('new_course.session_count', 8);

        $trial->refresh();
        $this->assertSame(1, (int) $trial->Stop);
        $this->assertSame('converted_trial', $trial->closed_reason);
        $this->assertNotNull($trial->trial_converted_to_id);
        $this->assertSame('attended', strtolower((string) $attended->fresh()->Status));
        $this->assertSame('cancelled', strtolower((string) $futureTrial->fresh()->Status));
        $this->assertSame(1, ClassSession::where('StudentClassID', $trial->ID)
            ->where('Status', 'attended')->count());
        $this->assertSame(8, ClassSession::where('StudentClassID', $trial->trial_converted_to_id)->count());
        $this->assertSame(0, ClassSession::where('StudentClassID', $trial->trial_converted_to_id)
            ->where('Status', 'attended')->count());
    }

    public function test_conversion_is_idempotently_blocked_after_first_success(): void
    {
        $token = $this->directorToken();
        $student = Student::create([
            'name' => '已轉換試聽生', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $trial = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => 1, 'ClassType' => 'trial', 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-08-25', 'SessionCount' => 1,
            'SessionDuration' => 120, 'RemainingSessions' => 1, 'UsedSessions' => 0,
            'TotalHours' => 0,
            'Charge' => 0, 'Paid' => 0, 'Rate' => 800, 'Stop' => 1,
            'closed_reason' => 'converted_trial', 'trial_converted_to_id' => 999,
            'MDate' => now(), 'ScheduleMode' => 'count', 'week' => 2, 'time' => '16:00:00',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
                'sessions' => 8, 'start_date' => '2026-09-01',
            ])->assertStatus(409)->assertJsonPath('code', 'trial_already_converted');
    }

    public function test_schedule_conflict_rolls_back_source_trial_mutations(): void
    {
        $token = $this->directorToken();
        $teacher = User::create([
            'LoginName' => 'trial-conflict-teacher-' . uniqid() . '@example.com',
            'Name' => '衝堂老師', 'PSW' => 'secret', 'type' => 'T',
            'phone' => '0921234568', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $mk = fn (string $name) => Student::create([
            'name' => $name, 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $mkCourse = fn (Student $st, string $type) => StudentClass::create([
            'StudentID' => $st->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => $teacher->id, 'ClassType' => $type, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-08-25', 'SessionCount' => 1, 'SessionDuration' => 120,
            'RemainingSessions' => 1, 'UsedSessions' => 0, 'TotalHours' => 2,
            'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count', 'week' => 2, 'time' => '16:00:00',
        ]);
        $trial = $mkCourse($mk('衝堂試聽生'), 'trial');
        $future = ClassSession::create([
            'StudentClassID' => $trial->ID, 'SessionDate' => '2026-08-29',
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled',
        ]);
        // Another student's one_on_one course occupies the proposed Tuesday slot.
        $other = $mkCourse($mk('佔用時段學生'), 'one_on_one');
        ClassSession::create([
            'StudentClassID' => $other->ID, 'SessionDate' => '2026-09-01',
            'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
                'sessions' => 8, 'start_date' => '2026-09-01', 'class_type' => 'one_on_one',
            ])->assertStatus(409)->assertJsonPath('code', 'trial_conversion_schedule_conflict');

        $trial->refresh();
        $this->assertSame(0, (int) $trial->Stop);
        $this->assertNull($trial->closed_reason);
        $this->assertNull($trial->trial_converted_to_id);
        $this->assertSame('scheduled', strtolower((string) $future->fresh()->Status));
    }

    /** @return array{string, StudentClass, AdmissionInquiry, ClassSession} */
    private function completedInquiry(): array
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        [$token, $trial, , $futureTrial] = $this->attendedTrial();
        $inquiry = AdmissionInquiry::create([
            'campus_id' => 1, 'status' => AdmissionInquiry::STATUS_TRIAL_COMPLETED,
            'parent_name' => '測試家長', 'parent_phone' => '0900000001', 'parent_phone_hash' => hash('sha256', 'parent'),
            'student_name' => '測試學生', 'student_name_hash' => hash('sha256', 'name'), 'grade' => '國一', 'subject' => '數學',
            'trial_result' => 'attended', 'student_id' => $trial->StudentID, 'trial_student_class_id' => $trial->ID,
            'trial_completed_at' => now(), 'follow_up_at' => now()->addDay(),
        ]);

        return [$token, $trial, $inquiry, $futureTrial];
    }

    public function test_inquiry_and_course_complete_together_and_retry_does_not_repeat_enrollment(): void
    {
        [$token, $trial, $inquiry] = $this->completedInquiry();
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $url = "/api/v1/student-classes/{$trial->ID}/convert-trial";
        $payload = ['admission_inquiry_id' => $inquiry->id, 'sessions' => 8, 'start_date' => '2026-09-01'];

        $response = $this->postJson($url, $payload)->assertCreated()
            ->assertJsonPath('admission_inquiry.id', $inquiry->id)
            ->assertJsonPath('admission_inquiry.status', 'enrolled');
        $courseId = (int) $response->json('new_course.id');
        $this->assertGreaterThan(0, $courseId);
        $this->assertSame($courseId, (int) $trial->fresh()->trial_converted_to_id);
        $this->assertSame($courseId, (int) $inquiry->fresh()->enrolled_student_class_id);
        $this->assertNull($inquiry->fresh()->follow_up_at);
        $this->assertNotNull($inquiry->fresh()->assigned_to);

        $this->postJson($url, $payload)->assertStatus(409)->assertJsonPath('code', 'trial_already_converted');
        $this->postJson("/api/v1/admission-inquiries/{$inquiry->id}/enroll", ['student_class_id' => $courseId])->assertOk();
        $this->assertSame(2, StudentClass::where('StudentID', $trial->StudentID)->count());
        $this->assertSame(8, ClassSession::where('StudentClassID', $courseId)->count());
        $detail = $this->getJson("/api/v1/admission-inquiries/{$inquiry->id}")->assertOk()->assertJsonPath('status', 'enrolled');
        $this->assertSame(['enrolled'], array_column($detail->json('history'), 'reason_code'));
    }

    public function test_payment_posted_after_route_binding_blocks_the_conversion_before_mutations(): void
    {
        [$token, $trial, $inquiry, $futureTrial] = $this->completedInquiry();
        // The route has an unpaid snapshot. Simulate payment before the conversion takes its lock.
        $paid = false;
        StudentClass::retrieved(static function (StudentClass $row) use ($trial, &$paid): void {
            if (!$paid && $row->is($trial)) {
                $paid = true;
                StudentClass::whereKey($row->getKey())->update(['Paid' => 1]);
            }
        });
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
                'admission_inquiry_id' => $inquiry->id, 'sessions' => 8, 'start_date' => '2026-09-01',
            ])->assertStatus(422)->assertJsonPath('code', 'trial_payment_locked');

        $this->assertTrue($paid);
        $this->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
            'sessions' => 8, 'start_date' => '2026-09-01',
        ])->assertStatus(422)->assertJsonPath('code', 'trial_payment_locked');
        $this->assertSame(1, (int) $trial->fresh()->Paid);
        $this->assertNull($trial->fresh()->trial_converted_to_id);
        $this->assertSame(0, (int) $trial->fresh()->Stop);
        $this->assertSame('scheduled', $futureTrial->fresh()->Status);
        $this->assertSame(1, StudentClass::where('StudentID', $trial->StudentID)->count());
        $this->assertSame(AdmissionInquiry::STATUS_TRIAL_COMPLETED, $inquiry->fresh()->status);
        $this->assertNull($inquiry->fresh()->enrolled_student_class_id);
        $this->assertNotNull($inquiry->fresh()->follow_up_at);
    }

    public function test_last_step_refused_reverts_the_course_and_restores_future_trial_sessions(): void
    {
        [$token, $trial, $inquiry, $futureTrial] = $this->completedInquiry();
        AdmissionInquiry::updating(static fn (AdmissionInquiry $row) => $row->status !== AdmissionInquiry::STATUS_ENROLLED);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
                'admission_inquiry_id' => $inquiry->id, 'sessions' => 8, 'start_date' => '2026-09-01',
            ])->assertStatus(409);
        $this->assertNull($trial->fresh()->trial_converted_to_id);
        $this->assertSame(0, (int) $trial->fresh()->Stop);
        $this->assertSame('scheduled', $futureTrial->fresh()->Status);
        $this->assertSame(1, StudentClass::where('StudentID', $trial->StudentID)->count());
        $this->assertSame(AdmissionInquiry::STATUS_TRIAL_COMPLETED, $inquiry->fresh()->status);
        $this->assertNotNull($inquiry->fresh()->follow_up_at);
    }

    public function test_unrelated_or_unready_inquiries_do_not_start_a_conversion(): void
    {
        [$token, $trial, $inquiry, $futureTrial] = $this->completedInquiry();
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $url = "/api/v1/student-classes/{$trial->ID}/convert-trial";
        $payload = ['admission_inquiry_id' => $inquiry->id, 'sessions' => 8, 'start_date' => '2026-09-01'];

        config(['perfflags.admissions_funnel_v1' => false]);
        $this->postJson($url, $payload)->assertNotFound();
        config(['perfflags.admissions_funnel_v1' => true]);
        $this->postJson($url, ['admission_inquiry_id' => null] + $payload)->assertUnprocessable();
        $this->postJson($url, ['admission_inquiry_id' => (int) $inquiry->id + 1] + $payload)->assertNotFound();

        foreach ([
            ['status', AdmissionInquiry::STATUS_LOST, 422],
            ['trial_result', 'no_show', 422],
            ['trial_student_class_id', null, 422],
            ['student_id', null, 422],
            ['campus_id', 2, 403],
        ] as [$field, $value, $status]) {
            $previous = $inquiry->getAttribute($field);
            $inquiry->update([$field => $value]);
            $this->postJson($url, $payload)->assertStatus($status);
            $inquiry->update([$field => $previous]);
        }
        $this->assertSame(1, StudentClass::where('StudentID', $trial->StudentID)->count());
        $this->assertNull($trial->fresh()->trial_converted_to_id);
        $this->assertSame('scheduled', $futureTrial->fresh()->Status);
    }

    public function test_late_staff_actions_cannot_overwrite_a_completed_enrollment(): void
    {
        [$token, $trial, $inquiry] = $this->completedInquiry();
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $this->postJson("/api/v1/student-classes/{$trial->ID}/convert-trial", [
            'admission_inquiry_id' => $inquiry->id, 'sessions' => 8, 'start_date' => '2026-09-01',
        ])->assertCreated();

        // The route loaded the inquiry before the other request committed.
        app('router')->bind('admissionInquiry', static fn () => $inquiry);
        $root = "/api/v1/admission-inquiries/{$inquiry->id}";
        $this->postJson($root.'/lost')->assertUnprocessable();
        $this->postJson($root.'/contact')->assertUnprocessable();
        $this->postJson($root.'/follow-up', ['follow_up_at' => '2026-09-03'])->assertUnprocessable();
        $this->postJson($root.'/trial-result', ['trial_result' => 'attended'])->assertUnprocessable();
        $this->assertSame(AdmissionInquiry::STATUS_ENROLLED, $inquiry->fresh()->status);
        $this->assertNull($inquiry->fresh()->follow_up_at);
    }

    private function directorToken(): string
    {
        $director = User::create([
            'LoginName' => 'trial-conversion-director-' . uniqid() . '@example.com',
            'Name' => '試聽轉正式主任', 'PSW' => 'secret', 'type' => 'A',
            'phone' => '0911234567', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
