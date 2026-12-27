<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** Two MySQL connections. Use barriers, not sleeps. No public or external account. */
class CourseHistoryApprovalRaceTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;

    protected array $connectionsToTransact = [];
    private int $userId = 0;
    private string $primary;
    private const PEER = 'course_history_peer';

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('tests/Support/alltrueTestDatabase.php');
        $this->primary = DB::getDefaultConnection();
        config(['database.connections.'.self::PEER => alltrue_race_database_config(config('database.connections.mysql'))]);
        $this->assertNotSame(DB::connection()->getPdo(), DB::connection(self::PEER)->getPdo());
    }

    protected function tearDown(): void
    {
        try {
            DB::setDefaultConnection($this->primary);
            while (DB::transactionLevel() > 0) DB::rollBack();
            DB::purge(self::PEER);
            if ($this->userId) DB::table('UserCampus')->where('UserID', $this->userId)->delete();
        } finally {
            parent::tearDown();
        }
    }

    private function fixture(): array
    {
        $campus = CampusFactory::new()->create();
        $director = User::create(['LoginName' => uniqid('review-').'@example.com', 'Name' => '主任',
            'PSW' => 'secret', 'type' => 'D', 'phone' => '0900000000']);
        $this->userId = (int) $director->id;
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $teacher = User::create(['LoginName' => uniqid('instructor-').'@example.com', 'Name' => '老師',
            'PSW' => 'secret', 'type' => 'T', 'phone' => '0900000001']);
        $pupil = fn () => Student::create(['name' => '合成學生', 'CampusID' => $campus->id, 'ClassID' => 1,
            'SchoolName' => 'T', 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $student = $pupil();
        $plain = $pupil();
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id,
            'by1' => 1, 'Period' => 4, 'StartDate' => today()->toDateString(), 'TotalHours' => 20,
            'Charge' => 1000, 'Paid' => 0, 'Rate' => 0, 'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count',
            'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        // Future review has no debit or attendance to accidentally save the test.
        $slot = ['StudentClassID' => $course->ID, 'SessionDate' => today()->addDays(3)->toDateString(),
            'StartTime' => '17:00:00', 'EndTime' => '18:00:00', 'created_at' => now(), 'updated_at' => now()];
        $lesson = DB::table('ClassSession')->insertGetId($slot + ['Status' => 'scheduled']);
        $review = DB::table('LearningRecord')->insertGetId($slot + [
            'ClassSessionID' => $lesson, 'StudentID' => $student->id, 'TeacherID' => $teacher->id,
            'Status' => 'pending', 'Content' => '測試評量', 'Subject' => '數學',
        ]);

        return [$student->id, $plain->id, $course->ID, $lesson, $review, $teacher->id, ['Authorization' => "Bearer {$token}"]];
    }

    private function oldView(int $review): void
    {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        DB::beginTransaction();
        $this->assertSame('pending', DB::table('LearningRecord')->where('id', $review)->value('Status'));
    }

    private function onPeer(callable $action): void
    {
        DB::setDefaultConnection(self::PEER);
        try {
            $action();
        } finally {
            DB::setDefaultConnection($this->primary);
        }
    }

    public function test_approved_record_snapshot_retains_a_student_without_any_contract(): void
    {
        [$owner, $direct, $course, $lesson, $review, , $headers] = $this->fixture();
        DB::table('LearningRecord')->where('id', $review)->update(['StudentID' => $direct]);
        $this->oldView($review);
        DB::connection(self::PEER)->table('LearningRecord')->where('id', $review)->update(['Status' => 'approved']);
        $this->assertSame('pending', DB::table('LearningRecord')->where('id', $review)->value('Status'));
        $this->deleteJson("/api/v1/students/{$direct}", [], $headers)->assertStatus(422);
        $this->deleteJson("/api/v1/students/{$owner}", [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/students/bulk-delete', ['student_ids' => [$direct]], $headers)
            ->assertStatus(422)->assertJsonPath('paid_student_ids', [$direct]);
        DB::commit();
        $this->assertDatabaseHas('Student', ['id' => $direct]);
        $this->assertDatabaseHas('Student', ['id' => $owner]);
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'StudentID' => $direct,
            'StudentClassID' => $course, 'ClassSessionID' => $lesson, 'Status' => 'approved']);
    }

    public function test_a_foreign_draft_must_be_reconciled_but_a_voided_review_is_not_active_history(): void
    {
        [$owner, $direct, $course, , $review, , $headers] = $this->fixture();
        DB::table('LearningRecord')->where('id', $review)->update(['StudentID' => $direct]);
        $this->deleteJson("/api/v1/students/{$direct}", [], $headers)->assertStatus(422);
        $this->deleteJson("/api/v1/students/{$owner}", [], $headers)->assertStatus(422);
        $this->deleteJson("/api/v1/student-classes/{$course}", [], $headers)->assertStatus(422)
            ->assertJsonPath('reasons', ['review_owner']);
        $this->postJson('/api/v1/students/bulk-delete', ['student_ids' => [$direct, $owner]], $headers)->assertStatus(422);
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'Status' => 'pending', 'StudentID' => $direct]);
        DB::table('LearningRecord')->where('id', $review)->update(['Status' => 'approved', 'VoidedAt' => now()]);
        $this->deleteJson("/api/v1/students/{$direct}", [], $headers)->assertOk();
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'StudentClassID' => $course]);
    }

    public function test_approval_after_snapshot_blocks_course_single_and_batch_deletion(): void
    {
        [$student, $plain, $course, $lesson, $review, $teacher, $headers] = $this->fixture();
        $this->oldView($review);
        $this->onPeer(fn () => $this->postJson("/api/v1/learning-records/{$review}/approve", [], $headers)->assertOk());
        $this->assertSame('pending', DB::table('LearningRecord')->where('id', $review)->value('Status'));
        $this->deleteJson("/api/v1/student-classes/{$course}", [], $headers)
            ->assertStatus(422)->assertJsonPath('reasons', ['approved_review']);
        $this->deleteJson("/api/v1/students/{$student}", [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/students/bulk-delete', ['student_ids' => [$plain, $student]], $headers)
            ->assertStatus(422)->assertJsonPath('paid_student_ids', [$student]);
        DB::commit();
        $this->assertDatabaseHas('Student', ['id' => $plain]);
        $this->assertDatabaseHas('ClassSession', ['ID' => $lesson]);
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'Status' => 'approved']);
        $this->assertDatabaseHas('User', ['id' => $teacher, 'TeachingSessionCount' => 1]);
    }

    public function test_deletion_first_prevents_a_stale_single_or_batch_approval_from_adding_to_teacher_count(): void
    {
        [, , $course, , $review, $teacher, $headers] = $this->fixture();
        $this->oldView($review);
        $this->onPeer(fn () => $this->deleteJson("/api/v1/student-classes/{$course}", [], $headers)->assertOk());
        $this->postJson("/api/v1/learning-records/{$review}/approve", [], $headers)->assertClientError();
        $this->postJson('/api/v1/learning-records/batch-approve', ['ids' => [$review]], $headers)->assertStatus(422);
        DB::commit();
        $this->assertDatabaseMissing('StudentClass', ['ID' => $course]);
        $this->assertDatabaseMissing('LearningRecord', ['id' => $review, 'Status' => 'approved']);
        $this->assertDatabaseHas('User', ['id' => $teacher, 'TeachingSessionCount' => 0]);
    }

    public function test_pending_review_cannot_be_claimed_between_purge_check_and_delete(): void
    {
        [$student, , , , $review, $teacher, $headers] = $this->fixture();
        $peer = DB::connection(self::PEER);
        $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $tested = false;
        DB::connection()->beforeExecuting(function ($sql) use ($peer, $review, &$tested) {
            if ($tested || !preg_match('/^delete from .LearningRecord. /i', $sql)) return;
            $tested = true;
            try {
                $peer->table('LearningRecord')->where('id', $review)->update(['Status' => 'approved']);
                $this->fail('A pending review was writable after the final history check.');
            } catch (QueryException $e) {
                $this->assertSame(1205, (int) ($e->errorInfo[1] ?? 0));
            }
        });
        $this->deleteJson("/api/v1/students/{$student}", [], $headers)->assertOk();
        $this->assertTrue($tested);
        $this->assertDatabaseMissing('LearningRecord', ['id' => $review]);
        $this->assertDatabaseHas('User', ['id' => $teacher, 'TeachingSessionCount' => 0]);
    }

    public function test_purging_one_family_does_not_block_another_familys_review_or_reply(): void
    {
        [$student, $plain, , , , $teacher, $headers] = $this->fixture();
        $campus = (int) DB::table('Student')->where('id', $plain)->value('CampusID');
        $another = StudentClass::query()->where('StudentID', $student)->firstOrFail()->replicate();
        $another->StudentID = $plain;
        $another->save();
        $slot = ['StudentClassID' => $another->ID, 'SessionDate' => today()->toDateString(),
            'StartTime' => '14:00:00', 'EndTime' => '15:00:00', 'created_at' => now(), 'updated_at' => now()];
        $session = DB::table('ClassSession')->insertGetId($slot + ['Status' => 'scheduled']);
        $review = DB::table('LearningRecord')->insertGetId($slot + ['TeacherID' => $teacher,
            'ClassSessionID' => $session, 'StudentID' => $plain, 'Content' => '另一堂', 'Status' => 'approved']);
        $feedback = DB::table('learning_record_feedbacks')->insertGetId([
            'learning_record_id' => $review, 'student_id' => $plain, 'student_class_id' => $another->ID,
            'class_session_id' => $session, 'teacher_id' => $teacher, 'campus_id' => $campus, 'content' => '另一戶',
        ]);
        $peer = DB::connection(self::PEER);
        $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $tested = false;
        DB::connection()->beforeExecuting(function ($sql) use ($peer, $review, $feedback, &$tested) {
            if ($tested || !preg_match('/^delete from .LearningRecord. /i', $sql)) return;
            $tested = true;
            $peer->transaction(function () use ($peer, $review, $feedback) {
                $this->assertNotNull($peer->table('LearningRecord')->where('id', $review)->lockForUpdate()->first());
                $this->assertNotNull($peer->table('learning_record_feedbacks')->where('id', $feedback)->lockForUpdate()->first());
            });
        });
        $this->deleteJson("/api/v1/students/{$student}", [], $headers)->assertOk();
        $this->assertTrue($tested);
        $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $feedback, 'student_id' => $plain]);
    }


    public function test_course_transfer_after_lookup_never_deletes_or_approves_on_behalf_of_a_new_student(): void
    {
        [, $plain, $course, , $review, $teacher, $headers] = $this->fixture();
        $this->oldView($review);
        DB::connection(self::PEER)->table('StudentClass')->where('ID', $course)->update(['StudentID' => $plain]);
        $this->deleteJson("/api/v1/student-classes/{$course}", [], $headers)->assertStatus(409);
        $this->postJson("/api/v1/learning-records/{$review}/approve", [], $headers)->assertStatus(422);
        $this->postJson('/api/v1/learning-records/batch-approve', ['ids' => [$review]], $headers)
            ->assertStatus(422)->assertJsonPath('approved', 0);
        DB::commit();
        $this->assertDatabaseHas('StudentClass', ['ID' => $course, 'StudentID' => $plain]);
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'Status' => 'pending']);
        $this->assertDatabaseHas('User', ['id' => $teacher, 'TeachingSessionCount' => 0]);
    }

    public function test_changing_teacher_after_lookup_requires_a_fresh_review(): void
    {
        [, , , , $review, $teacher, $headers] = $this->fixture();
        $this->oldView($review);
        DB::connection(self::PEER)->table('LearningRecord')->where('id', $review)->update(['TeacherID' => $this->userId]);
        $this->postJson("/api/v1/learning-records/{$review}/approve", [], $headers)->assertStatus(409);
        $this->postJson('/api/v1/learning-records/batch-approve', ['ids' => [$review]], $headers)
            ->assertStatus(422)->assertJsonPath('approved', 0);
        DB::commit();
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'Status' => 'pending', 'TeacherID' => $this->userId]);
        foreach ([$teacher, $this->userId] as $person) {
            $this->assertDatabaseHas('User', ['id' => $person, 'TeachingSessionCount' => 0]);
        }
    }


    public function test_campus_transfer_after_lookup_blocks_all_deletes_and_approvals(): void
    {
        [$student, $plain, $course, , $review, $teacher, $headers] = $this->fixture();
        $anotherCampus = CampusFactory::new()->create();
        $this->oldView($review);
        DB::connection(self::PEER)->table('Student')->where('id', $student)->update(['CampusID' => $anotherCampus->id]);
        $this->deleteJson("/api/v1/student-classes/{$course}", [], $headers)->assertForbidden();
        $this->deleteJson("/api/v1/students/{$student}", [], $headers)->assertForbidden();
        $this->postJson('/api/v1/students/bulk-delete', ['student_ids' => [$plain, $student]], $headers)->assertForbidden();
        $this->postJson("/api/v1/learning-records/{$review}/approve", [], $headers)->assertForbidden();
        $this->postJson('/api/v1/learning-records/batch-approve', ['ids' => [$review]], $headers)->assertClientError();
        $this->postJson('/api/v1/learning-records/backdoor-approve', [
            'StudentClassID' => $course, 'TeacherID' => $teacher, 'SessionDate' => today()->toDateString(),
        ], $headers)->assertForbidden();
        DB::commit();
        $this->assertDatabaseHas('Student', ['id' => $plain]);
        $this->assertDatabaseHas('Student', ['id' => $student, 'CampusID' => $anotherCampus->id]);
        $this->assertDatabaseHas('StudentClass', ['ID' => $course]);
        $this->assertDatabaseHas('LearningRecord', ['id' => $review, 'Status' => 'pending']);
        $this->assertDatabaseHas('User', ['id' => $teacher, 'TeachingSessionCount' => 0]);
    }
}
