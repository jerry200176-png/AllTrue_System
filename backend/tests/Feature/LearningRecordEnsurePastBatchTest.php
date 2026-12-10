<?php

namespace Tests\Feature;

use App\Http\Controllers\LearningRecordController;
use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\LearningRecord;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #5061 (Sentry PHP-LARAVEL-4J): ensure-past re-synced each existing record with one substitute lookup per record.
 * It now resolves them once per request; every record ends up exactly as the per-record path leaves it.
 */
class LearningRecordEnsurePastBatchTest extends TestCase
{
    use RefreshDatabase;

    public static function occurrenceFlag(): array
    {
        return ['legacy (flag off)' => [false], 'occurrence v2 (flag on)' => [true]];
    }

    #[DataProvider('occurrenceFlag')]
    public function test_ensure_past_substitute_lookups_do_not_grow_and_match_the_per_record_path(bool $flagOn): void
    {
        Carbon::setTestNow('2026-04-20 12:00:00');
        config(['feature_flags.values' => ['FEATURE_SCHEDULE_OCCURRENCE_V2' => false, 'FEATURE_SCHEDULE_OCCURRENCE_V2_CAMPUS_1' => $flagOn]]);
        try {
            $director = $this->user('D', 1);
            $token = bin2hex(random_bytes(16));
            AuthToken::create(['user_id' => $director, 'token' => $token, 'expires_at' => now()->addDay()]);

            $small = $this->ensurePast($token, 3);
            $large = $this->ensurePast($token, 9);

            $this->assertSame($small['lookups'], $large['lookups'], 'schedules queries must not grow with the records');
            foreach ([$small, $large] as $run) {
                $this->assertSame($run['per_record'], $run['batched'], 'each record matches the per-record path');
                $this->assertSame($run['sub_id'], $run['batched'][$run['record_ids'][0]], 'the substituted session follows the substitute');
                $this->assertSame($run['author_id'], $run['batched'][$run['record_ids'][1]], 'a taught session keeps its author');
                $this->assertSame($run['teacher_id'], $run['batched'][$run['record_ids'][2]], 'a stale placeholder follows the contract teacher');
            }
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * One course with $count past sessions, each with a pending record. Session 0 has a substitute, session 1 is attended
     * and its record names another teacher, session 2 is not taught and its record names that other teacher too.
     */
    private function ensurePast(string $token, int $count): array
    {
        $teacher = $this->user('T', 0);
        $sub = $this->user('T', 0);
        $author = $this->user('T', 0);
        $student = DB::table('Student')->insertGetId(['name' => "N1EP{$count}", 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1]);
        $course = DB::table('StudentClass')->insertGetId([
            'StudentID' => $student, 'TeacherID' => $teacher, 'SubjectID' => 1, 'GradeID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-01-01', 'TotalHours' => 20, 'Charge' => 1000, 'Pay' => 500, 'Paid' => 0, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 20, 'SessionDuration' => 60, 'RemainingSessions' => 20,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ]);
        $recordIds = [];
        for ($i = 0; $i < $count; $i++) {
            $date = Carbon::parse('2026-04-19')->subDays($i)->toDateString();
            // Raw inserts, as LearningRecordsPerformanceTest does: no model events, so the fixture is exactly these rows.
            $session = DB::table('ClassSession')->insertGetId(['StudentClassID' => $course, 'SessionDate' => $date,
                'StartTime' => '14:00', 'EndTime' => '15:00', 'Status' => $i === 2 ? 'scheduled' : 'attended']);
            $recordIds[] = (int) DB::table('LearningRecord')->insertGetId(['StudentClassID' => $course, 'ClassSessionID' => $session,
                'TeacherID' => $i === 1 || $i === 2 ? $author : $teacher, 'Content' => '', 'Subject' => '數學',
                'SessionDate' => $date, 'StartTime' => '14:00', 'EndTime' => '15:00', 'Status' => 'pending',
                'created_at' => now(), 'updated_at' => now()]);
        }
        $row = ['student_id' => $student, 'day_of_week' => 0, 'type' => 'normal', 'deduction' => 1, 'branch_id' => 1,
            'student_course_id' => $course, 'schedule_date' => '2026-04-19', 'start_time' => '14:00', 'end_time' => '15:00',
            'created_at' => now(), 'updated_at' => now()];
        $anchor = DB::table('schedules')->insertGetId($row + ['teacher_id' => $teacher, 'status' => 'rescheduled', 'original_schedule_id' => null]);
        DB::table('schedules')->insert($row + ['teacher_id' => $sub, 'status' => 'scheduled', 'original_schedule_id' => $anchor]);

        $before = DB::table('LearningRecord')->whereIn('id', $recordIds)->get()->map(fn ($r) => (array) $r)->all();

        // The per-record path: the pre-#5061 call (no batch map) on each record, then restore the rows.
        $sync = new \ReflectionMethod(LearningRecordController::class, 'syncRecordWithClassSession');
        foreach (LearningRecord::whereIn('id', $recordIds)->get() as $record) {
            $sync->invoke(app(LearningRecordController::class), $record, ClassSession::find($record->ClassSessionID), $teacher);
        }
        $perRecord = $this->teachers($recordIds);
        foreach ($before as $original) {
            DB::table('LearningRecord')->where('id', $original['id'])->update($original);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->postJson('/api/v1/learning-records/ensure-past', ['branch_id' => 1])->assertOk()->assertJson(['created' => 0]);
        $log = DB::getQueryLog();
        DB::disableQueryLog();

        return [
            'lookups' => collect($log)->filter(fn ($q) => preg_match('/from\s+[`"]?schedules\b/i', $q['query']) === 1)->count(),
            'per_record' => $perRecord, 'batched' => $this->teachers($recordIds), 'record_ids' => $recordIds,
            'teacher_id' => $teacher, 'sub_id' => $sub, 'author_id' => $author,
        ];
    }

    private function teachers(array $recordIds): array
    {
        return DB::table('LearningRecord')->whereIn('id', $recordIds)->orderBy('id')->pluck('TeacherID', 'id')
            ->map(fn ($id) => (int) $id)->all();
    }

    private function user(string $type, int $admin): int
    {
        $id = User::create(['LoginName' => 'n1ep-' . uniqid('', true) . '@test.com', 'Name' => 'N1EP', 'PSW' => 'secret',
            'type' => $type, 'phone' => '0900000009', 'MustChangePassword' => false])->id;
        UserCampus::create(['CampusID' => 1, 'UserID' => $id, 'Admin' => $admin, 'Approved' => 1]);

        return (int) $id;
    }
}
