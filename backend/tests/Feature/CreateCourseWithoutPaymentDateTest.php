<?php

// ABOUTME: Tests that a course created with an empty payment date is unpaid, as the create form now always sends (#6884 Q6).
// ABOUTME: Covers the auto fixed-weekday path and the monthly path of POST /api/v1/class-sessions/batch.

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CreateCourseWithoutPaymentDateTest extends TestCase
{
    use RefreshDatabase;

    private string $token;
    private int $studentId;
    private int $teacherId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->teacherId = $this->mkUser('T', 'q6-t' . uniqid() . '@e.com');
        UserCampus::create(['CampusID' => 1, 'UserID' => $this->teacherId, 'Admin' => 0, 'Approved' => 1]);
        $directorId = $this->mkUser('A', 'q6-d' . uniqid() . '@e.com');
        UserCampus::create(['CampusID' => 1, 'UserID' => $directorId, 'Admin' => 1, 'Approved' => 1]);
        $this->token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $directorId, 'token' => $this->token, 'expires_at' => now()->addDay()]);

        $this->studentId = (int) Student::create([
            'name' => '測試學生' . uniqid(), 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
    }

    public function test_auto_fixed_weekday_course_with_empty_payment_date_is_unpaid_and_keeps_its_price(): void
    {
        $plan = [];
        for ($i = 0; $i < 6; $i++) {
            $plan[] = [
                'session_date' => Carbon::now()->addDays(7 + $i * 7)->toDateString(),
                'start_time' => '14:00',
                'kind' => 'future',
                'duration_minutes' => 120,
            ];
        }

        $this->create([
            'payment_type' => 'session',
            'total_classes' => 6,
            'rate_unit' => 'session',
            'duration_minutes' => 120,
            'start_time' => '14:00',
            'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'course_start_date' => Carbon::now()->addDays(7)->toDateString(),
            'session_plan' => $plan,
        ])->assertCreated();

        $course = StudentClass::where('StudentID', $this->studentId)->firstOrFail();
        $this->assertSame(0, (int) $course->Paid, 'an empty payment date must not mark the course paid');
        $this->assertNull($course->PayDate);
        $this->assertSame(500, (int) $course->Rate);
        $this->assertSame('session', $course->rate_unit);
        $this->assertSame('auto_recurrence', $course->scheduling_policy);
    }

    public function test_monthly_course_with_empty_payment_date_is_unpaid_and_keeps_its_price(): void
    {
        // The API refuses a schedule that starts before today, so the dates follow the real clock.
        $start = Carbon::now()->addDays(7);
        $this->create([
            'payment_type' => 'monthly',
            'settlement_day' => 5,
            'days_of_week' => [$start->dayOfWeekIso],
            'start_time' => '18:00',
            'duration_minutes' => 120,
            'course_start_date' => $start->toDateString(),
            'end_date' => $start->copy()->addWeeks(8)->toDateString(),
        ])->assertCreated();

        $course = StudentClass::where('StudentID', $this->studentId)->firstOrFail();
        $this->assertSame(0, (int) $course->Paid, 'an empty payment date must not mark the course paid');
        $this->assertNull($course->PayDate);
        $this->assertSame(500, (int) $course->Rate);
    }

    /** @param array<string, mixed> $over */
    private function create(array $over): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$this->token}",
            'Accept' => 'application/json',
        ])->postJson('/api/v1/class-sessions/batch', array_merge([
            'branch_id' => 1,
            'confirmed_dates' => [],
            'future_dates' => [],
            'student_id' => $this->studentId,
            'teacher_id' => $this->teacherId,
            'subject' => 'Math',
            'class_type' => 'one_on_one',
            'price_per_session' => 500,
            'paid_at' => null,
        ], $over));
    }

    private function mkUser(string $type, string $login): int
    {
        return (int) User::create([
            'LoginName' => $login, 'Name' => $type, 'PSW' => 'secret',
            'type' => $type, 'phone' => '0900000000', 'MustChangePassword' => false,
        ])->id;
    }
}
