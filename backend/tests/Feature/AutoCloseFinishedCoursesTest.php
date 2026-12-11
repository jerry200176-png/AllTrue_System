<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** #6187: finished, paid, idle-30-days count-mode courses close themselves; everything else stays open. */
class AutoCloseFinishedCoursesTest extends TestCase
{
    use RefreshDatabase;

    private function course(array $overrides, ?int $lastLessonDaysAgo): StudentClass
    {
        $student = Student::create([
            'name' => '結案', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => '測',
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0912' . random_int(100000, 999999),
        ]);
        $course = StudentClass::create($overrides + [
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-01-01', 'EndDate' => '2026-03-31',
            'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 8,
        ]);
        if ($lastLessonDaysAgo !== null) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->subDays($lastLessonDaysAgo)->toDateString(),
                'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'attended',
            ]);
        }

        return $course;
    }

    public function test_only_used_up_paid_courses_idle_for_30_days_close(): void
    {
        $done = $this->course([], 31);
        $recent = $this->course([], 10);                                 // renewal reminder still up
        $lessonsLeft = $this->course(['RemainingSessions' => 2, 'UsedSessions' => 6], 40);
        $unpaid = $this->course(['Paid' => 0], 40);
        $trial = $this->course(['ClassType' => 'trial'], 40);
        $tutoring = $this->course(['SessionCount' => 0, 'UsedSessions' => 0], 40);   // counter reads 0, nothing bought
        $alreadyClosed = $this->course(['closed_reason' => 'usage_settled'], 40);   // legacy Stop=0 with a reason

        $this->artisan('courses:auto-close-finished --dry-run')->expectsOutputToContain("closed=1 ")->assertSuccessful();
        $this->assertSame(0, (int) $done->fresh()->Stop, 'dry run writes nothing');

        $this->artisan('courses:auto-close-finished')->expectsOutputToContain("ids={$done->ID}")->assertSuccessful();
        $this->assertSame([1, 'completed'], [(int) $done->fresh()->Stop, $done->fresh()->closed_reason]);
        foreach ([$recent, $lessonsLeft, $unpaid, $trial, $tutoring, $alreadyClosed] as $open) {
            $this->assertSame(0, (int) $open->fresh()->Stop, "course {$open->ID} stays open");
            $this->assertSame($open->closed_reason, $open->fresh()->closed_reason);
        }
    }
}
