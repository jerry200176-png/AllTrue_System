<?php

namespace Tests\Feature\Ops;

use App\Operations\Strategies\ExactLessonContractReassignStrategy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Founder 2026-12-07: synthetic fee (Rate 1000) on 4804; ids and dates match the exact manifest. */
final class ExactLessonContractReassignStrategyTest extends TestCase
{
    use RefreshDatabase;

    private const REF = ['decision_reference' => 'reassign-lesson-48562-to-4955-20261207'];

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('Student')->insert(['id' => 44, 'name' => 's', 'CampusID' => 9, 'ClassID' => 1, 'enable' => 1]);
        DB::table('StudentClass')->insert([
            [
                'ID' => 4804, 'StudentID' => 44, 'GradeID' => 8, 'SubjectID' => 66, 'TeacherID' => 53,
                'by1' => 3, 'Period' => 4, 'week' => 3, 'time' => '18:00:00',
                'StartDate' => '2026-11-11 00:00:00', 'EndDate' => '2026-12-30 00:00:00',
                'ClassType' => 'one_on_three', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'TotalHours' => 16,
                'UsedSessions' => 5, 'RemainingSessions' => 3, 'SessionDuration' => 120,
                'PurchasedMinutes' => 960, 'RemainingMinutes' => 360,
                'Rate' => 1000, 'Charge' => 8000, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            ],
            [
                'ID' => 4955, 'StudentID' => 44, 'GradeID' => 8, 'SubjectID' => 66, 'TeacherID' => 53,
                'by1' => 4, 'Period' => 4, 'week' => 1, 'time' => '16:00:00',
                'StartDate' => '2026-11-16 00:00:00', 'EndDate' => '2027-01-11 00:00:00',
                'ClassType' => 'tutoring', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'TotalHours' => 16,
                'UsedSessions' => 3, 'RemainingSessions' => 5, 'SessionDuration' => 120,
                'PurchasedMinutes' => 960, 'RemainingMinutes' => 600,
                'Rate' => 0, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            ],
        ]);

        // Contract 4804 lessons: 48562 (11/09 moved from 12/30) + 4 regular attended + 3 scheduled.
        $this->lesson(48562, 4804, '2026-11-09', '16:00:00', '18:00:00', 'attended', 1, '2026-12-30');
        foreach ([
            48555 => ['2026-11-11', 'attended'],
            48556 => ['2026-11-18', 'attended'],
            48557 => ['2026-11-25', 'attended'],
            48558 => ['2026-12-02', 'attended'],
            48559 => ['2026-12-09', 'scheduled'],
            48560 => ['2026-12-16', 'scheduled'],
            48561 => ['2026-12-23', 'scheduled'],
        ] as $id => [$date, $status]) {
            $this->lesson($id, 4804, $date, '18:00:00', '20:00:00', $status, 0, $date);
        }
        foreach ([48562, 48555, 48556, 48557, 48558] as $id) {
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => 4804, 'class_session_id' => $id,
                'event_type' => 'deduct', 'source' => 'attendance',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('StudentSingIn')->insert([
            'id' => 18821, 'StudentClassID' => 4804, 'StudentID' => 44, 'TeacherID' => 53,
            'GradeID' => 8, 'SubjectID' => 66, 'Get1byID' => 3, 'Hours' => 2,
            'SignInDT' => '2026-11-09 16:00:00', 'SignOutDT' => '2026-11-09 18:00:00',
            'CampusID' => 9, 'ClassSessionID' => 48562, 'SessionDeducted' => 1, 'Status' => 'present',
        ]);
        DB::table('LearningRecord')->insert([
            'id' => 25465, 'StudentID' => 0, 'StudentClassID' => 4804, 'ClassSessionID' => 48562,
            'TeacherID' => 53, 'Content' => 'lesson content', 'Status' => 'approved',
            'SessionDate' => '2026-11-09', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
            'SessionDeducted' => 0, 'ExcludeFromSubjectCount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Contract 4955 lessons: 3 attended + 1 leave + 4 scheduled + tail 50243 (2027-01-11).
        foreach ([
            49839 => ['2026-11-16', 'attended'],
            49840 => ['2026-11-23', 'attended'],
            49841 => ['2026-11-30', 'attended'],
            49842 => ['2026-12-07', 'leave'],
            49843 => ['2026-12-14', 'scheduled'],
            49844 => ['2026-12-21', 'scheduled'],
            49845 => ['2026-12-28', 'scheduled'],
            49846 => ['2027-01-04', 'scheduled'],
            50243 => ['2027-01-11', 'scheduled'],
        ] as $id => [$date, $status]) {
            $this->lesson($id, 4955, $date, '16:00:00', '18:00:00', $status, 0, $date);
        }
        foreach ([49839, 49840, 49841] as $id) {
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => 4955, 'class_session_id' => $id,
                'event_type' => 'deduct', 'source' => 'attendance',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Legacy cross-date reschedule pair on 4804 (12/30 anchor -> 11/09 destination).
        DB::table('schedules')->insert([
            [
                'id' => 16255, 'student_id' => 44, 'teacher_id' => 53, 'branch_id' => 9,
                'student_course_id' => 4804, 'day_of_week' => 3, 'schedule_date' => '2026-12-30',
                'start_time' => '18:00:00', 'end_time' => '20:00:00', 'duration_hours' => 2,
                'status' => 'rescheduled', 'type' => 'normal', 'deduction' => 0,
                'original_schedule_id' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => 16256, 'student_id' => 44, 'teacher_id' => 53, 'branch_id' => 9,
                'student_course_id' => 4804, 'day_of_week' => 1, 'schedule_date' => '2026-11-09',
                'start_time' => '16:00:00', 'end_time' => '18:00:00', 'duration_hours' => 2,
                'status' => 'scheduled', 'type' => 'extra', 'deduction' => 1,
                'original_schedule_id' => 16255, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);
    }

    private function lesson(int $id, int $courseId, string $date, string $start, string $end, string $status, int $exc, string $origDate): void
    {
        DB::table('ClassSession')->insert([
            'id' => $id, 'StudentClassID' => $courseId, 'SessionDate' => $date,
            'StartTime' => $start, 'EndTime' => $end, 'Status' => $status,
            'IsContractException' => $exc, 'OriginalSessionDate' => $origDate,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function stateDump(): string
    {
        return json_encode([
            DB::table('StudentClass')->orderBy('ID')->get(),
            DB::table('ClassSession')->orderBy('id')->get(),
            DB::table('StudentSingIn')->orderBy('id')->get(),
            DB::table('LearningRecord')->orderBy('id')->get(),
            DB::table('session_deduction_ledger')->orderBy('id')->get(),
            DB::table('class_session_reassignments')->orderBy('id')->get(),
            DB::table('schedules')->orderBy('id')->get(),
        ], JSON_THROW_ON_ERROR);
    }

    public function test_reassigns_lesson_48562_restores_dec30_cancels_tail_and_verifies(): void
    {
        $strategy = new ExactLessonContractReassignStrategy();
        $plan = $strategy->plan(self::REF);
        self::assertTrue($plan['ok'], implode(',', $plan['errors']));
        self::assertSame('before', $plan['state']);
        self::assertSame([
            'from_used' => 5, 'from_remaining' => 3,
            'to_used' => 3, 'to_remaining' => 5,
            'restored_slots' => 0, 'legacy_schedules' => 2,
        ], $plan['counts']);

        $result = $strategy->execute($plan, ['operation_id' => 'op-48562']);
        self::assertTrue($result['ok']);
        self::assertSame(48562, $result['moved_session_id']);
        self::assertGreaterThan(0, $result['created_session_id']);

        // 48562 and all its mirrors now belong to 4955, with IsContractException cleared and Get1byID synced to 4.
        $moved = DB::table('ClassSession')->where('id', 48562)->first();
        self::assertSame([4955, 0], [(int) $moved->StudentClassID, (int) $moved->IsContractException]);
        $signIn = DB::table('StudentSingIn')->where('id', 18821)->first();
        self::assertSame([4955, 4], [(int) $signIn->StudentClassID, (int) $signIn->Get1byID]);
        self::assertSame(4955, (int) DB::table('LearningRecord')->where('id', 25465)->value('StudentClassID'));
        self::assertSame(4955, (int) DB::table('session_deduction_ledger')->where('class_session_id', 48562)->value('student_class_id'));
        self::assertSame(1, DB::table('class_session_reassignments')
            ->where('class_session_id', 48562)->where('old_student_class_id', 4804)->where('new_student_class_id', 4955)->count());

        // Legacy reschedule pair removed; Dec 30 slot restored on 4804; tail 50243 cancelled on 4955.
        self::assertSame(0, DB::table('schedules')->whereIn('id', [16255, 16256])->count());
        $restored = DB::table('ClassSession')->where('id', $result['created_session_id'])->first();
        self::assertSame([4804, '2026-12-30', '18:00', '20:00', 'scheduled', '2026-12-30'], [
            (int) $restored->StudentClassID,
            substr((string) $restored->SessionDate, 0, 10),
            substr((string) $restored->StartTime, 0, 5),
            substr((string) $restored->EndTime, 0, 5),
            strtolower((string) $restored->Status),
            substr((string) $restored->OriginalSessionDate, 0, 10),
        ]);
        self::assertSame('cancelled', DB::table('ClassSession')->where('id', 50243)->value('Status'));

        // Both courses recomputed to 4 used / 4 remaining; 4955 dates aligned; money untouched.
        $from = DB::table('StudentClass')->where('ID', 4804)->first();
        $to = DB::table('StudentClass')->where('ID', 4955)->first();
        self::assertSame([4, 4, 8000, 1000, 0], [(int) $from->UsedSessions, (int) $from->RemainingSessions, (int) $from->Charge, (int) $from->Rate, (int) $from->Paid]);
        self::assertSame([4, 4, '2026-11-09', '2027-01-04', 0, 0], [
            (int) $to->UsedSessions, (int) $to->RemainingSessions,
            substr((string) $to->StartDate, 0, 10), substr((string) $to->EndDate, 0, 10),
            (int) $to->Charge, (int) $to->Paid,
        ]);

        // Strict audit persisted with allowlisted metadata keys and verify passes.
        $audit = DB::table('security_audit_events')->where('event_type', 'pop.lesson_reassign_48562')->where('outcome', 'success')->first();
        self::assertNotNull($audit);
        $meta = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['op-48562', 'sc4804->sc4955', 1], [$meta['pop_operation_id'] ?? null, $meta['source'] ?? null, $meta['row_count'] ?? null]);
        $verify = $strategy->verify($strategy->plan(self::REF), $result);
        self::assertTrue($verify['ok'], implode(',', $verify['errors']));

        // Re-plan shows after; re-execute is an idempotent no-op.
        $again = $strategy->plan(self::REF);
        self::assertSame(['after', true], [$again['state'], $again['ok']]);
        self::assertTrue($strategy->execute($again, [])['already_applied']);
    }

    public function test_rejects_unknown_reference_and_stale_digest(): void
    {
        $strategy = new ExactLessonContractReassignStrategy();
        $bad = $strategy->plan(['decision_reference' => 'wrong-ref']);
        self::assertFalse($bad['ok']);
        self::assertContains('case_parameters_mismatch', $bad['errors']);

        $plan = $strategy->plan(self::REF);
        $before = $this->stateDump();
        $plan['digest'] = str_repeat('0', 64);
        try {
            $strategy->execute($plan, []);
            self::fail('expected digest drift abort');
        } catch (RuntimeException) {
            self::assertSame($before, $this->stateDump());
        }
    }

    #[DataProvider('drifts')]
    public function test_any_drift_refuses_and_writes_nothing(string $code, callable $arrange): void
    {
        $arrange();
        $before = $this->stateDump();
        $strategy = new ExactLessonContractReassignStrategy();
        $plan = $strategy->plan(self::REF);
        self::assertFalse($plan['ok']);
        self::assertContains($code, $plan['errors']);
        self::assertSame([], $plan['snapshot']);
        try {
            $strategy->execute($plan, []);
            self::fail('expected abort on bad plan');
        } catch (RuntimeException) {
            self::assertSame($before, $this->stateDump());
        }
        try {
            $strategy->execute([
                'ok' => true, 'state' => 'before',
                'reference' => self::REF['decision_reference'],
                'digest' => $plan['digest'],
            ], []);
            self::fail('expected abort under lock');
        } catch (RuntimeException) {
            self::assertSame($before, $this->stateDump());
        }
    }

    /** @return array<string,array{0:string,1:callable}> */
    public static function drifts(): array
    {
        return [
            'invoice issued on 4804' => ['billing_evidence_present', fn () => DB::table('Invoice')->insert([
                'id' => 9999, 'StudentID' => 44, 'StudentClassID' => 4804, 'IssueDate' => '2026-12-07',
                'TotalAmount' => 8000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'Note' => '',
                'created_at' => now(), 'updated_at' => now(),
            ])],
            'from course stopped' => ['from_course_mismatch', fn () => DB::table('StudentClass')->where('ID', 4804)->update(['Stop' => 1])],
            'to course non-zero charge' => ['to_course_mismatch', fn () => DB::table('StudentClass')->where('ID', 4955)->update(['Charge' => 1000])],
            'moved lesson teacher mismatch' => ['moved_learning_record_mismatch', fn () => DB::table('LearningRecord')->where('id', 25465)->update(['TeacherID' => 71])],
            'tail 50243 gained sign-in' => ['tail_lesson_activity', fn () => DB::table('StudentSingIn')->insert([
                'StudentClassID' => 4955, 'ClassSessionID' => 50243, 'StudentID' => 44, 'TeacherID' => 53,
                'Status' => 'present', 'SignInDT' => '2027-01-11 16:00:00',
            ])],
            'dec 30 already occupied' => ['restore_slot_occupied', fn () => DB::table('ClassSession')->insert([
                'id' => 60001, 'StudentClassID' => 4804, 'SessionDate' => '2026-12-30',
                'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
                'created_at' => now(), 'updated_at' => now(),
            ])],
            'nov 9 occupied on 4955' => ['to_course_moved_date_occupied', fn () => DB::table('ClassSession')->insert([
                'id' => 60002, 'StudentClassID' => 4955, 'SessionDate' => '2026-11-09',
                'StartTime' => '16:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled',
                'created_at' => now(), 'updated_at' => now(),
            ])],
            'reschedule anchor missing' => ['reschedule_anchor_missing', fn () => DB::table('schedules')->where('id', 16255)->delete()],
            'extra child schedule row' => ['schedule_chain_children_present', fn () => DB::table('schedules')->insert([
                'id' => 16257, 'student_id' => 44, 'teacher_id' => 53, 'branch_id' => 9,
                'student_course_id' => 4804, 'day_of_week' => 2, 'schedule_date' => '2026-11-10',
                'start_time' => '16:00:00', 'end_time' => '18:00:00', 'duration_hours' => 2,
                'status' => 'scheduled', 'type' => 'extra', 'deduction' => 1,
                'original_schedule_id' => 16256, 'created_at' => now(), 'updated_at' => now(),
            ])],
            'extra reverse ledger row on 48562' => ['moved_ledger_mismatch', fn () => DB::table('session_deduction_ledger')->insert([
                'student_class_id' => 4804, 'class_session_id' => 48562, 'event_type' => 'reverse',
                'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
            ])],
            'to course start date drifted' => ['to_course_dates_before_mismatch', fn () => DB::table('StudentClass')->where('ID', 4955)->update(['StartDate' => '2026-11-15 00:00:00'])],
        ];
    }
}
