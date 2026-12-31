<?php

namespace Tests\Feature;

use App\Models\BindingRequest;
use App\Models\Campus;
use App\Models\Student;
use App\Models\StudentLineBinding;
use App\Models\User;
use App\Services\ParentBinding\BindingRequestService;
use App\Services\ParentBinding\ParentGuardianAccessService;
use Database\Factories\CampusFactory;
use Database\Factories\StudentFactory;
use Database\Factories\UserCampusFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** PB-06 (#1442): the parent asks from their own LINE chat, the campus approves, also many at once. */
class BindingRequestTest extends TestCase
{
    use RefreshDatabase;

    private Campus $campus;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();
        config(['feature_flags.values' => ['FEATURE_PARENT_BINDING_REQUESTS' => true]]);
        $this->campus = $this->campusWithLine();
        $this->director = $this->directorOf($this->campus);
        Http::fake(['https://api.line.me/*' => Http::response(['ok' => true], 200)]);
    }

    private function campusWithLine(): Campus
    {
        $campus = CampusFactory::new()->create();
        DB::table('Campus')->where('id', $campus->id)->update(['messaging_channel_token' => 'req-token', 'messaging_channel_secret' => 'req-secret']);

        return $campus->refresh();
    }

    private function directorOf(Campus $campus): User
    {
        $user = UserFactory::new()->director()->create();
        UserCampusFactory::new()->create(['UserID' => $user->id, 'CampusID' => $campus->id, 'Approved' => true]);

        return $user;
    }

    private function student(string $name, ?string $phone = null, ?Campus $campus = null): Student
    {
        return StudentFactory::new()->create(['CampusID' => ($campus ?? $this->campus)->id, 'name' => $name, 'Phone' => '', 'parent_phone' => $phone]);
    }

    private function ask(string $line, string $name, string $phone = '0911000111', array $over = [])
    {
        return $this->postJson('/api/v1/parent/binding-requests', $over + ['student_name' => $name, 'relationship' => 'mother', 'phone' => $phone],
            ['X-Bind-Ticket' => app(BindingRequestService::class)->ticket((int) $this->campus->id, $line)]);
    }

    private function pending(): array
    {
        return $this->getJson('/api/v1/binding-requests?campus_id=' . $this->campus->id, $this->hdr())->assertOk()->json('data');
    }

    private function review(array $items, array $over = [], ?User $as = null)
    {
        return $this->postJson('/api/v1/binding-requests/review', $over + ['campus_id' => $this->campus->id, 'action' => 'approve', 'items' => $items], $this->hdr($as));
    }

    private function hdr(?User $user = null): array
    {
        return ['X-User-Id' => (string) ($user ?? $this->director)->id];
    }

    private function say(string $line, array $event): void
    {
        $body = json_encode(['events' => [$event + ['source' => ['type' => 'user', 'userId' => $line], 'replyToken' => 'r1']]]);
        $this->call('POST', '/api/v1/line/webhook/' . $this->campus->id, [], [], [], [
            'HTTP_X_LINE_SIGNATURE' => base64_encode(hash_hmac('sha256', $body, 'req-secret', true)), 'CONTENT_TYPE' => 'application/json',
        ], $body)->assertOk();
    }

    private function lastLineMessage(): array
    {
        return Http::recorded()->last()[0]->data()['messages'][0];
    }

    public function test_the_link_in_the_parents_own_chat_carries_the_whole_flow_and_saves_the_phone(): void
    {
        $child = $this->student('王小明');
        $this->say('U-mom', ['type' => 'follow']);
        $message = $this->lastLineMessage();
        $action = $message['contents']['footer']['contents'][0]['action'];
        $this->assertSame('綁定孩子', $action['label']);
        [$path, $ticket] = explode('#/bind?t=', $action['uri']);
        $this->assertStringNotContainsString('t=', $path, 'the ticket stays behind # so no server logs it');
        $this->assertStringNotContainsString('U-mom', $action['uri']);

        $this->postJson('/api/v1/parent/binding-requests', ['student_name' => ' 王小明 ', 'relationship' => 'mother', 'phone' => '0911-000-111'], ['X-Bind-Ticket' => $ticket])
            ->assertOk()->assertJsonPath('requests.0.status', 'pending');
        $this->assertSame(0, StudentLineBinding::query()->count(), 'asking binds nothing');

        $row = $this->pending()[0];
        $this->assertSame(['phone_new', true, (int) $child->id], [$row['check'], $row['ready'], $row['candidates'][0]['id']]);
        $this->review([['id' => $row['id'], 'student_id' => $child->id]])->assertOk()
            ->assertJsonPath('results.0.result', 'approved')->assertJsonPath('results.0.notified', true);

        $this->assertSame('0911000111', $child->refresh()->parent_phone);
        $this->assertSame([(int) $child->id], app(ParentGuardianAccessService::class)->studentsForLineUser('U-mom')->pluck('id')->map(fn ($i) => (int) $i)->all());
        $this->assertStringContainsString('王小明', $this->lastLineMessage()['contents']['body']['contents'][0]['text']);
        $this->assertSame('U-mom', Http::recorded()->last()[0]->data()['to']);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'line.binding_request.reviewed', 'outcome' => 'approved', 'campus_id' => $this->campus->id]);
        // The same press again changes nothing.
        $this->review([['id' => $row['id'], 'student_id' => $child->id]])->assertJsonPath('results.0.result', 'gone');
        $this->assertSame(1, StudentLineBinding::query()->count());
    }

    public function test_the_parent_is_never_told_whether_the_student_exists(): void
    {
        $this->student('王小明', '0911000111');
        $real = $this->ask('U-a', '王小明')->assertOk()->json();
        $none = $this->ask('U-b', '李不存在')->assertOk()->json();
        unset($real['requests'][0]['id'], $real['requests'][0]['student_name'], $none['requests'][0]['id'], $none['requests'][0]['student_name']);
        $this->assertSame($real, $none);
    }

    public function test_a_missing_forged_expired_or_switched_off_ticket_is_refused(): void
    {
        $body = ['student_name' => '王小明', 'relationship' => 'mother', 'phone' => '0911000111'];
        $ticket = app(BindingRequestService::class)->ticket((int) $this->campus->id, 'U-a');
        $this->postJson('/api/v1/parent/binding-requests', $body)->assertStatus(401);
        $this->postJson('/api/v1/parent/binding-requests', $body, ['X-Bind-Ticket' => substr($ticket, 0, -6) . 'AAAAAA'])->assertStatus(401);
        $this->travel(8)->days();
        $this->postJson('/api/v1/parent/binding-requests', $body, ['X-Bind-Ticket' => $ticket])->assertStatus(401);
        $this->travelBack();
        config(['feature_flags.values' => []]);
        $this->postJson('/api/v1/parent/binding-requests', $body, ['X-Bind-Ticket' => $ticket])->assertStatus(401);
        $this->assertSame(0, BindingRequest::query()->count());
    }

    public function test_sending_again_corrects_the_waiting_request_and_one_account_cannot_flood_the_list(): void
    {
        $this->ask('U-a', '王小明', '0911000111');
        $this->ask('U-a', '王小明', '0911000222');
        $this->assertSame(['0911000222'], BindingRequest::query()->pluck('phone')->all());
        foreach (['二', '三', '四', '五'] as $n) {
            $this->ask('U-a', '王小' . $n)->assertOk();
        }
        $this->ask('U-a', '王小六')->assertStatus(422);
        $this->ask('U-b', '王小七', '12345')->assertStatus(422);
        $this->assertSame(5, BindingRequest::query()->count());
    }

    public function test_a_batch_takes_only_the_clear_ones_and_a_person_can_confirm_the_rest_one_by_one(): void
    {
        $match = $this->student('甲同學', '0911000001');
        $differs = $this->student('乙同學', '0911999999');
        $twin = $this->student('丙同學');
        $this->student('丙同學');
        $shared = $this->student('丁同學');
        $this->student('別家孩子', '0911000004');
        $this->ask('U-1', '甲同學', '0911000001');
        $this->ask('U-2', '乙同學', '0911000002');
        $this->ask('U-3', '丙同學', '0911000003');
        $this->ask('U-4', '丁同學', '0911000004');
        $this->ask('U-5', '沒這個人', '0911000005');

        $rows = $this->pending();
        $this->assertSame(['phone_match', 'phone_differs', 'same_name', 'phone_shared', 'not_found'], array_column($rows, 'check'));
        $this->assertSame([true, false, false, false, false], array_column($rows, 'ready'));

        $picks = [$match->id, $differs->id, $twin->id, $shared->id];
        $all = array_map(fn ($i) => ['id' => $rows[$i]['id'], 'student_id' => $picks[$i]], [0, 1, 2, 3]);
        $this->assertSame(['approved', 'needs_check', 'needs_check', 'needs_check'], array_column($this->review($all)->assertOk()->json('results'), 'result'));
        $this->review(array_slice($all, 1), ['confirmed' => true])->assertStatus(422);
        foreach (array_slice($all, 1) as $one) {
            $this->review([$one], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        }

        // Another family's number is never copied, and a registered number is never replaced.
        $this->assertSame('', (string) $shared->refresh()->parent_phone);
        $this->assertSame('0911999999', $differs->refresh()->parent_phone);
    }

    public function test_typing_another_familys_phone_opens_only_the_approved_child(): void
    {
        $own = $this->student('自己孩子');
        $this->student('別家孩子', '0911000004');
        $this->ask('U-x', '自己孩子', '0911000004');
        $this->review([['id' => $this->pending()[0]['id'], 'student_id' => $own->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        $this->say('U-x', ['type' => 'message', 'message' => ['type' => 'text', 'id' => 'm1', 'text' => '綁定 自己孩子 0911000004']]);

        $this->assertSame([(int) $own->id], app(ParentGuardianAccessService::class)->studentsForLineUser('U-x')->pluck('id')->map(fn ($i) => (int) $i)->all());
    }

    public function test_a_second_parent_of_a_child_without_a_phone_waits_for_a_person(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-mom', '王小明', '0911000001');
        $this->ask('U-other', '王小明', '0911000002');
        $rows = $this->pending();
        $results = $this->review(array_map(fn ($r) => ['id' => $r['id'], 'student_id' => $child->id], $rows))->json('results');
        $this->assertSame(['approved', 'needs_check'], array_column($results, 'result'));
    }

    public function test_a_batch_is_refused_when_the_student_changed_after_the_list_was_shown(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明');
        $id = $this->pending()[0]['id'];
        $child->update(['parent_phone' => '0922333444']);
        $this->review([['id' => $id, 'student_id' => $child->id]])->assertJsonPath('results.0.result', 'needs_check');
        $child->update(['enable' => 0]);
        $this->review([['id' => $id, 'student_id' => $child->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'changed');
        $this->assertSame(0, StudentLineBinding::query()->count());
    }

    public function test_only_this_campus_may_see_or_decide(): void
    {
        $other = $this->campusWithLine();
        $outsider = $this->directorOf($other);
        $theirs = $this->student('別校孩子', null, $other);
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明');
        $id = $this->pending()[0]['id'];

        foreach (['binding-requests', 'binding-requests/summary'] as $path) {
            $this->getJson("/api/v1/{$path}?campus_id={$this->campus->id}", $this->hdr($outsider))->assertStatus(403);
        }
        $this->review([['id' => $id, 'student_id' => $child->id]], [], $outsider)->assertStatus(403);
        $this->review([['id' => $id, 'student_id' => $theirs->id]], ['campus_id' => $other->id], $outsider)->assertJsonPath('results.0.result', 'gone');
        $this->review([['id' => $id, 'student_id' => $theirs->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'changed');
        $teacher = UserFactory::new()->teacher()->create();
        UserCampusFactory::new()->create(['UserID' => $teacher->id, 'CampusID' => $this->campus->id, 'Approved' => true]);
        $this->review([['id' => $id, 'student_id' => $child->id]], [], $teacher)->assertStatus(403);
        $this->assertSame(0, StudentLineBinding::query()->count());
        $this->getJson("/api/v1/binding-requests/summary?campus_id={$this->campus->id}", $this->hdr())->assertJsonPath('pending', 1);
    }

    public function test_reject_tells_the_parent_and_the_decision_stands_when_line_is_down(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明');
        $this->ask('U-b', '不認識');
        [$a, $b] = array_column($this->pending(), 'id');
        $this->review([['id' => $b]], ['action' => 'reject'])->assertJsonPath('results.0', ['id' => $b, 'result' => 'rejected', 'notified' => true]);
        $this->assertStringNotContainsString('不認識', $this->lastLineMessage()['text']);

        DB::table('Campus')->where('id', $this->campus->id)->update(['messaging_channel_token' => '']);
        $this->review([['id' => $a, 'student_id' => $child->id]])->assertJsonPath('results.0', ['id' => $a, 'result' => 'approved', 'notified' => false]);
        $this->assertSame([], $this->pending());
    }

    public function test_line_offers_the_form_on_the_word_and_on_a_mismatch_only_where_switched_on(): void
    {
        foreach (['綁定孩子', '綁定', '綁定 沒這個人 0911000111'] as $i => $text) {
            $this->say('U-a', ['type' => 'message', 'message' => ['type' => 'text', 'id' => "m{$i}", 'text' => $text]]);
            $this->assertStringContainsString('#/bind?t=', $this->lastLineMessage()['contents']['footer']['contents'][0]['action']['uri'], $text);
        }
        config(['feature_flags.values' => []]);
        $this->say('U-a', ['type' => 'message', 'message' => ['type' => 'text', 'id' => 'm9', 'text' => '綁定 沒這個人 0911000111']]);
        $this->assertSame('text', $this->lastLineMessage()['type']);
        $this->getJson("/api/v1/binding-requests?campus_id={$this->campus->id}", $this->hdr())->assertExactJson(['enabled' => false, 'data' => []]);
    }

    public function test_requests_are_deleted_after_ninety_days(): void
    {
        $this->ask('U-a', '王小明');
        $this->travel(91)->days();
        $this->artisan('privacy:prune-logs');
        $this->assertSame(0, BindingRequest::query()->count());
    }
}
