<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\SubstituteService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use Mockery;

/**
 * FR-005 テスト：GET /api/v1/teachers/{id}/availability の容量情報レスポンス
 *
 * Case 1: one_on_two 課程に 1 学生 → remaining_capacity = 1
 * Case 2: one_on_one 課程に 1 学生 → remaining_capacity = 0
 * Case 3: 授業なし               → busy_slots = []
 */
class AvailabilityCapacityTest extends TestCase
{
    use RefreshDatabase;
    use TestTrait;

    private string $dirToken;
    private int $campusId = 1;

    protected function setUp(): void
    {
        parent::setUp();

        $director = User::create([
            'LoginName' => 'dir-avail@example.com',
            'Name' => '主任可用性測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0911000001',
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $this->campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->dirToken = $token;
    }

    /**
     * Case 1: one_on_two 課程に 1 学生 → remaining_capacity = 1（まだ余裕あり）
     * FR-006 のフロントエンドが「尚有容量 ⚠」と表示するための基盤。
     */
    public function test_one_on_two_with_one_student_has_remaining_capacity_1(): void
    {
        $teacher = $this->createTeacher('teacher-avail1@example.com');
        $student = $this->createStudent('容量テスト学生1');

        $sc = $this->createStudentClass($student->id, $teacher->id, 'one_on_two');

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate'    => '2026-05-15',
            'StartTime'      => '14:00:00',
            'EndTime'        => '16:00:00',
            'Status'         => 'scheduled',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept'        => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-15");

        $response->assertStatus(200);
        $response->assertJsonStructure([
            'teacher_id',
            'date',
            'busy_slots' => [
                '*' => ['start_time', 'end_time', 'campus_id', 'class_type', 'remaining_capacity'],
            ],
        ]);

        $busySlots = $response->json('busy_slots');
        $this->assertNotEmpty($busySlots, 'busy_slots should contain at least one slot');

        // Find the slot that overlaps with 14:00-16:00
        $overlappingSlot = collect($busySlots)->first(fn ($s) =>
            $s['start_time'] === '14:00' && $s['end_time'] === '16:00'
        );
        $this->assertNotNull($overlappingSlot, 'Should have a slot at 14:00-16:00');
        $this->assertEquals('one_on_two', $overlappingSlot['class_type']);
        $this->assertEquals(1, $overlappingSlot['remaining_capacity'],
            'one_on_two with 1 student should have remaining_capacity = 1'
        );
    }

    /**
     * in-app #515: a group class with a free seat at ANOTHER campus is still the teacher's whereabouts. The response keeps
     * campus_id with remaining_capacity > 0; callers must decide cross-campus busy by campus, never by remaining seats.
     */
    public function test_other_campus_group_slot_with_free_seat_is_returned_with_its_campus(): void
    {
        $teacher = $this->createTeacher('teacher-avail515@example.com');
        $student = Student::create([
            'name' => '跨校學生', 'CampusID' => 2, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $sc = $this->createStudentClass($student->id, $teacher->id, 'one_on_two');
        ClassSession::create([
            'StudentClassID' => $sc->ID, 'SessionDate' => '2026-11-07',
            'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled',
        ]);

        $slot = collect($this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-11-07")
            ->assertOk()->json('busy_slots'))->first(fn ($s) => $s['start_time'] === '17:00');

        $this->assertNotNull($slot);
        $this->assertSame(2, $slot['campus_id']);
        $this->assertSame(1, $slot['remaining_capacity']);
    }

    /**
     * Case 2: one_on_one 課程に 1 学生 → remaining_capacity = 0（満員）
     * FR-006 のフロントエンドが「已滿 ✗」と表示し選択不可にするための基盤。
     */
    public function test_one_on_one_with_one_student_has_remaining_capacity_0(): void
    {
        $teacher = $this->createTeacher('teacher-avail2@example.com');
        $student = $this->createStudent('容量テスト学生2');

        $sc = $this->createStudentClass($student->id, $teacher->id, 'one_on_one');

        ClassSession::create([
            'StudentClassID' => $sc->ID,
            'SessionDate'    => '2026-05-16',
            'StartTime'      => '10:00:00',
            'EndTime'        => '12:00:00',
            'Status'         => 'scheduled',
        ]);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept'        => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-16");

        $response->assertStatus(200);

        $busySlots = $response->json('busy_slots');
        $this->assertNotEmpty($busySlots);

        $slot = collect($busySlots)->first(fn ($s) =>
            $s['start_time'] === '10:00' && $s['end_time'] === '12:00'
        );
        $this->assertNotNull($slot, 'Should have a slot at 10:00-12:00');
        $this->assertEquals('one_on_one', $slot['class_type']);
        $this->assertEquals(0, $slot['remaining_capacity'],
            'one_on_one with 1 student should have remaining_capacity = 0'
        );
    }

    /**
     * Case 3: 授業なし → busy_slots = []
     * FR-006 のフロントエンドが「有空 ✓」と表示するための基盤。
     */
    public function test_no_sessions_returns_empty_busy_slots(): void
    {
        $teacher = $this->createTeacher('teacher-avail3@example.com');

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept'        => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-17");

        $response->assertStatus(200);
        $response->assertJson([
            'busy_slots' => [],
        ]);
    }

    /**
     * #247 regression: retain the exact availability decision context and
     * response trace without exposing student/course identifiers.
     */
    public function test_availability_emits_traceable_decision_context(): void
    {
        $teacher = $this->createTeacher('teacher-avail-observability@example.com');

        Log::spy();
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-17&class_type=one_on_three&start_time=13:00&end_time=15:00");

        $response->assertOk();
        $traceId = $response->headers->get('X-Trace-Id');
        $this->assertNotEmpty($traceId);
        Log::shouldHaveReceived('info')->once()->with(
            'substitute.availability_decision',
            Mockery::on(function (array $context) use ($teacher, $traceId): bool {
                $this->assertSame($traceId, $context['trace_id']);
                $this->assertSame($teacher->id, $context['teacher_id']);
                $this->assertSame('one_on_three', $context['requested_class_type']);
                $this->assertSame('13:00', $context['requested_start_time']);
                $this->assertSame('15:00', $context['requested_end_time']);
                $this->assertFalse($context['exclude_student_present']);
                $this->assertSame('no_occupied_slot', $context['decision']);
                $this->assertSame('ok', $context['result']);
                $this->assertSame([], $context['campus_ids']);
                $this->assertSame([
                    'date' => '2026-05-17',
                    'start_time' => '13:00',
                    'end_time' => '15:00',
                ], $context['period']);
                $this->assertArrayNotHasKey('student_id', $context);
                foreach ($context['busy_slots'] as $slot) {
                    $this->assertArrayNotHasKey('student_id', $slot);
                    $this->assertArrayNotHasKey('class_id', $slot);
                }
                return true;
            })
        );
    }

    /**
     * #265 regression: record enough non-PII source and capacity evidence to
     * reconstruct a future availability decision without changing the API.
     */
    public function test_availability_log_contains_capacity_and_source_ids_without_student_identity(): void
    {
        $teacher = $this->createTeacher('teacher-avail-diagnostics@example.com');
        $student = $this->createStudent('容量診斷學生');
        $course = $this->createStudentClass($student->id, $teacher->id, 'one_on_three');
        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => '2026-05-19',
            'StartTime' => '16:00:00',
            'EndTime' => '18:00:00',
            'Status' => 'scheduled',
        ]);

        Log::spy();
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-19&start_time=16:00&end_time=18:00");

        $response->assertOk();
        Log::shouldHaveReceived('info')->once()->with(
            'substitute.availability_decision',
            Mockery::on(function (array $context) use ($teacher, $course, $session): bool {
                $this->assertSame($teacher->id, $context['teacher_id']);
                $this->assertSame([1], $context['campus_ids']);
                $this->assertSame('occupied_slots_found', $context['decision']);
                $this->assertSame('ok', $context['result']);
                $slot = collect($context['busy_slots'])->firstWhere('class_session_ids', [$session->id]);
                $this->assertNotNull($slot);
                $this->assertSame(3, $slot['configured_capacity']);
                $this->assertSame(1, $slot['occupied_capacity']);
                $this->assertSame(2, $slot['remaining_capacity']);
                $this->assertSame([$course->ID], $slot['course_ids']);
                $this->assertSame([$session->id], $slot['class_session_ids']);
                $this->assertSame([], $slot['schedule_ids']);
                $this->assertSame(['class_session'], $slot['source_types']);
                $this->assertArrayNotHasKey('student_id', $context);
                $this->assertArrayNotHasKey('student_id', $slot);
                return true;
            })
        );

        $publicSlot = $response->json('busy_slots.0');
        $this->assertIsArray($publicSlot);
        $this->assertArrayNotHasKey('course_ids', $publicSlot);
        $this->assertArrayNotHasKey('class_session_ids', $publicSlot);
    }

    /**
     * Regression: in-app #214 — duplicate course rows for one student must not
     * consume two seats in an otherwise available one-on-three slot.
     */
    public function test_one_on_three_counts_distinct_students_not_course_rows(): void
    {
        $teacher = $this->createTeacher('teacher-avail214@example.com');
        $studentA = $this->createStudent('student-avail214-a');
        $studentB = $this->createStudent('student-avail214-b');

        foreach ([
            [$studentA, '2026-05-18'],
            [$studentA, '2026-05-18'],
            [$studentB, '2026-05-18'],
        ] as [$student, $date]) {
            $sc = $this->createStudentClass($student->id, $teacher->id, 'one_on_three');
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate'    => $date,
                'StartTime'      => '18:00:00',
                'EndTime'        => '20:00:00',
                'Status'         => 'scheduled',
            ]);
        }

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-18");

        $response->assertOk();
        $slots = collect($response->json('busy_slots'))
            ->filter(fn ($slot) => $slot['start_time'] === '18:00' && $slot['end_time'] === '20:00');

        $this->assertCount(3, $slots);
        $this->assertSame([1], $slots->pluck('remaining_capacity')->unique()->values()->all());
    }

    /**
     * #1889: mixed 1v2 + 1v3 with two unique students. Remaining follows each
     * row's class type vs unique occupants — 1v2 is full, 1v3 still has 1 seat.
     */
    public function test_mixed_one_on_two_and_one_on_three_remaining_follows_row_class_type(): void
    {
        $teacher = $this->createTeacher('teacher-avail-mixed@example.com');
        $studentTwo = $this->createStudent('mixed-1v2');
        $studentThree = $this->createStudent('mixed-1v3');

        $scTwo = $this->createStudentClass($studentTwo->id, $teacher->id, 'one_on_two');
        $scThree = $this->createStudentClass($studentThree->id, $teacher->id, 'one_on_three');
        foreach ([$scTwo, $scThree] as $sc) {
            ClassSession::create([
                'StudentClassID' => $sc->ID,
                'SessionDate'    => '2026-08-20',
                'StartTime'      => '15:00:00',
                'EndTime'        => '17:00:00',
                'Status'         => 'scheduled',
            ]);
        }

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$this->dirToken}",
            'Accept' => 'application/json',
        ])->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-08-20");

        $response->assertOk();
        $slots = collect($response->json('busy_slots'))
            ->filter(fn ($slot) => $slot['start_time'] === '15:00' && $slot['end_time'] === '17:00');

        $this->assertCount(2, $slots);
        $byType = $slots->keyBy('class_type');
        $this->assertEquals(0, $byType['one_on_two']['remaining_capacity']);
        $this->assertEquals(1, $byType['one_on_three']['remaining_capacity']);
    }

    /**
     * In-app #338/#359/#363/#365/#327：availability 與 detectCrossCampusConflict
     * 必須與排課 guard 一樣忽略非活課（停課、請假調整、作廢、同課程已改期）。
     */
    public function test_availability_and_cross_campus_ignore_non_live_rows_like_guard(): void
    {
        $teacher = $this->createTeacher('teacher-parity@example.com');
        $date = '2026-05-20';
        $mk = function (string $start, string $status = 'scheduled', int $stop = 0) use ($teacher, $date) {
            $sc = $this->createStudentClass($this->createStudent('parity' . $start . $status . $stop)->id, $teacher->id, 'one_on_one');
            if ($stop) {
                $sc->update(['Stop' => 1]);
            }
            ClassSession::create([
                'StudentClassID' => $sc->ID, 'SessionDate' => $date,
                'StartTime' => $start . ':00', 'EndTime' => sprintf('%02d:00:00', (int) $start + 1), 'Status' => $status,
            ]);

            return $sc;
        };
        $mk('09', 'scheduled', 1);   // paused course
        $mk('10', 'leave_adjusted');
        $mk('11', 'excused');
        $mk('12', 'voided');
        $rescheduled = $mk('13');    // same-course schedules row rescheduled frees it
        \Illuminate\Support\Facades\DB::table('schedules')->insert([
            'student_id' => $rescheduled->StudentID, 'teacher_id' => $teacher->id, 'subject' => '數學',
            'day_of_week' => 3, 'start_time' => '13:00', 'end_time' => '14:00', 'duration_hours' => 1,
            'class_type' => 'one_on_one', 'status' => 'rescheduled', 'type' => 'regular', 'deduction' => 1,
            'branch_id' => 1, 'student_course_id' => $rescheduled->ID, 'schedule_date' => $date,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $mk('15');                   // control: live lesson still busy

        $res = $this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/teachers/{$teacher->id}/availability?date={$date}");
        $res->assertOk();
        $this->assertSame(['15:00'], array_column($res->json('busy_slots'), 'start_time'));

        $svc = app(\App\Services\SubstituteService::class);
        $this->assertSame([], $svc->detectCrossCampusConflict($teacher->id, $date, '09:00', '14:00'));
        $this->assertCount(1, $svc->detectCrossCampusConflict($teacher->id, $date, '15:00', '16:00'));
    }

    public function test_moved_back_lesson_stays_busy_and_stopped_planned_row_is_free(): void
    {
        $teacher = $this->createTeacher('teacher-moveback@example.com');
        $this->travelTo(\Carbon\Carbon::parse('2026-05-19 09:00'));
        $date = '2026-05-20';
        $sched = fn (int $courseId, int $studentId, string $start, string $status) => \Illuminate\Support\Facades\DB::table('schedules')->insertGetId([
            'student_id' => $studentId, 'teacher_id' => $teacher->id, 'subject' => '數學', 'day_of_week' => 3,
            'start_time' => $start, 'end_time' => sprintf('%02d:00', (int) $start + 1), 'duration_hours' => 1,
            'class_type' => 'one_on_one', 'status' => $status, 'type' => 'regular', 'deduction' => 1, 'branch_id' => 1,
            'student_course_id' => $courseId, 'schedule_date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]);

        // Moved away from 10:00 (old rescheduled marker), later moved back to 10:00 (newer scheduled row): busy.
        $back = $this->createStudentClass($this->createStudent('moveback')->id, $teacher->id, 'one_on_one');
        ClassSession::create(['StudentClassID' => $back->ID, 'SessionDate' => $date, 'StartTime' => '10:00:00', 'EndTime' => '11:00:00', 'Status' => 'scheduled']);
        $sched($back->ID, $back->StudentID, '10:00', 'rescheduled');
        $sched($back->ID, $back->StudentID, '10:00', 'scheduled');

        $guard = app(\App\Services\ScheduleGuardService::class);
        $payload = ['teacher_id' => $teacher->id, 'branch_id' => 1, 'class_type' => 'one_on_one',
            'start_time' => '10:00', 'end_time' => '11:00', 'schedule_date' => $date];
        $weekly = $payload + ['start_date' => $date, 'end_date' => $date,
            'slots' => [['day_of_week' => 3, 'start_time' => '10:00', 'end_time' => '11:00']]];
        $this->assertSame('teacher_capacity', $guard->validateScheduleOccurrence($payload)[0]['type'] ?? null);
        $this->assertSame('teacher_capacity', $guard->validateRecurringCourse($weekly)[0]['type'] ?? null);

        // A planned (schedules) row of a stopped course: free.
        $stopped = $this->createStudentClass($this->createStudent('stoppedplan')->id, $teacher->id, 'one_on_one');
        $stopped->update(['Stop' => 1]);
        $sched($stopped->ID, $stopped->StudentID, '14:00', 'scheduled');

        $res = $this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/teachers/{$teacher->id}/availability?date={$date}")->assertOk();
        $starts = array_column($res->json('busy_slots'), 'start_time');
        $this->assertContains('10:00', $starts, 'moved-back lesson must stay busy');
        $this->assertNotContains('14:00', $starts, 'stopped course planned row must not occupy');

        $svc = app(\App\Services\SubstituteService::class);
        $this->assertCount(1, $svc->detectCrossCampusConflict($teacher->id, $date, '10:00', '11:00'));
        $this->assertSame([], $svc->detectCrossCampusConflict($teacher->id, $date, '14:00', '15:00'));

        // A later leave releases the same slot again, even with the older scheduled row still present.
        $sched($back->ID, $back->StudentID, '10:00', 'leave');
        $this->assertSame([], $guard->validateScheduleOccurrence($payload));
        $this->assertSame([], $guard->validateRecurringCourse($weekly));
    }

    public function test_availability_live_row_rules_add_at_most_one_query(): void
    {
        $teacher = $this->createTeacher('teacher-qcount@example.com');
        $date = '2026-05-20';
        $course = $this->createStudentClass($this->createStudent('qcount')->id, $teacher->id, 'one_on_one');
        \Illuminate\Support\Facades\DB::table('schedules')->insert([
            'student_id' => $course->StudentID, 'teacher_id' => $teacher->id, 'subject' => '數學', 'day_of_week' => 3,
            'start_time' => '14:00', 'end_time' => '15:00', 'duration_hours' => 1, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'regular', 'deduction' => 1, 'branch_id' => 1,
            'student_course_id' => $course->ID, 'schedule_date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]);

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/teachers/{$teacher->id}/availability?date={$date}")->assertOk();
        $sql = array_map(fn ($q) => strtolower(str_replace(['"', '`'], '', $q['query'])), \Illuminate\Support\Facades\DB::getQueryLog());

        $this->assertCount(1, array_filter($sql, fn ($q) => str_contains($q, 'sc_stop')), 'helper issues exactly one query');
        $this->assertSame([], array_values(array_filter($sql, fn ($q) => str_contains($q, 'from studentclass where') && str_contains($q, 'stop'))), 'no separate Stop lookup');
    }

    public function test_teacher_busy_slot_readers_batch_substitute_lookups_for_a_growing_day(): void
    {
        config(['feature_flags.values.FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => true]);
        $teacher = $this->createTeacher('teacher-availability-batch@example.com');
        $date = '2026-05-20';
        $readers = [
            'capacity API' => fn () => $this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
                ->getJson("/api/v1/teachers/{$teacher->id}/availability?date={$date}")->assertOk()->json('busy_slots'),
            'plain slots' => fn () => app(SubstituteService::class)->collectTeacherBusySlots($teacher->id, $date),
        ];

        foreach (range(1, 8) as $lessonCount) {
            $student = $this->createStudent("合成堂次 {$lessonCount}");
            $course = $this->createStudentClass($student->id, $teacher->id, 'one_on_one');
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => sprintf('%02d:00:00', $lessonCount + 7),
                'EndTime' => sprintf('%02d:00:00', $lessonCount + 8),
                'Status' => 'scheduled',
            ]);
            if ($lessonCount !== 1 && $lessonCount !== 8) {
                continue;
            }

            foreach ($readers as $name => $read) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                try {
                    $this->assertCount($lessonCount, $read(), $name);
                    $queries = array_column(DB::getQueryLog(), 'query');
                } finally {
                    DB::disableQueryLog();
                }

                $sql = array_map(fn ($query) => strtolower(str_replace('`', '', $query)), $queries);
                $this->assertCount(1, array_filter($sql, fn ($query) => str_contains($query, 'as occurrence_rows')), $name);
                $this->assertCount(0, array_filter($sql, fn ($query) => str_starts_with($query, 'select teacher_id from schedules where')), $name);
            }
        }
    }

    /** #4368: a trial targeting one_on_three shares the slot (guard rule), so the picker must not show it full. */
    public function test_trial_targeting_one_on_three_keeps_remaining_capacity(): void
    {
        $teacher = $this->createTeacher('teacher-avail-4368@example.com');
        $regular = $this->createStudentClass($this->createStudent('一對三學生')->id, $teacher->id, 'one_on_three');
        $trial = $this->createStudentClass($this->createStudent('試聽學生')->id, $teacher->id, 'trial');
        \Illuminate\Support\Facades\DB::table('StudentClass')->where('ID', $trial->ID)->update(['trial_target_class_type' => 'one_on_three']);
        foreach ([$regular, $trial] as $sc) {
            ClassSession::create(['StudentClassID' => $sc->ID, 'SessionDate' => '2026-05-15', 'StartTime' => '14:00:00', 'EndTime' => '16:00:00', 'Status' => 'scheduled']);
        }

        $slots = collect($this->withHeaders(['Authorization' => "Bearer {$this->dirToken}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/teachers/{$teacher->id}/availability?date=2026-05-15")->assertOk()->json('busy_slots'));

        $trialSlot = $slots->firstWhere('class_type', 'trial');
        $this->assertTrue($trialSlot['one_on_three']);
        // Response-local occupant numbers, never student ids (PRD §9).
        $this->assertSame([1, 2], $slots->pluck('occupant')->unique()->sort()->values()->all());
        $this->assertArrayNotHasKey('student_count', $trialSlot);
        $this->assertSame(1, $trialSlot['remaining_capacity']);
    }

    public function test_busy_slots_are_independent_of_teacher_order_duplicates_and_other_class_sizes(): void
    {
        $date = '2026-05-20';
        $service = app(SubstituteService::class);
        $mixed = $this->createTeacher('mixed-set@example.com')->id;
        $held = $this->createTeacher('held-set@example.com')->id;
        $empty = $this->createTeacher('free-set@example.com')->id;
        foreach (['one_on_three', 'trial'] as $type) {
            $course = $this->createStudentClass($this->createStudent($type)->id, $mixed, $type);
            if ($type === 'trial') {
                DB::table('StudentClass')->where('ID', $course->ID)->update(['trial_target_class_type' => 'one_on_three']);
            }
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '14:00:00', 'EndTime' => '15:00:00', 'Status' => 'scheduled',
            ]);
        }
        foreach ([[$held, 'held'], [$empty, 'cancelled'], [$empty, 'converted']] as [$teacher, $status]) {
            DB::table('trial_holds')->insert([
                'teacher_id' => $teacher, 'campus_id' => 2, 'hold_date' => $date,
                'start_time' => '14:00', 'end_time' => '15:00', 'status' => $status,
            ]);
        }

        $single = [];
        foreach ([$mixed, $held, $empty] as $id) {
            $single[$id] = $service->collectTeacherBusySlotsWithCapacity($id, $date);
        }
        $this->assertSame([1, 1], array_column($single[$mixed], 'remaining_capacity'));
        $this->assertSame([['trial_hold']], array_column($single[$held], 'source_types'));
        $this->assertSame([2], array_column($single[$held], 'campus_id'));
        $this->assertSame([], $single[$empty]);
        $this->assertSame([], $service->busySlotsWithCapacityByTeacher([], $date));

        $this->seed = (int) (getenv('ERIS_SEED') ?: 6223);
        $this->limitTo(24)->forAll(Generators::vector(7, Generators::elements([$mixed, $held, $empty, 0, -1])))
            ->then(function (array $ids) use ($single, $service, $date): void {
                $expected = [];
                foreach ($ids as $id) {
                    if ($id > 0) {
                        $expected[$id] = $single[$id];
                    }
                }
                $this->assertSame($expected, $service->busySlotsWithCapacityByTeacher($ids, $date));
            });
    }

    private function createTeacher(string $loginName): User
    {
        $teacher = User::create([
            'LoginName' => $loginName,
            'Name' => '老師' . substr($loginName, 0, 5),
            'PSW' => 'secret',
            'type' => 'T',
            'phone' => '09' . substr(md5($loginName), 0, 8),
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $this->campusId, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        return $teacher;
    }

    private function createStudent(string $name): Student
    {
        return Student::create([
            'name' => $name,
            'CampusID' => $this->campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function createStudentClass(int $studentId, int $teacherId, string $classType): StudentClass
    {
        return StudentClass::create([
            'StudentID'        => $studentId,
            'GradeID'          => 1,
            'SubjectID'        => 1,
            'TeacherID'        => $teacherId,
            'ClassType'        => $classType,
            'by1'              => 1,
            'Period'           => 4,
            'StartDate'        => '2026-04-01',
            'TotalHours'       => 8,
            'SessionCount'     => 4,
            'SessionDuration'  => 120,
            'RemainingSessions'=> 4,
            'UsedSessions'     => 0,
            'Charge'           => 800,
            'Pay'              => 3200,
            'Paid'             => 0,
            'Rate'             => 800,
            'Stop'             => 0,
            'MDate'            => now(),
            'ScheduleMode'     => 'count',
        ]);
    }
}
