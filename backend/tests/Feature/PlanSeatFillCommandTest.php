<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\InventedTimetable;
use Tests\TestCase;

/**
 * ABOUTME: Checks the command that prints the nightly call list: read-only, quiet while switched off, plain words.
 * ABOUTME: Also checks that one campus that fails does not cost the others their lists; all data is invented.
 */
class PlanSeatFillCommandTest extends TestCase
{
    use InventedTimetable, RefreshDatabase;

    public function test_command_is_read_only_and_quiet_when_switched_off(): void
    {
        [, , $newcomer] = $this->openMathSeat();
        $written = [];
        DB::listen(function ($query) use (&$written): void {
            if (preg_match('/^\s*\(?\s*(select|show|set)\b/i', $query->sql) !== 1) {
                $written[] = $query->sql;
            }
        });
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--campus' => $this->campus, '--date' => self::TODAY, '--json' => true]));
        $reports = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(1, $reports);
        $this->assertContains($newcomer, array_column($reports[0]['suggestions'], 'student_id'));
        $this->assertSame([], $written);
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--days' => 1, '--json' => true]));
        $this->assertCount(1, json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR)[0]['lesson_days']);
        $this->assertSame(2, Artisan::call('seat-fill:plan', ['--days' => 0]));

        $this->assertSame(2, Artisan::call('seat-fill:plan', ['--date' => '2026-06-01']));
        config(['seat_fill.enabled' => false]);
        $this->assertSame(0, Artisan::call('seat-fill:plan', ['--json' => true]));
        $this->assertSame([], json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_plain_text_names_each_kind_of_income_and_never_calls_an_unpaid_lesson_repayment(): void
    {
        $this->weekly($this->student(), $this->teacher(), 3, '18:00', self::MATH);
        $student = $this->student();
        $this->weekly($student, $this->teacher(), 5, '16:00', self::ENGLISH);
        $course = $this->course($student, $this->teacher(), self::MATH, 'one_on_two', ['Charge' => 20000]);
        $line = function () use ($student): string {
            $this->assertSame(0, Artisan::call('seat-fill:plan'));

            return (string) collect(explode("\n", Artisan::output()))->first(fn (string $text) => str_contains($text, "學生 #$student"));
        };
        $this->assertStringContainsString('（還沒入帳）', $line());
        $this->assertStringNotContainsString('還課', $line());
        DB::table('StudentClass')->where('ID', $course)->update(['Paid' => 1]);
        $this->assertStringContainsString('（還課）', $line());
    }

    public function test_plain_text_says_whom_to_ask_first(): void
    {
        [$teacher, , $newcomer] = $this->openMathSeat();
        $lapsed = $this->student();
        $this->runOut($this->weekly($lapsed, $teacher, 3, '18:00', self::MATH));
        Artisan::call('seat-fill:plan');
        $this->assertStringContainsString("先問學生 #$lapsed 續課，不續再問 學生 #$newcomer", Artisan::output());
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

    public function test_night_run_is_registered_only_when_switched_on(): void
    {
        $registered = function (): bool {
            $schedule = new Schedule('Asia/Taipei');
            $kernel = app(\App\Console\Kernel::class);
            (new \ReflectionMethod($kernel, 'schedule'))->invoke($kernel, $schedule);

            return collect($schedule->events())->contains(fn ($event) => str_contains((string) $event->command, 'seat-fill:plan'));
        };
        $this->assertTrue($registered());
        config(['seat_fill.enabled' => false]);
        $this->assertFalse($registered());
    }
}
