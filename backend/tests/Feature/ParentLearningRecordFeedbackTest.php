<?php

namespace Tests\Feature;

use App\Exceptions\FeedbackBusy;
use App\Models\AuthToken;
use App\Models\LearningRecordFeedback;
use App\Models\LearningRecordFeedbackReply;
use App\Models\StudentLineBinding;
use App\Models\ParentSession;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\LearningRecordFeedbackScope;
use App\Support\DeadlockRetry;
use Carbon\Carbon;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ParentLearningRecordFeedbackTest extends TestCase
{
    use RefreshDatabase;
    use \Tests\Concerns\AssertsQueryBudget;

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
        $this->assertSame(1, \App\Services\LearningRecordFeedbackScope::unreadForDirector($campusA->id));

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

    public function test_feedback_analytics_uses_the_course_for_records_without_a_student_snapshot(): void
    {
        $campus = CampusFactory::new()->create();
        $mine = $this->record(['campus' => $campus]);
        $otherTeacher = $this->record(['campus' => $campus]);
        $elsewhere = $this->record();
        DB::table('LearningRecord')->whereIn('id', array_column([$mine, $otherTeacher, $elsewhere], 'record_id'))
            ->update(['StudentID' => 0]);
        $this->submit($mine, '回饋');

        $path = '/api/v1/learning-record-feedbacks/analytics?days=7';
        $director = $this->staffToken($this->user('A'), [$campus->id]);
        $this->getJson($path, $this->bearer($director))->assertOk()
            ->assertJsonPath('data.summary.approved_records', 2)
            ->assertJsonPath('data.summary.replied_records', 1)
            ->assertJsonPath('data.summary.unreplied_records', 1)
            ->assertJsonCount(1, 'data.pending_preview')
            ->assertJsonPath('data.pending_preview.0.learning_record_id', $otherTeacher['record_id']);
        $this->getJson($path.'&branch_id='.$elsewhere['campus_id'], $this->bearer($director))->assertForbidden();
        $this->getJson($path, $this->bearer($this->staffToken($mine['teacher'], [$campus->id])))->assertOk()
            ->assertJsonPath('data.summary.approved_records', 1)
            ->assertJsonPath('data.summary.replied_records', 1)
            ->assertJsonCount(0, 'data.pending_preview');
    }

    public function test_voided_or_conflicting_records_stay_out_of_the_approved_summary(): void
    {
        $campus = CampusFactory::new()->create();
        $void = $this->record(['campus' => $campus]);
        $wrong = $this->record(['campus' => $campus]);
        $elsewhere = $this->record();
        $this->submit($void, '回饋');
        DB::table('LearningRecord')->where('id', $void['record_id'])->update(['VoidedAt' => now()]);
        DB::table('LearningRecord')->where('id', $wrong['record_id'])->update(['StudentID' => $elsewhere['student_id']]);

        $this->getJson($this->parentUrl($wrong), $this->bearer($this->parentToken($wrong['student_id'])))
            ->assertStatus(409);
        $this->assertDatabaseMissing('learning_record_feedbacks', ['learning_record_id' => $wrong['record_id']]);

        foreach ([$campus->id, $elsewhere['campus_id']] as $id) {
            $director = $this->staffToken($this->user('A'), [$id]);
            $count = (int) ($id === $elsewhere['campus_id']);
            $this->getJson('/api/v1/learning-record-feedbacks/analytics', $this->bearer($director))
                ->assertOk()->assertJsonPath('data.summary.approved_records', $count)
                ->assertJsonPath('data.summary.replied_records', 0)
                ->assertJsonCount($count, 'data.pending_preview');
        }
    }

    private function moveFixture(): array
    {
        Http::fake();
        $this->freezeTime();
        $s = $this->record();
        $parent = $this->bearer($this->parentToken($s['student_id']));
        $director = $this->bearer($this->staffToken($this->user('A'), [$s['campus_id']]));
        return [$s, $this->parentUrl($s), $parent, $director];
    }

    private function assertThreadAccessible(array $s, int $id, array $parent, array $director): void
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

    private function assertRejectedChanges(\Illuminate\Database\Query\Builder $row, array $changes, callable $denied): void
    {
        foreach ($changes as $column => $wrong) {
            $original = $row->value($column);
            $row->update([$column => $wrong]);
            $denied();
            $row->update([$column => $original]);
        }
    }

    public function test_a_racing_first_insert_never_overwrites_a_conversation_without_rechecking(): void
    {
        [, $url, $headers] = $this->moveFixture();
        $this->mock(\App\Services\FeedbackPushNotifier::class)->shouldNotReceive('notifyParentSubmitted');
        // Inject the competing insert after the existence probe. Both writes here
        // use the test savepoint, so the nested request must decline, never retry.
        $locks = [];
        DB::listen(static function ($event) use (&$locks) {
            if (str_ends_with($event->sql, 'for update nowait')) $locks[] = $event->sql;
        });
        $entered = 0;
        LearningRecordFeedback::creating(static function ($thread) use (&$entered) {
            ++$entered;
            DB::table('learning_record_feedbacks')->insert(['content' => '另一個登入先送出'] + $thread->getAttributes());
        });
        $this->putJson($url, ['content' => '第一次提問'], $headers)->assertStatus(409);
        $this->assertSame(1, $entered);
        $this->assertStringContainsString('join `ClassSession`', implode("\n", $locks));
        $this->assertStringNotContainsString('learning_record_feedbacks', implode("\n", $locks));
        $this->assertDatabaseCount('learning_record_feedbacks', 0);
        $this->assertDatabaseCount('learning_record_feedback_replies', 0);
    }

    public function test_feedback_releases_the_transaction_when_the_lesson_is_busy(): void
    {
        // RefreshDatabase still owns the newly inserted lesson. A second connection
        // cannot lock it, just as when a director holds it for contract reassignment.
        $s = $this->record();
        $original = DB::getDefaultConnection();
        config(['database.connections.feedback_reader' => config('database.connections.'.$original)]);
        try {
            DB::setDefaultConnection('feedback_reader');
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach ([true, false] as $write) {
                $depths = [];
                try {
                    LearningRecordFeedbackScope::transaction(function () use ($s, $write, &$depths) {
                        $depths[] = DB::transactionLevel();
                        $query = DB::table('ClassSession')->where('id', $s['session_id']);

                        return LearningRecordFeedbackScope::lockedRow($query, ['id'], $write);
                    });
                    $this->fail('Must not proceed past a busy lesson');
                } catch (FeedbackBusy $e) {
                    $this->assertContains((int) $e->getPrevious()->errorInfo[1], [3572, 1205]);
                    $this->assertSame(array_fill(0, DeadlockRetry::ATTEMPTS, 1), $depths);
                    $this->assertSame(0, DB::transactionLevel());
                }
            }
        } finally {
            DB::setDefaultConnection($original);
            DB::purge('feedback_reader');
        }
    }

    public function test_different_logins_lock_the_student_before_either_course_on_moved_feedback(): void
    {
        [$s, $url, $parent, $director] = $this->moveFixture();
        $other = $this->bearer($this->parentToken($s['student_id']));
        [$id] = $this->submitAcrossMoves($s, 'FR', $parent, $director);
        // #6707: different sessions do not serialize on the parent token. Whichever
        // contract the optimizer starts with, every locking join needs the same owner first.
        $locks = [];
        DB::listen(static function ($event) use (&$locks) {
            if (preg_match('/(for update|lock in share mode|for share)( nowait)?$/i', $event->sql)
                && preg_match('/from `(?:Student|LearningRecord)`/i', $event->sql)) {
                $locks[] = [$event->sql, $event->bindings];
            }
        });
        foreach ([
            fn () => $this->getJson($url, $other),
            fn () => $this->postJson($url.'/reply', ['content' => '追問'], $parent),
            fn () => $this->postJson("/api/v1/learning-record-feedbacks/{$id}/reply", ['content' => '答覆'], $director),
        ] as $action) {
            $locks = [];
            $action()->assertOk();
            $this->assertNotEmpty($locks);
            foreach ($locks as $i => [$sql, $bindings]) {
                if ($i % 2 === 0) {
                    $this->assertStringContainsString('from `Student` where', $sql);
                    $this->assertSame([$s['student_id'], $s['campus_id']], array_map('intval', $bindings));
                } else {
                    $this->assertStringContainsString('join `StudentClass`', $sql);
                    $this->assertStringEndsWith(' nowait', $sql);
                    $this->assertSame(str_ends_with($locks[$i - 1][0], 'for update'), str_ends_with($sql, 'for update nowait'));
                }
            }
            $this->assertSame(0, count($locks) % 2);
        }
    }

    public static function mixedMoves(): array
    {
        return [['FP'], ['FRR'], ['FT'], ['FRT'], ['FTR'], ['FRTR'], ['FTRTR'], ['FRC'], ['FCR'], ['FRCR'],
            ['RTFT'], ['RCFT'], ['RCFTT'], ['RTCFT'], ['RCTFT'], ['RTFCT'], ['RTFC'], ['RTFTC'],
            ['FCT'], ['FTC'], ['RSFS'], ['RCFC'], ['WTFT'], ['RCCFCCT'], ['FCCC'], ['FTCCCT']];
    }

    // #6707: F = feedback, R = reassignment, T = session transfer, C/S = different/same subject cutover, W = HQ move, P = shared plan.
    #[\PHPUnit\Framework\Attributes\DataProvider('mixedMoves')]
    public function test_feedback_follows_mixed_moves_of_the_same_lesson(string $sequence): void
    {
        [$s, $url, $parent, $director] = $this->moveFixture();
        [$id, $replacements] = $this->submitAcrossMoves($s, $sequence, $parent, $director);
        $this->assertThreadAccessible($s, $id, $parent, $director);

        if ($sequence === 'FP') {
            $package = DB::table('StudentClass')->where('ID', $s['course_id'])->value('PackageID');
            DB::table('course_packages')->where('id', $package)->update(['campus_id' => CampusFactory::new()->create()->id]);
            $this->getJson($url, $parent)->assertStatus(409);
        }
        if ($sequence === 'FRR') {
            $campus = CampusFactory::new()->create();
            DB::table('Student')->where('id', $s['student_id'])->update(['CampusID' => $campus->id]);
            $this->getJson($url, $parent)->assertStatus(409)->assertJsonMissingPath('feedback');
            $this->postJson($url.'/reply', ['content' => '轉校後追問'], $parent)->assertStatus(409);
            foreach ([$director, $this->bearer($this->staffToken($this->user('A'), [$campus->id]))] as $staff) {
                $this->getJson('/api/v1/me/unread-feedback-count', $staff)->assertOk()->assertJsonPath('count', 0);
            }
            return;
        }
        if ($sequence === 'FT') {
            $this->assertDatabaseMissing('class_session_reassignments', ['class_session_id' => $s['session_id']]);
            $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $id, 'student_class_id' => $s['course_id']]);
        }
        foreach ($replacements as $replacement) {
            $member = DB::table('course_contract_group_members')->where('student_class_id', $replacement);
            $invalid = ['effective_from' => now()->addDay(), 'unlinked_at' => now(), 'created_at' => now()->addDay(), 'sequence' => 0];
            $this->assertRejectedChanges($member, $invalid, fn () => $this->getJson($url, $parent)->assertStatus(409));
        }
        if (substr_count($sequence, 'R') === 2) {
            $count = fn () => \App\Services\LearningRecordFeedbackScope::unreadForDirector($s['campus_id']);
            $this->assertSame(1, $this->assertQueryCountAtMost(1, fn () => $this->assertSame(1, $count())));
            $first = DB::table('class_session_reassignments')->where('class_session_id', $s['session_id'])->orderBy('id')->first();
            if ($sequence === 'FTRTR') {
                // Timestamps can arrive out of order. A later timestamp cannot hide a conflicting step.
                DB::table('class_session_reassignments')->where('id', $first->id)->update(['created_at' => now()->addSecond()]);
                $this->getJson($url, $parent)->assertOk();
            }
            DB::table('StudentClass')->where('ID', $first->new_student_class_id)
                ->update(['teaching_campus_id' => CampusFactory::new()->create()->id]);
            $this->getJson($url, $parent)->assertStatus(409);
            $this->getJson('/api/v1/me/unread-feedback-count', $director)->assertOk()->assertJsonPath('count', 0);
        }
    }

    private function submitAcrossMoves(array $s, string $sequence, array $parent, array $director): array
    {
        $path = [$s['course_id']];
        foreach (str_split($sequence) as $move) {
            if ($sequence !== 'FRTR') $this->travel(2)->seconds();
            if ($move === 'F') {
                $id = $this->putJson($this->parentUrl($s), ['content' => '原留言'], $parent)->assertOk()->json('feedback.id');
                continue;
            }
            $source = end($path);
            $course = DB::table('StudentClass')->where('ID', $source);
            $course->update(['ScheduleMode' => 'count', 'rate_unit' => 'session', 'Charge' => 10000]);
            if ($move === 'C' || $move === 'S') {
                $math = \App\Services\FrontendSubjectIdResolver::resolve('Math');
                $subject = $move === 'S' ? null : ($course->value('SubjectID') === $math ? 'English' : 'Math');
                $source = $this->postJson("/api/v1/student-classes/{$source}/split-contract", [
                    'subject' => $subject, 'teacher_id' => $s['teacher_id'], 'reason' => '拆約轉課',
                    'start_date' => now()->subDay()->toDateString(),
                ], $director)->assertCreated()->json('new_course.id');
                $replacements[] = $source;
                $path[] = $source;
                $this->assertSame($move === 'S', $course->value('SubjectID') === DB::table('StudentClass')->where('ID', $source)->value('SubjectID'));
                continue;
            }
            $target = $this->course($s['student_id'], $s['teacher_id']);
            DB::table('StudentClass')->where('ID', $target)
                ->update(['ScheduleMode' => 'count', 'SubjectID' => $course->value('SubjectID')]);
            if ($move === 'W') {
                $course->update(['Stop' => 1, 'closed_reason' => 'waived']);
                $hq = $this->bearer($this->staffToken($this->user('S'), []));
                $url = "/api/v1/admin/lessons/{$s['session_id']}/move-from-waived";
                $data = ['basis' => 'founder_ruling', 'basis_note' => '總部確認搬課', 'new_student_class_id' => $target];
                $token = $this->postJson($url, $data, $hq)->assertOk()->assertJsonPath('eligible', true)->json('preview_token');
                $this->postJson($url, $data + ['dry_run' => false, 'preview_token' => $token], $hq)->assertOk();
            } elseif ($move === 'R' || $move === 'P') {
                if ($move === 'P') {
                    $pool = DB::table('course_packages')->insertGetId([
                        'student_id' => $s['student_id'], 'campus_id' => $s['campus_id'], 'name' => '共用方案',
                        'total_sessions' => 10, 'remaining_sessions' => 10, 'billing_mode' => 'count',
                    ]);
                    $course->update(['PackageID' => $pool]);
                    DB::table('StudentClass')->where('ID', $target)
                        ->update(['PackageID' => $pool, 'SubjectID' => 2, 'rate_unit' => 'session', 'Charge' => 10000]);
                }
                $this->postJson("/api/v1/class-sessions/{$s['session_id']}/reassign-contract",
                    ['new_student_class_id' => $target, 'reason' => '同生改掛'], $director)->assertOk();
            } else {
                $this->postJson("/api/v1/student-classes/{$source}/transfer-sessions",
                    ['session_ids' => [$s['session_id']], 'target_student_class_id' => $target], $director)->assertOk();
            }
            $path[] = $target;
        }
        return [$id, $replacements ?? [], $path];
    }

    // #6707: A → B (reassignment), B → C (transfer), feedback at C, C → D → E (transfers).
    public function test_feedback_created_between_transfers_after_reassignment_requires_the_actual_lesson_moves(): void
    {
        [$s, $url, $parent, $director] = $this->moveFixture();
        [$id, , [, $b, $c, $d, $e]] = $this->submitAcrossMoves($s, 'RTFTT', $parent, $director);
        $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $id, 'student_class_id' => $c]);
        $this->assertDatabaseHas('ClassSession', ['id' => $s['session_id'], 'StudentClassID' => $e]);
        $this->assertDatabaseHas('LearningRecord', ['id' => $s['record_id'], 'StudentClassID' => $e]);
        $this->assertSame([$b], DB::table('class_session_reassignments')->where('class_session_id', $s['session_id'])
            ->pluck('new_student_class_id')->all());
        $moves = DB::table('schedule_audit_logs')->where('session_id', $s['session_id'])->orderBy('id')->get();
        $this->assertSame([[$b, $c], [$c, $d], [$d, $e]], $moves->map(fn ($row) => [
            json_decode($row->old_data)->StudentClassID, json_decode($row->new_data)->StudentClassID,
        ])->all());

        $this->assertThreadAccessible($s, $id, $parent, $director);

        // Neither another same-student/same-subject contract nor a move for another lesson proves this path.
        $unrelated = $this->course($s['student_id'], $s['teacher_id']);
        $feedback = DB::table('learning_record_feedbacks')->where('id', $id);
        $feedback->update(['student_class_id' => $unrelated]);
        $this->getJson($url, $parent)->assertStatus(409)->assertJsonMissingPath('feedback');
        $this->postJson($url.'/reply', ['content' => '不可追問'], $parent)->assertStatus(409);
        $this->getJson('/api/v1/learning-record-feedbacks/analytics', $director)->assertOk()
            ->assertJsonPath('data.summary.approved_records', 0)->assertJsonPath('data.summary.replied_records', 0);
        $feedback->update(['student_class_id' => $c]);
        $other = $this->record();
        foreach ($moves as $move) {
            $row = DB::table('schedule_audit_logs')->where('id', $move->id);
            $wrongCourse = json_encode(['StudentClassID' => $unrelated]);
            $this->assertRejectedChanges($row, [
                'session_id' => $other['session_id'], 'branch_id' => $other['campus_id'],
                'old_data' => $wrongCourse, 'new_data' => $wrongCourse,
                'created_at' => $move === $moves->first() ? now() : now()->subMinute(),
            ], fn () => $this->getJson($url, $parent)->assertStatus(409));
        }
        foreach ([$b, $d] as $intermediate) {
            $this->assertRejectedChanges(DB::table('StudentClass')->where('ID', $intermediate), [
                'StudentID' => $other['student_id'], 'teaching_campus_id' => $other['campus_id'], 'SubjectID' => 2,
            ], fn () => $this->getJson($url, $parent)->assertStatus(409));
        }
        // Within a single timestamp the two ordered snapshots still bracket the feedback contract.
        DB::table('schedule_audit_logs')->where('session_id', $s['session_id'])->update(['created_at' => $feedback->value('created_at')]);
        $this->getJson($url, $parent)->assertOk()->assertJsonPath('feedback.id', $id);
        // Neither a conflicting move nor one with only a source can be ignored.
        $extra = DB::table('schedule_audit_logs')->insertGetId([
            'session_id' => $s['session_id'], 'branch_id' => $s['campus_id'], 'action_type' => 'update',
            'old_data' => json_encode(['StudentClassID' => $e]), 'new_data' => json_encode(['StudentClassID' => $unrelated]),
            'created_at' => now(),
        ]);
        $this->getJson($url, $parent)->assertStatus(409);
        DB::table('schedule_audit_logs')->where('id', $extra)->update(['new_data' => null]);
        $this->getJson($url, $parent)->assertStatus(409);
    }

    public function test_contract_changes_require_the_same_lesson_and_no_conflicting_evidence(): void
    {
        [$record, $url, $parent] = $this->moveFixture();
        $target = $this->course($record['student_id'], $record['teacher_id']);
        $assessment = DB::table('LearningRecord')->where('id', $record['record_id']);
        $lesson = DB::table('ClassSession')->where('id', $record['session_id']);
        foreach ([$assessment, $lesson] as $row) {
            $this->assertRejectedChanges($row, ['StudentClassID' => $target],
                fn () => $this->putJson($url, ['content' => '錯掛時不可建立'], $parent)->assertStatus(409));
            $this->assertDatabaseCount('learning_record_feedbacks', 0);
        }
        $this->putJson($url, ['content' => '原留言'], $parent)->assertOk();
        $assessment->update(['StudentClassID' => $target]);
        $denied = function () use ($url, $parent) {
            $this->getJson($url, $parent)->assertStatus(409)->assertJsonMissingPath('feedback');
            $this->postJson($url.'/reply', ['content' => '不可加入'], $parent)->assertStatus(409);
        };
        $denied();
        $other = $this->record();
        $audit = DB::table('class_session_reassignments')->insertGetId([
            'class_session_id' => $other['session_id'], 'old_student_class_id' => $record['course_id'],
            'new_student_class_id' => $target, 'reason' => '堂次更正', 'created_at' => now(),
        ]);
        $denied(); // A move on a different lesson cannot repair a mismatch here.
        $lesson->update(['StudentClassID' => $target]);
        $this->getJson($url, $parent)->assertOk(); // The two live rows now agree, as in transfer-sessions.
        $feedback = DB::table('learning_record_feedbacks')->where('learning_record_id', $record['record_id']);
        $feedback->update(['class_session_id' => null]);
        $denied();
        $feedback->update(['class_session_id' => $record['session_id']]);
        $source = DB::table('StudentClass')->where('ID', $record['course_id']);
        $conflicts = ['StudentID' => $other['student_id'], 'SubjectID' => 2, 'teaching_campus_id' => $other['campus_id']];
        $this->assertRejectedChanges($source, $conflicts, $denied);

        $move = DB::table('class_session_reassignments')->where('id', $audit);
        $move->update(['class_session_id' => $record['session_id'], 'created_at' => now()->subDay()]);
        $denied();
        // A prior move *to* the original contract agrees with the snapshot taken afterwards.
        $move->update(['old_student_class_id' => $target, 'new_student_class_id' => $record['course_id']]);
        $this->getJson($url, $parent)->assertOk();
        $move->update(['old_student_class_id' => $record['course_id'], 'new_student_class_id' => $target, 'created_at' => now()]);
        $this->getJson($url, $parent)->assertOk();
        $this->assertRejectedChanges($source, $conflicts, $denied);
        $assessment->update(['TeacherID' => $other['teacher_id']]);
        $denied();
        $assessment->update(['TeacherID' => $record['teacher_id']]);

        // A gap may be a same-subject transfer. Never bridge a conflicting owner or subject.
        $intermediate = $this->course($record['student_id'], $record['teacher_id']);
        $gap = $this->course($record['student_id'], $record['teacher_id']);
        $move->update(['new_student_class_id' => $intermediate]);
        $nextMove = DB::table('class_session_reassignments')->insertGetId([
            'class_session_id' => $record['session_id'], 'old_student_class_id' => $gap,
            'new_student_class_id' => $target, 'reason' => '堂次更正', 'created_at' => now(),
        ]);
        $this->getJson($url, $parent)->assertOk();
        foreach ([$intermediate, $gap] as $courseId) {
            $this->assertRejectedChanges(DB::table('StudentClass')->where('ID', $courseId), $conflicts, $denied);
        }
        DB::table('class_session_reassignments')->where('id', $nextMove)->update(['old_student_class_id' => $intermediate]);
        $this->getJson($url, $parent)->assertOk();
        // A matching suffix must not hide a conflicting earlier move after submission.
        $feedback->update(['student_class_id' => $intermediate, 'created_at' => now()->subMinute()]);
        $source->update(['StudentID' => $other['student_id']]);
        $denied();
        $source->update(['StudentID' => $record['student_id']]);
        $feedback->update(['student_class_id' => $record['course_id']]);
        DB::table('StudentClass')->where('ID', $intermediate)->update(['StudentID' => $other['student_id']]);
        $denied();
        $this->assertDatabaseCount('learning_record_feedback_replies', 0);
    }

    public function test_repaired_snapshot_never_reassigns_a_different_familys_existing_thread(): void
    {
        $campus = CampusFactory::new()->create();
        $mine = $this->record(['campus' => $campus]);
        $other = $this->record(['campus' => $campus, 'teacher' => $mine['teacher']]);
        $this->submit($other, '另一戶先前的回饋');
        $otherParent = $this->bearer($this->parentToken($other['student_id']));
        $this->postJson($this->parentUrl($other).'/reply', ['content' => '另一戶的追問'], $otherParent)->assertSuccessful();
        // Recover the legacy state after only the underlying record was corrected.
        DB::table('learning_record_feedbacks')->where('learning_record_id', $other['record_id'])
            ->update(['learning_record_id' => $mine['record_id'], 'last_read_by_parent_at' => null]);
        DB::table('LearningRecord')->where('id', $mine['record_id'])->update(['StudentID' => 0]);
        $before = DB::table('learning_record_feedbacks')->first();
        $parent = $this->bearer($this->parentToken($mine['student_id']));
        $url = $this->parentUrl($mine);
        $this->mock(\App\Services\FeedbackPushNotifier::class)->shouldNotReceive('notifyParentSubmitted', 'notifyParentReplied', 'notifyStaffReplied');
        $this->getJson($url, $parent)->assertStatus(409)->assertJsonMissingPath('feedback');
        $this->putJson($url, ['content' => $before->content], $parent)->assertStatus(409);
        $this->putJson($url, ['content' => '不能覆蓋'], $parent)->assertStatus(409);
        $this->postJson($url.'/reply', ['content' => '不能追問'], $parent)->assertStatus(409);
        $this->getJson('/api/v1/parent/dashboard', $parent)->assertOk()
            ->assertJsonCount(1, 'learning_records')
            ->assertJsonPath('learning_records.0.parent_feedback', null)
            ->assertJsonPath('progress_summary.feedback_program.funnel.approved_records', 0)
            ->assertJsonCount(0, 'progress_summary.feedback_program.digest.unreplied_preview');
        $staff = $this->bearer($this->staffToken($mine['teacher'], [$campus->id]));
        $base = '/api/v1/learning-record-feedbacks';
        $this->getJson($base, $staff)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($base.'/'.$before->id.'/replies', $staff)->assertStatus(409);
        $this->postJson($base.'/'.$before->id.'/reply', ['content' => '不能回覆'], $staff)->assertStatus(409);
        $this->postJson($base.'/'.$before->id.'/read', [], $staff)->assertStatus(409);
        $this->getJson('/api/v1/me/unread-feedback-count', $staff)->assertOk()->assertJsonPath('count', 0);
        $this->getJson('/api/v1/me/awaiting-reply-count', $staff)->assertOk()->assertJsonPath('awaiting_reply_count', 0);
        foreach (['has', 'unread', 'awaiting_reply'] as $filter) {
            $this->getJson('/api/v1/learning-records?feedback='.$filter, $staff)->assertOk()->assertJsonCount(0, 'data');
        }
        $this->assertEquals($before, DB::table('learning_record_feedbacks')->first());
        $this->assertDatabaseCount('learning_record_feedback_replies', 1);
    }

    public function test_feedback_scope_rejects_each_independent_owner_conflict_without_inflating_pending_or_teacher_totals(): void
    {
        $campus = CampusFactory::new()->create();
        $clean = $this->record(['campus' => $campus]);
        $this->submit($clean, '有效');
        $second = $this->record(['campus' => $campus]);
        $this->submit($second, '暫停核對');
        $parent = $this->bearer($this->parentToken($second['student_id']));
        $director = $this->bearer($this->staffToken($this->user('A'), [$campus->id]));
        $query = DB::table('learning_record_feedbacks')->where('learning_record_id', $second['record_id']);
        $original = $query->first();
        $other = DB::table('learning_record_feedbacks')->where('learning_record_id', $clean['record_id'])->first();
        foreach (['student_id', 'student_class_id', 'class_session_id', 'campus_id', 'teacher_id'] as $key) {
            $query->update([$key => $key === 'campus_id' ? CampusFactory::new()->create()->id : $other->$key]);
            $this->getJson($this->parentUrl($second), $parent)->assertStatus(409);
            $this->getJson('/api/v1/learning-record-feedbacks/analytics?days=7', $director)->assertOk()
                ->assertJsonPath('data.summary.approved_records', 1)
                ->assertJsonPath('data.summary.replied_records', 1)
                ->assertJsonPath('data.summary.new_replies_unread', 1)
                ->assertJsonCount(1, 'data.by_teacher')
                ->assertJsonPath('data.by_teacher.0.teacher_id', $clean['teacher_id'])
                ->assertJsonPath('data.by_teacher.0.replied_records', 1)
                ->assertJsonCount(0, 'data.pending_preview');
            $query->update([$key => $original->$key]);
        }
        DB::table('LearningRecord')->where('id', $second['record_id'])->update(['StudentID' => 0]);
        $this->getJson($this->parentUrl($second), $parent)->assertOk()->assertJsonPath('feedback.content', '暫停核對');
        $this->getJson('/api/v1/parent/dashboard', $parent)->assertOk()
            ->assertJsonPath('learning_records.0.parent_feedback.content', '暫停核對')
            ->assertJsonPath('progress_summary.feedback_program.funnel.replied_records', 1);
    }

    public function test_weekly_reply_rate_uses_one_lesson_window_but_unread_keeps_earlier_valid_conversations(): void
    {
        $campus = CampusFactory::new()->create();
        $records = array_map(fn () => $this->record(['campus' => $campus]), range(1, 3));
        [, $older, $conflict] = $records;
        foreach ($records as $row) $this->submit($row, '本週回饋');
        DB::table('LearningRecord')->where('id', $older['record_id'])
            ->update(['SessionDate' => today()->subDays(8)->toDateString()]);
        DB::table('learning_record_feedbacks')->where('learning_record_id', $conflict['record_id'])
            ->update(['student_id' => $older['student_id']]);
        $director = $this->bearer($this->staffToken($this->user('A'), [$campus->id]));
        $this->getJson('/api/v1/adoption/weekly-metrics?branch_id='.$campus->id, $director)->assertOk()
            ->assertJsonPath('data.parent_feedback_approved_records', 1)
            ->assertJsonPath('data.parent_feedback_replied_count', 1)
            ->assertJsonPath('data.parent_feedback_reply_rate_pct', 100)
            ->assertJsonPath('data.parent_feedback_unread_backlog', 2);
        $this->getJson('/api/v1/me/unread-feedback-count?branch_id='.$campus->id, $director)->assertOk()
            ->assertJsonPath('count', 2);
    }

    public function test_staff_actions_recheck_the_current_teacher_and_campus_of_a_bound_thread(): void
    {
        $s = $this->record();
        $this->submit($s, '請協助');
        $thread = \App\Models\LearningRecordFeedback::query()->sole();
        $controller = app(\App\Http\Controllers\LearningRecordFeedbackController::class);
        $other = $this->user('T');
        $campus = CampusFactory::new()->create();
        $this->mock(\App\Services\FeedbackPushNotifier::class)->shouldNotReceive('notifyStaffReplied', 'resolveStaffNotification');

        foreach (['teacher', 'director'] as $role) {
            if ($role === 'teacher') {
                DB::table('LearningRecord')->where('id', $s['record_id'])->update(['TeacherID' => $other->id]);
                DB::table('learning_record_feedbacks')->where('id', $thread->id)->update(['teacher_id' => $other->id]);
            } else {
                $thread = $thread->fresh();
                DB::table('Student')->where('id', $s['student_id'])->update(['CampusID' => $campus->id]);
                DB::table('learning_record_feedbacks')->where('id', $thread->id)->update(['campus_id' => $campus->id]);
            }
            $before = (array) DB::table('learning_record_feedbacks')->first();
            $request = \Illuminate\Http\Request::create('/', 'POST', ['content' => '收到']);
            $request->attributes->add(['auth_role' => $role, 'auth_teacher_id' => $s['teacher_id'],
                'auth_campus_ids' => [$s['campus_id']], 'auth_user' => $s['teacher']]);
            foreach (['replies', 'staffReply', 'markRead', 'dismissAwaiting'] as $action) {
                $response = $controller->$action($request, $thread);
                $this->assertContains($response->getStatusCode(), [403, 409], $role.' '.$action);
                $this->assertArrayNotHasKey('data', $response->getData(true));
            }
            $this->assertSame($before, (array) DB::table('learning_record_feedbacks')->first());
            $this->assertDatabaseCount('learning_record_feedback_replies', 0);
        }
    }

    public function test_parent_edit_reply_and_read_require_the_same_current_approved_record(): void
    {
        $s = $this->record();
        $this->submit($s, '原始內容');
        $record = \App\Models\LearningRecord::query()->findOrFail($s['record_id']);
        $actor = \Illuminate\Http\Request::create('/', 'POST', ['content' => '修改']);
        $actor->headers->set('Authorization', 'Bearer '.$this->parentToken($s['student_id']));
        DB::table('LearningRecord')->where('id', $s['record_id'])->update(['VoidedAt' => now()]);
        $before = DB::table('learning_record_feedbacks')->first();
        $controller = app(\App\Http\Controllers\LearningRecordFeedbackController::class);
        foreach (['parentUpsert', 'parentReply', 'parentShow'] as $action) {
            $this->assertSame(409, $controller->$action($actor, $record)->getStatusCode(), $action);
        }
        $this->assertEquals($before, DB::table('learning_record_feedbacks')->first());
        $this->assertDatabaseCount('learning_record_feedback_replies', 0);
    }

    public function test_parent_reply_and_read_mark_are_atomic_and_do_not_notify_on_rollback(): void
    {
        $s = $this->record();
        $this->submit($s, '原始內容');
        $before = DB::table('learning_record_feedbacks')->first();
        $this->mock(\App\Services\FeedbackPushNotifier::class)->shouldNotReceive('notifyParentReplied');
        $headers = $this->bearer($this->parentToken($s['student_id']));
        $interrupted = false;
        DB::connection()->beforeExecuting(function ($sql) use (&$interrupted) {
            if (!$interrupted && preg_match('/^update .learning_record_feedbacks. /i', $sql)) {
                $interrupted = true;
                throw new \RuntimeException('Simulated read mark failure');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->parentUrl($s).'/reply', ['content' => '再補充'], $headers);
            $this->fail('Read mark must not be skipped');
        } catch (\RuntimeException $e) {
            $this->assertSame('Simulated read mark failure', $e->getMessage());
        }
        $this->assertTrue($interrupted);
        $this->assertEquals($before, DB::table('learning_record_feedbacks')->first());
        $this->assertDatabaseCount('learning_record_feedback_replies', 0);
    }

    public function test_notifications_wait_for_a_successful_commit_and_repeated_form_is_silent(): void
    {
        [, $url, $headers] = $this->moveFixture();
        $notifiedId = null;
        $this->mock(\App\Services\FeedbackPushNotifier::class)->shouldReceive('notifyParentSubmitted')
            ->once()->andReturnUsing(function ($thread) use (&$notifiedId) { $notifiedId = $thread->id; });
        DB::transaction(function () use ($url, $headers, &$notifiedId) {
            $this->putJson($url, ['content' => '再複習'], $headers)->assertOk()->assertJsonPath('idempotent', false);
            $this->assertNull($notifiedId);
        });
        $this->assertNotNull($notifiedId);
        $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $notifiedId, 'content' => '再複習']);
        $this->putJson($url, ['content' => '再複習'], $headers)->assertOk()->assertJsonPath('idempotent', true);
        $this->assertDatabaseCount('learning_record_feedbacks', 1);
        $this->assertDatabaseCount('learning_record_feedback_replies', 0);
    }

    public function test_submission_notification_checks_current_campus_after_commit(): void
    {
        $s = $this->record();
        $newCampus = CampusFactory::new()->create();
        config(['perfflags.feedback_push_enabled' => true]);
        LearningRecordFeedback::created(function () use ($s, $newCampus) {
            // The transfer commits before the notification callback gets its turn.
            DB::afterCommit(fn () => DB::table('Student')->where('id', $s['student_id'])
                ->update(['CampusID' => $newCampus->id]));
        });

        $this->submit($s, '合成回饋');
        $this->assertDatabaseHas('Student', ['id' => $s['student_id'], 'CampusID' => $newCampus->id]);
        $this->assertDatabaseCount('Notifications', 0);
        $this->assertDatabaseCount('feedback_push_log', 0);
    }

    public static function duringParentPush(): array
    {
        return [['teacher'], ['campus'], ['optout'], ['revoked'], ['rebound'], ['disabled'], ['overlap'], ['failed'], ['unmerged'], ['slow'], ['log-failure'], ['unapproved']];
    }

    // #6707: a slow first LINE request must neither hold the owner locks nor authorize a later recipient.
    #[\PHPUnit\Framework\Attributes\DataProvider('duringParentPush')]
    public function test_staff_reply_rechecks_each_parent_outside_the_reply_transaction(string $change): void
    {
        $this->freezeTime();
        $s = $this->record();
        config(['perfflags.feedback_push_enabled' => false, 'perfflags.feedback_push_campus_ids' => (string) $s['campus_id'],
            'perfflags.feedback_push_merge_window_seconds' => $change === 'unmerged' ? 0 : 10]);
        $this->submit($s, '合成回饋');
        $feedback = LearningRecordFeedback::where('learning_record_id', $s['record_id'])->firstOrFail();
        $url = "/api/v1/learning-record-feedbacks/{$feedback->id}/reply";
        $teacher = $this->bearer($this->staffToken($s['teacher'], [$s['campus_id']]));
        DB::table('Campus')->where('id', $s['campus_id'])->update(['messaging_channel_token' => 'fixture']);
        foreach (['U-first', 'U-second'] as $line) {
            StudentLineBinding::create(['student_id' => $s['student_id'], 'campus_id' => $s['campus_id'],
                'line_user_id' => $line, 'bound_at' => now(), 'verified_at' => now(), 'notify_learning_feedback' => 1]);
        }
        $baseline = DB::transactionLevel(); // RefreshDatabase wraps the test itself.
        $depths = [];
        Http::fake(function ($request) use ($s, $feedback, $change, &$depths) {
            $depths[] = DB::transactionLevel();
            if (count($depths) === 1) {
                $next = DB::table('student_line_bindings')->where('student_id', $s['student_id'])
                    ->where('line_user_id', '!=', $request['to']);
                if ($change === 'teacher') {
                    $id = $this->user('T')->id;
                    DB::table('LearningRecord')->where('id', $s['record_id'])->update(['TeacherID' => $id]);
                    DB::table('learning_record_feedbacks')->where('id', $feedback->id)->update(['teacher_id' => $id]);
                } elseif ($change === 'campus') {
                    DB::table('Student')->where('id', $s['student_id'])->update(['CampusID' => CampusFactory::new()->create()->id]);
                } elseif ($change === 'unapproved') {
                    DB::table('LearningRecord')->where('id', $s['record_id'])->update(['Status' => 'pending']);
                } elseif ($change === 'log-failure') {
                    \App\Models\FeedbackPushLog::saving(fn () => throw new \RuntimeException('合併紀錄暫時無法寫入'));
                } elseif ($change === 'disabled') {
                    config(['perfflags.feedback_push_campus_ids' => '']);
                } elseif (in_array($change, ['overlap', 'failed', 'unmerged'], true)) {
                    app(\App\Services\FeedbackPushNotifier::class)->notifyStaffReplied($feedback);
                } elseif ($change !== 'slow') {
                    $next->update(match ($change) {
                        'optout' => ['notify_learning_feedback' => 0],
                        'revoked' => ['verified_at' => null],
                        'rebound' => ['line_user_id' => 'U-replaced'],
                    });
                }
            }
            if ($change === 'slow' && count($depths) === 2) $this->travel(12)->seconds();
            return Http::response([], $change === 'failed' && count($depths) <= 2 ? 500 : 200);
        });
        DB::beginTransaction();
        $this->postJson($url, ['content' => '回滾'], $teacher)->assertOk();
        DB::rollBack();
        Http::assertNothingSent();
        $this->postJson($url, ['content' => '合成回覆'], $teacher)->assertOk();
        if ($change === 'slow') {
            $this->travel(1)->second();
            app(\App\Services\FeedbackPushNotifier::class)->notifyStaffReplied($feedback);
        }
        if ($change === 'failed') {
            $this->travel(11)->seconds();
            app()->terminate(); // A subsequent request must not replay the deferred second reply.
        }
        $count = match ($change) {
            'overlap', 'slow', 'log-failure' => 2, 'failed', 'unmerged' => 4, default => 1,
        };
        $this->assertSame(array_fill(0, $count, $baseline), $depths);
        Http::assertSentCount($count);
        $this->assertSame($change !== 'log-failure', DB::table('feedback_push_log')
            ->where('feedback_id', $feedback->id)->where('direction', 'to_parent')->exists());
    }

    public function test_staff_reply_notification_checks_original_teacher_after_commit(): void
    {
        $s = $this->record();
        $nextTeacher = $this->user('T');
        config(['perfflags.feedback_push_enabled' => true]);
        Http::fake();
        $this->submit($s, '合成回饋');
        $feedback = LearningRecordFeedback::where('learning_record_id', $s['record_id'])->firstOrFail();
        $key = "lrfb:{$s['campus_id']}:{$s['record_id']}:to_staff";
        $this->assertDatabaseHas('Notifications', ['SourceKey' => $key, 'ResolvedAt' => null]);
        StudentLineBinding::create([
            'student_id' => $s['student_id'], 'campus_id' => $s['campus_id'], 'line_user_id' => 'U-fixture',
            'bound_at' => now(), 'verified_at' => now(), 'verification_method' => 'contact_phone',
            'notify_learning_feedback' => 1,
        ]);
        DB::table('Campus')->where('id', $s['campus_id'])->update(['messaging_channel_token' => 'fixture']);
        LearningRecordFeedbackReply::created(function () use ($s, $feedback, $nextTeacher) {
            DB::afterCommit(function () use ($s, $feedback, $nextTeacher) {
                DB::table('LearningRecord')->where('id', $s['record_id'])->update(['TeacherID' => $nextTeacher->id]);
                DB::table('learning_record_feedbacks')->where('id', $feedback->id)->update(['teacher_id' => $nextTeacher->id]);
            });
        });

        $this->postJson("/api/v1/learning-record-feedbacks/{$feedback->id}/reply", ['content' => '合成回覆'],
            $this->bearer($this->staffToken($s['teacher'], [$s['campus_id']])))->assertOk();
        $this->assertDatabaseHas('learning_record_feedbacks', ['id' => $feedback->id, 'teacher_id' => $nextTeacher->id]);
        Http::assertNothingSent();
        $this->assertDatabaseMissing('feedback_push_log', ['feedback_id' => $feedback->id, 'direction' => 'to_parent']);
        $this->assertDatabaseHas('Notifications', ['SourceKey' => $key, 'ResolvedAt' => null]);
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
        $sc = $this->course($student->id, $teacher->id);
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
        return ['record_id' => $lr, 'course_id' => $sc, 'session_id' => $cs, 'student_id' => $student->id, 'teacher_id' => $teacher->id, 'teacher' => $teacher, 'campus_id' => $campus->id];
    }

    private function course(int $studentId, int $teacherId): int
    {
        return DB::table('StudentClass')->insertGetId([
            'StudentID' => $studentId, 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(30)->toDateString(),
            'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 500, 'Paid' => 0, 'Rate' => 1000,
            'Stop' => 0, 'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionCount' => 10,
            'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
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
