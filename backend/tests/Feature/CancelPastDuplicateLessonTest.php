<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #3893: a lesson counted on both the old course and its renewal can be cancelled weeks later. */
class CancelPastDuplicateLessonTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_a_past_duplicate_gives_the_lesson_back_without_a_make_up_in_the_past(): void
    {
        $this->travelTo(Carbon::parse('2026-12-13 10:00:00'));
        $user = User::create(['LoginName' => 'dup-' . uniqid() . '@example.com', 'Name' => '主任', 'PSW' => bcrypt('pw'), 'type' => 'A', 'status' => 'active']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $student = Student::create(['name' => '重複堂學生', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => 'T', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = fn (string $start, int $count) => StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => $start, 'TotalHours' => 0, 'Charge' => 4400, 'Paid' => 1, 'Rate' => 1100, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => $count, 'SessionDuration' => 120, 'RemainingSessions' => $count,
            'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'week' => 5, 'time' => '18:00',
        ]);
        $renewal = $course('2026-09-18', 4);
        $next = $course('2026-11-06', 4);
        $lesson = fn (StudentClass $c, string $date) => DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $c->ID, 'SessionDate' => $date, 'StartTime' => '18:00', 'EndTime' => '20:00', 'Status' => 'scheduled', 'Note' => '',
        ]);
        $mark = fn (int $id) => $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/class-sessions/{$id}", ['status' => 'attended'])->assertOk();
        $duplicate = $lesson($renewal, '2026-09-18');
        foreach ([$duplicate, $lesson($renewal, '2026-10-02'), $lesson($renewal, '2026-10-16'), $lesson($renewal, '2026-10-30'), $lesson($next, '2026-11-06')] as $id) {
            $mark($id);
        }
        $this->assertSame(4, (int) StudentClass::find($renewal->ID)->UsedSessions);
        $rows = DB::table('ClassSession')->count();
        $endDate = StudentClass::find($renewal->ID)->EndDate;

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->patchJson("/api/v1/class-sessions/{$duplicate}", ['status' => 'cancelled', 'reason' => '與舊合約同一堂重複'])
            ->assertOk();

        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $duplicate)->value('Status'));
        $this->assertSame(3, (int) StudentClass::find($renewal->ID)->UsedSessions);
        $this->assertSame(1, (int) StudentClass::find($renewal->ID)->RemainingSessions, 'the lesson is back on the course');
        $this->assertSame($endDate, StudentClass::find($renewal->ID)->EndDate, 'no make-up date means no new end date');
        $this->assertSame($rows, DB::table('ClassSession')->count(), 'no make-up row in the past (main wrote one on 2026-11-06)');
        $this->assertSame(1, (int) StudentClass::find($next->ID)->UsedSessions, 'the other course keeps its lesson');
    }
}
