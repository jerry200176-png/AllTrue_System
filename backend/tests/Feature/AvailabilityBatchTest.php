<?php

namespace Tests\Feature;

use App\Http\Controllers\SubstituteController;
use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/** #5061 (Sentry PHP-LARAVEL-3C): GET /api/v1/teachers/availability answers many teachers in one request. */
class AvailabilityBatchTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2026-05-15';

    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        $director = User::create(['LoginName' => 'dir-batch-avail@example.com', 'Name' => 'D', 'PSW' => 'secret', 'type' => 'A',
            'phone' => '0911000101', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    public function test_batch_equals_the_single_endpoint_per_teacher_and_drops_ids_out_of_scope(): void
    {
        $a = $this->teacherWithLesson('batch-a@example.com', 1, '14:00:00', '16:00:00', 'one_on_two');
        $b = $this->teacherWithLesson('batch-b@example.com', 1, '10:00:00', '11:00:00', 'one_on_one');
        $other = $this->teacherWithLesson('batch-other@example.com', 2, '09:00:00', '10:00:00', 'one_on_one');
        $this->getJson("/api/v1/teachers/{$other->id}/availability?date=" . self::DATE, $this->headers)->assertForbidden();

        Log::spy();
        $batch = $this->getJson('/api/v1/teachers/availability?date=' . self::DATE
            . "&teacher_ids[]={$b->id}&teacher_ids[]={$other->id}&teacher_ids[]=999999&teacher_ids[]={$a->id}&teacher_ids[]={$b->id}", $this->headers)
            ->assertOk()->assertJsonPath('date', self::DATE)->json('teachers');

        $this->assertSame([$b->id, $a->id], array_column($batch, 'teacher_id'), 'request order, duplicates once, out-of-scope ids dropped');
        foreach ($batch as $entry) {
            $single = $this->getJson("/api/v1/teachers/{$entry['teacher_id']}/availability?date=" . self::DATE, $this->headers)->assertOk()->json();
            $this->assertSame($single, $entry);
            $this->assertNotEmpty($entry['busy_slots']);
        }
        // Other info lines may be logged in the same request; exactly one is the batch decision.
        Log::shouldHaveReceived('info')->with('substitute.availability_batch_decision', Mockery::on(
            fn (array $context): bool => $context['dropped_teacher_ids'] === [$other->id, 999999] && count($context['decisions']) === 2
        ))->once();
    }

    /** #6417 (Sentry PHP-LARAVEL-5J): more teachers in the batch must not mean more queries. */
    public function test_batch_query_count_does_not_grow_with_the_number_of_teachers(): void
    {
        $ids = array_map(fn (int $i) => $this->teacherWithLesson("batch-n{$i}@example.com", 1, '14:00:00', '16:00:00', 'one_on_two')->id, range(1, 6));
        $count = function (array $teacherIds): int {
            $url = '/api/v1/teachers/availability?date=' . self::DATE . implode('', array_map(fn ($id) => "&teacher_ids[]={$id}", $teacherIds));
            \Illuminate\Support\Facades\DB::flushQueryLog();
            \Illuminate\Support\Facades\DB::enableQueryLog();
            $this->assertCount(count($teacherIds), $this->getJson($url, $this->headers)->assertOk()->json('teachers'));
            return count(\Illuminate\Support\Facades\DB::getQueryLog());
        };
        $count([$ids[0]]); // warm one-time lookups so both measurements start equal
        $two = $count(array_slice($ids, 0, 2));
        $this->assertSame($two, $count($ids), 'six teachers cost the same number of queries as two');
    }

    public function test_batch_rejects_bad_or_oversized_teacher_ids(): void
    {
        $base = '/api/v1/teachers/availability?date=' . self::DATE;
        $this->getJson($base, $this->headers)->assertUnprocessable()->assertJsonValidationErrors('teacher_ids');
        $this->getJson($base . '&teacher_ids[]=abc', $this->headers)->assertUnprocessable()->assertJsonValidationErrors('teacher_ids.0');
        $this->getJson($base . '&teacher_ids[]=0', $this->headers)->assertUnprocessable()->assertJsonValidationErrors('teacher_ids.0');
        $tooMany = implode('', array_map(fn ($i) => "&teacher_ids[]={$i}", range(1, SubstituteController::AVAILABILITY_BATCH_MAX + 1)));
        $this->getJson($base . $tooMany, $this->headers)->assertUnprocessable()->assertJsonValidationErrors('teacher_ids');
        $this->getJson('/api/v1/teachers/availability?teacher_ids[]=1', $this->headers)->assertUnprocessable()->assertJsonValidationErrors('date');
    }

    private function teacherWithLesson(string $login, int $campusId, string $start, string $end, string $classType): User
    {
        $teacher = User::create(['LoginName' => $login, 'Name' => 'T', 'PSW' => 'secret', 'type' => 'T',
            'phone' => '09' . substr(md5($login), 0, 8), 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $student = Student::create(['name' => 'S ' . $login, 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => $teacher->id, 'ClassType' => $classType,
            'by1' => 1, 'Period' => 4, 'StartDate' => '2026-04-01', 'TotalHours' => 8, 'SessionCount' => 4, 'SessionDuration' => 120,
            'RemainingSessions' => 4, 'UsedSessions' => 0, 'Charge' => 800, 'Pay' => 3200, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count',
        ]);
        ClassSession::create(['StudentClassID' => $course->ID, 'SessionDate' => self::DATE, 'StartTime' => $start, 'EndTime' => $end, 'Status' => 'scheduled']);

        return $teacher;
    }
}
