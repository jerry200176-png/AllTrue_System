<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ApprovalSessionSyncService;
use App\Services\EnrollmentService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * In-app #502: a past lesson entered at enrollment (已上過 / 系統判定補登) was marked taught, auto-approved and
 * debited, but got no sign-in, so part-time payroll (which reads sign-ins) never paid it.
 */
class EnrollmentConfirmedAttendancePayrollTest extends TestCase
{
    use RefreshDatabase;

    private const PAST_DATE = '2026-04-06'; // Monday, before "now"

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-04-08 08:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_confirmed_past_lesson_gets_one_sign_in_one_debit_and_is_paid(): void
    {
        [$token, $teacherId] = $this->actors('confirmed');
        $courseId = $this->enroll($token, $teacherId, [self::PAST_DATE], ['2026-04-13'], 1);

        $session = $this->assertTaughtOnce($courseId, $teacherId, self::PAST_DATE);
        $this->assertPaid($token, $teacherId);

        // Re-running the same sync (approve pipeline and the enrollment helper) changes nothing.
        $lr = LearningRecord::where('ClassSessionID', $session->id)->firstOrFail();
        $course = StudentClass::findOrFail($courseId);
        ApprovalSessionSyncService::syncOnApprove($lr, $course, 0);
        $sync = new \ReflectionMethod(EnrollmentService::class, 'syncApprovedLearningRecord');
        $sync->invoke(app(EnrollmentService::class), $course, $session->fresh(), $teacherId, 'Math', null, true);
        $this->assertTaughtOnce($courseId, $teacherId, self::PAST_DATE);
    }

    public function test_system_backfilled_past_lesson_gets_one_sign_in_one_debit_and_is_paid(): void
    {
        [$token, $teacherId] = $this->actors('backfill');
        // A "future" row for today whose lesson already ended at create time is the 系統判定補登 path.
        Carbon::setTestNow(Carbon::parse('2026-04-08 20:00:00', 'Asia/Taipei'));
        $courseId = $this->enroll($token, $teacherId, [], ['2026-04-08', '2026-04-15'], 3);

        $session = $this->assertTaughtOnce($courseId, $teacherId, '2026-04-08');
        $this->assertStringContainsString('系統判定補登', (string) $session->Note);
        $this->assertPaid($token, $teacherId);
    }

    /** In-app #504: a lesson left taught-but-unsigned by the old path shows in 待補點名, and 補登 there makes it paid. */
    public function test_taught_lesson_without_sign_in_is_listed_for_makeup_and_marking_it_pays_once(): void
    {
        [$token, $teacherId] = $this->actors('makeup');
        $courseId = $this->enroll($token, $teacherId, [self::PAST_DATE], ['2026-04-13'], 1);
        // The pre-fix state: completed, approved record and one debit, but no sign-in.
        $session = ClassSession::where('StudentClassID', $courseId)->whereDate('SessionDate', self::PAST_DATE)->firstOrFail();
        StudentSignIn::where('ClassSessionID', $session->id)->delete();
        $session->update(['Status' => 'completed']);
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
        $unmarked = fn () => array_column($this->withHeaders($headers)
            ->getJson('/api/v1/attendance/ended-sessions?branch_id=1&start_date=2026-04-01&end_date=2026-04-08')
            ->assertOk()->json('data'), 'session_status', 'class_session_id');

        $this->assertSame('completed', $unmarked()[$session->id] ?? null);
        $this->assertSame(1, (int) $this->withHeaders($headers)
            ->getJson('/api/v1/finance/parttime-payroll?month=2026-04&branch_id=1')->json('summary.unmarked_count'));

        $this->withHeaders($headers)->postJson('/api/v1/attendance', [
            'StudentID' => (int) StudentClass::findOrFail($courseId)->StudentID, 'StudentClassID' => $courseId,
            'TeacherID' => $teacherId, 'ClassSessionID' => $session->id, 'Status' => 'present',
        ])->assertCreated();

        $this->assertSame('attended', (string) $session->fresh()->Status);
        $this->assertTaughtOnce($courseId, $teacherId, self::PAST_DATE);
        $this->assertPaid($token, $teacherId);
        $this->assertArrayNotHasKey($session->id, $unmarked());
    }

    /** #4931: 未上 → 已上 in the calendar writes the one payable sign-in with the debit, so payroll pays it. */
    public function test_calendar_attended_gets_one_sign_in_one_debit_and_is_paid(): void
    {
        [$token, $teacherId, $course, $session] = $this->pastScheduledLesson('calendar');

        $this->patchStatus($token, $session, 'attended');

        $this->assertTaughtOnce((int) $course->ID, $teacherId, '2026-04-13');
        $this->assertPaid($token, $teacherId);
    }

    /** #4931: 缺席 → 已上 in the calendar debits the lesson against its one sign-in (the 缺席 row becomes 到班). */
    public function test_calendar_absent_then_attended_debits_once_against_the_existing_sign_in(): void
    {
        [$token, $teacherId, $course, $session] = $this->pastScheduledLesson('cal-absent');
        $this->patchStatus($token, $session, 'absent');
        $absent = $this->signIn($course, $session, $teacherId, 'absent');
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->count());

        $this->patchStatus($token, $session, 'attended');

        $this->assertSame((int) $absent->id, (int) $this->assertTaughtOnce((int) $course->ID, $teacherId, '2026-04-13')
            ->signIns()->active()->value('id'));
        $this->assertPaid($token, $teacherId);
    }

    /** #4931: approving the evaluation of a lesson already marked 缺席 adds no second sign-in and no debit. */
    public function test_approve_after_absent_keeps_the_one_absent_sign_in(): void
    {
        [, $teacherId, $course, $session] = $this->pastScheduledLesson('absent');
        $absent = $this->signIn($course, $session, $teacherId, 'absent');
        $session->update(['Status' => 'absent']);

        ApprovalSessionSyncService::syncOnApprove($this->record($session, $teacherId), $course, 0);

        $this->assertSame([$absent->id], StudentSignIn::where('ClassSessionID', $session->id)->active()->pluck('id')->all());
        $this->assertSame('absent', (string) $session->fresh()->Status);
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->count());
    }

    /** #4931: a live present sign-in that was never debited (e.g. a failed swipe debit) is debited, not doubled. */
    public function test_approve_debits_a_live_undebited_sign_in_instead_of_adding_one(): void
    {
        [$token, $teacherId, $course, $session] = $this->pastScheduledLesson('swipe');
        $present = $this->signIn($course, $session, $teacherId, 'present');

        ApprovalSessionSyncService::syncOnApprove($this->record($session, $teacherId), $course, 0);

        $this->assertSame((int) $present->id, (int) $this->assertTaughtOnce((int) $course->ID, $teacherId, '2026-04-13')
            ->signIns()->active()->value('id'));
        $this->assertPaid($token, $teacherId);
    }

    /** #4931: 已上 → 未上 → 已上 re-uses the voided sign-in (a unique ClassSessionID index would reject a second row, 1062). */
    public function test_calendar_attended_unmarked_then_attended_again_unvoids_the_same_sign_in(): void
    {
        [$token, $teacherId, $course, $session] = $this->pastScheduledLesson('cal-redo');
        $this->patchStatus($token, $session, 'attended');
        $this->patchStatus($token, $session, 'scheduled');
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $session->id)->voided()->count());

        // The lesson moved after the void: the revived row must follow it, not keep the old hours.
        $session->update(['StartTime' => '10:00:00', 'EndTime' => '11:00:00']);

        $this->patchStatus($token, $session, 'late');

        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $session->id)->count());
        $row = StudentSignIn::where('ClassSessionID', $session->id)->firstOrFail();
        $this->assertSame(['2026-04-13 10:00:00', '2026-04-13 11:00:00'], [(string) $row->SignInDT, (string) $row->SignOutDT]);
        $live = StudentSignIn::where('ClassSessionID', $session->id)->active()->firstOrFail();
        $this->assertSame('late', $live->Status);
        $this->assertTrue((bool) $live->SessionDeducted);
        $net = DB::table('session_deduction_ledger')->where('class_session_id', $session->id)
            ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE -1 END) as n")->value('n');
        $this->assertSame(1, (int) $net);
        $this->assertPaid($token, $teacherId);
    }

    /** #4937: production has no unique index, so concurrent calendar + approval callers are serialised on the ClassSession row. */
    public function test_payable_sign_in_locks_the_lesson_row_and_two_calls_make_one_live_sign_in_one_debit(): void
    {
        [, $teacherId, $course, $session] = $this->pastScheduledLesson('serialize');
        $queries = [];
        DB::listen(function ($q) use (&$queries) { $queries[] = strtolower($q->sql); });

        $first = ApprovalSessionSyncService::payableSignIn($session, $course, 'present', $teacherId, null, 'status_attended');
        \App\Services\SessionDeductionService::deductOnAttendance($course, $first, (int) $session->id);
        $second = ApprovalSessionSyncService::payableSignIn($session, $course, 'present', $teacherId, null, 'lr_approve');
        \App\Services\SessionDeductionService::deductOnAttendance($course, $second, (int) $session->id);

        $this->assertNotEmpty(array_filter($queries, fn ($q) => str_contains($q, "from `classsession`") && str_contains($q, 'for update')),
            'payableSignIn must lock the lesson row before reading its sign-ins');
        // REPEATABLE READ: the sign-in reads must be locking (current-state) reads, or an outer snapshot hides the first caller's row
        $this->assertNotEmpty(array_filter($queries, fn ($q) => str_contains($q, 'from `studentsingin`') && str_contains($q, 'for update')));
        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, StudentSignIn::where('ClassSessionID', $session->id)->active()->count());
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->count());
    }

    /** #4939: the "already debited?" ledger read must be a locking read, or a REPEATABLE READ snapshot misses the other path's debit. */
    public function test_existing_debit_check_is_a_locking_read_and_repeat_calls_net_one_debit(): void
    {
        [, , $course, $session] = $this->pastScheduledLesson('debitlock');
        $queries = [];
        DB::listen(function ($q) use (&$queries) { $queries[] = strtolower($q->sql); });

        $this->assertTrue(\App\Services\SessionDeductionService::deductForSession((int) $course->ID, (int) $session->id));
        $this->assertFalse(\App\Services\SessionDeductionService::deductForSession((int) $course->ID, (int) $session->id));

        $this->assertNotEmpty(array_filter($queries, fn ($q) => str_contains($q, 'from `session_deduction_ledger`') && str_contains($q, 'for update')),
            'the existing-debit read must be FOR UPDATE');
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $session->id)->count());

        $queries = [];
        $this->assertTrue(\App\Services\SessionDeductionService::reverseForSession((int) $course->ID, (int) $session->id));
        $this->assertNotEmpty(array_filter($queries, fn ($q) => str_contains($q, "event_type") && str_contains($q, 'order by `id` desc') && str_contains($q, 'for update')),
            'the matching-deduct minutes lookup must be FOR UPDATE too');
    }

    public function test_duplicate_payable_signins_count_once_in_draft_and_still_block_lock(): void
    {
        // The legacy schema permits two sign-ins for a lesson. Restore the fresh-schema index after the test.
        $this->assertSame('testing', app()->environment());
        $this->assertStringContainsString('test', strtolower(DB::connection()->getDatabaseName()));
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        Schema::table('StudentSingIn', fn ($table) => $table->dropUnique(['ClassSessionID']));
        DB::beginTransaction();
        try {
            DB::table('Subject')->insertOrIgnore(['id' => 1, 'School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
            [$token, $teacherId, $course, $session] = $this->pastScheduledLesson('duplicate');
            $this->patchStatus($token, $session, 'attended');
            $duplicate = $this->signIn($course, $session, $teacherId, 'present');
            $query = '?month=2026-04&branch_id=1';
            $url = '/api/v1/finance/parttime-payroll';
            $summary = $this->withToken($token)->getJson($url . $query)->assertOk();
            $summary->assertJsonPath('teachers.0.session_count', 1)->assertJsonPath('teachers.0.total_salary', 700);
            $this->assertContains('duplicate_attendance', array_column($summary->json('summary.anomalies'), 'code'));

            $this->withToken($token)->getJson("{$url}/{$teacherId}/sessions{$query}")->assertOk()
                ->assertJsonCount(1, 'sessions')->assertJsonPath('teacher.total_salary', 700);
            $csv = $this->withToken($token)->get($url . '/export' . $query)->assertOk()->streamedContent();
            $lines = array_map('str_getcsv', preg_split('/\R/u', trim($csv)));
            $this->assertSame(['700', '1'], array_slice($lines[1], 6, 2));
            $lessonLines = array_values(array_filter($lines, fn ($line) => ($line[0] ?? '') === '2026-04-13'));
            $this->assertCount(1, $lessonLines);
            $this->assertSame('700', $lessonLines[0][11]);

            $other = User::findOrFail($teacherId)->replicate();
            $other->LoginName = 'other-payee@example.test';
            $other->phone = '0900009999';
            $other->save();
            $duplicate->update(['TeacherID' => $other->id]);
            foreach (['part_time', 'full_time'] as $employmentType) {
                $other->update(['employment_type' => $employmentType]);
                $pending = $this->withToken($token)->getJson($url . $query)->assertOk();
                $pending->assertJsonCount(0, 'teachers');
                $this->assertStringContainsString('授課老師待確認', $pending->json('summary.anomalies.0.message'));
                foreach ([$teacherId, $other->id] as $payee) {
                    $this->withToken($token)->getJson("{$url}/{$payee}/sessions{$query}")
                        ->assertOk()->assertJsonCount(0, 'sessions')->assertJsonPath('teacher.total_salary', 0);
                }
                $csv = $this->withToken($token)->get($url . '/export' . $query)->assertOk()->streamedContent();
                $this->assertStringNotContainsString('2026-04-13', $csv);
                $this->withToken($token)->postJson($url . '/lock', ['month' => '2026-04', 'branch_id' => 1])
                    ->assertStatus(422)->assertJsonPath('anomalies.0.class_session_id', $session->id);
            }
            $other->update(['employment_type' => 'part_time']);
            foreach ([true, false] as $keepDuty) {
                DB::beginTransaction();
                try {
                    $duplicate->refresh()->update(['Status' => 'duty']);
                    $removed = $keepDuty
                        ? StudentSignIn::where('ClassSessionID', $session->id)->where('TeacherID', $teacherId)->firstOrFail()
                        : $duplicate;
                    $this->withToken($token)->deleteJson('/api/v1/attendance/' . $removed->id, ['void_reason' => '核對值班紀錄'])
                        ->assertOk()->assertJsonPath('session_reversed', $keepDuty);
                    $this->assertSame($keepDuty ? 'duty' : 'attended', $session->refresh()->Status);
                    $this->assertSame($keepDuty ? 0 : 1, (int) $course->refresh()->UsedSessions);
                    $this->withToken($token)->getJson($url . $query)->assertOk()
                        ->assertJsonPath('summary.anomaly_count', 0)
                        ->assertJsonPath('teachers.0.teacher_id', $keepDuty ? $other->id : $teacherId);
                } finally {
                    DB::rollBack();
                }
            }
            $duplicate->refresh();
            // Either attribution can be confirmed through the director's normal attendance action.
            DB::beginTransaction();
            try {
                $this->withToken($token)->deleteJson('/api/v1/attendance/' . $duplicate->id, ['void_reason' => '保留原點名'])
                    ->assertOk()->assertJsonPath('class_session_reverted', false);
                $this->assertPaid($token, $teacherId);
                $this->assertSame(1, (int) $course->refresh()->UsedSessions);
                $this->withToken($token)->postJson($url . '/lock', ['month' => '2026-04', 'branch_id' => 1])->assertOk();
                $this->withToken($token)->getJson($url . $query)->assertOk()
                    ->assertJsonPath('summary.lock_status', 'locked')->assertJsonPath('teachers.0.total_salary', 700);
            } finally {
                DB::rollBack();
            }
            $original = StudentSignIn::where('ClassSessionID', $session->id)->where('TeacherID', $teacherId)->firstOrFail();
            $this->withToken($token)->deleteJson('/api/v1/attendance/' . $original->id, ['void_reason' => '主任核對授課歸屬'])
                ->assertOk()->assertJsonPath('session_reversed', false)->assertJsonPath('class_session_reverted', false);
            $this->assertTrue((bool) $duplicate->refresh()->SessionDeducted);
            $this->assertSame(1, (int) $course->refresh()->UsedSessions);
            $this->assertPaid($token, $other->id);
            $this->withToken($token)->getJson($url . $query)->assertOk()->assertJsonPath('summary.anomaly_count', 0);

            // Reintroduce the anomaly as the lock transaction acquires the month row.
            $original->refresh();
            $restored = false;
            DB::listen(function ($event) use ($original, &$restored) {
                if (!$restored && str_contains($event->sql, 'payroll_month_status') && str_contains(strtolower($event->sql), 'for update')) {
                    $restored = true;
                    $original->update(['VoidedAt' => null]);
                }
            });
            $lock = $this->withToken($token)->postJson($url . '/lock', ['month' => '2026-04', 'branch_id' => 1]);
            $this->assertTrue($restored);
            $lock->assertStatus(422);
            $this->assertContains('duplicate_attendance', array_column($lock->json('anomalies'), 'code'));
            $this->assertDatabaseMissing('payroll_runs', ['month' => '2026-04', 'branch_id' => 1]);
        } finally {
            DB::rollBack();
            Schema::table('StudentSingIn', fn ($table) => $table->unique(['ClassSessionID']));
            DB::beginTransaction();
        }
    }

    /** @return array{0: string, 1: int, 2: StudentClass, 3: ClassSession} a 2026-04-13 lesson still 未上 on 2026-04-14 */
    private function pastScheduledLesson(string $tag): array
    {
        [$token, $teacherId] = $this->actors($tag);
        $courseId = $this->enroll($token, $teacherId, [], ['2026-04-13', '2026-04-20'], 1);
        Carbon::setTestNow(Carbon::parse('2026-04-14 08:00:00', 'Asia/Taipei'));

        return [$token, $teacherId, StudentClass::findOrFail($courseId),
            ClassSession::where('StudentClassID', $courseId)->whereDate('SessionDate', '2026-04-13')->firstOrFail()];
    }

    private function patchStatus(string $token, ClassSession $session, string $status): void
    {
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->patchJson("/api/v1/class-sessions/{$session->id}", ['status' => $status])->assertOk();
    }

    private function signIn(StudentClass $course, ClassSession $session, int $teacherId, string $status): StudentSignIn
    {
        return StudentSignIn::create(['StudentClassID' => $course->ID, 'StudentID' => $course->StudentID, 'TeacherID' => $teacherId,
            'SignInDT' => '2026-04-13 16:00:00', 'SignOutDT' => '2026-04-13 18:00:00', 'MDT' => now(), 'ClassSessionID' => $session->id,
            'Status' => $status, 'CampusID' => 1, 'PersonType' => 'student', 'SessionDeducted' => false, 'Memo' => 'swipe']);
    }

    private function record(ClassSession $session, int $teacherId): LearningRecord
    {
        return (new LearningRecord())->forceFill(['ClassSessionID' => $session->id, 'TeacherID' => $teacherId]);
    }

    private function assertTaughtOnce(int $courseId, int $teacherId, string $date): ClassSession
    {
        $session = ClassSession::where('StudentClassID', $courseId)->whereDate('SessionDate', $date)->firstOrFail();
        $signIns = StudentSignIn::where('ClassSessionID', $session->id)->active()->get();
        $this->assertCount(1, $signIns);
        $this->assertSame('present', $signIns[0]->Status);
        $this->assertSame($teacherId, (int) $signIns[0]->TeacherID);
        $this->assertTrue((bool) $signIns[0]->SessionDeducted);

        $debits = DB::table('session_deduction_ledger')->where('class_session_id', $session->id)
            ->selectRaw("SUM(CASE WHEN event_type = 'deduct' THEN 1 ELSE 0 END) as d, COUNT(*) as n")->first();
        $this->assertSame(1, (int) $debits->d);
        $this->assertSame(1, (int) $debits->n);

        $course = StudentClass::findOrFail($courseId);
        $this->assertSame(1, (int) $course->UsedSessions);
        $this->assertSame(1, (int) $course->RemainingSessions); // 2 bought, 1 taught

        return $session;
    }

    private function assertPaid(string $token, int $teacherId): void
    {
        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/finance/parttime-payroll?month=2026-04&branch_id=1')
            ->assertOk();
        $row = collect($res->json('teachers'))->firstWhere('teacher_id', $teacherId);
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row['session_count']);
        $this->assertGreaterThan(0, (int) $row['total_salary']);
        $this->assertSame(0, (int) $res->json('summary.unmarked_count'));
    }

    private function enroll(string $token, int $teacherId, array $confirmed, array $future, int $weekday): int
    {
        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/enrollments', [
                'branch_id' => 1,
                'student' => ['name' => '補登測試生', 'grade' => 'J1'],
                'teacher_id' => $teacherId,
                'subject' => 'Math',
                'class_type' => 'one_on_one',
                'confirmed_dates' => $confirmed,
                'future_dates' => $future,
                'days_of_week' => [$weekday],
                'start_time' => '16:00',
                'duration_minutes' => 120,
                'price_per_session' => 500,
                'payment_type' => 'session',
                'total_classes' => 2,
            ]);
        $res->assertCreated();

        return (int) $res->json('student_class_id');
    }

    /** @return array{0: string, 1: int} director token, part-time teacher id */
    private function actors(string $tag): array
    {
        $director = User::create([
            'LoginName' => "dir-502-{$tag}@test.com", 'Name' => '主任', 'PSW' => 'secret',
            'type' => 'A', 'phone' => '0911000000', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addMonth()]); // outlives the clock moves below

        $teacher = User::create([
            'LoginName' => "pt-502-{$tag}@test.com", 'Name' => '兼職', 'PSW' => 'secret',
            'type' => 'T', 'phone' => '0922111111', 'MustChangePassword' => false, 'employment_type' => 'part_time',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);

        return [$token, (int) $teacher->id];
    }
}
