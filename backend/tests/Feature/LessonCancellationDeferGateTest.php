<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression test for #6871 Codex P1 (#5092064159):
 * On current main (before #6737 deferred-cancellation lands), ordinary PATCH cancel on an active
 * auto-recurring count-based contract still invokes tryExtendOnLeave() and creates a replacement lesson,
 * so the UI must keep "之後再排" gated off while allowing #6794 selected-lesson reduction ("不上了，少算一堂").
 */
class LessonCancellationDeferGateTest extends TestCase
{
    use RefreshDatabase;

    private function makeDirectorToken(): string
    {
        $user = User::create([
            'LoginName' => 'cancel-defer-gate-' . uniqid() . '@example.com',
            'Name' => '合成測試主任',
            'PSW' => bcrypt('pw'),
            'type' => 'A',
            'status' => 'active',
        ]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    private function seedActiveRecurringCountContract(): array
    {
        $student = Student::create([
            'name' => '合成堂數測試生',
            'CampusID' => 1,
            'ClassID' => 1,
            'SchoolName' => 'Test',
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-08-05',
            'EndDate' => '2026-08-26',
            'TotalHours' => 8,
            'Charge' => 6400,
            'Paid' => 0,
            'Rate' => 1600,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 4,
            'SessionDuration' => 120,
            'RemainingSessions' => 4,
            'UsedSessions' => 0,
            'ClassType' => 'one_on_one',
            'week' => 3, // Wednesday
            'time' => '17:00',
        ]);
        foreach (['2026-08-05', '2026-08-12', '2026-08-19', '2026-08-26'] as $d) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $course->ID,
                'SessionDate' => $d,
                'StartTime' => '17:00',
                'EndTime' => '19:00',
                'Status' => 'scheduled',
                'Note' => '',
            ]);
        }
        $targetId = (int) DB::table('ClassSession')
            ->where('StudentClassID', $course->ID)
            ->where('SessionDate', '2026-08-12')
            ->value('id');
        return [$course, $targetId];
    }

    public function test_ordinary_cancel_patch_on_active_recurring_contract_still_auto_books_replacement(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 09:00:00', 'Asia/Taipei'));
        try {
            $token = $this->makeDirectorToken();
            [$course, $targetId] = $this->seedActiveRecurringCountContract();

            $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->patchJson("/api/v1/class-sessions/{$targetId}", [
                    'status' => 'cancelled',
                    'expected' => [
                        'student_class_id' => $course->ID,
                        'session_date' => '2026-08-12',
                        'start_time' => '17:00',
                        'end_time' => '19:00',
                        'status' => 'scheduled',
                    ],
                ])
                ->assertOk();

            $scheduledDates = DB::table('ClassSession')
                ->where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->pluck('SessionDate')
                ->map(fn ($d) => substr((string) $d, 0, 10))
                ->all();

            // Proves current main backend appends a replacement slot (2026-09-02) on ordinary cancel PATCH,
            // so UI must keep "之後再排" gated off until #6737 stops auto-booking.
            $this->assertContains('2026-09-02', $scheduledDates);
            $this->assertCount(4, $scheduledDates);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_selected_lesson_reduction_cancels_without_auto_booking_replacement(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-08-01 09:00:00', 'Asia/Taipei'));
        try {
            $token = $this->makeDirectorToken();
            [$course, $targetId] = $this->seedActiveRecurringCountContract();

            $preview = $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment/lesson/preview", [
                    'class_session_id' => $targetId,
                ])
                ->assertOk()
                ->json();

            $this->assertTrue((bool) ($preview['executable'] ?? false));
            $this->assertSame(4, (int) $preview['original_session_count']);
            $this->assertSame(3, (int) $preview['new_session_count']);

            $this->withHeaders(['Authorization' => "Bearer {$token}"])
                ->postJson("/api/v1/student-classes/{$course->ID}/contract-amendment/lesson", [
                    'class_session_id' => $targetId,
                    'preview_token' => $preview['preview_token'],
                    'reason' => '取消指定課程，合約少算一堂',
                ])
                ->assertOk();

            $scheduledDates = DB::table('ClassSession')
                ->where('StudentClassID', $course->ID)
                ->where('Status', 'scheduled')
                ->orderBy('SessionDate')
                ->pluck('SessionDate')
                ->map(fn ($d) => substr((string) $d, 0, 10))
                ->all();

            $this->assertSame(['2026-08-05', '2026-08-19', '2026-08-26'], $scheduledDates);
            $this->assertSame(3, (int) DB::table('StudentClass')->where('ID', $course->ID)->value('SessionCount'));
        } finally {
            Carbon::setTestNow();
        }
    }
}
