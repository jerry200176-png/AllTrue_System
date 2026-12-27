<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\PackageSessionLedger;
use App\Models\SessionDeductionLedger;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ClassSessionMaterializationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * In-app #410 / #4152: a leave on an old contract whose tail would land in a pre-created renewal.
 * Old contract: Tuesdays 2026-11-03 … 11-24 (4 lessons). Renewal: Tuesdays 12-01 … 12-22 (4 lessons).
 * Leave on 11-17 → the tail takes 12-01, the renewal shifts one week back, ending 12-29.
 */
class LeaveSuccessorShiftTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENT = 88410;
    private const TEACHER = 7410;

    private string $token;
    private int $old;
    private int $renewal;
    /** @var array<string, int> */
    private array $sessions = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-01 10:00:00', 'Asia/Taipei'));
        config(['perfflags.leave_successor_shift_apply_enabled' => true]);
        $this->token = $this->directorToken();
        $this->student(self::STUDENT);
        $this->old = $this->course(self::STUDENT, '2026-11-03', '2026-11-24');
        $this->renewal = $this->course(self::STUDENT, '2026-12-01', '2026-12-22');
        foreach (['2026-11-03', '2026-11-10', '2026-11-17', '2026-11-24'] as $d) {
            $this->sessions[$d] = $this->lesson($this->old, $d);
        }
        foreach (['2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'] as $d) {
            $this->sessions[$d] = $this->lesson($this->renewal, $d);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_preview_lists_every_move_and_apply_shifts_the_renewal_once(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $before = $this->fingerprint();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $preview->assertJsonPath('applicable', true)->assertJsonPath('eligible', true)->assertJsonPath('apply_enabled', true)->assertJsonPath('blockers', []);
        $moves = $preview->json('moves');
        $this->assertSame(['date' => '2026-12-01', 'start' => '19:00:00', 'end' => '21:00:00'], $moves[0]['to']);
        $this->assertSame('old_tail', $moves[0]['role']);
        $this->assertSame(
            ['2026-12-01>2026-12-08', '2026-12-08>2026-12-15', '2026-12-15>2026-12-22', '2026-12-22>2026-12-29'],
            array_map(fn ($m) => $m['from']['date'] . '>' . $m['to']['date'], array_slice($moves, 1))
        );
        $preview->assertJsonPath('old_end_date', '2026-12-01')->assertJsonPath('successor_end_date', '2026-12-29');
        $this->assertSame($before, $this->fingerprint(), 'preview must not write');

        $applied = $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $applied->assertJsonPath('applied', true);
        foreach (array_slice($moves, 1) as $move) { // #4210 P2-1: the provenance Q9 undo reads
            $this->assertStringContainsString('successor-shift-after-leave:ls=' . $leaveId . ':from=' . $move['from']['date'] . 'T' . $move['from']['start'] . ':end=' . $move['from']['end'],
                (string) DB::table('ClassSession')->where('id', $move['session_id'])->value('Note'));
        }
        $this->assertTrue(DB::table('ClassSession')->where('StudentClassID', $this->old)->where('Note', 'like', '%:ls=' . $leaveId . ':succ=' . $this->renewal . ':n=4%')->exists());

        $this->assertSame('leave', DB::table('ClassSession')->where('id', $leaveId)->value('Status'));
        $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29'], $this->liveDates($this->renewal));
        $this->assertSame(['2026-11-03', '2026-11-10', '2026-11-24', '2026-12-01'], $this->liveDates($this->old));
        $this->assertSame('2026-12-01', substr((string) DB::table('StudentClass')->where('ID', $this->old)->value('EndDate'), 0, 10));
        $this->assertSame('2026-12-29', substr((string) DB::table('StudentClass')->where('ID', $this->renewal)->value('EndDate'), 0, 10));
        // No ledger row and no counter change on either contract: never deduct across contracts.
        $this->assertSame(0, SessionDeductionLedger::query()->count());
        $this->assertSame([4, 0], $this->counters($this->old));
        $this->assertSame([4, 0], $this->counters($this->renewal));
        $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $leaveId)->where('Status', 'leave')->count());

        $after = $this->fingerprint();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])
            ->assertOk()->assertJsonPath('already_applied', true);
        $this->assertSame($after, $this->fingerprint(), 'a repeated apply writes nothing');
    }

    public function test_shift_checks_the_teacher_resolved_at_the_written_destination(): void
    {
        config(['feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2' => false]);
        $assignment = DB::table('schedules')->insertGetId([
            'student_id' => self::STUDENT, 'student_course_id' => $this->renewal,
            'teacher_id' => self::TEACHER, 'branch_id' => 1, 'schedule_date' => '2026-12-22',
            'day_of_week' => 2, 'subject' => 'synthetic', 'start_time' => '19:00', 'end_time' => '21:00',
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled', 'type' => 'normal', 'deduction' => 0,
        ]);
        $row = (array) DB::table('schedules')->where('id', $assignment)->first();
        unset($row['id']);
        DB::table('schedules')->insert(array_replace($row, ['teacher_id' => self::TEACHER + 1, 'original_schedule_id' => $assignment]));
        $this->student(88412);
        $other = $this->course(88412, '2026-12-29', '2026-12-29');
        $occupied = $this->lesson($other, '2026-12-29');
        $leaveId = $this->sessions['2026-11-17'];
        $before = $this->undoSnapshot();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertStatus(422);
        $this->assertSame($before, $this->undoSnapshot(), 'destination conflict must leave all authoritative records unchanged');

        DB::table('ClassSession')->where('id', $occupied)->delete();
        DB::table('StudentClass')->where('ID', $other)->update(['Stop' => 1]);
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', true);
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $this->assertDatabaseHas('ClassSession', ['id' => $this->sessions['2026-12-22'], 'SessionDate' => '2026-12-29']);
        $this->assertDatabaseHas('schedules', ['original_schedule_id' => $assignment, 'schedule_date' => '2026-12-22', 'teacher_id' => self::TEACHER + 1]);
        $this->assertSame(self::TEACHER, app(\App\Services\SubstituteScheduleService::class)
            ->teacherForOccurrence($this->renewal, '2026-12-29', self::TEACHER, '19:00'));
    }

    /** @dataProvider ineligibleRenewalLessons */
    public function test_taught_deducted_or_evaluated_renewal_lesson_blocks_everything(string $kind): void
    {
        $target = $this->sessions['2026-12-08'];
        match ($kind) {
            'taught' => DB::table('ClassSession')->where('id', $target)->update(['Status' => 'completed']),
            'deducted' => SessionDeductionLedger::create(['student_class_id' => $this->renewal, 'class_session_id' => $target, 'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]),
            'evaluated' => LearningRecord::create(['StudentClassID' => $this->renewal, 'ClassSessionID' => $target, 'TeacherID' => self::TEACHER, 'Subject' => 'Math', 'Content' => 'ok', 'SessionDate' => '2026-12-08', 'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'approved']),
        };

        $this->assertBlockedWithoutWrites('ineligible', $target);
    }

    /** @return array<string, array{string}> */
    public static function ineligibleRenewalLessons(): array
    {
        return ['taught' => ['taught'], 'deducted' => ['deducted'], 'evaluated' => ['evaluated']];
    }

    /** @dataProvider conflicts */
    public function test_teacher_student_or_classroom_conflict_stops_the_whole_shift(string $kind): void
    {
        if ($kind === 'student') {
            $other = $this->course(self::STUDENT, '2026-12-29', '2026-12-29', ['SubjectID' => 2, 'TeacherID' => 7999]);
        } else {
            $this->student(88411);
            $extra = [];
            if ($kind === 'classroom') {
                $room = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'R410', 'capacity' => 2, 'created_at' => now(), 'updated_at' => now()]);
                $extra = ['room_id' => $room, 'ClassType' => 'one_on_three'];
                DB::table('StudentClass')->whereIn('ID', [$this->old, $this->renewal])->update($extra);
            }
            $other = $this->course(88411, '2026-12-29', '2026-12-29', $extra);
        }
        $this->lesson($other, '2026-12-29');

        $this->assertBlockedWithoutWrites($kind, null);
    }

    /** @return array<string, array{string}> */
    public static function conflicts(): array
    {
        return ['teacher' => ['teacher'], 'student' => ['student'], 'classroom' => ['classroom']];
    }

    public function test_stale_token_is_refused_without_writes(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-22'])->update(['StartTime' => '18:00:00', 'EndTime' => '20:00:00']);
        $before = $this->fingerprint();

        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertStatus(409);
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_failure_mid_apply_rolls_back_every_write(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $before = $this->fingerprint();
        $beforeArtifacts = $this->undoSnapshot();
        // The renewal rows move first; the tail write then fails. The planner's own student guard stays real.
        $this->mock(ClassSessionMaterializationService::class, function ($mock) {
            $mock->makePartial();
            $mock->shouldReceive('assertStudentSlotAvailableForSession')->andReturnNull();
            $mock->shouldReceive('upsertSlot')->andThrow(new \RuntimeException('simulated failure'));
        });
        $this->withoutExceptionHandling();
        try {
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token]);
            $this->fail('apply should have failed');
        } catch (\RuntimeException $e) {
            $this->assertSame('simulated failure', $e->getMessage());
        }

        $this->assertSame($before, $this->fingerprint());
        $this->assertSame($beforeArtifacts, $this->undoSnapshot(), 'the leave marker rolls back too');
        $this->assertSame(0, DB::table('StudentSingIn')->count());
    }

    public function test_apply_is_refused_without_writes_while_the_gate_is_off(): void
    {
        config(['perfflags.leave_successor_shift_apply_enabled' => false]); // the default until undo is guarded (Q9a)
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $before = $this->fingerprint();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertStatus(403)->assertJsonPath('message', '續約順延尚未開放（撤銷請假的保護尚未上線），未做任何變更');
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_preview_exposes_apply_capability_without_changing_the_plan_or_data(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $before = $this->fingerprint();
        config(['perfflags.leave_successor_shift_apply_enabled' => false]);
        $disabled = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()
            ->assertJsonPath('applicable', true)->assertJsonPath('eligible', true)->assertJsonPath('apply_enabled', false);
        config(['perfflags.leave_successor_shift_apply_enabled' => true]);
        $enabled = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('apply_enabled', true);
        $this->assertSame($disabled->json('preview_token'), $enabled->json('preview_token'));
        $this->assertSame($before, $this->fingerprint(), 'capability preview must not write or alter plan identity');
    }

    /** A closure-day bulk leave skips the lesson whose tail lands on the renewal, and says 續約順延 can be tried for it. */
    public function test_bulk_leave_marks_a_lesson_skipped_for_the_renewal_slot_as_shiftable(): void
    {
        $before = $this->fingerprint();
        $skipped = $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->postJson('/api/v1/schedules/bulk-leave', ['branch_id' => 1, 'start_date' => '2026-11-24', 'end_date' => '2026-11-24'])
            ->assertOk()->assertJsonPath('processed_count', 0)->json('skipped');
        $this->assertSame([[$this->old, $this->sessions['2026-11-24'], true]],
            array_map(fn (array $s) => [$s['course_id'], $s['class_session_id'], $s['renewal_shift']], $skipped));
        $this->assertSame($before, $this->fingerprint(), 'nothing is written');
        $this->shift('preview', ['class_session_id' => $skipped[0]['class_session_id']])->assertOk()->assertJsonPath('eligible', true);
    }

    /** In-app #433: a plain leave of the last lesson whose tail lands on the renewal said 「改選其他日期／時間」. A cancel has no tail (#6686). */
    public function test_plain_leave_into_the_renewal_slot_explains_the_tail_and_a_cancel_just_cancels(): void
    {
        $last = $this->sessions['2026-11-24'];
        $before = $this->fingerprint();
        $responses = [
            $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
                ->postJson('/api/v1/schedules/leave-by-session', ['class_session_id' => $last]),
            $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
                ->patchJson('/api/v1/class-sessions/' . $last, ['status' => 'leave']),
        ];
        foreach ($responses as $response) {
            $response->assertStatus(422)
                ->assertJsonPath('code', 'student_slot_conflict')
                ->assertJsonPath('session_date', '2026-12-01')
                ->assertJsonPath('conflict_course_id', $this->renewal);
            $this->assertStringContainsString('順延到 2026-12-01 19:00', (string) $response->json('message'));
            $this->assertStringNotContainsString('請改選其他日期', (string) $response->json('message'));
        }
        $this->assertSame($before, $this->fingerprint(), 'nothing is written');

        $rows = DB::table('ClassSession')->count();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->token])
            ->patchJson('/api/v1/class-sessions/' . $last, ['status' => 'cancelled'])->assertOk();
        $this->assertSame(['cancelled', $rows], [DB::table('ClassSession')->where('id', $last)->value('Status'), DB::table('ClassSession')->count()]);
    }

    public function test_not_applicable_when_the_tail_fits_before_the_renewal(): void
    {
        DB::table('ClassSession')->where('StudentClassID', $this->renewal)->delete();
        foreach (['2026-12-15', '2026-12-22'] as $d) {
            $this->lesson($this->renewal, $d);
        }

        $this->shift('preview', ['class_session_id' => $this->sessions['2026-11-17']])
            ->assertOk()->assertJsonPath('applicable', false);
    }

    /** #4210 Q9: refuse before changing any artifact. @dataProvider undoShiftCases */
    public function test_undo_after_successor_shift_is_refused_without_writes(string $entry, bool $consumed, bool $desync): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
        config(['perfflags.leave_successor_shift_apply_enabled' => false]);
        $marker = \App\Models\Schedule::create([
            'student_id' => self::STUDENT, 'student_course_id' => $this->old, 'teacher_id' => self::TEACHER,
            'branch_id' => 1, 'schedule_date' => '2026-11-17', 'day_of_week' => 2,
            'start_time' => '19:00', 'end_time' => '21:00', 'status' => 'leave', 'type' => 'regular',
        ]);
        if ($consumed) {
            Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'Asia/Taipei'));
            DB::table('ClassSession')->where('StudentClassID', $this->renewal)->update(['Status' => 'completed']);
            // Keep the synthetic login valid after advancing the clock.
            AuthToken::query()->update(['expires_at' => now()->addDay()]);
        }
        if ($desync) {
            DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'scheduled']);
        }
        $before = $this->undoSnapshot();
        $this->withToken($this->token)->postJson('/api/v1/schedules/leave-cascade-preview', [
            'action' => 'undo_leave', 'class_session_id' => $leaveId,
        ])->assertStatus(422)->assertJsonPath('code', 'undo_leave_successor_shift_active')
            ->assertJsonPath('affected_lessons.0.course_id', $this->renewal);
        $this->assertSame($before, $this->undoSnapshot());
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson($entry === 'schedule' ? '/api/v1/schedules/' . $marker->id . '/undo-leave' : '/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId]);
        $response->assertStatus(422)->assertJsonPath('code', 'undo_leave_successor_shift_active')
            ->assertJsonPath('affected_lessons.0.course_id', $this->renewal)
            ->assertJsonPath('affected_lessons.0.session_id', $this->sessions['2026-12-01'])
            ->assertJsonPath('affected_lessons.0.from.date', '2026-12-01')
            ->assertJsonPath('affected_lessons.0.to.date', '2026-12-08');
        $this->assertCount(4, $response->json('affected_lessons'));
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function undoShiftCases(): array
    {
        return [
            'session' => ['session', false, false],
            'schedule' => ['schedule', false, false],
            'past consumed renewal' => ['session', true, false],
            'desynced leave sign-in' => ['session', false, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ordinaryTails')]
    public function test_undo_matches_only_its_own_unused_tail(string $suffix, bool $remove, ?string $used = null, bool $edited = false): void
    {
        $leave = $this->sessions['2026-11-10'];
        $other = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->whereIn('id', [$leave, $other])->update(['Status' => 'leave']);
        $note = 'auto-extended-after-leave' . strtr($suffix, ['{id}' => (string) $leave, '{other}' => (string) $other]);
        // A real tail gets a creation snapshot. A later edit to an ordinary lesson is not such a receipt.
        $row = ClassSession::create(['StudentClassID' => $this->old, 'SessionDate' => '2026-11-30',
            'StartTime' => '19:00:00', 'EndTime' => '21:00:00', 'Status' => 'scheduled', 'Note' => $edited ? '' : $note]);
        $tail = (int) $row->id;
        DB::table('StudentClass')->where('ID', $this->old)->update(['EndDate' => '2026-11-30']);
        if ($edited) {
            $row->update(['Note' => $note]);
        }
        $body = ['class_session_id' => $leave];
        $this->withToken($this->token);
        $preview = '/api/v1/schedules/leave-cascade-preview';
        $write = '/api/v1/schedules/undo-leave-by-session';
        if ($used) {
            if ($used === 'record') {
                LearningRecord::create(['StudentClassID' => $this->old, 'ClassSessionID' => $tail, 'TeacherID' => self::TEACHER,
                    'Subject' => 'Math', 'Content' => 'ok', 'SessionDate' => '2026-11-24', 'StartTime' => '19:00:00',
                    'EndTime' => '21:00:00', 'Status' => 'approved']);
            } else {
                $this->seedLeaveEvidence($tail, $used);
            }
            $before = $this->undoSnapshot();
            $this->postJson($preview, $body + ['action' => 'undo_leave'])->assertStatus(422);
            $this->postJson($write, $body)->assertStatus(422);
            $this->assertSame($before, $this->undoSnapshot());
            return;
        }
        $before = $this->undoSnapshot();
        $this->postJson($preview, $body + ['action' => 'undo_leave'])->assertOk()
            ->assertJsonPath('warning', $remove ? null : 'tail_missing');
        $this->assertSame($before, $this->undoSnapshot());
        $this->postJson($write, $body)->assertOk()->assertJsonPath('warning', $remove ? null : 'tail_missing');
        $this->assertDatabaseHas('ClassSession', ['id' => $leave, 'Status' => 'scheduled']);
        $this->assertDatabaseHas('ClassSession', ['id' => $other, 'Status' => 'leave']);
        $this->assertSame(!$remove, DB::table('ClassSession')->where('id', $tail)->where('Note', $note)->exists());
        $this->assertSame($remove ? '2026-11-24' : '2026-11-30',
            substr(DB::table('StudentClass')->where('ID', $this->old)->value('EndDate'), 0, 10));
    }

    public function test_a_manual_lesson_cannot_be_created_with_a_reserved_tail_marker(): void
    {
        $this->withToken($this->token)->postJson("/api/v1/student-classes/{$this->old}/add-session", [
            'session_date' => '2026-11-30', 'start_time' => '16:00',
            'note' => 'auto-extended-after-leave:ld=2026-11-10:ls=' . $this->sessions['2026-11-10'],
        ])->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $this->old, 'SessionDate' => '2026-11-30']);
    }

    public static function ordinaryTails(): array
    {
        return [
            'another leave' => [':ld=2026-11-17:ls={other}', false],
            'misleading date and id prefix' => [':ld=2026-11-10:ls={id}0', false],
            'no unique owner' => ['', false],
            'date only' => [':ld=2026-11-10', true],
            'exact id' => [':ld=2026-11-10:ls={id}', true],
            'edited note on ordinary lesson' => [':ld=2026-11-10:ls={id}', false, null, true],
            'only a package ledger' => [':ld=2026-11-10:ls={id}', false, 'package'],
            'historical attendance' => [':ld=2026-11-10:ls={id}', false, 'voided'],
            'linked record' => [':ld=2026-11-10:ls={id}', false, 'record'],
            'linked attendance' => [':ld=2026-11-10:ls={id}', false, 'present'],
            'linked deduction' => [':ld=2026-11-10:ls={id}', false, 'ledger'],
        ];
    }

    /** #4210: an unrelated leave's provenance must not trap ordinary undo. */
    public function test_undo_without_its_own_active_shift_still_works(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'leave']);
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-01'])->update([
            'Note' => 'successor-shift-after-leave:ls=' . ($leaveId * 10) . ':from=2026-11-24T19:00',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertOk();
        $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $leaveId)->value('Status'));
    }

    /** #4212: legacy provenance without the original end time must fail closed. */
    public function test_incomplete_legacy_shift_provenance_blocks_undo(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'leave']);
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-01'])->update([
            'Note' => 'successor-shift-after-leave:ls=' . $leaveId . ':from=2026-12-01T19:00',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertStatus(422);
        $this->assertSame('leave', DB::table('ClassSession')->where('id', $leaveId)->value('Status'));
    }

    /** #4210: a locking Q9 read must see a shift committed after undo's repeatable-read snapshot. */
    public function test_undo_with_a_stale_snapshot_sees_the_committed_successor_shift(): void
    {
        $original = DB::getDefaultConnection();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(1, DB::transactionLevel());
        $userId = AuthToken::query()->where('token', $this->token)->value('user_id');
        // Publish synthetic fixtures to a second connection, then delete only our own
        // rows below. Re-migrating here would reapply earlier tests' leaked index flag.
        DB::commit();
        config(['database.connections.q9_stale_undo' => config('database.connections.' . $original)]);
        $undo = DB::connection('q9_stale_undo');
        $leaveId = $this->sessions['2026-11-17'];
        $renewalId = $this->sessions['2026-12-01'];
        try {
            $undo->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $undo->beginTransaction();
            $this->assertSame('', $undo->table('ClassSession')->where('id', $renewalId)->value('Note'));

            $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
            $before = $this->undoSnapshot();
            // Demonstrate the stale snapshot is real, not merely sequential requests.
            $this->assertSame('', $undo->table('ClassSession')->where('id', $renewalId)->value('Note'));
            DB::setDefaultConnection('q9_stale_undo');
            $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
                ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])
                ->assertStatus(422)->assertJsonPath('code', 'undo_leave_successor_shift_active')
                ->assertJsonPath('affected_lessons.0.session_id', $renewalId);
            DB::setDefaultConnection($original);
            $this->assertSame($before, $this->undoSnapshot());
        } finally {
            DB::setDefaultConnection($original);
            while ($undo->transactionLevel() > 0) {
                $undo->rollBack();
            }
            DB::purge('q9_stale_undo');
            $this->purgeCommittedFixtures((int) $userId);
            // Keep RefreshDatabase's existing teardown transaction balanced.
            DB::beginTransaction();
        }
    }

    /** #4210 review: mutable subjects must never hide exact leave provenance. @dataProvider changedSubjectCourses */
    public function test_subject_edits_do_not_hide_an_active_shift(string $which): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
        DB::table('StudentClass')->where('ID', $which === 'old' ? $this->old : $this->renewal)->update(['SubjectID' => 2]);
        $before = $this->undoSnapshot();
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])
            ->assertStatus(422)->assertJsonPath('affected_lessons.0.course_id', $this->renewal);
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function changedSubjectCourses(): array
    {
        return ['old subject changed' => ['old'], 'renewal subject changed' => ['renewal']];
    }

    /** #4210 review: restoring slots alone does not reconcile the contract boundary. @dataProvider renewalBoundaries */
    public function test_restored_slots_require_a_reconciled_renewal_boundary(bool $reconciled): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        foreach (array_slice($preview->json('moves'), 1) as $move) {
            DB::table('ClassSession')->where('id', $move['session_id'])->update([
                'SessionDate' => $move['from']['date'], 'StartTime' => $move['from']['start'], 'EndTime' => $move['from']['end'],
            ]);
        }
        if ($reconciled) {
            DB::table('StudentClass')->where('ID', $this->renewal)->update(['EndDate' => '2026-12-22']);
        }
        $before = $this->undoSnapshot();
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId]);
        if ($reconciled) {
            $response->assertOk();
            $this->assertSame('2026-12-22', substr((string) DB::table('StudentClass')->where('ID', $this->renewal)->value('EndDate'), 0, 10));
        } else {
            $response->assertStatus(422)->assertJsonPath('affected_lessons.0.reason', 'renewal_end_date_mismatch')
                ->assertJsonPath('affected_lessons.0.course_id', $this->renewal);
            $this->assertSame($before, $this->undoSnapshot(), 'Q9 never repairs the boundary during undo');
        }
    }

    public static function renewalBoundaries(): array
    {
        return ['stale end date' => [false], 'reconciled end date' => [true]];
    }

    /** #4210 review: provenance lookup must retain the authorized student's boundary. */
    public function test_another_campus_student_marker_is_not_exposed_or_used(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'leave']);
        $this->student(88411);
        DB::table('Student')->where('id', 88411)->update(['CampusID' => 2]);
        $other = $this->course(88411, '2026-12-01', '2026-12-08');
        $otherLesson = $this->lesson($other, '2026-12-08');
        DB::table('ClassSession')->where('id', $otherLesson)->update([
            'Note' => 'successor-shift-after-leave:ls=' . $leaveId . ':from=2026-12-01T19:00',
        ]);
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertOk();
        $this->assertSame('2026-12-08', substr((string) DB::table('ClassSession')->where('id', $otherLesson)->value('SessionDate'), 0, 10));
    }

    /** #4212 r4300456905: a supported renewal rebuild must not erase the undo guard. */
    public function test_renewal_rebuild_cannot_erase_active_shift_identity(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $renewalIds = DB::table('ClassSession')->where('StudentClassID', $this->renewal)->pluck('id');
        $edit = $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->putJson('/api/v1/student-classes/' . $this->renewal, [
                'days_of_week' => [3], 'start_time' => '16:00', 'duration_hours' => 2,
            ]);
        $this->assertSame(200, $edit->status(), $edit->getContent());
        $this->assertSame(0, DB::table('ClassSession')->whereIn('id', $renewalIds)->count(), 'exercise the real delete/rebuild path');
        $before = $this->undoSnapshot();
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])
            ->assertStatus(422)->assertJsonPath('affected_lessons.0.reason', 'shift_provenance_missing')
            ->assertJsonPath('affected_lessons.0.course_id', $this->renewal);
        $this->assertSame($before, $this->undoSnapshot());
    }

    /** #4212 r4300456910: original date/start do not prove original duration. */
    public function test_undo_requires_the_original_end_time_too(): void
    {
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-01'])->update(['EndTime' => '20:00:00']);
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        foreach (array_slice($preview->json('moves'), 1) as $move) {
            DB::table('ClassSession')->where('id', $move['session_id'])->update([
                'SessionDate' => $move['from']['date'], 'StartTime' => $move['from']['start'],
            ]);
        }
        DB::table('StudentClass')->where('ID', $this->renewal)->update(['EndDate' => '2026-12-22']);
        $before = $this->undoSnapshot();
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])
            ->assertStatus(422)->assertJsonPath('affected_lessons.0.from.end', '20:00:00')
            ->assertJsonPath('affected_lessons.0.to.end', '21:00:00');
        $this->assertSame($before, $this->undoSnapshot());
        foreach (array_slice($preview->json('moves'), 1) as $move) {
            DB::table('ClassSession')->where('id', $move['session_id'])->update(['EndTime' => $move['from']['end']]);
        }
        $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertOk();
    }

    /** #4212 r4300456914: reconciled desync uses cascade cleanup, preserving consumed tails. @dataProvider shiftTailStates */
    public function test_reconciled_desync_undo_cleans_up_only_a_safe_owned_tail(string $state, string $entry = 'session'): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        if ($state === 'historical_policy') { // Legacy undo preserves this note on scheduled occurrences.
            DB::table('ClassSession')->where('id', $leaveId)->update(['Note' => 'leave-policy-shift']);
        }
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        foreach (array_slice($preview->json('moves'), 1) as $move) {
            DB::table('ClassSession')->where('id', $move['session_id'])->update([
                'SessionDate' => $move['from']['date'], 'StartTime' => $move['from']['start'], 'EndTime' => $move['from']['end'],
            ]);
        }
        DB::table('StudentClass')->where('ID', $this->renewal)->update(['EndDate' => '2026-12-22']);
        if ($entry === 'session') {
            DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'scheduled']);
        }
        $tail = DB::table('ClassSession')->where('StudentClassID', $this->old)->where('Note', 'like', 'auto-extended-after-leave%:succ=%')->value('id');
        if ($state === 'consumed') {
            DB::table('ClassSession')->where('id', $tail)->update(['Status' => 'completed']);
        } elseif ($state === 'ledger') {
            SessionDeductionLedger::create(['student_class_id' => $this->old, 'class_session_id' => $tail, 'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        } elseif ($state === 'past') {
            DB::table('ClassSession')->where('id', $tail)->update(['SessionDate' => '2026-10-31']);
        }
        if (in_array($state, ['elapsed_today', 'later_today'], true)) {
            Carbon::setTestNow(Carbon::parse('2026-12-01 ' . ($state === 'elapsed_today' ? '22:00:00' : '18:00:00'), 'Asia/Taipei'));
            AuthToken::query()->where('token', $this->token)->update(['expires_at' => now()->addDay()]);
        }
        $url = '/api/v1/schedules/undo-leave-by-session';
        if ($entry === 'schedule') {
            $marker = \App\Models\Schedule::create(['student_id' => self::STUDENT, 'student_course_id' => $this->old, 'teacher_id' => self::TEACHER,
                'branch_id' => 1, 'schedule_date' => '2026-11-17', 'day_of_week' => 2, 'start_time' => '18:00', 'end_time' => '20:00', 'status' => 'leave', 'type' => 'regular']);
            $url = '/api/v1/schedules/' . $marker->id . '/undo-leave'; // Stale start deliberately resolves no ID.
        }
        $before = $this->undoSnapshot();
        $response = $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
            ->postJson($url, ['class_session_id' => $leaveId]);
        if (!in_array($state, ['scheduled', 'later_today', 'historical_policy'], true)) {
            $response->assertStatus(422);
            $this->assertSame($before, $this->undoSnapshot());
        } else {
            $response->assertOk()->assertJsonPath('extended_end_date', '2026-11-24');
            $this->assertFalse(DB::table('ClassSession')->where('id', $tail)->exists());
            $this->assertSame(0, DB::table('StudentSingIn')->where('ClassSessionID', $leaveId)->whereNull('VoidedAt')->count());
            $this->assertSame(4, DB::table('ClassSession')->where('StudentClassID', $this->old)->count());
            // Historical provenance must not trap a later ordinary leave on this occurrence.
            DB::table('ClassSession')->where('id', $leaveId)->update(['Status' => 'leave']);
            $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
                ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertOk();
        }
    }

    public static function shiftTailStates(): array
    {
        return ['scheduled tail' => ['scheduled'], 'consumed tail' => ['consumed'], 'past tail' => ['past'], 'elapsed today' => ['elapsed_today'], 'later today' => ['later_today'], 'historical policy' => ['historical_policy'],
            'schedule elapsed' => ['elapsed_today', 'schedule'], 'schedule ledger' => ['ledger', 'schedule'],
            'schedule safe' => ['scheduled', 'schedule'], 'schedule historical' => ['historical_policy', 'schedule']];
    }

    /** @dataProvider noteCapacityCases */
    public function test_apply_respects_note_capacity_without_truncation(bool $old, bool $overflow): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $suffix = $old ? '; leave; successor-shift-anchor:succ=' . $this->renewal . ':n=4:state=active; revert-to-scheduled'
            : '; successor-shift-after-leave:ls=' . $leaveId . ':from=2026-12-01T19:00:00:end=21:00:00';
        $text = str_repeat('備', 255 - mb_strlen($suffix) + (int) $overflow);
        $target = $old ? $leaveId : $this->sessions['2026-12-01'];
        DB::table('ClassSession')->where('id', $target)->update(['Note' => $text]);
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $before = $this->undoSnapshot();
        $response = $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')]);
        if ($overflow) {
            $response->assertStatus(422)->assertJsonPath('plan.affected_lessons.0.reason', 'shift_note_capacity');
            $this->assertSame($before, $this->undoSnapshot());
        } else {
            $response->assertOk()->assertJsonPath('applied', true);
            foreach (array_slice($preview->json('moves'), 1) as $move) {
                DB::table('ClassSession')->where('id', $move['session_id'])->update([
                    'SessionDate' => $move['from']['date'], 'StartTime' => $move['from']['start'], 'EndTime' => $move['from']['end'],
                ]);
            }
            DB::table('StudentClass')->where('ID', $this->renewal)->update(['EndDate' => '2026-12-22']);
            $this->withHeaders(['Authorization' => "Bearer {$this->token}"])
                ->postJson('/api/v1/schedules/undo-leave-by-session', ['class_session_id' => $leaveId])->assertOk();
            $note = DB::table('ClassSession')->where('id', $target)->value('Note');
            $this->assertStringContainsString($text, $note);
            $this->assertSame(255, mb_strlen($note));
        }
    }

    public static function noteCapacityCases(): array
    {
        return ['old leave overflow' => [true, true], 'renewal overflow' => [false, true], 'old leave fits' => [true, false], 'renewal fits' => [false, false]];
    }

    /** @dataProvider lateTeacherOccupancySources */
    public function test_apply_sees_another_students_teacher_booking_after_its_snapshot(string $source): void
    {
        $original = DB::getDefaultConnection();
        $userId = AuthToken::query()->where('token', $this->token)->value('user_id');
        $this->student(self::STUDENT + 1);
        $other = $this->course(self::STUDENT + 1, '2026-12-01', '2026-12-30');
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', true);
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(1, DB::transactionLevel());
        DB::commit();
        config(['database.connections.shift_teacher_current' => config('database.connections.' . $original)]);
        $apply = DB::connection('shift_teacher_current');
        $table = $source === 'session' ? 'ClassSession' : 'schedules';
        $column = $source === 'session' ? 'StudentClassID' : 'student_course_id';
        try {
            $apply->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $apply->beginTransaction();
            $this->assertSame(0, $apply->table($table)->where($column, $other)->count());
            if ($source === 'session') {
                $this->lesson($other, '2026-12-29');
            } else {
                DB::table('schedules')->insert(['student_course_id' => $other, 'student_id' => self::STUDENT + 1,
                    'teacher_id' => self::TEACHER, 'branch_id' => 1, 'schedule_date' => '2026-12-29', 'day_of_week' => 2,
                    'start_time' => '19:00:00', 'end_time' => '21:00:00', 'status' => 'scheduled', 'type' => 'extra']);
            }
            $this->assertSame(0, $apply->table($table)->where($column, $other)->count(), 'prove the independent commit remains invisible to the snapshot');
            $before = $this->undoSnapshot();
            DB::setDefaultConnection('shift_teacher_current');
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])
                ->assertStatus(422)->assertJsonPath('plan.blockers.0.type', 'teacher');
            DB::setDefaultConnection($original);
            $this->assertSame($before, $this->undoSnapshot(), 'refusal must not write any shift, attendance or ledger rows');
        } finally {
            DB::setDefaultConnection($original);
            while ($apply->transactionLevel() > 0) $apply->rollBack();
            DB::purge('shift_teacher_current');
            DB::transaction(function () use ($userId, $other) {
                $courses = [$this->old, $this->renewal, $other];
                $ids = DB::table('ClassSession')->whereIn('StudentClassID', $courses)->pluck('id');
                DB::table('schedule_audit_logs')->whereIn('session_id', $ids)->delete();
                DB::table('schedules')->whereIn('student_course_id', $courses)->delete();
                DB::table('StudentSingIn')->whereIn('StudentClassID', $courses)->delete();
                SessionDeductionLedger::query()->whereIn('student_class_id', $courses)->delete();
                DB::table('ClassSession')->whereIn('StudentClassID', $courses)->delete();
                DB::table('StudentClass')->whereIn('ID', $courses)->delete();
                DB::table('auth_tokens')->where('user_id', $userId)->delete();
                DB::table('UserCampus')->where('UserID', $userId)->delete();
                DB::table('User')->where('id', $userId)->delete();
                DB::table('Student')->whereIn('id', [self::STUDENT, self::STUDENT + 1])->delete();
            });
            DB::beginTransaction();
        }
    }

    public static function lateTeacherOccupancySources(): array { return [['session'], ['schedule']]; }

    /** #4152: after the shift, no two of the student's lessons share a slot across the old contract and its renewal. */
    public function test_applied_shift_never_double_books_the_student_across_contracts(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
        $slots = DB::table('ClassSession')->whereIn('StudentClassID', [$this->old, $this->renewal])->where('Status', 'scheduled')->get()
            ->map(fn ($s) => substr((string) $s->SessionDate, 0, 10) . ' ' . $s->StartTime . '-' . $s->EndTime)->all();
        $this->assertCount(8, $slots);
        $this->assertCount(8, array_unique($slots), 'the old tail and the renewal lessons never share a slot');
    }

    /** #4152: the last renewal lesson must not run into a following renewal contract either; that blocks the whole shift. */
    public function test_a_following_renewal_contract_blocks_instead_of_being_double_booked(): void
    {
        $this->lesson($this->course(self::STUDENT, '2026-12-29', '2027-01-19'), '2026-12-29');
        $this->assertBlockedWithoutWrites('student', $this->sessions['2026-12-22']);
    }

    /** #4210 review: the plan's own destinations are compared with each other, not only with existing lessons. @dataProvider sameDayRenewalTails */
    public function test_planned_destinations_cannot_overlap_each_other(string $leaveEnd, bool $overlaps): void
    {
        // The renewal opens with two back-to-back lessons on 12-01: the tail takes 19:00, the first renewal lesson moves to 20:00.
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-01'])->update(['EndTime' => '20:00:00']);
        DB::table('ClassSession')->where('id', $this->lesson($this->renewal, '2026-12-01'))->update(['StartTime' => '20:00:00', 'EndTime' => '21:00:00']);
        $leaveId = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->where('id', $leaveId)->update(['EndTime' => $leaveEnd]);
        $before = $this->undoSnapshot();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', !$overlaps);
        $this->assertSame(['date' => '2026-12-01', 'start' => '20:00:00', 'end' => '21:00:00'], $preview->json('moves.1.to'));
        $this->assertSame($before, $this->undoSnapshot(), 'preview must not write');
        $apply = $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')]);
        if ($overlaps) {
            $this->assertSame(['student'], array_values(array_unique(array_column($preview->json('blockers'), 'type'))));
            $apply->assertStatus(422);
            $this->assertSame($before, $this->undoSnapshot());
        } else {
            $apply->assertOk()->assertJsonPath('applied', true);
        }
    }

    public static function sameDayRenewalTails(): array
    {
        return ['two-hour tail overlaps the moved lesson' => ['21:00:00', true], 'one-hour tail ends as it starts' => ['20:00:00', false]];
    }

    /** The canonical student guard skips a course's own rows, so the old contract's staying lessons are compared here too. */
    public function test_tail_cannot_overlap_a_staying_lesson_of_the_old_contract(): void
    {
        DB::table('StudentClass')->where('ID', $this->old)->update(['SessionCount' => 5, 'RemainingSessions' => 5]);
        DB::table('ClassSession')->where('id', $this->sessions['2026-12-01'])->update(['EndTime' => '20:00:00']);
        DB::table('ClassSession')->where('id', $this->lesson($this->old, '2026-12-01'))->update(['StartTime' => '20:00:00']);
        $preview = $this->shift('preview', ['class_session_id' => $this->sessions['2026-11-17']])->assertOk()->assertJsonPath('eligible', false);
        $this->assertSame([['student', $this->old, null]], array_map(fn ($b) => [$b['type'], $b['course_id'], $b['session_id']], $preview->json('blockers')));
    }

    /**
     * #4210 review: apply's current locking read judges the renewal by preview's own rule, count mode included, and
     * keeps it a renewal of the same subject (Codex on #4601).
     *
     * @dataProvider editsAfterTheSnapshot
     */
    public function test_apply_refuses_a_renewal_edited_after_its_snapshot(string $column, string|int $edited, string|int $snapshot): void
    {
        $original = DB::getDefaultConnection();
        $this->assertSame('mysql', DB::connection()->getDriverName());
        $this->assertSame(1, DB::transactionLevel());
        $userId = AuthToken::query()->where('token', $this->token)->value('user_id');
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', true);
        DB::commit();
        config(['database.connections.shift_mode_current' => config('database.connections.' . $original)]);
        $apply = DB::connection('shift_mode_current');
        try {
            $apply->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $apply->beginTransaction();
            $current = fn () => $apply->table('StudentClass')->where('ID', $this->renewal)->value($column);
            $this->assertEquals($snapshot, $current());
            DB::table('StudentClass')->where('ID', $this->renewal)->update([$column => $edited]); // committed independently
            $this->assertEquals($snapshot, $current(), 'prove that the apply snapshot is stale');
            $before = $this->undoSnapshot();
            DB::setDefaultConnection('shift_mode_current');
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])
                ->assertStatus(422)->assertJsonPath('plan.applicable', false);
            DB::setDefaultConnection($original);
            $this->assertSame($before, $this->undoSnapshot(), 'a renewal that left count mode or changed subject is never shifted');
        } finally {
            DB::setDefaultConnection($original);
            while ($apply->transactionLevel() > 0) {
                $apply->rollBack();
            }
            DB::purge('shift_mode_current');
            $this->purgeCommittedFixtures((int) $userId);
            DB::beginTransaction(); // Keep RefreshDatabase's teardown transaction balanced.
        }
    }

    /** @return array<string, array{string, string|int, string|int}> */
    public static function editsAfterTheSnapshot(): array
    {
        return ['date mode' => ['ScheduleMode', 'date', 'count'], 'another subject' => ['SubjectID', 2, 1]];
    }

    /** Legacy blank modes are count mode in preview and apply alike. */
    public function test_a_legacy_blank_mode_renewal_is_still_shifted(): void
    {
        DB::table('StudentClass')->where('ID', $this->renewal)->update(['ScheduleMode' => '']);
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
        $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29'], $this->liveDates($this->renewal));
    }

    /** #4210 P2-3 / P3-3: evidence on the leave lesson, or a settled old contract, refuses and names the old course. @dataProvider leaveLessonEvidence */
    public function test_leave_lesson_evidence_refuses_without_writes(string $kind, bool $afterPreview): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        if (!$afterPreview) {
            $this->seedLeaveEvidence($leaveId, $kind);
        }
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', $afterPreview);
        if ($afterPreview) {
            $this->seedLeaveEvidence($leaveId, $kind); // apply must re-check, not trust the preview
        } else {
            $preview->assertJsonPath('blockers.0.course_id', $this->old)->assertJsonPath('blockers.0.session_id', $leaveId);
        }
        $before = $this->undoSnapshot();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])
            ->assertStatus(422)->assertJsonPath('plan.blockers.0.course_id', $this->old)->assertJsonPath('plan.blockers.0.session_id', $leaveId);
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function leaveLessonEvidence(): array
    {
        // A voided sign-in also refuses: the closed leave sign-in needs the lesson's ClassSessionID, unique in migrated schemas.
        return ['live attendance' => ['live', false], 'voided attendance history' => ['voided', false], 'deduction' => ['ledger', false],
            'settled old contract' => ['settled', false], 'attendance after preview' => ['live', true], 'deduction after preview' => ['ledger', true]];
    }

    /** #4210 P2-3: the shift writes the same calendar leave marker as an ordinary leave, once. */
    public function test_apply_writes_the_ordinary_leave_marker_once(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk()->assertJsonPath('already_applied', true);
        $markers = DB::table('schedules')->where('student_course_id', $this->old)->where('status', 'leave')->get();
        $this->assertCount(1, $markers);
        $this->assertSame(['2026-11-17', '19:00', '21:00', 1, self::TEACHER], [substr((string) $markers[0]->schedule_date, 0, 10),
            substr((string) $markers[0]->start_time, 0, 5), substr((string) $markers[0]->end_time, 0, 5), (int) $markers[0]->branch_id, (int) $markers[0]->teacher_id]);
    }

    /** #4210 P3-1: apply locks like leaveBySession, the selected ClassSession before its StudentClass. */
    public function test_apply_locks_the_selected_lesson_before_its_course(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
            $locks = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_ends_with(strtolower(trim($q['query'])), 'for update')));
            $this->assertNotEmpty($locks);
            $this->assertStringContainsString('from `ClassSession`', $locks[0]['query']);
            $this->assertContains($leaveId, $locks[0]['bindings']);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    /** #4210 r4296589495: an EndDate edited after preview is never overwritten by that preview's apply. @dataProvider editedBoundaries */
    public function test_an_end_date_edited_after_preview_needs_a_fresh_preview(string $which, string $endDate): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        DB::table('StudentClass')->where('ID', $which === 'old' ? $this->old : $this->renewal)->update(['EndDate' => $endDate]);
        $before = $this->undoSnapshot();
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertStatus(409);
        $this->assertSame($before, $this->undoSnapshot());
        $fresh = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('current_end_dates.' . $which, $endDate);
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $fresh->json('preview_token')])->assertOk();
    }

    public static function editedBoundaries(): array
    {
        return ['old contract' => ['old', '2026-11-25'], 'renewal' => ['successor', '2026-12-23']];
    }

    /** #4210 P3-4: the tail keeps the leave lesson's exact length; there is no 30-minute floor (G-011). */
    public function test_old_tail_keeps_the_exact_leave_length(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        DB::table('ClassSession')->where('id', $leaveId)->update(['EndTime' => '19:20:00']);
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', true);
        $this->assertSame(['date' => '2026-12-01', 'start' => '19:00:00', 'end' => '19:20:00'], $preview->json('moves.0.to'));
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk();
        $this->assertSame('19:20:00', DB::table('ClassSession')->where('StudentClassID', $this->old)->whereDate('SessionDate', '2026-12-01')->value('EndTime'));
    }

    /** An inverted leave interval, or a tail that would cross midnight, refuses before any write. @dataProvider unsafeTailIntervals */
    public function test_unsafe_tail_interval_is_refused_without_writes(string $lesson, array $times, string $message): void
    {
        DB::table('ClassSession')->where('id', $this->sessions[$lesson])->update($times);
        $before = $this->undoSnapshot();
        foreach (['preview', 'apply'] as $action) {
            $this->shift($action, ['class_session_id' => $this->sessions['2026-11-17'], 'preview_token' => str_repeat('a', 64)])
                ->assertStatus(422)->assertJsonPath('message', $message);
        }
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function unsafeTailIntervals(): array
    {
        return [
            'tail would cross midnight' => ['2026-12-01', ['StartTime' => '23:00:00', 'EndTime' => '23:30:00'], '跨日補堂需先核對，無法自動順延'],
            'inverted leave interval' => ['2026-11-17', ['StartTime' => '21:00:00', 'EndTime' => '19:00:00'], '堂次時間無效，無法自動順延'],
        ];
    }

    /** #4210 review: a schedule-only booking of the student blocks the destination, as the write-time guard would. */
    public function test_schedule_only_student_booking_blocks_the_destination(): void
    {
        $other = $this->course(self::STUDENT, '2026-12-29', '2026-12-29', ['SubjectID' => 2, 'TeacherID' => 7999]);
        DB::table('schedules')->insert(['student_id' => self::STUDENT, 'student_course_id' => $other, 'teacher_id' => 7999,
            'branch_id' => 1, 'day_of_week' => 2, 'schedule_date' => '2026-12-29', 'start_time' => '19:00', 'end_time' => '21:00',
            'status' => 'scheduled', 'type' => 'normal']);
        $this->assertBlockedWithoutWrites('student', $this->sessions['2026-12-22']);
    }

    /**
     * #4210 r4359415468: a dated row of the moving first renewal lesson (the ExceptionWorkflow makeup shape) is no student
     * conflict, but the shift refuses to orphan it; a genuine schedule-only booking of another course there still blocks.
     * @dataProvider firstSlotScheduleRows
     */
    public function test_a_schedule_row_on_the_first_renewal_slot(bool $ownProjection): void
    {
        $course = $ownProjection ? $this->renewal : $this->course(self::STUDENT, '2026-12-01', '2026-12-01', ['SubjectID' => 2, 'TeacherID' => 7999]);
        DB::table('schedules')->insert(['student_id' => self::STUDENT, 'student_course_id' => $course, 'teacher_id' => $ownProjection ? self::TEACHER : 7999,
            'branch_id' => 1, 'day_of_week' => 2, 'schedule_date' => '2026-12-01', 'start_time' => '19:00', 'end_time' => '21:00',
            'status' => 'scheduled', 'type' => 'extra', 'original_schedule_id' => null]);
        $leaveId = $this->sessions['2026-11-17'];
        $before = $this->undoSnapshot();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', false);
        $expected = $ownProjection ? ['ineligible', $this->renewal, $this->sessions['2026-12-01']] : ['student', $this->old, null];
        $this->assertSame([$expected], array_map(fn ($b) => [$b['type'], $b['course_id'], $b['session_id']], $preview->json('blockers')));
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertStatus(422);
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function firstSlotScheduleRows(): array
    {
        return ['projection of the moving first lesson' => [true], 'schedule-only booking of another course' => [false]];
    }

    /** #4210: a teacher blocker never repeats the guard's occupant details, such as another student's name. */
    public function test_teacher_blocker_does_not_name_the_occupying_student(): void
    {
        $this->student(88411);
        $this->lesson($this->course(88411, '2026-12-29', '2026-12-29'), '2026-12-29');
        $preview = $this->shift('preview', ['class_session_id' => $this->sessions['2026-11-17']])->assertOk()->assertJsonPath('eligible', false);
        $this->assertSame('授課老師在此時段已有其他課程，請先核對課表', collect($preview->json('blockers'))->firstWhere('type', 'teacher')['message'] ?? null);
        $this->assertStringNotContainsString('S88411', $preview->getContent());
    }

    /** #4210 P2-1: a teacher, or a director of another campus, gets 403 and nothing changes. @dataProvider outsiders */
    public function test_outsiders_cannot_preview_or_apply(string $kind): void
    {
        $userId = (int) AuthToken::query()->where('token', $this->token)->value('user_id');
        if ($kind === 'teacher') {
            User::query()->whereKey($userId)->update(['type' => 'T']);
            UserCampus::query()->where('UserID', $userId)->update(['Admin' => 0]);
        } else {
            UserCampus::query()->where('UserID', $userId)->update(['CampusID' => 2]);
        }
        $before = $this->undoSnapshot();
        foreach (['preview', 'apply'] as $action) {
            $this->shift($action, ['class_session_id' => $this->sessions['2026-11-17'], 'preview_token' => str_repeat('a', 64)])->assertStatus(403);
        }
        $this->assertSame($before, $this->undoSnapshot());
    }

    public static function outsiders(): array
    {
        return ['teacher' => ['teacher'], 'director of another campus' => ['other_campus']];
    }

    /** #4210 (Codex r4296589467): a renewal with two slots on one weekday is refused, not planned a week late. */
    public function test_a_renewal_with_two_slots_on_one_weekday_is_refused(): void
    {
        DB::table('StudentClass')->where('ID', $this->renewal)->update(['week1' => 2, 'time1' => '15:00:00', 'duration1' => 120]);
        $before = $this->fingerprint();
        $preview = $this->shift('preview', ['class_session_id' => $this->sessions['2026-11-17']])->assertOk();
        $preview->assertJsonPath('eligible', false);
        $this->assertContains('續約課程同一天有兩個以上時段，無法自動順延，請手動調課', array_column($preview->json('blockers'), 'message'));
        $this->assertSame($before, $this->fingerprint());
    }

    /** #4210 P2-1: what blocks a renewal lesson, and what does not (a voided sign-in is not attendance). @dataProvider renewalRules */
    public function test_renewal_lesson_and_contract_rules(string $kind, ?string $message): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        match ($kind) {
            'live sign-in' => $this->signIn($this->renewal, $this->sessions['2026-12-08'], null),
            'voided sign-in' => $this->signIn($this->renewal, $this->sessions['2026-12-08'], '2026-10-31 18:00:00'),
            'settled renewal' => DB::table('StudentClass')->where('ID', $this->renewal)->update(['settlement_locked_at' => now()]),
            'past-dated lesson' => $this->moveClockTo('2026-12-05 10:00:00'), // the 12-01 lesson is still scheduled
        };
        $before = $this->undoSnapshot();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('eligible', $message === null);
        if ($message === null) {
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertOk()->assertJsonPath('applied', true);
            $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29'], $this->liveDates($this->renewal));

            return;
        }
        $this->assertSame([$message], array_column($preview->json('blockers'), 'message'));
        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])->assertStatus(422);
        $this->assertSame($before, $this->undoSnapshot());
    }

    /** @return array<string, array{string, ?string}> */
    public static function renewalRules(): array
    {
        return [
            'live sign-in' => ['live sign-in', '續約堂次已有出缺勤紀錄'],
            'voided sign-in' => ['voided sign-in', null],
            'settled renewal' => ['settled renewal', '續約課程為手動排課或已結算，無法自動順延'],
            'past-dated lesson' => ['past-dated lesson', '續約堂次日期已過'],
        ];
    }

    /** #4210 P3-1: apply locks the chosen renewal and its lessons only, not every course of the student and subject. */
    public function test_apply_locks_only_the_chosen_renewal(): void
    {
        $later = $this->course(self::STUDENT, '2027-01-05', '2027-01-26');
        foreach (['2027-01-05', '2027-01-12'] as $d) {
            $this->lesson($later, $d);
        }
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->assertJsonPath('successor_course_id', $this->renewal)->json('preview_token');
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk();
            $locks = array_values(array_filter(DB::getQueryLog(), fn ($q) => str_ends_with(strtolower(trim($q['query'])), 'for update')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertNotEmpty($locks);
        foreach ($locks as $lock) {
            $this->assertNotContains($later, $lock['bindings'], $lock['query']);
            if (str_contains($lock['query'], 'from `StudentClass`')) {
                $this->assertStringContainsString('`ID` = ?', $lock['query'], 'a StudentClass lock must name one course');
            }
        }
        $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29'], $this->liveDates($this->renewal));
        $this->assertSame(['2027-01-05', '2027-01-12'], $this->liveDates($later));
    }

    /** A deadlock victim is retried whole: the apply re-plans under locks and writes once. */
    public function test_a_deadlock_retries_the_whole_apply_and_writes_once(): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $token = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk()->json('preview_token');
        $userId = (int) AuthToken::query()->where('token', $this->token)->value('user_id');
        $this->assertSame(1, DB::transactionLevel());
        DB::commit(); // Laravel retries a deadlock only for the outermost transaction.
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $events = clone $dispatcher;
        $connection->setEventDispatcher($events);
        $attempts = 0;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($query) use (&$attempts) {
            if (str_starts_with($query->sql, 'update `ClassSession` set') && ++$attempts === 1) {
                throw new \PDOException('Deadlock found when trying to get lock', 40001);
            }
        });
        try {
            $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $token])->assertOk()->assertJsonPath('applied', true);
            $this->assertGreaterThan(1, $attempts);
            $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $leaveId)->count());
            $this->assertSame(1, DB::table('schedules')->where('student_course_id', $this->old)->where('status', 'leave')->count());
            $this->assertSame(5, DB::table('ClassSession')->where('StudentClassID', $this->old)->count());
            $this->assertSame(['2026-12-08', '2026-12-15', '2026-12-22', '2026-12-29'], $this->liveDates($this->renewal));
        } finally {
            $connection->setEventDispatcher($dispatcher);
            $this->purgeCommittedFixtures($userId);
            DB::beginTransaction(); // Keep RefreshDatabase's teardown transaction balanced.
        }
    }

    /** #4210 (checklist: not checked by the review): another campus's students never show in the preview, whatever it blocks on. */
    public function test_another_campus_never_surfaces_in_the_preview(): void
    {
        DB::table('Student')->insert(['id' => 88413, 'name' => 'S88413', 'CampusID' => 2, 'ClassID' => 1, 'enable' => 1]);
        $this->lesson($this->course(88413, '2026-12-29', '2026-12-29'), '2026-12-29');
        $leaveId = $this->sessions['2026-11-17'];
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $apply = $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')]);
        foreach ([$preview, $apply] as $response) {
            $this->assertStringNotContainsString('S88413', $response->getContent());
            $this->assertStringNotContainsString('"campus', strtolower($response->getContent()));
        }
        $fixed = ['授課老師在此時段已有其他課程，請先核對課表', '教室在此時段已有其他課程，請先核對課表', '學生在此時段已有其他課程'];
        foreach ($preview->json('blockers') as $blocker) {
            $this->assertContains($blocker['message'], $fixed);
        }
    }

    /** For tests that must commit (two connections, a deadlock retry): remove what setUp and the apply wrote. */
    private function purgeCommittedFixtures(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            $courseIds = DB::table('StudentClass')->where('StudentID', self::STUDENT)->pluck('ID')->all();
            DB::table('schedule_audit_logs')->whereIn('session_id', DB::table('ClassSession')->whereIn('StudentClassID', $courseIds)->pluck('id'))->delete();
            DB::table('schedules')->whereIn('student_course_id', $courseIds)->delete();
            DB::table('StudentSingIn')->whereIn('StudentClassID', $courseIds)->delete();
            DB::table('ClassSession')->whereIn('StudentClassID', $courseIds)->delete();
            DB::table('StudentClass')->whereIn('ID', $courseIds)->delete();
            DB::table('auth_tokens')->where('user_id', $userId)->delete();
            DB::table('UserCampus')->where('UserID', $userId)->delete();
            DB::table('User')->where('id', $userId)->delete();
            DB::table('Student')->where('id', self::STUDENT)->delete();
        });
    }

    private function seedLeaveEvidence(int $sessionId, string $kind): void
    {
        match ($kind) {
            'package' => PackageSessionLedger::create(['package_id' => 92, 'student_class_id' => $this->old,
                'class_session_id' => $sessionId, 'delta' => -1, 'reason' => 'attended']),
            'ledger' => SessionDeductionLedger::create(['student_class_id' => $this->old, 'class_session_id' => $sessionId,
                'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]),
            'settled' => DB::table('StudentClass')->where('ID', $this->old)->update(['settlement_locked_at' => now()]),
            default => $this->signIn($this->old, $sessionId, $kind === 'voided' ? '2026-10-31 18:00:00' : null),
        };
    }

    private function moveClockTo(string $when): void
    {
        Carbon::setTestNow(Carbon::parse($when, 'Asia/Taipei'));
        DB::table('auth_tokens')->update(['expires_at' => now()->addYear()]);
    }

    private function signIn(int $courseId, int $sessionId, ?string $voidedAt): void
    {
        DB::table('StudentSingIn')->insert(['StudentClassID' => $courseId, 'ClassSessionID' => $sessionId,
            'StudentID' => self::STUDENT, 'TeacherID' => self::TEACHER, 'CampusID' => 1, 'PersonType' => 'student',
            'Status' => 'present', 'SessionDeducted' => false, 'SignInDT' => '2026-11-17 19:00:00', 'SignOutDT' => '2026-11-17 21:00:00',
            'MDT' => now(), 'VoidedAt' => $voidedAt, 'VoidReason' => $voidedAt ? 'historical correction' : null]);
    }

    private function undoSnapshot(): string
    {
        return (string) json_encode(array_map(fn ($table) => DB::table($table)->get()->all(), [
            'ClassSession', 'StudentClass', 'StudentSingIn', 'LearningRecord', (new SessionDeductionLedger)->getTable(), 'package_session_ledger', 'schedules',
        ]));
    }

    private function assertBlockedWithoutWrites(string $type, ?int $sessionId): void
    {
        $leaveId = $this->sessions['2026-11-17'];
        $before = $this->fingerprint();
        $preview = $this->shift('preview', ['class_session_id' => $leaveId])->assertOk();
        $preview->assertJsonPath('applicable', true)->assertJsonPath('eligible', false);
        $blockers = collect($preview->json('blockers'))->where('type', $type);
        $this->assertTrue($blockers->isNotEmpty(), (string) json_encode($preview->json('blockers')));
        if ($sessionId !== null) {
            $this->assertSame($sessionId, $blockers->first()['session_id']);
        }
        foreach (['S88411', 'R410'] as $secret) { // another student's name, a classroom's name
            $this->assertStringNotContainsString($secret, $preview->getContent());
        }
        // Q9(a): every blocker names the course (and lesson, when one moves) the director opens to fix it.
        $this->assertContains($blockers->first()['course_id'] ?? null, [$this->old, $this->renewal]);
        $this->assertArrayHasKey('session_id', $blockers->first());

        $this->shift('apply', ['class_session_id' => $leaveId, 'preview_token' => $preview->json('preview_token')])
            ->assertStatus(422)->assertJsonPath('plan.blockers.0.course_id', $preview->json('blockers.0.course_id'));
        $this->assertSame($before, $this->fingerprint());
    }

    /** @param array<string, mixed> $body */
    private function shift(string $action, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => "Bearer {$this->token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/schedules/leave-successor-shift/' . $action, $body);
    }

    /** @return list<string> */
    private function fingerprint(): array
    {
        $rows = DB::table('ClassSession')->orderBy('id')->get()
            ->map(fn ($s) => implode('|', [$s->id, $s->StudentClassID, substr((string) $s->SessionDate, 0, 10), $s->StartTime, $s->Status]))->all();
        $ends = DB::table('StudentClass')->orderBy('ID')->pluck('EndDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();

        return array_merge($rows, $ends, ['signins=' . DB::table('StudentSingIn')->count()]);
    }

    /** @return list<string> */
    private function liveDates(int $courseId): array
    {
        return DB::table('ClassSession')->where('StudentClassID', $courseId)->where('Status', 'scheduled')
            ->orderBy('SessionDate')->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();
    }

    /** @return array{int, int} */
    private function counters(int $courseId): array
    {
        $row = DB::table('StudentClass')->where('ID', $courseId)->first();

        return [(int) $row->RemainingSessions, (int) $row->UsedSessions];
    }

    private function student(int $id): void
    {
        DB::table('Student')->insert(['id' => $id, 'name' => 'S' . $id, 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1]);
    }

    /** @param array<string, mixed> $overrides */
    private function course(int $studentId, string $start, string $end, array $overrides = []): int
    {
        return (int) DB::table('StudentClass')->insertGetId($overrides + [
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => self::TEACHER, 'by1' => 1,
            'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 0,
            'ClassType' => 'one_on_one', 'StartDate' => $start, 'EndDate' => $end, 'SessionCount' => 4,
            'SessionDuration' => 120, 'RemainingSessions' => 4, 'UsedSessions' => 0, 'Stop' => 0,
            'ScheduleMode' => 'count', 'week' => 2, 'time' => '19:00:00',
        ]);
    }

    private function lesson(int $courseId, string $date): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseId, 'SessionDate' => $date, 'StartTime' => '19:00:00', 'EndTime' => '21:00:00',
            'Status' => 'scheduled', 'Note' => '', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function directorToken(): string
    {
        $user = User::create(['LoginName' => 'director-410@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0912345678', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
