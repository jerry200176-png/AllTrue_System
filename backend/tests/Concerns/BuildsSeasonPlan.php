<?php

namespace Tests\Concerns;

use App\Models\AuthToken;
use App\Models\ExamRound;
use App\Models\ExamRoundSubject;
use App\Models\ExamScore;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentLearningPlan;
use App\Models\StudentPlanUnit;
use App\Models\Subject;
use App\Models\User;
use Database\Factories\CampusFactory;
use Database\Factories\UserCampusFactory;
use Database\Factories\UserFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Made-up data for the 寒假加課 tests (no real person, no real campus). "Now" is 2027-01-05 10:00 in Taipei. */
trait BuildsSeasonPlan
{
    private string $nextName = 'AAA';
    protected int $campus;
    protected User $director;
    protected User $teacher;

    protected function bootSeasonPlan(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'Asia/Taipei'));
        $this->campus = $this->makeCampus();
        config(['season_plan.campus_ids' => (string) $this->campus, 'season_plan.holdout_percent' => 0]);
        $this->director = $this->makeStaff('D', $this->campus);
        $this->teacher = $this->makeStaff('T', $this->campus);
    }

    /** Unique, and without digits: some tests look for scores in the text. */
    private function madeUpName(string $prefix): string
    {
        return $prefix . $this->nextName++;
    }

    protected function makeCampus(): int
    {
        return (int) CampusFactory::new()->create()->id;
    }

    protected function makeStaff(string $type, ?int $campus): User
    {
        $user = UserFactory::new()->create(['type' => $type, 'Name' => $this->madeUpName('範例老師')]);
        if ($campus !== null) {
            UserCampusFactory::new()->create(['UserID' => $user->id, 'CampusID' => $campus, 'Admin' => $type === 'D' ? 1 : 0]);
        }

        return $user;
    }

    protected function as(User $user): static
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    protected function makeStudent(int $grade = 7, ?int $campus = null): Student
    {
        return Student::factory()->create(['CampusID' => $campus ?? $this->campus, 'ClassID' => $grade, 'name' => $this->madeUpName('範例學生')]);
    }

    /** A running course; by default it had a lesson last week, so the student is active. */
    protected function makeCourse(Student $student, array $with = [], string $subject = '數學', bool $active = true): StudentClass
    {
        $course = new StudentClass();
        $course->forceFill($with + [
            'StudentID' => $student->id, 'TeacherID' => $this->teacher->id, 'GradeID' => 1,
            'SubjectID' => Subject::firstOrCreate(['Subject_Name' => $subject], ['School_id' => 1, 'Grade_no' => 1, 'CampusID' => $student->CampusID])->id,
            'by1' => 1, 'StartDate' => '2026-09-01', 'TotalHours' => 20, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Rate' => 0,
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 20, 'RemainingSessions' => 10, 'UsedSessions' => 0,
            'SessionDuration' => 90, 'ClassType' => 'one_on_one',
        ])->save();
        if ($active) {
            $this->makeLesson($course, '2026-12-29', '18:00', '19:30', 'attended');
        }

        return $course->fresh();
    }

    protected function makeLesson(StudentClass $course, string $date, string $start, string $end, string $status = 'scheduled'): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => $start . ':00', 'EndTime' => $end . ':00',
            'Status' => $status, 'Note' => '',
        ]);
    }

    protected function makeRecord(StudentClass $course, string $date, array $with): int
    {
        return (int) DB::table('LearningRecord')->insertGetId($with + [
            'StudentClassID' => $course->ID, 'ClassSessionID' => $this->makeLesson($course, $date, '18:00', '19:30', 'attended'),
            'TeacherID' => $course->TeacherID, 'Content' => '範例', 'Status' => 'approved', 'SessionDate' => $date,
        ]);
    }

    protected function makeStuckCourse(int $grade = 7, array $with = [], string $subject = '數學'): StudentClass
    {
        $course = $this->makeCourse($this->makeStudent($grade), $with, $subject);
        $this->makeRecord($course, '2026-12-22', ['StuckPoints' => '通分時分母直接相加']);

        return $course;
    }

    protected function makeUnit(StudentClass $course, string $title, string $plannedEnd, array $with = []): void
    {
        $plan = StudentLearningPlan::firstOrCreate(['student_class_id' => $course->ID], [
            'campus_id' => $this->campus, 'student_id' => $course->StudentID, 'title' => '範例計畫', 'status' => 'active',
            'plan_start' => '2026-09-01', 'plan_end' => '2027-01-31',
        ]);
        StudentPlanUnit::create($with + ['plan_id' => $plan->id, 'title' => $title, 'planned_start' => '2026-11-01', 'planned_end' => $plannedEnd]);
    }

    protected function makeScore(StudentClass $course, string $title, string $date, float $score, array $with = [], string $subject = '數學'): void
    {
        $round = ExamRound::create(['campus_id' => $this->campus, 'title' => $title, 'status' => 'closed', 'exam_date' => $date, 'grade_ids' => [7]]);
        $part = ExamRoundSubject::create(['exam_round_id' => $round->id, 'name' => $subject, 'max_score' => 100]);
        ExamScore::create($with + ['exam_round_id' => $round->id, 'exam_round_subject_id' => $part->id, 'student_id' => $course->StudentID, 'score' => $score]);
    }

    protected function plan(?User $user = null, ?int $branch = null)
    {
        return $this->as($user ?? $this->director)->getJson('/api/v1/season-plan?branch_id=' . ($branch ?? $this->campus));
    }
}
