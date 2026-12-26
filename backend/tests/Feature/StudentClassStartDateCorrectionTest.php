<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\CoursePackage;
use App\Models\SecurityAuditEvent;
use App\Models\Student;
use App\Models\StudentClass;
use App\Models\User;
use App\Models\UserCampus;
use App\Services\StudentClassStartDateCorrection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** #6627: POST student-classes/{id}/start-date moves StartDate earlier and changes nothing else. All data is synthetic. */
class StudentClassStartDateCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const OLD = '2026-10-04';
    private const FIRST = '2026-09-20';

    private const TABLES = ['ClassSession', 'schedules', 'StudentSingIn', 'LearningRecord', 'session_deduction_ledger',
        'package_session_ledger', 'course_packages', 'Invoice', 'InvoiceItem', 'Payment', 'payment_reports'];

    public function test_preview_is_the_default_and_changes_nothing(): void
    {
        $course = $this->courseWithHistory();
        $before = $this->snapshot();
        $contract = $this->contract($course);
        $audits = DB::table('security_audit_events')->count();

        foreach ([[], ['dry_run' => true]] as $extra) {
            $res = $this->correct($course, self::FIRST, $extra)->assertOk();
            $res->assertExactJson([
                'dry_run' => true,
                'before' => ['start_date' => self::OLD],
                'after' => ['start_date' => self::FIRST],
                'lessons_before_new_start' => 0,
                'lessons_unchanged' => true,
                'preview_token' => $res->json('preview_token'),
                'correction_id' => null,
            ]);
        }
        $this->correct($course, self::FIRST, ['dry_run' => null])->assertStatus(422);
        $this->correct($course, '2026-09-21')->assertStatus(422);

        $this->assertSame($before, $this->snapshot());
        $this->assertSame($contract, $this->contract($course));
        $this->assertSame($audits, DB::table('security_audit_events')->count(), 'a preview writes no audit row');
    }

    public function test_write_moves_only_the_start_date_and_keeps_counters_with_attended_history(): void
    {
        $course = $this->courseWithHistory();
        $before = $this->snapshot();
        $contract = $this->contract($course);

        $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()
            ->assertJson(['dry_run' => false, 'before' => ['start_date' => self::OLD], 'after' => ['start_date' => self::FIRST], 'lessons_before_new_start' => 0]);

        $this->assertSame($before, $this->snapshot(), 'every lesson, bill and ledger row is identical');
        $after = $this->contract($course);
        $this->assertStringStartsWith(self::FIRST, (string) $after['StartDate']);
        $this->assertSame($contract, array_replace($after, ['StartDate' => $contract['StartDate']]), 'no other contract column moved');

        $audit = DB::table('security_audit_events')->where('event_type', 'student_class.start_date_correction')->sole();
        $this->assertSame(SecurityAuditEvent::ref('student_class', $course->ID), $audit->subject_ref);
        $this->assertSame(1, (int) $audit->campus_id);
        $meta = json_decode((string) $audit->metadata, true);
        $this->assertSame([self::OLD, self::FIRST, hash('sha256', '合成測試原因')], [$meta['previous_start_date'], $meta['new_start_date'], $meta['reason_hash']]);

        // The same date again is a no-op: nothing to record.
        $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk();
        $this->assertSame(1, DB::table('security_audit_events')->where('event_type', 'student_class.start_date_correction')->count());
    }

    public function test_a_stored_renewal_price_survives(): void
    {
        $course = $this->courseWithHistory();
        DB::table('StudentClass')->where('ID', $course->ID)->update(['agreed_renewal_price' => 900, 'PackageID' => $this->package($course)->id]);

        $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk();

        $this->assertSame(900, (int) $this->contract($course)['agreed_renewal_price']);
    }

    public function test_later_date_and_date_after_the_first_held_lesson_are_refused(): void
    {
        $course = $this->courseWithHistory();

        $this->assertRefused($course, '2026-10-05', 422, 'start_date_not_earlier');
        $this->assertRefused($course, '2026-09-21', 422, 'start_date_after_first_held_lesson');
        $this->assertRefused($course, self::OLD, 422, 'start_date_after_first_held_lesson');
        $this->assertSame(3, DB::table('security_audit_events')->where('event_type', 'student_class.edit_blocked')->count());
    }

    public function test_a_later_date_is_refused_even_when_every_lesson_is_later_still(): void
    {
        $course = $this->course($this->student(1)->id);
        $this->lesson($course->ID, '2026-10-18', 'attended');

        $this->assertRefused($course, '2026-10-11', 422, 'start_date_not_earlier');
    }

    public function test_only_a_lesson_that_was_really_held_is_evidence(): void
    {
        // Cancelled, planned and leave lessons are not evidence; the ones left before the new start are counted.
        $course = $this->courseWithHistory();
        foreach (['2026-09-06' => 'cancelled', '2026-09-08' => 'scheduled', '2026-09-10' => 'leave'] as $date => $status) {
            $this->lesson($course->ID, $date, $status);
        }
        $this->correct($course, self::FIRST)->assertOk()->assertJson(['lessons_before_new_start' => 2]);

        $none = $this->course($this->student(1)->id);
        $this->lesson($none->ID, '2026-09-06', 'cancelled');
        $this->lesson($none->ID, '2026-09-13', 'scheduled');
        $this->assertRefused($none, '2026-09-06', 422, 'start_date_no_held_lesson');

        // Marked attended, but without a debit or a sign-in; a reversed debit or an absent or voided sign-in proves nothing.
        $marked = $this->course($this->student(1)->id);
        $lesson = $this->lesson($marked->ID, self::FIRST, 'attended');
        $this->assertRefused($marked, self::FIRST, 422, 'start_date_held_lesson_unproven');
        $this->debit($marked, $lesson);
        $this->correct($marked, self::FIRST)->assertOk();
        $this->debit($marked, $lesson, 'reverse');
        $this->assertRefused($marked, self::FIRST, 422, 'start_date_held_lesson_unproven');
        $signIn = DB::table('StudentSingIn')->insertGetId(['StudentClassID' => $marked->ID, 'StudentID' => $marked->StudentID,
            'ClassSessionID' => $lesson, 'SignInDT' => self::FIRST . ' 23:00:00', 'Status' => 'absent']);
        $this->assertRefused($marked, self::FIRST, 422, 'start_date_held_lesson_unproven');
        DB::table('StudentSingIn')->where('id', $signIn)->update(['Status' => 'late', 'VoidedAt' => now()]);
        $this->assertRefused($marked, self::FIRST, 422, 'start_date_held_lesson_unproven');
        DB::table('StudentSingIn')->where('id', $signIn)->update(['VoidedAt' => null]);
        $this->correct($marked, self::FIRST)->assertOk();
    }

    public function test_a_debit_on_the_shared_plan_is_evidence(): void
    {
        $course = $this->course($this->student(1)->id);
        $package = $this->package($course);
        DB::table('StudentClass')->where('ID', $course->ID)->update(['PackageID' => $package->id]);
        $lesson = $this->lesson($course->ID, self::FIRST, 'completed');
        $this->assertRefused($course, self::FIRST, 422, 'start_date_held_lesson_unproven');

        DB::table('package_session_ledger')->insert(['package_id' => $package->id, 'student_class_id' => $course->ID, 'class_session_id' => $lesson,
            'delta' => -1, 'reason' => 'attended', 'created_at' => now()]);
        $this->correct($course, self::FIRST)->assertOk();
    }

    public function test_settlement_locked_contracts_are_refused(): void
    {
        foreach ([['settlement_locked_at' => now()], ['closed_reason' => 'usage_settled', 'Stop' => 1], ['closed_reason' => 'waived', 'Stop' => 1]] as $lock) {
            $course = $this->courseWithHistory();
            DB::table('StudentClass')->where('ID', $course->ID)->update($lock);
            $this->assertRefused($course, self::FIRST, 409, 'start_date_settlement_locked');
        }
        // A refunded contract is stopped before the controller, by the route group's refuse_terminal middleware.
        $refunded = $this->courseWithHistory();
        DB::table('StudentClass')->where('ID', $refunded->ID)->update(['closed_reason' => 'refunded', 'Stop' => 1]);
        $this->assertRefused($refunded, self::FIRST, 422, 'course_refunded');
    }

    public function test_a_monthly_contract_is_refused_whenever_its_billing_period_would_widen(): void
    {
        $unbilled = $this->monthlyCourse();
        $this->assertRefused($unbilled, self::FIRST, 409, 'start_date_monthly_widens_billing');
        $this->assertRefused($unbilled, '2026-09-19', 409, 'start_date_monthly_widens_billing');

        // Inside a month the contract already bills, and with that month billed.
        $sameMonth = $this->course($this->student(1)->id);
        $this->debit($sameMonth, $this->lesson($sameMonth->ID, '2026-10-02', 'attended'));
        DB::table('StudentClass')->where('ID', $sameMonth->ID)->update(['ScheduleMode' => 'date']);
        $this->assertRefused($sameMonth, '2026-10-02', 409, 'start_date_monthly_widens_billing');
        $this->invoice($sameMonth, (int) $sameMonth->ID);
        $this->assertRefused($sameMonth, '2026-10-02', 409, 'start_date_monthly_widens_billing');

        // A lesson-count member of a plan that is billed by the month.
        $member = $this->courseWithHistory();
        $package = $this->package($member);
        DB::table('StudentClass')->where('ID', $member->ID)->update(['PackageID' => $package->id]);
        $this->correct($member, self::FIRST)->assertOk();
        DB::table('course_packages')->where('id', $package->id)->update(['billing_mode' => 'date']);
        $this->assertRefused($member, self::FIRST, 409, 'start_date_monthly_widens_billing');
    }

    public function test_billed_lesson_count_contract_is_allowed_and_its_bill_is_unchanged(): void
    {
        $course = $this->courseWithHistory();
        $this->invoice($course, (int) $course->ID);
        $before = $this->snapshot();

        $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_other_campus_teacher_and_bad_input_are_refused(): void
    {
        $course = $this->courseWithHistory();
        $contract = $this->contract($course);

        $this->correct($course, self::FIRST, ['dry_run' => false], $this->token(2))->assertStatus(403);
        $this->correct($course, self::FIRST, ['dry_run' => false], $this->token(1, 'T', 0))->assertStatus(403);
        $this->correct($course, self::FIRST, ['dry_run' => false, 'reason' => ''])->assertStatus(422);
        $this->correct($course, '0026-09-20', ['dry_run' => false])->assertStatus(422);

        $this->assertSame($contract, $this->contract($course));

        $this->correct($course, self::FIRST, ['dry_run' => false], $this->token(2, 'S'))->assertOk(); // super_admin: any campus
    }

    public function test_shared_plan_member_is_allowed_and_the_plan_is_unchanged(): void
    {
        $course = $this->courseWithHistory();
        $sibling = $this->course((int) $course->StudentID);
        $package = $this->package($course);
        DB::table('StudentClass')->whereIn('ID', [$course->ID, $sibling->ID])->update(['PackageID' => $package->id]);
        $before = $this->snapshot();
        $siblingBefore = $this->contract($sibling);

        $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk();

        $this->assertStringStartsWith(self::FIRST, (string) $this->contract($course)['StartDate']);
        $this->assertSame($before, $this->snapshot(), 'plan balance and ledger included');
        $this->assertSame($siblingBefore, $this->contract($sibling));
    }

    public function test_a_write_needs_the_token_of_a_current_preview(): void
    {
        $course = $this->courseWithHistory();
        $stale = $this->correct($course, self::FIRST)->json('preview_token');
        $write = fn (array $extra, string $date = self::FIRST) => $this->correct($course, $date, ['dry_run' => false] + $extra);

        $this->assertOutdated($course, $write(['preview_token' => str_repeat('0', 64)]));
        $this->assertOutdated($course, $write(['preview_token' => $stale], '2026-09-19')); // previewed another date
        $this->postJson("/api/v1/student-classes/{$course->ID}/start-date", ['start_date' => self::FIRST, 'reason' => 'x', 'dry_run' => false],
            ['Authorization' => 'Bearer ' . $this->token(1)])->assertStatus(409)->assertJson(['code' => 'changed_since_preview']);

        // Someone else moved the date, to another date the old preview would still be earlier than.
        DB::table('StudentClass')->where('ID', $course->ID)->update(['StartDate' => '2026-10-01']);
        $this->assertOutdated($course, $write(['preview_token' => $stale]));
        DB::table('StudentClass')->where('ID', $course->ID)->update(['StartDate' => self::OLD]);

        // The first lesson's record changed, with its date the same.
        $first = DB::table('ClassSession')->where('StudentClassID', $course->ID)->orderBy('SessionDate')->value('id');
        DB::table('ClassSession')->where('id', $first)->update(['Status' => 'leave']);
        $this->assertOutdated($course, $write(['preview_token' => $stale]));
        DB::table('ClassSession')->where('id', $first)->update(['Status' => 'attended']);

        // The contract itself changed.
        foreach (['EndDate' => '2026-11-30', 'Stop' => 1, 'ScheduleMode' => 'date', 'settlement_locked_at' => '2026-10-20 00:00:00'] as $column => $value) {
            $was = $this->contract($course)[$column];
            DB::table('StudentClass')->where('ID', $course->ID)->update([$column => $value]);
            $this->assertOutdated($course, $write(['preview_token' => $stale]));
            DB::table('StudentClass')->where('ID', $course->ID)->update([$column => $was]);
        }

        $write(['preview_token' => $stale])->assertOk();
    }

    public function test_the_campus_is_checked_again_on_the_locked_student(): void
    {
        $course = $this->courseWithHistory();
        $contract = $this->contract($course);
        $service = app(StudentClassStartDateCorrection::class);
        $course->load('student'); // what the controller saw: campus 1
        DB::table('Student')->where('id', $course->StudentID)->update(['CampusID' => 2]); // the transfer lands in between

        $data = ['start_date' => self::FIRST, 'reason' => 'x'];
        $this->assertSame(403, $service->correct($course, $data, [1], 1)['status']);
        $this->assertSame(403, $service->correct($course, $data, [], 1)['status'], 'no campus grants none');
        $this->assertSame(403, $service->undo($course, ['reason' => 'x'], [1], 1)['status']);
        $this->assertSame(200, $service->correct($course, $data, [2], 1)['status']);
        $this->assertSame($contract, $this->contract($course));
    }

    public function test_undo_puts_the_recorded_date_back_and_changes_nothing_else(): void
    {
        $course = $this->courseWithHistory();
        $contract = $this->contract($course);
        $before = $this->snapshot();
        $this->undo($course)->assertStatus(409)->assertJson(['code' => 'start_date_nothing_to_undo']);

        $id = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
        $this->undo($course, [], $this->token(1))->assertStatus(403); // a director cannot
        $preview = $this->undo($course)->assertOk()->assertJson(['dry_run' => true, 'before' => ['start_date' => self::FIRST],
            'after' => ['start_date' => self::OLD], 'lessons_before_new_start' => 2, 'correction_id' => $id]);
        $this->assertNotEmpty($preview->json('correction_id'));
        foreach ([[], ['correction_id' => $id], ['current_start_date' => self::FIRST], ['correction_id' => $id, 'current_start_date' => self::OLD],
            ['correction_id' => '00000000-0000-4000-8000-000000000000', 'current_start_date' => self::FIRST]] as $expected) {
            $this->undo($course, ['dry_run' => false] + $expected)->assertStatus(409)->assertJson(['code' => 'start_date_correction_mismatch']);
        }
        $this->assertStringStartsWith(self::FIRST, (string) $this->contract($course)['StartDate']);

        $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])->assertOk();

        $this->assertSame($contract, $this->contract($course));
        $this->assertSame($before, $this->snapshot());
        $meta = json_decode((string) DB::table('security_audit_events')->where('event_type', 'student_class.start_date_correction_undone')->sole()->metadata, true);
        $this->assertSame([self::FIRST, self::OLD], [$meta['previous_start_date'], $meta['new_start_date']]);
        // Once undone it stays undone, even if the date comes back some other way.
        DB::table('StudentClass')->where('ID', $course->ID)->update(['StartDate' => self::FIRST]);
        $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])->assertStatus(409)->assertJson(['code' => 'start_date_nothing_to_undo']);
    }

    public function test_undo_is_refused_when_anything_it_checks_changed_since(): void
    {
        $first = fn (StudentClass $c) => DB::table('ClassSession')->where('StudentClassID', $c->ID)->orderBy('SessionDate')->limit(1);
        $between = fn (StudentClass $c) => DB::table('ClassSession')->where('StudentClassID', $c->ID)->where('SessionDate', '2026-09-27');
        $contract = fn (StudentClass $c) => DB::table('StudentClass')->where('ID', $c->ID);
        $changes = [
            'start_date_nothing_to_undo' => [fn ($c) => $contract($c)->update(['StartDate' => '2026-09-01'])],
            'start_date_settlement_locked' => [fn ($c) => $contract($c)->update(['settlement_locked_at' => now()])],
            'changed_since_correction' => [
                fn ($c) => $contract($c)->update(['EndDate' => '2026-11-30']),
                fn ($c) => $contract($c)->update(['Stop' => 1]),
                fn ($c) => $contract($c)->update(['ScheduleMode' => 'date']),
                fn ($c) => $contract($c)->update(['PackageID' => $this->package($c)->id]),
                fn ($c) => DB::table('Student')->where('id', $c->StudentID)->update(['CampusID' => 2]),
                fn ($c) => $first($c)->update(['Status' => 'leave']),
                // Lessons between the two dates: the undo would leave them before the start date.
                fn ($c) => $this->lesson($c->ID, '2026-09-29', 'scheduled'),
                fn ($c) => $this->lesson($c->ID, '2026-09-29', 'cancelled'),
                fn ($c) => $between($c)->update(['StudentClassID' => $this->course((int) $c->StudentID)->ID]),
                fn ($c) => $between($c)->update(['StartTime' => '22:00']),
                fn ($c) => DB::table('session_deduction_ledger')->where('student_class_id', $c->ID)->delete(),
            ],
        ];
        foreach ($changes as $code => $list) {
            foreach ($list as $change) {
                $course = $this->courseWithHistory();
                $id = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
                $change($course);
                $before = $this->contract($course);
                $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])->assertStatus(409)->assertJson(['code' => $code]);
                $this->assertSame($before, $this->contract($course));
            }
        }
    }

    public function test_a_lesson_added_after_the_undo_preview_stops_the_undo(): void
    {
        $course = $this->courseWithHistory();
        $id = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
        $this->undo($course)->assertOk()->assertJson(['lessons_before_new_start' => 2, 'correction_id' => $id]);
        $this->lesson($course->ID, '2026-09-29', 'scheduled');
        $contract = $this->contract($course);

        $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])
            ->assertStatus(409)->assertJson(['code' => 'changed_since_correction']);
        $this->assertSame($contract, $this->contract($course));

        // A later lesson, on or after both dates, is not affected by the undo and does not stop it.
        $other = $this->courseWithHistory();
        $id = $this->correct($other, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
        $this->lesson($other->ID, self::OLD, 'attended');
        $this->undo($other, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])->assertOk();
    }

    public function test_a_date_edited_away_and_back_is_no_longer_the_corrections_date(): void
    {
        $token = $this->token(1);
        $viaEdit = function (StudentClass $c, string $date) use ($token): void { // the normal course edit
            $this->putJson("/api/v1/student-classes/{$c->ID}", ['StudentID' => $c->StudentID, 'StartDate' => $date], ['Authorization' => 'Bearer ' . $token])->assertOk();
        };
        $viaModel = fn (StudentClass $c, string $date) => StudentClass::findOrFail($c->ID)->update(['StartDate' => $date]);
        foreach ([$viaEdit, $viaModel] as $write) {
            $course = $this->courseWithHistory();
            $id = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
            foreach (['2026-09-19', self::FIRST] as $date) {
                $write($course, $date);
                $this->assertStringStartsWith($date, (string) $this->contract($course)['StartDate']);
            }
            $this->assertSame(2, DB::table('security_audit_events')->where('event_type', 'student_class.start_date_correction_superseded')
                ->where('subject_ref', SecurityAuditEvent::ref('student_class', $course->ID))->count());

            $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])
                ->assertStatus(409)->assertJson(['code' => 'start_date_nothing_to_undo']);
        }

        // A contract that was never corrected records nothing, and neither does saving another column or the same date.
        $plain = $this->courseWithHistory();
        $viaModel($plain, '2026-10-01');
        $corrected = $this->courseWithHistory();
        $this->correct($corrected, self::FIRST, ['dry_run' => false])->assertOk();
        StudentClass::findOrFail($corrected->ID)->update(['Memo' => 'x', 'StartDate' => self::FIRST]);
        $this->assertSame(4, DB::table('security_audit_events')->where('event_type', 'student_class.start_date_correction_superseded')->count());
    }

    public function test_two_corrections_are_undone_in_reverse_order(): void
    {
        $course = $this->courseWithHistory();
        $contract = $this->contract($course);
        $first = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
        $second = $this->correct($course, '2026-09-13', ['dry_run' => false])->assertOk()->json('correction_id');

        $this->undo($course, ['dry_run' => false, 'correction_id' => $first, 'current_start_date' => '2026-09-13'])->assertStatus(409);
        $this->undo($course, ['dry_run' => false, 'correction_id' => $second, 'current_start_date' => '2026-09-13'])->assertOk();
        $this->undo($course, ['dry_run' => false, 'correction_id' => $first, 'current_start_date' => self::FIRST])->assertOk();
        $this->assertSame($contract, $this->contract($course));
    }

    public function test_a_plan_of_another_student_or_campus_is_refused(): void
    {
        foreach (['student_id' => 999999, 'campus_id' => 2] as $column => $value) {
            $course = $this->courseWithHistory();
            $package = $this->package($course);
            DB::table('StudentClass')->where('ID', $course->ID)->update(['PackageID' => $package->id]);
            $id = $this->correct($course, self::FIRST, ['dry_run' => false])->assertOk()->json('correction_id');
            DB::table('course_packages')->where('id', $package->id)->update([$column => $value]);
            $this->assertRefused($course, '2026-09-19', 409, 'start_date_package_mismatch');
            $this->undo($course, ['dry_run' => false, 'correction_id' => $id, 'current_start_date' => self::FIRST])
                ->assertStatus(409)->assertJson(['code' => 'start_date_package_mismatch']);
        }
    }

    private function undo(StudentClass $course, array $extra = [], ?string $token = null): TestResponse
    {
        return $this->postJson("/api/v1/student-classes/{$course->ID}/start-date/undo", $extra + ['reason' => '合成還原原因'],
            ['Authorization' => 'Bearer ' . ($token ?? $this->token(1, 'S'))]);
    }

    private function assertOutdated(StudentClass $course, TestResponse $response): void
    {
        $response->assertStatus(409)->assertJson(['code' => 'changed_since_preview']);
        $this->assertStringStartsNotWith(self::FIRST, (string) $this->contract($course)['StartDate']);
    }

    private function assertRefused(StudentClass $course, string $date, int $status, string $code): void
    {
        $contract = $this->contract($course);
        $this->correct($course, $date)->assertJson(['code' => $code])->assertStatus($status);
        $this->correct($course, $date, ['dry_run' => false])->assertJson(['code' => $code])->assertStatus($status);
        $this->assertSame($contract, $this->contract($course));
    }

    /** A write sends the token of a fresh preview unless the test passes its own. */
    private function correct(StudentClass $course, string $date, array $extra = [], ?string $token = null): TestResponse
    {
        if (($extra['dry_run'] ?? null) === false && !array_key_exists('preview_token', $extra)) {
            $extra += array_filter(['preview_token' => $this->correct($course, $date)->json('preview_token')]);
        }

        return $this->postJson("/api/v1/student-classes/{$course->ID}/start-date", $extra + ['start_date' => $date, 'reason' => '合成測試原因'],
            ['Authorization' => 'Bearer ' . ($token ?? $this->token(1))]);
    }

    /** Two lessons before StartDate (one attended with its debit), one attended after it, one still scheduled. */
    private function courseWithHistory(): StudentClass
    {
        $course = $this->course($this->student(1)->id);
        $attended = $this->lesson($course->ID, self::FIRST, 'attended');
        $this->lesson($course->ID, '2026-09-27', 'completed');
        $this->lesson($course->ID, '2026-10-11', 'attended');
        $this->lesson($course->ID, '2099-10-18', 'scheduled');
        $this->debit($course, $attended);

        return $course;
    }

    private function debit(StudentClass $course, int $lessonId, string $type = 'deduct'): void
    {
        DB::table('session_deduction_ledger')->insert(['student_class_id' => $course->ID, 'class_session_id' => $lessonId, 'event_type' => $type,
            'source' => 'attendance', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function monthlyCourse(): StudentClass
    {
        $course = $this->courseWithHistory();
        DB::table('StudentClass')->where('ID', $course->ID)->update(['ScheduleMode' => 'date', 'Paid' => 0]);

        return $course;
    }

    private function course(int $studentId): StudentClass
    {
        return StudentClass::create([
            'StudentID' => $studentId, 'GradeID' => 1, 'SubjectID' => 1, 'TeacherID' => 1, 'by1' => 1, 'Period' => 4,
            'StartDate' => self::OLD, 'EndDate' => '2026-12-31', 'TotalHours' => 16, 'Charge' => 8800, 'Paid' => 1, 'Rate' => 1100, 'MDate' => now(),
            'Stop' => 0, 'ScheduleMode' => 'count', 'SessionCount' => 8, 'SessionDuration' => 120, 'RemainingSessions' => 5,
            'ClassType' => 'one_on_one', 'UsedSessions' => 3, 'week' => 7, 'time' => '10:00',
        ]);
    }

    private function package(StudentClass $course): CoursePackage
    {
        return CoursePackage::create(['student_id' => $course->StudentID, 'campus_id' => 1, 'name' => '合成方案', 'billing_mode' => 'count',
            'total_sessions' => 16, 'remaining_sessions' => 13, 'used_sessions' => 3, 'rate' => 1100, 'paid' => true]);
    }

    private function lesson(int $courseId, string $date, string $status): int
    {
        return DB::table('ClassSession')->insertGetId(['StudentClassID' => $courseId, 'SessionDate' => $date, 'StartTime' => '23:00', 'EndTime' => '23:30', 'Status' => $status]);
    }

    private function invoice(StudentClass $course, int $headCourseId, string $status = 'unpaid'): int
    {
        return DB::table('Invoice')->insertGetId(['StudentID' => $course->StudentID, 'StudentClassID' => $headCourseId, 'IssueDate' => '2026-10-04', 'TotalAmount' => 100, 'Status' => $status]);
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function contract(StudentClass $course): array
    {
        return (array) DB::table('StudentClass')->where('ID', $course->ID)->first();
    }

    private function student(int $campusId): Student
    {
        return Student::create(['name' => '合成學生-' . uniqid(), 'CampusID' => $campusId, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
    }

    private function token(int $campusId, string $type = 'A', int $admin = 1): string
    {
        $user = User::create(['LoginName' => 'sdc-' . uniqid() . '@test.com', 'Name' => '合成人員', 'PSW' => 'secret', 'type' => $type, 'phone' => '0912345678']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $admin, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
