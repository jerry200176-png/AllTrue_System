<?php

namespace Tests\Feature;

use App\Models\{AuthToken, ClassSession, LearningRecord, Schedule, ScheduleAuditLog, Student, StudentClass, User, UserCampus};
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DirectorTodaySessionsReadTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-06-20';
    private const PATH = '/api/v1/director/today-sessions?branch_id=1';

    private string $director;
    private string $teacher;
    private int $teacherId;
    private int $subId;
    private StudentClass $course;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 09:00:00', 'Asia/Taipei'));
        [, $this->director] = $this->staff('主任', 1, true);
        [$this->teacherId, $this->teacher] = $this->staff('原任', 2);
        [$this->subId] = $this->staff('代課', 3);
        $student = Student::create([
            'name' => '今日測試', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacherId,
            'by1' => 1, 'Period' => 4, 'StartDate' => self::DAY, 'TotalHours' => 0, 'Charge' => 0,
            'Paid' => 1, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 4, 'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0,
            'ClassType' => 'one_on_one', 'week' => 6, 'time' => '10:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_repeat_reads_preview_the_same_missing_lesson_without_creating_history_or_using_credit(): void
    {
        Carbon::setTestNow(Carbon::parse(self::DAY . ' 19:00:00', 'Asia/Taipei'));
        $before = $this->state();
        DB::enableQueryLog();
        for ($i = 0; $i < 2; $i++) {
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()
                ->assertJsonPath('date', self::DAY)->assertJsonPath('branch_id', 1)
                ->assertJsonPath('completeness', 'full')->assertJsonPath('api_kind', 'director_today')
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', null)
                ->assertJsonPath('data.0.start_time', '10:00')->assertJsonPath('data.0.teacher_name', '原任')
                ->assertJsonPath('data.0.status', 'projected');
        }
        $this->assertSame($before, $this->state());
        foreach (DB::getQueryLog() as $query) {
            $this->assertDoesNotMatchRegularExpression('/^\s*(update|insert|delete|replace)\b.*\b(ClassSession|LearningRecord|StudentClass|StudentSingIn|schedules)\b/i', $query['query']);
        }
        // Positive control: the old single-day GET on this exact fixture creates business rows.
        $this->withToken($this->director)->getJson('/api/v1/class-sessions?branch_id=1&start=' . self::DAY . '&end=' . self::DAY)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.start_time', '10:00');
        $this->assertGreaterThan(0, ClassSession::count());
        $this->assertGreaterThan(0, LearningRecord::count());
    }

    public function test_branch_and_role_are_required_and_billing_campus_cannot_expand_the_teaching_day(): void
    {
        $this->withToken($this->teacher)->getJson(self::PATH)->assertForbidden();
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions?branch_id=2')->assertForbidden();
        $this->withToken($this->director)->getJson('/api/v1/director/today-sessions')->assertUnprocessable();
        $this->course->forceFill(['teaching_campus_id' => 2])->save();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        $this->lesson('scheduled');
        $this->withToken($this->director)->getJson(self::PATH . '&student_class_id=' . $this->course->ID)
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_actual_lesson_wins_and_dashboard_does_not_receive_notes_charges_or_record_details(): void
    {
        $id = $this->lesson('attended');
        $this->scheduled();
        $data = $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'attended')->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'student_class_id', 'student_name', 'teacher_name',
            'subject_name', 'start_time', 'end_time', 'status'], array_keys($data));
    }

    public function test_a_cancelled_lesson_cannot_be_revived_by_either_schedule_or_recurrence(): void
    {
        $this->lesson('cancelled');
        $this->scheduled();
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_same_day_substitution_without_a_lesson_is_visible_once_as_a_preview(): void
    {
        $anchor = $this->scheduled(['status' => 'rescheduled']);
        $this->scheduled(['teacher_id' => $this->subId, 'original_schedule_id' => $anchor->id]);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.teacher_name', '代課')->assertJsonPath('data.0.status', 'projected');
        $this->assertSame(0, ClassSession::count());
    }

    public function test_other_day_reschedule_and_unbacked_extra_do_not_turn_into_lessons(): void
    {
        $anchor = $this->scheduled(['status' => 'rescheduled', 'schedule_date' => '2026-06-13']);
        $this->scheduled(['original_schedule_id' => $anchor->id]);
        $this->scheduled(['type' => 'extra', 'start_time' => '14:00', 'end_time' => '16:00']);
        $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_no_template_guess_for_manual_shared_or_stopped_courses(): void
    {
        foreach ([['Stop' => 1], ['Stop' => 0, 'PackageID' => 9], ['PackageID' => null, 'scheduling_policy' => 'manual_occurrence']] as $fields) {
            $this->course->forceFill($fields)->save();
            $this->withToken($this->director)->getJson(self::PATH)->assertOk()->assertJsonCount(0, 'data');
        }
    }

    private function staff(string $name, int $index, bool $director = false): array
    {
        $user = User::create([
            'LoginName' => 'day-' . $index . '@example.com', 'Name' => $name, 'PSW' => 'secret',
            'type' => $director ? 'A' : 'T', 'phone' => '091100055' . $index, 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => (int) $director, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return [(int) $user->id, $token];
    }

    private function scheduled(array $override = []): Schedule
    {
        return Schedule::create($override + [
            'student_id' => $this->course->StudentID, 'teacher_id' => $this->teacherId, 'subject' => '數學',
            'day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '12:00', 'duration_hours' => 2,
            'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 1,
            'branch_id' => 1, 'schedule_date' => self::DAY, 'student_course_id' => $this->course->ID,
        ]);
    }

    private function lesson(string $status): int
    {
        return (int) ClassSession::create([
            'StudentClassID' => $this->course->ID, 'SessionDate' => self::DAY, 'SubjectID' => 1,
            'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'Status' => $status,
        ])->id;
    }

    private function state(): array
    {
        return [ClassSession::count(), Schedule::count(), LearningRecord::count(), ScheduleAuditLog::count(),
            DB::table('StudentSingIn')->count(), $this->course->fresh()->getAttributes()];
    }
}
