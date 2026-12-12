<?php

namespace Tests\Feature\Billing;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Services\NotificationSyncService;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** in-app #442: a count-mode shared package is one obligation, so the slip from any member is the package's one slip. */
class SharedPackageSlipOneSlipTest extends TestCase
{
    use RefreshDatabase;

    private function package(string $mode = 'count'): array
    {
        $campus = CampusFactory::new()->create();
        $student = Student::create(['name' => '學生', 'CampusID' => $campus->id, 'ClassID' => 1, 'enable' => 1, 'MDT' => now()]);
        $pkg = CoursePackage::create([
            'student_id' => $student->id, 'campus_id' => $campus->id, 'name' => '英數方案',
            'total_sessions' => 10, 'remaining_sessions' => 10, 'used_sessions' => 0,
            'rate' => 1650, 'rate_unit' => 'session', 'class_type' => 'one_on_one', 'paid' => false, 'stop' => false, 'enabled' => true,
        ]);
        foreach ([1 => '國文', 2 => '英文'] as $sid => $name) {
            DB::table('Subject')->updateOrInsert(['id' => $sid], ['Subject_Name' => $name, 'School_id' => 1, 'Grade_no' => 1]);
        }
        \Illuminate\Support\Facades\Cache::store('array')->flush();
        $members = [];
        foreach ([1, 2] as $id) {
            $members[] = StudentClass::create([
                'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => $id, 'TeacherID' => 1,
                'by1' => 1, 'Period' => 4, 'StartDate' => now()->subDays(3)->toDateString(),
                'TotalHours' => 0, 'SessionCount' => 10, 'RemainingSessions' => 10, 'UsedSessions' => 0,
                'Rate' => 1650, 'Charge' => 0, 'Pay' => 0, 'Paid' => 0, 'Stop' => 0,
                'PackageID' => $pkg->id, 'ScheduleMode' => $mode, 'MDate' => now(),
            ]);
        }
        $u = User::create(['LoginName' => 'dir_' . Str::random(8), 'Name' => '主任', 'PSW' => 'secret', 'type' => 'A', 'phone' => 912345678, 'password_changed_at' => now()]);
        DB::table('UserCampus')->insert(['UserID' => $u->id, 'CampusID' => $campus->id, 'Admin' => 1, 'Approved' => 1]);
        $tok = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $u->id, 'token' => $tok, 'expires_at' => now()->addDays(7)]);

        return [$members, $tok];
    }

    public function test_slip_from_either_member_is_the_one_package_slip(): void
    {
        [$members, $tok] = $this->package();
        foreach ($members as $m) {
            $res = $this->withHeaders(['Authorization' => "Bearer {$tok}", 'Accept' => 'application/json'])
                ->getJson("/api/v1/alerts/tuition-slip/{$m->ID}")->assertOk();
            $this->assertSame(16500, $res->json('charge'));
            $this->assertSame('國文、英文', $res->json('subject'));
        }
    }

    public function test_monthly_package_member_slip_keeps_its_own_subject(): void
    {
        [$members, $tok] = $this->package('date');
        $res = $this->withHeaders(['Authorization' => "Bearer {$tok}", 'Accept' => 'application/json'])
            ->getJson("/api/v1/alerts/tuition-slip/{$members[0]->ID}");
        $this->assertNotSame('國文、英文', $res->json('subject'));
    }

    /** #3927: the director gets one unpaid notice for the package, not one per subject; a member with its own bill keeps its own. */
    public function test_unbilled_package_gets_one_unpaid_notice(): void
    {
        [$members] = $this->package();
        $campus = (int) $members[0]->student->CampusID;
        $open = fn () => Notification::query()->where('Type', 'tuition')->where('CampusID', $campus)->whereNull('ResolvedAt')->orderBy('SourceID')->get();

        NotificationSyncService::sync([$campus]);
        $this->assertSame(['學生 國文、英文 未繳費'], $open()->pluck('Title')->all());
        $this->assertSame((string) $members[0]->ID, $open()->first()->SourceID);

        Invoice::create(['StudentID' => $members[1]->StudentID, 'StudentClassID' => $members[1]->ID, 'IssueDate' => now()->toDateString(),
            'DueDate' => now()->addDays(7)->toDateString(), 'TotalAmount' => 5000, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        NotificationSyncService::sync([$campus]);
        $this->assertSame(['學生 國文 未繳費', '學生 英文 未繳費'], $open()->pluck('Title')->all());
    }
}
