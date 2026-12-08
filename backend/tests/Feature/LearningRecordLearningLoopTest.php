<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\ParentSession;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * TrueFit V1 (#4970): the 學習評量表 carries 卡在哪裡 / 這次怎麼補強 / 下次要驗收什麼 and the result of the
 * previous lesson's check. Staff read and write them; parents never see them.
 */
class LearningRecordLearningLoopTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_saves_and_reads_the_loop_fields(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $earlier = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '整數加減']);
        $record = $this->record($course, $teacher, '2026-10-08', ['Progress' => '一元一次方程式']);

        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", [
            'Progress' => '一元一次方程式',
            'StuckPoints' => '移項變號',
            'Remedy' => '用天平圖解釋',
            'NextCheck' => '獨立解 3 題移項',
            'CheckResult' => 'hinted',
            'check_of_record_id' => $earlier->id,
            'check_text' => '整數加減',
        ])->assertOk()
            ->assertJsonPath('StuckPoints', '移項變號')
            ->assertJsonPath('Remedy', '用天平圖解釋')
            ->assertJsonPath('NextCheck', '獨立解 3 題移項')
            ->assertJsonPath('CheckResult', 'hinted');

        $fresh = LearningRecord::findOrFail($record->id);
        $this->assertSame('移項變號', $fresh->StuckPoints);
        $this->assertSame('hinted', $fresh->CheckResult);
        $this->assertSame((int) $earlier->id, (int) $fresh->CheckOfRecordID);

        $items = $this->withAuth($director)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items');
        $evaluation = collect($items)->firstWhere('id', $record->id);
        $this->assertSame((int) $course->ID, $evaluation['course_id']);
        $this->assertSame('獨立解 3 題移項', $evaluation['next_check']);
        $this->assertSame('用天平圖解釋', $evaluation['remedy']);
        $this->assertSame('hinted', $evaluation['check_result']);
        $this->assertSame((int) $earlier->id, $evaluation['check_of_record_id']);

        // Clearing the result clears the link.
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", ['Progress' => '一元一次方程式', 'CheckResult' => null])->assertOk();
        $this->assertNull(LearningRecord::findOrFail($record->id)->CheckOfRecordID);
    }

    public function test_a_result_must_name_an_earlier_visible_record_of_the_same_course(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $otherCourse = $this->course($student, $teacher, $campus);
        $record = $this->record($course, $teacher, '2026-10-08', ['Progress' => 'p']);
        $cases = [
            'other course' => $this->record($otherCourse, $teacher, '2026-10-01', ['NextCheck' => '別門課'])->id,
            'later lesson' => $this->record($course, $teacher, '2026-10-15', ['NextCheck' => '之後'])->id,
            'same day, later start' => $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '晚上'], '18:00')->id,
            'voided' => $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '作廢', 'VoidedAt' => now()])->id,
            'itself' => $record->id,
            'missing' => null,
        ];
        foreach ($cases as $label => $id) {
            $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $id])
                ->assertStatus(422, $label)->assertJsonValidationErrors('check_of_record_id');
        }
        $fresh = LearningRecord::findOrFail($record->id);
        $this->assertNull($fresh->CheckResult);
        $this->assertNull($fresh->CheckOfRecordID);

        // Same day, earlier start time is a valid previous lesson.
        $morning = $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '早上'], '09:00');
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $morning->id, 'check_text' => '早上'])->assertOk();
    }

    public function test_teacher_grades_their_older_check_across_a_substitute_lesson_and_the_profile_keeps_that_pairing(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $teacherToken = $this->tokenFor($teacher);
        $substitute = $this->staff('T', $campus)['user'];
        $own = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '移項三題']);
        $subbed = $this->record($course, $substitute, '2026-10-08', ['NextCheck' => '代課的驗收']);
        $this->substitute($course, $student, $teacher, $substitute, $campus, '2026-10-08');
        $editing = $this->record($course, $teacher, '2026-10-15', ['Status' => 'pending', 'Progress' => 'p']);

        // The teacher cannot see the substituted lesson, so the editor offers their own older check.
        $this->withAuth($teacherToken)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15&exclude_id={$editing->id}")
            ->assertOk()->assertJsonPath('previous_check.id', (int) $own->id);
        $this->withAuth($teacherToken)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $subbed->id])
            ->assertStatus(422);
        $this->withAuth($teacherToken)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $own->id, 'check_text' => '移項三題'])
            ->assertOk()->assertJsonPath('CheckOfRecordID', (int) $own->id);

        // The director sees the substituted lesson too, yet the saved result still grades the older check.
        $this->withAuth($director)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15&exclude_id={$editing->id}")
            ->assertOk()->assertJsonPath('previous_check.id', (int) $own->id);
        $items = $this->withAuth($director)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items');
        $this->assertSame((int) $own->id, collect($items)->firstWhere('id', $editing->id)['check_of_record_id']);

        // The director re-grades against the substitute lesson: the regular teacher may not read that lesson's copied notes.
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'hinted', 'check_of_record_id' => $subbed->id, 'check_text' => '代課的驗收'])->assertOk();
        $mine = collect($this->withAuth($teacherToken)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'))->firstWhere('id', $editing->id);
        $this->assertNull($mine['check_of_record_id']);
        $this->assertNull($mine['checked_text']);
        $this->assertNull($mine['checked_remedy']);
    }

    public function test_invalid_check_result_is_rejected(): void
    {
        [, $director, $teacher, , $course] = $this->setUpCourse();
        $record = $this->record($course, $teacher, '2026-10-08');

        $this->withAuth($director)->putJson("/api/v1/learning-records/{$record->id}", ['CheckResult' => 'maybe'])
            ->assertStatus(422)->assertJsonValidationErrors('CheckResult');
        $this->assertNull(LearningRecord::findOrFail($record->id)->CheckResult);
    }

    public function test_previous_check_is_the_latest_earlier_unvoided_record_of_the_same_course(): void
    {
        [$campus, $director, $teacher, $student, $course] = $this->setUpCourse();
        $otherCourse = $this->course($student, $teacher, $campus);

        $older = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '較早的驗收']);
        $previous = $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '移項三題', 'Status' => 'pending']);
        $this->record($course, $teacher, '2026-10-12', ['NextCheck' => '已作廢', 'VoidedAt' => now()]);
        $this->record($otherCourse, $teacher, '2026-10-13', ['NextCheck' => '別門課']);
        $editing = $this->record($course, $teacher, '2026-10-15');
        $this->record($course, $teacher, '2026-10-22', ['NextCheck' => '之後的課']);

        $res = $this->withAuth($director)->getJson(
            "/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15&exclude_id={$editing->id}"
        )->assertOk();

        $res->assertJsonPath('previous_check.id', (int) $previous->id);
        $res->assertJsonPath('previous_check.session_date', '2026-10-08');
        $res->assertJsonPath('previous_check.next_check', '移項三題');
        // The approved summary keeps its own rule (approved only): the pending 10/08 lesson is not it.
        $res->assertJsonPath('summary.id', (int) $older->id);
    }

    public function test_teacher_without_the_students_campus_reads_no_previous_check_but_keeps_the_summary(): void
    {
        [$campus, , , $student] = $this->setUpCourse();
        $otherCampus = (int) CampusFactory::new()->create()->id;
        $moved = $this->staff('T', $otherCampus); // the course teacher on a partner teaching campus
        $course = $this->course($student, $moved['user'], $campus);
        $prior = $this->record($course, $moved['user'], '2026-10-01', ['NextCheck' => '移項三題']);

        // The loop note stays inside the student's campus; the pre-#6094 上一堂摘要 still shows (gate note on #6094).
        $this->withAuth($moved['token'])->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15")
            ->assertOk()->assertJsonPath('previous_check', null)->assertJsonPath('summary.id', $prior->id);
    }

    public function test_teacher_without_the_students_campus_neither_lists_nor_writes_loop_notes(): void
    {
        [$campus, , , $student] = $this->setUpCourse();
        $moved = $this->staff('T', (int) CampusFactory::new()->create()->id);
        $course = $this->course($student, $moved['user'], $campus);
        $listed = $this->record($course, $moved['user'], '2026-10-01', ['Progress' => 'p', 'StuckPoints' => '私下筆記', 'NextCheck' => '移項三題']);

        $row = collect($this->withAuth($moved['token'])->getJson('/api/v1/learning-records')->assertOk()->json('data'))->firstWhere('id', $listed->id);
        $this->assertNotNull($row, 'the owned lesson is still listed');
        $this->assertArrayNotHasKey('StuckPoints', $row);
        $this->assertArrayNotHasKey('NextCheck', $row);

        $session = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-10-08', 'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'completed', 'Note' => '']);
        $this->withAuth($moved['token'])->postJson('/api/v1/learning-records', [
            'StudentID' => $student->id, 'TeacherID' => $moved['user']->id, 'ClassSessionID' => $session->id, 'Progress' => 'p', 'StuckPoints' => '寫不進去',
        ])->assertForbidden();
        $this->assertFalse(LearningRecord::where('ClassSessionID', $session->id)->exists());
    }

    public function test_the_editor_offers_an_earlier_same_day_lesson(): void
    {
        [, $director, $teacher, , $course] = $this->setUpCourse();
        $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '前一天']);
        $morning = $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '早上的驗收'], '09:00');
        $afternoon = $this->record($course, $teacher, '2026-10-08', ['Progress' => 'p'], '16:00');

        $this->withAuth($director)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-08&start_time=16:00&exclude_id={$afternoon->id}")
            ->assertOk()->assertJsonPath('previous_check.id', (int) $morning->id);
    }

    public function test_the_profile_drops_a_result_whose_graded_lesson_was_cancelled_or_voided(): void
    {
        [, $director, $teacher, $student, $course] = $this->setUpCourse();
        $older = $this->record($course, $teacher, '2026-09-24', ['NextCheck' => '更早的驗收']);
        $source = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '移項三題', 'Progress' => 'p']);
        $grading = $this->record($course, $teacher, '2026-10-08', ['Progress' => 'p']);
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$grading->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $source->id, 'check_text' => '移項三題'])->assertOk();
        $item = fn () => collect($this->withAuth($director)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'))->firstWhere('id', $grading->id);
        $this->assertSame('移項三題', $item()['checked_text']);

        ClassSession::whereKey($source->ClassSessionID)->update(['Status' => 'cancelled']);
        $this->assertNull($item()['checked_text']);
        ClassSession::whereKey($source->ClassSessionID)->update(['Status' => 'completed']);
        LearningRecord::whereKey($source->id)->update(['VoidedAt' => now()]);
        $this->assertNull($item()['checked_text']);
        // The editor is offered a live previous check again, so staff can grade anew (the stale link no longer shows).
        $this->withAuth($director)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-08&start_time=16:00&exclude_id={$grading->id}")
            ->assertOk()->assertJsonPath('previous_check.id', (int) $older->id)->assertJsonPath('previous_check.next_check', '更早的驗收');
    }

    public function test_a_teacher_not_teaching_the_lesson_cannot_create_its_loop_notes(): void
    {
        [$campus, , $teacher, $student, $course] = $this->setUpCourse();
        $other = $this->staff('T', $campus);
        $session = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-10-08', 'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'completed', 'Note' => '']);
        $this->withAuth($other['token'])->postJson('/api/v1/learning-records', [
            'StudentID' => $student->id, 'TeacherID' => $other['user']->id, 'ClassSessionID' => $session->id, 'Progress' => 'p', 'NextCheck' => '不是我的課',
        ])->assertForbidden();
        $this->assertFalse(LearningRecord::where('ClassSessionID', $session->id)->exists());
    }

    public function test_a_teacher_outside_the_campus_does_not_wipe_loop_notes_when_a_voided_record_comes_back(): void
    {
        [, , $teacher, $student, $course] = $this->setUpCourse();
        $session = ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => '2026-10-08', 'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'attended', 'Note' => 'leave']);
        $voided = LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'TeacherID' => $teacher->id, 'Content' => '舊', 'Status' => 'pending',
            'SessionDate' => '2026-10-08', 'StartTime' => '16:00', 'EndTime' => '17:00', 'VoidedAt' => now()->subDay(), 'VoidReason' => '一般請假',
            'StuckPoints' => '移項變號', 'NextCheck' => '保留的驗收', 'CheckResult' => 'hinted',
        ]);
        UserCampus::where('UserID', $teacher->id)->delete();

        $this->withAuth($this->tokenFor($teacher))->postJson('/api/v1/learning-records', [
            'StudentID' => $student->id, 'TeacherID' => $teacher->id, 'ClassSessionID' => $session->id, 'Progress' => 'p',
        ]);
        $voided->refresh();
        $this->assertSame('保留的驗收', $voided->NextCheck);
        $this->assertSame('移項變號', $voided->StuckPoints);
        $this->assertSame('hinted', $voided->CheckResult);
    }

    public function test_a_cancelled_lesson_sets_no_check(): void
    {
        [, $director, $teacher, , $course] = $this->setUpCourse();
        $kept = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '移項三題']);
        $cancelled = $this->record($course, $teacher, '2026-10-08', ['NextCheck' => '取消那堂']);
        ClassSession::whereKey($cancelled->ClassSessionID)->update(['Status' => 'cancelled']);
        $editing = $this->record($course, $teacher, '2026-10-15', ['Progress' => 'p']);

        $this->withAuth($director)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-15&exclude_id={$editing->id}")
            ->assertOk()->assertJsonPath('previous_check.id', (int) $kept->id);
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $cancelled->id])
            ->assertStatus(422)->assertJsonValidationErrors('check_of_record_id');
    }

    public function test_a_rejected_link_on_store_keeps_no_new_lesson(): void
    {
        [, $director, $teacher, $student, $course] = $this->setUpCourse();
        $later = $this->record($course, $teacher, '2026-10-25', ['NextCheck' => '之後']);

        $this->withAuth($director)->postJson('/api/v1/learning-records', [
            'StudentID' => $student->id, 'TeacherID' => $teacher->id, 'SessionDate' => '2026-10-20', 'StartTime' => '16:00', 'EndTime' => '17:00',
            'Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $later->id,
        ])->assertStatus(422)->assertJsonValidationErrors('check_of_record_id');

        $this->assertFalse(ClassSession::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-10-20')->exists(), 'the session store() made is rolled back');
        $this->assertFalse(LearningRecord::where('StudentClassID', $course->ID)->whereDate('SessionDate', '2026-10-20')->exists());
    }

    public function test_the_result_keeps_the_check_it_graded_when_the_earlier_record_is_edited(): void
    {
        [, $director, $teacher, $student, $course] = $this->setUpCourse();
        $earlier = $this->record($course, $teacher, '2026-10-01', ['NextCheck' => '移項三題', 'Remedy' => '天平圖', 'Progress' => 'p']);
        $editing = $this->record($course, $teacher, '2026-10-08', ['Progress' => 'p']);
        // The teacher graded what the form showed: a stale text asks for a fresh grade.
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $earlier->id, 'check_text' => '舊的驗收'])
            ->assertStatus(422)->assertJsonValidationErrors('check_text');
        $saved = $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $earlier->id, 'check_text' => '移項三題'])
            ->assertOk()->json();
        $this->assertArrayNotHasKey('CheckedText', $saved); // copies are never in list/save responses
        $this->assertSame('天平圖', LearningRecord::findOrFail($editing->id)->CheckedRemedy);

        $this->withAuth($director)->putJson("/api/v1/learning-records/{$earlier->id}", ['Progress' => 'p', 'NextCheck' => '去括號', 'Remedy' => '改過'])->assertOk();
        // Re-saving the same grade keeps what it graded.
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'independent', 'check_of_record_id' => $earlier->id])
            ->assertOk();
        $this->assertSame('移項三題', LearningRecord::findOrFail($editing->id)->CheckedText);
        // A second editor who saw the new text cannot pin it onto the first editor's saved copy.
        $this->withAuth($director)->putJson("/api/v1/learning-records/{$editing->id}", ['Progress' => 'p', 'CheckResult' => 'not_yet', 'check_of_record_id' => $earlier->id, 'check_text' => '去括號'])
            ->assertStatus(422)->assertJsonValidationErrors('check_text');

        $item = collect($this->withAuth($director)->getJson("/api/v1/students/{$student->id}/learning-timeline")->assertOk()->json('items'))->firstWhere('id', $editing->id);
        $this->assertSame('移項三題', $item['checked_text']);
        $this->assertSame('天平圖', $item['checked_remedy']);
        $this->withAuth($director)->getJson("/api/v1/learning-records/latest-approved-summary?student_class_id={$course->ID}&session_date=2026-10-08&exclude_id={$editing->id}")
            ->assertOk()->assertJsonPath('previous_check.next_check', '移項三題');
    }

    public function test_parent_dashboard_never_shows_the_loop_fields(): void
    {
        [, , $teacher, $student, $course] = $this->setUpCourse();
        $this->record($course, $teacher, '2026-10-08', [
            'Status' => 'approved', 'Progress' => '一元一次方程式', 'StuckPoints' => '移項變號',
            'Remedy' => '天平圖', 'NextCheck' => '移項三題', 'CheckResult' => 'not_yet', 'CheckOfRecordID' => 1, 'CheckedText' => '整數', 'CheckedRemedy' => '數線',
        ]);
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => $student->id, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);

        $records = $this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $raw])->assertOk()->json('learning_records');

        $this->assertCount(1, $records);
        $this->assertSame('一元一次方程式', $records[0]['Progress']);
        foreach ([...LearningRecord::LOOP_FIELDS, ...LearningRecord::CHECK_LINK_FIELDS] as $field) {
            $this->assertArrayNotHasKey($field, $records[0], "{$field} is teacher-internal");
        }
    }

    /** @return array{0:int,1:string,2:User,3:Student,4:StudentClass} */
    private function setUpCourse(): array
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $teacher = $this->staff('T', $campus);
        $student = Student::create(['name' => '虛構學生', 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '', 'Phone' => '0911004970']);

        return [$campus, $director['token'], $teacher['user'], $student, $this->course($student, $teacher['user'], $campus)];
    }

    private function course(Student $student, User $teacher, int $campus): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $student->id, 'TeacherID' => $teacher->id, 'GradeID' => 1, 'SubjectID' => 1, 'by1' => $campus,
            'StartDate' => '2026-08-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 0, 'Paid' => 0, 'Rate' => 1000,
            'MDate' => now(), 'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'RemainingSessions' => 10,
            'UsedSessions' => 0, 'SessionDuration' => 60, 'ClassType' => 'one_on_one',
        ]);
    }

    private function record(StudentClass $course, User $teacher, string $date, array $extra = [], string $start = '16:00'): LearningRecord
    {
        $end = sprintf('%02d:00', (int) substr($start, 0, 2) + 1);
        $session = ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end,
            'Status' => 'completed', 'Note' => '',
        ]);

        return LearningRecord::create(array_merge([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'TeacherID' => $teacher->id,
            'Content' => '', 'Status' => 'approved', 'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end,
        ], $extra));
    }

    /** Same shape as ClassSessionsTeacherVisibilityAfterSubstituteTest: a rescheduled anchor plus the substitute row. */
    private function substitute(StudentClass $course, Student $student, User $teacher, User $sub, int $campus, string $date): void
    {
        $row = ['student_id' => $student->id, 'day_of_week' => (int) date('w', strtotime($date)), 'start_time' => '16:00', 'end_time' => '17:00',
            'type' => 'normal', 'deduction' => 1, 'branch_id' => $campus, 'schedule_date' => $date, 'student_course_id' => $course->ID];
        $anchor = Schedule::create($row + ['teacher_id' => $teacher->id, 'status' => 'rescheduled']);
        Schedule::create($row + ['teacher_id' => $sub->id, 'status' => 'scheduled', 'original_schedule_id' => $anchor->id]);
    }

    private function tokenFor(User $user): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function staff(string $type, int $campus): array
    {
        $user = User::create([
            'LoginName' => uniqid('loop-') . '@example.com', 'Name' => '測試員', 'PSW' => 'secret', 'type' => $type,
            'phone' => (string) random_int(900000000, 999999999), 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['token' => $token, 'user' => $user];
    }

    private function withAuth(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }
}
