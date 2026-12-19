<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #4188: a plain pause on /student-classes/{id}/pause must not undo a committed close. */
class StudentClassPauseCloseGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plain_pause_after_committed_close_is_refused_and_close_survives(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture();
        $future = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');

        $this->close($token, $course)->assertOk();
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $future)->value('Status'));

        $this->lifecycle($token, $course, ['action' => 'pause', 'cancel_remaining' => true])->assertStatus(409)
            ->assertJsonPath('error_code', 'course_already_closed')
            ->assertJsonPath('closed_reason', 'settled');

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('settled', $course->closed_reason);
        $this->assertSame('2026-10-16', substr((string) $course->EndDate, 0, 10));
    }

    /** #5605 (in-app #589): closing after the end date keeps the original end date; closing early still ends today. */
    public function test_close_keeps_an_end_date_that_already_passed(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $past] = $this->fixture(['ScheduleMode' => 'date', 'EndDate' => '2026-08-31']);
        [$earlyToken, $early] = $this->fixture(['ScheduleMode' => 'date', 'EndDate' => '2026-12-31']);

        $this->close($token, $past)->assertOk();
        $this->close($earlyToken, $early)->assertOk();

        $this->assertSame('2026-08-31', substr((string) $past->refresh()->EndDate, 0, 10));
        $this->assertSame(1, (int) $past->Stop);
        $this->assertSame('2026-10-16', substr((string) $early->refresh()->EndDate, 0, 10));
    }

    public function test_plain_pause_after_pending_reconciliation_close_is_refused(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['Paid' => 0, 'Charge' => 8000]);

        $this->close($token, $course)->assertOk()->assertJsonPath('pending_reconciliation', true);

        $this->lifecycle($token, $course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('settled_pending', $course->closed_reason);
    }

    public function test_close_after_plain_pause_still_closes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture();

        $this->lifecycle($token, $course, ['action' => 'pause'])->assertOk();
        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('completed', $course->closed_reason, 'Paid count course with nothing left pauses as completed (unchanged).');

        $this->close($token, $course)->assertOk();
        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('settled', $course->closed_reason);
    }

    public function test_close_after_plain_pause_of_course_with_remaining_sessions(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['RemainingSessions' => 3, 'UsedSessions' => 5]);

        $this->lifecycle($token, $course, ['action' => 'pause'])->assertOk();
        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertNull($course->closed_reason);

        // A paused course that is not closed can still be paused again (idempotent, unchanged).
        $this->lifecycle($token, $course, ['action' => 'pause'])->assertOk();

        $this->lifecycle($token, $course, ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true])->assertOk();
        $course->refresh();
        $this->assertSame('settled', $course->closed_reason);
    }

    /** #5410: the newly reachable paused-course entry retains teaching and outstanding money. */
    public function test_closing_paused_unpaid_course_preserves_completed_lessons_and_does_not_waive_fees(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture([
            'Stop' => 1, 'Paid' => 0, 'Charge' => 4800, 'Rate' => 600,
            'UsedSessions' => 5, 'RemainingSessions' => 3,
        ]);
        $held = [];
        foreach (['2026-10-01', '2026-10-03', '2026-10-05', '2026-10-07', '2026-10-09'] as $date) {
            $held[] = $this->createClassSession((int) $course->ID, $date, 'completed');
        }
        $future = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');
        $before = DB::table('ClassSession')->whereIn('ID', $held)->orderBy('ID')->get()->toJson();

        $this->lifecycle($token, $course, ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true])
            ->assertOk()->assertJsonPath('pending_reconciliation', true);

        $course->refresh();
        $this->assertSame('settled_pending', $course->closed_reason);
        foreach (['Stop' => 1, 'Paid' => 0, 'Charge' => 4800, 'Rate' => 600, 'UsedSessions' => 5, 'RemainingSessions' => 3] as $field => $expected) {
            $this->assertSame($expected, (int) $course->getAttribute($field), $field);
        }
        $this->assertSame($before, DB::table('ClassSession')->whereIn('ID', $held)->orderBy('ID')->get()->toJson());
        $this->assertSame('cancelled', DB::table('ClassSession')->where('ID', $future)->value('Status'));
        $this->assertDatabaseCount('Invoice', 0);
        $this->assertDatabaseCount('Payment', 0);
        $this->assertDatabaseCount('payment_reports', 0);
    }

    public function test_resume_after_committed_close_is_refused_and_row_unchanged(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['RemainingSessions' => 2, 'UsedSessions' => 6]);
        $past = $this->createClassSession((int) $course->ID, '2026-10-10', 'attended');
        $future = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');

        $this->lifecycle($token, $course, ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true])->assertOk();
        $before = (array) DB::table('StudentClass')->where('ID', $course->ID)->first();
        $futureNote = DB::table('ClassSession')->where('id', $future)->value('Note');

        // The next day the close is no longer the director's to undo (Founder 2026-12-05: same day only).
        Carbon::setTestNow(Carbon::parse('2026-10-17 09:00:00'));
        $this->lifecycle($token, $course, ['action' => 'resume'])->assertStatus(409)
            ->assertJsonPath('error_code', 'course_closed_use_renewal')
            ->assertJsonPath('closed_reason', 'settled');

        $this->assertSame($before, (array) DB::table('StudentClass')->where('ID', $course->ID)->first());
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $past)->value('Status'));
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $future)->value('Status'));
        $this->assertSame($futureNote, DB::table('ClassSession')->where('id', $future)->value('Note'));
    }

    public function test_resume_after_pending_reconciliation_close_is_refused(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['Paid' => 0, 'Charge' => 8000]);
        $this->close($token, $course)->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-10-17 09:00:00')); // the next day: no longer the director's own same-day undo
        $this->lifecycle($token, $course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('settled_pending', $course->closed_reason);
    }

    public function test_resume_of_merely_paused_course_still_works(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['RemainingSessions' => 3, 'UsedSessions' => 5]);
        $future = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');

        $this->lifecycle($token, $course, ['action' => 'pause'])->assertOk();
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $future)->value('Status'));

        $this->lifecycle($token, $course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 1);

        $course->refresh();
        $this->assertSame(0, (int) $course->Stop);
        $this->assertNull($course->closed_reason);
        $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $future)->value('Status'));
    }

    public function test_monthly_pause_stays_resumable_paid_or_unpaid(): void
    {
        // #6456: a 月結 plain pause keeps closed_reason null. Rows stored before as completed, or settled_pending while
        // unpaid, may be old pauses: both stay a resume (#4200 review).
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        foreach ([['Paid' => 1, 'Charge' => 0], ['Paid' => 0, 'Charge' => 8000]] as $money) {
            [$token, $course] = $this->fixture(['ScheduleMode' => 'date', 'EndDate' => '2026-12-31'] + $money);
            $this->lifecycle($token, $course, ['action' => 'pause'])->assertOk();
            $this->assertNull($course->fresh()->closed_reason);
            $this->lifecycle($token, $course, ['action' => 'resume'])->assertOk();
            DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => $money['Paid'] ? 'completed' : 'settled_pending']);

            $this->lifecycle($token, $course, ['action' => 'resume'])->assertOk();
            $course->refresh();
            $this->assertSame(0, (int) $course->Stop);
            $this->assertNull($course->closed_reason);
        }
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->count());

        // An explicit 結案 (settled) of a monthly course stays guarded.
        [$token, $course] = $this->fixture(['ScheduleMode' => 'date', 'EndDate' => '2026-12-31']);
        $this->close($token, $course)->assertOk();
        $this->assertSame('settled', $course->fresh()->closed_reason);
        Carbon::setTestNow(Carbon::parse('2026-10-17 09:00:00')); // past the closer's own same-day undo
        $this->lifecycle($token, $course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
    }

    public function test_unsupported_reason_cannot_bypass_the_close_guard(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture();
        $this->close($token, $course)->assertOk();

        $this->lifecycle($token, $course, ['action' => 'pause', 'reason' => 'manual'])->assertStatus(422)->assertJsonPath('error_code', 'invalid_close_reason');

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('settled', $course->closed_reason);
    }

    public function test_plain_pause_keeps_a_close_reason_when_stop_has_drifted_to_zero(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$token, $course] = $this->fixture(['RemainingSessions' => 3, 'UsedSessions' => 5, 'Stop' => 0]);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['closed_reason' => 'settled']);

        $this->lifecycle($token, $course, ['action' => 'pause'])->assertStatus(409)->assertJsonPath('error_code', 'course_already_closed');

        $course->refresh();
        $this->assertSame(0, (int) $course->Stop);
        $this->assertSame('settled', $course->closed_reason);
    }

    /** @return array{0: string, 1: StudentClass} */
    /** Founder 2026-10-28: only a super admin undoes a mistaken close, with a reason; audited. */
    public function test_super_admin_reopens_a_committed_close_with_a_reason(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$director, $course] = $this->fixture();
        $this->close($director, $course)->assertOk();
        $this->assertSame('settled', $course->fresh()->closed_reason);
        Carbon::setTestNow(Carbon::parse('2026-10-17 09:00:00')); // past the closer's own same-day undo
        // A director keeps the 續課 answer, even with a reason.
        $this->lifecycle($director, $course, ['action' => 'resume', 'reopen_reason' => '按錯結案'])->assertStatus(409)
            ->assertJsonPath('error_code', 'course_closed_use_renewal');
        $admin = $this->createSuperAdminToken();
        // A super admin without a reason is refused too.
        $this->lifecycle($admin, $course, ['action' => 'resume'])->assertStatus(409);
        $this->lifecycle($admin, $course, ['action' => 'resume', 'reopen_reason' => '主任按錯結案'])->assertOk();
        $fresh = $course->fresh();
        $this->assertSame(0, (int) $fresh->Stop);
        $this->assertNull($fresh->closed_reason);
        $audit = \Illuminate\Support\Facades\DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->get();
        $this->assertCount(1, $audit);
        $this->assertSame('settled', json_decode($audit[0]->metadata, true)['reason_code']); // the undone close survives in the audit
    }

    /** 2026-12-05 (course 5197): the close moves EndDate to its own day; the reopen puts it back on the last restored lesson. */
    public function test_reopen_restores_the_lessons_and_the_end_date_the_close_cut(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$director, $course] = $this->fixture(['EndDate' => '2026-11-30']);
        $next = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');
        $last = $this->createClassSession((int) $course->ID, '2026-11-30', 'scheduled');
        $this->close($director, $course)->assertOk();
        $this->assertSame('2026-10-16', substr((string) $course->fresh()->EndDate, 0, 10));

        $this->lifecycle($this->createSuperAdminToken(), $course, ['action' => 'resume', 'reopen_reason' => '主任按錯結案'])
            ->assertOk()->assertJsonPath('restored_count', 2);

        $this->assertSame('2026-11-30', substr((string) $course->fresh()->EndDate, 0, 10));
        $this->assertSame(['scheduled', 'scheduled'], DB::table('ClassSession')->whereIn('id', [$next, $last])->pluck('Status')->all());
    }

    /** Founder 2026-12-05 (course 5197): the person who closed a course by mistake undoes it the same day; nobody else may. */
    public function test_the_director_who_closed_undoes_it_the_same_day_and_another_director_cannot(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        [$director, $course] = $this->fixture(['EndDate' => '2026-11-30']);
        $next = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');
        $this->close($director, $course)->assertOk();
        $other = $this->createDirectorToken((int) Student::find($course->StudentID)->CampusID);

        Carbon::setTestNow(Carbon::parse('2026-10-16 17:00:00'));
        $this->lifecycle($other, $course, ['action' => 'resume'])->assertStatus(409)->assertJsonPath('error_code', 'course_closed_use_renewal');
        $this->lifecycle($director, $course, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 1);

        $this->assertSame(0, (int) $course->fresh()->Stop);
        $this->assertNull($course->fresh()->closed_reason);
        $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $next)->value('Status'));
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.close_reopened')->count());

        // A close that came later by a path that writes no record (renewal, repair) is not undone with the old record,
        // and a second director pressing close on a closed course gets no record of their own.
        DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1, 'closed_reason' => 'settled']);
        $this->lifecycle($director, $course, ['action' => 'resume'])->assertStatus(409);
        $this->close($other, $course);
        $this->lifecycle($other, $course, ['action' => 'resume'])->assertStatus(409);
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.closed')->count());
    }

    /** #5930 (course 5197): a wrong bill amount is fixed with 更正帳單, not by closing a course that still has lessons. */
    public function test_close_is_refused_while_the_bill_differs_from_the_fee_and_lessons_remain(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        config(['billing.bill_correction_campus_ids' => 'all']);
        [$director, $course] = $this->fixture(['Paid' => 0, 'Charge' => 8000, 'Rate' => 1000, 'RemainingSessions' => 7, 'UsedSessions' => 1]);
        $future = $this->createClassSession((int) $course->ID, '2026-10-20', 'scheduled');
        $bill = DB::table('Invoice')->insertGetId(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-10-01',
            'TotalAmount' => 9600, 'PaidAmount' => 8000, 'Status' => 'partial', 'ScheduleModeAtIssue' => 'count']);
        DB::table('Payment')->insert(['InvoiceID' => $bill, 'Amount' => 8000, 'PaidAt' => '2026-10-01', 'Method' => 'cash']);
        $body = ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true];

        $this->lifecycle($director, $course, $body)->assertStatus(422)
            ->assertJsonPath('error_code', 'bill_differs_from_fee')->assertJsonPath('correctable_invoice_id', $bill);
        $this->assertSame([0, null], [(int) $course->fresh()->Stop, $course->fresh()->closed_reason]);
        $this->assertSame('scheduled', DB::table('ClassSession')->where('id', $future)->value('Status'));

        // Once the bill equals the fee the same close goes through.
        DB::table('Invoice')->where('id', $bill)->update(['TotalAmount' => 8000, 'Status' => 'paid']);
        $this->lifecycle($director, $course, $body)->assertOk();
    }

    /** Codex on #5931: a course with several live bills cannot use 更正帳單 (ambiguous_invoice), so its close is not held back. */
    public function test_close_goes_through_when_the_bill_cannot_be_corrected(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-16 10:00:00'));
        config(['billing.bill_correction_campus_ids' => 'all']);
        [$director, $course] = $this->fixture(['Paid' => 0, 'Charge' => 8000, 'Rate' => 1000, 'RemainingSessions' => 7, 'UsedSessions' => 1]);
        foreach ([4000, 2000] as $total) {
            DB::table('Invoice')->insert(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-10-01',
                'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => 'unpaid', 'ScheduleModeAtIssue' => 'count']);
        }

        $this->lifecycle($director, $course, ['action' => 'pause', 'reason' => 'settled', 'forfeit_remaining' => true])->assertOk();
        $this->assertSame(1, (int) $course->fresh()->Stop);
    }

    public function test_super_admin_cannot_reopen_a_waived_or_converted_close(): void
    {
        $admin = $this->createSuperAdminToken();
        foreach (['waived', 'converted_trial'] as $closed) {
            [, $course] = $this->fixture(['Stop' => 1, 'closed_reason' => $closed]);
            // waived is settlement-locked (422); converted_trial keeps the 續課 answer (409).
            $this->assertContains($this->lifecycle($admin, $course, ['action' => 'resume', 'reopen_reason' => '測試'])->status(), [409, 422]);
            $this->assertSame($closed, $course->fresh()->closed_reason);
        }
    }

    private function createSuperAdminToken(): string
    {
        $user = User::create([
            'LoginName' => 'pause-guard-sa-' . uniqid() . '@example.com', 'Name' => '超級管理員',
            'PSW' => 'secret', 'type' => 'S', 'phone' => '0900000001',
        ]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function fixture(array $overrides = []): array
    {
        $campus = Campus::factory()->create();
        $token = $this->createDirectorToken((int) $campus->id);
        $student = Student::create([
            'name' => 'Pause guard fixture', 'CampusID' => $campus->id, 'ClassID' => 1,
            'SchoolName' => 'Test School', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $course = StudentClass::create(array_merge([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1,
            'Period' => 4, 'StartDate' => '2026-09-01', 'TotalHours' => 16, 'Charge' => 0, 'Paid' => 1,
            'Rate' => 0, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8,
            'SessionDuration' => 120, 'RemainingSessions' => 0, 'ClassType' => 'one_on_one', 'UsedSessions' => 8,
        ], $overrides));

        return [$token, $course];
    }

    private function close(string $token, StudentClass $course): \Illuminate\Testing\TestResponse
    {
        return $this->lifecycle($token, $course, ['action' => 'pause', 'reason' => 'settled']);
    }

    private function lifecycle(string $token, StudentClass $course, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/student-classes/{$course->ID}/pause", $body, ['Authorization' => "Bearer {$token}"]);
    }

    private function createDirectorToken(int $campusId): string
    {
        $user = User::create([
            'LoginName' => 'pause-guard-' . uniqid() . '@example.com', 'Name' => '暫停結案測試主任',
            'PSW' => 'secret', 'type' => 'A', 'phone' => '0900000000',
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function createClassSession(int $courseId, string $date, string $status): int
    {
        return DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $courseId, 'SessionDate' => $date,
            'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => $status,
        ]);
    }
}
