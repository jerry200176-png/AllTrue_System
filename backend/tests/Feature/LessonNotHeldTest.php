<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ForwardSessionGenerator;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\LessonNotHeld;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6627: POST admin/lessons/mark-not-held cancels past unmarked lessons with no make-up lesson and no counter change. */
final class LessonNotHeldTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private string $director;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        $this->campus = Campus::factory()->create();
        $this->student = $this->student((int) $this->campus->id);
        $this->director = $this->token('A', (int) $this->campus->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_an_explicit_false_writes(): void
    {
        $lesson = $this->lesson($this->course(), -3);
        $before = $this->state();
        $want = ['class_session_id' => $lesson->id, 'eligible' => true, 'refusal' => null, 'before' => ['status' => 'scheduled'], 'after' => ['status' => 'cancelled'],
            'version' => $this->mark([$lesson->id])->json('data.0.version')];
        $this->assertSame(40, strlen($want['version']));

        foreach ([[], ['dry_run' => true], ['dry_run' => 1]] as $flag) {
            $this->mark([$lesson->id], $flag)->assertOk()->assertExactJson(['dry_run' => true, 'data' => [$want]]);
        }
        foreach ([null, '', 'no'] as $bad) {
            $this->mark([$lesson->id], ['dry_run' => $bad])->assertStatus(422);
        }
        $this->assertSame($before, $this->state());

        $this->mark([$lesson->id], ['dry_run' => false])->assertOk()->assertExactJson(['dry_run' => false, 'data' => [$want]]);
        $this->assertSame('cancelled', $this->statusOf($lesson));
    }

    public function test_an_open_count_contract_gets_no_make_up_lesson_and_keeps_its_numbers(): void
    {
        // The ordinary cancel of the same lesson does add one at the tail, so the comparison below is a real one.
        [$ordinary, $past] = $this->runningContract();
        $rows = ClassSession::where('StudentClassID', $ordinary->ID)->count();
        $this->flushHeaders()->withToken($this->director)->patchJson("/api/v1/class-sessions/{$past->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertSame($rows + 1, ClassSession::where('StudentClassID', $ordinary->ID)->count());

        // Stored numbers that a recount would change: they must stay exactly as they are.
        [$course, $lesson] = $this->runningContract(['UsedSessions' => 3, 'RemainingSessions' => 4, 'EndDate' => '2027-01-08']);
        $contract = $this->contract($course);
        $lessons = ClassSession::where('StudentClassID', $course->ID)->pluck('Status', 'id')->all();
        $bills = DB::table('Invoice')->count();

        $this->write($lesson, null);
        $this->assertSame([$lesson->id => 'cancelled'] + $lessons, ClassSession::where('StudentClassID', $course->ID)->pluck('Status', 'id')->all());
        $this->assertSame($contract, $this->contract($course));
        $this->assertSame($bills, DB::table('Invoice')->count());
    }

    /** The attendance list plans what a count contract is short of; the forward generator does so when nothing is left. */
    public function test_later_automatic_planning_adds_no_make_up_lesson_until_it_is_restored(): void
    {
        $weekly = ['SessionCount' => 4, 'RemainingSessions' => 4, 'week' => 5, 'time' => '23:00', 'StartDate' => '2026-12-04'];
        foreach (['list', 'preview', 'generator', 'pool generator'] as $planner) {
            // Its own student, so the contracts of the other rounds do not hold the slot.
            $this->student = $this->student((int) $this->campus->id);
            $overrides = $planner === 'pool generator' ? ['PackageID' => $this->sharedPlan(4)->id] : [];
            $upcoming = in_array($planner, ['list', 'preview'], true);
            $marked = $this->course($overrides + $weekly);
            if ($overrides !== []) {
                $this->course($overrides + ['SubjectID' => 2]);
            }
            $lessons = array_map(fn (int $day): ClassSession => $this->lesson($marked, $day), $upcoming ? [-7, 7, 14, 21] : [-21, -14, -7]);
            $last = $upcoming ? $lessons[0] : $lessons[2];
            $extra = $upcoming ? 0 : 1; // the generator case has one bought lesson that was never planned
            foreach ($upcoming ? [] : array_slice($lessons, 0, 2) as $held) {
                DB::table('ClassSession')->where('id', $held->id)->update(['Status' => 'attended']);
                $this->signIn($marked, $held);
                $this->debit($marked, $held, 'deduct');
                if ($overrides !== []) {
                    PackageSessionLedger::create(['package_id' => $overrides['PackageID'], 'student_class_id' => $marked->ID, 'class_session_id' => $held->id, 'delta' => -1, 'reason' => 'attendance']);
                }
            }
            if (!$upcoming) {
                DB::table('StudentClass')->where('ID', $marked->ID)->update(['UsedSessions' => 2, 'RemainingSessions' => 2]);
            }

            $before = $this->planned($planner, $marked);
            $this->write($last, null);
            $this->assertSame($before, $this->planned($planner, $marked), $planner);
            $this->assertSame($extra, $before, $planner);

            // The same row cancelled the ordinary way is owed a lesson again, so the comparison is a real one.
            $this->unmark($last);
            $this->assertSame($extra + 1, $this->planned($planner, $marked), $planner);
        }
    }

    /** Raising the plan's lesson count plans what was newly bought, not the lesson marked not held. */
    public function test_a_raised_plan_count_plans_only_the_new_lesson(): void
    {
        $plan = $this->sharedPlan(4);
        [$member, $past] = $this->runningContract(['PackageID' => $plan->id, 'StartDate' => '2026-12-18']);
        $this->course(['PackageID' => $plan->id, 'SubjectID' => 2]);
        $this->write($past, null);
        $raise = function () use ($plan, $member): int {
            DB::beginTransaction();
            $plan->fresh()->update(['total_sessions' => 5, 'remaining_sessions' => 5]);
            StudentClass::whereKey($member->ID)->update(['SessionCount' => 5]);
            $count = fn (): int => ClassSession::where('StudentClassID', $member->ID)->where('Status', 'scheduled')->count();
            $before = $count();
            app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), [$member->fresh()], 5);
            $added = $count() - $before;
            DB::rollBack();

            return $added;
        };

        $this->assertSame(1, $raise());
        $this->unmark($past);
        $this->assertSame(2, $raise());
    }

    /** A group slot is one plan lesson for all members: two marks reserve one, and none once the plan was charged for the slot. */
    public function test_a_group_slot_is_held_back_once(): void
    {
        $plan = $this->sharedPlan(4, 'one_on_three');
        $weekly = ['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'StartDate' => '2026-12-18'];
        [$first, $firstPast] = $this->runningContract($weekly);
        [$second, $secondPast] = $this->runningContract($weekly + ['SubjectID' => 2]);
        $this->write($firstPast, null);
        // A stopped member's leftover lesson in the slot is counted nowhere else, so it must not hide the reservation.
        StudentClass::whereKey($second->ID)->update(['Stop' => 1]);
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        StudentClass::whereKey($second->ID)->update(['Stop' => 0]);
        // Another member attended and the plan was charged: the ledger already counts the slot.
        $debit = PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $second->ID, 'class_session_id' => $secondPast->id, 'delta' => -1, 'reason' => 'attendance']);
        $this->assertSame(0, LessonNotHeld::inPool($plan));
        $debit->delete();
        $this->write($secondPast, null);
        $this->assertSame(1, LessonNotHeld::inPool($plan));

        $plan->update(['total_sessions' => 5, 'remaining_sessions' => 5]);
        StudentClass::whereIn('ID', [$first->ID, $second->ID])->update(['SessionCount' => 5]);
        app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), [$first->fresh(), $second->fresh()], 5);
        $slots = ClassSession::whereIn('StudentClassID', [$first->ID, $second->ID])->where('Status', 'scheduled')->pluck('SessionDate')
            ->map(static fn ($date): string => substr((string) $date, 0, 10))->unique();
        $this->assertCount(4, $slots, 'three planned before, one newly bought');

        $plan->update(['class_type' => 'one_on_one']);
        $this->assertSame(2, LessonNotHeld::inPool($plan->fresh()));
    }

    /** The longest note that still fits restore's own text is accepted, one more character is refused. */
    public function test_a_note_without_room_for_restore_is_refused(): void
    {
        $fits = 255 - mb_strlen('; recovered-cancelled');
        [$full, $ok] = [$this->lesson($this->course(), -3), $this->lesson($this->course(), -4)];
        DB::table('ClassSession')->where('id', $full->id)->update(['Note' => str_repeat('字', $fits + 1)]);
        DB::table('ClassSession')->where('id', $ok->id)->update(['Note' => str_repeat('字', $fits)]);
        $this->write($full, LessonNotHeld::NOTE_FULL);
        $this->write($ok, null);

        $this->restore($ok);
        $this->assertSame(255, mb_strlen((string) $ok->refresh()->Note));
    }

    public function test_the_room_for_new_lessons_stays_the_same(): void
    {
        $course = $this->course(['SessionCount' => 4, 'RemainingSessions' => 4]);
        $lesson = $this->lesson($course, -7);
        $room = static fn (): int => ContractScheduleQuota::roomForNewLessons([$course], ClassSession::where('StudentClassID', $course->ID)->get())[$course->ID];
        $this->assertSame(3, $room());
        $this->write($lesson, null);
        $this->assertSame(3, $room());
        $this->unmark($lesson);
        $this->assertSame(4, $room());
    }

    /** How many lessons the planner would add (nothing it writes is kept). */
    private function planned(string $planner, StudentClass $course): int
    {
        $count = static fn (): int => ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->count();
        if ($planner === 'preview') {
            $history = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get();

            return count(ContractSessionSchedule::previewAttendanceExtension($course->refresh(), $history, [])['sessions']);
        }
        if ($planner !== 'list') {
            return count(app(ForwardSessionGenerator::class)->planCourse((int) $course->ID)['slots']);
        }
        DB::beginTransaction();
        $rows = $count();
        $this->flushHeaders()->withToken($this->director)->getJson('/api/v1/class-sessions?start=2026-12-25&end=2026-12-25')->assertOk();
        $added = $count() - $rows;
        DB::rollBack();

        return $added;
    }

    /** The mark is the system's own record: no note edit makes or removes it, and only a later status change ends it. */
    public function test_the_mark_does_not_live_in_the_editable_note(): void
    {
        $course = $this->course();
        $http = fn () => $this->flushHeaders()->withToken($this->director);
        $marked = $this->lesson($course, -3);
        $this->write($marked, null);
        $this->assertTrue($this->isMarked($marked));
        $http()->patchJson("/api/v1/class-sessions/{$marked->id}", ['status' => 'cancelled', 'note' => '主任改的備註'])->assertOk();
        $this->assertSame('主任改的備註', $marked->refresh()->Note);
        $this->assertTrue($this->isMarked($marked));

        $ordinary = $this->lesson($course, -4);
        $http()->patchJson("/api/v1/class-sessions/{$ordinary->id}", ['status' => 'cancelled', 'note' => 'not-held', 'reason' => 'not_held'])->assertOk();
        $http()->patchJson("/api/v1/class-sessions/{$ordinary->id}", ['status' => 'cancelled', 'note' => 'x; not-held'])->assertOk();
        $this->assertFalse($this->isMarked($ordinary));

        // Marked, restored, cancelled the ordinary way: not marked. Restored and marked again: marked.
        $again = $this->lesson($course, -5);
        $this->write($again, null);
        $this->restore($again);
        $this->assertFalse($this->isMarked($again));
        $http()->patchJson("/api/v1/class-sessions/{$again->id}", ['status' => 'cancelled'])->assertOk();
        $this->assertFalse($this->isMarked($again));
        $this->restore($again);
        $this->write($again, null);
        $this->assertTrue($this->isMarked($again));
        $this->assertEqualsCanonicalizing([$marked->id, $again->id], LessonNotHeld::rowsOf([(int) $course->ID])->pluck('id')->all());
    }

    /** A write needs a basis for each lesson and the version the preview showed; an unmarked lesson is not "not held" by itself. */
    public function test_a_write_confirms_each_lesson_as_the_preview_showed_it(): void
    {
        $course = $this->course();
        [$ok, $silent, $edited, $stopped] = array_map(fn (int $day): ClassSession => $this->lesson($course, $day), [-3, -4, -5, -6]);
        $other = $this->course();
        DB::table('ClassSession')->where('id', $stopped->id)->update(['StudentClassID' => $other->ID]);
        $ids = [$ok->id, $silent->id, $edited->id, $stopped->id];
        $this->mark($ids, ['dry_run' => false, 'confirmations' => null])->assertStatus(422);
        $confirmations = $this->confirmations($ids);
        foreach (['version', 'basis', 'class_session_id'] as $field) {
            $this->mark($ids, ['dry_run' => false, 'confirmations' => [[$field => null] + $confirmations[0]]])->assertStatus(422);
        }
        unset($confirmations[1]);
        DB::table('ClassSession')->where('id', $edited->id)->update(['EndTime' => '23:55:00']);
        StudentClass::whereKey($other->ID)->update(['Stop' => 1]);

        $rows = $this->mark($ids, ['dry_run' => false, 'confirmations' => array_values($confirmations)])->assertOk()->json('data');
        $this->assertSame([null, LessonNotHeld::NOT_CONFIRMED, LessonNotHeld::CHANGED, LessonNotHeld::CHANGED], array_column($rows, 'refusal'));
        $this->assertSame(['cancelled', 'scheduled', 'scheduled', 'scheduled'], array_map($this->statusOf(...), [$ok, $silent, $edited, $stopped]));
        $audit = ScheduleAuditLog::where('session_id', $ok->id)->latest('id')->firstOrFail();
        $this->assertSame(['not_held', '當天停課', "老師確認 {$ok->id}"], [$audit->new_data['source'], $audit->new_data['reason'], $audit->new_data['basis']]);

        // Evidence that arrived after the preview is judged again, whatever the version says.
        $late = $this->lesson($course, -9);
        $confirmations = $this->confirmations([$late->id]);
        $this->signIn($course, $late);
        $this->mark([$late->id], ['dry_run' => false, 'confirmations' => $confirmations])->assertJsonPath('data.0.refusal', LessonNotHeld::SIGN_IN);
    }

    /** Cancelling this lesson also cancels its one-off schedule row, and restore does not bring that row back. */
    public function test_a_lesson_with_a_linked_schedule_row_is_refused(): void
    {
        $course = $this->course(['ScheduleMode' => 'date', 'SessionCount' => 0]);
        $lesson = $this->lesson($course, -3);
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Note' => 'projected-monthly-materialized', 'IsContractException' => 1]);
        $schedule = DB::table('schedules')->insertGetId(['student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => 1,
            'branch_id' => $this->campus->id, 'day_of_week' => 2, 'schedule_date' => $lesson->SessionDate, 'start_time' => '23:00', 'end_time' => '23:50',
            'status' => 'scheduled', 'subject' => '數學', 'type' => 'normal', 'created_at' => now(), 'updated_at' => now()]);
        $this->write($lesson, LessonNotHeld::LINKED_SCHEDULE);
        $this->assertSame('scheduled', DB::table('schedules')->where('id', $schedule)->value('status'));
        // The refusal is about that row: once it is gone there is nothing restore would lose.
        DB::table('schedules')->where('id', $schedule)->update(['status' => 'cancelled']);
        $this->write($lesson, null);
    }

    /** Mark and restore leave every row as it was, not only the totals: other lessons, make-ups, schedules, ledgers, bills. */
    public function test_mark_and_restore_put_every_row_back(): void
    {
        $plan = $this->sharedPlan(8);
        [$course, $lesson] = $this->runningContract(['PackageID' => $plan->id]);
        $this->runningContract(['PackageID' => $plan->id, 'SubjectID' => 2, 'TeacherID' => 2]);
        $taught = $this->lesson($course, -14, 'attended');
        $this->signIn($course, $taught);
        $this->debit($course, $taught, 'deduct');
        PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $course->ID, 'class_session_id' => $taught->id, 'delta' => -1, 'reason' => 'attendance']);
        DB::table('schedules')->insert(['student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => 2, 'branch_id' => $this->campus->id,
            'day_of_week' => 5, 'schedule_date' => $lesson->SessionDate, 'start_time' => '23:00', 'end_time' => '23:50', 'status' => 'scheduled', 'subject' => '數學', 'type' => 'normal',
            'created_at' => now(), 'updated_at' => now()]);
        \App\Services\SessionDeductionService::recomputeCounters((int) $course->ID); // restore recounts, so start from a right count
        $rows = static fn (): array => array_map(static fn (string $table): array => DB::table($table)->get()->map(static function ($row): array {
            $row = (array) $row;
            unset($row['updated_at'], $row['MDate'], $row['Note']);

            return $row;
        })->all(), array_combine($tables = ['ClassSession', 'StudentClass', 'course_packages', 'schedules', 'session_deduction_ledger', 'package_session_ledger',
            'StudentSingIn', 'LearningRecord', 'Invoice', 'Payment'], $tables));
        $before = $rows();

        $this->write($lesson, null);
        $marked = $rows();
        $this->assertSame(['ClassSession'], array_keys(array_filter($before, static fn (array $table, string $name): bool => $table !== $marked[$name], ARRAY_FILTER_USE_BOTH)));
        $this->restore($lesson);
        $this->assertSame($before, $rows());
    }

    /** The ordinary status change decides on the status it locked, not on the one it read before a mark committed. */
    public function test_a_status_change_that_lost_the_race_to_a_mark_is_refused(): void
    {
        $lesson = $this->lesson($this->course(), -3);
        $raced = false;
        ClassSession::retrieved(static function (ClassSession $row) use ($lesson, &$raced): void {
            if (!$raced && (int) $row->id === $lesson->id) {
                $raced = true;
                DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'cancelled']);
            }
        });
        $this->flushHeaders()->withToken($this->director)->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'attended'])->assertStatus(409);
        $this->assertTrue($raced);
        $this->assertSame('cancelled', $this->statusOf($lesson));
        $this->assertSame(0, DB::table('session_deduction_ledger')->count() + DB::table('StudentSingIn')->count());
    }

    public function test_restore_brings_back_each_one_on_an_open_and_a_stopped_contract(): void
    {
        foreach ([[], ['Stop' => 1, 'closed_reason' => 'settled_pending']] as $overrides) {
            $lesson = $this->lesson($this->course($overrides), -3);
            $this->write($lesson, null);

            $audit = ScheduleAuditLog::where('session_id', $lesson->id)->latest('id')->firstOrFail();
            $this->assertSame(['update', 'scheduled', 'cancelled', (int) $this->campus->id],
                [$audit->action_type, $audit->old_data['Status'], $audit->new_data['Status'], (int) $audit->branch_id]);
            $this->assertStringContainsString('當天停課', (string) $audit->description);
            $this->assertNotNull($audit->operator_id);

            $this->restore($lesson);
            $this->assertFalse($this->isMarked($lesson));
        }
    }

    public function test_a_lesson_with_any_evidence_is_refused(): void
    {
        $course = $this->course();
        $signedIn = $this->lesson($course, -2);
        $this->signIn($course, $signedIn, ['Status' => 'present', 'SessionDeducted' => 0]);
        $this->write($signedIn, LessonNotHeld::SIGN_IN);
        DB::table('StudentSingIn')->where('ClassSessionID', $signedIn->id)->update(['Status' => 'absent']);
        $this->write($signedIn, LessonNotHeld::SIGN_IN);
        DB::table('StudentSingIn')->where('ClassSessionID', $signedIn->id)->update(['VoidedAt' => now()]);
        $this->write($signedIn, null);

        foreach ([null, now()] as $i => $voidedAt) {
            $written = $this->lesson($course, -4 - $i);
            $this->learningRecord($course, $written, (int) $this->student->id, $voidedAt);
            $this->write($written, LessonNotHeld::LEARNING_RECORD);
        }

        $debited = $this->lesson($course, -7);
        $this->debit($course, $debited, 'deduct');
        $this->write($debited, LessonNotHeld::DEDUCTED);
        $this->debit($course, $debited, 'reverse');
        $this->write($debited, null);
    }

    /** Only a reversal of the same contract and minutes gives a debit back; NULL minutes is a whole lesson. */
    public function test_a_debit_that_was_only_partly_given_back_is_refused(): void
    {
        [$course, $renewal] = [$this->course(), $this->course()];
        foreach ([[[120, 60], $course, true], [[null, 60], $course, true], [[null, null], $renewal, true], [[60, 60], $course, false], [[null, null], $course, false]]
            as $i => [[$taken, $back], $reversedOn, $refused]) {
            $lesson = $this->lesson($course, -20 - $i);
            $this->debit($course, $lesson, 'deduct', $taken);
            $this->debit($reversedOn, $lesson, 'reverse', $back);
            $this->write($lesson, $refused ? LessonNotHeld::DEDUCTED : null);
        }
        // An event that is neither takes nothing off a debit.
        $lesson = $this->lesson($course, -30);
        $this->debit($course, $lesson, 'deduct');
        $this->debit($course, $lesson, 'note');
        $this->write($lesson, LessonNotHeld::DEDUCTED);
    }

    public function test_the_wrong_day_status_or_contract_is_refused(): void
    {
        $course = $this->course();
        $this->write($this->lesson($course, 0), LessonNotHeld::NOT_PAST);
        $this->write($this->lesson($course, 5), LessonNotHeld::NOT_PAST);
        foreach (['completed', 'leave', 'cancelled'] as $i => $status) {
            $this->write($this->lesson($course, -10 - $i, $status), LessonNotHeld::NOT_SCHEDULED);
        }

        $locked = $this->course();
        $lesson = $this->lesson($locked, -3);
        DB::table('StudentClass')->where('ID', $locked->ID)->update(['settlement_locked_at' => now()]);
        $this->write($lesson, LessonNotHeld::LOCKED);
    }

    /** Its credit went to another contract: restore would refuse the lesson, so the cancel is refused first. */
    public function test_a_lesson_that_restore_could_not_bring_back_is_refused(): void
    {
        $source = $this->course();
        $lesson = $this->lesson($source, -3);
        DB::table('StudentClass')->where('ID', $source->ID)->update(['UsedSessions' => 8]);
        $this->mark([$lesson->id])->assertJsonPath('data.0.refusal', null);
        $this->creditTransfer($source, $this->course());
        $this->write($lesson, LessonNotHeld::NOT_RESTORABLE);
    }

    public function test_another_campus_lesson_reads_like_one_that_does_not_exist(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $theirs = $this->lesson($this->course(['StudentID' => $other->id]), -3);
        $own = $this->lesson($this->course(), -3);

        $rows = $this->mark([$theirs->id, 987654, $own->id], ['dry_run' => false])->assertOk()->json('data');
        $hidden = ['eligible' => false, 'refusal' => LessonNotHeld::NOT_FOUND, 'before' => ['status' => null], 'after' => ['status' => null], 'version' => null];
        $this->assertSame([['class_session_id' => $theirs->id] + $hidden, ['class_session_id' => 987654] + $hidden], array_slice($rows, 0, 2));
        $this->assertTrue($rows[2]['eligible']);
        $this->assertSame(['scheduled', 'cancelled'], [$this->statusOf($theirs), $this->statusOf($own)]);

        // The student's current campus decides: after a transfer the former campus no longer reaches the lesson.
        $moved = $this->lesson($this->course(), -8);
        Student::whereKey($this->student->id)->update(['CampusID' => $other->CampusID]);
        $this->write($moved, LessonNotHeld::NOT_FOUND);
        $this->mark([$theirs->id, $moved->id], ['dry_run' => false], $this->token('S'))->assertOk();
        $this->assertSame(['cancelled', 'cancelled'], [$this->statusOf($theirs), $this->statusOf($moved)]);
    }

    /** Their sign-in on our lesson: the answer is the same whatever happens to it, so it tells nothing about them. */
    public function test_a_lesson_linked_to_another_students_record_has_one_answer(): void
    {
        $other = $this->student((int) Campus::factory()->create()->id);
        $theirs = $this->course(['StudentID' => $other->id]);
        $lesson = $this->lesson($this->course(), -3);
        $this->signIn($theirs, $lesson);
        $this->write($lesson, LessonNotHeld::LINKED);
        DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->update(['VoidedAt' => now()]);
        $this->write($lesson, LessonNotHeld::LINKED);
    }

    public function test_a_shared_plan_member_leaves_the_plan_balance_alone(): void
    {
        $plan = $this->sharedPlan(10);
        [$member, $lesson] = $this->runningContract(['PackageID' => $plan->id]);
        $this->course(['PackageID' => $plan->id, 'SubjectID' => 2]);
        $debited = $this->lesson($member, -9);
        PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $member->ID, 'class_session_id' => $debited->id, 'delta' => -1, 'reason' => 'attendance']);
        $numbers = fn (): array => [CoursePackage::findOrFail($plan->id)->only(['total_sessions', 'remaining_sessions', 'used_sessions']),
            PackageSessionLedger::where('package_id', $plan->id)->count(), $this->contract($member), ClassSession::where('StudentClassID', $member->ID)->count()];
        $before = $numbers();

        $this->write($lesson, null);
        $this->write($debited, LessonNotHeld::DEDUCTED);
        $this->assertSame($before, $numbers());
    }

    public function test_one_lesson_that_fails_to_save_does_not_hide_the_others(): void
    {
        $course = $this->course();
        [$first, $broken, $last] = [$this->lesson($course, -5), $this->lesson($course, -4), $this->lesson($course, -3)];
        ScheduleAuditLog::creating(static function (ScheduleAuditLog $log) use ($broken): void {
            if ((int) $log->session_id === $broken->id) {
                throw new \RuntimeException('synthetic failure');
            }
        });

        $rows = $this->mark([$first->id, $broken->id, $last->id], ['dry_run' => false])->assertOk()->json('data');
        $this->assertSame([null, LessonNotHeld::FAILED, null], array_column($rows, 'refusal'));
        $this->assertSame([false, ['status' => 'scheduled']], [$rows[1]['eligible'], $rows[1]['after']]);
        $this->assertSame(['cancelled', 'scheduled', 'cancelled'], array_map($this->statusOf(...), [$first, $broken, $last]));
    }

    public function test_access_and_input(): void
    {
        $lesson = $this->lesson($this->course(), -3);
        $this->postJson('/api/v1/admin/lessons/mark-not-held', ['class_session_ids' => [$lesson->id], 'reason' => 'x'])->assertUnauthorized();
        $this->mark([$lesson->id], ['dry_run' => false], $this->token('T', (int) $this->campus->id))->assertForbidden();
        foreach ([['reason' => null], ['reason' => '   '], ['reason' => str_repeat('a', 201)], ['class_session_ids' => []], ['class_session_ids' => range(1, 201)],
            ['class_session_ids' => [$lesson->id, $lesson->id]], ['class_session_ids' => ['x']]] as $bad) {
            $this->mark([$lesson->id], $bad + ['dry_run' => false, 'confirmations' => $this->confirmations([$lesson->id])])->assertStatus(422);
        }
        $this->assertSame('scheduled', $this->statusOf($lesson));
    }

    private function sharedPlan(int $total, string $classType = 'one_on_one'): CoursePackage
    {
        return CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => $total, 'remaining_sessions' => $total, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => $classType, 'paid' => true, 'stop' => false, 'enabled' => true]);
    }

    private function restore(ClassSession $lesson): void
    {
        $http = $this->flushHeaders()->withToken($this->director);
        $found = $http->getJson("/api/v1/class-sessions/{$lesson->id}/recovery")->assertOk()->assertJson(['available' => true, 'previous_status' => 'scheduled']);
        $http->postJson("/api/v1/class-sessions/{$lesson->id}/restore", ['expected_audit_id' => $found->json('audit_id'), 'reason' => '標錯'])->assertOk();
        $this->assertSame('scheduled', $this->statusOf($lesson));
    }

    private function isMarked(ClassSession $lesson): bool
    {
        $row = ClassSession::findOrFail($lesson->id);
        LessonNotHeld::flag([$row]);

        return (bool) $row->notHeld;
    }

    /** The same cancelled row as an ordinary cancel would have left it. */
    private function unmark(ClassSession $lesson): void
    {
        $this->assertSame(1, DB::table('schedule_audit_logs')->where('session_id', $lesson->id)->whereNotNull('new_data->source')
            ->update(['new_data' => DB::raw("JSON_REMOVE(new_data, '$.source')")]));
    }

    /**
     * @param list<int> $ids
     * @return list<array{class_session_id: int, version: string, basis: string}> a hidden lesson gets a guessed version
     */
    private function confirmations(array $ids, ?string $token = null): array
    {
        $rows = $this->mark($ids, [], $token)->json('data') ?? [];

        return array_values(array_map(static fn (array $row): array => ['class_session_id' => $row['class_session_id'], 'version' => $row['version'] ?? 'guess',
            'basis' => "老師確認 {$row['class_session_id']}"], $rows));
    }

    /** @param list<int> $ids */
    private function mark(array $ids, array $body = [], ?string $token = null): TestResponse
    {
        if (($body['dry_run'] ?? null) === false && !array_key_exists('confirmations', $body)) {
            $body['confirmations'] = $this->confirmations($ids, $token);
        }

        return $this->flushHeaders()->withToken($token ?? $this->director)
            ->postJson('/api/v1/admin/lessons/mark-not-held', $body + ['class_session_ids' => $ids, 'reason' => '當天停課']);
    }

    /** The preview and the write give the same answer, and the lesson changes only when it is eligible. */
    private function write(ClassSession $lesson, ?string $refusal): void
    {
        $before = $this->statusOf($lesson);
        $preview = $this->mark([$lesson->id])->assertOk()->json('data');
        $this->assertSame([$refusal, $refusal === null], [$preview[0]['refusal'], $preview[0]['eligible']]);
        $this->assertSame($before, $this->statusOf($lesson));
        $this->assertSame($preview, $this->mark([$lesson->id], ['dry_run' => false])->assertOk()->json('data'));
        $this->assertSame($refusal === null ? 'cancelled' : $before, $this->statusOf($lesson));
    }

    private function statusOf(ClassSession $lesson): string
    {
        return (string) DB::table('ClassSession')->where('id', $lesson->id)->value('Status');
    }

    /** @return array<string, mixed> */
    private function contract(StudentClass $course): array
    {
        return (array) DB::table('StudentClass')->where('ID', $course->ID)->first(['UsedSessions', 'RemainingSessions', 'SessionCount', 'Charge', 'Paid', 'Stop', 'EndDate']);
    }

    /** @return list<mixed> */
    private function state(): array
    {
        return array_map(static fn (string $table): string => (string) json_encode(DB::table($table)->get()),
            ['ClassSession', 'StudentClass', 'schedule_audit_logs', 'session_deduction_ledger', 'StudentSingIn', 'LearningRecord']);
    }

    /** A weekly contract with one unmarked past lesson and lessons still planned, where a cancel normally adds a tail. */
    private function runningContract(array $overrides = []): array
    {
        $course = $this->course($overrides + ['SessionCount' => 4, 'RemainingSessions' => 4, 'week' => 5, 'time' => '23:00']);
        $past = $this->lesson($course, -7);
        foreach ([7, 14, 21] as $day) {
            $this->lesson($course, $day);
        }

        return [$course, $past];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-01-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, int $days, string $status = 'scheduled'): ClassSession
    {
        // Several contracts of one student share a slot here; only the overlap guard cares.
        $lesson = (new ClassSession(['StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
            'StartTime' => '23:00:00', 'EndTime' => '23:50:00', 'Status' => $status]))->setAllowStudentOverlap();
        $lesson->save();

        return $lesson;
    }

    private function signIn(StudentClass $course, ClassSession $lesson, array $overrides = []): void
    {
        DB::table('StudentSingIn')->insert($overrides + ['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'TeacherID' => 1,
            'ClassSessionID' => $lesson->id, 'SignInDT' => now(), 'SessionDeducted' => 1, 'Status' => 'present', 'MDT' => now()]);
    }

    private function learningRecord(StudentClass $course, ClassSession $lesson, int $studentId, ?Carbon $voidedAt): void
    {
        DB::table('LearningRecord')->insert(['StudentID' => $studentId, 'StudentClassID' => $course->ID, 'TeacherID' => 1, 'ClassSessionID' => $lesson->id,
            'SessionDate' => $lesson->SessionDate, 'Status' => 'draft', 'Content' => '', 'VoidedAt' => $voidedAt, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function debit(StudentClass $course, ClassSession $lesson, string $event, ?int $minutes = null): void
    {
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $course->ID, 'class_session_id' => $lesson->id,
            'event_type' => $event, 'minutes' => $minutes, 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function creditTransfer(StudentClass $source, StudentClass $target): void
    {
        DB::table('contract_subject_credit_transfers')->insert(array_fill_keys(['source_invoice_id', 'target_invoice_id', 'transfer_out_payment_id',
            'transfer_in_payment_id', 'created_by', 'amount', 'unit_price'], 1) + array_fill_keys(['source_before', 'source_after', 'target_after'], '{}') + [
            'operation_key' => 'synthetic', 'request_fingerprint' => 'synthetic', 'campus_id' => $this->campus->id, 'student_id' => $this->student->id,
            'source_student_class_id' => $source->ID, 'template_student_class_id' => $target->ID, 'target_student_class_id' => $target->ID,
            'sessions' => 1, 'lesson_minutes' => 60, 'reason' => 'synthetic', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function student(int $campusId): Student
    {
        return Student::create(['name' => '合成學生', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function token(string $type, ?int $campusId = null): string
    {
        $user = User::create(['LoginName' => 'not-held-' . uniqid() . '@test.com', 'Name' => 'Q', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        if ($campusId !== null) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        }
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return $raw;
    }
}
