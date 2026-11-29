<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Schedule;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\SessionProjectionReadService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #5061 (Sentry PHP-LARAVEL-4K): session-dates reads off-contract reschedule times once per list, not once per course. */
class SessionDatesOffContractBatchTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_off_contract_time_lookup_does_not_grow_with_courses_and_keeps_each_answer(): void
    {
        Carbon::setTestNow('2026-04-01 08:00:00');
        $user = User::create(['LoginName' => 'sd-batch@example.com', 'Name' => 'SD Batch', 'PSW' => bcrypt('x'), 'type' => 'A', 'status' => 'active']);
        foreach ([1, 2] as $campus) {
            UserCampus::create(['UserID' => $user->id, 'CampusID' => $campus, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        [$small, $smallIds] = $this->sessionDates($token, 1, 2);
        [$large, $largeIds] = $this->sessionDates($token, 2, 6);

        $this->assertSame($small['lookups'], $large['lookups'], 'from schedules queries must not grow with the course count');
        foreach ([[$small, $smallIds], [$large, $largeIds]] as [$list, $ids]) {
            $this->assertSame($ids, array_keys($list['body'])); // JSON object keys decode as ints
            foreach ($ids as $id) {
                $slot = collect($list['body'][(string) $id]['projected'])->firstWhere('session_date', '2026-04-11');
                // The per-course reader (no preload) is the answer the list gave before the batch.
                $single = (new SessionProjectionReadService())
                    ->buildProjectedFromEffectiveDates($id, ['2026-04-11'], [], StudentClass::with('student')->findOrFail($id))[0];
                $pick = fn (array $s) => [$s['student_class_id'], $s['session_date'], $s['start_time'], $s['end_time'], $s['kind']];
                $this->assertSame($pick($single), $pick($slot)); // the batch only feeds these times; identity fields are untouched
                $this->assertSame(['17:00', '19:00'], [$slot['start_time'], $slot['end_time']]);
            }
        }
    }

    /** $count monthly Friday courses on $campus, each with its 04-10 lesson moved to Saturday 04-11 17:00 (off contract). */
    private function sessionDates(string $token, int $campus, int $count): array
    {
        $ids = [];
        for ($i = 0; $i < $count; $i++) {
            $student = DB::table('Student')->insertGetId(['name' => "SD batch {$campus}-{$i}", 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'SchoolName' => 'T']);
            $id = DB::table('StudentClass')->insertGetId([
                'StudentID' => $student, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
                'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 0, 'ClassType' => 'one_on_one',
                'ScheduleMode' => 'date', 'StartDate' => '2026-04-01 00:00:00', 'EndDate' => '2026-04-30 00:00:00',
                'SessionCount' => 0, 'RemainingSessions' => 0, 'UsedSessions' => 0, 'week' => 5, 'time' => '20:00:00',
                'SessionDuration' => 120, 'Stop' => 0,
            ]);
            $row = ['student_id' => $student, 'teacher_id' => 1, 'subject' => '物理', 'branch_id' => $campus, 'type' => 'normal', 'student_course_id' => $id];
            $anchor = Schedule::create($row + ['day_of_week' => 5, 'start_time' => '20:00', 'end_time' => '22:00', 'schedule_date' => '2026-04-10', 'status' => 'rescheduled']);
            Schedule::create($row + ['day_of_week' => 6, 'start_time' => '17:00', 'end_time' => '19:00', 'schedule_date' => '2026-04-11',
                'status' => 'scheduled', 'original_schedule_id' => $anchor->id]);
            $ids[] = $id;
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $body = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/student-classes/session-dates?branch_id={$campus}&range_start=2026-04-01&range_end=2026-04-30")
            ->assertOk()->json();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        ksort($body);

        return [[
            'body' => $body,
            'lookups' => collect($log)->filter(fn ($q) => preg_match('/from\s+[`"]?schedules\b/i', $q['query']) === 1)->count(),
        ], $ids];
    }
}
