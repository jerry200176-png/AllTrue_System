<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\ExamRound;
use App\Models\ExamRoundSubject;
use App\Models\ExamScore;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentPlanUnit;
use App\Models\StudentStudyTask;
use App\Models\Subject;
use App\Models\TrueFitDiagnosis;
use App\Models\TrueFitMasteryEvidence;
use App\Models\TrueFitRemediation;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\TrueFitService;
use Carbon\Carbon;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Four-branch TrueFit pilot (新店 9, 大安 15, 木柵 16, 興隆 17): campus gating, fail-closed checks, and learning context bridge. */
final class TrueFitFourBranchPilotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'Asia/Taipei']);
        Carbon::setTestNow(Carbon::parse('2026-12-14 09:00:00', 'Asia/Taipei'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_default_config_enables_truefit_for_the_four_pilot_campuses(): void
    {
        $this->assertTrue(TrueFitService::enabled());
        $this->assertSame([9, 15, 16, 17], TrueFitService::allowedCampusIds());
        foreach ([9, 15, 16, 17] as $id) {
            $this->assertTrue(TrueFitService::enabledForCampus($id));
        }
        $this->assertFalse(TrueFitService::enabledForCampus(25));
        $this->assertFalse(TrueFitService::enabledForCampus(0));
    }

    public function test_teachers_of_four_pilot_campuses_can_access_today_sessions(): void
    {
        foreach ([9 => '新店分校', 15 => '大安分校', 16 => '木柵分校', 17 => '興隆分校'] as $campusId => $name) {
            $this->ensureCampus($campusId, $name);
            $teacher = $this->makeTeacher("pilot_t_{$campusId}", [$campusId]);
            $student = $this->makeStudent("學生{$campusId}", $campusId);
            $course = $this->makeCourse($student->id, $teacher['user']->id, $campusId);
            $session = $this->makeSession($course->ID, '2026-12-14', '14:00:00', '16:00:00');

            $this->withAuth($teacher['token'])
                ->getJson('/api/v1/truefit/today-sessions')
                ->assertOk()
                ->assertJsonPath('meta.count', 1)
                ->assertJsonPath('data.0.class_session_id', $session->id)
                ->assertJsonPath('data.0.branch_id', $campusId);
        }
    }

    public function test_non_pilot_teacher_and_no_campus_teacher_fail_closed(): void
    {
        $this->ensureCampus(25, '板橋分校');
        $nonPilot = $this->makeTeacher('banqiao_t', [25]);
        $noCampus = $this->makeTeacher('no_campus_t', []);

        $this->withAuth($nonPilot['token'])
            ->getJson('/api/v1/truefit/today-sessions')
            ->assertForbidden()
            ->assertJsonPath('code', 'truefit_campus_not_enabled');

        $this->withAuth($noCampus['token'])
            ->getJson('/api/v1/truefit/today-sessions')
            ->assertForbidden();
    }

    public function test_cross_campus_teacher_only_sees_pilot_campus_and_cannot_access_non_pilot_stage(): void
    {
        $this->ensureCampus(15, '大安分校');
        $this->ensureCampus(25, '板橋分校');
        $teacher = $this->makeTeacher('cross_t', [15, 25]);

        $studentDaan = $this->makeStudent('大安學生', 15);
        $studentBanqiao = $this->makeStudent('板橋學生', 25);
        $courseDaan = $this->makeCourse($studentDaan->id, $teacher['user']->id, 15);
        $courseBanqiao = $this->makeCourse($studentBanqiao->id, $teacher['user']->id, 25);
        $sessionDaan = $this->makeSession($courseDaan->ID, '2026-12-14', '10:00:00', '12:00:00');
        $sessionBanqiao = $this->makeSession($courseBanqiao->ID, '2026-12-14', '14:00:00', '16:00:00');

        // Today sessions only includes pilot campus 15, never non-pilot campus 25.
        $res = $this->withAuth($teacher['token'])
            ->getJson('/api/v1/truefit/today-sessions')
            ->assertOk()
            ->assertJsonPath('meta.count', 1);
        $this->assertSame($sessionDaan->id, $res->json('data.0.class_session_id'));
        $this->assertSame(15, $res->json('data.0.branch_id'));

        // Explicit non-pilot branch query is forbidden.
        $this->withAuth($teacher['token'])
            ->getJson('/api/v1/truefit/today-sessions?branch_id=25')
            ->assertForbidden();

        // Non-pilot session cannot be read via student-context or written via observation.
        $this->withAuth($teacher['token'])
            ->getJson('/api/v1/truefit/student-context?class_session_id=' . $sessionBanqiao->id)
            ->assertStatus(422);

        $this->withAuth($teacher['token'])
            ->postJson('/api/v1/truefit/observations', [
                'class_session_id' => $sessionBanqiao->id,
                'observation' => [
                    'objectives_touched' => ['測試目標'],
                    'student_moves' => ['演算'],
                    'struggle_signals' => [],
                    'strength_signals' => [],
                    'misconception_hypotheses' => [],
                    'evidence_notes' => 'note',
                    'confidence' => 'medium',
                ],
            ])
            ->assertStatus(422);
    }

    public function test_student_context_bridges_assessments_grades_plans_and_prior_truefit_within_campus(): void
    {
        $this->ensureCampus(17, '興隆分校');
        $this->ensureCampus(25, '板橋分校');
        $teacher = $this->makeTeacher('xinglong_t', [17]);
        $otherTeacher = $this->makeTeacher('other_t', [17]);
        $student = $this->makeStudent('興隆學生', 17);
        $mathSubject = Subject::create(['School_id' => 1, 'Grade_no' => 1, 'Subject_Name' => '數學', 'CampusID' => 17]);
        $course = $this->makeCourse($student->id, $teacher['user']->id, 17, (int) $mathSubject->id);
        $otherCourse = $this->makeCourse($student->id, $otherTeacher['user']->id, 17, (int) $mathSubject->id);
        $session = $this->makeSession($course->ID, '2026-12-14', '16:00:00', '18:00:00');
        $pastSession = $this->makeSession($course->ID, '2026-12-07', '16:00:00', '18:00:00');
        $otherPastSession = $this->makeSession($otherCourse->ID, '2026-12-08', '16:00:00', '18:00:00');

        // Existing LearningRecord (assessment + progress + TrueFit loop fields).
        LearningRecord::create([
            'StudentClassID' => $course->ID,
            'ClassSessionID' => $pastSession->id,
            'TeacherID' => $teacher['user']->id,
            'Subject' => '數學',
            'SessionDate' => '2026-12-07',
            'Content' => '二次函數配方法',
            'Progress' => '完成講義 3-2',
            'QuizScore' => '82',
            'HomeworkStatus' => '完成',
            'StuckPoints' => '配方法係數未先提出',
            'Remedy' => '先提係數再配常數項練習 3 題',
            'NextCheck' => '獨立完成 ax^2+bx+c 配方 2 題',
            'CheckResult' => 'hinted',
            'Status' => 'approved',
        ]);

        // Another teacher's LearningRecord for the same student must NEVER leak.
        LearningRecord::create([
            'StudentClassID' => $otherCourse->ID,
            'ClassSessionID' => $otherPastSession->id,
            'TeacherID' => $otherTeacher['user']->id,
            'Subject' => '數學',
            'SessionDate' => '2026-12-08',
            'Content' => '他師評量不可外洩',
            'Progress' => '他師進度',
            'StuckPoints' => '他師機密卡點',
            'Status' => 'approved',
        ]);

        // Existing ExamScore on pilot campus 17 (published math should appear).
        $round17 = ExamRound::create(['campus_id' => 17, 'title' => '115上第二次段考', 'status' => 'published', 'exam_date' => '2026-12-01', 'grade_ids' => [1]]);
        $sub17 = ExamRoundSubject::create(['exam_round_id' => $round17->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $round17->id, 'exam_round_subject_id' => $sub17->id, 'student_id' => $student->id, 'score' => 76, 'is_absent' => false]);

        // Different subject on same campus & round must NOT leak.
        $sub17Eng = ExamRoundSubject::create(['exam_round_id' => $round17->id, 'name' => '英文', 'sort_order' => 2, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $round17->id, 'exam_round_subject_id' => $sub17Eng->id, 'student_id' => $student->id, 'score' => 91, 'is_absent' => false]);

        // Draft exam round on same campus must NOT leak.
        $draftRound17 = ExamRound::create(['campus_id' => 17, 'title' => '未發布草稿段考', 'status' => 'draft', 'exam_date' => '2026-12-10', 'grade_ids' => [1]]);
        $draftSub17 = ExamRoundSubject::create(['exam_round_id' => $draftRound17->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $draftRound17->id, 'exam_round_subject_id' => $draftSub17->id, 'student_id' => $student->id, 'score' => 88, 'is_absent' => false]);

        // Another campus exam round must NOT leak.
        $round25 = ExamRound::create(['campus_id' => 25, 'title' => '跨校段考', 'status' => 'published', 'exam_date' => '2026-12-02', 'grade_ids' => [1]]);
        $sub25 = ExamRoundSubject::create(['exam_round_id' => $round25->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $round25->id, 'exam_round_subject_id' => $sub25->id, 'student_id' => $student->id, 'score' => 99, 'is_absent' => false]);

        // Existing StudentLearningPlan + StudentStudyTask (#4970 / #5269).
        $plan = StudentLearningPlan::create([
            'campus_id' => 17, 'student_id' => $student->id, 'student_class_id' => $course->ID,
            'title' => '段考衝刺計畫', 'status' => 'active', 'plan_start' => '2026-12-01', 'plan_end' => '2026-12-31',
        ]);
        StudentPlanUnit::create(['plan_id' => $plan->id, 'sort_order' => 1, 'title' => '3-1', 'planned_start' => '2026-12-01', 'planned_end' => '2026-12-07', 'completed_at' => now()]);
        StudentPlanUnit::create(['plan_id' => $plan->id, 'sort_order' => 2, 'title' => '3-2', 'planned_start' => '2026-12-08', 'planned_end' => '2026-12-14']);
        StudentStudyTask::create(['campus_id' => 17, 'student_id' => $student->id, 'title' => '複習配方法錯題', 'kind' => 'correction', 'due_date' => '2026-12-12']);
        StudentStudyTask::create(['campus_id' => 17, 'student_id' => $student->id, 'title' => '完成小考訂正', 'kind' => 'review', 'due_date' => '2026-12-10', 'done_at' => now()]);

        // Prior TrueFit diagnosis / remediation / mastery.
        TrueFitDiagnosis::create([
            'campus_id' => 17, 'teacher_user_id' => $teacher['user']->id, 'class_session_id' => $pastSession->id,
            'student_class_id' => $course->ID, 'session_date' => '2026-12-07', 'start_time' => '16:00',
            'status' => 'saved', 'diagnosis_schema_version' => 'truefit.diagnosis.v1',
            'diagnosis_json' => ['primary_misconception' => ['label' => '配方係數遺漏', 'statement' => '未先提係數'], 'recommended_checks' => ['出 2 題非首一二次式']],
        ]);
        TrueFitRemediation::create([
            'campus_id' => 17, 'teacher_user_id' => $teacher['user']->id, 'class_session_id' => $pastSession->id,
            'student_class_id' => $course->ID, 'session_date' => '2026-12-07', 'start_time' => '16:00',
            'status' => 'saved', 'remediation_schema_version' => 'truefit.remediation.v1',
            'remediation_json' => ['target_misconception_label' => '配方係數遺漏', 'practice_moves' => ['拆步驟口述'], 'follow_up_window' => 'next_session'],
        ]);
        TrueFitMasteryEvidence::create([
            'campus_id' => 17, 'teacher_user_id' => $teacher['user']->id, 'class_session_id' => $pastSession->id,
            'student_class_id' => $course->ID, 'session_date' => '2026-12-07', 'start_time' => '16:00',
            'status' => 'saved', 'mastery_schema_version' => 'truefit.mastery.v1',
            'mastery_json' => ['target_misconception_label' => '配方係數遺漏', 'outcome' => 'partial', 'next_review_window' => 'within_7_days'],
        ]);

        $res = $this->withAuth($teacher['token'])
            ->getJson('/api/v1/truefit/student-context?class_session_id=' . $session->id)
            ->assertOk();

        $res->assertJsonPath('data.student_id', $student->id)
            ->assertJsonPath('data.campus_id', 17)
            ->assertJsonPath('data.recent_learning_records.0.progress', '完成講義 3-2')
            ->assertJsonPath('data.recent_learning_records.0.stuck_points', '配方法係數未先提出')
            ->assertJsonPath('data.recent_exam_scores.0.exam_title', '115上第二次段考')
            ->assertJsonPath('data.recent_exam_scores.0.score', 76)
            ->assertJsonPath('data.study_plan.title', '段考衝刺計畫')
            ->assertJsonPath('data.study_plan.units_total', 2)
            ->assertJsonPath('data.study_plan.units_done', 1)
            ->assertJsonPath('data.study_tasks.total', 2)
            ->assertJsonPath('data.study_tasks.done', 1)
            ->assertJsonPath('data.study_tasks.overdue', 1)
            ->assertJsonPath('data.latest_truefit.diagnosis.label', '配方係數遺漏')
            ->assertJsonPath('data.latest_truefit.remediation.target_label', '配方係數遺漏')
            ->assertJsonPath('data.latest_truefit.mastery.outcome', 'partial');

        // Cross-campus, draft, and other-subject exam scores AND other-teacher learning records must NOT leak.
        $this->assertCount(1, $res->json('data.recent_exam_scores'));
        $this->assertCount(1, $res->json('data.recent_learning_records'));

        // Another teacher on the same campus cannot read this teacher's session context.
        $this->withAuth($otherTeacher['token'])
            ->getJson('/api/v1/truefit/student-context?class_session_id=' . $session->id)
            ->assertStatus(422);

        // Client-supplied ?subject_name=英文 on a course with unlinked SubjectID must NOT enumerate other subjects.
        $unlinkedCourse = $this->makeCourse($student->id, $teacher['user']->id, 17, 999999);
        $unlinkedSession = $this->makeSession($unlinkedCourse->ID, '2026-12-14', '18:30:00', '20:00:00');
        $this->withAuth($teacher['token'])
            ->getJson('/api/v1/truefit/student-context?class_session_id=' . $unlinkedSession->id . '&subject_name=' . urlencode('英文'))
            ->assertOk()
            ->assertJsonCount(0, 'data.recent_exam_scores');
    }

    public function test_kill_switches_disable_truefit_immediately(): void
    {
        $this->ensureCampus(9, '新店分校');
        $teacher = $this->makeTeacher('xindian_t', [9]);

        $this->withAuth($teacher['token'])->getJson('/api/v1/truefit/today-sessions')->assertOk();

        config(['perfflags.truefit_campus_ids' => '']);
        $this->withAuth($teacher['token'])->getJson('/api/v1/truefit/today-sessions')->assertForbidden();

        config(['perfflags.truefit_campus_ids' => '9,15,16,17', 'perfflags.truefit_v1' => false]);
        $this->withAuth($teacher['token'])->getJson('/api/v1/truefit/today-sessions')->assertNotFound();
    }

    private function ensureCampus(int $id, string $name): void
    {
        if (!Campus::query()->whereKey($id)->exists()) {
            CampusFactory::new()->create(['id' => $id, 'name' => $name, 'code' => "tf_campus_{$id}"]);
        }
    }

    /** @param list<int> $campusIds */
    private function makeTeacher(string $prefix, array $campusIds): array
    {
        $user = User::create([
            'LoginName' => $prefix . '_' . uniqid() . '@example.com',
            'Name' => $prefix,
            'PSW' => password_hash('pw-secret', PASSWORD_DEFAULT),
            'type' => 'T',
            'phone' => (string) random_int(900000000, 999999999),
        ]);
        foreach ($campusIds as $cid) {
            UserCampus::create(['UserID' => $user->id, 'CampusID' => $cid, 'Admin' => 0, 'Approved' => 1]);
        }
        $token = Str::random(64);
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['user' => $user, 'token' => $token];
    }

    private function makeStudent(string $name, int $campusId): Student
    {
        return Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
        ]);
    }

    private function makeCourse(int $studentId, int $teacherId, int $campusId, int $subjectId = 1): StudentClass
    {
        $class = new StudentClass();
        $class->StudentID = $studentId;
        $class->TeacherID = $teacherId;
        $class->GradeID = 1;
        $class->SubjectID = $subjectId;
        $class->by1 = $campusId;
        $class->StartDate = '2026-12-01';
        $class->TotalHours = 20;
        $class->Charge = 1000;
        $class->Pay = 0;
        $class->Paid = 0;
        $class->Rate = 1000;
        $class->Stop = 0;
        $class->SessionCount = 10;
        $class->RemainingSessions = 10;
        $class->UsedSessions = 0;
        $class->SessionDuration = 60;
        $class->ClassType = 'one_on_one';
        $class->save();

        return $class->fresh();
    }

    private function makeSession(int $courseId, string $date, string $start, string $end): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $courseId,
            'SessionDate' => $date,
            'StartTime' => $start,
            'EndTime' => $end,
            'Status' => 'scheduled',
        ]);
    }

    private function withAuth(string $token): self
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
