<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\SubstituteScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * In-app #611: dragging a substituted lesson (no teacher_id in the payload) is checked against, and keeps, the
 * substitute. The failing shape: a lesson moved once, then substituted (flag on, the live row has no anchor at its slot).
 */
class RescheduleKeepsSubstituteTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private int $aId;
    private int $bId;
    private StudentClass $sc;
    private ClassSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-04-18 08:00:00', 'Asia/Taipei'));
        $mk = function (string $name, string $type, int $admin) {
            $u = User::create(['LoginName' => "{$name}@r611.example.com", 'Name' => $name, 'PSW' => 'x', 'type' => $type,
                'phone' => '09' . random_int(10000000, 99999999), 'MustChangePassword' => false]);
            UserCampus::create(['CampusID' => 1, 'UserID' => $u->id, 'Admin' => $admin, 'Approved' => 1]);

            return $u;
        };
        $dir = $mk('dir611', 'A', 1);
        $this->aId = (int) $mk('teachera611', 'T', 0)->id;
        $this->bId = (int) $mk('teacherb611', 'T', 0)->id;
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $dir->id, 'token' => $this->token, 'expires_at' => now()->addDay()]);
        $this->sc = $this->course($this->aId);
        $this->session = ClassSession::create(['StudentClassID' => $this->sc->ID, 'SessionDate' => '2026-04-19',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flags')]
    public function test_drag_of_a_moved_then_substituted_lesson_checks_and_keeps_the_substitute(bool $v2): void
    {
        $this->movedThenSubstituted($v2);
        $this->busy($this->aId); // the contract teacher is busy at the target, the substitute is free

        $this->drag()->assertOk()->assertJsonPath('committed', true);

        $this->assertSame($this->bId, SubstituteScheduleService::teacherForOccurrence((int) $this->sc->ID, '2026-04-22', $this->aId, '15:00'));
        $this->assertDatabaseHas('schedules', ['student_course_id' => $this->sc->ID, 'status' => 'scheduled',
            'schedule_date' => '2026-04-22', 'teacher_id' => $this->bId]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('flags')]
    public function test_drag_is_refused_when_the_substitute_is_busy(bool $v2): void
    {
        $this->movedThenSubstituted($v2);
        $this->busy($this->bId); // the substitute is busy at the target, the contract teacher is free
        $before = DB::table('schedules')->orderBy('id')->get()->toJson();

        $this->drag()->assertStatus(409)->assertJsonPath('code', 'schedule_conflict')->assertJsonPath('conflicts.0.type', 'teacher_capacity');

        $this->assertSame($before, DB::table('schedules')->orderBy('id')->get()->toJson());
        $this->assertSame('2026-04-21', Carbon::parse($this->session->fresh()->SessionDate)->toDateString());
    }

    public static function flags(): array
    {
        return ['flag on (TD-076)' => [true], 'flag off' => [false]];
    }

    private function movedThenSubstituted(bool $v2): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false, 'FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => $v2]]);
        $this->api()->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $this->sc->ID, 'old_date' => '2026-04-19', 'old_start_time' => '13:00',
            'new_date' => '2026-04-21', 'start_time' => '15:00', 'end_time' => '17:00', 'ensure_schedule_exception' => true,
        ])->assertOk();
        $this->api()->postJson("/api/v1/class-sessions/{$this->session->id}/substitute", ['substitute_teacher_id' => $this->bId])->assertOk();
        $this->assertSame($this->bId, SubstituteScheduleService::teacherForOccurrence((int) $this->sc->ID, '2026-04-21', $this->aId, '15:00'));
    }

    /** The calendar drag payload: no teacher_id. */
    private function drag()
    {
        return $this->api()->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $this->sc->ID, 'old_date' => '2026-04-21', 'old_start_time' => '15:00',
            'new_date' => '2026-04-22', 'start_time' => '15:00', 'end_time' => '17:00', 'ensure_schedule_exception' => true,
        ]);
    }

    private function busy(int $teacherId): void
    {
        $other = $this->course($teacherId);
        ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => '2026-04-22', 'StartTime' => '15:00', 'EndTime' => '17:00', 'Status' => 'scheduled']);
        DB::table('schedules')->insert(['student_id' => $other->StudentID, 'teacher_id' => $teacherId, 'day_of_week' => 3,
            'subject' => 'synthetic', 'type' => 'normal', 'status' => 'scheduled', 'deduction' => 1, 'branch_id' => 1,
            'student_course_id' => $other->ID, 'schedule_date' => '2026-04-22', 'start_time' => '15:00', 'end_time' => '17:00',
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function course(int $teacherId): StudentClass
    {
        $stu = Student::create(['name' => 'R611 student', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);

        return StudentClass::create([
            'StudentID' => $stu->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacherId, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 16, 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 6, 'UsedSessions' => 2, 'Charge' => 1600, 'Pay' => 12800, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
    }

    private function sharedPlan(): void
    {
        foreach ([[8301, '歷史'], [8302, '地理']] as [$id, $name]) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        $pool = DB::table('course_packages')->insertGetId([
            'student_id' => $this->sc->StudentID, 'campus_id' => 1, 'name' => 'Shared',
            'total_sessions' => 8, 'used_sessions' => 2, 'remaining_sessions' => 6,
            'class_type' => 'one_on_one', 'billing_mode' => 'count', 'enabled' => 1, 'stop' => 0,
        ]);
        $this->sc->forceFill(['SubjectID' => 8301, 'PackageID' => $pool])->save();
        $this->sc->replicate()->forceFill(['SubjectID' => 8302, 'TeacherID' => $this->bId,
            'week' => 3, 'time' => '15:00:00'])->save();
        DB::table('teacher_subject_levels')->insert(['teacher_id' => $this->bId, 'subject_id' => 8302, 'level' => 'elementary']);
    }

    private function poolCourse(): StudentClass
    {
        return StudentClass::query()->where('PackageID', $this->sc->fresh()->PackageID)->where('SubjectID', 8302)->firstOrFail();
    }

    private function wrongSubjectLessons(): int
    {
        return (int) DB::selectOne(SubstituteScheduleService::POOL_OTHER_SUBJECT_SUBSTITUTE_SQL)->c;
    }

    private function moveTo(string $date, ?int $teacherId)
    {
        return $this->api()->postJson('/api/v1/learning-records/reschedule-session', array_filter([
            'student_class_id' => $this->sc->ID, 'old_date' => '2026-04-19', 'old_start_time' => '13:00',
            'new_date' => $date, 'start_time' => '15:00', 'end_time' => '17:00',
            'teacher_id' => $teacherId, 'ensure_schedule_exception' => true,
        ]));
    }

    public static function moves(): array
    {
        $out = [];
        foreach (['reschedule with a teacher', 'substitute with a new time', 'moved, then substitute'] as $via) {
            foreach ([true, false] as $v2) {
                foreach ([true, false] as $scoped) {
                    $out[$via . ($v2 ? ', flag on' : ', flag off') . ($scoped ? '' : ', teacher without subject settings')] = [$via, $v2, $scoped];
                }
            }
        }

        return $out;
    }

    public function test_pool_substitution_with_a_new_time_also_references_the_existing_target_without_moving(): void
    {
        $this->sharedPlan();
        $target = $this->poolCourse();
        $occupied = ClassSession::create([
            'StudentClassID' => $target->ID, 'SessionDate' => '2026-04-22',
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled',
        ]);
        $this->api()->postJson("/api/v1/class-sessions/{$this->session->id}/substitute", [
            'substitute_teacher_id' => $this->bId, 'new_date' => '2026-04-22', 'new_start_time' => '15:00', 'new_end_time' => '17:00',
        ])->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict')
            ->assertJsonPath('existing_lesson', ['course_id' => (int) $target->ID, 'session_id' => (int) $occupied->id]);
        self::assertSame('2026-04-19', Carbon::parse($this->session->fresh()->SessionDate)->toDateString());
        self::assertSame((int) $this->sc->ID, (int) $this->session->fresh()->StudentClassID);
        self::assertSame(0, DB::table('class_session_reassignments')->count());
        self::assertSame(0, DB::table('schedules')->count());
    }

    /** #6530: the leak found on 2026-12-24. A lesson moved to another date AND given to the pool's other teacher. */
    #[\PHPUnit\Framework\Attributes\DataProvider('moves')]
    public function test_a_pool_lesson_moved_and_given_to_the_other_teacher_becomes_their_own_lesson(string $via, bool $v2, bool $scoped): void
    {
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => $v2]]);
        $this->sharedPlan();
        if (!$scoped) {
            DB::table('teacher_subject_levels')->delete();
        }
        $target = $this->poolCourse();
        $substitute = "/api/v1/class-sessions/{$this->session->id}/substitute";
        if ($via === 'moved, then substitute') {
            $this->moveTo('2026-04-22', null)->assertOk()->assertJsonMissing(['subject_moved' => true]);
        }
        $done = match ($via) {
            'reschedule with a teacher' => $this->moveTo('2026-04-22', $this->bId),
            'substitute with a new time' => $this->api()->postJson($substitute, ['substitute_teacher_id' => $this->bId,
                'new_date' => '2026-04-22', 'new_start_time' => '15:00', 'new_end_time' => '17:00']),
            default => $this->api()->postJson($substitute, ['substitute_teacher_id' => $this->bId]),
        };
        $done->assertOk()->assertJsonPath('subject_moved', true)->assertJsonPath('new_student_class_id', (int) $target->ID);

        $lesson = $this->session->fresh();
        self::assertSame([(int) $target->ID, '2026-04-22', '15:00'],
            [(int) $lesson->StudentClassID, Carbon::parse($lesson->SessionDate)->toDateString(), substr((string) $lesson->StartTime, 0, 5)]);
        self::assertSame(0, DB::table('schedules')->where('status', 'scheduled')->count(), 'no live substitute row is left');
        $marker = DB::table('schedules')->where('status', 'rescheduled')->get();
        self::assertSame(['2026-04-19'], $marker->pluck('schedule_date')->map(fn ($d) => substr((string) $d, 0, 10))->all(), 'the original slot stays moved away');
        self::assertSame($this->bId, SubstituteScheduleService::teacherForOccurrence((int) $target->ID, '2026-04-22', $this->bId, '15:00'));
        self::assertSame(0, $this->wrongSubjectLessons());
        $this->assertDatabaseMissing('Notifications', ['Type' => 'substitute']);
        self::assertSame(1, DB::table('class_session_reassignments')->count());
    }

    /** After the lesson moved to the other course, the old request is never answered as done: nothing says which lesson it was. */
    #[\PHPUnit\Framework\Attributes\DataProvider('sentAgain')]
    public function test_a_move_sent_again_after_the_lesson_changed_course_is_refused_and_writes_nothing(string $case): void
    {
        $this->sharedPlan();
        $this->moveTo('2026-04-22', $this->bId)->assertOk();
        if ($case === 'another lesson took its place') {
            // The first lesson moves on; a second one, from another slot, lands where the first had been.
            DB::table('ClassSession')->where('id', $this->session->id)->update(['SessionDate' => '2026-04-29']);
            $second = ClassSession::create(['StudentClassID' => $this->sc->ID, 'SessionDate' => '2026-04-20',
                'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'scheduled']);
            $this->api()->postJson('/api/v1/learning-records/reschedule-session', ['student_class_id' => $this->sc->ID, 'old_date' => '2026-04-20',
                'old_start_time' => '13:00', 'new_date' => '2026-04-22', 'start_time' => '15:00', 'end_time' => '17:00',
                'teacher_id' => $this->bId, 'ensure_schedule_exception' => true])->assertOk()->assertJsonPath('session_id', (int) $second->id);
        }
        $state = fn () => [DB::table('schedules')->orderBy('id')->get()->toJson(), DB::table('ClassSession')->orderBy('id')->get()->toJson(), DB::table('class_session_reassignments')->count()];
        $before = $state();
        $this->api()->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $this->sc->ID, 'old_date' => '2026-04-19', 'old_start_time' => '13:00', 'new_date' => '2026-04-22', 'start_time' => '15:00',
            'end_time' => $case === 'another length' ? '18:00' : '17:00', 'teacher_id' => $case === 'another teacher' ? $this->aId : $this->bId,
            'ensure_schedule_exception' => true,
        ])->assertStatus(409)->assertJsonPath('code', 'lesson_already_moved')->assertJsonMissing(['committed' => true]);
        self::assertSame($before, $state());
    }

    public static function sentAgain(): array
    {
        return [['same request'], ['another length'], ['another teacher'], ['another lesson took its place']];
    }

    /** Two courses, or one that has ended: nobody can tell which subject it is. Refused, and nothing is written. */
    #[\PHPUnit\Framework\Attributes\DataProvider('unclearTargets')]
    public function test_a_move_to_the_other_teacher_is_refused_when_the_course_is_unclear(string $case): void
    {
        $this->sharedPlan();
        DB::table('teacher_subject_levels')->delete();
        $target = $this->poolCourse();
        if ($case === 'ended') {
            DB::table('StudentClass')->where('ID', $target->ID)->update(['Stop' => 1]);
        } else {
            DB::table('Subject')->updateOrInsert(['id' => 8303], ['Subject_Name' => '公民', 'School_id' => 1, 'Grade_no' => 1]);
            $target->replicate()->forceFill(['SubjectID' => 8303])->save();
        }
        $this->moveTo('2026-04-22', $this->bId)->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        foreach ([[], ['new_date' => '2026-04-22', 'new_start_time' => '15:00', 'new_end_time' => '17:00']] as $time) {
            $this->api()->postJson("/api/v1/class-sessions/{$this->session->id}/substitute", ['substitute_teacher_id' => $this->bId] + $time)
                ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        }
        self::assertSame(0, DB::table('schedules')->count());
        self::assertSame('2026-04-19', Carbon::parse($this->session->fresh()->SessionDate)->toDateString());
    }

    public static function unclearTargets(): array
    {
        return [['ended'], ['two courses']];
    }

    /** The calendar drag names no teacher: the teacher the timetable already gives the lesson to decides. */
    #[\PHPUnit\Framework\Attributes\DataProvider('flags')]
    public function test_shared_plan_drag_of_a_lesson_the_other_teacher_covers_moves_it_to_their_course(bool $v2): void
    {
        $this->movedThenSubstituted($v2);
        $this->sharedPlan();
        self::assertSame(1, $this->wrongSubjectLessons(), 'the shape left behind before this fix');
        $this->drag()->assertOk()->assertJsonPath('subject_moved', true);
        self::assertSame((int) $this->poolCourse()->ID, (int) $this->session->fresh()->StudentClassID);
        self::assertSame(0, DB::table('schedules')->where('status', 'scheduled')->count());
        self::assertSame(0, $this->wrongSubjectLessons());
    }

    /** Anything refused after the move began leaves the lesson, its rows and the other teacher's course untouched. */
    public function test_a_refused_move_to_the_other_teacher_writes_nothing(): void
    {
        $this->sharedPlan();
        ClassSession::create(['StudentClassID' => $this->poolCourse()->ID, 'SessionDate' => '2026-04-22',
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled']);
        $this->moveTo('2026-04-22', $this->bId)->assertUnprocessable();
        self::assertSame(0, DB::table('schedules')->count());
        self::assertSame([(int) $this->sc->ID, '2026-04-19'],
            [(int) $this->session->fresh()->StudentClassID, Carbon::parse($this->session->fresh()->SessionDate)->toDateString()]);
    }

    /** Writers that cannot move the lesson themselves refuse in plain words; a teacher outside the plan still works. */
    public function test_other_writers_refuse_to_put_the_pools_other_teacher_on_a_lesson(): void
    {
        $this->sharedPlan();
        DB::table('teacher_subject_levels')->delete();
        $outsider = User::create(['LoginName' => 'out@r611.example.com', 'Name' => 'out', 'PSW' => 'x', 'type' => 'T',
            'phone' => '0911611611', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $outsider->id, 'Admin' => 0, 'Approved' => 1]);
        $row = ['student_id' => $this->sc->StudentID, 'student_course_id' => $this->sc->ID, 'branch_id' => 1, 'day_of_week' => 7,
            'start_time' => '13:00', 'end_time' => '15:00', 'schedule_date' => '2026-04-19', 'type' => 'normal', 'class_type' => 'one_on_one'];
        $anchor = (int) $this->api()->postJson('/api/v1/schedules', $row + ['teacher_id' => $this->aId, 'status' => 'rescheduled'])->assertCreated()->json('id');

        // Legacy two-step client: same day, another day, and a makeup.
        foreach ([[], ['schedule_date' => '2026-04-22', 'day_of_week' => 3], ['type' => 'extra', 'original_schedule_id' => null, 'schedule_date' => '2026-04-23', 'day_of_week' => 4]] as $change) {
            $res = $this->api()->postJson('/api/v1/schedules', $change + ['teacher_id' => $this->bId, 'status' => 'scheduled', 'original_schedule_id' => $anchor] + $row)
                ->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
            self::assertStringContainsString('指定代課', $res->json('message'));
        }
        $live = (int) $this->api()->postJson('/api/v1/schedules', ['teacher_id' => $outsider->id, 'status' => 'scheduled', 'original_schedule_id' => $anchor] + $row)
            ->assertCreated()->json('id');
        $this->api()->putJson("/api/v1/schedules/{$live}", ['teacher_id' => $this->bId])->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');

        // Adding a lesson, and handing over its assessment.
        $this->api()->postJson("/api/v1/student-classes/{$this->sc->ID}/add-session", ['session_date' => '2026-04-10', 'start_time' => '10:00',
            'end_time' => '12:00', 'teacher_id' => $this->bId])->assertUnprocessable()->assertJsonPath('code', 'lesson_subject_conflict');
        $record = LearningRecord::create(['StudentClassID' => $this->sc->ID, 'ClassSessionID' => $this->session->id, 'TeacherID' => $this->aId,
            'SessionDate' => '2026-04-19', 'StartTime' => '13:00', 'EndTime' => '15:00', 'Content' => '', 'Status' => 'pending']);
        $this->api()->patchJson("/api/v1/learning-records/{$record->id}/teacher", ['TeacherID' => $this->bId])->assertUnprocessable();

        self::assertSame($this->aId, (int) $record->fresh()->TeacherID);
        self::assertSame(1, ClassSession::query()->count());
        self::assertSame(0, $this->wrongSubjectLessons());
    }

    /** 老師請假批次代課 goes through the same substitute endpoint. */
    public function test_batch_substitute_moves_the_lesson_to_the_other_teachers_course(): void
    {
        $this->sharedPlan();
        DB::table('teacher_subject_levels')->delete();
        $this->api()->postJson('/api/v1/teacher-leaves/batch-substitute', ['atomic' => true,
            'assignments' => [['class_session_id' => $this->session->id, 'substitute_teacher_id' => $this->bId]]])
            ->assertOk()->assertJsonPath('summary.success', 1);
        self::assertSame((int) $this->poolCourse()->ID, (int) $this->session->fresh()->StudentClassID);
        self::assertSame(0, DB::table('schedules')->count());
    }

    /** A teacher who also teaches this very subject in the plan is an ordinary substitute: no subject changes. */
    public function test_a_teacher_of_the_same_subject_in_the_plan_stays_an_ordinary_substitute(): void
    {
        $this->sharedPlan();
        DB::table('teacher_subject_levels')->delete();
        $this->sc->replicate()->forceFill(['TeacherID' => $this->bId])->save();
        $this->api()->postJson("/api/v1/class-sessions/{$this->session->id}/substitute", ['substitute_teacher_id' => $this->bId])
            ->assertOk()->assertJsonMissing(['subject_moved' => true]);
        self::assertSame((int) $this->sc->ID, (int) $this->session->fresh()->StudentClassID);
    }

    private function api()
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json']);
    }
}
