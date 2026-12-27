<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentGuardianStaffApiTest extends TestCase
{
    use RefreshDatabase;

    private function directorToken(int $campusId = 1): string
    {
        $user = User::create([
            'LoginName' => 'guardian-staff-' . uniqid() . '@example.test',
            'Name' => 'Guardian Staff',
            'PSW' => 'secret',
            'type' => 'A',
            'phone' => '0911000000',
            'MustChangePassword' => false,
        ]);
        UserCampus::firstOrCreate([
            'CampusID' => $campusId,
            'UserID' => $user->id,
        ], [
            'Admin' => 1,
            'Approved' => 1,
        ]);
        $plain = bin2hex(random_bytes(16));
        AuthToken::create([
            'user_id' => $user->id,
            'token' => $plain,
            'expires_at' => now()->addDay(),
        ]);

        return $plain;
    }

    private function student(array $overrides = []): Student
    {
        return Student::create(array_merge([
            'name' => '監護人 CRUD 生',
            'CampusID' => 1,
            'ClassID' => 1,
            'enable' => 1,
            'MDT' => now(),
            'Notify_Token' => '',
            'parent_name' => '王爸',
            'parent_phone' => '0912345678',
        ], $overrides));
    }

    public function test_staff_guardian_api_is_dark_when_flag_off(): void
    {
        config(['perfflags.multi_guardian_enabled' => false]);
        $token = $this->directorToken();
        $student = $this->student();

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/students/{$student->id}/guardians")
            ->assertNotFound();
    }

    public function test_two_guardians_via_staff_api_with_primary(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $token = $this->directorToken();
        $student = $this->student();

        $dad = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '爸爸',
                'phone' => '0912000001',
                'role' => 'father',
                'is_primary' => true,
            ]);
        $dad->assertCreated();

        $mom = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '媽媽',
                'phone' => '0912000002',
                'role' => 'mother',
                'is_primary' => false,
                'notify_learning_feedback' => false,
            ]);
        $mom->assertCreated();

        $list = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->getJson("/api/v1/students/{$student->id}/guardians");
        $list->assertOk();
        $this->assertCount(2, $list->json('guardians'));
        $this->assertSame(
            1,
            StudentGuardian::where('student_id', $student->id)->where('status', '!=', 'revoked')->where('is_primary', true)->count()
        );
        $this->assertFalse((bool) StudentGuardian::find((int) $mom->json('id'))->notify_learning_feedback);
    }

    public function test_adding_an_existing_phone_keeps_the_relationship_primary_preferences_and_other_family_links(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $headers = ['Authorization' => 'Bearer '.$this->directorToken()];
        $first = $this->student();
        $second = $this->student();
        $path = "/api/v1/students/{$first->id}/guardians";
        $attrs = ['display_name' => '主要聯絡人', 'phone' => '0912333001', 'role' => 'father',
            'is_primary' => true, 'notify_tuition' => false, 'notify_learning_feedback' => false];
        $id = $this->postJson($path, $attrs, $headers)->assertCreated()->json('id');
        $before = StudentGuardian::with('guardian')->findOrFail($id);
        $parent = $first->refresh()->only(['parent_phone', 'parent_name']);
        $again = ['display_name' => null, 'phone' => '0912-333-001', 'role' => 'guardian', 'is_primary' => false];
        $this->postJson($path, $again, $headers)->assertOk()->assertJsonPath('already_exists', true)
            ->assertJsonPath('id', $id)->assertJsonPath('role', 'father')->assertJsonPath('is_primary', true);
        $this->postJson("/api/v1/students/{$second->id}/guardians",
            ['display_name' => '其他稱呼', 'phone' => '0912333001', 'role' => 'other'], $headers)->assertCreated();
        $this->assertSame($before->getAttributes(), $before->fresh()->getAttributes());
        $this->assertSame($before->guardian->getAttributes(), $before->guardian->fresh()->getAttributes());
        $this->assertSame($parent, $first->refresh()->only(['parent_phone', 'parent_name']));
        $this->assertSame(1, StudentGuardian::where('student_id', $first->id)->count());
    }

    private function guardianEndpoint(): array
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $student = $this->student();
        return [$student, ['Authorization' => 'Bearer '.$this->directorToken()], "/api/v1/students/{$student->id}/guardians"];
    }

    public function test_retry_after_a_lost_response_preserves_the_first_automatic_primary_and_cannot_reactivate_a_revocation(): void
    {
        [$student, $headers, $path] = $this->guardianEndpoint();
        $input = ['phone' => '0912333002', 'role' => 'guardian', 'is_primary' => false];
        $created = $this->postJson($path, $input, $headers)->assertCreated()->assertJsonPath('is_primary', true);
        $id = $created->json('id');
        $this->postJson($path, $input, $headers)->assertOk()
            ->assertJsonPath('id', $id)->assertJsonPath('already_exists', true)->assertJsonPath('is_primary', true);
        $this->deleteJson($path.'/'.$id, [], $headers)->assertOk();
        $conflict = $this->postJson($path, $input, $headers)->assertStatus(409);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'status' => 'revoked']);
        $confirmed = $input + ['restore_confirmation' => $conflict->json('restore_confirmation')];
        $this->assertNotEmpty($confirmed['restore_confirmation']);
        $this->postJson($path, $confirmed, ['Authorization' => 'Bearer '.$this->directorToken()])->assertStatus(409);
        $this->postJson($path, $confirmed, $headers)->assertCreated()->assertJsonPath('id', $id);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'status' => 'active']);
        $this->deleteJson($path.'/'.$id, [], $headers)->assertOk();
        $this->postJson($path, $confirmed, $headers)->assertStatus(409);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'status' => 'revoked']);
        $this->assertSame(1, StudentGuardian::where('student_id', $student->id)->count());
    }

    public function test_a_readd_prompt_is_bound_to_the_latest_removal_even_within_the_same_second(): void
    {
        $this->freezeTime();
        [$student, $headers, $path] = $this->guardianEndpoint();
        $other = $this->student();
        $input = ['phone' => '0912333005', 'role' => 'mother'];
        $id = $this->postJson($path, $input, $headers)->assertCreated()->json('id');
        $this->deleteJson($path.'/'.$id, [], $headers)->assertOk();
        $request = fn () => $input + ['restore_confirmation' => $this->postJson($path, $input, $headers)
            ->assertStatus(409)->json('restore_confirmation')];
        $stale = $request();
        $fresh = $request();
        $this->postJson("/api/v1/students/{$other->id}/guardians", $fresh, $headers)->assertStatus(409);
        $this->postJson($path, $fresh, $headers)->assertCreated();
        $this->deleteJson($path.'/'.$id, [], $headers)->assertOk();
        $this->postJson($path, $stale, $headers)->assertStatus(409);
        $this->postJson($path, $request() + ['is_primary' => true], $headers)->assertStatus(409);
        $this->postJson($path, array_replace($request(), ['phone' => '0912333006']), $headers)->assertStatus(409);
        $expired = $request();
        $this->travel(121)->seconds();
        $this->postJson($path, $expired, $headers)->assertStatus(409);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'status' => 'revoked']);
        $this->assertDatabaseMissing('guardians', ['phone_normalized' => '0912333006']);
        $this->assertDatabaseMissing('student_guardians', ['student_id' => $other->id]);
    }

    public function test_matching_a_phone_across_campuses_does_not_copy_a_contact_name(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $first = $this->student();
        $local = $this->student();
        $other = $this->student(['CampusID' => 2, 'parent_name' => null, 'parent_phone' => null]);
        $a = ['Authorization' => 'Bearer '.$this->directorToken()];
        $b = ['Authorization' => 'Bearer '.$this->directorToken(2)];
        $path = "/api/v1/students/{$other->id}/guardians";
        $input = ['phone' => '0912333070', 'is_primary' => true];
        $this->postJson("/api/v1/students/{$first->id}/guardians", $input + ['display_name' => '校內稱呼'], $a)->assertCreated();
        $localPath = "/api/v1/students/{$local->id}/guardians";
        $localLink = $this->postJson($localPath, $input, $a)->assertCreated()->assertJsonPath('display_name', '校內稱呼')->json();
        $this->postJson($path, $input, $b)->assertCreated()->assertJsonPath('display_name', null);
        $this->postJson($path, $input, $b)->assertOk()->assertJsonPath('display_name', null);
        $id = $this->getJson($path, $b)->assertOk()->assertJsonPath('guardians.0.display_name', null)->json('guardians.0.id');
        $this->putJson($path.'/'.$id, ['display_name' => '跨校改名'], $b)->assertStatus(422);
        $this->putJson($path.'/'.$id, ['notify_learning_feedback' => false], $b)->assertOk()->assertJsonPath('display_name', null);
        $this->assertSame('校內稱呼', StudentGuardian::findOrFail($id)->guardian->display_name);
        $this->assertNull($other->fresh()->parent_name);
        $this->assertSame('校內稱呼', $first->fresh()->parent_name);
        $this->assertSame($input['phone'], $other->fresh()->parent_phone);
        $this->assertSame(1, StudentGuardian::query()->whereIn('student_id', [$first->id, $other->id])->distinct()->count('guardian_id'));

        $destination = $this->student(['CampusID' => 2]);
        $newContact = ['phone' => '0912333072', 'display_name' => '乙校稱呼'];
        $destinationId = $this->postJson("/api/v1/students/{$destination->id}/guardians", $newContact, $b)
            ->assertCreated()->json('guardian_id');
        $updatePath = $localPath.'/'.$localLink['id'];
        $this->putJson($updatePath, ['phone' => $newContact['phone'], 'display_name' => '跨校改名'], $a)
            ->assertUnprocessable()->assertJsonValidationErrors('display_name');
        $this->assertDatabaseHas('student_guardians', ['id' => $localLink['id'], 'guardian_id' => $localLink['guardian_id']]);
        $this->assertSame($input['phone'], $local->fresh()->parent_phone);
        $this->putJson($updatePath, ['phone' => $newContact['phone']], $a)
            ->assertOk()->assertJsonPath('guardian_id', $destinationId)->assertJsonPath('display_name', null);
        $this->assertDatabaseHas('guardians', ['id' => $destinationId] + $newContact);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'guardian_id' => $localLink['guardian_id']]);
        $this->assertSame('校內稱呼', $first->fresh()->parent_name);
        $this->assertSame($newContact['display_name'], $destination->fresh()->parent_name);
        $this->assertSame($newContact['phone'], $local->fresh()->parent_phone);
        $this->assertNull($local->fresh()->parent_name);
    }

    public function test_relationship_changes_retire_an_earlier_confirmation_in_the_same_second(): void
    {
        $this->freezeTime();
        [$student, $headers, $path] = $this->guardianEndpoint();
        $input = ['phone' => '0912333071'];
        $id = $this->postJson($path, $input, $headers)->assertCreated()->json('id');
        $this->deleteJson($path.'/'.$id, [], $headers)->assertOk();
        $confirmation = $this->postJson($path, $input, $headers)->assertStatus(409)->json('restore_confirmation');
        $sync = app(\App\Services\ParentBinding\GuardianSyncService::class);
        $link = $sync->upsertRelationship($student->fresh(), $input);
        $this->assertSame($id, $link->getKey());
        $sync->revoke($link);
        $this->postJson($path, $input + ['restore_confirmation' => $confirmation], $headers)->assertStatus(409);
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'status' => 'revoked']);
    }

    public function test_a_phone_add_cannot_present_a_relationship_from_a_different_campus_as_current(): void
    {
        [$student, $headers, $path] = $this->guardianEndpoint();
        $input = ['phone' => '0912333007'];
        $id = $this->postJson($path, $input, $headers)->assertCreated()->json('id');
        StudentGuardian::whereKey($id)->update(['campus_id' => 2]);
        $this->postJson($path, $input, $headers)->assertStatus(409)->assertJsonMissingPath('restore_confirmation');
        $this->assertDatabaseHas('student_guardians', ['id' => $id, 'campus_id' => 2]);
    }

    public function test_retyping_another_existing_contact_as_primary_cannot_demote_the_current_primary(): void
    {
        [$student, $headers, $path] = $this->guardianEndpoint();
        $main = $this->postJson($path, ['phone' => '0912333003'], $headers)->assertCreated()->json('id');
        $next = $this->postJson($path, ['phone' => '0912333004', 'role' => 'mother'], $headers)->assertCreated()->json('id');
        $this->postJson($path, ['phone' => '0912333004', 'is_primary' => true, 'role' => 'other'], $headers)
            ->assertOk()->assertJsonPath('already_exists', true)->assertJsonPath('id', $next);
        $this->assertDatabaseHas('student_guardians', ['id' => $main, 'is_primary' => true]);
        $this->assertDatabaseHas('student_guardians', ['id' => $next, 'is_primary' => false, 'role' => 'mother']);
    }


    public function test_revoke_guardian_via_staff_api(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $token = $this->directorToken();
        $student = $this->student();

        $created = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '其他',
                'phone' => '0912999000',
                'role' => 'other',
                'is_primary' => false,
            ]);
        $created->assertCreated();
        $id = (int) $created->json('id');

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->deleteJson("/api/v1/students/{$student->id}/guardians/{$id}")
            ->assertOk();

        $this->assertSame(StudentGuardian::STATUS_REVOKED, StudentGuardian::find($id)->status);
    }

    public function test_primary_guardian_mirrors_legacy_parent_fields(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $token = $this->directorToken();
        $student = $this->student([
            'parent_name' => '舊家長',
            'parent_phone' => '0912111000',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '新主要',
                'phone' => '0912333444',
                'role' => 'father',
                'is_primary' => true,
            ])
            ->assertCreated();

        $student->refresh();
        $this->assertSame('新主要', $student->parent_name);
        $this->assertSame('0912333444', $student->parent_phone);
    }

    public function test_update_guardian_edits_existing_link_in_place(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $token = $this->directorToken();
        $student = $this->student([
            'parent_name' => '舊家長',
            'parent_phone' => '0912111000',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '原主要',
                'phone' => '0912333444',
                'role' => 'father',
                'is_primary' => true,
            ])
            ->assertCreated();

        $other = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson("/api/v1/students/{$student->id}/guardians", [
                'display_name' => '原次要',
                'phone' => '0912444555',
                'role' => 'mother',
                'is_primary' => false,
            ])
            ->assertCreated();
        $otherId = (int) $other->json('id');

        $updated = $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/students/{$student->id}/guardians/{$otherId}", [
                'display_name' => '新主要',
                'phone' => '0912555666',
                'role' => 'mother',
                'is_primary' => true,
            ]);
        $updated->assertOk();
        $this->assertSame($otherId, (int) $updated->json('id'));

        $active = StudentGuardian::query()
            ->where('student_id', $student->id)
            ->where('status', '!=', StudentGuardian::STATUS_REVOKED)
            ->orderBy('id')
            ->get();
        $this->assertCount(2, $active);
        $this->assertSame(1, $active->where('is_primary', true)->count());

        $edited = StudentGuardian::with('guardian')->findOrFail($otherId);
        $this->assertSame('新主要', $edited->guardian->display_name);
        $this->assertSame('0912555666', $edited->guardian->phone);
        $this->assertTrue((bool) $edited->is_primary);

        $student->refresh();
        $this->assertSame('新主要', $student->parent_name);
        $this->assertSame('0912555666', $student->parent_phone);
    }

    public function test_student_update_without_parent_fields_preserves_legacy_columns(): void
    {
        config(['perfflags.multi_guardian_enabled' => true]);
        $token = $this->directorToken();
        $student = $this->student([
            'parent_name' => '保留爸',
            'parent_phone' => '0912555666',
        ]);

        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->putJson("/api/v1/students/{$student->id}", [
                'name' => '監護人 CRUD 生改名',
                'notes' => 'only notes',
            ])
            ->assertOk();

        $student->refresh();
        $this->assertSame('保留爸', $student->parent_name);
        $this->assertSame('0912555666', $student->parent_phone);
        $this->assertSame('監護人 CRUD 生改名', $student->name);
    }
}
