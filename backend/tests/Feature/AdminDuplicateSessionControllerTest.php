<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\CoursePackage;
use App\Models\User;
use App\Models\UserCampus;
use App\Support\SchedulerEvidence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminDuplicateSessionControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_p2_review_is_scoped_to_director_campus(): void
    {
        $ownCampus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $token = $this->directorToken($ownCampus->id);

        $this->seedDuplicatePair(studentId: 91001, campusId: $ownCampus->id);
        $this->seedDuplicatePair(studentId: 91002, campusId: $otherCampus->id);

        $res = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review');
        $res->assertOk();

        $groups = $res->json('data.groups');
        $this->assertCount(1, $groups);
        $this->assertSame(91001, $groups[0]['student_id']);
        $this->assertSame('學生91001', $groups[0]['student_name']);
        $this->assertNotEmpty($groups[0]['id']);
    }

    /** In-app 657/658: the 課表正確度 card counts exactly the groups the review page lists. */
    public function test_trust_card_duplicate_count_matches_p2_review_groups_including_ghost_pair(): void
    {
        $campus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        [, $keepSc] = $this->seedDuplicatePair(studentId: 91201, campusId: $campus->id);
        // Ghost pair: a 0-堂 shell contract beside a real one, same slot.
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $this->createSession($this->createCourse(91202, $campus->id, $teacherId, $subjectId, 8), 'attended');
        $this->createSession($this->createCourse(91202, $campus->id, $teacherId, $subjectId, 0), 'attended');
        $this->seedDuplicatePair(studentId: 91203, campusId: $otherCampus->id);
        // Next-7-day coverage so the empty-week card does not replace the duplicate card.
        DB::table('ClassSession')->insert([
            'StudentClassID' => $keepSc, 'SessionDate' => now()->addDay()->toDateString(),
            'StartTime' => '23:00:00', 'EndTime' => '23:50:00', 'Status' => 'scheduled', 'Note' => '',
        ]);

        $review = $this->withToken($token)
            ->getJson('/api/v1/admin/duplicate-sessions/p2-review?campus_id=' . $campus->id)
            ->assertOk()
            ->json('data');
        $this->assertSame(2, $review['total']);
        $reviewStudents = collect($review['groups'])->pluck('student_id')->sort()->values()->all();
        $this->assertSame([91201, 91202], $reviewStudents);

        $card = collect($this->withToken($token)
            ->getJson('/api/v1/director/operations-trust?branch_id=' . $campus->id)
            ->assertOk()
            ->json('data.decision_center.decisions'))->firstWhere('key', 'calendar_duplicate');
        $this->assertNotNull($card);
        $this->assertSame("偵測到 {$review['total']} 組跨約重複堂", $card['title']);
        $this->assertSame($review['total'], $card['people_total']);
        $this->assertSame($reviewStudents, collect($card['people'])->pluck('student_id')->sort()->values()->all());
        $this->assertSame('2026/06/10 17:00 有 2 門課重疊', $card['people'][0]['why']);
        $this->assertSame(1, $card['people'][0]['student_slot_total']);
    }

    public function test_ghost_pair_is_listed_read_only_and_patch_changes_nothing(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        [$groupId, $realSc, $shellSc, $realCs, $shellCs] = $this->seedGhostPair(91301, $campus->id);

        $group = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0');
        $this->assertTrue($group['manual_review']);

        foreach ([$realSc, $shellSc] as $keep) {
            $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
                'keep_student_class_id' => $keep,
            ])->assertStatus(422)->assertJsonPath('message', '請聯絡系統管理員處理這組');
        }

        $this->assertSame('attended', DB::table('ClassSession')->where('id', $realCs)->value('Status'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $shellCs)->value('Status'));
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $shellSc)->value('Stop'));
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $realSc)->value('Stop'));
    }

    /** Codex P1: a monthly contract (ScheduleMode=date, SessionCount=0) is never cancelled or stopped by review. */
    public function test_monthly_plus_prepaid_overlap_is_manual_review_and_never_stopped(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $prepaidSc = $this->createCourse(91304, $campus->id, $teacherId, $subjectId, 8);
        $monthlySc = $this->createCourse(91304, $campus->id, $teacherId, $subjectId, 0);
        DB::table('StudentClass')->where('ID', $monthlySc)->update(['ScheduleMode' => 'date']);
        $prepaidCs = $this->createSession($prepaidSc, 'attended');
        $monthlyCs = $this->createSession($monthlySc, 'attended');
        $groupId = rtrim(strtr(base64_encode('91304:2026-06-10:17:00'), '+/', '-_'), '=');

        $this->assertTrue($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.manual_review'));
        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $prepaidSc,
        ])->assertStatus(422);

        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $monthlySc)->value('Stop'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $monthlyCs)->value('Status'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $prepaidCs)->value('Status'));
    }

    /** #6216 (in-app #668): the counted course starts after the lesson, so it cannot own it; keep the monthly side. */
    public function test_ghost_pair_whose_counted_course_starts_after_the_lesson_keeps_the_monthly_side(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $monthlySc = $this->createCourse(91305, $campus->id, $teacherId, $subjectId, 0);
        $laterSc = $this->createCourse(91305, $campus->id, $teacherId, $subjectId, 8);
        DB::table('StudentClass')->where('ID', $monthlySc)->update(['ScheduleMode' => 'date', 'StartDate' => '2026-05-05 00:00:00']);
        DB::table('StudentClass')->where('ID', $laterSc)->update(['StartDate' => '2026-08-17 00:00:00']);
        $monthlyCs = $this->createSession($monthlySc, 'attended');
        $laterCs = $this->createSession($laterSc, 'attended');
        $groupId = rtrim(strtr(base64_encode('91305:2026-06-10:17:00'), '+/', '-_'), '=');

        $this->assertFalse($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.manual_review'));

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $laterSc,
        ])->assertStatus(422)->assertJsonPath('message', '這門課的開課日在這堂課之後，請保留另一側');
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $laterCs)->value('Status'));

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $monthlySc,
        ])->assertOk();
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $laterCs)->value('Status'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $monthlyCs)->value('Status'));
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $monthlySc)->value('Stop'));
    }

    /**
     * #6399 (in-app #678): the monthly side's lesson is already cancelled and only its deduction is left over.
     * Nothing is left to choose, so the page offers the taught side and the save cancels and stops nothing.
     */
    public function test_ghost_pair_with_one_taught_side_and_a_cancelled_leftover_is_keepable_by_the_director(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $taughtSc = $this->createCourse(91306, $campus->id, $teacherId, $subjectId, 8);
        $monthlySc = $this->createCourse(91306, $campus->id, $teacherId, $subjectId, 0);
        // Both courses started before the lesson; the monthly one is already stopped and must stay stopped.
        DB::table('StudentClass')->where('ID', $monthlySc)->update(['ScheduleMode' => 'date', 'Stop' => 1, 'StartDate' => '2026-05-05 00:00:00']);
        DB::table('StudentClass')->where('ID', $taughtSc)->update(['StartDate' => '2026-06-10 00:00:00']);
        $taughtCs = $this->createSession($taughtSc, 'attended');
        $leftoverCs = $this->createSession($monthlySc, 'cancelled');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $monthlySc, 'class_session_id' => $leftoverCs, 'event_type' => 'deduct',
            'source' => 'attendance', 'note' => 'leftover', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupId = rtrim(strtr(base64_encode('91306:2026-06-10:17:00'), '+/', '-_'), '=');

        $group = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0');
        $this->assertFalse($group['manual_review']);
        $canKeep = collect($group['sides'])->pluck('can_keep', 'student_class_id')->all();
        $this->assertSame([$taughtSc => true, $monthlySc => false], [$taughtSc => $canKeep[$taughtSc], $monthlySc => $canKeep[$monthlySc]]);

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $monthlySc,
        ])->assertStatus(422);
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->where('class_session_id', $leftoverCs)->count());

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $taughtSc,
        ])->assertOk()
            ->assertJsonPath('data.cancelled_count', 0)
            ->assertJsonPath('data.already_cancelled_count', 1)
            ->assertJsonPath('data.reversed_count', 1);
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $taughtCs)->value('Status'));
        $this->assertSame(1, (int) DB::table('StudentClass')->where('ID', $monthlySc)->value('Stop'));
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $taughtSc)->value('Stop'));
        $this->assertSame([], $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')->json('data.groups'));
    }

    /** #6399 boundary: the only taught side starts after the lesson, so it cannot own it. Still read-only. */
    public function test_ghost_pair_whose_only_taught_side_starts_after_the_lesson_stays_manual_review(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $countedSc = $this->createCourse(91307, $campus->id, $teacherId, $subjectId, 8);
        $lateMonthlySc = $this->createCourse(91307, $campus->id, $teacherId, $subjectId, 0);
        DB::table('StudentClass')->where('ID', $lateMonthlySc)->update(['ScheduleMode' => 'date', 'StartDate' => '2026-07-04 00:00:00']);
        DB::table('StudentClass')->where('ID', $countedSc)->update(['StartDate' => '2026-05-01 00:00:00']);
        $leftoverCs = $this->createSession($countedSc, 'cancelled');
        $lateCs = $this->createSession($lateMonthlySc, 'attended');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $countedSc, 'class_session_id' => $leftoverCs, 'event_type' => 'deduct',
            'source' => 'attendance', 'note' => 'leftover', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupId = rtrim(strtr(base64_encode('91307:2026-06-10:17:00'), '+/', '-_'), '=');

        $this->assertTrue($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.manual_review'));
        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $lateMonthlySc,
        ])->assertStatus(422);
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $lateCs)->value('Status'));
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->count());
    }

    /** #6399 boundary, other direction: the only taught side is the counted course and it starts after the lesson. */
    public function test_ghost_pair_whose_only_taught_counted_side_starts_after_the_lesson_is_manual_review(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $lateCountedSc = $this->createCourse(91308, $campus->id, $teacherId, $subjectId, 8);
        $monthlySc = $this->createCourse(91308, $campus->id, $teacherId, $subjectId, 0);
        DB::table('StudentClass')->where('ID', $lateCountedSc)->update(['StartDate' => '2026-08-17 00:00:00']);
        DB::table('StudentClass')->where('ID', $monthlySc)->update(['ScheduleMode' => 'date', 'StartDate' => '2026-05-05 00:00:00']);
        $this->createSession($lateCountedSc, 'attended');
        $leftoverCs = $this->createSession($monthlySc, 'cancelled');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $monthlySc, 'class_session_id' => $leftoverCs, 'event_type' => 'deduct',
            'source' => 'attendance', 'note' => 'leftover', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $groupId = rtrim(strtr(base64_encode('91308:2026-06-10:17:00'), '+/', '-_'), '=');

        $this->assertTrue($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.manual_review'));
        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $lateCountedSc,
        ])->assertStatus(422)->assertJsonPath('message', '請聯絡系統管理員處理這組');
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->count());
    }

    /**
     * Independent review @435100d8: two saves read A and B live, one keeps A and the other keeps B.
     * The save that reaches the transaction second re-derives the group under the lock and gets 409;
     * the first decision's kept side (session, sign-in, deduction) is untouched.
     */
    public function test_concurrent_save_with_stale_view_is_rejected_and_keeps_the_first_decision(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        [$studentId, $scA, $scB, $csA, $csB] = $this->seedDuplicatePair(studentId: 91307, campusId: $campus->id);
        foreach ([[$scA, $csA], [$scB, $csB]] as [$sc, $cs]) {
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => $sc, 'class_session_id' => $cs, 'event_type' => 'deduct',
                'source' => 'attendance', 'note' => 'race test', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('StudentSingIn')->insert([
                'StudentClassID' => $sc, 'ClassSessionID' => $cs, 'StudentID' => $studentId,
                'TeacherID' => 1, 'Status' => 'present', 'SignInDT' => now(),
            ]);
        }
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        // Interleave: the "keep B" save has already read A and B live (its pre-transaction read) when the
        // "keep A" save runs to completion. Run the first save from inside that window.
        $firstSave = null;
        DB::listen(function ($query) use (&$firstSave, $groupId, $scA, $campus) {
            $sql = strtolower($query->sql);
            if ($firstSave !== null || !str_contains($sql, 'substring(cs.starttime') || str_contains($sql, 'for update')) {
                return;
            }
            $firstSave = false;
            $request = \Illuminate\Http\Request::create('/api/v1/admin/duplicate-sessions/p2-review/' . $groupId, 'PATCH', [
                'keep_student_class_id' => $scA,
            ]);
            $request->attributes->set('auth_role', 'director');
            $request->attributes->set('auth_campus_ids', [$campus->id]);
            $firstSave = app(\App\Http\Controllers\AdminDuplicateSessionController::class)->patchP2Review($request, $groupId);
        });

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $scB,
        ])->assertStatus(409)->assertJsonPath('message', '這組已經有人處理過了，請重新整理');

        $this->assertSame(200, $firstSave->getStatusCode());
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $csA)->value('Status'));
        $this->assertSame(1, DB::table('StudentSingIn')->where('ClassSessionID', $csA)->whereNull('VoidedAt')->count());
        $this->assertSame(0, DB::table('session_deduction_ledger')
            ->where('class_session_id', $csA)->where('event_type', 'reverse')->count());
        // B was cancelled once by the first save only.
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $csB)->value('Status'));
        $this->assertSame(1, DB::table('session_deduction_ledger')
            ->where('class_session_id', $csB)->where('event_type', 'reverse')->count());

        // A plain stale retry after the fact is refused too.
        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $scB,
        ])->assertStatus(409);
    }

    /** A lesson that joins the group after the director's view is never cancelled on that stale view. */
    public function test_save_is_rejected_when_group_membership_changes_before_the_lock(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        [$studentId, $scA, $scB, $csA, $csB] = $this->seedDuplicatePair(studentId: 91308, campusId: $campus->id);
        $scC = $this->createCourse($studentId, $campus->id, $this->ensureTeacher(), $this->ensureSubject(), 6);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $csC = null;
        DB::listen(function ($query) use (&$csC, $scC, $scA) {
            if ($csC !== null || !str_contains(strtolower($query->sql), 'substring(cs.starttime')) {
                return;
            }
            $csC = 0;
            $csC = $this->createSession($scC, 'attended'); // joins the slot after the save's first read
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => $scC, 'class_session_id' => $csC, 'event_type' => 'deduct',
                'source' => 'attendance', 'note' => 'late joiner', 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $scA,
        ])->assertStatus(409)->assertJsonPath('message', '這組已經有人處理過了，請重新整理');

        $this->assertGreaterThan(0, $csC);
        foreach ([$csA, $csC] as $cs) {
            $this->assertSame('attended', DB::table('ClassSession')->where('id', $cs)->value('Status'));
        }
        $this->assertSame('completed', DB::table('ClassSession')->where('id', $csB)->value('Status'));
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->count());
    }

    /** The save is bound to the sessions the page showed: one that joined after GET is never touched. */
    public function test_save_with_page_session_ids_is_rejected_after_a_lesson_joins_the_group(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        [$studentId, $scA, , $csA, $csB] = $this->seedDuplicatePair(studentId: 91309, campusId: $campus->id);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $shown = collect($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.sides'))->flatMap(fn ($side) => $side['session_ids'])->all();

        $scC = $this->createCourse($studentId, $campus->id, $this->ensureTeacher(), $this->ensureSubject(), 6);
        $csC = $this->createSession($scC, 'attended');
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $scC, 'class_session_id' => $csC, 'event_type' => 'deduct',
            'source' => 'attendance', 'note' => 'joined after GET', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $scA,
            'session_ids' => $shown,
        ])->assertStatus(409);

        $this->assertSame('attended', DB::table('ClassSession')->where('id', $csA)->value('Status'));
        $this->assertSame('completed', DB::table('ClassSession')->where('id', $csB)->value('Status'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $csC)->value('Status'));
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->count());
    }

    /** Every side cancelled but still carrying a deduction: counted and listed, but nothing to keep. */
    public function test_group_without_an_attended_side_is_manual_review_and_patch_changes_nothing(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        [$studentId, $keepSc, $dropSc, $keepCs, $dropCs] = $this->seedDuplicatePair(studentId: 91306, campusId: $campus->id);
        foreach ([[$keepSc, $keepCs], [$dropSc, $dropCs]] as [$sc, $cs]) {
            DB::table('session_deduction_ledger')->insert([
                'student_class_id' => $sc, 'class_session_id' => $cs, 'event_type' => 'deduct',
                'source' => 'attendance', 'note' => 'no-keeper test', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('ClassSession')->whereIn('id', [$keepCs, $dropCs])->update(['Status' => 'cancelled']);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $this->assertTrue($this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
            ->assertOk()->json('data.groups.0.manual_review'));
        $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $keepSc,
        ])->assertStatus(422)->assertJsonPath('message', '請聯絡系統管理員處理這組');
        $this->assertSame(0, DB::table('session_deduction_ledger')->where('event_type', 'reverse')->count());

        // Counted for the review card, but Branch Health's 已發生重疊課程 keeps the attended-only meaning.
        $quality = app(\App\Services\BusinessDigestService::class)->metrics($campus->id)['data_quality'];
        $this->assertSame(1, $quality['cross_sc_duplicate_review_groups']);
        $this->assertSame(0, $quality['cross_sc_duplicate']);
    }

    /** Codex P2: a group resolved between the key query and the detail query is neither counted nor listed. */
    public function test_group_resolved_between_queries_is_dropped(): void
    {
        $campus = Campus::factory()->create();
        [, , , , $dropCs] = $this->seedDuplicatePair(studentId: 91305, campusId: $campus->id);

        $resolved = false;
        DB::listen(function ($query) use (&$resolved, $dropCs) {
            if (!$resolved && str_contains(strtolower($query->sql), 'having')) {
                $resolved = true; // the key query has run; a concurrent review now cancels one side
                DB::table('ClassSession')->where('id', $dropCs)->update(['Status' => 'cancelled']);
            }
        });

        $this->assertSame([], app(\App\Services\DuplicateSessionGroups::class)->groups([$campus->id]));
        $this->assertTrue($resolved);
    }

    /** @return array{string,int,int,int,int} [groupId, realSc, shellSc, realCs, shellCs] */
    private function seedGhostPair(int $studentId, int $campusId): array
    {
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $realSc = $this->createCourse($studentId, $campusId, $teacherId, $subjectId, 8);
        $shellSc = $this->createCourse($studentId, $campusId, $teacherId, $subjectId, 0);
        $realCs = $this->createSession($realSc, 'attended');
        $shellCs = $this->createSession($shellSc, 'attended');
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        return [$groupId, $realSc, $shellSc, $realCs, $shellCs];
    }

    public function test_p2_review_labels_only_multi_subject_shared_package_pairs(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        $this->seedDuplicatePair(studentId: 91011, campusId: $campus->id); // no package
        [, $multiA, $multiB] = $this->seedDuplicatePair(studentId: 91012, campusId: $campus->id);
        [, $sameA, $sameB] = $this->seedDuplicatePair(studentId: 91013, campusId: $campus->id);

        // 91012: same package, different subjects → possibly an intended multi-subject plan.
        // Auto id: TestCase seeds Subject rows with auto ids, and rolled-back explicit 81101 inserts leave
        // AUTO_INCREMENT at 81102, so a hard-coded 81102 collides depending on test order (#4945).
        $otherSubjectId = DB::table('Subject')->insertGetId(['School_id' => 1, 'Grade_no' => 1, 'Subject_Name' => '英文', 'CampusID' => null]);
        DB::table('StudentClass')->where('ID', $multiB)->update(['SubjectID' => $otherSubjectId]);
        DB::table('StudentClass')->whereIn('ID', [$multiA, $multiB])->update(['PackageID' => $this->makePackage(91012, $campus->id)]);
        // 91013: same package, same subject → a real duplicate, must stay unlabelled.
        DB::table('StudentClass')->whereIn('ID', [$sameA, $sameB])->update(['PackageID' => $this->makePackage(91013, $campus->id)]);

        $res = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review');
        $res->assertOk();
        $byStudent = collect($res->json('data.groups'))->keyBy('student_id');

        $this->assertCount(3, $byStudent); // never filters
        $this->assertFalse($byStudent[91011]['is_shared_package']);
        $this->assertTrue($byStudent[91012]['is_shared_package']);
        $this->assertFalse($byStudent[91013]['is_shared_package']);
    }

    public function test_1130_unresolved_subject_never_signals_a_shared_multi_subject_plan(): void
    {
        $campus = Campus::factory()->create();
        foreach ([0, 999999991] as $offset => $missing) {
            [$student, $a, $b] = $this->seedDuplicatePair(91020 + $offset, $campus->id);
            DB::table('StudentClass')->whereIn('ID', [$a, $b])->update(['PackageID' => $this->makePackage($student, $campus->id)]);
            DB::table('StudentClass')->where('ID', $b)->update(['SubjectID' => $missing]);
        }

        $groups = $this->withToken($this->directorToken($campus->id))
            ->getJson('/api/v1/admin/duplicate-sessions/p2-review')->assertOk()->json('data.groups');
        $this->assertSame([false, false], array_column($groups, 'is_shared_package'));
        $this->assertSame([false, false, false, false], array_column(array_merge(...array_column($groups, 'sides')), 'has_live_lr'));
    }

    public function test_1130_live_records_are_read_in_one_scoped_batch_and_never_bleed_between_sides(): void
    {
        $campus = Campus::factory()->create();
        $other = Campus::factory()->create();
        $token = $this->directorToken($campus->id);
        $expected = [];
        for ($i = 0; $i < 7; ++$i) {
            [$student, $a, $b, $lessonA, $lessonB] = $this->seedDuplicatePair(91040 + $i, $i < 6 ? $campus->id : $other->id);
            foreach ([[$a, $lessonA, $i % 2 === 0], [$b, $lessonB, $i % 2 !== 0]] as [$sc, $lesson, $live]) {
                DB::table('LearningRecord')->insert([
                    'StudentID' => $student, 'StudentClassID' => $sc, 'ClassSessionID' => $lesson, 'TeacherID' => $this->ensureTeacher(),
                    'Content' => '測試', 'VoidedAt' => $live ? null : now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($i < 6) {
                    $expected[$lesson] = $live;
                }
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $groups = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review')
                ->assertOk()->json('data.groups');
            $reads = collect(DB::getQueryLog())->filter(
                fn ($q) => preg_match('/from `LearningRecord` where/i', $q['query'])
            );
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $actual = [];
        foreach ($groups as $group) {
            foreach ($group['sides'] as $side) {
                $actual[$side['session_ids'][0]] = $side['has_live_lr'];
            }
        }
        $this->assertSame($expected, $actual);
        $this->assertCount(1, $reads);
        $this->assertEqualsCanonicalizing(array_keys($expected), $reads->first()['bindings']);
    }

    public function test_1130_nightly_breakdown_preserves_the_original_population_and_ignores_cancelled_lessons(): void
    {
        $campus = Campus::factory()->create();
        $this->ensureSubject();
        $other = DB::table('Subject')->insertGetId(['School_id' => 1, 'Grade_no' => 1, 'Subject_Name' => '英文', 'CampusID' => null]);
        foreach (['same', 'shared', 'other', 'unknown', 'missing', 'mixed', 'later', 'cancelled', 'third_lesson'] as $i => $kind) {
            [$student, $a, $b, , $lessonB] = $this->seedDuplicatePair(91060 + $i, $campus->id);
            $package = $this->makePackage($student, $campus->id);
            DB::table('StudentClass')->whereIn('ID', [$a, $b])->update(['PackageID' => $package]);
            if ($kind !== 'same') {
                DB::table('StudentClass')->where('ID', $b)->update([
                    'SubjectID' => match ($kind) { 'unknown' => 0, 'missing' => 999999991, default => $other },
                    'PackageID' => $kind === 'other' ? null : $package,
                ]);
            }
            if ($kind === 'mixed') {
                $c = $this->createCourse($student, $campus->id, $this->ensureTeacher(), $other);
                DB::table('StudentClass')->where('ID', $c)->update(['PackageID' => $package]);
                $this->createSession($c, 'completed');
            } elseif ($kind === 'third_lesson') {
                $this->createSession($a, 'attended'); // one more lesson, not a third contract
            } elseif ($kind === 'later') {
                DB::table('ClassSession')->where('id', $lessonB)->update(['StartTime' => '17:01:00']);
            } elseif ($kind === 'cancelled') {
                DB::table('ClassSession')->where('id', $lessonB)->update(['Status' => 'cancelled']);
                DB::table('LearningRecord')->insert([
                    'StudentID' => $student, 'StudentClassID' => $b, 'ClassSessionID' => $lessonB, 'TeacherID' => $this->ensureTeacher(),
                    'Content' => '待審', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $old = DB::selectOne("SELECT COUNT(*) AS c FROM (
            SELECT 1 FROM ClassSession cs JOIN StudentClass sc ON sc.ID = cs.StudentClassID
            WHERE LOWER(cs.Status) IN ('attended','completed')
            GROUP BY sc.StudentID, cs.SessionDate, SUBSTRING(cs.StartTime, 1, 5)
            HAVING COUNT(*) > 1 AND COUNT(DISTINCT cs.StudentClassID) > 1) d");
        Artisan::call('bugs:verify-reproductions', ['--json' => true]);
        $raw = Artisan::output();
        $conditions = json_decode($raw, true, 32, JSON_THROW_ON_ERROR)['conditions'];
        $this->assertSame(SchedulerEvidence::BUG_CONDITION_CODES, array_column($conditions, 'key'));
        $row = collect($conditions)->firstWhere('key', 'cross_sc_duplicate_attended_slot');
        $this->assertSame(7, (int) $old->c);
        $this->assertSame((int) $old->c, $row['count']);
        $this->assertSame('OPEN', $row['state']);
        $this->assertFalse($row['enforced']);
        $this->assertSame([
            'repeated_subject' => 2, 'shared_multi_subject' => 2, 'other_multi_subject' => 1, 'unknown_subject' => 2,
        ], $row['overlap_counts']);
        $this->assertCount(1, array_column($conditions, 'overlap_counts'));

        // Run the real health projector too. Even a plausible shared plan stays in the amber total.
        $date = CarbonImmutable::parse('2042-06-06 04:00:00', SchedulerEvidence::TIMEZONE);
        $job = 'bugs-verify-reproductions';
        $output = SchedulerEvidence::outputPath($job, $date);
        $ledger = SchedulerEvidence::ledgerPath($date);
        SchedulerEvidence::ensureDirectories();
        @unlink($ledger);
        try {
            file_put_contents($output, $raw);
            SchedulerEvidence::recordCompletion($job, 'success', $date);
            Artisan::call('scheduler:evidence-summary', ['--date' => $date->toDateString()]);
            $summary = json_decode(Artisan::output(), true, 32, JSON_THROW_ON_ERROR);
            $this->assertSame(7, $summary['reconciliation_baseline']['cross_sc_duplicate_attended_slot']);
            $this->assertSame('amber', $summary['reconciliation_baseline']['status']);
            $seen = $summary['jobs'][$job]['observed_result']['conditions'];
            $this->assertSame([$row['overlap_counts']], array_column($seen, 'overlap_counts'));
        } finally {
            @unlink($output);
            @unlink($ledger);
        }

        $this->withToken($this->directorToken($campus->id))
            ->getJson('/api/v1/admin/duplicate-sessions/p2-review')->assertOk()->assertJsonPath('data.total', 8);
    }

    private function makePackage(int $studentId, int $campusId): int
    {
        return (int) CoursePackage::create([
            'student_id' => $studentId, 'campus_id' => $campusId, 'name' => '共用套組',
            'billing_mode' => 'count', 'total_sessions' => 12, 'remaining_sessions' => 10,
            'used_sessions' => 2, 'rate' => 500, 'rate_unit' => 'session',
            'class_type' => 'one_on_one', 'paid' => true, 'stop' => false, 'enabled' => true,
        ])->id;
    }

    public function test_patch_p2_review_cancels_non_kept_side_and_returns_kept_session_ids(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        [$studentId, $keepSc, , $keepCs, $dropCs] = $this->seedDuplicatePair(studentId: 91011, campusId: $campus->id);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $res = $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $keepSc,
            'reason' => '保留有效課程',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.cancelled_count', 1)
            ->assertJsonPath('data.kept_session_ids.0', $keepCs);

        $this->assertSame('attended', DB::table('ClassSession')->where('id', $keepCs)->value('Status'));
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $dropCs)->value('Status'));
    }

    public function test_patch_p2_review_reverses_usage_for_cancelled_duplicate_side(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        [$studentId, $keepSc, $dropSc, $keepCs, $dropCs] = $this->seedDuplicatePair(studentId: 91012, campusId: $campus->id);
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropSc,
            'class_session_id' => $dropCs,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'note' => 'duplicate-session test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $res = $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $keepSc,
            'reason' => '第七堂為跨合約重複課程',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.cancelled_count', 1)
            ->assertJsonPath('data.reversed_count', 1);

        $this->assertSame(1, DB::table('session_deduction_ledger')
            ->where('student_class_id', $dropSc)
            ->where('class_session_id', $dropCs)
            ->where('event_type', 'reverse')
            ->count());
        $this->assertSame(0, (int) DB::table('StudentClass')->where('ID', $dropSc)->value('UsedSessions'));
        $this->assertSame(1, (int) DB::table('StudentClass')->where('ID', $keepSc)->value('UsedSessions'));
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $keepCs)->value('Status'));
    }

    public function test_p2_review_surfaces_already_cancelled_duplicate_with_usage_artifact(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        [$studentId, $keepSc, $dropSc, $keepCs, $dropCs] = $this->seedDuplicatePair(studentId: 91013, campusId: $campus->id);
        DB::table('session_deduction_ledger')->insert([
            'student_class_id' => $dropSc,
            'class_session_id' => $dropCs,
            'event_type' => 'deduct',
            'source' => 'attendance',
            'note' => 'already-cancelled duplicate test',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        // Simulate the historical bad state: cancellation happened, but the
        // usage ledger was not reversed, so the old review query could no
        // longer find this duplicate.
        DB::table('ClassSession')->where('id', $dropCs)->update(['Status' => 'cancelled']);
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $review = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review');
        $review->assertOk();
        $groups = $review->json('data.groups');
        $group = collect($groups)->firstWhere('id', $groupId);
        $this->assertNotNull($group);
        $this->assertContains('cancelled', collect($group['sides'])
            ->firstWhere('student_class_id', $dropSc)['statuses']);

        $res = $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $keepSc,
            'reason' => '清理已取消的重複扣堂證據',
        ]);

        $res->assertOk()
            ->assertJsonPath('data.cancelled_count', 0)
            ->assertJsonPath('data.already_cancelled_count', 1)
            ->assertJsonPath('data.reversed_count', 1)
            ->assertJsonPath('data.kept_session_ids.0', $keepCs);
        $this->assertSame(1, DB::table('session_deduction_ledger')
            ->where('student_class_id', $dropSc)
            ->where('class_session_id', $dropCs)
            ->where('event_type', 'reverse')
            ->count());
        $this->assertSame('cancelled', DB::table('ClassSession')->where('id', $dropCs)->value('Status'));
    }

    public function test_patch_p2_review_rejects_keep_student_class_id_outside_group_without_partial_write(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        [$studentId, , , $keepCs, $dropCs] = $this->seedDuplicatePair(studentId: 91021, campusId: $campus->id);
        $outsiderSc = $this->createCourse(91022, $campus->id, $this->ensureTeacher(), $this->ensureSubject());
        $groupId = rtrim(strtr(base64_encode($studentId . ':2026-06-10:17:00'), '+/', '-_'), '=');

        $res = $this->withToken($token)->patchJson("/api/v1/admin/duplicate-sessions/p2-review/{$groupId}", [
            'keep_student_class_id' => $outsiderSc,
            'reason' => '錯誤資料',
        ]);

        $res->assertStatus(422);
        $this->assertSame('attended', DB::table('ClassSession')->where('id', $keepCs)->value('Status'));
        $this->assertSame('completed', DB::table('ClassSession')->where('id', $dropCs)->value('Status'));
    }

    // in-app #216: super_admin's campus dropdown sent ?campus_id= but the controller
    // never read it, so picking a campus silently did nothing.
    public function test_p2_review_honors_campus_id_filter_for_super_admin(): void
    {
        $campusA = Campus::factory()->create();
        $campusB = Campus::factory()->create();
        $token = $this->superAdminToken();

        $this->seedDuplicatePair(studentId: 91031, campusId: $campusA->id);
        $this->seedDuplicatePair(studentId: 91032, campusId: $campusB->id);

        $all = $this->withToken($token)->getJson('/api/v1/admin/duplicate-sessions/p2-review');
        $all->assertOk();
        $this->assertCount(2, $all->json('data.groups'));

        $filtered = $this->withToken($token)->getJson("/api/v1/admin/duplicate-sessions/p2-review?campus_id={$campusA->id}");
        $filtered->assertOk();
        $groups = $filtered->json('data.groups');
        $this->assertCount(1, $groups);
        $this->assertSame(91031, $groups[0]['student_id']);
    }

    // Non-super_admin cannot use campus_id to escape their own campus scope.
    public function test_p2_review_campus_id_cannot_escape_director_scope(): void
    {
        $ownCampus = Campus::factory()->create();
        $otherCampus = Campus::factory()->create();
        $token = $this->directorToken($ownCampus->id);

        $this->seedDuplicatePair(studentId: 91041, campusId: $ownCampus->id);
        $this->seedDuplicatePair(studentId: 91042, campusId: $otherCampus->id);

        $res = $this->withToken($token)->getJson("/api/v1/admin/duplicate-sessions/p2-review?campus_id={$otherCampus->id}");
        $res->assertOk();
        $groups = $res->json('data.groups');
        $this->assertCount(1, $groups);
        $this->assertSame(91041, $groups[0]['student_id']);
    }

    private function superAdminToken(): string
    {
        $user = User::create([
            'LoginName' => 'dup-super-' . uniqid() . '@test.com',
            'Name' => 'Duplicate Super Admin',
            'PSW' => 'secret',
            'type' => 'S',
            'phone' => 912000333,
        ]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);
        return $raw;
    }

    public function test_legacy_post_decide_and_execute_routes_are_removed(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->directorToken($campus->id);

        $this->withToken($token)->postJson('/api/v1/admin/duplicate-sessions/decide', [])->assertStatus(404);
        $this->withToken($token)->postJson('/api/v1/admin/duplicate-sessions/execute', [])->assertStatus(404);
    }

    private function directorToken(int $campusId): string
    {
        $user = User::create([
            'LoginName' => 'dup-dir-' . uniqid() . '@test.com',
            'Name' => 'Duplicate Director',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => 912000111,
        ]);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => 1, 'Approved' => 1]);
        $raw = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $raw, 'expires_at' => now()->addDay()]);
        return $raw;
    }

    /**
     * @return array{int,int,int,int,int}
     */
    private function seedDuplicatePair(int $studentId, int $campusId): array
    {
        $teacherId = $this->ensureTeacher();
        $subjectId = $this->ensureSubject();
        $keepSc = $this->createCourse($studentId, $campusId, $teacherId, $subjectId, 8);
        $dropSc = $this->createCourse($studentId, $campusId, $teacherId, $subjectId, 4);
        $keepCs = $this->createSession($keepSc, 'attended');
        $dropCs = $this->createSession($dropSc, 'completed');
        return [$studentId, $keepSc, $dropSc, $keepCs, $dropCs];
    }

    private function ensureStudent(int $studentId, int $campusId): void
    {
        if (!DB::table('Student')->where('id', $studentId)->exists()) {
            DB::table('Student')->insert([
                'id' => $studentId,
                'name' => '學生' . $studentId,
                'CampusID' => $campusId,
                'ClassID' => 1,
                'enable' => 1,
            ]);
        }
    }

    private function ensureTeacher(): int
    {
        $id = 81101;
        if (!DB::table('User')->where('ID', $id)->exists()) {
            DB::table('User')->insert([
                'ID' => $id,
                'LoginName' => 'dup-teacher@test.com',
                'Name' => '王老師',
                'PSW' => 'secret',
                'type' => 'T',
                'phone' => '0912000222',
            ]);
        }
        return $id;
    }

    private function ensureSubject(): int
    {
        $id = 81101;
        if (!DB::table('Subject')->where('id', $id)->exists()) {
            DB::table('Subject')->insert([
                'id' => $id,
                'School_id' => 1,
                'Grade_no' => 1,
                'Subject_Name' => '數學',
                'CampusID' => null,
            ]);
        }
        return $id;
    }

    private function createCourse(int $studentId, int $campusId, int $teacherId, int $subjectId, int $sessionCount = 8): int
    {
        $this->ensureStudent($studentId, $campusId);

        return (int) DB::table('StudentClass')->insertGetId([
            'StudentID' => $studentId,
            'GradeID' => 1,
            'SubjectID' => $subjectId,
            'TeacherID' => $teacherId,
            'by1' => 1,
            'Period' => 4,
            'TotalHours' => 0,
            'Charge' => 0,
            'Pay' => 0,
            'Paid' => 0,
            'Rate' => 0,
            'ClassType' => 'one_on_two',
            'StartDate' => now()->subDays(30)->toDateTimeString(),
            'SessionCount' => $sessionCount,
            'SessionDuration' => 60,
            'RemainingSessions' => max(0, $sessionCount - 1),
            'UsedSessions' => $sessionCount > 0 ? 1 : 0,
            'Stop' => 0,
            'ScheduleMode' => 'count',
        ]);
    }

    private function createSession(int $scId, string $status): int
    {
        return (int) DB::table('ClassSession')->insertGetId([
            'StudentClassID' => $scId,
            'SessionDate' => '2026-06-10',
            'StartTime' => '17:00:00',
            'EndTime' => '18:00:00',
            'Status' => $status,
            'Note' => '',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
