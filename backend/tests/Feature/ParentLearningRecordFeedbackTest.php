<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ParentSession;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ParentLearningRecordFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_parent_upserts_feedback_for_own_approved_record(): void
    {
        $s = $this->record();
        $token = $this->parentToken($s['student_id']);

        $this->putJson($this->parentUrl($s), ['content' => '請老師下次協助加強英文單字'], $this->bearer($token))
            ->assertOk()
            ->assertJsonPath('feedback.learning_record_id', $s['record_id']);

        $this->putJson($this->parentUrl($s), ['content' => '更新：孩子已複習一次'], $this->bearer($token))
            ->assertOk();

        $this->assertSame(1, DB::table('learning_record_feedbacks')->where('learning_record_id', $s['record_id'])->count());
        $this->assertDatabaseHas('learning_record_feedbacks', [
            'learning_record_id' => $s['record_id'],
            'student_id' => $s['student_id'],
            'teacher_id' => $s['teacher_id'],
            'campus_id' => $s['campus_id'],
            'content' => '更新：孩子已複習一次',
        ]);
    }

    public function test_parent_feedback_guards_ownership_status_and_content(): void
    {
        $own = $this->record();
        $other = $this->record();
        $pending = $this->record(['status' => 'pending']);
        $otherPending = $this->record(['status' => 'pending']);
        $token = $this->parentToken($own['student_id']);

        $this->putJson($this->parentUrl($other), ['content' => '越權'], $this->bearer($token))->assertStatus(403);
        $this->putJson($this->parentUrl($otherPending), ['content' => '越權未核准'], $this->bearer($token))->assertStatus(403);
        $this->putJson($this->parentUrl($pending), ['content' => '未核准'], $this->bearer($this->parentToken($pending['student_id'])))->assertStatus(409);
        $this->putJson($this->parentUrl($own), ['content' => '   '], $this->bearer($token))->assertStatus(422);
        $this->putJson($this->parentUrl($own), ['content' => Str::repeat('a', 501)], $this->bearer($token))->assertStatus(422);
    }

    public function test_staff_feedback_list_scopes_teacher_and_director_campus(): void
    {
        $campusA = CampusFactory::new()->create();
        $campusB = CampusFactory::new()->create();
        $a = $this->record(['campus' => $campusA]);
        $b = $this->record(['campus' => $campusB]);
        $this->submit($a, '同分校');
        $this->submit($b, '跨分校');

        $teacherRes = $this->getJson('/api/v1/learning-record-feedbacks', $this->bearer($this->staffToken($a['teacher'], [$campusA->id])));
        $teacherRes->assertOk();
        $teacherIds = collect($teacherRes->json('data'))->pluck('learning_record_id')->all();
        $this->assertContains($a['record_id'], $teacherIds);
        $this->assertNotContains($b['record_id'], $teacherIds);

        $director = $this->user('A');
        $directorToken = $this->staffToken($director, [$campusA->id]);
        $directorRes = $this->getJson("/api/v1/learning-record-feedbacks?branch_id={$campusA->id}", $this->bearer($directorToken));
        $directorRes->assertOk();
        $directorIds = collect($directorRes->json('data'))->pluck('learning_record_id')->all();
        $this->assertContains($a['record_id'], $directorIds);
        $this->assertNotContains($b['record_id'], $directorIds);
        $this->getJson("/api/v1/learning-record-feedbacks?branch_id={$campusB->id}", $this->bearer($directorToken))->assertStatus(403);
    }

    public function test_staff_unread_feedback_count_scopes_by_role_and_mark_read(): void
    {
        $campusA = CampusFactory::new()->create();
        $campusB = CampusFactory::new()->create();
        $a = $this->record(['campus' => $campusA]);
        $b = $this->record(['campus' => $campusB]);
        $this->submit($a, '老師可見');
        $this->submit($b, '跨分校');

        $teacherToken = $this->staffToken($a['teacher'], [$campusA->id]);
        $this->getJson('/api/v1/me/unread-feedback-count', $this->bearer($teacherToken))
            ->assertOk()
            ->assertJsonPath('count', 1);

        $director = $this->user('A');
        $directorToken = $this->staffToken($director, [$campusA->id]);
        $this->getJson('/api/v1/me/unread-feedback-count', $this->bearer($directorToken))
            ->assertOk()
            ->assertJsonPath('count', 1);
        $this->getJson("/api/v1/me/unread-feedback-count?branch_id={$campusB->id}", $this->bearer($directorToken))
            ->assertStatus(403);

        $feedbackId = DB::table('learning_record_feedbacks')
            ->where('learning_record_id', $a['record_id'])
            ->value('id');
        $this->postJson("/api/v1/learning-record-feedbacks/{$feedbackId}/read", [], $this->bearer($teacherToken))
            ->assertOk();
        $this->getJson('/api/v1/me/unread-feedback-count', $this->bearer($teacherToken))
            ->assertOk()
            ->assertJsonPath('count', 0);
        $this->getJson('/api/v1/me/unread-feedback-count', $this->bearer($directorToken))
            ->assertOk()
            ->assertJsonPath('count', 1);
    }

    public function test_first_posts_for_different_students_can_insert_in_the_same_index_gap(): void
    {
        $a = $this->record();
        $b = $this->record();
        $this->assertDatabaseCount('learning_record_feedbacks', 0);
        $headers = $this->bearer($this->parentToken($a['student_id']));
        $record = DB::table('LearningRecord')->find($b['record_id']);
        // Pause A just before its INSERT. B must be able to insert into the same
        // empty index range while A still owns any locks taken by the request.
        config(['database.connections.feedback_peer' => config('database.connections.'.DB::getDefaultConnection())]);
        $peer = DB::connection('feedback_peer');
        $inserted = false;
        try {
            $peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $peer->beginTransaction();
            DB::connection()->beforeExecuting(function ($sql) use ($peer, $b, $record, &$inserted) {
                if ($inserted || !str_starts_with($sql, 'insert into `learning_record_feedbacks`')) {
                    return;
                }
                $inserted = $peer->table('learning_record_feedbacks')->insert([
                    'learning_record_id' => $b['record_id'], 'student_id' => $b['student_id'],
                    'student_class_id' => $record->StudentClassID, 'class_session_id' => $record->ClassSessionID,
                    'teacher_id' => $b['teacher_id'], 'campus_id' => $b['campus_id'], 'content' => '第二戶',
                ]);
            });
            $this->putJson($this->parentUrl($a), ['content' => '第一戶'], $headers)->assertOk();
            $this->assertTrue($inserted);
            $this->assertSame(1, $peer->table('learning_record_feedbacks')->where('learning_record_id', $b['record_id'])->count());
            $this->assertDatabaseHas('learning_record_feedbacks', ['learning_record_id' => $a['record_id'], 'content' => '第一戶']);
        } finally {
            $peer->rollBack();
            DB::purge('feedback_peer');
        }
    }

    private function continuityFixture(): array
    {
        \Illuminate\Support\Facades\Http::fake();
        $this->freezeTime();
        $s = $this->record();
        $lesson = DB::table('LearningRecord')->find($s['record_id']);
        $s['session_id'] = $lesson->ClassSessionID;
        $s['course_id'] = $lesson->StudentClassID;
        $parent = $this->bearer($this->parentToken($s['student_id']));
        $director = $this->bearer($this->staffToken($this->user('A'), [$s['campus_id']]));
        return [$s, $this->parentUrl($s), $parent, $director];
    }

    private function assertContinuedConversation(array $s, int $id, array $parent, array $director): void
    {
        $url = $this->parentUrl($s);
        $this->getJson($url, $parent)->assertOk()->assertJsonPath('feedback.id', $id);
        $this->postJson($url.'/reply', ['content' => '追問'], $parent)->assertOk();
        $this->assertDatabaseHas('learning_record_feedback_replies', ['feedback_id' => $id, 'content' => '追問']);
        $this->getJson('/api/v1/me/unread-feedback-count', $director)->assertOk()->assertJsonPath('count', 1);
        $this->getJson('/api/v1/learning-record-feedbacks/analytics', $director)->assertOk()
            ->assertJsonPath('data.summary.approved_records', 1)->assertJsonPath('data.summary.replied_records', 1);
        $teacher = $this->bearer($this->staffToken($s['teacher'], [$s['campus_id']]));
        $this->postJson("/api/v1/learning-record-feedbacks/{$id}/reply", ['content' => '回覆'], $teacher)->assertOk();
    }

    private function continuationCourse(int $studentId, int $teacherId): int
    {
        return DB::table('StudentClass')->insertGetId([
            'StudentID' => $studentId, 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(30)->toDateString(),
            'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 500, 'Paid' => 0, 'Rate' => 1000,
            'Stop' => 0, 'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionCount' => 10,
            'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
    }

    public function test_existing_replies_follow_successive_audited_contract_reassignments(): void
    {
        [$record, $url, $parent, $director] = $this->continuityFixture();
        $id = $this->putJson($url, ['content' => '原留言'], $parent)->assertOk()->json('feedback.id');
        $this->postJson($url.'/reply', ['content' => '原追問'], $parent)->assertOk();

        for ($moves = 0; $moves <= 2; $moves++) {
            $this->getJson($url, $parent)->assertOk()->assertJsonPath('feedback.id', $id)
                ->assertJsonPath('feedback.content', '原留言')->assertJsonPath('feedback.replies.0.content', '原追問');
            $this->assertContinuedConversation($record, $id, $parent, $director);
            if ($moves < 2) {
                $target = $this->continuationCourse($record['student_id'], $record['teacher_id']);
                $this->postJson("/api/v1/class-sessions/{$record['session_id']}/reassign-contract",
                    ['new_student_class_id' => $target, 'reason' => '同生同科續約'], $director)->assertOk();
            }
        }

    }

    public function test_substitutes_feedback_follows_the_lesson_only_to_the_assessment_authors_contract(): void
    {
        [$record, $url, $parent, $director] = $this->continuityFixture();
        $contractTeacher = $this->user('T');
        DB::table('StudentClass')->where('ID', $record['course_id'])->update(['TeacherID' => $contractTeacher->id]);
        $id = $this->putJson($url, ['content' => '請代課老師指導'], $parent)->assertOk()->json('feedback.id');
        $move = "/api/v1/class-sessions/{$record['session_id']}/reassign-contract";

        $wrong = $this->continuationCourse($record['student_id'], $contractTeacher->id);
        $this->postJson($move, ['new_student_class_id' => $wrong, 'reason' => '改掛原約老師'], $director)
            ->assertStatus(409)->assertJsonPath('code', 'approved_assessment_teacher_locked');
        $this->assertDatabaseMissing('class_session_reassignments', ['class_session_id' => $record['session_id']]);

        $target = $this->continuationCourse($record['student_id'], $record['teacher_id']);
        $this->postJson($move, ['new_student_class_id' => $target, 'reason' => '改掛實授老師'], $director)->assertOk();
        $this->getJson($url, $parent)->assertOk()->assertJsonPath('feedback.id', $id)
            ->assertJsonPath('feedback.content', '請代課老師指導');
        $this->postJson($url.'/reply', ['content' => '改掛後追問'], $parent)->assertOk();
        $this->assertDatabaseHas('learning_record_feedback_replies', ['feedback_id' => $id, 'content' => '改掛後追問']);
        $author = $this->bearer($this->staffToken($record['teacher'], [$record['campus_id']]));
        $original = $this->bearer($this->staffToken($contractTeacher, [$record['campus_id']]));
        $this->getJson('/api/v1/me/unread-feedback-count', $author)->assertOk()->assertJsonPath('count', 1);
        $this->getJson('/api/v1/me/unread-feedback-count', $original)->assertOk()->assertJsonPath('count', 0);
        $this->getJson("/api/v1/learning-record-feedbacks/{$id}/replies", $original)->assertForbidden();
    }

    public static function lessonMoves(): array
    {
        return [['split'], ['cutover'], ['entitlement'], ['change-default-teacher'], ['shared-subject']];
    }

    // each of these moves keeps the same approved assessment and teacher.
    #[\PHPUnit\Framework\Attributes\DataProvider('lessonMoves')]
    public function test_feedback_stays_with_the_taught_lesson(string $move): void
    {
        [$s, $url, $parent, $director] = $this->continuityFixture();
        $id = $this->putJson($url, ['content' => '原留言'], $parent)->assertOk()->json('feedback.id');
        $target = $this->continuationCourse($s['student_id'], $s['teacher_id']);
        DB::table('StudentClass')->whereIn('ID', [$s['course_id'], $target])
            ->update(['ScheduleMode' => 'count', 'rate_unit' => 'session', 'Charge' => 10000]);
        if ($move === 'entitlement') {
            app(\App\Services\SessionEntitlementTransferService::class)->transfer(
                $s['course_id'], $target, $s['session_id'], '續約轉移', 'feedback-test');
        } elseif (in_array($move, ['split', 'cutover'], true)) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $s['course_id'], 'SessionDate' => now()->subDays(2)->toDateString(),
                'StartTime' => '14:00', 'EndTime' => '15:00', 'Status' => 'attended',
            ]);
            $payload = $move === 'split' ? ['session_ids' => [$s['session_id']]]
                : ['teacher_id' => $this->user('T')->id, 'subject' => 'Math'];
            $this->postJson("/api/v1/student-classes/{$s['course_id']}/split-contract", $payload + [
                'start_date' => now()->subDay()->toDateString(), 'reason' => '拆分原合約',
            ], $director)->assertCreated();
        } else {
            if ($move === 'shared-subject') {
                $package = DB::table('course_packages')->insertGetId([
                    'student_id' => $s['student_id'], 'campus_id' => $s['campus_id'], 'name' => '共用方案',
                    'total_sessions' => 10, 'remaining_sessions' => 10, 'billing_mode' => 'count',
                ]);
                DB::table('StudentClass')->whereIn('ID', [$s['course_id'], $target])
                    ->update(['PackageID' => $package]);
                DB::table('StudentClass')->where('ID', $target)->update(['SubjectID' => 2]);
            }
            $this->postJson("/api/v1/class-sessions/{$s['session_id']}/reassign-contract",
                ['new_student_class_id' => $target, 'reason' => '同生改掛'], $director)->assertOk();
            if ($move === 'change-default-teacher') {
                $next = $this->user('T');
                DB::table('StudentClass')->where('ID', $target)->update(['TeacherID' => $next->id]);
                $this->getJson("/api/v1/learning-record-feedbacks/{$id}/replies",
                    $this->bearer($this->staffToken($next, [$s['campus_id']])))->assertForbidden();
            }
        }

        $this->assertContinuedConversation($s, $id, $parent, $director);
        $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $id, 'student_class_id' => $s['course_id']]);
    }

    public function test_mark_read_does_not_touch_feedback_updated_at(): void
    {
        $campus = CampusFactory::new()->create();
        $s = $this->record(['campus' => $campus]);
        $this->submit($s, '請老師下次協助確認作業訂正');

        $feedbackId = DB::table('learning_record_feedbacks')
            ->where('learning_record_id', $s['record_id'])
            ->value('id');
        $parentUpdatedAt = Carbon::parse('2026-04-26 10:00:00');
        DB::table('learning_record_feedbacks')
            ->where('id', $feedbackId)
            ->update(['updated_at' => $parentUpdatedAt]);

        Carbon::setTestNow(Carbon::parse('2026-04-26 10:05:00'));
        try {
            $teacherToken = $this->staffToken($s['teacher'], [$campus->id]);
            $this->postJson("/api/v1/learning-record-feedbacks/{$feedbackId}/read", [], $this->bearer($teacherToken))
                ->assertOk();

            $row = DB::table('learning_record_feedbacks')->where('id', $feedbackId)->first();
            $this->assertSame($parentUpdatedAt->format('Y-m-d H:i:s'), Carbon::parse($row->updated_at)->format('Y-m-d H:i:s'));
            $this->assertSame('2026-04-26 10:05:00', Carbon::parse($row->last_read_by_teacher_at)->format('Y-m-d H:i:s'));

            $this->getJson('/api/v1/me/unread-feedback-count', $this->bearer($teacherToken))
                ->assertOk()
                ->assertJsonPath('count', 0);

            $records = $this->getJson('/api/v1/learning-records?per_page=100', $this->bearer($teacherToken))
                ->assertOk()
                ->json('data');
            $record = collect($records)->firstWhere('id', $s['record_id']);
            $this->assertNotNull($record);
            $this->assertFalse($record['parent_feedback']['unread_for_teacher']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_feedback_analytics_returns_reply_rate_and_pending_preview(): void
    {
        $campus = CampusFactory::new()->create();
        $teacherA = $this->user('T');
        $teacherB = $this->user('T');

        $a1 = $this->record(['campus' => $campus, 'teacher' => $teacherA]);
        $a2 = $this->record(['campus' => $campus, 'teacher' => $teacherA]);
        $b1 = $this->record(['campus' => $campus, 'teacher' => $teacherB]);
        $this->submit($a1, '第一筆回饋');
        $this->submit($b1, '第二筆回饋');

        $director = $this->user('A');
        $directorToken = $this->staffToken($director, [$campus->id]);
        $res = $this->getJson("/api/v1/learning-record-feedbacks/analytics?branch_id={$campus->id}&days=14", $this->bearer($directorToken));
        $res->assertOk()
            ->assertJsonPath('data.summary.approved_records', 3)
            ->assertJsonPath('data.summary.replied_records', 2)
            ->assertJsonPath('data.summary.unreplied_records', 1);

        $teacherRows = collect($res->json('data.by_teacher'));
        $teacherARow = $teacherRows->firstWhere('teacher_id', $teacherA->id);
        $this->assertNotNull($teacherARow);
        $this->assertSame(2, (int) $teacherARow['approved_records']);
        $this->assertSame(1, (int) $teacherARow['replied_records']);
        $this->assertSame(1, (int) $teacherARow['unreplied_records']);

        $teacherRes = $this->getJson('/api/v1/learning-record-feedbacks/analytics?days=14', $this->bearer($this->staffToken($teacherA, [$campus->id])));
        $teacherRes->assertOk()
            ->assertJsonPath('data.summary.approved_records', 2)
            ->assertJsonPath('meta.scope_role', 'teacher');
        $this->assertCount(1, $teacherRes->json('data.by_teacher'));
        $this->assertNotEmpty($res->json('data.pending_preview'));
        $this->assertSame($a2['record_id'], $res->json('data.pending_preview.0.learning_record_id'));
    }

    private function submit(array $s, string $content): void
    {
        $this->putJson($this->parentUrl($s), ['content' => $content], $this->bearer($this->parentToken($s['student_id'])))->assertOk();
    }

    private function record(array $o = []): array
    {
        $campus = $o['campus'] ?? CampusFactory::new()->create();
        $teacher = $o['teacher'] ?? $this->user('T');
        UserCampus::firstOrCreate(['CampusID' => $campus->id, 'UserID' => $teacher->id], ['Approved' => 1]);
        $student = StudentFactory::new()->create(['CampusID' => $campus->id]);
        $sc = DB::table('StudentClass')->insertGetId([
            'StudentID' => $student->id, 'TeacherID' => $teacher->id, 'GradeID' => 1, 'SubjectID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(30)->toDateString(),             'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 500, 'Paid' => 0, 'Rate' => 1000,
            'Stop' => 0, 'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionCount' => 10,
            'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
        $date = now()->subDay()->toDateString();
        $cs = DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $sc, 'SessionDate' => $date, 'StartTime' => '14:00', 'EndTime' => '15:00', 'Status' => 'attended',
        ]);
        $lr = DB::table('LearningRecord')->insertGetId([
            'StudentID' => $student->id, 'StudentClassID' => $sc, 'ClassSessionID' => $cs, 'TeacherID' => $teacher->id,
            'Subject' => 'English', 'SessionDate' => $date, 'StartTime' => '14:00', 'EndTime' => '15:00',
            'Content' => '課堂內容', 'Status' => $o['status'] ?? 'approved', 'ApprovedBy' => 1,
            'ApprovedAt' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['record_id' => $lr, 'student_id' => $student->id, 'teacher_id' => $teacher->id, 'teacher' => $teacher, 'campus_id' => $campus->id];
    }

    private function user(string $type): User
    {
        return User::create([
            'LoginName' => Str::random(8) . '@test.com', 'Name' => 'Feedback User', 'PSW' => 'secret',
            'type' => $type, 'phone' => (string) random_int(900000000, 999999999), 'MustChangePassword' => false,
        ]);
    }

    private function parentToken(int $studentId): string
    {
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => $studentId, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);
        return $raw;
    }

    private function staffToken(User $user, array $campusIds): string
    {
        foreach ($campusIds as $id) UserCampus::firstOrCreate(['CampusID' => $id, 'UserID' => $user->id], ['Admin' => $user->type !== 'T', 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }

    private function parentUrl(array $s): string
    {
        return "/api/v1/parent/learning-records/{$s['record_id']}/feedback";
    }

    private function bearer(string $token): array
    {
        return ['Authorization' => 'Bearer ' . $token];
    }
}
