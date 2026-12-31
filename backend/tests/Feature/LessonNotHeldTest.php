<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\LearningRecordResurrectionPolicy;
use App\Services\ForwardSessionGenerator;
use App\Services\Scheduling\ContractScheduleQuota;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\LessonNotHeld;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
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
        $want = ['class_session_id' => $lesson->id, 'eligible' => true, 'refusal' => null, 'before' => ['status' => 'scheduled'], 'after' => ['status' => 'cancelled']];

        foreach ([[], ['dry_run' => true], ['dry_run' => 1]] as $flag) {
            $preview = $this->mark([$lesson->id], $flag)->assertOk()->json();
            $this->assertIsString($preview['preview_token']);
            $this->assertSame(['dry_run' => true, 'data' => [$want]], array_diff_key($preview, ['preview_token' => 0]));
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
        // A leave on the same lesson does add one at the tail, so the comparison below is a real one.
        [$ordinary, $past] = $this->runningContract();
        $rows = ClassSession::where('StudentClassID', $ordinary->ID)->count();
        $this->flushHeaders()->withToken($this->director)->patchJson("/api/v1/class-sessions/{$past->id}", ['status' => 'leave'])->assertOk();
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

            // The same row without a mark (cancelled before #6627 and #6686) is owed a lesson again, so the comparison is a real one.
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
        $this->assertEqualsCanonicalizing([$marked->id, $again->id], LessonNotHeld::rowsOf([(int) $course->ID])->reject->releaseMark->pluck('id')->all());
    }

    /** The preview only lists candidates: a write takes its token and a basis per lesson, and leaves every other row alone. */
    public function test_a_write_confirms_each_lesson_as_the_preview_showed_it(): void
    {
        $course = $this->course();
        [$ok, $silent, $edited, $attended, $stopped] = array_map(fn (int $day): ClassSession => $this->lesson($course, $day), [-3, -4, -5, -6, -7]);
        $other = $this->course();
        DB::table('ClassSession')->where('id', $stopped->id)->update(['StudentClassID' => $other->ID]);
        $ids = [$ok->id, $silent->id, $edited->id, $attended->id, $stopped->id];
        $token = $this->mark($ids)->assertOk()->json('preview_token');
        $send = fn (array $body) => $this->mark($ids, $body + ['dry_run' => false, 'preview_token' => $token]);
        $before = $this->state();

        // No token, a forged one, and the token of a preview of other lessons.
        $others = $this->mark([$ok->id])->json('preview_token');
        foreach ([null, 'x', Crypt::encryptString('{"other":1}'), $others] as $bad) {
            $send(['preview_token' => $bad])->assertStatus(422)->assertJsonPath('code', 'preview_token_invalid');
        }
        // The basis is one of the listed ones, a person's word needs a note, and it is about a lesson of this request.
        $good = $this->confirmation($ok->id);
        foreach ([['class_session_id' => null], ['class_session_id' => 987654], ['basis' => null], ['basis' => '沒有點名紀錄'], ['basis_note' => null],
            ['basis_note' => '  '], ['basis' => 'founder_ruling', 'basis_note' => null], ['basis_note' => str_repeat('a', 201)]] as $bad) {
            $send(['confirmations' => [$bad + $good]])->assertStatus(422);
        }
        foreach ([null, []] as $none) {
            $this->assertSame(array_fill(0, 5, LessonNotHeld::UNCONFIRMED), array_column($send(['confirmations' => $none])->assertOk()->json('data'), 'refusal'));
        }
        $this->assertSame($before, $this->state());

        DB::table('ClassSession')->where('id', $edited->id)->update(['EndTime' => '23:55:00']);
        DB::table('ClassSession')->where('id', $attended->id)->update(['Status' => 'attended']);
        StudentClass::whereKey($other->ID)->update(['Stop' => 1]);
        $rows = $send(['confirmations' => array_map($this->confirmation(...), [$ok->id, $edited->id, $attended->id, $stopped->id])])->assertOk()->json('data');
        $this->assertSame([null, LessonNotHeld::UNCONFIRMED, LessonNotHeld::CHANGED, LessonNotHeld::CHANGED, LessonNotHeld::CHANGED], array_column($rows, 'refusal'));
        $this->assertSame(['cancelled', 'scheduled', 'scheduled', 'attended', 'scheduled'], array_map($this->statusOf(...), [$ok, $silent, $edited, $attended, $stopped]));
        $audit = ScheduleAuditLog::where('session_id', $ok->id)->latest('id')->firstOrFail();
        $this->assertEquals(['source' => 'not_held', 'reason' => '當天停課', 'basis' => 'director_statement', 'basis_note' => "主任確認 {$ok->id}", 'contract_closed_at' => null],
            array_intersect_key($audit->new_data, array_flip(['source', 'reason', 'basis', 'basis_note', 'contract_closed_at'])));
    }

    /** Whatever the answer rests on is read again under the lock: a change after the preview refuses the row, also one that makes it look clean. */
    public function test_evidence_that_moved_after_the_preview_refuses_the_row(): void
    {
        $theirs = $this->foreignCourse();
        $plan = $this->sharedPlan(8);
        $foreignPlan = $this->planOf($theirs);
        $void = static fn (ClassSession $lesson) => DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->update(['VoidedAt' => now()]);
        $pool = static fn (StudentClass $course, ClassSession $lesson, int $delta) => PackageSessionLedger::create(['package_id' => $plan->id,
            'student_class_id' => $course->ID, 'class_session_id' => $lesson->id, 'delta' => $delta, 'reason' => $delta < 0 ? 'attendance' : 'reversal']);
        $none = static fn () => null;
        // [before the preview, what the preview says, after the preview, what the write says]
        $cases = [
            'a sign-in arrives' => [$none, null, fn ($c, $l) => $this->signIn($c, $l), LessonNotHeld::CHANGED],
            'a sign-in arrives and is voided' => [$none, null, fn ($c, $l) => [$this->signIn($c, $l), $void($l)], LessonNotHeld::CHANGED],
            'the sign-in is voided' => [fn ($c, $l) => $this->signIn($c, $l), LessonNotHeld::SIGN_IN, fn ($c, $l) => $void($l), LessonNotHeld::CHANGED],
            'the debit nets to zero' => [fn ($c, $l) => $this->debit($c, $l, 'deduct'), LessonNotHeld::DEDUCTED, fn ($c, $l) => $this->debit($c, $l, 'reverse'), LessonNotHeld::CHANGED],
            'a debit comes and goes' => [$none, null, fn ($c, $l) => [$this->debit($c, $l, 'deduct'), $this->debit($c, $l, 'reverse')], LessonNotHeld::CHANGED],
            'the plan debit nets to zero' => [fn ($c, $l) => $pool($c, $l, -1), LessonNotHeld::DEDUCTED, fn ($c, $l) => $pool($c, $l, 1), LessonNotHeld::CHANGED],
            'the settlement lock is lifted' => [fn ($c, $l) => DB::table('StudentClass')->where('ID', $c->ID)->update(['settlement_locked_at' => now()]), LessonNotHeld::LOCKED,
                fn ($c, $l) => DB::table('StudentClass')->where('ID', $c->ID)->update(['settlement_locked_at' => null]), LessonNotHeld::CHANGED],
            'a foreign sign-in arrives' => [$none, null, fn ($c, $l) => $this->signIn($theirs, $l), LessonNotHeld::LINKED],
            'a voided foreign sign-in arrives' => [$none, null, fn ($c, $l) => $this->signIn($theirs, $l, ['VoidedAt' => now()]), LessonNotHeld::LINKED],
            'a foreign debit that nets to zero arrives' => [$none, null, fn ($c, $l) => [$this->debit($theirs, $l, 'deduct'), $this->debit($theirs, $l, 'reverse')], LessonNotHeld::LINKED],
            'their linked sign-in is voided' => [fn ($c, $l) => $this->signIn($theirs, $l), LessonNotHeld::LINKED, fn ($c, $l) => $void($l), LessonNotHeld::LINKED],
            'the contract is linked to a foreign plan' => [$none, null, fn ($c, $l) => StudentClass::whereKey($c->ID)->update(['PackageID' => $foreignPlan->id]), LessonNotHeld::FOREIGN_PLAN],
            'the contract moves to another own plan' => [$none, null, fn ($c, $l) => StudentClass::whereKey($c->ID)->update(['PackageID' => $this->sharedPlan(3)->id]), LessonNotHeld::CHANGED],
        ];
        $armed = null;
        ClassSession::retrieved(static function (ClassSession $row) use (&$armed): void {
            if ($armed !== null && (int) $row->id === $armed[0]) {
                [, $change] = $armed;
                $armed = null;
                $change();
            }
        });
        foreach ($cases as $name => [$setUp, $previewSays, $change, $writeSays]) {
            // Once between the two requests, and once inside the write, right after it took the lesson: nothing may be read earlier.
            foreach (['between', 'inside'] as $when) {
                $lesson = $this->lesson($course = $this->course(['PackageID' => $plan->id]), -5);
                $setUp($course, $lesson);
                $confirmed = $this->confirmed([$lesson->id]);
                $this->mark([$lesson->id])->assertJsonPath('data.0.refusal', $previewSays);
                if ($when === 'inside') {
                    $armed = [$lesson->id, static fn () => $change($course, $lesson)];
                } else {
                    $change($course, $lesson);
                }
                $row = $this->mark([$lesson->id], ['dry_run' => false] + $confirmed)->assertOk()->json('data.0');
                $this->assertNull($armed);
                $this->assertSame([$writeSays, false, 'scheduled'], [$row['refusal'], $row['eligible'], $this->statusOf($lesson)], "{$name} ({$when})");
            }
        }
    }

    /** A course linked to a plan of another student, another campus or no plan at all: refused, and that plan stays as it is. */
    public function test_a_course_linked_to_a_plan_that_is_not_its_students_is_refused(): void
    {
        $away = (int) Campus::factory()->create()->id;
        $sibling = $this->student((int) $this->campus->id);
        foreach (['another student and campus' => $this->planOf($this->foreignCourse()), 'another student' => $this->planOf($this->course(['StudentID' => $sibling->id])),
            'another campus' => tap($this->sharedPlan(8))->update(['campus_id' => $away]), 'missing' => null] as $name => $plan) {
            [$course, $lesson] = $this->runningContract(['PackageID' => $plan === null ? 987654 : $plan->id]);
            $numbers = fn (): array => [$plan?->fresh()?->getAttributes(), $plan === null ? 0 : LessonNotHeld::inPool($plan), $this->contract($course), $this->state()];
            $before = $numbers();
            $this->write($lesson, LessonNotHeld::FOREIGN_PLAN);
            $this->assertSame($before, $numbers(), $name);
        }
        // The student moved: the plan is still in the former campus, so it is not followed until someone moves it too.
        [$course, $lesson] = $this->runningContract(['PackageID' => ($plan = $this->sharedPlan(8))->id]);
        $this->write($this->lesson($course, -14), null);
        $this->mark([$lesson->id])->assertJsonPath('data.0.refusal', null);
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        Student::whereKey($this->student->id)->update(['CampusID' => $away]);
        $this->mark([$lesson->id], [], $this->token('S'))->assertJsonPath('data.0.refusal', LessonNotHeld::FOREIGN_PLAN);
        $this->assertSame(0, LessonNotHeld::inPool($plan));
    }

    /**
     * A foreign course hangs on this student's two-subject plan. Its marked lesson takes nothing from the plan, and marking
     * and restoring one subject's lesson leaves the other subject's and the foreign rows as they were.
     */
    public function test_a_foreign_member_never_moves_the_plan_budget(): void
    {
        $plan = $this->sharedPlan(8);
        [$math, $lesson] = $this->runningContract(['PackageID' => $plan->id, 'StartDate' => '2026-12-18']);
        [$english] = $this->runningContract(['PackageID' => $plan->id, 'SubjectID' => 2, 'TeacherID' => 2, 'StartDate' => '2026-12-18']);
        [$theirs, $marked] = $this->runningContract(['StudentID' => $this->foreignCourse()->StudentID]);
        $budget = fn (): array => [LessonNotHeld::inPool($plan->fresh()), $plan->fresh()->getAttributes()];
        // Marked while the course stood alone, then linked to the plan by mistake.
        $this->mark([$marked->id], ['dry_run' => false], $this->token('S'))->assertJsonPath('data.0.refusal', null);
        $before = $budget();
        $this->assertSame(0, $before[0]);
        StudentClass::whereKey($theirs->ID)->update(['PackageID' => $plan->id]);
        $this->assertSame($before, $budget());
        $this->mark([$this->lesson($theirs, -14)->id], ['dry_run' => false], $this->token('S'))->assertJsonPath('data.0.refusal', LessonNotHeld::FOREIGN_PLAN);
        $this->assertSame($before, $budget());

        \App\Services\SessionDeductionService::recomputeCounters((int) $math->ID); // restore recounts, so start from a right count
        $rows = static fn (): array => array_map(static fn (string $table): array => DB::table($table)->get()->map(static fn ($row): array =>
            array_diff_key((array) $row, ['updated_at' => 0, 'MDate' => 0, 'Note' => 0]))->all(),
            ['ClassSession', 'StudentClass', 'course_packages', 'package_session_ledger', 'session_deduction_ledger', 'schedules', 'StudentSingIn']);
        $others = fn (): array => ClassSession::whereIn('StudentClassID', [$english->ID, $theirs->ID])->orderBy('id')->get()->toArray();
        [$all, $rest] = [$rows(), $others()];
        $this->write($lesson, null);
        $this->assertSame([1, $rest], [$budget()[0], $others()]);
        $this->restore($lesson);
        $this->assertSame([0, $all], [$budget()[0], $rows()]);
    }

    /** "The contract had closed by then" is checked against the time of the close on record, not taken from the caller or from EndDate. */
    public function test_a_closed_contract_basis_is_verified(): void
    {
        $close = function (StudentClass $course, string $at, string $event = 'student_class.closed'): void {
            Carbon::setTestNow(Carbon::parse($at, 'Asia/Taipei'));
            SecurityAuditEvent::append($event, 'success', ['subject_type' => 'student_class', 'subject_id' => $course->ID], ['reason_code' => 'completed'], true);
            Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
        };
        $closed = ['Stop' => 1, 'closed_reason' => 'completed', 'EndDate' => '2026-12-01'];
        $lesson = null;
        $try = function (StudentClass $course, string $start = '23:00:00') use (&$lesson): ?string {
            $lesson = $this->lesson($course, -5); // 2026-12-20
            DB::table('ClassSession')->where('id', $lesson->id)->update(['StartTime' => $start]);

            return $this->mark([$lesson->id], ['dry_run' => false, 'confirmations' => [['class_session_id' => $lesson->id, 'basis' => 'contract_closed_before_lesson']]])
                ->assertOk()->json('data.0.refusal');
        };
        foreach ([['2026-12-19 22:00:00', '09:00:00', null], ['2026-12-20 08:59:59', '09:00:00', null], ['2026-12-20 09:00:00', '09:00:00', LessonNotHeld::NOT_CLOSED],
            ['2026-12-20 20:00:00', '09:00:00', LessonNotHeld::NOT_CLOSED], ['2026-12-21 10:00:00', '23:00:00', LessonNotHeld::NOT_CLOSED]] as [$at, $start, $refusal]) {
            $close($course = $this->course($closed), $at);
            $this->assertSame($refusal, $try($course, $start), "closed {$at}, lesson at {$start}");
            $this->assertSame($refusal === null ? 'cancelled' : 'scheduled', $this->statusOf($lesson));
            if ($refusal === null) {
                $this->assertSame($at, ScheduleAuditLog::where('session_id', $lesson->id)->latest('id')->firstOrFail()->new_data['contract_closed_at']);
            }
        }
        // Refused as automatic proof only: a person's word with a note still settles it.
        $this->write($lesson, null);
        // No close record (being closed now and EndDate prove nothing), a contract that runs, a pause, an old monthly pause, and an undone close.
        $this->assertSame(LessonNotHeld::NOT_CLOSED, $try($this->course($closed)));
        foreach ([['Stop' => 0, 'closed_reason' => null], ['closed_reason' => null], ['ScheduleMode' => 'date']] as $state) {
            $close($course = $this->course($state + $closed), '2026-12-10 10:00:00');
            $this->assertSame(LessonNotHeld::NOT_CLOSED, $try($course), (string) json_encode($state));
        }
        $close($course = $this->course($closed), '2026-12-10 10:00:00');
        $close($course, '2026-12-11 10:00:00', 'student_class.close_reopened');
        $this->assertSame(LessonNotHeld::NOT_CLOSED, $try($course));
    }

    /** #6650 follow-up: a preview that names the closed-contract basis gives the answer the write would give, lesson by lesson. */
    public function test_the_preview_checks_a_named_closed_contract_basis_per_lesson(): void
    {
        $closed = ['Stop' => 1, 'closed_reason' => 'completed', 'EndDate' => '2026-12-01'];
        $course = $this->course($closed);
        $this->recordClose($course, '2026-12-20 23:00:00');
        // Same contract: the lesson before the close, the one starting at that very second, and the one after it.
        [$before, $at, $after] = array_map(fn (int $day): ClassSession => $this->lesson($course, $day), [-6, -5, -4]);
        $noRecord = $this->lesson($this->course($closed), -4);
        $manual = $this->lesson($this->course(), -3);
        $candidate = $this->lesson($this->course(), -2);
        $ids = [$before->id, $at->id, $after->id, $noRecord->id, $manual->id, $candidate->id];
        $named = ['confirmations' => [...array_map($this->closedBasis(...), [$noRecord->id, $after->id, $at->id, $before->id]), $this->confirmation($manual->id)]];
        $state = $this->state();

        $this->assertSame([null, null, null, null, null, null], array_column($this->mark($ids)->assertOk()->json('data'), 'refusal'));
        $preview = $this->mark($ids, $named)->assertOk()->assertJsonPath('dry_run', true)->json();
        $no = LessonNotHeld::NOT_CLOSED;
        $this->assertSame([$no, $no, null, $no, null, null], array_column($preview['data'], 'refusal'));
        $this->assertSame([false, false, true, false, true, true], array_column($preview['data'], 'eligible'));
        $this->assertSame(['scheduled', 'scheduled', 'cancelled', 'scheduled', 'cancelled', 'cancelled'], array_column(array_column($preview['data'], 'after'), 'status'));
        $this->assertSame($state, $this->state());

        $written = $this->mark($ids, $named + ['dry_run' => false, 'preview_token' => $preview['preview_token']])->assertOk()->json('data');
        $this->assertSame([$no, $no, null, $no, null, LessonNotHeld::UNCONFIRMED], array_column($written, 'refusal'));
        $this->assertSame(['scheduled', 'scheduled', 'cancelled', 'scheduled', 'cancelled', 'scheduled'],
            array_map($this->statusOf(...), [$before, $at, $after, $noRecord, $manual, $candidate]));
    }

    /** What the preview refused needs a new preview: neither another basis nor a close recorded since makes the old one a yes. */
    public function test_a_basis_the_preview_refused_is_not_written_from_that_preview(): void
    {
        $lesson = $this->lesson($course = $this->course(['Stop' => 1, 'closed_reason' => 'completed']), -3);
        $basis = ['confirmations' => [$this->closedBasis($lesson->id)]];
        $token = $this->mark([$lesson->id], $basis)->assertOk()->assertJsonPath('data.0.refusal', LessonNotHeld::NOT_CLOSED)->json('preview_token');
        $write = fn (array $body): ?string => $this->mark([$lesson->id], $body + ['dry_run' => false, 'preview_token' => $token])->assertOk()->json('data.0.refusal');

        $this->assertSame(LessonNotHeld::CHANGED, $write(['confirmations' => [$this->confirmation($lesson->id)]]));
        $this->recordClose($course, '2026-12-10 10:00:00');
        $this->assertSame(LessonNotHeld::CHANGED, $write($basis));
        $this->assertSame('scheduled', $this->statusOf($lesson));
        $this->write($lesson, null);
    }

    /** A yes in the preview is not the proof: the write reads the close record again. */
    public function test_a_contract_reopened_after_the_preview_is_refused(): void
    {
        $lesson = $this->lesson($course = $this->course(['Stop' => 1, 'closed_reason' => 'completed']), -3);
        $this->recordClose($course, '2026-12-10 10:00:00');
        $basis = ['confirmations' => [$this->closedBasis($lesson->id)]];
        $token = $this->mark([$lesson->id], $basis)->assertOk()->assertJsonPath('data.0.eligible', true)->json('preview_token');
        $this->recordClose($course, '2026-12-11 10:00:00', 'student_class.close_reopened');
        $this->mark([$lesson->id], $basis + ['dry_run' => false, 'preview_token' => $token])->assertOk()->assertJsonPath('data.0.refusal', LessonNotHeld::NOT_CLOSED);
        $this->assertSame('scheduled', $this->statusOf($lesson));
    }

    /** The basis never replaces an earlier refusal, and another campus' lesson still reads like one that does not exist. */
    public function test_a_named_basis_keeps_every_other_refusal(): void
    {
        $foreign = $this->lesson($this->foreignCourse(), -3);
        $signedIn = $this->lesson($course = $this->course(), -3);
        $this->signIn($course, $signedIn);
        $recorded = $this->lesson($course, -4);
        $this->learningRecord($course, $recorded, $this->student->id, null);
        $ids = [$foreign->id, 987654, $signedIn->id, $recorded->id];
        $rows = $this->mark($ids, ['confirmations' => array_map($this->closedBasis(...), $ids)])->assertOk()->json('data');
        $this->assertSame([LessonNotHeld::NOT_FOUND, LessonNotHeld::NOT_FOUND, LessonNotHeld::SIGN_IN, LessonNotHeld::LEARNING_RECORD], array_column($rows, 'refusal'));
        $this->assertSame(['class_session_id' => 987654] + $rows[0], $rows[1]);
    }

    /** One rule, read by row in PHP (flag) and by contract in SQL (rowsOf): both give the same answer for every kind of row. */
    public function test_the_two_readers_of_the_mark_agree(): void
    {
        $course = $this->course();
        $patch = fn (ClassSession $lesson, array $body) => $this->flushHeaders()->withToken($this->director)
            ->patchJson("/api/v1/class-sessions/{$lesson->id}", $body + ['status' => 'cancelled'])->assertOk();
        $lessons = array_map(fn (int $i): ClassSession => $this->lesson($course, -3 - $i), range(0, 6));
        [$marked, $edited, $restored, $ordinary, $lookalike, $recancelled] = $lessons; // the seventh is never touched
        foreach ([$marked, $edited, $restored, $recancelled] as $lesson) {
            $this->write($lesson, null);
        }
        $patch($edited, ['note' => '改過']);
        $this->restore($restored);
        $this->restore($recancelled);
        $patch($ordinary, []);
        $patch($lookalike, ['note' => 'not-held', 'reason' => 'not_held']);
        $patch($recancelled, []);

        $want = [$marked->id, $edited->id];
        $this->assertSame($want, array_column(array_values(array_filter($lessons, $this->isMarked(...))), 'id'));
        // The other cancelled ones are released (#6686): held back as well, under their own mark.
        [$released, $notHeld] = LessonNotHeld::rowsOf([(int) $course->ID])->partition->releaseMark;
        $this->assertEqualsCanonicalizing($want, $notHeld->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$ordinary->id, $lookalike->id, $recancelled->id], $released->pluck('id')->all());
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
        $slot = ['student_course_id' => $course->ID, 'student_id' => $course->StudentID, 'teacher_id' => 2, 'branch_id' => $this->campus->id, 'day_of_week' => 5,
            'start_time' => '23:00', 'end_time' => '23:50', 'subject' => '數學', 'type' => 'normal', 'created_at' => now(), 'updated_at' => now()];
        $origin = DB::table('schedules')->insertGetId(['schedule_date' => $lesson->SessionDate, 'status' => 'scheduled'] + $slot);
        DB::table('schedules')->insert(['schedule_date' => '2027-01-02', 'status' => 'scheduled', 'original_schedule_id' => $origin] + $slot); // a make-up linked to it
        \App\Services\SessionDeductionService::recomputeCounters((int) $course->ID); // restore recounts, so start from a right count
        // Every table of the database, so a new one is covered too. Restore adds to the note, and touched rows get a new time.
        $tables = array_map(static fn ($row): string => (string) current((array) $row), DB::select('SHOW TABLES'));
        $rows = static fn (): array => array_combine($tables, array_map(static fn (string $table): array => DB::table($table)->get()->map(static fn ($row): array =>
            array_diff_key((array) $row, ['updated_at' => 0, 'MDate' => 0] + ($table === 'ClassSession' ? ['Note' => 0] : [])))->all(), $tables));
        $changed = static fn (array $a, array $b): array => array_values(array_filter($tables, static fn (string $table): bool => $a[$table] !== $b[$table]));
        $before = $rows();
        $this->assertCount(2, $before['schedules']);

        $this->write($lesson, null);
        $this->assertEqualsCanonicalizing(['ClassSession', 'schedule_audit_logs'], $changed($before, $rows()));
        $this->restore($lesson);
        $this->assertSame(['schedule_audit_logs'], $changed($before, $rows()));
    }

    /** A same-status edit that read "cancelled" before a restore committed must not void the attendance the restore brought back. */
    public function test_a_same_status_edit_that_lost_the_race_to_a_restore_is_refused(): void
    {
        $course = $this->course();
        $lesson = $this->lesson($course, -3, 'cancelled');
        $raced = false;
        ClassSession::retrieved(function (ClassSession $row) use ($course, $lesson, &$raced): void {
            if (!$raced && (int) $row->id === $lesson->id) {
                $raced = true;
                DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'attended']);
                $this->signIn($course, $lesson);
            }
        });
        $this->flushHeaders()->withToken($this->director)->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled', 'note' => 'x'])->assertStatus(409);
        $this->assertTrue($raced);
        $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $lesson->id)->whereNull('VoidedAt')->count());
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

        // HB#223: the form every past lesson once got by itself, voided by the sweep, is not evidence; any trace of a person is.
        $form = fn (int $day, array $trace = []): LearningRecord => $this->voidedForm($course, $this->lesson($course, $day), $trace);
        foreach ([['Content' => '（評量表）'], ['Progress' => 'Synthetic'], ['QuizScore' => '0'], ['StuckPoints' => 'Synthetic'], ['CheckedText' => 'Synthetic'],
            ['AttachmentUrl' => 'synthetic.pdf'], ['ReviewNote' => 'Synthetic'], ['CreatedByUserID' => 1], ['ApprovedBy' => 1], ['ApprovedAt' => now()],
            ['SessionDeducted' => 1], ['ExcludeFromSubjectCount' => 1], ['Status' => 'changes_requested'], ['VoidReason' => 'Synthetic'], ['VoidReason' => null],
            ['VoidedAt' => null]] as $i => $trace) {
            $this->write(ClassSession::findOrFail($form(-20 - $i, $trace)->ClassSessionID), LessonNotHeld::LEARNING_RECORD);
        }

        // The row itself is blank, what hangs on it is not: written once and cleared, a parent's or director's words, a finished unit.
        $record = $form(-40, ['VoidedAt' => null]);
        $record->update(['Progress' => 'Synthetic']);
        $record->update(['Progress' => null]);
        $record->update(['VoidedAt' => now()]);
        $blank = ClassSession::findOrFail($record->ClassSessionID);
        $words = ['learning_record_id' => $record->id, 'student_id' => $this->student->id, 'student_class_id' => $course->ID, 'teacher_id' => 1, 'campus_id' => 1, 'content' => 'Synthetic'];
        $unit = ['plan_id' => 1, 'title' => 'Synthetic', 'planned_start' => '2026-12-01', 'planned_end' => '2026-12-02', 'completed_session_id' => $blank->id];
        foreach (['learning_record_author_snapshots' => null, 'learning_record_feedbacks' => $words,
            'learning_record_teacher_comments' => $words + ['author_user_id' => 1], 'student_plan_units' => $unit] as $table => $row) {
            $row !== null && DB::table($table)->insert($row);
            $this->assertSame(1, DB::table($table)->count());
            $this->write($blank, LessonNotHeld::LEARNING_RECORD);
            DB::table($table)->delete();
        }

        // The lesson was once taken as held and that was undone: people's undo writes the same void reason, so the form stays evidence.
        $undone = fn (int $day): ClassSession => ClassSession::findOrFail($form($day)->ClassSessionID);
        $this->signIn($course, $wasPresent = $undone(-41), ['SessionDeducted' => 0, 'VoidedAt' => now()]);
        $this->debit($course, $wasDebited = $undone(-42), 'deduct');
        $this->debit($course, $wasDebited, 'reverse');
        $wasPlanDebited = $undone(-43);
        foreach (['attendance' => -1, 'reversal' => 1] as $reason => $delta) {
            DB::table('package_session_ledger')->insert(['package_id' => 1, 'student_class_id' => $course->ID, 'class_session_id' => $wasPlanDebited->id,
                'delta' => $delta, 'reason' => $reason]);
        }
        foreach ([$wasPresent, $wasDebited, $wasPlanDebited] as $lesson) {
            $this->write($lesson, LessonNotHeld::LEARNING_RECORD);
        }

        // Nothing left on it: eligible, and a form touched after the preview needs a new preview.
        $token = $this->mark([$blank->id])->assertJsonPath('data.0.eligible', true)->json('preview_token');
        DB::table('LearningRecord')->where('id', $record->id)->update(['updated_at' => now()->addMinute()]);
        $this->mark([$blank->id], ['dry_run' => false, 'preview_token' => $token, 'confirmations' => [$this->confirmation($blank->id)]])->assertOk()->assertJsonPath('data.0.refusal', LessonNotHeld::CHANGED);

        // Marking and undoing leave the form as it was, and the teacher can still fill it in afterwards.
        $before = $record->refresh()->getAttributes();
        $this->write($blank, null);
        $this->restore($blank);
        $this->assertSame($before, $record->refresh()->getAttributes());
        $this->assertTrue(LearningRecordResurrectionPolicy::restoreEligibleForSession($blank->refresh()));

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
        $hidden = ['eligible' => false, 'refusal' => LessonNotHeld::NOT_FOUND, 'before' => ['status' => null], 'after' => ['status' => null]];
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
            $this->mark([$lesson->id], $bad + ['dry_run' => false] + $this->confirmed([$lesson->id]))->assertStatus(422);
        }
        $this->assertSame('scheduled', $this->statusOf($lesson));
    }

    private function sharedPlan(int $total, string $classType = 'one_on_one'): CoursePackage
    {
        return CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => $total, 'remaining_sessions' => $total, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => $classType, 'paid' => true, 'stop' => false, 'enabled' => true]);
    }

    /** A contract of another student in another campus. */
    private function foreignCourse(): StudentClass
    {
        return $this->course(['StudentID' => $this->student((int) Campus::factory()->create()->id)->id]);
    }

    /** A plan that belongs to this course's student. */
    private function planOf(StudentClass $course): CoursePackage
    {
        $plan = $this->sharedPlan(8);
        $plan->update(['student_id' => $course->StudentID, 'campus_id' => Student::findOrFail($course->StudentID)->CampusID]);

        return $plan;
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

        return $row->notHeld && $row->releaseMark === null;
    }

    /** The same cancelled row as an ordinary cancel would have left it. */
    private function unmark(ClassSession $lesson): void
    {
        $this->assertSame(1, DB::table('schedule_audit_logs')->where('session_id', $lesson->id)->whereNotNull('new_data->source')
            ->update(['new_data' => DB::raw("JSON_REMOVE(new_data, '$.source')")]));
    }

    /** @return array{class_session_id: int, basis: string} */
    private function closedBasis(int $id): array
    {
        return ['class_session_id' => $id, 'basis' => LessonNotHeld::BASIS_CONTRACT_CLOSED];
    }

    private function recordClose(StudentClass $course, string $at, string $event = 'student_class.closed'): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'Asia/Taipei'));
        SecurityAuditEvent::append($event, 'success', ['subject_type' => 'student_class', 'subject_id' => $course->ID], ['reason_code' => 'completed'], true);
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei'));
    }

    /** @return array{class_session_id: int, basis: string, basis_note: string} */
    private function confirmation(int $id): array
    {
        return ['class_session_id' => $id, 'basis' => 'director_statement', 'basis_note' => "主任確認 {$id}"];
    }

    /**
     * @param list<int> $ids
     * @return array{preview_token: string, confirmations: list<array<string, mixed>>} what a write needs after a preview of these lessons
     */
    private function confirmed(array $ids, ?string $token = null): array
    {
        return ['preview_token' => (string) $this->mark($ids, [], $token)->json('preview_token'), 'confirmations' => array_map($this->confirmation(...), $ids)];
    }

    /** @param list<int> $ids */
    private function mark(array $ids, array $body = [], ?string $token = null): TestResponse
    {
        if (($body['dry_run'] ?? null) === false) {
            $body += $this->confirmed($ids, $token);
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

    /** An automatic form as the integrity sweep of 2026-08-28 left it, with $trace on top. */
    private function voidedForm(StudentClass $course, ClassSession $lesson, array $trace): LearningRecord
    {
        $this->learningRecord($course, $lesson, (int) $this->student->id, now());
        DB::table('LearningRecord')->where('ClassSessionID', $lesson->id)
            ->update($trace + ['Status' => 'pending', 'VoidReason' => LearningRecordResurrectionPolicy::VOID_REASON_STATUS_ADJUST]);

        return LearningRecord::query()->where('ClassSessionID', $lesson->id)->firstOrFail();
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
