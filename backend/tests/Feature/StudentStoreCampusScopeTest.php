<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\Student;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** #6197: adding a student needs a name, and a director adds only to a campus they run. */
class StudentStoreCampusScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_adds_to_own_campus_only_and_name_is_required(): void
    {
        $own = Campus::factory()->create();
        $other = Campus::factory()->create();
        $director = User::create(['LoginName' => 'd-' . uniqid() . '@test.com', 'Name' => '主任', 'PSW' => 'pw', 'type' => 'A', 'status' => 'active']);
        UserCampus::create(['CampusID' => $own->id, 'UserID' => $director->id, 'Admin' => 1, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $director->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        $this->withToken($token)->postJson('/api/v1/students', [])->assertStatus(422);
        $this->withToken($token)->postJson('/api/v1/students', ['name' => '別校學生', 'branch_id' => $other->id])->assertForbidden();
        $this->assertSame(0, Student::where('CampusID', $other->id)->count());
        $this->withToken($token)->postJson('/api/v1/students', ['name' => '本校學生', 'branch_id' => $own->id])->assertCreated();
        $this->withToken($token)->postJson('/api/v1/students', ['name' => '沒選分校'])->assertCreated();
        $this->assertSame(2, Student::where('CampusID', $own->id)->count());
    }
}
