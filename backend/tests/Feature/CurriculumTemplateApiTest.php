<?php

namespace Tests\Feature;

use App\Models\AuthToken;
use App\Models\User;
use App\Models\UserCampus;
use Database\Factories\CampusFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 教材範本庫 API (#4970 step 2). Fake titles only. */
class CurriculumTemplateApiTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $type, int $campus): string
    {
        $u = User::create([
            'LoginName' => $type . random_int(1, 999999) . '@example.com', 'Name' => 'Staff',
            'PSW' => 'secret', 'type' => $type, 'phone' => (string) random_int(900000000, 999999999),
            'MustChangePassword' => false,
        ]);
        UserCampus::create(['CampusID' => $campus, 'UserID' => $u->id, 'Admin' => $type === 'A' ? 1 : 0, 'Approved' => 1]);
        $t = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $u->id, 'token' => $t, 'expires_at' => now()->addDay()]);

        return $t;
    }

    private function as(string $t)
    {
        return $this->withHeaders(['Authorization' => "Bearer $t", 'Accept' => 'application/json']);
    }

    private function payload(int $campus, array $o = []): array
    {
        return $o + ['campus_id' => $campus, 'subject' => 'Math', 'grade' => 'J1', 'publisher' => '測試出版社',
            'academic_year' => 115, 'semester' => 1, 'title' => '七上數學範本'];
    }

    public function test_director_can_save_a_complete_template_without_creating_a_student_plan(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $b = (int) CampusFactory::new()->create()->id;
        $teacher = $this->staff('T', $a);
        $dir = $this->staff('A', $a);
        $url = '/api/v1/curriculum-templates';
        $this->as($teacher)->getJson("$url?campus_id=$a")->assertOk()->assertJsonPath('can_create_with_units', false);
        $this->as($dir)->getJson("$url?campus_id=$a")->assertOk()->assertJsonPath('can_create_with_units', true);
        $data = $this->payload($a, ['status' => 'active', 'units' => [
            ['title' => '  負數  ', 'note' => '  複習  ', 'exam_sequence' => 2],
            ['title' => '指數', 'sort_order' => 9, 'template_id' => 999],
        ]]);
        $this->as($teacher)->postJson($url, $data)->assertForbidden();
        $this->as($this->staff('A', $b))->postJson($url, $data)->assertForbidden();
        $id = $this->as($dir)->postJson($url, $data)->assertCreated()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.campus_id', $a)
            ->assertJsonCount(2, 'data.units')->assertJsonPath('data.units.0.title', '負數')
            ->assertJsonPath('data.units.0.note', '複習')->assertJsonPath('data.units.0.exam_sequence', 2)
            ->assertJsonPath('data.units.1.sort_order', 2)->json('data.id');
        $this->as($teacher)->getJson("$url?campus_id=$a&status=active")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.units_count', 2);
        $this->assertDatabaseCount('student_learning_plans', 0);
        $this->assertDatabaseCount('student_study_tasks', 0);
    }

    public function test_incomplete_units_cannot_leave_an_empty_active_template(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $admin = $this->staff('S', $campus);
        foreach ([[], null, [['title' => '正常'], ['title' => ' ']], [['title' => '單元', 'exam_sequence' => 4]],
                  array_fill(0, 81, ['title' => '單元'])] as $units) {
            $this->as($admin)->postJson('/api/v1/curriculum-templates',
                $this->payload($campus, ['status' => 'active', 'units' => $units]))->assertUnprocessable();
        }
        $this->assertDatabaseCount('curriculum_templates', 0);
        $this->assertDatabaseCount('curriculum_template_units', 0);
    }

    public function test_a_failure_saving_the_second_unit_rolls_back_the_template_and_first_unit(): void
    {
        $campus = (int) CampusFactory::new()->create()->id;
        $director = $this->staff('A', $campus);
        $count = 0;
        \Illuminate\Support\Facades\DB::connection()->beforeExecuting(
            static function (string $sql) use (&$count): void {
                if (str_starts_with($sql, 'insert into') && str_contains($sql, 'curriculum_template_units') && ++$count === 2) {
                    throw new \RuntimeException('unit write failed');
                }
            });
        $this->withoutExceptionHandling();
        try {
            $this->as($director)->postJson('/api/v1/curriculum-templates', $this->payload($campus, [
                'status' => 'active', 'units' => [['title' => '單元甲'], ['title' => '單元乙']],
            ]));
            self::fail('Expected the injected second unit failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('unit write failed', $e->getMessage());
        }
        self::assertSame(2, $count);
        $this->assertDatabaseCount('curriculum_templates', 0);
        $this->assertDatabaseCount('curriculum_template_units', 0);
    }

    public function test_director_crud_teacher_read_only_and_campus_isolation(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $b = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $teacher = $this->staff('T', $a);
        $otherDir = $this->staff('A', $b);
        $otherTeacher = $this->staff('T', $b);

        $id = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a))
            ->assertCreated()->assertJsonPath('data.status', 'draft')->json('data.id');

        $this->as($teacher)->postJson('/api/v1/curriculum-templates', $this->payload($a))->assertForbidden();
        $this->as($teacher)->patchJson("/api/v1/curriculum-templates/$id", ['title' => 'x'])->assertForbidden();
        $this->as($teacher)->putJson("/api/v1/curriculum-templates/$id/units", ['units' => []])->assertForbidden();
        $this->as($teacher)->postJson("/api/v1/curriculum-templates/$id/archive")->assertForbidden();
        $this->as($teacher)->getJson("/api/v1/curriculum-templates?campus_id=$a")->assertOk()->assertJsonCount(1, 'data');
        $this->as($teacher)->getJson("/api/v1/curriculum-templates/$id")->assertOk();

        $this->as($otherTeacher)->getJson("/api/v1/curriculum-templates?campus_id=$a")->assertForbidden();
        $this->as($otherTeacher)->getJson("/api/v1/curriculum-templates/$id")->assertForbidden();
        $this->as($otherDir)->getJson("/api/v1/curriculum-templates?campus_id=$a")->assertForbidden();
        $this->as($otherDir)->getJson("/api/v1/curriculum-templates/$id")->assertForbidden();
        $this->as($otherDir)->postJson('/api/v1/curriculum-templates', $this->payload($a))->assertForbidden();
        $this->as($otherDir)->patchJson("/api/v1/curriculum-templates/$id", ['title' => 'x'])->assertForbidden();
        $this->as($otherDir)->putJson("/api/v1/curriculum-templates/$id/units", ['units' => []])->assertForbidden();
        $this->as($otherDir)->postJson("/api/v1/curriculum-templates/$id/archive")->assertForbidden();
        $this->as($otherDir)->getJson("/api/v1/curriculum-templates?campus_id=$b")->assertOk()->assertJsonCount(0, 'data');

        $this->as($dir)->patchJson("/api/v1/curriculum-templates/$id", ['title' => '改名', 'status' => 'active'])
            ->assertOk()->assertJsonPath('data.title', '改名')->assertJsonPath('data.status', 'active');
        $this->as($dir)->patchJson("/api/v1/curriculum-templates/$id", ['campus_id' => $b])->assertStatus(422);
        $this->assertDatabaseHas('curriculum_templates', ['id' => $id, 'campus_id' => $a]);
    }

    public function test_validation(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['title' => '']))->assertStatus(422);
        $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['grade' => 'Z9']))->assertStatus(422);
        $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['semester' => 3]))->assertStatus(422);
        $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['status' => 'bogus']))->assertStatus(422);
        $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['status' => 'archived']))->assertStatus(422);
        $this->as($dir)->getJson("/api/v1/curriculum-templates?campus_id=$a&status=bogus")->assertStatus(422);

        $id = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a))->json('data.id');
        $url = "/api/v1/curriculum-templates/$id/units";
        $this->as($dir)->putJson($url, ['units' => [['title' => '  ']]])->assertStatus(422);
        $this->as($dir)->putJson($url, ['units' => [['title' => '']]])->assertStatus(422);
        $this->as($dir)->putJson($url, ['units' => [['title' => '單元', 'exam_sequence' => 0]]])->assertStatus(422);
        $this->as($dir)->putJson($url, ['units' => [['title' => '單元', 'exam_sequence' => 4]]])->assertStatus(422);
        $this->as($dir)->putJson($url, [])->assertStatus(422);
    }

    public function test_replace_units_orders_by_array_and_invalid_list_leaves_old_units(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $id = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a))->json('data.id');
        $url = "/api/v1/curriculum-templates/$id/units";

        $this->as($dir)->putJson($url, ['units' => [
            ['title' => '第一章', 'exam_sequence' => 1],
            ['title' => '第二章', 'note' => ' 含習作 ', 'exam_sequence' => 2],
            ['title' => '第三章'],
        ]])->assertOk()->assertJsonCount(3, 'data.units')
            ->assertJsonPath('data.units.1.note', '含習作')->assertJsonPath('data.units.2.exam_sequence', null);

        // A bad row in the new list must leave the previous units untouched.
        $this->as($dir)->putJson($url, ['units' => [['title' => '新的'], ['title' => '']]])->assertStatus(422);
        $this->as($dir)->getJson("/api/v1/curriculum-templates/$id")
            ->assertJsonPath('data.units.0.title', '第一章')->assertJsonCount(3, 'data.units');

        // Reorder + shrink: sort_order follows array order.
        $res = $this->as($dir)->putJson($url, ['units' => [['title' => '第三章'], ['title' => '第一章']]])->assertOk();
        $this->assertSame(['第三章', '第一章'], array_column($res->json('data.units'), 'title'));
        $this->assertSame([1, 2], array_column($res->json('data.units'), 'sort_order'));
        $this->assertDatabaseCount('curriculum_template_units', 2);
    }

    public function test_archive_hides_from_default_list_and_keeps_rows(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $keep = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a, ['subject' => 'English']))->json('data.id');
        $id = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a))->json('data.id');
        $this->as($dir)->putJson("/api/v1/curriculum-templates/$id/units", ['units' => [['title' => '第一章']]])->assertOk();

        $this->as($dir)->postJson("/api/v1/curriculum-templates/$id/archive")->assertOk()->assertJsonPath('data.status', 'archived');

        $this->as($dir)->getJson("/api/v1/curriculum-templates?campus_id=$a")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $keep);
        $this->as($dir)->getJson("/api/v1/curriculum-templates?campus_id=$a&status=archived")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->as($dir)->getJson("/api/v1/curriculum-templates?campus_id=$a&subject=English")->assertJsonCount(1, 'data');
        $this->as($dir)->getJson("/api/v1/curriculum-templates?campus_id=$a&grade=H1")->assertJsonCount(0, 'data');
        $this->assertDatabaseHas('curriculum_template_units', ['template_id' => $id]);
    }

    public function test_archived_template_refuses_unit_replacement_until_restored(): void
    {
        $a = (int) CampusFactory::new()->create()->id;
        $dir = $this->staff('A', $a);
        $id = $this->as($dir)->postJson('/api/v1/curriculum-templates', $this->payload($a))->json('data.id');
        $url = "/api/v1/curriculum-templates/$id/units";
        $this->as($dir)->putJson($url, ['units' => [['title' => '第一章']]])->assertOk();
        $this->as($dir)->postJson("/api/v1/curriculum-templates/$id/archive")->assertOk();

        $this->as($dir)->putJson($url, ['units' => [['title' => '改']]])->assertStatus(422);
        $this->assertDatabaseHas('curriculum_template_units', ['template_id' => $id, 'title' => '第一章']);

        $this->as($dir)->patchJson("/api/v1/curriculum-templates/$id", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->as($dir)->putJson($url, ['units' => [['title' => '改']]])->assertOk();
    }
}
