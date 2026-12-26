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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** #6627: POST .../manual-resolve and .../manual-resolve/undo (super_admin, dry_run default, exact audit-bound undo). */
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

    public function test_preview_confirm_and_dedicated_undo_preserve_exact_ledger_minutes_stop_and_historical_voided_artifacts(): void
    {
        [$groupId, $keepSc, $dropSc, $keepSession, $dropSession] = $this->seedGhostManualReviewPair();
        $dropSc->update(['UsedSessions' => 1, 'RemainingSessions' => 0, 'Stop' => 1]);
        $ledgerId = DB::table('session_deduction_ledger')->insertGetId([
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $dropSession->id,
            'event_type' => 'deduct',
            'minutes' => 90,
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Historical voided sign-in and learning record: dedicated undo MUST keep both voided (never resurrect).
        $voidedAt = '2026-11-10 15:00:00';
        $voidedSignInId = DB::table('StudentSingIn')->insertGetId([
            'StudentID' => $this->student->id,
            'StudentClassID' => $dropSc->ID,
            'ClassSessionID' => $dropSession->id,
            'TeacherID' => 1,
            'SignInDT' => '2026-11-10 14:00:00',
            'Status' => 'present',
            'SessionDeducted' => true,
            'VoidedAt' => $voidedAt,
            'VoidReason' => '堂次已取消',
        ]);
        $voidedLrId = DB::table('LearningRecord')->insertGetId([
            'StudentID' => $this->student->id,
            'StudentClassID' => $dropSc->ID,
            'ClassSessionID' => $dropSession->id,
            'TeacherID' => 1,
            'Content' => '舊作廢評量',
            'VoidedAt' => $voidedAt,
            'VoidReason' => '堂次已取消',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Preview returns preview_token and mutates nothing.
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
                'deductions_to_reverse' => [[
                    'class_session_id' => $dropSession->id,
                    'student_class_id' => $dropSc->ID,
                    'course_ledger_ids' => [$ledgerId],
                    'package_ledger_ids' => [],
                    'will_reverse' => true,
                ]],
            ]);
        $token = (string) $preview->json('preview_token');
        $this->assertSame(64, strlen($token));

        // 2. Confirm cancels dropped session, reverses 90-minute debit with 'duplicate_session', preserves Stop=1, writes audit.
        $resolved = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '管理員核對後保留舊合約',
                'dry_run' => false,
                'session_ids' => [$keepSession->id, $dropSession->id],
                'preview_token' => $token,
            ])
            ->assertOk()
            ->assertJson(['dry_run' => false, 'eligible' => true, 'cancelled_count' => 1, 'reversed_count' => 1]);
        $correlationId = (string) $resolved->json('correlation_id');
        $this->assertNotSame('', $correlationId);

        $this->assertSame('attended', strtolower((string) $keepSession->fresh()->Status));
        $this->assertSame('cancelled', strtolower((string) $dropSession->fresh()->Status));
        $this->assertSame([1, 0], [(int) $dropSc->fresh()->Stop, (int) $dropSc->fresh()->UsedSessions]);

        $auditEvent = DB::table('security_audit_events')
            ->where('event_type', 'duplicate_session.manual_review_resolved')
            ->where('correlation_id', $correlationId)
            ->first();
        $this->assertNotNull($auditEvent);
        $auditMeta = json_decode((string) $auditEvent->metadata, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('manual_review_resolved', $auditMeta['reason_code'] ?? null);
        $this->assertSame('duplicate_session', $auditMeta['source'] ?? null);
        $this->assertSame(1, $auditMeta['row_count'] ?? null);
        $this->assertSame(1, $auditMeta['recovered_session_count'] ?? null);
        $this->assertSame(sha1('管理員核對後保留舊合約'), $auditMeta['reason_hash'] ?? null);

        // 3. Dedicated audit-bound undo restores status/note/90-min ledger net/Stop=1 AND keeps voided artifacts voided.
        $undoPreview = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
                'correlation_id' => $correlationId,
                'reason' => '測試復原管理員重疊課處理',
            ])
            ->assertOk()
            ->assertJson(['dry_run' => true, 'eligible' => true, 'undone_correlation_id' => $correlationId]);
        $undoToken = (string) $undoPreview->json('preview_token');
        $this->assertSame(64, strlen($undoToken));

        // Confirm undo without token returns 409 stale_preview WITHOUT leaking preview_token.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
                'correlation_id' => $correlationId,
                'reason' => '缺憑證應回 409',
                'dry_run' => false,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview'])
            ->assertJsonMissingPath('preview_token');

        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
                'correlation_id' => $correlationId,
                'reason' => '測試復原管理員重疊課處理',
                'dry_run' => false,
                'preview_token' => $undoToken,
            ])
            ->assertOk()
            ->assertJson(['dry_run' => false, 'eligible' => true, 'restored_sessions' => 1, 'restored_debits' => 1]);

        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));
        $this->assertSame('', (string) $dropSession->fresh()->Note);
        $this->assertSame(1, (int) $dropSc->fresh()->Stop);
        $netMinutes = (int) DB::table('session_deduction_ledger')
            ->where('student_class_id', $dropSc->ID)
            ->where('class_session_id', $dropSession->id)
            ->selectRaw("COALESCE(SUM(CASE event_type WHEN 'deduct' THEN minutes WHEN 'reverse' THEN -minutes ELSE 0 END), 0) AS net")
            ->value('net');
        $this->assertSame(90, $netMinutes);

        // Historical voided sign-in & learning record MUST remain voided.
        $this->assertNotNull(DB::table('StudentSingIn')->where('id', $voidedSignInId)->value('VoidedAt'));
        $this->assertNotNull(DB::table('LearningRecord')->where('id', $voidedLrId)->value('VoidedAt'));

        // Double undo returns 409 already_undone.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
                'correlation_id' => $correlationId,
                'reason' => '重複復原應拒絕',
                'dry_run' => false,
                'preview_token' => $undoToken,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'already_undone']);
    }

    public function test_undo_preserves_intervening_stop_and_rejects_occupied_slot_or_changed_package(): void
    {
        // Case 1: intervening Stop change after resolve is preserved across undo (not overwritten with pre-resolve Stop).
        [$groupId1, $keepSc1, $dropSc1, , $dropSession1] = $this->seedGhostManualReviewPair('2026-11-24', '14:00');
        $p1 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId1}/manual-resolve", [
            'keep_student_class_id' => $keepSc1->ID,
            'reason' => '測試暫停保留',
        ])->assertOk();
        $c1 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId1}/manual-resolve", [
            'keep_student_class_id' => $keepSc1->ID,
            'reason' => '測試暫停保留',
            'dry_run' => false,
            'preview_token' => $p1->json('preview_token'),
        ])->assertOk();

        // Staff pauses dropSc1 AFTER resolution.
        $dropSc1->update(['Stop' => 1]);
        $u1 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId1}/manual-resolve/undo", [
            'correlation_id' => $c1->json('correlation_id'),
            'reason' => '復原並保留後來暫停狀態',
        ])->assertOk();
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId1}/manual-resolve/undo", [
            'correlation_id' => $c1->json('correlation_id'),
            'reason' => '復原並保留後來暫停狀態',
            'dry_run' => false,
            'preview_token' => $u1->json('preview_token'),
        ])->assertOk();
        $this->assertSame('attended', strtolower((string) $dropSession1->fresh()->Status));
        $this->assertSame(1, (int) $dropSc1->fresh()->Stop);

        // Case 2: rebooking the same slot on the dropped contract blocks undo with slot_occupied_after_resolve.
        [$groupId2, $keepSc2, $dropSc2] = $this->seedGhostManualReviewPair('2026-11-25', '15:00');
        $p2 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId2}/manual-resolve", [
            'keep_student_class_id' => $keepSc2->ID,
            'reason' => '測試重排佔位',
        ])->assertOk();
        $c2 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId2}/manual-resolve", [
            'keep_student_class_id' => $keepSc2->ID,
            'reason' => '測試重排佔位',
            'dry_run' => false,
            'preview_token' => $p2->json('preview_token'),
        ])->assertOk();
        $this->makeSession($dropSc2, '2026-11-25', '15:00', 'scheduled');
        $u2 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId2}/manual-resolve/undo", [
            'correlation_id' => $c2->json('correlation_id'),
            'reason' => '已重排應拒絕',
            'dry_run' => false,
        ])->assertStatus(422);
        $this->assertContains('slot_occupied_after_resolve', array_column($u2->json('refusals'), 'code'));

        // Case 3: converting the dropped contract into a shared package blocks undo with contract_package_changed.
        [$groupId3, $keepSc3, $dropSc3] = $this->seedGhostManualReviewPair('2026-11-26', '16:00');
        $p3 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId3}/manual-resolve", [
            'keep_student_class_id' => $keepSc3->ID,
            'reason' => '測試方案歸屬變更',
        ])->assertOk();
        $c3 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId3}/manual-resolve", [
            'keep_student_class_id' => $keepSc3->ID,
            'reason' => '測試方案歸屬變更',
            'dry_run' => false,
            'preview_token' => $p3->json('preview_token'),
        ])->assertOk();
        $newPkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '事後轉入方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 4,
            'remaining_sessions' => 4,
            'used_sessions' => 0,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        $dropSc3->update(['PackageID' => $newPkg->id]);
        $u3 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId3}/manual-resolve/undo", [
            'correlation_id' => $c3->json('correlation_id'),
            'reason' => '方案已變應拒絕',
            'dry_run' => false,
        ])->assertStatus(422);
        $this->assertContains('contract_package_changed', array_column($u3->json('refusals'), 'code'));

        // Case 4: reassigning a resolved zero-debit session to another contract blocks undo with session_or_course_missing.
        [$groupId4, $keepSc4, $dropSc4, , $dropSession4] = $this->seedGhostManualReviewPair('2026-11-27', '14:00');
        $p4 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId4}/manual-resolve", [
            'keep_student_class_id' => $keepSc4->ID,
            'reason' => '測試堂次改派合約',
        ])->assertOk();
        $c4 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId4}/manual-resolve", [
            'keep_student_class_id' => $keepSc4->ID,
            'reason' => '測試堂次改派合約',
            'dry_run' => false,
            'preview_token' => $p4->json('preview_token'),
        ])->assertOk();
        $otherCourse = $this->makeCourse(8, '2026-10-01');
        DB::table('ClassSession')->where('id', $dropSession4->id)->update(['StudentClassID' => $otherCourse->ID]);
        $u4 = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId4}/manual-resolve/undo", [
            'correlation_id' => $c4->json('correlation_id'),
            'reason' => '已改派應拒絕',
            'dry_run' => false,
        ])->assertStatus(422);
        $this->assertContains('session_or_course_missing', array_column($u4->json('refusals'), 'code'));
        $this->assertSame('cancelled', strtolower((string) $dropSession4->fresh()->Status));
    }

    public function test_undo_on_zero_debit_and_1on1_package_only_debit_preserves_exact_ledgers(): void
    {
        // Case A: held session with 0 debits -> resolve -> undo writes ZERO debits (never invents debit).
        [$groupIdA, $keepScA, $dropScA, , $dropSessionA] = $this->seedGhostManualReviewPair('2026-11-11', '14:00');
        $pA = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve", [
            'keep_student_class_id' => $keepScA->ID,
            'reason' => '零扣堂測試',
        ])->assertOk();
        $cA = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve", [
            'keep_student_class_id' => $keepScA->ID,
            'reason' => '零扣堂測試',
            'dry_run' => false,
            'preview_token' => $pA->json('preview_token'),
        ])->assertOk()->assertJson(['cancelled_count' => 1, 'reversed_count' => 0]);

        $upA = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve/undo", [
            'correlation_id' => $cA->json('correlation_id'),
            'reason' => '復原零扣堂',
        ])->assertOk();
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve/undo", [
            'correlation_id' => $cA->json('correlation_id'),
            'reason' => '復原零扣堂',
            'dry_run' => false,
            'preview_token' => $upA->json('preview_token'),
        ])->assertOk()->assertJson(['restored_sessions' => 1, 'restored_debits' => 0]);

        $this->assertSame('attended', strtolower((string) $dropSessionA->fresh()->Status));
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('class_session_id', $dropSessionA->id)->count());
        $this->assertSame(0, PackageSessionLedger::where('class_session_id', $dropSessionA->id)->count());

        // Case B: 1:1 package-only debit -> resolve reverses package ledger -> undo restores exact package debit & counters.
        $oneOnOnePkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '合成一對一方案',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 6,
            'remaining_sessions' => 5,
            'used_sessions' => 1,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        [$groupIdB, $keepScB, $dropScB, , $dropSessionB] = $this->seedGhostManualReviewPair('2026-11-11', '16:00');
        $dropScB->update(['PackageID' => $oneOnOnePkg->id]);
        PackageSessionLedger::create([
            'package_id' => $oneOnOnePkg->id,
            'student_class_id' => $dropScB->ID,
            'class_session_id' => $dropSessionB->id,
            'delta' => -1,
            'reason' => 'attendance',
        ]);

        $pB = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve", [
            'keep_student_class_id' => $keepScB->ID,
            'reason' => '一對一方案獨立扣堂測試',
        ])->assertOk()->assertJson(['eligible' => true]);
        $cB = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve", [
            'keep_student_class_id' => $keepScB->ID,
            'reason' => '一對一方案獨立扣堂測試',
            'dry_run' => false,
            'preview_token' => $pB->json('preview_token'),
        ])->assertOk()->assertJson(['cancelled_count' => 1, 'reversed_count' => 1]);
        $this->assertSame(0, (int) PackageSessionLedger::where('class_session_id', $dropSessionB->id)->sum('delta'));
        $this->assertSame(6, (int) $oneOnOnePkg->fresh()->remaining_sessions);

        $upB = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve/undo", [
            'correlation_id' => $cB->json('correlation_id'),
            'reason' => '復原一對一方案扣堂',
        ])->assertOk();
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve/undo", [
            'correlation_id' => $cB->json('correlation_id'),
            'reason' => '復原一對一方案扣堂',
            'dry_run' => false,
            'preview_token' => $upB->json('preview_token'),
        ])->assertOk()->assertJson(['restored_sessions' => 1, 'restored_debits' => 1]);
        $this->assertSame('attended', strtolower((string) $dropSessionB->fresh()->Status));
        $this->assertSame(-1, (int) PackageSessionLedger::where('class_session_id', $dropSessionB->id)->sum('delta'));
        $this->assertSame(5, (int) $oneOnOnePkg->fresh()->remaining_sessions);
    }

    public function test_refuses_foreign_ledger_multi_debit_and_same_group_package_course_plus_slot_debit(): void
    {
        // Case A: foreign package_session_ledger row on dropped session is refused (never false-previewed).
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
            'remaining_sessions' => 7,
            'used_sessions' => 1,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        [$groupIdA, $keepScA, $dropScA, , $dropSessionA] = $this->seedGhostManualReviewPair('2026-11-18', '14:00');
        PackageSessionLedger::create([
            'package_id' => $foreignPkg->id,
            'student_class_id' => $dropScA->ID,
            'class_session_id' => $dropSessionA->id,
            'delta' => -1,
            'reason' => 'attendance',
        ]);
        $resA = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdA}/manual-resolve", [
                'keep_student_class_id' => $keepScA->ID,
                'reason' => '外來帳本應拒絕',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('foreign_ledger_evidence', array_column($resA->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $dropSessionA->fresh()->Status));

        // Case B: same group package taught keeper + dropped session carrying BOTH course debit AND sole group-slot package debit is refused.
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
        $keepScB->update(['PackageID' => $groupPkg->id]);
        $dropScB->update(['PackageID' => $groupPkg->id]);
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropScB->ID,
            'class_session_id' => $dropSessionB->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        PackageSessionLedger::create([
            'package_id' => $groupPkg->id,
            'student_class_id' => $dropScB->ID,
            'class_session_id' => $dropSessionB->id,
            'delta' => -1,
            'reason' => 'attendance',
        ]);

        $resB = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdB}/manual-resolve", [
                'keep_student_class_id' => $keepScB->ID,
                'reason' => '同團班共享額度不可誤退',
                'dry_run' => false,
            ])
            ->assertStatus(422)
            ->assertJson(['eligible' => false]);
        $this->assertContains('unsupported_group_package_debit', array_column($resB->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $dropSessionB->fresh()->Status));
        $this->assertSame(-1, (int) PackageSessionLedger::where('class_session_id', $dropSessionB->id)->sum('delta'));

        // Case C: >1 net course debit on dropped session is refused (never reverses only 1 of 2).
        [$groupIdC, $keepScC, $dropScC, , $dropSessionC] = $this->seedGhostManualReviewPair('2026-11-20', '14:00');
        DB::table('session_deduction_ledger')->insert([
            ['student_class_id' => $dropScC->ID, 'class_session_id' => $dropSessionC->id, 'event_type' => 'deduct', 'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()],
            ['student_class_id' => $dropScC->ID, 'class_session_id' => $dropSessionC->id, 'event_type' => 'deduct', 'source' => 'learning_record', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $resC = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdC}/manual-resolve", [
                'keep_student_class_id' => $keepScC->ID,
                'reason' => '多筆扣堂應拒絕',
                'dry_run' => false,
            ])
            ->assertStatus(422);
        $this->assertContains('multiple_debits_require_manual_reconcile', array_column($resC->json('refusals'), 'code'));
    }

    public function test_refuses_live_artifacts_cancelled_keeper_and_stale_token_without_leaking_token(): void
    {
        // Live sign-in refuses whole group.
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
            ->assertStatus(422);
        $this->assertContains('dropped_session_has_sign_in', array_column($res->json('refusals'), 'code'));

        // Cancelled keeper refuses with keep_has_no_taught_session.
        $cancelledMonthly = $this->makeCourse(0, '2026-10-01');
        $taughtCounted = $this->makeCourse(8, '2026-12-01');
        $cancelledRow = $this->makeSession($cancelledMonthly, '2026-11-21', '16:00', 'cancelled');
        $taughtRow = $this->makeSession($taughtCounted, '2026-11-21', '16:00', 'attended');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $cancelledMonthly->ID,
            'class_session_id' => $cancelledRow->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupIdK = $this->encodeGroupId($this->student->id, '2026-11-21', '16:00');
        $resK = $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdK}/manual-resolve", [
                'keep_student_class_id' => $cancelledMonthly->ID,
                'reason' => '不可選已取消方為保留方',
                'dry_run' => false,
            ])
            ->assertStatus(422);
        $this->assertContains('keep_has_no_taught_session', array_column($resK->json('refusals'), 'code'));
        $this->assertSame('attended', strtolower((string) $taughtRow->fresh()->Status));

        // Stale preview token (even when only ledger minutes changed with same row ID) returns 409 WITHOUT preview_token.
        [$groupIdS, $keepScS, $dropScS, , $dropSessionS] = $this->seedGhostManualReviewPair('2026-11-22', '14:00');
        $lid = DB::table('session_deduction_ledger')->insertGetId([
            'student_class_id' => $dropScS->ID,
            'class_session_id' => $dropSessionS->id,
            'event_type' => 'deduct',
            'minutes' => 60,
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $pS = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdS}/manual-resolve", [
            'keep_student_class_id' => $keepScS->ID,
            'reason' => '預覽指紋含分鐘',
        ])->assertOk();
        $staleToken = (string) $pS->json('preview_token');

        // Mutate minutes in place (same ID!) -> must invalidate preview_token.
        DB::table('session_deduction_ledger')->where('id', $lid)->update(['minutes' => 120]);
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupIdS}/manual-resolve", [
                'keep_student_class_id' => $keepScS->ID,
                'reason' => '預覽指紋含分鐘',
                'dry_run' => false,
                'preview_token' => $staleToken,
            ])
            ->assertStatus(409)
            ->assertJson(['code' => 'stale_preview'])
            ->assertJsonMissingPath('preview_token');
        $this->assertSame('attended', strtolower((string) $dropSessionS->fresh()->Status));
    }

    public function test_undo_rejects_wrong_group_or_mutated_session_schedule_or_package_ownership(): void
    {
        $pkg = CoursePackage::create([
            'student_id' => $this->student->id,
            'campus_id' => $this->campus->id,
            'name' => '單人方案還原守衛',
            'billing_mode' => CoursePackage::BILLING_MODE_SESSION,
            'total_sessions' => 10,
            'remaining_sessions' => 9,
            'used_sessions' => 1,
            'rate' => 500,
            'rate_unit' => 'session',
            'class_type' => 'one_on_one',
            'paid' => true,
            'stop' => false,
            'enabled' => true,
        ]);
        [$groupId, $keepSc, $dropSc, , $dropSession] = $this->seedGhostManualReviewPair('2026-11-25', '14:00');
        StudentClass::whereKey($dropSc->ID)->update(['PackageID' => $pkg->id]);
        DB::table('package_session_ledger')->insert([
            'package_id' => $pkg->id,
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $dropSession->id,
            'delta' => -1,
            'reason' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $preview = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
            'keep_student_class_id' => $keepSc->ID,
            'reason' => '建立可復原基線',
        ])->assertOk();
        $resolve = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
            'keep_student_class_id' => $keepSc->ID,
            'reason' => '建立可復原基線',
            'dry_run' => false,
            'preview_token' => $preview->json('preview_token'),
        ])->assertOk();
        $correlationId = (string) $resolve->json('correlation_id');
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('class_session_id', $dropSession->id)->sum('delta'));

        $undoPreview = $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
            'correlation_id' => $correlationId,
            'reason' => '取得復原預覽憑證',
        ])->assertOk()->assertJson(['eligible' => true]);
        $undoToken = (string) $undoPreview->json('preview_token');

        // 1. Different groupId (same student, another date/slot) MUST refuse.
        $wrongGroupId = $this->encodeGroupId($this->student->id, '2026-11-26', '14:00');
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$wrongGroupId}/manual-resolve/undo", [
            'correlation_id' => $correlationId,
            'reason' => '錯誤群組路徑不可復原',
            'dry_run' => false,
            'preview_token' => $undoToken,
        ])->assertStatus(422)->assertJsonPath('refusals.0.code', 'invalid_restore_snapshot');

        // 2. Package moved to another campus MUST refuse without touching ledger or session.
        $otherCampus = Campus::factory()->create(['active' => true]);
        CoursePackage::whereKey($pkg->id)->update(['campus_id' => $otherCampus->id]);
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
            'correlation_id' => $correlationId,
            'reason' => '方案換校不可復原',
            'dry_run' => false,
            'preview_token' => $undoToken,
        ])->assertStatus(422)->assertJsonPath('refusals.0.code', 'package_ownership_changed');
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('class_session_id', $dropSession->id)->sum('delta'));
        CoursePackage::whereKey($pkg->id)->update(['campus_id' => $this->campus->id]);

        // 3. Session date mutated in-place (without new audit) MUST refuse.
        DB::table('ClassSession')->where('id', $dropSession->id)->update(['SessionDate' => '2026-11-28']);
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
            'correlation_id' => $correlationId,
            'reason' => '堂次改期不可復原',
            'dry_run' => false,
            'preview_token' => $undoToken,
        ])->assertStatus(422)->assertJsonPath('refusals.0.code', 'session_schedule_changed_after_resolve');
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('class_session_id', $dropSession->id)->sum('delta'));
        DB::table('ClassSession')->where('id', $dropSession->id)->update(['SessionDate' => '2026-11-25']);

        // 4. Package reassigned to another student MUST refuse.
        $otherStudent = Student::create(['name' => '他生測試', 'CampusID' => $this->campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        CoursePackage::whereKey($pkg->id)->update(['student_id' => $otherStudent->id]);
        $this->withToken($this->superToken)->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve/undo", [
            'correlation_id' => $correlationId,
            'reason' => '方案換學生不可復原',
            'dry_run' => false,
            'preview_token' => $undoToken,
        ])->assertStatus(422)->assertJsonPath('refusals.0.code', 'package_ownership_changed');
        $this->assertSame('cancelled', strtolower((string) $dropSession->fresh()->Status));
        $this->assertSame(0, (int) DB::table('package_session_ledger')->where('class_session_id', $dropSession->id)->sum('delta'));
    }

    /** @return array{0: string, 1: StudentClass, 2: StudentClass, 3: ClassSession, 4: ClassSession} */
    private function seedGhostManualReviewPair(string $date = '2026-11-10', string $time = '14:00'): array
    {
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
        return $this->lessonFromBeforeHeldGuard([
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
