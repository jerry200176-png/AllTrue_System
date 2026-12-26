<?php

namespace Tests\Feature;

use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\LineParentMessage;
use App\Models\PackageSessionLedger;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\StudentSignIn;
use App\Services\Line\ParentReplyDraft;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** #6440 step 3: what a director is offered as a reply. Every sentence and name here is made up. */
class ParentReplyDraftTest extends TestCase
{
    use RefreshDatabase;

    private const PARENT = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Campus $campus;

    private Student $child;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2027-01-06 18:30', 'Asia/Taipei')); // a Wednesday
        $this->campus = CampusFactory::new()->create();
        foreach ([1 => '英文', 2 => '數學'] as $id => $name) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 0]);
        }
        $this->child = $this->child('測試甲生');
    }

    private function child(string $name, ?Campus $campus = null): Student
    {
        $campusId = ($campus ?? $this->campus)->id;
        $student = StudentFactory::new()->create(['CampusID' => $campusId, 'enable' => 1, 'name' => $name]);
        StudentLineBinding::create(['student_id' => $student->id, 'line_user_id' => self::PARENT, 'campus_id' => $campusId, 'bound_at' => now(), 'verified_at' => now()]);

        return $student;
    }

    private function course(array $with = [], ?Student $student = null): StudentClass
    {
        return StudentClass::create($with + [
            'StudentID' => ($student ?? $this->child)->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-12-01', 'TotalHours' => 8, 'Charge' => 4000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionDuration' => 60, 'SessionCount' => 8, 'UsedSessions' => 2, 'RemainingSessions' => 6, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $date, string $status = 'scheduled', string $start = '18:00', string $end = '19:00'): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end, 'Status' => $status]);
    }

    private function bill(?StudentClass $course, int $total, string $status = 'unpaid'): Invoice
    {
        return Invoice::create(['StudentID' => $this->child->id, 'StudentClassID' => $course?->ID, 'IssueDate' => '2027-01-02', 'DueDate' => '2027-01-20',
            'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => $status]);
    }

    private function draft(string $text, array $with = []): array
    {
        $draft = app(ParentReplyDraft::class)->for(LineParentMessage::create($with + [
            'campus_id' => $this->campus->id, 'message_id' => 'm' . ++$this->sent, 'line_user_id' => self::PARENT,
            'student_ids' => StudentLineBinding::where('campus_id', $this->campus->id)->pluck('student_id')->all(), 'body' => $text, 'sent_at' => now(),
        ]));
        Http::assertNothingSent();

        return $draft;
    }

    private function assertHuman(string $text, ?string $reason = null, array $with = []): void
    {
        $draft = $this->draft($text, $with);
        $this->assertSame(['human', null], [$draft['state'], $draft['text']], $text);
        $this->assertNotSame('', (string) $draft['reason']);
        if ($reason !== null) {
            $this->assertStringContainsString($reason, $draft['reason'], $text);
        }
    }

    public function test_the_schedule_lists_lessons_not_over_yet(): void
    {
        $course = $this->course();
        $this->lesson($course, '2027-01-06', 'scheduled', '16:00', '17:00'); // over
        $this->lesson($course, '2027-01-08');
        $this->lesson($course, '2027-01-11', 'leave_requested');
        $this->lesson($course, '2027-01-12', 'cancelled');
        $this->lesson($course, '2027-02-20'); // beyond two weeks

        $draft = $this->draft('請問課表');
        $this->assertSame(['draft', 'schedule', null, [$this->child->id]], [$draft['state'], $draft['intent'], $draft['reason'], $draft['student_ids']]);
        $this->assertSame("您好，\n測試甲生 接下來的課：\n．1/8（五）18:00–19:00 英文\n．1/11（一）18:00–19:00 英文（請假處理中）", $draft['text']);
    }

    public function test_no_lesson_found_is_never_told_to_the_parent_as_no_lesson(): void
    {
        $this->course();
        $this->assertHuman('明天有課嗎', '查不到');
        $this->assertHuman('明天請假', '查不到');
    }

    public function test_lessons_left_come_from_the_shared_plan_once_and_a_monthly_course_has_none(): void
    {
        $plan = $this->sharedPlan();
        $english = $this->course(['PackageID' => $plan->id, 'RemainingSessions' => 3]);
        $this->course(['PackageID' => $plan->id, 'SubjectID' => 2, 'RemainingSessions' => 9]);
        PackageSessionLedger::create(['package_id' => $plan->id, 'student_class_id' => $english->ID, 'delta' => -1, 'reason' => 'attendance']);
        $this->course(['SubjectID' => 2, 'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0]);

        $this->assertSame("您好，\n測試甲生 目前的堂數：\n．英文、數學（共用）：還有 19 堂\n．數學：月結，不算剩餘堂數\n以上以系統紀錄為準，有疑問請再告訴我們。",
            $this->draft('還剩幾堂')['text']);
    }

    public function test_a_real_zero_is_said_and_a_missing_number_is_not_read_as_zero(): void
    {
        $course = $this->course(['UsedSessions' => 8, 'RemainingSessions' => 0]);
        $this->assertStringContainsString('英文：還有 0 堂', (string) $this->draft('還剩幾堂')['text']);

        DB::table('StudentClass')->where('ID', $course->ID)->update(['RemainingSessions' => null]);
        $this->assertHuman('還剩幾堂', '核對');
    }

    public function test_lessons_taught_past_the_purchase_are_left_to_a_person(): void
    {
        $course = $this->course(['SessionCount' => 1, 'UsedSessions' => 1, 'RemainingSessions' => 0]);
        $this->lesson($course, '2026-12-23', 'completed');
        $this->assertStringContainsString('還有 0 堂', (string) $this->draft('還剩幾堂')['text']);
        $this->lesson($course, '2026-12-30', 'completed');
        $this->assertHuman('還剩幾堂', '核對');
    }

    public function test_an_open_bill_is_quoted_and_a_paid_one_is_nothing_to_pay(): void
    {
        $bill = $this->bill($this->course(), 4000);
        $this->assertSame("您好，\n測試甲生 目前待繳的學費：\n．英文：NT$ 4,000\n以上以系統紀錄為準，有疑問請再告訴我們。", $this->draft('這期要繳多少錢')['text']);

        DB::table('Payment')->insert(['InvoiceID' => $bill->id, 'Amount' => 4000, 'Method' => 'cash', 'PaidAt' => now()]);
        $bill->update(['PaidAmount' => 4000, 'Status' => 'paid']);
        $this->assertStringContainsString('測試甲生 目前沒有待繳的學費。', (string) $this->draft('這期繳了嗎')['text']);
    }

    public function test_money_that_needs_checking_gets_no_draft(): void
    {
        $course = $this->course();
        $this->assertHuman('這期繳了嗎', '核對'); // no bill yet

        $bill = $this->bill($course, 4000);
        $loose = $this->bill(null, 900);
        $this->assertHuman('這期繳了嗎', '核對'); // a bill of no course
        $loose->update(['Status' => 'void']);
        $this->assertSame('draft', $this->draft('這期繳了嗎')['state']);

        $report = PaymentReport::create(['StudentID' => $this->child->id, 'StudentClassID' => $course->ID, 'InvoiceID' => $bill->id,
            'reported_amount' => 4000, 'reported_by_name' => '合成家長', 'report_token_hash' => str_repeat('0', 64), 'token_expires_at' => now(), 'payment_method' => 'transfer', 'payment_date' => '2027-01-05', 'status' => 'pending']);
        $this->assertHuman('這期繳了嗎', '還沒核對');
        $report->delete();

        DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1]);
        $this->assertHuman('這期繳了嗎', '核對'); // an old debt on an ended course
    }

    public function test_a_bill_whose_columns_and_payments_disagree_is_never_asked_for_again(): void
    {
        $bill = $this->bill($this->course(), 4000);
        $this->assertSame('draft', $this->draft('這期要繳多少錢')['state']);
        foreach ([['PaidAmount' => 2000, 'Status' => 'partial'], ['PaidAmount' => 0, 'Status' => 'paid']] as $old) {
            DB::table('Invoice')->where('id', $bill->id)->update($old);
            $this->assertHuman('這期要繳多少錢', '核對');
        }
    }

    public function test_a_bill_in_another_childs_name_on_this_course_never_reaches_this_parent(): void
    {
        $course = $this->course();
        $own = $this->bill($course, 4000);
        $strangers = [
            StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => '合成同校']),
            StudentFactory::new()->create(['CampusID' => CampusFactory::new()->create()->id, 'enable' => 1, 'name' => '合成他校']),
        ];
        foreach ($strangers as $stranger) {
            $stray = $this->bill($course, 7777);
            $stray->update(['StudentID' => $stranger->id]);
            $this->assertHuman('這期要繳多少錢', '核對'); // beside the child's own bill
            $own->update(['Status' => 'void']);
            $this->assertHuman('這期要繳多少錢', '核對'); // the only bill there is
            DB::table('Payment')->insert(['InvoiceID' => $stray->id, 'Amount' => 7777, 'Method' => 'cash', 'PaidAt' => now()]);
            $stray->update(['PaidAmount' => 7777, 'Status' => 'paid']);
            $this->assertHuman('這期繳了嗎', '核對'); // paid by the other family: not "nothing to pay" here
            $stray->update(['Status' => 'void']);
            $own->update(['Status' => 'unpaid']);
            $this->assertStringContainsString('NT$ 4,000', (string) $this->draft('這期要繳多少錢')['text']); // a voided one no longer counts
        }
    }

    public function test_a_stray_sign_in_that_would_hide_a_lesson_stops_the_schedule_and_leave_drafts(): void
    {
        $course = $this->course();
        $lesson = $this->lesson($course, '2027-01-07');
        $this->lesson($course, '2027-01-08');
        $stranger = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => '合成同校']);
        $other = $this->course(['SubjectID' => 2]);
        foreach ([[$stranger->id, $course->ID], [$this->child->id, $other->ID]] as [$studentId, $courseId]) {
            $stray = StudentSignIn::create(['StudentID' => $studentId, 'StudentClassID' => $courseId, 'ClassSessionID' => $lesson->id,
                'TeacherID' => 1, 'SignInDT' => '2027-01-06 17:58:00', 'Status' => 'present', 'SessionDeducted' => 0, 'MDate' => now()]);
            $this->assertHuman('請問課表', '掛錯');
            $this->assertHuman('想請假', '掛錯');
            $stray->update(['VoidedAt' => now()]);
            $this->assertStringContainsString('1/7（四）', (string) $this->draft('請問課表')['text']);
            DB::table('StudentSingIn')->where('id', $stray->id)->delete(); // one record per lesson
        }
    }

    public function test_weekly_lessons_not_written_as_rows_yet_are_listed_with_the_ones_that_are(): void
    {
        $course = $this->course(['StartDate' => '2027-01-06', 'SessionCount' => 4, 'UsedSessions' => 0, 'RemainingSessions' => 4, 'week' => 5, 'time' => '18:00']);
        $this->lesson($course, '2027-01-08');

        $text = (string) $this->draft('請問課表')['text'];
        $this->assertSame(1, substr_count($text, '1/8（五）'));
        $this->assertStringContainsString('1/15（五）', $text);
        $this->assertStringContainsString('1/15（五）', (string) $this->draft('想請假')['text']);
    }

    public function test_an_old_paid_mark_with_no_receipt_is_not_reported_as_settled(): void
    {
        $this->course(['Paid' => 1]);
        $this->assertHuman('這期繳了嗎', '核對');
    }

    public function test_a_doubt_about_money_or_a_personal_matter_never_gets_a_draft(): void
    {
        $course = $this->course();
        $this->bill($course, 4000);
        $this->lesson($course, '2027-01-07');
        foreach (['學費算錯了', '我要退費', '為什麼學費變多', '學費怎麼這麼多', '學費已經繳了', '學費上週匯了', '我繳過了', '学费不对', '學費可以晚點繳嗎', '學費太貴了',
            '堂數不對', '為什麼只剩幾堂', '可以給我收據嗎', '匯款帳號多少', '我要客訴', '孩子發燒要請假', '孩子說被欺負', '您好', '明天請假，想補課'] as $text) {
            $this->assertHuman($text);
        }
        $this->assertHuman('我要退費', '親自回覆');
    }

    public function test_arrival_is_answered_only_from_a_sign_in(): void
    {
        $lesson = $this->lesson($this->course(), '2027-01-06');
        $this->assertHuman('請問到了嗎', '確認學生在哪裡');

        StudentSignIn::create(['StudentID' => $this->child->id, 'StudentClassID' => $lesson->StudentClassID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => 1, 'SignInDT' => '2027-01-06 17:58:00', 'Status' => 'present', 'SessionDeducted' => 0, 'MDate' => now()]);
        $this->assertSame("您好，\n測試甲生 今天 18:00 的英文課已經簽到了。", $this->draft('請問到了嗎')['text']);
        // A record of another child, or of this child's other contract, hung on this lesson says nothing about this one.
        foreach (['StudentID', 'StudentClassID'] as $column) {
            StudentSignIn::query()->increment($column, 1000);
            $this->assertHuman('請問到了嗎', '確認學生在哪裡');
            StudentSignIn::query()->decrement($column, 1000);
        }
        $this->assertHuman('昨天有到嗎');
        $this->assertHuman('下課了嗎');
        $this->assertHuman('今天會遲到');
        $this->assertHuman('請問到了嗎', null, ['sent_at' => now()->subDay()]);

        StudentSignIn::query()->update(['Status' => 'leave']);
        $this->assertHuman('請問到了嗎', '確認學生在哪裡');
        // Corrected to absent after the lesson was marked: the lesson still reads as taught.
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'attended']);
        StudentSignIn::query()->update(['Status' => 'absent']);
        $this->assertHuman('請問到了嗎', '確認學生在哪裡');
        StudentSignIn::query()->update(['Status' => 'present', 'VoidedAt' => now()]);
        $this->assertHuman('請問到了嗎', '確認學生在哪裡');
        StudentSignIn::query()->delete();
        DB::table('ClassSession')->where('id', $lesson->id)->update(['Status' => 'completed']); // marked taught, nobody signed in
        $this->assertHuman('請問到了嗎', '確認學生在哪裡');
    }

    public function test_leave_names_the_lesson_of_the_day_the_parent_meant_and_changes_nothing(): void
    {
        $course = $this->course();
        $lesson = $this->lesson($course, '2027-01-07');
        $this->lesson($course, '2027-01-08');

        $this->assertSame("您好，\n收到，測試甲生 要請假的是這一堂嗎？\n．1/7（四）18:00–19:00 英文\n我們登記好再回覆您。", $this->draft('明天請假')['text']);
        // Written yesterday, read today: "tomorrow" was today, which has no lesson, so ask.
        $this->assertStringContainsString("請問要請哪一堂？\n測試甲生：\n．1/7", (string) $this->draft('明天請假', ['sent_at' => now()->subDay()])['text']);
        $this->assertStringContainsString('請問要請哪一堂？', (string) $this->draft('想請假')['text']);
        $this->assertSame('scheduled', $lesson->fresh()->Status);
        $this->assertStringContainsString('方便上課的日期', (string) $this->draft('想補課')['text']);
    }

    public function test_two_children_are_both_answered_unless_the_sentence_names_one(): void
    {
        $other = $this->child('合成乙丙');
        $this->lesson($this->course(), '2027-01-08');
        $this->lesson($this->course(['SubjectID' => 2], $other), '2027-01-09');

        $both = $this->draft('請問課表');
        $this->assertSame([$this->child->id, $other->id], $both['student_ids']);
        $this->assertStringContainsString('合成乙丙 接下來的課', (string) $both['text']);
        $one = $this->draft('請問成乙丙的課表');
        $this->assertSame([$other->id], $one['student_ids']);
        $this->assertStringNotContainsString('測試甲生', (string) $one['text']);
    }

    public function test_only_children_still_bound_at_this_campus_are_ever_named(): void
    {
        $this->lesson($this->course(), '2027-01-08');
        $elsewhere = $this->child('合成他校', CampusFactory::new()->create());
        $this->lesson($this->course([], $elsewhere), '2027-01-08');
        $ids = [$this->child->id, $elsewhere->id];
        $this->assertStringNotContainsString('合成他校', (string) $this->draft('請問課表', ['student_ids' => $ids])['text']);

        StudentLineBinding::where('student_id', $this->child->id)->delete();
        $this->assertHuman('請問課表', '沒有綁定', ['student_ids' => $ids]);
        $this->assertHuman('請問課表', '沒有綁定', ['student_ids' => [], 'line_user_id' => null]);
    }

    public function test_a_binding_must_still_be_current_at_this_campus(): void
    {
        $this->bill($this->course(), 4000);
        $whenLogged = [$this->child->id];
        StudentLineBinding::where('student_id', $this->child->id)->update(['campus_id' => CampusFactory::new()->create()->id]);
        $this->assertHuman('這期要繳多少錢', null, ['student_ids' => $whenLogged]);
    }

    public function test_only_currently_enabled_child_can_be_quoted(): void
    {
        $this->bill($this->course(), 4000);
        $this->child->update(['enable' => 0]);
        $this->assertHuman('這期要繳多少錢');
    }

    public function test_a_sibling_added_later_is_not_in_the_original_question(): void
    {
        $this->bill($this->course(), 4000);
        $sibling = $this->child('測試乙');
        $this->course([], $sibling);
        $answer = $this->draft('還剩幾堂', ['student_ids' => [$this->child->id]]);
        $this->assertSame([$this->child->id], $answer['student_ids']);
        $this->assertStringNotContainsString('測試乙', (string) $answer['text']);
    }

    public function test_an_invalidated_verification_cannot_quote_fees(): void
    {
        $this->bill($this->course(), 4000);
        StudentLineBinding::where('student_id', $this->child->id)->update(['verified_at' => null]);
        $this->assertHuman('這期要繳多少錢', null, ['student_ids' => [$this->child->id]]);
    }

    public function test_bill_for_this_child_on_someone_elses_course(): void
    {
        $this->bill($this->course(), 4000);
        $other = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => '異生']);
        $this->bill($this->course([], $other), 1000);
        $this->assertHuman('這期要繳多少錢');
    }

    public function test_unsent_message_cannot_be_used_from_a_stale_model(): void
    {
        $this->bill($this->course(), 4000);
        $message = LineParentMessage::create([
            'campus_id' => $this->campus->id, 'message_id' => 'old', 'line_user_id' => self::PARENT,
            'student_ids' => [$this->child->id], 'body' => '這期要繳多少錢', 'sent_at' => now(),
        ]);
        LineParentMessage::whereKey($message->getKey())->update(['body' => null, 'student_ids' => null, 'line_user_id' => null, 'erased_at' => now()]);
        $this->assertNull(app(ParentReplyDraft::class)->for($message)['text']);
        Http::assertNothingSent();
    }

    public function test_a_draft_needs_its_plan_and_usage_to_agree(): void
    {
        $plan = $this->sharedPlan();
        $english = $this->course(['PackageID' => $plan->id, 'RemainingSessions' => 3]);
        $other = StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1, 'name' => '測試乙']);
        $otherCourse = $this->course([], $other);
        $lesson = $this->lesson($otherCourse, '2027-01-06', 'attended');
        $entry = PackageSessionLedger::create([
            'package_id' => $plan->id, 'student_class_id' => $otherCourse->ID, 'delta' => -1, 'reason' => 'attendance',
        ]);
        $this->assertHuman('還剩幾堂', '核對');
        $entry->forceFill(['student_class_id' => $english->ID, 'class_session_id' => $lesson->id])->save();
        $this->assertHuman('還剩幾堂', '核對');
        $entry->forceFill(['class_session_id' => null])->save();
        $this->assertStringContainsString('19 堂', (string) $this->draft('還剩幾堂')['text']);
        $plan->forceFill(['campus_id' => CampusFactory::new()->create()->id])->save();
        $this->assertHuman('還剩幾堂', '核對');
    }

    private function sharedPlan(): CoursePackage
    {
        return CoursePackage::create(['student_id' => $this->child->id, 'campus_id' => $this->campus->id, 'name' => '共用方案', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 20, 'remaining_sessions' => 20, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true]);
    }

    public static function invalidPlanMembers(): array
    {
        return [
            'active monthly' => ['date', 0, false],
            'stopped monthly' => ['date', 1, false],
            'active foreign' => ['count', 0, true],
            'stopped foreign' => ['count', 1, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPlanMembers')]
    public function test_check_all_linked_members_before_quoting_a_plan(string $mode, int $stopped, bool $foreign): void
    {
        $plan = $this->sharedPlan();
        $this->course(['PackageID' => $plan->id]);
        // The member has never been charged and may not appear in this child's active course list.
        $other = $foreign ? StudentFactory::new()->create(['CampusID' => $this->campus->id, 'enable' => 1]) : $this->child;
        $member = $this->course(['SubjectID' => 2, 'PackageID' => $plan->id, 'ScheduleMode' => $mode, 'Stop' => $stopped], $other);
        $before = $member->fresh()->getAttributes();
        $this->assertHuman('還剩幾堂', '核對');
        $this->assertSame($before, $member->fresh()->getAttributes());
        $this->assertSame(20, (int) $plan->fresh()->remaining_sessions);
        $this->assertSame(0, PackageSessionLedger::where('package_id', $plan->id)->count());
    }

    public function test_stopped_compatible_members_and_an_unrelated_monthly_course_do_not_block_a_valid_plan(): void
    {
        $plan = $this->sharedPlan();
        $this->course(['PackageID' => $plan->id]);
        $this->course(['SubjectID' => 2, 'PackageID' => $plan->id, 'Stop' => 1]);
        $this->course(['SubjectID' => 2, 'ScheduleMode' => 'date', 'Stop' => 1]);
        $text = (string) $this->draft('還剩幾堂')['text'];
        $this->assertStringContainsString('還有 20 堂', $text);
        $this->assertStringNotContainsString('數學', $text);
    }
}
