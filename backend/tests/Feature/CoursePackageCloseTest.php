<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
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

/** #6627: POST /api/v1/course-packages/{id}/close and .../close/undo — preview by default, atomic close, dedicated audited undo with full row parity. */
final class CoursePackageCloseTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private string $directorToken;
    private string $superToken;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-26 10:00:00', 'Asia/Taipei'));
        $this->campus = Campus::factory()->create();
        $this->student = $this->makeStudent((int) $this->campus->id);
        $this->directorToken = $this->makeToken('A', [(int) $this->campus->id]);
        $this->superToken = $this->makeToken('S', []);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_preview_defaults_to_dry_run_then_confirm_closes_and_dedicated_undo_preserves_full_row_parity(): void
    {
        [$pkg, $math, $sci] = $this->exhaustedPlan(6);

        // Seed a historically cancelled future session with [暫停取消] tag: dedicated undo MUST NOT resurrect it or change EndDate.
        $historicCancelled = ClassSession::create([
            'StudentClassID' => $math->ID,
            'SessionDate' => '2026-12-30',
            'StartTime' => '14:00',
            'EndTime' => '16:00',
            'Status' => 'cancelled',
            'Note' => '[暫停取消] 歷史暫停取消課',
        ]);

        $snapshotRows = static function () use ($pkg, $math, $sci): array {
            return [
                'pkg' => (array) DB::table('course_packages')->where('id', $pkg->id)
                    ->first(['id', 'stop', 'closed_reason', 'total_sessions', 'used_sessions', 'remaining_sessions', 'paid']),
                'members' => DB::table('StudentClass')->whereIn('ID', [$math->ID, $sci->ID])->orderBy('ID')
                    ->get(['ID', 'Stop', 'closed_reason', 'EndDate', 'Rate', 'Charge', 'SessionCount'])->map(fn ($r) => (array) $r)->all(),
                'sessions' => DB::table('ClassSession')->whereIn('StudentClassID', [$math->ID, $sci->ID])->orderBy('id')
                    ->get(['id', 'StudentClassID', 'SessionDate', 'StartTime', 'EndTime', 'Status', 'Note'])->map(fn ($r) => (array) $r)->all(),
                'ledger' => DB::table('package_session_ledger')->where('package_id', $pkg->id)->orderBy('id')
                    ->get(['id', 'package_id', 'student_class_id', 'class_session_id', 'delta', 'reason'])->map(fn ($r) => (array) $r)->all(),
            ];
        };
        $before = $snapshotRows();

        // 1. Default (no dry_run field) previews without mutating anything.
        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk()
            ->assertJson([
                'dry_run' => true,
                'eligible' => true,
                'refusals' => [],
                'package' => [
                    'before' => ['id' => $pkg->id, 'stop' => false, 'closed_reason' => null, 'purchased_sessions' => 6, 'used_sessions' => 6, 'remaining_sessions' => 0],
                    'after' => ['id' => $pkg->id, 'stop' => true, 'closed_reason' => 'completed', 'purchased_sessions' => 6, 'used_sessions' => 6, 'remaining_sessions' => 0],
                ],
            ]);
        $this->assertCount(2, $preview->json('members'));
        $token = $preview->json('preview_token');
        $this->assertIsString($token);
        $this->assertSame(64, strlen($token));
        $this->assertSame($before, $snapshotRows());

        // 2. Explicit dry_run: false with preview_token closes package + both members without touching Charge/Rate/counters/EndDate/sessions.
        $closed = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'reason' => '堂數已用完結案',
                'preview_token' => $token,
            ])
            ->assertOk()
            ->assertJson(['dry_run' => false, 'eligible' => true, 'refusals' => []]);
        $correlationId = (string) $closed->json('correlation_id');
        $this->assertNotSame('', $correlationId);

        $pkg->refresh();
        $math->refresh();
        $sci->refresh();
        $this->assertTrue((bool) $pkg->stop);
        $this->assertSame('completed', $pkg->closed_reason);
        $this->assertSame([1, 'completed', 500.0, 3000.0], [(int) $math->Stop, $math->closed_reason, (float) $math->Rate, (float) $math->Charge]);
        $this->assertSame([1, 'completed', 500.0, 3000.0], [(int) $sci->Stop, $sci->closed_reason, (float) $sci->Rate, (float) $sci->Charge]);

        // 2b. Verify persisted SecurityAuditEvent linkage (shared correlation_id + allowlisted metadata).
        $pkgAudit = DB::table('security_audit_events')
            ->where('event_type', 'course_package.closed')
            ->where('correlation_id', $correlationId)
            ->first();
        $this->assertNotNull($pkgAudit);
        $pkgMeta = json_decode((string) $pkgAudit->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('completed', $pkgMeta['reason_code'] ?? null);
        $this->assertSame('package_close', $pkgMeta['source'] ?? null);
        $this->assertSame(2, $pkgMeta['row_count'] ?? null);
        $this->assertSame(sha1('堂數已用完結案'), $pkgMeta['reason_hash'] ?? null);
        $this->assertNotEmpty($pkgMeta['restore_payload'] ?? null);

        $memberAudits = DB::table('security_audit_events')
            ->where('event_type', 'student_class.closed')
            ->where('correlation_id', $correlationId)
            ->get();
        $this->assertCount(2, $memberAudits);

        // 3. Re-calling close is rejected as already_closed.
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'already_closed');

        // 3b. Single-member pause/resume MUST NOT bypass whole-package undo on the same day.
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/student-classes/{$math->ID}/pause", [
                'action' => 'resume',
                'reopen_reason' => '不應走單科恢復',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'course_closed_use_renewal');
        $this->assertSame(1, (int) $math->fresh()->Stop);

        // 4. Dedicated audited undo: preview then confirm restores EXACT pre-close rows without resurrecting historic cancelled session.
        $undoPreview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '誤按整包結束，同日復原',
            ])
            ->assertOk()
            ->assertJson([
                'dry_run' => true,
                'eligible' => true,
                'undone_correlation_id' => $correlationId,
                'package' => ['after' => ['stop' => false, 'closed_reason' => null]],
            ]);
        $undoToken = (string) $undoPreview->json('preview_token');
        $this->assertSame(64, strlen($undoToken));

        // Confirm undo without token returns 409 stale_preview and does NOT echo a fresh token.
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '誤按整包結束，同日復原',
                'dry_run' => false,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview'])
            ->assertJsonMissingPath('preview_token');

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '誤按整包結束，同日復原',
                'dry_run' => false,
                'preview_token' => $undoToken,
            ])
            ->assertOk()
            ->assertJson(['dry_run' => false, 'eligible' => true, 'undone_correlation_id' => $correlationId]);

        // Full row-by-row parity across course_packages, StudentClass, ClassSession, and package_session_ledger.
        $this->assertSame($before, $snapshotRows());
        $this->assertSame('cancelled', strtolower((string) $historicCancelled->fresh()->Status));

        // Double undo is rejected with 409 already_undone.
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '重複復原應拒絕',
                'dry_run' => false,
                'preview_token' => $undoToken,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'already_undone']);
    }

    public function test_requires_fresh_preview_token_and_never_leaks_fresh_token_on_409(): void
    {
        [$pkg, $math] = $this->exhaustedPlan(4);
        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk();
        $token = (string) $preview->json('preview_token');

        // Missing preview_token returns 409 stale_preview WITHOUT preview_token in body.
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", ['dry_run' => false])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview'])
            ->assertJsonMissingPath('preview_token');
        $this->assertFalse((bool) $pkg->fresh()->stop);
        $this->assertSame(0, (int) $math->fresh()->Stop);

        // Changing package state after preview invalidates the token (409 stale_preview, no fresh token leaked).
        $pkg->update(['paid' => false]);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'preview_token' => $token,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview'])
            ->assertJsonMissingPath('preview_token');
        $this->assertFalse((bool) $pkg->fresh()->stop);
        $this->assertSame(0, (int) $math->fresh()->Stop);
    }

    public function test_finishes_closing_members_when_package_already_stopped_and_undo_restores_exact_before_state(): void
    {
        [$pkg, $openMember, $alreadySettled] = $this->exhaustedPlan(4);
        $pkg->update(['stop' => true, 'closed_reason' => null]);
        $alreadySettled->update(['Stop' => 1, 'closed_reason' => 'settled']);

        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk();
        $res = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'preview_token' => $preview->json('preview_token'),
            ])
            ->assertOk()
            ->assertJson(['eligible' => true]);

        $byId = collect($res->json('members'))->keyBy('student_class_id');
        $this->assertTrue($byId[$openMember->ID]['will_change']);
        $this->assertFalse($byId[$alreadySettled->ID]['will_change']);
        $this->assertSame([1, 'completed'], [(int) $openMember->fresh()->Stop, $openMember->fresh()->closed_reason]);
        $this->assertSame([1, 'settled'], [(int) $alreadySettled->fresh()->Stop, $alreadySettled->fresh()->closed_reason]);
        $this->assertSame('completed', $pkg->fresh()->closed_reason);

        // Dedicated undo restores originally-stopped package back to (stop=true, closed_reason=null)
        // and reopens ONLY openMember, leaving alreadySettled untouched.
        $cid = (string) $res->json('correlation_id');
        $undoPreview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $cid,
                'reason' => '還原部分結案',
            ])
            ->assertOk();
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $cid,
                'reason' => '還原部分結案',
                'dry_run' => false,
                'preview_token' => $undoPreview->json('preview_token'),
            ])
            ->assertOk();
        $this->assertSame([true, null], [(bool) $pkg->fresh()->stop, $pkg->fresh()->closed_reason]);
        $this->assertSame([0, null], [(int) $openMember->fresh()->Stop, $openMember->fresh()->closed_reason]);
        $this->assertSame([1, 'settled'], [(int) $alreadySettled->fresh()->Stop, $alreadySettled->fresh()->closed_reason]);
    }

    public function test_undo_refuses_when_state_mutated_after_close(): void
    {
        [$pkg, $math] = $this->exhaustedPlan(2);
        $preview = $this->withToken($this->directorToken)->postJson("/api/v1/course-packages/{$pkg->id}/close")->assertOk();
        $closed = $this->withToken($this->directorToken)->postJson("/api/v1/course-packages/{$pkg->id}/close", [
            'dry_run' => false,
            'preview_token' => $preview->json('preview_token'),
        ])->assertOk();
        $cid = (string) $closed->json('correlation_id');

        // A subsequent mutation on a member contract blocks automatic undo.
        $math->update(['closed_reason' => 'settled']);
        $res = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $cid,
                'reason' => '事後變動應拒絕',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('member_state_changed', array_column($res->json('refusals'), 'code'));
        $this->assertTrue((bool) $pkg->fresh()->stop);

        // An in-place session status edit (cancelled -> scheduled, same row count & max_id) also blocks undo.
        [$pkg2, $math2] = $this->exhaustedPlan(2);
        $cancelledFuture = $this->lesson($math2, '2026-12-30', 'cancelled');
        $p2 = $this->withToken($this->directorToken)->postJson("/api/v1/course-packages/{$pkg2->id}/close")->assertOk();
        $c2 = $this->withToken($this->directorToken)->postJson("/api/v1/course-packages/{$pkg2->id}/close", [
            'dry_run' => false,
            'preview_token' => $p2->json('preview_token'),
        ])->assertOk();
        DB::table('ClassSession')->where('id', $cancelledFuture->id)->update(['Status' => 'scheduled']);
        $res2 = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg2->id}/close/undo", [
                'correlation_id' => $c2->json('correlation_id'),
                'reason' => '事後原地還原堂次應拒絕',
                'dry_run' => false,
            ])
            ->assertStatus(422);
        $this->assertContains('sessions_changed_since_close', array_column($res2->json('refusals'), 'code'));
        $this->assertTrue((bool) $pkg2->fresh()->stop);
    }

    public function test_marks_exhausted_unpaid_members_as_settled_pending_in_preview_confirm_and_audit(): void
    {
        [$pkg, $math, $sci] = $this->exhaustedPlan(2);
        $pkg->update(['paid' => false]);

        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk()
            ->assertJson([
                'dry_run' => true,
                'eligible' => true,
                'package' => ['after' => ['stop' => true, 'closed_reason' => 'settled_pending']],
            ]);
        foreach ($preview->json('members') as $memberRow) {
            $this->assertSame('settled_pending', $memberRow['after']['closed_reason']);
        }

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'reason' => '堂數用完但待收尾款',
                'preview_token' => $preview->json('preview_token'),
            ])
            ->assertOk()
            ->assertJson(['eligible' => true]);

        $this->assertSame('settled_pending', $pkg->fresh()->closed_reason);
        $this->assertSame([1, 'settled_pending'], [(int) $math->fresh()->Stop, $math->fresh()->closed_reason]);
        $this->assertSame([1, 'settled_pending'], [(int) $sci->fresh()->Stop, $sci->fresh()->closed_reason]);

        $pkgAudit = DB::table('security_audit_events')
            ->where('event_type', 'course_package.closed')
            ->latest('id')
            ->first();
        $this->assertNotNull($pkgAudit);
        $memberAudits = DB::table('security_audit_events')
            ->where('event_type', 'student_class.closed')
            ->where('correlation_id', $pkgAudit->correlation_id)
            ->get();
        $this->assertCount(2, $memberAudits);
        foreach ($memberAudits as $audit) {
            $meta = json_decode((string) $audit->metadata, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('settled_pending', $meta['reason_code'] ?? null);
        }
    }

    public function test_refuses_nonzero_balance_future_lesson_past_unmarked_monthly_and_overused_with_exact_codes(): void
    {
        [$pkg, $math] = $this->exhaustedPlan(6, used: 4);
        $this->lesson($math, '2026-12-30', 'scheduled'); // future
        $this->lesson($math, '2026-12-20', 'scheduled'); // past unmarked

        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk()
            ->assertJson(['dry_run' => true, 'eligible' => false]);
        $codes = array_column($preview->json('refusals'), 'code');
        $this->assertContains('remaining_sessions_nonzero', $codes);
        $this->assertContains('has_future_sessions', $codes);
        $this->assertContains('has_past_unmarked_sessions', $codes);

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertFalse((bool) $pkg->fresh()->stop);
        $this->assertSame(0, (int) $math->fresh()->Stop);

        [$over] = $this->exhaustedPlan(4, used: 5);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$over->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'overused_package');

        [$monthly] = $this->exhaustedPlan(4);
        $monthly->update(['billing_mode' => 'monthly']);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$monthly->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'not_count_package');

        [$unsignedPkg, $unsignedMath] = $this->exhaustedPlan(2, used: 2, withSignIns: false);
        $unsignedPreview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$unsignedPkg->id}/close")
            ->assertOk()
            ->assertJson(['dry_run' => true, 'eligible' => false]);
        $this->assertContains('has_past_unmarked_sessions', array_column($unsignedPreview->json('refusals'), 'code'));
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$unsignedPkg->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'has_past_unmarked_sessions');
        $this->assertFalse((bool) $unsignedPkg->fresh()->stop);
        $this->assertSame(0, (int) $unsignedMath->fresh()->Stop);
    }

    public function test_enforces_role_campus_isolation_mixed_student_and_foreign_ledger_guards(): void
    {
        [$pkg, $math] = $this->exhaustedPlan(4);
        $otherCampus = Campus::factory()->create();
        $otherDirector = $this->makeToken('A', [(int) $otherCampus->id]);
        $noCampusDirector = $this->makeToken('A', []);
        $teacher = $this->makeToken('T', [(int) $this->campus->id]);

        $this->postJson("/api/v1/course-packages/{$pkg->id}/close")->assertUnauthorized();
        $this->withToken($teacher)->postJson("/api/v1/course-packages/{$pkg->id}/close")->assertForbidden();
        $this->withToken($otherDirector)->postJson("/api/v1/course-packages/{$pkg->id}/close")->assertForbidden();
        $this->withToken($noCampusDirector)->postJson("/api/v1/course-packages/{$pkg->id}/close")->assertForbidden();
        $this->withToken($this->directorToken)->postJson('/api/v1/course-packages/999999/close')->assertNotFound();

        $otherStudent = $this->makeStudent((int) $otherCampus->id);
        $this->makeMember($otherStudent, $pkg, 103);
        $mixed = $this->withToken($this->superToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", ['dry_run' => false])
            ->assertStatus(422)
            ->assertJson(['eligible' => false, 'members' => []]);
        $this->assertContains('mixed_student_package', array_column($mixed->json('refusals'), 'code'));
        $this->assertFalse((bool) $pkg->fresh()->stop);
        $this->assertSame(0, (int) $math->fresh()->Stop);

        [$cleanPkg, $cleanMember] = $this->exhaustedPlan(4, used: 3);
        $foreignCourse = $this->makeMember($otherStudent, null, 104);
        PackageSessionLedger::create([
            'package_id' => $cleanPkg->id,
            'student_class_id' => $foreignCourse->ID,
            'delta' => -1,
            'reason' => 'attendance',
        ]);
        $ledgerRefusal = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$cleanPkg->id}/close", ['dry_run' => false])
            ->assertStatus(422);
        $this->assertContains('foreign_ledger_evidence', array_column($ledgerRefusal->json('refusals'), 'code'));
        $this->assertSame(0, (int) $cleanMember->fresh()->Stop);

        // Transferred student (campus mismatch): campus A director gets 403 without reading student evidence; super_admin gets 422 campus_mismatch.
        [$movedPkg] = $this->exhaustedPlan(4);
        Student::whereKey($this->student->id)->update(['CampusID' => $otherCampus->id]);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$movedPkg->id}/close", ['dry_run' => false])
            ->assertForbidden();
        $moved = $this->withToken($this->superToken)
            ->postJson("/api/v1/course-packages/{$movedPkg->id}/close", ['dry_run' => false])
            ->assertStatus(422);
        $this->assertContains('campus_mismatch', array_column($moved->json('refusals'), 'code'));
    }

    public function test_allows_closing_when_final_lesson_finished_today_with_live_sign_in(): void
    {
        [$pkg, $math] = $this->exhaustedPlan(2, used: 1);
        $todaySession = $this->lesson($math, Carbon::today()->toDateString(), 'completed');
        DB::table('StudentSingIn')->insert([
            'StudentID' => $this->student->id,
            'StudentClassID' => $math->ID,
            'ClassSessionID' => $todaySession->id,
            'TeacherID' => 1,
            'SignInDT' => Carbon::today()->toDateString() . ' 09:00:00',
            'Status' => 'present',
            'SessionDeducted' => true,
        ]);
        PackageSessionLedger::create([
            'package_id' => $pkg->id,
            'student_class_id' => $math->ID,
            'class_session_id' => $todaySession->id,
            'delta' => -1,
            'reason' => 'attendance',
        ]);
        $pkg->update(['used_sessions' => 2, 'remaining_sessions' => 0]);

        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk()
            ->assertJson(['dry_run' => true, 'eligible' => true, 'refusals' => []]);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'preview_token' => $preview->json('preview_token'),
            ])
            ->assertOk()
            ->assertJson(['eligible' => true]);
    }

    /** @return array{0: CoursePackage, 1: StudentClass, 2: StudentClass} */
    private function exhaustedPlan(int $total, ?int $used = null, bool $withSignIns = true): array
    {
        $used ??= $total;
        $pkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '合成共用方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => $total,
            'remaining_sessions' => max(0, $total - $used),
            'used_sessions' => $used,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $math = $this->makeMember($this->student, $pkg, 101);
        $sci = $this->makeMember($this->student, $pkg, 102);

        for ($i = 1; $i <= $used; $i++) {
            $owner = $i % 2 === 1 ? $math : $sci;
            $sessionDate = Carbon::today()->subDays(30 + $i)->toDateString();
            $session = $this->lesson($owner, $sessionDate, 'completed');
            if ($withSignIns) {
                DB::table('StudentSingIn')->insert([
                    'StudentID' => $this->student->id,
                    'StudentClassID' => $owner->ID,
                    'ClassSessionID' => $session->id,
                    'TeacherID' => 1,
                    'SignInDT' => "{$sessionDate} 14:00:00",
                    'Status' => 'present',
                    'SessionDeducted' => true,
                ]);
            }
            PackageSessionLedger::create([
                'package_id' => $pkg->id,
                'student_class_id' => $owner->ID,
                'class_session_id' => $session->id,
                'delta' => -1,
                'reason' => 'attendance',
            ]);
        }

        return [$pkg, $math, $sci];
    }

    public function test_undo_rejects_when_member_locked_or_package_disabled_or_mode_changed_after_close(): void
    {
        [$pkg, $math, $sci] = $this->exhaustedPlan(2);

        $preview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close")
            ->assertOk();
        $closeRes = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close", [
                'dry_run' => false,
                'preview_token' => $preview->json('preview_token'),
            ])
            ->assertOk();
        $correlationId = (string) $closeRes->json('correlation_id');

        // 1. Preview undo while eligible, then lock one member's settlement before confirm.
        $undoPreview = $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '測試結算鎖防護',
            ])
            ->assertOk()
            ->assertJson(['eligible' => true]);
        $staleUndoToken = (string) $undoPreview->json('preview_token');

        StudentClass::whereKey($math->ID)->update(['settlement_locked_at' => now()]);

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '結算鎖後不可用舊憑證復原',
                'dry_run' => false,
                'preview_token' => $staleUndoToken,
            ])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'member_settlement_locked');
        $this->assertSame(1, (int) $math->fresh()->Stop);
        $this->assertSame(1, (int) $sci->fresh()->Stop);
        $this->assertTrue((bool) $pkg->fresh()->stop);

        // Unlock member, then disable package: undo preview & confirm must refuse.
        StudentClass::whereKey($math->ID)->update(['settlement_locked_at' => null]);
        CoursePackage::whereKey($pkg->id)->update(['enabled' => false]);

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '停用方案不可復原',
            ])
            ->assertOk()
            ->assertJson(['eligible' => false])
            ->assertJsonPath('refusals.0.code', 'package_disabled');

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '停用方案不可復原',
                'dry_run' => false,
                'preview_token' => $staleUndoToken,
            ])
            ->assertStatus(422)
            ->assertJsonPath('refusals.0.code', 'package_disabled');
        $this->assertTrue((bool) $pkg->fresh()->stop);

        // Re-enable but flip billing_mode away from session: undo must refuse.
        CoursePackage::whereKey($pkg->id)->update(['enabled' => true, 'billing_mode' => 'date']);
        $this->withToken($this->directorToken)
            ->postJson("/api/v1/course-packages/{$pkg->id}/close/undo", [
                'correlation_id' => $correlationId,
                'reason' => '非堂數制不可復原',
            ])
            ->assertOk()
            ->assertJson(['eligible' => false])
            ->assertJsonPath('refusals.0.code', 'not_count_package');
    }

    private function makeStudent(int $campusId): Student
    {
        return Student::create([
            'name' => '合成生' . uniqid(),
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
    }

    private function makeMember(Student $student, ?CoursePackage $pkg, int $subjectId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $student->id,
            'PackageID' => $pkg?->id,
            'GradeID' => 1,
            'SubjectID' => $subjectId,
            'TeacherID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => '2026-08-01',
            'EndDate' => '2026-11-30',
            'TotalHours' => 12,
            'SessionCount' => $pkg ? $pkg->total_sessions : 6,
            'PackageTotalSessions' => $pkg ? $pkg->total_sessions : null,
            'Rate' => 500,
            'Charge' => 3000,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
        ]);
    }

    private function lesson(StudentClass $course, string $date, string $status): ClassSession
    {
        return $this->lessonFromBeforeHeldGuard([
            'StudentClassID' => $course->ID,
            'SessionDate' => $date,
            'StartTime' => '14:00',
            'EndTime' => '16:00',
            'Status' => $status,
        ]);
    }

    private function makeToken(string $type, array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'pkg-close-' . uniqid() . '@test.com',
            'Name' => '測試人員',
            'PSW' => 'secret',
            'type' => $type,
            'phone' => 900000001,
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create([
                'CampusID' => $cid,
                'UserID' => $user->id,
                'Admin' => $type === 'A' ? 1 : 0,
                'Approved' => 1,
            ]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }
}
