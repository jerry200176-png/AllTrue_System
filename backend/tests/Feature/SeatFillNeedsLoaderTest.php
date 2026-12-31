<?php

namespace Tests\Feature;

use App\Models\ExceptionWorkflow;
use App\Services\SeatFill\SeatFillNeedsLoader;
use App\Services\SeatFill\SeatFillSnapshotLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Checks who counts as needing a seat: trials, more subjects, makeups and lessons left unscheduled.
 * ABOUTME: Also checks what must be left out, and that owed, unpaid and new income are told apart; all data is invented.
 */
class SeatFillNeedsLoaderTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_a_subject_the_student_stopped_lately_is_not_suggested_again(): void
    {
        [, , $student] = $this->openMathSeat();
        $this->assertCount(1, $this->needs('add_subject', $student));
        $old = $this->course($student, $this->teacher(), self::MATH, 'one_on_two', ['Stop' => 1]);
        $lesson = $this->lesson($old, '2026-05-20', '16:00', '18:00', 'attended');
        $this->assertSame([], $this->needs('add_subject', $student));

        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => '2026-02-20']);
        $this->assertCount(1, $this->needs('add_subject', $student), 'more than 90 days ago is worth asking again');
        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => '2026-05-20', 'Status' => 'cancelled']);
        $this->assertCount(1, $this->needs('add_subject', $student), 'a cancelled lesson never took place');
    }

    public function test_a_subject_with_a_trial_booked_is_not_suggested(): void
    {
        [, , $student] = $this->openMathSeat();
        $trial = $this->trial($student);
        $this->lesson($trial, '2026-06-12', '10:00', '12:00', 'scheduled');
        $this->assertSame([], $this->needs('add_subject', $student));
        $this->assertSame([], $this->needs('after_trial', $student));
        $this->lesson($trial, '2026-06-05', '10:00', '12:00', 'attended');
        $this->assertSame([], $this->needs('after_trial', $student));
    }

    public function test_a_subject_the_family_declined_after_a_trial_is_not_suggested(): void
    {
        [, , $student] = $this->openMathSeat();
        $trial = $this->trial($student);
        $lesson = $this->lesson($trial, '2026-06-01', '18:00', '20:00', 'attended');
        $inquiry = $this->inquiry(['status' => 'trial_scheduled', 'trial_student_class_id' => $trial]);
        $this->assertCount(1, $this->needs('after_trial', $student));

        foreach (['lost', 'enrolled'] as $status) {
            $inquiry->forceFill(['status' => $status])->save();
            $this->assertSame([], $this->needs('after_trial', $student), $status);
            $this->assertSame([], $this->needs('add_subject', $student), $status);
        }
        $inquiry->forceFill(['status' => 'trial_completed', 'trial_result' => 'not_suitable'])->save();
        $this->assertSame([[], []], [$this->needs('after_trial', $student), $this->needs('add_subject', $student)], 'not suitable');
        // The refusal still stands when the trial itself was long ago.
        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => '2026-01-05']);
        $inquiry->forceFill(['status' => 'lost'])->save();
        $this->assertSame([], $this->needs('add_subject', $student));
    }

    public function test_the_latest_trial_of_a_subject_decides(): void
    {
        $student = $this->student();
        $first = $this->trial($student);
        $this->lesson($first, '2026-06-01', '18:00', '20:00', 'attended');
        $second = $this->trial($student);
        $lesson = $this->lesson($second, '2026-06-05', '18:00', '20:00', 'attended');
        $this->assertSame([[$second, '2026-06-05']], array_map(fn (array $n): array => [$n['source_id'], $n['since']], $this->needs('after_trial', $student)), 'one need, not two');

        $inquiry = $this->inquiry(['status' => 'lost', 'trial_student_class_id' => $second, 'student_id' => $student]);
        $this->assertSame([], $this->needs('after_trial', $student), 'declined after the second');
        $inquiry->forceFill(['trial_student_class_id' => $first])->save();
        $this->assertCount(1, $this->needs('after_trial', $student), 'came again after declining');
        $inquiry->delete();

        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => '2026-06-09', 'Status' => 'scheduled']);
        $this->assertSame([], $this->needs('after_trial', $student), 'the second is still to come');
        DB::table('ClassSession')->where('id', $lesson)->update(['Status' => 'cancelled']);
        $this->assertSame([$first], array_column($this->needs('after_trial', $student), 'source_id'));
    }

    public function test_a_student_who_enrolled_through_any_recent_trial_is_not_followed_up(): void
    {
        $student = $this->student();
        $first = $this->trial($student);
        $this->lesson($first, '2026-06-01', '18:00', '20:00', 'attended');
        $this->lesson($this->trial($student), '2026-06-02', '18:00', '20:00', 'attended');
        $this->assertCount(1, $this->needs('after_trial', $student));
        // The course that came of it has already been stopped, so only the link on the trial still tells.
        DB::table('StudentClass')->where('ID', $first)->update(['trial_converted_to_id' => $this->course($student, $this->teacher(), self::MATH, 'one_on_two', ['Stop' => 1])]);
        $this->assertSame([], $this->needs('after_trial', $student));
    }

    public function test_the_class_type_a_trial_was_for_decides_and_an_unknown_one_is_said(): void
    {
        $student = $this->student();
        $trial = $this->trial($student);
        $this->lesson($trial, '2026-06-05', '18:00', '20:00', 'attended');
        $need = function (?string $target) use ($trial, $student): ?array {
            DB::table('StudentClass')->where('ID', $trial)->update(['trial_target_class_type' => $target]);

            return $this->needs('after_trial', $student)[0] ?? null;
        };
        foreach (['one_on_two', 'one_on_three'] as $type) {
            $this->assertSame($type, $need($type)['class_type']);
            $this->assertStringNotContainsString('請先問', $need($type)['why']);
        }
        $this->assertNull($need('one_on_one'), 'wants no shared lesson');
        // Trials booked from an inquiry do not say what comes after; the smaller group is the safe guess.
        $this->assertSame('one_on_two', $need(null)['class_type']);
        $this->assertStringContainsString('沒有記錄想上哪一種班', $need(null)['why']);
    }

    public function test_only_trials_held_in_the_last_two_weeks_are_followed_up(): void
    {
        $student = $this->student();
        $lesson = $this->lesson($this->trial($student), '2026-05-25', '18:00', '20:00', 'attended');
        $this->assertSame(['2026-05-25'], array_column($this->needs('after_trial', $student), 'since'));
        DB::table('ClassSession')->where('id', $lesson)->update(['SessionDate' => '2026-05-24']);
        $this->assertSame([], $this->needs('after_trial', $student));
        config(['seat_fill.after_trial_days' => 20]);
        $this->assertCount(1, $this->needs('after_trial', $student));
        DB::table('ClassSession')->where('id', $lesson)->update(['Status' => 'absent']);
        $this->assertSame([], $this->needs('after_trial', $student), 'the trial was never held');
        DB::table('ClassSession')->where('id', $lesson)->update(['Status' => 'attended']);
        $this->course($student, $this->teacher(), self::MATH, 'one_on_one');
        $this->assertSame([], $this->needs('after_trial', $student), 'has the subject by now, though nobody linked it to the trial');
    }

    public function test_only_open_inquiries_of_this_campus_count(): void
    {
        $this->inquiry(['campus_id' => $this->campus()]);
        $this->assertSame([], $this->needs('trial'));

        $own = $this->inquiry();
        $this->assertSame([$own->id], array_column($this->needs('trial'), 'source_id'));
        $this->assertSame([self::TODAY], array_column($this->needs('trial'), 'since'));
        foreach (['lost', 'enrolled', 'trial_scheduled'] as $status) {
            $own->forceFill(['status' => $status])->save();
            $this->assertSame([], $this->needs('trial'), $status);
        }
    }

    public function test_partner_campuses_of_one_site_share_their_needs(): void
    {
        $twin = $this->campus();
        $inquiry = $this->inquiry(['campus_id' => $twin]);
        $student = $this->student($twin);
        $this->leave($this->weekly($student, $this->teacher($twin), 1, '16:00', self::MATH, 'one_on_two', $twin));
        $this->assertSame([[], []], [$this->needs('trial'), $this->needs('makeup')]);

        config(['perfflags.clash_exempt_campus_pairs' => $this->campus.'-'.$twin]);
        [$trial, $makeup] = [$this->needs('trial'), $this->needs('makeup')];
        $this->assertSame([$inquiry->id, $twin, $this->campus], [$trial[0]['source_id'], $trial[0]['home_campus_id'], $trial[0]['campus_id']]);
        $this->assertSame([$student, $twin, $this->campus], [$makeup[0]['student_id'], $makeup[0]['home_campus_id'], $makeup[0]['campus_id']]);
    }

    public function test_a_leave_is_replaced_by_any_lesson_the_leave_rules_added_for_it(): void
    {
        $course = $this->weekly($this->student(), $this->teacher(), 1, '16:00', self::MATH);
        $leave = $this->leave($course);
        $this->assertCount(1, $this->needs('makeup'));
        $tail = $this->lesson($course, '2026-08-03', '16:00', '18:00', 'scheduled');
        $notes = [
            'auto-extended-after-leave:ld=2026-06-05:ls='.$leave => 0,
            'auto-extended-after-leave:ld=2026-06-05:ls='.$leave.':succ=9:n=2' => 0,
            'auto-extended-after-leave:ld=2026-06-05' => 0, // written before lessons were named in the note
            'auto-extended-after-leave' => 0,
            'auto-extended-after-leave:ld=2026-05-29' => 1,
            'auto-extended-after-leave:ld=2026-06-05:ls='.$leave.'0' => 1,
        ];
        foreach ($notes as $note => $open) {
            foreach (['scheduled' => $open, 'attended' => $open, 'cancelled' => 1] as $status => $expected) {
                DB::table('ClassSession')->where('id', $tail)->update(['Note' => $note, 'Status' => $status]);
                $this->assertCount($expected, $this->needs('makeup'), "$note / $status");
            }
        }
    }

    public function test_a_makeup_is_only_offered_to_a_student_who_still_comes(): void
    {
        $course = $this->course($this->student(), $this->teacher(), self::MATH);
        $this->leave($course, '2026-04-20');
        $this->assertSame([], $this->needs('makeup'), 'seven weeks without a lesson');
        $this->lesson($course, '2026-05-25', '16:00', '18:00', 'attended');
        $this->assertCount(1, $this->needs('makeup'));
    }

    public function test_a_makeup_belongs_to_the_campus_that_teaches_the_course_and_to_a_running_course(): void
    {
        $student = $this->student();
        $this->weekly($student, $this->teacher(), 5, '16:00', self::ENGLISH);
        $course = $this->course($student, $this->teacher(), self::MATH);
        $this->leave($course);
        $this->assertCount(1, $this->needs('makeup'));
        DB::table('StudentClass')->where('ID', $course)->update(['teaching_campus_id' => $this->campus()]);
        $this->assertSame([], $this->needs('makeup'));
        DB::table('StudentClass')->where('ID', $course)->update(['teaching_campus_id' => null, 'Stop' => 1]);
        $this->assertSame([], $this->needs('makeup'));
    }

    public function test_a_leave_case_decides_whether_a_makeup_is_open(): void
    {
        $leave = $this->leave($this->weekly($this->student(), $this->teacher(), 1, '16:00', self::MATH));
        $this->assertCount(1, $this->needs('makeup'), 'a plain leave without a case waits for a makeup');
        $expected = ['teacher_confirmed' => 1, 'escalated' => 1, 'teacher_pending' => 0, 'parent_choosing' => 0, 'confirmed' => 0, 'waived' => 0, 'rejected' => 0, 'closed' => 0];
        foreach ($expected as $status => $open) {
            $this->leaveCase($leave, $status);
            $this->assertCount($open, $this->needs('makeup'), $status);
        }
    }

    public function test_a_requested_leave_or_a_monthly_course_needs_an_open_case(): void
    {
        $course = $this->weekly($this->student(), $this->teacher(), 1, '16:00', self::MATH);
        $leave = $this->leave($course);
        DB::table('ClassSession')->where('id', $leave)->update(['Status' => 'leave_requested']);
        $this->assertSame([], $this->needs('makeup'), 'only asked for');
        $this->leaveCase($leave, 'teacher_confirmed');
        $this->assertCount(1, $this->needs('makeup'));

        DB::table('ClassSession')->where('id', $leave)->update(['Status' => 'leave']);
        DB::table('exception_workflows')->delete();
        DB::table('StudentClass')->where('ID', $course)->update(['ScheduleMode' => 'date']);
        $this->assertSame([], $this->needs('makeup'), 'a monthly course does not bill the missed lesson');
        $this->leaveCase($leave, 'teacher_confirmed');
        $this->assertCount(1, $this->needs('makeup'));
    }

    public function test_a_makeup_names_the_day_it_must_not_fall_on(): void
    {
        $this->leave($this->weekly($this->student(), $this->teacher(), 1, '16:00', self::MATH), '2026-06-11');
        $this->assertSame(['2026-06-11'], array_column($this->needs('makeup'), 'not_date'));
    }

    public function test_lessons_left_on_an_unpaid_contract_are_not_called_owed(): void
    {
        $student = $this->student();
        $this->weekly($student, $this->teacher(), 5, '16:00', self::ENGLISH);
        $course = $this->course($student, $this->teacher(), self::MATH, 'one_on_two', ['Charge' => 20000]);
        $need = $this->needs('unscheduled')[0];
        $this->assertSame('unpaid', $need['income']);
        $this->assertStringNotContainsString('還課', $need['why']);
        $this->assertStringContainsString('沒有入帳', $need['why']);

        $invoice = (int) DB::table('Invoice')->insertGetId(['StudentID' => $student, 'StudentClassID' => $course, 'TotalAmount' => 20000, 'Status' => 'issued', 'IssueDate' => '2026-05-01', 'DueDate' => '2026-05-31']);
        $this->assertSame('unpaid', $this->needs('unscheduled')[0]['income']);
        DB::table('Payment')->insert(['InvoiceID' => $invoice, 'Amount' => 5000, 'PaidAt' => '2026-05-02', 'Method' => 'cash']);
        $this->assertSame('owed', $this->needs('unscheduled')[0]['income'], 'some money came in');
        DB::table('Payment')->delete();
        DB::table('Invoice')->delete();
        DB::table('StudentClass')->where('ID', $course)->update(['Paid' => 1]);
        $this->assertSame('owed', $this->needs('unscheduled')[0]['income']);
    }

    /** @return list<array<string, mixed>> */
    private function needs(string $kind, ?int $student = null): array
    {
        $snapshot = app(SeatFillSnapshotLoader::class)->load($this->campus, self::TODAY);
        $needs = app(SeatFillNeedsLoader::class)->load($this->campus, $snapshot);

        return array_values(array_filter($needs, fn (array $need) => $need['kind'] === $kind && ($student === null || $need['student_id'] === $student)));
    }

    private function trial(int $student): int
    {
        return $this->course($student, $this->teacher(), self::MATH, 'trial', ['trial_target_class_type' => 'one_on_two']);
    }

    private function leave(int $course, string $date = '2026-06-05'): int
    {
        return $this->lesson($course, $date, '16:00', '18:00', 'leave');
    }

    private function leaveCase(int $lesson, string $status): void
    {
        DB::table('exception_workflows')->delete();
        $course = DB::table('StudentClass')->where('ID', DB::table('ClassSession')->where('id', $lesson)->value('StudentClassID'))->first();
        ExceptionWorkflow::query()->forceCreate(['source_key' => 'test-'.$lesson, 'type' => 'student_leave', 'status' => $status, 'campus_id' => $this->campus,
            'class_session_id' => $lesson, 'student_id' => $course->StudentID]);
    }
}
