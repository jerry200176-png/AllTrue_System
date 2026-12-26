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

    /** #6673 (in-app #688): a member whose own historical rows >= total_sessions must still get its share of remaining pool lessons. */
    public function test_rebalance_fills_member_whose_historical_rows_exceed_package_total_sessions(): void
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
        $nextMon = Carbon::today()->addDays(7)->startOfWeek();
        $pastStart = $nextMon->copy()->subWeeks(10)->toDateString();

        $pkgId = $api->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $student->id, 'branch_id' => 1, 'name' => '共用方案12堂', 'total_sessions' => 12, 'rate' => 500,
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $nextMon->toDateString(),
                    'day_time_slots' => [['weekday' => 1, 'start_time' => '16:00'], ['weekday' => 5, 'start_time' => '16:00']]],
                ['subject_id' => 2, 'teacher_id' => $teacher->id, 'duration_hours' => 1, 'start_date' => $nextMon->toDateString(),
                    'day_time_slots' => [['weekday' => 3, 'start_time' => '16:00']]],
            ],
        ])->assertStatus(201)->json('package_id');
        [$math, $english] = StudentClass::where('PackageID', $pkgId)->orderBy('ID')->get()->all();

        // Wipe generated future rows and simulate scheme 135:
        // - Package total = 12, ledger used = 6 -> remaining = 6.
        // - Math has 14 historical held rows (>= total 12!) and 0 future rows.
        // - English has 6 future scheduled rows (hogging all remaining).
        ClassSession::whereIn('StudentClassID', [$math->ID, $english->ID])->delete();
        $math->forceFill(['StartDate' => $pastStart])->save();
        $english->forceFill(['StartDate' => $pastStart])->save();

        for ($i = 0; $i < 14; $i++) {
            $d = $nextMon->copy()->subWeeks(10)->addDays($i * 4)->toDateString();
            $sid = ClassSession::create(['StudentClassID' => $math->ID, 'SessionDate' => $d,
                'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => $i < 8 ? 'attended' : 'completed'])->id;
            if ($i < 4) {
                DB::table('package_session_ledger')->insert(['package_id' => $pkgId, 'student_class_id' => $math->ID,
                    'class_session_id' => $sid, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        for ($i = 0; $i < 2; $i++) {
            $d = $nextMon->copy()->subWeeks(4)->addWeeks($i)->toDateString();
            $sid = ClassSession::create(['StudentClassID' => $english->ID, 'SessionDate' => $d,
                'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'attended'])->id;
            DB::table('package_session_ledger')->insert(['package_id' => $pkgId, 'student_class_id' => $english->ID,
                'class_session_id' => $sid, 'delta' => -1, 'reason' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
        }
        for ($i = 0; $i < 6; $i++) {
            ClassSession::create(['StudentClassID' => $english->ID, 'SessionDate' => $nextMon->copy()->addDays(2)->addWeeks($i)->toDateString(),
                'StartTime' => '16:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled']);
        }
        DB::table('course_packages')->where('id', $pkgId)->update(['used_sessions' => 6, 'remaining_sessions' => 6]);

        $preview = $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance", ['dry_run' => true])->assertOk();
        $preview->assertJsonPath('remaining_sessions', 6)
            ->assertJsonPath('planned_after', 6)
            ->assertJsonPath('shortfall_reason', null);
        // 2:1 weekly cadence across 6 remaining slots -> Math 4, English 2.
        $this->assertSame([[0, 4], [6, 2]], collect($preview->json('subjects'))->map(fn ($s) => [$s['before'], $s['after']])->all());

        $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance")->assertOk()->assertJsonPath('planned_after', 6);
        $future = fn (StudentClass $c) => ClassSession::where('StudentClassID', $c->ID)->where('Status', 'scheduled')->count();
        $this->assertSame([4, 2], [$future($math), $future($english)]);

        // Also verify extendSessionsIfNeeded directly on Math when pool gets 3 more remaining sessions (15 total, 14+4=18 rows >= 15).
        DB::table('course_packages')->where('id', $pkgId)->update(['total_sessions' => 15, 'remaining_sessions' => 9]);
        StudentClass::whereIn('ID', [$math->ID, $english->ID])->update(['SessionCount' => 15, 'PackageTotalSessions' => 15]);
        app(\App\Services\Scheduling\ContractSessionSchedule::class)->extendSessionsIfNeeded($math->fresh(), 15);
        $this->assertSame(7, $future($math), 'extendSessionsIfNeeded fills up to pool unplanned remainder (3), not blocked by member row count');
        app(\App\Services\Scheduling\ContractSessionSchedule::class)->extendSessionsIfNeeded($math->fresh(), 15);
        $this->assertSame(7, $future($math), 'idempotent once pool unplanned remainder reaches 0');
    }

    /** #6673: rebalance explains in plain director-readable language when LessonNotHeld reduces planned_after below remaining_sessions. */
    public function test_rebalance_explains_shortfall_when_not_held_lessons_reduce_budget(): void
    {
        [$api, $pkgId, $math, $english] = $this->lopsidedPool();
        $past = ClassSession::create([
            'StudentClassID' => $math->ID,
            'SessionDate' => Carbon::yesterday()->toDateString(),
            'StartTime' => '10:00:00',
            'EndTime' => '11:00:00',
            'Status' => 'cancelled',
        ]);
        \App\Models\ScheduleAuditLog::create([
            'user_id' => 1,
            'action' => 'cancel',
            'target_type' => 'ClassSession',
            'target_id' => $past->id,
            'student_class_id' => $math->ID,
            'source' => 'not_held',
            'reason' => '未上課不補課',
        ]);

        $preview = $api->postJson("/api/v1/course-packages/{$pkgId}/rebalance", ['dry_run' => true])->assertOk();
        $preview->assertJsonPath('remaining_sessions', 10)
            ->assertJsonPath('planned_after', 9)
            ->assertJsonPath('not_held_sessions', 1);
        $this->assertStringContainsString('未上課不補課', (string) $preview->json('shortfall_reason'));
    }
}
