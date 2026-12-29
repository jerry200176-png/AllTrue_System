<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ClassSessionMaterializationService;
use App\Services\Scheduling\CommitmentReasonCodes;
use App\Services\Scheduling\ContractSessionSchedule;
use App\Services\Scheduling\EnsureSessionHorizonService;
use App\Services\Scheduling\PreviewSessionHorizonService;
use App\Services\SubstituteScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * OCC-P0 characterization (docs: ARCH-OCCURRENCE-IDENTITY-20261011, CT-1..CT-7).
 *
 * CT-1 and CT-5 require the preview to remember moved and transferred lessons. Legacy moves need a live chain.
 * Other cases pin current behavior.
 * Assertions tagged "DOCUMENTS CURRENT BUG" pin the latent behavior on purpose:
 * when the named phase lands, that assertion is supposed to flip and the test is edited in the same PR.
 * Series = Tuesday 16:30; today = Monday 2026-07-13; the occurrence under test is Tue 2026-07-14.
 */
class OccurrenceSlotKeyCharacterizationTest extends TestCase
{
    use RefreshDatabase;

    private const TUE = '2026-07-14';
    private const WED = '2026-07-15';
    private const THU = '2026-07-16';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- CT-1

    /** CT-1: ADR-006 Preview after an occurrence moved Tue->Wed. */
    public function test_ct1_preview_respects_the_vacated_original_slot_after_a_move(): void
    {
        $ctx = $this->seedSeries();
        $this->reschedule($ctx['token'], $ctx['course'], self::TUE, self::WED)->assertOk();

        $moved = ClassSession::findOrFail($ctx['tue']->id);
        $this->assertSame(self::WED, substr((string) $moved->SessionDate, 0, 10), 'moved in place, same id');
        $this->assertSame($ctx['tue']->id, $moved->id);

        $planned = $this->previewStates($ctx['course']);

        $this->assertSame('exists', $planned[self::TUE.'|16:30'] ?? null);
        $before = DB::table('ClassSession')->count();
        $dry = app(EnsureSessionHorizonService::class)->ensure($ctx['course'], null, Carbon::parse('2026-07-13', 'Asia/Taipei'));
        $this->assertTrue($dry['meta']['read_only']);
        $dates = array_column($dry['ensure']['candidates'], 'date');
        $this->assertNotContains(self::TUE, $dates);
        $this->assertContains('2026-07-21', $dates);
        $this->assertSame($before, DB::table('ClassSession')->count());
        $this->assertSame(0, $this->sessionsAt($ctx['course'], self::TUE, '16:30'));
        // The moved occurrence's own session is not part of the expansion at all (its current slot is off-series).
        $this->assertArrayNotHasKey(self::WED.'|16:30', $planned);
        // Untouched later Tuesdays are planned normally.
        $this->assertArrayHasKey('2026-07-21|16:30', $planned);
    }

    /** CT-1 target (P4): the moved occurrence must not be planned again. */
    public function test_ct1_target_preview_does_not_replan_a_moved_occurrence(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        // A frozen identity is enough even after moving beyond the preview horizon, without schedule history.
        $id = $ctx['tue']->id;
        DB::table('ClassSession')->where('id', $id)->update([
            'SessionDate' => '2027-01-06', 'StartTime' => '15:15:00',
            'OriginalSessionDate' => self::TUE, 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->assertSame('exists', $this->previewStates($course)[self::TUE.'|16:30']);
        $this->assertSame(0, $this->sessionsAt($course, self::TUE, '16:30'));
        foreach (['cancelled', 'voided'] as $status) {
            DB::table('ClassSession')->where('id', $id)->update(['Status' => $status]);
            $this->assertSame('planned_covered', $this->previewStates($course)[self::TUE.'|16:30']);
        }
    }

    /** R165: weekly series changes preserve frozen dates even when no one moved a single lesson. */
    public function test_ct1_adding_a_weekday_keeps_the_remaining_weekly_dates_available(): void
    {
        $course = $this->seedSeries()['course'];
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        foreach ([self::WED => '2026-07-21', '2026-07-21' => '2026-07-28', '2026-07-22' => '2026-08-04'] as $day => $old) {
            $lesson = $this->mkSession($course, $day, 'scheduled');
            DB::table('ClassSession')->where('id', $lesson->id)->update([
                'OriginalSessionDate' => $old, 'OriginalStartTimeHM' => '16:30',
            ]);
        }
        $states = $this->previewStates($course);
        foreach ([self::TUE, self::WED, '2026-07-21', '2026-07-22'] as $day) {
            $this->assertSame('exists', $states[$day.'|16:30']);
        }
        foreach (['2026-07-28', '2026-07-29', '2026-08-04'] as $day) {
            $this->assertSame('planned_covered', $states[$day.'|16:30'], $day);
        }
    }

    public function test_ct1_rebuilding_then_moving_one_lesson_reserves_the_slot_it_just_left(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $item = $this->mkSession($course, self::WED, 'scheduled');
        DB::table('ClassSession')->where('id', $item->id)->update([
            'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->reschedule($ctx['token'], $course, self::WED, self::THU)->assertOk();
        $this->assertSame(self::THU, $this->dateOf($item->id));
        $this->assertDatabaseHas('ClassSession', ['id' => $item->id, 'OriginalSessionDate' => '2026-07-28']);
        $states = $this->previewStates($course);
        $this->assertSame('planned_covered', $states['2026-07-28|16:30'], 'birth slot was re-dated in the weekly edit');
        $this->assertSame('exists', $states[self::WED.'|16:30'], 'the individual move owns Wednesday');
        $this->reschedule($ctx['token'], $course, self::THU, '2026-07-17')->assertOk();
        $after = $this->previewStates($course);
        $this->assertSame('planned_covered', $after['2026-07-28|16:30']);
        $this->assertSame('exists', $after[self::WED.'|16:30']);
    }

    public function test_ct1_a_later_row_at_the_same_minute_cannot_substitute_for_a_moved_occurrence(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::WED, '16:30', 'rescheduled'));
        DB::table('schedules')->insert($this->scheduleRow($course, self::THU, '16:30', 'scheduled') + ['original_schedule_id' => $root]);
        $item = $this->mkSession($course, self::THU, 'scheduled');
        DB::table('ClassSession')->where('id', $item->id)->update([
            'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30', 'created_at' => now()->addHour(),
        ]);
        $states = $this->previewStates($course);
        $this->assertSame('planned_covered', $states[self::WED.'|16:30']);
        $this->assertSame('planned_covered', $states['2026-07-28|16:30']);
    }

    public function test_ct1_an_individual_move_from_before_the_horizon_cannot_spend_a_later_rebuilt_slot(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $item = $this->mkSession($course, self::THU, 'scheduled');
        DB::table('ClassSession')->where('id', $item->id)->update([
            'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30',
        ]);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, '2026-07-08', '16:30', 'rescheduled'));
        DB::table('schedules')->insert($this->scheduleRow($course, self::THU, '16:30', 'scheduled') + ['original_schedule_id' => $root]);
        $this->assertSame('planned_covered', $this->previewStates($course)['2026-07-28|16:30']);
    }

    public function test_ct1_a_move_onto_another_weekly_day_needs_matching_current_decisions(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $key = self::TUE.'|16:30';
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $row = DB::table('ClassSession')->where('id', $ctx['tue']->id);
        $row->update(['SessionDate' => self::WED, 'OriginalSessionDate' => self::TUE, 'OriginalStartTimeHM' => '16:30']);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::TUE, '16:30', 'rescheduled'));
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a marker alone is inconclusive');
        DB::table('schedules')->insert($this->scheduleRow($course, self::WED, '16:30', 'scheduled') + ['original_schedule_id' => $root]);
        $this->assertSame('exists', $this->previewStates($course)[$key]);
        $row->update(['OriginalStartTimeHM' => '16:31']);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'different frozen lesson');
        $row->update(['OriginalStartTimeHM' => '16:30']);
        DB::table('schedules')->insert($this->scheduleRow($course, self::WED, '16:30', 'cancelled'));
        $this->assertSame('planned_covered', $this->previewStates($course)[$key]);
    }

    public function test_ct1_only_a_live_lesson_with_matching_origin_covers_the_slot(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $key = self::TUE.'|16:30';
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update(['SessionDate' => self::THU]);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::TUE, '16:30', 'rescheduled'));
        $middle = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::WED, '16:30', 'rescheduled') + [
            'original_schedule_id' => $root,
        ]);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'no live destination');
        $leaf = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::THU, '16:30', 'scheduled') + [
            'original_schedule_id' => $middle,
        ]);
        $this->assertSame('exists', $this->previewStates($course)[$key], 'the chain ends at a live session');
        DB::table('schedules')->where('id', $leaf)->update(['type' => 'extra']);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a makeup has no series slot');
        DB::table('schedules')->where('id', $leaf)->update(['type' => 'normal', 'start_time' => '16:31']);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'same day but different minute');
        DB::table('schedules')->where('id', $leaf)->update(['start_time' => '16:30']);
        DB::table('schedules')->where('id', $root)->update(['original_schedule_id' => $middle]);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a cycle has no root');
    }

    /** An unrelated session can occupy the former destination after the move was superseded. */
    public function test_ct1_legacy_chain_requires_a_current_decision_at_both_ends(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $key = self::TUE.'|16:30';
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update(['SessionDate' => self::THU]);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::TUE, '16:30', 'rescheduled'));
        DB::table('schedules')->insert($this->scheduleRow($course, self::THU, '16:30', 'scheduled') + ['original_schedule_id' => $root]);
        $later = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::THU, '16:30', 'cancelled'));
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a later cancellation detached the lesson');
        DB::table('schedules')->where('id', $later)->update(['status' => 'scheduled']);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'an independent replacement owns this minute');
        DB::table('schedules')->where('id', $later)->update(['type' => 'extra']);
        $this->assertSame('exists', $this->previewStates($course)[$key], 'a makeup does not invalidate an ordinary slot');
        DB::table('schedules')->insert($this->scheduleRow($course, self::TUE, '16:30', 'scheduled'));
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a fresh booking superseded the old move');
    }

    public function test_ct1_only_complete_identities_reserve_a_different_date_and_keep_the_last_credit(): void
    {
        $ctx = $this->seedSeries();
        $id = $ctx['tue']->id;
        $course = $ctx['course'];
        $key = self::TUE.'|16:30';
        DB::table('StudentClass')->where('ID', $course)->update(['RemainingSessions' => 1]);
        $lesson = DB::table('ClassSession')->where('id', $id);
        $lesson->update(['SessionDate' => self::WED, 'OriginalSessionDate' => self::TUE, 'OriginalStartTimeHM' => null]);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key]);
        $this->assertSame(1, $lesson->update(['OriginalStartTimeHM' => '16:31']));
        $wrongMinute = $this->previewStates($course);
        $this->assertSame('planned_covered', $wrongMinute[$key]);
        $lesson->update(['OriginalStartTimeHM' => '16:30']);
        $planned = $this->previewStates($course);
        $this->assertSame('exists', $planned[$key]);
        $this->assertSame('planned_covered', $planned['2026-07-21|16:30']);
        $lesson->update(['Note' => 'cancelled-duplicate-reschedule-placeholder']);
        $this->assertSame('planned_covered', $this->previewStates($course)[$key]);
    }


    // ---------------------------------------------------------------- CT-2

    /**
     * CT-2: monthly (ScheduleMode=date) same-day teacher read-repair holds the vacated original slot ONLY
     * through the `rescheduled` schedules anchor (the EXDATE). Without it the slot is materialized again.
     */
    public function test_ct2_monthly_read_repair_depends_on_the_rescheduled_anchor(): void
    {
        $ctx = $this->seedSeries(mode: 'date', withHistory: false);
        // The Tue occurrence moved to Wed (in place) and the reschedule wrote its anchor on the original slot.
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update(['SessionDate' => self::WED]);
        $anchorId = DB::table('schedules')->insertGetId($this->scheduleRow($ctx['course'], self::TUE, '16:30', 'rescheduled'));

        $this->teacherListToday($ctx['teacherToken'], self::TUE)->assertOk();
        $this->assertSame(0, $this->sessionsAt($ctx['course'], self::TUE, '16:30'),
            'anchor present: the vacated slot is not re-materialized');

        // DOCUMENTS CURRENT BUG (F4), fixed in P4: RFC Phase 5 (stop writing the anchor) removes the only EXDATE.
        DB::table('schedules')->where('id', $anchorId)->delete();
        $this->teacherListToday($ctx['teacherToken'], self::TUE)->assertOk();
        $this->assertSame(1, $this->sessionsAt($ctx['course'], self::TUE, '16:30'),
            'CURRENT: without the anchor the read-repair materializes the moved occurrence a second time');
        $this->assertSame(1, $this->sessionsAt($ctx['course'], self::WED, '16:30'), 'the moved row is still there: two live rows, one occurrence');
    }

    // ---------------------------------------------------------------- CT-3

    /**
     * CT-3 (backend half): move -> substitute -> restore -> move. The ClassSession id never changes, but the
     * slot-derived key (occurrenceKey, the key behind teacherForOccurrence/teachersForOccurrences) changes with every move.
     * Frontend half: frontend/src/lib/occurrenceSlotKeyCharacterization.test.js.
     */
    public function test_ct3_session_id_is_stable_but_slot_keys_move_through_move_substitute_restore_move(): void
    {
        $ctx = $this->seedSeries(withHistory: false);
        $id = $ctx['tue']->id;
        $a = $ctx['teacher'];
        $b = $ctx['sub'];
        $key = fn (string $d) => SubstituteScheduleService::occurrenceKey($ctx['course'], $d, '16:30');
        $teacherAt = fn (string $d) => SubstituteScheduleService::teacherForOccurrence($ctx['course'], $d, $a, '16:30');

        $this->reschedule($ctx['token'], $ctx['course'], self::TUE, self::WED)->assertOk();
        $this->assertSame(self::WED, $this->dateOf($id));
        $this->assertSame($a, $teacherAt(self::WED));

        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$id}/substitute", ['substitute_teacher_id' => $b, 'reason' => 'ct3'])->assertOk();
        $this->assertSame($b, $teacherAt(self::WED));
        $this->assertSame($a, $teacherAt(self::TUE), 'old slot resolves to the contract teacher: the key does not follow the occurrence');

        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$id}/substitute/undo")->assertOk();
        $this->assertSame($a, $teacherAt(self::WED));

        $this->reschedule($ctx['token'], $ctx['course'], self::WED, self::THU)->assertOk();
        $this->assertSame(self::THU, $this->dateOf($id));
        $this->assertSame($a, $teacherAt(self::THU));

        // The calendar/course-lookup/picker keys are the session id and survive; the backend slot key does not.
        $this->assertSame($id, ClassSession::findOrFail($id)->id);
        $keys = [$key(self::TUE), $key(self::WED), $key(self::THU)];
        $this->assertCount(3, array_unique($keys), 'CURRENT: one occurrence has three different slot keys after two moves');
        // P1 (#3857): ClassSession now carries the frozen original slot columns; readers switch to them in P5.
        $this->assertTrue(Schema::hasColumn('ClassSession', 'OriginalSessionDate'));
        $this->assertTrue(Schema::hasColumn('ClassSession', 'OriginalStartTimeHM'));
    }

    // ---------------------------------------------------------------- CT-4

    /** CT-4: leave on an already-moved occurrence: exactly one live row for that slot, no deduction. */
    public function test_ct4_leave_on_a_moved_occurrence_keeps_one_live_row_and_does_not_deduct(): void
    {
        $ctx = $this->seedSeries(withHistory: false);
        $this->reschedule($ctx['token'], $ctx['course'], self::TUE, self::WED)->assertOk();
        $before = StudentClass::where('ID', $ctx['course'])->first(['UsedSessions', 'RemainingSessions'])->toArray();

        $this->api($ctx['teacherToken'])->postJson('/api/v1/attendance', [
            'StudentID' => $ctx['student'], 'StudentClassID' => $ctx['course'],
            'ClassSessionID' => $ctx['tue']->id, 'Status' => 'leave', 'mark_mode' => 'arrival',
        ])->assertCreated();

        $this->assertSame('leave', strtolower((string) ClassSession::findOrFail($ctx['tue']->id)->Status));
        $this->assertSame(self::WED, $this->dateOf($ctx['tue']->id), 'the leave is on the moved row, same id');
        $this->assertSame(0, $this->sessionsAt($ctx['course'], self::TUE, '16:30'), 'nothing at the vacated slot');
        $liveAtWed = ClassSession::where('StudentClassID', $ctx['course'])->whereDate('SessionDate', self::WED)
            ->whereRaw("LOWER(Status) <> 'cancelled'")->count();
        $this->assertSame(1, $liveAtWed, 'exactly one live row on the moved slot');
        $after = StudentClass::where('ID', $ctx['course'])->first(['UsedSessions', 'RemainingSessions'])->toArray();
        $this->assertSame($before, $after, 'leave does not deduct');
    }

    // ---------------------------------------------------------------- CT-5

    /** CT-5: reassignContract: each contract's expansion and the duplicate count before/after. */
    public function test_ct5_reassign_contract_keeps_the_active_lesson_out_of_the_source_plan(): void
    {
        $ctx = $this->seedSeries();
        // Second contract, same student + subject, Wednesday series (so Tue is off-series there).
        $new = $this->makeCourse($ctx['student'], $ctx['teacher'], ['week' => 3, 'time' => '16:30:00']);
        foreach (['2026-06-24', '2026-07-01', '2026-07-08'] as $d) {
            $this->mkSession($new, $d, 'attended');
        }

        $oldBefore = $this->previewStates($ctx['course']);
        $this->assertSame('exists', $oldBefore[self::TUE.'|16:30'] ?? null);

        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$ctx['tue']->id}/reassign-contract", [
            'new_student_class_id' => $new, 'reason' => 'ct5',
        ])->assertOk();

        $this->assertSame($new, (int) ClassSession::findOrFail($ctx['tue']->id)->StudentClassID);
        $live = ClassSession::whereIn('StudentClassID', [$ctx['course'], $new])->whereDate('SessionDate', self::TUE)
            ->whereRaw('SUBSTRING(StartTime,1,5) = ?', ['16:30'])->whereRaw("LOWER(Status) <> 'cancelled'")->count();
        $this->assertSame(1, $live, 'one live row for the lesson across both contracts');

        $key = self::TUE.'|16:30';
        $this->assertSame('exists', $this->previewStates($ctx['course'])[$key]);
        $this->assertArrayNotHasKey($key, $this->previewStates($new));
        $this->assertSame(0, $this->sessionsAt($ctx['course'], self::TUE, '16:30'));
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update(['Status' => 'cancelled']);
        $this->assertSame('planned_covered', $this->previewStates($ctx['course'])[$key]);
    }

    public static function incompleteTransferHistory(): array
    {
        return [
            'missing all updates' => ['missing'],
            'entry does not reach the current minute' => ['discontinuous'],
            'older update missing' => ['partial'],
            'invalid calendar day' => ['invalid'],
            'missing update to another contract weekday' => ['missing', '2026-07-22'],
            'older update to another contract weekday missing' => ['partial', '2026-07-22'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incompleteTransferHistory')]
    public function test_ct5_unproven_transfer_cannot_borrow_the_receivers_week(string $defect, string $destination = '2026-07-21'): void
    {
        $ctx = $this->seedSeries();
        $original = $ctx['course'];
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        if ($destination === '2026-07-22') {
            DB::table('StudentClass')->whereIn('ID', [$original, $other])->update(['week1' => 3, 'time1' => '16:30:00']);
        }
        $lesson = $ctx['tue'];
        DB::table('ClassSession')->where('id', $lesson->id)->update([
            'OriginalSessionDate' => self::TUE, 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$lesson->id}/reassign-contract", [
            'new_student_class_id' => $other, 'reason' => 'ct5 old incomplete transfer',
        ])->assertOk();
        $this->reschedule($ctx['token'], $other, self::TUE, $destination)->assertOk();
        $source = $this->previewStates($original);
        $this->assertSame('exists', $source[self::TUE.'|16:30']);
        $this->assertSame('planned_covered', $source[$destination.'|16:30']);
        $audit = DB::table('schedule_audit_logs')->where('session_id', $lesson->id)->where('action_type', 'update');
        $this->assertGreaterThan(0, (clone $audit)->count());
        if ($defect === 'discontinuous') {
            $audit->update(['new_data->SessionDate' => '2026-07-23']);
        } elseif ($defect === 'invalid') {
            $audit->update(['old_data->SessionDate' => '2026-02-30']);
        } else {
            $audit->delete();
        }
        $live = $destination;
        if ($defect === 'partial') {
            $this->reschedule($ctx['token'], $other, $live, '2026-07-28')->assertOk();
            $live = '2026-07-28';
        }

        $today = Carbon::parse('2026-07-13', 'Asia/Taipei');
        $count = DB::table('ClassSession')->count();
        $p = app(PreviewSessionHorizonService::class)->preview($original, null, $today)['preview'];
        $this->assertFalse($p['auto_ensure_eligible']);
        $this->assertSame(CommitmentReasonCodes::BLOCK_COMMITMENT_CONFLICT, $p['primary_reason']);
        $this->assertSame('transfer_slot_unverified', $p['detail']);
        $this->assertSame([], $p['occurrences']);
        $this->assertSame('exists', $this->previewStates($other)[$live.'|16:30']);
        $result = app(EnsureSessionHorizonService::class)->ensure($original, null, $today);
        $this->assertTrue($result['ensure']['blocked']);
        $this->assertSame($count, DB::table('ClassSession')->count());
        // Old ambiguous lessons outside the horizon do not block future work.
        $later = app(PreviewSessionHorizonService::class)->preview($original, null, $today->copy()->addWeeks(4))['preview'];
        $this->assertNotSame('transfer_slot_unverified', $later['detail'] ?? null);
    }

    public function test_ct5_receiver_move_to_next_week_does_not_rebook_the_source_series(): void
    {
        $ctx = $this->seedSeries();
        $original = $ctx['course'];
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $lesson = $ctx['tue'];
        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$lesson->id}/reassign-contract", [
            'new_student_class_id' => $other, 'reason' => 'ct5 before move',
        ])->assertOk();
        $this->reschedule($ctx['token'], $other, self::TUE, '2026-07-21')->assertOk();
        $source = $this->previewStates($original);
        $this->assertSame('planned_covered', $source['2026-07-21|16:30'], 'the new owner moved this lesson, not the next occurrence');
        $this->assertSame('exists', $source[self::TUE.'|16:30']);
        $this->assertSame('exists', $this->previewStates($other)['2026-07-21|16:30']);
        $this->reschedule($ctx['token'], $other, '2026-07-21', '2026-07-28')->assertOk();
        $source = $this->previewStates($original);
        $this->assertSame('exists', $source[self::TUE.'|16:30']);
        $this->assertSame('planned_covered', $source['2026-07-21|16:30']);
        $this->assertSame('planned_covered', $source['2026-07-28|16:30']);
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'cancelled']);
        $this->assertSame('planned_covered', $this->previewStates($original)[self::TUE.'|16:30']);
    }

    public function test_ct5_receiver_moves_after_a_weekly_rebuild_keep_the_actual_transfer_minute(): void
    {
        $ctx = $this->seedSeries();
        $original = $ctx['course'];
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $lesson = $ctx['tue'];
        DB::table('StudentClass')->where('ID', $original)->update(['week1' => 3, 'time1' => '16:30:00']);
        DB::table('ClassSession')->where('id', $lesson->id)->update([
            'SessionDate' => self::WED, 'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$lesson->id}/reassign-contract", [
            'new_student_class_id' => $other, 'reason' => 'ct5 changed before transfer',
        ])->assertOk();
        $this->reschedule($ctx['token'], $other, self::WED, '2026-07-21')->assertOk();
        $source = $this->previewStates($original);
        $this->assertSame('exists', $source[self::WED.'|16:30'], 'preserve the handoff, not the birth or current day');
        $this->assertSame('planned_covered', $source['2026-07-28|16:30']);
        $this->assertSame('planned_covered', $source['2026-07-21|16:30']);
    }

    public function test_ct5_moves_by_three_owners_do_not_spend_the_last_owners_week_on_the_first_course(): void
    {
        $ctx = $this->seedSeries();
        $original = $ctx['course'];
        $middle = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $lesson = $ctx['tue'];
        DB::table('StudentClass')->where('ID', $original)->update(['week1' => 3, 'time1' => '16:30:00']);
        DB::table('ClassSession')->where('id', $lesson->id)->update([
            'SessionDate' => self::WED, 'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->reschedule($ctx['token'], $original, self::WED, self::THU)->assertOk();
        $move = fn (int $dest) => $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$lesson->id}/reassign-contract", [
            'new_student_class_id' => $dest, 'reason' => 'ct5 after move',
        ])->assertOk();
        $move($middle);
        $this->reschedule($ctx['token'], $middle, self::THU, '2026-07-17')->assertOk();
        $move($other);
        $this->reschedule($ctx['token'], $other, '2026-07-17', '2026-07-21')->assertOk();
        $source = $this->previewStates($original);
        $this->assertSame('exists', $source[self::WED.'|16:30']);
        $this->assertSame('planned_covered', $source['2026-07-21|16:30']);
        $this->assertSame('planned_covered', $source['2026-07-28|16:30']);
        $this->assertSame('exists', $this->previewStates($other)['2026-07-21|16:30']);
    }


    public function test_ct5_an_intermediate_owners_booking_uses_its_own_transfer_time(): void
    {
        $ctx = $this->seedSeries();
        $middle = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $last = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $id = $ctx['tue']->id;
        $move = fn (int $dest) => $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$id}/reassign-contract", [
            'new_student_class_id' => $dest, 'reason' => 'ct5 successive switches',
        ])->assertOk();
        $move($middle);
        Carbon::setTestNow(now()->addHour());
        $this->reschedule($ctx['token'], $middle, self::TUE, self::WED)->assertOk();
        Carbon::setTestNow(now()->addHour());
        $move($last);
        Carbon::setTestNow(now()->addHour());
        $this->reschedule($ctx['token'], $last, self::WED, '2026-07-21')->assertOk();
        $this->assertSame('exists', $this->previewStates($middle)[self::TUE.'|16:30'], 'a later handoff cannot erase the middle course decision');
        foreach ([$ctx['course'], $middle] as $owner) {
            $this->assertSame('planned_covered', $this->previewStates($owner)['2026-07-21|16:30']);
        }
    }


    public function test_ct5_consecutive_transfers_keep_a_move_on_its_own_series_only(): void
    {
        $ctx = $this->seedSeries();
        $origin = $ctx['course'];
        $middle = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $final = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $item = $ctx['tue'];
        $this->reschedule($ctx['token'], $origin, self::TUE, self::THU)->assertOk();
        $move = fn (int $dest) => $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$item->id}/reassign-contract", [
            'new_student_class_id' => $dest, 'reason' => 'ct5 chain',
        ])->assertOk();
        $move($middle);
        $move($final);
        $key = self::TUE.'|16:30';
        $this->assertSame('planned_covered', $this->previewStates($middle)[$key], 'a transfer does not book the same series on every contract');
        $this->assertSame('planned_covered', $this->previewStates($final)[$key]);
        $this->assertSame('exists', $this->previewStates($origin)[$key], 'the original lesson is still held by this student');
        $move($origin);
        $this->assertSame('exists', $this->previewStates($origin)[$key]);
        $this->assertSame('planned_covered', $this->previewStates($middle)[$key]);
        $this->assertSame('planned_covered', $this->previewStates($final)[$key]);
    }

    public function test_ct5_transfer_chain_must_be_contiguous_and_end_on_the_current_contract(): void
    {
        $ctx = $this->seedSeries();
        $origin = $ctx['course'];
        $middle = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $final = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $unrelated = $this->makeCourse($ctx['student'], $ctx['teacher']);
        $id = $ctx['tue']->id;
        DB::table('ClassSession')->where('id', $id)->update(['StudentClassID' => $final, 'SessionDate' => self::THU,
            'OriginalSessionDate' => self::TUE, 'OriginalStartTimeHM' => '16:30']);
        $append = fn (int $from, int $to) => DB::table('class_session_reassignments')->insertGetId([
            'class_session_id' => $id, 'old_student_class_id' => $from, 'new_student_class_id' => $to,
            'reason' => 'historical', 'created_at' => now(),
        ]);
        $append($origin, $middle);
        $last = $append($unrelated, $final);
        $key = self::TUE.'|16:30';
        foreach ([$origin, $middle, $unrelated, $final] as $course) {
            $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a partial history cannot prove the old origin');
        }
        DB::table('class_session_reassignments')->where('id', $last)->update(['old_student_class_id' => $middle]);
        $this->assertSame('exists', $this->previewStates($origin)[$key]);
        $this->assertSame('planned_covered', $this->previewStates($middle)[$key]);
        $this->assertSame('planned_covered', $this->previewStates($final)[$key]);
    }

    public function test_ct5_transferred_move_keeps_the_rebuilt_slot_only_on_the_source_course(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $item = $this->mkSession($course, self::WED, 'scheduled');
        DB::table('ClassSession')->where('id', $item->id)->update([
            'OriginalSessionDate' => '2026-07-28', 'OriginalStartTimeHM' => '16:30',
        ]);
        $this->reschedule($ctx['token'], $course, self::WED, self::THU)->assertOk();
        $this->reschedule($ctx['token'], $course, self::THU, '2026-07-17')->assertOk();
        $this->api($ctx['token'])->postJson("/api/v1/class-sessions/{$item->id}/reassign-contract", [
            'new_student_class_id' => $other, 'reason' => 'ct5 rebuilt move',
        ])->assertOk();
        $states = $this->previewStates($course);
        $this->assertSame('exists', $states[self::WED.'|16:30'], 'the actual booking left the Wednesday series');
        $this->assertSame('planned_covered', $states['2026-07-28|16:30']);
        $this->assertSame('planned_covered', $this->previewStates($other)['2026-07-28|16:30'], 'no origin was booked on the recipient series');
        DB::table('ClassSession')->where('id', $item->id)->update(['Status' => 'cancelled']);
        $this->assertSame('planned_covered', $this->previewStates($course)[self::WED.'|16:30']);
    }

    public function test_ct5_linked_transfer_still_covers_the_horizon_if_both_visible_dates_are_outside_it(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $other = $this->makeCourse($ctx['student'], $ctx['teacher']);
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        $item = $this->mkSession($other, '2026-09-03', 'scheduled');
        DB::table('ClassSession')->where('id', $item->id)->update([
            'OriginalSessionDate' => '2026-09-22', 'OriginalStartTimeHM' => '16:30',
        ]);
        $root = DB::table('schedules')->insertGetId($this->scheduleRow($course, self::WED, '16:30', 'rescheduled'));
        DB::table('schedules')->insert($this->scheduleRow($course, '2026-09-03', '16:30', 'scheduled') + ['original_schedule_id' => $root]);
        $key = self::WED.'|16:30';
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'an unrelated lesson cannot validate a move');
        $log = ['class_session_id' => $item->id, 'old_student_class_id' => $course, 'new_student_class_id' => $other,
            'reason' => 'move', 'created_at' => now()];
        DB::table('class_session_reassignments')->insert($log);
        $this->assertSame('exists', $this->previewStates($course)[$key]);
        DB::table('class_session_reassignments')->insert(array_replace($log, [
            'old_student_class_id' => $other, 'new_student_class_id' => $course,
        ]));
        $this->assertSame('planned_covered', $this->previewStates($course)[$key], 'a stale transfer is not evidence');
    }

    public function test_ct5_a_weekly_rebuild_then_transfer_only_reserves_the_actual_source_slot(): void
    {
        $ctx = $this->seedSeries();
        $course = $ctx['course'];
        $new = $this->makeCourse($ctx['student'], $ctx['teacher']);
        DB::table('StudentClass')->where('ID', $course)->update(['week1' => 3, 'time1' => '16:30:00']);
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update([
            'StudentClassID' => $new, 'SessionDate' => self::WED,
            'OriginalSessionDate' => '2026-07-21', 'OriginalStartTimeHM' => '16:30',
        ]);
        DB::table('class_session_reassignments')->insert([
            'class_session_id' => $ctx['tue']->id, 'old_student_class_id' => $course,
            'new_student_class_id' => $new, 'reason' => 'new term', 'created_at' => now(),
        ]);
        $states = $this->previewStates($course);
        $this->assertSame('exists', $states[self::WED.'|16:30']);
        $this->assertSame('planned_covered', $states['2026-07-21|16:30']);
    }

    public function test_ct5_a_different_contract_or_stale_transfer_log_cannot_hide_a_lesson(): void
    {
        $ctx = $this->seedSeries();
        $new = $this->makeCourse($ctx['student'], $ctx['teacher']);
        DB::table('ClassSession')->where('id', $ctx['tue']->id)->update(['StudentClassID' => $new]);
        $key = self::TUE.'|16:30';
        $this->assertSame('planned_covered', $this->previewStates($ctx['course'])[$key], 'same student and time alone are not a transfer');
        $log = ['class_session_id' => $ctx['tue']->id, 'old_student_class_id' => $ctx['course'],
            'new_student_class_id' => $new, 'reason' => 'legacy', 'created_at' => now()];
        DB::table('class_session_reassignments')->insert($log);
        $this->assertSame('exists', $this->previewStates($ctx['course'])[$key]);
        $other = Student::create([
            'name' => 'OCC-'.uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        DB::table('StudentClass')->where('ID', $new)->update(['StudentID' => $other->id]);
        $this->assertSame('planned_covered', $this->previewStates($ctx['course'])[$key], 'a transfer cannot cross students');
        DB::table('StudentClass')->where('ID', $new)->update(['StudentID' => $ctx['student']]);
        DB::table('class_session_reassignments')->insert(array_replace($log, [
            'old_student_class_id' => $new, 'new_student_class_id' => $ctx['course'],
        ]));
        $this->assertSame('planned_covered', $this->previewStates($ctx['course'])[$key], 'history and current owner must match');
    }

    // ---------------------------------------------------------------- CT-6

    /** CT-6: series time change (syncFutureScheduledSessionTimes) leaves exception and taught sessions alone. */
    public function test_ct6_series_time_change_does_not_touch_exception_or_taught_sessions(): void
    {
        $ctx = $this->seedSeries(mode: 'count', withHistory: false);
        $plain = $ctx['tue']; // regular, scheduled, on-series
        $exception = $this->mkSession($ctx['course'], '2026-07-21', 'scheduled', '15:00:00', '17:00:00');
        DB::table('ClassSession')->where('id', $exception->id)->update(['IsContractException' => 1]);
        $taught = $this->mkSession($ctx['course'], '2026-07-28', 'attended');

        $slots = [['weekday' => 2, 'time' => '18:00', 'duration_minutes' => 120]];
        app(ContractSessionSchedule::class)->syncFutureScheduledSessionTimes($ctx['course'], $slots, 120);

        $hm = fn (int $id) => substr((string) ClassSession::findOrFail($id)->StartTime, 0, 5);
        $this->assertSame('18:00', $hm($plain->id), 'regular future session follows the new series time');
        $this->assertSame('15:00', $hm($exception->id), 'IsContractException session keeps its own time');
        $this->assertSame('16:30', $hm($taught->id), 'attended session is untouched');
        // P1 (#3857) adds the frozen original slot column.
        $this->assertTrue(Schema::hasColumn('ClassSession', 'OriginalStartTimeHM'));
    }

    // ---------------------------------------------------------------- CT-7

    /** CT-7: upsertSlot is idempotent per CURRENT slot, not per occurrence identity. */
    public function test_ct7_upsert_slot_is_idempotent_by_current_slot_only(): void
    {
        $ctx = $this->seedSeries(withHistory: false);
        $svc = app(ClassSessionMaterializationService::class);
        $slot = ['StudentClassID' => $ctx['course'], 'SessionDate' => self::TUE, 'StartTime' => '16:30:00', 'EndTime' => '18:30:00', 'Status' => 'scheduled'];

        $again = $svc->upsertSlot($slot);
        $this->assertFalse($again['created']);
        $this->assertSame($ctx['tue']->id, $again['session']->id, 'same current slot: same row');
        $this->assertSame(1, $this->sessionsAt($ctx['course'], self::TUE, '16:30'));

        // Identity version: the same series occurrence, after it moved, is materialized as a SECOND row.
        $this->reschedule($ctx['token'], $ctx['course'], self::TUE, self::WED)->assertOk();
        $second = $svc->upsertSlot($slot);

        // DOCUMENTS CURRENT BUG (F3), fixed in P1+P6: idempotency key is the current slot, so the original
        // slot of a moved occurrence creates a duplicate; the identity unique index (P6) will reject it.
        $this->assertTrue($second['created'], 'CURRENT: a second ClassSession is created for the same occurrence');
        $this->assertNotSame($ctx['tue']->id, $second['session']->id);
        $this->assertSame(2, ClassSession::where('StudentClassID', $ctx['course'])
            ->whereIn(DB::raw('DATE(SessionDate)'), [self::TUE, self::WED])->count());
    }

    // ------------------------------------------------------------ helpers

    /** @return array<string,string> "date|HH:MM" => state */
    private function previewStates(int $courseId): array
    {
        $dto = app(PreviewSessionHorizonService::class)->preview($courseId, null, Carbon::parse('2026-07-13', 'Asia/Taipei'));
        $this->assertTrue($dto['preview']['ok']);
        $this->assertSame(CommitmentReasonCodes::CLASS_EXPLICIT, $dto['preview']['classification']);
        $out = [];
        foreach ($dto['preview']['occurrences'] as $o) {
            $out[$o['date'].'|'.$o['start_hm']] = $o['state'];
        }

        return $out;
    }

    private function sessionsAt(int $courseId, string $date, string $hm): int
    {
        return ClassSession::where('StudentClassID', $courseId)->whereDate('SessionDate', $date)
            ->whereRaw('SUBSTRING(StartTime,1,5) = ?', [$hm])->count();
    }

    private function dateOf(int $sessionId): string
    {
        return substr((string) ClassSession::findOrFail($sessionId)->SessionDate, 0, 10);
    }

    private function api(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    private function teacherListToday(string $token, string $date)
    {
        return $this->api($token)->getJson("/api/v1/class-sessions?start={$date}&end={$date}&per_page=100");
    }

    private function reschedule(string $token, int $course, string $oldDate, string $newDate)
    {
        return $this->api($token)->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $course, 'old_date' => $oldDate, 'old_start_time' => '16:30',
            'new_date' => $newDate, 'start_time' => '16:30', 'end_time' => '18:30', 'ensure_schedule_exception' => true,
        ]);
    }

    /** @return array<string,mixed> */
    private function scheduleRow(int $course, string $date, string $start, string $status): array
    {
        return [
            'student_id' => (int) StudentClass::where('ID', $course)->value('StudentID'),
            'teacher_id' => (int) StudentClass::where('ID', $course)->value('TeacherID'),
            'subject' => 'Math', 'day_of_week' => Carbon::parse($date)->dayOfWeekIso,
            'start_time' => $start, 'end_time' => '18:30', 'duration_hours' => 2, 'class_type' => 'one_on_one',
            'status' => $status, 'type' => 'normal', 'deduction' => 0, 'branch_id' => 1,
            'schedule_date' => $date, 'student_course_id' => $course,
            'created_at' => now(), 'updated_at' => now(),
        ];
    }

    private function user(string $type, bool $admin, string $tag): User
    {
        $u = User::create([
            'LoginName' => "occ-{$tag}-".uniqid().'@example.com', 'Name' => $tag, 'PSW' => 'x', 'type' => $type,
            'phone' => '09'.random_int(10000000, 99999999), 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $u->id, 'Admin' => $admin ? 1 : 0, 'Approved' => 1]);

        return $u;
    }

    private function token(User $u): string
    {
        $t = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $u->id, 'token' => $t, 'expires_at' => now()->addDay()]);

        return $t;
    }

    private function makeCourse(int $studentId, int $teacherId, array $over = []): int
    {
        return (int) StudentClass::create(array_merge([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacherId,
            'ClassType' => 'one_on_one', 'by1' => 1, 'Period' => 4, 'StartDate' => '2026-05-01', 'EndDate' => '2026-12-31',
            'TotalHours' => 20, 'SessionCount' => 20, 'SessionDuration' => 120, 'RemainingSessions' => 8, 'UsedSessions' => 0,
            'Charge' => 0, 'Pay' => 0, 'Paid' => 1, 'Rate' => 500, 'Stop' => 0, 'MDate' => now(),
            'ScheduleMode' => 'count', 'week' => 2, 'time' => '16:30:00',
        ], $over))->ID;
    }

    private function mkSession(int $course, string $date, string $status, string $start = '16:30:00', string $end = '18:30:00'): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end,
            'Status' => $status, 'IsContractException' => 0,
        ]);
    }

    /** @return array<string,mixed> */
    private function seedSeries(string $mode = 'count', bool $withHistory = true): array
    {
        $director = $this->user('A', true, 'dir');
        $teacher = $this->user('T', false, 'tea');
        $sub = $this->user('T', false, 'sub');
        $student = Student::create([
            'name' => 'OCC-'.uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $course = $this->makeCourse((int) $student->id, (int) $teacher->id, ['ScheduleMode' => $mode]);
        if ($withHistory) {
            foreach (['2026-06-23', '2026-06-30', '2026-07-07'] as $d) {
                $this->mkSession($course, $d, 'attended');
            }
        }

        return [
            'token' => $this->token($director), 'teacherToken' => $this->token($teacher),
            'teacher' => (int) $teacher->id, 'sub' => (int) $sub->id, 'student' => (int) $student->id,
            'course' => $course, 'tue' => $this->mkSession($course, self::TUE, 'scheduled'),
        ];
    }

    public function test_ct1_past_unlinked_lesson_cannot_silently_decide_a_future_week(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Taipei'));
        $previousTuesday = '2026-07-07';
        $pastWednesday = '2026-07-08';
        $weeklyReflow = $this->seedSeries(withHistory: false);
        $earlyMove = $this->seedSeries(withHistory: false);
        $fixtures = [$weeklyReflow, $earlyMove];
        $tuesdaySlot = ['weekday' => 2, 'time' => '16:30'];
        $wednesdaySlot = ['weekday' => 3, 'time' => '16:30'];

        foreach ($fixtures as $ctx) {
            $previous = $this->mkSession($ctx['course'], $previousTuesday, 'scheduled');
            foreach ([$previous->id => $previousTuesday, $ctx['tue']->id => self::TUE] as $id => $date) {
                DB::table('ClassSession')->where('id', $id)->update([
                    'OriginalSessionDate' => $date,
                    'OriginalStartTimeHM' => '16:30',
                ]);
            }
            DB::table('StudentClass')->where('ID', $ctx['course'])->update(['week1' => 3, 'time1' => '16:30:00']);
        }

        // Exercise the weekly reflow service directly after saving the new series slots.
        $sync = app(ContractSessionSchedule::class);
        $this->assertSame(1, $sync->syncFutureScheduledSessionTimes(
            $weeklyReflow['course'], [$tuesdaySlot, $wednesdaySlot], 120,
        ));

        // The optional atomic flag is omitted to exercise the supported API path without a dated move chain.
        $this->api($earlyMove['token'])->postJson('/api/v1/learning-records/reschedule-session', [
            'student_class_id' => $earlyMove['course'],
            'old_date' => self::TUE,
            'old_start_time' => '16:30',
            'new_date' => $pastWednesday,
            'start_time' => '16:30',
            'end_time' => '18:30',
        ])->assertOk()->assertJsonPath('session_id', (int) $earlyMove['tue']->id);

        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'Asia/Taipei'));
        foreach ($fixtures as $ctx) {
            DB::table('StudentClass')->where('ID', $ctx['course'])->update(['week1' => null, 'time1' => null]);
            $this->assertSame(0, $sync->syncFutureScheduledSessionTimes($ctx['course'], [$tuesdaySlot], 120));
            $this->assertDatabaseHas('ClassSession', [
                'id' => $ctx['tue']->id,
                'StudentClassID' => $ctx['course'],
                'SessionDate' => $pastWednesday,
                'StartTime' => '16:30:00',
                'Status' => 'scheduled',
                'IsContractException' => 0,
                'OriginalSessionDate' => self::TUE,
                'OriginalStartTimeHM' => '16:30',
            ]);
            $this->assertSame(0, $this->sessionsAt($ctx['course'], self::TUE, '16:30'));
            $this->assertDatabaseMissing('schedules', ['student_course_id' => $ctx['course']]);
        }


        // Moving a single lesson forward and rebuilding the weekly series can leave identical data.
        // Neither permits a claim that the week is covered, or a second booking.
        $today = Carbon::parse('2026-07-13', 'Asia/Taipei');
        $before = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        foreach ($fixtures as $ctx) {
            $dto = app(PreviewSessionHorizonService::class)->preview($ctx['course'], null, $today)['preview'];
            $this->assertFalse($dto['auto_ensure_eligible']);
            $this->assertSame(CommitmentReasonCodes::BLOCK_COMMITMENT_CONFLICT, $dto['primary_reason']);
            $this->assertSame('past_slot_unverified', $dto['detail']);
            $this->assertSame([], $dto['occurrences']);
            $this->assertNull($dto['pool_projection']);
            $result = app(EnsureSessionHorizonService::class)->ensure($ctx['course'], null, $today);
            $this->assertTrue($result['ensure']['blocked']);
            $later = app(PreviewSessionHorizonService::class)->preview($ctx['course'], null, $today->copy()->addWeeks(2))['preview'];
            $this->assertNotSame('past_slot_unverified', $later['detail'] ?? null);
        }
        $this->assertSame($before, DB::table('ClassSession')->orderBy('id')->get()->toJson());

        // The exact minute matters. An obsolete time cannot hide or block a current candidate.
        DB::table('ClassSession')->where('id', $weeklyReflow['tue']->id)->update(['OriginalStartTimeHM' => '15:00']);
        $key = self::TUE.'|16:30';
        $this->assertSame('planned_covered', $this->previewStates($weeklyReflow['course'])[$key]);
        // A real lesson or an explicit move independently accounts for the slot.
        $this->mkSession($earlyMove['course'], self::TUE, 'scheduled');
        $this->assertSame('exists', $this->previewStates($earlyMove['course'])[$key]);
    }

    public function test_ct1_linked_early_move_needs_no_manual_verification(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-06 10:00:00', 'Asia/Taipei'));
        $ctx = $this->seedSeries(withHistory: false);
        $this->reschedule($ctx['token'], $ctx['course'], self::TUE, '2026-07-08')->assertOk();
        Carbon::setTestNow(Carbon::parse('2026-07-13 10:00:00', 'Asia/Taipei'));
        $this->assertSame('exists', $this->previewStates($ctx['course'])[self::TUE.'|16:30']);
    }
}
