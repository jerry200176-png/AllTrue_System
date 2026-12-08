<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TrueFit V1 (#4970): the 學習評量表 carries 卡在哪裡 / 這次怎麼補強 / 下次要驗收什麼 and the result of the
 * previous lesson's check. Staff read and write them; parents never see them.
 */
class LearningRecordLearningLoopTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_saves_and_reads_the_loop_fields(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $record = $this->record($course, $teacher, '2026-10-08', ['Progress' => '一元一次方程式']);

        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", [
            'Progress' => '一元一次方程式',
            'StuckPoints' => '移項變號',
            'Remedy' => '用天平圖解釋',
            'NextCheck' => '獨立解 3 題移項',
            'CheckResult' => 'hinted',
        ])->assertOk()
            ->assertJsonPath('StuckPoints', '移項變號')
            ->assertJsonPath('Remedy', '用天平圖解釋')
            ->assertJsonPath('NextCheck', '獨立解 3 題移項')
            ->assertJsonPath('CheckResult', 'hinted');

        $fresh = LearningRecord::findOrFail($record->id);
        $this->assertSame('移項變號', $fresh->StuckPoints);
        $this->assertSame('hinted', $fresh->CheckResult);

        $items = $this->withAuth($director)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items');
        $evaluation = collect($items)->firstWhere('id', $record->id);
        $this->assertSame((int) $course->ID, $evaluation['course_id']);
        $this->assertSame('獨立解 3 題移項', $evaluation['next_check']);
        $this->assertSame('用天平圖解釋', $evaluation['remedy']);
        $this->assertSame('hinted', $evaluation['check_result']);
    }

    public function test_invalid_check_result_is_rejected(): void
    {
        [, $director, $teacher, , $course] = $this->setUpCourse();
        $record = $this->record($course, $teacher, '2026-10-08');

        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", ['CheckResult' => 'maybe'])
            ->assertStatus(422)->assertJsonValidationErrors('CheckResult');
        $this->assertNull(LearningRecord::findOrFail($record->id)->CheckResult);
    }

    public function test_previous_check_is_the_latest_earlier_unvoided_record_of_the_same_course(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $otherCourse = $this->course($student, $teacher, $campus);

        $older = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '較早的驗收']);
        $previous = $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '移項三題', 'Status' => 'pending']);
        $this->record($course, $teacher, '2026-10-12', ['NextCheck' => '已作廢', 'VoidedAt' => now()]);
        $this->record($otherCourse, $teacher, '2026-10-13', ['NextCheck' => '別門課']);
        $editing = $this->record($course, $teacher, '2026-10-15');
        $this->record($course, $teacher, '2026-10-22', ['NextCheck' => '之後的課']);

        $res = $this->withAuth($director)->getJson(
            "/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15&exclude_id={$editing->id}"
        )->assertOk();

        $res->assertJsonPath('previous_check.id', (int) $previous->id);
        $res->assertJsonPath('previous_check.session_date', '2026-10-08');
        $res->assertJsonPath('previous_check.next_check', '移項三題');
        // The approved summary keeps its own rule (approved only): the pending 10/08 lesson is not it.
        $res->assertJsonPath('summary.id', (int) $older->id);
    }

    public function test_parent_dashboard_never_shows_the_loop_fields(): void
    {
        [, , $teacher, $student, $course] = $this->setUpCourse();
        $this->record($course, $teacher, '2026-10-08', [
            'Status' => 'approved', 'Progress' => '一元一次方程式', 'StuckPoints' => '移項變號',
            'Remedy' => '天平圖', 'NextCheck' => '移項三題', 'CheckResult' => 'not_yet',
        ]);
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => $student->id, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);

        $records = $this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $raw])->assertOk()->json('learning_records');

        $this->assertCount(1, $records);
        $this->assertSame('一元一次方程式', $records[0]['Progress']);
        foreach (LearningRecord::LOOP_FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $records[0], "{$field} is teacher-internal");
        }
    }

    /** @return array{0:int,1:string,2:User,3:Student,4:StudentClass} */
    private function setUpCourse(): array
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $student = Student::create(['name' => '虛構學生', 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0911004970']);

        return [$campus, $director['token'], $teacher['user'], $student, $this->course($student, $teacher['user'], $campus)];
    }

    private function course(Student $student, User $teacher, int $campus): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $student->id, 'TeacherID' => $teacher->id, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => $campus,
            'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'RemainingSessions' => 10,
            'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
    }

    private function record(StudentClass $course, User $teacher, string $date, array $extra = []): LearningRecord
    {
        $session = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '16:00', 'EndTime' => '17:00',
            'Status' => 'completed', 'Note' => '',
        ]);

        return LearningRecord::create(array_merge([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'TeacherID' => $teacher->id,
            'Content' => '', 'Status' => 'approved', 'SessionDate' => $date, 'StartTime' => '16:00', 'EndTime' => '17:00',
        ], $extra));
    }

    private function staff(string $type, int $campus): array
    {
        $user = User::create([
            'LoginName' => uniqid('loop-') . '@example.com', 'Name' => '測試員', 'PSW' => 'secret', 'type' => $type,
            'phone' => (string) random_int(900000000, 999999999), 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['token' => $token, 'user' => $user];
    }

    private function withAuth(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
