<?php

namespace Tests\Feature;

use App\Models\BindingRequest;
use App\Models\Campus;
use App\Models\Guardian;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\StudentLineBinding;
use App\Models\User;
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

    /** The parent presses send in their own LINE; returns what LINE answers. */
    private function ask(string $line, string $name, string $phone = '0911000111', string $relation = '媽媽'): string
    {
        $this->text($line, "綁定申請 {$name} {$relation} {$phone}");

        return $this->lastLineMessage()['text'] ?? 'form';
    }

    private int $clock = 1_798_700_000_000;

    private function text(string $line, string $text, ?int $sentAtMs = null): void
    {
        $this->say($line, ['type' => 'message', 'timestamp' => $sentAtMs ?? ++$this->clock, 'message' => ['type' => 'text', 'id' => uniqid('m'), 'text' => $text]]);
    }

    private function pending(): array
    {
        return $this->getJson('/api/v1/binding-requests?campus_id=' . $this->campus->id, $this->hdr())->assertOk()->json('data');
    }

    /** Sends the verdict on the list right now, unless the test says the reviewer saw something else. */
    private function review(array $items, array $over = [], ?User $as = null)
    {
        $seen = array_column($this->pending(), 'check', 'id');
        $items = array_map(fn ($i) => $i + ['check' => $seen[$i['id']] ?? 'phone_new'], $items);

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

    public function test_a_parent_asks_from_their_own_line_and_one_approval_binds_that_child(): void
    {
        $child = $this->student('王小明');
        $this->say('U-mom', ['type' => 'follow']);
        $action = $this->lastLineMessage()['contents']['footer']['contents'][0]['action'];
        $this->assertSame('綁定孩子', $action['label']);
        $this->assertStringEndsWith('/#/bind?campus=' . $this->campus->id, $action['uri'], 'the link is the same for everyone: it identifies nobody');

        $this->assertStringContainsString('已收到', $this->ask('U-mom', '王小明'));
        $this->assertSame(0, StudentLineBinding::query()->count(), 'asking binds nothing');

        $row = $this->pending()[0];
        $this->assertSame(['phone_new', false, 'mother', (int) $child->id], [$row['check'], $row['ready'], $row['relationship'], $row['candidates'][0]['id']]);
        $this->review([['id' => $row['id'], 'student_id' => $child->id]], ['confirmed' => true])->assertOk()
            ->assertJsonPath('results.0.result', 'approved')->assertJsonPath('results.0.notified', true);

        $this->assertSame('', (string) $child->refresh()->parent_phone, 'a typed phone is never saved: name + phone is a login');
        $this->assertSame([(int) $child->id], $this->childrenOf('U-mom'));
        $this->assertStringContainsString('王小明', $this->lastLineMessage()['contents']['body']['contents'][0]['text']);
        $this->assertSame('U-mom', Http::recorded()->last()[0]->data()['to']);
        $this->assertDatabaseHas('security_audit_events', ['event_type' => 'line.binding_request.reviewed', 'outcome' => 'approved', 'campus_id' => $this->campus->id]);
        // The same press again changes nothing.
        $this->review([['id' => $row['id'], 'student_id' => $child->id]])->assertJsonPath('results.0.result', 'gone');
        $this->assertSame(1, StudentLineBinding::query()->count());
    }

    /** @return list<int> */
    private function childrenOf(string $line): array
    {
        return app(ParentGuardianAccessService::class)->studentsForLineUser($line)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    public function test_the_answer_is_the_same_whether_or_not_the_student_exists_and_an_edited_message_is_not_kept(): void
    {
        $this->student('王小明', '0911000111');
        $this->assertSame(str_replace('王小明', '李不在', $this->ask('U-a', '王小明')), $this->ask('U-b', '李不在'));
        foreach (['綁定申請', '綁定申請 王小明 0911000111', '綁定申請 王小明 媽媽 091100011', '綁定申請 王小明 叔叔 0911000111'] as $text) {
            $this->text('U-c', $text);
            $this->assertStringContainsString('#/bind?campus=', $this->lastLineMessage()['contents']['footer']['contents'][0]['action']['uri'], $text);
        }
        $this->assertSame(2, BindingRequest::query()->count());
    }

    public function test_the_public_form_says_only_which_campus_and_line_account(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['https://api.line.me/v2/bot/info' => Http::response(['basicId' => '@abc123'], 200)]);
        $url = '/api/v1/parent/binding-form?campus_id=' . $this->campus->id;
        $this->getJson($url)->assertOk()->assertExactJson(['campus_name' => $this->campus->name, 'line_id' => '@abc123']);
        config(['feature_flags.values' => []]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_a_correction_replaces_the_waiting_request_so_the_old_one_cannot_be_approved(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明', '0911000111');
        $seen = $this->pending()[0]['id'];
        $this->ask('U-a', '王小明', '0911000222');
        $this->assertSame(['0911000222'], BindingRequest::query()->pluck('phone')->all());
        $this->review([['id' => $seen, 'student_id' => $child->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'gone');
        $this->assertSame(0, StudentLineBinding::query()->count());

        foreach (['王小二', '王小三', '王小四', '王小五'] as $n) {
            $this->assertStringContainsString('已收到', $this->ask('U-a', $n));
        }
        $this->assertStringContainsString('好幾筆', $this->ask('U-a', '王小六'));
        $this->assertSame(5, BindingRequest::query()->count());
    }

    public function test_a_message_line_delivers_again_changes_nothing(): void
    {
        $child = $this->student('王小明');
        $old = '綁定申請 王小明 媽媽 0911000111';
        $this->text('U-a', $old, 1000);
        $this->text('U-a', '綁定申請 王小明 媽媽 0911000222', 2000);
        $row = $this->pending()[0];
        foreach ([$old => 1000, '綁定申請 王小明 媽媽 0911000222' => 2000] as $text => $at) {
            $this->text('U-a', $text, $at);
        }
        $this->assertSame([[$row['id'], '0911000222']], array_map(fn ($r) => [$r['id'], $r['phone']], $this->pending()));

        $this->review([['id' => $row['id'], 'student_id' => $child->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        $this->text('U-a', '綁定申請 王小明 媽媽 0911000222', 2000);
        $this->assertSame([], $this->pending(), 'a decided request does not come back');
        $this->assertNull(BindingRequest::query()->sole()->phone, 'the phone is only for deciding');
        $this->text('U-a', $old, 3000);
        $again = $this->pending();
        $this->assertCount(1, $again, 'asking again later is a new request');
        $this->review([['id' => $again[0]['id']]], ['action' => 'reject'])->assertJsonPath('results.0.result', 'rejected');
        $this->text('U-a', $old, 3000);
        $this->assertSame([], $this->pending());

        // Two copies handled at the same moment: the per-LINE lock orders them, and the table refuses the second.
        $row = BindingRequest::query()->latest('id')->firstOrFail()->replicate();
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $row->save();
    }

    public function test_someone_the_campus_removed_cannot_come_back_without_the_reviewer_seeing_that(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-wrong', '王小明', '0911000111');
        $this->review([['id' => $this->pending()[0]['id'], 'student_id' => $child->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        $this->deleteJson('/api/v1/bindings/' . StudentLineBinding::query()->value('id'), [], $this->hdr())->assertOk();

        $this->text('U-wrong', '綁定 王小明 0911000111');
        $this->assertSame([], $this->childrenOf('U-wrong'), 'name and phone do not let them back in');

        // By the right name, by a name two students share, and by a wrong name after which the reviewer searches.
        $this->ask('U-wrong', '王小明');
        $this->assertSame(['removed_before', false], [$this->pending()[0]['check'], $this->pending()[0]['ready']]);
        $this->student('王小明');
        $this->assertSame('removed_before', $this->pending()[0]['check']);
        $this->ask('U-wrong', '打錯名字');
        $typo = $this->pending()[1];
        $this->assertSame('not_found', $typo['check']);
        $pick = ['id' => $typo['id'], 'student_id' => $child->id];
        $this->review([$pick], ['confirmed' => true])->assertJsonPath('results.0.result', 'removed_before');
        $this->assertSame(0, StudentLineBinding::query()->count());
        $this->review([$pick + ['check' => 'removed_before']], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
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

        $this->assertSame('0911999999', $differs->refresh()->parent_phone, 'the registered number stays');
    }

    public function test_typing_another_familys_phone_opens_only_the_approved_child(): void
    {
        $own = $this->student('自己孩子');
        $this->student('別家孩子', '0911000004');
        $this->ask('U-x', '自己孩子', '0911000004');
        $this->review([['id' => $this->pending()[0]['id'], 'student_id' => $own->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        $this->text('U-x', '綁定 自己孩子 0911000004');

        $this->assertSame([(int) $own->id], $this->childrenOf('U-x'));
    }

    public function test_a_second_parent_of_a_child_without_a_phone_waits_for_a_person(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-mom', '王小明', '0911000001');
        $this->ask('U-other', '王小明', '0911000002');
        $rows = $this->pending();
        $both = array_map(fn ($r) => ['id' => $r['id'], 'student_id' => $child->id, 'check' => $r['check']], $rows);
        $this->assertSame(['needs_check', 'needs_check'], array_column($this->review($both)->json('results'), 'result'));
        $this->review([$both[0]], ['confirmed' => true])->assertJsonPath('results.0.result', 'approved');
        $this->review([$both[1]], ['confirmed' => true])->assertJsonPath('results.0.result', 'changed');
        $this->assertSame('has_parent', $this->pending()[0]['check']);
    }

    public function test_nothing_the_reviewer_gets_depends_on_another_campuss_families(): void
    {
        $other = $this->campusWithLine();
        $this->student('別校學生', '0911000001', $other);
        $guardian = Guardian::query()->create(['display_name' => '別校家長', 'phone' => '0911000002', 'phone_normalized' => '0911000002']);
        $this->guards($guardian, $this->student('別校手足', null, $other));
        $items = [];
        foreach (['甲同學' => '0911000001', '乙同學' => '0911000002', '丙同學' => '0911000003'] as $name => $phone) {
            $items[] = ['student_id' => $this->student($name)->id];
            $this->ask('U-' . $phone, $name, $phone);
        }

        $rows = $this->pending();
        $this->assertSame(array_fill(0, 3, ['phone_new', false]), array_map(fn ($r) => [$r['check'], $r['ready']], $rows));
        $items = array_map(fn ($i, $r) => $i + ['id' => $r['id']], $items, $rows);
        $this->assertSame(array_fill(0, 3, 'needs_check'), array_column($this->review($items)->json('results'), 'result'));

        // The same guardian at this campus is this campus's own information.
        $this->guards($guardian, $this->student('本校手足'));
        $this->assertSame(['phone_new', 'phone_shared', 'phone_new'], array_column($this->pending(), 'check'));
    }

    private function guards(Guardian $guardian, Student $student): void
    {
        StudentGuardian::query()->create([
            'student_id' => $student->id, 'guardian_id' => $guardian->id, 'campus_id' => $student->CampusID,
            'role' => StudentGuardian::ROLE_MOTHER, 'is_primary' => true, 'status' => StudentGuardian::STATUS_ACTIVE, 'source' => StudentGuardian::SOURCE_STAFF,
        ]);
    }

    public function test_the_audit_says_whether_a_decision_was_made_in_a_batch_and_every_phone_is_cleared(): void
    {
        foreach (['U-a' => '甲同學', 'U-b' => '乙同學', 'U-c' => '丙同學'] as $line => $name) {
            $this->ask($line, $name);
        }
        $items = array_map(fn ($r) => ['id' => $r['id']], $this->pending());
        $this->assertSame(['rejected', 'rejected'], array_column($this->review(array_slice($items, 0, 2), ['action' => 'reject'])->json('results'), 'result'));
        $this->assertSame([null, null, '0911000111'], BindingRequest::query()->orderBy('id')->pluck('phone')->all());
        $this->review([$items[2]], ['action' => 'reject', 'confirmed' => true])->assertJsonPath('results.0.result', 'rejected');
        $this->assertSame([null, null, null], BindingRequest::query()->orderBy('id')->pluck('phone')->all());

        $methods = DB::table('security_audit_events')->where('event_type', 'line.binding_request.reviewed')->orderBy('id')->pluck('metadata')
            ->map(fn ($m) => json_decode($m, true)['method'])->all();
        $this->assertSame(['batch', 'batch', 'one_by_one'], $methods);
    }

    public function test_an_approval_is_refused_when_the_student_changed_after_the_list_was_shown(): void
    {
        $child = $this->student('王小明');
        $this->ask('U-a', '王小明');
        $id = $this->pending()[0]['id'];
        $child->update(['parent_phone' => '0922333444']);
        foreach ([false, true] as $confirmed) {
            $this->review([['id' => $id, 'student_id' => $child->id, 'check' => 'phone_new']], ['confirmed' => $confirmed])->assertJsonPath('results.0.result', 'changed');
        }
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

        foreach (['binding-requests', 'binding-requests/pending-count'] as $path) {
            $this->getJson("/api/v1/{$path}?campus_id={$this->campus->id}", $this->hdr($outsider))->assertStatus(403);
        }
        $this->review([['id' => $id, 'student_id' => $child->id]], [], $outsider)->assertStatus(403);
        $this->review([['id' => $id, 'student_id' => $theirs->id]], ['campus_id' => $other->id], $outsider)->assertJsonPath('results.0.result', 'gone');
        $this->review([['id' => $id, 'student_id' => $theirs->id]], ['confirmed' => true])->assertJsonPath('results.0.result', 'changed');
        $teacher = UserFactory::new()->teacher()->create();
        UserCampusFactory::new()->create(['UserID' => $teacher->id, 'CampusID' => $this->campus->id, 'Approved' => true]);
        $this->review([['id' => $id, 'student_id' => $child->id]], [], $teacher)->assertStatus(403);
        $this->assertSame(0, StudentLineBinding::query()->count());
        $this->getJson("/api/v1/binding-requests/pending-count?campus_id={$this->campus->id}", $this->hdr())->assertJsonPath('pending', 1);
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
        $this->review([['id' => $a, 'student_id' => $child->id]], ['confirmed' => true])->assertJsonPath('results.0', ['id' => $a, 'result' => 'approved', 'notified' => false]);
        $this->assertSame([], $this->pending());
    }

    public function test_line_offers_the_form_on_the_word_and_on_a_mismatch_only_where_switched_on(): void
    {
        foreach (['綁定孩子', '綁定', '綁定 沒這個人 0911000111'] as $text) {
            $this->text('U-a', $text);
            $this->assertStringContainsString('#/bind?campus=', $this->lastLineMessage()['contents']['footer']['contents'][0]['action']['uri'], $text);
        }
        config(['feature_flags.values' => []]);
        $this->text('U-a', '綁定 沒這個人 0911000111');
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
