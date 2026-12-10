<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5061 (Sentry PHP-LARAVEL-2A): the 續課抑制 check in AlertController::tuition ran one exists() per low_sessions
 * course. It is now one query per request. The rule (docs/DIRECTOR_PAYMENT_ALERT_RULES.md「續課抑制」) is unchanged.
 */
class TuitionAlertsRenewalSuppressionBatchTest extends TestCase
{
    use RefreshDatabase;

    private int $studentSeq = 0;

    public function test_renewal_suppression_query_count_does_not_grow_with_low_session_rows(): void
    {
        $token = $this->directorToken();

        $count = function (int $students) use ($token): int {
            for ($i = 0; $i < $students; $i++) {
                $this->lowCourse($this->student(), 1);
            }
            DB::flushQueryLog();
            DB::enableQueryLog();
            $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
                ->getJson('/api/v1/alerts/tuition?branch_id=1');
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $res->assertOk();

            $this->assertSame([], array_filter($log, fn ($q) => $this->isOldPerRowExists($q['query'])), 'per-row renewal exists() is back');

            return count(array_filter($log, fn ($q) => $this->isRenewalBatch($q['query'])));
        };

        $three = $count(3);
        $nine = $count(6); // 3 + 6 = 9 low_sessions rows on the second request

        $this->assertSame(1, $three);
        $this->assertSame($three, $nine);
    }

    public function test_each_low_session_row_matches_the_old_per_row_renewal_answer(): void
    {
        $token = $this->directorToken();

        $onlyItself = $this->lowCourse($this->student(), 1);

        $s = $this->student();
        $stoppedSibling = $this->lowCourse($s, 1);
        $this->course($s, 1, ['Stop' => 1, 'RemainingSessions' => 8]);

        $s = $this->student();
        $zeroSibling = $this->lowCourse($s, 1);
        $this->course($s, 1, ['RemainingSessions' => 0]);

        $s = $this->student();
        $twoLeftSibling = $this->lowCourse($s, 1); // boundary: > 2 is required, so 2 is not a renewal
        $this->course($s, 1, ['RemainingSessions' => 2]);

        $s = $this->student();
        $otherSubjectSibling = $this->lowCourse($s, 1);
        $this->course($s, 2, ['RemainingSessions' => 8]);

        $otherStudentSibling = $this->lowCourse($this->student(), 1);
        $this->course($this->student(), 1, ['RemainingSessions' => 8]);

        $s = $this->student();
        $renewed = $this->lowCourse($s, 1);
        $renewedToo = $this->lowCourse($s, 1); // two low courses of one pair share the same renewal
        $this->course($s, 1, ['RemainingSessions' => 8]);

        $s = $this->student();
        $crossPair = $this->lowCourse($s, 2); // student has a renewal in subject 1, another student low in subject 2:
        $this->course($s, 1, ['RemainingSessions' => 8]); // the batch's StudentID x SubjectID cross product must not leak

        $res = $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->getJson('/api/v1/alerts/tuition?branch_id=1');
        $res->assertOk();
        $visible = collect($res->json())->where('alert_type', 'low_sessions')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $lowCourses = [$onlyItself, $stoppedSibling, $zeroSibling, $twoLeftSibling, $otherSubjectSibling,
            $otherStudentSibling, $renewed, $renewedToo, $crossPair];
        foreach ($lowCourses as $course) {
            $this->assertSame(!$this->oldHasRenewal($course), in_array((int) $course->ID, $visible, true), "course {$course->ID}");
        }

        // Pin the expected answers too, so a wrong reference cannot hide a regression.
        foreach ([$onlyItself, $stoppedSibling, $zeroSibling, $twoLeftSibling, $otherSubjectSibling, $otherStudentSibling, $crossPair] as $kept) {
            $this->assertContains((int) $kept->ID, $visible);
        }
        $this->assertNotContains((int) $renewed->ID, $visible);
        $this->assertNotContains((int) $renewedToo->ID, $visible);
    }

    /** The pre-#5061 per-row rule, verbatim. */
    private function oldHasRenewal(StudentClass $lc): bool
    {
        return StudentClass::where('StudentID', $lc->StudentID)
            ->where('SubjectID', $lc->SubjectID)
            ->where('ID', '!=', $lc->ID)
            ->where('Stop', 0)
            ->where('RemainingSessions', '>', 2)
            ->exists();
    }

    private function isOldPerRowExists(string $sql): bool
    {
        $sql = str_replace(['`', '"'], '', $sql);

        return str_contains($sql, 'select exists') && str_contains($sql, 'StudentID = ?') && str_contains($sql, 'SubjectID = ?')
            && str_contains($sql, 'ID != ?') && str_contains($sql, 'RemainingSessions > ?');
    }

    private function isRenewalBatch(string $sql): bool
    {
        $sql = str_replace(['`', '"'], '', $sql);

        return str_contains($sql, 'StudentID in (') && str_contains($sql, 'SubjectID in (') && str_contains($sql, 'RemainingSessions > ?');
    }

    private function student(): Student
    {
        $this->studentSeq++;

        return Student::create(['name' => "S5061-{$this->studentSeq}", 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1,
            'MDT' => now(), 'Notify_Token' => '']);
    }

    /** Paid + RemainingSessions <= 2: a low_sessions (續課提醒) row, never an unpaid one. */
    private function lowCourse(Student $student, int $subjectId): StudentClass
    {
        return $this->course($student, $subjectId, ['Paid' => 1, 'RemainingSessions' => 1]);
    }

    private function course(Student $student, int $subjectId, array $overrides = []): StudentClass
    {
        return StudentClass::create(array_merge([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $subjectId, 'TeacherID' => 99, 'by1' => 1, 'Period' => 4,
            'StartDate' => now(), 'EndDate' => null, 'TotalHours' => 20, 'Memo' => null, 'Charge' => 5000, 'Pay' => null,
            'PayDate' => null, 'Paid' => 1, 'Disconunt' => null, 'Rate' => null, 'LearnTimeID' => null, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 10, 'SessionDuration' => 120, 'RemainingSessions' => 8,
            'ClassType' => 'one_on_one', 'UsedSessions' => 0,
        ], $overrides));
    }

    private function directorToken(): string
    {
        $user = User::create(['LoginName' => 'director-5061-' . bin2hex(random_bytes(3)) . '@example.com', 'Name' => '主任測試',
            'PSW' => 'secret', 'type' => 'A', 'phone' => 912345678]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
