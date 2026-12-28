<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\LineParentMessage;
use App\Models\Payment;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\BillRowText;
use App\Services\Line\ParentMessageLog;
use App\Services\Mcp\McpOAuth;
use App\Services\StaffReads\DirectorSecretary;
use Carbon\Carbon;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

/** #6797: the four lists of a director's secretary. Every sentence and name here is made up. */
final class DirectorSecretaryTest extends TestCase
{
    use RefreshDatabase;

    private const PARENT = 'Uaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Campus $campus;

    private Campus $other;

    private User $director;

    private Student $child;

    private StudentClass $course;

    private int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Carbon::setTestNow(Carbon::parse('2027-01-06 15:30', 'Asia/Taipei'));
        $this->campus = CampusFactory::new()->create();
        $this->other = CampusFactory::new()->create();
        $this->switchOn($this->campus, $this->other);
        foreach ([1 => '英文', 2 => '數學'] as $id => $name) {
            DB::table('Subject')->updateOrInsert(['id' => $id], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 0]);
        }
        $this->director = User::create(['LoginName' => 'secretary@example.com', 'Name' => '範例主任', 'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['UserID' => $this->director->id, 'CampusID' => $this->campus->id, 'Admin' => 1, 'Approved' => 1]);
        $this->child = $this->child('測試甲生');
        $this->course = $this->course();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_request_between_midnight_and_issue_time(): void
    {
        $estimate = $this->bill($this->course, Invoice::STATUS_ESTIMATE);
        $estimate->forceFill(['ScheduleModeAtIssue' => 'date'])->save();
        Carbon::setTestNow(Carbon::parse('2027-01-07 00:30', 'Asia/Taipei'));
        $this->message('這期學費多少');
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
        Carbon::setTestNow(Carbon::parse('2027-01-07 01:30', 'Asia/Taipei'));
        $estimate->forceFill(['Status' => 'unpaid', 'IssueDate' => '2027-01-07', 'DueDate' => '2027-01-14'])->save();
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);
    }

    public function test_request_between_midnight_and_issue_time_using_real_finalizer(): void
    {
        $monthly = $this->course(['ScheduleMode' => 'date', 'EndDate' => '2026-12-31', 'SessionCount' => 0,
            'RemainingSessions' => 0, 'monthly_sessions' => 4, 'Rate' => 1650, 'Charge' => 6600, 'week' => 5, 'time' => '18:00:00']);
        $this->lesson($monthly, '2026-12-18', 'attended');
        $estimate = $this->bill($monthly, Invoice::STATUS_ESTIMATE);
        $estimate->forceFill(['ScheduleModeAtIssue' => 'date', 'billing_period' => '2026-12'])->save();
        Carbon::setTestNow(Carbon::parse('2027-01-07 00:30', 'Asia/Taipei'));
        $this->message('這期學費多少');
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
        Carbon::setTestNow(Carbon::parse('2027-01-07 01:30', 'Asia/Taipei'));
        $result = app(\App\Services\Billing\MonthlyEstimateFinalizer::class)->finalize($estimate->id, now()->startOfDay());
        $this->assertSame('finalized', $result);
        $this->assertSame('unpaid', $estimate->fresh()->Status);
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);
    }

    public function test_an_earlier_issue_and_a_later_note_do_not_answer_a_new_question(): void
    {
        $estimate = $this->bill($this->course, Invoice::STATUS_ESTIMATE);
        $estimate->forceFill(['ScheduleModeAtIssue' => 'date'])->save();
        Carbon::setTestNow(Carbon::parse('2027-01-07 01:30', 'Asia/Taipei'));
        $estimate->forceFill(['Status' => 'unpaid', 'IssueDate' => '2027-01-07'])->save();
        Carbon::setTestNow(now()->addHour());
        $this->message('這期學費多少');
        Carbon::setTestNow(now()->addHour());
        $estimate->update(['Note' => '已核對']);
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
    }

    public function test_a_legacy_issue_date_alone_does_not_answer_a_same_day_question(): void
    {
        $estimate = $this->bill($this->course, Invoice::STATUS_ESTIMATE);
        Carbon::setTestNow(Carbon::parse('2027-01-07 00:30', 'Asia/Taipei'));
        $this->message('這期學費多少');
        Carbon::setTestNow(now()->addHour());
        // A formal bill created before transition auditing existed carries only its issue date.
        DB::table('Invoice')->where('id', $estimate->id)->update(['Status' => 'unpaid',
            'IssueDate' => '2027-01-07', 'ScheduleModeAtIssue' => 'date', 'updated_at' => now()]);
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
    }

    public function test_todays_lessons_say_the_time_and_the_roll_call(): void
    {
        $this->lesson($this->course, '2027-01-06', 'scheduled', '18:00', '19:00');
        $this->lesson($this->course, '2027-01-06', 'scheduled', '13:00', '14:00');
        $this->lesson($this->course, '2027-01-06', 'attended', '15:00', '16:00');
        $this->lesson($this->course, '2027-01-06', 'cancelled', '20:00', '21:00');
        $this->lesson($this->course, '2027-01-07', 'scheduled', '10:00', '11:00');
        $this->lesson($this->course([], $this->child('別校乙生', $this->other)), '2027-01-06', 'scheduled', '17:00', '18:00');

        $today = $this->ask()['coming_today'];
        $this->assertSame(['ok', '今天有 3 堂課。', 3, false], [$today['status'], $today['summary'], $today['total'], $today['truncated']]);
        $this->assertSame([
            ['13:00–14:00 英文，已經下課，還沒點名。', '1 小時前結束'],
            ['15:00–16:00 英文，到班。', '這個時段正在進行'],
            ['18:00–19:00 英文，還沒點名。', '2 小時後開始'],
        ], array_map(fn (array $item): array => [$item['sentence'], $item['when']], $today['items']));
        $this->assertSame(["測○○生（#{$this->child->id}）"], array_values(array_unique(array_column($today['items'], 'student'))));
        $this->assertStringEndsWith('/?app_page=attendance', $today['items'][0]['link']);

        $tomorrow = $this->ask(['date' => '2027-01-07']);
        $this->assertSame(['2027-01-07', '1/7 有 1 堂課。', '10:00–11:00 英文，還沒點名。'],
            [$tomorrow['date'], $tomorrow['coming_today']['summary'], $tomorrow['coming_today']['items'][0]['sentence']]);
        $this->assertSame('1/8 沒有課。', $this->ask(['date' => '2027-01-08'])['coming_today']['summary']);
    }

    #[DataProvider('refusedDates')]
    public function test_a_date_it_cannot_answer_for_is_refused(string $date): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->ask(['date' => $date]);
    }

    /** @return array<string, array{string}> */
    public static function refusedDates(): array
    {
        return ['yesterday' => ['2027-01-05'], 'too far' => ['2027-01-14'], 'no such day' => ['2027-02-30'], 'not a date' => ['明天']];
    }

    public function test_the_renewal_list_is_the_one_the_billing_page_labels(): void
    {
        $low = $this->course(['SubjectID' => 2, 'RemainingSessions' => 1, 'UsedSessions' => 7, 'Paid' => 1]);
        $this->pay($this->bill($low));
        $this->lesson($low, '2027-01-03', 'attended');
        $enough = $this->course(['RemainingSessions' => 3, 'UsedSessions' => 5, 'Paid' => 1], $this->child('還夠丙生'));
        $this->pay($this->bill($enough));
        $this->bill($this->course(['RemainingSessions' => 1, 'UsedSessions' => 7], $this->child('未繳丁生'))); // owes: the page says 未繳
        $this->course(['RemainingSessions' => 1, 'UsedSessions' => 7, 'Paid' => 1], $this->child('舊標戊生')); // no receipt: 需核對
        $elsewhere = $this->course(['RemainingSessions' => 0, 'UsedSessions' => 8, 'Paid' => 1], $this->child('別校乙生', $this->other));
        $this->pay($this->bill($elsewhere));
        $sharer = $this->child('共用己生');
        $plan = CoursePackage::create([
            'student_id' => $sharer->id, 'campus_id' => $this->campus->id, 'name' => '共用己生的方案', 'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8, 'remaining_sessions' => 0, 'used_sessions' => 8, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'paid_at' => '2026-12-05', 'stop' => false, 'enabled' => true,
        ]);
        $this->pay($this->bill($this->course(['PackageID' => $plan->id, 'RemainingSessions' => 0, 'UsedSessions' => 8, 'Paid' => 1], $sharer)));

        $renew = $this->ask()['renew_soon'];
        $this->assertSame([
            ["共○○生（#{$sharer->id}）", '共用方案的堂數用完了，該續課了。', '還沒上過課'],
            ["測○○生（#{$this->child->id}）", '數學剩 1 堂，該準備續課。', '上次上課是 3 天前'],
        ], array_map(fn (array $item): array => [$item['student'], $item['sentence'], $item['when']], $renew['items']));
        $this->assertSame('有 2 門課的堂數快用完，該準備續課。', $renew['summary']);
        $this->assertStringEndsWith('/?app_page=tuition-collect', $renew['items'][0]['link']);

        // The same rows the page reads, through its own endpoint and its tested label.
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $rows = $this->withToken($token)->getJson("/api/v1/alerts/tuition?branch_id={$this->campus->id}")->assertOk()->json();
        $page = array_values(array_filter($rows, fn (array $row): bool => BillRowText::describe($row, '2027-01-06')['status'] === '續課待處理'));
        $this->assertEqualsCanonicalizing([$sharer->id, $this->child->id], array_column($page, 'student_id'));
    }

    public function test_a_request_stays_listed_until_a_person_changes_the_lessons(): void
    {
        $this->message('想請假', ['sent_at' => now()->subHours(3)]);
        $this->message('可以改時間補課嗎', ['sent_at' => now()->subHour()]);

        $open = $this->ask()['asked_not_scheduled'];
        $this->assertSame([[
            'student' => "測○○生（#{$this->child->id}）",
            'sentence' => '家長提到請假、補課或調課，之後課表還沒有變動。',
            'when' => '3 小時前',
        ]], array_map(fn (array $item): array => array_diff_key($item, ['link' => 0]), $open['items']));
        $this->assertSame('最近 7 天有 1 件家長提過、課表還沒變動的事，可能還沒處理。', $open['summary']);
        $this->assertStringEndsWith('/?app_page=calendar', $open['items'][0]['link']);

        // The nightly generator, an opened calendar and a roll call are not somebody dealing with it.
        $this->lesson($this->course, '2027-01-08');
        $this->actAs($this->director);
        ClassSession::create(['StudentClassID' => $this->course->ID, 'SessionDate' => '2027-01-09', 'StartTime' => '18:00', 'EndTime' => '19:00',
            'Status' => 'scheduled', 'Note' => 'auto-materialized-from-schedule-read-repair']);
        $begun = $this->lesson($this->course, '2027-01-06', 'scheduled', '14:00', '15:00');
        $begun->update(['Status' => 'attended']);
        $this->assertSame(4, ScheduleAuditLog::count());
        $this->assertSame(1, $this->ask()['asked_not_scheduled']['total']);

        $this->lesson($this->course, '2027-01-11');
        $done = $this->ask()['asked_not_scheduled'];
        $this->assertSame([0, [], '最近 7 天沒有查到家長提過、課表還沒變動的事。'], [$done['total'], $done['items'], $done['summary']]);

        // Asked again after that: open again, waiting since the new message.
        Carbon::setTestNow(now()->addHours(2));
        $this->message('也想排課', ['sent_at' => now()->subHour()]);
        $again = $this->ask()['asked_not_scheduled']['items'];
        $this->assertSame([['家長提到排課，之後課表還沒有變動。', '1 小時前']], array_map(fn (array $item): array => [$item['sentence'], $item['when']], $again));
    }

    #[DataProvider('lessonChanges')]
    public function test_what_counts_as_dealing_with_a_request(array $change, bool $staff, bool $settles): void
    {
        $lesson = $this->lesson($this->course, '2027-01-08');
        Carbon::setTestNow(now()->addMinutes(30));
        $this->message('想請假', ['sent_at' => now()->subMinutes(10)]);
        if ($staff) {
            $this->actAs($this->director);
        }
        $lesson->update($change);

        $this->assertSame($settles ? 0 : 1, $this->ask()['asked_not_scheduled']['total']);
    }

    /** @return array<string, array{array<string, string>, bool, bool}> */
    public static function lessonChanges(): array
    {
        return [
            'put on leave' => [['Status' => 'leave'], true, true],
            'asked in the parent portal' => [['Status' => 'leave_requested'], false, true],
            'moved' => [['SessionDate' => '2027-01-12'], true, true],
            'cancelled' => [['Status' => 'cancelled'], true, true],
            'cancelled by a nightly job' => [['Status' => 'cancelled'], false, false],
            'only a note' => [['Note' => '帶課本'], true, false],
        ];
    }

    public function test_only_requests_to_arrange_something_are_listed_and_only_from_this_week_and_campus(): void
    {
        $this->message('請問明天幾點上課');
        $this->message('謝謝老師');
        $this->message('想請假', ['sent_at' => now()->subDays(8)]);
        $this->message('想請假', ParentMessageLog::erased());
        $away = $this->child('別校乙生', $this->other, 'Ubbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $this->message('想請假，學費多少', ['campus_id' => $this->other->id, 'student_ids' => [$away->id], 'line_user_id' => 'Ubbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb']);
        $this->assertSame([0, 0], $this->openCounts());

        $this->message('孩子發燒要請假'); // an illness is answered by a person, the leave still has to be entered
        $this->assertSame([1, 0], $this->openCounts());
    }

    public function test_a_family_is_named_by_child_only_when_the_parent_did(): void
    {
        $sister = $this->child('測試小妹');
        $family = ['student_ids' => [$this->child->id, $sister->id]];
        $this->message('測試小妹想請假', $family);
        $this->assertSame(["測○○妹（#{$sister->id}）"], array_column($this->ask()['asked_not_scheduled']['items'], 'student'));

        LineParentMessage::query()->delete();
        $this->message('想請假', $family);
        $this->assertSame(["測○○生（#{$this->child->id}） 或 測○○妹（#{$sister->id}）"], array_column($this->ask()['asked_not_scheduled']['items'], 'student'));

        $this->actAs($this->director);
        $this->lesson($this->course([], $sister), '2027-01-11');
        $this->assertSame(0, $this->ask()['asked_not_scheduled']['total']);
    }

    public function test_two_named_children_are_each_open_until_their_own_lessons_change(): void
    {
        $sister = $this->child('測試小妹');
        $this->message('測試甲生和測試小妹都想請假', ['student_ids' => [$this->child->id, $sister->id]]);
        $this->assertSame(["測○○生（#{$this->child->id}）", "測○○妹（#{$sister->id}）"], array_column($this->ask()['asked_not_scheduled']['items'], 'student'));

        $this->actAs($this->director);
        $this->lesson($this->course, '2027-01-11', 'leave');
        $this->assertSame(["測○○妹（#{$sister->id}）"], array_column($this->ask()['asked_not_scheduled']['items'], 'student'));
    }

    public function test_a_question_about_money_stays_listed_until_there_is_a_bill_or_a_payment(): void
    {
        $old = $this->bill($this->course);
        Carbon::setTestNow(now()->addHours(3));
        $this->message('這期學費多少', ['sent_at' => now()->subMinutes(20)]);

        $open = $this->ask()['asked_not_billed'];
        $this->assertSame([['家長提到費用，之後還沒有新的繳費單或收款。', '20 分鐘前']],
            array_map(fn (array $item): array => [$item['sentence'], $item['when']], $open['items']));
        $this->assertSame('最近 7 天有 1 件家長提過費用、還沒開單或收款的事，可能還沒處理。', $open['summary']);
        $this->assertStringEndsWith('/?app_page=tuition-collect', $open['items'][0]['link']);

        $this->bill($this->course, Invoice::STATUS_ESTIMATE);
        $this->bill($this->course, 'void');
        $this->bill($this->course([], $this->child('別人庚生', null, 'Ucccccccccccccccccccccccccccccccc')));
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);

        $new = $this->bill($this->course);
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);
        $new->delete();
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
        $this->pay($old);
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);
    }

    public function test_a_reversed_payment_no_longer_answers_the_question(): void
    {
        $bill = $this->bill($this->course);
        Carbon::setTestNow(now()->addHours(3));
        $this->message('這期學費多少', ['sent_at' => now()->subHour()]);
        $this->pay($bill);
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);

        Payment::create(['InvoiceID' => $bill->id, 'Amount' => -4000, 'PaidAt' => '2027-01-06', 'Method' => 'void', 'Note' => '']);
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);
    }

    public function test_an_estimate_answers_the_question_once_it_becomes_a_bill(): void
    {
        $estimate = $this->bill($this->course, Invoice::STATUS_ESTIMATE);
        $estimate->forceFill(['ScheduleModeAtIssue' => 'date'])->save();
        Carbon::setTestNow(now()->addHour());
        $this->message('這期學費多少');
        Carbon::setTestNow(Carbon::parse('2027-01-07 09:00', 'Asia/Taipei'));
        $this->assertSame(1, $this->ask()['asked_not_billed']['total']);

        // What billing:finalize-monthly-estimates writes at 01:30.
        $estimate->forceFill(['Status' => 'unpaid', 'IssueDate' => '2027-01-07', 'DueDate' => '2027-01-14'])->save();
        $this->assertSame(0, $this->ask()['asked_not_billed']['total']);
    }

    #[DataProvider('corrections')]
    public function test_correcting_a_lesson_counts_unless_it_only_takes_the_roll_call_back(string $from, string $to, bool $settles): void
    {
        $lesson = $this->lesson($this->course, '2027-01-05', $from);
        Carbon::setTestNow(now()->addMinutes(30));
        $this->message('想銷假', ['sent_at' => now()->subMinutes(10)]);
        $this->actAs($this->director);
        $this->assertSame(1, $this->ask()['asked_not_scheduled']['total']);

        $lesson->update(['Status' => $to]);
        $this->assertSame($settles ? 0 : 1, $this->ask()['asked_not_scheduled']['total']);
    }

    /** @return array<string, array{string, string, bool}> */
    public static function corrections(): array
    {
        return [
            'leave taken back' => ['leave', 'scheduled', true],
            'marked lesson cancelled' => ['absent', 'cancelled', true],
            'marked lesson turned into leave' => ['attended', 'leave', true],
            'roll call taken back' => ['attended', 'scheduled', false],
        ];
    }

    public function test_a_refund_or_a_dispute_is_not_waiting_for_a_bill(): void
    {
        $this->message('學費算錯了吧');
        $this->message('我要退學費');
        $this->assertSame([0, 0], $this->openCounts());
    }

    public function test_a_message_from_an_unbound_account_is_counted_as_not_checkable(): void
    {
        $this->message('想請假', ['line_user_id' => null, 'student_ids' => []]);

        $section = $this->ask()['asked_not_scheduled'];
        $this->assertSame(0, $section['total']);
        $this->assertStringEndsWith('另有 1 則訊息的 LINE 還沒綁定學生，沒辦法核對。', $section['summary']);
    }

    public function test_a_campus_that_keeps_no_parent_messages_says_so_instead_of_nothing_to_do(): void
    {
        $this->message('想請假，學費多少');
        $this->switchOn($this->other);

        $day = $this->ask();
        foreach (['asked_not_scheduled', 'asked_not_billed'] as $section) {
            $this->assertSame(['status' => 'not_enabled', 'summary' => '這個分校還沒開啟家長訊息，所以查不到，不代表沒有事要處理。',
                'total' => null, 'truncated' => false, 'items' => []], $day[$section]);
        }
        $this->assertSame(['ok', 'ok'], [$day['coming_today']['status'], $day['renew_soon']['status']]);
    }

    public function test_the_tool_answers_the_director_of_that_campus_only_and_never_repeats_the_parent(): void
    {
        $this->lesson($this->course, '2027-01-06');
        $this->message('想請假，私密原因在這裡');
        $before = $this->rowCounts();

        $headers = $this->connect($this->director);
        $result = $this->tool($headers, $this->campus->id);
        $this->assertFalse($result['isError']);
        $this->assertSame(1, $result['structuredContent']['asked_not_scheduled']['total']);
        $text = $result['content'][0]['text'];
        foreach (['測試甲生', '私密原因', self::PARENT] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
        $this->assertTrue($this->tool($headers, $this->other->id)['isError']);
        $this->assertSame($before, $this->rowCounts());
        Http::assertNothingSent();

        $teacher = User::create(['LoginName' => 'teacher@example.com', 'Name' => '範例老師', 'PSW' => 'secret', 'type' => 'T', 'phone' => '0900000002', 'MustChangePassword' => false]);
        UserCampus::create(['UserID' => $teacher->id, 'CampusID' => $this->campus->id, 'Admin' => 0, 'Approved' => 1]);
        $names = array_column($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], $this->connect($teacher))->assertOk()->json('result.tools'), 'name');
        $this->assertNotContains('director_secretary', $names);
        $this->expectException(UnexpectedValueException::class);
        $this->ask([], 'teacher');
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        return array_map(fn (string $table): int => DB::table($table)->count(), array_combine(
            $tables = ['ClassSession', 'Invoice', 'line_parent_messages', 'schedule_audit_logs', 'StudentClass'], $tables));
    }

    /** @return array{int, int} */
    private function openCounts(): array
    {
        $day = $this->ask();

        return [$day['asked_not_scheduled']['total'], $day['asked_not_billed']['total']];
    }

    /** @return array<string, mixed> */
    private function ask(array $input = [], string $role = 'director'): array
    {
        $request = Request::create('/');
        $request->attributes->add(['auth_role' => $role, 'auth_campus_ids' => [$this->campus->id]]);

        return app(DirectorSecretary::class)->read($request, $input + ['branch_id' => $this->campus->id]);
    }

    /** @return array<string, string> */
    private function connect(User $user): array
    {
        config(['ai_mcp.enabled' => true, 'ai_mcp.allowed_user_ids' => [$user->id]]);
        $token = 'mcp-secretary-' . bin2hex(random_bytes(8));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'scope' => McpOAuth::SCOPE, 'device_label' => 'AI 連線', 'expires_at' => now()->addHour()]);

        return ['Authorization' => 'Bearer ' . $token];
    }

    /** @return array<string, mixed> */
    private function tool(array $headers, int $campusId): array
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'director_secretary', 'arguments' => ['branch_id' => $campusId]]], $headers)->assertOk()->json('result');
    }

    private function actAs(User $user): void
    {
        request()->attributes->set('auth_user', $user);
    }

    private function switchOn(Campus ...$campuses): void
    {
        config(['feature_flags.values' => collect($campuses)->mapWithKeys(fn (Campus $c): array => ["FEATURE_LINE_PARENT_MESSAGES_CAMPUS_{$c->id}" => true])->all()]);
    }

    private function child(string $name, ?Campus $campus = null, string $parent = self::PARENT): Student
    {
        $campusId = ($campus ?? $this->campus)->id;
        $student = StudentFactory::new()->create(['CampusID' => $campusId, 'enable' => 1, 'name' => $name]);
        StudentLineBinding::create(['student_id' => $student->id, 'line_user_id' => $parent, 'campus_id' => $campusId, 'bound_at' => now(), 'verified_at' => now()]);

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

    private function bill(StudentClass $course, string $status = 'unpaid'): Invoice
    {
        return Invoice::create(['StudentID' => $course->StudentID, 'StudentClassID' => $course->ID, 'IssueDate' => '2027-01-02', 'DueDate' => '2027-01-05',
            'TotalAmount' => 4000, 'PaidAmount' => 0, 'Status' => $status, 'Note' => '']);
    }

    private function pay(Invoice $bill): void
    {
        Payment::create(['InvoiceID' => $bill->id, 'Amount' => 4000, 'PaidAt' => '2027-01-06', 'Method' => 'cash', 'Note' => '']);
        $bill->update(['PaidAmount' => 4000, 'Status' => 'paid']);
    }

    private function message(string $text, array $with = []): LineParentMessage
    {
        return LineParentMessage::create($with + ['campus_id' => $this->campus->id, 'message_id' => 'm' . ++$this->sent, 'line_user_id' => self::PARENT,
            'student_ids' => [$this->child->id], 'body' => $text, 'sent_at' => now()]);
    }
}
