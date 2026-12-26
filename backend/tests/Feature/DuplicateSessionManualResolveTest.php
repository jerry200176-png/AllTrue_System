<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\CoursePackage;
use App\Models\PackageSessionLedger;
use App\Models\ScheduleAuditLog;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6627: POST /api/v1/admin/duplicate-sessions/p2-review/{groupId}/manual-resolve (super_admin, dry_run default, restorable). */
final class DuplicateSessionManualResolveTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;
    private Student $student;
    private string $superToken;
    private string $directorToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = Campus::factory()->create();
        $this->student = Student::create([
            'name' => '合成重疊生',
            'CampusID' => $this->campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $this->superToken = $this->makeToken('S', []);
        $this->directorToken = $this->makeToken('A', [(int) $this->campus->id]);
    }

    public function test_super_admin_only_and_validation(): void
    {
        [$groupId, $keepSc] = $this->seedGhostManualReviewPair();

        $this->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
            'keep_student_class_id' => $keepSc->ID,
            'reason' => '測試理由',
        ])->assertUnauthorized();

        $this->withToken($this->directorToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '主任不可呼叫',
            ])
            ->assertForbidden();

        // Reason is required and bounded to fit VARCHAR(255) audit/ledger notes with prefixes.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
            ])
            ->assertStatus(422);

        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => str_repeat('理', 181),
            ])
            ->assertStatus(422);
    }

    public function test_preview_then_confirm_resolves_manual_review_reverses_deduction_and_restore_undoes(): void
    {
        [$groupId, $keepSc, $dropSc, $keepSession, $dropSession] = $this->seedGhostManualReviewPair();
        $dropSc->update(['UsedSessions' => 1, 'RemainingSessions' => 0]);
        $ledgerId = DB::table('session_deduction_ledger')->insertGetId([
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $dropSession->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Default preview (no dry_run) lists exact session to cancel, ledger to reverse, and preview_token without writing.
        $preview = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '管理員核對後保留舊合約',
            ])
            ->assertOk()
            ->assertJson([
                'dry_run' => true,
                'eligible' => true,
                'refusals' => [],
                'group' => [
                    'group_id' => $groupId,
                    'student_id' => $this->student->id,
                    'keep_student_class_id' => $keepSc->ID,
                    'kept_session_ids' => [$keepSession->id],
                ],
                'sessions_to_cancel' => [[
                    'class_session_id' => $dropSession->id,
                    'student_class_id' => $dropSc->ID,
                    'before_status' => 'attended',
                    'after_status' => 'cancelled',
                    'will_cancel' => true,
                ]],
                'deductions_to_reverse' => [[
                    'class_session_id' => $dropSession->id,
                    'student_class_id' => $dropSc->ID,
                    'course_ledger_ids' => [$ledgerId],
                    'package_ledger_ids' => [],
                    'will_reverse' => true,
                ]],
            ]);
        $token = $preview->json('preview_token');
        $this->assertIsString($token);
        $this->assertSame(64, strlen($token));
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));

        // 2. Confirm (dry_run: false) with preview_token cancels dropped session, reverses ledger with recognized source, recomputes counters, writes audit.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '管理員核對後保留舊合約',
                'dry_run' => false,
                'session_ids' => [$keepSession->id, $dropSession->id],
                'preview_token' => $token,
            ])
            ->assertOk()
            ->assertJson([
                'dry_run' => false,
                'eligible' => true,
                'cancelled_count' => 1,
                'already_cancelled_count' => 0,
                'reversed_count' => 1,
            ]);

        $this->assertSame('attended', strtolower((string) $keepSession->fresh()->Status));
        $this->assertSame('cancelled', strtolower((string) $dropSession->fresh()->Status));

        // Reversal row uses USAGE_LEDGER_SOURCES ('duplicate_session') so recomputeCounters reflects 0 used.
        $reversalRow = DB::table('session_deduction_ledger')
            ->where('student_class_id', $dropSc->ID)
            ->where('class_session_id', $dropSession->id)
            ->where('event_type', 'reverse')
            ->first();
        $this->assertNotNull($reversalRow);
        $this->assertSame('duplicate_session', $reversalRow->source);
        $this->assertSame(0, (int) $dropSc->fresh()->UsedSessions);

        $auditEvent = DB::table('security_audit_events')
            ->where('event_type', 'duplicate_session.manual_review_resolved')
            ->first();
        $this->assertNotNull($auditEvent);
        $auditMeta = json_decode((string) $auditEvent->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('manual_review_resolved', $auditMeta['reason_code'] ?? null);
        $this->assertSame('duplicate_session', $auditMeta['source'] ?? null);
        $this->assertSame(1, $auditMeta['row_count'] ?? null);
        $this->assertSame(1, $auditMeta['recovered_session_count'] ?? null);
        $this->assertSame(sha1('管理員核對後保留舊合約'), $auditMeta['reason_hash'] ?? null);

        // 2b. Opposite-keeper follow-up call cannot cancel the surviving side (409 or 404).
        $second = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $dropSc->ID,
                'reason' => '另一管理員誤選相反保留方',
                'dry_run' => false,
                'session_ids' => [$keepSession->id, $dropSession->id],
            ]);
        $this->assertContains($second->getStatusCode(), [404, 409]);
        $this->assertSame('attended', strtolower((string) $keepSession->fresh()->Status));

        // 3. Round-trip undo: existing POST class-sessions/{id}/restore with expected_audit_id restores the cancelled lesson.
        $cancelAudit = ScheduleAuditLog::query()
            ->where('session_id', $dropSession->id)
            ->where('action_type', 'update')
            ->latest('id')
            ->first();
        $this->assertNotNull($cancelAudit);
        $this->assertTrue($cancelAudit->recordsRestorableCancellation());

        $this->withToken($this->superToken)
            ->postJson("/api/v1/class-sessions/{$dropSession->id}/restore", [
                'expected_audit_id' => $cancelAudit->id,
                'reason' => '測試還原管理員重疊課處理',
            ])
            ->assertOk();
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));
    }

    public function test_refuses_entire_group_when_dropped_session_has_live_sign_in_or_learning_record(): void
    {
        // Case A: live sign-in on dropped session refuses whole group.
        [$groupId, $keepSc, $dropSc, , $dropSession] = $this->seedGhostManualReviewPair('2026-11-12', '15:00');
        DB::table('StudentSingIn')->insert([
            'StudentID' => $this->student->id,
            'StudentClassID' => $dropSc->ID,
            'ClassSessionID' => $dropSession->id,
            'TeacherID' => 1,
            'SignInDT' => '2026-11-12 15:00:00',
            'Status' => 'present',
            'SessionDeducted' => true,
        ]);

        $res = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '測試簽到擋下',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('dropped_session_has_sign_in', array_column($res->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));

        // Case B: live learning record on dropped session refuses whole group.
        [$groupId2, $keepSc2, $dropSc2, , $dropSession2] = $this->seedGhostManualReviewPair('2026-11-13', '16:00');
        DB::table('LearningRecord')->insert([
            'StudentID' => $this->student->id,
            'StudentClassID' => $dropSc2->ID,
            'ClassSessionID' => $dropSession2->id,
            'TeacherID' => 1,
            'Content' => '老師已填評量',
            'VoidedAt' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $res2 = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId2}/manual-resolve", [
                'keep_student_class_id' => $keepSc2->ID,
                'reason' => '測試學習紀錄擋下',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('dropped_session_has_learning_record', array_column($res2->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $dropSession2->fresh()->Status));
    }

    public function test_refuses_already_cancelled_dropped_session_and_unsupported_group_package_only_debit(): void
    {
        // Case A: already-cancelled dropped session with leftover debit is refused because restore cannot undo it.
        $keepSc = $this->makeCourse(8, '2026-10-01');
        $dropSc = $this->makeCourse(0, '2026-10-01');
        $this->makeSession($keepSc, '2026-11-18', '14:00', 'attended');
        $alreadyCancelled = $this->makeSession($dropSc, '2026-11-18', '14:00', 'cancelled');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $alreadyCancelled->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupIdA = $this->encodeGroupId($this->student->id, '2026-11-18', '14:00');

        $resA = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '已取消殘留扣堂不可直接走本路徑',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('dropped_session_already_cancelled', array_column($resA->json('refusals'), 'code'));
        $this->assertSame(1, DB::table('session_deduction_ledger')->where('class_session_id', $alreadyCancelled->id)->count());

        // Case B: group package with package-only debit (no course ledger row) is refused instead of falsely previewing will_reverse=true.
        $groupPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '合成一對二方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8,
            'remaining_sessions' => 7,
            'used_sessions' => 1,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_two',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        [$groupIdB, $keepScB, $dropScB, , $dropSessionB] = $this->seedGhostManualReviewPair('2026-11-19', '15:00');
        $dropScB->update(['PackageID' => $groupPkg->id]);
        PackageSessionLedger::create([
            'package_id' => $groupPkg->id,
            'student_class_id' => $dropScB->ID,
            'class_session_id' => $dropSessionB->id,
            'delta' => -1,
            'reason' => 'attendance',
        ]);

        $previewB = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve", [
                'keep_student_class_id' => $keepScB->ID,
                'reason' => '團體方案獨立帳本',
            ])
            ->assertOk()
            ->assertJson(['dry_run' => true, 'eligible' => false, 'deductions_to_reverse' => []]);
        $this->assertContains('unsupported_package_only_group_debit', array_column($previewB->json('refusals'), 'code'));

        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve", [
                'keep_student_class_id' => $keepScB->ID,
                'reason' => '團體方案獨立帳本',
                'dry_run' => false,
            ])
            ->assertStatus(422);
        $this->assertSame('attended', strtolower((string) $dropSessionB->fresh()->Status));
        $this->assertSame(-1, (int) PackageSessionLedger::where('class_session_id', $dropSessionB->id)->sum('delta'));

        // Case C: choosing a cancelled side (with residual debit) as keeper while the other side holds
        // the only taught session is refused with keep_has_no_taught_session.
        $cancelledMonthly = $this->makeCourse(0, '2026-10-01');
        $taughtCounted = $this->makeCourse(8, '2026-12-01'); // StartDate after lesson -> needsManualReview=true
        $cancelledRow = $this->makeSession($cancelledMonthly, '2026-11-20', '16:00', 'cancelled');
        $taughtRow = $this->makeSession($taughtCounted, '2026-11-20', '16:00', 'attended');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $cancelledMonthly->ID,
            'class_session_id' => $cancelledRow->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupIdC = $this->encodeGroupId($this->student->id, '2026-11-20', '16:00');

        $resC = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdC}/manual-resolve", [
                'keep_student_class_id' => $cancelledMonthly->ID,
                'reason' => '不可選已取消方為保留方',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('keep_has_no_taught_session', array_column($resC->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $taughtRow->fresh()->Status));

        // Case D: maximum accepted reason length (180 chars) persists cleanly without VARCHAR(255) overflow.
        [$groupIdD, $keepScD, $dropScD, , $dropSessionD] = $this->seedGhostManualReviewPair('2026-11-21', '14:00');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropScD->ID,
            'class_session_id' => $dropSessionD->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $previewD = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdD}/manual-resolve", [
                'keep_student_class_id' => $keepScD->ID,
                'reason' => str_repeat('理', 180),
            ])
            ->assertOk();
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdD}/manual-resolve", [
                'keep_student_class_id' => $keepScD->ID,
                'reason' => str_repeat('理', 180),
                'dry_run' => false,
                'preview_token' => $previewD->json('preview_token'),
            ])
            ->assertOk()
            ->assertJson(['eligible' => true, 'cancelled_count' => 1, 'reversed_count' => 1]);
    }

    public function test_requires_fresh_preview_token_and_refuses_foreign_package_owner(): void
    {
        [$groupId, $keepSc, $dropSc, , $dropSession] = $this->seedGhostManualReviewPair('2026-11-22', '14:00');
        $preview = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '測試預覽憑證',
            ])
            ->assertOk();
        $token = (string) $preview->json('preview_token');

        // Missing preview_token returns 409 stale_preview and mutates nothing.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '測試預覽憑證',
                'dry_run' => false,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview']);
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));

        // Ledger change between preview and confirm invalidates the preview_token (409 stale_preview).
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $dropSession->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '測試預覽憑證',
                'dry_run' => false,
                'preview_token' => $token,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview']);
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));

        // Foreign package owner on a member contract is refused without mutating the foreign package.
        $otherStudent = Student::create([
            'name' => '外來學生',
            'CampusID' => $this->campus->id,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $foreignPkg = CoursePackage::create([
            'student_id' => $otherStudent->id,
            'campus_id' => $this->campus->id,
            'name' => '他人方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 8,
            'remaining_sessions' => 8,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        [$groupIdF, $keepScF, $dropScF, , $dropSessionF] = $this->seedGhostManualReviewPair('2026-11-23', '15:00');
        $dropScF->update(['PackageID' => $foreignPkg->id]);
        $resF = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdF}/manual-resolve", [
                'keep_student_class_id' => $keepScF->ID,
                'reason' => '外來方案應拒絕',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('foreign_package_owner', array_column($resF->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $dropSessionF->fresh()->Status));
        $this->assertSame(8, (int) $foreignPkg->fresh()->remaining_sessions);
    }

    public function test_refuses_non_manual_review_group_and_stale_session_ids(): void
    {
        // Two ordinary counted contracts (SessionCount > 0 on both) -> NOT manual_review.
        $scA = $this->makeCourse(8, '2026-10-01');
        $scB = $this->makeCourse(8, '2026-10-01');
        $this->makeSession($scA, '2026-11-15', '14:00', 'attended');
        $sB = $this->makeSession($scB, '2026-11-15', '14:00', 'attended');
        $groupId = $this->encodeGroupId($this->student->id, '2026-11-15', '14:00');

        $res = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $scA->ID,
                'reason' => '非 manual_review',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('not_manual_review', array_column($res->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $sB->fresh()->Status));

        // Stale session_ids on a real manual_review group returns 409.
        [$manualGroupId, $keepSc, , $keepSession, $dropSession] = $this->seedGhostManualReviewPair('2026-11-16', '17:00');
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$manualGroupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '過期清單',
                'dry_run' => false,
                'session_ids' => [$keepSession->id],
            ])
            ->assertStatus(409);
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));
    }

    /** @return array{0: string, 1: StudentClass, 2: StudentClass, 3: ClassSession, 4: ClassSession} */
    private function seedGhostManualReviewPair(string $date = '2026-11-10', string $time = '14:00'): array
    {
        // Ghost pair (SessionCount=0 beside SessionCount=8, both starting before lesson) => needsManualReview === true.
        $keepSc = $this->makeCourse(8, '2026-10-01');
        $dropSc = $this->makeCourse(0, '2026-10-01');
        $keepSession = $this->makeSession($keepSc, $date, $time, 'attended');
        $dropSession = $this->makeSession($dropSc, $date, $time, 'attended');
        $groupId = $this->encodeGroupId($this->student->id, $date, $time);

        return [$groupId, $keepSc, $dropSc, $keepSession, $dropSession];
    }

    private function makeCourse(int $sessionCount, string $startDate): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $this->student->id,
            'GradeID' => 1,
            'SubjectID' => 66,
            'TeacherID' => 1,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => $startDate,
            'EndDate' => '2026-12-31',
            'TotalHours' => $sessionCount * 2,
            'SessionCount' => $sessionCount,
            'Rate' => 500,
            'Charge' => $sessionCount * 500,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => $sessionCount > 0 ? 'count' : 'date',
        ]);
    }

    private function makeSession(StudentClass $course, string $date, string $time, string $status): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => $date,
            'StartTime' => $time . ':00',
            'EndTime' => sprintf('%02d:00:00', ((int) substr($time, 0, 2)) + 2),
            'Status' => $status,
            'Note' => '',
        ]);
    }

    private function encodeGroupId(int $studentId, string $date, string $time): string
    {
        return rtrim(strtr(base64_encode("{$studentId}:{$date}:{$time}"), '+/', '-_'), '=');
    }

    private function makeToken(string $type, array $campusIds): string
    {
        $user = User::create([
            'LoginName' => 'dup-manual-' . uniqid() . '@test.com',
            'Name' => '管理員',
            'PSW' => 'secret',
            'type' => $type,
            'phone' => 900000002,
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
