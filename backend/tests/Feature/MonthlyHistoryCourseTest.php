<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 月結制課程的暫停與結束（#6456）：暫停不寫 closed_reason（和堂數制一樣），
 * 結束（reason=completed／settled）依繳費狀態推斷 completed／settled／settled_pending。
 */
class MonthlyHistoryCourseTest extends TestCase
{
    use RefreshDatabase;

    public function test_end_unpaid_monthly_course_stays_pending_reconciliation(): void
    {
        $token = $this->createDirectorToken([1], 'director-monthly-pause-unpaid@example.com');
        $student = $this->createStudent();
        $course = $this->createStudentClass($student->id, [
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0,
            'settlement_day' => 15, 'monthly_sessions' => 8, 'Paid' => 0, 'Charge' => 4800,
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/student-classes/{$course->ID}/pause", ['action' => 'pause', 'reason' => 'completed'])
            ->assertOk()->assertJsonPath('pending_reconciliation', true);

        $this->assertSame('settled_pending', (string) $course->fresh()->closed_reason);
    }

    private function pauseClosedReason(array $course, array $invoice): string
    {
        $token = $this->createDirectorToken([1], 'director-s6-' . uniqid() . '@example.com');
        $student = $this->createStudent();
        $sc = $this->createStudentClass($student->id, array_merge([
            'ScheduleMode' => 'date', 'SessionCount' => 0, 'RemainingSessions' => 0,
            'settlement_day' => 15, 'monthly_sessions' => 8, 'Charge' => 6000,
        ], $course));
        \App\Models\Invoice::create(array_merge([
            'StudentID' => $student->id, 'StudentClassID' => $sc->ID, 'IssueDate' => '2026-08-01',
            'billing_period' => '2026-08',
        ], $invoice));
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/student-classes/{$sc->ID}/pause", ['action' => 'pause', 'reason' => 'completed'])->assertOk();

        return (string) $sc->fresh()->closed_reason;
    }

    public function test_f7_s6_flagged_paid_course_with_open_review_required_invoice_closes_settled_pending(): void
    {
        // Paid=1 + July open + August uncovered (coverage gap => review_required): the flag must not settle it.
        $reason = $this->pauseClosedReason(
            ['Paid' => 1, 'StartDate' => '2026-07-01', 'EndDate' => '2026-08-31'],
            ['TotalAmount' => 6000, 'PaidAmount' => 0, 'Status' => 'unpaid', 'billing_period' => '2026-07', 'IssueDate' => '2026-07-01'],
        );
        $this->assertSame('settled_pending', $reason);
    }

    public function test_f7_s6_legacy_stored_paid_amount_without_payment_rows_counts_as_received(): void
    {
        $course = ['Paid' => 0, 'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31'];
        $this->assertSame('completed', $this->pauseClosedReason($course, ['TotalAmount' => 6000, 'PaidAmount' => 6000, 'Status' => 'paid']));
        $this->assertSame('settled_pending', $this->pauseClosedReason($course, ['TotalAmount' => 6000, 'PaidAmount' => 2000, 'Status' => 'partial']));
    }

    public function test_plain_pause_of_monthly_course_keeps_no_close_reason(): void
    {
        $token = $this->createDirectorToken([1], 'director-monthly-pause@example.com');
        $student = $this->createStudent();

        $course = $this->createStudentClass($student->id, [
            'ScheduleMode'     => 'date',
            'SessionCount'     => 0,
            'RemainingSessions' => 0,
            'settlement_day'   => 15,
            'monthly_sessions' => 8,
            'Paid'             => 1,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/pause", [
            'action' => 'pause',
        ]);

        $res->assertOk();

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame(null, $course->closed_reason, '#6456: 月結課暫停不是結束，不寫 closed_reason');
    }

    public function test_pause_monthly_course_with_explicit_reason_is_not_overridden(): void
    {
        $token = $this->createDirectorToken([1], 'director-monthly-settled@example.com');
        $student = $this->createStudent();

        $course = $this->createStudentClass($student->id, [
            'ScheduleMode'     => 'date',
            'settlement_day'   => 10,
            'monthly_sessions' => 4,
            'Paid'             => 1,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/pause", [
            'action' => 'pause',
            'reason' => 'settled',
        ]);

        $res->assertOk();

        $course->refresh();
        $this->assertSame('settled', (string) $course->closed_reason,
            '明確傳入 reason=settled 時，不應被自動推斷覆蓋');
    }

    public function test_pause_session_mode_unchanged_when_remaining_positive(): void
    {
        $token = $this->createDirectorToken([1], 'director-session-pause@example.com');
        $student = $this->createStudent();

        $course = $this->createStudentClass($student->id, [
            'ScheduleMode'     => 'count',
            'SessionCount'     => 8,
            'RemainingSessions' => 5,
            'UsedSessions'     => 3,
            'Paid'             => 1,
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ])->postJson("/api/v1/student-classes/{$course->ID}/pause", [
            'action' => 'pause',
        ]);

        $res->assertOk();

        $course->refresh();
        $this->assertSame(1, (int) $course->Stop);
        $this->assertNull($course->closed_reason,
            '堂數制課程仍有剩餘堂數時，不應被標為 completed');
    }

    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name'      => '主任測試',
            'PSW'       => 'secret',
            'type'      => 'A',
            'phone'     => '0912345678',
        ]);

        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID'   => $user->id,
                'Admin'    => 1,
                'Approved' => 1,
            ]);
        }

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id'    => $user->id,
            'token'      => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    private function createStudent(): Student
    {
        return Student::create([
            'name'         => '月結學生',
            'CampusID'     => 1,
            'ClassID'      => 1,
            'enable'       => 1,
            'MDT'          => now(),
            'Notify_Token' => '',
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createStudentClass(int $studentId, array $overrides = []): StudentClass
    {
        $defaults = [
            'StudentID'        => $studentId,
            'GradeID'          => 1,
            'SubjectID'        => 1,
            'TeacherID'        => 99,
            'by1'              => 1,
            'Period'           => 4,
            'StartDate'        => now()->toDateString(),
            'EndDate'          => null,
            'TotalHours'       => 20,
            'Charge'           => 0,
            'Paid'             => 0,
            'Rate'             => 0,
            'MDate'            => now(),
            'Stop'             => 0,
            'ScheduleMode'     => 'count',
            'SessionCount'     => 8,
            'SessionDuration'  => 60,
            'RemainingSessions' => 8,
            'ClassType'        => 'one_on_one',
            'UsedSessions'     => 0,
        ];

        return StudentClass::create(array_merge($defaults, $overrides));
    }
}
