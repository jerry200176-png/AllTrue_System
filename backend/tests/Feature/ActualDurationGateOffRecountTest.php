<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\SessionDeductionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Scheduling\DeductionBasis;
use App\Services\SessionDeductionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #3984 pilot-start pieces: the ledger records whether each attendance deduct was a makeup, and after the
 * actual-duration gate turns off `sessions:recompute-actual-duration` recounts opted-in courses (ordinary lessons
 * deducted by minutes count one whole lesson again; #613 makeups keep their minutes).
 */
class ActualDurationGateOffRecountTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private int $studentId;
    private int $teacherId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['perfflags.actual_duration_deduction_enabled' => true]);
        $this->teacherId = $this->mkUser('T', 'gor-t' . uniqid() . '@e.com');
        UserCampus::create(['CampusID' => 1, 'UserID' => $this->teacherId, 'Admin' => 0, 'Approved' => 1]);
        $directorId = $this->mkUser('A', 'gor-d' . uniqid() . '@e.com');
        UserCampus::create(['CampusID' => 1, 'UserID' => $directorId, 'Admin' => 1, 'Approved' => 1]);
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $directorId, 'token' => $this->token, 'expires_at' => now()->addDay()]);
        $this->studentId = (int) Student::create([
            'name' => 'gate-off ' . uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
    }

    public function test_marker_is_written_for_a_makeup_and_not_for_a_normal_lesson(): void
    {
        $sc = $this->course();
        $normal = $this->session($sc->ID, 20, '14:00', '15:30');
        $makeup = $this->session($sc->ID, 19, '14:00', '15:30', true);

        $this->attend($sc->ID, $normal->id)->assertCreated();
        $this->attend($sc->ID, $makeup->id)->assertCreated();

        $this->assertFalse($this->ledgerRow($sc->ID, $normal->id)->is_makeup);
        $this->assertTrue($this->ledgerRow($sc->ID, $makeup->id)->is_makeup);
    }

    public function test_gated_off_recount_keeps_makeup_minutes_after_the_extra_row_is_hard_deleted(): void
    {
        $sc = $this->course();
        $makeup = $this->session($sc->ID, 20, '14:00', '15:30', true);
        $normal = $this->session($sc->ID, 19, '14:00', '15:30');
        $this->attend($sc->ID, $makeup->id)->assertCreated();
        $this->attend($sc->ID, $normal->id)->assertCreated();

        DB::table('schedules')->where('student_course_id', $sc->ID)->where('type', 'extra')->delete();
        config(['perfflags.actual_duration_deduction_enabled' => false]);
        SessionDeductionService::recomputeCounters($sc->ID);

        // 960 purchased - 90 (makeup keeps its minutes) - 120 (ordinary lesson whole again). Without the marker the
        // makeup would count whole as well: 720.
        $fresh = $sc->fresh();
        $this->assertSame(750, (int) $fresh->RemainingMinutes);
        $this->assertSame(6, (int) $fresh->RemainingSessions);
        $this->assertSame(2, (int) $fresh->UsedSessions);
    }

    public function test_dry_run_writes_nothing_and_apply_recounts_three_90_minute_lessons_to_3_of_5(): void
    {
        $sc = $this->course();
        foreach ([22, 21, 20] as $daysAgo) {
            $this->attend($sc->ID, $this->session($sc->ID, $daysAgo, '14:00', '15:30')->id)->assertCreated();
        }
        $this->assertSame([2, 6], $this->counters($sc), 'actual duration: 270 of 960 minutes used');
        $ledger = SessionDeductionLedger::query()->orderBy('id')->get()->toArray();

        config(['perfflags.actual_duration_deduction_enabled' => false]);
        $this->artisan('sessions:recompute-actual-duration', ['--campus' => [1]])
            ->expectsOutputToContain("course {$sc->ID} used 2->3 remaining 6->5")
            ->assertSuccessful();
        $this->assertSame([2, 6], $this->counters($sc), 'dry run (the default) writes nothing');
        $this->assertSame($ledger, SessionDeductionLedger::query()->orderBy('id')->get()->toArray());

        $this->artisan('sessions:recompute-actual-duration', ['--campus' => [2]])
            ->expectsOutputToContain('0 actual-duration course(s)')
            ->assertSuccessful();

        $this->artisan('sessions:recompute-actual-duration', ['--campus' => [1], '--apply' => true])->assertSuccessful();
        $this->assertSame([3, 5], $this->counters($sc), 'gate off: three ordinary lessons are three whole lessons');
        $this->assertSame(600, (int) $sc->fresh()->RemainingMinutes);
        $this->assertSame($ledger, SessionDeductionLedger::query()->orderBy('id')->get()->toArray(), 'the ledger is history, never rewritten');
    }

    private function counters(StudentClass $sc): array
    {
        $fresh = $sc->fresh();

        return [(int) $fresh->UsedSessions, (int) $fresh->RemainingSessions];
    }

    private function ledgerRow(int $scId, int $csId): SessionDeductionLedger
    {
        return SessionDeductionLedger::query()->where('student_class_id', $scId)->where('class_session_id', $csId)
            ->where('event_type', 'deduct')->firstOrFail();
    }

    private function course(): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $this->studentId, 'TeacherID' => $this->teacherId,
            'GradeID' => 1, 'SubjectID' => 1, 'ClassType' => 'one_on_one',
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'standard_lesson_minutes' => 120,
            'RemainingSessions' => 8, 'UsedSessions' => 0, 'deduction_basis' => DeductionBasis::ACTUAL_DURATION,
            'Rate' => 500, 'TotalHours' => 16, 'Charge' => 4000, 'Pay' => 4000, 'Paid' => 0,
            'Stop' => 0, 'by1' => 0, 'MDate' => now(),
            'StartDate' => Carbon::now()->subMonth()->toDateString(),
            'EndDate' => Carbon::now()->addMonths(6)->toDateString(),
        ]);
    }

    /** A past lesson; $makeup also books the `type=extra` schedules row at its slot. */
    private function session(int $scId, int $daysAgo, string $start, string $end, bool $makeup = false): ClassSession
    {
        $date = Carbon::now()->subDays($daysAgo)->toDateString();
        if ($makeup) {
            DB::table('schedules')->insert([
                'student_id' => $this->studentId, 'teacher_id' => $this->teacherId, 'subject' => 'Math',
                'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'start_time' => $start . ':00', 'end_time' => $end . ':00',
                'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'extra', 'deduction' => 1,
                'branch_id' => 1, 'schedule_date' => $date, 'student_course_id' => $scId, 'original_schedule_id' => 0,
            ]);
        }

        return ClassSession::create([
            'StudentClassID' => $scId, 'SessionDate' => $date,
            'StartTime' => $start . ':00', 'EndTime' => $end . ':00', 'Status' => 'scheduled',
        ]);
    }

    private function attend(int $scId, int $csId)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/attendance', [
                'StudentID' => $this->studentId, 'StudentClassID' => $scId, 'ClassSessionID' => $csId, 'Status' => 'present',
            ]);
    }

    private function mkUser(string $type, string $login): int
    {
        return (int) User::create([
            'LoginName' => $login, 'Name' => $type, 'PSW' => 'secret',
            'type' => $type, 'phone' => '0900000000', 'MustChangePassword' => false,
        ])->id;
    }
}
