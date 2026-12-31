<?php

namespace Tests\Feature;

use App\Models\AdmissionInquiry;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdmissionInquiryApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_flag_off_hides_public_and_staff_endpoints(): void
    {
        config(['perfflags.admissions_funnel_v1' => false]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertNotFound();
        $token = $this->directorToken((int) $campus->id);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/admission-inquiries')
            ->assertNotFound();
    }

    public function test_public_submit_is_generic_and_deduplicated(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $payload = $this->payload($campus->id);
        $this->postJson('/api/v1/admission-inquiries', $payload)->assertStatus(202)->assertJsonMissing(['id', 'parent_phone', 'student_name']);
        $this->postJson('/api/v1/admission-inquiries', $payload)->assertStatus(202);
        $this->assertSame(1, AdmissionInquiry::count());
        $row = AdmissionInquiry::first();
        $this->assertSame('王小明', $row->student_name);
        $this->assertNotSame('0912-345-678', (string) $row->getRawOriginal('parent_phone'));
        $this->assertDatabaseHas('security_audit_events', [
            'event_type' => 'admission_inquiry.submit',
            'outcome' => 'success',
        ]);
    }

    public function test_list_masks_pii_and_filters_status(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $token = $this->directorToken((int) $campus->id);
        $list = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/admission-inquiries?campus_id=' . $campus->id)
            ->assertOk()
            ->json('data.0');
        $this->assertSame('王***', $list['student_name']);
        $this->assertStringEndsWith('5678', $list['parent_phone']);
        $this->assertStringNotContainsString('0912345678', $list['parent_phone']);
        $this->assertSame('claim', $list['next_action']);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/admission-inquiries?campus_id=' . $campus->id . '&status=contacted')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    private function addInquiry(int $campusId, int $index, string $received, array $changes = []): AdmissionInquiry
    {
        return AdmissionInquiry::forceCreate($changes + [
            'created_at' => Carbon::parse($received, 'Asia/Taipei'),
            'campus_id' => $campusId, 'status' => AdmissionInquiry::STATUS_NEW,
            'student_name' => '王同學', 'parent_name' => '測試家長', 'parent_phone' => '0912345678',
            'parent_phone_hash' => hash('sha256', 'phone-'.$index),
            'student_name_hash' => hash('sha256', 'student-'.$index),
            'grade' => 'J1', 'subject' => 'English', 'consent_at' => now(),
        ]);
    }

    // #6223 — one inquiry can be due for follow-up and still have no owner.
    public function test_queue_work_is_confirmed_by_the_server_across_midnight_filters_and_campuses(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $this->travelTo(Carbon::parse('2026-12-13 23:59:59', 'Asia/Taipei'));
        $campus = (int) Campus::factory()->create(['active' => true])->id;
        $other = (int) Campus::factory()->create(['active' => true])->id;
        $token = $this->directorToken($campus);
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $created = '2026-12-13 13:00:00';
        $yesterday = ['follow_up_at' => '2026-12-12 00:00:00'];
        $today = $this->addInquiry($campus, 1, $created, [
            'status' => AdmissionInquiry::STATUS_CONTACTED, 'follow_up_at' => '2026-12-14 00:00:00',
        ]);
        $late = $this->addInquiry($campus, 2, $created, ['assigned_to' => User::query()->where('Name', '招生主任')->firstOrFail()->id] + $yesterday);
        $free = $this->addInquiry($campus, 3, $created);
        $this->addInquiry($campus, 4, $created, ['status' => AdmissionInquiry::STATUS_ENROLLED] + $yesterday);
        $this->addInquiry($campus, 5, $created, ['status' => AdmissionInquiry::STATUS_LOST] + $yesterday);
        $this->addInquiry($other, 6, $created, $yesterday);
        $url = '/api/v1/admission-inquiries?campus_id='.$campus;
        $this->getJson($url.'&work=due')->assertOk()->assertJsonPath('work_filter', 'due')
            ->assertJsonPath('follow_up_through', '2026-12-13')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $late->id);

        $this->travelTo(Carbon::parse('2026-12-14 00:00:00', 'Asia/Taipei'));
        $all = $this->getJson($url)->assertOk()->assertJsonPath('work_filter', '')
            ->assertJsonPath('total', 5)->assertJsonPath('summary', ['this_week' => 0, 'due' => 2, 'unclaimed' => 2]);
        $this->getJson($url.'&work=due&per_page=1&page=4')->assertOk()
            ->assertJsonPath('follow_up_through', '2026-12-14')->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2)->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', $today->id)->assertJsonPath('summary', $all->json('summary'));
        $unclaimed = $this->getJson($url.'&work=unclaimed')->assertOk()->assertJsonPath('work_filter', 'unclaimed')
            ->assertJsonPath('summary', $all->json('summary'))->assertJsonPath('total', 2);
        $this->assertSame([$free->id, $today->id], array_column($unclaimed->json('data'), 'id'));
        $this->getJson($url.'&status=new&work=due')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $late->id)->assertJsonPath('summary.due', 1);
        $this->getJson($url.'&status=lost&work=unclaimed')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url.'&work=unrecognized')->assertStatus(422);
        $this->getJson('/api/v1/admission-inquiries?campus_id='.$other.'&work=due')
            ->assertOk()->assertJsonPath('total', 0)->assertJsonCount(0, 'data');
        $this->assertNull($today->fresh()->assigned_to);
        $this->assertSame(AdmissionInquiry::STATUS_CONTACTED, $today->fresh()->status);
        config(['perfflags.admissions_funnel_v1' => false]);
        $this->getJson($url.'&work=due')->assertNotFound();
    }

    public function test_queue_totals_and_follow_ups_cover_all_pages_with_stable_order_and_masking(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $this->travelTo(Carbon::parse('2026-12-14 10:00:00', 'Asia/Taipei'));
        $campusId = (int) Campus::factory()->create(['active' => true])->id;
        $token = $this->directorToken($campusId);
        $ids = [];
        for ($i = 1; $i <= 51; $i++) {
            $ids[] = $this->addInquiry($campusId, $i, '2026-12-14 00:00:00', [
                'follow_up_at' => $i === 1 ? '2026-12-14 00:00:00' : '2026-12-15 00:00:00',
            ])->id;
        }

        $url = '/api/v1/admission-inquiries?campus_id='.$campusId;
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $first = $this->getJson($url.'&per_page=200')->assertOk()
            ->assertJsonCount(50, 'data')->assertJsonPath('total', 51)->assertJsonPath('last_page', 2)
            ->assertJsonPath('summary.this_week', 51)->assertJsonPath('summary.unclaimed', 51)
            ->assertJsonPath('summary.due', 1);
        $this->getJson($url.'&work=due')->assertOk()->assertJsonPath('work_filter', 'due')
            ->assertJsonCount(1, 'data')->assertJsonPath('total', 1)->assertJsonPath('last_page', 1)
            ->assertJsonPath('summary', $first->json('summary'))->assertJsonPath('data.0.id', $ids[0])
            ->assertJsonPath('data.0.student_name', '王***')->assertJsonPath('data.0.parent_phone', '******5678');
        $second = $this->getJson($url.'&page=2')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('current_page', 2)
            ->assertJsonPath('data.0.student_name', '王***')
            ->assertJsonPath('data.0.parent_phone', '******5678')
            ->assertJsonPath('summary', $first->json('summary'));
        $this->assertSame(array_reverse($ids), array_merge(
            array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')
        ));
        $this->getJson($url.'&per_page=0')->assertOk()->assertJsonPath('per_page', 1);
        $this->getJson($url.'&page=2&status=new')->assertOk()->assertJsonPath('current_page', 2);
        AdmissionInquiry::whereKey($ids[0])->update(['status' => AdmissionInquiry::STATUS_ENROLLED]);
        $this->getJson($url.'&page=2&status=new')->assertOk()->assertJsonPath('current_page', 1)
            ->assertJsonCount(50, 'data')->assertJsonPath('summary.this_week', 51)
            ->assertJsonPath('summary.unclaimed', 50)->assertJsonPath('summary.due', 0);
    }

    public function test_week_starts_at_taipei_monday_and_uses_the_same_staff_scope_including_empty_scope(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $this->travelTo(Carbon::parse('2026-12-14 00:01:00', 'Asia/Taipei'));
        $a = (int) Campus::factory()->create(['active' => true])->id;
        $b = (int) Campus::factory()->create(['active' => true])->id;
        $token = $this->directorToken($a);
        $this->addInquiry($a, 1, '2026-12-13 23:59:59', ['follow_up_at' => '2026-12-13']);
        $this->addInquiry($a, 2, '2026-12-14 00:00:00', [
            'status' => AdmissionInquiry::STATUS_LOST, 'follow_up_at' => '2026-12-14',
        ]);
        $this->addInquiry($a, 3, '2026-12-14 00:00:01', [
            'status' => AdmissionInquiry::STATUS_CONTACTED,
            'assigned_to' => UserCampus::where('CampusID', $a)->value('UserID'),
        ]);
        $this->addInquiry($b, 4, '2026-12-14 00:00:00', ['follow_up_at' => '2026-12-14']);

        $url = '/api/v1/admission-inquiries';
        $this->withHeaders(['Authorization' => "Bearer {$token}"]);
        $this->getJson($url)->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('summary', ['this_week' => 2, 'due' => 1, 'unclaimed' => 1]);
        $this->getJson($url.'?status=lost')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('summary', ['this_week' => 2, 'due' => 0, 'unclaimed' => 0]);
        $this->getJson($url.'?campus_id='.$b)->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('summary', ['this_week' => 0, 'due' => 0, 'unclaimed' => 0]);

        $request = \Illuminate\Http\Request::create($url, 'GET', ['campus_id' => $a]);
        $request->attributes->add(['auth_role' => 'director', 'auth_campus_ids' => []]);
        $response = app(\App\Http\Controllers\AdmissionInquiryController::class)
            ->index($request, app(\App\Services\AdmissionInquiryService::class))->getData(true);
        $this->assertSame([], $response['data']);
        $this->assertSame(['this_week' => 0, 'due' => 0, 'unclaimed' => 0], $response['summary']);
    }

    public function test_director_cannot_read_another_campus_inquiry(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campusA = Campus::factory()->create(['active' => true]);
        $campusB = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campusB->id, '李家長', '0987654321', '李小華', 'J1', 'English'))->assertStatus(202);
        $token = $this->directorToken((int) $campusA->id);
        $id = AdmissionInquiry::query()->value('id');
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson("/api/v1/admission-inquiries/{$id}")->assertForbidden();
    }

    public function test_owner_follow_up_and_history_are_visible_in_detail(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $token = $this->directorToken((int) $campus->id);
        $owner = User::query()->where('Name', '招生主任')->latest('id')->firstOrFail();

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/claim")
            ->assertOk()
            ->assertJsonPath('owner_id', $owner->id);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/follow-up", [
                'follow_up_at' => '2026-09-15',
                'staff_notes' => '已通話，等待家長確認時段',
            ])->assertOk();

        $detail = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/admission-inquiries/{$inquiry->id}")
            ->assertOk()
            ->json();
        $this->assertSame($owner->id, $detail['owner_id']);
        $this->assertSame('2026-09-15', Carbon::parse($detail['follow_up_at'])->setTimezone('Asia/Taipei')->toDateString());
        $this->assertContains('owner_assigned', array_column($detail['history'], 'reason_code'));
        $this->assertContains('follow_up_saved', array_column($detail['history'], 'reason_code'));
    }

    public function test_teacher_cannot_manage_inquiries(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $teacher = User::create([
            'LoginName' => 'admission-teacher-deny-' . uniqid() . '@example.com',
            'Name' => '無權老師', 'PSW' => 'secret', 'type' => 'T', 'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $teacher->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson('/api/v1/admission-inquiries?campus_id=' . $campus->id)
            ->assertForbidden();
    }

    public function test_invalid_state_transitions_are_rejected(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $token = $this->directorToken((int) $campus->id);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/trial-result", ['trial_result' => 'attended'])
            ->assertStatus(422);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/enroll", ['student_class_id' => 1])
            ->assertStatus(422);
    }

    public function test_trial_handoff_creates_one_student_and_is_idempotent(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        Carbon::setTestNow(Carbon::parse('2026-09-04 10:00:00', 'Asia/Taipei'));
        $campus = Campus::factory()->create(['active' => true]);
        $teacher = User::create(['LoginName' => 'admission-teacher-' . uniqid() . '@example.com', 'Name' => '試聽老師', 'PSW' => 'secret', 'type' => 'T', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id, '陳家長', '0911222333', '陳小安'))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $token = $this->directorToken((int) $campus->id);
        $payload = ['teacher_id' => $teacher->id, 'trial_date' => '2026-09-12', 'start_time' => '23:00', 'duration_minutes' => 30];
        $trialLockQueries = [];
        DB::listen(static function ($query) use (&$trialLockQueries): void {
            $sql = strtolower((string) $query->sql);
            if (str_contains($sql, 'admission_inquiries') && str_contains($sql, 'for update')) {
                $trialLockQueries[] = $sql;
            }
        });
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/v1/admission-inquiries/{$inquiry->id}/trial", $payload)->assertCreated();
        $this->assertNotEmpty($trialLockQueries, 'Trial handoff must lock the inquiry before creating the trial student.');
        $this->assertSame(1, Student::where('name', '陳小安')->count());
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/v1/admission-inquiries/{$inquiry->id}/trial", $payload)->assertOk();
        $this->assertSame(1, Student::where('name', '陳小安')->count());
        $this->assertSame('trial_scheduled', $inquiry->fresh()->status);
        Carbon::setTestNow();
    }

    public function test_a_missed_trial_can_be_booked_again_for_the_same_student_after_reopening(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        Carbon::setTestNow(Carbon::parse('2026-09-04 10:00:00', 'Asia/Taipei'));
        $campus = Campus::factory()->create(['active' => true]);
        $teacher = User::create(['LoginName' => 'admission-teacher-' . uniqid() . '@example.com', 'Name' => '試聽老師', 'PSW' => 'secret', 'type' => 'T', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campus->id, 'UserID' => $teacher->id, 'Admin' => 0, 'Approved' => 1]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id, '陳家長', '0911222333', '陳小安'))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $send = fn (string $step, array $body = []) => $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken((int) $campus->id)])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/{$step}", $body);
        $trial = ['teacher_id' => $teacher->id, 'trial_date' => '2026-09-12', 'start_time' => '18:00', 'duration_minutes' => 90];

        $first = (int) $send('trial', $trial)->assertCreated()->json('student_class_id');
        $send('trial-result', ['trial_result' => 'cancelled'])->assertOk();
        $send('lost')->assertOk();
        $send('follow-up', ['reopen' => true])->assertOk()->assertJsonPath('status', 'contacted');
        $second = (int) $send('trial', $trial)->assertCreated()->json('student_class_id'); // the very same slot
        $send('trial', $trial)->assertOk()->assertJsonPath('student_class_id', $second); // a retry books nothing more
        $this->assertSame([$second], DB::table('ClassSession')->whereIn('StudentClassID', [$first, $second])->where('Status', 'scheduled')->pluck('StudentClassID')->map('intval')->all());

        $this->assertNotSame($first, $second);
        $this->assertSame(1, Student::where('name', '陳小安')->count());
        $this->assertSame(['trial_scheduled', $second, null], [$inquiry->fresh()->status, $inquiry->fresh()->trial_student_class_id, $inquiry->fresh()->trial_result]);
        Carbon::setTestNow();
    }

    public function test_enrollment_link_reuses_same_student_and_is_idempotent(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id, '林家長', '0911000111', '林小宇'))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $student = Student::create([
            'name' => '林小宇', 'CampusID' => $campus->id, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ]);
        $trial = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => 1, 'ClassType' => 'trial', 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-09-01', 'SessionCount' => 1, 'SessionDuration' => 120,
            'RemainingSessions' => 0, 'UsedSessions' => 1, 'TotalHours' => 2,
            'Charge' => 0, 'Paid' => 0, 'Rate' => 800, 'Stop' => 1,
            'closed_reason' => 'converted_trial', 'MDate' => now(),
            'ScheduleMode' => 'count', 'week' => 2, 'time' => '16:00:00',
        ]);
        $formal = StudentClass::create([
            'StudentID' => $student->id, 'GradeID' => 1, 'SubjectID' => 1,
            'TeacherID' => 1, 'ClassType' => 'one_on_one', 'by1' => 1, 'Period' => 4,
            'StartDate' => '2026-09-08', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 8, 'UsedSessions' => 0, 'TotalHours' => 16,
            'Charge' => 0, 'Paid' => 0, 'Rate' => 800, 'Stop' => 0,
            'MDate' => now(), 'ScheduleMode' => 'count', 'week' => 2, 'time' => '16:00:00',
        ]);
        $trial->trial_converted_to_id = $formal->ID;
        $trial->save();
        $inquiry->update([
            'status' => AdmissionInquiry::STATUS_TRIAL_COMPLETED,
            'trial_result' => 'attended',
            'student_id' => $student->id,
            'trial_student_class_id' => $trial->ID,
            'trial_completed_at' => now(),
        ]);
        $token = $this->directorToken((int) $campus->id);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/enroll", ['student_class_id' => $formal->ID])
            ->assertOk()
            ->assertJsonPath('student_id', $student->id);
        $this->assertSame(1, Student::where('name', '林小宇')->count());
        $this->assertSame('enrolled', $inquiry->fresh()->status);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/enroll", ['student_class_id' => $formal->ID])
            ->assertOk();
        $this->assertSame(1, Student::where('name', '林小宇')->count());
    }

    public function test_mark_lost_is_terminal_and_idempotent(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $token = $this->directorToken((int) $campus->id);
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/lost", ['staff_notes' => '家長暫不試聽'])
            ->assertOk()
            ->assertJsonPath('status', 'lost');
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/lost", [])
            ->assertOk();
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/admission-inquiries/{$inquiry->id}/contact", [])
            ->assertStatus(422);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function stepsBeforeClosing(): array
    {
        return [
            'never contacted' => [[], 'new'],
            'contacted' => [['status' => 'contacted', 'contacted_at' => '2026-12-01 10:00:00'], 'contacted'],
            'trial done without a recorded call' => [['status' => 'trial_completed', 'trial_completed_at' => '2026-12-02 10:00:00', 'trial_result' => 'attended'], 'trial_completed'],
        ];
    }

    /** @dataProvider stepsBeforeClosing */
    public function test_a_closed_inquiry_reopens_at_the_step_it_was_closed_from(array $before, string $step): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $other = Campus::factory()->create(['active' => true]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $inquiry = AdmissionInquiry::firstOrFail();
        $inquiry->update($before);
        $mine = ['Authorization' => 'Bearer ' . $this->directorToken((int) $campus->id)];
        $url = "/api/v1/admission-inquiries/{$inquiry->id}";

        $this->withHeaders($mine)->postJson("{$url}/lost", ['staff_notes' => '先不考慮'])->assertOk();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->directorToken((int) $other->id)])->postJson("{$url}/follow-up", ['reopen' => true])->assertForbidden();
        $this->withHeaders($mine)->postJson("{$url}/follow-up", ['follow_up_at' => '2027-01-05'])->assertStatus(422); // an old tab saving a date
        $this->assertSame('lost', $inquiry->fresh()->status);

        $this->withHeaders($mine)->postJson("{$url}/follow-up", ['reopen' => true])->assertOk()->assertJsonPath('status', $step);
        $after = $inquiry->fresh();
        $this->assertSame($step, $after->status);
        $this->assertSame('先不考慮', $after->staff_notes);
        $this->assertSame(now()->toDateString(), $after->follow_up_at->toDateString()); // listed as due today
        $this->withHeaders($mine)->postJson("{$url}/follow-up", ['reopen' => true, 'follow_up_at' => '2027-01-05'])->assertOk()->assertJsonPath('status', $step);
        $this->assertSame('2027-01-05', $inquiry->fresh()->follow_up_at->toDateString());
        $reasons = array_column($this->withHeaders($mine)->getJson($url)->assertOk()->json('history'), 'reason_code');
        $this->assertSame(1, count(array_keys($reasons, 'reopened', true)));
    }

    public function test_a_closed_inquiry_reopens_when_the_parent_sends_the_form_again(): void
    {
        config(['perfflags.admissions_funnel_v1' => true]);
        $campus = Campus::factory()->create(['active' => true]);
        $first = $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202)->json();
        $inquiry = AdmissionInquiry::firstOrFail();
        $inquiry->update(['status' => 'lost']);

        $again = $this->postJson('/api/v1/admission-inquiries', ['subject' => 'English', 'grade' => 'P6', 'preferred_slots' => ['週日下午']] + $this->payload($campus->id))->assertStatus(202)->json();

        $this->assertSame($first, $again); // the public answer never says that an inquiry already existed
        $this->assertSame(1, AdmissionInquiry::count());
        $after = $inquiry->fresh();
        $this->assertSame(['new', 'English', 'P6', ['週日下午'], '測試國小'], [$after->status, $after->subject, $after->grade, $after->preferred_slots, $after->school_name]);

        // After an attended trial: the same subject may enrol, another subject needs its own trial.
        $attended = ['status' => 'lost', 'contacted_at' => now(), 'trial_result' => 'attended', 'trial_student_class_id' => 77];
        foreach ([['English', 'trial_completed', 'attended'], ['Math', 'contacted', null]] as [$subject, $status, $result]) {
            $inquiry->fresh()->update($attended);
            $this->postJson('/api/v1/admission-inquiries', ['subject' => $subject] + $this->payload($campus->id))->assertStatus(202);
            $this->assertSame([$status, $result, $subject], [$inquiry->fresh()->status, $inquiry->fresh()->trial_result, $inquiry->fresh()->subject]);
        }

        $inquiry->fresh()->update(['status' => 'enrolled', 'enrolled_at' => now()]);
        $this->postJson('/api/v1/admission-inquiries', $this->payload($campus->id))->assertStatus(202);
        $this->assertSame('enrolled', $inquiry->fresh()->status);
    }

    private function payload(
        int $campusId,
        string $parentName = '王家長',
        string $phone = '0912-345-678',
        string $studentName = '王小明',
        string $grade = 'P5',
        string $subject = 'Math'
    ): array {
        return [
            'campus_id' => $campusId,
            'parent_name' => $parentName,
            'parent_phone' => $phone,
            'student_name' => $studentName,
            'grade' => $grade,
            'school_name' => '測試國小',
            'subject' => $subject,
            'preferred_slots' => ['週六上午'],
            'consent' => 'yes',
        ];
    }

    private function directorToken(int $campusId): string
    {
        $director = User::create(['LoginName' => 'admission-director-' . uniqid() . '@example.com', 'Name' => '招生主任', 'PSW' => 'secret', 'type' => 'A', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);
        return $token;
    }
}
