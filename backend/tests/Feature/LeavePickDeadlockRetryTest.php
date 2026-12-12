<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\ExceptionWorkflowService;
use App\Services\LeaveTeacherStageService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** #6224: a leave resend racing a pick can deadlock; the pick re-runs whole and books exactly one makeup, not a 500. */
class LeavePickDeadlockRetryTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;

    protected function connectionsToTransact()
    {
        return []; // Laravel re-runs a deadlocked closure only at the outermost transaction.
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_deadlocked_parent_pick_runs_again_and_books_one_makeup(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-01 10:00:00'));
        config(['leave_teacher.campus_ids' => [1]]);
        $teacher = User::create(['LoginName' => 'leave-deadlock@example.com', 'Name' => '老師', 'PSW' => 'secret', 'type' => 'T', 'phone' => 912777001]);
        $student = Student::create(['name' => '請假學生', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => '測試學校', 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0912077701']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-05-01', 'EndDate' => '2026-06-30', 'TotalHours' => 8, 'Charge' => 8800, 'Paid' => 1,
            'Rate' => 1100, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        $original = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-05-06', 'StartTime' => '18:30',
            'EndTime' => '20:30', 'Status' => 'leave_requested']);
        $workflows = app(ExceptionWorkflowService::class);
        $case = $workflows->createOrGet([
            'source_key' => "parent_leave:class_session:{$original->id}", 'campus_id' => 1, 'student_id' => $student->id,
            'student_class_id' => $course->ID, 'class_session_id' => $original->id, 'type' => 'student_leave',
            'status' => ExceptionWorkflow::PARENT_CHOOSING, 'teacher_user_id' => $teacher->id,
        ]);
        $workflows->replaceCandidates($case, [['rank' => 1, 'candidate_date' => '2026-05-07', 'start_time' => '18:30', 'end_time' => '20:30',
            'teacher_id' => $teacher->id, 'status' => 'available', 'expires_at' => Carbon::parse('2026-05-07 18:30:00')]]);
        $slotId = (int) DB::table('exception_workflow_candidates')->where('workflow_id', $case->id)->value('id');

        $deadlocks = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$deadlocks) {
            // The makeup's schedule row is already written in this attempt, so a half-kept attempt would show up below.
            if (!$deadlocks && str_starts_with(strtolower($sql), 'insert into `classsession`')) {
                $deadlocks++;
                $error = new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
                $error->errorInfo = ['40001', 1213, $error->getMessage()];
                throw new QueryException('mysql', $sql, [], $error);
            }
        });

        $booked = app(LeaveTeacherStageService::class)->parentPick((int) $case->id, (int) $student->id, $slotId, 'k');

        $this->assertSame(1, $deadlocks);
        $this->assertSame('confirmed', $booked->fresh()->status);
        $this->assertSame(1, Schedule::where('student_course_id', $course->ID)->where('type', 'extra')->count());
        $this->assertSame(1, ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-05-07')->count());
        $this->assertSame('leave', $original->fresh()->Status);
    }
}
