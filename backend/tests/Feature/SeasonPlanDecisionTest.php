<?php

namespace Tests\Feature;

use App\Models\SeasonPlanDecision;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\SeasonPlan\SeasonPlanService;
use App\Services\SeasonPlan\SeasonPlanSettings;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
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

        $item = $this->plan()->json('items.0');
        $this->assertCount(4, $item['slots']);
        $answer = fn (?string $decision, ?string $parent) => ['decision' => $decision, 'parent_answer' => $parent, 'slots' => $item['slots'], 'message' => $item['message']];
        $this->decide($course, 'approved')->assertOk()->assertExactJson($answer('approved', null));
        $this->decide($course, 'approved', 'yes')->assertOk()->assertExactJson($answer('approved', 'yes'));
        $this->plan()->assertJsonPath('items.0.decision', 'approved')->assertJsonPath('items.0.parent_answer', 'yes')
            ->assertJsonPath('counts.approved', 1)->assertJsonPath('counts.skipped', 0);
        $this->assertDatabaseHas('season_plan_decisions', ['student_id' => $course->StudentID, 'season_key' => 'winter-2027', 'decided_by' => $this->director->id]);

        $this->decide($course, 'skipped')->assertOk();
        $this->plan()->assertJsonPath('items.0.decision', 'skipped')->assertJsonPath('counts.approved', 0)->assertJsonPath('counts.skipped', 1);
        $this->decide($course, null)->assertOk()->assertExactJson($answer(null, null));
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
        foreach ([null, [], 'x', [['date' => '2027-01-26']], [['date' => '1/26', 'start_time' => '9', 'end_time' => '10', 'shared' => false]]] as $slots) {
            $this->decide($course, 'approved', null, ['slots' => $slots])->assertUnprocessable();
        }
        $this->as($this->director)->putJson('/api/v1/season-plan/decision', ['branch_id' => $this->campus, 'season_key' => 'winter-2027',
            'student_id' => $course->StudentID, 'course_id' => $course->ID, 'decision' => 'approved', 'parent_answer' => null])->assertUnprocessable()->assertJsonValidationErrors('slots');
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
        $only = [['date' => '2027-01-27', 'start_time' => '20:00', 'end_time' => '21:30', 'shared' => false, 'booked' => false]];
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
        $only[0]['booked'] = true;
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

        // All approved dates are gone: nothing the director never saw takes their place. The parent's answer can still be noted; undoing offers new dates.
        foreach ($slots as $slot) {
            $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $slot['date'], '09:00', '21:30');
        }
        $this->plan()->assertJsonPath('items.0.slots', [])->assertJsonPath('items.0.message', '')->assertJsonPath('items.0.decision', 'approved');
        $this->decide($course, 'approved', 'no', ['slots' => []])->assertOk()->assertExactJson(['decision' => 'approved', 'parent_answer' => 'no', 'slots' => [], 'message' => '']);
        $new = $this->decide($course, null)->assertOk()->json('slots');
        $this->assertNotSame([], $new);
        $this->assertSame($new, $this->plan()->json('items.0.slots'));
    }

    public function test_an_approval_stores_the_dates_the_director_saw_or_nothing(): void
    {
        $course = $this->makeStuckCourse();
        $seen = $this->plan()->json('items.0.slots');
        // The list changes behind the open page: a lesson next to the teacher's day makes other hours the best ones.
        $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $seen[1]['date'], '09:00', '10:30');
        $this->assertNotSame($seen, $this->plan()->json('items.0.slots'));
        $this->decide($course, 'approved', null, ['slots' => $seen])->assertOk()->assertJsonPath('slots', $seen);
        $this->assertSame($seen, $this->plan()->json('items.0.slots'));
        $this->assertStringContainsString($seen[1]['start_time'] . '–' . $seen[1]['end_time'], $this->plan()->json('items.0.message'));
        $this->decide($course, null)->assertOk();

        // One of them is taken: nothing is saved, and the answer carries the item as it is now.
        $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $seen[2]['date'], '09:00', '21:30');
        $body = $this->decide($course, 'approved', null, ['slots' => $seen])->assertConflict()->json();
        $this->assertNotSame('', $body['message']);
        $this->assertSame($this->plan()->json('items.0'), $body['item']);
        $this->assertNull($body['item']['decision']);
        $this->assertNotContains($seen[2], $body['item']['slots']);

        // Dates that were never offered do not fit either.
        $ok = $body['item']['slots'][0];
        foreach ([['date' => '2027-02-05'], ['date' => '2027-02-20'], ['date' => '2027-01-04'], ['start_time' => '07:00', 'end_time' => '08:30'], ['end_time' => '21:00']] as $wrong) {
            $this->decide($course, 'approved', null, ['slots' => [$wrong + $ok]])->assertConflict();
        }
        $this->decide($course, 'approved', null, ['slots' => [$ok, $ok]])->assertConflict();
        $this->assertDatabaseMissing('season_plan_decisions', ['decision' => 'approved']);
    }

    public function test_approvals_one_after_another_without_a_reload_keep_the_dates_on_the_page(): void
    {
        $courses = array_map(fn () => $this->makeStuckCourse(), range(1, 6)); // one teacher
        $page = array_column($this->plan()->json('items'), null, 'course_id');
        $this->assertCount(6, $page);
        foreach (array_reverse($courses) as $course) { // not in the order the seats were given out
            $slots = $page[$course->ID]['slots'];
            $this->decide($course, 'approved', null, ['slots' => $slots])->assertOk()->assertJsonPath('slots', $slots)->assertJsonPath('message', $page[$course->ID]['message']);
        }
        $this->assertSame(array_map(fn ($i) => $i['slots'], $page), array_column($this->plan()->json('items'), 'slots', 'course_id'));
    }

    public function test_two_directors_cannot_both_approve_the_last_seat(): void
    {
        [$a, $b] = [$this->makeStuckCourse(), $this->makeStuckCourse()];
        $slots = $this->plan()->json('items.0.slots');
        $this->decide($b, 'approved', null, ['slots' => $slots])->assertOk(); // only suggested to the other student, not approved yet
        $this->decide($a, 'approved', null, ['slots' => $slots])->assertConflict()->assertJsonPath('item.course_id', $a->ID);
    }

    public function test_a_decision_stays_with_its_contract_while_that_contract_runs(): void
    {
        $first = $this->makeStuckCourse();
        $slots = $this->decide($first, 'approved', 'yes')->assertOk()->json('slots');
        $colleague = $this->makeStaff('T', $this->campus);
        $second = $this->makeCourse(Student::findOrFail($first->StudentID), ['TeacherID' => $colleague->id], '數學', false);
        $this->makeLesson($second, '2027-01-04', '18:00', '19:30', 'attended'); // a later lesson with another teacher

        $item = $this->plan()->assertOk()->assertJsonCount(1, 'items')->json('items.0');
        $this->assertSame([$first->ID, $this->teacher->Name, $slots, 'approved'], [$item['course_id'], $item['teacher_name'], $item['slots'], $item['decision']]);
        $this->decide($second, 'skipped')->assertNotFound();
        $this->decide($first, null)->assertOk();
        $this->assertDatabaseCount('season_plan_decisions', 1);

        $this->decide($first, 'approved')->assertOk();
        DB::table('StudentClass')->where('ID', $first->ID)->update(['Stop' => 1, 'closed_reason' => 'completed']);
        $this->plan()->assertJsonPath('items.0.course_id', $second->ID)->assertJsonPath('items.0.teacher_name', $colleague->Name)->assertJsonPath('items.0.decision', 'approved');
        $this->decide($second, 'approved', 'yes')->assertOk();
        $this->assertDatabaseHas('season_plan_decisions', ['student_class_id' => $second->ID, 'parent_answer' => 'yes']);
        $this->assertDatabaseCount('season_plan_decisions', 1);
    }

    public function test_a_decided_student_without_recent_lessons_stays_listed_until_the_contract_or_the_student_stops(): void
    {
        $approved = $this->makeStuckCourse();
        $skipped = $this->makeStuckCourse(7, ['TeacherID' => $this->makeStaff('T', $this->campus)->id]);
        $undone = $this->makeStuckCourse(7, ['TeacherID' => $this->makeStaff('T', $this->campus)->id]);
        $slots = [['date' => '2027-02-02', 'start_time' => '14:00', 'end_time' => '15:30', 'shared' => false, 'booked' => false]];
        $this->decide($approved, 'approved', null, ['slots' => $slots])->assertOk()->assertJsonPath('slots', $slots);
        $this->decide($skipped, 'skipped')->assertOk();
        $this->decide($undone, 'skipped')->assertOk();
        $this->decide($undone, null)->assertOk();

        // No lesson since 12/29: 28 days later nobody is active any more. Another student wants the same teacher.
        Carbon::setTestNow(Carbon::parse('2027-01-27 10:00:00', 'Asia/Taipei'));
        $other = $this->makeStuckCourse();
        $this->makeLesson($other, '2027-01-20', '18:00', '19:30', 'attended');
        for ($day = Carbon::parse('2027-01-28'); $day->lt('2027-02-04'); $day->addDay()) { // only that hour is left
            $this->makeLesson($other, $day->toDateString(), '09:00', $day->toDateString() === '2027-02-02' ? '14:00' : '21:30');
        }
        $this->makeLesson($other, '2027-02-02', '15:30', '21:30');
        $body = $this->plan()->assertOk()->json();
        $items = array_column($body['items'], null, 'course_id');
        $this->assertEqualsCanonicalizing([$approved->ID, $skipped->ID], array_keys($items), 'the approved hour is not given to someone else');
        $this->assertSame([1, 1], [$body['counts']['approved'], $body['counts']['skipped']]);
        $this->assertSame($slots, $items[$approved->ID]['slots']);
        $this->decide($approved, 'approved', 'yes', ['slots' => $slots])->assertOk()->assertJsonPath('slots', $slots);

        DB::table('StudentClass')->where('ID', $approved->ID)->update(['Stop' => 1]);
        DB::table('Student')->where('id', $skipped->StudentID)->update(['enable' => 0]);
        $this->assertSame([$other->ID], array_column($this->plan()->json('items'), 'course_id'));
    }

    public function test_an_approval_at_another_campus_takes_the_teacher(): void
    {
        [$campus, $director, $here, $there, $slots] = $this->oneHourForTwoCampuses();
        $this->assertSame($slots, $this->plan($director, $campus)->assertOk()->json('items.0.slots'));
        $this->decide($here, 'approved')->assertOk();

        $answer = fn (?string $parent = null) => $this->decide($there, 'approved', $parent, ['branch_id' => $campus, 'slots' => $slots], $director);
        $refused = $answer()->assertStatus(409)->assertJsonPath('item', null);
        $this->assertDatabaseCount('season_plan_decisions', 1);
        $page = $this->plan($director, $campus)->assertOk()->assertJsonPath('items', [])->assertJsonPath('counts.approved', 0);
        foreach ([$refused, $page] as $response) {
            $this->assertStringNotContainsString(Student::findOrFail($here->StudentID)->name, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }

        // The parent says no: the hour is free for the other campus, and cannot be taken back after that.
        $this->decide($here, 'approved', 'no', ['slots' => $slots])->assertOk();
        $answer('yes')->assertOk()->assertJsonPath('slots', $slots);
        $this->decide($here, 'approved', 'yes', ['slots' => $slots])->assertStatus(409);
    }

    public function test_an_approval_at_another_campus_takes_the_time_of_the_same_child(): void
    {
        [$campus, $director, $here, $there, $slots] = $this->oneHourForTwoCampuses();
        $english = $this->makeStuckCourse(7, ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '英文');
        $this->decide($english, 'approved', null, ['slots' => $slots])->assertOk();
        $this->assertSame($slots, $this->plan($director, $campus)->json('items.0.slots'), 'another student with another teacher');
        $group = DB::table('student_identity_groups')->insertGetId(['status' => 'active']);
        foreach ([$english->StudentID => $this->campus, $there->StudentID => $campus] as $id => $at) {
            DB::table('student_identity_members')->insert(['identity_group_id' => $group, 'student_id' => $id, 'campus_id' => $at]);
        }
        $this->assertSame([], $this->plan($director, $campus)->json('items'));
    }

    public function test_an_approval_at_another_campus_follows_its_contract(): void
    {
        [$campus, $director, $here, , $slots] = $this->oneHourForTwoCampuses();
        $this->decide($here, 'approved')->assertOk();
        $offered = fn () => $this->plan($director, $campus)->json('items.0.slots');
        $this->assertNull($offered());

        // Renewed with the same teacher: still taken. With another teacher, or stopped: free.
        DB::table('StudentClass')->where('ID', $here->ID)->update(['Stop' => 1]);
        $this->assertSame($slots, $offered());
        $this->makeCourse(Student::findOrFail($here->StudentID), ['ClassType' => 'tutoring'], '數學', false);
        $this->assertSame($slots, $offered(), 'tutoring does not take over the decision');
        $new = $this->makeCourse(Student::findOrFail($here->StudentID), [], '數學', false);
        $this->assertNull($offered());
        DB::table('StudentClass')->where('ID', $new->ID)->update(['TeacherID' => $this->makeStaff('T', $this->campus)->id]);
        $this->assertSame($slots, $offered());

        DB::table('StudentClass')->where('ID', $here->ID)->update(['Stop' => 0]);
        $this->assertNull($offered());
        config(['season_plan.campus_ids' => (string) $campus]);
        $this->assertSame($slots, $offered(), 'the plan is closed there');
        config(['season_plan.campus_ids' => '*']);
        DB::table('Student')->where('id', $here->StudentID)->update(['enable' => 0]);
        $this->assertSame($slots, $offered(), 'the student left');
    }

    public function test_dates_given_back_are_not_taken_again_from_who_got_them(): void
    {
        [$campus, $director, $first, $there, $slots] = $this->oneHourForTwoCampuses();
        $near = $this->makeStuckCourse();
        $this->decide($first, 'approved')->assertOk();
        $this->decide($first, 'approved', 'no')->assertOk()->assertJsonPath('slots', $slots);
        $stored = fn () => SeasonPlanDecision::query()->where('student_class_id', $first->ID)->sole()->slots;
        $no = $stored();

        foreach ([[$near, $this->campus, $this->director], [$there, $campus, $director]] as [$other, $branch, $user]) {
            DB::beginTransaction();
            $this->decide($other, 'approved', null, ['branch_id' => $branch, 'slots' => $slots], $user)->assertOk();
            $this->decide($first, 'approved', 'yes', ['slots' => $slots])->assertStatus(409)->assertJsonPath('item.slots', []);
            $this->assertSame($no, $stored());
            // The page shows no date any more: the answer is noted without the old one.
            $this->decide($first, 'approved', 'yes', ['slots' => []])->assertOk()->assertJsonPath('slots', [])->assertJsonPath('message', '');
            $this->assertSame([], $stored());
            $this->assertSame($slots, array_column($this->plan($user, $branch)->json('items'), 'slots', 'course_id')[$other->ID]);
            DB::rollBack();
        }

        // Nobody took it: the date is back.
        $this->decide($first, 'approved', 'yes', ['slots' => []])->assertOk()->assertJsonPath('slots', $slots);
        $this->assertEquals(array_map(fn ($s) => array_diff_key($s, ['booked' => 1]), $slots), $stored());
    }

    public function test_a_student_gets_one_added_lesson_a_day_also_when_it_is_booked(): void
    {
        $math = $this->makeStuckCourse();
        $english = $this->makeCourse(Student::findOrFail($math->StudentID), ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '英文');
        $this->makeRecord($english, '2026-12-22', ['StuckPoints' => '時態混用']);
        $slots = $this->decide($math, 'approved')->assertOk()->json('slots');
        $this->makeLesson($math, $slots[0]['date'], $slots[0]['start_time'], $slots[0]['end_time']);

        foreach ([null, 'no'] as $answer) { // the parent's no does not take the lesson off the calendar
            $this->decide($math, 'approved', $answer, ['slots' => $slots])->assertOk();
            $offered = array_column($this->plan()->json('items'), 'slots', 'course_id')[$english->ID];
            $this->assertNotSame([], $offered);
            $this->assertNotContains($slots[0]['date'], array_column($offered, 'date'));
            $this->decide($english, 'approved', null, ['slots' => [['start_time' => '09:00', 'end_time' => '10:30'] + $slots[0]]])->assertStatus(409);
        }
    }

    /** Every state of a decision, whatever happened to its date, and every answer the page can send next. */
    public function test_every_change_keeps_the_dates_consistent(): void
    {
        config(['season_plan.active_days' => 56, 'season_plan.seasons.winter-2027.starts_on' => '2027-01-26', 'season_plan.seasons.winter-2027.ends_on' => '2027-01-29',
            'season_plan.seasons.winter-2027.closed_dates' => []]);
        [$campus, , $first, $there, $hour] = $this->oneHourForTwoCampuses();
        $near = $this->makeStuckCourse();
        $english = $this->makeCourse(Student::findOrFail($first->StudentID), ['TeacherID' => $this->makeStaff('T', $this->campus)->id], '英文');
        $this->makeRecord($english, '2026-12-22', ['StuckPoints' => '時態混用']);
        $sameDay = [['start_time' => '09:00', 'end_time' => '10:30'] + $hour[0]];
        $branchOf = fn (StudentClass $c) => $c->ID === $there->ID ? $campus : $this->campus;
        $list = fn (int $branch) => array_column(app(SeasonPlanService::class)->plan($branch)['items'], null, 'course_id');
        $save = function (StudentClass $c, ?string $decision, ?string $answer, array $slots) use ($branchOf): array {
            try {
                return app(SeasonPlanService::class)->decide($branchOf($c), ['student_id' => (int) $c->StudentID, 'course_id' => (int) $c->ID, 'decision' => $decision, 'parent_answer' => $answer,
                    'slots' => $slots], (int) $this->director->id);
            } catch (ValidationException) {
                return [422, []];
            }
        };
        $time = fn (array $s) => [$s['date'], $s['start_time'], $s['end_time']];
        $states = [[null, null], ['skipped', null], ['approved', null], ['approved', 'yes'], ['approved', 'no']];
        $events = [
            'nothing' => fn () => null,
            'booked' => fn () => $this->makeLesson($first, $hour[0]['date'], $hour[0]['start_time'], $hour[0]['end_time']),
            'passed' => fn () => Carbon::setTestNow(Carbon::parse('2027-01-28 10:00:00', 'Asia/Taipei')),
            'a lesson there' => fn () => $this->makeLesson($this->makeCourse($this->makeStudent(), [], '數學', false), $hour[0]['date'], $hour[0]['start_time'], $hour[0]['end_time']),
            'near approved' => fn () => $save($near, 'approved', null, $hour),
            'other campus approved' => fn () => $save($there, 'approved', 'yes', $hour),
            'other subject approved' => fn () => $save($english, 'approved', null, $sameDay),
        ];
        $seen = [];
        foreach ($states as [$decision, $answer]) {
            foreach ($events as $event => $happens) {
                DB::beginTransaction();
                if ($decision !== null) {
                    $this->assertSame(200, $save($first, $decision, $answer, $decision === 'approved' ? $hour : [])[0]);
                }
                $happens();
                foreach ($states as [$next, $reply]) {
                    $shown = $list($this->campus)[$first->ID]['slots'] ?? [];
                    foreach ($next === 'approved' ? array_unique([$shown, $hour, []], SORT_REGULAR) : [[]] as $sent) {
                        $case = json_encode([$decision, $answer, $event, $next, $reply, array_map($time, $sent)]);
                        DB::beginTransaction();
                        $before = SeasonPlanDecision::query()->orderBy('id')->get()->toArray();
                        [$status, $body] = $save($first, $next, $reply, $sent);
                        $seen[$status] = ($seen[$status] ?? 0) + 1;
                        $saved = SeasonPlanDecision::query()->orderBy('id')->get();
                        $page = $list($this->campus) + $list($campus);
                        if ($status !== 200) {
                            $this->assertSame($before, $saved->toArray(), $case);
                            if ($status === 409) {
                                $this->assertEquals($page[$first->ID] ?? null, $body['item'], $case);
                            }
                        } elseif ($next === 'approved') {
                            // What is stored is what is shown, and what the director saw.
                            $stored = array_map($time, $saved->firstWhere('student_class_id', $first->ID)->slots);
                            $this->assertSame($stored, array_map($time, $body['slots']), $case);
                            $this->assertTrue($sent === [] || $stored === array_map($time, $sent), $case);
                            if ($reply !== 'no') {
                                $this->assertSame($stored, array_map($time, $page[$first->ID]['slots']), $case);
                            }
                        } else {
                            $this->assertSame([], $saved->firstWhere('student_class_id', $first->ID)->slots ?? [], $case);
                        }

                        // Per campus: its page, and everything approved anywhere. A one-to-one teacher is with one student, a student has one added lesson a day.
                        $isLive = fn ($d) => $d['decision'] === 'approved' && $d['parent_answer'] !== 'no';
                        $approved = $saved->filter($isLive)->mapWithKeys(fn ($d) => [$d->student_class_id => $d->slots])->all();
                        if ($status !== 200) {
                            unset($approved[$first->ID]); // not touched: its page drops what was taken since
                        }
                        foreach ([$this->campus, $campus] as $branch) {
                            $rows = $approved + array_map(fn ($i) => $i['slots'], array_filter($list($branch), fn ($i) => $i['decision'] === null || $isLive($i)));
                            if ($event === 'booked') {
                                $rows[$first->ID] = $hour; // on the calendar, whatever was decided
                            }
                            $seats = $event === 'a lesson there' ? [$time($hour[0])] : [];
                            foreach (array_diff_key($rows, [$english->ID => 1]) as $slots) {
                                array_push($seats, ...array_map($time, $slots));
                            }
                            $this->assertLessThanOrEqual(1, count($seats), "$case: one teacher, two students");
                            if ($event === 'booked' && $saved->firstWhere('student_class_id', $first->ID)?->decision !== 'approved') {
                                unset($rows[$first->ID]); // without an approval it is a lesson like any other, not an added one
                            }
                            $days = array_column(array_merge($rows[$first->ID] ?? [], $rows[$english->ID] ?? []), 'date');
                            $this->assertSame(array_unique($days), $days, "$case: one student, two added lessons a day");
                        }
                        DB::rollBack();
                    }
                }
                DB::rollBack();
                Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'Asia/Taipei'));
            }
        }
        $this->assertEqualsCanonicalizing([200, 409, 422], array_keys($seen), 'each kind of answer is covered');
    }

    /** One teacher at two campuses with one hour left in the season. @return array{int,User,StudentClass,StudentClass,list<array<string,mixed>>} */
    private function oneHourForTwoCampuses(): array
    {
        $campus = $this->makeCampus();
        config(['season_plan.campus_ids' => "{$this->campus},$campus"]);
        $busy = $this->makeCourse($this->makeStudent(), [], '數學', false);
        for ($day = Carbon::parse('2027-01-21'); $day->lt('2027-02-04'); $day->addDay()) {
            $this->makeLesson($busy, $day->toDateString(), '09:00', $day->toDateString() === '2027-01-27' ? '20:00' : '21:30');
        }
        $here = $this->makeStuckCourse();
        $there = $this->makeCourse($this->makeStudent(7, $campus));
        $this->makeRecord($there, '2026-12-22', ['StuckPoints' => '通分時分母直接相加']);

        return [$campus, $this->makeStaff('D', $campus), $here, $there, $this->plan()->assertOk()->json('items.0.slots')];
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

    public function test_the_summary_counts_the_rows_of_the_page_and_is_kept_until_a_decision(): void
    {
        $courses = array_map(fn () => $this->makeStuckCourse(7, ['TeacherID' => $this->makeStaff('T', $this->campus)->id]), range(1, 4));
        $this->makeCourse($this->makeStudent(), ['week' => 5, 'time' => '18:00:00', 'TeacherID' => $this->makeStaff('T', $this->campus)->id]); // only a closed day
        $url = '/api/v1/season-plan?summary=1&branch_id=' . $this->campus;
        $summary = fn () => $this->as($this->director)->getJson($url)->assertOk()->json();
        $written = [];
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$written) {
            if (str_contains($e->key, 'season-plan')) {
                $written[] = [$e->key, $e->value, $e->seconds];
            }
        });

        config(['season_plan.campus_ids' => '']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $off = $summary();
        $this->assertSame([false, ['open' => 0, 'closure_only' => 0, 'approved' => 0, 'skipped' => 0], 'winter-2027'], [$off['enabled'], $off['counts'], $off['season']['key']]);
        $this->assertSame([], preg_grep('/StudentClass|season_plan|ClassSession/', array_column(DB::getQueryLog(), 'query')));
        $this->assertSame([], $written);

        config(['season_plan.campus_ids' => (string) $this->campus]);
        $first = $summary();
        $this->assertSame(['enabled', 'season', 'counts'], array_keys($first));
        $this->assertSame(['open' => 4, 'closure_only' => 1, 'approved' => 0, 'skipped' => 0], $first['counts']);
        $this->assertSame([['season-plan:summary:winter-2027:' . $this->campus, $first['counts'], 600]], $written, 'numbers only, for ten minutes');
        DB::flushQueryLog();
        $this->assertSame($first, $summary());
        $this->assertSame([], preg_grep('/StudentClass|season_plan|ClassSession/', array_column(DB::getQueryLog(), 'query')));
        DB::disableQueryLog();

        $this->decide($courses[0], 'approved')->assertOk();
        $this->decide($courses[1], 'approved', 'no')->assertOk();
        $this->assertSame(['open' => 2, 'closure_only' => 1, 'approved' => 2, 'skipped' => 0], $summary()['counts']);
        $this->decide($courses[2], 'skipped')->assertOk();
        $counts = $summary()['counts'];
        $page = collect($this->plan()->json('items'));
        $this->assertSame(['open' => $page->where('decision', null)->where('only_closure', false)->count(), 'closure_only' => $page->where('decision', null)->where('only_closure', true)->count(),
            'approved' => $page->where('decision', 'approved')->count(), 'skipped' => $page->where('decision', 'skipped')->count()], $counts);
        $this->assertSame(['open' => 1, 'closure_only' => 1, 'approved' => 2, 'skipped' => 1], $counts);
        $this->as($this->teacher)->getJson($url)->assertForbidden();
    }

    public function test_the_result_compares_lessons_held_in_the_season_between_the_two_groups(): void
    {
        config(['season_plan.holdout_percent' => 50]);
        $groups = [true => [], false => []];
        while (count($groups[true]) < 2 || count($groups[false]) < 2) {
            $course = $this->makeStuckCourse();
            $groups[SeasonPlanSettings::heldBack((int) $course->StudentID)][] = $course;
        }
        $quiet = $this->makeCourse($this->makeStudent()); // no reason, but active: in a group like everyone else
        $dormant = $this->makeCourse($this->makeStudent(), [], '數學', false);
        $this->makeLesson($dormant, '2026-11-10', '18:00', '19:30', 'attended');
        $suggested = $groups[false][0];
        foreach (['2027-01-21', '2027-01-26', '2027-02-10'] as $date) {
            $this->makeLesson($suggested, $date, '18:00', '19:30', 'attended');
        }
        $this->makeLesson($suggested, '2027-01-28', '18:00', '19:30', 'leave');
        $this->makeLesson($suggested, '2027-02-11', '18:00', '19:30', 'attended');
        $this->makeLesson($groups[true][0], '2027-01-26', '18:00', '19:30', 'attended');
        $this->makeLesson($dormant, '2027-01-26', '18:00', '19:30', 'attended');
        // During the season a dormant student comes back and a contract ends: nobody enters or leaves a group.
        Carbon::setTestNow(Carbon::parse('2027-02-20 10:00:00', 'Asia/Taipei'));
        DB::table('StudentClass')->where('ID', $groups[true][1]->ID)->update(['Stop' => 1]);

        $groups[SeasonPlanSettings::heldBack((int) $quiet->StudentID)][] = $quiet;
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

    public function test_moving_or_cancelling_a_lesson_does_not_change_the_groups(): void
    {
        config(['season_plan.holdout_percent' => 50]);
        $moved = $this->makeCourse($this->makeStudent(), ['week' => 5, 'time' => '18:00:00'], '數學', false); // only reason: a closed day
        $closedDay = $this->makeLesson($moved, '2027-02-05', '18:00', '19:30');
        $before = $this->makeLesson($moved, '2027-01-15', '18:00', '19:30');
        $cancelled = $this->makeCourse($this->makeStudent(), [], '數學', false);
        $old = $this->makeLesson($cancelled, '2027-01-19', '18:00', '19:30');
        Carbon::setTestNow(Carbon::parse('2027-01-21 10:00:00', 'Asia/Taipei'));
        $url = '/api/v1/season-plan/result?branch_id=' . $this->campus;
        $groups = fn () => array_map(fn ($g) => $g['students'], array_intersect_key($this->as($this->director)->getJson($url)->assertOk()->json(), ['suggested' => 1, 'held_back' => 1]));
        $start = $groups();
        $this->assertSame(2, array_sum($start));

        // In the season: attendance is taken late, lessons move out of the closed days and out of the weeks before the season, one is cancelled and booked again.
        DB::table('ClassSession')->where('id', $closedDay)->update(['SessionDate' => '2027-01-28', 'OriginalSessionDate' => '2027-02-05']);
        DB::table('ClassSession')->where('id', $before)->update(['SessionDate' => '2027-01-29', 'OriginalSessionDate' => '2027-01-15']);
        DB::table('ClassSession')->where('id', $old)->update(['Status' => 'cancelled']);
        $this->makeLesson($cancelled, '2027-01-30', '18:00', '19:30', 'attended');
        Carbon::setTestNow(Carbon::parse('2027-03-01 10:00:00', 'Asia/Taipei'));
        $this->assertSame($start, $groups());
    }

    public function test_a_lesson_pulled_forward_is_extra_in_the_season_but_not_in_the_long_window(): void
    {
        config(['season_plan.holdout_percent' => 50]);
        $courses = [];
        while (count($courses) < 2) {
            $course = $this->makeStuckCourse();
            $courses[SeasonPlanSettings::heldBack((int) $course->StudentID) ? 'held' : 'suggested'] ??= $course;
            if (!in_array($course, $courses, true)) {
                DB::table('ClassSession')->where('StudentClassID', $course->ID)->delete();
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
        if ($decision === 'approved' && !array_key_exists('slots', $with)) { // what the page shows, as the screen sends it
            $with['slots'] = array_column($this->plan()->json('items') ?? [], 'slots', 'course_id')[$course->ID] ?? [['date' => '2027-01-26', 'start_time' => '14:00', 'end_time' => '15:30', 'shared' => false]];
        }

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
