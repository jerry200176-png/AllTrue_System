<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Invoice;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\InvoiceAmountReconciliationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5061 (Sentry PHP-LARAVEL-3R / 40 / 4S): pricing a monthly bill read the course's period lessons
 * (MonthlyBillingService::billableSessionsForPeriod) once per bill on three list endpoints. They now use the existing
 * preloadSessions() batch. Each course's amount must equal the per-course (not preloaded) resolve().
 */
class MonthlyPeriodSessionsBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_class_list_period_lesson_reads_do_not_grow_and_match_the_per_course_amount(): void
    {
        $this->assertBatched('/api/v1/student-classes?per_page=50', function (array $json, int $courseId): int {
            $row = collect($json['data'])->firstWhere('ID', $courseId);
            $this->assertNotNull($row, "course {$courseId} listed");

            return (int) collect($row['monthly_payment']['periods'])->firstWhere('billing_period', '2026-09')['charge'];
        });
    }

    public function test_tuition_alert_period_lesson_reads_do_not_grow_and_match_the_per_course_amount(): void
    {
        $this->assertBatched('/api/v1/alerts/tuition?branch_id=1', function (array $json, int $courseId): int {
            $row = collect($json)->firstWhere('id', $courseId);
            $this->assertNotNull($row, "course {$courseId} listed");

            return (int) $row['charge'];
        });
    }

    public function test_settled_courses_period_lesson_reads_do_not_grow_and_match_the_per_course_amount(): void
    {
        $this->assertBatched('/api/v1/accounting/settled-courses?branch_id=1', function (array $json, int $courseId): int {
            $row = collect($json['data'])->firstWhere('student_class_id', $courseId);
            $this->assertNotNull($row, "course {$courseId} listed");

            return (int) $row['invoice_total'];
        }, ['Paid' => 1]);
    }

    private function assertBatched(string $url, \Closure $amountOf, array $extra = []): void
    {
        $token = $this->token();
        [$small, $smallIds, $smallJson] = $this->periodReads($url, $token, 3, $extra);
        [$large, $largeIds, $largeJson] = $this->periodReads($url, $token, 9, $extra);

        $this->assertSame($small, $large, "per-course period lesson reads grew: 3={$small}, 9={$large}");
        foreach ([[$smallIds, $smallJson], [$largeIds, $largeJson]] as [$ids, $json]) {
            foreach ($ids as $courseId) {
                $invoice = Invoice::with(['items', 'payments'])->where('StudentClassID', $courseId)->firstOrFail();
                // A fresh service is never preloaded: this is the per-course query path.
                $perCourse = app(InvoiceAmountReconciliationService::class)->resolve($invoice, StudentClass::findOrFail($courseId));
                $this->assertNotNull($perCourse['computed_total_amount'], 'fixture: the bill is priced from its period lessons');
                $this->assertSame($perCourse['total_amount'], $amountOf($json, $courseId), "course {$courseId} amount");
            }
        }
    }

    /** @return array{0:int, 1:int[], 2:array} per-course period lesson queries, seeded course ids, response */
    private function periodReads(string $url, string $token, int $count, array $extra): array
    {
        $ids = $this->seedCourses($count, $extra);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $json = $this->getJson($url, ['Authorization' => "Bearer {$token}"])->assertOk()->json();
        $log = DB::getQueryLog();
        DB::disableQueryLog();
        $reads = count(array_filter($log, fn ($q) => preg_match(
            '/from [`"]?ClassSession[`"]? where [`"]?StudentClassID[`"]? = \? and [`"]?SessionDate[`"]? between/i', (string) $q['query']) === 1));

        return [$reads, $ids, $json];
    }

    /** @return int[] date-mode courses, each with an unpaid 2026-09 bill of 1000 and two attended September lessons */
    private function seedCourses(int $n, array $extra): array
    {
        DB::table('ClassSession')->delete();
        DB::table('InvoiceItem')->delete();
        DB::table('Invoice')->delete();
        DB::table('StudentClass')->delete();
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $studentId = DB::table('Student')->insertGetId(['name' => "mpsb-{$n}-{$i}", 'CampusID' => 1, 'ClassID' => 1, 'enable' => 1]);
            $ids[] = $cid = DB::table('StudentClass')->insertGetId(array_merge([
                'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1,
                'Period' => 4, 'TotalHours' => 0, 'Charge' => 1000, 'Pay' => 0, 'Rate' => 1000,
                'ClassType' => 'one_on_one', 'StartDate' => '2026-09-01 00:00:00', 'EndDate' => '2026-09-30 00:00:00',
                'SessionCount' => 8, 'SessionDuration' => 60, 'RemainingSessions' => 8, 'UsedSessions' => 0,
                'Stop' => 0, 'ScheduleMode' => 'date', 'settlement_day' => 5, 'Paid' => 0,
            ], $extra));
            $invoiceId = DB::table('Invoice')->insertGetId([
                'StudentID' => $studentId, 'StudentClassID' => $cid, 'billing_period' => '2026-09',
                'IssueDate' => '2026-09-01', 'DueDate' => '2026-09-10', 'TotalAmount' => 1000, 'PaidAmount' => 0, 'Status' => 'unpaid',
            ]);
            DB::table('InvoiceItem')->insert([
                'InvoiceID' => $invoiceId, 'StudentClassID' => $cid, 'Description' => 'tuition', 'Amount' => 1000,
                'PeriodStart' => '2026-09-01', 'PeriodEnd' => '2026-09-30',
            ]);
            foreach (['2026-09-03', '2026-09-10'] as $date) {
                DB::table('ClassSession')->insert(['StudentClassID' => $cid, 'SessionDate' => $date, 'StartTime' => '14:00',
                    'EndTime' => '15:00', 'Status' => 'attended']);
            }
        }

        return $ids;
    }

    private function token(): string
    {
        $user = User::create(['LoginName' => 'mpsb@example.com', 'Name' => 'mpsb', 'PSW' => bcrypt('x'), 'type' => 'D', 'status' => 'active']);
        UserCampus::create(['UserID' => $user->id, 'CampusID' => 1, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
