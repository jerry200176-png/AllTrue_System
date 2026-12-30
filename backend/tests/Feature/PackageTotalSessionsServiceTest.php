<?php

// ABOUTME: Locks what PUT course-packages/{id} answers when the total lesson count changes (cut, raise, shared pool, refusals).
// ABOUTME: Checks PackageTotalSessionsService::preview() names exactly the lessons apply() cancels and writes nothing.

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\PackageTotalSessionsService;
use App\Services\Scheduling\ContractSessionSchedule;
use Carbon\Carbon;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class PackageTotalSessionsServiceTest extends TestCase
{
    use RefreshDatabase;

    private const ACTIVE_EXCLUDES = ['cancelled', 'leave', 'leave_adjusted'];

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function directorApi(): static
    {
        $user = User::create(['LoginName' => 'dir-6850-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000004]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    private function teacher(): User
    {
        return User::create(['LoginName' => 't-6850-' . uniqid() . '@test.com', 'Name' => '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => 911000004]);
    }

    private function student(): Student
    {
        return Student::create(['name' => '總堂數生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    /** One subject, $total weekly Monday lessons already planned, the first $used attended. */
    private function singlePackage(int $total, int $used = 0): array
    {
        $student = $this->student();
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => "總堂數方案{$total}堂", 'billing_mode' => 'count',
            'total_sessions' => $total, 'remaining_sessions' => max(0, $total - $used), 'used_sessions' => $used,
            'rate' => 500, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        DB::table('Subject')->insertOrIgnore([['id' => 1, 'Subject_Name' => 'Subj1', 'School_id' => 1, 'Grade_no' => 1]]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $this->teacher()->id, 'by1' => 1, 'Period' => 4,
            'StartDate' => Carbon::today()->subWeeks($total + 2)->toDateString(), 'TotalHours' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => $total, 'RemainingSessions' => max(0, $total - $used), 'UsedSessions' => $used, 'SessionDuration' => 120,
            'ClassType' => 'one_on_one', 'Rate' => 500, 'rate_unit' => 'session', 'Charge' => 500 * $total, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
            'PackageID' => $pkg->id, 'PackageTotalSessions' => $total, 'PackageName' => $pkg->name, 'week' => 1, 'time' => '16:00',
        ]);
        $base = Carbon::parse($course->StartDate);
        while ($base->dayOfWeekIso !== 1) {
            $base = $base->addDay();
        }
        for ($k = 0; $k < $total; $k++) {
            $lesson = ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $base->copy()->addWeeks($k)->toDateString(),
                'StartTime' => '16:00', 'EndTime' => '18:00', 'Status' => $k < $used ? 'attended' : 'scheduled',
            ]);
            if ($k < $used) {
                $this->debit((int) $pkg->id, $lesson);
            }
        }

        return [$pkg, $course];
    }

    /** A 12-lesson shared pool created through the API: Math on Monday and Friday, English on Wednesday. */
    private function sharedPool(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 08:00:00', 'Asia/Taipei'));
        $api = $this->directorApi();
        $teacherId = $this->teacher()->id;
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'Math', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
        ]);
        $pkgId = $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $this->student()->id, 'branch_id' => 1, 'name' => '共用方案12堂', 'total_sessions' => 12, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacherId, 'duration_hours' => 1, 'start_date' => '2026-12-28',
                    'day_time_slots' => [['weekday' => 1, 'start_time' => '16:00'], ['weekday' => 5, 'start_time' => '16:00']]],
                ['subject_id' => 2, 'teacher_id' => $teacherId, 'duration_hours' => 1, 'start_date' => '2026-12-30',
                    'day_time_slots' => [['weekday' => 3, 'start_time' => '16:00']]],
            ],
        ])->assertStatus(201)->json('package_id');

        return [$api, (int) $pkgId];
    }

    private function debit(int $pkgId, ClassSession $lesson): void
    {
        PackageSessionLedger::create(['package_id' => $pkgId, 'student_class_id' => $lesson->StudentClassID, 'class_session_id' => $lesson->id, 'delta' => -1, 'reason' => 'attendance']);
    }

    private function putTotal(self $api, int $pkgId, int $total): TestResponse
    {
        return $api->putJson("/api/v1/course-packages/{$pkgId}", ['total_sessions' => $total]);
    }

    /** @return list<int> */
    private function cancelledIds(int $pkgId): array
    {
        return ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkgId)->pluck('ID'))
            ->where('Status', 'cancelled')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    private function activeCount(int $pkgId): int
    {
        return ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkgId)->pluck('ID'))
            ->whereNotIn('Status', self::ACTIVE_EXCLUDES)->count();
    }

    /** Every table a total change may touch, as one string. */
    private function snapshot(): string
    {
        return json_encode(array_map(
            static fn (string $table, string $key) => DB::table($table)->orderBy($key)->get()->all(),
            ['ClassSession', 'StudentClass', 'course_packages', 'package_session_ledger'],
            ['id', 'ID', 'id', 'id'],
        ));
    }

    /** @return list<int> */
    private function sessionIds(array $result): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row['session_id'], $result['cancelled_sessions']);
        sort($ids);

        return $ids;
    }

    // ── What the screen gets back (must not change) ──

    public function test_monthly_package_is_refused_with_its_message(): void
    {
        $api = $this->directorApi();
        [$pkg] = $this->singlePackage(4);
        $pkg->billing_mode = 'date';
        $pkg->save();

        $this->putTotal($api, $pkg->id, 8)->assertStatus(422)->assertExactJson(['message' => '月結方案不支援修改總堂數']);
        $this->assertSame(4, (int) $pkg->fresh()->total_sessions);
    }

    public function test_a_total_below_used_lessons_is_refused_with_its_message(): void
    {
        $api = $this->directorApi();
        [$pkg] = $this->singlePackage(8, 5);
        $before = $this->snapshot();

        $this->putTotal($api, $pkg->id, 3)->assertStatus(422)->assertExactJson(['message' => '新總堂數不可小於已使用堂數（5 堂）']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_cut_answers_with_the_lessons_it_cancelled(): void
    {
        $api = $this->directorApi();
        [$pkg, $course] = $this->singlePackage(8, 2);
        $tail = ClassSession::where('StudentClassID', $course->ID)->orderBy('SessionDate')->get()->slice(5)
            ->map(static fn (ClassSession $s): array => ['student_class_id' => (int) $course->ID, 'session_id' => (int) $s->id])->values()->all();

        $res = $this->putTotal($api, $pkg->id, 5)->assertOk()->assertJsonStructure(['message', 'package', 'cancelled_sessions', 'extended_count', 'planning']);

        $this->assertSame('已更新', $res->json('message'));
        $this->assertSame($tail, $res->json('cancelled_sessions'));
        $this->assertSame(0, $res->json('extended_count'));
        $this->assertSame(array_column($tail, 'session_id'), $this->cancelledIds($pkg->id));
        $pkg->refresh();
        $this->assertSame([5, 3], [(int) $pkg->total_sessions, (int) $pkg->remaining_sessions]);
        $course->refresh();
        $this->assertSame([5, 5], [(int) $course->SessionCount, (int) $course->PackageTotalSessions]);
    }

    public function test_a_raise_cancels_nothing_and_counts_the_added_lessons(): void
    {
        $api = $this->directorApi();
        [$pkg] = $this->singlePackage(4);
        $before = $this->activeCount($pkg->id);

        $res = $this->putTotal($api, $pkg->id, 8)->assertOk();

        $this->assertSame([], $res->json('cancelled_sessions'));
        $this->assertSame($this->activeCount($pkg->id) - $before, $res->json('extended_count'));
        $this->assertSame([], $this->cancelledIds($pkg->id));
        $this->assertSame(8, (int) $pkg->fresh()->total_sessions);
    }

    public function test_a_shared_pool_cut_answers_with_the_lessons_trimmed_from_the_pool_end(): void
    {
        [$api, $pkgId] = $this->sharedPool();

        $res = $this->putTotal($api, $pkgId, 10)->assertOk();

        $this->assertCount(2, $res->json('cancelled_sessions'));
        $this->assertSame($this->cancelledIds($pkgId), $this->sessionIds($res->json()));
        $this->assertSame(0, $res->json('extended_count'));
    }

    /** #6612: the plan's stored used counter can lag behind its ledger; the total is checked and recounted against the ledger the screen shows. */
    public function test_a_shared_plan_total_follows_the_ledger_not_the_stored_counter(): void
    {
        [$api, $pkgId] = $this->sharedPool();
        ClassSession::whereIn('StudentClassID', StudentClass::where('PackageID', $pkgId)->pluck('ID'))->orderBy('SessionDate')->limit(5)->get()
            ->each(function (ClassSession $lesson) use ($pkgId): void {
                $lesson->update(['Status' => 'attended']);
                $this->debit($pkgId, $lesson);
            });

        // Stored too low: 0 used, the ledger says 5.
        CoursePackage::whereKey($pkgId)->update(['used_sessions' => 0, 'remaining_sessions' => 12]);
        $before = $this->snapshot();
        $this->putTotal($api, $pkgId, 4)->assertStatus(422)->assertExactJson(['message' => '新總堂數不可小於已使用堂數（5 堂）']);
        $this->assertSame($before, $this->snapshot());

        // Stored too high: 9 used. A total of 7 fits the 5 lessons really used and leaves 2, also for the refill step.
        CoursePackage::whereKey($pkgId)->update(['used_sessions' => 9, 'remaining_sessions' => 3]);
        $seen = null;
        app(PackageTotalSessionsService::class)->preview(CoursePackage::findOrFail($pkgId), 7, static function (CoursePackage $package) use (&$seen): void {
            $seen = [(int) $package->used_sessions, (int) $package->remaining_sessions];
        });
        $this->assertSame([5, 2], $seen);
        $this->putTotal($api, $pkgId, 7)->assertOk()->assertJsonPath('planning.actual_consumed', 5)->assertJsonPath('planning.remaining_sessions', 2);
        $this->assertSame([5, 2], array_values(CoursePackage::findOrFail($pkgId)->only(['used_sessions', 'remaining_sessions'])));
    }

    // ── The shared service ──

    public function test_preview_of_a_cut_names_the_lessons_apply_cancels_and_writes_nothing(): void
    {
        [$pkg] = $this->singlePackage(8, 2);
        $service = app(PackageTotalSessionsService::class);
        $before = $this->snapshot();

        $preview = $service->preview($pkg, 5);

        $this->assertSame($before, $this->snapshot(), 'a preview writes nothing');
        $this->assertSame(8, (int) $pkg->total_sessions, 'the caller\'s package object is left alone');
        $this->assertCount(3, $preview['cancelled_sessions']);

        $applied = $service->apply($pkg, 5);

        $this->assertSame($preview, $applied);
        $this->assertSame($this->cancelledIds($pkg->id), $this->sessionIds($preview));
    }

    public function test_preview_of_a_shared_pool_cut_names_the_lessons_apply_cancels_and_writes_nothing(): void
    {
        [, $pkgId] = $this->sharedPool();
        $pkg = CoursePackage::findOrFail($pkgId);
        $service = app(PackageTotalSessionsService::class);
        $before = $this->snapshot();

        $preview = $service->preview($pkg, 10);

        $this->assertSame($before, $this->snapshot(), 'a preview writes nothing');
        $this->assertCount(2, $preview['cancelled_sessions']);

        $applied = $service->apply($pkg, 10);

        $this->assertSame($preview, $applied);
        $this->assertSame($this->cancelledIds($pkgId), $this->sessionIds($preview));
    }

    public function test_preview_of_a_raise_counts_the_lessons_apply_adds(): void
    {
        [$pkg] = $this->singlePackage(4);
        $service = app(PackageTotalSessionsService::class);
        $before = $this->snapshot();
        $active = $this->activeCount($pkg->id);

        // The edit screen's refill step; the service adds no lessons of its own.
        $refill = static fn (CoursePackage $package, array $members, int $total) => app(ContractSessionSchedule::class)->fillSharedPool($package, $members, $total);

        $preview = $service->preview($pkg, 8, $refill);

        $this->assertSame($before, $this->snapshot(), 'a preview writes nothing');
        $this->assertSame($preview, $service->apply($pkg, 8, 0, $refill));
        $this->assertSame([], $preview['cancelled_sessions']);
        $this->assertGreaterThan(0, $preview['extended_count']);
        $this->assertSame($this->activeCount($pkg->id) - $active, $preview['extended_count']);
    }

    public function test_without_a_refill_step_the_service_adds_no_lessons(): void
    {
        [$pkg, $course] = $this->singlePackage(4);
        $rows = DB::table('ClassSession')->orderBy('id')->get()->toJson();

        $result = app(PackageTotalSessionsService::class)->apply($pkg, 8);

        $this->assertSame(['cancelled_sessions' => [], 'extended_count' => 0], $result);
        $this->assertSame($rows, DB::table('ClassSession')->orderBy('id')->get()->toJson());
        $this->assertSame([8, 8], [(int) $pkg->total_sessions, (int) $course->fresh()->SessionCount]);
    }

    public function test_the_service_refuses_what_the_screen_refuses(): void
    {
        [$pkg] = $this->singlePackage(8, 5);
        $service = app(PackageTotalSessionsService::class);
        $before = $this->snapshot();

        $this->assertSame('新總堂數不可小於已使用堂數（5 堂）', $service->refusal($pkg, 3));
        $this->assertNull($service->refusal($pkg, 5));
        foreach (['preview', 'apply'] as $method) {
            try {
                $service->{$method}($pkg, 3);
                $this->fail("{$method} must refuse");
            } catch (DomainException $e) {
                $this->assertSame('新總堂數不可小於已使用堂數（5 堂）', $e->getMessage());
            }
        }
        $pkg->billing_mode = 'date';
        $this->assertSame('月結方案不支援修改總堂數', $service->refusal($pkg, 9));
        $this->assertSame($before, $this->snapshot());
    }
}
