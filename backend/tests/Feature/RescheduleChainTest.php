<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\SchedulingNote;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6468 phase 1: propose which other lesson moves, write nothing until the director confirms, obey the notes. */
class RescheduleChainTest extends TestCase
{
    use RefreshDatabase;

    private int $campus;
    private int $teacher;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-09-01 10:00:00', 'Asia/Taipei')); // Tuesday
        $this->campus = (int) Campus::factory()->create()->id;
        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$this->campus}" => true]);
        $this->token = $this->director($this->campus);
        $this->teacher = (int) $this->user('T')->id;
        UserCampus::create(['CampusID' => $this->campus, 'UserID' => $this->teacher, 'Admin' => 0, 'Approved' => 1]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plan_proposes_moving_the_lesson_in_the_way_and_writes_nothing(): void
    {
        [$a, $b] = $this->clash();
        $before = $this->snapshot();

        $res = $this->plan($a)->assertOk()->assertJsonPath('fits', false);
        $this->assertNotEmpty($res->json('options'), json_encode($res->json(), JSON_UNESCAPED_UNICODE));
        $this->assertLessThanOrEqual(3, count($res->json('options')));
        foreach ($res->json('options') as $option) {
            $this->assertSame([$a->id, $b->id], array_column($option['moves'], 'session_id'));
            $this->assertSame(['date' => '2026-09-04', 'start' => '18:00', 'end' => '20:00'], $option['moves'][0]['to']);
        }
        $this->assertSame($before, $this->snapshot(), 'a proposal must not change any lesson or schedule row');
    }

    public function test_two_students_can_swap(): void
    {
        [$a, $b] = $this->clash();
        $swap = ['date' => '2026-09-02', 'start' => '18:00'];
        $this->apply($a, $b, $swap)->assertOk()->assertJsonPath('committed', true);
        $this->assertSlot($a, '2026-09-04', '18:00', '20:00');
        $this->assertSlot($b, '2026-09-02', '18:00', '20:00');
        $this->assertSame(['scheduled', 'scheduled'], [$a->fresh()->Status, $b->fresh()->Status]);
    }

    /** #6468 phase 1 exit test: each campus can see how many proposals it got, took and turned down. */
    public function test_proposals_and_their_outcomes_are_counted_per_campus(): void
    {
        [$a, $b] = $this->clash();
        $usage = fn () => $this->api()->getJson("/api/v1/schedule-chain?branch_id={$this->campus}")->assertOk()->json('usage');
        $this->assertSame(['days' => 28, 'proposed' => 0, 'applied' => 0, 'refused_note' => 0, 'refused_once' => 0], $usage());

        $this->plan($a)->assertOk();
        // Asking again after a "no" is the same proposal, not a second one.
        $this->api()->postJson('/api/v1/schedule-chain/plan', $this->wanted($a) + ['replan' => true])->assertOk();
        $this->api()->postJson('/api/v1/schedule-chain/refuse', ['branch_id' => $this->campus])->assertOk()->assertJsonPath('recorded', true);
        $this->api()->postJson('/api/v1/scheduling-notes', ['student_id' => StudentClass::whereKey($b->StudentClassID)->value('StudentID'), 'kind' => 'unavailable', 'weekday' => 7])->assertStatus(201);
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertOk();

        $this->assertSame(['days' => 28, 'proposed' => 1, 'applied' => 1, 'refused_note' => 1, 'refused_once' => 1], $usage());
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'like', 'schedule.chain.%')->whereNull('campus_id')->count());
        // Another campus's director cannot add to this campus's numbers, and events older than 28 days drop out.
        $this->api($this->director($this->secondCampus()))->postJson('/api/v1/schedule-chain/refuse', ['branch_id' => $this->campus])->assertForbidden();
        DB::table('security_audit_events')->where('event_type', 'schedule.chain.apply')->update(['occurred_at' => now()->subDays(29)]);
        $this->assertSame(0, $usage()['applied']);
    }

    /** Real contracts have a weekly slot: the seat a student gives up for one date must really be free, and stay theirs next week. */
    public function test_swap_and_plan_work_for_weekly_contracts(): void
    {
        [$a, $b] = $this->clash();
        StudentClass::whereKey($a->StudentClassID)->update(['week' => 3, 'time' => '18:00:00', 'duration1' => 120]);
        StudentClass::whereKey($b->StudentClassID)->update(['week' => 5, 'time' => '18:00:00', 'duration1' => 120]);
        $nextA = $this->lesson((int) $a->StudentClassID, '2026-09-09', '18:00', '20:00');
        $nextB = $this->lesson((int) $b->StudentClassID, '2026-09-11', '18:00', '20:00');
        $options = $this->plan($a)->assertOk()->json('options');
        $this->assertContains(['date' => '2026-09-02', 'start' => '18:00', 'end' => '20:00'], array_map(fn ($o) => $o['moves'][1]['to'], $options), json_encode($options));
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertOk();
        $this->assertSlot($b, '2026-09-02', '18:00', '20:00');
        $this->assertSlot($nextA, '2026-09-09', '18:00', '20:00');
        $this->assertSlot($nextB, '2026-09-11', '18:00', '20:00');
        // And the two dates are really taken now: nobody else fits.
        $c = $this->lesson($this->course(), '2026-09-03', '18:00', '20:00');
        $this->api()->postJson('/api/v1/learning-records/reschedule-session', ['student_class_id' => $c->StudentClassID, 'old_date' => '2026-09-03',
            'old_start_time' => '18:00', 'new_date' => '2026-09-02', 'start_time' => '18:00', 'end_time' => '20:00', 'ensure_schedule_exception' => true])->assertStatus(409);
    }

    public function test_every_proposed_option_can_be_applied(): void
    {
        [$a, $b] = $this->clash();
        $move = $this->plan($a)->json('options.0.moves.1');
        $this->apply($a, $b, $move['to'])->assertOk();
        $this->assertSlot($b, $move['to']['date'], $move['to']['start'], $move['to']['end']);
    }

    public function test_a_failed_step_leaves_both_lessons_where_they_were(): void
    {
        [$a, $b] = $this->clash();
        $third = $this->lesson($this->course(), '2026-09-03', '18:00', '20:00');
        $before = $this->snapshot();
        $this->apply($a, $b, ['date' => '2026-09-03', 'start' => '18:00'])->assertStatus(409);
        $this->assertSame($before, $this->snapshot());

        // The plan on screen is void once the lesson has moved.
        $b->update(['StartTime' => '17:00', 'EndTime' => '19:00']);
        $this->apply($a, $b, ['date' => '2026-09-05', 'start' => '18:00'], '18:00')->assertStatus(409)->assertJsonPath('code', 'plan_stale');
        $this->assertNotNull($third->fresh());
        // Same start, longer lesson: the confirmed end time would no longer be true.
        $b->update(['StartTime' => '18:00', 'EndTime' => '21:00']);
        $before = $this->snapshot();
        $this->apply($a, $b, ['date' => '2026-09-05', 'start' => '18:00'])->assertStatus(409)->assertJsonPath('code', 'plan_stale');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_notes_are_obeyed_shown_and_removable(): void
    {
        [$a, $b] = $this->clash();
        $student = (int) StudentClass::findOrFail($b->StudentClassID)->StudentID;
        $first = $this->plan($a)->json('options.0.moves.1.to');
        $weekday = Carbon::parse($first['date'])->dayOfWeekIso;
        $note = $this->api()->postJson('/api/v1/scheduling-notes', ['student_id' => $student, 'kind' => 'unavailable', 'weekday' => $weekday])
            ->assertCreated()->json();
        $again = $this->plan($a);
        foreach ($again->json('options') as $option) {
            $this->assertNotSame($weekday, Carbon::parse($option['moves'][1]['to']['date'])->dayOfWeekIso);
        }
        $this->assertSame([$note['id']], array_column($again->json('notes'), 'id'));

        $fixed = $this->api()->postJson('/api/v1/scheduling-notes', ['student_id' => $student, 'kind' => 'fixed'])->assertCreated()->json();
        $this->plan($a)->assertJsonPath('options', [])->assertJsonPath('notes.1.text', '課固定，不要動');
        $this->api()->deleteJson("/api/v1/scheduling-notes/{$fixed['id']}")->assertOk();
        $this->api()->deleteJson("/api/v1/scheduling-notes/{$note['id']}")->assertOk();
        $this->assertSame($first, $this->plan($a)->json('options.0.moves.1.to'));
        $this->assertSame(2, SchedulingNote::whereNotNull('removed_at')->count());
    }

    /** Production has slots with a cancelled row next to its live replacement, often with the lower id. */
    public function test_a_cancelled_row_in_the_same_slot_is_never_the_lesson_that_moves(): void
    {
        $courseA = $this->course();
        $courseB = $this->course();
        $oldA = $this->lesson($courseA, '2026-09-02', '18:00', '20:00');
        $oldB = $this->lesson($courseB, '2026-09-04', '18:00', '20:00');
        foreach ([$oldA, $oldB] as $cancelled) {
            $cancelled->update(['Status' => 'cancelled']);
        }
        $a = $this->lesson($courseA, '2026-09-02', '18:00', '20:00');
        $b = $this->lesson($courseB, '2026-09-04', '18:00', '20:00');
        $this->assertNotEmpty($this->plan($a)->assertOk()->json('options'));
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertOk();
        $this->assertSlot($a, '2026-09-04', '18:00', '20:00');
        $this->assertSlot($b, '2026-09-02', '18:00', '20:00');
        $this->assertSame(['cancelled', 'cancelled'], [$oldA->fresh()->Status, $oldB->fresh()->Status]);

        $b->update(['Status' => 'cancelled']);
        $this->api()->postJson('/api/v1/schedule-chain/plan', ['student_class_id' => $courseB, 'old_date' => '2026-09-02', 'old_start_time' => '18:00',
            'new_date' => '2026-09-04', 'start_time' => '18:00', 'end_time' => '20:00'])->assertStatus(409);
    }

    public function test_a_second_director_with_an_older_view_changes_nothing(): void
    {
        [$a, $b] = $this->clash();
        $seenByOther = ClassSession::findOrFail($b->id);
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertOk();
        $c = $this->lesson($this->course(), '2026-09-03', '18:00', '20:00');
        $before = $this->snapshot();
        try {
            app(\App\Services\RescheduleChainPlanner::class)->apply(
                [['session' => $seenByOther, 'date' => '2026-09-03', 'start' => '18:00', 'end' => '20:00']],
                ['old_date' => '2026-09-03', 'student_class_id' => $c->StudentClassID] + $this->wanted($a),
                1,
                $this->campus
            );
            $this->fail('the older plan must be refused');
        } catch (\App\Exceptions\RescheduleSessionException $e) {
            $this->assertSame('plan_stale', $e->errorCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_note_written_after_the_plan_was_shown_still_stops_it(): void
    {
        [$a, $b] = $this->clash();
        SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => (int) StudentClass::findOrFail($b->StudentClassID)->StudentID, 'kind' => 'fixed']);
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertStatus(409)->assertJsonPath('code', 'note_refused');
        $this->assertSlot($b, '2026-09-04', '18:00', '20:00');
    }

    public function test_two_lessons_in_the_way_are_named_as_the_reason(): void
    {
        $a = $this->lesson($this->course(), '2026-09-02', '18:00', '20:00');
        $this->lesson($this->course(), '2026-09-04', '17:00', '19:00');
        $this->lesson($this->course(), '2026-09-04', '19:00', '21:00');
        $res = $this->plan($a)->assertOk()->assertJsonPath('options', []);
        $this->assertStringContainsString('有 2 堂課擋著', (string) $res->json('empty_reason'));
    }

    public function test_a_group_student_can_join_a_group_with_a_free_seat(): void
    {
        $group = function (): int {
            $id = $this->course();
            StudentClass::whereKey($id)->update(['ClassType' => 'one_on_two']);

            return $id;
        };
        $a = $this->lesson($this->course(), '2026-09-02', '18:00', '20:00');
        $b = $this->lesson($group(), '2026-09-04', '18:00', '20:00');
        $this->lesson($group(), '2026-09-03', '18:00', '20:00'); // one seat left
        $targets = array_map(fn ($o) => $o['moves'][1]['to']['date'] . ' ' . $o['moves'][1]['to']['start'], $this->plan($a)->json('options'));
        $this->assertContains('2026-09-03 18:00', $targets);
        $this->apply($a, $b, ['date' => '2026-09-03', 'start' => '18:00'])->assertOk();
    }

    /** Seats are counted for the moved student's own class size, and only over the time they would really sit there. */
    public function test_free_seats_are_counted_for_the_moved_student_and_the_candidate_time(): void
    {
        $as = function (string $type): int {
            $id = $this->course();
            StudentClass::whereKey($id)->update(['ClassType' => $type]);

            return $id;
        };
        $targets = fn (ClassSession $a) => array_map(fn ($o) => $o['moves'][1]['to']['date'] . ' ' . $o['moves'][1]['to']['start'], $this->plan($a)->json('options'));

        // Third seat next to a one-on-two and a one-on-three student.
        $a = $this->lesson($this->course(), '2026-09-02', '18:00', '20:00');
        $b = $this->lesson($as('one_on_three'), '2026-09-04', '18:00', '20:00');
        $this->lesson($as('one_on_two'), '2026-09-03', '18:00', '20:00');
        $this->lesson($as('one_on_three'), '2026-09-03', '18:00', '20:00');
        $this->assertContains('2026-09-03 18:00', $targets($a));

        // A one-on-two student finds both seats taken there. On Saturday two group lessons meet only 20:00-20:30, so 18:00-20:00 has one other student.
        StudentClass::whereKey($b->StudentClassID)->update(['ClassType' => 'one_on_two']);
        $this->lesson($as('one_on_three'), '2026-09-05', '18:00', '20:30');
        $this->lesson($as('one_on_three'), '2026-09-05', '20:00', '21:30');
        $this->assertNotContains('2026-09-03 18:00', $targets($a));
        $this->assertContains('2026-09-05 18:00', $targets($a));
    }

    /** 17:00-19:00 and 19:00-21:00 never meet, so a one-on-two student at 18:00-20:00 sits with one other student at any moment. */
    public function test_back_to_back_groups_do_not_add_up(): void
    {
        $as = function (string $type): int {
            $id = $this->course();
            StudentClass::whereKey($id)->update(['ClassType' => $type]);

            return $id;
        };
        $a = $this->lesson($this->course(), '2026-09-02', '18:00', '20:00');
        $this->lesson($as('one_on_two'), '2026-09-04', '18:00', '20:00');
        $this->lesson($as('one_on_three'), '2026-09-05', '17:00', '19:00');
        $this->lesson($as('one_on_three'), '2026-09-05', '19:00', '21:00');
        $targets = array_map(fn ($o) => $o['moves'][1]['to']['date'] . ' ' . $o['moves'][1]['to']['start'], $this->plan($a)->json('options'));
        $this->assertContains('2026-09-05 18:00', $targets, json_encode($targets));
    }

    /** A teacher never has more than three students, so full groups must not use up the trials of a tutoring student (class size 4). */
    public function test_full_groups_do_not_use_up_the_trials_of_a_tutoring_student(): void
    {
        $as = function (string $type): int {
            $id = $this->course();
            StudentClass::whereKey($id)->update(['ClassType' => $type]);

            return $id;
        };
        $a = $this->lesson($this->course(), '2026-09-02', '18:00', '20:00');
        $this->lesson($as('tutoring'), '2026-09-04', '18:00', '20:00');
        foreach (['2026-09-01', '2026-09-03', '2026-09-05', '2026-09-06', '2026-09-07'] as $day) {
            foreach (range(1, 3) as $seat) {
                $this->lesson($as('one_on_three'), $day, '12:00', '21:30');
            }
        }
        $this->lesson($this->course(), '2026-09-08', '09:00', '10:00');
        $tos = array_map(fn ($o) => $o['moves'][1]['to']['date'], $this->plan($a)->assertOk()->json('options'));
        $this->assertContains('2026-09-08', $tos, json_encode($tos));
    }

    public function test_a_time_note_blocks_only_that_time(): void
    {
        $note = new SchedulingNote(['kind' => 'unavailable', 'weekday' => 5, 'start_time' => '18:00:00', 'end_time' => '20:00:00']);
        $this->assertTrue($note->forbids('2026-09-04', '19:00', '21:00'));
        $this->assertFalse($note->forbids('2026-09-04', '20:00', '21:00'));
        $this->assertFalse($note->forbids('2026-09-03', '18:00', '20:00'));
    }

    public function test_a_student_is_never_proposed_onto_their_own_other_lesson(): void
    {
        [$a, $b] = $this->clash();
        $other = $this->course((int) StudentClass::findOrFail($b->StudentClassID)->StudentID, (int) $this->user('T')->id);
        $this->lesson($other, '2026-09-02', '18:00', '20:00');
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'])->assertStatus(409);
        $this->assertSlot($b, '2026-09-04', '18:00', '20:00');
    }

    public function test_free_slot_needs_no_plan_and_attended_lesson_is_not_moved(): void
    {
        [$a, $b] = $this->clash();
        $b->update(['Status' => 'attended']);
        $this->plan($a)->assertOk()->assertJsonPath('options', []);
        $b->delete();
        $this->plan($a)->assertOk()->assertJsonPath('fits', true);
    }

    public function test_other_campus_teacher_role_and_switched_off_campus_are_refused(): void
    {
        [$a, $b] = $this->clash();
        $far = (int) Campus::factory()->create()->id;
        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$far}" => true]);
        $stranger = $this->director($far);
        $before = $this->snapshot();
        $this->plan($a, $stranger)->assertStatus(403);
        $this->apply($a, $b, ['date' => '2026-09-02', 'start' => '18:00'], '18:00', $stranger)->assertStatus(403);
        $student = (int) StudentClass::findOrFail($b->StudentClassID)->StudentID;
        $this->api($stranger)->postJson('/api/v1/scheduling-notes', ['student_id' => $student, 'kind' => 'fixed'])->assertStatus(403);
        $note = SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => $student, 'kind' => 'fixed']);
        $this->api($stranger)->deleteJson("/api/v1/scheduling-notes/{$note->id}")->assertStatus(404);

        $teacherToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->teacher, 'token' => $teacherToken, 'expires_at' => now()->addDay()]);
        $this->plan($a, $teacherToken)->assertStatus(403);

        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$this->campus}" => false]);
        $this->plan($a)->assertStatus(403);
        $this->api()->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}")->assertStatus(403);
        $this->api()->getJson("/api/v1/schedule-chain?branch_id={$this->campus}")->assertOk()
            ->assertJsonPath('enabled', false)
            ->assertJsonPath('notes_count', 0);
        $this->assertSame($before, $this->snapshot());
    }

    private function secondCampus(): int
    {
        $other = (int) Campus::factory()->create()->id;
        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$other}" => true]);
        $directorId = AuthToken::query()->where('token', $this->token)->value('user_id');
        UserCampus::create(['CampusID' => $other, 'UserID' => $directorId, 'Admin' => 1, 'Approved' => 1]);

        return $other;
    }

    public function test_even_an_authorized_second_campus_cannot_supply_notes_or_proposals_in_this_pilot(): void
    {
        [$a, $b] = $this->clash();
        $other = $this->secondCampus();
        $student = (int) StudentClass::findOrFail($b->StudentClassID)->StudentID;
        Student::whereKey($student)->update(['CampusID' => $other]);
        $before = $this->snapshot();
        $this->plan($a)->assertOk()->assertJsonPath('options', []);
        SchedulingNote::create(['student_id' => $student, 'campus_id' => $other, 'kind' => 'fixed']);
        $this->plan($a)->assertOk()->assertJsonPath('notes', []);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_confirmed_proposal_cannot_move_a_lesson_that_changed_campus(): void
    {
        [$a, $b] = $this->clash();
        $other = $this->secondCampus();
        $to = $this->plan($a)->assertOk()->json('options.0.moves.1.to');
        $student = (int) StudentClass::findOrFail($b->StudentClassID)->StudentID;
        Student::whereKey($student)->update(['CampusID' => $other]);
        $before = $this->snapshot();
        $this->apply($a, $b, $to)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_transaction_rechecks_the_confirmed_students_when_the_campus_changed_after_validation(): void
    {
        [$a, $b] = $this->clash();
        $student = (int) StudentClass::findOrFail($b->StudentClassID)->StudentID;
        Student::whereKey($student)->update(['CampusID' => $this->secondCampus()]);
        $before = $this->snapshot();
        try {
            app(\App\Services\RescheduleChainPlanner::class)->apply(
                [['session' => $b, 'date' => '2026-09-02', 'start' => '18:00', 'end' => '20:00']],
                $this->wanted($a),
                1,
                $this->campus
            );
            $this->fail('a transferred student must invalidate the whole change');
        } catch (\App\Exceptions\RescheduleSessionException $e) {
            $this->assertSame('plan_stale', $e->errorCode());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_open_campus_must_match_the_current_student_for_a_new_note(): void
    {
        [$a] = $this->clash();
        $other = $this->secondCampus();
        $student = (int) StudentClass::findOrFail($a->StudentClassID)->StudentID;
        $fact = ['student_id' => $student, 'kind' => 'fixed'];
        $this->api()->postJson('/api/v1/scheduling-notes', $fact + ['branch_id' => $other])->assertForbidden();
        $this->assertSame(0, SchedulingNote::count());
        $this->api()->postJson('/api/v1/scheduling-notes', $fact + ['branch_id' => $this->campus])->assertCreated();
        $this->api()->postJson('/api/v1/scheduling-notes', $fact + ['branch_id' => $this->campus])->assertCreated();
        $this->assertSame(1, SchedulingNote::count());
    }

    public function test_an_open_form_cannot_switch_to_another_authorized_campus_on_transfer(): void
    {
        [$a, $b] = $this->clash();
        $other = $this->secondCampus();
        $wrong = $this->wanted($a) + ['branch_id' => $other];
        $before = $this->snapshot();
        $this->api()->postJson('/api/v1/schedule-chain/plan', $wrong)->assertForbidden();
        $this->api()->postJson('/api/v1/schedule-chain/apply', $wrong + ['moves' => [
            ['session_id' => $b->id, 'from' => ['date' => '2026-09-04', 'start' => '18:00', 'end' => '20:00'],
                'to' => ['date' => '2026-09-02', 'start' => '18:00']],
        ]])->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_delete_is_tied_to_the_list_campus_even_for_a_director_of_both_campuses(): void
    {
        $other = $this->secondCampus();
        $directorId = AuthToken::query()->where('token', $this->token)->value('user_id');
        $student = Student::create(['name' => '測試學生', 'CampusID' => $this->campus, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $note = SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => $student->id, 'kind' => 'fixed']);
        $path = "/api/v1/scheduling-notes/{$note->id}";

        $this->api()->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}")
            ->assertOk()->assertJsonPath('data.0.id', $note->id);
        $student->update(['CampusID' => $other]);
        $this->api()->deleteJson("{$path}?branch_id={$this->campus}")->assertStatus(404);
        $this->assertNull($note->fresh()->removed_at);
        $this->api()->deleteJson("{$path}?branch_id=bad")->assertStatus(422);
        $this->assertNull($note->fresh()->removed_at);
        $this->api()->deleteJson("{$path}?branch_id={$other}")->assertOk()->assertJsonPath('removed', true);
        $removed = $note->fresh();
        $this->assertNotNull($removed->removed_at);
        $this->assertSame((int) $directorId, (int) $removed->removed_by);
        $this->api()->deleteJson("{$path}?branch_id={$other}")->assertStatus(404);
        $this->assertSame($removed->getRawOriginal('removed_at'), $note->fresh()->getRawOriginal('removed_at'));
    }

    public function test_campus_scheduling_notes_list_is_visible_scoped_and_excludes_removed_or_transferred_students(): void
    {
        $far = (int) Campus::factory()->create()->id;
        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$far}" => true]);
        $stranger = $this->director($far);

        $s1 = Student::create(['name' => '乙學生', 'CampusID' => $this->campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $s2 = Student::create(['name' => '甲學生', 'CampusID' => $this->campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $moved = Student::create(['name' => '轉校生', 'CampusID' => $far, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);

        $n1 = SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => $s1->id, 'kind' => 'fixed']);
        $n2 = SchedulingNote::create([
            'campus_id' => $this->campus,
            'student_id' => $s2->id,
            'kind' => 'unavailable',
            'weekday' => 3,
            'start_time' => '18:00:00',
            'end_time' => '20:00:00',
        ]);
        SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => $s1->id, 'kind' => 'unavailable', 'weekday' => 5, 'removed_at' => now()]);
        // Note created at this campus before the student transferred to $far: hidden from this campus, visible & deletable at $far.
        $transferredOriginNote = SchedulingNote::create(['campus_id' => $this->campus, 'student_id' => $moved->id, 'kind' => 'fixed']);
        $farNativeNote = SchedulingNote::create(['campus_id' => $far, 'student_id' => $moved->id, 'kind' => 'unavailable', 'weekday' => 2]);

        $this->api()->getJson("/api/v1/schedule-chain?branch_id={$this->campus}")
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('notes_count', 2);

        $rows = $this->api()->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}")
            ->assertOk()
            ->json('data');
        $this->assertSame([$n1->id, $n2->id], array_column($rows, 'id'));
        $this->assertSame(['乙學生', '甲學生'], array_column($rows, 'student_name'));

        // At the destination campus ($far), BOTH active notes enforced by the planner are visible (no hidden memory).
        $this->api($stranger)->getJson("/api/v1/schedule-chain?branch_id={$far}")
            ->assertOk()
            ->assertJsonPath('notes_count', 2);
        $farRows = $this->api($stranger)->getJson("/api/v1/scheduling-notes?branch_id={$far}")
            ->assertOk()
            ->json('data');
        $this->assertSame([$transferredOriginNote->id, $farNativeNote->id], array_column($farRows, 'id'));

        $filtered = $this->api()->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}&student_id={$s2->id}")
            ->assertOk()
            ->json('data');
        $this->assertCount(1, $filtered);
        $this->assertSame($n2->id, $filtered[0]['id']);

        $this->api($stranger)->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}")->assertStatus(403);

        $teacherToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->teacher, 'token' => $teacherToken, 'expires_at' => now()->addDay()]);
        $this->api($teacherToken)->getJson("/api/v1/scheduling-notes?branch_id={$this->campus}")->assertStatus(403);
    }

    /** #6424: multi-date busy window matches per-day readers identically across all occupancy rules while issuing a single ClassSession read. */
    public function test_busy_slots_by_date_range_matches_single_day_readers_with_constant_queries(): void
    {
        config(["feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_{$this->campus}" => true]);

        $courseA = $this->course();
        $courseB = $this->course();
        $stoppedCourse = $this->course();
        $otherTeacher = (int) $this->user('T')->id;
        $otherTeacherCourse = $this->course(null, $otherTeacher);
        $studentA = (int) StudentClass::findOrFail($courseA)->StudentID;
        $studentB = (int) StudentClass::findOrFail($courseB)->StudentID;
        $studentStopped = (int) StudentClass::findOrFail($stoppedCourse)->StudentID;
        $studentOther = (int) StudentClass::findOrFail($otherTeacherCourse)->StudentID;
        StudentClass::whereKey($courseB)->update(['ClassType' => 'one_on_two']);
        StudentClass::whereKey($stoppedCourse)->update(['Stop' => 1]);

        $schedRow = fn (int $teacherId, int $courseId, int $studentId, string $date, string $start, string $end, array $extra = []) => array_merge([
            'teacher_id' => $teacherId, 'student_course_id' => $courseId, 'student_id' => $studentId,
            'branch_id' => $this->campus, 'day_of_week' => Carbon::parse($date)->dayOfWeekIso, 'subject' => 'synthetic',
            'schedule_date' => $date, 'start_time' => $start, 'end_time' => $end,
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'regular',
            'original_schedule_id' => null, 'created_at' => now(), 'updated_at' => now(),
        ], $extra);

        // Day 1 (09-02): only excluded student's lesson (has_any=true, slots=[])
        $this->lesson($courseA, '2026-09-02', '18:00', '20:00');
        // Day 2 (09-03): another student's group lesson
        $this->lesson($courseB, '2026-09-03', '16:00', '18:00');
        // Day 3 (09-04): regular scheduled row for another student
        // Day 4 (09-05): excluded student's own scheduled row
        DB::table('schedules')->insert([
            $schedRow($this->teacher, $courseB, $studentB, '2026-09-04', '14:00:00', '16:00:00', ['class_type' => 'one_on_two']),
            $schedRow($this->teacher, $courseA, $studentA, '2026-09-05', '10:00:00', '12:00:00'),
        ]);
        // Day 5 (09-06): held trial hold only
        \App\Models\TrialHold::create([
            'campus_id' => $this->campus, 'teacher_id' => $this->teacher,
            'hold_date' => '2026-09-06', 'start_time' => '13:00', 'end_time' => '14:30',
            'status' => \App\Models\TrialHold::HELD, 'prospect_name' => '試聽生',
        ]);
        // Day 6 (09-07): empty day

        // Day 7 (09-08): leave + rescheduled anchor rows free both ClassSessions
        $this->lesson($courseB, '2026-09-08', '14:00', '16:00');
        $this->lesson($courseB, '2026-09-08', '16:00', '18:00');
        DB::table('schedules')->insert([
            $schedRow($this->teacher, $courseB, $studentB, '2026-09-08', '14:00:00', '16:00:00', ['status' => 'leave', 'class_type' => 'one_on_two']),
            $schedRow($this->teacher, $courseB, $studentB, '2026-09-08', '16:00:00', '18:00:00', ['status' => 'rescheduled', 'class_type' => 'one_on_two']),
        ]);

        // Day 8 (09-09): stopped course (Stop=1) with both ClassSession and scheduled row must not occupy teacher
        $this->lesson($stoppedCourse, '2026-09-09', '10:00', '12:00');
        DB::table('schedules')->insert([
            $schedRow($this->teacher, $stoppedCourse, $studentStopped, '2026-09-09', '10:00:00', '12:00:00'),
        ]);

        // Day 9 (09-10): another teacher substitutes for this teacher (original_schedule_id set) -> frees this teacher
        $this->lesson($courseB, '2026-09-10', '15:00', '17:00');
        $subOutAnchor = DB::table('schedules')->insertGetId(
            $schedRow($this->teacher, $courseB, $studentB, '2026-09-10', '15:00:00', '17:00:00', ['status' => 'rescheduled', 'class_type' => 'one_on_two'])
        );
        DB::table('schedules')->insert([
            $schedRow($otherTeacher, $courseB, $studentB, '2026-09-10', '15:00:00', '17:00:00', ['original_schedule_id' => $subOutAnchor, 'class_type' => 'one_on_two']),
        ]);

        // Day 10 (09-11): this teacher substitutes for another teacher (original_schedule_id set) -> occupies this teacher
        $this->lesson($otherTeacherCourse, '2026-09-11', '15:00', '17:00');
        $subInAnchor = DB::table('schedules')->insertGetId(
            $schedRow($otherTeacher, $otherTeacherCourse, $studentOther, '2026-09-11', '15:00:00', '17:00:00', ['status' => 'rescheduled'])
        );
        DB::table('schedules')->insert([
            $schedRow($this->teacher, $otherTeacherCourse, $studentOther, '2026-09-11', '15:00:00', '17:00:00', ['original_schedule_id' => $subInAnchor]),
        ]);

        // Day 11 (09-12): cancelled ClassSession with leftover scheduled row -> stale filter rejects it
        ClassSession::create([
            'StudentClassID' => $courseB, 'SessionDate' => '2026-09-12',
            'StartTime' => '13:00', 'EndTime' => '15:00', 'Status' => 'cancelled',
        ]);
        DB::table('schedules')->insert([
            $schedRow($this->teacher, $courseB, $studentB, '2026-09-12', '13:00:00', '15:00:00', ['class_type' => 'one_on_two']),
        ]);

        // Day 12 (09-13): flagged occurrence-v2 makeup (extra schedule under contract teacher + LearningRecord under this teacher)
        $makeupSession = $this->lesson($otherTeacherCourse, '2026-09-13', '19:00', '21:00');
        DB::table('LearningRecord')->insert([
            'StudentID' => $studentOther, 'StudentClassID' => $otherTeacherCourse, 'ClassSessionID' => $makeupSession->id,
            'TeacherID' => $this->teacher, 'Status' => 'pending', 'Content' => '合成補課',
            'SessionDate' => '2026-09-13', 'StartTime' => '19:00:00', 'EndTime' => '21:00:00',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('schedules')->insert([
            $schedRow($otherTeacher, $otherTeacherCourse, $studentOther, '2026-09-13', '19:00:00', '21:00:00', ['type' => 'extra']),
        ]);

        $svc = app(\App\Services\SubstituteService::class);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $window = $svc->busySlotsWithCapacityByDateRange($this->teacher, '2026-09-02', '2026-09-13', [], $studentA);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $sessionQueries = array_filter($queries, fn (array $q) => (bool) preg_match('/select\s+[`"]?cs[`"]?\.[`"]?StartTime[`"]?\s+as\s+[`"]?start_time[`"]?/i', (string) ($q['query'] ?? '')));
        $this->assertCount(1, $sessionQueries, '12-day window must run the ClassSession capacity query once, not per day');

        // Sanity checks confirming each edge-case day actually exercised its rule (not silently empty/matching)
        $this->assertFalse($window['2026-09-08']['has_any'], 'leave/rescheduled anchors must free ClassSessions');
        $this->assertFalse($window['2026-09-09']['has_any'], 'stopped course must not occupy teacher');
        $this->assertFalse($window['2026-09-10']['has_any'], 'subbed-out lesson must free original teacher');
        $this->assertCount(1, $window['2026-09-11']['slots'], 'subbed-in lesson must occupy substitute teacher');
        $this->assertFalse($window['2026-09-12']['has_any'], 'cancelled session with leftover schedule row must be filtered out');
        $this->assertCount(1, $window['2026-09-13']['slots'], 'occurrence-v2 makeup taught by this teacher must occupy teacher');

        for ($cursor = Carbon::parse('2026-09-02'); $cursor->lte(Carbon::parse('2026-09-13')); $cursor->addDay()) {
            $ymd = $cursor->toDateString();
            $this->assertArrayHasKey($ymd, $window);
            $this->assertSame(
                $svc->collectTeacherBusySlots($this->teacher, $ymd) !== [],
                $window[$ymd]['has_any'],
                "has_any mismatch on {$ymd}"
            );
            $this->assertSame(
                $svc->collectTeacherBusySlotsWithCapacity($this->teacher, $ymd, [], $studentA),
                $window[$ymd]['slots'],
                "slots mismatch on {$ymd}"
            );
        }
    }

    /** #6424 (Sentry PHP-LARAVEL-5K): /schedule-chain/plan must not issue per-day busy-slot N+1 queries. */
    public function test_plan_scans_candidate_window_without_per_day_busy_slot_n_plus_1(): void
    {
        [$a, $b] = $this->clash();
        foreach (['2026-09-01', '2026-09-03', '2026-09-05', '2026-09-06', '2026-09-07', '2026-09-08', '2026-09-09', '2026-09-10'] as $d) {
            $this->lesson($this->course(), $d, '14:00', '16:00');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->plan($a)->assertOk()->assertJsonPath('fits', false);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertNotEmpty($res->json('options'));
        $offending = array_filter($queries, fn (array $q) => (bool) preg_match('/select\s+[`"]?cs[`"]?\.[`"]?StartTime[`"]?\s+as\s+[`"]?start_time[`"]?/i', (string) ($q['query'] ?? '')));
        $this->assertLessThanOrEqual(1, count($offending), 'expected <=1 capacity ClassSession scan for the full candidate window');
    }

    /** A wants Friday 18:00, which B holds. Both have the same one-to-one teacher. @return array{0: ClassSession, 1: ClassSession} */
    private function clash(): array
    {
        return [$this->lesson($this->course(), '2026-09-02', '18:00', '20:00'), $this->lesson($this->course(), '2026-09-04', '18:00', '20:00')];
    }

    private function wanted(ClassSession $a): array
    {
        return ['student_class_id' => $a->StudentClassID, 'old_date' => '2026-09-02', 'old_start_time' => '18:00',
            'new_date' => '2026-09-04', 'start_time' => '18:00', 'end_time' => '20:00'];
    }

    private function plan(ClassSession $a, ?string $token = null)
    {
        return $this->api($token)->postJson('/api/v1/schedule-chain/plan', $this->wanted($a));
    }

    private function apply(ClassSession $a, ClassSession $b, array $to, string $from = '18:00', ?string $token = null)
    {
        return $this->api($token)->postJson('/api/v1/schedule-chain/apply', $this->wanted($a) + ['moves' => [
            ['session_id' => $b->id, 'from' => ['date' => '2026-09-04', 'start' => $from, 'end' => '20:00'], 'to' => $to],
        ]]);
    }

    private function api(?string $token = null)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . ($token ?? $this->token), 'Accept' => 'application/json']);
    }

    private function snapshot(): array
    {
        return [json_decode(json_encode(DB::table('ClassSession')->orderBy('id')->get()), true),
            json_decode(json_encode(DB::table('schedules')->orderBy('id')->get()), true)];
    }

    private function assertSlot(ClassSession $s, string $date, string $start, string $end): void
    {
        $s = $s->fresh();
        $this->assertSame([$date, $start, $end], [substr((string) $s->SessionDate, 0, 10), substr((string) $s->StartTime, 0, 5), substr((string) $s->EndTime, 0, 5)]);
    }

    private function lesson(int $course, string $date, string $start, string $end): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end, 'Status' => 'scheduled']);
    }

    private function course(?int $studentId = null, ?int $teacherId = null): int
    {
        $studentId ??= (int) Student::create(['name' => '測試生-' . uniqid(), 'CampusID' => $this->campus, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => ''])->id;

        return (int) StudentClass::create([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacherId ?? $this->teacher, 'ClassType' => 'one_on_one',
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-01-01', 'TotalHours' => 20, 'SessionCount' => 10, 'SessionDuration' => 120,
            'RemainingSessions' => 10, 'UsedSessions' => 0, 'Charge' => 1600, 'Pay' => 16000, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ])->ID;
    }

    private function user(string $type): User
    {
        return User::create(['LoginName' => uniqid() . '@example.com', 'Name' => '測試', 'PSW' => 'x', 'type' => $type,
            'phone' => '09' . random_int(10000000, 99999999), 'MustChangePassword' => false]);
    }

    private function director(int $campus): string
    {
        $user = $this->user('A');
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
