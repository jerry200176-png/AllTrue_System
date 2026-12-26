<?php

namespace Tests\Feature;

use App\Exceptions\SlotOccupiedException;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Services\ClassSessionMaterializationService;
use App\Services\HeldClassSessionOverlap;
use App\Services\RecordStudentSwipe;
use App\Services\StudentPresenceBackfillService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6665: one student, one time, one held lesson. The write routes refuse a second one; the data check lists the old ones. */
final class HeldClassSessionOverlapTest extends TestCase
{
    use RefreshDatabase;

    private const CODE = 'student_slot_already_held';
    private const DAY = '2026-12-20';

    private Campus $campus;
    private Student $student;
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        $this->campus = Campus::factory()->create();
        $this->student = $this->student();
        $this->teacher = $this->user('T', '測試甲');
        $this->withToken($this->token($this->user('S', '總部')));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_back_filling_through_add_session_is_refused_and_names_the_lesson_to_move(): void
    {
        $held = $this->lesson($this->course(['Stop' => 1, 'closed_reason' => 'completed']), 'attended');
        $new = $this->course();

        $response = $this->postJson("/api/v1/student-classes/{$new->ID}/add-session",
            ['session_date' => self::DAY, 'start_time' => '14:30', 'duration_minutes' => 60])->assertStatus(422);

        $this->assertSame([self::CODE, $held->id, $held->StudentClassID],
            [$response->json('code'), $response->json('conflict_session_id'), $response->json('conflict_course_id')]);
        foreach ([self::DAY, '14:00–16:00', '測試甲老師', '改到其他合約'] as $part) {
            $this->assertStringContainsString($part, $response->json('message'));
        }
        $this->assertSame(0, ClassSession::where('StudentClassID', $new->ID)->count(), 'nothing is written');
    }

    public function test_marking_a_lesson_attended_is_refused_across_contracts_and_its_own_lesson_is_not(): void
    {
        $first = $this->lesson($this->course(), 'scheduled');
        $second = $this->lesson($this->course(['SubjectID' => 2]), 'scheduled');

        $this->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'attended'])->assertOk();
        $this->patchJson("/api/v1/class-sessions/{$second->id}", ['status' => 'attended'])->assertStatus(422)->assertJsonPath('code', self::CODE);
        $this->assertSame('scheduled', $second->fresh()->Status);
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $second->id)->count());
        // The same lesson again, and a change between held statuses, are not a second lesson.
        $this->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'late'])->assertOk();
        $this->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'late', 'note' => 'x'])->assertOk();
        // Not held: 缺席 stays possible.
        $this->patchJson("/api/v1/class-sessions/{$second->id}", ['status' => 'absent'])->assertOk();
    }

    public function test_moving_a_held_lesson_onto_another_is_refused_and_touching_times_are_allowed(): void
    {
        $this->lesson($this->course(), 'attended');
        $course = $this->course(['SubjectID' => 2]);
        $before = $this->lesson($course, 'attended', '12:00:00', '14:00:00'); // ends as the other starts
        $this->lesson($course, 'completed', '16:00:30', '17:00:30'); // a swipe lesson with seconds, starts as it ends

        $this->patchJson("/api/v1/class-sessions/{$before->id}", ['status' => 'attended', 'start_time' => '12:30', 'end_time' => '14:30'])
            ->assertStatus(422)->assertJsonPath('code', self::CODE);
        $this->patchJson("/api/v1/class-sessions/{$before->id}", ['status' => 'attended', 'end_time' => '14:30'])->assertStatus(422);
        $after = $this->lesson($this->course(['SubjectID' => 3]), 'attended', '17:01:00', '18:00:00');
        $this->patchJson("/api/v1/class-sessions/{$after->id}", ['status' => 'attended', 'start_time' => '15:30'])->assertStatus(422);
        $this->assertSame('12:00', substr((string) $before->fresh()->StartTime, 0, 5));
        $this->assertSame([], $this->checkRows());
    }

    public function test_plan_creation_refuses_a_held_slot_and_two_subjects_of_a_per_lesson_plan_but_not_of_a_group_plan(): void
    {
        $create = fn (string $type, string $day) => $this->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $this->student->id, 'branch_id' => $this->campus->id, 'name' => '共用方案', 'total_sessions' => 10, 'rate' => 500,
            'class_type' => $type, 'subjects' => array_map(fn (int $subject): array => ['subject_id' => $subject, 'teacher_id' => $this->teacher->id,
                'start_time' => '14:00', 'duration_hours' => 2, 'start_date' => '2026-12-01', 'confirmed_dates' => [$day]], [1, 2]),
        ]);
        $this->lesson($this->course(['Stop' => 1]), 'completed');

        $create('one_on_three', self::DAY)->assertStatus(422)->assertJsonPath('code', self::CODE);
        $create('one_on_one', '2026-12-21')->assertStatus(422)->assertJsonPath('code', self::CODE);
        $this->assertSame(0, CoursePackage::count(), 'a refused plan is not half created');
        $create('one_on_three', '2026-12-21')->assertSuccessful();
        $this->assertSame(2, ClassSession::where('SessionDate', '2026-12-21')->where('Status', 'attended')->count());
        $this->assertSame([], $this->checkRows());
    }

    public function test_plan_members_follow_the_one_debit_per_group_slot_rule(): void
    {
        foreach (['one_on_one' => '2026-12-10', 'one_on_three' => '2026-12-11'] as $type => $day) {
            [$a, $b] = $this->plan($type);
            $this->raw($a, 'attended', day: $day);
            $this->raw($b, 'attended', day: $day);
        }
        // One group plan, but not the same start: two lessons, two debits.
        [$a, $b] = $this->plan('one_on_three');
        $this->raw($a, 'attended', day: '2026-12-12');
        $this->raw($b, 'attended', '14:30:00', '16:30:00', '2026-12-12');
        // The same start, but another plan.
        [$c] = $this->plan('one_on_three');
        $this->raw($a, 'attended', day: '2026-12-13');
        $this->raw($c, 'attended', day: '2026-12-13');
        $this->assertSame(['2026-12-10', '2026-12-12', '2026-12-13'], array_column($this->checkRows(), 'lesson_date'));
    }

    public function test_the_guard_and_the_data_check_agree_on_every_case(): void
    {
        $other = $this->student();
        $cases = [
            'another contract' => [$this->course(), $this->course(), '14:00:00', '16:00:00', true],
            'stopped contract' => [$this->course(['Stop' => 1]), $this->course(), '15:59:00', '17:00:00', true],
            'same contract' => [$shared = $this->course(), $shared, '13:00:00', '14:01:00', true],
            'per-lesson plan' => [...$this->plan('one_on_one'), '14:00:00', '16:00:00', true],
            'group plan, same start' => [...$this->plan('one_on_two'), '14:00:00', '15:00:00', false],
            'group plan, other start' => [...$this->plan('one_on_two'), '15:00:00', '17:00:00', true],
            'starts as the other ends' => [$this->course(), $this->course(), '16:00:00', '17:00:00', false],
            'ends as the other starts' => [$this->course(), $this->course(), '13:00:00', '14:00:00', false],
            'another student' => [$this->course(), $this->course(['StudentID' => $other->id]), '14:00:00', '16:00:00', false],
        ];
        $day = Carbon::parse('2026-11-01');
        foreach ($cases as $name => [$first, $second, $start, $end, $refused]) {
            $date = $day->addDay()->toDateString();
            $this->raw($first, 'late', day: $date);
            $listed = count($this->checkRows());
            try {
                $this->lesson($second, 'completed', $start, $end, $date);
                $this->assertFalse($refused, "{$name}: must be refused");
            } catch (SlotOccupiedException $e) {
                $this->assertTrue($refused, "{$name}: must not be refused");
                $this->assertSame(self::CODE, $e->responseCode);
                $this->raw($second, 'completed', $start, $end, $date);
            }
            $this->assertCount($listed + ($refused ? 1 : 0), $this->checkRows(), $name);
        }
    }

    public function test_the_data_check_lists_old_duplicates_by_id_for_the_students_campus_only_and_the_nightly_count_matches(): void
    {
        [$old, $new] = [$this->course(['Stop' => 1]), $this->course()];
        $a = $this->raw($old, 'attended');
        $b = $this->raw($new, 'completed');
        $this->raw($this->course(), 'cancelled');
        $this->raw($this->course(), 'absent');
        $elsewhere = $this->student((int) Campus::factory()->create()->id);
        $this->raw($this->course(['StudentID' => $elsewhere->id]), 'attended');
        $this->raw($this->course(['StudentID' => $elsewhere->id]), 'attended');

        $this->assertSame([['class_session_id' => $a, 'other_class_session_id' => $b, 'student_class_id' => $old->ID, 'other_student_class_id' => $new->ID,
            'student_id' => $this->student->id, 'lesson_date' => self::DAY, 'suggested_action' => 'none_yet']], $this->checkRows());
        $rule = $this->rule();
        $this->assertSame(['action', false, 1], [$rule['severity'], $rule['informational'], $rule['count']]);

        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        $row = collect(json_decode(Artisan::output(), true)['conditions'])->firstWhere('key', HeldClassSessionOverlap::RULE);
        $this->assertSame([2, false, 'OPEN', 0], [$row['count'], $row['enforced'], $row['state'], $row['census_error']]);
    }

    /** The message sends people to reassign-contract, so that must work, also for a lesson that is a duplicate already. */
    public function test_the_existing_lesson_can_move_to_the_new_contract(): void
    {
        [$old, $new] = [$this->course(['Stop' => 1]), $this->course()];
        $held = $this->lesson($old, 'attended');
        $this->raw($this->course(), 'attended', '15:00:00', '17:00:00');

        $this->postJson("/api/v1/class-sessions/{$held->id}/reassign-contract", ['student_class_id' => $new->ID,
            'new_student_class_id' => $new->ID, 'target_student_class_id' => $new->ID, 'reason' => '開錯合約'])->assertOk();
        $this->assertSame($new->ID, (int) $held->fresh()->StudentClassID);
        // The same move through the model, as the other transfer services do it.
        $held = $held->fresh();
        $held->StudentClassID = $old->ID;
        $held->save();
        $this->assertSame($old->ID, (int) $held->fresh()->StudentClassID);
        // Moving a held lesson to another student is a new lesson for that student.
        $other = $this->course(['StudentID' => $this->student()->id]);
        $this->raw($other, 'attended', '15:00:00', '17:00:00');
        $target = $this->course(['StudentID' => $other->StudentID]);
        $this->expectException(SlotOccupiedException::class);
        $held->StudentClassID = $target->ID;
        $held->save();
    }

    /** Two subjects of a group plan at one start are one lesson; taking one out alone would make two. Preview, write and model alike. */
    public function test_one_subject_of_a_shared_group_slot_cannot_leave_the_plan_alone(): void
    {
        [$a, $b] = $this->plan('one_on_three');
        $lesson = $this->lesson($a, 'attended');
        $sibling = $this->lesson($b, 'attended');
        $outside = $this->course();
        [$otherPlan] = $this->plan('one_on_three');
        $move = fn (int $to, bool $dryRun) => $this->postJson("/api/v1/class-sessions/{$lesson->id}/reassign-contract",
            ['new_student_class_id' => $to, 'reason' => '開錯合約', 'dry_run' => $dryRun]);

        foreach ([$outside, $otherPlan] as $target) {
            foreach ([true, false] as $dryRun) {
                $refused = $move($target->ID, $dryRun)->assertStatus(422)->assertJsonPath('code', self::CODE)->assertJsonPath('conflict_session_id', $sibling->id);
                $this->assertStringContainsString('團班方案', $refused->json('message'));
            }
            try {
                $moved = $lesson->fresh();
                $moved->StudentClassID = $target->ID;
                $moved->save();
                $this->fail('the model must refuse it too');
            } catch (SlotOccupiedException $e) {
                $this->assertSame(self::CODE, $e->responseCode);
            }
        }
        $this->assertSame([$a->ID, []], [(int) $lesson->fresh()->StudentClassID, $this->checkRows()]);

        // Another contract of the same plan keeps the slot one lesson; without the sibling lesson the move is an ordinary one.
        $samePlan = $this->course(['PackageID' => $a->PackageID, 'ClassType' => 'one_on_three']);
        $move($samePlan->ID, true)->assertOk();
        $move($samePlan->ID, false)->assertOk();
        $this->assertSame([], $this->checkRows());
        DB::table('ClassSession')->where('id', $sibling->id)->update(['Status' => 'absent']);
        $move($outside->ID, true)->assertOk();
        $move($outside->ID, false)->assertOk();
        $this->assertSame([], $this->checkRows());
    }

    /** A lesson that overlaps an outside lesson already may still move, but not when that adds the group sibling as a new one. */
    public function test_an_old_overlap_does_not_excuse_a_new_one(): void
    {
        [$a, $b] = $this->plan('one_on_three');
        $lesson = $this->raw($a, 'attended');
        $this->raw($this->course(), 'attended', '15:00:00', '17:00:00');
        $target = $this->course();
        $move = fn () => $this->postJson("/api/v1/class-sessions/{$lesson}/reassign-contract", ['new_student_class_id' => $target->ID, 'reason' => '開錯合約', 'dry_run' => true]);
        $move()->assertOk();
        $sibling = $this->raw($b, 'attended');
        $move()->assertStatus(422)->assertJsonPath('conflict_session_id', $sibling);
    }

    public function test_restoring_a_cancelled_taught_lesson_is_refused_when_the_slot_was_taken(): void
    {
        $lesson = $this->lesson($this->course(), 'scheduled');
        $this->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'attended'])->assertOk();
        $this->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled'])->assertOk();
        $this->lesson($this->course(), 'attended');
        $audit = $this->getJson("/api/v1/class-sessions/{$lesson->id}/recovery")->assertOk();

        $this->postJson("/api/v1/class-sessions/{$lesson->id}/restore", ['expected_audit_id' => $audit->json('audit_id') ?? $audit->json('expected_audit_id'),
            'reason' => '誤取消'])->assertStatus(422)->assertJsonPath('code', self::CODE);
        $this->assertSame('cancelled', $lesson->fresh()->Status);
    }

    public function test_batch_mark_refuses_only_the_second_lesson_with_the_same_code(): void
    {
        $items = array_map(function (int $subject): array {
            $course = $this->course(['SubjectID' => $subject]);

            return ['ClassSessionID' => $this->lesson($course, 'scheduled')->id, 'StudentID' => $this->student->id, 'StudentClassID' => $course->ID, 'Status' => 'present'];
        }, [1, 2]);

        $results = $this->postJson('/api/v1/attendance/batch-mark', ['items' => $items])->assertOk()->json('results');
        $this->assertSame([[true, 201], [false, 422]], array_map(static fn (array $r): array => [$r['success'], $r['status_code']], $results));
        $this->assertSame(self::CODE, $results[1]['data']['code']);
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $items[1]['ClassSessionID'])->count());
    }

    /** A refusal must not lose the student's arrival at the card reader, nor fail the sign-out. */
    public function test_a_swipe_is_kept_as_self_study_and_a_sign_out_skips_the_second_lesson(): void
    {
        $now = Carbon::parse(self::DAY . ' 14:05:00');
        $this->lesson($this->course(['Stop' => 1]), 'attended'); // a stopped contract, so the reader cannot match it
        $second = $this->lesson($this->course(), 'scheduled');

        $result = app(RecordStudentSwipe::class)->handle($this->student, $this->campus, $now, static fn (array $r): array => $r);
        $this->assertSame([201, 'self_study', null], [$result['status'], $result['record']->Memo, $result['record']->ClassSessionID]);
        StudentPresenceBackfillService::backfill($this->student, $now->copy()->subHour(), $now->copy()->addHours(3), (int) $this->campus->id);
        $this->assertSame('scheduled', $second->fresh()->Status);
        $this->assertSame(0, StudentSignIn::where('ClassSessionID', $second->id)->count());
    }

    /** `_allow_student_overlap` (forced trial) covers bookings; it does not make a second attended lesson possible. */
    public function test_a_forced_trial_may_overlap_a_booking_but_not_a_held_lesson(): void
    {
        $slot = fn (string $status): array => ['StudentClassID' => $this->course(['ClassType' => 'trial'])->ID, 'SessionDate' => self::DAY,
            'StartTime' => '14:00', 'EndTime' => '16:00', 'Status' => $status, '_allow_student_overlap' => true];
        $this->lesson($this->course(), 'attended');
        $materializer = app(ClassSessionMaterializationService::class);
        $this->assertTrue($materializer->upsertSlot($slot('scheduled'))['created']);
        $this->expectException(SlotOccupiedException::class);
        $materializer->upsertSlot($slot('completed'));
    }

    /** @return array<string, mixed> */
    private function rule(): array
    {
        return $this->getJson('/api/v1/admin/data-checks?campus_id=' . $this->campus->id . '&rule=' . HeldClassSessionOverlap::RULE)
            ->assertOk()->json('data.rules.0');
    }

    /** @return list<array<string, mixed>> */
    private function checkRows(): array
    {
        return $this->rule()['rows'];
    }

    /** @return array{0: StudentClass, 1: StudentClass} */
    private function plan(string $classType): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => 20, 'remaining_sessions' => 20, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => $classType, 'paid' => true, 'stop' => false, 'enabled' => true]);

        return [$this->course(['PackageID' => $plan->id, 'ClassType' => $classType]),
            $this->course(['PackageID' => $plan->id, 'ClassType' => $classType, 'SubjectID' => 2])];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-01-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $status, string $start = '14:00:00', string $end = '16:00:00', string $day = self::DAY): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => $start, 'EndTime' => $end, 'Status' => $status]);
    }

    /** A row that predates the guard. */
    private function raw(StudentClass $course, string $status, string $start = '14:00:00', string $end = '16:00:00', string $day = self::DAY): int
    {
        return (int) DB::table('ClassSession')->insertGetId(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => $start,
            'EndTime' => $end, 'Status' => $status]);
    }

    private function student(?int $campusId = null): Student
    {
        return Student::create(['name' => '合成學生', 'CampusID' => $campusId ?? $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function user(string $type, string $name): User
    {
        $user = User::create(['LoginName' => 'held-' . uniqid() . '@test.com', 'Name' => $name, 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        \App\Models\UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);

        return $user;
    }

    private function token(User $user): string
    {
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return $raw;
    }
}
