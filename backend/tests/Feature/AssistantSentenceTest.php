<?php

namespace Tests\Feature;

use App\Models\AssistantSentence;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #6468: each sentence typed to the assistant is kept for its own campus; HQ sees counts, never the words. */
class AssistantSentenceTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/assistant-sentences';
    private int $campus;
    private int $other;
    private string $director;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'Asia/Taipei')); // Thursday
        $this->campus = $this->pilot();
        $this->other = $this->pilot();
        $this->director = $this->tokenFor('D', $this->campus);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_keeps_the_sentence_with_campus_role_and_action_and_then_how_it_ended(): void
    {
        $id = $this->keep()->assertCreated()->assertExactJson(['id' => AssistantSentence::query()->value('id')])->json('id');
        $row = AssistantSentence::findOrFail($id);
        $this->assertSame([$this->campus, 'director', '王小明 下週三 請假', true, 'leave', null],
            [$row->campus_id, $row->role, $row->sentence, $row->understood, $row->action, $row->outcome]);

        $this->end($id, 'cancelled')->assertOk();
        $this->end($id, 'not_opened')->assertNotFound();
        $this->end($id, 'confirmed')->assertOk(); // the save answered after the dialog closed
        $this->end($id, 'cancelled')->assertNotFound();
        $this->end($id, 'changed')->assertNotFound();
        $this->assertSame('confirmed', $row->refresh()->outcome);
        $this->assertNotNull($row->outcome_at);
    }

    public function test_people_are_taken_out_before_the_sentence_is_stored(): void
    {
        $student = fn (string $name, int $campus) => \App\Models\Student::create(['name' => $name, 'CampusID' => $campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        foreach (['王小', '王小明', 'Amy Lin', '一'] as $name) {
            $student($name, $this->campus);
        }
        $student('陳安', $this->other); // a partner campus's student may have a lesson here
        User::create(['LoginName' => 'assistant-t@example.com', 'Name' => '林老大', 'PSW' => 'secret', 'type' => 'T', 'phone' => '0900000002']);
        foreach ([
            '王小明 下週三 改 週五 18:00' => '〔學生〕 下週三 改 週五 18:00',
            '王　小 明 12/30 請假' => '〔學生〕 12/30 請假',
            '王小 週一 請假' => '〔學生〕 週一 請假',
            'ａｍｙ LIN 明天 請假' => '〔學生〕 明天 請假',
            '陳安 明天 不請假' => '〔學生〕 明天 不請假',
            '林老大 下週一 請假' => '〔老師〕 下週一 請假',
            '打給 0912-345-678 或 a.b@example.com' => '打給 〔號碼〕 或 〔信箱〕',
            '點名' => '點名',
        ] as $typed => $stored) {
            $id = $this->keep(['sentence' => $typed])->assertCreated()->json('id');
            $this->assertSame($stored, AssistantSentence::findOrFail($id)->sentence, $typed);
        }
        $id = $this->keep(['sentence' => str_repeat('王小', 100)])->assertCreated()->json('id');
        $this->assertSame(200, mb_strlen(AssistantSentence::findOrFail($id)->sentence));
    }

    public function test_unclear_and_unjudged_sentences_are_kept_and_have_no_outcome(): void
    {
        foreach ([false, null] as $understood) {
            $id = $this->keep(['understood' => $understood, 'action' => null])->assertCreated()->json('id');
            $this->assertSame($understood, AssistantSentence::findOrFail($id)->understood);
            $this->end($id, 'confirmed')->assertNotFound();
        }
        $page = $this->keep(['sentence' => '點名', 'action' => 'attendance'])->assertCreated()->json('id');
        $this->end($page, 'confirmed')->assertNotFound();
    }

    public function test_refuses_another_campus_a_teacher_a_campus_without_the_pilot_and_bad_input(): void
    {
        $id = $this->keep()->json('id');
        $stranger = $this->tokenFor('D', $this->other);
        $colleague = $this->tokenFor('D', $this->campus);
        $this->keep([], $stranger)->assertForbidden();
        $this->end($id, 'confirmed', $stranger)->assertForbidden();
        $this->end($id, 'confirmed', $stranger, $this->other)->assertNotFound();
        $this->end($id, 'confirmed', $colleague)->assertNotFound();
        $this->end($id, 'confirmed', $hq = $this->tokenFor('S'))->assertNotFound();
        $this->end($this->keep([], $hq)->json('id'), 'confirmed', $hq, $this->other)->assertNotFound(); // their own, but another campus
        $this->keep([], $this->tokenFor('T', $this->campus))->assertForbidden();
        $this->flushHeaders()->postJson(self::PATH, [])->assertUnauthorized();

        $this->keep(['sentence' => ''])->assertUnprocessable();
        $this->keep(['sentence' => str_repeat('字', 201)])->assertUnprocessable();
        $this->keep(['action' => 'delete'])->assertUnprocessable();
        $this->end($id, 'maybe')->assertUnprocessable();

        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$this->campus}" => false]);
        $this->keep()->assertForbidden();
        $this->end($id, 'confirmed')->assertForbidden();
        $this->assertSame(2, AssistantSentence::count());
        $this->assertSame(0, AssistantSentence::whereNotNull('outcome')->count());
    }

    public function test_hq_sees_sentences_per_campus_per_week_and_the_share_understood_but_no_words(): void
    {
        foreach ([['2026-12-21 00:00:00', true], ['2026-12-24 09:00:00', true], ['2026-12-24 09:01:00', false], ['2026-12-24 09:02:00', null],
            ['2026-12-20 23:59:59', null], ['2026-11-29 23:59:59', true]] as [$at, $understood]) {
            AssistantSentence::create(['campus_id' => $this->campus, 'created_by' => 1, 'role' => 'director', 'sentence' => '王小明 請假',
                'understood' => $understood, 'created_at' => $at]);
        }
        $board = $this->api($this->tokenFor('S'))->getJson('/api/v1/admin/branch-health')->assertOk();
        $weeks = collect($board->json('data'))->pluck('assistant_weeks', 'branch_id');
        $this->assertSame([
            ['week_start' => '2026-12-21', 'sentences' => 4, 'understood_percent' => 67],
            ['week_start' => '2026-12-14', 'sentences' => 1, 'understood_percent' => null],
        ], $weeks[$this->campus]);
        $this->assertSame([], $weeks[$this->other]);
        $this->assertStringNotContainsString('王小明', json_encode($board->json(), JSON_UNESCAPED_UNICODE));
        $this->api($this->director)->getJson('/api/v1/admin/branch-health')->assertForbidden();
    }

    public function test_the_hq_board_still_opens_before_the_table_is_migrated(): void
    {
        AssistantSentence::create(['campus_id' => $this->campus, 'created_by' => 1, 'role' => 'director', 'sentence' => '點名', 'understood' => true]);
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasTable')->with('assistant_sentences')->andReturnFalse();
        Schema::swap($schema);
        $board = $this->api($this->tokenFor('S'))->getJson('/api/v1/admin/branch-health')->assertOk();
        $this->assertSame([], collect($board->json('data'))->firstWhere('branch_id', $this->campus)['assistant_weeks']);
    }

    private function keep(array $with = [], ?string $token = null)
    {
        return $this->api($token)->postJson(self::PATH, $with + ['branch_id' => $this->campus, 'sentence' => '王小明 下週三 請假', 'understood' => true, 'action' => 'leave']);
    }

    private function end(int $id, string $outcome, ?string $token = null, ?int $campus = null)
    {
        return $this->api($token)->patchJson(self::PATH . "/{$id}", ['branch_id' => $campus ?? $this->campus, 'outcome' => $outcome]);
    }

    private function api(?string $token = null): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . ($token ?? $this->director)]);
    }

    private function pilot(): int
    {
        $id = (int) Campus::factory()->create(['active' => true])->id;
        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$id}" => true]);

        return $id;
    }

    private function tokenFor(string $type, ?int $campus = null): string
    {
        $user = User::create(['LoginName' => uniqid('assistant-') . '@example.com', 'Name' => '測試', 'PSW' => 'secret', 'type' => $type, 'phone' => '0900000001']);
        if ($campus !== null) {
            UserCampus::create(['CampusID' => $campus, 'UserID' => $user->id, 'Admin' => $type === 'D' ? 1 : 0, 'Approved' => 1]);
        }
        $token = bin2hex(random_bytes(16));
        AuthToken::create(['user_id' => $user->id, 'token' => $token, 'expires_at' => now()->addDay()]);

        return $token;
    }
}
