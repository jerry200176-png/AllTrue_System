<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ForwardSessionGenerator;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\LessonNotHeld;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6686 (in-app #691): cancelling a lesson only cancels it; leave still defers. Nothing books the lesson again but a person. */
final class CancelOnlyReleasesLessonTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private User $teacher;
    private string $director;
    private string $teacherToken;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-25 09:00:00', 'Asia/Taipei')); // Friday
        $this->campus = Campus::factory()->create();
        $this->student = Student::create(['name' => '合成學生', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        [, $this->director] = $this->user('A');
        [$this->teacher, $this->teacherToken] = $this->user('T');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The reported case: two bought, cancel one, and again. Main booked a new last lesson each time. */
    public function test_a_cancel_books_nothing_then_or_when_the_roll_call_page_loads(): void
    {
        [$course, $first, $second] = $this->weekly(2);
        $before = $this->numbers($course);

        foreach ([[$first, ['01-08']], [$second, []]] as [$lesson, $left]) {
            $message = (string) $this->cancel($lesson)->assertOk()->json('message');
            $this->assertSame('已取消這堂課。系統不會自動補排。', $message);
            $this->assertSame($left, $this->planned($course));
            $this->reload();
            $this->assertSame($left, $this->planned($course));
        }
        $this->assertSame(2, ClassSession::where('StudentClassID', $course->ID)->count(), 'no row was added at all');
        $this->assertSame($before, $this->numbers($course), 'counters, money and end date stay');
    }

    /** Without its mark the same row is one cancelled before this change: the roll-call page refills it, as it does today. */
    public function test_an_old_cancellation_without_a_mark_is_still_refilled(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $this->assertSame(1, DB::table('schedule_audit_logs')->where('session_id', $first->id)->where('new_data->source', 'released')
            ->update(['new_data' => DB::raw("JSON_REMOVE(new_data, '$.source')")]));

        $this->reload();
        $this->assertCount(2, $this->planned($course));
    }

    public function test_a_repeated_cancel_does_nothing_twice(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $rows = ClassSession::orderBy('id')->get(['id', 'Status', 'SessionDate'])->toJson();

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('cancelled', (string) $this->cancel($first)->assertOk()->json('message'));
            $this->reload();
        }
        $this->assertSame($rows, ClassSession::orderBy('id')->get(['id', 'Status', 'SessionDate'])->toJson());
        $this->assertSame(1, ScheduleAuditLog::where('session_id', $first->id)->where('new_data->source', 'released')->count());
    }

    /** Both leave entry points add exactly one lesson, also on a contract that has a released one: that one stays out. */
    public function test_leave_still_defers_one_lesson(): void
    {
        [$course, $first, $second, $third, $fourth] = $this->weekly(4);
        $this->cancel($first)->assertOk();
        $this->http()->patchJson("/api/v1/class-sessions/{$second->id}", ['status' => 'leave'])->assertOk();
        $this->assertSame(['01-15', '01-22', '01-29'], $this->planned($course));
        $this->http()->postJson('/api/v1/schedules/leave-by-session', ['class_session_id' => $third->id])->assertOk();
        $this->reload();
        $this->assertSame(['01-22', '01-29', '02-05'], $this->planned($course));

        // Cancelling the leave itself releases nothing: its own make-up lesson already took the place.
        $this->cancel($second)->assertOk();
        $this->reload();
        $this->assertSame(['01-22', '01-29', '02-05'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course));
        $this->assertSame('scheduled', $fourth->refresh()->Status);
    }

    public function test_marking_not_held_still_books_nothing(): void
    {
        [$course] = $this->weekly(2);
        $past = $this->lesson($course, '2026-12-18');
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        $ask = ['class_session_ids' => [$past->id], 'reason' => '停課'];
        $token = $this->http()->postJson('/api/v1/admin/lessons/mark-not-held', $ask)->assertOk()->json('preview_token');
        $this->http()->postJson('/api/v1/admin/lessons/mark-not-held', $ask + ['dry_run' => false, 'preview_token' => $token,
            'confirmations' => [['class_session_id' => $past->id, 'basis' => 'director_statement', 'basis_note' => '主任確認']]])
            ->assertOk()->assertJsonPath('data.0.after.status', 'cancelled');

        $this->reload();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
        $this->assertSame('not_held', ScheduleAuditLog::where('session_id', $past->id)->latest('id')->firstOrFail()->new_data['source']);
    }

    /** A taught lesson goes back with its debit; the message says so without a status code. */
    public function test_cancelling_a_taught_lesson_gives_the_debit_back_and_books_nothing(): void
    {
        [$course] = $this->weekly(2);
        $past = $this->lesson($course, '2026-12-18');
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        $this->http()->patchJson("/api/v1/class-sessions/{$past->id}", ['status' => 'attended'])->assertOk();
        $this->assertSame([1, 2], [(int) $course->refresh()->UsedSessions, (int) $course->RemainingSessions]);

        $this->cancel($past)->assertOk()->assertJsonPath('message', '已取消這堂課，並完成堂數沖回。系統不會自動補排。');
        $this->reload();
        $this->assertSame([0, 3], [(int) $course->refresh()->UsedSessions, (int) $course->RemainingSessions]);
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
    }

    public function test_a_status_that_cannot_be_cancelled_is_refused_in_plain_words(): void
    {
        [, $first] = $this->weekly(1);
        DB::table('ClassSession')->where('id', $first->id)->update(['Status' => 'excused']);

        $this->cancel($first)->assertStatus(422)->assertJsonPath('message', '這堂課目前的狀態不能取消，請重新整理後再確認。');
    }

    public function test_restore_brings_the_lesson_back_and_ends_the_mark(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $this->assertSame([$first->id], $this->held($course));
        $audit = $this->http()->getJson("/api/v1/class-sessions/{$first->id}/recovery")->assertOk()->assertJsonPath('available', true)->json('audit_id');
        $this->http()->postJson("/api/v1/class-sessions/{$first->id}/restore", ['expected_audit_id' => $audit, 'reason' => '按錯'])->assertOk();

        $this->reload();
        $this->assertSame(['01-01', '01-08'], $this->planned($course));
        $this->assertSame([], $this->held($course));
    }

    /** 補排 adds the released lesson (it used to pull the last planned one here), and a later purchase then plans all it bought. */
    public function test_a_person_books_the_lesson_again_by_hand(): void
    {
        [$course, $first] = $this->weekly(3);
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-30');
        $this->assertSame(['12-30', '01-08', '01-15'], $this->planned($course));
        $this->assertSame([], $this->held($course));

        // Nothing waits any more, so the next 補排 moves the last planned lesson, as before.
        $this->book($course, '2026-12-31');
        $this->assertSame(['12-30', '12-31', '01-08'], $this->planned($course));

        $this->http()->putJson("/api/v1/student-classes/{$course->ID}", ['sessions_purchased' => 5])->assertOk();
        $this->assertCount(5, $this->planned($course));
        $this->reload();
        $this->assertCount(5, $this->planned($course));
    }

    /** The lesson booked again is cancelled too: one lesson is open, as after the first cancel, and it stays open. */
    public function test_cancelling_the_rebooked_lesson_releases_it_again(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-30');
        $again = ClassSession::where('StudentClassID', $course->ID)->latest('id')->firstOrFail();
        $this->cancel($again)->assertOk();

        $this->reload();
        $this->assertSame(['01-08'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course), 'the first release holds the place again');
    }

    /** Each booking takes the place of one earlier release only: not of a later one, nor of another contract's. */
    public function test_a_booking_uses_up_only_an_earlier_release_of_its_own_contract(): void
    {
        [$course, $first, $second] = $this->weekly(2);
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->update(['IsContractException' => 1]); // nothing to pull here
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-30');
        $this->book($course, '2026-12-31');
        $this->cancel($second)->assertOk();
        $this->assertSame([$second->id], $this->held($course));

        $this->student = Student::create(['name' => '合成學生二', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        [$other, $theirs] = $this->weekly(2);
        $this->book($course, '2027-01-02');
        $this->cancel($theirs)->assertOk();
        $course->update(['SessionCount' => 4, 'RemainingSessions' => 4]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->update(['IsContractException' => 1]);
        $this->book($course, '2027-01-03'); // newly bought: nothing of this contract waits any more
        // The roll-call page reads both contracts in one batch.
        $this->reload();
        $this->assertSame(['01-08'], $this->planned($other));
        $this->assertSame([$theirs->id], LessonNotHeld::rowsOf([(int) $course->ID, (int) $other->ID])->pluck('id')->all());
    }

    /** The leave row and its make-up lesson make the contract look full, but the cancelled lesson is still owed. */
    public function test_a_released_lesson_can_be_booked_on_a_contract_with_a_leave(): void
    {
        [$course, $first, $second] = $this->weekly(3);
        $this->http()->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'leave'])->assertOk();
        $this->cancel($second)->assertOk();
        $this->assertSame(['01-15', '01-22'], $this->planned($course));

        $this->book($course, '2026-12-30');
        $this->assertSame(['12-30', '01-15', '01-22'], $this->planned($course));
    }

    /** A leave has its make-up lesson, so cancelling the leave releases nothing, also when the contract is not fully planned yet. */
    public function test_a_cancelled_leave_is_not_a_release(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        $this->http()->patchJson("/api/v1/class-sessions/{$first->id}", ['status' => 'leave'])->assertOk();
        $this->cancel($first)->assertOk();
        $this->assertSame([], $this->held($course));
        $this->reload();
        $this->assertCount(3, $this->planned($course));
    }

    /** A lesson added by hand before the cancel is not the released one booked again. */
    public function test_an_earlier_hand_booked_lesson_does_not_use_up_the_release(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->update(['IsContractException' => 1]); // nothing to pull here
        $this->book($course, '2026-12-30');
        $this->assertCount(3, $this->planned($course));

        $this->cancel($first)->assertOk();
        $this->assertSame([$first->id], $this->held($course));
        $this->reload();
        $this->assertCount(2, $this->planned($course));
    }

    /** One lesson too many: cancelling it leaves nothing to refill, so a later purchase is planned in full. */
    public function test_cancelling_a_surplus_lesson_holds_nothing_back(): void
    {
        [$course, $first] = $this->weekly(3);
        $course->update(['SessionCount' => 2, 'RemainingSessions' => 2]);
        $this->cancel($first)->assertOk();
        $this->assertSame([], $this->held($course));
        $this->reload();
        $this->assertSame(['01-08', '01-15'], $this->planned($course));
    }

    /** The nightly forward generator books lessons for a contract that has none coming. */
    public function test_the_forward_generator_skips_a_released_lesson(): void
    {
        [$course, $coming] = $this->weekly(1);
        $course->update(['SessionCount' => 3, 'RemainingSessions' => 3]);
        foreach (['2026-12-11', '2026-12-18'] as $day) {
            $this->http()->patchJson("/api/v1/class-sessions/{$this->lesson($course, $day)->id}", ['status' => 'attended'])->assertOk();
        }
        $slots = fn (): array => app(ForwardSessionGenerator::class)->planCourse((int) $course->ID)['slots'];

        $this->cancel($coming)->assertOk();
        $this->assertSame([], $slots());
        DB::table('schedule_audit_logs')->where('session_id', $coming->id)->update(['new_data' => DB::raw("JSON_REMOVE(new_data, '$.source')")]);
        $this->assertCount(1, $slots(), 'without the mark it books one');
    }

    /** Shared plan: the cancelled lesson of one subject is planned for neither subject, until a person books it on either. */
    public function test_a_shared_plan_does_not_plan_a_members_cancelled_lesson_back(): void
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案', 'billing_mode' => 'count',
            'total_sessions' => 4, 'used_sessions' => 0, 'remaining_sessions' => 4, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $member = ['PackageID' => $plan->id, 'SessionCount' => 4, 'RemainingSessions' => 4, 'StartDate' => '2026-12-28'];
        $math = $this->course($member);
        $english = $this->course($member + ['SubjectID' => 2, 'week' => 3]);
        $lessons = [$this->lesson($math, '2027-01-01'), $this->lesson($math, '2027-01-08')];
        $this->lesson($english, '2026-12-30');
        $this->lesson($english, '2027-01-06');
        $total = fn (): int => count($this->planned($math)) + count($this->planned($english));
        $fill = function () use ($plan, $math, $english): void {
            $this->reload();
            app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), [$math->fresh(), $english->fresh()], 4);
            foreach ([$math, $english] as $member) {
                app(ContractSessionSchedule::class)->extendSessionsIfNeeded($member->fresh(), 4);
            }
        };

        $this->cancel($lessons[0])->assertOk();
        $fill();
        $this->assertSame(3, $total());
        $said = $this->http()->postJson("/api/v1/course-packages/{$plan->id}/rebalance", ['dry_run' => true])->assertOk()->assertJsonPath('planned_after', 3);
        $this->assertStringContainsString('已由人取消', (string) $said->json('shortfall_reason'));

        $this->book($english, '2026-12-31');
        $this->assertSame(4, $total());
        $this->assertSame([], $this->held($math));
        $fill();
        $this->assertSame(4, $total());

        // Unmarked, as an older cancellation: the plan fills it again.
        $this->cancel($lessons[1])->assertOk();
        DB::table('schedule_audit_logs')->where('session_id', $lessons[1]->id)->update(['new_data' => DB::raw("JSON_REMOVE(new_data, '$.source')")]);
        $fill();
        $this->assertSame(4, $total());
    }

    /** The calendar draws lessons that have no row yet. It must not draw a replacement for a cancelled lesson. */
    public function test_the_calendar_projects_no_replacement(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['StartDate' => '2027-01-01']);
        $this->cancel($first)->assertOk();
        $this->assertSame([[], [], []], $this->projected($course));

        // Booked again on another weekday: the new lesson's own row shows it, nothing more is drawn.
        $this->book($course, '2027-01-05');
        $this->assertSame([[], [], []], $this->projected($course));

        // Unmarked, as an older cancellation: drawn as before, so the comparison is a real one.
        $this->student = Student::create(['name' => '合成學生二', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        [$old, $lesson] = $this->weekly(2);
        $old->update(['StartDate' => '2027-01-01']);
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'cancelled']);
        $this->assertSame([['2027-01-15'], ['2027-01-15'], ['2027-01-15']], $this->projected($old));
    }

    /** More was bought than has rows: after a new booking the rest is still drawn. */
    public function test_the_calendar_still_projects_the_other_unplanned_lessons(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['StartDate' => '2027-01-01', 'SessionCount' => 4, 'RemainingSessions' => 4]);
        $this->cancel($first)->assertOk();
        $rest = ['2027-01-15', '2027-01-22'];
        $this->assertSame([$rest, $rest, $rest], $this->projected($course));
        $this->book($course, '2027-01-05');
        $this->assertSame([$rest, $rest, $rest], $this->projected($course));
    }

    /** Four bought, two with a row: cancel, book again, cancel that too. One lesson is released, not two. */
    public function test_cancelling_the_rebooked_lesson_holds_one_lesson_when_others_are_unplanned(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['StartDate' => '2027-01-01', 'SessionCount' => 4, 'RemainingSessions' => 4]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->update(['IsContractException' => 1]);
        $this->cancel($first)->assertOk();
        $this->book($course, '2027-01-05');
        $this->cancel(ClassSession::where('StudentClassID', $course->ID)->latest('id')->firstOrFail())->assertOk();

        $this->assertCount(1, $this->held($course));
        $rest = ['2027-01-15', '2027-01-22'];
        $this->assertSame([$rest, $rest, $rest], $this->projected($course));
        $course->update(['StartDate' => '2026-12-11']); // running, so the roll-call page plans what is missing
        $this->reload();
        $this->assertCount(3, $this->planned($course));
    }

    /** Booked again on a weekly date: that date is one of the walk's own, so the later dates stay. */
    public function test_a_new_booking_on_a_weekly_date_leaves_the_later_dates_drawn(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['StartDate' => '2027-01-01', 'SessionCount' => 4, 'RemainingSessions' => 4]);
        $this->cancel($first)->assertOk();
        $this->book($course, '2027-01-15');
        $rest = ['2027-01-22', '2027-01-29'];
        $this->assertSame([$rest, $rest, $rest], $this->projected($course));
    }

    /** In a group plan a date and time is one lesson for all subjects, when it is cancelled and when it is booked again. */
    public function test_a_group_slot_booked_again_for_two_subjects_takes_the_place_of_one_release(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(4);
        foreach ([...$rows['2027-01-01'], ...$rows['2027-01-08']] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->assertSame(2, LessonNotHeld::inPool($plan));

        // One subject joins a lesson the other already has: no new lesson, so no release is used up.
        ClassSession::whereKey($rows['2027-01-22'][1]->id)->delete();
        $this->book($members[1], '2027-01-22');
        $this->assertSame(2, LessonNotHeld::inPool($plan));

        foreach ($members as $course) {
            $this->book($course, '2026-12-30');
        }
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), array_map(fn (StudentClass $c) => $c->fresh(), $members), 4);
        $this->assertSame(['12-30', '01-15', '01-22'], $this->planned($members[0]));
    }

    /** With lessons still unplanned every cancelled row is marked, and a slot is still one lesson. */
    public function test_a_group_slot_is_one_release_whatever_number_of_rows_is_marked(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(6);
        $cancelNewest = fn (StudentClass $course) => $this->cancel(ClassSession::where('StudentClassID', $course->ID)->latest('id')->firstOrFail())->assertOk();
        foreach ([...$rows['2027-01-01'], ...$rows['2027-01-08']] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->assertSame(2, LessonNotHeld::inPool($plan));
        array_map(fn (StudentClass $course) => $this->book($course, '2026-12-30'), $members);
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        array_map($cancelNewest, $members);
        $this->assertSame(2, LessonNotHeld::inPool($plan), 'the new slot is released, the one it replaced is not again');

        // A lesson booked while the slot still had one subject left is not that slot booked again.
        $this->cancel($rows['2027-01-15'][0])->assertOk();
        $this->book($members[0], '2026-12-29'); // takes the place of one of the two
        $this->book($members[0], '2026-12-31'); // and of the other
        $this->book($members[0], '2027-01-04'); // newly planned
        $this->cancel($rows['2027-01-15'][1])->assertOk();
        $this->assertSame(1, LessonNotHeld::inPool($plan));
    }

    /** The lesson booked again goes on leave and that leave is cancelled: its make-up lesson has the place, so nothing is open. */
    public function test_a_cancelled_leave_on_the_rebooked_lesson_reopens_nothing(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-30');
        $again = ClassSession::where('StudentClassID', $course->ID)->latest('id')->firstOrFail();
        $this->http()->patchJson("/api/v1/class-sessions/{$again->id}", ['status' => 'leave'])->assertOk();
        $planned = $this->planned($course);
        $this->assertCount(2, $planned);
        $this->cancel($again)->assertOk();

        $this->reload();
        $this->assertSame($planned, $this->planned($course));
        $this->assertSame([], $this->held($course));
    }

    /** The link belongs to one cancellation: restored and cancelled again, the lesson is a new release beside its replacement. */
    public function test_a_lesson_restored_and_cancelled_again_is_a_new_release(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['SessionCount' => 4, 'RemainingSessions' => 4]);
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-30');
        $this->assertSame([], $this->held($course));
        $audit = $this->http()->getJson("/api/v1/class-sessions/{$first->id}/recovery")->assertOk()->json('audit_id');
        $this->http()->postJson("/api/v1/class-sessions/{$first->id}/restore", ['expected_audit_id' => $audit, 'reason' => '按錯'])->assertOk();
        $this->cancel($first)->assertOk();
        $this->assertSame([$first->id], $this->held($course));

        // Its replacement goes too: that one is a release of its own now.
        $again = ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-12-30')->firstOrFail();
        $this->cancel($again)->assertOk();
        $this->assertSame([$first->id, $again->id], $this->held($course));
    }

    /** Reviving a slot the system cancelled adds a lesson as well, so it takes the place of a release. */
    public function test_reviving_a_slot_the_system_cancelled_takes_the_place_of_a_release(): void
    {
        [$course, $first, $second] = $this->weekly(3);
        ClassSession::findOrFail($second->id)->update(['Status' => 'cancelled']); // no operator, no mark
        $this->cancel($first)->assertOk();
        $this->assertSame([$first->id], $this->held($course));
        $this->book($course, '2027-01-08');
        $this->assertSame('scheduled', $second->refresh()->Status);
        $this->assertSame([], $this->held($course));
    }

    /** @return array<string, array{0: int}> */
    public static function rebookedRows(): array
    {
        return ['the first subject first' => [0], 'the second subject first' => [1]];
    }

    /** A group lesson booked again is there until its last subject is cancelled; then the one release is open again. */
    #[\PHPUnit\Framework\Attributes\DataProvider('rebookedRows')]
    public function test_a_rebooked_group_slot_is_given_back_once_when_its_last_subject_is_cancelled(int $goesFirst): void
    {
        [$plan, $members, $rows] = $this->groupPlan(6); // two lessons not planned yet
        foreach ($rows['2027-01-01'] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        array_map(fn (StudentClass $course) => $this->book($course, '2026-12-30'), $members);
        $again = ClassSession::whereDate('SessionDate', '2026-12-30')->orderBy('id')->get()->all();
        $this->assertCount(2, $again);
        $this->assertSame(0, LessonNotHeld::inPool($plan));

        $this->cancel($again[$goesFirst])->assertOk();
        $this->assertSame(0, LessonNotHeld::inPool($plan), 'the other subject still has it');
        $this->cancel($again[1 - $goesFirst])->assertOk();
        $this->assertSame(1, LessonNotHeld::inPool($plan));
    }

    /** A group lesson one subject still has is not open yet, so a lesson booked meanwhile is a new one, with its own release later. */
    public function test_a_booking_does_not_take_the_place_of_a_half_cancelled_group_slot(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(6);
        $this->cancel($rows['2027-01-01'][0])->assertOk();
        $this->book($members[0], '2026-12-30');
        $this->cancel($rows['2027-01-01'][1])->assertOk();
        $this->assertSame(1, LessonNotHeld::inPool($plan));
        $this->cancel(ClassSession::whereDate('SessionDate', '2026-12-30')->firstOrFail())->assertOk();
        $this->assertSame(2, LessonNotHeld::inPool($plan));
    }

    /** The contract was reduced after the cancel: its live lessons fill it, so 補排 moves one and never adds one too many. */
    public function test_a_release_gives_no_room_beyond_a_reduced_contract(): void
    {
        [$course, $first] = $this->weekly(2);
        $this->cancel($first)->assertOk();
        $course->update(['SessionCount' => 1, 'RemainingSessions' => 1]);
        $this->book($course, '2026-12-30');
        $this->assertSame(['12-30'], $this->planned($course));
        $this->assertSame([$first->id], $this->held($course), 'a move takes no place');
    }

    /** The lesson booked again is marked not held: that mark holds the one lesson back, and a restore gives it back. */
    public function test_a_rebooked_lesson_marked_not_held_holds_one_lesson(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['SessionCount' => 4, 'RemainingSessions' => 4]);
        DB::table('ClassSession')->where('StudentClassID', $course->ID)->update(['IsContractException' => 1]);
        $this->cancel($first)->assertOk();
        $this->book($course, '2026-12-26');
        $again = ClassSession::where('StudentClassID', $course->ID)->latest('id')->firstOrFail();
        Carbon::setTestNow(Carbon::parse('2026-12-28 09:00:00', 'Asia/Taipei'));
        $ask = ['class_session_ids' => [$again->id], 'reason' => '停課'];
        $token = $this->http()->postJson('/api/v1/admin/lessons/mark-not-held', $ask)->assertOk()->json('preview_token');
        $this->http()->postJson('/api/v1/admin/lessons/mark-not-held', $ask + ['dry_run' => false, 'preview_token' => $token,
            'confirmations' => [['class_session_id' => $again->id, 'basis' => 'director_statement', 'basis_note' => '主任確認']]])
            ->assertOk()->assertJsonPath('data.0.after.status', 'cancelled');
        $this->assertSame([$again->id], $this->held($course));

        $audit = $this->http()->getJson("/api/v1/class-sessions/{$again->id}/recovery")->assertOk()->json('audit_id');
        $this->http()->postJson("/api/v1/class-sessions/{$again->id}/restore", ['expected_audit_id' => $audit, 'reason' => '按錯'])->assertOk();
        $this->assertSame([], $this->held($course));
    }

    /**
     * A cancelled group lesson that a subject got back is a lesson again: the other subject's mark holds nothing back.
     * With none back, or in a plan whose subjects have lessons of their own, each cancelled lesson stays released.
     *
     * @return array<string, array{0: string, 1: list<int>, 2: int}> class type, subjects restored, plan lessons planned
     */
    public static function restoredGroupSlots(): array
    {
        return ['none' => ['one_on_three', [], 5], 'the first' => ['one_on_three', [0], 6], 'the second' => ['one_on_three', [1], 6],
            'both' => ['one_on_three', [0, 1], 6], 'not a group: none' => ['one_on_one', [], 8], 'not a group: one' => ['one_on_one', [0], 9]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('restoredGroupSlots')]
    public function test_a_restored_group_slot_holds_nothing_back(string $classType, array $restored, int $planned): void
    {
        $isGroup = $classType !== 'one_on_one';
        [$plan, $members, $rows] = $this->groupPlan($isGroup ? 6 : 10);
        $plan->update(['class_type' => $classType]);
        foreach ($rows['2027-01-01'] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        foreach ($restored as $i) {
            $this->restore($rows['2027-01-01'][$i]);
        }

        app(ContractSessionSchedule::class)->fillSharedPool($plan->fresh(), array_map(static fn (StudentClass $c) => $c->fresh(), $members), 10);
        $lessons = ClassSession::whereIn('StudentClassID', array_column($members, 'ID'))->where('Status', 'scheduled')->get();
        $slots = $lessons->map(static fn (ClassSession $row): string => $row->SessionDate . $row->StartTime);
        $this->assertCount($planned, $isGroup ? $slots->unique() : $slots);

        if ($restored !== []) {
            $this->cancel($rows['2027-01-01'][$restored[0]])->assertOk();
            $this->assertSame($isGroup && count($restored) === 2 ? 0 : ($isGroup ? 1 : 2), LessonNotHeld::inPool($plan->fresh()), 'cancelled again');
        }
    }

    /** The restored subject has its lesson, so in a full plan 補排 moves one as usual instead of answering "full" for the other's mark. */
    public function test_a_restored_group_lesson_leaves_nothing_to_book_again(): void
    {
        [$plan, $members, $rows] = $this->groupPlan(4);
        foreach ($rows['2027-01-01'] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->restore($rows['2027-01-01'][0]);
        $this->assertCount(1, $this->held($members[1]));
        $this->book($members[0], '2026-12-30');
        // 01-01 is the only slot the subject has alone; its lesson moves, and the other subject's lessons stay.
        $this->assertSame(['12-30', '01-08', '01-15', '01-22'], $this->planned($members[0]));
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($members[1]));
        $this->assertCount(4, $this->groupSlots($members));
        $this->assertSame(0, LessonNotHeld::inPool($plan->fresh()), 'the cancelled group lesson is the one on 12-30 now');
    }

    /** One subject's lesson frees its group slot only when no other subject has it: a full plan refuses, and changes nothing. */
    public function test_a_full_group_plan_does_not_move_a_lesson_out_of_a_shared_slot(): void
    {
        [$plan, $members] = $this->groupPlan(4);
        $before = ClassSession::orderBy('id')->get()->toArray();
        $body = ['session_date' => '2026-12-30', 'start_time' => '20:00', 'duration_minutes' => 60];
        $this->http()->postJson("/api/v1/student-classes/{$members[0]->ID}/add-session/check", $body)->assertOk()->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->http()->postJson("/api/v1/student-classes/{$members[0]->ID}/add-session", $body)->assertStatus(409)->assertJsonPath('error_code', 'SESSIONS_FULL');
        $this->assertSame($before, ClassSession::orderBy('id')->get()->toArray());

        $plan->update(['total_sessions' => 5, 'remaining_sessions' => 5]);
        $this->reload();
        $this->book($members[0], '2026-12-30');
        $this->assertCount(5, $this->groupSlots($members), 'one lesson left in the plan: allowed');
    }

    /** A lesson already taught is still recorded in a full plan, and charged once. The lessons to come stay with both subjects. */
    public function test_a_taught_lesson_is_still_recorded_in_a_full_group_plan(): void
    {
        [$plan, $members] = $this->groupPlan(4);
        $coming = ['01-01', '01-08', '01-15', '01-22'];
        $body = ['session_date' => '2026-12-24', 'start_time' => '20:00', 'duration_minutes' => 60, 'auto_approve' => true];
        $url = "/api/v1/student-classes/{$members[0]->ID}/add-session";
        $this->http()->postJson("{$url}/check", $body)->assertOk()->assertJsonPath('can_add', true)->assertJsonPath('is_ended', true);
        $this->http()->postJson($url, $body)->assertStatus(201)->assertJsonPath('moved_from_date', null)->assertJsonPath('deducted', true);

        $this->assertSame([$coming, $coming], [$this->planned($members[0]), $this->planned($members[1])]);
        $this->http()->postJson($url, $body)->assertStatus(409)->assertJsonPath('error_code', 'SESSION_LOCKED');
        $taught = ClassSession::where('StudentClassID', $members[0]->ID)->where('SessionDate', '2026-12-24')->get();
        $this->assertSame(['attended'], $taught->pluck('Status')->all());
        $this->reload();
        $this->assertSame([$coming, $coming], [$this->planned($members[0]), $this->planned($members[1])], 'nor does a later read take one away');
        $this->assertSame([-1], DB::table('package_session_ledger')->where('package_id', $plan->id)->pluck('delta')->map(static fn ($d): int => (int) $d)->all());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> what is sent at 19:15 for a lesson from 18:00 on; whether it has ended */
    public static function lengthsAtQuarterPastSeven(): array
    {
        return [
            'two hours, still running' => [['duration_minutes' => 120], false],
            'until 20:00, still running' => [['end_time' => '20:00'], false],
            'the length of that weekday, still running' => [[], false],
            'one hour, over' => [['duration_minutes' => 60], true],
        ];
    }

    /** Whether a lesson is over is read from the end it is saved with, not from the usual length, in the check and in the save. */
    #[\PHPUnit\Framework\Attributes\DataProvider('lengthsAtQuarterPastSeven')]
    public function test_a_lesson_still_running_is_a_planned_one_in_a_full_group_plan(array $length, bool $ended): void
    {
        [, $members] = $this->groupPlan(4);
        $members[0]->update(['week1' => 1, 'duration1' => 120]); // 2026-12-28 is a Monday
        Carbon::setTestNow(Carbon::parse('2026-12-28 19:15:00', 'Asia/Taipei'));
        $before = ClassSession::orderBy('id')->get()->toArray();
        $body = ['session_date' => '2026-12-28', 'start_time' => '18:00'] + $length;
        $url = "/api/v1/student-classes/{$members[0]->ID}/add-session";

        $this->http()->postJson("{$url}/check", $body)->assertOk()->assertJsonPath('can_add', $ended)->assertJsonPath('is_ended', $ended);
        $saved = $this->http()->postJson($url, $body)->assertStatus($ended ? 201 : 409);
        if (!$ended) {
            $saved->assertJsonPath('error_code', 'SESSIONS_FULL');
            $this->assertSame($before, ClassSession::orderBy('id')->get()->toArray());
        }
        $this->assertCount(4, $this->groupSlots($members));
        $this->assertCount(4, $this->planned($members[0]));
    }

    /** The check refuses a lesson past midnight as the save does. */
    public function test_the_check_refuses_a_lesson_past_midnight_too(): void
    {
        [$course] = $this->weekly(2);
        foreach (['/check', ''] as $path) {
            $this->http()->postJson("/api/v1/student-classes/{$course->ID}/add-session{$path}", ['session_date' => '2026-12-30', 'start_time' => '22:30',
                'duration_minutes' => 120])->assertStatus(422)->assertJsonPath('code', 'session_crosses_midnight');
        }
    }

    /** A full plan still lets a subject join a slot another subject already has: the plan has no more lessons than before. */
    public function test_a_subject_joins_a_slot_of_a_full_group_plan(): void
    {
        [, $members, $rows] = $this->groupPlan(4);
        $rows['2027-01-01'][0]->delete();
        $this->book($members[0], '2027-01-01');
        $this->assertCount(4, $this->groupSlots($members));
        $this->assertContains('01-01', $this->planned($members[0]));
        $this->assertSame(['01-01', '01-08', '01-15', '01-22'], $this->planned($members[1]));
    }

    /** The subject still cancelled has no lesson of its own to give up here; with one in a slot it has alone, that one moves. */
    public function test_the_other_subject_of_a_restored_slot_moves_only_a_lesson_it_has_alone(): void
    {
        [, $members, $rows] = $this->groupPlan(4);
        foreach ($rows['2027-01-01'] as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->restore($rows['2027-01-01'][0]);
        $this->http()->postJson("/api/v1/student-classes/{$members[1]->ID}/add-session",
            ['session_date' => '2026-12-30', 'start_time' => '20:00', 'duration_minutes' => 60])->assertStatus(409);
        $this->assertSame(['01-08', '01-15', '01-22'], $this->planned($members[1]));

        $rows['2027-01-15'][0]->delete();
        $this->reload();
        $this->book($members[1], '2026-12-30');
        $this->assertSame(['12-30', '01-08', '01-22'], $this->planned($members[1]));
        $this->assertCount(4, $this->groupSlots($members));
    }

    /** @return array<string, array{0: bool}> */
    public static function manualEntrances(): array
    {
        return ['one lesson' => [false], 'batch' => [true]];
    }

    /** A subject booked lesson by lesson uses its own endpoints; each lesson booked there takes the place of one release. */
    #[\PHPUnit\Framework\Attributes\DataProvider('manualEntrances')]
    public function test_a_lesson_by_lesson_booking_takes_the_place_of_one_release(bool $batch): void
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '共用方案', 'billing_mode' => 'count',
            'total_sessions' => 4, 'used_sessions' => 0, 'remaining_sessions' => 4, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $member = ['PackageID' => $plan->id, 'SessionCount' => 4, 'RemainingSessions' => 4, 'StartDate' => '2026-12-28'];
        $math = $this->course($member);
        $english = $this->course($member + ['SubjectID' => 2, 'scheduling_policy' => 'manual_occurrence']);
        $lessons = array_map(fn (int $i): ClassSession => $this->lesson($math, Carbon::parse('2027-01-01')->addWeeks($i)->toDateString()), range(0, 3));
        foreach (array_slice($lessons, 0, 2) as $lesson) {
            $this->cancel($lesson)->assertOk();
        }
        $this->assertCount(2, $this->held($math));

        if ($batch) {
            $url = "/api/v1/course-packages/{$plan->id}/manual-sessions/batch";
            $sessions = [['student_class_id' => (int) $english->ID, 'date' => '2026-12-30', 'start_time' => '17:00']];
            $digest = $this->http()->postJson("{$url}-check", compact('sessions'))->assertOk()->assertJsonPath('can_book', true)->json('preview_digest');
            $this->http()->postJson($url, ['sessions' => $sessions, 'preview_digest' => $digest])->assertSuccessful();
        } else {
            $this->http()->postJson("/api/v1/student-classes/{$english->ID}/manual-sessions", ['session_date' => '2026-12-30', 'start_time' => '17:00',
                'duration_minutes' => 60])->assertSuccessful();
        }
        $this->assertSame(['12-30'], $this->planned($english));
        $this->assertSame([$lessons[1]->id], $this->held($math), 'one booking, one release');
    }

    /** Resuming a paused contract is a later automatic plan too. */
    public function test_a_lesson_cancelled_while_paused_stays_released(): void
    {
        [$course, $first] = $this->weekly(2);
        $course->update(['Stop' => 1]);
        $this->cancel($first)->assertOk();
        $course->update(['Stop' => 0]);

        $this->reload();
        $this->assertSame(['01-08'], $this->planned($course));
    }

    private function cancel(ClassSession $lesson): TestResponse
    {
        return $this->http()->patchJson("/api/v1/class-sessions/{$lesson->id}", ['status' => 'cancelled']);
    }

    private function restore(ClassSession $lesson): void
    {
        $audit = $this->http()->getJson("/api/v1/class-sessions/{$lesson->id}/recovery")->assertOk()->json('audit_id');
        $this->http()->postJson("/api/v1/class-sessions/{$lesson->id}/restore", ['expected_audit_id' => $audit, 'reason' => '按錯'])->assertOk();
    }

    private function book(StudentClass $course, string $date): void
    {
        $this->http()->postJson("/api/v1/student-classes/{$course->ID}/add-session", ['session_date' => $date, 'start_time' => '20:00', 'duration_minutes' => 60])
            ->assertSuccessful();
    }

    /** The teacher's roll-call page, twice, and the director's list: the reads that refill a contract. */
    private function reload(): void
    {
        foreach ([$this->teacherToken, $this->teacherToken, $this->director] as $token) {
            $this->http($token)->getJson('/api/v1/class-sessions?start=2026-12-25&end=2026-12-25&per_page=100')->assertOk();
        }
    }

    /** @return list<list<string>> the projected dates in January: session-dates by GET, by POST with the course, and the teacher's index */
    private function projected(StudentClass $course): array
    {
        $range = ['branch_id' => (int) $this->campus->id, 'range_start' => '2027-01-01', 'range_end' => '2027-01-31'];
        $body = ['courses' => [['id' => (int) $course->ID, 'first_class_date' => '2027-01-01',
            'sessions_purchased' => (int) $course->refresh()->SessionCount, 'days_of_week' => [5]]]];
        $dates = static fn (mixed $rows): array => collect($rows)->pluck('session_date')->sort()->values()->all();

        return [
            $dates($this->http()->getJson('/api/v1/student-classes/session-dates?' . http_build_query($range))->assertOk()->json("{$course->ID}.projected")),
            $dates($this->http()->postJson('/api/v1/student-classes/session-dates', $range + $body)->assertOk()->json("{$course->ID}.projected")),
            $dates($this->http($this->teacherToken)->getJson('/api/v1/class-sessions/projection?start=2027-01-01&end=2027-01-31')
                ->assertOk()->json("projected.by_class.{$course->ID}")),
        ];
    }

    /** @return array{0: CoursePackage, 1: list<StudentClass>, 2: array<string, list<ClassSession>>} two subjects, together on four Fridays */
    private function groupPlan(int $total): array
    {
        $plan = CoursePackage::create(['student_id' => $this->student->id, 'campus_id' => $this->campus->id, 'name' => '團班方案', 'billing_mode' => 'count',
            'total_sessions' => $total, 'used_sessions' => 0, 'remaining_sessions' => $total, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_three',
            'paid' => true, 'stop' => false, 'enabled' => true]);
        $member = ['PackageID' => $plan->id, 'ClassType' => 'one_on_three', 'SessionCount' => $total, 'RemainingSessions' => $total, 'StartDate' => '2026-12-28'];
        $members = [$this->course($member), $this->course($member + ['SubjectID' => 2])];
        $rows = [];
        foreach (['2027-01-01', '2027-01-08', '2027-01-15', '2027-01-22'] as $day) {
            foreach ($members as $course) {
                $rows[$day][] = (new ClassSession(['StudentClassID' => $course->ID, 'SessionDate' => $day, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00',
                    'Status' => 'scheduled']))->setAllowStudentOverlap();
                end($rows[$day])->save();
            }
        }

        return [$plan, $members, $rows];
    }

    /**
     * @param list<StudentClass> $members
     * @return list<string> the different dates and times on which any subject has a lesson
     */
    private function groupSlots(array $members): array
    {
        return array_values(ClassSession::whereIn('StudentClassID', array_column($members, 'ID'))->where('Status', 'scheduled')->get()
            ->map(static fn (ClassSession $row): string => $row->SessionDate . ' ' . $row->StartTime)->unique()->all());
    }

    private function http(?string $token = null): static
    {
        return $this->flushHeaders()->withToken($token ?? $this->director);
    }

    /** @return list<string> the scheduled lessons, "m-d" */
    private function planned(StudentClass $course): array
    {
        return ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->pluck('SessionDate')
            ->map(static fn ($date): string => substr((string) $date, 5, 5))->all();
    }

    /** @return list<int> the lessons automatic planning holds back */
    private function held(StudentClass $course): array
    {
        return LessonNotHeld::rowsOf([(int) $course->ID])->pluck('id')->all();
    }

    /** @return array<string, mixed> */
    private function numbers(StudentClass $course): array
    {
        return $course->refresh()->only(['UsedSessions', 'RemainingSessions', 'SessionCount', 'Charge', 'Paid', 'Stop', 'EndDate']);
    }

    /** @return array<int, StudentClass|ClassSession> a Friday contract and its lessons from 2027-01-01 on, all bought ones planned */
    private function weekly(int $count): array
    {
        $course = $this->course(['SessionCount' => $count, 'RemainingSessions' => $count]);

        return [$course, ...array_map(fn (int $i): ClassSession => $this->lesson($course, Carbon::parse('2027-01-01')->addWeeks($i)->toDateString()), range(0, $count - 1))];
    }

    private function course(array $overrides = []): StudentClass
    {
        return StudentClass::create($overrides + [
            'StudentID' => $this->student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher->id, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-11', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionDuration' => 60, 'UsedSessions' => 0, 'ClassType' => 'one_on_one', 'week' => 5, 'time' => '20:00',
        ]);
    }

    private function lesson(StudentClass $course, string $date): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '20:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled']);
    }

    /** @return array{0: User, 1: string} */
    private function user(string $type): array
    {
        $user = User::create(['LoginName' => 'release-' . uniqid() . '@test.com', 'Name' => 'Q', 'PSW' => 'secret', 'type' => $type, 'phone' => 912000003]);
        UserCampus::create(['CampusID' => $this->campus->id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addYear()]);

        return [$user, $raw];
    }
}
