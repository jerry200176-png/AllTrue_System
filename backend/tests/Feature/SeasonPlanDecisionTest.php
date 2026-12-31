<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\SeasonPlan\SeasonPlanSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSeasonPlan;
use Tests\TestCase;

/** 寒假加課: what the director decided, what the parent answered, and whether the suggestions really add lessons. */
final class SeasonPlanDecisionTest extends TestCase
{
    use BuildsSeasonPlan;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootSeasonPlan();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_decision_is_kept_and_can_be_undone_and_books_and_sends_nothing(): void
    {
        $course = $this->makeStuckCourse();
        $before = $this->rows();

        $this->decide($course, 'approved')->assertOk()->assertExactJson(['decision' => 'approved', 'parent_answer' => null]);
        $this->decide($course, 'approved', 'yes')->assertOk()->assertExactJson(['decision' => 'approved', 'parent_answer' => 'yes']);
        $this->plan()->assertJsonPath('items.0.decision', 'approved')->assertJsonPath('items.0.parent_answer', 'yes')
            ->assertJsonPath('counts.approved', 1)->assertJsonPath('counts.skipped', 0);
        $this->assertDatabaseHas('season_plan_decisions', ['student_id' => $course->StudentID, 'season_key' => 'winter-2027', 'decided_by' => $this->director->id]);

        $this->decide($course, 'skipped')->assertOk();
        $this->plan()->assertJsonPath('items.0.decision', 'skipped')->assertJsonPath('counts.approved', 0)->assertJsonPath('counts.skipped', 1);
        $this->decide($course, null)->assertOk()->assertExactJson(['decision' => null, 'parent_answer' => null]);
        $this->plan()->assertJsonPath('items.0.decision', null);
        $this->assertDatabaseCount('season_plan_decisions', 1);
        $this->assertSame($before, $this->rows(), 'no lesson, contract or message was made');
    }

    public function test_who_and_what_is_refused(): void
    {
        $course = $this->makeStuckCourse();
        $quiet = $this->makeCourse($this->makeStudent()); // no reason, so not on the list
        $other = $this->makeCampus();
        $far = $this->makeCourse($this->makeStudent(9, $other));
        config(['season_plan.campus_ids' => "{$this->campus},{$other}"]);

        foreach ([$this->teacher, $this->makeStaff('D', $other), $this->makeStaff('D', null)] as $user) {
            $this->decide($course, 'approved', null, [], $user)->assertForbidden();
            $this->as($user)->getJson('/api/v1/season-plan/result?branch_id=' . $this->campus)->assertForbidden();
        }
        $this->decide($quiet, 'approved')->assertNotFound();
        $this->decide($far, 'approved')->assertNotFound();
        $this->decide($course, 'approved', null, ['student_id' => $quiet->StudentID])->assertNotFound();
        $this->decide($course, 'approved', null, ['season_key' => 'winter-2020'])->assertUnprocessable();
        $this->decide($course, 'maybe')->assertUnprocessable();
        $this->decide($course, 'approved', 'perhaps')->assertUnprocessable();
        config(['season_plan.holdout_percent' => 100]);
        $this->decide($course, 'approved')->assertNotFound(); // held back: same answer as "not on the list"
        config(['season_plan.campus_ids' => '']);
        $this->decide($course, 'approved')->assertNotFound();
        $this->as($this->director)->getJson('/api/v1/season-plan/result?branch_id=' . $this->campus)->assertNotFound();
        $this->assertDatabaseCount('season_plan_decisions', 0);
    }

    public function test_approved_dates_do_not_move_and_a_skipped_student_gives_the_seat_back(): void
    {
        // One teacher hour left in the whole season, two students. The first in order gets it.
        $busy = $this->makeCourse($this->makeStudent(), [], '數學', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($busy, $day->toDateString(), '09:00', $day->toDateString() === '2027-01-27' ? '20:00' : '21:30');
        }
        $first = $this->makeStuckCourse();
        $second = $this->makeStuckCourse();
        $slots = fn () => array_column($this->plan()->assertOk()->json('items'), 'slots', 'course_id');
        $only = [['date' => '2027-01-27', 'start_time' => '20:00', 'end_time' => '21:30', 'shared' => false]];
        $this->assertSame([$first->ID => $only], $slots());

        $this->decide($first, 'skipped')->assertOk();
        $this->assertSame([$first->ID => [], $second->ID => $only], $slots(), 'the seat goes on; the skipped student stays visible to undo');
        $this->plan()->assertJsonPath('items.0.message', '');
        $this->decide($second, 'approved')->assertOk();
        $this->decide($first, null)->assertOk();
        $this->assertSame([$second->ID => $only], $slots(), 'the approved date is not given away again');

        // The reason is gone and the lesson is booked: the approved student and date stay on the list.
        DB::table('LearningRecord')->where('StudentClassID', $second->ID)->update(['VoidedAt' => now()]);
        $this->makeLesson($second, '2027-01-27', '20:00', '21:30');
        $item = array_column($this->plan()->json('items'), null, 'course_id')[$second->ID];
        $this->assertSame($only, $item['slots']);
        $this->assertSame([], $item['reasons']);

        DB::table('ClassSession')->where('StudentClassID', $second->ID)->update(['Status' => 'attended']);
        Carbon::setTestNow(Carbon::parse('2027-02-03 10:00:00', 'Asia/Taipei'));
        $this->assertSame($only, $slots()[$second->ID], 'still visible when no open day is left');
    }

    public function test_an_approved_date_that_someone_else_took_is_dropped(): void
    {
        $course = $this->makeStuckCourse();
        $this->decide($course, 'approved')->assertOk();
        $slots = $this->plan()->json('items.0.slots');
        $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $slots[1]['date'], '09:00', '21:30');
        unset($slots[1]);
        $this->assertSame(array_values($slots), $this->plan()->json('items.0.slots'));

        // All approved dates are gone: new ones are offered, and the next answer keeps those.
        foreach ($slots as $slot) {
            $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $slot['date'], '09:00', '21:30');
        }
        $new = $this->plan()->json('items.0.slots');
        $this->assertNotSame([], $new);
        $this->decide($course, 'approved', 'yes')->assertOk();
        $this->assertSame(array_column($new, 'date'), array_column(json_decode((string) DB::table('season_plan_decisions')->value('slots'), true), 'date'));
    }

    public function test_a_renewed_contract_keeps_the_decision(): void
    {
        $old = $this->makeStuckCourse();
        $this->decide($old, 'approved', 'yes')->assertOk();
        DB::table('StudentClass')->where('ID', $old->ID)->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $new = $this->makeCourse(Student::findOrFail($old->StudentID), [], '數學', false);

        $this->plan()->assertJsonPath('items.0.course_id', $new->ID)->assertJsonPath('items.0.decision', 'approved')->assertJsonPath('items.0.parent_answer', 'yes');
        $this->decide($new, 'approved', 'no')->assertOk();
        $this->assertDatabaseCount('season_plan_decisions', 1);
    }

    public function test_the_result_compares_lessons_held_in_the_season_between_the_two_groups(): void
    {
        config(['season_plan.holdout_percent' => 50]);
        $groups = [true => [], false => []];
        while (count($groups[true]) < 2 || count($groups[false]) < 2) {
            $course = $this->makeStuckCourse();
            $groups[SeasonPlanSettings::heldBack((int) $course->StudentID)][] = $course;
        }
        $quiet = $this->makeCourse($this->makeStudent());
        $suggested = $groups[false][0];
        foreach (['2027-01-21', '2027-01-26', '2027-02-10'] as $date) {
            $this->makeLesson($suggested, $date, '18:00', '19:30', 'attended');
        }
        $this->makeLesson($suggested, '2027-01-28', '18:00', '19:30', 'leave');
        $this->makeLesson($suggested, '2027-02-11', '18:00', '19:30', 'attended');
        $this->makeLesson($groups[true][0], '2027-01-26', '18:00', '19:30', 'attended');
        $this->makeLesson($quiet, '2027-01-26', '18:00', '19:30', 'attended');
        // During the season: a new stuck point must not pull a student into a group, a contract that ended must not drop one out.
        Carbon::setTestNow(Carbon::parse('2027-02-20 10:00:00', 'Asia/Taipei'));
        $this->makeRecord($quiet, '2027-01-27', ['StuckPoints' => '範例卡點']);
        DB::table('StudentClass')->where('ID', $groups[true][1]->ID)->update(['Stop' => 1]);

        [$s, $h] = [count($groups[false]), count($groups[true])];
        $this->as($this->director)->getJson('/api/v1/season-plan/result?branch_id=' . $this->campus)->assertOk()->assertExactJson([
            'season_key' => 'winter-2027', 'suggested' => ['students' => $s, 'lessons' => 3], 'held_back' => ['students' => $h, 'lessons' => 1],
            'extra_lessons_per_100' => round((3 / $s - 1 / $h) * 100, 1),
            'long_window' => ['from' => '2027-01-21', 'to' => '2027-02-19', 'suggested' => ['students' => $s, 'lessons' => 4],
                'held_back' => ['students' => $h, 'lessons' => 1], 'extra_lessons_per_100' => round((4 / $s - 1 / $h) * 100, 1)],
        ]);
        config(['season_plan.holdout_percent' => 0]);
        $this->getJson('/api/v1/season-plan/result?branch_id=' . $this->campus)->assertOk()->assertJsonPath('extra_lessons_per_100', null);
    }

    public function test_a_lesson_pulled_forward_is_extra_in_the_season_but_not_in_the_long_window(): void
    {
        config(['season_plan.holdout_percent' => 50]);
        $courses = [];
        while (count($courses) < 2) {
            $course = $this->makeStuckCourse();
            $courses[SeasonPlanSettings::heldBack((int) $course->StudentID) ? 'held' : 'suggested'] ??= $course;
            if (!in_array($course, $courses, true)) {
                DB::table('LearningRecord')->where('StudentClassID', $course->ID)->delete();
            }
        }
        // Both students bought two lessons. The suggested one takes the last of them in the break instead of in March.
        foreach (['suggested' => ['2027-01-26', '2027-02-20'], 'held' => ['2027-02-20', '2027-04-07']] as $who => $dates) {
            foreach ($dates as $date) {
                $this->makeLesson($courses[$who], $date, '18:00', '19:30', 'attended');
            }
        }
        $this->makeLesson($courses['held'], '2027-04-08', '18:00', '19:30', 'attended'); // after the eight weeks
        Carbon::setTestNow(Carbon::parse('2027-05-01 10:00:00', 'Asia/Taipei'));

        $body = $this->as($this->director)->getJson('/api/v1/season-plan/result?branch_id=' . $this->campus)->assertOk()->json();
        $this->assertSame(['students' => 1, 'lessons' => 1], $body['suggested']);
        $this->assertSame(['students' => 1, 'lessons' => 0], $body['held_back']);
        $this->assertEquals(100, $body['extra_lessons_per_100']);
        $this->assertSame('2027-04-07', $body['long_window']['to']);
        $this->assertSame(['students' => 1, 'lessons' => 2], $body['long_window']['suggested']);
        $this->assertSame(['students' => 1, 'lessons' => 2], $body['long_window']['held_back']);
        $this->assertEquals(0, $body['long_window']['extra_lessons_per_100']);
    }

    private function decide(StudentClass $course, ?string $decision, ?string $answer = null, array $with = [], ?User $user = null)
    {
        return $this->as($user ?? $this->director)->putJson('/api/v1/season-plan/decision', $with + [
            'branch_id' => $this->campus, 'season_key' => 'winter-2027', 'student_id' => $course->StudentID, 'course_id' => $course->ID,
            'decision' => $decision, 'parent_answer' => $answer,
        ]);
    }

    /** Row counts of everything a decision must not touch. */
    private function rows(): array
    {
        $tables = array_diff(array_map(fn ($t) => $t['name'], \Illuminate\Support\Facades\Schema::getTables(DB::getDatabaseName())),
            ['season_plan_decisions', 'AuthToken', 'auth_tokens', 'cache', 'cache_locks', 'sessions']);

        return array_combine($tables, array_map(fn ($t) => DB::table($t)->count(), $tables));
    }
}
