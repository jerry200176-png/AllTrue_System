<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\ClassSession;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\StudentClassPricingAmendment;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\Billing\ContractRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentClassPurchaseBatchTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_batch_creates_separate_unpaid_course_without_merging_source(): void
    {
        $token = $this->createDirectorToken([1], 'director-purchase@example.com');

        $student = Student::create([
            'name' => '加購學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $source = $this->createStudentClass($student->id, [
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
            'Paid' => 1,
            'Rate' => 500,
            'SessionDuration' => 120,
            'Charge' => 4000,
            'StartDate' => '2026-03-01',
            'week' => 2,
            'time' => '20:00:00',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", [
            'sessions' => 6,
            'start_date' => '2026-04-07',
            'mode' => 'new_purchase',
        ]);

        $res->assertCreated()
            ->assertJsonPath('mode', 'new_purchase')
            ->assertJsonPath('new_course.session_count', 6)
            ->assertJsonPath('new_course.remaining_sessions', 6)
            ->assertJsonPath('new_course.created_sessions', 6)
            ->assertJsonPath('new_course.first_session_date', '2026-04-07')
            ->assertJsonPath('new_course.last_session_date', '2026-05-12');

        $source->refresh();
        $this->assertSame(8, (int) $source->SessionCount);
        $this->assertSame(1, (int) $source->RemainingSessions);
        $this->assertSame(1, (int) $source->Paid);

        $newId = (int) $res->json('new_course.id');
        $newCourse = StudentClass::where('ID', $newId)->first();
        $this->assertNotNull($newCourse);
        $this->assertSame(6, (int) $newCourse->SessionCount);
        $this->assertSame(6, (int) $newCourse->RemainingSessions);
        $this->assertSame(0, (int) $newCourse->Paid);
        $this->assertStringStartsWith('2026-04-07', (string) $newCourse->StartDate);
        $this->assertSame(3000, (int) $newCourse->Charge);

        // ClassSession rows must be created for the new course
        $sessionRows = ClassSession::where('StudentClassID', $newId)
            ->orderBy('SessionDate')
            ->get();
        $this->assertCount(6, $sessionRows);
        // First session on start_date (2026-04-07, a Monday — fallback uses start_date DOW)
        $this->assertStringStartsWith('2026-04-07', (string) $sessionRows[0]->SessionDate);
        $this->assertSame('scheduled', (string) $sessionRows[0]->Status);
        // All sessions should have the inherited time
        $this->assertStringStartsWith('20:00', (string) $sessionRows[0]->StartTime);
    }

    public function test_director_can_verify_the_renewal_source_and_cannot_reuse_its_preview(): void
    {
        [$token, $source] = $this->hourlySource(['SessionDuration' => 60, 'Charge' => 1000, 'SessionCount' => 1, 'UsedSessions' => 0]);
        $index = "/api/v1/student-classes?campus_id=1&student_id={$source->StudentID}&course_id={$source->ID}";
        $page = $this->withToken($token)->getJson($index)->assertOk()->json();
        $rows = $page['data'] ?? $page;
        $this->assertCount(1, $rows);
        $this->assertSame((int) $source->StudentID, $rows[0]['student_id']);
        $this->assertSame(1, (int) $rows[0]['student']['CampusID']);
        $this->assertSame('paid', $rows[0]['payment_status']);
        $this->assertSame('ok', $rows[0]['usage_balance_status'] ?? 'ok');

        $count = StudentClass::count();
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($token)->postJson("$base/renewal-preview", [
            'mode' => 'purchase_batch', 'sessions' => 2, 'start_date' => '2026-06-01',
        ])->assertOk()->assertJsonMissingPath('source_course.billing_campus_id')
            ->assertJsonPath('source_course.id', (int) $source->ID);
        $payload = ['sessions' => 2, 'start_date' => '2026-06-01', 'teacher_id' => (int) $source->TeacherID];
        $preview = $this->withToken($token)->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)
            ->assertOk()->assertJsonPath('source_course.billing_campus_id', 1)
            ->assertJsonPath('source_course.student_id', (int) $source->StudentID)
            ->assertJsonPath('source_course.id', (int) $source->ID)
            ->assertJsonPath('source_course.schedule_mode', 'count')
            ->assertJsonPath('proposed_course.teacher_id', (int) $source->TeacherID);
        $this->assertSame($count, StudentClass::count());
        $body = ['mode' => 'purchase_batch', 'payload' => $payload,
            'preview_id' => $preview->json('preview_id'), 'state_hash' => $preview->json('state_hash')];
        $this->withToken($token)->postJson("$base/renewal-confirm", $body)->assertSuccessful()
            ->assertJsonPath('source_course.id', (int) $source->ID)
            ->assertJsonPath('new_course.teacher_id', (int) $source->TeacherID)
            ->assertJsonPath('new_course.paid', 0);
        $this->withToken($token)->postJson("$base/renewal-confirm", $body)->assertStatus(409);
        $this->assertSame($count + 1, StudentClass::count());
    }

    public function test_new_batch_uses_only_the_previewed_weekly_slots_without_moving_the_source(): void
    {
        [$token, $source] = $this->hourlySource([
            'week' => 1, 'time' => '10:00:00', 'SessionDuration' => 60, 'rate_unit' => 'hour',
        ]);
        $payload = [
            'mode' => 'purchase_batch', 'sessions' => 2, 'start_date' => '2026-06-01',
            'day_time_slots' => [
                ['day' => 3, 'start_time' => '14:30', 'duration_minutes' => 45],
                ['day' => 3, 'start_time' => '16:00', 'duration_minutes' => 75],
            ],
        ];
        $base = "/api/v1/student-classes/{$source->ID}";
        $preview = $this->withToken($token)->postJson("$base/renewal-preview", $payload)->assertOk();
        $confirmation = ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
            'state_hash' => $preview->json('state_hash')];
        $changed = $payload;
        $changed['day_time_slots'][1]['start_time'] = '16:15';
        $courseCount = StudentClass::count();
        $this->withToken($token)->postJson("$base/renewal-confirm", $confirmation + ['payload' => $changed])->assertConflict();
        $this->assertSame($courseCount, StudentClass::count());
        $receipt = $this->withToken($token)->postJson("$base/renewal-confirm", $confirmation + ['payload' => $payload])->assertCreated();
        $newId = $receipt->json('new_course.id');
        $sessions = ClassSession::where('StudentClassID', $newId)->orderBy('SessionDate')->orderBy('StartTime')->get();
        $this->assertCount(2, $sessions);
        $this->assertSame('2026-06-03', substr((string) $sessions[0]->SessionDate, 0, 10));
        $this->assertSame('14:30', substr((string) $sessions[0]->StartTime, 0, 5));
        $this->assertSame('15:15', substr((string) $sessions[0]->EndTime, 0, 5));
        $this->assertSame('2026-06-03', substr((string) $sessions[1]->SessionDate, 0, 10));
        $this->assertSame('16:00', substr((string) $sessions[1]->StartTime, 0, 5));
        $this->assertSame('17:15', substr((string) $sessions[1]->EndTime, 0, 5));
        $this->assertEquals(2000, $preview->json('proposed_course.charge'));
        $this->assertEquals(2000, StudentClass::findOrFail($newId)->Charge);
        $this->assertSame('10:00', substr((string) $source->fresh()->time, 0, 5));
    }

    public function test_selected_time_conflict_blocks_preview_and_purchase_without_creating_a_batch(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        $student = Student::create(['name' => '同時段測試學生', 'CampusID' => 1, 'ClassID' => 1,
            'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $date = now()->next('Wednesday')->toDateString();
        $other = $this->createStudentClass($student->id, ['TeacherID' => $source->TeacherID,
            'StartDate' => $date, 'week' => 3, 'time' => '14:30:00']);
        ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => $date,
            'StartTime' => '14:30', 'EndTime' => '15:30', 'Status' => 'scheduled']);
        $base = "/api/v1/student-classes/{$source->ID}";
        $payload = ['sessions' => 1, 'start_date' => $date,
            'day_time_slots' => [['day' => 3, 'start_time' => '14:45', 'duration_minutes' => 60]]];
        $courses = StudentClass::count();
        $this->withToken($token)->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertUnprocessable();
        $this->withToken($token)->postJson("$base/purchase-batch", $payload)->assertConflict()->assertJsonPath('code', 'renewal_slot_conflict');
        $this->assertSame($courses, StudentClass::count());
        $this->assertEquals(1, $source->fresh()->RemainingSessions);
    }

    public function test_renewal_preview_reports_student_conflict_with_another_teacher(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        $date = now()->next('Wednesday')->toDateString();
        $other = $this->createStudentClass($source->StudentID, ['TeacherID' => 187, 'SubjectID' => 2,
            'StartDate' => $date, 'week' => 3, 'time' => '14:00:00']);
        ClassSession::create(['StudentClassID' => $other->ID, 'SessionDate' => $date, 'StartTime' => '14:00',
            'EndTime' => '15:00', 'Status' => 'scheduled']);
        $payload = ['sessions' => 1, 'start_date' => $date,
            'day_time_slots' => [['day' => 3, 'start_time' => '14:30', 'duration_minutes' => 45]]];
        $base = "/api/v1/student-classes/{$source->ID}";
        $courses = StudentClass::count();
        foreach ([false, true] as $settled) {
            if ($settled) {
                $source->update(['Stop' => 1, 'Paid' => 1, 'RemainingSessions' => 0]);
            }
            $this->withToken($token)->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)
                ->assertUnprocessable()->assertJsonFragment(['code' => 'renewal_slot_conflict']);
            $this->withToken($token)->postJson("$base/purchase-batch", $payload)->assertConflict();
            $this->assertSame($courses, StudentClass::count());
        }
    }

    public function test_explicit_price_applies_only_to_the_new_standalone_batch(): void
    {
        $token = $this->createDirectorToken([1], 'director-renewal-price@example.com');
        $student = Student::create([
            'name' => '續課計價測試學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $source = $this->createStudentClass($student->id, [
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
            'Paid' => 1,
            'Rate' => 1000,
            'rate_unit' => 'session',
            'Charge' => 8000,
            'StartDate' => '2026-03-01',
            'week' => 2,
            'time' => '20:00:00',
        ]);
        $endpoint = "/api/v1/student-classes/{$source->ID}/purchase-batch";
        $payload = ['sessions' => 6, 'start_date' => '2026-04-07', 'mode' => 'new_purchase'];

        $response = $this->withToken($token)->postJson($endpoint, $payload + ['price_per_session' => 1200])
            ->assertCreated();
        $newCourse = StudentClass::findOrFail($response->json('new_course.id'));
        $this->assertSame(1200.0, (float) $newCourse->Rate);
        $this->assertSame(7200, (int) $newCourse->Charge);
        $this->assertSame(0, (int) $newCourse->Paid);
        $source->refresh();
        $this->assertSame(1000.0, (float) $source->Rate);
        $this->assertSame(8000, (int) $source->Charge);
        $this->assertSame(1, (int) $source->Paid);

        $this->withToken($token)->postJson($endpoint, $payload + ['price_per_session' => 1500])
            ->assertConflict()
            ->assertJsonPath('duplicate_course.id', $newCourse->ID);
    }

    public function test_renewal_preview_and_purchase_use_the_effective_agreement(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        StudentClassPricingAmendment::create(['student_class_id' => $source->ID, 'effective_from' => '2025-01-01',
            'rate' => 1450, 'rate_unit' => 'session', 'source_reference' => 'fixture', 'reason' => 'fixture']);
        $payload = ['sessions' => 6, 'start_date' => '2026-06-01', 'mode' => 'new_purchase'];
        $plan = app(ContractRenewal::class)->previewPurchaseBatch($source, $payload, 1, 'director');
        $this->assertEquals(8700, $plan['proposed_course']['charge']);
        $res = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", $payload)->assertCreated();
        $course = StudentClass::findOrFail($res->json('new_course.id'));
        $this->assertEquals(1450, $course->pricing_snapshot['agreed_session_rate']);
        $this->assertEquals(1450, $course->Rate);
        $this->assertEquals(8700, $course->Charge);
        $this->assertEquals(1000, $source->fresh()->Rate);
    }

    public function test_preview_confirm_preserves_override_and_agreement_on_the_next_batch(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session', 'Rate' => 950]);
        $base = "/api/v1/student-classes/{$source->ID}";
        $payload = ['mode' => 'purchase_batch', 'sessions' => 6, 'start_date' => '2026-06-01', 'price_per_session' => 1200];
        $preview = $this->withToken($token)->postJson("$base/renewal-preview", $payload)->assertOk();
        $preview->assertJsonPath('proposed_course.charge', 7200);
        $confirmation = ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'), 'state_hash' => $preview->json('state_hash')];
        $payload['price_per_session'] = 1000;
        $this->withToken($token)->postJson("$base/renewal-confirm", $confirmation + ['payload' => $payload])->assertConflict();
        $preview = $this->withToken($token)->postJson("$base/renewal-preview", $payload)->assertOk();
        $receipt = $this->withToken($token)->postJson("$base/renewal-confirm", [
            'mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'), 'state_hash' => $preview->json('state_hash'), 'payload' => $payload,
        ])->assertCreated();
        $first = StudentClass::findOrFail($receipt->json('new_course.id'));
        $this->assertEquals(6000, $first->Charge);
        $this->assertEquals(1000, $first->pricing_snapshot['agreed_session_rate']);
        $receipt = $this->withToken($token)->postJson("/api/v1/student-classes/{$first->ID}/purchase-batch",
            ['sessions' => 3, 'start_date' => '2026-08-03'])->assertCreated();
        $second = StudentClass::findOrFail($receipt->json('new_course.id'));
        $this->assertEquals(3000, $second->Charge);
        $this->assertEquals(1000, $second->pricing_snapshot['agreed_session_rate']);
    }

    public function test_next_batch_uses_the_exact_price_even_when_the_legacy_float_rounds_it(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        $first = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch",
            ['sessions' => 1, 'start_date' => '2026-06-01', 'price_per_session' => 1000.49999])->assertCreated();
        $batch = StudentClass::findOrFail($first->json('new_course.id'));
        $this->assertEquals(1000, $batch->Charge);
        $this->assertEquals(1000.49999, $batch->pricing_snapshot['agreed_session_rate']);
        $second = $this->withToken($token)->postJson("/api/v1/student-classes/{$batch->ID}/purchase-batch",
            ['sessions' => 1, 'start_date' => '2026-08-03'])->assertCreated();
        $this->assertEquals(1000, StudentClass::findOrFail($second->json('new_course.id'))->Charge);
        $batch->update(['Rate' => 1100]);
        $batch->update(['Rate' => 1000.5]);
        $this->assertNull($batch->fresh()->agreed_renewal_price);
    }

    public function test_package_member_uses_its_package_rate_even_if_the_original_batch_had_an_agreement(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        $receipt = $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch",
            ['sessions' => 1, 'start_date' => '2026-06-01', 'price_per_session' => 1000])->assertCreated();
        $batch = StudentClass::findOrFail($receipt->json('new_course.id'));
        $batch->update(['ClassType' => 'one_on_two']);
        $this->assertEquals(1000, $batch->fresh()->agreed_renewal_price);
        $batch->PackageID = 5;
        $batch->save();
        $this->assertNull($batch->fresh()->agreed_renewal_price);
        $batch->Rate = 1500;
        $batch->agreed_renewal_price = 1000;
        $preview = app(ContractRenewal::class)->previewPurchaseBatch($batch,
            ['sessions' => 2, 'start_date' => '2026-08-03'], 1, 'director');
        $this->assertEquals(3000, $preview['proposed_course']['charge']);
    }

    public function test_inherited_price_cannot_overflow_the_new_batch_charge(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session', 'Rate' => 5000000]);
        $base = "/api/v1/student-classes/{$source->ID}";
        $payload = ['sessions' => 500, 'start_date' => '2026-06-01'];
        $this->withToken($token)->postJson("$base/renewal-preview", $payload + ['mode' => 'purchase_batch'])->assertUnprocessable();
        $this->withToken($token)->postJson("$base/purchase-batch", $payload)->assertUnprocessable();
        $this->assertSame(1, StudentClass::where('StudentID', $source->StudentID)->count());
    }

    public function test_effective_hourly_agreement_rejects_a_per_lesson_price(): void
    {
        [$token, $source] = $this->hourlySource(['rate_unit' => 'session']);
        StudentClassPricingAmendment::create(['student_class_id' => $source->ID, 'effective_from' => '2025-01-01',
            'rate' => 800, 'rate_unit' => 'hour', 'source_reference' => 'fixture', 'reason' => 'fixture']);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch",
            ['sessions' => 6, 'start_date' => '2026-06-01', 'price_per_session' => 1200])->assertUnprocessable();
        $this->assertSame(1, StudentClass::where('StudentID', $source->StudentID)->count());
    }

    public function test_hourly_batch_rejects_a_per_session_price(): void
    {
        [$token, $source] = $this->hourlySource([]);
        $this->withToken($token)->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", [
            'sessions' => 3,
            'start_date' => '2026-05-25',
            'price_per_session' => 1200,
        ])->assertUnprocessable();
        $this->assertSame(1, StudentClass::where('StudentID', $source->StudentID)->count());
    }

    public function test_purchase_batch_rejects_split_mode(): void
    {
        $token = $this->createDirectorToken([1], 'director-repair@example.com');

        $student = Student::create([
            'name' => '修正學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $source = $this->createStudentClass($student->id, [
            'SessionCount' => 16,
            'RemainingSessions' => 10,
            'UsedSessions' => 6,
            'Paid' => 0,
            'Rate' => 500,
            'SessionDuration' => 60,
            'Charge' => 16000,
            'StartDate' => '2026-03-01',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", [
            'sessions' => 8,
            'start_date' => '2026-04-10',
            'mode' => 'split_existing',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['mode']);

        $source->refresh();
        $this->assertSame(16, (int) $source->SessionCount);
        $this->assertSame(10, (int) $source->RemainingSessions);
        $this->assertSame(6, (int) $source->UsedSessions);
        $this->assertSame(0, (int) $source->Paid);
        $this->assertSame(16000, (int) $source->Charge);
    }

    public function test_purchase_batch_builds_full_multi_day_contract_sessions(): void
    {
        $token = $this->createDirectorToken([1], 'director-purchase-multiday@example.com');

        $student = Student::create([
            'name' => '多時段學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);

        $source = $this->createStudentClass($student->id, [
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
            'Paid' => 1,
            'Rate' => 1000,
            'SessionDuration' => 120,
            'Charge' => 8000,
            'StartDate' => '2026-04-01',
            'week' => 1,
            'time' => '18:00:00',
            'week1' => 4,
            'time1' => '18:00:00',
            'duration1' => 120,
            'ClassType' => 'one_on_three',
        ]);

        $res = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", [
            'sessions' => 12,
            'start_date' => '2026-05-25',
            'mode' => 'new_purchase',
        ]);

        $res->assertCreated()
            ->assertJsonPath('new_course.created_sessions', 12)
            ->assertJsonPath('new_course.first_session_date', '2026-05-25')
            ->assertJsonPath('new_course.last_session_date', '2026-07-02');

        $newId = (int) $res->json('new_course.id');
        $sessions = ClassSession::where('StudentClassID', $newId)
            ->orderBy('SessionDate')
            ->orderBy('StartTime')
            ->get();
        $this->assertCount(12, $sessions);

        $this->assertTrue(
            $sessions->contains(fn ($s) => substr((string) $s->SessionDate, 0, 10) === '2026-05-28'),
            'multi-day contract must include Thursday slot in generated sessions'
        );
    }

    public function test_purchase_batch_rejects_trial_source_and_points_to_convert(): void
    {
        // in-app #374: renewing from a trial must not create another trial batch.
        $token = $this->createDirectorToken([1], 'director-trial-purchase@example.com');
        $student = Student::create([
            'name' => '試聽學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $source = $this->createStudentClass($student->id, [
            'ClassType' => 'trial',
            'SessionCount' => 1,
            'RemainingSessions' => 0,
            'UsedSessions' => 1,
            'StartDate' => '2026-03-01',
            'week' => 2,
            'time' => '20:00:00',
        ]);
        $before = StudentClass::count();

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$source->ID}/purchase-batch", [
            'sessions' => 4,
            'start_date' => '2026-04-07',
            'mode' => 'new_purchase',
        ])->assertStatus(422)->assertJsonPath('code', 'trial_use_convert');

        $this->assertSame($before, StudentClass::count());
    }

    public function test_renewal_preview_rejects_trial_source_for_purchase_batch(): void
    {
        $token = $this->createDirectorToken([1], 'director-trial-preview@example.com');
        $student = Student::create([
            'name' => '試聽預覽學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $source = $this->createStudentClass($student->id, ['ClassType' => 'trial']);

        $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Accept' => 'application/json',
        ])->postJson("/api/v1/student-classes/{$source->ID}/renewal-preview", [
            'mode' => 'purchase_batch',
            'sessions' => 4,
            'start_date' => '2026-04-07',
        ])->assertStatus(422)->assertJsonPath('code', 'trial_use_convert');
    }

    public function test_hourly_batch_bills_planned_lesson_lengths_in_preview_and_purchase(): void
    {
        // #4344: Mon 1h + Thu 2h, 3 lessons from Monday = 1+2+1 = 4h (the old average billed 4.5h).
        [$token, $source] = $this->hourlySource(['SessionDuration' => 60, 'duration1' => 120]);
        $payload = ['sessions' => 3, 'start_date' => '2026-05-25'];
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $preview = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/renewal-preview", $payload + ['mode' => 'purchase_batch']
        )->assertOk();
        $res = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/purchase-batch", $payload + ['mode' => 'new_purchase']
        )->assertCreated();

        $newCourse = StudentClass::where('ID', (int) $res->json('new_course.id'))->first();
        $lessonHours = ClassSession::where('StudentClassID', $newCourse->ID)->get()
            ->sum(fn ($s) => (strtotime((string) $s->EndTime) - strtotime((string) $s->StartTime)) / 3600);

        $this->assertEquals(4, $lessonHours);
        $this->assertSame(4, (int) $preview->json('proposed_course.total_hours'));
        $this->assertSame(4, (int) $newCourse->TotalHours);
        $this->assertSame(4000, (int) $preview->json('proposed_course.charge'));
        $this->assertSame(4000, (int) $newCourse->Charge);
    }

    public function test_hourly_batch_counts_a_lesson_past_midnight_at_its_full_length(): void
    {
        // Codex P2 on #4761: 23:00 + 2h is 23:00–01:00 as times only; it is 2 hours, never negative.
        [$token, $source] = $this->hourlySource(['SessionDuration' => 120, 'duration1' => 120, 'time' => '23:00:00', 'time1' => '23:00:00']);
        $payload = ['sessions' => 2, 'start_date' => '2026-05-25'];
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $preview = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/renewal-preview", $payload + ['mode' => 'purchase_batch']
        )->assertOk();
        $res = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/purchase-batch", $payload + ['mode' => 'new_purchase']
        )->assertCreated();

        $newCourse = StudentClass::where('ID', (int) $res->json('new_course.id'))->first();
        $this->assertSame(4, (int) $preview->json('proposed_course.total_hours'));
        $this->assertSame(4, (int) $newCourse->TotalHours);
        $this->assertSame(4000, (int) $preview->json('proposed_course.charge'));
        $this->assertSame(4000, (int) $newCourse->Charge);
    }

    public function test_hourly_batch_past_the_two_year_horizon_bills_every_bought_lesson(): void
    {
        // Codex P2 on #4761: 120 weekly 2h lessons outrun the scheduler's 2-year horizon; all 120 are still billed (240h).
        [$token, $source] = $this->hourlySource(['SessionDuration' => 120, 'week1' => null, 'time1' => null]);
        $payload = ['sessions' => 120, 'start_date' => '2026-05-25'];
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $preview = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/renewal-preview", $payload + ['mode' => 'purchase_batch']
        )->assertOk();
        $res = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/purchase-batch", $payload + ['mode' => 'new_purchase']
        )->assertCreated();

        $newCourse = StudentClass::where('ID', (int) $res->json('new_course.id'))->first();
        $res->assertJsonPath('new_course.session_count', 120)
            ->assertJsonPath('new_course.created_sessions', $preview->json('schedule.created_sessions'));
        $this->assertLessThan(120, $res->json('new_course.created_sessions'));
        $this->assertSame(240, (int) $preview->json('proposed_course.total_hours'));
        $this->assertSame(240, (int) $newCourse->TotalHours);
        $this->assertSame(240000, (int) $newCourse->Charge);
    }

    public function test_hourly_batch_with_equal_length_slots_is_unchanged(): void
    {
        [$token, $source] = $this->hourlySource(['SessionDuration' => 120, 'duration1' => 120]);
        $payload = ['sessions' => 3, 'start_date' => '2026-05-25'];
        $headers = ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];

        $preview = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/renewal-preview", $payload + ['mode' => 'purchase_batch']
        )->assertOk();
        $res = $this->withHeaders($headers)->postJson(
            "/api/v1/student-classes/{$source->ID}/purchase-batch", $payload + ['mode' => 'new_purchase']
        )->assertCreated();

        $newCourse = StudentClass::where('ID', (int) $res->json('new_course.id'))->first();
        $this->assertSame(6, (int) $preview->json('proposed_course.total_hours'));
        $this->assertSame(6, (int) $newCourse->TotalHours);
        $this->assertSame(6000, (int) $preview->json('proposed_course.charge'));
        $this->assertSame(6000, (int) $newCourse->Charge);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{0: string, 1: StudentClass}
     */
    private function hourlySource(array $overrides): array
    {
        $token = $this->createDirectorToken([1], 'director-hourly@example.com');
        $student = Student::create([
            'name' => '時薪學生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
        ]);
        $instructor = User::create(['Name' => '續課老師', 'LoginName' => uniqid('hourly').'@example.test',
            'PSW' => 'test', 'type' => 'T', 'phone' => '0900000000', 'MustChangePassword' => false]);
        UserCampus::create(['CampusID' => 1, 'UserID' => $instructor->id, 'Admin' => 0, 'Approved' => 1]);
        $source = $this->createStudentClass($student->id, $overrides + [
            'TeacherID' => $instructor->id,
            'SessionCount' => 8,
            'RemainingSessions' => 1,
            'UsedSessions' => 7,
            'Paid' => 1,
            'Rate' => 1000,
            'rate_unit' => 'hour',
            'StartDate' => '2026-04-01',
            'week' => 1,
            'time' => '18:00:00',
            'week1' => 4,
            'time1' => '18:00:00',
        ]);

        return [$token, $source];
    }

    private function createDirectorToken(array $campusIds, string $loginName): string
    {
        $user = User::create([
            'LoginName' => $loginName,
            'Name' => '主任測試',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0912345678',
        ]);

        foreach ($campusIds as $campusId) {
            UserCampus::create([
                'CampusID' => $campusId,
                'UserID' => $user->id,
                'Admin' => 1,
                'Approved' => 1,
            ]);
        }

        $token = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDay(),
        ]);

        return $token;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createStudentClass(int $studentId, array $overrides = []): StudentClass
    {
        $defaults = [
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => 1,
            'TeacherID' => 99,
            'by1' => 1,
            'Period' => 4,
            'StartDate' => now(),
            'EndDate' => null,
            'TotalHours' => 20,
            'Memo' => null,
            'Charge' => 0,
            'Pay' => null,
            'PayDate' => null,
            'Paid' => 0,
            'Disconunt' => null,
            'Rate' => 0,
            'LearnTimeID' => null,
            'MDate' => now(),
            'Stop' => 0,
            'ScheduleMode' => 'count',
            'SessionCount' => 8,
            'SessionDuration' => 60,
            'RemainingSessions' => 8,
            'ClassType' => 'one_on_one',
            'UsedSessions' => 0,
        ];

        return StudentClass::create(array_merge($defaults, $overrides));
    }
}
