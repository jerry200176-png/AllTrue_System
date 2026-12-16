<?php

namespace Tests\Feature;

use App\Models\ClassSession;
use App\Models\ExceptionWorkflow;
use App\Models\Invoice;
use App\Models\Student;
use App\Models\StudentClass;
use App\Services\ParentPendingMakeups;
use App\Services\StudentIdentityService;
use Eris\Generators;
use Eris\TestTrait;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\AssertsQueryBudget;
use Tests\TestCase;

class CrossCampusParentPortalTest extends TestCase
{
    use AssertsQueryBudget;
    use RefreshDatabase;
    use TestTrait;

    public function test_confirmed_group_can_aggregate_two_campus_dashboards(): void
    {
        $first = $this->student(1, '跨校王小明', '0912888000');
        $second = $this->student(2, '跨校王小明', '0912888000');
        $firstClass = $this->course($first->id, 8);
        $secondClass = $this->course($second->id, 6);

        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($first->id, $second->id, null, 'super_admin', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);

        $login = $this->postJson('/api/v1/parent/login', [
            'Name' => '跨校王小明',
            'Phone' => '0912888000',
        ])->assertOk();

        $dashboard = $this->getJson('/api/v1/parent/dashboard?scope=all', [
            'Authorization' => 'Bearer ' . $login->json('token'),
        ])->assertOk();

        $dashboard->assertJsonPath('identity_group_id', $group->id);
        $dashboard->assertJsonPath('active_scope', 'all');
        $this->assertCount(2, $dashboard->json('enrollments'));
        $this->assertEqualsCanonicalizing([$firstClass->ID, $secondClass->ID], collect($dashboard->json('classes'))->pluck('id')->all());
        $this->assertEqualsCanonicalizing([1, 2], collect($dashboard->json('classes'))->pluck('campus_id')->all());
    }

    public function test_parent_total_follows_campus_selection_and_each_bills_own_student(): void
    {
        $first = $this->student(1, '跨校帳單測試', '0900004986');
        $second = $this->student(2, '跨校帳單測試', '0900004986');
        $a = $this->course($first->id, 8);
        $b = $this->course($second->id, 6);
        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($first->id, $second->id, null, 'super_admin', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);
        foreach ([[$first, $a, 3200], [$second, $b, 4000], [$first, $b, 5100]] as [$owner, $course, $total]) {
            Invoice::create(['StudentID' => $owner->id, 'StudentClassID' => $course->ID,
                'IssueDate' => now()->toDateString(), 'TotalAmount' => $total, 'PaidAmount' => 0, 'Status' => 'unpaid']);
        }
        $login = $this->postJson('/api/v1/parent/login', ['Name' => '跨校帳單測試', 'Phone' => '0900004986'])->assertOk();
        $headers = ['Authorization' => 'Bearer ' . $login->json('token')];
        $this->getJson('/api/v1/parent/dashboard?scope=all', $headers)->assertOk()
            ->assertJsonCount(2, 'invoices')->assertJsonPath('amount_due', 7200)->assertJsonPath('amount_due_count', 2);
        foreach ([1 => 3200, 2 => 4000] as $campus => $due) {
            $this->getJson('/api/v1/parent/dashboard?scope=campus&campus_id=' . $campus, $headers)->assertOk()
                ->assertJsonCount(1, 'invoices')->assertJsonPath('amount_due', $due)
                ->assertJsonPath('invoices.0.campus_id', $campus)->assertJsonPath('invoices.0.amount_due', $due);
        }
    }

    public function test_pending_makeups_require_the_logged_in_child_and_selected_campus_even_in_actions_mode(): void
    {
        $first = $this->student(1, '跨校補課測試', '0900006224');
        $second = $this->student(2, '跨校補課測試', '0900006224');
        $caseIds = [];
        foreach ([$first, $second] as $student) {
            $course = $this->course($student->id, 6);
            $lesson = ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => now()->subDay()->toDateString(),
                'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'leave_requested',
            ]);
            $caseIds[$student->CampusID] = ExceptionWorkflow::create([
                'source_key' => 'parent_leave:class_session:'.$lesson->id, 'student_id' => $student->id,
                'student_class_id' => $course->ID, 'campus_id' => $student->CampusID,
                'class_session_id' => $lesson->id, 'type' => 'student_leave', 'status' => 'parent_choosing',
            ])->id;
        }
        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($first->id, $second->id, null, 'super_admin', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);
        $login = $this->postJson('/api/v1/parent/login', ['Name' => '跨校補課測試', 'Phone' => '0900006224'])->assertOk();
        $headers = ['Authorization' => 'Bearer '.$login->json('token')];
        $get = fn (string $scope) => $this->getJson('/api/v1/parent/dashboard?scope='.$scope, $headers)->assertOk();
        $read = $get('all')->assertJsonCount(2, 'enrollments')->assertJsonPath('pending_makeups', []);
        $campus = (int) $read->json('student.campus_id');
        $service->setMode($group->id, StudentIdentityService::MODE_ACTIONS, null);
        foreach (['all', 'campus&campus_id='.$campus] as $scope) {
            $get($scope)->assertJsonCount(1, 'pending_makeups')
                ->assertJsonPath('pending_makeups.0.id', $caseIds[$campus])
                ->assertJsonPath('pending_makeups.0.campus_id', $campus);
        }
        $get('campus&campus_id='.(3 - $campus))->assertJsonPath('pending_makeups', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);
        $get('all')->assertJsonPath('pending_makeups', []);
    }

    public function test_pending_offers_are_one_scoped_read_regardless_of_parent_schedule_order_or_day(): void
    {
        $student = $this->student(1, '待選補課測試', '0900006225');
        $course = $this->course($student->id, 32);
        $ids = [];
        for ($i = 0; $i < 23; $i++) {
            $lesson = ClassSession::create([
                'StudentClassID' => $course->ID, 'SessionDate' => now()->subDays(11)->addDays($i)->toDateString(),
                'StartTime' => '16:00', 'EndTime' => '17:00', 'Status' => 'leave_requested',
            ]);
            $ids[] = ExceptionWorkflow::create([
                'source_key' => 'parent_leave:class_session:'.$lesson->id, 'student_id' => $student->id,
                'student_class_id' => $course->ID, 'campus_id' => 1, 'class_session_id' => $lesson->id,
                'type' => 'student_leave', 'status' => 'parent_choosing',
            ])->id;
        }
        $courses = collect([[
            'id' => $course->ID, 'student_id' => $student->id, 'schedule_mode' => 'count',
            'campus_id' => 1, 'campus_name' => '測試學校', 'subject' => '數學',
        ]]);
        $reader = app(ParentPendingMakeups::class);
        $this->assertQueryCountAtMost(0, fn () => $this->assertSame([], $reader->forDashboard($student->id + 1, $courses)));
        $this->assertSame([], $reader->forDashboard($student->id, $courses->map(fn ($c) => array_merge($c, ['campus_id' => 2]))));
        $this->seed = (int) (getenv('ERIS_SEED') ?: 622403);
        $this->limitTo(24)->forAll(Generators::choose(0, 23), Generators::choose(0, 23))
            ->then(function (int $closed, int $escalated) use ($reader, $student, $ids, $courses) {
                ExceptionWorkflow::whereIn('id', $ids)->update(['closed_at' => null, 'status' => 'parent_choosing']);
                ExceptionWorkflow::whereIn('id', array_slice($ids, 0, $closed))->update(['closed_at' => now()]);
                ExceptionWorkflow::whereIn('id', array_slice(array_reverse($ids), 0, $escalated))->update(['status' => 'escalated']);
                $expected = array_slice($ids, $closed, max(0, count($ids) - $closed - $escalated));
                $this->assertQueryCountAtMost(1, function () use ($reader, $student, $courses, $expected) {
                    $rows = $reader->forDashboard($student->id, $courses);
                    $this->assertSame($expected, array_column($rows, 'id'));
                });
            });
    }

    public function test_pending_read_outage_keeps_the_rest_of_the_parent_dashboard_available(): void
    {
        $student = $this->student(1, '補課讀取測試', '0900006226');
        $this->course($student->id, 3);
        $login = $this->postJson('/api/v1/parent/login', ['Name' => '補課讀取測試', 'Phone' => '0900006226'])->assertOk();
        $headers = ['Authorization' => 'Bearer '.$login->json('token')];
        $this->mock(ParentPendingMakeups::class)->shouldReceive('forDashboard')->once()
            ->andThrow(new \RuntimeException('internal synthetic failure'));
        $response = $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()
            ->assertJsonCount(1, 'classes')->assertJsonStructure(['pending_makeups'])->assertJsonPath('pending_makeups', null);
        $this->assertStringNotContainsString('internal synthetic failure', $response->getContent());
        $this->app->forgetInstance(ParentPendingMakeups::class);
        $this->getJson('/api/v1/parent/dashboard', $headers)->assertOk()->assertJsonPath('pending_makeups', []);
    }

    public function test_same_name_and_phone_without_confirmation_remains_ambiguous(): void
    {
        $this->student(1, '未確認王小明', '0912777000');
        $this->student(2, '未確認王小明', '0912777000');

        $this->postJson('/api/v1/parent/login', [
            'Name' => '未確認王小明',
            'Phone' => '0912777000',
        ])->assertStatus(409);
    }

    public function test_confirmed_group_with_different_parent_phones_does_not_aggregate(): void
    {
        $first = $this->student(1, '不同家長手機王', '0912111000');
        $second = $this->student(2, '不同家長手機王', '0912222000');
        $firstClass = $this->course($first->id, 8);
        $this->course($second->id, 6);
        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($first->id, $second->id, null, 'super_admin', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);

        $login = $this->postJson('/api/v1/parent/login', [
            'Name' => '不同家長手機王',
            'Phone' => '0912111000',
        ])->assertOk();
        $dashboard = $this->getJson('/api/v1/parent/dashboard?scope=all', [
            'Authorization' => 'Bearer ' . $login->json('token'),
        ])->assertOk();

        $this->assertNull($dashboard->json('identity_group_id'));
        $this->assertSame([$firstClass->ID], collect($dashboard->json('classes'))->pluck('id')->all());
    }

    public function test_cross_campus_leave_requires_actions_mode_and_uses_target_member(): void
    {
        $first = $this->student(1, '跨校請假王', '0912666000');
        $second = $this->student(2, '跨校請假王', '0912666000');
        $course = $this->course($second->id, 5);
        $session = ClassSession::create([
            'StudentClassID' => $course->ID,
            'SessionDate' => now()->addDay()->toDateString(),
            'StartTime' => '18:00',
            'EndTime' => '19:00',
            'Status' => 'scheduled',
        ]);

        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($first->id, $second->id, null, 'super_admin', []);
        $service->setMode($group->id, StudentIdentityService::MODE_READONLY, null);
        $readonlyLogin = $this->postJson('/api/v1/parent/login', ['Name' => '跨校請假王', 'Phone' => '0912666000'])->assertOk();
        $this->postJson('/api/v1/parent/sessions/' . $session->id . '/leave', [], [
            'Authorization' => 'Bearer ' . $readonlyLogin->json('token'),
        ])->assertStatus(403);

        $service->setMode($group->id, StudentIdentityService::MODE_ACTIONS, null);
        $actionsLogin = $this->postJson('/api/v1/parent/login', ['Name' => '跨校請假王', 'Phone' => '0912666000'])->assertOk();
        $this->postJson('/api/v1/parent/sessions/' . $session->id . '/leave', ['reason' => '測試'], [
            'Authorization' => 'Bearer ' . $actionsLogin->json('token'),
        ])->assertOk();
    }

    public function test_enrollment_branch_member_is_new_legacy_student_without_mutating_source(): void
    {
        $source = $this->student(1, '跨校報名王', '0912555000');
        $existingBranch = $this->student(2, '跨校報名王', '0912555000');
        $service = app(StudentIdentityService::class);
        $group = $service->linkStudents($source->id, $existingBranch->id, null, 'super_admin', []);

        $newMember = $service->createBranchMember($group->id, $source->id, 3, null, 'super_admin', []);

        $this->assertNotSame($source->id, $newMember->id);
        $this->assertSame(3, (int) $newMember->CampusID);
        $this->assertSame(1, (int) Student::find($source->id)->CampusID);
        $this->assertSame(3, $service->activeMembers($group->id)->count());
    }

    public function test_director_without_both_campus_permissions_cannot_link(): void
    {
        $first = $this->student(1, '權限王', '0912333000');
        $second = $this->student(2, '權限王', '0912333000');

        $this->expectException(ValidationException::class);
        app(StudentIdentityService::class)->linkStudents($first->id, $second->id, null, 'director', [1]);
    }

    private function student(int $campusId, string $name, string $phone): Student
    {
        return Student::create([
            'name' => $name,
            'CampusID' => $campusId,
            'ClassID' => 1,
            'enable' => 1,
            'Phone' => $phone,
        ]);
    }

    private function course(int $studentId, int $remaining): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 1,
            'by1' => 1,
            'StartDate' => '2026-08-01',
            'EndDate' => '2026-09-01',
            'Charge' => 1000,
            'TotalHours' => 1,
            'Paid' => 0,
            'Rate' => 1000,
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => $remaining,
            'RemainingSessions' => $remaining,
            'UsedSessions' => 0,
            'ClassType' => 'one_on_one',
            'MDate' => now(),
        ]);
    }
}
