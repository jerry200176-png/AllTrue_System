<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\TeachingCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * #5776 PR-A: a course billed at the student's campus may be taught at a partner campus (StudentClass.teaching_campus_id,
 * NULL = the student's campus). Only a partner is accepted; the teacher and room must then belong to the teaching campus;
 * the pickers widen to that one partner campus with id/name only; the partner list is a super_admin setting.
 * Campus 1 bills, campus 3 is its partner, campus 2 is not.
 */
class TeachingCampusPartnerTest extends TestCase
{
    use RefreshDatabase;

    private const BILLING = 1;
    private const PARTNER = 3;
    private const OTHER = 2;

    private string $directorToken;
    private int $studentId;
    private int $homeTeacherId;     // bound to campus 1 only
    private int $partnerTeacherId;  // bound to campus 3 only
    private int $dualTeacherId;     // bound to 1 and 3 (28 such teachers today)

    protected function setUp(): void
    {
        parent::setUp();
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([[self::BILLING, self::PARTNER]]));

        $this->homeTeacherId = $this->teacherAt([self::BILLING]);
        $this->partnerTeacherId = $this->teacherAt([self::PARTNER]);
        $this->dualTeacherId = $this->teacherAt([self::BILLING, self::PARTNER]);
        $directorId = $this->mkUser('A');
        UserCampus::create(['CampusID' => self::BILLING, 'UserID' => $directorId, 'Admin' => 1, 'Approved' => 1]);
        $this->directorToken = $this->tokenFor($directorId);
        $this->studentId = $this->studentAt(self::BILLING);
    }

    // ── create (POST class-sessions/batch → EnrollmentService::store) ──

    public function test_create_accepts_a_partner_teaching_campus_with_its_teacher(): void
    {
        $this->create(['teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER])->assertCreated();

        $course = StudentClass::where('StudentID', $this->studentId)->firstOrFail();
        $this->assertSame(self::PARTNER, (int) $course->teaching_campus_id);
        $this->assertSame(self::PARTNER, $course->teachingCampusId());
    }

    public function test_create_refuses_a_non_partner_campus(): void
    {
        $this->teacherBind($this->partnerTeacherId, self::OTHER);
        $this->create(['teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::OTHER])
            ->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
    }

    public function test_enrollment_uses_the_teaching_campus_to_classify_overlapping_lessons(): void
    {
        $partner = ['teacher_id' => $this->dualTeacherId, 'teaching_campus_id' => self::PARTNER];
        $this->create($partner)->assertCreated();

        $secondStudent = $this->studentAt(self::BILLING);
        $this->create($partner + ['student_id' => $secondStudent])
            ->assertConflict()->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $this->create(['teacher_id' => $this->dualTeacherId, 'student_id' => $secondStudent])
            ->assertConflict()->assertJsonPath('conflicts.0.type', 'cross_campus')
            ->assertJsonPath('conflicts.0.campus_id', self::PARTNER);
        $this->assertSame(0, StudentClass::where('StudentID', $secondStudent)->count());
    }

    public function test_enrollment_api_persists_the_selected_partner_and_rejects_an_unrelated_campus(): void
    {
        $date = Carbon::today()->addWeek();
        $payload = ['student_id' => $this->studentId, 'branch_id' => self::BILLING, 'teacher_id' => $this->dualTeacherId,
            'teaching_campus_id' => self::OTHER, 'subject' => 'Math', 'class_type' => 'one_on_one',
            'confirmed_dates' => [], 'future_dates' => [$date->toDateString()], 'days_of_week' => [$date->dayOfWeekIso],
            'duration_minutes' => 120, 'start_time' => '14:00', 'payment_type' => 'session', 'price_per_session' => 500,
            'total_classes' => 1];
        $post = fn ($data) => $this->auth($this->directorToken)->postJson('/api/v1/enrollments', $data);
        $post($payload)->assertUnprocessable()->assertJsonPath('code', 'teaching_campus_refused');
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
        $payload['teaching_campus_id'] = self::PARTNER;
        $payload['teacher_id'] = $this->partnerTeacherId;
        $enrollment = $post($payload)->assertCreated();
        $course = StudentClass::findOrFail($enrollment->json('student_class_id'));
        $this->assertSame(self::PARTNER, $course->teachingCampusId());
        $this->assertSame(self::BILLING, (int) Student::findOrFail($this->studentId)->CampusID);
    }

    public function test_forced_partner_trial_conflict_rolls_back_the_course_and_its_earlier_lesson(): void
    {
        $this->create(['teacher_id' => $this->homeTeacherId])->assertCreated();
        $day = Carbon::today()->addWeek();
        $slot = ['start_time' => '14:00', 'kind' => 'future', 'duration_minutes' => 120];
        $payload = ['teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER,
            'class_type' => 'trial', 'trial_target_class_type' => 'one_on_one', 'force' => true, 'force_reason' => 'create_trial',
            'course_start_date' => $day->copy()->subDay()->toDateString(), 'total_classes' => 2,
            'session_plan' => [
                ['session_date' => $day->copy()->subDay()->toDateString()] + $slot,
                ['session_date' => $day->toDateString()] + $slot,
            ]];
        $sessionsBefore = DB::table('ClassSession')->count();
        $this->create($payload)->assertUnprocessable()->assertJsonPath('code', 'student_slot_conflict');
        $this->assertSame(1, StudentClass::where('StudentID', $this->studentId)->count());
        $this->assertSame($sessionsBefore, DB::table('ClassSession')->count());
        $payload['session_plan'][1]['start_time'] = '16:00';
        $this->create($payload)->assertCreated()->assertJsonPath('created_future_sessions', 2);
    }

    public function test_partner_room_counts_each_enrolled_student_once(): void
    {
        $roomId = $this->room(self::PARTNER, capacity: 3);
        $group = [
            'teacher_id' => $this->dualTeacherId, 'teaching_campus_id' => self::PARTNER,
            'room_id' => $roomId, 'class_type' => 'one_on_three',
        ];
        $this->create($group)->assertCreated();
        $this->create($group + ['student_id' => $this->studentAt(self::BILLING)])->assertCreated();
        $third = $this->studentAt(self::BILLING);
        $this->create($group + ['student_id' => $third])->assertConflict()
            ->assertJsonPath('conflicts.0.type', 'room_capacity')
            ->assertJsonPath('conflicts.0.current_students', 2);
        $this->assertSame(0, StudentClass::where('StudentID', $third)->count());
    }

    public static function sharedRoomBookings(): array
    {
        return [
            'full before the second teacher arrives' => [2, '14:00', 409],
            'two teachers and two students need four seats' => [3, '14:00', 409],
            'four seats available' => [4, '14:00', 201],
            'back to back' => [2, '16:00', 201],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sharedRoomBookings')]
    public function test_room_capacity_includes_other_teachers_at_the_time_of_the_lesson(int $capacity, string $start, int $expected): void
    {
        $roomId = $this->room(self::PARTNER, capacity: $capacity);
        $seat = ['room_id' => $roomId, 'teaching_campus_id' => self::PARTNER];
        $this->create($seat + ['teacher_id' => $this->partnerTeacherId])->assertCreated();
        $result = $this->create($seat + [
            'teacher_id' => $this->dualTeacherId, 'student_id' => $this->studentAt(self::BILLING),
            'start_time' => $start, 'session_plan' => [[
                'session_date' => Carbon::today()->addWeek()->toDateString(), 'start_time' => $start,
                'kind' => 'future', 'duration_minutes' => 120,
            ]],
        ])->assertStatus($expected);
        if ($expected === 409) {
            $result->assertJsonPath('conflicts.0.type', 'room_capacity');
        }
    }

    public function test_create_refuses_a_forged_value(): void
    {
        foreach (['abc', 0, -3, 99999] as $forged) {
            $this->create(['teacher_id' => $this->homeTeacherId, 'teaching_campus_id' => $forged])->assertStatus(422);
        }
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
    }

    public function test_create_requires_the_teacher_at_the_teaching_campus(): void
    {
        $this->create(['teacher_id' => $this->homeTeacherId, 'teaching_campus_id' => self::PARTNER])
            ->assertStatus(422)->assertJsonPath('errors.teacher_id.0', '所選老師未綁定此分校。');
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
    }

    public function test_create_refuses_a_room_outside_the_teaching_campus(): void
    {
        $homeRoom = $this->room(self::BILLING);
        $this->create(['teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER, 'room_id' => $homeRoom])
            ->assertStatus(422)->assertJsonPath('message', '所選教室不在上課分校。沒有變更任何資料。');
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
    }

    public function test_create_requires_every_slot_teacher_at_the_teaching_campus(): void
    {
        $date = Carbon::now()->addDays(7);
        $this->create([
            'teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER, 'session_plan' => [],
            'future_dates' => [$date->toDateString()],
            'day_time_slots' => [['day' => $date->dayOfWeekIso, 'start_time' => '14:00', 'teacher_id' => $this->homeTeacherId]],
        ])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_teacher_not_bound');
        $this->assertSame(0, StudentClass::where('StudentID', $this->studentId)->count());
    }

    // ── renewal (ContractRenewal::purchaseBatch) ──

    public function test_renewal_keeps_the_teaching_campus_and_is_refused_once_the_pair_is_gone(): void
    {
        $source = $this->renewableCourse();
        $this->renew($source)->assertCreated();
        $renewed = StudentClass::where('StudentID', $source->StudentID)->where('ID', '!=', $source->ID)->firstOrFail();
        $this->assertSame(self::PARTNER, (int) $renewed->teaching_campus_id);

        $again = $this->renewableCourse();
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([]));
        $before = StudentClass::count();
        $this->renew($again)->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        $this->assertSame($before, StudentClass::count(), 'nothing created, nothing silently reset');
    }

    public function test_renewal_teacher_and_slots_are_bound_to_preview_and_only_apply_to_the_new_contract(): void
    {
        $source = $this->renewableCourse();
        $teacher = $this->partnerTeacherId;
        $base = "/api/v1/student-classes/{$source->ID}";
        $date = now()->addDays(14);
        $payload = ['sessions' => 2, 'start_date' => $date->toDateString(), 'teacher_id' => $teacher,
            'day_time_slots' => [['day' => $date->dayOfWeekIso, 'start_time' => '14:30', 'duration_minutes' => 90]]];
        $this->withToken($this->directorToken);
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertOk()
            ->assertJsonPath('source_course.teacher_id', $this->dualTeacherId)
            ->assertJsonPath('proposed_course.teacher_id', $teacher)
            ->assertJsonPath('schedule.day_time_slots', $payload['day_time_slots']);
        $confirmation = ['preview_id' => $preview->json('preview_id'), 'state_hash' => $preview->json('state_hash'),
            'mode' => 'purchase_batch'];
        $changed = ['teacher_id' => $this->teacherAt([self::PARTNER])] + $payload;
        $this->postJson("$base/renewal-confirm", $confirmation + ['payload' => $changed])->assertConflict();
        $this->assertSame(1, StudentClass::count());
        $receipt = $this->postJson("$base/renewal-confirm", $confirmation + ['payload' => $payload])->assertCreated()
            ->assertJsonPath('new_course.teacher_id', $teacher)->assertJsonPath('new_course.paid', 0)
            ->assertJsonPath('new_course.charge', $preview->json('billing.amount_due'));
        $new = StudentClass::findOrFail($receipt->json('new_course.id'));
        $this->assertSame($teacher, (int) $new->TeacherID);
        $this->assertSame(self::PARTNER, $new->teachingCampusId());
        $this->assertEquals($preview->json('proposed_course.charge'), $new->Charge);
        $this->assertSame(2, DB::table('ClassSession')->where('StudentClassID', $new->ID)
            ->where('StartTime', '14:30:00')->where('EndTime', '16:00:00')->count());
        $this->assertSame($this->dualTeacherId, (int) $source->fresh()->TeacherID);
        $this->assertSame('20:00', substr((string) $source->fresh()->time, 0, 5));
        $this->postJson("$base/purchase-batch", $changed)->assertConflict();
        $this->assertSame(2, StudentClass::count());
    }

    public function test_renewal_teacher_pickers_and_writes_require_an_approved_or_legacy_binding(): void
    {
        $source = $this->renewableCourse();
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($this->directorToken);
        $payload = ['sessions' => 2, 'start_date' => now()->addDays(14)->toDateString(), 'teacher_id' => $this->partnerTeacherId];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertOk();
        foreach ([self::BILLING => $this->homeTeacherId, self::PARTNER => $this->partnerTeacherId] as $campus => $id) {
            $link = DB::table('UserCampus')->where('UserID', $id)->where('CampusID', $campus);
            $url = "/api/v1/teachers?teaching_campus_id=$campus&student_id={$source->StudentID}";
            $this->assertContains($id, array_column($this->getJson($url)->assertOk()->json(), 'id'));
            $link->update(['Approved' => 0]);
            $this->assertNotContains($id, array_column($this->getJson($url)->assertOk()->json(), 'id'));
            $this->assertNotNull(TeachingCampus::teacherRefusal($id, $campus));
        }
        $this->postJson("$base/renewal-confirm", ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
            'state_hash' => $preview->json('state_hash'), 'payload' => $payload])->assertUnprocessable();
        $this->postJson("$base/purchase-batch", $payload)->assertUnprocessable();
        $this->assertSame(1, StudentClass::count());
    }

    public function test_time_only_renewal_cannot_silently_move_to_another_room_or_campus(): void
    {
        $source = $this->renewableCourse();
        $date = now()->addDays(14);
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($this->directorToken);
        $payload = ['sessions' => 2, 'start_date' => $date->toDateString(),
            'day_time_slots' => [['day' => $date->dayOfWeekIso, 'start_time' => '16:00', 'duration_minutes' => 60]]];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertOk();
        foreach ([['room_id' => $this->room(self::PARTNER)], ['room_id' => null, 'teaching_campus_id' => null]] as $change) {
            DB::table('StudentClass')->where('ID', $source->ID)->update($change);
            $this->postJson("$base/renewal-confirm", ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
                'state_hash' => $preview->json('state_hash'), 'payload' => $payload])->assertConflict();
        }
        $this->postJson("$base/purchase-batch", $payload + ['class_type' => 'tutoring', 'teacher_id' => $this->homeTeacherId])
            ->assertUnprocessable();
        $this->assertSame(1, StudentClass::count());
    }

    public function test_time_only_edits_revalidate_the_original_teacher_at_the_students_campus(): void
    {
        $source = $this->renewableCourse();
        $source->forceFill(['teaching_campus_id' => null, 'TeacherID' => $this->homeTeacherId])->save();
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($this->directorToken);
        $date = now()->addDays(14);
        $payload = ['sessions' => 2, 'start_date' => $date->toDateString(),
            'day_time_slots' => [['day' => $date->dayOfWeekIso, 'start_time' => '16:00', 'duration_minutes' => 60]]];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertOk();
        $confirmation = ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
            'state_hash' => $preview->json('state_hash'), 'payload' => $payload];
        $source->update(['ClassType' => 'one_on_two']);
        $this->postJson("$base/renewal-confirm", $confirmation)->assertConflict();
        $source->update(['ClassType' => 'one_on_one']);
        foreach ([[0, 'active'], [1, 'inactive']] as [$approved, $status]) {
            DB::table('UserCampus')->where('UserID', $this->homeTeacherId)->update(['Approved' => $approved]);
            DB::table('User')->where('id', $this->homeTeacherId)->update(['status' => $status]);
            $this->postJson("$base/renewal-confirm", $confirmation)->assertUnprocessable();
            $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertUnprocessable();
            $this->postJson("$base/purchase-batch", $payload)->assertUnprocessable();
        }
        $this->assertSame(1, StudentClass::count());
    }

    public static function unsafeInheritedSlots(): array
    {
        return [
            'zero minutes' => [['SessionDuration' => 0]],
            'overnight' => [['SessionDuration' => 120, 'time' => '23:00:00']],
            'overlap' => [['week1' => 1, 'week' => 1, 'time1' => '20:30:00', 'duration1' => 60]],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeInheritedSlots')]
    public function test_switching_hourly_teacher_requires_safe_slots_before_creating_a_contract(array $fields): void
    {
        $source = $this->renewableCourse();
        $source->forceFill($fields + ['rate_unit' => 'hour', 'Rate' => 1000])->save();
        $this->withToken($this->directorToken);
        $base = "/api/v1/student-classes/{$source->ID}";
        $start = now()->addDays(14);
        $payload = ['sessions' => 2, 'start_date' => $start->toDateString(), 'teacher_id' => $this->partnerTeacherId];
        $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertUnprocessable()
            ->assertJsonValidationErrors('day_time_slots');
        $this->postJson("$base/purchase-batch", $payload)->assertUnprocessable();
        $this->assertSame(1, StudentClass::count());
        $payload['day_time_slots'] = [['day' => $start->dayOfWeekIso, 'start_time' => '16:00', 'duration_minutes' => 60]];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)
            ->assertOk()->assertJsonPath('billing.amount_due', 2000);
        $this->postJson("$base/renewal-confirm", ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
            'state_hash' => $preview->json('state_hash'), 'payload' => $payload])->assertCreated()->assertJsonPath('new_course.charge', 2000);
    }

    public function test_teacher_only_changes_align_to_the_inherited_weekday_and_pin_the_class_type(): void
    {
        $source = $this->renewableCourse();
        $this->withToken($this->directorToken);
        $base = "/api/v1/student-classes/{$source->ID}";
        $payload = ['sessions' => 2, 'start_date' => now()->addDays(13)->toDateString(), 'teacher_id' => $this->partnerTeacherId];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $payload)->assertOk()
            ->assertJsonPath('schedule.first_session_date', now()->addDays(14)->toDateString());
        $receipt = $this->postJson("$base/renewal-confirm?class_type=one_on_three", ['mode' => 'purchase_batch',
            'preview_id' => $preview->json('preview_id'), 'state_hash' => $preview->json('state_hash'), 'payload' => $payload])
            ->assertCreated();
        $this->assertSame('one_on_one', StudentClass::findOrFail($receipt->json('new_course.id'))->ClassType);
    }

    public function test_renewal_teacher_must_be_active_at_the_teaching_campus_even_after_preview(): void
    {
        $source = $this->renewableCourse();
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($this->directorToken);
        $fields = ['sessions' => 2, 'start_date' => now()->addDays(14)->toDateString()];
        $valid = $fields + ['teacher_id' => $this->partnerTeacherId];
        $preview = $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $valid)->assertOk();
        $this->assertNotEmpty($preview->json('schedule.day_time_slots.0.start_time'), 'show the inherited slot too');
        $director = $this->mkUser('A');
        $this->teacherBind($director, self::PARTNER);
        DB::table('User')->where('id', $this->partnerTeacherId)->update(['status' => 'inactive']);
        foreach ([$this->homeTeacherId, $director, $this->partnerTeacherId, 0] as $id) {
            $body = $fields + ['teacher_id' => $id];
            $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $body)->assertUnprocessable();
            $this->postJson("$base/purchase-batch", $body)->assertUnprocessable();
        }
        $this->postJson("$base/renewal-confirm", ['mode' => 'purchase_batch', 'preview_id' => $preview->json('preview_id'),
            'state_hash' => $preview->json('state_hash'), 'payload' => $valid])->assertUnprocessable();
        $this->assertSame(1, StudentClass::count());
        $this->assertSame(0, DB::table('ClassSession')->count());
    }

    public function test_renewal_teacher_at_billing_campus_cannot_borrow_a_partner_or_a_foreign_course(): void
    {
        $source = $this->renewableCourse();
        DB::table('StudentClass')->where('ID', $source->ID)->update(['teaching_campus_id' => null]);
        $base = "/api/v1/student-classes/{$source->ID}";
        $fields = ['sessions' => 2, 'start_date' => now()->addDays(14)->toDateString()];
        $this->withToken($this->directorToken);
        $this->postJson("$base/purchase-batch", $fields + ['teacher_id' => $this->partnerTeacherId])->assertUnprocessable();
        $this->postJson("$base/renewal-preview", ['mode' => 'renew_monthly', 'teacher_id' => $this->homeTeacherId])
            ->assertUnprocessable()->assertJsonValidationErrors('teacher_id');
        DB::table('Student')->where('id', $source->StudentID)->update(['CampusID' => self::OTHER]);
        $this->postJson("$base/purchase-batch", $fields + ['teacher_id' => $this->homeTeacherId])->assertForbidden();
        $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch', 'teacher_id' => $this->homeTeacherId] + $fields)
            ->assertForbidden();
        $this->assertSame(1, StudentClass::count());
        DB::table('Student')->where('id', $source->StudentID)->update(['CampusID' => self::BILLING]);
        $this->postJson("$base/purchase-batch", $fields + ['teacher_id' => $this->homeTeacherId])
            ->assertCreated()->assertJsonPath('new_course.teacher_id', $this->homeTeacherId);
    }

    public function test_renewal_teacher_alone_rechecks_occupied_slots_and_does_not_fall_back_to_the_original_teacher(): void
    {
        $source = $this->renewableCourse();
        $date = now()->addDays(14)->toDateString();
        $other = $this->renewableCourse();
        DB::table('StudentClass')->where('ID', $other->ID)->update(['TeacherID' => $this->partnerTeacherId]);
        DB::table('ClassSession')->insert(['StudentClassID' => $other->ID, 'SessionDate' => $date, 'StartTime' => '20:00:00',
            'EndTime' => '22:00:00', 'Status' => 'scheduled', 'created_at' => now(), 'updated_at' => now()]);
        $fields = ['sessions' => 2, 'start_date' => $date, 'teacher_id' => $this->partnerTeacherId];
        $base = "/api/v1/student-classes/{$source->ID}";
        $this->withToken($this->directorToken);
        $this->postJson("$base/renewal-preview", ['mode' => 'purchase_batch'] + $fields)
            ->assertUnprocessable()->assertJsonFragment(['code' => 'renewal_slot_conflict']);
        $this->postJson("$base/purchase-batch", $fields)->assertConflict()->assertJsonPath('code', 'renewal_slot_conflict');
        $this->assertSame(2, StudentClass::count());
        $this->assertSame(1, DB::table('ClassSession')->count());
    }

    public function test_create_with_the_students_own_campus_stores_null(): void
    {
        $this->create(['teacher_id' => $this->homeTeacherId, 'teaching_campus_id' => self::BILLING])->assertCreated();

        $course = StudentClass::where('StudentID', $this->studentId)->firstOrFail();
        $this->assertNull($course->teaching_campus_id);
        $this->assertSame(self::BILLING, $course->teachingCampusId());
    }

    public function test_create_without_a_teaching_campus_keeps_the_old_rules(): void
    {
        // No field: a partner-only teacher is still refused at the billing campus, with the old message.
        $other = $this->studentAt(self::BILLING);
        $this->create(['student_id' => $other, 'teacher_id' => $this->partnerTeacherId])
            ->assertStatus(422)->assertJsonPath('message', 'Teacher is not assigned to the target campus.');
        $this->create(['student_id' => $other, 'teacher_id' => $this->homeTeacherId, 'room_id' => $this->room(self::PARTNER)])
            ->assertStatus(422)->assertJsonPath('message', '所選教室不屬於學生所在分校');
    }

    // ── update (PUT student-classes/{id}) ──

    public function test_update_sets_and_clears_a_partner_teaching_campus(): void
    {
        $course = $this->course($this->dualTeacherId);

        $this->update($course, ['teaching_campus_id' => self::PARTNER])->assertOk();
        $this->assertSame(self::PARTNER, (int) $course->fresh()->teaching_campus_id);

        $this->update($course, ['teaching_campus_id' => self::BILLING])->assertOk();
        $this->assertNull($course->fresh()->teaching_campus_id);
    }

    public static function occupiedRoomSlots(): array
    {
        return ['weekly template' => [true], 'single dated lesson' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('occupiedRoomSlots')]
    public function test_room_only_edit_respects_capacity_at_partner_campus(bool $weekly): void
    {
        $moving = $this->course($this->dualTeacherId);
        $occupied = $this->course($this->partnerTeacherId);
        $room = $this->room(self::PARTNER, capacity: 3);
        foreach ([$moving, $occupied] as $course) {
            $course->forceFill(['teaching_campus_id' => self::PARTNER])->save();
            if ($weekly) {
                $course->update(['week' => 7, 'time' => '14:00']);
            } else {
                DB::table('ClassSession')->insert(['StudentClassID' => $course->ID,
                    'SessionDate' => Carbon::today()->addWeek()->toDateString(), 'Status' => 'scheduled',
                    'StartTime' => '14:00', 'EndTime' => '16:00']);
            }
        }
        $occupied->update(['room_id' => $room]);
        $this->update($moving, ['room_id' => $room])->assertConflict()->assertJsonPath('conflicts.0.type', 'room_capacity');
        $this->assertNull($moving->fresh()->room_id);
        DB::table('rooms')->where('id', $room)->update(['capacity' => 4]);
        $this->update($moving, ['room_id' => $room])->assertOk();
        $this->assertSame($room, (int) $moving->fresh()->room_id);
    }

    public function test_moving_a_course_checks_its_existing_lessons_at_the_destination(): void
    {
        $moving = $this->course($this->dualTeacherId);
        $occupied = $this->course($this->dualTeacherId);
        $occupied->forceFill(['teaching_campus_id' => self::PARTNER])->save();
        $date = Carbon::today()->addWeek()->toDateString();
        foreach ([$moving, $occupied] as $course) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $course->ID, 'SessionDate' => $date,
                'StartTime' => '14:00:00', 'EndTime' => '16:00:00', 'Status' => 'scheduled',
            ]);
        }

        $this->update($moving, ['teaching_campus_id' => self::PARTNER])
            ->assertConflict()->assertJsonPath('conflicts.0.type', 'teacher_capacity');
        $this->assertNull($moving->fresh()->teaching_campus_id);

        DB::table('ClassSession')->where('StudentClassID', $occupied->ID)->update(['Status' => 'cancelled']);
        $this->update($moving, ['teaching_campus_id' => self::PARTNER])->assertOk();
        $this->assertSame(self::PARTNER, $moving->fresh()->teachingCampusId());
    }

    public function test_transfer_uses_the_current_teacher_when_the_bound_course_is_stale(): void
    {
        $course = $this->course($this->dualTeacherId);
        $previous = $course->fresh();
        $course->update(['TeacherID' => $this->homeTeacherId]);
        $request = \Illuminate\Http\Request::create('/course', 'PUT', ['teaching_campus_id' => self::PARTNER]);
        $request->attributes->set('auth_role', 'director');
        $request->attributes->set('auth_campus_ids', [self::BILLING]);

        $response = app(\App\Http\Controllers\StudentClassController::class)->update($request, $previous);
        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('teaching_campus_teacher_not_bound', $response->getData(true)['code']);
        $this->assertNull($course->fresh()->teaching_campus_id);
    }

    public function test_partner_move_and_rebuild_check_the_new_timetable(): void
    {
        $monday = Carbon::today()->next(Carbon::MONDAY);
        $moving = $this->course($this->homeTeacherId);
        $moving->forceFill(['week' => 1, 'time' => '15:00', 'duration1' => 120])->save();
        $occupied = $this->course($this->partnerTeacherId);
        $occupied->forceFill(['teaching_campus_id' => self::PARTNER])->save();
        foreach ([$moving, $occupied] as $course) {
            DB::table('ClassSession')->insert([
                'StudentClassID' => $course->ID, 'SessionDate' => $monday->toDateString(),
                'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled',
            ]);
        }
        $this->update($moving, [
            'teaching_campus_id' => self::PARTNER, 'teacher_id' => $this->partnerTeacherId,
            'days_of_week' => [2], 'start_time' => '15:00',
            'day_time_slots' => [['day' => 2, 'start_time' => '15:00']],
            'duration_hours' => 2, 'force_partial_rebuild' => true,
        ])->assertOk();
        $this->assertDatabaseHas('ClassSession', [
            'StudentClassID' => $moving->ID, 'SessionDate' => $monday->copy()->addDay()->toDateString(),
            'StartTime' => '15:00:00', 'Status' => 'scheduled',
        ]);
        $this->assertSame(self::PARTNER, $moving->fresh()->teachingCampusId());
    }

    public function test_changing_teaching_campus_moves_upcoming_schedule_rows_and_preserves_history(): void
    {
        $course = $this->course($this->dualTeacherId);
        $row = [
            'student_id' => $course->StudentID, 'student_course_id' => $course->ID,
            'teacher_id' => $course->TeacherID, 'branch_id' => self::BILLING,
            'status' => 'scheduled', 'type' => 'extra', 'class_type' => 'one_on_one',
            'start_time' => '10:00', 'end_time' => '12:00', 'day_of_week' => 1, 'deduction' => 1,
        ];
        $past = DB::table('schedules')->insertGetId($row + ['schedule_date' => Carbon::yesterday()->toDateString()]);
        $future = DB::table('schedules')->insertGetId($row + ['schedule_date' => Carbon::today()->addWeek()->toDateString()]);
        $this->update($course, ['teaching_campus_id' => self::PARTNER])->assertOk();
        // Unified #5776 invariant: schedules.branch_id stays billing campus (preserving ScheduleController authz),
        // while guard occupancy resolves the schedule row at the course's effective teaching campus (PARTNER).
        $this->assertDatabaseHas('schedules', ['id' => $future, 'branch_id' => self::BILLING]);
        $this->assertDatabaseHas('schedules', ['id' => $past, 'branch_id' => self::BILLING]);
        $this->assertNotEmpty(app(\App\Services\ScheduleGuardService::class)->validateScheduleOccurrence([
            'teacher_id' => $course->TeacherID, 'branch_id' => self::PARTNER,
            'schedule_date' => Carbon::today()->addWeek()->toDateString(),
            'start_time' => '10:00', 'end_time' => '12:00', 'class_type' => 'one_on_one',
        ]));
        $this->update($course, ['teaching_campus_id' => self::BILLING])->assertOk();
        $this->assertDatabaseHas('schedules', ['id' => $future, 'branch_id' => self::BILLING]);
    }

    public function test_transfer_keeps_the_old_campus_when_an_upcoming_teacher_only_teaches_there(): void
    {
        $course = $this->course($this->dualTeacherId);
        $row = DB::table('schedules')->insertGetId([
            'student_id' => $course->StudentID, 'student_course_id' => $course->ID,
            'teacher_id' => $this->homeTeacherId, 'branch_id' => self::BILLING,
            'status' => 'scheduled', 'type' => 'extra', 'class_type' => 'one_on_one',
            'schedule_date' => Carbon::today()->addWeek()->toDateString(),
            'start_time' => '10:00', 'end_time' => '12:00', 'day_of_week' => 1, 'deduction' => 1,
        ]);

        $this->update($course, ['teaching_campus_id' => self::PARTNER])->assertUnprocessable()
            ->assertJsonPath('code', 'teaching_campus_teacher_not_bound');
        $this->assertNull($course->fresh()->teaching_campus_id);
        $this->assertDatabaseHas('schedules', ['id' => $row, 'branch_id' => self::BILLING]);
    }

    public function test_update_refuses_non_partner_forged_teacher_and_room_mismatches(): void
    {
        $course = $this->course($this->homeTeacherId);

        $this->update($course, ['teaching_campus_id' => self::OTHER])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        $this->update($course, ['teaching_campus_id' => 'x1'])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        // The course's teacher is not at the partner campus.
        $this->update($course, ['teaching_campus_id' => self::PARTNER])
            ->assertStatus(422)->assertJsonPath('code', 'teaching_campus_teacher_not_bound');
        // A partner teacher with a room of the billing campus.
        $this->update($course, ['teaching_campus_id' => self::PARTNER, 'teacher_id' => $this->partnerTeacherId, 'room_id' => $this->room(self::BILLING)])
            ->assertStatus(422)->assertJsonPath('code', 'teaching_campus_room_mismatch');
        $this->assertNull($course->fresh()->teaching_campus_id);
        $this->assertSame($this->homeTeacherId, (int) $course->fresh()->TeacherID);

        // Once taught at the partner, a new teacher must be at the partner too.
        $dual = $this->course($this->dualTeacherId);
        $this->update($dual, ['teaching_campus_id' => self::PARTNER])->assertOk();
        $this->update($dual, ['teacher_id' => $this->homeTeacherId])
            ->assertStatus(422)->assertJsonPath('code', 'teaching_campus_teacher_not_bound');
        $this->assertSame($this->dualTeacherId, (int) $dual->fresh()->TeacherID);
    }

    public function test_update_rechecks_the_partner_pair_when_the_teacher_or_room_changes(): void
    {
        $course = $this->course($this->dualTeacherId);
        $this->update($course, ['teaching_campus_id' => self::PARTNER])->assertOk();

        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([])); // the pair is removed afterwards
        $this->update($course, ['teacher_id' => $this->partnerTeacherId])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        $this->update($course, ['room_id' => $this->room(self::PARTNER)])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_refused');
        $this->assertSame($this->dualTeacherId, (int) $course->fresh()->TeacherID);
        $this->assertNull($course->fresh()->room_id);
        // Edits that touch neither still pass; the stored campus is not rewritten.
        $this->update($course, ['memo' => 'kept'])->assertOk();
        $this->assertSame(self::PARTNER, (int) $course->fresh()->teaching_campus_id);
    }

    public function test_update_requires_an_active_teacher_on_the_teaching_campus(): void
    {
        $course = $this->course($this->dualTeacherId);
        $this->update($course, ['teaching_campus_id' => self::PARTNER])->assertOk();
        $director = $this->mkUser('A');
        $this->teacherBind($director, self::PARTNER);
        $left = $this->teacherAt([self::PARTNER]);
        DB::table('User')->where('id', $left)->update(['status' => 'inactive']);

        foreach ([$director, $left] as $notATeacher) {
            $this->update($course, ['teacher_id' => $notATeacher])->assertStatus(422)->assertJsonPath('code', 'teaching_campus_teacher_not_bound');
        }
        $this->assertSame($this->dualTeacherId, (int) $course->fresh()->TeacherID);
    }

    public function test_update_without_the_field_keeps_old_behaviour(): void
    {
        $course = $this->course($this->homeTeacherId);
        // Old rule: a teacher outside the caller's campuses is refused, a room outside them too.
        $this->update($course, ['teacher_id' => $this->partnerTeacherId])->assertStatus(422)->assertJsonPath('code', 'teacher_not_assignable');
        $this->update($course, ['room_id' => $this->room(self::PARTNER)])->assertStatus(422)->assertJsonPath('message', '所選教室不屬於您可存取的分校');
        $this->update($course, ['room_id' => $this->room(self::BILLING)])->assertOk();
        $this->assertNull($course->fresh()->teaching_campus_id);
    }

    /** #5855: a room of the student's own site is accepted; a director's other campus does not lend its site to this student. */
    public function test_update_accepts_a_room_of_the_students_site_only(): void
    {
        $course = $this->course($this->homeTeacherId);
        $directorId = (int) DB::table('auth_tokens')->where('token', $this->directorToken)->value('user_id');
        DB::table('UserCampus')->insert(['UserID' => $directorId, 'CampusID' => self::OTHER, 'Admin' => 1, 'Approved' => 1]);

        config(['perfflags.clash_exempt_campus_pairs' => self::OTHER . '-' . self::PARTNER]);
        $this->update($course, ['room_id' => $this->room(self::PARTNER)])->assertStatus(422)->assertJsonPath('message', '所選教室不屬於您可存取的分校');

        config(['perfflags.clash_exempt_campus_pairs' => self::BILLING . '-' . self::PARTNER]);
        $this->update($course, ['room_id' => $this->room(self::PARTNER)])->assertOk();
        $this->assertNull($course->fresh()->teaching_campus_id);
    }

    // ── pickers ──

    public function test_pickers_widen_to_the_partner_only_with_minimal_fields(): void
    {
        $partnerRoom = $this->room(self::PARTNER, 'P-room', 4);
        $this->room(self::OTHER, 'X-room');

        $teachers = $this->auth($this->directorToken)
            ->getJson('/api/v1/teachers?teaching_campus_id=' . self::PARTNER . '&student_id=' . $this->studentId)->assertOk()->json();
        $ids = array_column($teachers, 'id');
        $this->assertContains($this->partnerTeacherId, $ids);
        $this->assertContains($this->dualTeacherId, $ids);
        $this->assertNotContains($this->homeTeacherId, $ids);
        foreach ($teachers as $row) {
            $this->assertSame(['id', 'name'], array_keys($row));
        }

        $rooms = $this->auth($this->directorToken)
            ->getJson('/api/v1/rooms?teaching_campus_id=' . self::PARTNER . '&student_id=' . $this->studentId)->assertOk()->json();
        $this->assertSame([['id' => $partnerRoom, 'name' => 'P-room', 'capacity' => 4]], $rooms);
    }

    public function test_pickers_refuse_a_non_partner_or_a_student_outside_the_callers_campuses(): void
    {
        $this->teacherAt([self::OTHER]);
        $foreignStudent = $this->studentAt(self::OTHER);
        foreach (['/api/v1/teachers', '/api/v1/rooms'] as $path) {
            $this->auth($this->directorToken)->getJson("{$path}?teaching_campus_id=" . self::OTHER . "&student_id={$this->studentId}")->assertForbidden();
            // A student of another campus: the server re-derives the billing campus and refuses.
            $this->auth($this->directorToken)->getJson("{$path}?teaching_campus_id=" . self::PARTNER . "&student_id={$foreignStudent}")->assertForbidden();
            $this->auth($this->directorToken)->getJson("{$path}?teaching_campus_id=" . self::PARTNER)->assertForbidden();
        }
        // A teacher may not widen a picker.
        $teacherToken = $this->tokenFor($this->homeTeacherId);
        $this->auth($teacherToken)->getJson('/api/v1/teachers?teaching_campus_id=' . self::PARTNER . '&student_id=' . $this->studentId)->assertForbidden();
    }

    // ── partner setting (super_admin only, audited) ──

    public function test_partner_setting_is_super_admin_only_and_audited(): void
    {
        $this->auth($this->directorToken)->getJson('/api/v1/system/settings/campus-partners')->assertForbidden();
        $this->auth($this->directorToken)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => []])->assertForbidden();
        $this->assertSame(json_encode([[self::BILLING, self::PARTNER]]), SystemSetting::get(TeachingCampus::SETTING_KEY));

        $super = $this->tokenFor($this->mkUser('S'));
        $a = Campus::factory()->create()->id;
        $b = Campus::factory()->create()->id;
        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$b, $a], [$a, $b]]])
            ->assertOk()->assertJsonPath('pairs', [[min($a, $b), max($a, $b)]]);
        $this->assertSame([[min($a, $b), max($a, $b)]], TeachingCampus::pairs());
        $this->assertTrue(DB::table('security_audit_events')->where('event_type', 'settings.campus_partners_changed')->exists());
        $this->auth($super)->getJson('/api/v1/system/settings/campus-partners')->assertOk()->assertJsonPath('pairs', [[min($a, $b), max($a, $b)]]);

        // A course on a pair that the next change removes is counted, never rewritten.
        $course = $this->course($this->homeTeacherId);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['teaching_campus_id' => self::PARTNER]);
        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$a, $b]]])
            ->assertOk()->assertJsonPath('affected_courses', 1);
        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$a, $b], [self::BILLING, self::PARTNER]]])
            ->assertOk()->assertJsonPath('affected_courses', 0);
        $this->assertSame(self::PARTNER, (int) $course->fresh()->teaching_campus_id);
        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$a, $b]]])->assertOk();

        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$a, $a]]])->assertStatus(422);
        $this->auth($super)->putJson('/api/v1/system/settings/campus-partners', ['pairs' => [[$a, 999999]]])->assertStatus(422);
        $this->assertSame([[min($a, $b), max($a, $b)]], TeachingCampus::pairs());
    }

    public function test_campuses_index_exposes_only_active_partner_campuses_for_authorized_campuses(): void
    {
        $partnerName = (string) DB::table('Campus')->where('id', self::PARTNER)->value('name');
        $this->assertNotSame('', $partnerName);
        $inactivePartner = Campus::factory()->create(['name' => '停用分校', 'active' => false]);
        SystemSetting::set(TeachingCampus::SETTING_KEY, json_encode([
            [self::BILLING, self::PARTNER],
            [self::BILLING, $inactivePartner->id],
        ]));

        $rows = $this->auth($this->directorToken)->getJson('/api/v1/campuses')->assertOk()->json();
        $this->assertCount(1, $rows);
        $this->assertSame(self::BILLING, (int) $rows[0]['id']);
        $this->assertSame([['id' => self::PARTNER, 'name' => $partnerName]], $rows[0]['partner_campuses']);

        // #5855: campuses of one site need no 上課分校 choice, so the pair is not offered to the form.
        config(['perfflags.clash_exempt_campus_pairs' => self::BILLING . '-' . self::PARTNER]);
        $this->assertSame([], $this->auth($this->directorToken)->getJson('/api/v1/campuses')->assertOk()->json('0.partner_campuses'));
        $this->assertSame([null, null], TeachingCampus::requested(self::PARTNER, self::BILLING, 'director'));
        config(['perfflags.clash_exempt_campus_pairs' => '']);

        // Public /api/v1/branches never exposes partner_campuses.
        $publicRows = $this->getJson('/api/v1/branches')->assertOk()->json();
        foreach ($publicRows as $row) {
            $this->assertArrayNotHasKey('partner_campuses', $row);
        }

        // Availability for a partner-only teacher requires validated teaching_campus_id + student_id context.
        $date = Carbon::now()->addDays(7)->toDateString();
        $this->auth($this->directorToken)
            ->getJson("/api/v1/teachers/{$this->partnerTeacherId}/availability?date={$date}")
            ->assertForbidden();
        $this->auth($this->directorToken)
            ->getJson("/api/v1/teachers/{$this->partnerTeacherId}/availability?date={$date}&teaching_campus_id=" . self::PARTNER . "&student_id={$this->studentId}")
            ->assertOk();
        $foreignStudent = $this->studentAt(self::OTHER);
        $this->auth($this->directorToken)
            ->getJson("/api/v1/teachers/{$this->partnerTeacherId}/availability?date={$date}&teaching_campus_id=" . self::PARTNER . "&student_id={$foreignStudent}")
            ->assertForbidden();
    }

    public function test_a_malformed_stored_setting_means_no_partners(): void
    {
        foreach (['not json', '{"a":1}', '[[1,1]]', '[[1,3],[2]]', '[["x",3]]', '"11-13"'] as $raw) {
            SystemSetting::set(TeachingCampus::SETTING_KEY, $raw);
            $this->assertSame([], TeachingCampus::pairs(), $raw);
            $this->assertFalse(TeachingCampus::arePartners(self::BILLING, self::PARTNER), $raw);
        }
    }

    public function test_default_pairs_and_resolver(): void
    {
        DB::table('system_settings')->where('key', TeachingCampus::SETTING_KEY)->delete();
        $this->assertSame([[11, 13]], TeachingCampus::pairs());
        $this->assertTrue(TeachingCampus::arePartners(13, 11));
        $this->assertFalse(TeachingCampus::arePartners(11, 12));

        $course = $this->course($this->homeTeacherId);
        $this->assertSame(self::BILLING, $course->teachingCampusId());
        $this->assertSame('COALESCE(sc.teaching_campus_id, st.CampusID)', StudentClass::teachingCampusSql());
        $this->expectException(\InvalidArgumentException::class);
        StudentClass::teachingCampusSql('sc; DROP', 'st');
    }

    public function test_partner_classmate_can_renew_and_convert_trial_when_peer_is_taught_at_same_teaching_campus(): void
    {
        // Reproduces 興隆 (BILLING) student taught at 木柵 (PARTNER) alongside a 木柵 native classmate:
        // neither count renewal, monthly renewal, nor partner trial conversion may hit false cross_campus 409.
        $slotDate = Carbon::now()->addDays(14);
        $weekday = $slotDate->dayOfWeekIso;
        $partnerDirector = $this->mkUser('A');
        UserCampus::create(['CampusID' => self::PARTNER, 'UserID' => $partnerDirector, 'Admin' => 1, 'Approved' => 1]);
        $partnerToken = $this->tokenFor($partnerDirector);

        // 1) Peer course: billed at BILLING (興隆), taught at PARTNER (木柵), one_on_three.
        $peer = StudentClass::create([
            'StudentID' => $this->studentAt(self::BILLING), 'TeacherID' => $this->dualTeacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'ClassType' => 'one_on_three', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 8, 'UsedSessions' => 0, 'Rate' => 500, 'TotalHours' => 16, 'Charge' => 4000, 'Pay' => 0, 'Paid' => 0,
            'Stop' => 0, 'by1' => 0, 'MDate' => now(), 'week' => $weekday, 'time' => '18:00:00',
            'StartDate' => Carbon::now()->subMonth()->toDateString(), 'EndDate' => Carbon::now()->addMonths(3)->toDateString(),
        ]);
        $peer->forceFill(['teaching_campus_id' => self::PARTNER])->save();
        \App\Models\ClassSession::create([
            'StudentClassID' => $peer->ID, 'SessionDate' => $slotDate->toDateString(),
            'StartTime' => '18:00:00', 'EndTime' => '20:00:00', 'Status' => 'scheduled',
        ]);

        // 2) Native PARTNER (木柵) classmate renews count course in the exact same slot -> succeeds (not cross_campus 409).
        $nativeCount = StudentClass::create([
            'StudentID' => $this->studentAt(self::PARTNER), 'TeacherID' => $this->dualTeacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'ClassType' => 'one_on_three', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 1, 'UsedSessions' => 7, 'Rate' => 500, 'TotalHours' => 16, 'Charge' => 4000, 'Pay' => 4000, 'Paid' => 1,
            'Stop' => 0, 'by1' => 0, 'MDate' => now(), 'week' => $weekday, 'time' => '18:00:00',
            'StartDate' => Carbon::now()->subMonth()->toDateString(), 'EndDate' => Carbon::now()->addDays(7)->toDateString(),
        ]);
        $this->auth($partnerToken)->postJson("/api/v1/student-classes/{$nativeCount->ID}/purchase-batch", [
            'sessions' => 4, 'start_date' => $slotDate->toDateString(), 'mode' => 'new_purchase',
        ])->assertSuccessful();

        // 3) Partner trial (billed at BILLING, taught at PARTNER) converts to formal one_on_three in the same slot -> succeeds & preserves teaching_campus_id.
        $partnerTrial = StudentClass::create([
            'StudentID' => $this->studentAt(self::BILLING), 'TeacherID' => $this->dualTeacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'ClassType' => 'trial', 'trial_target_class_type' => 'one_on_three', 'ScheduleMode' => 'count',
            'SessionCount' => 1, 'SessionDuration' => 120, 'RemainingSessions' => 0, 'UsedSessions' => 1,
            'Rate' => 500, 'TotalHours' => 2, 'Charge' => 500, 'Pay' => 0, 'Paid' => 0,
            'Stop' => 0, 'by1' => 0, 'MDate' => now(), 'week' => $weekday, 'time' => '18:00:00',
            'StartDate' => Carbon::now()->subWeek()->toDateString(), 'EndDate' => Carbon::now()->addMonth()->toDateString(),
        ]);
        $partnerTrial->forceFill(['teaching_campus_id' => self::PARTNER])->save();
        $convRes = $this->auth($this->directorToken)->postJson("/api/v1/student-classes/{$partnerTrial->ID}/convert-trial", [
            'sessions' => 4, 'start_date' => $slotDate->toDateString(), 'class_type' => 'one_on_three',
        ])->assertSuccessful();
        $convertedId = (int) ($convRes->json('new_course.id') ?? 0);
        $this->assertGreaterThan(0, $convertedId);
        $this->assertSame(self::PARTNER, (int) DB::table('StudentClass')->where('ID', $convertedId)->value('teaching_campus_id'));
    }

    public function test_multi_subject_package_rejects_cross_campus_clash_on_shared_off_pattern_opening_date(): void
    {
        DB::table('Subject')->insertOrIgnore([
            ['id' => 1, 'Subject_Name' => 'Math', 'School_id' => 1, 'Grade_no' => 1],
            ['id' => 2, 'Subject_Name' => 'English', 'School_id' => 1, 'Grade_no' => 1],
        ]);
        $studentId = $this->studentAt(self::BILLING);
        $openingFriday = Carbon::today()->addDays(7)->next(Carbon::FRIDAY)->toDateString();

        // Different teachers & different weekly weekdays (Mon vs Wed) in a group package, but shared off-pattern
        // Friday opening date with overlapping times across home (BILLING) and partner (PARTNER) campuses -> 409 + rollback.
        $res = $this->auth($this->directorToken)->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $studentId, 'branch_id' => self::BILLING, 'name' => '跨校首堂撞期方案',
            'total_sessions' => 4, 'rate' => 500, 'class_type' => 'one_on_three',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $this->homeTeacherId, 'duration_hours' => 2,
                    'days_of_week' => [1], 'start_time' => '16:00', 'start_date' => $openingFriday],
                ['subject_id' => 2, 'teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER,
                    'duration_hours' => 2, 'days_of_week' => [3], 'start_time' => '17:00', 'start_date' => $openingFriday],
            ],
        ]);
        $this->assertSame(409, $res->status(), $res->getContent());
        $res->assertJsonPath('conflicts.0.type', 'cross_campus')
            ->assertJsonPath('conflicts.0.schedule_date', $openingFriday);
        $this->assertSame(0, StudentClass::where('StudentID', $studentId)->count());
        $this->assertSame(0, DB::table('course_packages')->where('student_id', $studentId)->count());

        // Non-overlapping times on the same off-pattern opening date succeed.
        $this->auth($this->directorToken)->postJson('/api/v1/course-packages/create-multi-subject', [
            'student_id' => $studentId, 'branch_id' => self::BILLING, 'name' => '跨校錯開方案',
            'total_sessions' => 4, 'rate' => 500, 'class_type' => 'one_on_three',
            'subjects' => [
                ['subject_id' => 1, 'teacher_id' => $this->homeTeacherId, 'duration_hours' => 2,
                    'days_of_week' => [1], 'start_time' => '14:00', 'start_date' => $openingFriday],
                ['subject_id' => 2, 'teacher_id' => $this->partnerTeacherId, 'teaching_campus_id' => self::PARTNER,
                    'duration_hours' => 2, 'days_of_week' => [3], 'start_time' => '16:00', 'start_date' => $openingFriday],
            ],
        ])->assertCreated();
    }

    public function test_force_partial_rebuild_still_rejects_teacher_conflict_on_locked_regular_session(): void
    {
        $monday = Carbon::today()->addDays(7)->next(Carbon::MONDAY)->toDateString();
        $moving = $this->course($this->homeTeacherId);
        $moving->forceFill(['week' => 1, 'time' => '15:00', 'duration1' => 120])->save();
        $lockedSessionId = (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $moving->ID, 'SessionDate' => $monday,
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled',
            'IsContractException' => 0,
        ]);
        // Reference the regular Monday session in StudentSignIn so lockedClassSessionIds() pins it in place.
        \App\Models\StudentSignIn::create([
            'StudentID' => $moving->StudentID, 'StudentClassID' => $moving->ID,
            'ClassSessionID' => $lockedSessionId, 'SignInDT' => now(),
            'Status' => 'present', 'MDT' => now(),
        ]);

        // New teacher is free on Tuesday, but already booked on Monday 15:00 at the same campus.
        $occupied = $this->course($this->dualTeacherId);
        DB::table('ClassSession')->insert([
            'StudentClassID' => $occupied->ID, 'SessionDate' => $monday,
            'StartTime' => '15:00:00', 'EndTime' => '17:00:00', 'Status' => 'scheduled',
        ]);

        $this->update($moving, [
            'teacher_id' => $this->dualTeacherId,
            'days_of_week' => [2], 'start_time' => '15:00',
            'day_time_slots' => [['day' => 2, 'start_time' => '15:00']],
            'duration_hours' => 2, 'force_partial_rebuild' => true,
        ])->assertConflict()->assertJsonPath('code', 'teacher_schedule_conflict');
        $this->assertSame($this->homeTeacherId, (int) $moving->fresh()->TeacherID);
        $this->assertDatabaseHas('ClassSession', [
            'id' => $lockedSessionId, 'SessionDate' => $monday, 'StartTime' => '15:00:00', 'Status' => 'scheduled',
        ]);
    }

    // ── helpers ──

    private function create(array $over)
    {
        $plan = [['session_date' => Carbon::now()->addDays(7)->toDateString(), 'start_time' => '14:00', 'kind' => 'future', 'duration_minutes' => 120]];
        $payload = array_merge([
            'branch_id' => self::BILLING, 'confirmed_dates' => [], 'future_dates' => [], 'student_id' => $this->studentId,
            'subject' => 'Math', 'class_type' => 'one_on_one', 'payment_type' => 'session',
            'price_per_session' => 500, 'duration_minutes' => 120, 'start_time' => '14:00', 'days_of_week' => [1, 2, 3, 4, 5, 6, 7],
            'course_start_date' => Carbon::now()->addDays(7)->toDateString(), 'total_classes' => 1, 'session_plan' => $plan,
        ], $over);

        return $this->auth($this->directorToken)->postJson('/api/v1/class-sessions/batch', $payload);
    }

    /** A paid count course at its last lesson, taught at the partner campus by a teacher bound there. */
    private function renewableCourse(): StudentClass
    {
        $course = $this->course($this->dualTeacherId);
        DB::table('StudentClass')->where('ID', $course->ID)->update([
            'Paid' => 1, 'Charge' => 4000, 'UsedSessions' => 7, 'RemainingSessions' => 1,
            'week' => Carbon::now()->addDays(14)->dayOfWeekIso, 'time' => '20:00:00', 'teaching_campus_id' => self::PARTNER,
        ]);

        return $course->fresh();
    }

    private function renew(StudentClass $course)
    {
        return $this->auth($this->directorToken)->postJson("/api/v1/student-classes/{$course->ID}/purchase-batch",
            ['sessions' => 2, 'start_date' => Carbon::now()->addDays(14)->toDateString(), 'mode' => 'new_purchase']);
    }

    private function update(StudentClass $course, array $payload)
    {
        return $this->auth($this->directorToken)->putJson('/api/v1/student-classes/' . $course->ID, $payload);
    }

    private function course(int $teacherId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $this->studentAt(self::BILLING), 'TeacherID' => $teacherId, 'GradeID' => 1, 'SubjectID' => 1,
            'ClassType' => 'one_on_one', 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120,
            'RemainingSessions' => 8, 'UsedSessions' => 0, 'Rate' => 500, 'TotalHours' => 16, 'Charge' => 4000, 'Pay' => 4000, 'Paid' => 0,
            'Stop' => 0, 'by1' => 0, 'MDate' => now(),
            'StartDate' => Carbon::now()->subMonth()->toDateString(), 'EndDate' => Carbon::now()->addMonths(3)->toDateString(),
        ]);
    }

    private function auth(string $token)
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json']);
    }

    /** @param int[] $campusIds */
    private function teacherAt(array $campusIds): int
    {
        $id = $this->mkUser('T');
        foreach ($campusIds as $campusId) {
            $this->teacherBind($id, $campusId);
        }

        return $id;
    }

    private function teacherBind(int $teacherId, int $campusId): void
    {
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $teacherId, 'Admin' => 0, 'Approved' => 1]);
    }

    private function studentAt(int $campusId): int
    {
        return (int) Student::create([
            'name' => 'tc' . uniqid(), 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '',
        ])->id;
    }

    private function room(int $campusId, ?string $name = null, int $capacity = 3): int
    {
        return (int) DB::table('rooms')->insertGetId(['campus_id' => $campusId, 'name' => $name ?? 'r' . uniqid(), 'capacity' => $capacity,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function tokenFor(int $userId): string
    {
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $userId, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function mkUser(string $type): int
    {
        return (int) User::create(['LoginName' => strtolower($type) . uniqid() . '@e.com', 'Name' => $type . uniqid(), 'PSW' => 'secret',
            'type' => $type, 'phone' => '0900000000', 'MustChangePassword' => false])->id;
    }
}
