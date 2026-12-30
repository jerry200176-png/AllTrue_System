<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PRD — 方案共用課程堂數同步 (FR-001)
 *
 * PUT /api/v1/course-packages/{id} 支援 total_sessions 欄位：
 *  - 加購：所有成員 SessionCount 同步、排課自動延伸
 *  - 縮減：取消多餘未來 scheduled 排課；attended 不動
 *  - 冪等：相同值為 no-op
 *  - Guard：new < used → 422；月結方案 → 422
 *  - RISK-002：同步不得覆寫成員 Charge/Rate
 */
class PackageTotalSessionsSyncTest extends TestCase
{
    use RefreshDatabase;

    private function createDirectorToken(array $campusIds = [1]): string
    {
        $user = User::create([
            'LoginName' => 'dir-sync-' . uniqid() . '@test.com',
            'Name'      => '主任',
            'PSW'       => 'secret',
            'type'      => 'A',
            'phone'     => 900000000,
        ]);

        foreach ($campusIds as $cid) {
            UserCampus::create([
                'CampusID' => $cid,
                'UserID'   => $user->id,
                'Admin'    => 1,
                'Approved' => 1,
            ]);
        }

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id'    => $user->id,
            'token'      => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    private function makeStudent(int $campusId = 1): Student
    {
        return Student::create([
            'name'         => '同步生' . uniqid(),
            'CampusID'     => $campusId,
            'ClassID'      => 1,
            'enable'       => 1,
            'MDT'          => now(),
            'Notify_Token' => '',
        ]);
    }

    private function makeTeacher(): User
    {
        return User::create([
            'LoginName' => 'teacher-' . uniqid() . '@test.com',
            'Name'      => '老師' . uniqid(),
            'PSW'       => 'secret',
            'type'      => 'T',
            'phone'     => 911000000,
        ]);
    }

    /**
     * 建立一個「count」方案與指定科目數的成員課程（每科一個 StudentClass），
     * 並為每個成員預排 $total 堂 scheduled 排課（每週一次，週一下午）。
     */
    private function createPackageWithMembers(int $total, int $subjectCount, int $used = 0): array
    {
        $campusId = 1;
        $student = $this->makeStudent($campusId);

        $pkg = CoursePackage::create([
            'student_id'         => $student->id,
            'campus_id'          => $campusId,
            'name'               => "同步方案{$total}堂",
            'billing_mode'       => 'count',
            'total_sessions'     => $total,
            'remaining_sessions' => max(0, $total - $used),
            'used_sessions'      => $used,
            'rate'               => 500,
            'rate_unit'          => 'session',
            'class_type'         => 'one_on_one',
            'paid'               => false,
            'stop'               => false,
            'enabled'            => true,
        ]);

        $members = [];
        for ($i = 0; $i < $subjectCount; $i++) {
            $teacher = $this->makeTeacher();
            $subjectId = $i + 1;
            DB::table('Subject')->insertOrIgnore([
                ['id' => $subjectId, 'Subject_Name' => 'Subj' . $subjectId, 'School_id' => 1, 'Grade_no' => 1],
            ]);

            $sc = StudentClass::create([
                'StudentID'            => $student->id,
                'GradeID'              => 1,
                'SubjectID'            => $subjectId,
                'TeacherID'            => $teacher->id,
                'by1'                  => 1,
                'Period'               => 4,
                'StartDate'            => Carbon::today()->subWeeks($total + 2)->toDateString(),
                'TotalHours'           => 0,
                'ScheduleMode'         => 'count',
                'SessionCount'         => $total,
                'RemainingSessions'    => max(0, $total - $used),
                'UsedSessions'         => $used,
                'SessionDuration'      => 120,
                'ClassType'            => 'one_on_one',
                'Rate'                 => 500,
                'rate_unit'            => 'session',
                'Charge'               => 500 * $total,
                'Pay'                  => 0,
                'Paid'                 => 0,
                'Stop'                 => 0,
                'PackageID'            => $pkg->id,
                'PackageTotalSessions' => $total,
                'PackageName'          => $pkg->name,
                // 排課 slot：週一 16:00，讓 extendSessionsIfNeeded 能延伸
                'week'                 => 1,
                'time'                 => '16:00',
            ]);

            // 預建 $total 筆排課，從 StartDate 起每週一一堂，狀態預設 scheduled
            $base = Carbon::parse($sc->StartDate);
            // 跳到第一個週一
            while ($base->dayOfWeekIso !== 1) { $base = $base->addDay(); }

            for ($k = 0; $k < $total; $k++) {
                $date = $base->copy()->addWeeks($k);
                $status = $k < $used ? 'attended' : 'scheduled';
                $lesson = ClassSession::create([
                    'StudentClassID' => $sc->ID,
                    'SessionDate'    => $date->toDateString(),
                    'StartTime'      => '16:00',
                    'EndTime'        => '18:00',
                    'Status'         => $status,
                ]);
                if ($k < $used) {
                    PackageSessionLedger::create(['package_id' => $pkg->id, 'student_class_id' => $sc->ID, 'class_session_id' => $lesson->id, 'delta' => -1, 'reason' => 'attendance']);
                }
            }

            $members[] = $sc;
        }

        return [$pkg, $members, $student];
    }

    private function putPackage(string $token, int $pkgId, array $body)
    {
        return $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept'        => 'application/json',
        ])->putJson("/api/v1/course-packages/{$pkgId}", $body);
    }

    // ───────────────────────────────────────────────────────

    public function test_increase_total_sessions_extends_all_members(): void
    {
        $token = $this->createDirectorToken([1]);
        [$pkg, $members] = $this->createPackageWithMembers(4, 2, 0);

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 8]);
        $res->assertOk();

        $pkg->refresh();
        $this->assertEquals(8, $pkg->total_sessions);

        foreach ($members as $m) {
            $m->refresh();
            $this->assertEquals(8, (int) $m->SessionCount, 'member SessionCount synced');
            $this->assertEquals(8, (int) $m->PackageTotalSessions, 'member PackageTotalSessions synced');

            $activeCount = ClassSession::where('StudentClassID', $m->ID)
                ->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])
                ->count();
            $this->assertEquals(8, $activeCount, 'extended to new SessionCount');
        }
    }

    public function test_decrease_total_sessions_cancels_excess_scheduled(): void
    {
        $token = $this->createDirectorToken([1]);
        // 8 堂，前 2 堂 attended (used=2)
        [$pkg, $members] = $this->createPackageWithMembers(8, 1, 2);

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 5]);
        $res->assertOk();

        $m = $members[0];
        $attended = ClassSession::where('StudentClassID', $m->ID)
            ->where('Status', 'attended')->count();
        $scheduled = ClassSession::where('StudentClassID', $m->ID)
            ->where('Status', 'scheduled')->count();
        $cancelled = ClassSession::where('StudentClassID', $m->ID)
            ->where('Status', 'cancelled')->count();

        $this->assertEquals(2, $attended, 'attended sessions preserved');
        $this->assertEquals(3, $scheduled, 'scheduled remain = newTotal - attended');
        $this->assertEquals(3, $cancelled, 'excess 3 scheduled cancelled');
    }

    public function test_same_value_is_noop(): void
    {
        $token = $this->createDirectorToken([1]);
        [$pkg, $members] = $this->createPackageWithMembers(6, 2, 0);

        $before = [];
        foreach ($members as $m) {
            $before[$m->ID] = ClassSession::where('StudentClassID', $m->ID)->count();
        }

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 6]);
        $res->assertOk();

        foreach ($members as $m) {
            $after = ClassSession::where('StudentClassID', $m->ID)->count();
            $this->assertEquals($before[$m->ID], $after, 'no-op on same total_sessions');
        }
    }

    public function test_below_used_sessions_returns_422(): void
    {
        $token = $this->createDirectorToken([1]);
        // used=5
        [$pkg] = $this->createPackageWithMembers(8, 1, 5);

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 3]);
        $res->assertStatus(422);
        $res->assertJsonStructure(['message']);
    }

    public function test_three_subjects_all_extended(): void
    {
        $token = $this->createDirectorToken([1]);
        [$pkg, $members] = $this->createPackageWithMembers(4, 3, 0);

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 7]);
        $res->assertOk();

        foreach ($members as $m) {
            $m->refresh();
            $this->assertEquals(7, (int) $m->SessionCount);
            // in-app #619 (#5803): the raise used to reach 7 rows per subject by filling the empty past weeks as `completed`
            // lessons nobody took (21 lessons on a pool of 7). Past weeks stay empty now; what is added is future, and the
            // shared pool caps it, so a subject keeps its 4 rows and gets at most 3 more.
            $rows = ClassSession::where('StudentClassID', $m->ID)->whereNotIn('Status', ['cancelled', 'leave', 'leave_adjusted'])->get();
            $this->assertSame(0, $rows->where('Status', 'completed')->count(), 'no lesson is back-filled into the past');
            $this->assertGreaterThanOrEqual(4, $rows->count());
            $this->assertLessThanOrEqual(7, $rows->count());
            $this->assertSame(0, $rows->filter(fn ($r) => (string) $r->Note === '系統補建堂次（增加已購堂數）')->count());
        }
    }

    public function test_sync_does_not_alter_charge(): void
    {
        $token = $this->createDirectorToken([1]);
        [$pkg, $members] = $this->createPackageWithMembers(4, 2, 0);

        // 手動把其中一科 Charge 設為帶 preserved_delta 的特殊值
        $target = $members[0];
        $target->Charge = 99999; // 故意與 Rate*SessionCount 不一致
        $target->save();

        $res = $this->putPackage($token, $pkg->id, ['total_sessions' => 8]);
        $res->assertOk();

        $target->refresh();
        $this->assertEquals(99999, (int) $target->Charge,
            'RISK-002: sync must not overwrite member Charge (preserved_delta safety)');
    }

    public function test_monthly_package_returns_422(): void
    {
        $token = $this->createDirectorToken([1]);
        [$pkg] = $this->createPackageWithMembers(4, 1, 0);

        // 強制切到月結模式
        $pkg->billing_mode = 'date';
        $pkg->save();

        // The public refusal is the same in CI (debug on) and at a campus.
        foreach ([true, false] as $debug) {
            config(['app.debug' => $debug]);
            $this->putPackage($token, $pkg->id, ['total_sessions' => 8])
                ->assertUnprocessable()->assertExactJson(['message' => '月結方案不支援修改總堂數']);
            $this->assertSame(4, (int) $pkg->fresh()->total_sessions);
            $this->assertDatabaseCount('course_package_session_changes', 0);
        }
    }

    /** @return array<string,mixed> */
    private function change(int $member, int $total, int $value, int $revision = 0, string $action = 'renew'): array
    {
        $course = StudentClass::findOrFail($member);
        $plan = app(\App\Services\SharedPackagePlanningService::class)->summarize(CoursePackage::findOrFail($course->PackageID));
        return ['total_sessions' => $action === 'renew' ? $total + $value : $value, 'session_change' => [
            'request_id' => (string) \Illuminate\Support\Str::uuid(), 'member_id' => $member, 'action' => $action,
            'expected_used' => $plan['actual_consumed'], 'campus_id' => 1, 'student_id' => $course->StudentID,
            'expected_total' => $total, 'quantity' => $value, 'revision' => $revision,
        ]];
    }

    public function test_shared_renewal_preserves_two_periods_and_separates_corrections_on_both_members(): void
    {
        $this->travelTo(Carbon::parse('2026-12-26 23:45:00', 'Asia/Taipei'));
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        $pkgId = (int) $pkg->id;
        $member = (int) $members[0]->ID;
        $history = fn ($id) => $this->withToken($token)->getJson("/api/v1/course-packages/{$pkgId}?changes_for_member={$id}");
        $stale = $this->change($member, 4, 6);
        $history($member)->assertOk()->assertJsonPath('revision', 0)->assertJsonPath('changes', []);
        $session = ClassSession::where('StudentClassID', $member)->oldest('id')->firstOrFail();
        \App\Services\PackageDeductionService::deductUnderSlotRule($pkgId, $member, (int) $session->id);
        // The ledger, not a stale per-member counter, says three lessons are left.
        $ledger = fn () => DB::table('package_session_ledger')->where('package_id', $pkgId)->orderBy('id')->get()->toJson();
        $before = $ledger();
        $this->putPackage($token, $pkgId, $stale)->assertStatus(409);
        $first = $this->change($member, 4, 6);
        $a = $this->putPackage($token, $pkgId, $first)->assertOk()->assertJsonPath('replayed', false)
            ->assertJsonPath('change.kind', 'renew')->assertJsonPath('change.amount', 6)
            ->assertJsonPath('change.remaining_before', 3)->assertJsonPath('change.remaining_after', 9)
            ->assertJsonPath('change.date', '2026-12-26')->json('change');
        $this->putPackage($token, $pkgId, ['total_sessions' => 8])->assertStatus(409);
        $this->travel(30)->minutes();
        $b = $this->putPackage($token, $pkgId, $this->change($member, 10, 2, $a['revision']))->assertOk()
            ->assertJsonPath('change.remaining_before', 9)->assertJsonPath('change.remaining_after', 11)->json('change');
        $this->assertSame('2026-12-27', $b['date']);
        $c = $this->putPackage($token, $pkgId, $this->change($member, 12, 8, $b['revision'], 'set'))->assertOk()
            ->assertJsonPath('change.kind', 'set')->assertJsonPath('change.total_after', 8)->json('change');
        $this->putPackage($token, $pkgId, $first)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('change', $a);
        foreach ($members as $row) {
            $view = $history($row->ID)->assertOk()->assertJsonPath('total_sessions', 8)
                ->assertJsonPath('remaining_sessions', 7)->assertJsonPath('revision', $c['revision'])
                ->assertJsonPath('changes', [$c, $b, $a])->json();
            $this->assertStringNotContainsString('request_id', json_encode($view));
            $this->assertStringNotContainsString('actor_id', json_encode($view));
            $this->assertSame(8, (int) $row->fresh()->SessionCount);
            $this->assertSame(2000, (int) $row->fresh()->Charge);
        }
        $this->assertSame($before, $ledger());
        $this->assertSame(2, StudentClass::where('PackageID', $pkgId)->count());
        $this->assertSame(0, DB::table('Invoice')->where('StudentID', $pkg->student_id)->count());
        $this->assertFalse((bool) $pkg->fresh()->paid);
    }

    public function test_freshness_is_not_just_the_total_and_reuse_cannot_change_the_intent(): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        $member = (int) $members[0]->ID;
        $first = $this->change($member, 4, 2);
        $revision = $this->putPackage($token, $pkg->id, $first)->assertOk()->json('change.revision');
        $this->putPackage($token, $pkg->id, $this->change($member, 4, 5))->assertStatus(409);
        $other = $this->change($member, 6, 4, $revision, 'set');
        $this->putPackage($token, $pkg->id, $other)->assertOk();
        $this->putPackage($token, $pkg->id, $this->change($member, 4, 3))->assertStatus(409);
        $first['session_change']['action'] = 'set';
        $first['session_change']['quantity'] = 6;
        $this->putPackage($token, $pkg->id, $first)->assertStatus(409);
        $this->assertSame(4, (int) $pkg->fresh()->total_sessions);
        $this->assertDatabaseCount('course_package_session_changes', 2);
    }

    public function test_wrong_branch_member_stopped_or_mixed_requests_never_update_the_package(): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        [, $other] = $this->createPackageWithMembers(4, 1);
        $id = $pkg->id;
        $one = $this->change((int) $members[0]->ID, 4, 2);
        $visitor = $this->createDirectorToken([2]);
        $this->putPackage($visitor, $id, $one)->assertForbidden();
        $this->withToken($visitor)->getJson("/api/v1/course-packages/{$id}?changes_for_member={$members[0]->ID}")->assertForbidden();
        $this->putPackage($token, $id, $this->change((int) $other[0]->ID, 4, 2))->assertForbidden();
        $this->putPackage($token, $id, $one + ['paid' => true])->assertUnprocessable();
        $this->putPackage($token, $id, ['total_sessions' => 11] + $one)->assertUnprocessable();
        $this->putPackage($token, $id, ['session_change' => null, 'total_sessions' => 11])->assertUnprocessable();
        $pkg->forceFill(['stop' => true])->save();
        $this->putPackage($token, $id, $one)->assertStatus(409);
        $this->assertSame(4, (int) $pkg->fresh()->total_sessions);
        $this->assertFalse((bool) $pkg->fresh()->paid);
        $this->assertDatabaseCount('course_package_session_changes', 0);
    }

    /** Even a stopped member is included in the all-member counter update. No member may be a monthly course. */
    #[\PHPUnit\Framework\Attributes\DataProvider('mixedModeInputs')]
    public function test_mixed_mode_member_blocks_the_whole_total_change(string $entry, bool $stopped): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        $member = (int) $members[0]->ID;
        $url = "/api/v1/course-packages/{$pkg->id}?changes_for_member={$member}";
        $input = $this->change($member, 4, 2);
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('editable', true);
        // A sibling can change after preview. Recheck all members inside the transaction.
        $members[1]->forceFill(['ScheduleMode' => 'date', 'Stop' => (int) $stopped])->save();
        $snapshot = static fn () => [$pkg->fresh()->getAttributes(), $members[0]->fresh()->getAttributes(),
            $members[1]->fresh()->getAttributes(), DB::table('ClassSession')->orderBy('id')->get()->toJson(),
            DB::table('package_session_ledger')->orderBy('id')->get()->toJson()];
        $before = $snapshot();
        if ($entry === 'read') {
            $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('editable', false);
            $this->withToken($token)->getJson($url.'&preview_action=renew&quantity=2')->assertUnprocessable();
        } elseif ($entry === 'legacy') {
            $this->putPackage($token, $pkg->id, ['total_sessions' => 6])->assertUnprocessable();
        } else {
            $this->putPackage($token, $pkg->id, $input)->assertStatus(409);
        }
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseCount('course_package_session_changes', 0);
    }

    public static function mixedModeInputs(): array
    {
        return [['read', false], ['tracked', false], ['legacy', false], ['tracked', true], ['legacy', true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mismatchedLinks')]
    public function test_cross_student_usage_cannot_be_published_or_used_to_change_totals(bool $wrongLesson): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        [, $foreign] = $this->createPackageWithMembers(4, 1);
        $id = (int) $members[0]->ID;
        $input = $this->change($id, 4, 2);
        $lesson = ClassSession::where('StudentClassID', $wrongLesson ? $foreign[0]->ID : $id)->firstOrFail();
        DB::table('package_session_ledger')->insert([
            'package_id' => $pkg->id, 'student_class_id' => $wrongLesson ? $id : $foreign[0]->ID,
            'class_session_id' => $lesson->id, 'delta' => -1, 'reason' => 'attendance',
        ]);
        $before = $pkg->fresh()->getAttributes();
        $this->withToken($token)->getJson("/api/v1/course-packages/{$pkg->id}?changes_for_member={$id}")->assertStatus(409);
        $this->putPackage($token, $pkg->id, $input)->assertStatus(409);
        $this->putPackage($token, $pkg->id, ['total_sessions' => 6])->assertStatus(409);
        $this->assertSame($before, $pkg->fresh()->getAttributes());
        $this->assertDatabaseCount('course_package_session_changes', 0);
    }

    public static function mismatchedLinks(): array
    {
        return ['wrong lesson' => [true], 'wrong course' => [false]];
    }

    public function test_legacy_change_is_never_called_a_renewal_or_split_into_fictitious_periods(): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        $this->putPackage($token, $pkg->id, ['total_sessions' => 10])->assertOk();
        $this->putPackage($token, $pkg->id, ['total_sessions' => 10])->assertOk();
        $this->withToken($token)->getJson("/api/v1/course-packages/{$pkg->id}?changes_for_member={$members[1]->ID}")
            ->assertOk()->assertJsonCount(1, 'changes')->assertJsonPath('changes.0.kind', 'adjust')
            ->assertJsonPath('changes.0.total_before', 4)->assertJsonPath('changes.0.total_after', 10);
    }

    public function test_failure_to_record_receipt_rolls_back_members_pool_and_planned_sessions(): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(6, 2);
        $snapshot = fn () => [
            $pkg->fresh()->toArray(),
            StudentClass::where('PackageID', $pkg->id)->orderBy('ID')->get()->toArray(),
            ClassSession::orderBy('id')->get()->toArray(),
        ];
        $before = $snapshot();
        $this->withoutExceptionHandling();
        $armed = true;
        DB::connection()->beforeExecuting(function (string $query) use (&$armed) {
            if ($armed && str_starts_with(strtolower($query), 'insert into `course_package_session_changes`')) {
                $armed = false;
                throw new \RuntimeException('receipt write failed');
            }
        });
        try {
            $this->putPackage($token, $pkg->id, $this->change((int) $members[0]->ID, 6, 3, 0, 'set'));
            $this->fail('Expected a simulated receipt failure.');
        } catch (\RuntimeException $e) {
            $this->assertSame('receipt write failed', $e->getMessage());
        }
        $this->assertSame($before, $snapshot());
        $this->assertDatabaseCount('course_package_session_changes', 0);
    }

    public function test_renewal_preview_uses_ledger_without_recording_a_change(): void
    {
        $token = $this->createDirectorToken();
        [$pkg, $members] = $this->createPackageWithMembers(4, 2);
        $member = $members[0]->ID;
        $url = "/api/v1/course-packages/{$pkg->id}?changes_for_member={$member}";
        $lesson = ClassSession::where('StudentClassID', $member)->oldest('id')->firstOrFail();
        \App\Services\PackageDeductionService::deductUnderSlotRule($pkg->id, $member, $lesson->id);
        $this->withToken($token)->getJson($url . '&preview_action=renew&quantity=6')->assertOk()
            ->assertJsonPath('forecast', ['action' => 'renew', 'quantity' => 6, 'total' => 10, 'remaining' => 9])
            ->assertJsonPath('remaining_sessions', 3)->assertJsonMissingPath('changes');
        $this->withToken($token)->getJson($url . '&preview_action=set&quantity=1')->assertOk()
            ->assertJsonPath('forecast.remaining', 0);
        foreach (['preview_action=set', 'quantity=1', 'preview_action=renew&quantity=999', 'preview_action=set&quantity=4'] as $query) {
            $this->withToken($token)->getJson($url . '&' . $query)->assertUnprocessable();
        }
        $this->assertSame(4, (int) $pkg->fresh()->total_sessions);
        $this->assertDatabaseCount('course_package_session_changes', 0);
        $this->assertSame(1, DB::table('package_session_ledger')->where('package_id', $pkg->id)->count());
    }
}
