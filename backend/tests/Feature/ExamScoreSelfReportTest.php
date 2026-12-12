<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ExamRound;
use App\Models\ExamRoundSubject;
use App\Models\ExamScore;
use App\Models\Notification;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** #6225 v1: the family fills in 段考 scores into the teacher's row; another source's value is never overwritten. Fake data. */
class ExamScoreSelfReportTest extends TestCase
{
    use RefreshDatabase;

    private int $campus;
    private Student $child;
    private ExamRound $round;
    private ExamRoundSubject $math;
    private int $mathTeacher = 81201;
    private int $otherTeacher = 81202;

    protected function setUp(): void
    {
        parent::setUp();
        $this->campus = (int) CampusFactory::new()->create()->id;
        $this->child = Student::create(['name' => '虛構學生', 'CampusID' => $this->campus, 'ClassID' => 8, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->round = ExamRound::create(['campus_id' => $this->campus, 'title' => '八上第二次段考', 'status' => 'published',
            'grade_ids' => [8], 'exam_date' => '2026-11-20']);
        $this->math = ExamRoundSubject::create(['exam_round_id' => $this->round->id, 'name' => '數學', 'sort_order' => 0, 'max_score' => 100]);
        ExamRoundSubject::create(['exam_round_id' => $this->round->id, 'name' => '英文', 'sort_order' => 1, 'max_score' => 100]);
        foreach ([[$this->mathTeacher, '數學'], [$this->otherTeacher, '英文']] as [$teacherId, $subject]) {
            DB::table('User')->insert(['ID' => $teacherId, 'LoginName' => "t{$teacherId}@test.com", 'Name' => $subject . '老師', 'PSW' => 'x', 'type' => 'T', 'phone' => '09120000' . substr((string) $teacherId, -2), 'MustChangePassword' => false]);
            $subjectId = DB::table('Subject')->insertGetId(['School_id' => 1, 'Grade_no' => 8, 'Subject_Name' => "國中{$subject}", 'CampusID' => null]);
            DB::table('StudentClass')->insert(['StudentID' => $this->child->id, 'GradeID' => 8, 'SubjectID' => $subjectId, 'TeacherID' => $teacherId,
                'by1' => 1, 'Period' => 4, 'TotalHours' => 0, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 0, 'ClassType' => 'one_on_one',
                'StartDate' => now()->subDays(60)->toDateTimeString(), 'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 8,
                'UsedSessions' => 0, 'Stop' => 0, 'ScheduleMode' => 'count']);
        }
    }

    private function family(?Student $student = null)
    {
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => ($student ?? $this->child)->id, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);

        return $this->withHeaders(['Authorization' => 'Bearer ' . $raw, 'Accept' => 'application/json']);
    }

    private function report(array $body, ?Student $student = null)
    {
        return $this->family($student)->postJson("/api/v1/parent/exam-rounds/{$this->round->id}/self-report",
            $body + ['exam_round_subject_id' => $this->math->id]);
    }

    private function row(): ?ExamScore
    {
        return ExamScore::query()->where('exam_round_id', $this->round->id)->where('student_id', $this->child->id)
            ->where('exam_round_subject_id', $this->math->id)->first();
    }

    private function notes()
    {
        return Notification::query()->where('Type', 'exam_score')->where('CampusID', $this->campus)->get();
    }

    public function test_student_reports_72_family_sees_the_same_row_and_the_campus_notice_names_the_math_teacher(): void
    {
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk()->assertJsonPath('status', 'created');

        $this->assertSame([72.0, 'student', false], [(float) $this->row()->score, $this->row()->source, $this->row()->needs_check]);
        $math = collect($this->family()->getJson('/api/v1/parent/exam-reportable')->assertOk()->json('data.0.subjects'))->firstWhere('name', '數學');
        $this->assertSame([72.0, 'student', false], [(float) $math['score'], $math['source'], $math['needs_check']]);
        $this->assertCount(1, $this->notes());
        $this->assertStringContainsString('科任：數學老師', $this->notes()->first()->Body);
        $this->assertStringNotContainsString('英文老師', $this->notes()->first()->Body);
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_score_id' => $this->row()->id, 'action' => 'score_self_reported']);
    }

    public function test_resending_the_same_score_changes_nothing_and_does_not_notify_twice(): void
    {
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk();
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk()->assertJsonPath('status', 'unchanged');

        $this->assertSame(1, ExamScore::query()->where('student_id', $this->child->id)->count());
        $this->assertCount(1, $this->notes());
        $this->assertSame(1, DB::table('exam_score_audit_logs')->where('exam_score_id', $this->row()->id)->count());
    }

    public function test_a_different_value_from_the_other_family_member_is_parked_not_overwritten(): void
    {
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk();
        $this->report(['score' => 75, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'needs_check');

        $row = $this->row();
        $this->assertSame([72.0, 'student', true, 75.0, 'parent'],
            [(float) $row->score, $row->source, $row->needs_check, (float) $row->pending_score, $row->pending_source]);
        $this->assertTrue($this->notes()->contains(fn ($n) => str_starts_with($n->SourceKey, 'exam_score_check:')));
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_score_id' => $row->id, 'action' => 'score_conflict_reported']);
    }

    public function test_the_same_reporter_may_correct_its_own_value(): void
    {
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk();
        $this->report(['score' => 74, 'reporter' => 'student'])->assertOk()->assertJsonPath('status', 'corrected');

        $this->assertSame([74.0, false], [(float) $this->row()->score, $this->row()->needs_check]);
        $this->assertDatabaseHas('exam_score_audit_logs', ['exam_score_id' => $this->row()->id, 'action' => 'score_self_corrected']);
    }

    public function test_a_teacher_entered_score_is_never_overwritten_and_a_teacher_save_settles_the_check(): void
    {
        $existing = ExamScore::create(['exam_round_id' => $this->round->id, 'exam_round_subject_id' => $this->math->id,
            'student_id' => $this->child->id, 'score' => 70, 'is_absent' => false, 'recorded_by_user_id' => $this->mathTeacher]);
        $this->assertSame('teacher', $existing->fresh()->source);

        $this->report(['score' => 72, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'received'); // parked; same reply before release
        $this->assertSame([70.0, true, 72.0], [(float) $this->row()->score, $this->row()->needs_check, (float) $this->row()->pending_score]);

        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->mathTeacher, 'token' => $raw, 'expires_at' => now()->addDay()]);
        UserCampus::create(['CampusID' => $this->campus, 'UserID' => $this->mathTeacher, 'Admin' => 0, 'Approved' => 1]);
        $this->withHeaders(['Authorization' => 'Bearer ' . $raw, 'Accept' => 'application/json'])
            ->postJson("/api/v1/exam-rounds/{$this->round->id}/scores", ['scores' => [
                ['student_id' => $this->child->id, 'exam_round_subject_id' => $this->math->id, 'score' => 72],
            ]])->assertOk();

        $row = $this->row();
        $this->assertSame([72.0, 'teacher', false, null], [(float) $row->score, $row->source, $row->needs_check, $row->pending_score]);
        $this->assertSame(0, Notification::query()->where('SourceKey', 'like', 'exam_score_check:%')->whereNull('ResolvedAt')->count());

        // The teacher can look up who gave which number: the family's entry is in the student's change history.
        $history = $this->withHeaders(['Authorization' => 'Bearer ' . $raw, 'Accept' => 'application/json'])
            ->getJson("/api/v1/exam-rounds/{$this->round->id}/history?student_id={$this->child->id}")->assertOk()->json('data');
        $this->assertSame(['score_updated', 'score_conflict_reported'], array_column($history, 'action'));
        $this->assertSame([$this->math->id, $this->math->id], array_column($history, 'exam_round_subject_id'));
    }

    public function test_missing_teacher_falls_back_to_the_campus_and_out_of_range_or_foreign_rounds_are_refused(): void
    {
        DB::table('StudentClass')->where('TeacherID', $this->mathTeacher)->update(['Stop' => 1]);
        $this->report(['score' => 72, 'reporter' => 'parent'])->assertOk();
        $this->assertCount(1, $this->notes());
        $this->assertStringNotContainsString('科任', $this->notes()->first()->Body);

        $this->report(['score' => 101, 'reporter' => 'parent'])->assertStatus(422);
        $other = Student::create(['name' => '別家', 'CampusID' => (int) CampusFactory::new()->create()->id, 'ClassID' => 8, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $this->report(['score' => 72, 'reporter' => 'parent'], $other)->assertStatus(404);
        $this->flushHeaders()->postJson("/api/v1/parent/exam-rounds/{$this->round->id}/self-report", ['exam_round_subject_id' => $this->math->id, 'score' => 72, 'reporter' => 'parent'])
            ->assertStatus(401);
    }

    public function test_while_a_check_is_open_nobody_else_can_replace_the_parked_number(): void
    {
        ExamScore::create(['exam_round_id' => $this->round->id, 'exam_round_subject_id' => $this->math->id,
            'student_id' => $this->child->id, 'score' => 70, 'is_absent' => false]);
        $this->report(['score' => 72, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'received');

        $this->report(['score' => 75, 'reporter' => 'student'])->assertOk()->assertJsonPath('status', 'received'); // refused, same reply as any try before release
        $this->round->update(['status' => 'closed']);
        $this->report(['score' => 76, 'reporter' => 'student'])->assertStatus(409);
        $this->assertSame([70.0, 72.0, 'parent'], [(float) $this->row()->score, (float) $this->row()->pending_score, $this->row()->pending_source]);
        $this->report(['score' => 73, 'reporter' => 'parent'])->assertOk();
        $this->assertSame(73.0, (float) $this->row()->pending_score);
    }

    public function test_staff_numbers_stay_hidden_until_the_round_is_closed(): void
    {
        ExamScore::create(['exam_round_id' => $this->round->id, 'exam_round_subject_id' => $this->math->id,
            'student_id' => $this->child->id, 'score' => 70, 'is_absent' => false]);
        $math = fn () => collect($this->family()->getJson('/api/v1/parent/exam-reportable')->assertOk()->json('data.0.subjects'))->firstWhere('name', '數學');

        $this->assertNull($math()['score']);
        $this->assertTrue($math()['staff_entered']); // the family learns that a number exists, not which
        $this->report(['score' => 70, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'received');
        $this->report(['score' => 71, 'reporter' => 'student'])->assertOk()->assertJsonPath('status', 'received');
        foreach ([70, 72] as $guess) { // student's 71 is parked now; a parent probing must get the same answer either way
            $this->report(['score' => $guess, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'received');
        }
        $this->assertSame([71.0, 'student'], [(float) $this->row()->pending_score, $this->row()->pending_source]);
        $this->round->update(['status' => 'closed']);
        $this->assertSame(70.0, (float) $math()['score']);
        $this->assertFalse($math()['staff_entered']);
    }

    public function test_two_family_numbers_waiting_for_a_check_refuse_a_third_try_openly(): void
    {
        $this->report(['score' => 72, 'reporter' => 'student'])->assertOk();
        $this->report(['score' => 75, 'reporter' => 'parent'])->assertOk()->assertJsonPath('status', 'needs_check');

        // Both numbers are on the family's screen, so "sent" would be a lie and there is nothing to hide.
        $this->report(['score' => 75, 'reporter' => 'student'])->assertStatus(409);
        $this->assertSame([72.0, 75.0], [(float) $this->row()->score, (float) $this->row()->pending_score]);
    }
}
