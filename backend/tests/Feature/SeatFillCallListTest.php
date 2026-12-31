<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Services\AdmissionInquiryService;
use App\Services\SeatFill\SeatFillPlanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Checks the nightly call list as a whole: one call per family, the order of calling, and the limit on guard checks.
 * ABOUTME: Also checks that one campus that fails does not cost the others their lists; all data is invented.
 */
class SeatFillCallListTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_two_children_of_one_family_are_not_both_called_on_one_morning(): void
    {
        $this->openMathSeat();
        $this->weekly($this->student(), $this->teacher(), 4, '18:00', self::MATH);
        $children = [$this->student(), $this->student()];
        foreach ($children as $child) {
            $this->weekly($child, $this->teacher(), 5, '18:00', self::ENGLISH);
        }
        $this->onlyLookFor($children);
        $listed = fn (): array => array_values(array_intersect($children, array_column($this->plan()['suggestions'], 'student_id')));
        $phones = function (string $first, string $second) use ($children): void {
            Student::query()->whereKey($children[0])->update(['parent_phone' => $first]);
            Student::query()->whereKey($children[1])->update(['parent_phone' => $second]);
        };

        $phones('0911222333', '0911222334');
        $this->assertCount(2, $listed());
        $phones('0911222333', '0911-222-333 ');
        $this->assertCount(1, $listed());
        $this->assertStringNotContainsString('0911', (string) json_encode($this->plan()));
        $phones('', '');
        $this->assertCount(2, $listed(), 'no number on file says nothing about family');

        // The same parent asks about another child through the public form.
        $phones('0911222333', '0911222334');
        $inquiry = $this->inquiry(['parent_phone_hash' => AdmissionInquiryService::identityHash($this->campus, '0911222333', 'phone')]);
        $people = array_column($this->plan()['suggestions'], 'source_id', 'student_id');
        $this->assertContains($inquiry->id, $people);
        $this->assertArrayNotHasKey($children[0], $people);
        $this->assertArrayHasKey($children[1], $people);
    }

    public function test_a_number_on_file_for_very_many_students_is_no_family(): void
    {
        foreach (['13:00', '15:00', '17:00', '19:00'] as $start) {
            $this->weekly($this->student(), $this->teacher(), 2, $start, self::MATH);
        }
        foreach (range(1, 8) as $ignored) {
            $this->weekly($this->student(), $this->teacher(), 5, '18:00', self::ENGLISH);
        }
        Student::query()->update(['parent_phone' => '0900000000']);
        $this->assertGreaterThan(2, count($this->plan()['suggestions']));
        // Also when only two of them have a turn this morning.
        config(['seat_fill.repeat_days' => 16]);
        $due = [];
        foreach (Student::query()->orderByDesc('id')->limit(8)->pluck('id')->values() as $n => $student) {
            $due[] = $this->withTurnAfter((int) $student, $n < 2 ? 0 : 3);
        }
        $this->assertCount(2, array_intersect(array_slice($due, 0, 2), array_column($this->plan()['suggestions'], 'student_id')));
    }

    public function test_a_family_already_called_for_another_campus_of_the_site_is_not_called_again(): void
    {
        $twin = $this->campus();
        config(['seat_fill.campus_ids' => [$this->campus, $twin], 'perfflags.clash_exempt_campus_pairs' => $this->campus.'-'.$twin]);
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        $this->weekly($this->student($twin), $this->teacher($twin), 4, '18:00', self::MATH, 'one_on_two', $twin);
        $children = [$this->student(), $this->student($twin)];
        $this->weekly($children[0], $this->teacher(), 5, '18:00', self::ENGLISH);
        $this->weekly($children[1], $this->teacher($twin), 5, '18:00', self::ENGLISH, 'one_on_two', $twin);
        $this->onlyLookFor($children);
        $listed = fn (): int => count(array_merge(...array_column(app(SeatFillPlanner::class)->planCampuses([$this->campus, $twin], self::TODAY), 'suggestions')));
        $this->assertSame(2, $listed());
        Student::query()->whereKey($children)->update(['parent_phone' => '0911222333']);
        $this->assertSame(1, $listed());
    }

    public function test_a_refused_seat_is_checked_once_and_cannot_use_up_all_checks(): void
    {
        // Fifteen maths seats in a room without space, and one free seat elsewhere that suits the fewest.
        $room = (int) DB::table('rooms')->insertGetId(['campus_id' => $this->campus, 'name' => 'R1', 'capacity' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([2, 3, 4] as $weekday) {
            foreach (['10:00', '13:00', '15:00', '17:00', '19:00'] as $start) {
                $this->weekly($this->student(), $this->teacher(), $weekday, $start, self::MATH, 'one_on_three', null, $room);
            }
        }
        $this->weekly($elsewhere = $this->student(), $this->teacher(), 2, '18:00', self::ENGLISH, 'one_on_three');
        DB::table('scheduling_notes')->insert(['campus_id' => $this->campus, 'student_id' => $elsewhere, 'kind' => 'fixed']);
        foreach (range(1, 14) as $ignored) {
            $this->tried($this->student(), '2026-06-05');
        }
        config(['seat_fill.max_checks' => 40]);
        $report = $this->plan();
        $this->assertNotEmpty($report['suggestions']);
        $this->assertSame(['room_capacity' => 15], $report['refused_by']);
        $this->assertSame($report['checked'], $report['refused'] + count($report['suggestions']));

        config(['seat_fill.max_checks' => 3]);
        $this->assertSame([3, 3, []], array_values(array_intersect_key($this->plan(), ['checked' => 0, 'refused' => 0, 'suggestions' => 0])));
    }

    public function test_the_better_match_is_called_and_of_two_trials_on_one_day_too(): void
    {
        // Two free maths evenings and one place on the list: the student who comes at that hour anyway goes first.
        config(['seat_fill.suggestions_per_day' => 1, 'seat_fill.repeat_days' => 0]);
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 2, '18:00', self::MATH);
        [$far, $near] = [$this->student(), $this->student()];
        foreach ([[$far, '10:00'], [$near, '18:00']] as [$student, $start]) {
            foreach ([4, 5] as $weekday) {
                $this->weekly($student, $this->teacher(), $weekday, $start, self::ENGLISH);
            }
        }
        $this->onlyLookFor([$far, $near]);
        $first = fn (): ?int => app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1)['suggestions'][0]['student_id'] ?? null;
        $this->assertSame($near, $first());
        foreach ([$far, $near] as $student) {
            $this->tried($student, '2026-06-05');
        }
        $this->assertSame($near, $first());
        $this->tried($far, '2026-06-06');
        $this->assertSame($far, $first(), 'the later trial goes first, however well the other suits');
    }

    public function test_the_latest_trial_goes_first_whichever_seat_it_fits_and_however_many_suit_better(): void
    {
        config(['seat_fill.suggestions_per_day' => 1]);
        foreach (['14:00', '18:00'] as $start) {
            $this->weekly($this->student(), $this->teacher(), 2, $start, self::MATH);
        }
        $latest = $this->student();
        $students = [$latest];
        $this->tried($latest, '2026-06-06');
        DB::table('scheduling_notes')->insert(['campus_id' => $this->campus, 'student_id' => $latest, 'kind' => 'unavailable', 'weekday' => 2, 'start_time' => '17:00', 'end_time' => '21:00']);
        foreach (range(1, 6) as $ignored) {
            $this->tried($students[] = $student = $this->student(), '2026-06-05');
            foreach ([4, 5] as $weekday) {
                $this->weekly($student, $this->teacher(), $weekday, '18:00', self::ENGLISH);
                $this->weekly($student, $this->teacher(), $weekday, '14:00', self::ENGLISH);
            }
        }
        $this->onlyLookFor($students);
        $first = fn (): array => array_intersect_key(app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1)['suggestions'][0], ['student_id' => 0, 'start_time' => 0]);
        $this->assertEquals(['student_id' => $latest, 'start_time' => '14:00'], $first());
    }

    public function test_the_best_pair_of_the_evening_is_called_before_a_weaker_one_on_an_earlier_seat(): void
    {
        config(['seat_fill.suggestions_per_day' => 1]);
        foreach (['14:00', '18:00'] as $start) {
            $this->weekly($this->student(), $this->teacher(), 2, $start, self::MATH);
        }
        $student = $this->student();
        $this->weekly($student, $this->teacher(), 5, '18:00', self::ENGLISH);
        $this->onlyLookFor([$student]);
        $this->assertSame(['18:00'], array_column(app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1)['suggestions'], 'start_time'));
    }

    public function test_a_seat_keeps_only_a_few_trial_students_in_reserve(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        foreach (range(1, 7) as $n) {
            $busy = $this->student();
            $this->tried($busy, '2026-06-05');
            // The calendar knows a lesson of the student that the snapshot does not, so each is refused on the student's own account.
            DB::table('schedules')->insert(['student_id' => $busy, 'teacher_id' => $this->teacher(), 'branch_id' => $this->campus, 'day_of_week' => 3, 'schedule_date' => '2026-06-10',
                'start_time' => '18:00', 'end_time' => '20:00', 'class_type' => 'one_on_one', 'status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
        }
        $report = $this->plan();
        $this->assertSame([5, ['student_overlap' => 5]], [$report['checked'], $report['refused_by']]);
    }

    public function test_kinds_of_need_take_turns(): void
    {
        foreach (['13:00', '15:00', '17:00', '19:00'] as $start) {
            foreach (range(1, 2) as $ignored) {
                $this->weekly($this->student(null, 9), $this->teacher(), 2, $start, self::MATH, 'one_on_three');
            }
        }
        foreach (range(1, 6) as $ignored) {
            $this->weekly($this->student(null, 9), $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');
        }
        $owed = $this->student(null, 9);
        $this->weekly($owed, $this->teacher(), 6, '18:00', self::MATH, 'one_on_one');
        $this->lesson($this->course($owed, $this->teacher(), self::MATH, 'one_on_three', ['ScheduleMode' => 'count']), '2026-06-04', '10:00', '12:00', 'leave');
        $kinds = array_column(app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, [], 1)['suggestions'], 'kind');
        $this->assertSame(['add_subject', 'makeup', 'add_subject', 'add_subject', 'add_subject'], $kinds);
    }

    public function test_of_two_students_who_may_renew_the_one_not_called_yet_is_asked(): void
    {
        $teacher = $this->teacher();
        $this->weekly($this->student(), $teacher, 3, '18:00', self::MATH, 'one_on_three');
        [$called, $other] = [$this->student(), $this->student()];
        foreach ([$called, $other] as $student) {
            $this->runOut($this->weekly($student, $teacher, 3, '18:00', self::MATH, 'one_on_three'));
        }
        $newcomer = $this->student();
        $this->weekly($newcomer, $this->teacher(), 5, '18:00', self::ENGLISH, 'one_on_three');
        $this->onlyLookFor([$newcomer, $called, $other]);
        $asked = fn (array $earlier): ?int => collect(app(SeatFillPlanner::class)->plan($this->campus, self::TODAY, $earlier)['suggestions'])->firstWhere('student_id', $newcomer)['ask_first_student_id'] ?? null;
        $this->assertSame($called, $asked([]));
        $earlier = ['student_id' => $called, 'source_id' => null, 'ask_first_student_id' => null, 'start_time' => '08:00', 'end_time' => '09:00', 'weekday' => 7, 'teacher_id' => 0, 'room_id' => null];
        $this->assertSame($other, $asked([$earlier]));
    }

    public function test_one_campus_that_fails_does_not_cost_the_others_their_lists(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $broken = $this->campus();
        config(['seat_fill.campus_ids' => [$broken, $this->campus]]);
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($broken): void {
            if (str_contains($sql, 'trial_holds') && in_array($broken, $bindings, true)) {
                throw new \RuntimeException('測試學生 0911222333');
            }
        });
        $logged = [];
        Log::listen(function ($entry) use (&$logged): void {
            $logged[] = $entry->message.json_encode($entry->context, JSON_UNESCAPED_UNICODE);
        });

        $this->assertSame(1, Artisan::call('seat-fill:plan', ['--json' => true]));
        [$first, $second] = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([$broken, true, []], [$first['campus_id'], $first['failed'], $first['suggestions']]);
        $this->assertFalse($second['failed']);
        $this->assertContains($newcomer, array_column($second['suggestions'], 'student_id'));
        $this->assertCount(1, $logged);
        $this->assertStringContainsString((string) $broken, $logged[0]);
        $this->assertStringContainsString('RuntimeException', $logged[0]);
        $this->assertStringNotContainsString('0911222333', $logged[0].json_encode($first, JSON_UNESCAPED_UNICODE), 'an error text may quote personal data');

        $this->assertSame(1, Artisan::call('seat-fill:plan'));
        $text = Artisan::output();
        $this->assertStringContainsString("分校 {$broken}：這次沒有排出名單", $text);
        $this->assertStringContainsString("學生 #$newcomer", $text);
    }

    /** @param list<int> $students everybody else is marked as fixed, so only these can be on the list */
    private function onlyLookFor(array $students): void
    {
        foreach (Student::query()->whereKeyNot($students)->get(['id', 'CampusID']) as $other) {
            DB::table('scheduling_notes')->insert(['campus_id' => $other->CampusID, 'student_id' => $other->id, 'kind' => 'fixed']);
        }
    }

    private function tried(int $student, string $date): void
    {
        $this->lesson($this->course($student, $this->teacher(), self::MATH, 'trial', ['trial_target_class_type' => 'one_on_two']), $date, '08:00', '09:00', 'attended');
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return app(SeatFillPlanner::class)->plan($this->campus, self::TODAY);
    }
}
