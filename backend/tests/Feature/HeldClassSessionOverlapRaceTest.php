<?php

namespace Tests\Feature;

use App\Exceptions\SlotOccupiedException;
use App\Models\Campus;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\ClassSessionMaterializationService;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/** #6665: two back-fills of one slot at the same moment. Real commits on a second connection, no timing. */
final class HeldClassSessionOverlapRaceTest extends TestCase
{
    use CleansCommittedRows;
    use RefreshDatabase;

    /** @var array<int, string|null> */
    protected $connectionsToTransact = [];

    private Connection $peer;
    private int $studentId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.held_peer' => config('database.connections.' . config('database.default'))]);
        DB::purge('held_peer');
        $this->peer = DB::connection('held_peer');
        $this->peer->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $this->studentId = (int) Student::create(['name' => '合成學生', 'CampusID' => Campus::factory()->create()->id, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => ''])->id;
    }

    protected function tearDown(): void
    {
        DB::disconnect('held_peer');
        parent::tearDown();
    }

    /** The other request, contract included, committed after this transaction took its snapshot: a plain read would miss it. */
    public function test_the_second_submit_sees_what_the_first_committed_after_its_snapshot(): void
    {
        $mine = $this->course();
        $refused = null;
        try {
            DB::transaction(function () use ($mine): void {
                DB::table('ClassSession')->count(); // fixes the REPEATABLE READ snapshot
                $course = $this->peer->table('StudentClass')->insertGetId(['StudentID' => $this->studentId] + $mine->replicate()->getAttributes());
                $this->peer->table('ClassSession')->insert(['StudentClassID' => $course] + $this->slot());
                $this->assertSame(0, DB::table('ClassSession')->where('StudentClassID', $course)->count(), 'the snapshot is older');
                app(ClassSessionMaterializationService::class)->upsertSlot(['StudentClassID' => $mine->ID] + $this->slot());
            });
        } catch (SlotOccupiedException $e) {
            $refused = $e->responseCode;
        }
        $this->assertSame('student_slot_already_held', $refused);
        $this->assertSame(1, $this->peer->table('ClassSession')->count());
    }

    /** From the check until the row is committed the other request waits on the student, also for a save() with no transaction around it. */
    public function test_the_student_stays_locked_from_the_check_to_the_write(): void
    {
        $course = $this->course();
        $blocked = null;
        DB::listen(function (QueryExecuted $event) use (&$blocked): void {
            if ($blocked !== null || $event->connectionName === 'held_peer' || !str_starts_with(strtolower($event->sql), 'insert into `classsession`')) {
                return;
            }
            try {
                $this->peer->transaction(fn () => $this->peer->table('Student')->where('id', $this->studentId)->lockForUpdate()->value('id'));
                $blocked = false;
            } catch (QueryException $e) {
                $blocked = (int) ($e->errorInfo[1] ?? 0) === 1205;
            }
        });
        ClassSession::create(['StudentClassID' => $course->ID] + $this->slot());
        $this->assertTrue($blocked);
        $this->assertSame($this->studentId, $this->peer->transaction(
            fn () => (int) $this->peer->table('Student')->where('id', $this->studentId)->lockForUpdate()->value('id')), 'released after the write');
    }

    /** @return array<string, string> */
    private function slot(): array
    {
        return ['SessionDate' => '2026-12-20', 'StartTime' => '14:00:00', 'EndTime' => '16:00:00', 'Status' => 'completed'];
    }

    private function course(): StudentClass
    {
        return StudentClass::create(['StudentID' => $this->studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 1,
            'StartDate' => '2026-01-01', 'TotalHours' => 8, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0, 'Rate' => 500, 'MDate' => now(), 'Stop' => 0,
            'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'UsedSessions' => 0, 'RemainingSessions' => 8, 'ClassType' => 'one_on_one']);
    }
}
