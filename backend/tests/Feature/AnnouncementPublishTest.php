<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\ParentSession;
use App\Models\Student;
use App\Models\User;
use App\Models\UserCampus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** 公告發布 (#3922 item 5): staff write the rows the parent dashboard reads; campus scope is enforced server-side. */
class AnnouncementPublishTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_creates_for_own_campus_and_parent_sees_it(): void
    {
        [$campus, $other] = [Campus::factory()->create(), Campus::factory()->create()];
        $student = Student::factory()->create(['CampusID' => $campus->id]);
        $otherStudent = Student::factory()->create(['CampusID' => $other->id]);
        $token = $this->staffToken('A', [$campus->id]);

        $id = $this->as($token)->postJson('/api/v1/announcements', [
            'title' => '  停課通知 ', 'content' => ' 成績 <80 分的同學請補考 ', 'campus_id' => $campus->id,
        ])->assertCreated()->assertJsonPath('data.title', '停課通知')->assertJsonPath('data.is_active', true)->json('data.id');

        $this->assertSame('成績 <80 分的同學請補考', Announcement::find($id)->Content, 'trimmed, and the < is not cut off');
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'announcement.created']);
        $this->assertContains('停課通知', $this->parentTitles($student));
        $this->assertNotContains('停課通知', $this->parentTitles($otherStudent), 'other campus parent does not see it');
        $this->as($token)->getJson('/api/v1/announcements')->assertOk()->assertJsonPath('data.0.campus_name', $campus->name);
    }

    public function test_director_cannot_write_another_campus_or_all_campuses(): void
    {
        [$campus, $other] = [Campus::factory()->create(), Campus::factory()->create()];
        $token = $this->staffToken('A', [$campus->id]);

        $this->as($token)->postJson('/api/v1/announcements', ['title' => 'a', 'content' => 'b', 'campus_id' => $other->id])->assertForbidden();
        $this->as($token)->postJson('/api/v1/announcements', ['title' => 'a', 'content' => 'b'])->assertStatus(422);
        $foreignStudent = Student::factory()->create(['CampusID' => $other->id]);
        $this->as($token)->postJson('/api/v1/announcements', ['title' => 'a', 'content' => 'b', 'campus_id' => $campus->id, 'student_id' => $foreignStudent->id])->assertStatus(422);
        $this->assertSame(0, Announcement::count());

        // Another campus's row and an all-campus row are neither listed, edited nor deactivated by a director.
        $theirs = Announcement::create(['Title' => 't', 'Content' => 'c', 'BranchID' => $other->id, 'IsActive' => true]);
        $all = Announcement::create(['Title' => 't', 'Content' => 'c', 'BranchID' => null, 'IsActive' => true]);
        $this->as($token)->getJson('/api/v1/announcements')->assertOk()->assertJsonCount(0, 'data');
        foreach ([$theirs, $all] as $row) {
            $this->as($token)->putJson("/api/v1/announcements/{$row->id}", ['title' => 'x', 'content' => 'y', 'campus_id' => $campus->id])->assertNotFound();
            $this->as($token)->postJson("/api/v1/announcements/{$row->id}/deactivate")->assertNotFound();
            $this->assertTrue((bool) $row->fresh()->IsActive);
        }
    }

    public function test_super_admin_may_publish_to_all_campuses(): void
    {
        $this->as($this->staffToken('S', []))->postJson('/api/v1/announcements', ['title' => '全校', 'content' => '放假'])
            ->assertCreated()->assertJsonPath('data.campus_id', null);
    }

    public function test_teacher_gets_403(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->staffToken('T', [$campus->id]);
        $this->as($token)->getJson('/api/v1/announcements')->assertForbidden();
        $this->as($token)->postJson('/api/v1/announcements', ['title' => 'a', 'content' => 'b', 'campus_id' => $campus->id])->assertForbidden();
        $this->as($token)->postJson('/api/v1/announcements/1/deactivate')->assertForbidden();
    }

    public function test_validation_limits(): void
    {
        $campus = Campus::factory()->create();
        $token = $this->staffToken('A', [$campus->id]);
        $base = ['campus_id' => $campus->id];
        $this->as($token)->postJson('/api/v1/announcements', $base + ['title' => str_repeat('字', 101), 'content' => 'b'])->assertStatus(422);
        $this->as($token)->postJson('/api/v1/announcements', $base + ['title' => 'a', 'content' => str_repeat('字', 2001)])->assertStatus(422);
        $this->as($token)->postJson('/api/v1/announcements', $base + ['title' => '   ', 'content' => 'b'])->assertStatus(422);
    }

    public function test_deactivate_hides_it_from_the_parent_and_keeps_the_row(): void
    {
        $campus = Campus::factory()->create();
        $student = Student::factory()->create(['CampusID' => $campus->id]);
        $token = $this->staffToken('A', [$campus->id]);
        $id = $this->as($token)->postJson('/api/v1/announcements', ['title' => '會消失', 'content' => 'x', 'campus_id' => $campus->id, 'student_id' => $student->id])
            ->assertCreated()->json('data.id');
        $this->assertContains('會消失', $this->parentTitles($student));

        $this->as($token)->postJson("/api/v1/announcements/{$id}/deactivate")->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertNotContains('會消失', $this->parentTitles($student));
        $this->assertNotNull(Announcement::find($id), 'no hard delete');
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'announcement.deactivated']);
    }

    public function test_student_search_is_campus_scoped_literal_and_minimal(): void
    {
        [$campus, $other] = [Campus::factory()->create(), Campus::factory()->create()];
        $mine = Student::factory()->create(['CampusID' => $campus->id, 'name' => '王小明']);
        Student::factory()->create(['CampusID' => $campus->id, 'name' => '王大華']);
        $theirs = Student::factory()->create(['CampusID' => $other->id, 'name' => '王外校']);
        $token = $this->staffToken('A', [$campus->id]);

        $this->as($token)->getJson('/api/v1/announcements/students?q=')->assertOk()->assertExactJson(['data' => []]);
        foreach (['?q=王&campus_id=' . $other->id, '?q=王外校', '?q=王'] as $qs) {
            $ids = collect($this->as($token)->getJson('/api/v1/announcements/students' . $qs)->assertOk()->json('data'))->pluck('id')->all();
            $this->assertNotContains($theirs->id, $ids, 'never another campus');
        }
        $row = $this->as($token)->getJson('/api/v1/announcements/students?q=王小')->assertOk()->json('data');
        $this->assertCount(1, $row);
        $this->assertSame(['campus_id', 'id', 'name'], collect($row[0])->keys()->sort()->values()->all());
        $this->assertSame($mine->id, $row[0]['id']);
        // % and _ are literal characters, not wildcards.
        $this->as($token)->getJson('/api/v1/announcements/students?q=' . urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
        $this->as($token)->getJson('/api/v1/announcements/students?q=' . urlencode('王_明'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_activate_undoes_deactivate_within_the_same_scope(): void
    {
        [$campus, $other] = [Campus::factory()->create(), Campus::factory()->create()];
        $student = Student::factory()->create(['CampusID' => $campus->id]);
        $token = $this->staffToken('A', [$campus->id]);
        $id = $this->as($token)->postJson('/api/v1/announcements', ['title' => '再開', 'content' => 'x', 'campus_id' => $campus->id])->assertCreated()->json('data.id');
        $this->as($token)->postJson("/api/v1/announcements/{$id}/deactivate")->assertOk();
        $this->assertNotContains('再開', $this->parentTitles($student));

        $this->as($token)->postJson("/api/v1/announcements/{$id}/activate")->assertOk()->assertJsonPath('data.is_active', true);
        $this->assertContains('再開', $this->parentTitles($student));
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'announcement.activated']);

        $foreign = Announcement::create(['Title' => 't', 'Content' => 'c', 'BranchID' => $other->id, 'IsActive' => false]);
        $this->as($token)->postJson("/api/v1/announcements/{$foreign->id}/activate")->assertNotFound();
        $this->assertFalse((bool) $foreign->fresh()->IsActive);
    }

    public function test_list_returns_every_active_row_past_the_old_200_cap(): void
    {
        [$campus, $other] = [Campus::factory()->create(), Campus::factory()->create()];
        $now = now()->toDateTimeString();
        $rows = [];
        for ($i = 0; $i < 205; $i++) {
            $rows[] = ['Title' => "a{$i}", 'Content' => 'c', 'BranchID' => $campus->id, 'IsActive' => 1, 'created_at' => $now, 'updated_at' => $now];
        }
        for ($i = 0; $i < 60; $i++) {
            $rows[] = ['Title' => "s{$i}", 'Content' => 'c', 'BranchID' => $campus->id, 'IsActive' => 0, 'created_at' => $now, 'updated_at' => $now];
        }
        $rows[] = ['Title' => 'elsewhere', 'Content' => 'c', 'BranchID' => $other->id, 'IsActive' => 1, 'created_at' => $now, 'updated_at' => $now];
        Announcement::insert($rows);

        $data = collect($this->as($this->staffToken('A', [$campus->id]))->getJson('/api/v1/announcements')->assertOk()->json('data'));
        $this->assertSame(205, $data->where('is_active', true)->count(), 'no active row is hidden');
        $this->assertSame(50, $data->where('is_active', false)->count(), 'stopped rows are the latest 50');
        $this->assertNotContains('elsewhere', $data->pluck('title')->all());
        $this->assertTrue($data->first()['is_active'], 'active rows come first');
    }

    /** @return string[] */
    private function parentTitles(Student $student): array
    {
        $raw = Str::random(32);
        ParentSession::create(['StudentID' => $student->id, 'TokenHash' => hash('sha256', $raw), 'ExpiresAt' => now()->addHours(2)]);
        $res = $this->getJson('/api/v1/parent/dashboard', ['Authorization' => 'Bearer ' . $raw])->assertOk();

        return collect($res->json('announcements'))->pluck('Title')->all();
    }

    private function staffToken(string $type, array $campusIds): string
    {
        $user = User::create(['LoginName' => 'ann-' . uniqid() . '@example.com', 'Name' => '員工', 'PSW' => 'secret', 'type' => $type, 'MustChangePassword' => false]);
        foreach ($campusIds as $id) {
            UserCampus::create(['CampusID' => $id, 'UserID' => $user->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }

    private function as(string $token): self
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}"]);
    }
}
