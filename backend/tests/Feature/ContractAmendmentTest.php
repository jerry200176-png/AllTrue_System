<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\Schedule;
use App\Models\SessionDeductionLedger;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ContractAmendmentService;
use App\Services\CourseLeaveCascadeService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ContractAmendmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_and_execute_reduces_count_and_amount_without_touching_bills(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-04 10:00:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Charge' => 8800, 'Paid' => 0]);
        for ($i = 1; $i <= 3; $i++) $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
        $future = $this->createClassSession($course->ID, '2026-09-10', 'scheduled');
        $futureSchedule = Schedule::create([
            'student_id' => $student->id, 'teacher_id' => 99, 'subject' => '數學',
            'day_of_week' => 4, 'start_time' => '15:00', 'end_time' => '17:00',
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled',
            'type' => 'normal', 'deduction' => 1, 'branch_id' => 1,
            'schedule_date' => '2026-09-10', 'student_course_id' => $course->ID,
        ]);
        $invoice = Invoice::create([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID,
            'IssueDate' => '2026-09-01', 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/contract-amendment/preview",
            ['new_session_count' => 3]
        )->assertOk()
            ->assertJsonPath('original_session_count', 8)
            ->assertJsonPath('new_session_count', 3)
            ->assertJsonPath('completed_sessions', 3)
            ->assertJsonPath('new_remaining_sessions', 0)
            ->assertJsonPath('affected_future_scheduled_count', 1)
            ->assertJsonPath('affected_future_schedules_count', 1)
            ->assertJsonPath('original_charge', 8800)
            ->assertJsonPath('new_charge', 3300)
            ->assertJsonPath('financial_mutation', 'charge');

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/contract-amendment",
            ['new_session_count' => 3, 'reason' => '學生不再續上']
        )->assertOk()
            ->assertJsonPath('after.SessionCount', 3)
            ->assertJsonPath('after.RemainingSessions', 0)
            ->assertJsonPath('financial_mutation', 'charge');

        $course->refresh();
        $this->assertSame(3, (int) $course->SessionCount);
        $this->assertSame(0, (int) $course->RemainingSessions);
        $this->assertSame(1, (int) $course->Stop);
        $this->assertSame('contract_amended', $course->closed_reason);
        // in-app #472 (Founder 2026-11-04): the amount follows the count (3 × 1100); the issued bill is untouched.
        $this->assertSame(3300, (int) $course->Charge);
        $this->assertSame(8800, (int) Invoice::find($invoice->id)->TotalAmount);
        $this->assertSame('unpaid', Invoice::find($invoice->id)->Status);
        $this->assertSame('cancelled', ClassSession::find($future->id)->Status);
        $this->assertSame('cancelled', Schedule::find($futureSchedule->id)->status);
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.contract_amendment')->count());
        $meta = json_decode((string) DB::table('security_audit_events')->where('event_type', 'student_class.contract_amendment')->value('metadata'), true);
        $this->assertSame([8800, 3300], [$meta['old_charge'] ?? null, $meta['new_charge'] ?? null]);

        // in-app #251: unpaid amended contracts must remain actionable in tuition alerts
        $alert = $this->withToken($token)->getJson('/api/v1/alerts/tuition?branch_id=1');
        $alert->assertOk();
        $match = collect($alert->json())->firstWhere('id', $course->ID);
        $this->assertNotNull($match, 'unpaid contract_amended course must appear in tuition alerts');
        $this->assertSame('pending_reconciliation', $match['payment_status'] ?? null);

        Carbon::setTestNow();
    }

    public function test_paid_contract_amendment_does_not_enter_pending_reconciliation_queue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-04 10:00:00', 'Asia/Taipei'));
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id, ['Charge' => 8800, 'Paid' => 1, 'PayDate' => '2026-09-01']);
        for ($i = 1; $i <= 3; $i++) {
            $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
        }

        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/contract-amendment",
            ['new_session_count' => 3, 'reason' => '已繳費提前結束']
        )->assertOk();

        $course->refresh();
        $this->assertSame('contract_amended', $course->closed_reason);
        $this->assertSame(1, (int) $course->Paid);

        $alert = $this->withToken($token)->getJson('/api/v1/alerts/tuition?branch_id=1');
        $alert->assertOk();
        $match = collect($alert->json())->firstWhere('id', $course->ID);
        $this->assertNull($match, 'paid contract_amended course must not enter unpaid reconciliation queue');
        Carbon::setTestNow();
    }

    public function test_paid_original_bill_keeps_a_repriced_amendment_in_the_working_list(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-04 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $student = $this->student();
            $course = $this->course($student->id, ['Paid' => 1]);
            for ($i = 1; $i <= 3; $i++) {
                $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
            }
            $invoice = Invoice::create([
                'StudentID' => $student->id, 'StudentClassID' => $course->ID,
                'IssueDate' => '2026-09-01', 'TotalAmount' => 8800, 'PaidAmount' => 8800, 'Status' => 'paid',
            ]);
            Payment::create(['InvoiceID' => $invoice->id, 'Amount' => 8800, 'PaidAt' => now(), 'Method' => 'cash']);

            $this->withToken($token)->postJson(
                "/api/v1/student-classes/{$course->ID}/contract-amendment",
                ['new_session_count' => 3, 'reason' => '已繳費提前結束']
            )->assertOk()->assertJsonPath('financial_mutation', 'charge');

            $this->assertSame(3300, (int) $course->fresh()->Charge);
            $this->assertSame(8800, (int) $invoice->fresh()->TotalAmount);
            $row = collect($this->withToken($token)->getJson("/api/v1/student-classes?student_id={$student->id}")
                ->assertOk()->json('data'))->firstWhere('ID', $course->ID);
            $this->assertNotNull($row);
            $this->assertSame('ok', $row['usage_balance_status']);
            $this->assertSame('paid', $row['billing_verdict']['status']);
            $this->assertSame(0, $row['billing_verdict']['outstanding']);
            $this->assertNull($row['history_reason']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_partial_amendment_keeps_remaining_sessions_and_active_contract(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $student = $this->student();
            $course = $this->course($student->id, [
                'SessionCount' => 4,
                'RemainingSessions' => 2,
                'UsedSessions' => 2,
            ]);
            for ($i = 1; $i <= 2; $i++) {
                $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
            }
            $keepFuture = $this->createClassSession($course->ID, '2026-09-20', 'scheduled');
            $cancelFuture = $this->createClassSession($course->ID, '2026-09-27', 'scheduled');

            $this->withToken($token)->postJson(
                "/api/v1/student-classes/{$course->ID}/contract-amendment/preview",
                ['new_session_count' => 3]
            )->assertOk()
                ->assertJsonPath('new_remaining_sessions', 1)
                ->assertJsonPath('closes_contract', false)
                ->assertJsonPath('affected_future_scheduled_count', 1);

            $this->withToken($token)->postJson(
                "/api/v1/student-classes/{$course->ID}/contract-amendment",
                ['new_session_count' => 3, 'reason' => '調整本期合約總堂數']
            )->assertOk()
                ->assertJsonPath('after.SessionCount', 3)
                ->assertJsonPath('after.RemainingSessions', 1)
                ->assertJsonPath('after.Stop', 0)
                ->assertJsonPath('after.closed_reason', null);

            $course->refresh();
            $this->assertSame(1, (int) $course->RemainingSessions);
            $this->assertSame(0, (int) $course->Stop);
            $this->assertNull($course->closed_reason);
            $this->assertSame('scheduled', ClassSession::find($keepFuture->id)->Status);
            $this->assertSame('cancelled', ClassSession::find($cancelFuture->id)->Status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_full_early_close_sets_contract_amended_when_no_remaining(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $student = $this->student();
            $course = $this->course($student->id, [
                'SessionCount' => 4,
                'RemainingSessions' => 2,
                'UsedSessions' => 2,
            ]);
            for ($i = 1; $i <= 2; $i++) {
                $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
            }
            $future = $this->createClassSession($course->ID, '2026-09-20', 'scheduled');

            $this->withToken($token)->postJson(
                "/api/v1/student-classes/{$course->ID}/contract-amendment",
                ['new_session_count' => 2, 'reason' => '確認提前結束']
            )->assertOk()
                ->assertJsonPath('after.RemainingSessions', 0)
                ->assertJsonPath('after.Stop', 1)
                ->assertJsonPath('after.closed_reason', 'contract_amended');

            $course->refresh();
            $this->assertSame('cancelled', ClassSession::find($future->id)->Status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_cannot_reduce_below_completed_usage_and_does_not_require_target(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);
        for ($i = 1; $i <= 3; $i++) $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/contract-amendment/preview",
            ['new_session_count' => 2]
        )->assertStatus(422);
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/contract-amendment",
            ['new_session_count' => 2, 'reason' => '測試']
        )->assertStatus(422);
        $this->assertSame(8, (int) $course->fresh()->SessionCount);
    }

    public function test_revert_restores_contract_and_cancelled_sessions_then_rejects_second_revert(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 8, 'RemainingSessions' => 8, 'UsedSessions' => 0, 'EndDate' => '2026-12-31']);
            $keep = $this->createClassSession($course->ID, '2026-09-20', 'scheduled');
            $future = $this->createClassSession($course->ID, '2026-09-27', 'scheduled');
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->withToken($token)->postJson($url, ['new_session_count' => 1, 'reason' => '調整'])->assertOk();
            $this->assertSame('cancelled', ClassSession::find($future->id)->Status);
            $this->assertSame(1100, (int) $course->fresh()->Charge); // #472: 1 × 1100

            $this->withToken($token)->postJson("$url/revert/preview")->assertOk()
                ->assertJsonPath('restored_session_count', 8)
                ->assertJsonPath('current_charge', 1100)
                ->assertJsonPath('restored_charge', 8800)
                ->assertJsonPath('financial_mutation', 'charge')
                ->assertJsonPath('restorable_sessions_count', 1)
                ->assertJsonPath('unscheduled_remaining_sessions', 6);
            $this->withToken($token)->postJson("$url/revert", [])->assertStatus(422);
            $this->withToken($token)->postJson("$url/revert", ['reason' => '誤操作'])->assertOk()
                ->assertJsonPath('after.SessionCount', 8)
                ->assertJsonPath('after.RemainingSessions', 8);

            $course->refresh();
            $this->assertSame(0, (int) $course->Stop);
            $this->assertNull($course->closed_reason);
            $this->assertSame(8800, (int) $course->Charge); // #472: the amount comes back with the count
            $this->assertSame('2026-12-31', substr((string) $course->EndDate, 0, 10));
            $this->assertSame('contract_amendment_reverted', json_decode($course->settlement_snapshot, true)['kind']);
            $restored = ClassSession::find($future->id);
            $this->assertSame('scheduled', $restored->Status);
            $this->assertSame('', trim((string) $restored->Note));
            $this->assertSame('scheduled', ClassSession::find($keep->id)->Status);
            $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.contract_amendment_reverted')->count());

            $this->withToken($token)->postJson("$url/revert", ['reason' => '再撤銷'])->assertStatus(409);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** #472: a free contract (Charge 0) is never priced by a count change. */
    /** in-app #550: a past lesson nobody marked is not cancelled by this flow, so the amendment is refused, not left over-scheduled. */
    public function test_past_unmarked_lessons_beyond_the_new_count_refuse_preview_and_execute(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['Charge' => 8800]);
            $this->createClassSession($course->ID, '2026-09-01', 'attended');
            $past = [$this->createClassSession($course->ID, '2026-09-08', 'scheduled'), $this->createClassSession($course->ID, '2026-09-15', 'scheduled')];

            foreach (['contract-amendment/preview', 'contract-amendment'] as $path) {
                $response = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/{$path}", ['new_session_count' => 1, 'reason' => '提前結束'])
                    ->assertStatus(422);
                $this->assertStringContainsString('有 2 堂已過日期、還沒點名的課會超出堂數（09-08、09-15）', (string) $response->json('message'));
            }
            $course->refresh();
            $this->assertSame([8, 8800, 0], [(int) $course->SessionCount, (int) $course->Charge, (int) $course->Stop]);
            foreach ($past as $session) {
                $this->assertSame('scheduled', $session->fresh()->Status);
            }

            // Once the past lessons are dealt with, the same request goes through.
            foreach ($past as $session) {
                $session->update(['Status' => 'cancelled']);
            }
            $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment", ['new_session_count' => 1, 'reason' => '提前結束'])->assertOk();
            $this->assertSame(1, (int) $course->fresh()->SessionCount);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_free_contract_amount_stays_zero(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['Charge' => 0]);
            $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment", ['new_session_count' => 4, 'reason' => '調整'])
                ->assertOk()->assertJsonPath('financial_mutation', 'none');
            $this->assertSame(0, (int) $course->fresh()->Charge);
        } finally {
            Carbon::setTestNow();
        }
    }

    /** #472: an hourly contract's amount follows TotalHours, which this flow does not change. */
    public function test_hourly_contract_amount_is_left_alone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['rate_unit' => 'hour', 'Rate' => 550, 'Charge' => 8800]);
            $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment/preview", ['new_session_count' => 4])
                ->assertOk()->assertJsonPath('financial_mutation', 'none')->assertJsonPath('new_charge', 8800);
            $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment", ['new_session_count' => 4, 'reason' => '調整'])->assertOk();
            $this->assertSame(8800, (int) $course->fresh()->Charge);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_revert_rejects_drifted_contract(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 4, 'RemainingSessions' => 2, 'UsedSessions' => 2]);
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->withToken($token)->postJson($url, ['new_session_count' => 3, 'reason' => '調整'])->assertOk();
            $course->refresh()->update(['RemainingSessions' => 0]);

            $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷'])->assertStatus(409)
                ->assertJsonPath('message', '合約在調整後已有變動，無法自動撤銷，請聯絡管理員。');
            $this->assertSame(3, (int) $course->fresh()->SessionCount);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_revert_rejects_when_cancelled_slot_is_now_occupied(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-16 10:00:00', 'Asia/Taipei'));
        try {
            [$token] = $this->director();
            $student = $this->student();
            $course = $this->course($student->id, ['SessionCount' => 4, 'RemainingSessions' => 2, 'UsedSessions' => 2]);
            for ($i = 1; $i <= 2; $i++) {
                $this->createClassSession($course->ID, "2026-09-0{$i}", 'attended');
            }
            $future = $this->createClassSession($course->ID, '2026-09-27', 'scheduled');
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->withToken($token)->postJson($url, ['new_session_count' => 2, 'reason' => '提前結束'])->assertOk();
            $other = $this->course($student->id, ['SubjectID' => 2]);
            $this->createClassSession($other->ID, '2026-09-27', 'scheduled');

            $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷'])->assertStatus(409);
            $course->refresh();
            $this->assertSame(1, (int) $course->Stop);
            $this->assertSame('contract_amended', $course->closed_reason);
            $this->assertSame('cancelled', ClassSession::find($future->id)->Status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_selected_revert_checks_partner_room_and_actual_teacher_and_preserves_entire_amendment(): void
    {
        config(['feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => true]);
        [$token] = $this->director();
        [$partnerToken, $partnerDirector] = $this->director();
        UserCampus::where('UserID', $partnerDirector)->update(['CampusID' => 3]);
        $room = DB::table('rooms')->insertGetId(['name' => 'Partner room', 'capacity' => 2, 'campus_id' => 3, 'is_active' => true]);
        $course = $this->course($this->student()->id, ['room_id' => $room, 'PurchasedMinutes' => 960, 'RemainingMinutes' => 960]);
        $course->forceFill(['teaching_campus_id' => 3])->save();
        $lesson = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $schedule = $this->scheduleFor($course, $lesson);
        $cover = User::create(['LoginName' => 'cover@example.test', 'Name' => 'Partner teacher', 'type' => 'T', 'PSW' => 'fixture', 'phone' => '0900000000']);
        UserCampus::create(['UserID' => $cover->id, 'CampusID' => 3, 'Approved' => 1, 'Admin' => 0]);
        $schedule->update([
            'branch_id' => 3, 'teacher_id' => $cover->id,
            'original_schedule_date' => $lesson->SessionDate, 'original_start_time' => $lesson->StartTime,
        ]);
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $lesson);

        $otherStudent = $this->student();
        $otherStudent->update(['CampusID' => 3]);
        $otherCourse = $this->course($otherStudent->id, ['room_id' => $room, 'TeacherID' => 98]);
        $occupant = $this->createClassSession($otherCourse->ID, $lesson->SessionDate, 'scheduled');
        $reducedContract = $course->fresh()->getRawOriginal();
        $cancelledLesson = $lesson->fresh()->getRawOriginal();
        $cancelledSchedule = $schedule->fresh()->getRawOriginal();
        $foreignLesson = $occupant->fresh()->getRawOriginal();
        $reason = ['reason' => '撤銷指定減堂'];
        $courseList = "/api/v1/student-classes?course_id={$course->ID}";
        $day = substr((string) $lesson->SessionDate, 0, 10);
        $this->withToken($token)->getJson($courseList)->assertOk()
            ->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.has_selected_lesson_amendment', true);
        $this->withToken($partnerToken)->getJson("$courseList&branch_id=3&start=$day&end=$day")->assertOk()
            ->assertJsonPath('data.0.ID', $course->ID)->assertJsonPath('data.0.has_selected_lesson_amendment', false);
        $this->withToken($partnerToken)->postJson("$url/revert/preview")->assertForbidden();
        $this->withToken($partnerToken)->postJson("$url/revert", $reason)->assertForbidden();
        $this->withToken($token)->postJson("$url/revert", $reason)->assertConflict()
            ->assertExactJson(['message' => '原時段已被其他堂次占用，無法撤銷調整，請先處理衝突時段。']);
        $session = "/api/v1/class-sessions/{$lesson->id}";
        $audit = ScheduleAuditLog::query()->where('session_id', $lesson->id)->latest('id')->firstOrFail();
        $this->withToken($token)->getJson("$session/recovery")->assertOk()->assertJsonPath('available', false);
        $this->withToken($token)->postJson("$session/restore", $reason + ['expected_audit_id' => $audit->id])->assertConflict()
            ->assertJsonPath('code', 'contract_amendment_requires_revert');
        $this->withToken($token)->patchJson($session, ['status' => 'scheduled'])->assertConflict()
            ->assertJsonPath('code', 'contract_amendment_requires_revert');
        $this->assertSame($reducedContract, $course->fresh()->getRawOriginal());
        $this->assertSame($cancelledLesson, $lesson->fresh()->getRawOriginal());
        $this->assertSame($cancelledSchedule, $schedule->fresh()->getRawOriginal());
        $this->assertSame($foreignLesson, $occupant->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('security_audit_events', ['event_type' => 'student_class.contract_amendment_reverted']);

        // Free the room, then reserve the occurrence's cover teacher in a different room.
        $otherCourse->update(['room_id' => null, 'TeacherID' => $cover->id]);
        $this->withToken($token)->postJson("$url/revert", $reason)->assertConflict();
        $this->assertSame($cancelledSchedule, $schedule->fresh()->getRawOriginal());
        $this->assertSame($reducedContract, $course->fresh()->getRawOriginal());
        $otherCourse->update(['room_id' => $room]);
        $occupant->update(['StartTime' => '17:00', 'EndTime' => '19:00']);
        $this->withToken($token)->postJson("$url/revert", $reason)->assertOk();
        $this->assertSame('scheduled', $lesson->fresh()->Status);
        $this->assertSame('scheduled', $schedule->fresh()->status);
        $this->withToken($token)->getJson($courseList)->assertOk()->assertJsonPath('data.0.has_selected_lesson_amendment', false);
        $course->refresh();
        $this->assertSame([8, 8, 8800, 960, 960], array_map('intval', [
            $course->SessionCount, $course->RemainingSessions, $course->Charge, $course->PurchasedMinutes, $course->RemainingMinutes,
        ]));
    }

    public function test_revert_is_forbidden_for_teacher_role(): void
    {
        $user = User::create(['LoginName' => 't-' . uniqid() . '@example.com', 'Name' => '老師', 'PSW' => 'secret', 'type' => 'T', 'phone' => '0900000001', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $course = $this->course($this->student()->id);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment/revert", ['reason' => 'x'])->assertStatus(403);
    }

    public function test_transfer_route_remains_target_required_and_separate(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);
        $session = $this->createClassSession($course->ID, '2026-09-01', 'attended');
        $this->withToken($token)->postJson(
            "/api/v1/student-classes/{$course->ID}/transfer-sessions",
            ['session_ids' => [$session->id]]
        )->assertStatus(422);
        $this->assertSame($course->ID, (int) ClassSession::find($session->id)->StudentClassID);
    }

    public function test_selected_lesson_reduces_only_the_selected_occurrence_even_with_unscheduled_credit(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $keep = $this->createClassSession($course->ID, now()->addDays(9)->toDateString(), 'scheduled');
        $targetSchedule = $this->scheduleFor($course, $target);
        $keepSchedule = $this->scheduleFor($course, $keep);
        $invoice = Invoice::create([
            'StudentID' => $course->StudentID, 'StudentClassID' => $course->ID,
            'IssueDate' => now()->toDateString(), 'TotalAmount' => 8800, 'PaidAmount' => 0, 'Status' => 'unpaid',
        ]);
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $input = ['class_session_id' => $target->id];
        $preview = $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertOk()
            ->assertJsonPath('original_session_count', 8)->assertJsonPath('new_session_count', 7)
            ->assertJsonPath('new_charge', 7700)->assertJsonCount(1, 'affected_future_scheduled')
            ->assertJsonPath('affected_future_scheduled.0.session_id', $target->id)
            ->assertJsonPath('affected_future_schedules.0.schedule_id', $targetSchedule->id);

        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame(8, (int) $course->fresh()->SessionCount);
        $input += ['preview_token' => $preview->json('preview_token'), 'reason' => '減少選取的一堂'];
        $this->withToken($token)->postJson("$url/lesson", $input)->assertOk()
            ->assertJsonPath('after.SessionCount', 7)->assertJsonPath('after.RemainingSessions', 7)
            ->assertJsonPath('cancelled_session_ids', [$target->id])->assertJsonPath('cancelled_schedule_ids', [$targetSchedule->id]);
        $this->assertSame('scheduled', $keep->fresh()->Status);
        $this->assertSame('scheduled', $keepSchedule->fresh()->status);
        $this->assertSame('cancelled', $target->fresh()->Status);
        $this->assertSame('cancelled', $targetSchedule->fresh()->status);
        $this->assertSame(8800, (int) $invoice->fresh()->TotalAmount);
        $this->withToken($token)->postJson("$url/lesson", $input)->assertStatus(409);

        $this->withToken($token)->postJson("$url/revert", ['reason' => '還原減堂'])->assertOk()
            ->assertJsonPath('after.SessionCount', 8)->assertJsonPath('after.Charge', 8800);
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame('scheduled', $targetSchedule->fresh()->status);
        $this->withToken($token)->postJson("$url/lesson", $input)->assertStatus(409);
    }

    public function test_selected_reduction_blocks_single_lesson_restore_until_contract_revert(): void
    {
        [$token, $actor] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $schedule = $this->scheduleFor($course, $target);
        $amendment = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $session = "/api/v1/class-sessions/{$target->id}";
        $this->applySelectedLesson($token, $amendment, $target);

        $audit = ScheduleAuditLog::query()->where('session_id', $target->id)->latest('id')->firstOrFail();
        $this->assertSame($actor, (int) $audit->operator_id);
        $restore = ['expected_audit_id' => $audit->id, 'reason' => '恢復原排課'];
        $this->withToken($token)->getJson("$session/recovery")->assertOk()->assertJsonPath('available', false)
            ->assertJsonMissingPath('audit_id');
        $this->withToken($token)->postJson("$session/restore", $restore)->assertConflict()
            ->assertJsonPath('code', 'contract_amendment_requires_revert');
        $this->withToken($token)->patchJson($session, ['status' => 'scheduled'])->assertConflict()
            ->assertJsonPath('code', 'contract_amendment_requires_revert');
        $this->withToken($token)->patchJson($session, ['status' => 'cancelled', 'note' => '改備註'])->assertConflict();
        $this->assertSame('cancelled', $target->fresh()->Status);
        $this->assertSame('cancelled', $schedule->fresh()->status);
        $decreased = $course->fresh();
        $this->assertSame([7, 7, 7700], [(int) $decreased->SessionCount, (int) $decreased->RemainingSessions, (int) $decreased->Charge]);
        $list = "/api/v1/student-classes?course_id={$course->ID}";
        $this->withToken($token)->getJson($list)->assertOk()
            ->assertJsonPath('data.0.status', 'active')->assertJsonPath('data.0.has_selected_lesson_amendment', true);

        $student->update(['CampusID' => 2]);
        $this->withToken($token)->getJson("$session/recovery")->assertForbidden();
        $this->withToken($token)->postJson("$session/restore", $restore)->assertForbidden();
        $this->withToken($token)->patchJson($session, ['status' => 'scheduled'])->assertForbidden();
        $student->update(['CampusID' => 1]);

        $this->withToken($token)->postJson("$amendment/revert", ['reason' => '撤銷減堂'])->assertOk()
            ->assertJsonPath('after.SessionCount', 8)->assertJsonPath('after.RemainingSessions', 8)->assertJsonPath('after.Charge', 8800);
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame('scheduled', $schedule->fresh()->status);
        $this->withToken($token)->getJson($list)->assertOk()->assertJsonPath('data.0.has_selected_lesson_amendment', false);

        // A genuine later cancellation of the same lesson is independently restorable.
        $this->withToken($token)->patchJson($session, ['status' => 'cancelled'])->assertOk();
        $recovery = $this->withToken($token)->getJson("$session/recovery")->assertOk()->assertJsonPath('available', true);
        $this->withToken($token)->postJson("$session/restore", ['expected_audit_id' => $recovery->json('audit_id'), 'reason' => '恢復普通取消'])->assertOk()
            ->assertJsonPath('session.status', 'scheduled');
        $this->withToken($token)->patchJson($session, ['status' => 'cancelled'])->assertOk();
        $this->withToken($token)->patchJson($session, ['status' => 'scheduled'])->assertOk()
            ->assertJsonPath('session.status', 'scheduled');
    }

    public function test_selected_cancellation_uses_snapshot_and_audit_provenance(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id);
        $first = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $first->update(['Note' => '保留舊備註 [暫停取消]']);
        $second = $this->createClassSession($course->ID, now()->addDays(9)->toDateString(), 'scheduled');
        $amendment = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $waiting = $this->withToken($token)->postJson("$amendment/lesson/preview", ['class_session_id' => $second->id])
            ->assertOk()->json('preview_token');
        $this->applySelectedLesson($token, $amendment, $first);
        $this->withToken($token)->postJson("$amendment/lesson", [
            'class_session_id' => $second->id, 'preview_token' => $waiting, 'reason' => '另一份預覽',
        ])->assertConflict();
        $this->assertSame('scheduled', $second->fresh()->Status);
        $firstAudit = ScheduleAuditLog::query()->where('session_id', $first->id)->latest('id')->firstOrFail();
        $this->assertSame(ScheduleAuditLog::SOURCE_CONTRACT_LESSON_REDUCTION, $firstAudit->new_data['source']);

        // Snapshots predate audit provenance. A named cancellation without the source is still protected.
        $firstAudit->update(['new_data' => array_diff_key($firstAudit->new_data, ['source' => true])]);
        $firstSession = "/api/v1/class-sessions/{$first->id}";
        $this->withToken($token)->patchJson($firstSession, ['status' => 'scheduled'])->assertConflict();
        $firstAudit->update(['new_data' => $firstAudit->new_data + ['source' => ScheduleAuditLog::SOURCE_CONTRACT_LESSON_REDUCTION]]);

        $this->applySelectedLesson($token, $amendment, $second);
        $this->withToken($token)->postJson("$amendment/revert", ['reason' => '撤銷第二次減堂'])->assertOk();
        $this->withToken($token)->postJson("$amendment/revert/preview")->assertConflict();
        $pause = "/api/v1/student-classes/{$course->ID}/pause";
        $this->withToken($token)->postJson($pause, ['action' => 'pause'])->assertOk();
        $this->withToken($token)->postJson($pause, ['action' => 'resume'])->assertOk()->assertJsonPath('restored_count', 1);
        $this->withToken($token)->getJson("$firstSession/recovery")->assertOk()->assertJsonPath('available', false);
        $this->withToken($token)->patchJson($firstSession, ['status' => 'scheduled'])->assertConflict();
        $this->withToken($token)->postJson("$firstSession/restore", ['expected_audit_id' => $firstAudit->id, 'reason' => '恢復原排課'])
            ->assertConflict()->assertJsonPath('code', 'contract_amendment_requires_revert');
        $this->assertSame('cancelled', $first->fresh()->Status);
        $this->assertSame('scheduled', $second->fresh()->Status);
        $this->assertSame(7, (int) $course->fresh()->SessionCount);
    }

    public function test_stale_scheduled_edit_cannot_change_a_just_reduced_lesson(): void
    {
        [$token, $actor] = $this->director();
        $course = $this->course($this->student()->id);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $amendment = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $preview = $this->withToken($token)->postJson("$amendment/lesson/preview", ['class_session_id' => $target->id])
            ->assertOk()->json('preview_token');
        $applied = false;
        ClassSession::retrieved(static function (ClassSession $session) use ($course, $target, $actor, $preview, &$applied): void {
            if (!$applied && $session->id === $target->id) {
                $applied = true;
                app(ContractAmendmentService::class)->executeLesson($course, $target->id, $preview, $actor, '減堂', [1]);
            }
        });

        $this->withToken($token)->patchJson("/api/v1/class-sessions/{$target->id}", ['status' => 'scheduled', 'note' => '過期備註'])
            ->assertConflict();
        $this->assertTrue($applied);
        $this->withToken($token)->postJson("$amendment/revert", ['reason' => '撤銷減堂'])->assertOk()
            ->assertJsonPath('after.SessionCount', 8);
        $this->assertSame('scheduled', $target->fresh()->Status);
    }

    public function test_resuming_a_paused_course_keeps_the_reduced_lesson_cancelled_even_with_an_old_pause_tag(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, [
            'UsedSessions' => 1, 'RemainingSessions' => 7, 'EndDate' => now()->addDays(30)->toDateString(),
        ]);
        $endDate = $course->fresh()->EndDate;
        $held = $this->createClassSession($course->ID, now()->subDays(2)->toDateString(), 'attended');
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $held->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        $reduced = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $reduced->update(['Note' => '保留舊備註 [暫停取消]']);
        $calendar = $this->scheduleFor($course, $reduced);
        $ordinary = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), 'scheduled');
        $url = "/api/v1/student-classes/{$course->ID}";
        $this->applySelectedLesson($token, "$url/contract-amendment", $reduced);
        $this->withToken($token)->postJson("$url/pause", ['action' => 'pause'])->assertOk();
        $this->assertSame('cancelled', $ordinary->fresh()->Status);
        $this->withToken($token)->patchJson("/api/v1/class-sessions/{$ordinary->id}", [
            'status' => 'cancelled', 'start_time' => '17:00', 'end_time' => '19:00',
        ])->assertOk();
        // Pause before the lesson starts. A pause recorded after it starts is restored for attendance.
        $ended = $this->travelTo(now()->subDays(2), function () use ($course) {
            $lesson = $this->createClassSession($course->ID, now()->addDay()->toDateString(), 'cancelled');
            $lesson->update(['Note' => '[暫停取消]']);

            return $lesson;
        });
        $this->assertFalse($ended->fresh()->pausedAfterItStarted());
        $resumed = $this->withToken($token)->postJson("$url/pause", ['action' => 'resume'])->assertOk();

        $this->assertSame('cancelled', $ended->fresh()->Status);
        $this->assertSame('cancelled', $reduced->fresh()->Status);
        $this->assertSame('cancelled', $calendar->fresh()->status);
        $resumed->assertJsonPath('restored_count', 1);
        $this->assertSame('scheduled', $ordinary->fresh()->Status);
        $this->assertSame('17:00', substr($ordinary->fresh()->StartTime, 0, 5));
        $this->assertSame('attended', $held->fresh()->Status);
        $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $course->ID)->count());
        $this->assertSame(4, ClassSession::where('StudentClassID', $course->ID)->count());
        $current = $course->fresh();
        $this->assertSame($endDate, $current->EndDate);
        $this->assertSame([7, 6, 1, 7700], array_map('intval', [
            $current->SessionCount, $current->RemainingSessions, $current->UsedSessions, $current->Charge,
        ]));
        $this->withToken($token)->postJson("$url/contract-amendment/revert", ['reason' => '撤銷減堂'])->assertOk()
            ->assertJsonPath('after.SessionCount', 8);
    }

    public function test_selected_reduction_keeps_pending_leave_reservations_in_the_remaining_count(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
        $selected = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $firstPending = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), 'leave_requested');
        $secondPending = $this->createClassSession($course->ID, now()->addDays(4)->toDateString(), 'leave_requested');
        $pendingCalendar = $this->scheduleFor($course, $firstPending);
        $amendment = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $url = "$amendment/lesson";
        $input = ['class_session_id' => $selected->id];

        $this->withToken($token)->postJson("$url/preview", $input)->assertUnprocessable()
            ->assertJsonValidationErrors('class_session_id');
        $this->withToken($token)->postJson("$url/preview", ['class_session_id' => $firstPending->id])->assertUnprocessable();

        $secondPending->update(['Status' => 'leave']);
        $preview = $this->withToken($token)->postJson("$url/preview", $input)->assertOk()
            ->assertJsonPath('new_remaining_sessions', 1);
        $secondPending->update(['Status' => 'leave_requested']);
        $this->withToken($token)->postJson($url, $input + ['preview_token' => $preview->json('preview_token'), 'reason' => '減堂'])
            ->assertConflict();
        $this->assertSame('scheduled', $selected->fresh()->Status);
        $this->assertSame('leave_requested', $firstPending->fresh()->Status);
        $this->assertSame('leave_requested', $secondPending->fresh()->Status);
        $this->assertSame([2, 2, 2200], array_values(array_map('intval', $course->fresh()->only(['SessionCount', 'RemainingSessions', 'Charge']))));

        $secondPending->update(['Status' => 'leave']);
        $this->applySelectedLesson($token, $amendment, $selected);
        $this->assertSame('cancelled', $selected->fresh()->Status);
        $this->assertSame('leave_requested', $firstPending->fresh()->Status);
        $this->assertSame('leave', $secondPending->fresh()->Status);
        $this->assertSame('scheduled', $pendingCalendar->fresh()->status);
        $this->withToken($token)->postJson("$amendment/revert/preview")->assertOk()->assertJsonPath('unscheduled_remaining_sessions', 0);
        $this->withToken($token)->postJson("$amendment/revert", ['reason' => '撤銷減堂'])->assertOk()
            ->assertJsonPath('unscheduled_remaining_sessions', 0);
    }

    public function test_selected_reduction_reserves_unmarked_history_without_recounting_debits(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 3, 'RemainingSessions' => 3, 'Charge' => 3300]);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $pending = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), 'leave_requested');
        $calendar = $this->scheduleOnly($course, now()->addDays(4)->toDateString());
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $input = ['class_session_id' => $target->id];
        $initial = $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertOk();
        $past = $this->createClassSession($course->ID, now()->subDay()->toDateString(), 'scheduled');
        $preview = $this->withToken($token)->postJson("$url/lesson/preview", $input);
        $execution = $this->withToken($token)->postJson("$url/lesson", $input + [
            'preview_token' => $initial->json('preview_token'), 'reason' => '減堂',
        ]);
        $this->assertSame([422, 409], [$preview->status(), $execution->status()]);
        $preview->assertJsonValidationErrors('class_session_id');
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame(3, (int) $course->fresh()->RemainingSessions);

        // The scheduled history row has already used a lesson once it has a debit.
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $past->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        $course->update(['SessionCount' => 4, 'UsedSessions' => 1, 'RemainingSessions' => 3, 'Charge' => 4400]);
        $this->applySelectedLesson($token, $url, $target);
        $this->assertSame('scheduled', $past->fresh()->Status);
        $this->assertSame('leave_requested', $pending->fresh()->Status);
        $this->assertSame('scheduled', $calendar->fresh()->status);
        $this->assertSame('cancelled', $target->fresh()->Status);
        $updated = $course->fresh();
        $this->assertSame([3, 1, 2, 3300], array_map('intval', [
            $updated->SessionCount, $updated->UsedSessions, $updated->RemainingSessions, $updated->Charge,
        ]));
    }

    public static function selectedFinalLessonEndDateChanges(): array
    {
        return ['unchanged' => [false], 'same day with different time' => [true]];
    }

    #[DataProvider('selectedFinalLessonEndDateChanges')]
    public function test_selected_final_lesson_revert_checks_the_full_end_datetime(bool $changeEndDate): void
    {
        [$token] = $this->director();
        $originalEnd = now()->addMonth()->setTime(18, 30)->toDateTimeString();
        $course = $this->course($this->student()->id, ['SessionCount' => 2, 'UsedSessions' => 1,
            'RemainingSessions' => 1, 'Charge' => 2200, 'EndDate' => $originalEnd]);
        $this->createClassSession($course->ID, now()->subDay()->toDateString(), 'attended');
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $target);
        $closed = $course->fresh();
        $this->assertSame(1, (int) $closed->Stop);
        $this->assertSame(0, (int) $closed->RemainingSessions);
        $this->assertSame('cancelled', $target->fresh()->Status);
        if ($changeEndDate) {
            $closed->update(['EndDate' => Carbon::parse($closed->EndDate)->addSecond()->toDateTimeString()]);
        }

        $preview = $this->withToken($token)->postJson("$url/revert/preview");
        $execution = $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂']);
        if ($changeEndDate) {
            $preview->assertConflict();
            $execution->assertConflict();
            $this->assertSame('cancelled', $target->fresh()->Status);
            $this->assertSame(1, (int) $course->fresh()->Stop);
            return;
        }

        $this->assertSame([200, 200], [$preview->status(), $execution->status()]);
        $restored = $course->fresh();
        $this->assertSame(0, (int) $restored->Stop);
        $this->assertSame(1, (int) $restored->RemainingSessions);
        $this->assertSame($originalEnd, $restored->EndDate);
        $this->assertSame('scheduled', $target->fresh()->Status);
    }

    public static function prematurelyHeldStatuses(): array
    {
        return [['attended'], ['completed'], ['late']];
    }

    #[DataProvider('prematurelyHeldStatuses')]
    public function test_selected_reduction_reserves_future_held_lessons(string $status): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $held = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), $status);
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $target);
        $this->withToken($token)->postJson("$url/revert/preview")->assertOk()->assertJsonPath('unscheduled_remaining_sessions', 0);
        $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk()->assertJsonPath('unscheduled_remaining_sessions', 0);

        $input = ['class_session_id' => $target->id];
        $extra = $this->scheduleOnly($course, now()->addDays(4)->toDateString());
        $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable()->assertJsonValidationErrors('class_session_id');
        $extra->update(['status' => 'cancelled']);

        // The future mirror, an earlier absence and a posted past lesson add no reservations.
        $this->scheduleFor($course, $held);
        $this->createClassSession($course->ID, now()->subDay()->toDateString(), 'absent');
        $posted = $this->createClassSession($course->ID, now()->subDays(2)->toDateString(), $status);
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $posted->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
        $course->update(['SessionCount' => 3, 'UsedSessions' => 1, 'RemainingSessions' => 2, 'Charge' => 3300]);
        // The manual increase left the restored two-lesson minute balance stale.
        $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable()->assertJsonValidationErrors('class_session_id');
        \App\Services\SessionDeductionService::recomputeCounters((int) $course->ID);
        $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertOk();
    }

    public static function selectedRevertCalendarTiming(): array
    {
        return ['before reduction' => [true, 2], 'after reduction' => [false, 2], 'with spare capacity' => [true, 3]];
    }

    #[DataProvider('selectedRevertCalendarTiming')]
    public function test_selected_revert_counts_a_future_calendar_only_lesson_once(bool $calendarBeforeReduction, int $count): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => $count, 'RemainingSessions' => $count, 'Charge' => 1100 * $count]);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $mirror = $this->scheduleFor($course, $target);
        $day = now()->addDays(3)->toDateString();
        $calendar = $calendarBeforeReduction ? $this->scheduleOnly($course, $day) : null;
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $target);
        $calendar ??= $this->scheduleOnly($course, $day);

        $preview = $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
        $result = $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk();
        $expected = $count - 2;
        $this->assertSame([$expected, $expected], [$preview->json('unscheduled_remaining_sessions'), $result->json('unscheduled_remaining_sessions')]);
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame('scheduled', $mirror->fresh()->status);
        $this->assertSame('scheduled', $calendar->fresh()->status);
    }

    public function test_selected_revert_retains_an_unmarked_lesson_across_midnight(): void
    {
        $morning = now()->setTime(10, 0);
        $this->travelTo($morning, function () use ($morning): void {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
            $target = $this->createClassSession($course->ID, $morning->toDateString(), 'scheduled');
            $mirror = $this->scheduleFor($course, $target);
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->applySelectedLesson($token, $url, $target);

            $this->travelTo($morning->copy()->addDay()->setTime(0, 5));
            $preview = $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
            $result = $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk();
            $this->assertSame([1, 1], [$preview->json('unscheduled_remaining_sessions'), $result->json('unscheduled_remaining_sessions')]);
            $this->assertSame('scheduled', $target->fresh()->Status);
            $this->assertSame('scheduled', $mirror->fresh()->status);
        });
    }

    public function test_selected_reduction_keeps_pending_leave_across_midnight_until_approval(): void
    {
        $morning = now()->setTime(10, 0);
        $this->travelTo($morning, function () use ($morning): void {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
            $pending = $this->createClassSession($course->ID, $morning->toDateString(), 'leave_requested');
            $target = $this->createClassSession($course->ID, $morning->copy()->addDays(2)->toDateString(), 'scheduled');
            $calendar = $this->scheduleOnly($course, $morning->copy()->addDays(3)->toDateString());
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $input = ['class_session_id' => $target->id];

            $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable();
            $this->travelTo($morning->copy()->addDay()->setTime(0, 5));
            $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable();
            $this->assertSame('scheduled', $target->fresh()->Status);

            $pending->update(['Status' => 'leave']);
            $this->applySelectedLesson($token, $url, $target);
            $this->assertSame('leave', $pending->fresh()->Status);
            $this->assertSame('scheduled', $calendar->fresh()->status);
            $this->assertSame(1, (int) $course->fresh()->RemainingSessions);
        });
    }

    public function test_selected_revert_preserves_pending_leave_coverage_across_midnight(): void
    {
        $morning = now()->setTime(10, 0);
        $this->travelTo($morning, function () use ($morning): void {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 3, 'RemainingSessions' => 3, 'Charge' => 3300]);
            $pending = $this->createClassSession($course->ID, $morning->toDateString(), 'leave_requested');
            $target = $this->createClassSession($course->ID, $morning->copy()->addDays(2)->toDateString(), 'scheduled');
            $this->scheduleOnly($course, $morning->copy()->addDays(3)->toDateString());
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->applySelectedLesson($token, $url, $target);

            $this->travelTo($morning->copy()->addDay()->setTime(0, 5));
            $preview = $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
            $result = $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk();
            $this->assertSame([0, 0], [$preview->json('unscheduled_remaining_sessions'), $result->json('unscheduled_remaining_sessions')]);
            $this->assertSame('leave_requested', $pending->fresh()->Status);
        });
    }

    public function test_unmarked_reschedule_still_reserves_one_place_after_midnight(): void
    {
        $evening = now()->setTime(23, 55);
        $this->travelTo($evening, function () use ($evening): void {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
            $moved = $this->createClassSession($course->ID, $evening->toDateString(), 'rescheduled');
            $target = $this->createClassSession($course->ID, $evening->copy()->addDays(2)->toDateString(), 'scheduled');
            $other = $this->scheduleOnly($course, $evening->copy()->addDays(3)->toDateString());
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $input = ['class_session_id' => $target->id];
            $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable();
            $this->travelTo($evening->copy()->addDay()->setTime(0, 5));
            $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertUnprocessable();
            $other->update(['status' => 'cancelled']);
            $this->applySelectedLesson($token, $url, $target);
            $this->withToken($token)->postJson("$url/revert/preview")->assertOk()->assertJsonPath('unscheduled_remaining_sessions', 0);
            $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk()->assertJsonPath('unscheduled_remaining_sessions', 0);
            $this->assertSame('rescheduled', $moved->fresh()->Status);
        });
    }

    public static function debitedStatusToday(): array
    {
        return ['scheduled' => ['scheduled'], 'rescheduled' => ['rescheduled'], 'attended' => ['attended'], 'absent' => ['absent']];
    }

    #[DataProvider('debitedStatusToday')]
    public function test_selected_reduction_and_revert_do_not_reserve_a_lesson_debited_today(string $status): void
    {
        $evening = now()->setTime(20, 0);
        $this->travelTo($evening, function () use ($evening, $status): void {
            [$token] = $this->director();
            $course = $this->course($this->student()->id, ['SessionCount' => 3, 'UsedSessions' => 1, 'RemainingSessions' => 2, 'Charge' => 3300]);
            $debited = $this->createClassSession($course->ID, $evening->toDateString(), $status);
            SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $debited->id,
                'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 120]);
            $mirror = $this->scheduleFor($course, $debited);
            $target = $this->createClassSession($course->ID, $evening->copy()->addDays(2)->toDateString(), 'scheduled');
            $calendar = $this->scheduleOnly($course, $evening->copy()->addDays(3)->toDateString());
            $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
            $this->applySelectedLesson($token, $url, $target);

            $calendar->update(['status' => 'cancelled']);
            $today = $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
            $this->travelTo($evening->copy()->addDay()->setTime(0, 5));
            $tomorrow = $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
            $result = $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk();
            $this->assertSame([1, 1, 1], [
                $today->json('unscheduled_remaining_sessions'), $tomorrow->json('unscheduled_remaining_sessions'),
                $result->json('unscheduled_remaining_sessions'),
            ]);
            $this->assertSame(1, (int) $course->fresh()->UsedSessions);
            $this->assertSame('scheduled', $mirror->fresh()->status);
        });
    }

    public function test_selected_reduction_releases_the_calendar_mirror_of_approved_leave(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2200]);
        $leave = $this->createClassSession($course->ID, now()->addDay()->toDateString(), 'leave_requested');
        $mirror = $this->scheduleFor($course, $leave);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $this->scheduleOnly($course, now()->addDays(3)->toDateString());
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->withToken($token)->postJson("$url/lesson/preview", ['class_session_id' => $target->id])->assertUnprocessable();

        CourseLeaveCascadeService::markSessionLeaveOnly($leave, 'parent-leave-approved');
        $this->applySelectedLesson($token, $url, $target);
        $this->assertSame('leave', $leave->fresh()->Status);
        $this->assertSame('scheduled', $mirror->fresh()->status);
    }

    public function test_selected_lesson_refuses_stale_calendar_and_wrong_target_without_writing(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $other = $this->createClassSession($course->ID, now()->addDays(9)->toDateString(), 'scheduled');
        $targetSchedule = $this->scheduleFor($course, $target);
        $schedule = $this->scheduleFor($course, $other);
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment/lesson";
        $preview = $this->withToken($token)->postJson("$url/preview", ['class_session_id' => $target->id])->assertOk();
        $input = ['preview_token' => $preview->json('preview_token'), 'reason' => '減少選取的一堂'];
        $this->withToken($token)->postJson($url, $input + ['class_session_id' => $other->id])->assertStatus(409);

        $schedule->update(['teacher_id' => 100]);
        $this->withToken($token)->postJson($url, $input + ['class_session_id' => $target->id])->assertStatus(409);
        $targetSchedule->update(['end_time' => '16:30']);
        $this->withToken($token)->postJson("$url/preview", ['class_session_id' => $target->id])->assertStatus(422);
        $this->assertSame(8, (int) $course->fresh()->SessionCount);
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame('scheduled', $other->fresh()->Status);
    }

    public function test_selected_lesson_refuses_special_price_and_invalidates_prior_uniform_preview(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 2, 'RemainingSessions' => 2, 'Charge' => 2000, 'Rate' => 1000]);
        $lesson = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment/lesson";
        $input = ['class_session_id' => $lesson->id];
        $preview = $this->withToken($token)->postJson("$url/preview", $input)->assertOk();

        $lesson->forceFill(['session_charge' => 500])->save();
        $course->update(['Charge' => 1500]);
        $this->withToken($token)->postJson("$url/preview", $input)->assertStatus(422)->assertJsonValidationErrors('class_session_id');
        $this->withToken($token)->postJson($url, $input + ['preview_token' => $preview->json('preview_token'), 'reason' => '減堂'])->assertStatus(409);
        $this->assertSame(1500, (int) $course->fresh()->Charge);
        $this->assertSame(2, (int) $course->fresh()->SessionCount);
        $this->assertSame('scheduled', $lesson->fresh()->Status);
    }

    public function test_selected_revert_refuses_moved_lesson_and_missing_calendar_as_a_unit(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);
        $other = $this->course($student->id);
        $lesson = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $schedule = $this->scheduleFor($course, $lesson);
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $lesson);

        ClassSession::whereKey($lesson->id)->toBase()->update(['StudentClassID' => $other->ID]);
        $this->withToken($token)->postJson("$url/revert/preview")->assertStatus(409);
        $this->withToken($token)->postJson("$url/revert", ['reason' => '還原'])->assertStatus(409);
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame('cancelled', $schedule->fresh()->status);
        $this->assertSame(7, (int) $course->fresh()->SessionCount);
        $this->assertSame(8, (int) $other->fresh()->SessionCount);

        ClassSession::whereKey($lesson->id)->toBase()->update(['StudentClassID' => $course->ID]);
        $schedule->delete();
        $this->withToken($token)->postJson("$url/revert", ['reason' => '還原'])->assertStatus(409);
        $this->assertSame('cancelled', $lesson->fresh()->Status);
        $this->assertSame(7, (int) $course->fresh()->SessionCount);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function test_unrelated_cancellation_after_a_reduction_does_not_block_legacy_revert(int $used): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 3, 'UsedSessions' => $used, 'RemainingSessions' => 3 - $used,
            'scheduling_policy' => 'manual_occurrence', 'Charge' => 3300, 'SessionDuration' => 60,
            'PurchasedMinutes' => null, 'RemainingMinutes' => null]);
        if ($used) {
            $past = $this->createClassSession($course->ID, now()->subDays(2)->toDateString(), 'attended', '16:00');
            SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $past->id,
                'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 60]);
        }
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled', '16:00');
        $other = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), 'scheduled', '16:00');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $input = ['class_session_id' => $target->id];
        $preview = $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertOk();
        $this->assertSame([null, null], [$course->refresh()->PurchasedMinutes, $course->RemainingMinutes]);
        $this->withToken($token)->postJson("$url/lesson", $input + ['preview_token' => $preview->json('preview_token'), 'reason' => '減堂'])->assertOk();
        $this->assertSame([120, 120 - 60 * $used], [$course->refresh()->PurchasedMinutes, $course->RemainingMinutes]);
        $this->withToken($token)->patchJson("/api/v1/class-sessions/{$other->id}", ['status' => 'cancelled'])->assertOk();
        $course->refresh();
        $this->assertSame([120, 120 - 60 * $used], [(int) $course->PurchasedMinutes, (int) $course->RemainingMinutes]);

        $this->withToken($token)->postJson("$url/revert/preview")->assertOk();
        $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertOk();
        $course->refresh();
        $this->assertSame([180, 180 - 60 * $used, 3, 3300], [(int) $course->PurchasedMinutes, (int) $course->RemainingMinutes,
            (int) $course->SessionCount, (int) $course->Charge]);
        $this->assertSame('scheduled', $target->fresh()->Status);
        $this->assertSame('cancelled', $other->fresh()->Status);
    }

    #[TestWith(['PurchasedMinutes', 121])]
    #[TestWith(['RemainingMinutes', 119])]
    #[TestWith(['PurchasedMinutes', null])]
    #[TestWith(['RemainingMinutes', null])]
    public function test_reverting_a_legacy_reduction_never_overwrites_edited_minutes(string $column, ?int $edited): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 3, 'RemainingSessions' => 3,
            'Charge' => 3300, 'SessionDuration' => 60, 'PurchasedMinutes' => null, 'RemainingMinutes' => null]);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled', '16:00');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $target);
        $course->refresh()->update([$column => $edited]);
        $this->withToken($token)->postJson("$url/revert/preview")->assertConflict();
        $this->withToken($token)->postJson("$url/revert", ['reason' => '撤銷減堂'])->assertConflict();
        $this->assertSame($edited, $course->refresh()->getAttribute($column));
        $this->assertSame(2, (int) $course->SessionCount);
        $this->assertSame('cancelled', $target->fresh()->Status);
    }

    #[TestWith([180, null, 60])]
    #[TestWith([null, 120, 60])]
    #[TestWith([null, null, 40])]
    public function test_selected_lesson_does_not_guess_incomplete_or_fractional_minutes(?int $purchased, ?int $remaining, int $debit): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 3, 'RemainingSessions' => 2, 'UsedSessions' => 1,
            'Charge' => 3300, 'SessionDuration' => 60, 'PurchasedMinutes' => $purchased, 'RemainingMinutes' => $remaining]);
        $past = $this->createClassSession($course->ID, now()->subDays(2)->toDateString(), 'attended', '16:00');
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $past->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => $debit]);
        $target = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled', '16:00');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment/lesson/preview";
        $this->withToken($token)->postJson($url, ['class_session_id' => $target->id])
            ->assertUnprocessable()->assertJsonValidationErrors('class_session_id');
        $course->refresh();
        $this->assertSame([$purchased, $remaining], [$course->PurchasedMinutes, $course->RemainingMinutes]);
        $this->assertSame('scheduled', $target->fresh()->Status);
    }

    public function test_selected_lesson_adjusts_purchase_and_remaining_minutes_without_erasing_partial_usage(): void
    {
        [$token] = $this->director();
        $course = $this->course($this->student()->id, ['SessionCount' => 3, 'RemainingSessions' => 2, 'UsedSessions' => 1,
            'Charge' => 3300, 'SessionDuration' => 60, 'PurchasedMinutes' => 180, 'RemainingMinutes' => 140]);
        $attended = $this->createClassSession($course->ID, now()->subDays(2)->toDateString(), 'attended');
        SessionDeductionLedger::create(['student_class_id' => $course->ID, 'class_session_id' => $attended->id,
            'event_type' => 'deduct', 'source' => 'attendance', 'minutes' => 40]);
        $lesson = $this->createClassSession($course->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment";
        $this->applySelectedLesson($token, $url, $lesson);
        $course->refresh();
        $this->assertSame([120, 80, 1], [(int) $course->PurchasedMinutes, (int) $course->RemainingMinutes, (int) $course->RemainingSessions]);

        $this->withToken($token)->postJson("$url/revert", ['reason' => '還原'])->assertOk();
        $course->refresh();
        $this->assertSame([180, 140, 2], [(int) $course->PurchasedMinutes, (int) $course->RemainingMinutes, (int) $course->RemainingSessions]);
        $this->assertSame(1, SessionDeductionLedger::where('student_class_id', $course->ID)->count());
    }

    private function applySelectedLesson(string $token, string $url, ClassSession $lesson): void
    {
        $input = ['class_session_id' => $lesson->id];
        $preview = $this->withToken($token)->postJson("$url/lesson/preview", $input)->assertOk();
        $this->withToken($token)->postJson("$url/lesson", $input + ['preview_token' => $preview->json('preview_token'), 'reason' => '減堂'])->assertOk();
    }

    public function test_selected_lesson_requires_unstarted_own_course_and_authorized_campus(): void
    {
        [$token] = $this->director();
        $student = $this->student();
        $course = $this->course($student->id);
        $otherCourse = $this->course($student->id, ['SubjectID' => 2]);
        $foreignLesson = $this->createClassSession($otherCourse->ID, now()->addDays(2)->toDateString(), 'scheduled');
        $markedLesson = $this->createClassSession($course->ID, now()->addDays(3)->toDateString(), 'attended');
        $future = $this->createClassSession($course->ID, now()->addDays(9)->toDateString(), 'scheduled');
        $url = "/api/v1/student-classes/{$course->ID}/contract-amendment/lesson/preview";
        $this->withToken($token)->postJson($url, ['class_session_id' => $foreignLesson->id])->assertStatus(422);
        $this->withToken($token)->postJson($url, ['class_session_id' => $markedLesson->id])->assertStatus(422);
        $lessonStartingNow = $this->createClassSession($course->ID, now()->toDateString(), 'scheduled');
        $this->travelTo(now()->setTime(15, 0), function () use ($token, $url, $lessonStartingNow): void {
            $this->withToken($token)->postJson($url, ['class_session_id' => $lessonStartingNow->id])->assertStatus(422)
                ->assertJsonValidationErrors('class_session_id');
        });
        $student->update(['CampusID' => 2]);
        $this->withToken($token)->postJson($url, ['class_session_id' => $future->id])->assertForbidden();
    }

    private function scheduleOnly(StudentClass $course, string $date): Schedule
    {
        return $this->scheduleFor($course, new ClassSession(['SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => '17:00']));
    }

    private function scheduleFor(StudentClass $course, ClassSession $session): Schedule
    {
        return Schedule::create([
            'student_id' => $course->StudentID, 'teacher_id' => 99, 'subject' => '數學',
            'day_of_week' => 4, 'start_time' => $session->StartTime, 'end_time' => $session->EndTime,
            'duration_hours' => 2, 'class_type' => 'one_on_one', 'status' => 'scheduled',
            'type' => 'normal', 'deduction' => 1, 'branch_id' => 1,
            'schedule_date' => $session->SessionDate, 'student_course_id' => $course->ID,
        ]);
    }

    private function director(): array
    {
        $user = User::create(['LoginName' => 'amend-' . uniqid() . '@example.com', 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return [$token, (int) $user->id];
    }

    private function student(): Student
    {
        return Student::create(['name' => '測試學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function course(int $studentId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge(['StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4, 'StartDate' => '2026-09-01', 'Charge' => 8800, 'Paid' => 0, 'Rate' => 1100, 'rate_unit' => 'session', 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'TotalHours' => 16, 'SessionDuration' => 120, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one', 'UsedSessions' => 0], $overrides));
    }

    private function createClassSession(int $courseId, string $date, string $status, string $end = '17:00'): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $courseId, 'SessionDate' => $date, 'StartTime' => '15:00', 'EndTime' => $end, 'Status' => $status]);
    }
}
