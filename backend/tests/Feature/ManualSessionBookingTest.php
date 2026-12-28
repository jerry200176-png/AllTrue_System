<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\PackageDeductionService;
use App\Services\SharedPackagePlanningService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualSessionBookingTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private Student $student;
    private StudentClass $course;

    protected function setUp(): void
    {
        parent::setUp();

        $teacher = User::create([
            'LoginName' => 'manual-teacher-' . uniqid() . '@example.com',
            'Name' => 'Manual teacher',
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '0900000000',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);

        $director = User::create([
            'LoginName' => 'manual-director-' . uniqid() . '@example.com',
            'Name' => 'Manual director',
            'PSW' => 'secret',
            'type' => 'D',
            'phone' => '0900000001',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $this->token, 'expires_at' => now()->addDay()]);

        $this->student = Student::create([
            'name' => 'Manual student', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $this->course = StudentClass::create([
            'StudentID' => $this->student->id,
            'TeacherID' => $teacher->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'ClassType' => 'one_on_one',
            'ScheduleMode' => 'count',
            'scheduling_policy' => 'manual_occurrence',
            'SessionCount' => 3,
            'RemainingSessions' => 3,
            'UsedSessions' => 0,
            'SessionDuration' => 60,
            'Rate' => 500,
            'TotalHours' => 3,
            'Charge' => 1500,
            'StartDate' => Carbon::today()->toDateString(),
            'EndDate' => Carbon::today()->addMonths(3)->toDateString(),
            'Stop' => 0,
            'by1' => 1,
            'MDate' => now(),
        ]);
    }

    private function headers(): array
    {
        return [
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
        ];
    }

    private function plannedSession(StudentClass $course, int $days, string $status = 'scheduled'): ClassSession
    {
        return ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => Carbon::today()->addDays($days)->toDateString(), 'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => $status]);
    }

    public function test_billing_director_can_book_a_partner_lesson_with_the_partner_teacher(): void
    {
        $this->course->forceFill(['teaching_campus_id' => 3])->save();
        UserCampus::where('UserID', $this->course->TeacherID)->where('CampusID', 1)->update(['CampusID' => 3]);
        $payload = ['session_date' => Carbon::today()->addWeek()->toDateString(), 'start_time' => '16:00'];
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";

        $this->withHeaders($this->headers())->postJson($url.'/check', $payload)
            ->assertOk()->assertJsonPath('can_add', true);
        $this->withHeaders($this->headers())->postJson($url, $payload)
            ->assertCreated()->assertJsonPath('created', true);
        $this->assertDatabaseHas('ClassSession', ['StudentClassID' => $this->course->ID, 'SessionDate' => $payload['session_date']]);
    }

    public function test_manual_booking_is_one_at_a_time_idempotent_and_does_not_deduct(): void
    {
        $date = Carbon::today()->addDays(7)->toDateString();
        $payload = ['session_date' => $date, 'start_time' => '16:00'];

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", $payload)
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('available_sessions', 3);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->assertDatabaseCount('ClassSession', 1);
        $this->assertSame(3, (int) $this->course->fresh()->RemainingSessions);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertOk()
            ->assertJsonPath('created', false);

        $this->assertDatabaseCount('ClassSession', 1);
    }

    /**
     * PRODUCT_LOOP_DOGFOOD_001 Phase 1a: calendar create reuses manual-sessions and must
     * not mutate StudentClass Charge / Paid (or invent Invoice rows).
     */
    public function test_manual_session_create_does_not_mutate_charge_paid_or_invoices(): void
    {
        $date = Carbon::today()->addDays(10)->toDateString();
        $payload = ['session_date' => $date, 'start_time' => '16:00'];
        $before = $this->course->fresh();
        $chargeBefore = (int) $before->Charge;
        $paidBefore = (int) ($before->Paid ?? 0);
        $invoiceCountBefore = \Illuminate\Support\Facades\DB::table('Invoice')->count();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertCreated();

        $after = $this->course->fresh();
        $this->assertSame($chargeBefore, (int) $after->Charge);
        $this->assertSame($paidBefore, (int) ($after->Paid ?? 0));
        $this->assertSame($invoiceCountBefore, \Illuminate\Support\Facades\DB::table('Invoice')->count());
    }

    public function test_future_reservations_consume_booking_capacity_but_not_remaining_balance(): void
    {
        foreach ([7, 14, 21] as $days) {
            ClassSession::create([
                'StudentClassID' => $this->course->ID,
                'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
                'StartTime' => '16:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'scheduled',
            ]);
        }

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(28)->toDateString(),
                'start_time' => '16:00',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('error_code', 'RESERVATION_LIMIT');
        $this->assertSame(3, (int) $this->course->fresh()->RemainingSessions);
    }

    public function test_shared_package_manual_booking_does_not_reserve_pool_for_future_plans(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => 1,
            'name' => '共用方案測試',
            'billing_mode' => 'count',
            'total_sessions' => 3,
            'remaining_sessions' => 3,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);

        $member = $this->course->replicate();
        $member->ID = null;
        $member->PackageID = $package->id;
        $member->scheduling_policy = 'manual_occurrence';
        $member->save();
        $this->course->PackageID = $package->id;
        $this->course->save();
        $firstDate = Carbon::today()->addDays(7)->toDateString();
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => $firstDate,
                'start_time' => '16:00',
            ])
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('remaining_sessions', 3)
            ->assertJsonPath('available_sessions', 3);
        foreach ([7, 14, 21] as $days) {
            ClassSession::create([
                'StudentClassID' => $member->ID,
                'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
                'StartTime' => '18:00:00',
                'EndTime' => '19:00:00',
                'Status' => 'scheduled',
            ]);
        }
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(21)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('can_add', false) // Founder 2026-12-04: past what the plan has left, renew first
            ->assertJsonPath('conflict_type', 'package_limit')
            ->assertJsonPath('remaining_sessions', 3)
            ->assertJsonPath('future_planned_sessions', 3)
            ->assertJsonPath('projected_future_planned_sessions', 4)
            ->assertJsonPath('overage_sessions', 1)
            ->assertJsonPath('renewal_warning', true);
        $this->assertSame(3, (int) $package->fresh()->remaining_sessions);
    }

    /** in-app #693: a weekly subject planned to the pool's last lesson; a hand-booked lesson swaps out the farthest one. */
    public function test_full_shared_pool_gives_up_its_farthest_weekly_lesson_for_a_hand_booked_one(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '週課排滿', 'billing_mode' => 'count',
            'total_sessions' => 3, 'remaining_sessions' => 3, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $weekly = $this->course->replicate();
        $weekly->ID = null;
        $weekly->forceFill(['PackageID' => $package->id, 'scheduling_policy' => 'auto_recurrence', 'week' => 1, 'time' => '18:00'])->save();
        $this->course->update(['PackageID' => $package->id]);
        [$near, $mid, $far] = array_map(fn (int $d) => $this->plannedSession($weekly, $d), [7, 14, 21]);
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $payload = ['session_date' => today()->addDays(8)->toDateString(), 'start_time' => '10:00'];

        $preview = $this->withHeaders($this->headers())->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('can_add', true)
            ->assertJsonPath('gives_up_session_ids', [$far->id]);
        $this->assertNotNull($far->fresh(), 'a check changes nothing');
        $this->postJson($url, $payload + ['expected_gives_up' => $preview->json('gives_up_slots')])
            ->assertSuccessful()->assertJsonPath('created', true);

        $this->assertNull($far->fresh());
        $this->assertNotNull($near->fresh());
        $this->assertNotNull($mid->fresh());
        $this->assertSame(1, ClassSession::where('StudentClassID', $this->course->ID)->where('Status', 'scheduled')->count());
        $this->assertSame(3, (int) $package->fresh()->remaining_sessions);
        // Nothing later than the new lesson is left to give up: back to "renew first".
        $this->postJson($url.'/check', ['session_date' => today()->addDays(30)->toDateString(), 'start_time' => '10:00'])
            ->assertUnprocessable()->assertJsonPath('conflict_type', 'package_limit');
    }

    public function test_manual_booking_on_weekly_member_is_never_given_up(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '週課含手動堂', 'billing_mode' => 'count',
            'total_sessions' => 4, 'remaining_sessions' => 4, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $weekly = $this->course->replicate();
        $weekly->ID = null;
        $weekly->forceFill(['PackageID' => $package->id, 'scheduling_policy' => 'auto_recurrence', 'week' => 1, 'time' => '18:00'])->save();
        $this->course->update(['PackageID' => $package->id]);
        [$near, $mid] = array_map(fn (int $d) => $this->plannedSession($weekly, $d), [7, 14]);
        $manualOnWeekly = ClassSession::create([
            'StudentClassID' => $weekly->ID,
            'SessionDate' => today()->addDays(28)->toDateString(),
            'StartTime' => '11:00:00',
            'EndTime' => '12:00:00',
            'Status' => 'scheduled',
            'Note' => '逐堂手動排課',
            'IsContractException' => 0,
        ]);
        // Calendar 補排 marks its lessons in the note (StudentClassController::addSession).
        $addedOnCalendar = ClassSession::create(['StudentClassID' => $weekly->ID, 'SessionDate' => today()->addDays(35)->toDateString(),
            'StartTime' => '18:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled', 'Note' => '系統加課', 'IsContractException' => 0]);
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $payload = ['session_date' => today()->addDays(8)->toDateString(), 'start_time' => '10:00'];

        $preview = $this->withHeaders($this->headers())->postJson($url.'/check', $payload)->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('gives_up_session_ids', [$mid->id]);
        $this->postJson($url, $payload + ['expected_gives_up' => $preview->json('gives_up_slots')])->assertCreated();

        $this->assertNotNull($manualOnWeekly->fresh(), 'a manually booked row on a weekly subject must never be deleted');
        $this->assertNotNull($addedOnCalendar->fresh(), 'a lesson a person placed on the calendar must never be deleted');
        $this->assertNotNull($near->fresh());
        $this->assertNull($mid->fresh());
    }

    public static function calendarEditNotes(): array
    {
        return [
            'short note' => ['更新教室備註'],
            'maximum length with distinct ends' => ['首' . str_repeat('課', 253) . '末'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('calendarEditNotes')]
    public function test_reentering_a_calendar_lesson_with_an_updated_note_keeps_it_out_of_pool_replacement(string $note): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => 'Calendar placement',
            'billing_mode' => 'count', 'total_sessions' => 3, 'remaining_sessions' => 3, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $calendarDate = today()->addWeeks(5);
        $weekly = $this->course->replicate();
        $weekly->ID = null;
        $weekly->forceFill([
            'PackageID' => $package->id, 'scheduling_policy' => 'auto_recurrence',
            'week' => $calendarDate->dayOfWeekIso, 'time' => '16:00',
        ])->save();
        $this->course->update(['PackageID' => $package->id]);

        $calendarUrl = "/api/v1/student-classes/{$weekly->ID}/add-session";
        $slot = ['session_date' => $calendarDate->toDateString(), 'start_time' => '16:00', 'duration_minutes' => 60];
        $calendarId = $this->withHeaders($this->headers())->postJson($calendarUrl, $slot)
            ->assertCreated()->json('class_session_id');
        $this->postJson($calendarUrl, $slot + ['note' => $note])
            ->assertCreated()->assertJsonPath('class_session_id', $calendarId);
        $calendarLesson = ClassSession::findOrFail($calendarId);
        $this->assertSame(0, (int) $calendarLesson->IsContractException);
        $this->assertSame($note, $calendarLesson->Note);

        $near = $this->plannedSession($weekly, 7);
        $replaceable = $this->plannedSession($weekly, 21);
        $manualUrl = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $requested = ['session_date' => today()->addDays(14)->toDateString(), 'start_time' => '10:00'];
        $preview = $this->postJson($manualUrl.'/check', $requested)->assertOk()->assertJsonPath('can_add', true);
        $this->assertSame([$replaceable->id], $preview->json('gives_up_session_ids'));
        $this->postJson($manualUrl, $requested + ['expected_gives_up' => $preview->json('gives_up_slots')])
            ->assertCreated()->assertJsonPath('created', true);

        $this->assertNotNull($calendarLesson->fresh());
        $this->assertNotNull($near->fresh());
        $this->assertNull($replaceable->fresh());
        $this->assertSame(3, (int) $package->fresh()->remaining_sessions);
        $this->assertSame(0, (int) $package->fresh()->used_sessions);
    }

    public function test_create_refuses_when_gives_up_target_changes_or_was_not_previewed(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '換課目標核對', 'billing_mode' => 'count',
            'total_sessions' => 3, 'remaining_sessions' => 3, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $weekly = $this->course->replicate();
        $weekly->ID = null;
        $weekly->forceFill(['PackageID' => $package->id, 'scheduling_policy' => 'auto_recurrence', 'week' => 1, 'time' => '18:00'])->save();
        $this->course->update(['PackageID' => $package->id]);
        [$near, $mid, $far] = array_map(fn (int $d) => $this->plannedSession($weekly, $d), [7, 14, 21]);
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $payload = ['session_date' => today()->addDays(8)->toDateString(), 'start_time' => '10:00'];

        // Case 1: Old client omits expected_gives_up -> refused with zero writes.
        $this->withHeaders($this->headers())->postJson($url, $payload)
            ->assertStatus(409)->assertJsonPath('conflict_type', 'gives_up_changed');
        $this->assertNotNull($far->fresh());
        $this->assertSame(0, ClassSession::where('StudentClassID', $this->course->ID)->count());

        // Case 2: Preview showed no swap ([]), but pool is full at submit time -> refused with zero writes.
        $this->postJson($url, $payload + ['expected_gives_up' => []])
            ->assertStatus(409)->assertJsonPath('conflict_type', 'gives_up_changed');
        $this->assertNotNull($far->fresh());
        $this->assertSame(0, ClassSession::where('StudentClassID', $this->course->ID)->count());

        // Case 3: Preview showed +21, then +21 changed to rescheduled before submit -> refused (does not silently delete +14).
        $preview = $this->postJson($url.'/check', $payload)->assertOk();
        $far->update(['Status' => 'rescheduled']);
        $this->postJson($url, $payload + ['expected_gives_up' => $preview->json('gives_up_slots')])
            ->assertStatus(409)->assertJsonPath('conflict_type', 'gives_up_changed');
        $this->assertNotNull($near->fresh());
        $this->assertNotNull($mid->fresh());
        $this->assertNotNull($far->fresh());
        $this->assertSame(0, ClassSession::where('StudentClassID', $this->course->ID)->count());

        // Case 4: a swap was shown, but room opened up before submit -> refused, so nobody believes a lesson was swapped out.
        $shown = $this->postJson($url.'/check', $payload)->assertOk()->json('gives_up_slots');
        $this->assertNotEmpty($shown);
        $far->delete();
        $this->postJson($url, $payload + ['expected_gives_up' => $shown])
            ->assertStatus(409)->assertJsonPath('conflict_type', 'gives_up_changed');
        $this->assertSame(0, ClassSession::where('StudentClassID', $this->course->ID)->count());
        // With room and nothing shown, a client that sends no field books as before.
        $this->postJson($url, $payload)->assertCreated();
    }

    public function test_group_pool_names_every_subject_it_gives_up_and_an_over_planned_pool_gives_up_nothing(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '團班換課', 'billing_mode' => 'count',
            'total_sessions' => 2, 'remaining_sessions' => 2, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_two', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        [$a, $b] = array_map(function (string $name) use ($package): StudentClass {
            $weekly = $this->course->replicate();
            $weekly->ID = null;
            $weekly->forceFill(['PackageID' => $package->id, 'scheduling_policy' => 'auto_recurrence', 'week' => 1, 'time' => '18:00',
                'SubjectID' => \Illuminate\Support\Facades\DB::table('Subject')->insertGetId(['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 0])])->save();
            return $weekly;
        }, ['換課國文', '換課數學']);
        $this->course->update(['PackageID' => $package->id]);
        $far = [];
        foreach ([$a, $b] as $weekly) {
            $this->plannedSession($weekly, 7);
            $far[] = $this->plannedSession($weekly, 21);
        }
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions/check";
        $payload = ['session_date' => today()->addDays(8)->toDateString(), 'start_time' => '10:00'];

        $this->withHeaders($this->headers())->postJson($url, $payload)->assertOk()->assertJsonPath('can_add', true)
            ->assertJsonPath('gives_up_session_ids', [$far[0]->id, $far[1]->id])
            ->assertJsonPath('projected_future_planned_sessions', 2)
            ->assertJsonPath('gives_up', '換課國文、換課數學 ' . today()->addDays(21)->toDateString() . ' 16:00');

        // Three slots planned for two lessons left: one for one would keep it over, so it is refused.
        $this->plannedSession($a, 28);
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonPath('conflict_type', 'package_limit');
    }

    public function test_shared_plan_holds_unmarked_and_completed_dates_until_the_ledger_catches_up(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '合併三堂', 'billing_mode' => 'count',
            'total_sessions' => 3, 'remaining_sessions' => 3, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_two', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $this->course->update(['PackageID' => $package->id, 'ClassType' => 'one_on_two']);
        $member = $this->course->replicate();
        $member->save();
        $completed = $this->plannedSession($member, -2, 'completed');
        $this->plannedSession($this->course, -2, 'completed');
        $this->plannedSession($member, -1);
        $this->plannedSession($this->course, -1);
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $payload = ['session_date' => today()->addDays(8)->toDateString(), 'start_time' => '16:00'];
        $this->withHeaders($this->headers())->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('can_add', true);
        PackageDeductionService::deductUnderSlotRule($package->id, $member->ID, $completed->id);
        $this->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('can_add', true);
        $future = $this->plannedSession($member, 6);
        $this->postJson($url.'/check', $payload)->assertUnprocessable()->assertJsonPath('conflict_type', 'package_limit')
            ->assertJsonPath('available_sessions', 0)->assertJsonPath('remaining_sessions', 2);
        $this->postJson($url, $payload)->assertUnprocessable();
        self::assertSame(2, $package->fresh()->computeRemainingFromLedger());
        $future->update(['Status' => 'cancelled']);
        $this->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('available_sessions', 1);
        $this->postJson($url, $payload)->assertCreated();
    }

    public function test_a_completed_and_still_scheduled_sibling_today_hold_one_slot_before_and_after_posting(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1, 'name' => '合併兩堂', 'billing_mode' => 'count',
            'total_sessions' => 2, 'remaining_sessions' => 2, 'used_sessions' => 0, 'rate' => 500,
            'rate_unit' => 'session', 'class_type' => 'one_on_two', 'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $this->course->update(['PackageID' => $package->id, 'ClassType' => 'one_on_two']);
        $member = $this->course->replicate();
        $member->save();
        $completed = $this->plannedSession($member, 0, 'completed');
        $this->plannedSession($this->course, 0);
        $url = "/api/v1/student-classes/{$this->course->ID}/manual-sessions";
        $payload = ['session_date' => today()->addDays(5)->toDateString(), 'start_time' => '16:00'];
        $this->withHeaders($this->headers())->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('can_add', true);
        PackageDeductionService::deductUnderSlotRule($package->id, $member->ID, $completed->id);
        $this->postJson($url.'/check', $payload)->assertOk()->assertJsonPath('can_add', true)
            ->assertJsonPath('available_sessions', 1)->assertJsonPath('overage_sessions', 0)->assertJsonPath('renewal_warning', false);
        $this->postJson($url, $payload)->assertCreated();
        self::assertSame(1, $package->fresh()->computeRemainingFromLedger());
    }

    public function test_shared_package_actual_attendance_consumes_pool_but_future_plans_do_not(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => 1,
            'name' => '共用方案實際扣堂測試',
            'billing_mode' => 'count',
            'total_sessions' => 3,
            'remaining_sessions' => 3,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $this->course->PackageID = $package->id;
        $this->course->save();
        $member = $this->course->replicate();
        $member->ID = null;
        $member->PackageID = $package->id;
        $member->save();
        $attended = ClassSession::create([
            'StudentClassID' => $this->course->ID,
            'SessionDate' => Carbon::today()->subDay()->toDateString(),
            'StartTime' => '16:00:00',
            'EndTime' => '17:00:00',
            'Status' => 'attended',
        ]);
        PackageDeductionService::deductForSession(
            $package->id,
            $this->course->ID,
            $attended->id,
            'attended'
        );
        foreach (range(1, 5) as $days) {
            $this->plannedSession($this->course, $days);
        }

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(10)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('can_add', false)
            ->assertJsonPath('purchased_entitlement', 3)
            ->assertJsonPath('actual_consumed', 1)
            ->assertJsonPath('remaining_sessions', 2)
            ->assertJsonPath('future_planned_sessions', 5)
            ->assertJsonPath('overage_sessions', 4);
        $this->assertSame(2, $package->fresh()->computeRemainingFromLedger());
    }

    public function test_shared_package_projection_counts_group_slot_once_and_includes_pending_leave(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1,
            'name' => '共用群組預排測試', 'billing_mode' => 'count',
            'total_sessions' => 5, 'remaining_sessions' => 5, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_three',
            'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $this->course->PackageID = $package->id;
        $this->course->save();
        $member = $this->course->replicate();
        $member->ID = null;
        $member->PackageID = $package->id;
        $member->ClassType = 'one_on_three';
        $member->save();
        $date = Carbon::today()->addDays(7)->toDateString();
        foreach ([$this->course->ID, $member->ID] as $studentClassId) {
            ClassSession::create(['StudentClassID' => $studentClassId, 'SessionDate' => $date, 'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled']);
        }
        $this->plannedSession($this->course, 14, 'leave_requested');
        $summary = app(SharedPackagePlanningService::class)->summarize($package);
        $this->assertSame(2, $summary['future_planned_sessions']);
        $this->assertFalse($summary['renewal_warning']);
    }

    public function test_shared_package_projection_ignores_stopped_member_rows_and_keeps_consumed_after_total_reduction(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id, 'campus_id' => 1,
            'name' => '共用方案減少堂數測試', 'billing_mode' => 'count',
            'total_sessions' => 5, 'remaining_sessions' => 5, 'used_sessions' => 0,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one',
            'paid' => true, 'stop' => false, 'enabled' => true,
        ]);
        $this->course->PackageID = $package->id;
        $this->course->save();
        $this->plannedSession($this->course, 7);
        PackageSessionLedger::create([
            'package_id' => $package->id, 'student_class_id' => $this->course->ID,
            'delta' => -1, 'reason' => 'attendance_1',
        ]);
        PackageSessionLedger::create([
            'package_id' => $package->id, 'student_class_id' => $this->course->ID,
            'delta' => -1, 'reason' => 'attendance_2',
        ]);
        PackageSessionLedger::create([
            'package_id' => $package->id, 'student_class_id' => $this->course->ID,
            'delta' => -1, 'reason' => 'attendance_3',
        ]);
        $package->update(['total_sessions' => 2]);
        $stopped = $this->course->replicate();
        $stopped->ID = null;
        $stopped->PackageID = $package->id;
        $stopped->Stop = 1;
        $stopped->save();
        $this->plannedSession($stopped, 21);
        $summary = app(SharedPackagePlanningService::class)->summarize($package->fresh());
        $this->assertSame(3, $summary['actual_consumed']);
        $this->assertSame(0, $summary['remaining_sessions']);
        $this->assertSame(1, $summary['future_planned_sessions']);
    }

    public function test_excused_future_occurrences_do_not_consume_shared_package_capacity(): void
    {
        $package = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => 1,
            'name' => 'Manual package with excused occurrences',
            'billing_mode' => 'count',
            'total_sessions' => 3,
            'remaining_sessions' => 3,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);

        $this->course->PackageID = $package->id;
        $this->course->save();

        foreach ([7, 14, 21] as $days) {
            ClassSession::create([
                'StudentClassID' => $this->course->ID,
                'SessionDate' => Carbon::today()->addDays($days)->toDateString(),
                'StartTime' => '16:00:00',
                'EndTime' => '17:00:00',
                'Status' => 'excused',
            ]);
        }

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(28)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('reserved_sessions', 0)
            ->assertJsonPath('available_sessions', 3);
    }

    public function test_stopped_count_course_with_remaining_sessions_can_book_past_end_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-08 10:00:00'));
        $this->course->Stop = 1;
        $this->course->closed_reason = 'settled';
        $this->course->RemainingSessions = 1;
        $this->course->UsedSessions = 2;
        // StartDate was set in setUp() via the real (unfrozen) Carbon::today(), which
        // drifts forward with wall-clock time. Once real "today" passes the payload's
        // fixed 2026-08-17 session_date, that inherited StartDate makes the booking
        // look like it's before the course even starts. Pin it alongside EndDate so
        // this test stays independent of when it actually runs.
        $this->course->StartDate = '2026-08-01';
        $this->course->EndDate = '2026-08-08';
        $this->course->save();

        $payload = ['session_date' => '2026-08-17', 'start_time' => '16:00'];

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", $payload)
            ->assertOk()
            ->assertJsonPath('can_add', true);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertCreated()
            ->assertJsonPath('created', true);
    }

    public function test_stopped_count_course_with_no_remaining_sessions_stays_blocked(): void
    {
        $this->course->Stop = 1;
        $this->course->closed_reason = 'settled';
        $this->course->RemainingSessions = 0;
        $this->course->UsedSessions = 3;
        $this->course->save();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(7)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'COURSE_STOPPED');
    }

    // in-app 排課: a normal auto_recurrence contract had no first-time "排課"
    // action in CourseManagement (only manual_occurrence courses could use this
    // endpoint). This endpoint/service is now shared across both policies so
    // directors can schedule a next session for a regular contract too.
    public function test_auto_recurrence_course_can_use_manual_session_booking(): void
    {
        $this->course->scheduling_policy = 'auto_recurrence';
        $this->course->save();

        $date = Carbon::today()->addDays(7)->toDateString();
        $payload = ['session_date' => $date, 'start_time' => '16:00'];

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", $payload)
            ->assertOk()
            ->assertJsonPath('can_add', true);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->assertDatabaseCount('ClassSession', 1);
        $this->assertSame(3, (int) $this->course->fresh()->RemainingSessions);
    }

    public function test_monthly_course_can_add_an_occurrence_inside_its_date_range_without_session_quota(): void
    {
        $this->course->ScheduleMode = 'date';
        $this->course->scheduling_policy = 'auto_recurrence';
        $this->course->SessionCount = 0;
        $this->course->StartDate = Carbon::today()->toDateString();
        $this->course->EndDate = Carbon::today()->addDays(30)->toDateString();
        $this->course->save();

        $payload = [
            'session_date' => Carbon::today()->addDays(7)->toDateString(),
            'start_time' => '16:00',
        ];

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", $payload)
            ->assertOk()
            ->assertJsonPath('can_add', true)
            ->assertJsonPath('billing_mode', 'monthly')
            ->assertJsonPath('monthly', true)
            ->assertJsonPath('available_sessions', null);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", $payload)
            ->assertCreated()
            ->assertJsonPath('created', true);

        $this->assertDatabaseCount('ClassSession', 1);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(31)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'AFTER_COURSE_END');
    }

    public function test_monthly_course_requires_an_explicit_end_date(): void
    {
        $this->course->ScheduleMode = 'date';
        $this->course->SessionCount = 0;
        $this->course->EndDate = null;
        $this->course->save();

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", [
                'session_date' => Carbon::today()->addDays(7)->toDateString(),
                'start_time' => '16:00',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'MONTHLY_DATE_RANGE_REQUIRED');
    }

    public function test_monthly_next_period_is_explicit_and_stale_session_cannot_bypass_boundary(): void
    {
        $this->course->update(['ScheduleMode' => 'date', 'Paid' => 1]);
        $date = Carbon::parse($this->course->EndDate)->addDay()->toDateString();
        $stale = ClassSession::create(['StudentClassID' => $this->course->ID, 'SessionDate' => $date, 'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'scheduled']);
        $next = $this->course->replicate();
        $next->forceFill(['StartDate' => $date, 'EndDate' => Carbon::parse($date)->addMonth()->toDateString(), 'Paid' => 0])->save();
        $response = $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", ['session_date' => $date, 'start_time' => '16:00']);
        $response->assertStatus(422)->assertJsonPath('error_code', 'AFTER_COURSE_END')
            ->assertJsonPath('next_period.candidates.0.id', (int) $next->ID);
        $this->assertSame((int) $this->course->ID, (int) $stale->fresh()->StudentClassID);
    }

    /** Characterization of the student-overlap rule (moved into ScheduleGuardService; behavior must not change). */
    private function otherCourse(int $stop = 0): StudentClass
    {
        $other = $this->course->replicate();
        $other->Stop = $stop;
        $other->SubjectID = 2;
        $other->save();

        return $other;
    }

    private function checkStudentSlot(string $start, string $date): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", ['session_date' => $date, 'start_time' => $start]);
    }

    public function test_student_overlap_with_another_active_course_blocks_with_student_conflict(): void
    {
        $other = $this->otherCourse();
        $this->plannedSession($other, 7); // 16:00-17:00
        $date = Carbon::today()->addDays(7)->toDateString();

        $this->checkStudentSlot('16:30', $date)->assertStatus(422)
            ->assertJsonPath('error_code', 'STUDENT_CONFLICT')
            ->assertJsonPath('message', '學生在同一時間已有另一堂課，請改選其他時段');
        $this->checkStudentSlot('15:30', $date)->assertStatus(422)->assertJsonPath('error_code', 'STUDENT_CONFLICT');
        // Back-to-back is not an overlap.
        $this->checkStudentSlot('17:00', $date)->assertOk()->assertJsonPath('can_add', true);
        $this->checkStudentSlot('15:00', $date)->assertOk()->assertJsonPath('can_add', true);
    }

    public function test_student_overlap_ignores_stopped_other_course_and_excluded_statuses(): void
    {
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->plannedSession($this->otherCourse(1), 7);
        $this->plannedSession($this->otherCourse(), 7, 'cancelled');

        $this->checkStudentSlot('16:30', $date)->assertOk()->assertJsonPath('can_add', true);
    }

    public function test_student_overlap_counts_own_stopped_course_sessions(): void
    {
        $this->course->Stop = 1;
        $this->course->closed_reason = 'settled';
        $this->course->save();
        $this->plannedSession($this->course, 7); // own course, 16:00-17:00

        $this->checkStudentSlot('16:30', Carbon::today()->addDays(7)->toDateString())
            ->assertStatus(422)->assertJsonPath('error_code', 'STUDENT_CONFLICT');
    }

    public function test_student_conflict_names_the_other_contract_lesson_in_the_shared_conflict_shape(): void
    {
        $other = $this->otherCourse();
        $held = $this->plannedSession($other, 7); // 16:00-17:00 on another contract
        $date = Carbon::today()->addDays(7)->toDateString();

        $response = $this->checkStudentSlot('16:30', $date)->assertStatus(422)
            ->assertJsonPath('error_code', 'STUDENT_CONFLICT')
            ->assertJsonPath('conflict_detail.type', 'student_overlap')
            ->assertJsonPath('conflicts.0.type', 'student_overlap')
            ->assertJsonPath('conflicts.0.date', $date)
            ->assertJsonPath('conflicts.0.overlap_details.0.source', 'class_session')
            ->assertJsonPath('conflicts.0.overlap_details.0.source_id', $held->id)
            ->assertJsonPath('conflicts.0.overlap_details.0.course_id', $other->ID)
            ->assertJsonPath('conflicts.0.overlap_details.0.same_contract', false)
            ->assertJsonPath('conflicts.0.overlap_details.0.start_time', '16:00:00')
            ->assertJsonPath('conflicts.0.overlap_details.0.end_time', '17:00:00');
        $this->assertStringContainsString('16:00', (string) $response->json('conflict_detail.message'));

        // The create endpoint reports the same detail (409) and writes nothing.
        $this->withHeaders($this->headers())
            ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions", ['session_date' => $date, 'start_time' => '16:30'])
            ->assertStatus(409)
            ->assertJsonPath('conflicts.0.overlap_details.0.course_id', $other->ID);
        $this->assertDatabaseCount('ClassSession', 1);
    }

    public function test_student_conflict_flags_a_lesson_of_the_same_contract(): void
    {
        $own = $this->plannedSession($this->course, 7); // own contract, 16:00-17:00

        $this->checkStudentSlot('16:30', Carbon::today()->addDays(7)->toDateString())
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'STUDENT_CONFLICT')
            ->assertJsonPath('conflicts.0.overlap_details.0.source_id', $own->id)
            ->assertJsonPath('conflicts.0.overlap_details.0.same_contract', true);
    }

    public function test_student_conflict_lists_every_overlapping_lesson(): void
    {
        $date = Carbon::today()->addDays(7)->toDateString();
        $this->plannedSession($this->otherCourse(), 7); // 16:00-17:00
        // Touching intervals are allowed for one student, so the second lesson starts where the first ends.
        ClassSession::create(['StudentClassID' => $this->otherCourse()->ID, 'SessionDate' => $date, 'StartTime' => '17:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled']);

        // 16:30-17:30 overlaps both lessons.
        $this->checkStudentSlot('16:30', $date)->assertStatus(422)
            ->assertJsonCount(2, 'conflicts.0.overlap_details');
    }

    public function test_student_conflict_detail_is_not_exposed_to_other_campus_or_teacher_callers(): void
    {
        $this->plannedSession($this->otherCourse(), 7);
        $date = Carbon::today()->addDays(7)->toDateString();

        $foreign = User::create([
            'LoginName' => 'manual-foreign-' . uniqid() . '@example.com', 'Name' => 'Foreign director',
            'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000002', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => 2, 'UserID' => $foreign->id, 'Admin' => 1, 'Approved' => 1]);
        $foreignToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $foreign->id, 'token' => $foreignToken, 'expires_at' => now()->addDay()]);

        $teacherId = (int) $this->course->TeacherID;
        $teacherToken = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $teacherId, 'token' => $teacherToken, 'expires_at' => now()->addDay()]);

        foreach ([$foreignToken, $teacherToken] as $token) {
            $response = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->postJson("/api/v1/student-classes/{$this->course->ID}/manual-sessions/check", ['session_date' => $date, 'start_time' => '16:30'])
                ->assertForbidden();
            $this->assertNull($response->json('conflicts'));
            $this->assertNull($response->json('conflict_detail'));
        }
    }
}
