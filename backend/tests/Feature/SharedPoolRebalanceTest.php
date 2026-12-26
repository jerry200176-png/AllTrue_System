<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Founder 2026-12-11: one button re-plans a shared count pool so its subjects alternate by date instead of one taking every lesson. */
class SharedPoolRebalanceTest extends TestCase
{
    use RefreshDatabase;

    /** Math planned the whole pool (10), English has nothing; Math's first lesson is a contract exception. */
    private function lopsidedPool(): array
    {
        $user = User::create(['LoginName' => 'dir-rb-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000001]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $teacher = User::create(['LoginName' => 't-rb-' . uniqid() . '@test.com', 'Name' => '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => 911000001]);
        $student = Student::create(['name' => '共用學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'Math', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
        ]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $start = Carbon::today()->addDays(7)->startOfWeek()->toDateString();
        $pkgId = $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => '共用方案', 'total_sessions' => 10, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $start, 'day_time_slots' => [['weekday' => 1, 'start_time' => '16:00']]],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $start, 'day_time_slots' => [['weekday' => 3, 'start_time' => '16:00']]],
            ],
        ])->assertStatus(201)->json('package_id');
        [$math, $english] = StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get()->all();
        $future = fn (StudentClass $c) => ClassSession::where('StudentClassID', $c->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->get();
        $this->assertSame([5, 5], [$future($math)->count(), $future($english)->count()]);

        // The imbalance seen in production: English lost its lessons, Math planned the whole pool.
        $mathFirst = $future($math)->first();
        $englishWeekly = $future($english)->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all();
        ClassSession::where('StudentClassID', $english->ID)->delete();
        $last = Carbon::parse($future($math)->last()->SessionDate);
        for ($i = 1; $i <= 5; $i++) {
            ClassSession::create(['StudentClassID' => $math->ID, 'SessionDate' => $last->copy()->addWeeks($i)->toDateString(),
                'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled']);
        }
        // A lesson that cannot move: a contract exception keeps its place.
        $mathFirst->forceFill(['IsContractException' => 1])->save();
        $this->assertSame([10, 0], [$future($math)->count(), $future($english)->count()]);

        return [$api, $pkgId, $math, $english, $future, $mathFirst, $englishWeekly, $last];
    }

    public function test_only_live_shared_count_plans_with_an_automatic_subject_offer_rebalancing(): void
    {
        [$api, $id, $math, $english] = $this->lopsidedPool();
        $data = fn () => collect($api->getJson('/api/v1/student-classes?branch_id=1')->assertOk()->json('data'))
            ->where('PackageID', $id)->pluck('package_can_rebalance')->all();
        $this->assertSame([true, true], $data());
        $math->forceFill(['scheduling_policy' => 'manual_occurrence'])->save();
        $this->assertSame([true, true], $data());
        $english->forceFill(['scheduling_policy' => 'manual_occurrence'])->save();
        $this->assertSame([false, false], $data());
        $english->forceFill(['scheduling_policy' => 'auto_recurrence', 'ScheduleMode' => 'date'])->save();
        $this->assertSame([false, false], $data());
        $english->forceFill(['ScheduleMode' => 'count'])->save();
        DB::table('course_packages')->where('id', $id)->update(['stop' => 1]);
        $this->assertSame([false, false], $data());
        $api->postJson("/api/v1/course-packages/{$id}/rebalance")->assertStatus(409);
    }

    public function test_confirmation_matches_the_exact_preview_even_when_new_row_ids_change(): void
    {
        [$api, $id, $math, $other, $future] = $this->lopsidedPool();
        $url = "/api/v1/course-packages/{$id}/rebalance";
        $before = $future($math)->pluck('id')->all();
        $read = fn () => $api->postJson($url, ['dry_run' => true])->assertOk();
        $preview = $read();
        $version = $preview->json('preview_version');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $version);
        $this->assertSame($version, $read()->json('preview_version'));
        $this->assertSame($before, $future($math)->pluck('id')->all());
        $api->postJson($url, ['preview_version' => $version])->assertOk()->assertJsonPath('dry_run', false)
            ->assertJsonPath('preview_version', $version)->assertJsonPath('subjects', $preview->json('subjects'));
        $this->assertSame([5, 5], [$future($math)->count(), $future($other)->count()]);
        $result = $future($other)->pluck('id')->all();
        $api->postJson($url, ['preview_version' => $version])->assertStatus(409)->assertJsonPath('code', 'pool_changed');
        $this->assertSame($result, $future($other)->pluck('id')->all());
    }

    public function test_same_counts_do_not_allow_a_different_set_of_booking_dates_to_replace_the_preview(): void
    {
        [$api, $id, $math, $other, $future] = $this->lopsidedPool();
        $url = "/api/v1/course-packages/{$id}/rebalance";
        $read = fn () => $api->postJson($url, ['dry_run' => true])->assertOk();
        $preview = $read();
        $other->forceFill(['time' => '14:15:00'])->save();
        $changed = $read();
        $this->assertSame($preview->json('subjects'), $changed->json('subjects'));
        $this->assertNotSame($preview->json('preview_version'), $changed->json('preview_version'));
        $ids = $future($math)->pluck('id')->all();
        $audits = DB::table('schedule_audit_logs')->count();
        foreach ([$preview->json('preview_version'), '', null, ['invalid']] as $invalid) {
            $api->postJson($url, ['preview_version' => $invalid])->assertStatus(409)->assertJsonPath('code', 'pool_changed');
            $this->assertSame($ids, $future($math)->pluck('id')->all());
            $this->assertCount(0, $future($other));
            $this->assertSame($audits, DB::table('schedule_audit_logs')->count());
        }
        $api->postJson($url, ['preview_version' => $changed->json('preview_version')])->assertOk();
        $this->assertSame('14:15', substr((string) $future($other)->first()->StartTime, 0, 5));
    }


    public function test_rebalance_alternates_subjects_previews_without_writing_and_keeps_fixed_lessons(): void
    {
        [$api, $pkgId, $math, $english, $future, $mathFirst, $englishWeekly, $last] = $this->lopsidedPool();
        $rowsBefore = ClassSession::count();

        $preview = $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance", ['dry_run' => true])->assertOk();
        $preview->assertJsonPath('dry_run', true);
        $this->assertSame([[10, 5], [0, 5]], collect($preview->json('subjects'))->map(fn ($s) => [$s['before'], $s['after']])->all());
        $this->assertSame($rowsBefore, ClassSession::count(), 'a preview writes nothing');
        $this->assertSame([10, 0], [$future($math)->count(), $future($english)->count()]);

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 10);
        $this->assertSame([5, 5], [$future($math)->count(), $future($english)->count()]);
        $this->assertTrue(ClassSession::whereKey($mathFirst->id)->exists(), 'the exception lesson stays');
        $this->assertLessThanOrEqual($last->toDateString(), substr((string) $future($math)->last()->SessionDate, 0, 10), 'Math keeps its earliest dates');
        $this->assertSame($englishWeekly, $future($english)->pluck('SessionDate')->map(fn ($d) => substr((string) $d, 0, 10))->all());
    }

    public function test_rebalance_never_deletes_lessons_of_a_subject_it_cannot_plan_again(): void
    {
        [$api, $pkgId, $math, $english, $future] = $this->lopsidedPool();
        // A manually booked subject is never refilled by the weekly fill, so its planned lessons must stay.
        $math->forceFill(['scheduling_policy' => \App\Services\ManualSessionBookingService::POLICY])->save();

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk();
        $this->assertSame([10, 0], [$future($math)->count(), $future($english)->count()]);
    }

    public function test_rebalance_is_refused_for_another_campus_director(): void
    {
        $user = User::create(['LoginName' => 'dir-rb2-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000002]);
        UserCampus::create(['CampusID' => 2, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $student = Student::create(['name' => '他校學生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $pkgId = DB::table('course_packages')->insertGetId(['student_id' => $student->id, 'campus_id' => 1, 'name' => 'x',
            'total_sessions' => 4, 'remaining_sessions' => 4, 'used_sessions' => 0, 'rate' => 500, 'billing_mode' => 'count',
            'created_at' => now(), 'updated_at' => now()]);

        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertStatus(403);
    }

    /**
     * #6673 (in-app #688), frozen on Saturday 2026-12-26 08:00: a renewed pool of 12 with 6 left. Math (Mon + Fri) holds 14 past
     * lessons, more than the pool bought, and nothing planned; English (Wed) holds every planned lesson.
     *
     * @return array{0: static, 1: int, 2: StudentClass, 3: StudentClass}
     */
    private function renewedPool(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 08:00:00', 'Asia/Taipei'));
        [$api, $pkgId, $math, $english] = $this->createPool('2026-12-28', '2026-12-28');
        ClassSession::whereIn('StudentClassID', [$math->ID, $english->ID])->delete();
        StudentClass::whereIn('ID', [$math->ID, $english->ID])->update(['StartDate' => '2026-10-19']);
        for ($i = 0; $i < 14; $i++) {
            $day = Carbon::parse('2026-10-19')->addWeeks(intdiv($i, 2))->addDays($i % 2 * 4)->toDateString();
            $id = $this->lesson($math, $day, $i < 8 ? 'attended' : 'completed')->id;
            $i < 4 ? $this->debit($pkgId, $math, $id) : null;
        }
        foreach (['2026-11-25', '2026-12-02'] as $day) {
            $this->debit($pkgId, $english, $this->lesson($english, $day, 'attended')->id);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->lesson($english, Carbon::parse('2026-12-30')->addWeeks($i)->toDateString());
        }
        DB::table('course_packages')->where('id', $pkgId)->update(['used_sessions' => 6, 'remaining_sessions' => 6]);

        return [$api, $pkgId, $math, $english];
    }

    /** A 12-lesson pool: Math on Monday and Friday, English on Wednesday, all 16:00-17:00. */
    private function createPool(string $mathStart, string $englishStart): array
    {
        $user = User::create(['LoginName' => 'dir-6673-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000003]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $teacher = User::create(['LoginName' => 't-6673-' . uniqid() . '@test.com', 'Name' => '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => 911000003]);
        $student = Student::create(['name' => '續課共用生', 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'Math', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
        ]);
        $api = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
        $pkgId = $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => '共用方案12堂', 'total_sessions' => 12, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $mathStart,
                    'day_time_slots' => [['weekday' => 1, 'start_time' => '16:00'], ['weekday' => 5, 'start_time' => '16:00']]],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $englishStart,
                    'day_time_slots' => [['weekday' => 3, 'start_time' => '16:00']]],
            ],
        ])->assertStatus(201)->json('package_id');

        return [$api, $pkgId, ...StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get()->all()];
    }

    private function lesson(StudentClass $course, string $date, string $status = 'scheduled', string $start = '16:00', array $extra = []): ClassSession
    {
        return ClassSession::create($extra + ['StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => "{$start}:00",
            'EndTime' => Carbon::parse($start)->addHour()->format('H:i:s'), 'Status' => $status]);
    }

    private function debit(int $pkgId, StudentClass $course, int $lessonId): void
    {
        DB::table('package_session_ledger')->insert(['package_id' => $pkgId, 'student_class_id' => $course->ID,
            'class_session_id' => $lessonId, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<string> every planned lesson as "m-d H:i-H:i" */
    private function plan(StudentClass $course): array
    {
        return ClassSession::where('StudentClassID', $course->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->orderBy('StartTime')->get()
            ->map(fn (ClassSession $s): string => substr((string) $s->SessionDate, 5, 5) . ' ' . substr((string) $s->StartTime, 0, 5) . '-' . substr((string) $s->EndTime, 0, 5))->all();
    }

    /** @return list<string> */
    private function at16(string ...$days): array
    {
        return array_map(static fn (string $day): string => "{$day} 16:00-17:00", $days);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_rebalance_fills_member_whose_historical_rows_exceed_package_total_sessions(): void
    {
        [$api, $pkgId, $math, $english] = $this->renewedPool();
        $rows = DB::table('ClassSession')->orderBy('id')->get()->toJson();

        $preview = $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance", ['dry_run' => true])->assertOk()
            ->assertJson(['remaining_sessions' => 6, 'planned_after' => 6, 'shortfall_reason' => null]);
        $this->assertSame([[0, 4], [6, 2]], collect($preview->json('subjects'))->map(fn ($s) => [$s['before'], $s['after']])->all());
        $this->assertSame($rows, DB::table('ClassSession')->orderBy('id')->get()->toJson(), 'a preview writes nothing');

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 6);
        // Only weekly days: nothing on today, a Saturday.
        $this->assertSame($this->at16('12-28', '01-01', '01-04', '01-08'), $this->plan($math));
        $this->assertSame($this->at16('12-30', '01-06'), $this->plan($english));
        $this->assertSame(0, ClassSession::where('Status', 'cancelled')->count(), 'no added lesson is cancelled again');
        $this->assertSame(14, ClassSession::where('StudentClassID', $math->ID)->whereIn('Status', ['attended', 'completed'])->count());

        // One subject on its own takes what the pool has unplanned, once.
        DB::table('course_packages')->where('id', $pkgId)->update(['total_sessions' => 15, 'remaining_sessions' => 9]);
        StudentClass::whereIn('ID', [$math->ID, $english->ID])->update(['SessionCount' => 15, 'PackageTotalSessions' => 15]);
        foreach ([1, 2] as $run) {
            app(\App\Services\Scheduling\ContractSessionSchedule::class)->extendSessionsIfNeeded($math->fresh(), 15);
            $this->assertSame($this->at16('12-28', '01-01', '01-04', '01-08', '01-11', '01-15', '01-18'), $this->plan($math), "run {$run}");
        }
        $this->assertSame(0, ClassSession::where('Status', 'cancelled')->count());
    }

    /** Today's lesson and a hand-booked one keep their place and use the budget; a cancelled slot stays cancelled. */
    public function test_rebalance_keeps_todays_hand_booked_and_cancelled_lessons(): void
    {
        [$api, $pkgId, $math, $english] = $this->renewedPool();
        $kept = [
            $this->lesson($english, '2026-12-26', 'scheduled', '20:00'),
            $this->lesson($math, '2026-12-27', 'scheduled', '10:00', ['IsContractException' => 1]),
            $this->lesson($math, '2026-12-28', 'cancelled'),
        ];

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 6);
        $this->assertSame(['12-27 10:00-11:00', ...$this->at16('01-01', '01-04')], $this->plan($math));
        $this->assertSame(['12-26 20:00-21:00', ...$this->at16('12-30', '01-06')], $this->plan($english));
        $this->assertSame(['scheduled', 'scheduled', 'cancelled'], array_map(fn (ClassSession $s): string => $s->fresh()->Status, $kept));
        $this->assertSame(1, ClassSession::where('Status', 'cancelled')->count());
        $this->assertSame(1, ClassSession::where('StudentClassID', $math->ID)->whereDate('SessionDate', '2026-12-28')->count());
    }

    /** The contract's own first day is a lesson whatever weekday it is, so a rebalance keeps it; no other off-pattern day appears. */
    public function test_rebalance_keeps_a_first_lesson_off_the_weekly_pattern(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-26 08:00:00', 'Asia/Taipei'));
        [$api, $pkgId, $math, $english] = $this->createPool('2026-12-29', '2026-12-30');
        $before = [$this->plan($math), $this->plan($english)];
        $this->assertSame($this->at16('12-29')[0], $before[0][0], 'Math starts on a Tuesday');

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 12);
        $this->assertSame($before, [$this->plan($math), $this->plan($english)]);
    }

    /** Changing the total moves the pool's own end only: a subject's row count (past the total) cancels nothing. */
    public function test_a_changed_total_adds_or_trims_at_the_pools_end(): void
    {
        [$api, $pkgId, $math, $english] = $this->renewedPool();
        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk();

        $api->putJson("/api/v1/course-packages/{$pkgId}", ['total_sessions' => 15])->assertOk();
        $this->assertSame($this->at16('12-28', '01-01', '01-04', '01-08', '01-11', '01-15'), $this->plan($math));
        $this->assertSame($this->at16('12-30', '01-06', '01-13'), $this->plan($english));
        $this->assertSame(0, ClassSession::where('Status', 'cancelled')->count());

        $api->putJson("/api/v1/course-packages/{$pkgId}", ['total_sessions' => 13])->assertOk();
        $this->assertSame($this->at16('12-28', '01-01', '01-04', '01-08', '01-11'), $this->plan($math));
        $this->assertSame($this->at16('12-30', '01-06'), $this->plan($english));
        $this->assertSame(2, ClassSession::where('Status', 'cancelled')->count());
    }

    /** A lesson marked "not held" by the real endpoint is not planned again, and the answer says so. */
    public function test_rebalance_explains_shortfall_when_not_held_lessons_reduce_budget(): void
    {
        [$api, $pkgId, $math, $english] = $this->renewedPool();
        $past = $this->lesson($math, '2026-12-21');
        $ask = ['class_session_ids' => [$past->id], 'reason' => '當天停課'];
        $token = $api->postJson('/api/v1/admin/lessons/mark-not-held', $ask)->assertOk()->json('preview_token');
        $api->postJson('/api/v1/admin/lessons/mark-not-held', $ask + ['dry_run' => false, 'preview_token' => $token,
            'confirmations' => [['class_session_id' => $past->id, 'basis' => 'director_statement', 'basis_note' => '主任確認']]])
            ->assertOk()->assertJsonPath('data.0.after.status', 'cancelled');
        $isMarked = function () use ($past): bool {
            $row = ClassSession::findOrFail($past->id);
            \App\Services\Scheduling\LessonNotHeld::flag([$row]);

            return $row->Status === 'cancelled' && $row->notHeld === true;
        };
        $this->assertTrue($isMarked());
        $state = fn (): array => array_map(fn (string $t): string => DB::table($t)->get()->toJson(), ['ClassSession', 'schedule_audit_logs', 'package_session_ledger', 'StudentClass']);
        $before = $state();

        $preview = $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance", ['dry_run' => true])->assertOk()
            ->assertJson(['remaining_sessions' => 6, 'planned_after' => 5, 'not_held_sessions' => 1]);
        $this->assertStringContainsString('1 堂已標記「未上課不補課」', (string) $preview->json('shortfall_reason'));
        $this->assertSame($before, $state(), 'a preview writes nothing');

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 5);
        $this->assertSame($this->at16('12-28', '01-01', '01-04'), $this->plan($math));
        $this->assertSame($this->at16('12-30', '01-06'), $this->plan($english));
        $this->assertTrue($isMarked(), 'the mark survives');
    }
}
