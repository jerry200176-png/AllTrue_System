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

    /** @param array<string, mixed> $mathSlots */
    private function pool(int $count, array $mathSlots, int $englishStartOffset = 0): array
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
            'student_id' => $student->id, 'branch_id' => 1, 'name' => '共用方案', 'total_sessions' => $count, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $start, ...$mathSlots],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => Carbon::parse($start)->addDays($englishStartOffset)->toDateString(), 'days_of_week' => [3], 'start_time' => '16:00'],
            ],
        ])->assertStatus(201)->json('package_id');
        [$math, $english] = StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get()->all();
        $future = fn (StudentClass $c) => ClassSession::where('StudentClassID', $c->ID)->where('Status', 'scheduled')->orderBy('SessionDate')->get();
        return [$api, $pkgId, $math, $english, $future];
    }

    /** #6671. A shared total follows weekly slots in calendar order, not an equal share per subject. */
    public function test_preview_respects_two_math_slots_for_every_one_english_slot_without_changing_the_shared_total(): void
    {
        [$api, $pkgId, $math, $english, $future] = $this->pool(12, [
            'days_of_week' => [1, 5], 'start_time' => '16:00',
        ], 2); // first English lesson is Wednesday, not an extra lesson on Monday.
        $this->assertSame([8, 4], [$future($math)->count(), $future($english)->count()]);
        // A previous equal split with the correct weekly timetable now on file.
        ClassSession::whereKey($future($math)->slice(-2)->pluck('id')->all())->delete();
        $lastEnglish = Carbon::parse($future($english)->last()->SessionDate);
        foreach ([1, 2] as $i) {
            ClassSession::create(['StudentClassID' => $english->ID, 'SessionDate' => $lastEnglish->copy()->addWeeks($i)->toDateString(),
                'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled']);
        }
        $before = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $account = DB::table('course_packages')->where('id', $pkgId)->first();
        $path = "/api/v1/course-packages/{$pkgId}/rebalance";
        $preview = $api->postJson($path, ['dry_run' => true])->assertOk()->assertJsonPath('dry_run', true);
        $this->assertSame([[6, 8], [6, 4]], collect($preview->json('subjects'))->map(fn ($s) => [$s['before'], $s['after']])->all());
        $this->assertSame($before, DB::table('ClassSession')->orderBy('id')->get()->toJson());
        $api->postJson($path, ['dry_run' => false, 'preview_token' => $preview->json('preview_token')])->assertOk()->assertJsonPath('planned_after', 12);
        $this->assertSame([8, 4], [$future($math)->count(), $future($english)->count()]);
        $this->assertEquals($account, DB::table('course_packages')->where('id', $pkgId)->first());
    }

    public function test_opening_date_off_the_weekly_pattern_counts_as_a_lesson_too(): void
    {
        [, , $math, $english, $future] = $this->pool(12, ['days_of_week' => [1, 5], 'start_time' => '16:00']);
        $this->assertSame([7, 5], [$future($math)->count(), $future($english)->count()]);
    }

    /** Math planned the whole pool (10), English has nothing; Math's first lesson is a contract exception. */
    private function lopsidedPool(): array
    {
        [$api, $pkgId, $math, $english, $future] = $this->pool(10, ['day_time_slots' => [['weekday' => 1, 'start_time' => '16:00']]]);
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
        $version = $preview->json('preview_token');
        $this->assertNotEmpty($version);
        $this->assertSame(\Illuminate\Support\Facades\Crypt::decryptString($version),
            \Illuminate\Support\Facades\Crypt::decryptString($read()->json('preview_token')));
        $this->assertSame($before, $future($math)->pluck('id')->all());
        $api->postJson($url, ['preview_token' => $version])->assertOk()->assertJsonPath('dry_run', false)
            ->assertJsonMissingPath('preview_token')->assertJsonPath('subjects', $preview->json('subjects'));
        $this->assertSame([5, 5], [$future($math)->count(), $future($other)->count()]);
        $result = $future($other)->pluck('id')->all();
        $api->postJson($url, ['preview_token' => $version])->assertStatus(409)->assertJsonPath('code', 'rebalance_changed');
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
        $this->assertSame(array_column($preview->json('subjects'), 'after'), array_column($changed->json('subjects'), 'after'));
        $this->assertNotSame($preview->json('subjects'), $changed->json('subjects'));
        $this->assertNotSame(\Illuminate\Support\Facades\Crypt::decryptString($preview->json('preview_token')),
            \Illuminate\Support\Facades\Crypt::decryptString($changed->json('preview_token')));
        $ids = $future($math)->pluck('id')->all();
        $audits = DB::table('schedule_audit_logs')->count();
        foreach ([$preview->json('preview_token'), '', null, ['invalid'], str_repeat('x', 2049)] as $invalid) {
            $api->postJson($url, ['preview_token' => $invalid])->assertStatus(409)->assertJsonPath('code', 'rebalance_changed');
            $this->assertSame($ids, $future($math)->pluck('id')->all());
            $this->assertCount(0, $future($other));
            $this->assertSame($audits, DB::table('schedule_audit_logs')->count());
        }
        $api->postJson($url, ['preview_token' => $changed->json('preview_token')])->assertOk();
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

        $this->confirmPool($pkgId)->assertOk()->assertJsonPath('planned_after', 10);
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

        $this->confirmPool($pkgId)->assertOk();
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

        $this->confirmPool($pkgId)->assertOk()->assertJsonPath('planned_after', 6);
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

        $this->confirmPool($pkgId)->assertOk()->assertJsonPath('planned_after', 6);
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

        $this->confirmPool($pkgId)->assertOk()->assertJsonPath('planned_after', 12);
        $this->assertSame($before, [$this->plan($math), $this->plan($english)]);
    }

    /** Changing the total moves the pool's own end only: a subject's row count (past the total) cancels nothing. */
    public function test_a_changed_total_adds_or_trims_at_the_pools_end(): void
    {
        [$api, $pkgId, $math, $english] = $this->renewedPool();
        $this->confirmPool($pkgId)->assertOk();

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

        $this->confirmPool($pkgId)->assertOk()->assertJsonPath('planned_after', 5);
        $this->assertSame($this->at16('12-28', '01-01', '01-04'), $this->plan($math));
        $this->assertSame($this->at16('12-30', '01-06'), $this->plan($english));
        $this->assertTrue($isMarked(), 'the mark survives');
    }

    private function confirmPool(int $id): \Illuminate\Testing\TestResponse
    {
        $url = "/api/v1/course-packages/{$id}/rebalance";
        $token = $this->postJson($url, ['dry_run' => true])->assertOk()->json('preview_token');
        return $this->postJson($url, ['dry_run' => false, 'preview_token' => $token]);
    }

    /** A count-only preview looks the same before and after class ends, but the actual teacher list changes. */
    public function test_rebalance_requires_the_same_dates_even_when_subject_counts_match(): void
    {
        [$api, $id, $math] = $this->renewedPool();
        $math->forceFill(['week' => 1, 'week1' => 6, 'week2' => null, 'time1' => '16:00:00', 'duration1' => 60])->save();
        Carbon::setTestNow('2026-12-26 16:40:00');
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $rows = fn () => DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $initial = $rows();
        $preview = $api->postJson($path, ['dry_run' => true])->assertOk()->json();
        $this->assertSame($initial, $rows());
        $this->assertContains('2026-12-26 16:00–17:00', $preview['subjects'][0]['added']);
        $this->assertNotEmpty($preview['subjects'][1]['removed']);
        $this->assertSame('2026-12-26', $preview['today']);
        Carbon::setTestNow('2026-12-26 17:00:00');
        $later = $api->postJson($path, ['dry_run' => true])->assertOk()->json();
        $this->assertSame(array_column($preview['subjects'], 'after'), array_column($later['subjects'], 'after'));
        $this->assertNotSame($preview['subjects'][0]['added'], $later['subjects'][0]['added']);
        $api->postJson($path, ['dry_run' => false, 'preview_token' => $preview['preview_token']])
            ->assertConflict()->assertJsonPath('code', 'rebalance_changed');
        $this->assertSame($initial, $rows());
        $api->postJson($path, ['dry_run' => false, 'preview_token' => $later['preview_token']])->assertOk()
            ->assertJsonPath('subjects', $later['subjects']);
        $this->assertDatabaseMissing('ClassSession', ['StudentClassID' => $math->ID, 'SessionDate' => '2026-12-26']);
    }

    public function test_current_lesson_reaches_teacher_only_after_confirm_and_a_retry_never_replans_twice(): void
    {
        [$api, $id, $math] = $this->renewedPool();
        $math->forceFill(['week' => 1, 'week1' => 6, 'week2' => null, 'time1' => '16:00:00', 'duration1' => 60])->save();
        Carbon::setTestNow('2026-12-26 16:40:00');
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $actor = $this->defaultHeaders['Authorization'];
        $key = bin2hex(random_bytes(16));
        UserCampus::create(['CampusID' => 1, 'UserID' => $math->TeacherID, 'Admin' => 0, 'Approved' => 1]);
        AuthToken::create(['user_id' => $math->TeacherID, 'token' => $key, 'expires_at' => now()->addDay()]);
        $today = fn () => collect($this->withToken($key)->getJson('/api/v1/class-sessions?start=2026-12-26&end=2026-12-26&per_page=500')
            ->assertOk()->json('data'))->where('student_class_id', $math->ID)->values();
        $snapshot = fn ($table) => DB::table($table)->orderBy('id')->get()->toJson();
        $ledger = $snapshot('package_session_ledger');
        $initial = $snapshot('ClassSession');
        $this->assertCount(0, $today());
        $preview = $api->withHeaders(['Authorization' => $actor])->postJson($path, ['dry_run' => true])->assertOk()->json();
        $api->postJson($path, ['dry_run' => false])->assertConflict();
        $this->assertCount(0, $today());
        $this->assertSame($initial, $snapshot('ClassSession'));
        $request = ['dry_run' => false, 'preview_token' => $preview['preview_token']];
        $api->withHeaders(['Authorization' => $actor])->postJson($path, $request)->assertOk();
        $once = $snapshot('ClassSession');
        $api->postJson($path, $request)->assertConflict();
        $this->assertSame($once, $snapshot('ClassSession'));
        $this->assertSame($ledger, $snapshot('package_session_ledger'));
        $rows = $today();
        $this->assertCount(1, $rows);
        $this->assertSame('scheduled', $rows[0]['status']);
        $this->assertSame('16:00', substr($rows[0]['start_time'], 0, 5));
        $this->assertFalse((bool) $rows[0]['subject_review_required']);
    }

    public function test_change_of_teacher_after_preview_refuses_confirmation(): void
    {
        [$api, $id, $math] = $this->renewedPool();
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $request = ['dry_run' => false, 'preview_token' => $api->postJson($path, ['dry_run' => true])->assertOk()->json('preview_token')];
        $before = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $math->forceFill(['TeacherID' => User::create(['Name' => '代課', 'PSW' => 'x', 'type' => 'T', 'LoginName' => 'new@example.invalid', 'phone' => 900000050])->id])->save();
        $api->postJson($path, $request)->assertConflict();
        $api->postJson($path, ['dry_run' => false, 'preview_token' => 'unknown'])->assertConflict();
        $this->assertSame($before, DB::table('ClassSession')->orderBy('id')->get()->toJson());
    }

    public function test_stale_campus_or_a_foreign_member_blocks_both_preview_and_write(): void
    {
        [$api, $id, $math, $english] = $this->renewedPool();
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $body = ['dry_run' => false, 'preview_token' => $api->postJson($path, ['dry_run' => true])->assertOk()->json('preview_token')];
        $initial = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $owner = Student::findOrFail($math->StudentID);
        $owner->forceFill(['CampusID' => 2])->save();
        $api->postJson($path, ['dry_run' => true])->assertForbidden();
        $api->postJson($path, $body)->assertForbidden();
        $owner->forceFill(['CampusID' => 1])->save();
        $other = Student::create(['name' => '測試學生二', 'CampusID' => 2, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $english->forceFill(['StudentID' => $other->id])->save();
        $api->postJson($path, ['dry_run' => true])->assertForbidden();
        $api->postJson($path, $body)->assertForbidden();
        self::assertSame($initial, DB::table('ClassSession')->orderBy('id')->get()->toJson());
    }

    public function test_another_director_or_a_changed_protected_slot_cannot_apply_an_old_preview(): void
    {
        [$api, $id, , $english] = $this->renewedPool();
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $who = $this->defaultHeaders['Authorization'];
        $preview = $api->postJson($path, ['dry_run' => true])->assertOk()->json();
        $body = ['dry_run' => false, 'preview_token' => $preview['preview_token']];
        $director = User::create(['LoginName' => 'director-2@example.invalid', 'Name' => '第二位主任', 'PSW' => 'x', 'type' => 'A', 'phone' => 900000072]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $key = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $key, 'expires_at' => now()->addDay()]);
        $api->withToken($key)->postJson($path, ['dry_run' => true])->assertOk();
        $api->postJson($path, $body)->assertConflict();
        $fixed = ClassSession::where('StudentClassID', $english->ID)->where('Status', 'scheduled')->orderBy('id')->firstOrFail();
        $fixed->forceFill(['IsContractException' => 1])->save();
        $initial = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $api->withHeaders(['Authorization' => $who])->postJson($path, $body)->assertConflict();
        self::assertSame($initial, DB::table('ClassSession')->orderBy('id')->get()->toJson());
    }

    public function test_another_write_that_changes_usage_invalidates_the_preview_even_before_replanning(): void
    {
        [$api, $id] = $this->renewedPool();
        $path = "/api/v1/course-packages/{$id}/rebalance";
        $preview = $api->postJson($path, ['dry_run' => true])->assertOk()->json();
        $body = ['dry_run' => false, 'preview_token' => $preview['preview_token']];
        DB::table('course_packages')->where('id', $id)->update(['used_sessions' => 7, 'remaining_sessions' => 5]);
        $initial = DB::table('ClassSession')->orderBy('id')->get()->toJson();
        $api->postJson($path, $body)->assertConflict()->assertJsonPath('code', 'rebalance_changed');
        $this->assertDatabaseHas('course_packages', ['id' => $id, 'remaining_sessions' => 5]);
        self::assertSame($initial, DB::table('ClassSession')->orderBy('id')->get()->toJson());
    }
}
