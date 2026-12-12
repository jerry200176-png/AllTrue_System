<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\ManualSessionBookingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PackageManualOccurrenceBatchTest extends TestCase
{
    use RefreshDatabase;

    private function createDirectorToken(array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'dir-pkg-manual-' . uniqid() . '@test.com',
            'Name'      => 'Director',
            'PSW'       => 'secret',
            'type'      => 'A',
            'phone'     => 900000001,
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['CampusID' => $cid, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function makeTeacher(int $campusId = 1): User
    {
        $teacher = User::create([
            'LoginName' => 't-pkg-manual-' . uniqid() . '@test.com',
            'Name'      => 'Teacher ' . uniqid(),
            'PSW'       => 'secret',
            'type'      => 'T',
            'phone'     => 911000001,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $teacher->id, 'Approved' => 1]);

        return $teacher;
    }

    private function makeStudent(int $campusId = 1): Student
    {
        return Student::create([
            'name'         => 'Student ' . uniqid(),
            'CampusID'     => $campusId,
            'ClassID'      => 1,
            'enable'       => 1,
            'MDT'          => now(),
            'Notify_Token' => '',
        ]);
    }

    private function seedSubjects(): void
    {
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'Chinese', 'School_id' => 1, 'Grade_no' => 1],
        ]);
    }

    private function headers(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    public function test_create_multi_subject_package_with_alternating_planned_dates_and_manual_policy(): void
    {
        $this->seedSubjects();
        $token = $this->createDirectorToken([1]);
        $student = $this->makeStudent(1);
        $teacher = $this->makeTeacher(1);

        $base = Carbon::today()->addDays(3);
        $engDates = [0, 14, 28, 42];
        $chiDates = [7, 21, 35, 49];
        $engPlanned = array_map(fn (int $d) => ['date' => $base->copy()->addDays($d)->toDateString(), 'start_time' => '17:00'], $engDates);
        $chiPlanned = array_map(fn (int $d) => ['date' => $base->copy()->addDays($d)->toDateString(), 'start_time' => '17:00'], $chiDates);

        $res = $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id'     => $student->id,
            'branch_id'      => 1,
            'name'           => '英中 8 堂交替共用方案',
            'payment_type'   => 'session',
            'total_sessions' => 8,
            'rate'           => 1600,
            'class_type'     => 'one_on_one',
            'subjects'       => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '17:00', 'planned_dates' => $engPlanned],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '17:00', 'planned_dates' => $chiPlanned],
            ],
        ])->assertStatus(201);

        $pkgId = (int) $res->json('package_id');
        $this->assertSame(8, (int) $res->json('package.total_sessions'));
        $this->assertSame(8, (int) $res->json('planning.future_planned_sessions'));
        $this->assertSame(0, (int) $res->json('planning.overage_sessions'));

        $members = StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get();
        $this->assertCount(2, $members);
        foreach ($members as $m) {
            $this->assertSame(ManualSessionBookingService::POLICY, (string) $m->scheduling_policy);
            $this->assertSame(4, ClassSession::where('StudentClassID', $m->ID)->where('Status', 'scheduled')->count());
        }

        // Raising total_sessions on a manual_occurrence package must NOT auto-generate weekly lessons.
        $this->withHeaders($this->headers($token))
            ->putJson("/api/v1/course-packages/{$pkgId}", ['total_sessions' => 10])
            ->assertOk();
        $this->assertSame(8, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->where('Status', 'scheduled')->count());

        // GET /api/v1/course-packages surfaces scheduling_policy & default start_time for calendar paint mode.
        $list = $this->withHeaders($this->headers($token))
            ->getJson("/api/v1/course-packages?branch_id=1&student_id={$student->id}")
            ->assertOk();
        $this->assertSame(ManualSessionBookingService::POLICY, $list->json('0.members.0.scheduling_policy'));
        $this->assertSame('17:00', $list->json('0.members.0.start_time'));
    }

    public function test_create_multi_subject_rejects_over_quota_or_overlapping_planned_dates_atomically(): void
    {
        $this->seedSubjects();
        $token = $this->createDirectorToken([1]);
        $student = $this->makeStudent(1);
        $teacher = $this->makeTeacher(1);
        $d1 = Carbon::today()->addDays(4)->toDateString();
        $d2 = Carbon::today()->addDays(11)->toDateString();
        $d3 = Carbon::today()->addDays(18)->toDateString();

        // Over total_sessions (3 planned > 2 total) -> 422, 0 packages created.
        $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Over quota', 'total_sessions' => 2, 'rate' => 1500, 'class_type' => 'one_on_one',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'start_time' => '17:00', 'planned_dates' => [$d1, $d2]],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'start_time' => '17:00', 'planned_dates' => [$d3]],
            ],
        ])->assertStatus(422);
        $this->assertSame(0, CoursePackage::where('student_id', $student->id)->count());

        // Same date & overlapping time across two one_on_one subjects -> 409, 0 packages created.
        $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Overlap', 'total_sessions' => 4, 'rate' => 1500, 'class_type' => 'one_on_one',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'start_time' => '17:00', 'planned_dates' => [$d1]],
                ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'start_time' => '18:00', 'planned_dates' => [$d1]],
            ],
        ])->assertStatus(409);
        $this->assertSame(0, CoursePackage::where('student_id', $student->id)->count());

        // Invalid calendar date, invalid time, >730d date, and midnight-crossing slot -> all clean 422 (no 500).
        foreach ([
            ['date' => '2026-02-30', 'start_time' => '17:00'],
            ['date' => $d1, 'start_time' => '25:99'],
            ['date' => $d1, 'start_time' => '17:00abc'],
            ['date' => Carbon::today()->addDays(735)->toDateString(), 'start_time' => '17:00'],
            ['date' => $d1, 'start_time' => '23:00'],
        ] as $badSlot) {
            $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
                'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Bad slot', 'total_sessions' => 4, 'rate' => 1500, 'class_type' => 'one_on_one',
                'subjects' => [
                    ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'planned_dates' => [$badSlot]],
                    ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 2],
                ],
            ])->assertStatus(422);
        }

        // Mixed fixed-schedule + manual-occurrence one_on_one colliding on same date/time -> 409, 0 created.
        $dow = Carbon::parse($d1)->dayOfWeekIso;
        $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Mixed overlap', 'total_sessions' => 4, 'rate' => 1500, 'class_type' => 'one_on_one',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'start_date' => $d1, 'days_of_week' => [$dow], 'start_time' => '17:00'],
                ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'start_date' => $d1, 'start_time' => '17:00', 'planned_dates' => [$d1]],
            ],
        ])->assertStatus(409);
        $this->assertSame(0, CoursePackage::where('student_id', $student->id)->count());

        // Group package (one_on_two) allows two subjects sharing an exact slot at the same campus (counted as 1 slot),
        // including mixed shared historical confirmed_dates (1 ledger debit) + 1 future planned slot in a 2-session pool.
        $pastDate = Carbon::today()->subDays(3)->toDateString();
        $groupRes = $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Group shared slot', 'total_sessions' => 2, 'rate' => 1500, 'class_type' => 'one_on_two',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 2, 'start_time' => '17:00', 'confirmed_dates' => [$pastDate], 'planned_dates' => [$d1]],
                ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'duration_hours' => 2, 'start_time' => '17:00', 'confirmed_dates' => [$pastDate], 'planned_dates' => [$d1]],
            ],
        ])->assertStatus(201);
        $this->assertSame(1, (int) $groupRes->json('planning.actual_consumed'));
        $this->assertSame(1, (int) $groupRes->json('planning.future_planned_sessions'));
        $this->assertSame(0, (int) $groupRes->json('planning.overage_sessions'));

        // Rejects planned_dates earlier than the member's start_date (clean 422, 0 created).
        $student2 = $this->makeStudent(1);
        $this->withHeaders($this->headers($token))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student2->id, 'branch_id' => 1, 'name' => 'Before start_date', 'total_sessions' => 4, 'rate' => 1500, 'class_type' => 'one_on_one',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'start_date' => $d2, 'start_time' => '17:00', 'planned_dates' => [$d1]],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'start_date' => $d2, 'start_time' => '17:00'],
            ],
        ])->assertStatus(422);
        $this->assertSame(0, CoursePackage::where('student_id', $student2->id)->count());
    }

    public function test_hand_picked_dates_refuse_a_teacher_of_another_campus(): void
    {
        $this->seedSubjects();
        $student = $this->makeStudent(1);
        $spec = ['start_time' => '17:00', 'planned_dates' => [Carbon::today()->addDays(4)->toDateString()]];

        $this->withHeaders($this->headers($this->createDirectorToken([1])))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => 'Other campus', 'total_sessions' => 4, 'rate' => 1500, 'class_type' => 'one_on_one',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $this->makeTeacher(2)->id] + $spec,
                ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'start_time' => '17:00'],
            ],
        ])->assertStatus(422)->assertJsonPath('message', '所選老師沒有綁定上課分校。沒有變更任何資料。');
        $this->assertSame(0, CoursePackage::where('student_id', $student->id)->count());
    }

    /** @param list<array<string, mixed>> $subjects */
    private function createPackage(int $total, string $classType, array $subjects, ?Student $student = null): \Illuminate\Testing\TestResponse
    {
        $this->seedSubjects();

        return $this->withHeaders($this->headers($this->createDirectorToken([1])))->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => ($student ?? $this->makeStudent(1))->id, 'branch_id' => 1, 'name' => 'Package', 'total_sessions' => $total,
            'rate' => 1500, 'class_type' => $classType, 'subjects' => $subjects,
        ]);
    }

    public function test_a_flexible_subject_without_hand_picked_dates_keeps_its_current_policy(): void
    {
        $res = $this->createPackage(4, 'one_on_one', [
            ['subject_id' => 1, 'teacher_id' => $this->makeTeacher(1)->id],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id],
        ])->assertStatus(201);

        $this->assertSame(['auto_recurrence'], StudentClass::where('PackageID', $res->json('package_id'))->pluck('scheduling_policy')->unique()->values()->all());
    }

    public function test_an_already_ended_weekly_lesson_counts_against_the_total_with_hand_picked_dates(): void
    {
        $yesterday = Carbon::yesterday();
        $student = $this->makeStudent(1);
        $this->createPackage(2, 'one_on_one', [
            ['subject_id' => 1, 'teacher_id' => $this->makeTeacher(1)->id, 'start_date' => $yesterday->toDateString(), 'days_of_week' => [$yesterday->dayOfWeekIso], 'start_time' => '10:00'],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'start_time' => '17:00',
                'planned_dates' => [Carbon::today()->addDays(3)->toDateString(), Carbon::today()->addDays(10)->toDateString()]],
        ], $student)->assertStatus(422);
        $this->assertSame(0, CoursePackage::where('student_id', $student->id)->count());
    }

    public function test_a_weekly_group_sibling_joins_hand_picked_slots_for_free(): void
    {
        $first = Carbon::today()->addDays(3);
        $res = $this->createPackage(4, 'one_on_two', [
            ['subject_id' => 1, 'teacher_id' => $this->makeTeacher(1)->id, 'start_time' => '17:00',
                'planned_dates' => [$first->toDateString(), $first->copy()->addWeek()->toDateString()]],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id, 'start_date' => $first->toDateString(), 'days_of_week' => [$first->dayOfWeekIso], 'start_time' => '17:00'],
        ])->assertStatus(201);

        $this->assertSame(4, (int) $res->json('planning.future_planned_sessions'));

        // Two more hand-picked slots past the weekly ones; a raise by three must join both and add one more week.
        $picked = StudentClass::where('PackageID', $res->json('package_id'))->where('scheduling_policy', ManualSessionBookingService::POLICY)->firstOrFail();
        foreach ([4, 5] as $week) {
            ClassSession::create(['StudentClassID' => $picked->ID, 'SessionDate' => $first->copy()->addWeeks($week)->toDateString(),
                'StartTime' => '17:00:00', 'EndTime' => '19:00:00', 'Status' => 'scheduled']);
        }
        $this->withHeaders($this->headers($this->createDirectorToken([1])))
            ->putJson('/api/v1/course-packages/' . $res->json('package_id'), ['total_sessions' => 7])->assertOk();
        $this->assertSame(7, ClassSession::where('StudentClassID', '!=', $picked->ID)->where('Status', 'scheduled')->count());
    }

    public function test_initial_group_creation_also_counts_all_teachers_in_one_room(): void
    {
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'Room', 'capacity' => 2, 'is_active' => true]);
        $subjects = array_map(fn ($id) => ['subject_id' => $id, 'teacher_id' => $this->makeTeacher()->id, 'room_id' => $roomId,
            'start_time' => '17:00', 'planned_dates' => [today()->addDays(3)->toDateString()]], [1, 2]);
        $this->createPackage(1, 'one_on_two', $subjects)->assertConflict();
        $subjects[1]['teacher_id'] = $subjects[0]['teacher_id'];
        $this->createPackage(1, 'one_on_two', $subjects)->assertCreated();
    }

    public function test_group_creation_includes_existing_occupants_when_reserving_each_teacher(): void
    {
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'Room', 'capacity' => 4, 'is_active' => true]);
        $subjects = fn () => array_map(fn ($id) => ['subject_id' => $id, 'teacher_id' => $this->makeTeacher()->id, 'room_id' => $roomId,
            'start_time' => '17:00', 'planned_dates' => [today()->addDays(3)->toDateString()]], [1, 2]);
        $first = $subjects();
        $first[1]['teacher_id'] = $first[0]['teacher_id'];
        $this->createPackage(1, 'one_on_two', $first)->assertCreated();
        $second = $subjects();
        $this->createPackage(1, 'one_on_two', $second)->assertConflict()->assertJsonPath('conflicts.0.type', 'room_capacity');
        self::assertSame(1, CoursePackage::count());
        DB::table('rooms')->where('id', $roomId)->update(['capacity' => 5]);
        $this->createPackage(1, 'one_on_two', $second)->assertCreated();
    }

    public function test_weekly_siblings_with_different_durations_only_share_seats_while_present(): void
    {
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'Room', 'capacity' => 2, 'is_active' => true]);
        $start = today()->addDays(4);
        $subjects = array_map(fn ($id) => ['subject_id' => $id, 'teacher_id' => $this->makeTeacher()->id, 'room_id' => $roomId,
            'start_time' => '17:00', 'duration_hours' => $id, 'start_date' => $start->toDateString(), 'days_of_week' => [$start->dayOfWeekIso]], [1, 2]);
        $this->createPackage(1, 'one_on_two', $subjects)->assertConflict()->assertJsonPath('conflicts.0.type', 'room_capacity');
        $subjects[1]['start_time'] = '18:00';
        $this->createPackage(2, 'one_on_two', $subjects)->assertCreated();
        self::assertSame(2, ClassSession::where('SessionDate', $start->toDateString())->count());
    }

    public function test_hand_picked_dates_refuse_a_teacher_already_teaching_another_student(): void
    {
        $teacher = $this->makeTeacher(1);
        $subjects = [
            ['subject_id' => 1, 'teacher_id' => $teacher->id, 'start_time' => '17:00', 'planned_dates' => [Carbon::today()->addDays(4)->toDateString()]],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher(1)->id],
        ];
        $this->createPackage(4, 'one_on_one', $subjects)->assertStatus(201);
        $this->createPackage(4, 'one_on_one', $subjects)->assertStatus(409);
    }
}
