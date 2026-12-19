<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PaymentMessageTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_payment_message_uses_expected_copy_template_with_auto_values(): void
    {
        $token = $this->createDirectorToken([1], 'director-template@example.com');

        $student = Student::create([
            'name' => '王小明',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $mathSubject = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '數學',
        ]);
        $bioSubject = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '生物',
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16',
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
            'SubjectID' => $mathSubject->id,
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-03',
            'SessionCount' => 8,
            'RemainingSessions' => 2,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
            'SubjectID' => $bioSubject->id,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()
            ->assertJsonPath('student_name', '王小明')
            ->assertJsonPath('total_amount', 24000);

        $message = (string) $res->json('message');
        $this->assertStringContainsString('媽媽你好:', $message);
        $this->assertStringContainsString('本期學費', $message);
        $this->assertStringContainsString("數學\n115.3.16~8堂\n1500*8 = *12,000*", $message);
        $this->assertStringContainsString("生物\n115.3.3~8堂\n1500*8 = *12,000*", $message);
        $this->assertStringContainsString('共24,000元', $message);
        $this->assertStringContainsString('再麻煩媽媽 幫我繳款 謝謝你', $message);
    }

    /** #3521: a total that is not unit price x sessions shows the amount only, never a fractional or wrong sum. */
    public function test_payment_message_drops_the_multiplication_when_it_does_not_add_up(): void
    {
        $token = $this->createDirectorToken([1], 'director-neat@example.com');
        $student = Student::create(['name' => '小數同學', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $noRate = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '無單價']);
        $discount = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '有折扣']);
        $neat = Subject::create(['School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => '剛好']);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 3, 'Rate' => 0, 'Charge' => 5000, 'SubjectID' => $noRate->id]);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 8, 'Rate' => 1500, 'Charge' => 10000, 'SubjectID' => $discount->id]);
        $this->createStudentClass($student->id, ['StartDate' => '2026-03-16', 'SessionCount' => 4, 'Rate' => 0, 'Charge' => 6000, 'SubjectID' => $neat->id]);

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 21000);
        $message = (string) $res->json('message');
        $this->assertStringContainsString("無單價\n115.3.16~3堂\n待繳 *5,000*", $message);
        $this->assertStringContainsString("有折扣\n115.3.16~8堂\n待繳 *10,000*", $message);
        $this->assertStringContainsString("剛好\n115.3.16~4堂\n1500*4 = *6,000*", $message);
        $this->assertStringNotContainsString('1666', $message);
        $this->assertStringNotContainsString('1500*8', $message);
    }

    public function test_payment_message_uses_invoice_outstanding_not_rate_estimate_for_billed_course(): void
    {
        $token = $this->createDirectorToken([1], 'director-billed@example.com');
        $student = Student::create(['name' => '王小明', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 4,
            'Rate' => 1500, 'Charge' => 12000, 'Paid' => 1,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'IssueDate' => '2026-03-16',
            'TotalAmount' => 12000, 'PaidAmount' => 5000, 'Status' => 'partial', 'Note' => '', 'billing_period' => '2026-03',
        ]);
        Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 5000, 'PaidAt' => '2026-03-16', 'Method' => 'cash']);

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 7000);
        $this->assertStringContainsString('待繳 *7,000*', (string) $res->json('message'));
    }

    public function test_payment_message_keeps_package_flag_rule_for_package_members_without_invoice(): void
    {
        $token = $this->createDirectorToken([1], 'director-pkg@example.com');
        $ids = [];
        foreach ([false, true] as $pkgPaid) {
            $student = Student::create(['name' => $pkgPaid ? '已繳' : '未繳', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
            $pkg = CoursePackage::create([
                'student_id' => $student->id, 'campus_id' => 1, 'name' => '方案', 'total_sessions' => 8,
                'remaining_sessions' => 8, 'used_sessions' => 0, 'rate' => 1000, 'rate_unit' => 'session',
                'class_type' => 'one_on_one', 'paid' => $pkgPaid, 'stop' => false, 'enabled' => true,
            ]);
            $this->createStudentClass($student->id, [
                'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 8,
                'Rate' => 1000, 'Charge' => 0, 'Paid' => 0, 'PackageID' => $pkg->id,
            ]);
            $ids[$pkgPaid ? 'paid' : 'unpaid'] = $student->id;
        }
        $get = fn (int $id) => $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/parent/payment-message/{$id}");

        $get($ids['unpaid'])->assertOk()->assertJsonPath('total_amount', 8000);
        $this->assertStringContainsString('無待繳費課程', (string) $get($ids['paid'])->json('message'));
    }

    public function test_payment_message_rejects_cross_campus_access_for_director(): void
    {
        $token = $this->createDirectorToken([2], 'director-campus2@example.com');

        $student = Student::create([
            'name' => '跨校學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16',
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'Rate' => 1500,
            'Charge' => 12000,
            'Paid' => 0,
        ]);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}")
            ->assertStatus(403);
    }

    public function test_payment_message_includes_only_unpaid_classes_and_uses_subject_name(): void
    {
        $token = $this->createDirectorToken([1], 'director-unpaid-only@example.com');

        $student = Student::create([
            'name' => '林同學',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $english = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '英文',
        ]);
        $math = Subject::create([
            'School_id' => 1,
            'Grade_no' => 0,
            'Subject_Name' => '數學',
        ]);

        // 已繳費課程：即使剩餘堂數低，也不應出現在文案
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-01',
            'SessionCount' => 4,
            'RemainingSessions' => 1,
            'Rate' => 1000,
            'Charge' => 4000,
            'Paid' => 1,
            'SubjectID' => $english->id,
        ]);

        // 未繳費課程：應出現在文案
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-20',
            'SessionCount' => 6,
            'RemainingSessions' => 6,
            'Rate' => 1200,
            'Charge' => 7200,
            'Paid' => 0,
            'SubjectID' => $math->id,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/parent/payment-message/{$student->id}");

        $res->assertOk()->assertJsonPath('total_amount', 7200);
        $message = (string) $res->json('message');

        $this->assertStringContainsString("數學\n115.3.20~6堂\n1200*6 = *7,200*", $message);
        $this->assertStringContainsString('共7,200元', $message);
        $this->assertStringNotContainsString('英文', $message);
        $this->assertStringNotContainsString('115.3.1', $message);
    }

    public function test_director_can_send_the_server_built_bill_to_bound_parents_once(): void
    {
        Http::fake(['api.line.me/*' => Http::response([], 200)]);
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'tok-a']);
        $token = $this->createDirectorToken([$campus->id], 'director-send@example.com');
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uparent1');
        // another campus's binding for the same student must never be messaged
        $this->bind($student->id, $campus->id + 999, 'Uother');

        $url = "/api/v1/parent/payment-message/{$student->id}/send";
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $this->withHeaders($headers)->postJson($url, ['message' => 'client text must be ignored'])
            ->assertOk()->assertJson(['sent' => 1, 'bound' => 1]);

        Http::assertSentCount(1);
        $sent = Http::recorded()->first()[0];
        $body = json_decode($sent->body(), true);
        $this->assertSame('Uparent1', $body['to']);
        $this->assertStringContainsString('再麻煩媽媽 幫我繳款 謝謝你', $body['messages'][0]['text']);
        $this->assertStringNotContainsString('client text', $body['messages'][0]['text']);

        $this->withHeaders($headers)->postJson($url)->assertStatus(409);
        Http::assertSentCount(1);
    }

    public function test_send_refuses_a_director_of_another_campus_and_unbound_students(): void
    {
        Http::fake();
        $campus = Campus::factory()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'tok-a']);
        $student = $this->studentWithUnpaidCourse($campus->id);
        $this->bind($student->id, $campus->id, 'Uparent1');

        $other = $this->createDirectorToken([$campus->id + 999], 'director-other@example.com');
        $this->withHeaders(['Authorization' => "Bearer {$other}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/parent/payment-message/{$student->id}/send")->assertStatus(403);

        $unbound = $this->studentWithUnpaidCourse($campus->id);
        $own = $this->createDirectorToken([$campus->id], 'director-own@example.com');
        $this->withHeaders(['Authorization' => "Bearer {$own}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/parent/payment-message/{$unbound->id}/send")->assertStatus(422);

        Http::assertNothingSent();
    }

    private function studentWithUnpaidCourse(int $campusId): Student
    {
        $student = Student::create([
            'name' => '傳送測試', 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->createStudentClass($student->id, [
            'StartDate' => '2026-03-16', 'SessionCount' => 8, 'RemainingSessions' => 1,
            'Rate' => 1500, 'Charge' => 12000, 'Paid' => 0,
        ]);

        return $student;
    }

    private function bind(int $studentId, int $campusId, string $lineUserId): StudentLineBinding
    {
        return StudentLineBinding::create([
            'student_id' => $studentId, 'line_user_id' => $lineUserId, 'campus_id' => $campusId,
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
        ]);
    }

    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);

        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createStudentClass(int $studentId, array $overrides = []): StudentClass
    {
        $defaults = [
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'Subject' => '課程',
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now(),
            'EndDate' => null,
            'TotalHours' => 20,
            'Memo' => null,
            'Charge' => 0,
            'Pay' => null,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => null,
            'Rate' => 0,
            'LearnTimeID' => null,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 120,
            'RemainingSessions' => 2,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ];

        return StudentClass::create(array_merge($defaults, $overrides));
    }
}
