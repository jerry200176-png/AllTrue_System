<?php

namespace Tests\Feature;

use App\Models\SessionDeductionLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\{CancelledLessonFixtures, CleansCommittedRows, PaymentReportRaceWorker};
use Tests\TestCase;

final class AttendanceConversionConcurrencyTest extends TestCase
{
    use CancelledLessonFixtures, CleansCommittedRows, PaymentReportRaceWorker, RefreshDatabase;

    protected array $connectionsToTransact = [];

    #[TestWith(['convert', 'convert', 422])]
    #[TestWith(['convert', 'leave', 409])]
    #[TestWith(['convert', 'absent', 409])]
    #[TestWith(['leave', 'convert', 422])]
    #[TestWith(['absent', 'convert', 422])]
    public function test_concurrent_edits_commit_only_the_first_change(string $firstAction, string $secondAction, int $refusal): void
    {
        $this->raceAssertMysqlRr();
        [$course] = $this->weekly(4);
        $sign = $this->studySign((int) $course->StudentID);
        $path = "/api/v1/attendance/{$sign->id}";
        $request = fn (string $action) => ['token' => $this->director, 'request' => $action === 'convert'
            ? [$path.'/convert-to-attended', ['student_class_id' => $course->ID]]
            : [$path, ['status' => $action], 'PATCH']];
        $worker = base_path('tests/Support/cancelled-lesson-worker.php');
        $row = $firstAction === 'convert' && $secondAction === 'convert' ? 'from `student`' : 'from `studentsingin`';
        $pause = $this->racePause($row);
        try {
            $first = $this->raceSpawn($worker, $request($firstAction) + ['pause' => $pause]);
            $this->raceAwait($pause['ready']);
            $attempt = $this->raceFile();
            $done = $this->raceFile();
            $second = $this->raceSpawn($worker, $request($secondAction) + ['attempt' => $attempt, 'attempt_match' => $row, 'done' => $done]);
            $this->raceAwait($attempt);
            $this->assertFileDoesNotExist($done);
            touch($pause['release']);
            $this->assertSame(200, $this->raceFinish($first)['status']);
            $this->assertSame($refusal, $this->raceFinish($second)['status']);
            $converted = $firstAction === 'convert';
            $sign->refresh();
            $this->assertSame($converted ? 'present' : $firstAction, $sign->Status);
            $this->assertSame($converted, (bool) $sign->SessionDeducted);
            $this->assertSame($converted ? null : 'self_study', $sign->Memo);
            $this->assertSame((int) $converted, SessionDeductionLedger::where('student_class_id', $course->ID)->count());
            $this->assertSame($converted ? 3 : 4, (int) $course->refresh()->RemainingSessions);
        } finally {
            touch($pause['release']);
            $this->raceTerminateAllWorkers();
            $this->raceCleanupFiles();
        }
    }
}
