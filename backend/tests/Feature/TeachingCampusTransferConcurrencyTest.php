<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\Support\PaymentReportRaceWorker;
use Tests\TestCase;

class TeachingCampusTransferConcurrencyTest extends TestCase
{
    use CleansCommittedRows, PaymentReportRaceWorker, RefreshDatabase;

    protected $connectionsToTransact = [];

    public static function competingBookings(): array
    {
        return ['same teacher and dated lessons' => [false, 'teacher_capacity'],
            'different teachers and only weekly templates in one room' => [true, 'room_capacity']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('competingBookings')]
    public function test_competing_transfers_keep_only_the_first_booking(bool $weeklyRoom, string $conflict): void
    {
        $director = $this->userAt('A', 11);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director, 'token' => $token, 'expires_at' => now()->addDay()]);
        $target = $this->userAt('T', 13);
        $first = $this->bookedCourse($weeklyRoom);
        $second = $this->bookedCourse($weeklyRoom);
        $originalTeacher = $second->TeacherID;
        $script = base_path('tests/Support/teaching-campus-transfer-worker.php');
        $payload = ['token' => $token];
        if ($weeklyRoom) {
            $payload['room'] = DB::table('rooms')->insertGetId(['campus_id' => 13, 'name' => 'Concurrent room', 'capacity' => 3, 'is_active' => true]);
        }
        $secondTeacher = $weeklyRoom ? $this->userAt('T', 13) : $target;
        $pause = $this->racePause('update `studentclass`');
        $pause['locked'] = false;
        $attempt = $this->raceFile();
        try {
            $a = $this->raceSpawn($script, $payload + ['teacher' => $target, 'course' => $first->ID, 'pause' => $pause]);
            $this->raceAwait($pause['ready']);
            $b = $this->raceSpawn($script, $payload + ['teacher' => $secondTeacher, 'course' => $second->ID, 'attempt' => $attempt]);
            $this->raceAwait($attempt);
            touch($pause['release']);
            $this->assertSame(200, $this->raceFinish($a)['status']);
            $this->assertSame(['status' => 409, 'conflict' => $conflict], $this->raceFinish($b));
            $this->assertSame(13, (int) $first->refresh()->teaching_campus_id);
            $this->assertSame($target, (int) $first->TeacherID);
            $this->assertNull($second->refresh()->teaching_campus_id);
            $this->assertEquals($originalTeacher, $second->TeacherID);
        } finally {
            touch($pause['release']);
            $this->raceTerminateAllWorkers();
            $this->raceCleanupFiles();
        }
    }

    public static function renewalWriters(): array
    {
        return ['confirm waits for direct' => [true], 'direct waits for confirm' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renewalWriters')]
    public function test_simultaneous_renewals_cannot_book_one_teacher_at_two_campuses(bool $confirmSecond): void
    {
        $director = $this->userAt('A', 11);
        $teacher = $this->userAt('T', 11);
        foreach ([$director, $teacher] as $user) {
            UserCampus::create(['CampusID' => 13, 'UserID' => $user, 'Admin' => (int) ($user === $director), 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director, 'token' => $token, 'expires_at' => now()->addDay()]);
        $first = $this->bookedCourse(true);
        $second = $this->bookedCourse(true);
        Student::whereKey($second->StudentID)->update(['CampusID' => 13]);
        $second->update(['TeacherID' => $this->userAt('T', 13)]);
        $date = now()->addWeeks(6)->next('Sunday')->toDateString();
        $payload = ['sessions' => 1, 'start_date' => $date, 'teacher_id' => $teacher];
        $course = $confirmSecond ? $second : $first;
        $preview = $this->withToken($token)->postJson("/api/v1/student-classes/{$course->ID}/renewal-preview",
            ['mode' => 'purchase_batch'] + $payload)->assertOk();
        $confirm = ['mode' => 'purchase_batch', 'payload' => $payload, 'state_hash' => $preview->json('state_hash'),
            'preview_id' => $preview->json('preview_id')];
        $script = base_path('tests/Support/teaching-campus-transfer-worker.php');
        $pause = $this->racePause('insert into `studentclass`');
        $pause['locked'] = false;
        $attempt = $this->raceFile();
        try {
            $a = $this->raceSpawn($script, ['token' => $token, 'course' => $first->ID, 'pause' => $pause,
                'renewal' => $confirmSecond ? $payload : $confirm]);
            $this->raceAwait($pause['ready']);
            $b = $this->raceSpawn($script, ['token' => $token, 'course' => $second->ID, 'attempt' => $attempt,
                'renewal' => $confirmSecond ? $confirm : $payload]);
            $this->raceAwait($attempt);
            touch($pause['release']);
            $this->assertSame(201, $this->raceFinish($a)['status']);
            $this->assertSame(409, $this->raceFinish($b)['status']);
            $this->assertSame(1, StudentClass::where('TeacherID', $teacher)->count());
        } finally {
            touch($pause['release']);
            $this->raceTerminateAllWorkers();
            $this->raceCleanupFiles();
        }
    }

    private function userAt(string $type, int $campus): int
    {
        $user = User::create(['LoginName' => uniqid('transfer').'@example.test', 'Name' => 'Synthetic transfer',
            'PSW' => 'test', 'type' => $type, 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => (int) ($type === 'A'), 'Approved' => 1]);

        return (int) $user->id;
    }

    private function bookedCourse(bool $weeklyRoom): StudentClass
    {
        $student = Student::create(['name' => 'Synthetic transfer', 'CampusID' => 11,
            'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $course = StudentClass::create(['StudentID' => $student->id, 'TeacherID' => $this->userAt('T', 11),
            'GradeID' => 1, 'SubjectID' => 1, 'ClassType' => 'one_on_one', 'ScheduleMode' => 'count',
            'SessionCount' => 1, 'SessionDuration' => 60, 'RemainingSessions' => 1, 'UsedSessions' => 0,
            'Rate' => 500, 'TotalHours' => 1, 'Charge' => 500, 'Pay' => 500, 'Paid' => 0, 'Stop' => 0,
            'by1' => 1, 'MDate' => now(), 'StartDate' => now()->toDateString(), 'EndDate' => now()->addMonth()->toDateString()]);
        if ($weeklyRoom) {
            $course->update(['week' => 7, 'time' => '14:00']);
            return $course;
        }
        DB::table('ClassSession')->insert(['StudentClassID' => $course->ID, 'SessionDate' => now()->addWeek()->toDateString(),
            'StartTime' => '14:00:00', 'EndTime' => '15:00:00', 'Status' => 'scheduled']);

        return $course;
    }
}
