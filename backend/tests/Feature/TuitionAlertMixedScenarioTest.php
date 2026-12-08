<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 缺口 3：AlertController 混合情境守護。
 *
 * 背景：AlertController::tuition 同時處理三類資料：
 *  (a) 計次制 StudentClass (ScheduleMode=count)
 *  (b) 月結制 StudentClass (ScheduleMode=date, 個別)
 *  (c) 月結多科方案 CoursePackage (billing_mode=monthly)
 *
 * 過去已修復的 bug：CoursePackage 月結已付款仍顯示 payment_status='unpaid'。
 * 此測試組確保在混合情境下所有修復都同時正確：
 *
 *  - MX-001：同一學生有「計次制課程」+「月結方案」→ 兩者都出現在提醒列表
 *  - MX-002：月結方案已付款，同時有未付計次制課程 → 方案 payment_status='monthly_due_soon'，
 *             計次制 payment_status='unpaid'（不互相干擾）
 *  - MX-003：月結方案未付款，計次制已付款 → 方案 outstanding > 0，計次制 outstanding = 0
 *  - MX-004：月結方案成員課程不出現在個人月結提醒裡（避免重複計費）
 *  - MX-005：同一學生同時有多個計次制課程（不同科目）都出現在提醒中
 */
class TuitionAlertMixedScenarioTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── MX-001：計次制 + 月結方案 → 兩者都出現在提醒列表 ──────────────────

    public function test_count_course_and_monthly_package_both_appear_in_alerts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-07 09:00:00', 'Asia/Taipei'));

        $token   = $this->makeDirectorToken();
        $student = $this->makeStudent();

        // (a) 計次制課程（未付款）
        $countCourse = $this->makeCountModeClass($student->id, ['Paid' => 0, 'RemainingSessions' => 1]);

        // (b) 月結方案（未付款，settlement_day=5，目前 2026-05-07 > 5 → 逾期 → 應顯示）
        $pkg = $this->makeMonthlyPackage($student->id, ['settlement_day' => 5, 'paid' => false]);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $data = collect($res->json());

        // 計次制課程應出現
        $countIds = $data->where('schedule_mode', 'count')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $countCourse->ID, $countIds, '計次制課程應出現在催繳提醒');

        // 月結方案應出現
        $pkgRow = $data->firstWhere('package_id', $pkg->id);
        $this->assertNotNull($pkgRow, '月結方案應出現在催繳提醒');
    }

    // ── MX-002：方案已付 + 計次制未付 → payment_status 各自獨立正確 ────────

    public function test_paid_package_and_unpaid_count_course_have_correct_statuses(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-07 09:00:00', 'Asia/Taipei'));

        $token   = $this->makeDirectorToken('dir-mx2@test.com');
        $student = $this->makeStudent();

        // 計次制：未付款
        $countCourse = $this->makeCountModeClass($student->id, ['Paid' => 0, 'RemainingSessions' => 1]);

        // 月結方案：本月已付款，settlement_day=10（May 10 = 3 天後）→ 在 5 天窗口內 → 顯示
        // paid=true 的方案：只有下次繳費日 ≤ 5 天內才顯示
        $pkg = $this->makeMonthlyPackage($student->id, [
            'settlement_day' => 10,
            'paid'           => true,
            'paid_at'        => '2026-04-10 10:00:00',
        ]);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $data = collect($res->json());

        // 月結方案 → payment_status 應為 monthly_due_soon（已付款），outstanding = 0
        $pkgRow = $data->firstWhere('package_id', $pkg->id);
        $this->assertNotNull($pkgRow, '已付款月結方案應出現在提醒（next due soon）');
        $this->assertSame('monthly_due_soon', $pkgRow['payment_status'],
            '已付款月結方案的 payment_status 應為 monthly_due_soon，不是 unpaid（已修 bug 的回歸驗證）');
        $this->assertSame(0, (int) $pkgRow['outstanding'], '已付款月結方案的 outstanding 應為 0');
        $this->assertTrue((bool) $pkgRow['paid'], '已付款月結方案的 paid 應為 true');

        // 計次制課程 → payment_status 應為 unpaid
        $countRow = $data->firstWhere('id', (int) $countCourse->ID);
        $this->assertNotNull($countRow, '計次制課程應出現在提醒');
        $this->assertSame('unpaid', $countRow['payment_status'],
            '未付計次制課程的 payment_status 應為 unpaid');
        $this->assertGreaterThan(0, (int) $countRow['outstanding'], '計次制課程的 outstanding 應 > 0');
    }

    // ── MX-003：方案未付 + 計次制已付 → outstanding 各自正確 ────────────────

    public function test_unpaid_package_and_paid_count_course_outstanding_are_independent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-07 09:00:00', 'Asia/Taipei'));

        $token   = $this->makeDirectorToken('dir-mx3@test.com');
        $student = $this->makeStudent();

        // 計次制：已付款，剩餘堂數 <= 2 所以仍出現在提醒
        $countCourse = $this->makeCountModeClass($student->id, ['Paid' => 1, 'RemainingSessions' => 1]);

        // 月結方案：未付款（逾期）
        $pkg = $this->makeMonthlyPackage($student->id, [
            'settlement_day' => 5,
            'paid'           => false,
        ]);

        // 本月已出席 3 堂 → charge = 3 * rate
        $this->simulateAttendedSessions($student->id, $pkg->id, 3);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $data = collect($res->json());

        // 月結方案 → outstanding > 0，payment_status = unpaid
        $pkgRow = $data->firstWhere('package_id', $pkg->id);
        $this->assertNotNull($pkgRow, '未付款月結方案應出現在提醒');
        $this->assertSame('unpaid', $pkgRow['payment_status'], '未付款月結方案 payment_status 應為 unpaid');
        $this->assertGreaterThan(0, (float) $pkgRow['outstanding'], '未付款月結方案 outstanding 應 > 0');

        // 計次制：已付款 → outstanding = 0
        $countRow = $data->firstWhere('id', (int) $countCourse->ID);
        if ($countRow !== null) { // 可能因 Charge=0 被過濾
            $this->assertSame(0, (int) $countRow['outstanding'], '已付計次制課程 outstanding 應為 0');
        }
    }

    // ── MX-004：方案成員課程不出現在個人月結提醒（避免重複）────────────────

    public function test_package_member_courses_excluded_from_individual_date_mode_alerts(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-07 09:00:00', 'Asia/Taipei'));

        $token   = $this->makeDirectorToken('dir-mx4@test.com');
        $student = $this->makeStudent();
        $teacher = $this->makeTeacher();

        // 建立月結方案，成員課程為 date-mode StudentClass
        $pkg = $this->makeMonthlyPackage($student->id, ['settlement_day' => 5, 'paid' => false]);

        // 直接建立成員 StudentClass（模擬方案成員）
        $memberSc = StudentClass::create([
            'StudentID'       => $student->id,
            'GradeID'         => 1,
            'SubjectID'       => 1,
            'TeacherID'       => $teacher->id,
            'by1'             => 1,
            'Period'          => 4,
            'StartDate'       => now(),
            'EndDate'         => now()->addMonth(),
            'TotalHours'      => 20,
            'Charge'          => 0,
            'Paid'            => 0,
            'MDate'           => now(),
            'Stop'            => 0,
            'ScheduleMode'    => 'date',
            'SessionCount'    => 0,
            'SessionDuration' => 120,
            'RemainingSessions'=> 0,
            'ClassType'       => 'one_on_one',
            'UsedSessions'    => 0,
            'settlement_day'  => 5,
            'PackageID'       => $pkg->id,  // 歸屬方案
        ]);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $data = collect($res->json());

        // 方案成員的 StudentClass.ID 不應出現在個人 id 列表中
        $individualIds = $data->whereNull('package_id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotContains((int) $memberSc->ID, $individualIds,
            '方案成員課程不應出現在個人月結提醒（否則同一學生被計費兩次）');

        // 但方案本身應出現
        $pkgRow = $data->firstWhere('package_id', $pkg->id);
        $this->assertNotNull($pkgRow, '月結方案本身應出現在提醒');
    }

    // ── MX-005：同一學生多個計次制科目都在提醒中 ─────────────────────────

    public function test_multiple_count_mode_subjects_for_same_student_all_appear(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-05-07 09:00:00', 'Asia/Taipei'));

        $token   = $this->makeDirectorToken('dir-mx5@test.com');
        $student = $this->makeStudent();

        $mathCourse = $this->makeCountModeClass($student->id, [
            'SubjectID'        => 1,
            'Paid'             => 0,
            'RemainingSessions'=> 1,
            'Charge'           => 3000,
        ]);
        $engCourse = $this->makeCountModeClass($student->id, [
            'SubjectID'        => 2,
            'Paid'             => 0,
            'RemainingSessions'=> 2,
            'Charge'           => 3000,
        ]);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $ids = collect($res->json())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->assertContains((int) $mathCourse->ID, $ids, '數學計次制課程應出現在提醒');
        $this->assertContains((int) $engCourse->ID, $ids, '英文計次制課程應出現在提醒');
    }

    public function test_paid_package_with_non_anchor_pending_report_appears_in_tuition_alerts(): void
    {
        $token = $this->makeDirectorToken('dir-pending-pkg@test.com');
        $student = $this->makeStudent();

        $pkg = CoursePackage::create([
            'student_id' => $student->id,
            'campus_id' => 1,
            'name' => '共用方案 16 堂',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 16,
            'remaining_sessions' => 12,
            'used_sessions' => 4,
            'rate' => 1500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'paid_at' => '2026-08-30',
            'stop' => false,
            'enabled' => true,
        ]);

        $math = $this->makeCountModeClass($student->id, [
            'SubjectID' => 1,
            'PackageID' => $pkg->id,
            'Paid' => 1,
            'PayDate' => '2026-08-30',
            'RemainingSessions' => 6,
        ]);
        $english = $this->makeCountModeClass($student->id, [
            'SubjectID' => 2,
            'PackageID' => $pkg->id,
            'Paid' => 1,
            'PayDate' => '2026-08-30',
            'RemainingSessions' => 6,
        ]);

        $report = PaymentReport::create([
            'StudentID' => $student->id,
            'StudentClassID' => $english->ID,
            'reported_by_name' => $student->name,
            'payment_date' => '2026-09-01',
            'payment_method' => 'transfer',
            'reported_amount' => 36000,
            'status' => 'pending',
            'report_token_hash' => hash('sha256', 'pkg-non-anchor-pending'),
            'token_expires_at' => now()->addDay(),
        ]);

        $res = $this->getAlerts($token);
        $res->assertOk();

        $rows = collect($res->json());
        $match = $rows->firstWhere('package_id', $pkg->id);
        $this->assertNotNull($match, '已繳清但有待處理回報之共用方案必須出現在提醒列表');
        $this->assertSame('pending_report', $match['payment_status'], '方案有 pending 回報時應為 pending_report 狀態');
        $this->assertSame($report->id, $match['latest_payment_report_id'], '非 anchor 成員之回報 ID 必須正確掛載到方案列');
        $this->assertContains((int) $math->ID, $match['member_class_ids']);
        $this->assertContains((int) $english->ID, $match['member_class_ids']);
    }

    // ── #4011：共用方案列的金額與收據取自所有成員的現行帳單 ─────────────────

    public function test_package_row_takes_money_and_receipt_from_non_anchor_member_bill(): void
    {
        $token = $this->makeDirectorToken('dir-4011@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $anchor = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);

        $bill = $this->makeBill($member, 24000, 10000);
        $reportId = $this->makeConfirmedReport($member, $bill, 10000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id);

        $this->assertNotNull($row);
        $this->assertSame(10000, $row['paid_amount']);
        $this->assertSame(14000, $row['outstanding']);
        $this->assertSame('partial', $row['payment_status']);
        $this->assertSame($bill->id, $row['payable_invoice_id']);
        $this->assertSame((int) $member->ID, $row['payable_class_id'], '登記收款 posts the course that owns the bill');
        $this->assertTrue($row['has_confirmed_receipt']);
        $this->assertSame($reportId, $row['receipt_report_id']);
    }

    public function test_package_row_collects_the_member_bill_it_shows(): void
    {
        // #4011 Codex P1: 登記收款 from the row posts payable_class_id + payable_invoice_id, and the backend takes it.
        $token = $this->makeDirectorToken('dir-4011c@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $bill = $this->makeBill($member, 24000, 10000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/payment-reports/director-record', [
                'student_class_id' => $row['payable_class_id'], 'invoice_id' => $row['payable_invoice_id'], 'amount' => 14000,
                'payment_method' => 'cash', 'payment_date' => '2026-09-03', 'reported_by_name' => 'Fixture payer',
            ])->assertSuccessful()->assertJsonPath('invoice_id', $bill->id)->assertJsonPath('status', 'pending');
        $this->assertSame(14000, (int) PaymentReport::where('InvoiceID', $bill->id)->where('StudentClassID', $member->ID)->value('reported_amount'));
    }

    public function test_a_stopped_member_bill_is_owed_once_on_the_package_row(): void
    {
        // #4011 Codex P2: a stopped member's open bill is in the package row; no second 待結清 row for the same debt.
        $token = $this->makeDirectorToken('dir-4011e@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 0, 'Stop' => 1]);
        $this->makeBill($member, 24000, 10000);

        $rows = collect($this->getAlerts($token)->assertOk()->json())->where('student_id', $student->id);

        $this->assertSame(14000, $rows->firstWhere('package_id', $pkg->id)['outstanding']);
        $this->assertNull($rows->firstWhere('id', $member->ID), 'the stopped member has no row of its own');
    }

    public function test_a_stopped_member_bill_not_yet_due_keeps_its_due_date_on_the_package_row(): void
    {
        // #4011 Codex P2: folding the stopped member's row into the package row must not turn a later due date into "due now".
        $token = $this->makeDirectorToken('dir-4011f@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 0, 'Stop' => 1]);
        $due = Carbon::today()->addDays(14)->toDateString();
        $this->makeBill($member, 24000, 10000)->forceFill(['DueDate' => $due])->save();

        $row = collect($this->getAlerts($token)->assertOk()->json())->where('student_id', $student->id)->firstWhere('package_id', $pkg->id);

        $this->assertSame(14000, $row['outstanding']);
        $this->assertSame([14000], array_column($row['open_periods'], 'outstanding'));
        $this->assertSame([$due], array_map(fn ($d) => substr((string) $d, 0, 10), array_column($row['open_periods'], 'due_date')));
    }

    public function test_a_stopped_unbilled_member_keeps_its_own_row_next_to_a_billed_package(): void
    {
        // #4011 review: the package row counts only invoice balances, so an unbilled stopped member's estimate stays on its own row.
        $token = $this->makeDirectorToken('dir-4011f@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $anchor = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 0, 'Stop' => 1]);
        $this->makeBill($anchor, 12000, 12000);

        $rows = collect($this->getAlerts($token)->assertOk()->json())->where('student_id', $student->id);

        $this->assertNotNull($rows->firstWhere('id', $member->ID), 'the unbilled stopped member is still listed');
    }

    public function test_package_row_counts_member_payments_not_a_stale_paid_cache(): void
    {
        // #4011 Codex P2: a member bill whose stored PaidAmount (10,000) is ahead of its Payment rows (4,000) counts 4,000.
        $token = $this->makeDirectorToken('dir-4011g@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $bill = Invoice::create([
            'StudentID' => $member->StudentID, 'StudentClassID' => $member->ID, 'IssueDate' => '2026-09-01',
            'TotalAmount' => 10000, 'PaidAmount' => 10000, 'Status' => 'partial', 'Note' => '',
        ]);
        Payment::create(['InvoiceID' => $bill->id, 'Amount' => 4000, 'PaidAt' => '2026-09-02', 'Method' => 'cash', 'Note' => '']);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id);

        $this->assertSame(4000, $row['paid_amount']);
        $this->assertSame(6000, $row['outstanding']);
    }

    public function test_package_row_owes_while_a_member_bill_owes_even_above_the_estimate(): void
    {
        // #4011 Codex P2: bills above the 24,000 package estimate must not read as paid while one still owes.
        $token = $this->makeDirectorToken('dir-4011d@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $anchor = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $this->makeBill($anchor, 12000, 12000);
        $this->makeBill($member, 24000, 12000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id);

        $this->assertSame(24000, $row['paid_amount']);
        $this->assertSame(12000, $row['outstanding']);
        $this->assertFalse($row['paid']);
        $this->assertSame('unpaid', $row['alert_type']);
        $this->assertSame('partial', $row['payment_status']);
    }

    public function test_a_package_marked_paid_still_shows_while_a_member_bill_owes(): void
    {
        // #6001 (Founder Q2): paid=1 with lessons left (> 2) cannot hide a member bill that still owes.
        $token = $this->makeDirectorToken('dir-6001@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $pkg->forceFill(['paid' => true])->save();
        $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1]);
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1]);
        $this->makeBill($member, 24000, 10000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->where('student_id', $student->id)->firstWhere('package_id', $pkg->id);

        $this->assertNotNull($row, 'the package row is listed while a member bill owes');
        $this->assertSame(14000, $row['outstanding']);
    }

    public function test_another_students_stale_member_bill_does_not_list_a_settled_package(): void
    {
        // #6001 review (Codex P1): only the owner's courses decide inclusion; a stale PackageID on another student's course does not.
        $token = $this->makeDirectorToken('dir-6001b@test.com');
        $owner = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($owner->id);
        $pkg->forceFill(['paid' => true])->save();
        $this->makeCountModeClass($owner->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1]);
        $other = $this->makeStudent();
        $stale = $this->makeCountModeClass($other->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1]);
        $this->makeBill($stale, 24000, 10000);

        $rows = collect($this->getAlerts($token)->assertOk()->json());

        $this->assertNull($rows->firstWhere('package_id', $pkg->id), 'another student\'s debt never lists the owner\'s settled package');
    }

    public function test_an_old_open_bill_on_a_tutoring_member_does_not_list_a_paid_package(): void
    {
        // #6001 review (Codex P2): tutoring is excluded from every tuition reminder, package members included.
        $token = $this->makeDirectorToken('dir-6001c@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $pkg->forceFill(['paid' => true])->save();
        $tutoring = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1, 'ClassType' => 'tutoring']);
        $this->makeBill($tutoring, 24000, 10000);

        $this->assertNull(collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id));
    }

    public function test_a_member_bill_settled_by_payments_with_a_stale_status_does_not_list_a_paid_package(): void
    {
        // #6001 review (Codex P2): a stale unpaid/partial status nominates the package, the ledger says settled: not listed.
        $token = $this->makeDirectorToken('dir-6001d@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $pkg->forceFill(['paid' => true])->save();
        $member = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6, 'Paid' => 1]);
        $this->makeBill($member, 24000, 24000)->forceFill(['Status' => 'partial'])->save();

        $this->assertNull(collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id));
    }

    public function test_a_monthly_course_marked_paid_still_shows_its_open_bill_without_a_due_date(): void
    {
        // #3873 item 2 (Founder Q2): Paid=1 + an open bill with no DueDate, settlement day passed: listed as owing.
        Carbon::setTestNow(Carbon::parse('2026-05-20 09:00:00', 'Asia/Taipei'));
        $token = $this->makeDirectorToken('dir-3873@test.com');
        $student = $this->makeStudent();
        $course = $this->makeCountModeClass($student->id, ['ScheduleMode' => 'date', 'settlement_day' => 10, 'Paid' => 1,
            'StartDate' => '2026-04-01', 'SessionCount' => 0]);
        $this->makeBill($course, 6000, 1000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('id', (int) $course->ID);

        $this->assertNotNull($row, 'an open bill is not hidden by the paid flag');
        $this->assertSame(5000, (int) $row['outstanding']);
    }

    public function test_package_row_with_only_anchor_bill_is_unchanged(): void
    {
        $token = $this->makeDirectorToken('dir-4011b@test.com');
        $student = $this->makeStudent();
        $pkg = $this->makeSharedCountPackage($student->id);
        $anchor = $this->makeCountModeClass($student->id, ['SubjectID' => 1, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);
        $this->makeCountModeClass($student->id, ['SubjectID' => 2, 'PackageID' => $pkg->id, 'RemainingSessions' => 6]);

        $bill = $this->makeBill($anchor, 24000, 10000);
        $reportId = $this->makeConfirmedReport($anchor, $bill, 10000);

        $row = collect($this->getAlerts($token)->assertOk()->json())->firstWhere('package_id', $pkg->id);

        $this->assertSame(10000, $row['paid_amount']);
        $this->assertSame(14000, $row['outstanding']);
        $this->assertSame('partial', $row['payment_status']);
        $this->assertSame($bill->id, $row['payable_invoice_id']);
        $this->assertSame((int) $anchor->ID, $row['payable_class_id']);
        $this->assertSame($reportId, $row['receipt_report_id']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function makeSharedCountPackage(int $studentId): CoursePackage
    {
        return CoursePackage::create([
            'student_id' => $studentId, 'campus_id' => 1, 'name' => '共用方案 24 堂',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION, 'total_sessions' => 24, 'remaining_sessions' => 12,
            'used_sessions' => 12, 'rate' => 1000, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
    }

    private function makeBill(StudentClass $course, int $total, int $paid): Invoice
    {
        $bill = Invoice::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-09-01',
            'TotalAmount' => $total, 'PaidAmount' => $paid, 'Status' => $paid >= $total ? 'paid' : 'partial', 'Note' => '',
        ]);
        Payment::create(['InvoiceID' => $bill->id, 'Amount' => $paid, 'PaidAt' => '2026-09-02', 'Method' => 'cash', 'Note' => '']);

        return $bill;
    }

    private function makeConfirmedReport(StudentClass $course, Invoice $bill, int $amount): int
    {
        return PaymentReport::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'InvoiceID' => $bill->id,
            'reported_by_name' => 'p', 'payment_date' => '2026-09-02', 'payment_method' => 'cash', 'reported_amount' => $amount,
            'status' => 'confirmed', 'confirmed_at' => now(), 'confirmed_by' => 1,
            'report_token_hash' => hash('sha256', 'p4011-' . uniqid()), 'token_expires_at' => now()->addDay(),
        ])->id;
    }

    private function getAlerts(string $token)
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ])->getJson('/api/v1/alerts/tuition?branch_id=1');
    }

    private function makeDirectorToken(string $login = 'dir-mx@test.com'): string
    {
        $user = User::create([
            'LoginName'          => $login,
            'Name'               => '主任',
            'PSW'                => 'secret',
            'type'               => 'A',
            'phone'              => 900000000,
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    private function makeTeacher(): User
    {
        return User::create([
            'LoginName'          => 'teacher-mx-' . uniqid() . '@test.com',
            'Name'               => '老師',
            'PSW'                => 'secret',
            'type'               => 'T',
            'phone'              => 911000000,
            'MustChangePassword' => false,
        ]);
    }

    private function makeStudent(): Student
    {
        return Student::create([
            'name'         => '混合學生' . uniqid(),
            'CampusID'     => 1,
            'ClassID'      => 1,
            'enable'       => 1,
            'MDT'          => now(),
            'Notify_Token' => '',
        ]);
    }

    private function makeCountModeClass(int $studentId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID'        => $studentId,
            'GradeID'          => 1,
            'SubjectID'        => 1,
            'TeacherID'        => 99,
            'by1'              => 1,
            'Period'           => 4,
            'StartDate'        => now(),
            'EndDate'          => null,
            'TotalHours'       => 20,
            'Memo'             => null,
            'Charge'           => 5000,
            'Pay'              => null,
            'PayDate'          => null,
            'Paid'             => 0,
            'Disconunt'        => null,
            'Rate'             => null,
            'LearnTimeID'      => null,
            'MDate'            => now(),
            'Stop'             => 0,
            'ScheduleMode'     => 'count',
            'SessionCount'     => 10,
            'SessionDuration'  => 120,
            'RemainingSessions'=> 5,
            'ClassType'        => 'one_on_one',
            'UsedSessions'     => 0,
        ], $overrides));
    }

    private function makeMonthlyPackage(int $studentId, array $overrides = []): CoursePackage
    {
        return CoursePackage::create(array_merge([
            'student_id'        => $studentId,
            'campus_id'         => 1,
            'name'              => '月結方案' . uniqid(),
            'billing_mode'      => CoursePackage::BILLING_MODE_MONTHLY,
            'rate'              => 500,
            'settlement_day'    => 5,
            'total_sessions'    => 0,
            'remaining_sessions'=> 0,
            'used_sessions'     => 0,
            'stop'              => false,
            'paid'              => false,
            'paid_at'           => null,
        ], $overrides));
    }

    /**
     * 模擬一個學生本月已出席 N 堂（寫入 ClassSession 到方案成員的 StudentClass 裡）。
     */
    private function simulateAttendedSessions(int $studentId, int $packageId, int $count): void
    {
        // Find or create a member StudentClass for this package
        $memberSc = StudentClass::where('StudentID', $studentId)
            ->where('PackageID', $packageId)
            ->first();

        if (!$memberSc) {
            $memberSc = StudentClass::create([
                'StudentID'       => $studentId,
                'GradeID'         => 1,
                'SubjectID'       => 1,
                'TeacherID'       => 99,
                'by1'             => 1,
                'Period'          => 4,
                'StartDate'       => now()->startOfMonth(),
                'EndDate'         => now()->endOfMonth(),
                'TotalHours'      => 20,
                'Charge'          => 0,
                'Paid'            => 0,
                'MDate'           => now(),
                'Stop'            => 0,
                'ScheduleMode'    => 'date',
                'SessionCount'    => 0,
                'SessionDuration' => 120,
                'RemainingSessions'=> 0,
                'ClassType'       => 'one_on_one',
                'UsedSessions'    => 0,
                'settlement_day'  => 5,
                'PackageID'       => $packageId,
            ]);
        }

        for ($i = 1; $i <= $count; $i++) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $memberSc->ID,
                'SessionDate'    => now()->startOfMonth()->addDays($i - 1)->toDateString(),
                'StartTime'      => '16:00',
                'EndTime'        => '18:00',
                'Status'         => 'attended',
                'Note'           => '',
            ]);
        }
    }
}
