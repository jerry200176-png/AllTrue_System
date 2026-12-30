<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6665. Closing a course shouldn't make an existing held lesson disappear from the creation prompt. */
class RecentHeldLessonsTest extends TestCase
{
    use RefreshDatabase;

    private Student $student;
    private int $branch;
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-26 15:00:00', 'Asia/Taipei'));
        $this->branch = (int) Campus::factory()->create()->id;
        $this->student = Student::create(['name' => '測試學生', 'CampusID' => $this->branch,
            'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->path = "/api/v1/students/{$this->student->id}/recent-held-lessons";
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function query(): string
    {
        return $this->path . '?branch_id=' . $this->branch . '&subject_ids[]=1';
    }

    public function test_only_recently_ended_same_subject_lessons_that_happened_are_returned(): void
    {
        $course = $this->ended(7 * 86400); // inclusive, lesson can predate that week
        $ids = [];
        foreach (['attended', 'completed', 'late', 'leave', 'scheduled', 'cancelled', 'absent'] as $i => $status) {
            $ids[] = $this->lesson($course, $status, 12 + $i);
        }
        $this->lesson($this->ended(7 * 86400 + 1));
        $this->lesson($this->ended(120, ['SubjectID' => 2]));
        $this->lesson($this->ended(120, ['Stop' => 0]));
        $this->lesson($this->ended(120, ['closed_reason' => null]));
        $this->lesson($this->ended(120, ['ScheduleMode' => 'date'])); // legacy pause
        $this->lesson($this->ended(120, [], 'student_class.close_reopened'));
        $this->lesson($this->ended(-10));
        $this->lesson($this->ended(120, [], null)); // EndDate on its own proves nothing
        $this->lesson($this->ended(120, [], 'student_class.closed', $this->branch + 1));
        $before = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $response = $this->withToken($this->token('A'))->getJson($this->query())->assertOk();
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $data = $response->json('data');
        $this->assertSame(array_slice($ids, 0, 3), array_column($data, 'class_session_id'));
        $this->assertEqualsCanonicalizing(['class_session_id', 'student_class_id', 'subject_id', 'locked', 'closed_on', 'date', 'start_time', 'end_time'], array_keys($data[0]));
        $this->assertSame((int) $course->ID, $data[0]['student_class_id']);
        $this->assertSame('2026-12-19', $data[0]['closed_on']);
        $this->assertSame('2026-12-14', $data[0]['date']);
        $this->assertSame('16:00', $data[0]['start_time']);
        $this->assertSame('17:00', $data[0]['end_time']);
        $this->assertFalse($response->json('truncated'));
        $this->assertSame($before, DB::table('ClassSession')->orderBy('id')->get()->toJson());
    }

    public function test_locked_lessons_warn_without_a_move_and_invalid_evidence_never_qualifies(): void
    {
        $other = Student::create(['name' => '另一位', 'CampusID' => $this->branch, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->lesson($this->ended(42, ['StudentID' => $other->id]));
        $invalid = $this->ended(43);
        DB::table('security_audit_events')->where('subject_ref', SecurityAuditEvent::ref('student_class', $invalid->ID))
            ->update(['outcome' => 'failed']);
        $this->lesson($invalid);
        foreach (['completed', 'waived', 'refunded'] as $i => $reason) {
            $this->lesson($this->ended(120, ['closed_reason' => $reason]), 'attended', 3 + $i);
        }
        $this->withToken($this->token('A'))->getJson($this->query())->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('data.0.locked', false)
            ->assertJsonPath('data.1.locked', true)->assertJsonPath('data.2.locked', true);
    }

    public function test_only_directors_of_the_selected_home_campus_can_read_even_when_a_student_id_is_known(): void
    {
        $this->lesson($this->ended(120));
        $this->getJson($this->query())->assertUnauthorized();
        $this->withToken($this->token('T'))->getJson($this->query())->assertForbidden();
        $this->withToken($this->token('A', $this->branch + 1))->getJson($this->query())->assertForbidden();
        $this->withToken($this->token('S'))->getJson($this->query())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->path . '?branch_id=' . ($this->branch + 1) . '&subject_ids[]=1')->assertNotFound();
        $this->withToken($this->token('A'))->getJson($this->path)->assertUnprocessable();
        $this->getJson($this->query() . '&subject_ids[]=1')->assertUnprocessable();
        $this->getJson($this->query() . '&subject_ids[]=-1')->assertUnprocessable();
    }

    public function test_only_a_matching_plan_is_included_and_the_list_cannot_look_complete_when_capped(): void
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->branch,
            'name' => '測試方案', 'total_sessions' => 100, 'used_sessions' => 0, 'billing_mode' => 'count']);
        $course = $this->ended(5, ['PackageID' => $plan->id]);
        for ($i = 0; $i < 51; $i++) {
            $this->lesson($course, 'attended', $i + 1);
        }
        $this->withToken($this->token('A'))->getJson($this->query())->assertOk()
            ->assertJsonCount(50, 'data')->assertJsonPath('truncated', true);
        DB::table('course_packages')->where('id', $plan->id)->update(['campus_id' => Campus::factory()->create()->id]);
        $this->getJson($this->query())->assertOk()->assertJsonPath('data', []);
    }

    private function ended(int $seconds, array $values = [], ?string $event = 'student_class.closed', ?int $branch = null): StudentClass
    {
        $course = StudentClass::create($values + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => now()->subMonths(3), 'EndDate' => now(), 'TotalHours' => 0, 'Charge' => 0, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(),
            'Stop' => 1, 'closed_reason' => 'completed', 'ScheduleMode' => 'count', 'SessionCount' => 60,
            'SessionDuration' => 60, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one', 'UsedSessions' => 52,
        ]);
        if ($event !== null) {
            $time = Carbon::now();
            Carbon::setTestNow($time->copy()->subSeconds($seconds));
            $ctx = ['subject_type' => 'student_class', 'subject_id' => $course->ID, 'campus_id' => $branch ?? $this->branch];
            SecurityAuditEvent::append('student_class.closed', 'success', $ctx, ['reason_code' => 'completed'], true);
            if ($event !== 'student_class.closed') {
                SecurityAuditEvent::append($event, 'success', $ctx, [], true);
            }
            Carbon::setTestNow($time);
        }
        return $course;
    }

    private function lesson(StudentClass $course, string $status = 'attended', int $days = 9): int
    {
        return DB::table('ClassSession')->insertGetId(['StudentClassID' => $course->ID, 'SessionDate' => now()->subDays($days)->toDateString(),
            'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => $status, 'Note' => 'private note']);
    }

    private function token(string $type, ?int $campus = null): string
    {
        $user = User::create(['LoginName' => uniqid('recent-') . '@example.com', 'Name' => '測試', 'PSW' => 'unused',
            'type' => $type, 'phone' => '0900000000']);
        if ($type !== 'S') {
            UserCampus::create(['CampusID' => $campus ?? $this->branch, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }
}
