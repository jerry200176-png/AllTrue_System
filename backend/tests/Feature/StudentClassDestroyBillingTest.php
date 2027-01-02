<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ScheduleGuardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StudentClassDestroyBillingTest extends TestCase
{
    use RefreshDatabase;

    private function auth(string $type = 'D'): array
    {
        $user = User::create(['LoginName' => 'del-' . uniqid() . '@example.com', 'Name' => '帳務測試', 'PSW' => 'secret', 'type' => $type, 'phone' => '0900000000']);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['Authorization' => "Bearer {$token}"];
    }

    private function student(): Student
    {
        return Student::create(['name' => '刪除測試生', 'CampusID' => 1, 'ClassID' => 1, 'SchoolName' => 'T', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function course(int $studentId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-04-01', 'TotalHours' => 20, 'Charge' => 1000, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
    }

    private function invoice(StudentClass $c, int $paid = 0): int
    {
        return DB::table('Invoice')->insertGetId(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'IssueDate' => '2026-09-01',
            'TotalAmount' => 1000, 'PaidAmount' => $paid, 'Status' => $paid ? 'paid' : 'unpaid']);
    }

    private function assertUntouched(StudentClass $c, int $invoiceId, string $status): void
    {
        $this->assertNotNull(StudentClass::find($c->ID));
        $this->assertSame($status, Invoice::find($invoiceId)->Status);
        $this->assertSame(0, DB::table('security_audit_events')->where('event_type', 'student_class.deleted')->count());
    }

    public function test_unpaid_invoice_is_voided_and_audited_then_contract_deleted(): void
    {
        $c = $this->course($this->student()->id);
        $inv = $this->invoice($c);

        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())->assertOk();

        $this->assertNull(StudentClass::find($c->ID));
        $invoice = Invoice::find($inv);
        $this->assertSame('void', $invoice->Status);
        $this->assertStringContainsString("合約 #{$c->ID} 刪除", (string) $invoice->Note);
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.deleted')->count());
    }

    public function test_deleted_contract_projection_does_not_block_the_teachers_slot(): void
    {
        $course = $this->course($this->student()->id);
        $date = now()->addDays(2);
        $slot = [
            'teacher_id' => $course->TeacherID,
            'branch_id' => 1,
            'schedule_date' => $date->toDateString(),
            'day_of_week' => $date->dayOfWeekIso,
            'start_time' => '23:00',
            'end_time' => '23:30',
            'class_type' => 'one_on_one',
        ];
        $projection = DB::table('schedules')->insertGetId($slot + [
            'student_id' => $course->StudentID,
            'student_course_id' => $course->ID,
            'status' => 'scheduled',
            'type' => 'normal',
        ]);
        $recurringSlot = $slot + [
            'slots' => [$slot],
            'start_date' => $date->toDateString(),
            'end_date' => $date->toDateString(),
        ];
        $guard = app(ScheduleGuardService::class);
        $this->assertNotEmpty($guard->validateScheduleOccurrence($slot));
        $this->assertNotEmpty($guard->validateRecurringCourse($recurringSlot));

        $this->deleteJson("/api/v1/student-classes/{$course->ID}", [], $this->auth())->assertOk();

        // The delete takes its schedule rows with it (in-app #650/#651).
        $this->assertDatabaseMissing('schedules', ['id' => $projection]);
        // Rows left by deletes before that fix still must not occupy the slot.
        DB::table('schedules')->insert($slot + [
            'student_id' => $course->StudentID,
            'student_course_id' => $course->ID,
            'status' => 'scheduled',
            'type' => 'normal',
        ]);
        $this->assertSame([], $guard->validateScheduleOccurrence($slot));
        $this->assertSame([], DB::transaction(fn () => $guard->validateScheduleOccurrence($slot, lock: true)));
        $this->assertSame([], $guard->validateRecurringCourse($recurringSlot));

        DB::table('schedules')->insert($slot + [
            'student_id' => $this->student()->id,
            'student_course_id' => null,
            'status' => 'scheduled',
            'type' => 'extra',
        ]);
        $this->assertNotEmpty($guard->validateScheduleOccurrence($slot));
        $this->assertNotEmpty($guard->validateRecurringCourse($recurringSlot));
    }

    public function test_paid_flag_and_foreign_item_on_own_invoice_block_delete(): void
    {
        $student = $this->student();
        $legacyPaid = $this->course($student->id);
        $legacyPaid->forceFill(['Paid' => 1])->save();
        $this->deleteJson("/api/v1/student-classes/{$legacyPaid->ID}", [], $this->auth())->assertStatus(422);
        $this->assertNotNull(StudentClass::find($legacyPaid->ID));

        $anchor = $this->course($student->id);
        $other = $this->course($student->id);
        $inv = $this->invoice($anchor);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $inv, 'StudentClassID' => $other->ID, 'Description' => 'x', 'Amount' => 500]);
        $this->deleteJson("/api/v1/student-classes/{$anchor->ID}", [], $this->auth())->assertStatus(422);
        $this->assertUntouched($anchor, $inv, 'unpaid');
    }

    /** in-app #483: a contract with no lesson used but a reminder sent says which record blocks the delete. */
    public function test_history_refusal_names_the_blocking_record(): void
    {
        $c = $this->course($this->student()->id);
        \Illuminate\Support\Facades\DB::table('dunning_events')->insert(['student_id' => $c->StudentID, 'student_class_id' => $c->ID, 'campus_id' => 1,
            'rule_key' => 'due', 'channel' => 'in_app', 'sent_at' => now()]);

        $res = $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())->assertStatus(422)
            ->assertJsonPath('code', 'course_has_history')->assertJsonPath('reasons', ['dunning_events']);
        $this->assertStringContainsString('繳費提醒', $res->json('message'));
        $this->assertStringContainsString('尚未收款的費用不會自動免除', $res->json('message'));
        $this->assertNotNull(StudentClass::find($c->ID));
    }

    public function test_long_note_is_bounded_and_actor_recorded(): void
    {
        $c = $this->course($this->student()->id);
        $inv = $this->invoice($c);
        DB::table('Invoice')->where('id', $inv)->update(['Note' => str_repeat('a', 255)]);
        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())->assertOk();
        $note = (string) Invoice::find($inv)->Note;
        $this->assertLessThanOrEqual(255, mb_strlen($note));
        $this->assertStringContainsString("合約 #{$c->ID} 刪除", $note);
        $this->assertStringNotContainsString('by -', $note);
    }

    public function test_teacher_cannot_void_invoices_by_deleting(): void
    {
        $c = $this->course($this->student()->id);
        $inv = $this->invoice($c);
        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth('T'))->assertStatus(403);
        $this->assertUntouched($c, $inv, 'unpaid');
    }

    public function test_package_member_is_never_deleted_alone(): void
    {
        $c = $this->course($this->student()->id);
        $c->forceFill(['PackageID' => 7])->save();
        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())->assertStatus(422);
        $this->assertNotNull(StudentClass::find($c->ID));
    }

    public function test_attendance_history_and_legacy_pay_block_delete(): void
    {
        $student = $this->student();
        $legacy = $this->course($student->id);
        $legacy->forceFill(['Pay' => 500])->save();
        $this->deleteJson("/api/v1/student-classes/{$legacy->ID}", [], $this->auth())->assertStatus(422);

        $attended = $this->course($student->id);
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $attended->ID, 'event_type' => 'deduct', 'source' => 'attendance',
            'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/v1/student-classes/{$attended->ID}", [], $this->auth())->assertStatus(422);
        $this->assertNotNull(StudentClass::find($attended->ID));
    }

    public function test_student_with_deduction_history_is_not_purged(): void
    {
        $student = $this->student();
        $c = $this->course($student->id);
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $c->ID, 'event_type' => 'deduct', 'source' => 'attendance',
            'created_at' => now(), 'updated_at' => now()]);
        $this->deleteJson("/api/v1/students/{$student->id}", [], $this->auth())->assertStatus(422);
        $this->assertNotNull(Student::find($student->id));
    }

    private function lesson(StudentClass $course): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course->ID, 'SessionDate' => '2026-05-01',
            'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function packageDebit(StudentClass $course, ?int $lesson): void
    {
        DB::table('package_session_ledger')->insert([
            'package_id' => 31, 'student_class_id' => $course->ID, 'class_session_id' => $lesson,
            'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_old_package_entry_without_a_lesson_keeps_a_detached_contract_and_invoice(): void
    {
        $course = $this->course($this->student()->id);
        $invoice = $this->invoice($course);
        $this->packageDebit($course, null);
        $result = $this->deleteJson("/api/v1/student-classes/{$course->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('code', 'course_has_history')
            ->assertJsonPath('reasons', ['package_session_ledger']);
        $this->assertStringContainsString('共用堂數', $result->json('message'));
        $this->assertUntouched($course, $invoice, 'unpaid');
        $this->assertDatabaseCount('package_session_ledger', 1);
    }

    public function test_package_history_protects_the_lesson_even_after_it_changed_contracts_and_was_reversed(): void
    {
        $student = $this->student();
        $old = $this->course($student->id);
        $current = $this->course($student->id);
        $lesson = $this->lesson($current);
        $this->packageDebit($old, $lesson);
        DB::table('package_session_ledger')->insert([
            'package_id' => 31, 'student_class_id' => $old->ID, 'class_session_id' => $lesson,
            'delta' => 1, 'reason' => 'reverse', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson("/api/v1/student-classes/{$current->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('reasons', ['package_session_ledger']);
        $this->assertDatabaseHas('ClassSession', ['id' => $lesson]);
        $this->assertDatabaseCount('package_session_ledger', 2);
    }

    public function test_course_debit_still_protects_the_lesson_when_the_ledger_names_another_course(): void
    {
        $student = $this->student();
        $old = $this->course($student->id);
        $current = $this->course($student->id);
        $lesson = $this->lesson($current);
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $old->ID, 'class_session_id' => $lesson,
            'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deleteJson("/api/v1/student-classes/{$current->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('reasons', ['session_deduction_ledger']);
        $this->assertDatabaseHas('ClassSession', ['id' => $lesson]);
    }

    public function test_purge_cannot_remove_legacy_package_evidence_even_in_a_mixed_batch(): void
    {
        $student = $this->student();
        $course = $this->course($student->id);
        $lesson = $this->lesson($course);
        $this->packageDebit($course, $lesson);
        $plain = $this->student();
        $headers = $this->auth();
        $batch = ['student_ids' => [$plain->id, $student->id]];
        $result = $this->postJson('/api/v1/students/bulk-delete', $batch, $headers)
            ->assertStatus(422)->assertJsonPath('paid_student_ids', [$student->id]);
        $this->assertStringContainsString('課務', $result->json('message'));
        $result = $this->deleteJson("/api/v1/students/{$student->id}", [], $headers)->assertStatus(422);
        $this->assertStringContainsString('課務', $result->json('message'));
        $this->assertNotNull(Student::find($student->id));
        $this->assertNotNull(Student::find($plain->id));
        $this->assertNotNull(StudentClass::find($course->ID));
        $this->assertDatabaseHas('ClassSession', ['id' => $lesson]);
        $this->assertDatabaseCount('package_session_ledger', 1);
    }

    public function test_legacy_sign_in_without_a_lesson_id_is_still_history(): void
    {
        $course = $this->course($this->student()->id);
        DB::table('StudentSingIn')->insert([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'TeacherID' => 1,
            'SignInDT' => now(), 'SessionDeducted' => 1, 'Status' => 'present', 'MDT' => now(),
        ]);
        $this->deleteJson("/api/v1/student-classes/{$course->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('reasons', ['sign_in']);
        $this->assertNotNull(StudentClass::find($course->ID));
    }

    public function test_approved_review_protects_a_lesson_even_if_its_attendance_is_missing(): void
    {
        $student = $this->student();
        $course = $this->course($student->id);
        $lesson = $this->lesson($course);
        DB::table('LearningRecord')->insert([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $lesson, 'TeacherID' => 99,
            'Status' => 'approved', 'Content' => '測試評量', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $headers = $this->auth();
        $this->deleteJson("/api/v1/student-classes/{$course->ID}", [], $headers)
            ->assertStatus(422)->assertJsonPath('reasons', ['approved_review']);
        $this->deleteJson("/api/v1/students/{$student->id}", [], $headers)->assertStatus(422);
        $this->assertDatabaseHas('ClassSession', ['id' => $lesson]);
        $this->assertDatabaseHas('LearningRecord', ['ClassSessionID' => $lesson]);
    }

    public function test_unrelated_history_does_not_block_an_unreferenced_lesson(): void
    {
        $student = $this->student();
        $old = $this->course($student->id);
        $oldLesson = $this->lesson($old);
        $this->packageDebit($old, $oldLesson);
        $new = $this->course($student->id);
        $newLesson = $this->lesson($new);
        $this->deleteJson("/api/v1/student-classes/{$new->ID}", [], $this->auth())->assertOk();
        $this->assertDatabaseMissing('ClassSession', ['id' => $newLesson]);
        $this->assertDatabaseHas('ClassSession', ['id' => $oldLesson]);
        $this->assertDatabaseCount('package_session_ledger', 1);
    }

    public function test_payment_blocks_delete(): void
    {
        $c = $this->course($this->student()->id);
        $inv = $this->invoice($c, 1000);
        DB::table('Payment')->insert(['InvoiceID' => $inv, 'Amount' => 1000, 'PaidAt' => now(), 'Method' => 'cash']);

        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('code', 'course_has_payment_history')
            ->assertJsonPath('message', '這門課有收款或繳費回報，不能直接刪除。請先查看帳務與紀錄，確認款項和舊課狀態。');
        $this->assertSame(1, DB::table('Payment')->where('InvoiceID', $inv)->count());
        $this->assertUntouched($c, $inv, 'paid');
    }

    public function test_pending_report_blocks_delete(): void
    {
        $c = $this->course($this->student()->id);
        $inv = $this->invoice($c);
        DB::table('payment_reports')->insert(['StudentID' => $c->StudentID, 'StudentClassID' => $c->ID, 'reported_by_name' => '家長',
            'payment_date' => '2026-09-02', 'reported_amount' => 1000, 'status' => 'pending', 'report_token_hash' => 'x', 'token_expires_at' => now()->addDay()]);

        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())->assertStatus(422)
            ->assertJsonPath('code', 'course_has_payment_history');
        $this->assertSame('pending', DB::table('payment_reports')->where('StudentClassID', $c->ID)->value('status'));
        $this->assertUntouched($c, $inv, 'unpaid');
    }

    public function test_shared_invoice_item_blocks_delete(): void
    {
        $s = $this->student();
        $c = $this->course($s->id);
        $other = $this->course($s->id);
        $inv = $this->invoice($c);
        $shared = $this->invoice($other);
        DB::table('InvoiceItem')->insert(['InvoiceID' => $shared, 'StudentClassID' => $c->ID, 'Description' => 'x', 'Amount' => 1000]);

        $this->deleteJson("/api/v1/student-classes/{$c->ID}", [], $this->auth())
            ->assertStatus(422)->assertJsonPath('message', '此合約在合併帳單中，請先到帳務處理該帳單');
        $this->assertUntouched($c, $inv, 'unpaid');
    }

    public function test_student_delete_with_payment_is_refused_single_and_bulk(): void
    {
        $h = $this->auth();
        $paidStudent = $this->student();
        $plain = $this->student();
        $c = $this->course($paidStudent->id);
        $inv = $this->invoice($c, 1000);
        DB::table('Payment')->insert(['InvoiceID' => $inv, 'Amount' => 1000, 'PaidAt' => now(), 'Method' => 'cash']);

        $this->deleteJson("/api/v1/students/{$paidStudent->id}", [], $h)->assertStatus(422);
        $this->postJson('/api/v1/students/bulk-delete', ['student_ids' => [$plain->id, $paidStudent->id]], $h)->assertStatus(422);

        $this->assertNotNull(Student::find($paidStudent->id));
        $this->assertNotNull(Student::find($plain->id));
        $this->assertNotNull(Invoice::find($inv));
    }
}
