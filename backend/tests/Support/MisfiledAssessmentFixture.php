<?php

namespace Tests\Support;

use App\Operations\PopOperationService;
use App\Operations\Strategies\MisfiledAssessmentCorrection as Correction;
use Illuminate\Support\Facades\DB;

trait MisfiledAssessmentFixture
{
    // Made-up cases only. Never install the production case file in a test environment.
    private const VERSION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const WRITTEN = '2026-04-13 16:13:00';
    private const CHANGED = '2026-04-16 08:00:00';
    private const TEXT = 'Synthetic assessment with private text';
    private const PLACEHOLDER = '（系統自動核准）';
    private const OTHER = ['Progress' => 'unit 4', 'Comment' => 'practice', 'NextHomework' => 'page 7',
        'NextWeekTestScope' => 'unit 5', 'StuckPoints' => 'one', 'Remedy' => 'two', 'NextCheck' => 'three', 'QuizScore' => '0',
        'AttachmentUrl' => '/storage/synthetic.pdf'];

    /** @return array<string,mixed> */
    private function parameters(): array
    {
        return ['campus_id' => 781, 'decision_reference' => Correction::REF, 'manifest' => [
            'course' => 81001, 'student' => 81002, 'subject' => 81003, 'used' => 2, 'nonce' => 'fixture',
            'anchor_schedule' => 86001, 'substitute_schedule' => 86002,
            'from' => ['lesson' => 82001, 'record' => 83001, 'sign_in' => 84001, 'teacher' => 85001,
                'date' => '2026-04-15', 'start' => '18:00:00', 'end' => '20:00:00', 'record_changed' => self::CHANGED],
            'to' => ['lesson' => 82002, 'record' => 83002, 'sign_in' => 84002, 'teacher' => 85002,
                'date' => '2026-04-13', 'start' => '16:00:00', 'end' => '18:00:00', 'record_changed' => self::CHANGED],
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false]]);
        $params = PopOperationService::canonicalParameters($this->parameters());
        $this->app->instance(Correction::class, new Correction(hash('sha256', json_encode($params, JSON_THROW_ON_ERROR))));
        DB::table('Student')->insert(['id' => 81002, 'name' => 'fixture', 'CampusID' => 781, 'ClassID' => 1, 'enable' => 1]);
        foreach ([85001, 85002] as $teacher) {
            DB::table('UserCampus')->insert(['UserID' => $teacher, 'CampusID' => 781, 'Approved' => 1, 'Admin' => 0]);
        }
        DB::table('StudentClass')->insert([
            'ID' => 81001, 'SubjectID' => 81003, 'TeacherID' => 85001, 'StudentID' => 81002,
            'GradeID' => 1, 'by1' => 1, 'Period' => 4, 'week' => 3, 'time' => '18:00:00',
            'SessionDuration' => 120, 'ClassType' => 'one_on_two', 'StartDate' => '2026-04-01',
            'ScheduleMode' => 'count', 'deduction_basis' => 'fixed_session', 'SessionCount' => 2,
            'UsedSessions' => 2, 'RemainingSessions' => 0, 'TotalHours' => 4, 'Rate' => 300,
            'Pay' => 1200, 'Stop' => 0, 'Charge' => 1200, 'Paid' => 1,
        ]);
        foreach (['from', 'to'] as $key) {
            $s = $params['manifest'][$key];
            $from = $key === 'from';
            $slot = ['StudentClassID' => 81001, 'SessionDate' => $s['date'], 'StartTime' => $s['start'], 'EndTime' => $s['end']];
            DB::table('ClassSession')->insert($slot + ['id' => $s['lesson'], 'Status' => 'attended', 'IsContractException' => 1]);
            $mark = ['StudentClassID' => 81001, 'StudentID' => 81002, 'GradeID' => 1, 'SubjectID' => 81003,
                'CampusID' => 781, 'ClassSessionID' => $s['lesson'], 'SessionDeducted' => 1, 'Status' => 'present'];
            DB::table('StudentSingIn')->insert($mark + ['id' => $s['sign_in'], 'TeacherID' => 85001, 'RecordedByUserID' => 2,
                'SignInDT' => $s['date'].' '.$s['start'], 'SignOutDT' => $s['date'].' '.$s['end']]);
            $filled = ['Content' => self::TEXT, 'Status' => 'pending', 'created_at' => self::WRITTEN] + self::OTHER;
            $empty = ['Content' => self::PLACEHOLDER, 'Status' => 'approved', 'CreatedByUserID' => 2, 'ApprovedBy' => 2,
                'ApprovedAt' => self::CHANGED, 'created_at' => self::CHANGED];
            DB::table('LearningRecord')->insert($slot + ['id' => $s['record'], 'ClassSessionID' => $s['lesson'],
                'StudentID' => 0, 'TeacherID' => 85002, 'Subject' => 'Science', 'SessionDeducted' => (int) !$from,
                'ExcludeFromSubjectCount' => 0, 'updated_at' => self::CHANGED] + ($from ? $filled : $empty));
            foreach ($from ? ['deduct', 'reverse', 'deduct'] : ['deduct'] as $event) {
                DB::table('session_deduction_ledger')->insert(['student_class_id' => 81001, 'class_session_id' => $s['lesson'],
                    'event_type' => $event, 'source' => $event === 'reverse' ? 'status_adjust' : 'attendance']);
            }
        }
        foreach ([86001, 86002] as $id) {
            DB::table('schedules')->insert(['id' => $id, 'student_id' => 81002, 'teacher_id' => $id === 86001 ? 85001 : 85002,
                'student_course_id' => 81001, 'branch_id' => 781, 'day_of_week' => 1, 'schedule_date' => '2026-04-13',
                'start_time' => '16:00', 'end_time' => '18:00', 'duration_hours' => 2, 'type' => 'normal',
                'status' => $id === 86001 ? 'rescheduled' : 'scheduled', 'deduction' => (int) ($id === 86002),
                'original_schedule_id' => $id === 86001 ? null : 86001]);
        }
    }

    private function unchanged(bool $includeAssessments = true): string
    {
        $tables = ['StudentClass', 'ClassSession', 'StudentSingIn', 'schedules', 'session_deduction_ledger',
            'payroll_runs', 'payroll_run_lines', 'User', 'TeacherSingIn'];
        if ($includeAssessments) {
            $tables = [...$tables, 'LearningRecord', 'learning_record_author_snapshots', 'learning_record_teacher_changes'];
        }

        return hash('sha256', serialize(array_map(fn ($table) => DB::table($table)->orderBy('id')->get()->all(), $tables)));
    }

    /** @return array{0:string,1:string} */
    private function approved(): array
    {
        $pop = app(PopOperationService::class);
        $id = $pop->createDraft(Correction::REF, $this->parameters(), 'synthetic-case-01', 'user:1', 'director', [781], 1)['id'];
        $dry = $pop->runDryRun($id, 'user:1', 1, 'director', [781]);
        self::assertTrue($dry['ok'], implode(',', $dry['plan']['errors']));
        self::assertStringNotContainsString(self::TEXT, json_encode($dry, JSON_THROW_ON_ERROR));
        $first = $pop->approve($id, 'founder-go-test-only', 'user:2', 'director', self::VERSION, 2, [781]);
        self::assertFalse($first['ready']);
        $next = $pop->approve($id, 'founder-go-test-only', 'user:3', 'super_admin', self::VERSION, 3, [781]);
        self::assertTrue($next['ready']);

        return [$id, $next['token']];
    }
}
