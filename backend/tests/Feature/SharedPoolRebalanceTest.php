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
        $api->postJson($path, ['dry_run' => false])->assertOk()->assertJsonPath('planned_after', 12);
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
}
