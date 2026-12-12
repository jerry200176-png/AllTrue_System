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

    private function manualPackage(int $total = 8, string $type = 'one_on_one'): array
    {
        $res = $this->createPackage($total, $type, array_map(fn ($id) => [
            'subject_id' => $id, 'teacher_id' => $this->makeTeacher()->id, 'duration_hours' => 1,
            'start_time' => '17:00', 'scheduling_policy' => 'manual_occurrence',
        ], [1, 2]))->assertCreated();
        $id = $res->json('package_id');
        $members = StudentClass::where('PackageID', $id)->orderBy('ID')->get();

        return ["/api/v1/course-packages/{$id}/manual-sessions/batch", $members, CoursePackage::findOrFail($id)];
    }

    private function slot(StudentClass $member, int $week = 0, string $time = '17:00'): array
    {
        return ['student_class_id' => (int) $member->ID, 'date' => today()->addDays(3)->addWeeks($week)->toDateString(), 'start_time' => $time];
    }

    private function preview(string $url, array $sessions): array
    {
        $preview = $this->postJson($url.'-check', compact('sessions'))->assertOk()->assertJsonPath('can_book', true);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $preview->json('preview_digest'));

        return ['sessions' => $sessions, 'preview_digest' => $preview->json('preview_digest')];
    }

    public function test_existing_package_alternating_batch_is_atomic_replay_safe_and_releases_a_cancelled_slot(): void
    {
        [$url, $members, $package] = $this->manualPackage();
        self::assertSame(['manual_occurrence'], $members->pluck('scheduling_policy')->unique()->values()->all());
        $sessions = array_map(fn ($week) => $this->slot($members[$week % 2], $week), range(0, 7));
        $payload = $this->preview($url, $sessions);
        $rows = ClassSession::whereIn('StudentClassID', $members->pluck('ID'));
        self::assertSame(0, $rows->count());
        self::assertSame('17:00', substr($members[0]->time, 0, 5));
        $this->getJson('/api/v1/course-packages/'.$package->id)->assertOk()
            ->assertJsonPath('manual_batch_limit', 52)->assertJsonPath('members.0.start_date', today()->toDateString());
        $this->getJson('/api/v1/student-classes?branch_id=1&student_id='.$package->student_id)->assertOk()
            ->assertJsonFragment(['PackageID' => $package->id, 'scheduling_policy' => 'manual_occurrence']);
        $bill = fn () => collect($this->getJson('/api/v1/alerts/tuition?branch_id=1')->assertOk()->json())
            ->where('package_id', $package->id)->sole();
        $before = $bill();
        self::assertEqualsCanonicalizing($members->pluck('ID')->all(), $before['member_class_ids']);
        $this->getJson('/api/v1/alerts/tuition-slip/'.$before['id'])->assertOk()->assertJsonPath('charge', 12000);
        $invoices = DB::table('Invoice')->count();
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('created_count', 8)->assertJsonPath('available_sessions', 0);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('created_count', 0)->assertJsonPath('replayed', true);
        foreach ($members as $member) {
            self::assertSame(4, (clone $rows)->where('StudentClassID', $member->ID)->count());
        }
        self::assertSame(8, DB::table('schedule_audit_logs')->whereIn('session_id', $rows->pluck('id'))->where('action_type', 'create')->count());
        $this->postJson($url.'-check', ['sessions' => [$this->slot($members[0], 8)]])->assertOk()
            ->assertJsonPath('can_book', false)->assertJsonPath('conflicts.0.code', 'package_full');
        $fourth = (clone $rows)->whereDate('SessionDate', $sessions[3]['date'])->sole();
        $this->patchJson('/api/v1/class-sessions/'.$fourth->id, ['status' => 'cancelled'])->assertOk();
        self::assertSame(7, (clone $rows)->where('Status', 'scheduled')->count());
        $this->postJson($url, $payload)->assertConflict();
        $replace = $this->preview($url, [$this->slot($members[0], 3)]);
        $this->postJson($url, $replace)->assertCreated()->assertJsonPath('available_sessions', 0);
        self::assertSame(8, (clone $rows)->where('Status', 'scheduled')->count());
        self::assertSame('cancelled', $fourth->fresh()->Status);
        self::assertSame($invoices, DB::table('Invoice')->count());
        $after = $bill();
        self::assertSame([$before['id'], $before['charge']], [$after['id'], $after['charge']]);
        self::assertSame(8, $package->fresh()->computeRemainingFromLedger());
        self::assertSame(0, DB::table('package_session_ledger')->where('package_id', $package->id)->count());
    }

    public function test_batch_checks_each_row_and_rejects_a_changed_preview_or_a_late_conflict_without_writing(): void
    {
        [$url, $members] = $this->manualPackage(2);
        $a = $this->slot($members[0]);
        $b = $this->slot($members[1], 1);
        $this->postJson($url.'-check', ['sessions' => [$a, $this->slot($members[1], 0, '17:15')]])
            ->assertOk()->assertJsonPath('can_book', false)->assertJsonPath('conflicts.0.index', 1);
        $this->postJson($url.'-check', ['sessions' => [$a, $a]])->assertOk()->assertJsonPath('can_book', false);
        $this->postJson($url.'-check', ['sessions' => [$a, $b, $this->slot($members[1], 2)]])
            ->assertOk()->assertJsonPath('conflicts.0.index', 2)->assertJsonPath('conflicts.0.code', 'package_full');
        $payload = $this->preview($url, [$a, $b]);
        $this->postJson($url, ['sessions' => [$a]])->assertUnprocessable();
        $this->postJson($url, ['sessions' => [$a, $this->slot($members[1], 2)]] + $payload)->assertConflict();
        $other = $members[1]->replicate();
        $other->PackageID = null;
        $other->StudentID = $this->makeStudent(2)->id;
        $other->save();
        ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => $b['date'], 'StartTime' => '17:00:00',
            'EndTime' => '18:00:00', 'Status' => 'scheduled']);
        self::assertSame(2, $other->teachingCampusId());
        self::assertSame(['cross_campus'], array_column(app(\App\Services\ScheduleGuardService::class)
            ->validateCourseOccurrence($members[1], 1, $b['date'], '17:00', '18:00'), 'type'));
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('conflicts.0.index', 1)
            ->assertJsonPath('conflicts.0.date', $b['date'])->assertJsonPath('conflicts.0.code', 'cross_campus');
        self::assertSame(0, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
    }

    public function test_aborting_the_second_insert_rolls_back_the_first_lesson_and_its_audit(): void
    {
        [$url, $members] = $this->manualPackage();
        $payload = $this->preview($url, [$this->slot($members[0]), $this->slot($members[1], 1)]);
        $before = DB::table('schedule_audit_logs')->count();
        $writes = 0;
        DB::connection()->beforeExecuting(function ($sql) use (&$writes) {
            if (str_contains(strtolower($sql), 'insert into `classsession`') && ++$writes === 2) {
                abort(409, 'Synthetic conflict during materialization');
            }
        });
        $this->postJson($url, $payload)->assertConflict();
        self::assertSame(2, $writes);
        self::assertSame(0, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
        self::assertSame($before, DB::table('schedule_audit_logs')->count());
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('created_count', 2);
    }

    public function test_group_siblings_share_only_an_exact_slot_and_one_credit(): void
    {
        [$url, $members] = $this->manualPackage(1, 'one_on_two');
        $a = $this->slot($members[0]);
        $this->postJson($url.'-check', ['sessions' => [$a, $this->slot($members[1], 0, '17:30')]])
            ->assertOk()->assertJsonPath('conflicts.0.code', 'draft_overlap');
        $sessions = [$a, $this->slot($members[1])];
        $preview = $this->postJson($url.'-check', compact('sessions'))->assertOk()
            ->assertJsonPath('slot_count', 1)->assertJsonPath('available_sessions', 0);
        $this->postJson($url, compact('sessions') + ['preview_digest' => $preview->json('preview_digest')])
            ->assertCreated()->assertJsonPath('created_count', 2)->assertJsonPath('available_sessions', 0);
        self::assertSame(2, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
    }

    public function test_group_draft_needs_one_seat_per_teacher_before_and_after_preview(): void
    {
        [$url, $members] = $this->manualPackage(1, 'one_on_two');
        $roomId = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'Room', 'capacity' => 2, 'is_active' => true]);
        StudentClass::whereIn('ID', $members->pluck('ID'))->update(['room_id' => $roomId]);
        $sessions = [$this->slot($members[0]), $this->slot($members[1])];
        $this->postJson($url.'-check', compact('sessions'))->assertOk()->assertJsonPath('can_book', false);
        $room = DB::table('rooms')->where('id', $roomId);
        $room->update(['capacity' => 3]);
        $payload = $this->preview($url, $sessions);
        $room->update(['capacity' => 2]);
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('can_book', false);
        self::assertSame(0, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
        $room->update(['capacity' => 3]);
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('created_count', 2);
    }

    public function test_joining_an_existing_group_lesson_is_free_only_at_its_exact_time_and_campus_and_still_needs_a_seat(): void
    {
        [$url, $members, $package] = $this->manualPackage(1, 'one_on_two');
        $room = DB::table('rooms')->insertGetId(['campus_id' => 1, 'name' => 'Room', 'capacity' => 2, 'is_active' => true]);
        StudentClass::whereIn('ID', $members->pluck('ID'))->update(['room_id' => $room]);
        $first = $this->slot($members[0]);
        $this->postJson($url, $this->preview($url, [$first]))->assertCreated();
        $second = $this->slot($members[1]);
        $check = fn ($s) => $this->postJson($url.'-check', ['sessions' => [$s]])->assertOk();
        $check($second)->assertJsonPath('conflicts.0.code', 'schedule_conflict');
        DB::table('rooms')->where('id', $room)->update(['capacity' => 3]);
        $check($first)->assertJsonPath('can_book', false);
        $check($this->slot($members[1], 0, '17:30'))->assertJsonPath('can_book', false);
        $check($this->slot($members[1], 1))->assertJsonPath('conflicts.0.code', 'package_full');
        $members[0]->forceFill(['teaching_campus_id' => 2])->save();
        $check($second)->assertJsonPath('can_book', false);
        $members[0]->forceFill(['teaching_campus_id' => null])->save();
        $this->getJson('/api/v1/course-packages/'.$package->id)->assertOk()->assertJsonPath('manual_available_sessions', 0)
            ->assertJsonPath('manual_group_slots.0.date', $first['date'])->assertJsonPath('manual_group_slots.0.start_time', '17:00');
        $this->postJson($url, $this->preview($url, [$second]))->assertCreated()->assertJsonPath('available_sessions', 0);
        self::assertSame(1, app(\App\Services\SharedPackagePlanningService::class)->summarize($package)['future_planned_sessions']);
    }

    public function test_joining_a_cancelled_or_moved_lesson_never_turns_into_spending_the_freed_credit(): void
    {
        [$url, $members, $package] = $this->manualPackage(1, 'one_on_two');
        $first = $this->slot($members[0]);
        $this->postJson($url, $this->preview($url, [$first]))->assertCreated();
        $row = ClassSession::where('StudentClassID', $members[0]->ID)->sole();
        $this->getJson('/api/v1/course-packages/'.$package->id)->assertOk()->assertJsonPath('manual_group_slots.0.session_id', $row->id);
        $second = $this->slot($members[1]);
        $sessions = [$second + ['join_session_id' => $row->id]];
        $payload = $this->preview($url, $sessions);
        $this->postJson($url.'-check', ['sessions' => [$second + ['join_session_id' => $row->id + 1]]])
            ->assertOk()->assertJsonPath('conflicts.0.code', 'join_changed');
        $this->patchJson('/api/v1/class-sessions/'.$row->id, ['status' => 'cancelled'])->assertOk();
        self::assertSame('cancelled', $row->fresh()->Status);
        $this->postJson($url, $payload)->assertConflict()->assertJsonPath('conflicts.0.code', 'join_changed');
        $this->postJson($url.'-check', compact('sessions'))->assertOk()->assertJsonPath('available_sessions', 1)
            ->assertJsonPath('can_book', false)->assertJsonPath('conflicts.0.index', 0)->assertJsonPath('conflicts.0.code', 'join_changed');
        $row->refresh()->update(['Status' => 'scheduled', 'SessionDate' => $this->slot($members[0], 1)['date']]);
        $this->postJson($url.'-check', compact('sessions'))->assertOk()->assertJsonPath('conflicts.0.code', 'join_changed');
        self::assertSame(0, ClassSession::where('StudentClassID', $members[1]->ID)->count());
        $row->update(['SessionDate' => $first['date']]);
        $this->postJson($url, $this->preview($url, $sessions))->assertCreated()->assertJsonPath('available_sessions', 0);
    }

    public function test_ended_weekly_member_still_reserves_its_credit_for_an_empty_manual_sibling(): void
    {
        $start = Carbon::yesterday();
        $id = $this->createPackage(2, 'one_on_one', [
            ['subject_id' => 1, 'teacher_id' => $this->makeTeacher()->id, 'start_date' => $start->toDateString(),
                'days_of_week' => [$start->dayOfWeekIso], 'start_time' => '10:00'],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher()->id, 'scheduling_policy' => 'manual_occurrence'],
        ])->assertCreated()->json('package_id');
        $members = StudentClass::where('PackageID', $id)->get();
        self::assertSame(2, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
        $course = $members->firstWhere('scheduling_policy', 'manual_occurrence');
        $this->postJson("/api/v1/course-packages/{$id}/manual-sessions/batch-check", ['sessions' => [$this->slot($course)]])
            ->assertOk()->assertJsonPath('conflicts.0.code', 'package_full');
        $this->getJson('/api/v1/course-packages/'.$id)->assertOk()->assertJsonPath('manual_available_sessions', 0);
    }

    public function test_manual_allowance_counts_group_history_once_even_when_the_ledger_debit_arrives_later(): void
    {
        [$url, $members, $package] = $this->manualPackage(3, 'one_on_two');
        $first = null;
        foreach ($members as $member) {
            foreach (['completed', 'scheduled'] as $day => $status) {
                $lesson = ClassSession::create(['StudentClassID' => $member->ID, 'SubjectID' => $member->SubjectID,
                    'SessionDate' => today()->subDays($day + 1)->toDateString(), 'StartTime' => '17:00', 'EndTime' => '18:00', 'Status' => $status]);
                $first ??= $lesson;
            }
        }
        $show = fn () => $this->getJson('/api/v1/course-packages/'.$package->id)->assertOk()->assertJsonPath('manual_available_sessions', 1);
        $show()->assertJsonPath('remaining_sessions', 3);
        \App\Services\PackageDeductionService::deductUnderSlotRule($package->id, $first->StudentClassID, $first->id);
        $show()->assertJsonPath('remaining_sessions', 2);
        $payload = $this->preview($url, [$this->slot($members[0])]);
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('available_sessions', 0);
        $this->postJson($url.'-check', ['sessions' => [$this->slot($members[1], 1)]])->assertOk()->assertJsonPath('can_book', false);
    }

    public function test_a_retry_cannot_recreate_a_moved_or_cancelled_session_or_report_a_changed_duration_as_success(): void
    {
        [$url, $members] = $this->manualPackage();
        $sessions = [$this->slot($members[0])];
        $payload = $this->preview($url, $sessions);
        $this->postJson($url, $payload)->assertCreated();
        $session = ClassSession::where('StudentClassID', $members[0]->ID)->sole();
        $session->update(['EndTime' => '19:30:00']);
        $this->postJson($url, $payload)->assertConflict();
        $session->update(['EndTime' => '18:00:00', 'SessionDate' => today()->addDays(5)->toDateString()]);
        $moved = $sessions;
        $moved[0]['date'] = today()->addDays(5)->toDateString();
        $this->postJson($url, ['sessions' => $moved] + $payload)->assertConflict();
        $session->update(['SessionDate' => today()->addDays(5), 'Status' => 'cancelled']);
        $this->postJson($url, $payload)->assertConflict();
        self::assertSame(1, ClassSession::where('StudentClassID', $members[0]->ID)->count());
        $this->postJson($url, $this->preview($url, $sessions))->assertCreated();
    }

    public function test_leave_and_schedule_only_makeup_conflicts_point_to_the_affected_date(): void
    {
        [$url, $members] = $this->manualPackage();
        $course = $members[0];
        $sessions = [$this->slot($course), $this->slot($course, 1), $this->slot($course, 2)];
        ClassSession::create(['StudentClassID' => $course->ID, 'SubjectID' => $course->SubjectID, 'SessionDate' => $sessions[1]['date'],
            'StartTime' => '17:00', 'EndTime' => '18:00', 'Status' => 'leave']);
        $other = $course->replicate();
        $other->PackageID = null;
        $other->TeacherID = $this->makeTeacher()->id;
        $other->save();
        DB::table('schedules')->insert([
            'student_id' => $course->StudentID, 'student_course_id' => $other->ID, 'teacher_id' => $other->TeacherID, 'branch_id' => 1,
            'schedule_date' => $sessions[2]['date'], 'day_of_week' => 2, 'subject' => 'synthetic',
            'start_time' => '17:00', 'end_time' => '18:00', 'duration_hours' => 1, 'class_type' => 'one_on_one',
            'status' => 'scheduled', 'type' => 'makeup', 'deduction' => 0,
        ]);
        $this->postJson($url.'-check', compact('sessions'))->assertOk()
            ->assertJsonPath('conflicts.0.index', 1)->assertJsonPath('conflicts.1.index', 2);
    }

    public function test_batch_rejects_a_changed_duration_campus_or_inactive_package_without_new_lessons(): void
    {
        [$url, $members, $package] = $this->manualPackage();
        $payload = $this->preview($url, [$this->slot($members[0])]);
        $members[0]->update(['SessionDuration' => 120]);
        $this->postJson($url, $payload)->assertConflict();
        $members[0]->update(['SessionDuration' => 60]);
        $package->update(['stop' => true]);
        $this->postJson($url, $payload)->assertUnprocessable();
        $package->update(['stop' => false, 'billing_mode' => 'date']);
        $this->postJson($url, $payload)->assertUnprocessable();
        $package->update(['billing_mode' => 'count', 'campus_id' => 2]);
        $this->postJson($url, $payload)->assertForbidden();
        self::assertSame(0, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
    }

    public function test_batch_only_accepts_future_single_day_slots_and_reports_the_affected_date(): void
    {
        [$url, $members] = $this->manualPackage();
        $a = $this->slot($members[0]);
        $this->postJson($url.'-check', ['sessions' => [['date' => '2026-02-30'] + $a]])->assertUnprocessable();
        $this->postJson($url.'-check', ['sessions' => [['teacher_id' => 1] + $a]])->assertUnprocessable();
        $this->postJson($url.'-check', ['sessions' => array_fill(0, 53, $a)])->assertUnprocessable();
        $this->postJson($url.'-check', ['sessions' => [
            ['date' => today()->subDay()->toDateString()] + $a, ['start_time' => '23:30'] + $a,
            ['date' => today()->addDays(731)->toDateString()] + $a,
        ]])->assertOk()->assertJsonPath('can_book', false)->assertJsonCount(3, 'conflicts')
            ->assertJsonPath('conflicts.1.date', $a['date'])->assertJsonMissingPath('preview_digest');
    }

    public function test_an_explicit_manual_subject_cannot_also_have_a_fixed_weekly_slot(): void
    {
        $this->createPackage(4, 'one_on_one', [
            ['subject_id' => 1, 'teacher_id' => $this->makeTeacher()->id, 'days_of_week' => [1], 'scheduling_policy' => 'manual_occurrence'],
            ['subject_id' => 2, 'teacher_id' => $this->makeTeacher()->id],
        ])->assertUnprocessable();
        self::assertSame(0, CoursePackage::count());
    }

    public function test_batch_does_not_cross_campuses_or_contracts_or_change_a_weekly_subject(): void
    {
        [$url, $members] = $this->manualPackage();
        [, $others] = $this->manualPackage();
        $a = $this->slot($members[0]);
        $this->postJson($url.'-check', ['sessions' => [$this->slot($others[0])]])->assertUnprocessable();
        $payload = $this->preview($url, [$a]);
        $members[0]->update(['scheduling_policy' => 'auto_recurrence']);
        $this->postJson($url, $payload)->assertUnprocessable();
        $this->withHeaders($this->headers($this->createDirectorToken([2])));
        $this->postJson($url.'-check', ['sessions' => [$a]])->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
        self::assertSame(0, ClassSession::whereIn('StudentClassID', $members->pluck('ID'))->count());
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
