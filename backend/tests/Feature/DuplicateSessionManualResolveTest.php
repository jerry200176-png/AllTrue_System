<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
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

        // Reason is required.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
            ])
            ->assertStatus(422);
    }

    public function test_preview_then_confirm_resolves_manual_review_reverses_deduction_and_restore_undoes(): void
    {
        [$groupId, $keepSc, $dropSc, $keepSession, $dropSession] = $this->seedGhostManualReviewPair();
        $ledgerId = DB::table('session_deduction_ledger')->insertGetId([
            'student_class_id' => $dropSc->ID,
            'class_session_id' => $dropSession->id,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 1. Default preview (no dry_run) lists exact session to cancel and ledger to reverse without writing.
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
        $this->assertSame('attended', strtolower((string) $dropSession->fresh()->Status));

        // 2. Confirm (dry_run: false) cancels dropped session, reverses ledger, preserves Stop, writes audit.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}/manual-resolve", [
                'keep_student_class_id' => $keepSc->ID,
                'reason' => '管理員核對後保留舊合約',
                'dry_run' => false,
                'session_ids' => [$keepSession->id, $dropSession->id],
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
        $net = DB::table('session_deduction_ledger')
            ->where('student_class_id', $dropSc->ID)
            ->where('class_session_id', $dropSession->id)
            ->selectRaw("COALESCE(SUM(CASE event_type WHEN 'deduct' THEN 1 WHEN 'reverse' THEN -1 ELSE 0 END), 0) AS net")
            ->value('net');
        $this->assertSame(0, (int) $net);
        $this->assertTrue(DB::table('security_audit_events')
            ->where('event_type', 'duplicate_session.manual_review_resolved')
            ->exists());

        // 3. Round-trip undo: existing POST class-sessions/{id}/restore restores the cancelled lesson.
        $this->withToken($this->superToken)
            ->postJson("/api/v1/class-sessions/{$dropSession->id}/restore", [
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

    public function test_refuses_non_manual_review_group_and_stale_session_ids(): void
    {
        // Two ordinary counted contracts (SessionCount > 0 on both) -> NOT manual_review.
        $scA = $this->makeCourse(8, '2026-10-01');
        $scB = $this->makeCourse(8, '2026-10-01');
        $sA = $this->makeSession($scA, '2026-11-15', '14:00', 'attended');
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
