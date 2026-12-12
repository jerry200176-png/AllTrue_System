<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentSignIn;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\FulltimePayrollLockStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FinanceSubjectUnitsTimelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_timeline_keeps_teacher_date_campus_subject_dimensions_and_categories(): void
    {
        $campusA = Campus::factory()->create(['name' => '日粒度甲分校']);
        $campusB = Campus::factory()->create(['name' => '日粒度乙分校']);
        $director = $this->createUser('director-timeline@example.com', 'A', [$campusA->id, $campusB->id]);
        $teacher = $this->createUser('teacher-timeline@example.com', 'T', [$campusA->id, $campusB->id]);

        $regular = $this->course($campusA->id, $teacher['user_id'], 'one_on_one', 1);
        $regularSession = $this->makeSession($regular, '2026-08-03', '16:00:00', '18:00:00', 'completed');
        LearningRecord::create([
            'StudentClassID' => $regular->ID, 'ClassSessionID' => $regularSession->id,
            'TeacherID' => $teacher['user_id'], 'Content' => '已核准正課', 'Subject' => 'Math',
            'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
            'SessionDate' => '2026-08-03', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
            'SessionDeducted' => true,
        ]);

        // No LearningRecord: the production attendance fallback must still show
        // the regular lesson on its own date and campus.
        $fallback = $this->course($campusB->id, $teacher['user_id'], 'one_on_two', 2);
        $fallbackSession = $this->makeSession($fallback, '2026-08-04', '17:00:00', '19:00:00', 'attended');
        StudentSignIn::create([
            'StudentClassID' => $fallback->ID, 'StudentID' => $fallback->StudentID,
            'TeacherID' => $teacher['user_id'], 'ClassSessionID' => $fallbackSession->id,
            'Status' => 'present', 'SignInDT' => '2026-08-04 17:00:00',
        ]);

        // Legacy completed tutoring session without a sign-in is still a valid
        // special lesson, but must not be duplicated by another source.
        $tutoring = $this->course($campusA->id, $teacher['user_id'], 'tutoring', 1);
        $this->makeSession($tutoring, '2026-08-04', '19:00:00', '21:00:00', 'completed');

        $trial = $this->course($campusB->id, $teacher['user_id'], 'trial', 2);
        $trialSession = $this->makeSession($trial, '2026-08-05', '15:00:00', '17:00:00', 'trial');
        StudentSignIn::create([
            'StudentClassID' => $trial->ID, 'StudentID' => $trial->StudentID,
            'TeacherID' => $teacher['user_id'], 'ClassSessionID' => $trialSession->id,
            'Status' => 'trial', 'SignInDT' => '2026-08-05 15:00:00',
        ]);

        $response = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-03&end=2026-08-05')
            ->assertOk();

        $entries = collect($response->json('entries'));
        $this->assertCount(4, $entries);
        $this->assertSame(['2026-08-03', '2026-08-04', '2026-08-05'], $response->json('days.*.date'));
        $this->assertSame((int) $campusA->id, $entries->firstWhere('date', '2026-08-03')['campus_id']);

        $approved = $entries->firstWhere('date', '2026-08-03');
        $this->assertEqualsWithDelta(3.0, $approved['regular_subject_count'], 0.0001);
        $this->assertSame(0.0, (float) $approved['tutoring_trial_subject_count']);
        $this->assertEqualsWithDelta(3.0, $approved['payroll_subject_count'], 0.0001);

        $fallbackRow = $entries->first(fn ($row) => $row['date'] === '2026-08-04' && $row['campus_id'] === (int) $campusB->id);
        $this->assertSame((int) $campusB->id, $fallbackRow['campus_id']);
        $this->assertEqualsWithDelta(1.5, $fallbackRow['regular_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $entries->filter(fn ($row) => $row['date'] === '2026-08-04')->sum('tutoring_trial_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(2.5, $response->json('days.1.payroll_subject_count'), 0.0001);

        $this->assertEqualsWithDelta(4.5, $response->json('totals.regular_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(2.0, $response->json('totals.tutoring_trial_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(6.5, $response->json('totals.payroll_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(0.8125, $response->json('totals.final_payroll_subject_count'), 0.0001);
        $contribution = $response->json('teacher_contributions.0');
        $this->assertSame($teacher['user_id'], $contribution['teacher_id']);
        $this->assertEqualsWithDelta(6.5, $contribution['raw_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(0.8125, $contribution['payroll_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(100.0, $contribution['campus_proportion_pct'], 0.0001);
    }

    public function test_entry_lists_every_lesson_that_adds_up_to_its_count(): void
    {
        // in-app #387/#389: two 1:3 students at the same slot gave 2.0 with no way to see why.
        $campus = Campus::factory()->create(['name' => '堂明細分校']);
        $director = $this->createUser('director-timeline-lessons@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-timeline-lessons@example.com', 'T', [$campus->id]);
        foreach (['甲生', '乙生'] as $name) {
            $course = $this->course($campus->id, $teacher['user_id'], 'one_on_three', 1);
            $course->student->update(['name' => $name]);
            $session = $this->makeSession($course, '2026-09-18', '18:00:00', '20:00:00', 'completed');
            LearningRecord::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $teacher['user_id'], 'Content' => '堂明細', 'Subject' => 'Chinese',
                'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                'SessionDate' => '2026-09-18', 'StartTime' => '18:00:00', 'EndTime' => '20:00:00',
                'SessionDeducted' => true,
            ]);
        }

        $entries = collect($this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-09-18&end=2026-09-18')
            ->assertOk()->json('entries'));

        $this->assertCount(1, $entries);
        $entry = $entries->first();
        $this->assertSame(2, $entry['session_count']);
        $this->assertEqualsWithDelta(2.0, $entry['payroll_subject_count'], 0.0001);
        $this->assertEqualsCanonicalizing(['甲生', '乙生'], array_column($entry['lessons'], 'student_name'));
        $this->assertSame(['18:00', '18:00'], array_column($entry['lessons'], 'start_time'));
        // Same-family guard: the lines always add up to the shown number.
        $this->assertEqualsWithDelta($entry['payroll_subject_count'], array_sum(array_column($entry['lessons'], 'weighted')), 0.0001);
    }

    public function test_timeline_reports_each_teachers_raw_campus_contribution_once(): void
    {
        $campus = Campus::factory()->create(['name' => '老師貢獻分校']);
        $director = $this->createUser('director-timeline-contribution@example.com', 'A', [$campus->id]);
        $teacherA = $this->createUser('teacher-timeline-contribution-a@example.com', 'T', [$campus->id]);
        $teacherB = $this->createUser('teacher-timeline-contribution-b@example.com', 'T', [$campus->id]);

        // 9 x 3h x 1.5 = 40.5; 2 x 2h x 1.5 = 6. The final /8 belongs
        // only to each completed aggregate, never to an intermediate row.
        foreach (range(1, 9) as $day) {
            $course = $this->course($campus->id, $teacherA['user_id'], 'one_on_one', 1);
            $course->update(['SessionDuration' => 180]);
            $session = $this->makeSession($course, sprintf('2026-08-%02d', $day), '16:00:00', '19:00:00', 'completed');
            LearningRecord::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $teacherA['user_id'], 'Content' => '老師貢獻正課', 'Subject' => 'Math',
                'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                'SessionDate' => sprintf('2026-08-%02d', $day), 'StartTime' => '16:00:00', 'EndTime' => '19:00:00',
                'SessionDeducted' => true,
            ]);
        }
        foreach ([20, 21] as $day) {
            $course = $this->course($campus->id, $teacherB['user_id'], 'one_on_one', 1);
            $session = $this->makeSession($course, sprintf('2026-08-%02d', $day), '16:00:00', '18:00:00', 'completed');
            LearningRecord::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $teacherB['user_id'], 'Content' => '老師貢獻正課', 'Subject' => 'Math',
                'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                'SessionDate' => sprintf('2026-08-%02d', $day), 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
                'SessionDeducted' => true,
            ]);
        }

        $contributions = collect($this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-01&end=2026-08-31&branch_id=' . $campus->id)
            ->assertOk()
            ->json('teacher_contributions'))
            ->keyBy('teacher_id');

        $this->assertEqualsWithDelta(46.5, $contributions->sum('raw_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(40.5, $contributions[$teacherA['user_id']]['raw_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(5.0625, $contributions[$teacherA['user_id']]['payroll_subject_count'], 0.0001);
        $this->assertEqualsWithDelta((40.5 / 46.5) * 100, $contributions[$teacherA['user_id']]['campus_proportion_pct'], 0.0001);
        $this->assertEqualsWithDelta(6.0, $contributions[$teacherB['user_id']]['raw_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(0.75, $contributions[$teacherB['user_id']]['payroll_subject_count'], 0.0001);
    }

    public function test_timeline_deduplicates_approved_record_and_attendance_for_one_session(): void
    {
        $campus = Campus::factory()->create(['name' => '日粒度去重分校']);
        $director = $this->createUser('director-timeline-dedupe@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-timeline-dedupe@example.com', 'T', [$campus->id]);
        $course = $this->course($campus->id, $teacher['user_id'], 'one_on_one', 1);
        $session = $this->makeSession($course, '2026-08-06', '16:00:00', '18:00:00', 'completed');
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $teacher['user_id'], 'Content' => '去重評量', 'Subject' => 'Math',
            'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
            'SessionDate' => '2026-08-06', 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
            'SessionDeducted' => true,
        ]);
        StudentSignIn::create([
            'StudentClassID' => $course->ID, 'StudentID' => $course->StudentID,
            'TeacherID' => $teacher['user_id'], 'ClassSessionID' => $session->id,
            'Status' => 'present', 'SignInDT' => '2026-08-06 16:00:00',
        ]);

        $entry = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-06&end=2026-08-06')
            ->assertOk()->json('entries.0');

        $this->assertSame(1, $entry['session_count']);
        $this->assertSame(2.0, (float) $entry['regular_hours']);
        $this->assertEqualsWithDelta(3.0, $entry['payroll_subject_count'], 0.0001);
    }

    public function test_timeline_keeps_raw_counts_through_range_without_per_entry_rounding_loss(): void
    {
        $campus = Campus::factory()->create(['name' => '原始科目數分校']);
        $director = $this->createUser('director-timeline-raw@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-timeline-raw@example.com', 'T', [$campus->id]);

        foreach (['2026-08-10', '2026-08-11'] as $date) {
            $course = $this->course($campus->id, $teacher['user_id'], 'one_on_two', 1);
            $course->update(['SessionDuration' => 100]);
            $session = $this->makeSession($course, $date, '16:00:00', '17:40:00', 'completed');
            LearningRecord::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $teacher['user_id'], 'Content' => '原始值測試', 'Subject' => 'Math',
                'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                'SessionDate' => $date, 'StartTime' => '16:00:00', 'EndTime' => '17:40:00',
                'SessionDeducted' => true,
            ]);
        }

        $response = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-10&end=2026-08-11')
            ->assertOk();

        $this->assertSame([1.25, 1.25], collect($response->json('entries'))->pluck('regular_subject_count')->map(fn ($value) => (float) $value)->all());
        $this->assertSame([1.25, 1.25], collect($response->json('days'))->pluck('regular_subject_count')->map(fn ($value) => (float) $value)->all());
        $this->assertEqualsWithDelta(2.5, $response->json('totals.regular_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(2.5, $response->json('totals.payroll_subject_count'), 0.0001);
        $this->assertEqualsWithDelta(0.3125, $response->json('totals.final_payroll_subject_count'), 0.0001);
    }

    public function test_monthly_payroll_divides_the_full_raw_total_once(): void
    {
        $campus = Campus::factory()->create(['name' => '月底核薪分校']);
        $director = $this->createUser('director-monthly-raw@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-monthly-raw@example.com', 'T', [$campus->id]);

        foreach (['2026-08-10', '2026-08-11'] as $date) {
            $course = $this->course($campus->id, $teacher['user_id'], 'one_on_two', 1);
            $course->update(['SessionDuration' => 100]);
            $session = $this->makeSession($course, $date, '16:00:00', '17:40:00', 'completed');
            LearningRecord::create([
                'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
                'TeacherID' => $teacher['user_id'], 'Content' => '月底原始值測試', 'Subject' => 'Math',
                'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                'SessionDate' => $date, 'StartTime' => '16:00:00', 'EndTime' => '17:40:00',
                'SessionDeducted' => true,
            ]);
        }

        $settlement = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/teacher-eligibility?period=month&start=2026-08-01&end=2026-08-31&branch_id=' . $campus->id)
            ->assertOk()
            ->json('teachers.0.settlement');

        $this->assertEqualsWithDelta(2.5, $settlement['regular_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(0.3125, $settlement['payroll_subject_count'], 0.0001);
    }

    public function test_monthly_payroll_keeps_all_subject_buckets_raw_until_final_division(): void
    {
        $campus = Campus::factory()->create(['name' => '完整科目數分校']);
        $director = $this->createUser('director-subject-buckets@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-subject-buckets@example.com', 'T', [$campus->id]);

        $regular = $this->course($campus->id, $teacher['user_id'], 'one_on_two', 1);
        $this->sessionWithApprovedRecord($regular, $teacher['user_id'], '2026-08-10');

        $tutoring = $this->course($campus->id, $teacher['user_id'], 'tutoring', 1);
        $this->sessionWithApprovedRecord($tutoring, $teacher['user_id'], '2026-08-11');
        $tutoringSession = ClassSession::query()->where('StudentClassID', $tutoring->ID)->latest('id')->firstOrFail();
        StudentSignIn::create([
            'StudentClassID' => $tutoring->ID, 'StudentID' => $tutoring->StudentID,
            'TeacherID' => $teacher['user_id'], 'ClassSessionID' => $tutoringSession->id,
            'Status' => 'tutoring', 'SignInDT' => '2026-08-11 16:00:00',
        ]);

        $oneToThree = $this->course($campus->id, $teacher['user_id'], 'one_on_three', 1);
        $this->sessionWithApprovedRecord($oneToThree, $teacher['user_id'], '2026-08-12');
        $this->sessionWithApprovedRecord($oneToThree, $teacher['user_id'], '2026-08-13');

        $settlement = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/teacher-eligibility?period=month&start=2026-08-01&end=2026-08-31&branch_id=' . $campus->id)
            ->assertOk()
            ->json('teachers.0.settlement');

        // Same numbers as the 科目數統計 page: 一對三 lessons (2.0) are part of 正課 (1.5 + 2.0).
        $this->assertEqualsWithDelta(3.5, $settlement['regular_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(1.0, $settlement['tutoring_trial_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(0.5625, $settlement['payroll_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $settlement['one_to_three_count'], 0.0001);
        // 一對三獎金 = 一對三總計 x 100; 核薪總科目數 under 10 has no 科目數獎金.
        $this->assertEqualsWithDelta(200, $settlement['one_to_three_bonus'], 0.0001);
        $this->assertEqualsWithDelta(0, $settlement['subject_count_bonus'], 0.0001);

        $timeline = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-01&end=2026-08-31&branch_id=' . $campus->id)
            ->assertOk();
        $this->assertEqualsWithDelta($settlement['regular_subject_count'], $timeline->json('totals.regular_subject_count'), 0.0001);
        $this->assertEqualsWithDelta($settlement['payroll_subject_count'], $timeline->json('totals.final_payroll_subject_count'), 0.0001);
    }

    /** Founder 2026-11-15: three 一對三 students in the same 2 hours are one lesson for the 一對三獎金. */
    public function test_one_to_three_count_follows_clock_time_not_head_count(): void
    {
        $campus = Campus::factory()->create(['name' => '一對三同時段分校']);
        $director = $this->createUser('director-o3-slot@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-o3-slot@example.com', 'T', [$campus->id]);

        // Three students, each their own 一對三 course, all 16:00-18:00 on the same day.
        foreach (range(1, 3) as $ignored) {
            $this->sessionWithApprovedRecord($this->course($campus->id, $teacher['user_id'], 'one_on_three', 1), $teacher['user_id'], '2026-08-12');
        }
        // A fourth student on another day is a second lesson.
        $this->sessionWithApprovedRecord($this->course($campus->id, $teacher['user_id'], 'one_on_three', 1), $teacher['user_id'], '2026-08-13');

        $settlement = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/teacher-eligibility?period=month&start=2026-08-01&end=2026-08-31&branch_id=' . $campus->id)
            ->assertOk()
            ->json('teachers.0.settlement');

        // 科目數 stays per student (4 x 2h x 0.5); the 一對三 count is 2 lessons, so the bonus is 200, not 400.
        $this->assertEqualsWithDelta(4.0, $settlement['regular_subject_count'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $settlement['one_to_three_count'], 0.0001);
        $this->assertEqualsWithDelta(200, $settlement['one_to_three_bonus'], 0.0001);
    }

    public function test_locked_branch_total_also_sums_raw_subject_counts_before_dividing(): void
    {
        $runId = FulltimePayrollLockStore::lock(1, '2026-08', [
            ['teacher_id' => 101, 'settlement' => [
                'regular_subject_count' => 1.25, 'tutoring_trial_subject_count' => 0, 'payroll_subject_count' => 0.1563,
            ]],
            ['teacher_id' => 102, 'settlement' => [
                'regular_subject_count' => 1.25, 'tutoring_trial_subject_count' => 0, 'payroll_subject_count' => 0.1563,
            ]],
        ], 1, 'test-policy');

        $this->assertEqualsWithDelta(
            0.3125,
            (float) DB::table('fulltime_payroll_runs')->where('id', $runId)->value('branch_subject_total'),
            0.0001
        );
    }

    public function test_teacher_timeline_is_limited_to_self_and_authorized_campus(): void
    {
        $campus = Campus::factory()->create(['name' => '日粒度權限分校']);
        $outside = Campus::factory()->create(['name' => '日粒度未授權分校']);
        $teacherA = $this->createUser('teacher-timeline-self@example.com', 'T', [$campus->id]);
        $teacherB = $this->createUser('teacher-timeline-other@example.com', 'T', [$campus->id]);
        $courseA = $this->course($campus->id, $teacherA['user_id'], 'one_on_one', 1);
        $courseB = $this->course($campus->id, $teacherB['user_id'], 'one_on_one', 1);
        $this->sessionWithApprovedRecord($courseA, $teacherA['user_id'], '2026-08-07');
        $this->sessionWithApprovedRecord($courseB, $teacherB['user_id'], '2026-08-07');

        $response = $this->withHeaders($this->authHeaders($teacherA['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-07&end=2026-08-07')
            ->assertOk();
        $rows = $response->json('entries');
        $this->assertCount(1, $rows);
        $this->assertSame($teacherA['user_id'], $rows[0]['teacher_id']);
        $this->assertSame('teacher', $response->json('scope.role'));
        $this->assertNull($response->json('teacher_contributions.0.campus_proportion_pct'));

        $this->withHeaders($this->authHeaders($teacherA['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?branch_id=' . $outside->id . '&start=2026-08-07&end=2026-08-07')
            ->assertForbidden();
    }

    /** in-app #488: a lesson handed to a substitute counts for the substitute, never the contract teacher. */
    public function test_substituted_lesson_counts_for_the_substitute(): void
    {
        $campus = Campus::factory()->create(['name' => '代課分校']);
        $director = $this->createUser('director-488@example.com', 'A', [$campus->id]);
        $contract = $this->createUser('teacher-488-contract@example.com', 'T', [$campus->id]);
        $sub = $this->createUser('teacher-488-sub@example.com', 'T', [$campus->id]);
        $named = $this->createUser('teacher-488-named@example.com', 'T', [$campus->id]);
        $course = $this->course($campus->id, $contract['user_id'], 'one_on_one', 1);
        foreach (['2026-08-15' => null, '2026-08-22' => $contract, '2026-08-29' => $named] as $date => $recordTeacher) {
            $session = $this->makeSession($course, $date, '10:00:00', '12:00:00', 'completed');
            StudentSignIn::create(['StudentClassID' => $course->ID, 'StudentID' => $course->StudentID, 'TeacherID' => $sub['user_id'],
                'ClassSessionID' => $session->id, 'Status' => 'present', 'SignInDT' => "{$date} 10:00:00"]);
            if ($recordTeacher) { // the contract teacher's record is stale; another named teacher is kept
                LearningRecord::create(['StudentClassID' => $course->ID, 'ClassSessionID' => $session->id, 'TeacherID' => $recordTeacher['user_id'],
                    'Content' => '代課', 'Subject' => 'Math', 'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
                    'SessionDate' => $date, 'StartTime' => '10:00:00', 'EndTime' => '12:00:00', 'SessionDeducted' => true]);
            }
            $row = ['student_id' => $course->StudentID, 'day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '12:00', 'type' => 'normal',
                'deduction' => 1, 'branch_id' => $campus->id, 'schedule_date' => $date, 'student_course_id' => $course->ID];
            $original = \App\Models\Schedule::create($row + ['teacher_id' => $contract['user_id'], 'status' => 'cancelled']);
            \App\Models\Schedule::create($row + ['teacher_id' => $sub['user_id'], 'status' => 'scheduled', 'original_schedule_id' => $original->id]);
        }
        $url = '/api/v1/finance/subject-units/timeline?start=2026-08-01&end=2026-08-31';

        $all = $this->withHeaders($this->authHeaders($director['token']))->getJson($url)->assertOk()->json('entries');
        $byTeacher = [];
        foreach ($all as $entry) {
            $byTeacher[$entry['teacher_id']] = ($byTeacher[$entry['teacher_id']] ?? 0) + $entry['regular_session_count'];
        }
        $this->assertSame([$sub['user_id'] => 2, $named['user_id'] => 1], $byTeacher);
        $this->assertSame([], $this->withHeaders($this->authHeaders($contract['token']))->getJson($url)->assertOk()->json('entries'));
        $this->assertCount(2, $this->withHeaders($this->authHeaders($sub['token']))->getJson($url)->assertOk()->json('entries'));
    }

    /** #6142: substituted lessons are resolved in one lookup, not one query per lesson. */
    public function test_substituted_lessons_are_resolved_in_one_lookup(): void
    {
        $campus = Campus::factory()->create(['name' => '代課批次分校']);
        $director = $this->createUser('director-6142@example.com', 'A', [$campus->id]);
        $contract = $this->createUser('teacher-6142-contract@example.com', 'T', [$campus->id]);
        $sub = $this->createUser('teacher-6142-sub@example.com', 'T', [$campus->id]);
        $course = $this->course($campus->id, $contract['user_id'], 'one_on_one', 1);
        foreach (['2026-08-01', '2026-08-08', '2026-08-15', '2026-08-22'] as $date) {
            $session = $this->makeSession($course, $date, '10:00:00', '12:00:00', 'completed');
            StudentSignIn::create(['StudentClassID' => $course->ID, 'StudentID' => $course->StudentID, 'TeacherID' => $sub['user_id'],
                'ClassSessionID' => $session->id, 'Status' => 'present', 'SignInDT' => "{$date} 10:00:00"]);
            $row = ['student_id' => $course->StudentID, 'day_of_week' => 6, 'start_time' => '10:00', 'end_time' => '12:00', 'type' => 'normal',
                'deduction' => 1, 'branch_id' => $campus->id, 'schedule_date' => $date, 'student_course_id' => $course->ID];
            $original = \App\Models\Schedule::create($row + ['teacher_id' => $contract['user_id'], 'status' => 'cancelled']);
            \App\Models\Schedule::create($row + ['teacher_id' => $sub['user_id'], 'status' => 'scheduled', 'original_schedule_id' => $original->id]);
        }
        $lookups = 0;
        DB::listen(function ($query) use (&$lookups) {
            $sql = str_replace(['`', '"'], '', strtolower($query->sql));
            $lookups += (int) (str_contains($sql, 'from schedules') && str_contains($sql, 'original_schedule_id is not null'));
        });

        $entries = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-01&end=2026-08-31')->assertOk()->json('entries');

        $this->assertSame([$sub['user_id']], array_values(array_unique(array_column($entries, 'teacher_id'))));
        $this->assertSame(4, array_sum(array_column($entries, 'regular_session_count')));
        $this->assertLessThanOrEqual(1, $lookups);
    }

    private function createUser(string $loginName, string $type, array $campusIds): array
    {
        $user = User::create([
            'LoginName' => $loginName, 'Name' => $type === 'A' ? '測試主任' : '測試老師',
            'PSW' => 'secret', 'type' => $type, 'phone' => '0911000000',
            'MustChangePassword' => false,
        ]);
        foreach ($campusIds as $campusId) {
            UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return ['user_id' => (int) $user->id, 'token' => $token];
    }

    public function test_timeline_preserves_carbon2_whole_minute_fallback(): void
    {
        $campus = Campus::factory()->create(['name' => '分鐘相容性分校']);
        $director = $this->createUser('director-minute-compat@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-minute-compat@example.com', 'T', [$campus->id]);
        $course = $this->course($campus->id, $teacher['user_id'], 'one_on_one', 1);
        $course->update(['SessionDuration' => 0]);
        $session = $this->makeSession($course, '2026-08-10', '16:00:00', '18:00:45', 'completed');
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $teacher['user_id'], 'Content' => '分鐘相容性', 'Subject' => 'Math',
            'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
            'SessionDate' => '2026-08-10', 'StartTime' => '16:00:00', 'EndTime' => '18:00:45',
            'SessionDeducted' => true,
        ]);
        $response = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-10&end=2026-08-10')
            ->assertOk();
        $this->assertEqualsWithDelta(2.0, $response->json('entries.0.regular_hours'), 0.000001);
        $this->assertEqualsWithDelta(2.0, $response->json('totals.regular_hours'), 0.000001);
        $this->assertEqualsWithDelta(3.0, $response->json('totals.regular_subject_count'), 0.000001);
        $this->assertSame(1, $response->json('entries.0.regular_session_count'));
    }

    public function test_one_off_lesson_counts_its_own_length_and_weekly_lesson_keeps_the_contract_length(): void
    {
        // in-app #627. Course: Mondays 16:00, 120 minutes.
        $campus = Campus::factory()->create(['name' => '單次課時數分校']);
        $director = $this->createUser('director-oneoff@example.com', 'A', [$campus->id]);
        $teacher = $this->createUser('teacher-oneoff@example.com', 'T', [$campus->id]);
        $course = $this->course($campus->id, $teacher['user_id'], 'one_on_one', 1);
        $record = fn (ClassSession $session, string $date, string $start, string $end) => LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $teacher['user_id'], 'Content' => '單次課', 'Subject' => 'Math',
            'Status' => 'approved', 'ApprovedBy' => $director['user_id'], 'ApprovedAt' => now(),
            'SessionDate' => $date, 'StartTime' => $start, 'EndTime' => $end, 'SessionDeducted' => true,
        ]);

        // Weekly Monday lesson: the teacher wrote down a shorter time, pay still follows the contract (FR-005).
        $weekly = $this->makeSession($course, '2026-08-10', '16:00:00', '18:00:00', 'completed');
        $this->assertFalse((bool) $weekly->fresh()->IsContractException);
        $record($weekly, '2026-08-10', '16:00:00', '17:00:00');

        // One-off Wednesday lesson of 90 minutes: counts 1.5 hours, not the contract's 2.
        // The flag is set by the paths that add or move a single lesson; a plain create leaves it off.
        $oneOff = $this->makeSession($course, '2026-08-12', '16:00:00', '17:30:00', 'completed');
        ClassSession::where('id', $oneOff->id)->update(['IsContractException' => 1]);
        $record($oneOff, '2026-08-12', '16:00:00', '17:30:00');

        $response = $this->withHeaders($this->authHeaders($director['token']))
            ->getJson('/api/v1/finance/subject-units/timeline?start=2026-08-10&end=2026-08-12')
            ->assertOk();
        $entries = collect($response->json('entries'));
        $this->assertEqualsWithDelta(2.0, $entries->firstWhere('date', '2026-08-10')['regular_hours'], 0.000001);
        $this->assertEqualsWithDelta(1.5, $entries->firstWhere('date', '2026-08-12')['regular_hours'], 0.000001);
    }

    private function course(int $campusId, int $teacherId, string $type, int $subjectId): StudentClass
    {
        $student = Student::create([
            'name' => '日粒度學生', 'CampusID' => $campusId, 'ClassID' => 7,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        return StudentClass::create([
            'StudentID' => $student->id, 'TeacherID' => $teacherId, 'GradeID' => 7,
            'SubjectID' => $subjectId, 'ClassType' => $type, 'by1' => 1,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'RemainingSessions' => 6,
            'UsedSessions' => 2, 'Rate' => 500, 'Charge' => 4000, 'Pay' => 0, 'Paid' => 0,
            'Period' => 4, 'SessionDuration' => 120, 'TotalHours' => 16,
            'StartDate' => '2026-08-01', 'EndDate' => '2026-08-31', 'week' => 1,
            'time' => '16:00:00', 'Stop' => 0, 'MDate' => now(),
        ]);
    }

    private function makeSession(StudentClass $course, string $date, string $start, string $end, string $status): ClassSession
    {
        return ClassSession::create([
            'StudentClassID' => $course->ID, 'SessionDate' => $date,
            'StartTime' => $start, 'EndTime' => $end, 'Status' => $status, 'Note' => '',
        ]);
    }

    private function sessionWithApprovedRecord(StudentClass $course, int $teacherId, string $date): void
    {
        $session = $this->makeSession($course, $date, '16:00:00', '18:00:00', 'completed');
        LearningRecord::create([
            'StudentClassID' => $course->ID, 'ClassSessionID' => $session->id,
            'TeacherID' => $teacherId, 'Content' => '權限評量', 'Subject' => 'Math',
            'Status' => 'approved', 'ApprovedBy' => $teacherId, 'ApprovedAt' => now(),
            'SessionDate' => $date, 'StartTime' => '16:00:00', 'EndTime' => '18:00:00',
            'SessionDeducted' => true,
        ]);
    }

    private function authHeaders(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }
}
