<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** School midterm exam rounds (段考) API. */
class ExamRoundApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_score_pending_and_scope_guards(): void
    {
        $campus = (int) CampusFactory::new()->create(['name' => '段考分校 ' . Str::random(5)])->id;
        $director = $this->makeStaff('A', 'exam-director@example.com', $campus);
        $teacher = $this->makeStaff('T', 'exam-teacher@example.com', $campus);
        $other = $this->makeStaff('T', 'exam-other@example.com', $campus);
        $student = Student::create([
            'name' => '段考學生', 'CampusID' => $campus, 'ClassID' => 3, 'enable' => 1, 'MDT' => now(),
        ]);
        $this->makeClass($student->id, $teacher['user']->id, $campus);

        $this->withAuth($teacher['token'])->postJson('/api/v1/exam-rounds', [
            'campus_id' => $campus, 'title' => '不可', 'grade_ids' => [3],
        ])->assertForbidden();

        $created = $this->withAuth($director['token'])->postJson('/api/v1/exam-rounds', [
            'campus_id' => $campus, 'title' => '113-1 第一次段考', 'entry_deadline' => now()->addWeek()->toDateString(),
            'grade_ids' => [3], 'subjects' => [['name' => '國文'], ['name' => '英文']],
        ])->assertCreated();
        $roundId = (int) $created->json('data.id');
        $subjectIds = collect($created->json('data.subjects'))->pluck('id')->all();

        $this->withAuth($director['token'])->postJson("/api/v1/exam-rounds/{$roundId}/publish")
            ->assertOk()->assertJsonPath('data.status', 'published');
        $this->withAuth($teacher['token'])->getJson('/api/v1/me/exam-pending-summary')
            ->assertOk()->assertJsonPath('data.count', 1);

        $this->withAuth($other['token'])->postJson("/api/v1/exam-rounds/{$roundId}/scores", [
            'scores' => [['student_id' => $student->id, 'exam_round_subject_id' => $subjectIds[0], 'score' => 70]],
        ])->assertForbidden();

        $this->withAuth($teacher['token'])->postJson("/api/v1/exam-rounds/{$roundId}/scores", [
            'scores' => [
                ['student_id' => $student->id, 'exam_round_subject_id' => $subjectIds[0], 'score' => 88],
                ['student_id' => $student->id, 'exam_round_subject_id' => $subjectIds[1], 'score' => 92],
            ],
        ])->assertOk();
        $this->assertDatabaseCount('LearningRecord', 0);
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $roundId, 'action' => 'score_created']);
        $this->withAuth($teacher['token'])->getJson('/api/v1/me/exam-pending-summary')
            ->assertOk()->assertJsonPath('data.count', 0);
        $this->withAuth($director['token'])->getJson("/api/v1/exam-rounds/{$roundId}/progress")
            ->assertOk()->assertJsonPath('data.complete_students', 1);

        $this->withAuth($director['token'])->postJson("/api/v1/exam-rounds/{$roundId}/close")->assertOk();
        $this->withAuth($teacher['token'])->postJson("/api/v1/exam-rounds/{$roundId}/scores", [
            'scores' => [['student_id' => $student->id, 'exam_round_subject_id' => $subjectIds[0], 'score' => 99]],
        ])->assertStatus(409);
        $this->withAuth($director['token'])->postJson("/api/v1/exam-rounds/{$roundId}/scores", [
            'scores' => [['student_id' => $student->id, 'exam_round_subject_id' => $subjectIds[0], 'score' => 75]],
            'reason' => '成績更正',
        ])->assertOk();
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $roundId, 'action' => 'score_corrected']);
    }

    /** @return array{campus:int,director:array,teacher:array,student:Student,round:int,subjects:array} */
    private function seedRound(bool $publish = true): array
    {
        $campus = (int) CampusFactory::new()->create(['name' => '段考分校 ' . Str::random(5)])->id;
        $director = $this->makeStaff('A', Str::random(8) . '@example.com', $campus);
        $teacher = $this->makeStaff('T', Str::random(8) . '@example.com', $campus);
        $student = Student::create(['name' => '段考學生', 'CampusID' => $campus, 'ClassID' => 3, 'enable' => 1, 'MDT' => now()]);
        $this->makeClass($student->id, $teacher['user']->id, $campus);
        $created = $this->withAuth($director['token'])->postJson('/api/v1/exam-rounds', [
            'campus_id' => $campus, 'title' => '段考', 'grade_ids' => [3], 'subjects' => [['name' => '國文'], ['name' => '英文']],
        ])->assertCreated();
        $round = (int) $created->json('data.id');
        if ($publish) {
            $this->withAuth($director['token'])->postJson("/api/v1/exam-rounds/{$round}/publish")->assertOk();
        }
        return compact('campus', 'director', 'teacher', 'student', 'round') + ['subjects' => $created->json('data.subjects')];
    }

    private function putScore(array $c, string $who, int $subjectIdx, float $score)
    {
        return $this->withAuth($c[$who]['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", [
            'scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $c['subjects'][$subjectIdx]['id'], 'score' => $score]],
        ]);
    }

    public function test_new_round_uses_the_displayed_defaults_for_the_selected_grades(): void
    {
        $campus = (int) CampusFactory::new()->create(['name' => '段考分校 ' . Str::random(5)])->id;
        $director = $this->makeStaff('A', 'exam-default@example.com', $campus);
        $presets = $this->withAuth($director['token'])->getJson("/api/v1/exam-rounds?campus_id={$campus}")
            ->assertOk()->assertJsonStructure(['meta' => ['subject_presets']])->json('meta.subject_presets');

        foreach ([
            [[1, 2], ['國語', '數學']],
            [[3], ['國語', '英文', '數學', '社會', '自然']],
            [[6, 4, 5], ['國語', '英文', '數學', '社會', '自然']],
            [[7, 8, 9], ['國文', '英文', '數學', '社會', '自然']],
            [[12, 10, 11], ['國文', '英文', '數學']],
            [[5, 1], ['國語', '數學']],
            [[8, 3], ['國文', '英文', '數學', '社會', '自然']],
            [[10, 7], ['國文', '英文', '數學']],
            [[12, 1], ['國文', '數學']],
        ] as $index => [$grades, $expected]) {
            $match = collect($presets)->first(fn ($rule) => min($grades) >= $rule['from'] && max($grades) <= $rule['through']);
            $this->assertSame($expected, $match['names']);
            $this->withAuth($director['token'])->postJson('/api/v1/exam-rounds', [
                'campus_id' => $campus, 'title' => "預設科目 {$index}", 'grade_ids' => $grades,
            ] + ($index % 2 ? ['subjects' => []] : []))->assertCreated()
                ->assertJsonPath('data.subjects.*.name', $expected);
        }
    }

    public function test_explicit_split_and_custom_subjects_override_defaults_and_survive_a_grade_edit(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->makeStaff('A', 'exam-extra@example.com', $campus);
        $names = ['歷史', '地理', '公民', '物理', '化學', '理化', '生物', '地科', '校訂科目'];
        $response = $this->withAuth($director['token'])->postJson('/api/v1/exam-rounds', [
            'campus_id' => $campus, 'title' => '分科', 'grade_ids' => [8],
            'subjects' => array_map(fn ($name) => ['name' => $name, 'max_score' => 80], $names),
        ])->assertCreated()->assertJsonPath('data.subjects.*.name', $names);
        $old = $response->json('data.subjects');
        $id = $response->json('data.id');
        $this->withAuth($director['token'])->patchJson("/api/v1/exam-rounds/{$id}", [
            'grade_ids' => [10],
        ])->assertOk()->assertJsonPath('data.subjects', $old);
    }

    public function test_delete_without_scores_hard_deletes_round_and_subjects(): void
    {
        $c = $this->seedRound();
        $this->withAuth($c['teacher']['token'])->deleteJson("/api/v1/exam-rounds/{$c['round']}")->assertForbidden();
        $this->withAuth($c['director']['token'])->deleteJson("/api/v1/exam-rounds/{$c['round']}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertDatabaseMissing('exam_rounds', ['id' => $c['round']]);
        $this->assertDatabaseCount('exam_round_subjects', 0);
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $c['round'], 'action' => 'round_deleted']);
    }

    public function test_delete_with_scores_voids_with_reason_and_restore_returns_previous_status(): void
    {
        $c = $this->seedRound();
        $this->putScore($c, 'teacher', 0, 80)->assertOk();
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/close")->assertOk();
        $d = $this->withAuth($c['director']['token']);
        $d->deleteJson("/api/v1/exam-rounds/{$c['round']}")->assertStatus(422);
        $this->assertDatabaseHas('exam_rounds', ['id' => $c['round'], 'status' => 'closed']);
        $this->withAuth($c['director']['token'])->deleteJson("/api/v1/exam-rounds/{$c['round']}", ['reason' => '開錯場次'])
            ->assertOk()->assertJsonPath('deleted', false)->assertJsonPath('data.status', 'void');
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $c['round'], 'action' => 'round_voided', 'reason' => '開錯場次']);

        // hidden everywhere by default
        $ids = fn ($q = '') => collect($this->withAuth($c['director']['token'])
            ->getJson("/api/v1/exam-rounds?campus_id={$c['campus']}{$q}")->json('data'))->pluck('id')->all();
        $this->assertNotContains($c['round'], $ids());
        $this->assertContains($c['round'], $ids('&include_void=1'));
        $this->withAuth($c['teacher']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/students")->assertNotFound();
        $this->withAuth($c['teacher']['token'])->getJson('/api/v1/me/exam-pending-summary')->assertJsonPath('data.count', 0);
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/publish")->assertStatus(409);
        $this->putScore($c, 'director', 0, 90)->assertNotFound();

        $this->withAuth($c['teacher']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/restore")->assertForbidden();
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/restore")
            ->assertOk()->assertJsonPath('data.status', 'closed');
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/restore")->assertStatus(409);
    }

    public function test_other_campus_director_cannot_edit_delete_or_restore(): void
    {
        $c = $this->seedRound();
        $otherCampus = (int) CampusFactory::new()->create(['name' => '他校 ' . Str::random(5)])->id;
        $out = $this->makeStaff('A', Str::random(8) . '@example.com', $otherCampus);
        $this->withAuth($out['token'])->patchJson("/api/v1/exam-rounds/{$c['round']}", ['title' => 'x'])->assertForbidden();
        $this->withAuth($out['token'])->deleteJson("/api/v1/exam-rounds/{$c['round']}")->assertForbidden();
        $this->withAuth($out['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/restore")->assertForbidden();
        $this->assertDatabaseHas('exam_rounds', ['id' => $c['round'], 'title' => '段考']);
    }

    public function test_patch_edits_fields_and_subjects_but_cannot_drop_scored_subject(): void
    {
        $c = $this->seedRound();
        $this->putScore($c, 'teacher', 0, 80)->assertOk();
        $s = $c['subjects'];
        $this->withAuth($c['teacher']['token'])->patchJson("/api/v1/exam-rounds/{$c['round']}", ['title' => 'x'])->assertForbidden();

        $this->withAuth($c['director']['token'])->patchJson("/api/v1/exam-rounds/{$c['round']}", [
            'title' => '改名段考', 'exam_date' => '2026-11-20', 'entry_deadline' => '2026-11-25', 'grade_ids' => [3, 4],
            'subjects' => [['id' => $s[0]['id'], 'name' => '國語'], ['id' => $s[1]['id'], 'name' => '英文'], ['name' => '理化']],
        ])->assertOk()->assertJsonPath('data.title', '改名段考')->assertJsonPath('data.grade_ids', [3, 4])
            ->assertJsonPath('data.subjects.0.name', '國語')->assertJsonPath('data.subjects.2.name', '理化');
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $c['round'], 'action' => 'round_updated']);

        // dropping the unscored 英文 is fine; dropping scored 國語 is 422 in Chinese
        $this->withAuth($c['director']['token'])->patchJson("/api/v1/exam-rounds/{$c['round']}", [
            'subjects' => [['id' => $s[0]['id'], 'name' => '國語']],
        ])->assertOk()->assertJsonCount(1, 'data.subjects');
        $this->withAuth($c['director']['token'])->patchJson("/api/v1/exam-rounds/{$c['round']}", [
            'subjects' => [['name' => '數學']],
        ])->assertStatus(422)->assertJsonPath('errors.subjects.0', '「國語」已有成績，不能移除');
        $this->assertDatabaseHas('exam_scores', ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $s[0]['id']]);
    }

    public function test_clear_deletes_score_and_audits_and_history_is_scoped(): void
    {
        $c = $this->seedRound();
        $sid = $c['subjects'][0]['id'];
        $this->putScore($c, 'teacher', 0, 55)->assertOk();
        $clear = fn ($who) => $this->withAuth($c[$who]['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", [
            'scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'clear' => true]],
        ]);
        $clear('teacher')->assertOk()->assertJsonPath('data.0.cleared', true);
        $this->assertDatabaseMissing('exam_scores', ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $sid]);
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $c['round'], 'action' => 'score_deleted']);
        $this->putScore($c, 'teacher', 0, 85)->assertOk();

        $url = "/api/v1/exam-rounds/{$c['round']}/history?student_id={$c['student']->id}";
        $this->withAuth($c['teacher']['token'])->getJson($url)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.1.action', 'score_deleted');
        $this->withAuth($c['director']['token'])->getJson($url)->assertOk()->assertJsonCount(3, 'data');
        $this->withAuth($c['director']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/history?student_id=999999")
            ->assertOk()->assertJsonCount(0, 'data');

        // same-campus teacher without that student, and a teacher from another campus
        $mate = $this->makeStaff('T', Str::random(8) . '@example.com', $c['campus']);
        $this->withAuth($mate['token'])->getJson($url)->assertForbidden();
        $out = $this->makeStaff('T', Str::random(8) . '@example.com', (int) CampusFactory::new()->create(['name' => '他校 ' . Str::random(5)])->id);
        $this->withAuth($out['token'])->getJson($url)->assertNotFound();
        $this->withAuth($out['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", [
            'scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'clear' => true]],
        ])->assertNotFound();
    }

    public function test_teacher_cannot_write_or_read_history_for_another_teachers_or_stopped_students(): void
    {
        $c = $this->seedRound();
        $sid = $c['subjects'][0]['id'];
        $this->putScore($c, 'teacher', 0, 70)->assertOk();
        $b = $this->makeStaff('T', Str::random(8) . '@example.com', $c['campus']);
        $payload = fn (array $row) => ['scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid] + $row]];
        $this->withAuth($b['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", $payload(['clear' => true]))->assertForbidden();
        $this->withAuth($b['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", $payload(['score' => 1]))->assertForbidden();
        $this->assertDatabaseHas('exam_scores', ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $sid, 'score' => 70]);

        // teacher whose only class for the student is stopped: no history
        $stopped = $this->makeClass($c['student']->id, $b['user']->id, $c['campus']);
        $stopped->Stop = 1;
        $stopped->save();
        $this->withAuth($b['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/history?student_id={$c['student']->id}")->assertForbidden();
    }

    public function test_director_can_reenter_after_clearing_last_score_of_inactive_student(): void
    {
        $c = $this->seedRound();
        $this->putScore($c, 'teacher', 0, 50)->assertOk();
        $c['student']->update(['enable' => 0]);
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", [
            'scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $c['subjects'][0]['id'], 'clear' => true]],
        ])->assertOk();
        $this->putScore($c, 'director', 0, 60)->assertOk();
    }

    public function test_history_filters_by_student_before_limit(): void
    {
        $c = $this->seedRound();
        $other = Student::create(['name' => '段考學生乙', 'CampusID' => $c['campus'], 'ClassID' => 3, 'enable' => 1, 'MDT' => now()]);
        $this->makeClass($other->id, $c['teacher']['user']->id, $c['campus']);
        $this->putScore($c, 'teacher', 0, 50)->assertOk();
        $rows = [];
        for ($i = 0; $i < 505; $i++) {
            $rows[] = ['exam_round_id' => $c['round'], 'campus_id' => $c['campus'], 'actor_user_id' => 1, 'action' => 'score_updated',
                'after' => json_encode(['student_id' => $other->id, 'exam_round_subject_id' => $c['subjects'][0]['id']]),
                'created_at' => now(), 'updated_at' => now()];
        }
        \Illuminate\Support\Facades\DB::table('exam_score_audit_logs')->insert($rows);
        $this->withAuth($c['director']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/history?student_id={$c['student']->id}")
            ->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_teacher_after_deadline_gets_409_and_director_closed_correction_needs_reason(): void
    {
        $c = $this->seedRound();
        $sid = $c['subjects'][0]['id'];
        $this->putScore($c, 'teacher', 0, 60)->assertOk();
        \Illuminate\Support\Facades\DB::table('exam_rounds')->where('id', $c['round'])->update(['entry_deadline' => now()->subDays(2)->toDateString()]);
        $this->putScore($c, 'teacher', 0, 61)->assertStatus(409);
        $this->putScore($c, 'director', 0, 62)->assertOk();

        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/close")->assertOk();
        $this->putScore($c, 'director', 0, 63)->assertStatus(422)->assertJsonPath('errors.reason.0', '更正已截止的段考成績需填寫原因');
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/scores", [
            'scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'clear' => true]], 'reason' => '打錯',
        ])->assertOk();
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_round_id' => $c['round'], 'action' => 'score_deleted', 'reason' => '打錯']);
    }

    public function test_parent_comment_saves_reads_back_is_audited_and_follows_score_rules(): void
    {
        $c = $this->seedRound();
        $sid = $c['subjects'][0]['id'];
        $url = "/api/v1/exam-rounds/{$c['round']}/scores";
        $row = fn (array $extra) => ['scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'score' => 80] + $extra]];
        $latestAudit = fn () => \App\Models\ExamScoreAuditLog::query()->where('exam_round_id', $c['round'])->orderByDesc('id')->first();

        $this->putScore($c, 'teacher', 0, 80)->assertOk();
        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => '  計算題進步很多  ']))
            ->assertOk()->assertJsonPath('data.0.parent_comment', '計算題進步很多');
        // Comment-only change: its own action, listed in history, and no 改過 badge on the score.
        $this->withAuth($c['teacher']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/students")
            ->assertOk()->assertJsonPath('data.0.scores.0.parent_comment', '計算題進步很多')
            ->assertJsonPath('data.0.scores.0.edited', false)
            ->assertJsonPath('data.0.scores.1.parent_comment', null);
        $this->assertSame(['score_comment_updated', '計算題進步很多'], [$latestAudit()->action, $latestAudit()->after['parent_comment']]);
        $this->withAuth($c['teacher']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/history?student_id={$c['student']->id}")
            ->assertOk()->assertJsonPath('data.0.action', 'score_comment_updated');

        // A score-only save leaves the comment alone, and is a score change (badge on).
        $this->putScore($c, 'teacher', 0, 81)->assertOk();
        $this->assertDatabaseHas('exam_scores', ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $sid, 'parent_comment' => '計算題進步很多']);
        $this->assertSame('score_updated', $latestAudit()->action);
        $this->withAuth($c['teacher']['token'])->getJson("/api/v1/exam-rounds/{$c['round']}/students")
            ->assertOk()->assertJsonPath('data.0.scores.0.edited', true);

        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => str_repeat('好', 501)]))
            ->assertStatus(422)->assertJsonValidationErrors('scores.0.parent_comment');
        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => str_repeat('好', 500)]))->assertOk();
        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => '   ']))
            ->assertOk()->assertJsonPath('data.0.parent_comment', null);

        // Comment only (no score sent): a stale page cannot write an old score back; an empty cell still needs a score.
        $this->putScore($c, 'teacher', 0, 90)->assertOk();
        $only = fn (int $subjectId, string $text) => ['scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $subjectId, 'parent_comment' => $text]]];
        $this->withAuth($c['teacher']['token'])->postJson($url, $only($sid, '只改老師的話'))
            ->assertOk()->assertJsonPath('data.0.score', fn ($v) => (float) $v === 90.0)->assertJsonPath('data.0.parent_comment', '只改老師的話');
        $this->assertDatabaseHas('exam_scores', ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $sid, 'score' => 90, 'parent_comment' => '只改老師的話']);
        $this->assertSame('score_comment_updated', $latestAudit()->action);
        $this->withAuth($c['teacher']['token'])->postJson($url, $only($c['subjects'][1]['id'], '沒有分數'))->assertStatus(422);

        // Outside the entry window a teacher cannot write it; after close the director needs a reason.
        \Illuminate\Support\Facades\DB::table('exam_rounds')->where('id', $c['round'])->update(['entry_deadline' => now()->subDays(2)->toDateString()]);
        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => '晚交']))->assertStatus(409);
        $this->withAuth($c['director']['token'])->postJson("/api/v1/exam-rounds/{$c['round']}/close")->assertOk();
        $this->withAuth($c['teacher']['token'])->postJson($url, $row(['parent_comment' => '晚交']))->assertStatus(409);
        $this->withAuth($c['director']['token'])->postJson($url, $only($sid, '主任補充'))
            ->assertStatus(422)->assertJsonPath('errors.reason.0', '更正已截止的段考成績需填寫原因');
        $this->withAuth($c['director']['token'])->postJson($url, $only($sid, '主任補充') + ['reason' => '補老師的話'])->assertOk();
        $audit = $latestAudit();
        $this->assertSame(['score_comment_updated', '補老師的話', '只改老師的話', '主任補充', 90.0], [$audit->action, $audit->reason, $audit->before['parent_comment'], $audit->after['parent_comment'], (float) $audit->after['score']]);
    }

    public function test_notes_are_kept_when_a_save_leaves_them_out(): void
    {
        // TD-101: the page never sends `notes`, so a score save must not wipe an internal note written through the API.
        $c = $this->seedRound();
        $sid = $c['subjects'][0]['id'];
        $url = "/api/v1/exam-rounds/{$c['round']}/scores";
        $where = ['exam_round_id' => $c['round'], 'exam_round_subject_id' => $sid, 'student_id' => $c['student']->id];
        $this->withAuth($c['teacher']['token'])->postJson($url, ['scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'score' => 80, 'notes' => '內部備註']]])->assertOk();
        $this->putScore($c, 'teacher', 0, 85)->assertOk()->assertJsonPath('data.0.notes', '內部備註');
        $this->assertDatabaseHas('exam_scores', $where + ['score' => 85, 'notes' => '內部備註']);
        $this->withAuth($c['teacher']['token'])->postJson($url, ['scores' => [['student_id' => $c['student']->id, 'exam_round_subject_id' => $sid, 'score' => 85, 'notes' => null]]])->assertOk();
        $this->assertDatabaseHas('exam_scores', $where + ['notes' => null]);
    }

    /** @return array{token:string,user:User} */
    private function makeStaff(string $type, string $login, int $campus): array
    {
        $user = User::create([
            'LoginName' => $login, 'Name' => $type === 'A' ? '段考主任' : '段考老師',
            'PSW' => 'secret', 'type' => $type, 'phone' => (string) random_int(900000000, 999999999),
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return ['token' => $token, 'user' => $user];
    }

    private function makeClass(int $studentId, int $teacherId, int $campus): StudentClass
    {
        $class = new StudentClass();
        foreach ([
            'StudentID' => $studentId, 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'by1' => $campus, 'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000,
            'Pay' => 0, 'Paid' => 0, 'Rate' => 1000, 'Stop' => 0, 'SessionCount' => 10,
            'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ] as $k => $v) {
            $class->{$k} = $v;
        }
        $class->save();
        return $class->fresh();
    }

    private function withAuth(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
