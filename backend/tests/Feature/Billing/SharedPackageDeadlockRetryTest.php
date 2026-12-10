<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\PaymentReport;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleansCommittedRows;
use Tests\TestCase;

/**
 * #3986 / #3989: confirm, director-record and package bind can form a lock cycle on a shared package. The deadlock
 * victim's whole transaction now re-runs (DeadlockRetry::ATTEMPTS) instead of returning a 500, and nothing is written twice.
 */
class SharedPackageDeadlockRetryTest extends TestCase
{
    use RefreshDatabase;
    use CleansCommittedRows;
    use BuildsMoneyFixtures;

    private ?int $directorId = null;

    protected function connectionsToTransact()
    {
        return []; // Exercise Laravel's actual outermost transaction retry.
    }

    protected function tearDown(): void
    {
        if ($this->directorId) {
            UserCampus::where('UserID', $this->directorId)->delete();
        }
        parent::tearDown();
    }

    public function test_a_deadlocked_director_record_and_confirm_on_a_shared_package_re_run_once(): void
    {
        [$a, $b] = $this->sharedPackage();
        $h = $this->directorHeaders();

        $deadlocks = $this->deadlockOnce('/^insert into `payment_reports`/');
        $record = $this->withHeaders($h)->postJson('/api/v1/payment-reports/director-record', [
            'student_class_id' => $a->ID, 'payment_date' => '2026-08-20', 'payment_method' => 'cash', 'amount' => 24000,
        ])->assertOk();
        $this->assertSame(1, $deadlocks->count, 'the first attempt was rolled back and the request re-ran');
        $this->assertSame(1, PaymentReport::whereIn('StudentClassID', [$a->ID, $b->ID])->count());

        $deadlocks = $this->deadlockOnce('/^update `payment_reports`/');
        $this->withHeaders($h)->putJson('/api/v1/payment-reports/' . $record->json('report_id') . '/confirm')->assertOk();
        $this->assertSame(1, $deadlocks->count);
        $this->assertSame('confirmed', PaymentReport::findOrFail($record->json('report_id'))->status);
        $this->assertSame(1, PaymentReport::whereIn('StudentClassID', [$a->ID, $b->ID])->count());
    }

    public function test_a_deadlocked_package_bind_re_runs_once(): void
    {
        // The bindable fixture of CoursePackageBindRaceTest.
        $student = Student::create(['name' => 's' . uniqid(), 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => 'P', 'total_sessions' => 20,
            'remaining_sessions' => 20, 'used_sessions' => 0, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        $c = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => now()->toDateString(), 'TotalHours' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10,
            'RemainingSessions' => 10, 'UsedSessions' => 0, 'SessionDuration' => 120, 'ClassType' => 'one_on_one',
            'Rate' => 500, 'rate_unit' => 'session', 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
        ]);

        $deadlocks = $this->deadlockOnce('/^update `studentclass`/');
        $this->withHeaders($this->directorHeaders())->postJson("/api/v1/course-packages/{$pkg->id}/bind-courses", [
            'student_class_ids' => [$c->ID],
        ])->assertOk();
        $this->assertSame(1, $deadlocks->count);
        $this->assertSame((int) $pkg->id, (int) $c->fresh()->PackageID);
    }

    /** Throws one MySQL deadlock on the first statement matching $pattern; the returned counter says how many fired. */
    private function deadlockOnce(string $pattern): object
    {
        $state = (object) ['count' => 0];
        DB::connection()->beforeExecuting(function ($sql) use ($pattern, $state) {
            if ($state->count === 0 && preg_match($pattern, strtolower(ltrim($sql)))) {
                $state->count++;
                $error = new \PDOException('Deadlock found when trying to get lock; try restarting transaction');
                $error->errorInfo = ['40001', 1213, $error->getMessage()];
                throw new QueryException('mysql', $sql, [], $error);
            }
        });

        return $state;
    }

    /** @return array{0: \App\Models\StudentClass, 1: \App\Models\StudentClass, 2: CoursePackage} */
    private function sharedPackage(): array
    {
        $a = $this->course([], ['Charge' => 0, 'Rate' => 1500]);
        $student = Student::findOrFail($a->StudentID);
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => 1, 'name' => 'Shared', 'billing_mode' => 'session',
            'total_sessions' => 16, 'remaining_sessions' => 16, 'used_sessions' => 0, 'rate' => 1500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        $a->update(['PackageID' => $pkg->id]);
        $b = $this->course([], ['Charge' => 0, 'Rate' => 1500, 'SubjectID' => 2, 'PackageID' => $pkg->id], [], $student);

        return [$a->fresh(), $b->fresh(), $pkg];
    }

    /** @return array<string, string> */
    private function directorHeaders(): array
    {
        if (!$this->directorId) {
            $user = User::create(['LoginName' => 'deadlock-' . Str::random(8) . '@example.com', 'Name' => 'd', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345670]);
            UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
            $this->directorId = (int) $user->id;
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $this->directorId, 'token' => $token, 'expires_at' => now()->addDay()]);

        return ['Authorization' => "Bearer $token", 'Accept' => 'application/json'];
    }
}
