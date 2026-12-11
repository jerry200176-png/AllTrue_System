<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LearningRecordApproveTwiceTest extends TestCase
{
    use RefreshDatabase;

    /** Kept from the removed XP test (#4286): a record that is already approved cannot be approved again. */
    public function test_approving_an_approved_record_is_refused(): void
    {
        ['token' => $token, 'record' => $record] = $this->seedPendingLr('a', '本堂授課進度已填');
        $this->json('POST', "/api/v1/learning-records/{$record->id}/approve", [], $this->auth($token))->assertOk();
        $this->json('POST', "/api/v1/learning-records/{$record->id}/approve", [], $this->auth($token))->assertStatus(409);
    }

    public function test_an_approval_can_still_be_rolled_back(): void
    {
        ['token' => $token, 'record' => $record] = $this->seedPendingLr('c', '進度');
        $this->json('POST', "/api/v1/learning-records/{$record->id}/approve", [], $this->auth($token))->assertOk();
        $this->json('POST', "/api/v1/learning-records/{$record->id}/rollback-approval", [], $this->auth($token))->assertOk();
    }

    private function seedPendingLr(string $tag, string $progress): array
    {
        $token = $this->createDirectorToken([1], "dir-xp-{$tag}@example.com");
        $teacherId = $this->createTeacher(1, "t-xp-{$tag}@example.com");
        $student = $this->createStudent(1, "學生XP{$tag}");
        $course = $this->createStudentClassForTest($student->id, $teacherId, [
            'sessions_purchased' => 6, 'remaining_sessions' => 6, 'sessions_used' => 0,
            'first_class_date' => '2026-03-01', 'days_of_week' => [1], 'start_time' => '23:00',
        ]);
        $cs = ClassSession::create([
            'StudentClassID' => (int) $course->ID,
            'SessionDate' => now()->subDay()->toDateString(),
            'StartTime' => '23:00',
            'EndTime' => '23:30',
            'Status' => 'scheduled',
            'Note' => '',
        ]);
        $record = LearningRecord::create([
            'StudentClassID' => (int) $course->ID,
            'ClassSessionID' => $cs->id,
            'TeacherID' => $teacherId,
            'Content' => '評量',
            'Progress' => $progress,
            'Status' => 'pending',
            'SessionDate' => $cs->SessionDate,
            'StartTime' => $cs->StartTime,
            'EndTime' => $cs->EndTime,
        ]);

        return ['token' => $token, 'teacherId' => $teacherId, 'record' => $record];
    }

    /** @return array<string, string> */
    private function auth(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    /** @param  array<int>  $campusIds */
    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName, 'Name' => '主任測試', 'PSW' => 'secret', 'type' => 'A',
            'phone' => '0912345678', 'MustChangePassword' => false,
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['CampusID' => $cid, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function createTeacher(int $campusId, string $loginName): int
    {
        $t = User::create([
            'LoginName' => $loginName, 'Name' => '老師測試', 'PSW' => 'secret', 'type' => 'T',
            'phone' => '0922000000', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $t->id, 'Admin' => 0, 'Approved' => 1]);

        return (int) $t->id;
    }

    private function createStudent(int $campusId, string $name): Student
    {
        return Student::create([
            'name' => $name, 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '',
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function createStudentClassForTest(int $studentId, int $teacherId, array $overrides = []): StudentClass
    {
        $o = array_merge([
            'subject' => 'Math', 'class_type' => 'one_on_one', 'rate_per_30min' => 500, 'duration_hours' => 2,
            'sessions_purchased' => 8, 'sessions_used' => 0, 'remaining_sessions' => 8,
            'first_class_date' => '2026-03-01', 'days_of_week' => [1], 'start_time' => '23:00', 'Memo' => '測試課程',
        ], $overrides);
        $sid = match (strtolower((string) $o['subject'])) {
            'math', '數學' => 1, default => 1,
        };
        $course = StudentClass::create([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => $sid, 'TeacherID' => $teacherId,
            'by1' => 1, 'Period' => 4, 'StartDate' => $o['first_class_date'], 'EndDate' => null, 'TotalHours' => 40,
            'Memo' => $o['Memo'], 'Charge' => null, 'Pay' => null, 'PayDate' => null, 'Paid' => 0, 'Disconunt' => null,
            'Rate' => (float) $o['rate_per_30min'], 'LearnTimeID' => null, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => $o['schedule_mode'] ?? 'count',
            'SessionCount' => (int) $o['sessions_purchased'], 'RemainingSessions' => (int) $o['remaining_sessions'],
            'UsedSessions' => (int) $o['sessions_used'],
            'SessionDuration' => max(30, (int) $o['duration_hours'] * 60), 'ClassType' => $o['class_type'],
        ]);
        $this->assertTrue($course->ID > 0);

        return $course;
    }
}
