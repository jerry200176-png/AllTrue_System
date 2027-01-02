<?php

namespace Tests\Feature;

use App\Models\AssistantSentence;
use App\Models\AuthToken;
use App\Models\Campus;
use App\Models\User;
use App\Models\UserCampus;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** #6468: the shape of each sentence typed to the assistant is kept for its own campus, never the words; HQ sees counts. */
class AssistantSentenceTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/assistant-sentences';
    private const SHAPE = ['intent' => 'leave', 'has_student' => true, 'date_kind' => 'week', 'has_time' => false, 'has_teacher' => false, 'has_subject' => false, 'understood' => true, 'action' => 'leave'];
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

    public function test_keeps_the_shape_with_campus_and_role_and_then_how_it_ended(): void
    {
        $kept = $this->keep()->assertCreated()->assertJsonStructure(['id', 'key'])->json();
        $row = AssistantSentence::findOrFail($kept['id']);
        $this->assertEquals(['id' => $kept['id'], 'campus_id' => $this->campus, 'role' => 'director', 'outcome' => null, 'created_on' => '2026-12-24'] + self::SHAPE,
            $row->toArray()); // the whole row: a new column has to be added here on purpose

        $this->end($kept, 'cancelled')->assertOk();
        $this->end($kept, 'not_opened')->assertNotFound();
        $this->end($kept, 'confirmed')->assertOk(); // the save answered after the dialog closed
        $this->end($kept, 'cancelled')->assertNotFound();
        $this->end($kept, 'changed')->assertNotFound();
        $this->assertSame('confirmed', $row->refresh()->outcome);
    }

    public function test_no_part_of_a_sentence_can_reach_any_stored_column(): void
    {
        \App\Models\Student::create(['name' => '王小明', 'CampusID' => $this->campus, 'ClassID' => 1, 'enable' => 1, 'MDT' => now(), 'Notify_Token' => '']);
        $private = ['王小明', '小明明', '陳測試', 'Zoe Wu', '+886 977 977 977', '測試市範例路 88 號 5 樓', '氣喘住院，爸媽離婚，由阿嬤接送'];
        $sentence = implode(' ', $private);

        // Sent next to the shape, under any name: dropped.
        $this->keep(['sentence' => $sentence, 'text' => $sentence, 'created_by' => $sentence, 'role' => $sentence, 'outcome' => $sentence, 'created_on' => $sentence])->assertCreated();
        // Sent as a field of the shape: refused.
        foreach (array_keys(self::SHAPE) as $field) {
            $this->keep([$field => $sentence])->assertUnprocessable();
            $this->keep([$field => $private[0]])->assertUnprocessable();
        }
        $kept = $this->keep()->assertCreated()->json();
        $this->end($kept, $sentence)->assertUnprocessable();

        $rows = DB::table('assistant_sentences')->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $columns = (array) $row;
            $this->assertIsInt($columns['id']);
            $this->assertSame($this->campus, (int) $columns['campus_id']);
            unset($columns['id'], $columns['campus_id']); // numbers the server made itself: they could match two digits by chance
            foreach ($columns as $column => $value) {
                foreach ($private as $text) {
                    for ($i = 0; $i < mb_strlen($text) - 1; $i++) { // no two letters in a row means no longer part either
                        $this->assertStringNotContainsString(mb_substr($text, $i, 2), (string) $value, $column);
                    }
                }
            }
        }
    }

    public function test_a_teacher_change_and_an_added_lesson_are_kept_with_their_outcome(): void
    {
        foreach (['substitute', 'add-lesson', 'teacher-leave', 'mark-attendance'] as $kind) {
            $kept = $this->keep(['intent' => $kind, 'action' => $kind])->assertCreated()->json();
            $this->end($kept, 'confirmed')->assertOk();
            $row = AssistantSentence::findOrFail($kept['id']);
            $this->assertSame([$kind, $kind, 'confirmed'], [$row->intent, $row->action, $row->outcome]);
        }
    }

    public function test_unclear_and_unjudged_sentences_are_counted_and_have_no_outcome(): void
    {
        foreach ([false, null] as $understood) {
            $kept = $this->keep(['intent' => 'not_understood', 'has_student' => null, 'understood' => $understood, 'action' => null])->assertCreated()->json();
            $row = AssistantSentence::findOrFail($kept['id']);
            $this->assertSame([$understood, null], [$row->understood, $row->has_student]);
            $this->end($kept, 'confirmed')->assertNotFound();
        }
        $page = $this->keep(['intent' => 'attendance', 'action' => 'attendance'])->assertCreated()->json();
        $this->end($page, 'confirmed')->assertNotFound();
    }

    public function test_refuses_another_campus_a_teacher_a_campus_without_the_pilot_and_bad_input(): void
    {
        $kept = $this->keep()->json();
        $stranger = $this->tokenFor('D', $this->other);
        $colleague = $this->tokenFor('D', $this->campus);
        $this->keep([], $stranger)->assertForbidden();
        $this->end($kept, 'confirmed', $stranger)->assertForbidden();
        $this->end($kept, 'confirmed', $stranger, $this->other)->assertNotFound();
        $this->end($kept, 'confirmed', $colleague)->assertNotFound();
        $this->end($kept, 'confirmed', $hq = $this->tokenFor('S'))->assertNotFound();
        $this->end($this->keep([], $hq)->json(), 'confirmed', $hq, $this->other)->assertNotFound(); // their own, but another campus
        $this->keep([], $this->tokenFor('T', $this->campus))->assertForbidden();
        $this->flushHeaders()->postJson(self::PATH, [])->assertUnauthorized();

        $this->keep(['intent' => 'delete'])->assertUnprocessable();
        $this->keep(['action' => 'delete'])->assertUnprocessable();
        $this->end(['key' => 'guess'] + $kept, 'confirmed')->assertNotFound();
        $this->end(['id' => $kept['id'] + 1] + $kept, 'confirmed')->assertNotFound(); // a key opens its own record only
        $this->end($kept, 'maybe')->assertUnprocessable();

        config(["feature_flags.values.FEATURE_SCHEDULE_CHAIN_CAMPUS_{$this->campus}" => false]);
        $this->keep()->assertForbidden();
        $this->end($kept, 'confirmed')->assertForbidden();
        $this->assertSame(2, AssistantSentence::count());
        $this->assertSame(0, AssistantSentence::whereNotNull('outcome')->count());
    }

    public function test_hq_sees_sentences_per_campus_per_week_and_the_share_understood(): void
    {
        foreach ([['2026-12-21', true], ['2026-12-24', true], ['2026-12-24', false], ['2026-12-24', null], ['2026-12-20', null], ['2026-11-29', true]] as [$day, $understood]) {
            AssistantSentence::create(['campus_id' => $this->campus, 'role' => 'director', 'understood' => $understood, 'created_on' => $day] + self::SHAPE);
        }
        $board = $this->api($this->tokenFor('S'))->getJson('/api/v1/admin/branch-health')->assertOk();
        $weeks = collect($board->json('data'))->pluck('assistant_weeks', 'branch_id');
        $this->assertSame([
            ['week_start' => '2026-12-21', 'sentences' => 4, 'understood_percent' => 67],
            ['week_start' => '2026-12-14', 'sentences' => 1, 'understood_percent' => null],
        ], $weeks[$this->campus]);
        $this->assertSame([], $weeks[$this->other]);
        $this->api($this->director)->getJson('/api/v1/admin/branch-health')->assertForbidden();
    }

    public function test_the_hq_board_still_opens_before_the_table_is_migrated(): void
    {
        AssistantSentence::create(['campus_id' => $this->campus, 'role' => 'director', 'created_on' => '2026-12-24'] + self::SHAPE);
        $schema = \Mockery::mock(Schema::getFacadeRoot())->makePartial();
        $schema->shouldReceive('hasTable')->with('assistant_sentences')->andReturnFalse();
        Schema::swap($schema);
        $board = $this->api($this->tokenFor('S'))->getJson('/api/v1/admin/branch-health')->assertOk();
        $this->assertSame([], collect($board->json('data'))->firstWhere('branch_id', $this->campus)['assistant_weeks']);
    }

    private function keep(array $with = [], ?string $token = null)
    {
        return $this->api($token)->postJson(self::PATH, $with + ['branch_id' => $this->campus] + self::SHAPE);
    }

    /** @param array{id: int, key: string} $kept */
    private function end(array $kept, string $outcome, ?string $token = null, ?int $campus = null)
    {
        return $this->api($token)->patchJson(self::PATH . "/{$kept['id']}", ['branch_id' => $campus ?? $this->campus, 'key' => $kept['key'], 'outcome' => $outcome]);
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
