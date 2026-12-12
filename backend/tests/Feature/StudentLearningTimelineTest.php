<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\ExamRound;
use App\Models\ExamRoundSubject;
use App\Models\ExamScore;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #4928 step 1: staff read-only learning timeline merged from evaluations, sign-ins and school exam scores. */
class StudentLearningTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeline_merges_three_sources_newest_first(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $teacher['user']->id, $campus);

        $s1 = $this->lesson($course, '2026-10-01');
        $s2 = $this->lesson($course, '2026-10-15');
        $this->signIn($student, $course, $s1, 'present');
        $this->signIn($student, $course, $s2, 'absent');
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $s1->id, 'TeacherID' => $teacher['user']->id,
            'Content' => 'x', 'Status' => 'approved', 'SessionDate' => '2026-10-01', 'HomeworkStatus' => '完成',
            'QuizScore' => '小考 90', 'NextWeekTestScope' => '第三章',
        ]);

        $items = $this->withAuth($director['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")
            ->assertOk()->json('items');

        // The evaluated lesson carries its own sign-in; only the un-evaluated lesson shows as an attendance row.
        $this->assertSame(['attendance', 'evaluation'], array_column($items, 'type'));
        $this->assertSame(['2026-10-15', '2026-10-01'], array_column($items, 'date'));
        $this->assertSame('缺席', $items[0]['attendance']);
        $this->assertSame('到班', $items[1]['attendance']);
        $this->assertSame('第三章', $items[1]['next_week_scope']);
        $this->assertSame([false, true], array_column($items, 'attended'));
        $this->assertSame(['completed', 'completed'], array_column($items, 'session_status'));
    }

    public function test_monthly_attendance_excludes_cancelled_and_non_class_signins(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $teacher['user']->id, $campus);
        $expected = ['present' => null, 'late' => true, 'makeup' => true, 'leave' => false,
            'trial' => null, 'trial_absent' => null, 'tutoring' => null, 'tutoring_absent' => null,
            'duty' => null, 'suspended' => null];
        $ids = [];
        foreach (array_keys($expected) as $i => $code) {
            $lesson = $this->lesson($course, sprintf('2026-10-%02d', $i + 1));
            // Reproduce a stale sign-in on an already cancelled lesson. Normal cancellations void prior sign-ins.
            if ($code === 'present') $lesson->update(['Status' => 'cancelled']);
            $this->signIn($student, $course, $lesson, $code);
            $ids[$code] = $lesson->id;
        }
        $url = "/api/v1/students/{$student->id}/learning-timeline";
        $rows = collect($this->withAuth($director['token'])->getJson($url)->assertOk()->json('items'))->keyBy('id');
        $this->assertSame('cancelled', $rows[$ids['present']]['session_status']);
        $this->assertSame('到班', $rows[$ids['present']]['attendance']);
        foreach ($expected as $code => $attended) {
            $this->assertSame($attended, $rows[$ids[$code]]['attended'], $code);
        }
        $own = $this->withAuth($teacher['token'])->getJson($url)->assertOk()->json('items');
        $this->assertNotContains($ids['present'], array_column($own, 'id'));
        $this->assertCount(count($expected) - 1, $own);
    }

    public function test_other_campus_director_and_parent_are_refused(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $other = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $student->update(['Phone' => '0911222333']);

        $this->withAuth($this->staff('A', $other)['token'])
            ->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertForbidden();

        $parent = $this->postJson('/api/v1/parent/login', ['Name' => $student->name, 'Phone' => '0911222333'])->json('token');
        $this->assertContains($this->withAuth((string) $parent)
            ->getJson("/api/v1/students/{$student->id}/learning-timeline")->status(), [401, 403]);
    }

    public function test_teacher_sees_only_their_own_students(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $mine = $this->staff('T', $campus);
        $theirs = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $theirs['user']->id, $campus);
        $session = $this->lesson($course, '2026-10-01');
        $this->signIn($student, $course, $session, 'present');

        $this->withAuth($mine['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertForbidden();
        $this->withAuth($theirs['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")
            ->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_substitute_sees_only_the_lesson_they_covered(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $regular = $this->staff('T', $campus);
        $sub = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $regular['user']->id, $campus);
        $covered = $this->lesson($course, '2026-10-01');
        $other = $this->lesson($course, '2026-10-08');
        $this->signIn($student, $course, $covered, 'present');
        $this->signIn($student, $course, $other, 'present');
        DB::table('schedules')->insert([
            'student_id' => $student->id, 'teacher_id' => $sub['user']->id, 'subject' => 'Math', 'day_of_week' => 4,
            'start_time' => '16:00:00', 'end_time' => '17:00:00', 'class_type' => 'one_on_one', 'status' => 'scheduled',
            'type' => 'extra', 'deduction' => 1, 'branch_id' => $campus, 'schedule_date' => '2026-10-01',
            'student_course_id' => $course->ID, 'original_schedule_id' => 1,
        ]);
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $other->id, 'TeacherID' => $regular['user']->id,
            'Content' => 'x', 'Status' => 'approved', 'SessionDate' => '2026-10-08',
        ]);

        $json = fn (array $t) => $this->withAuth($t['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items');
        $this->assertSame(['2026-10-01'], array_column($json($sub), 'date'));
        $this->assertSame(['2026-10-08'], array_column($json($regular), 'date'));
    }

    public function test_evaluated_lessons_past_the_cap_do_not_reappear_as_attendance_rows(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $director['user']->id, $campus);
        $lesson = $this->lesson($course, '2024-01-01');
        $this->signIn($student, $course, $lesson, 'present');
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $lesson->id, 'TeacherID' => $director['user']->id,
            'Content' => 'x', 'Status' => 'approved', 'SessionDate' => '2024-01-01',
        ]);
        // 300 newer evaluations push the oldest one past the per-source cap.
        $rows = [];
        for ($i = 1; $i <= 300; $i++) {
            $sessionId = $this->lesson($course, date('Y-m-d', strtotime("2024-01-01 +{$i} days")))->id;
            $rows[] = [
                'StudentClassID' => $course->ID, 'ClassSessionID' => $sessionId, 'TeacherID' => $director['user']->id, 'Content' => 'x', 'Status' => 'approved',
                'SessionDate' => date('Y-m-d', strtotime("2024-01-01 +{$i} days")), 'created_at' => now(), 'updated_at' => now(),
            ];
        }
        DB::table('LearningRecord')->insert($rows);

        $response = $this->withAuth($director['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline");
        $response->assertJsonPath('coverage.capped_sources', ['evaluation']);
        $types = array_column($response->json('items'), 'type');
        $this->assertSame(['evaluation' => 300], array_count_values($types));
    }

    public function test_profile_adds_real_progress_and_school_scores_without_changing_business_rows(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $director['user']->id, $campus);
        $lesson = $this->lesson($course, '2026-10-01');
        $real = LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $lesson->id,
            'TeacherID' => $director['user']->id, 'Content' => '分數應用題', 'Progress' => '完成第二單元',
            'Status' => 'approved', 'SessionDate' => '2026-10-01']);
        $progressFlags = [$real->id => true];
        foreach ([['（系統自動核准）', null, false], ['（系統補登/扣除堂數）', null, false],
            ['（評量表）', " \n", false], ['補登／納入科目數', null, false],
            ['（系統補登）', '完成第三單元', true], ['真實補充內容', null, true]] as $i => [$content, $progress, $expected]) {
            $date = '2026-10-' . str_pad((string) ($i + 2), 2, '0', STR_PAD_LEFT);
            $record = LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $this->lesson($course, $date)->id,
                'TeacherID' => $director['user']->id, 'Content' => $content, 'Progress' => $progress, 'Status' => 'approved', 'SessionDate' => $date]);
            $progressFlags[$record->id] = $expected;
        }
        $zero = $this->schoolScore($student, $campus, 'published', '數學', 0);
        $absent = $this->schoolScore($student, $campus, 'closed', '數學', null, true);
        $this->schoolScore($student, $campus, 'draft');
        $this->schoolScore($student, $campus, 'void');
        $this->schoolScore($student, (int) CampusFactory::new()->create()->id, 'published');
        $this->schoolScore($student, $campus, 'published', '英文', null); // cleared/unfilled is not a score
        $this->schoolScore($this->student($campus), $campus); // another pupil is never merged
        $tables = ['LearningRecord', 'ClassSession', 'StudentSingIn', 'exam_scores', 'exam_score_audit_logs'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->toArray(), $tables);
        $before = $snapshot();
        $response = $this->withAuth($director['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk();
        $rows = collect($response->json('items'));
        $evaluations = $rows->where('type', 'evaluation')->keyBy('id');
        $this->assertSame('完成第二單元', $evaluations[$real->id]['progress']);
        $this->assertCount(count($progressFlags), $evaluations); // placeholder rows remain available in history
        foreach ($progressFlags as $id => $expected) $this->assertSame($expected, $evaluations[$id]['has_substantive_progress']);
        $scores = $rows->where('type', 'exam_score')->keyBy('id');
        $this->assertCount(2, $scores);
        $this->assertEquals(0, $scores[$zero->id]['score']);
        $this->assertNull($scores[$absent->id]['score']);
        $this->assertTrue($scores[$absent->id]['is_absent']);
        $this->assertSame('數學', $scores[$zero->id]['exam_subject']); // the exam's own wording, next to the normalized subject
        $response->assertJsonPath('coverage.limit_per_source', 300);
        $this->assertEquals($before, $snapshot());
    }

    public function test_teacher_scores_require_own_active_subject_and_visible_round_grade(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $teacher = $this->staff('T', $campus);
        $student = $this->student($campus);
        DB::table('Subject')->insertOrIgnore(['id' => 1, 'School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
        $course = $this->course($student->id, $teacher['user']->id, $campus);
        $visible = $this->schoolScore($student, $campus);
        $this->schoolScore($student, $campus, 'published', '英文');
        $wrongGrade = $this->schoolScore($student, $campus);
        ExamRound::findOrFail($wrongGrade->exam_round_id)->update(['grade_ids' => [2]]);
        $mismatch = $this->schoolScore($student, $campus);
        $mismatch->update(['exam_round_subject_id' => $visible->exam_round_subject_id]);
        $this->schoolScore($student, $campus, 'draft');
        $read = fn () => collect($this->withAuth($teacher['token'])
            ->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'))->where('type', 'exam_score');
        $this->assertSame([$visible->id], $read()->pluck('id')->all());
        // #6225: after a promotion the teacher keeps last year's score, shown with the grade the student was in then.
        $student->update(['ClassID' => 2]);
        $later = \App\Models\GradePromotionResult::create(['batch_id' => 1, 'student_id' => $student->id, 'season_year' => 2027,
            'from_grade' => 'P1', 'to_grade' => 'P2', 'graduated' => false, 'created_at' => '2027-08-01 10:00:00']);
        $this->assertSame([[$visible->id, 1]], $read()->map(fn ($r) => [$r['id'], $r['grade']])->values()->all());
        // An exam with no date uses the day the score was entered, for the date and the grade alike.
        ExamRound::findOrFail($visible->exam_round_id)->update(['exam_date' => null]);
        $visible->update(['recorded_at' => '2026-10-20 09:00:00']);
        $this->assertSame([['2026-10-20', 1]], $read()->map(fn ($r) => [$r['date'], $r['grade']])->values()->all());
        $later->delete(); $student->update(['ClassID' => 1]);
        $this->schoolScore($student, $campus, 'published', '歷史探究');
        DB::table('Subject')->where('id', 1)->update(['Subject_Name' => '歷史探究']);
        $this->assertCount(0, $read()); // matching unknown text is not a canonical subject grant
        DB::table('Subject')->where('id', 1)->update(['Subject_Name' => 'Math']);
        $course->update(['Stop' => 1]);
        $this->assertCount(0, $read());
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->add(['auth_role' => 'teacher', 'auth_teacher_id' => 0, 'auth_campus_ids' => [$campus]]);
        $this->assertSame(403, app(\App\Http\Controllers\LearningRecordStudentTimelineController::class)->show($request, $student)->status());
    }

    private function schoolScore(Student $student, int $campus, string $status = 'published', string $subject = '數學', ?float $score = 80, bool $absent = false): ExamScore
    {
        $round = ExamRound::create(['campus_id' => $campus, 'title' => '合成期中考', 'status' => $status,
            'exam_date' => '2026-10-15', 'grade_ids' => [1]]);
        $part = ExamRoundSubject::create(['exam_round_id' => $round->id, 'name' => $subject, 'max_score' => 100, 'sort_order' => 0]);
        return ExamScore::create(['exam_round_id' => $round->id, 'exam_round_subject_id' => $part->id,
            'student_id' => $student->id, 'score' => $score, 'is_absent' => $absent]);
    }

    public function test_cancelled_progress_is_hidden_from_teachers_and_empty_campus_fails_closed(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $teacher = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student->id, $teacher['user']->id, $campus);
        $lesson = $this->lesson($course, '2026-10-01');
        $this->signIn($student, $course, $lesson, 'present');
        $cancelled = $this->lesson($course, '2026-10-08');
        $cancelled->update(['Status' => 'cancelled']);
        LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $cancelled->id,
            'TeacherID' => $teacher['user']->id, 'Content' => 'Cancelled private progress', 'Progress' => 'cancelled',
            'Status' => 'approved', 'SessionDate' => '2026-10-08']);
        $rows = $this->withAuth($teacher['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")
            ->assertOk()->json('items');
        $this->assertCount(1, $rows);
        $this->assertSame('到班', $rows[0]['attendance']);
        $request = \Illuminate\Http\Request::create('/');
        $request->attributes->add(['auth_role' => 'director', 'auth_campus_ids' => []]);
        $this->assertSame(403, app(\App\Http\Controllers\LearningRecordStudentTimelineController::class)->show($request, $student)->status());
    }

    public function test_legacy_nullable_student_and_duplicate_signins_keep_canonical_read_precedence(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertStringContainsString('test', strtolower(DB::connection()->getDatabaseName()));
        // #4937: legacy deployments may lack this test-schema unique index.
        // End the outer transaction before fixture-only DDL, then restore the schema in finally.
        while (DB::connection()->transactionLevel() > 0) DB::rollBack();
        try {
            Schema::table('StudentSingIn', fn ($table) => $table->dropUnique(['ClassSessionID']));
            Schema::table('Student', fn ($table) => $table->integer('enable')->nullable()->default(1)->change());
            $campus = (int) CampusFactory::new()->create()->id;
            $other = (int) CampusFactory::new()->create()->id;
            $teacher = $this->staff('T', $campus);
            $director = $this->staff('A', $campus);
            $outsider = $this->staff('T', $campus);
            $otherDirector = $this->staff('A', $other);
            $student = $this->student($campus);
            $student->update(['enable' => null]);
            DB::table('Subject')->insert(['id' => 1, 'School_id' => 1, 'Grade_no' => 0, 'Subject_Name' => 'Math']);
            $course = $this->course($student->id, $teacher['user']->id, $campus);
            $first = $this->lesson($course, '2026-10-01');
            $second = $this->lesson($course, '2026-10-08');
            LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $first->id,
                'TeacherID' => $teacher['user']->id, 'Content' => '合成進度', 'Status' => 'approved', 'SessionDate' => '2026-10-01']);
            $add = fn ($session, $status, $void = false, $date = '2026-10-01 16:00:00') => DB::table('StudentSingIn')->insert([
                'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'Status' => $status, 'VoidedAt' => $void ? now() : null, 'SignInDT' => $date, 'MDT' => now(), 'PersonType' => 'S',
            ]);
            $add($first, 'present'); $add($first, 'absent', false, '2026-09-01 16:00:00'); $add($first, 'late', true);
            $add($second, 'absent'); $add($second, 'late'); $add($second, 'present'); $add($second, 'absent', true);
            $visible = $this->schoolScore($student, $campus);
            $wrongGrade = $this->schoolScore($student, $campus);
            ExamRound::findOrFail($wrongGrade->exam_round_id)->update(['grade_ids' => [2]]);
            $this->schoolScore($student, $other);
            $this->schoolScore($student, $campus, 'published', '英文');
            $tables = ['Student', 'StudentClass', 'LearningRecord', 'ClassSession', 'StudentSingIn',
                'session_deduction_ledger', 'exam_scores', 'exam_score_audit_logs'];
            $snapshot = fn () => array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->toArray(), $tables);
            $before = $snapshot();
            foreach ([$teacher, $director] as $actor) {
                $rows = collect($this->withAuth($actor['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'));
                $this->assertSame('缺席', $rows->firstWhere('type', 'evaluation')['attendance']);
                $this->assertSame('到班', $rows->firstWhere('type', 'attendance')['attendance']);
                if ($actor === $teacher) $this->assertSame([$visible->id], $rows->where('type', 'exam_score')->pluck('id')->all());
            }
            foreach ([$outsider, $otherDirector] as $actor) $this->withAuth($actor['token'])
                ->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertForbidden();
            $this->assertEquals($before, $snapshot());
            $student->update(['enable' => 0]); $before = $snapshot();
            $rows = collect($this->withAuth($teacher['token'])->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'));
            $this->assertCount(0, $rows->where('type', 'exam_score'));
            $this->assertEquals($before, $snapshot());
        } finally {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
            RefreshDatabaseState::$migrated = true;
            $this->beginDatabaseTransaction();
        }
    }

    /** @return array{token:string,user:User} */
    private function staff(string $type, int $campus): array
    {
        $user = User::create([
            'LoginName' => uniqid('tl-') . '@example.com', 'Name' => '測試員', 'PSW' => 'secret', 'type' => $type,
            'phone' => (string) random_int(900000000, 999999999), 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['token' => $token, 'user' => $user];
    }

    private function student(int $campus): Student
    {
        return Student::create(['name' => '虛構學生', 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function course(int $studentId, int $teacherId, int $campus): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId, 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => $campus,
            'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'RemainingSessions' => 10,
            'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
    }

    private function lesson(StudentClass $course, string $date): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => '16:00', 'EndTime' => '17:00',
            'Status' => 'completed', 'Note' => '',
        ]);
    }

    private function signIn(Student $student, StudentClass $course, ClassSession $session, string $status): void
    {
        DB::table('StudentSingIn')->insert([
            'StudentID' => $student->id, 'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'Status' => $status, 'SignInDT' => $session->SessionDate . ' 16:00:00', 'MDT' => now(), 'PersonType' => 'S',
        ]);
    }

    private function withAuth(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
