<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\CurriculumTemplate;
use App\Models\CurriculumTemplateUnit;
use App\Models\ExamRound;
use App\Models\ExamRoundSubject;
use App\Models\ExamScore;
use App\Models\SchoolExamPeriod;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\AssertsQueryBudget;
use Tests\TestCase;

/** 學生學習計畫 API (#4970 step 4a). Fake data only; "today" is frozen at 2026-11-13 (ROC 115, semester 1). */
class StudentLearningPlanApiTest extends TestCase
{
    use AssertsQueryBudget;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-13 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $type, int $campus): array
    {
        $u = User::create([
            'LoginName' => $type . random_int(1, 999999) . '@example.com', 'Name' => 'Staff',
            'PSW' => 'secret', 'type' => $type, 'phone' => (string) random_int(900000000, 999999999),
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $u->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $t = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $u->id, 'token' => $t, 'expires_at' => now()->addDay()]);

        return ['token' => $t, 'id' => (int) $u->id];
    }

    private function as(array $staff)
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $staff['token'], 'Accept' => 'application/json']);
    }

    private function student(int $campus, ?string $school = '甲測試國中'): Student
    {
        return Student::create(['name' => '虛構學生', 'CampusID' => $campus, 'ClassID' => 3, 'SchoolName' => $school,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function course(Student $student, int $teacherId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $student->id, 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => 1, // by1 is the class-type code, not a campus,
            'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'RemainingSessions' => 10,
            'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
    }

    /** Units A,B -> 段考一, C -> 段考二, D -> 期末. */
    private function template(int $campus, string $status = 'active'): CurriculumTemplate
    {
        $t = CurriculumTemplate::create(['campus_id' => $campus, 'subject' => 'Math', 'grade' => 'J1', 'title' => '七上數學', 'status' => $status]);
        foreach ([['A', 1], ['B', 1], ['C', 2], ['D', 3]] as $i => [$title, $seq]) {
            CurriculumTemplateUnit::create(['template_id' => $t->id, 'sort_order' => $i + 1, 'title' => $title, 'exam_sequence' => $seq]);
        }

        return $t;
    }

    private function exams(int $campus, string $school = '甲測試國中'): void
    {
        foreach ([[1, '2026-10-20'], [2, '2026-12-01'], [3, '2027-01-04']] as [$seq, $date]) {
            SchoolExamPeriod::create(['campus_id' => $campus, 'school_name' => $school, 'academic_year' => 115, 'semester' => 1,
                'seq' => $seq, 'label' => "第{$seq}次段考", 'start_date' => $date, 'end_date' => $date, 'grade_ids' => null, 'grade_key' => 'all']);
        }
    }

    private function create(array $staff, Student $student, StudentClass $course, CurriculumTemplate $tpl, array $o = [])
    {
        return $this->as($staff)->postJson("/api/v1/students/{$student->id}/learning-plans", $o + [
            'student_class_id' => $course->ID, 'template_id' => $tpl->id, 'plan_start' => '2026-09-01',
        ]);
    }

    private function ranges(array $units): array
    {
        return array_map(fn ($u) => $u['title'] . ' ' . $u['planned_start'] . '..' . $u['planned_end'], $units);
    }

    public function test_course_picker_identifies_the_student_campus_before_the_first_plan(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()->assertJsonCount(0, 'data');
        $this->as($dir)->getJson("/api/v1/student-classes?student_id={$student->id}&status=active&per_page=100")
            ->assertOk()->assertJsonPath('data.0.id', (int) $course->getKey())
            ->assertJsonPath('data.0.student.id', (int) $student->id)
            ->assertJsonPath('data.0.student.CampusID', $campus);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['數學', '數學'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['自然', '理化'])]
    #[\PHPUnit\Framework\Attributes\TestWith([' Science ', '理化'])]
    public function test_list_uses_the_timeline_course_subject_before_the_first_lesson(string $name, string $expected): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $owner = $this->staff('T', $campus);
        $course = $this->course($student, $owner['id']);
        $subject = DB::table('Subject')->insertGetId(['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 0]);
        $course->update(['SubjectID' => $subject]);
        $template = $this->template($campus);
        $plan = $this->create($dir, $student, $course, $template, ['title' => '第一冊'])->assertCreated()->json('data');
        $this->create($dir, $student, $this->course($student, $this->staff('T', $campus)['id']), $template)->assertCreated();
        $path = "/api/v1/students/{$student->id}/learning-plans";
        $this->as($owner)->getJson($path)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.course_subject', $expected);
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['status' => 'archived'])->assertOk();
        $this->as($owner)->getJson($path.'?status=archived')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.course_subject', $expected);
    }

    public static function changedOwnership(): array
    {
        return [['other-campus'], ['different-student'], ['new-teacher']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changedOwnership')]
    public function test_template_application_rechecks_ownership_while_copying_units(string $change): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $other = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $teacher = $this->staff('T', $campus);
        $course = $this->course($student, $teacher['id']);
        $next = $this->staff('T', $campus);
        $second = $this->student($campus);
        $template = $this->template($campus);
        $changed = false;
        DB::connection()->beforeExecuting(
            static function (string $sql) use (&$changed, $student, $course, $change, $other, $second, $next): void {
                if ($changed || !str_contains($sql, 'Student')
                    || !(str_contains(strtolower($sql), 'for update') || str_contains(strtolower($sql), 'lock in share mode'))) return;
                $changed = true;
                match ($change) {
                    'other-campus' => Student::whereKey($student->id)->update(['CampusID' => $other]),
                    'different-student' => StudentClass::whereKey($course->ID)->update(['StudentID' => $second->id]),
                    'new-teacher' => StudentClass::whereKey($course->ID)->update(['TeacherID' => $next['id']]),
                };
            });
        $this->create($teacher, $student, $course, $template)->assertForbidden();
        self::assertTrue($changed);
        $this->assertDatabaseCount('student_learning_plans', 0);
        $this->assertDatabaseCount('student_plan_units', 0);
    }

    public function test_an_active_template_that_lost_its_units_cannot_use_up_the_open_plan_slot(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $tpl = $this->template($campus);
        $tpl->units()->delete();
        $this->create($dir, $student, $course, $tpl)->assertUnprocessable()
            ->assertJsonPath('message', '這份範本沒有單元，請重新選擇或請主任加入單元');
        $this->assertDatabaseCount('student_learning_plans', 0);
        $this->create($dir, $student, $course, $this->template($campus))->assertCreated();
        $this->assertDatabaseCount('student_learning_plans', 1);
    }

    public function test_create_copies_template_units_and_dates_follow_the_school_exam_dates(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $tpl = $this->template($campus);
        $this->exams($campus);

        $res = $this->create($dir, $student, $course, $tpl)->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.title', '七上數學')
            ->assertJsonPath('data.source_template_id', $tpl->id)->assertJsonPath('data.plan_end', '2027-01-05');

        $this->assertSame(['A 2026-09-01..2026-09-25', 'B 2026-09-26..2026-10-19', 'C 2026-10-20..2026-11-30', 'D 2026-12-01..2027-01-03'],
            $this->ranges($res->json('data.units')));
        // Content is copied: editing the template afterwards does not touch the plan.
        CurriculumTemplateUnit::query()->where('template_id', $tpl->id)->delete();
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonCount(4, 'data.0.units');
    }

    public function test_student_without_school_or_periods_is_scheduled_without_exams(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus, null);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $this->exams($campus); // belongs to a school this student does not attend

        $res = $this->create($dir, $student, $course, $this->template($campus), ['plan_end' => '2026-09-08'])->assertCreated();

        $this->assertSame(['A 2026-09-01..2026-09-02', 'B 2026-09-03..2026-09-04', 'C 2026-09-05..2026-09-06', 'D 2026-09-07..2026-09-08'],
            $this->ranges($res->json('data.units')));
        $this->assertNull($res->json('data.next_exam'));
    }

    public function test_derived_fields_percent_done_units_behind_and_next_exam(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $this->exams($campus);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->json('data');

        // A and B ended before today (2026-11-13) and are not done.
        $this->assertSame(0, $plan['percent_done']);
        $this->assertSame(2, $plan['units_behind']);
        $this->assertSame(['sequence' => 2, 'label' => '第2次段考', 'start_date' => '2026-12-01', 'academic_year' => 115, 'semester' => 1, 'days_left' => 18], $plan['next_exam']);

        $a = $plan['units'][0]['id'];
        $res = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$a", ['completed' => true])->assertOk();
        $this->assertSame(25, $res->json('data.percent_done'));
        $this->assertSame(1, $res->json('data.units_behind'));
        $this->assertNotNull($res->json('data.units.0.completed_at'));
        $this->assertSame($dir['id'], $res->json('data.units.0.completed_by'));

        $res = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$a", ['completed' => false])->assertOk();
        $this->assertSame(0, $res->json('data.percent_done'));
        $this->assertNull($res->json('data.units.0.completed_at'));
        $this->assertNull($res->json('data.units.0.completed_by'));
    }

    public function test_duplicate_open_plan_is_refused_until_the_first_is_archived(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $tpl = $this->template($campus);

        $first = $this->create($dir, $student, $course, $tpl)->assertCreated()->json('data.id');
        $this->create($dir, $student, $course, $tpl)->assertStatus(422);

        $this->as($dir)->patchJson("/api/v1/learning-plans/$first", ['status' => 'archived'])->assertOk();
        $second = $this->create($dir, $student, $course, $tpl)->assertCreated()->json('data.id');
        // Restoring the archived plan would make two open plans for one course.
        $this->as($dir)->patchJson("/api/v1/learning-plans/$first", ['status' => 'active'])->assertStatus(422);
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second);
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans?status=archived")->assertJsonCount(1, 'data');
    }

    public function test_draft_archived_or_other_campus_template_and_foreign_course_are_refused(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $b = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $student = $this->student($a);
        $teacher = $this->staff('T', $a)['id'];
        $course = $this->course($student, $teacher);

        foreach (['draft', 'archived'] as $status) {
            $this->create($dir, $student, $course, $this->template($a, $status))->assertStatus(422);
        }
        $this->create($dir, $student, $course, $this->template($b))->assertStatus(422);
        $otherCourse = $this->course($this->student($a), $teacher);
        $this->create($dir, $student, $otherCourse, $this->template($a))->assertStatus(422);
        $this->create($dir, $student, $course, $this->template($a), ['plan_end' => '2026-08-01'])->assertStatus(422);
        $this->assertDatabaseCount('student_learning_plans', 0);
    }

    public function test_manual_date_override_survives_recalculation(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $this->exams($campus);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->json('data');
        $c = $plan['units'][2]['id'];

        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$c", ['planned_start' => '2026-11-02', 'planned_end' => '2026-11-10'])
            ->assertOk()->assertJsonPath('data.units.2.dates_manual', true);
        $res = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_end' => '2027-02-01'])->assertOk();

        $this->assertSame('C 2026-11-02..2026-11-10', $this->ranges($res->json('data.units'))[2]);
        $this->assertSame('2027-02-01', $res->json('data.plan_end'));
        $this->assertSame('D 2026-12-01..2027-01-03', $this->ranges($res->json('data.units'))[3]);

        // dates_manual:false hands the unit back to the scheduler.
        $res = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$c", ['dates_manual' => false])->assertOk();
        $this->assertSame('C 2026-10-20..2026-11-30', $this->ranges($res->json('data.units'))[2]);
        $this->assertFalse($res->json('data.units.2.dates_manual'));
    }

    public function test_unit_validation(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $tpl = $this->template($campus);
        $plan = $this->create($dir, $student, $course, $tpl)->json('data');
        $unit = $plan['units'][0]['id'];
        $url = "/api/v1/learning-plans/{$plan['id']}/units/$unit";

        $this->as($dir)->patchJson($url, ['planned_start' => '2026-09-10', 'planned_end' => '2026-09-05'])->assertStatus(422);
        $this->as($dir)->patchJson($url, ['planned_start' => '2026-08-31', 'planned_end' => '2026-09-05'])->assertStatus(422);
        $this->as($dir)->patchJson($url, ['planned_start' => '2026-09-01', 'planned_end' => '2027-01-06'])->assertStatus(422);
        $this->as($dir)->patchJson($url, ['planned_end' => '2026-09-05', 'dates_manual' => false])->assertStatus(422);
        $this->as($dir)->patchJson($url, ['title' => '新名稱', 'note' => ''])->assertOk()
            ->assertJsonPath('data.units.0.title', '新名稱')->assertJsonPath('data.units.0.note', null);
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_start' => '2027-02-01'])->assertStatus(422);

        // A unit id from another plan is not addressable through this plan.
        $other = $this->course($student, $this->staff('T', $campus)['id']);
        $otherPlan = $this->create($dir, $student, $other, $tpl)->json('data');
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$otherPlan['units'][0]['id']}", ['title' => 'x'])->assertNotFound();

        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['status' => 'archived'])->assertOk();
        $this->as($dir)->patchJson($url, ['title' => 'x'])->assertStatus(422);
    }

    public function test_campus_isolation_on_every_route(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $b = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $student = $this->student($a);
        $course = $this->course($student, $this->staff('T', $a)['id']);
        $tpl = $this->template($a);
        $plan = $this->create($dir, $student, $course, $tpl)->json('data');
        $unit = $plan['units'][0]['id'];

        foreach ([$this->staff('A', $b), $this->staff('T', $b)] as $outsider) {
            $this->as($outsider)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertForbidden();
            $this->as($outsider)->postJson("/api/v1/students/{$student->id}/learning-plans", [
                'student_class_id' => $course->ID, 'template_id' => $tpl->id, 'plan_start' => '2026-09-01'])->assertForbidden();
            $this->as($outsider)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['title' => 'x'])->assertForbidden();
            $this->as($outsider)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$unit", ['completed' => true])->assertForbidden();
        }
        $this->assertDatabaseHas('student_learning_plans', ['id' => $plan['id'], 'title' => '七上數學']);
        $this->assertDatabaseHas('student_plan_units', ['id' => $unit, 'completed_at' => null]);
    }

    public function test_teacher_reads_and_writes_only_courses_visible_to_them(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $mine = $this->staff('T', $campus);
        $other = $this->staff('T', $campus);
        $student = $this->student($campus);
        $myCourse = $this->course($student, $mine['id']);
        $theirCourse = $this->course($student, $other['id']);
        $tpl = $this->template($campus);
        $theirPlan = $this->create($dir, $student, $theirCourse, $tpl)->json('data');

        // Teacher creates a plan on their own course, but not on a colleague's.
        $this->create($mine, $student, $theirCourse, $tpl)->assertForbidden();
        $myPlan = $this->create($mine, $student, $myCourse, $tpl)->assertCreated()->json('data');

        $this->as($mine)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $myPlan['id']);
        $this->as($mine)->patchJson("/api/v1/learning-plans/{$myPlan['id']}", ['title' => '我的計畫'])->assertOk();
        $this->as($mine)->patchJson("/api/v1/learning-plans/{$myPlan['id']}/units/{$myPlan['units'][0]['id']}", ['completed' => true])->assertOk();

        $this->as($mine)->patchJson("/api/v1/learning-plans/{$theirPlan['id']}", ['title' => 'x'])->assertForbidden();
        $this->as($mine)->patchJson("/api/v1/learning-plans/{$theirPlan['id']}/units/{$theirPlan['units'][0]['id']}", ['completed' => true])->assertForbidden();

        // A teacher with no course for this student sees nothing.
        $stranger = $this->staff('T', $campus);
        $this->as($stranger)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertForbidden();
    }

    public function test_works_for_a_campus_whose_id_is_not_the_class_type_code(): void
    {
        CampusFactory::new()->create(); // burn id 1 so the real campus id differs from by1 = 1
        $campus = (int) CampusFactory::new()->create()->id;
        $this->assertNotSame(1, $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);

        $this->create($this->staff('A', $campus), $student, $course, $this->template($campus))->assertCreated();
    }

    public function test_stopped_course_is_refused(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        \Illuminate\Support\Facades\DB::table('StudentClass')->where('ID', $course->ID)->update(['Stop' => 1]);

        $this->create($this->staff('A', $campus), $student, $course, $this->template($campus))->assertStatus(422);
        $this->assertDatabaseCount('student_learning_plans', 0);
    }

    public function test_archived_plan_accepts_only_a_status_change(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $id = $this->create($dir, $student, $course, $this->template($campus))->json('data.id');
        $this->as($dir)->patchJson("/api/v1/learning-plans/$id", ['status' => 'archived'])->assertOk();

        $this->as($dir)->patchJson("/api/v1/learning-plans/$id", ['title' => 'x'])->assertStatus(422);
        $this->as($dir)->patchJson("/api/v1/learning-plans/$id", ['status' => 'active', 'plan_end' => '2027-03-01'])->assertStatus(422);
        $this->as($dir)->patchJson("/api/v1/learning-plans/$id", ['status' => 'active'])->assertOk();
    }

    public function test_shrinking_the_range_is_refused_while_a_manual_unit_would_fall_outside(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->json('data');
        $d = $plan['units'][3]['id'];
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$d", ['planned_start' => '2026-12-20', 'planned_end' => '2027-01-02'])->assertOk();

        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_end' => '2026-12-31'])
            ->assertStatus(422)->assertJsonPath('message', '有 1 個手動排好日期的單元會落在新的計畫期間外，請先調整這些單元的日期');
        $this->assertDatabaseHas('student_learning_plans', ['id' => $plan['id'], 'plan_end' => '2027-01-05']);
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$d", ['dates_manual' => false])->assertOk();
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_end' => '2026-12-31'])->assertOk();
    }

    public function test_recalculating_next_term_finds_the_same_exams(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $this->exams($campus);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->json('data');

        Carbon::setTestNow('2027-03-01 10:00:00'); // a different term (115 / 2)
        AuthToken::where('token', $dir['token'])->update(['expires_at' => now()->addDay()]); // the login must outlive the jump
        $res = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_start' => '2026-09-01'])->assertOk();

        $this->assertSame($this->ranges($plan['units']), $this->ranges($res->json('data.units')));
    }

    public function test_a_plan_crossing_two_terms_sees_both_terms_exams(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        foreach ([[1, 1, '2026-10-20'], [1, 3, '2027-01-04'], [2, 1, '2027-03-20']] as [$sem, $seq, $date]) {
            SchoolExamPeriod::create(['campus_id' => $campus, 'school_name' => '甲測試國中', 'academic_year' => 115, 'semester' => $sem,
                'seq' => $seq, 'label' => "{$sem}-{$seq}", 'start_date' => $date, 'end_date' => $date, 'grade_ids' => null, 'grade_key' => 'all']);
        }
        $tpl = CurriculumTemplate::create(['campus_id' => $campus, 'subject' => 'Math', 'grade' => 'J1', 'title' => '跨學期', 'status' => 'active']);
        foreach ([['X', 1], ['Y', 3], ['Z', 1]] as $i => [$title, $seq]) {
            CurriculumTemplateUnit::create(['template_id' => $tpl->id, 'sort_order' => $i + 1, 'title' => $title, 'exam_sequence' => $seq]);
        }

        $res = $this->create($dir, $student, $course, $tpl, ['plan_end' => '2027-04-30'])->assertCreated();

        // Z is tagged 1 again, so it takes the second term's exam 1, not the first term's.
        $this->assertSame(['X 2026-09-01..2026-10-19', 'Y 2026-10-20..2027-01-03', 'Z 2027-01-04..2027-03-19'], $this->ranges($res->json('data.units')));
        $this->assertSame(['start_date' => '2027-01-04', 'academic_year' => 115, 'semester' => 1],
            array_intersect_key($res->json('data.next_exam'), array_flip(['start_date', 'academic_year', 'semester'])));
    }

    public function test_super_admin_can_manage_plans_and_actor_ids_are_recorded(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $other = (int) CampusFactory::new()->create()->id;
        $admin = $this->staff('S', $other);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);

        $plan = $this->create($admin, $student, $course, $this->template($campus))->assertCreated()
            ->assertJsonPath('data.created_by', $admin['id'])->json('data');
        $unit = $plan['units'][0]['id'];
        $this->as($admin)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$unit", ['completed' => true])
            ->assertOk()->assertJsonPath('data.units.0.completed_by', $admin['id']);
        $this->as($admin)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_date_format_is_strict(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $tpl = $this->template($campus);

        $this->create($dir, $student, $course, $tpl, ['plan_start' => '2026/09/01'])->assertStatus(422);
        $this->create($dir, $student, $course, $tpl, ['plan_start' => '2026-09-01 10:00:00'])->assertStatus(422);
        $this->create($dir, $student, $course, $tpl, ['plan_start' => '2026-02-30'])->assertStatus(422);
    }

    public function test_substitute_teacher_can_read_but_not_write(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $sub = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->json('data');
        // A scheduled makeup lesson makes the course visible to the substitute (StudentClass::visibleToTeacher).
        \Illuminate\Support\Facades\DB::table('schedules')->insert([
            'student_id' => $student->id, 'teacher_id' => $sub['id'], 'day_of_week' => 1, 'start_time' => '16:00', 'end_time' => '17:00',
            'branch_id' => $campus, 'status' => 'scheduled', 'student_course_id' => $course->ID, 'original_schedule_id' => 1,
        ]);

        $this->as($sub)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()->assertJsonCount(1, 'data');
        $this->as($sub)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['title' => 'x'])->assertForbidden();
        $this->as($sub)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$plan['units'][0]['id']}", ['completed' => true])->assertForbidden();
    }

    public function test_index_attaches_latest_exam_score_and_delta_for_matching_subject_only(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $otherCampus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $student = $this->student($campus);

        $mathSubjectId = DB::table('Subject')->insertGetId([
            'Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 1, 'CampusID' => $campus,
        ]);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'TeacherID' => $teacher['id'], 'GradeID' => 1, 'SubjectID' => $mathSubjectId, 'by1' => 1,
            'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'RemainingSessions' => 10,
            'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
        $this->create($dir, $student, $course, $this->template($campus))->assertCreated();

        // Older round: 80
        $r1 = ExamRound::create(['campus_id' => $campus, 'title' => '第一次段考', 'status' => 'published', 'exam_date' => '2026-10-15', 'grade_ids' => [1]]);
        $s1 = ExamRoundSubject::create(['exam_round_id' => $r1->id, 'name' => 'Math', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $r1->id, 'exam_round_subject_id' => $s1->id, 'student_id' => $student->id, 'score' => 80, 'is_absent' => false, 'source' => 'teacher']);

        // Latest round: 68 (needs_check) -> delta = -12
        $r2 = ExamRound::create(['campus_id' => $campus, 'title' => '第二次段考', 'status' => 'published', 'exam_date' => '2026-11-10', 'grade_ids' => [1]]);
        $s2 = ExamRoundSubject::create(['exam_round_id' => $r2->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $r2->id, 'exam_round_subject_id' => $s2->id, 'student_id' => $student->id, 'score' => 68, 'is_absent' => false, 'needs_check' => true, 'source' => 'parent']);

        // Archived round & other campus round must be ignored even if newer.
        $rArchived = ExamRound::create(['campus_id' => $campus, 'title' => '封存段考', 'status' => 'archived', 'exam_date' => '2026-11-12', 'grade_ids' => [1]]);
        $sArchived = ExamRoundSubject::create(['exam_round_id' => $rArchived->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $rArchived->id, 'exam_round_subject_id' => $sArchived->id, 'student_id' => $student->id, 'score' => 99, 'is_absent' => false]);

        $rOther = ExamRound::create(['campus_id' => $otherCampus, 'title' => '他校段考', 'status' => 'published', 'exam_date' => '2026-11-12', 'grade_ids' => [1]]);
        $sOther = ExamRoundSubject::create(['exam_round_id' => $rOther->id, 'name' => '數學', 'sort_order' => 1, 'max_score' => 100]);
        ExamScore::create(['exam_round_id' => $rOther->id, 'exam_round_subject_id' => $sOther->id, 'student_id' => $student->id, 'score' => 100, 'is_absent' => false]);

        $res = $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk();
        $res->assertJsonPath('data.0.latest_exam_score.round_title', '第二次段考');
        $res->assertJsonPath('data.0.latest_exam_score.score', 68);
        $res->assertJsonPath('data.0.latest_exam_score.delta', -12);
        $res->assertJsonPath('data.0.latest_exam_score.needs_check', true);
        $res->assertJsonPath('data.0.latest_exam_score.is_absent', false);
    }

    public function test_plan_uses_scheduled_sessions_reserves_review_and_recalculates_after_leave_preserving_done_and_manual(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $otherCampus = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $campus);
        $otherDir = $this->staff('A', $otherCampus);
        $teacher = $this->staff('T', $campus);
        $otherTeacher = $this->staff('T', $campus);
        $student = $this->student($campus);
        $course = $this->course($student, $teacher['id']);
        $tpl = $this->template($campus); // A,B -> exam 1 (10-20), C -> exam 2 (12-01), D -> exam 3 (01-04)
        $this->exams($campus);

        // Seed actual scheduled sessions:
        // Before exam 1 (09-01..10-19): 3 scheduled lessons -> A on 09-25, B on 10-02, review reserved on 10-09.
        // Plus 1 cancelled lesson and 1 leave lesson that MUST NOT be counted as teachable slots.
        $seedSession = function (string $date, string $status = 'scheduled') use ($course): ClassSession {
            return ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00:00',
                'EndTime' => '19:00:00',
                'Status' => $status,
                'Note' => '',
            ]);
        };
        $s1 = $seedSession('2026-09-25');
        $s2 = $seedSession('2026-10-02');
        $s3 = $seedSession('2026-10-09');
        $seedSession('2026-10-14', 'leave');
        $seedSession('2026-10-16', 'cancelled');
        // Before exam 2 (10-20..11-30): 2 scheduled lessons -> C on 11-05, review on 11-19.
        $s4 = $seedSession('2026-11-05');
        $s5 = $seedSession('2026-11-19');
        // Before exam 3 (12-01..01-03): 1 scheduled lesson -> D on 12-15 (exact fit, no review).
        $s6 = $seedSession('2026-12-15');

        $created = $this->create($dir, $student, $course, $tpl, ['plan_end' => '2027-01-15'])->assertCreated();
        $plan = $created->json('data');
        $this->assertSame([
            'A 2026-09-25..2026-09-25',
            'B 2026-10-02..2026-10-02',
            'C 2026-11-05..2026-11-05',
            'D 2026-12-15..2026-12-15',
        ], $this->ranges($plan['units']));
        $this->assertSame('sessions', $plan['schedule_summary']['mode']);
        $this->assertSame(0, $plan['schedule_summary']['total_shortfall_sessions']);
        $this->assertTrue($plan['schedule_summary']['segments'][0]['review_reserved']);
        $this->assertSame('2026-10-09', $plan['schedule_summary']['segments'][0]['review_date']);
        $this->assertTrue($plan['schedule_summary']['segments'][1]['review_reserved']);
        $this->assertSame('2026-11-19', $plan['schedule_summary']['segments'][1]['review_date']);
        $this->assertFalse($plan['schedule_summary']['segments'][2]['review_reserved']);

        // Mark unit A completed (on its original date) and manually lock unit C to 2026-11-12.
        $unitA = $plan['units'][0]['id'];
        $unitC = $plan['units'][2]['id'];
        $this->as($teacher)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$unitA}", ['completed' => true])->assertOk();
        $this->as($teacher)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$unitC}", [
            'planned_start' => '2026-11-12', 'planned_end' => '2026-11-12',
        ])->assertOk();

        // Now s1 was held (attended), s2 was leave_requested, leaving only s3 (10-09) before exam 1;
        // and s4 & s5 both cancelled, leaving 0 sessions before exam 2 (manual C still untouched).
        $s1->update(['Status' => 'attended']);
        $s2->update(['Status' => 'leave_requested']);
        $s4->update(['Status' => 'cancelled']);
        $s5->update(['Status' => 'leave']);

        // Unauthorized callers cannot trigger recalculate.
        $this->as($otherDir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertForbidden();
        $this->as($otherTeacher)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertForbidden();

        // Teacher triggers recalculate: A stays 09-25 (completed), B moves to remaining lesson 10-09 (no review left),
        // C stays 11-12 (dates_manual), D stays 12-15.
        $recalc = $this->as($teacher)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertOk()->json('data');
        $this->assertSame([
            'A 2026-09-25..2026-09-25',
            'B 2026-10-09..2026-10-09',
            'C 2026-11-12..2026-11-12',
            'D 2026-12-15..2026-12-15',
        ], $this->ranges($recalc['units']));
        $this->assertFalse($recalc['schedule_summary']['segments'][0]['review_reserved']);
        $this->assertSame(0, $recalc['schedule_summary']['total_shortfall_sessions']);

        // If s3 also takes leave, B has 0 sessions before exam 1 -> honest shortfall = 1 and overflow_units = ['B'].
        $s3->update(['Status' => 'leave']);
        $short = $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertOk()->json('data');
        $this->assertSame(1, $short['schedule_summary']['total_shortfall_sessions']);
        $this->assertSame(['B'], $short['schedule_summary']['segments'][0]['overflow_units']);
        // Completed A and manual C remain completely untouched.
        $this->assertSame('2026-09-25', $short['units'][0]['planned_start']);
        $this->assertSame('2026-11-12', $short['units'][2]['planned_start']);

        // Cancelling the very last scheduled session (s6) across the entire plan MUST preserve shortfall reporting
        // instead of dropping back to total_shortfall_sessions = 0.
        $s6->update(['Status' => 'cancelled']);
        $allGone = $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertOk()->json('data');
        $this->assertSame('sessions', $allGone['schedule_summary']['mode']);
        $this->assertSame(2, $allGone['schedule_summary']['total_shortfall_sessions']);
        $this->assertSame(['B'], $allGone['schedule_summary']['segments'][0]['overflow_units']);
        $this->assertSame(['D'], $allGone['schedule_summary']['segments'][1]['overflow_units']);

        // Archived plan refuses recalculate.
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['status' => 'archived'])->assertOk();
        $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertUnprocessable();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changedOwnership')]
    public function test_recalculation_rechecks_the_student_course_and_owner_under_lock(string $change): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $other = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $teacher = $this->staff('T', $campus);
        $course = $this->course($student, $teacher['id']);
        $plan = $this->create($teacher, $student, $course, $this->template($campus))->assertCreated()->json('data');
        $next = $this->staff('T', $campus);
        $second = $this->student($campus);
        $changed = false;
        DB::connection()->beforeExecuting(
            static function (string $sql) use (&$changed, $student, $course, $change, $other, $second, $next): void {
                if ($changed || !str_contains($sql, 'Student')
                    || !(str_contains(strtolower($sql), 'for update') || str_contains(strtolower($sql), 'lock in share mode'))) return;
                $changed = true;
                match ($change) {
                    'other-campus' => Student::whereKey($student->id)->update(['CampusID' => $other]),
                    'different-student' => StudentClass::whereKey($course->ID)->update(['StudentID' => $second->id]),
                    'new-teacher' => StudentClass::whereKey($course->ID)->update(['TeacherID' => $next['id']]),
                };
            });
        $this->as($teacher)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertForbidden();
        self::assertTrue($changed);
        $this->assertDatabaseHas('student_plan_units', [
            'id' => $plan['units'][0]['id'], 'planned_start' => $plan['units'][0]['planned_start'],
        ]);
    }

    public function test_transferred_student_cannot_be_recalculated_or_edited_from_the_old_campus(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $other = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $teacher = $this->staff('T', $campus);
        $director = $this->staff('A', $campus);
        $course = $this->course($student, $teacher['id']);
        $plan = $this->create($teacher, $student, $course, $this->template($campus))->assertCreated()->json('data');
        $student->update(['CampusID' => $other]);
        $path = "/api/v1/learning-plans/{$plan['id']}";
        $u = $plan['units'][0]['id'];
        $this->as($director)->postJson("$path/recalculate")->assertForbidden();
        $this->as($director)->patchJson($path, ['title' => 'other'])->assertForbidden();
        $this->as($teacher)->patchJson("$path/units/$u", ['completed' => true])->assertForbidden();
        $this->assertDatabaseHas('student_learning_plans', ['id' => $plan['id'], 'title' => $plan['title']]);
        $this->assertDatabaseHas('student_plan_units', ['id' => $u, 'completed_at' => null]);
    }

    public function test_plan_list_has_a_fixed_query_budget_and_keeps_course_windows_separate(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $dir = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $template = $this->template($campus);
        $this->exams($campus);
        $path = "/api/v1/students/{$student->id}/learning-plans";
        $seed = function (int $i) use ($student, $teacher, $dir, $template): int {
            $course = $this->course($student, $teacher['id']);
            $row = $this->create($dir, $student, $course, $template, [
                'plan_start' => $i === 1 ? '2026-10-22' : '2026-09-01',
                'plan_end' => $i === 2 ? '2026-10-15' : '2026-12-10',
            ])->assertCreated()->json('data');
            if ($i < 5) {
                ClassSession::create([
                    'StudentClassID' => $course->ID, 'SessionDate' => '2026-10-05',
                    'StartTime' => '16:00:00', 'EndTime' => '17:00:00',
                    'Status' => $i === 3 ? 'cancelled' : 'scheduled', 'Note' => '',
                ]);
            }

            return $row['id'];
        };
        $ids = [$seed(0)];
        $this->as($dir)->getJson($path)->assertOk();
        $one = $this->assertQueryCountAtMost(25, fn () => $this->as($dir)->getJson($path)->assertOk()->assertJsonCount(1, 'data'));
        for ($i = 1; $i < 8; $i++) {
            $ids[] = $seed($i);
        }
        $eight = $this->assertQueryCountAtMost($one + 1, function () use ($path, $dir, $ids): void {
            $plans = collect($this->as($dir)->getJson($path)->assertOk()->assertJsonCount(8, 'data')->json('data'))->keyBy('id');
            $this->assertSame(1, $plans[$ids[0]]['schedule_summary']['segments'][0]['sessions_available']);
            $this->assertSame('calendar', $plans[$ids[1]]['schedule_summary']['mode']);
            $this->assertSame('2026-12-01', $plans[$ids[1]]['next_exam']['start_date']);
            $this->assertNull($plans[$ids[2]]['schedule_summary']['segments'][0]['exam_date']);
            $this->assertNull($plans[$ids[2]]['next_exam']);
            $this->assertSame('sessions', $plans[$ids[3]]['schedule_summary']['mode']);
            $this->assertSame(0, $plans[$ids[3]]['schedule_summary']['segments'][0]['sessions_available']);
            $this->assertSame('calendar', $plans[$ids[7]]['schedule_summary']['mode']);
        });
        $this->assertSame($one, $eight, 'Batch queries must be independent of plan count.');
    }

    public function test_director_never_gets_dates_from_a_reassigned_course(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $dir = $this->staff('A', $campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $plan = $this->create($dir, $student, $course, $this->template($campus))->assertCreated()->json('data');
        $other = $this->student($campus);
        StudentClass::whereKey($course->ID)->update(['StudentID' => $other->id]);
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")->assertOk()->assertJsonCount(0, 'data');
        $this->as($dir)->getJson("/api/v1/students/{$other->id}/learning-plans")->assertOk()->assertJsonCount(0, 'data');
        $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertForbidden();
    }

    public function test_only_sessions_belonging_to_the_subject_and_active_course_count_towards_review(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $student = $this->student($campus);
        $dir = $this->staff('A', $campus);
        $course = $this->course($student, $this->staff('T', $campus)['id']);
        $math = DB::table('Subject')->insertGetId(['Subject_Name' => '數學', 'School_id' => 1, 'Grade_no' => 0]);
        $english = DB::table('Subject')->insertGetId(['Subject_Name' => '英文', 'School_id' => 1, 'Grade_no' => 0]);
        $course->update(['SubjectID' => $math]);
        $this->exams($campus);
        foreach (['2026-10-01' => null, '2026-10-02' => $english, '2026-10-03' => $math] as $day => $subject) {
            ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => $day, 'SubjectID' => $subject,
                'StartTime' => '17:00:00', 'EndTime' => '18:00:00', 'Status' => 'scheduled', 'Note' => '',
            ]);
        }
        $plan = $this->create($dir, $student, $course, $this->template($campus))->assertCreated()->json('data');
        $this->assertSame(2, $plan['schedule_summary']['segments'][0]['sessions_available']);
        $this->assertFalse($plan['schedule_summary']['segments'][0]['review_reserved']);
        $this->assertSame('2026-10-03', $plan['units'][1]['planned_start']);

        $course->update(['Stop' => 1]);
        $this->as($dir)->getJson("/api/v1/students/{$student->id}/learning-plans")
            ->assertOk()->assertJsonPath('data.0.schedule_summary.segments.0.sessions_available', 0)
            ->assertJsonPath('data.0.schedule_summary.segments.0.review_reserved', false);
        $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertUnprocessable();
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}", ['plan_start' => '2026-10-01'])->assertUnprocessable();
        $unitId = $plan['units'][1]['id'];
        $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/$unitId", ['dates_manual' => false])->assertUnprocessable();
        $this->assertDatabaseHas('student_plan_units', [
            'id' => $plan['units'][1]['id'], 'planned_start' => '2026-10-03',
        ]);
    }

    public function test_recalculate_excludes_ended_scheduled_sessions_with_active_signin_while_keeping_voided_and_future_residue(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-05 20:00:00', 'Asia/Taipei'));
        try {
            $campus = (int) CampusFactory::new()->create()->id;
            $dir = $this->staff('A', $campus);
            $teacher = $this->staff('T', $campus);
            $student = $this->student($campus);
            $course = $this->course($student, $teacher['id']);
            $this->exams($campus);
            $tpl = $this->template($campus); // A, B before exam 1 (10-20)

            $mkSession = fn (string $date): ClassSession => ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => $date,
                'StartTime' => '18:00:00',
                'EndTime' => '19:00:00',
                'Status' => 'scheduled',
                'Note' => '',
            ]);
            $mkSignIn = function (ClassSession $session, string $status, bool $deducted = true, ?string $voidedAt = null) use ($course, $student, $teacher, $campus): void {
                \Illuminate\Support\Facades\DB::table('StudentSingIn')->insert([
                    'StudentClassID' => $course->ID,
                    'StudentID' => $student->id,
                    'TeacherID' => $teacher['id'],
                    'RecordedByUserID' => $teacher['id'],
                    'GradeID' => 1,
                    'SubjectID' => 1,
                    'Get1byID' => 0,
                    'Hours' => 1,
                    'Memo' => '',
                    'SignInDT' => $session->SessionDate . ' 18:00:00',
                    'SignOutDT' => $session->SessionDate . ' 19:00:00',
                    'MDT' => '2026-10-05 20:00:00',
                    'ClassSessionID' => $session->id,
                    'Status' => $status,
                    'PersonType' => 'student',
                    'CampusID' => $campus,
                    'SessionDeducted' => $deducted ? 1 : 0,
                    'VoidedAt' => $voidedAt,
                ]);
            };

            // Ended scheduled lesson with active present sign-in -> effectively attended -> MUST be excluded.
            $endedAttended = $mkSession('2026-09-25');
            $mkSignIn($endedAttended, 'present', true);

            // Ended scheduled lesson whose only sign-in was voided -> still available -> MUST be kept.
            $endedVoided = $mkSession('2026-10-02');
            $mkSignIn($endedVoided, 'present', true, '2026-10-03 10:00:00');

            // Future scheduled lesson with deducted sign-in residue -> still scheduled -> MUST be kept.
            $futureResidue = $mkSession('2026-10-12');
            $mkSignIn($futureResidue, 'present', true);

            // Future scheduled lesson with non-deducted active leave sign-in -> effectively leave -> MUST be excluded.
            $futureLeave = $mkSession('2026-10-16');
            $mkSignIn($futureLeave, 'leave', false);

            $plan = $this->create($dir, $student, $course, $tpl, ['plan_end' => '2026-10-31'])->assertCreated()->json('data');

            // Only 2026-10-02 and 2026-10-12 remain available for A & B (exact fit, no review reserved).
            $this->assertSame('A 2026-10-02..2026-10-02', $this->ranges($plan['units'])[0]);
            $this->assertSame('B 2026-10-12..2026-10-12', $this->ranges($plan['units'])[1]);
            $this->assertSame(2, $plan['schedule_summary']['segments'][0]['sessions_available']);
            $this->assertFalse($plan['schedule_summary']['segments'][0]['review_reserved']);

            // Pinning B manually to 2026-10-12 consumes that lesson, so A uses 2026-10-02 and 2026-10-12 is NOT
            // falsely advertised as a review slot.
            $unitA = $plan['units'][0]['id'];
            $unitB = $plan['units'][1]['id'];
            $manual = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$unitB}", [
                'planned_start' => '2026-10-12', 'planned_end' => '2026-10-12',
            ])->assertOk()->json('data');
            $this->assertSame(1, $manual['schedule_summary']['segments'][0]['sessions_available']);
            $this->assertFalse($manual['schedule_summary']['segments'][0]['review_reserved']);
            $this->assertNull($manual['schedule_summary']['segments'][0]['review_date']);

            // Restore B to automatic (still stored on 2026-10-12), then check A complete WITHOUT recalculating:
            // B still occupies 2026-10-12 in the persisted Gantt, so 2026-10-12 must NOT be advertised as review
            // until recalculate persists B onto 2026-10-02.
            $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$unitB}", ['dates_manual' => false])->assertOk();
            $afterComplete = $this->as($dir)->patchJson("/api/v1/learning-plans/{$plan['id']}/units/{$unitA}", ['completed' => true])->assertOk()->json('data');
            $this->assertSame('2026-10-12', $afterComplete['units'][1]['planned_start']);
            $this->assertFalse($afterComplete['schedule_summary']['segments'][0]['review_reserved']);
            $this->assertNull($afterComplete['schedule_summary']['segments'][0]['review_date']);

            $afterRecalc = $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertOk()->json('data');
            $this->assertSame('2026-10-02', $afterRecalc['units'][1]['planned_start']);
            $this->assertTrue($afterRecalc['schedule_summary']['segments'][0]['review_reserved']);
            $this->assertSame('2026-10-12', $afterRecalc['schedule_summary']['segments'][0]['review_date']);

            // Two distinct lessons on the same date (2026-10-12) for 1 unfinished automatic unit (B):
            // 1st lesson teaches B on 2026-10-12, 2nd lesson on 2026-10-12 stays reserved as exam review.
            $endedVoided->update(['Status' => 'cancelled']);
            ClassSession::create([
                'StudentClassID' => $course->ID,
                'SessionDate' => '2026-10-12',
                'StartTime' => '19:30:00',
                'EndTime' => '20:30:00',
                'Status' => 'scheduled',
                'Note' => '',
            ]);
            $sameDay = $this->as($dir)->postJson("/api/v1/learning-plans/{$plan['id']}/recalculate")->assertOk()->json('data');
            $this->assertSame('2026-10-12', $sameDay['units'][1]['planned_start']);
            $this->assertSame('2026-10-12', $sameDay['units'][1]['planned_end']);
            $this->assertSame(2, $sameDay['schedule_summary']['segments'][0]['sessions_available']);
            $this->assertSame(1, $sameDay['schedule_summary']['segments'][0]['teaching_sessions']);
            $this->assertTrue($sameDay['schedule_summary']['segments'][0]['review_reserved']);
            $this->assertSame('2026-10-12', $sameDay['schedule_summary']['segments'][0]['review_date']);
        } finally {
            Carbon::setTestNow();
        }
    }
}
