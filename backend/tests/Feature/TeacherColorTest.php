<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET/PUT /api/v1/calendar/teacher-colors — a director picks the calendar colour of a teacher of their campus. */
class TeacherColorTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: int, 1: array<string, string>} user id and auth header */
    private function user(string $type, int $campusId): array
    {
        static $n = 0;
        $n++;
        $user = User::create(['LoginName' => "tc-{$n}@example.com", 'Name' => "U{$n}", 'PSW' => 'secret', 'type' => $type, 'phone' => '0912345678']);
        UserCampus::create(['CampusID' => $campusId, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return [(int) $user->id, ['Authorization' => 'Bearer ' . $token]];
    }

    public function test_director_picks_and_clears_a_colour_for_own_campus_teacher_only(): void
    {
        $mine = Campus::factory()->create();
        $other = Campus::factory()->create();
        [, $director] = $this->user('A', $mine->id);
        [$teacherId, $teacher] = $this->user('T', $mine->id);
        [$farTeacherId] = $this->user('T', $other->id);
        $url = '/api/v1/calendar/teacher-colors';

        $this->putJson("{$url}/{$teacherId}", ['color' => '#8e24aa'], $director)->assertOk()->assertJsonPath("colors.{$teacherId}", '#8E24AA');
        $this->getJson($url, $teacher)->assertOk()->assertJsonPath("colors.{$teacherId}", '#8E24AA'); // everyone on staff sees it

        $this->putJson("{$url}/{$farTeacherId}", ['color' => '#8E24AA'], $director)->assertForbidden();
        $this->putJson("{$url}/{$teacherId}", ['color' => '#8E24AA'], $teacher)->assertForbidden();
        $this->putJson("{$url}/{$teacherId}", ['color' => 'red'], $director)->assertStatus(422);

        // Another campus's director neither sees the map nor changes it; a pending campus link gives no say.
        [, $farDirector] = $this->user('A', $other->id);
        $this->getJson($url, $farDirector)->assertOk()->assertJsonMissingPath("colors.{$teacherId}");
        [$pendingId] = $this->user('T', $other->id);
        UserCampus::create(['CampusID' => $mine->id, 'UserID' => $pendingId, 'Admin' => 0, 'Approved' => 0]);
        $this->putJson("{$url}/{$pendingId}", ['color' => '#8E24AA'], $director)->assertForbidden();

        $this->putJson("{$url}/{$teacherId}", ['color' => null], $director)->assertOk()->assertJsonMissingPath("colors.{$teacherId}");
    }
}
